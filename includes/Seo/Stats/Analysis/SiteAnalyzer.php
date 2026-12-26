<?php
/**
 * The whole site, mostly from the SEO index and the link tables instead of crawling.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats\Analysis;

use UxStudio\Seo\Config;
use UxStudio\Seo\Index;
use UxStudio\Seo\Links\Schema as LinksSchema;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Stats\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Runs in the queue: content is read in batches of 50 by ID, then the counting queries and the few requests to
 * the site itself make one result. The last results are kept as the history of the score.
 */
final class SiteAnalyzer {

	public const JOB    = 'stats_analysis';
	public const STATE  = 'uxstudio_seo_analysis_state';
	private const BATCH = 50;
	private const TIME  = 8;
	private const KEEP  = 60;
	private const THIN  = 300;

	public static function register(): void {
		Queue::handler( self::JOB, array( self::class, 'job' ), 20 );
	}

	/** @return true|WP_Error */
	public static function start() {
		if ( ! Config::get( 'enabled', false ) ) {
			return new WP_Error( 'uxstudio_seo_off', __( 'Switch SEO on first: the site analysis uses its index and background queue.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		update_option( self::STATE, array( 'running' => time(), 'processed' => 0 ), false );
		Queue::push( self::JOB, 'site', array( 'cursor' => 0, 'acc' => array() ) );
		return true;
	}

	/** @return array{running:bool,processed:int} */
	public static function status(): array {
		$state = (array) get_option( self::STATE, array() );
		// A run that made no progress for an hour is dead.
		return array(
			'running'   => ! empty( $state['running'] ) && time() - (int) $state['running'] < 3600,
			'processed' => (int) ( $state['processed'] ?? 0 ),
		);
	}

	public static function job( array $payload ): bool {
		$cursor = max( 0, (int) ( $payload['cursor'] ?? 0 ) );
		$acc    = (array) ( $payload['acc'] ?? array() ) + array(
			'scanned' => 0,
			'thin'    => array( 0, array() ),
			'h1'      => array( 0, array() ),
			'alt'     => array( 0, array() ),
		);
		Index::ensure();
		global $wpdb;
		$index = $wpdb->prefix . 'uxstudio_seo_index';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT i.object_id, p.post_title, p.post_content FROM {$index} i JOIN {$wpdb->posts} p ON p.ID = i.object_id WHERE i.object_type = %s AND i.noindex = 0 AND i.object_id > %d ORDER BY i.object_id LIMIT %d", 'post', $cursor, self::BATCH ), ARRAY_A );

		$start = microtime( true );
		$done  = 0;
		foreach ( $rows as $row ) {
			$cursor = (int) $row['object_id'];
			self::content( $acc, $cursor, (string) $row['post_title'], (string) $row['post_content'] );
			++$done;
			if ( microtime( true ) - $start > self::TIME ) {
				break;
			}
		}
		update_option( self::STATE, array( 'running' => time(), 'processed' => $acc['scanned'] ), false );
		if ( $done && ( count( $rows ) === self::BATCH || $done < count( $rows ) ) ) {
			Queue::push( self::JOB, 'site', array( 'cursor' => $cursor, 'acc' => $acc ) );
			return true;
		}
		self::finish( $acc );
		delete_option( self::STATE );
		return true;
	}

	/** Tests of the stored text of one post. */
	public static function content( array &$acc, int $id, string $title, string $content ): void {
		++$acc['scanned'];
		$add = static function ( string $key ) use ( &$acc, $id, $title ): void {
			++$acc[ $key ][0];
			if ( count( $acc[ $key ][1] ) < Checks::SAMPLES ) {
				$acc[ $key ][1][] = array( $id, mb_substr( $title, 0, 100 ) );
			}
		};
		if ( Html::words( wp_strip_all_tags( strip_shortcodes( $content ) ) ) < self::THIN ) {
			$add( 'thin' );
		}
		if ( preg_match( '/<h1[\s>]/i', $content ) ) {
			$add( 'h1' );
		}
		preg_match_all( '/<img\b[^>]*>/i', $content, $images );
		foreach ( $images[0] as $img ) {
			if ( ! preg_match( '/\salt\s*=\s*(?:"[^"]+"|\'[^\']+\'|[^\s"\'>]+)/i', $img ) ) {
				$add( 'alt' );
				break;
			}
		}
	}

	private static function finish( array $acc ): void {
		$results = array_merge( self::site_results(), self::index_results(), self::content_results( $acc ), self::link_results() );
		self::save( 'site', home_url( '/' ), $results );
	}

	/** @param array<int, array{0:int,1:string}> $samples */
	private static function items( array $samples ): array {
		return array_map(
			static fn ( array $s ): array => array(
				'label' => '' !== $s[1] ? $s[1] : '#' . $s[0],
				'url'   => (string) get_edit_post_link( (int) $s[0], 'raw' ),
			),
			$samples
		);
	}

	private static function content_results( array $acc ): array {
		if ( ! $acc['scanned'] ) {
			return array( Checks::result( 'index_data', 'info' ) );
		}
		$out = array();
		foreach ( array( 'thin' => 'thin_content', 'h1' => 'h1', 'alt' => 'image_alt' ) as $key => $id ) {
			list( $count, $samples ) = $acc[ $key ];
			$out[]                   = Checks::result( $id, self::grade( $count, $acc['scanned'] ), $count, self::items( $samples ) );
		}
		return $out;
	}

	/** Nothing is a pass, up to a tenth of the content a warning, more a failure. */
	private static function grade( int $count, int $total ): string {
		return 0 === $count ? 'pass' : ( $count * 10 <= $total ? 'warn' : 'fail' );
	}

	/** Objects of a query of the index as examples. */
	private static function object_items( array $rows ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$id = (int) $r['object_id'];
			if ( 'post' === $r['object_type'] ) {
				$out[] = array( 'label' => get_the_title( $id ) ?: '#' . $id, 'url' => (string) get_edit_post_link( $id, 'raw' ) );
			} elseif ( 'term' === $r['object_type'] ) {
				$term  = get_term( $id );
				$out[] = array( 'label' => $term instanceof \WP_Term ? $term->name : '#' . $id, 'url' => (string) get_edit_term_link( $id ) );
			}
		}
		return $out;
	}

	private static function index_results(): array {
		global $wpdb;
		$index = $wpdb->prefix . 'uxstudio_seo_index';
		// phpcs:disable WordPress.DB.PreparedSQL -- the clauses are literals of this method.
		$count = static fn ( string $where ): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$index} WHERE {$where}" );
		$pick  = static fn ( string $where ): array => self::object_items( (array) $wpdb->get_results( "SELECT object_type, object_id FROM {$index} WHERE {$where} ORDER BY object_type, object_id LIMIT " . Checks::SAMPLES, ARRAY_A ) );
		$total = $count( 'noindex = 0' );
		if ( ! $total ) {
			return array();
		}
		$out = array();
		foreach ( array( 'title' => 'title_hash', 'description' => 'description_hash' ) as $id => $column ) {
			$where   = "noindex = 0 AND {$column} = ''";
			$missing = $count( $where );
			$out[]   = Checks::result( $id, self::grade( $missing, $total ), $missing, $missing ? $pick( $where ) : array() );
			$where   = "noindex = 0 AND canonical_other = 0 AND {$column} IN (SELECT h FROM (SELECT {$column} AS h FROM {$index} WHERE noindex = 0 AND canonical_other = 0 AND {$column} <> '' GROUP BY {$column} HAVING COUNT(*) > 1) d)";
			$dupes   = $count( $where );
			$out[]   = Checks::result( $id . '_duplicate', self::grade( $dupes, $total ), $dupes, $dupes ? $pick( $where ) : array() );
		}
		foreach ( array( 'noindex' => "object_type = 'post' AND noindex = 1", 'canonical_other' => 'canonical_other = 1' ) as $id => $where ) {
			$n     = $count( $where );
			$out[] = Checks::result( $id, $n ? 'warn' : 'pass', $n, $n ? $pick( $where ) : array() );
		}
		// phpcs:enable
		return $out;
	}

	private static function link_results(): array {
		global $wpdb;
		$out = array();
		// phpcs:disable WordPress.DB.PreparedSQL -- only table names are interpolated.
		if ( Parts::enabled( 'links' ) ) {
			LinksSchema::ensure();
			$index  = $wpdb->prefix . 'uxstudio_seo_index';
			$links  = $wpdb->prefix . 'uxstudio_seo_links';
			$checks = $wpdb->prefix . 'uxstudio_seo_link_checks';
			// Without a content scan every page would look orphaned.
			if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links}" ) ) {
				$where  = "object_type = 'post' AND noindex = 0 AND links_in = 0";
				$orphan = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$index} WHERE {$where}" );
				$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$index} WHERE object_type = 'post' AND noindex = 0" );
				$out[]  = Checks::result( 'orphans', self::grade( $orphan, max( 1, $total ) ), $orphan, self::object_items( (array) $wpdb->get_results( "SELECT object_type, object_id FROM {$index} WHERE {$where} ORDER BY object_id LIMIT 20", ARRAY_A ) ) );

