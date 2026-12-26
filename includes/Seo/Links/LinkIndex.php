<?php
/**
 * Table of all links in published content, filled in the background, and the reports over it.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Modules\Redirects\Repository;
use UxStudio\Modules\Redirects\Url as RedirectUrl;
use UxStudio\Seo\Config;
use UxStudio\Seo\Index;
use UxStudio\Seo\Queue;

defined( 'ABSPATH' ) || exit;

final class LinkIndex {

	public const JOB      = 'links_index';
	public const SCAN_JOB = 'links_scan';
	public const STATE    = 'uxstudio_seo_links_scan';

	private const SCAN_BATCH = 25;
	private const PER_PAGE   = 50;

	/** @return string[] Public post types whose content is indexed. */
	public static function post_types(): array {
		return array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	}

	/** Save hook: only queue, never work in the request. */
	public static function on_save( $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$type = get_post_type( $post_id );
		if ( $type && in_array( $type, self::post_types(), true ) ) {
			Queue::push( self::JOB, 'post:' . (int) $post_id, array( 'id' => (int) $post_id ), 5 );
		}
	}

	public static function on_delete( $post_id ): void {
		Queue::push( self::JOB, 'post:' . (int) $post_id, array( 'id' => (int) $post_id ), 5 );
	}

	/** Queue handler of one post. */
	public static function job( array $payload ): void {
		$id = (int) ( $payload['id'] ?? 0 );
		if ( $id > 0 ) {
			self::index_post( $id );
			Related::refresh( $id );
			if ( Config::get( 'links.check_enabled', false ) ) {
				Queue::push( Checker::JOB, 'run', array(), 60 );
			}
		}
	}

	public static function start_scan(): void {
		update_option( self::STATE, array( 'running' => true, 'processed' => 0, 'finished' => (int) ( get_option( self::STATE, array() )['finished'] ?? 0 ) ), false );
		Queue::push( self::SCAN_JOB, 'all', array( 'cursor' => 0 ) );
	}

	public static function scan( array $payload ): void {
		global $wpdb;
		$types = self::post_types();
		$ids   = array();
		if ( $types ) {
			$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$in}) ORDER BY ID LIMIT %d", array_merge( array( (int) ( $payload['cursor'] ?? 0 ) ), $types, array( self::SCAN_BATCH ) ) ) ) );
		}
		if ( $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids );
		}
		foreach ( $ids as $id ) {
			self::job( array( 'id' => $id ) );
		}
		$state              = (array) get_option( self::STATE, array() );
		$state['processed'] = (int) ( $state['processed'] ?? 0 ) + count( $ids );
		if ( count( $ids ) < self::SCAN_BATCH ) {
			$state['running']  = false;
			$state['finished'] = time();
		} else {
			Queue::push( self::SCAN_JOB, 'all', array( 'cursor' => (int) end( $ids ) ) );
		}
		update_option( self::STATE, $state, false );
	}

	public static function index_post( int $id ): void {
		global $wpdb;
		Schema::ensure();
		$table = Schema::table( 'links' );
		$old   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT target_id FROM {$table} WHERE source_id = %d AND target_id > 0", $id ) ) );
		$post  = get_post( $id );
		$live  = $post && 'publish' === $post->post_status && '' === (string) $post->post_password && in_array( $post->post_type, self::post_types(), true );
		$links = $live ? Parser::extract( (string) $post->post_content, (string) get_permalink( $post ), Url::host( home_url( '/' ) ) ) : array();

		$wpdb->delete( $table, array( 'source_id' => $id ), array( '%d' ) );
		$targets  = array();
		$rows     = array();
		$internal = 0;
		$external = 0;
		$resolved = array();
		foreach ( $links as $link ) {
			$target     = 0;
			$redirected = 0;
			if ( 'internal' === $link['kind'] ) {
				++$internal;
				$url                = $link['url'];
				$resolved[ $url ] ??= array( (int) url_to_postid( $url ), self::redirected( $url ) );
				list( $target, $redirected ) = $resolved[ $url ];
				if ( $target > 0 ) {
					$targets[] = $target;
				}
			} else {
				++$external;
			}
			$rows[] = $wpdb->prepare( '(%d,%d,%s,%s,%s,%s,%s,%d)', $id, $target, $link['url'], md5( $link['url'] ), $link['anchor'], $link['rel'], $link['kind'], $redirected );
		}
		foreach ( array_chunk( $rows, 100 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- every row is prepared above.
			$wpdb->query( "INSERT INTO {$table} (source_id,target_id,url,url_hash,anchor,rel,kind,redirected) VALUES " . implode( ',', $chunk ) );
		}

		$index = Schema::table( 'index' );
		if ( $live ) {
			Index::touch( 'post', $id );
			$wpdb->update( $index, array( 'links_out' => $internal, 'links_external' => $external ), array( 'object_type' => 'post', 'object_id' => $id ) );
		}
		foreach ( array_unique( array_merge( $old, $targets, array( $id ) ) ) as $target ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$index} SET links_in = (SELECT COUNT(DISTINCT source_id) FROM {$table} WHERE target_id = %d AND source_id <> %d) WHERE object_type = 'post' AND object_id = %d", $target, $target, $target ) );
		}
	}

	/** Does a rule of the Redirects module move this address away? */
	private static function redirected( string $url ): int {
		if ( ! in_array( 'redirects', (array) get_option( 'uxstudio_active_modules', array() ), true ) || ! class_exists( Repository::class ) ) {
			return 0;
		}
		$parts = explode( '?', (string) RedirectUrl::target_key( $url ), 2 );
		return '' !== $parts[0] && Repository::find_exact_rules( $parts[0], $parts[1] ?? '', true ) ? 1 : 0;
	}

	/**
	 * Report rows.
	 *
	 * @param string $view links|orphans|anchors|redirected.
	 * @param array  $args search, kind, target, page.
	 * @return array{items:array,total:int,page:int,per_page:int}
	 */
	public static function report( string $view, array $args ): array {
		global $wpdb;
		Schema::ensure();
		Index::ensure();
		$table  = Schema::table( 'links' );
		$index  = Schema::table( 'index' );
		$page   = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$search = (string) ( $args['search'] ?? '' );
		$like   = '%' . $wpdb->esc_like( $search ) . '%';
		$where  = array( '1=1' );
		$params = array();

		if ( 'orphans' === $view ) {
			$front  = (int) get_option( 'page_on_front' );
			$where  = array( "i.object_type = 'post'", 'i.links_in = 0', 'i.noindex = 0', 'i.object_id <> %d', "p.post_status = 'publish'" );
			$params = array( $front );
			if ( '' !== $search ) {
				$where[]  = 'p.post_title LIKE %s';
				$params[] = $like;
			}
			$from   = "{$index} i INNER JOIN {$wpdb->posts} p ON p.ID = i.object_id WHERE " . implode( ' AND ', $where );
			$count  = "SELECT COUNT(*) FROM {$from}";
			$select = "SELECT i.object_id AS source_id, i.links_out FROM {$from} ORDER BY i.object_id DESC";
		} else {
			if ( 'redirected' === $view ) {
				$where[] = 'redirected = 1';
			}
			if ( in_array( $args['kind'] ?? '', array( 'internal', 'external' ), true ) ) {
				$where[]  = 'kind = %s';
				$params[] = $args['kind'];
			}
			if ( (int) ( $args['target'] ?? 0 ) > 0 ) {
				$where[]  = 'target_id = %d';
				$params[] = (int) $args['target'];
			}
			if ( '' !== $search ) {
				$where[] = '(url LIKE %s OR anchor LIKE %s)';
				array_push( $params, $like, $like );
			}
			$sql = implode( ' AND ', $where );
			if ( 'anchors' === $view ) {
				$count  = "SELECT COUNT(*) FROM (SELECT anchor FROM {$table} WHERE {$sql} GROUP BY anchor) a";
				$select = "SELECT anchor, COUNT(*) AS uses, COUNT(DISTINCT url_hash) AS targets FROM {$table} WHERE {$sql} GROUP BY anchor ORDER BY uses DESC, anchor";
			} else {
				$count  = "SELECT COUNT(*) FROM {$table} WHERE {$sql}";
				$select = "SELECT source_id, target_id, url, anchor, rel, kind, redirected FROM {$table} WHERE {$sql} ORDER BY id DESC";
			}
		}
		// phpcs:disable WordPress.DB.PreparedSQL -- only fixed fragments and table names; values go through prepare().
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count, $params ) : $count );
		$items = (array) $wpdb->get_results( $wpdb->prepare( $select . ' LIMIT %d OFFSET %d', array_merge( $params, array( self::PER_PAGE, $offset ) ) ), ARRAY_A );
		// phpcs:enable
		return array( 'items' => self::decorate( $items ), 'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE );
	}

	/** Add titles and edit addresses of the source posts. */
	public static function decorate( array $items ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', array_column( $items, 'source_id' ) ) ) ) );
		if ( $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}
		foreach ( $items as $i => $item ) {
			$id = (int) ( $item['source_id'] ?? 0 );
			if ( $id ) {
				$items[ $i ]['title']    = html_entity_decode( (string) get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
				$items[ $i ]['edit_url'] = (string) get_edit_post_link( $id, 'raw' );
				$items[ $i ]['url_view'] = (string) get_permalink( $id );
			}
		}
		return $items;
	}
}