				$broken = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$checks} WHERE state = 'broken' AND ignored = 0" );
				$urls   = (array) $wpdb->get_col( "SELECT url FROM {$checks} WHERE state = 'broken' AND ignored = 0 LIMIT 20" );
				$out[]  = Checks::result( 'broken_links', $broken ? 'fail' : 'pass', $broken, array_map( static fn ( $u ): array => array( 'label' => (string) $u ), $urls ) );
				$moved  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE redirected = 1" );
				$out[]  = Checks::result( 'redirected_links', $moved ? 'warn' : 'pass', $moved );
			}
		}
		$redirects = $wpdb->prefix . 'uxstudio_redirects';
		if ( $redirects === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $redirects ) ) ) ) {
			$join  = "FROM {$redirects} a JOIN {$redirects} b ON b.source_hash = a.target_hash AND b.id <> a.id WHERE a.enabled = 1 AND b.enabled = 1 AND a.target_hash <> ''";
			$chain = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT a.id) {$join}" );
			$rows  = $chain ? (array) $wpdb->get_results( "SELECT DISTINCT a.source, a.target {$join} LIMIT 20", ARRAY_A ) : array();
			$out[] = Checks::result( 'redirect_chains', $chain ? 'warn' : 'pass', $chain, array_map( static fn ( array $r ): array => array( 'label' => $r['source'] . ' → ' . $r['target'] ), $rows ) );
		}
		// phpcs:enable
		return $out;
	}

	/** Settings of the site and what its front page, robots.txt and sitemap answer. */
	private static function site_results(): array {
		$out = array(
			Checks::result( 'https', str_starts_with( home_url( '/' ), 'https://' ) ? 'pass' : 'fail' ),
			Checks::result( 'search_visibility', get_option( 'blog_public', 1 ) ? 'pass' : 'fail' ),
		);
		// The site's own addresses, taken from its settings.
		$get  = static function ( string $url ): array {
			$response = wp_remote_get( $url, array( 'timeout' => 8, 'limit_response_size' => 2097152 ) );
			return is_wp_error( $response )
				? array( 'code' => 0, 'body' => '' )
				: array( 'code' => (int) wp_remote_retrieve_response_code( $response ), 'body' => (string) wp_remote_retrieve_body( $response ) );
		};
		$home = $get( home_url( '/' ) );
		if ( 200 === $home['code'] ) {
			$keep = array( 'h1', 'canonical', 'schema', 'viewport', 'language', 'open_graph' );
			foreach ( PageCheck::page_results( Html::parse( $home['body'] ), home_url( '/' ) ) as $r ) {
				if ( in_array( $r['id'], $keep, true ) ) {
					// The content test already has the id h1, the front page gets its own.
					$out[] = 'h1' === $r['id'] ? array( 'id' => 'home_h1' ) + $r : $r;
				}
			}
		} else {
			$out[] = Checks::result( 'status_code', 'fail', 0, array(), (string) $home['code'] );
		}
		$robots = $get( home_url( '/robots.txt' ) );
		$body   = 200 === $robots['code'] ? $robots['body'] : '';
		$out[]  = Checks::result( 'robots_txt', '' === $body ? 'warn' : ( PageCheck::blocks_all( $body ) ? 'fail' : 'pass' ) );

		$own     = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$listed  = preg_match( '/^\s*sitemap:\s*(https?:\/\/\S+)/mi', $body, $m ) && strtolower( (string) wp_parse_url( $m[1], PHP_URL_HOST ) ) === $own ? $m[1] : '';
		$sitemap = $listed ?: home_url( Parts::enabled( 'sitemap' ) ? '/sitemap_index.xml' : '/wp-sitemap.xml' );
		$found   = $get( $sitemap );
		$out[]   = Checks::result( 'sitemap', 200 === $found['code'] && preg_match( '/<(sitemapindex|urlset)\b/', $found['body'] ) ? 'pass' : 'fail', 0, array(), $sitemap );
		return $out;
	}

	/**
	 * Store a result and keep the last ones of its kind.
	 *
	 * @return int Row id.
	 */
	public static function save( string $kind, string $url, array $results ): int {
		Schema::ensure();
		global $wpdb;
		$table = Schema::table( 'analysis' );
		$wpdb->insert(
			$table,
			array(
				'kind'       => $kind,
				'url'        => $url,
				'results'    => (string) wp_json_encode( $results ),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			) + Checks::score( $results )
		);
		$id  = (int) $wpdb->insert_id;
		$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE kind = %s ORDER BY id DESC LIMIT %d, 1", $kind, self::KEEP ) );
		if ( $old ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE kind = %s AND id <= %d", $kind, $old ) );
		}
		return $id;
	}

	/** @return array<int, array<string, mixed>> Newest first, without the results. */
	public static function history( string $kind ): array {
		Schema::ensure();
		global $wpdb;
		$table = Schema::table( 'analysis' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, url, score, failed, warnings, passed, created_at FROM {$table} WHERE kind = %s ORDER BY id DESC LIMIT %d", $kind, self::KEEP ), ARRAY_A );
	}

	/** @return array<string, mixed>|null One stored result with texts; id 0 = the newest of the kind. */
	public static function read( int $id, string $kind = 'site' ): ?array {
		Schema::ensure();
		global $wpdb;
		$table = Schema::table( 'analysis' );
		$row   = $id
			? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE kind = %s ORDER BY id DESC LIMIT 1", $kind ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['results'] = Checks::describe( (array) json_decode( (string) $row['results'], true ) );
		return $row;
	}
}
