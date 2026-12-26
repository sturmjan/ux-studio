<?php
/**
 * Bulk change of links in stored content: preview, apply with history, revert.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Seo\Queue;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Spec: action url|anchor|unlink|keywords, find (address), replace (address), match exact|prefix,
 * anchor_from, anchor_to. Only post_content is changed. A revision is kept before every write.
 */
final class Changes {

	public const BATCH = 50;

	/** Validated spec or an error. */
	public static function spec( array $input ) {
		$action = (string) ( $input['action'] ?? '' );
		$home   = home_url( '/' );
		$find   = trim( (string) ( $input['find'] ?? '' ) );
		$spec   = array(
			'action'      => $action,
			'find'        => '' !== $find ? Url::normalize( $find, $home ) : '',
			'replace'     => trim( (string) ( $input['replace'] ?? '' ) ),
			'match'       => 'prefix' === ( $input['match'] ?? '' ) ? 'prefix' : 'exact',
			'anchor_from' => trim( (string) ( $input['anchor_from'] ?? '' ) ),
			'anchor_to'   => trim( wp_strip_all_tags( (string) ( $input['anchor_to'] ?? '' ) ) ),
		);
		$ok = match ( $action ) {
			'url'      => '' !== $spec['find'] && Url::is_web( $spec['replace'] ) && ! preg_match( '/[\s<>"]/', $spec['replace'] ),
			'unlink'   => '' !== $spec['find'],
			'anchor'   => '' !== $spec['anchor_to'] && ( '' !== $spec['find'] || '' !== $spec['anchor_from'] ),
			'keywords' => true,
			default    => false,
		};
		return $ok ? $spec : new WP_Error( 'uxstudio_seo_bad_change', __( 'Fill in the address or text to change and its new value.', 'ux-studio' ), array( 'status' => 400 ) );
	}

	/** @return array{content:string,count:int,skipped:int} */
	public static function transform( string $content, string $base, array $spec ): array {
		switch ( $spec['action'] ) {
			case 'url':
				return Rewriter::change_url( $content, $base, $spec['find'], $spec['replace'], $spec['match'] );
			case 'unlink':
				return Rewriter::unlink( $content, $base, $spec['find'], $spec['match'] );
			case 'anchor':
				return Rewriter::change_anchor( $content, $base, $spec['find'], $spec['anchor_from'], $spec['anchor_to'] );
			case 'keywords':
				$result = Keywords::apply(
					$content,
					KeywordMap::compiled(),
					KeywordMap::limits() + array( 'write' => true, 'base' => $base, 'current_url' => $base )
				);
				return $result + array( 'skipped' => 0 );
		}
		return array( 'content' => $content, 'count' => 0, 'skipped' => 0 );
	}

	/**
	 * Candidate posts from the link index (keywords: all published content, keyset).
	 *
	 * @return array{ids:int[],cursor:int}
	 */
	public static function candidates( array $spec, int $cursor ): array {
		global $wpdb;
		Schema::ensure();
		$table = Schema::table( 'links' );
		if ( 'keywords' === $spec['action'] ) {
			$types = LinkIndex::post_types();
			if ( ! $types ) {
				return array( 'ids' => array(), 'cursor' => 0 );
			}
			$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$in}) ORDER BY ID LIMIT %d", array_merge( array( $cursor ), $types, array( self::BATCH ) ) );
		} elseif ( '' === $spec['find'] ) {
			$sql = $wpdb->prepare( "SELECT DISTINCT source_id FROM {$table} WHERE source_id > %d AND anchor = %s ORDER BY source_id LIMIT %d", $cursor, $spec['anchor_from'], self::BATCH );
		} elseif ( 'prefix' === $spec['match'] ) {
			$sql = $wpdb->prepare( "SELECT DISTINCT source_id FROM {$table} WHERE source_id > %d AND url LIKE %s ORDER BY source_id LIMIT %d", $cursor, $wpdb->esc_like( $spec['find'] ) . '%', self::BATCH );
		} else {
			$sql = $wpdb->prepare( "SELECT DISTINCT source_id FROM {$table} WHERE source_id > %d AND url_hash = %s ORDER BY source_id LIMIT %d", $cursor, md5( $spec['find'] ), self::BATCH );
		}
		$ids = array_map( 'intval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array( 'ids' => $ids, 'cursor' => count( $ids ) < self::BATCH ? 0 : (int) end( $ids ) );
	}

	/** Why this post cannot be rewritten, '' when it can. */
	private static function blocked( $post ): string {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return __( 'You cannot edit this content.', 'ux-studio' );
		}
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return __( 'Built with Elementor, change it in Elementor.', 'ux-studio' );
		}
		if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $post->post_content ) !== $post->post_content ) {
			return __( 'Holds markup your account is not allowed to save.', 'ux-studio' );
		}
		return '';
	}

	public static function preview( array $spec, int $cursor = 0 ): array {
		$found = self::candidates( $spec, $cursor );
		$items = array();
		foreach ( $found['ids'] as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$result = self::transform( (string) $post->post_content, (string) get_permalink( $post ), $spec );
			if ( ! $result['count'] && ! $result['skipped'] ) {
				continue;
			}
			$items[] = array(
				'source_id' => $id,
				'count'     => $result['count'],
				'skipped'   => $result['skipped'],
				'blocked'   => self::blocked( $post ),
			) + Rewriter::snippet( (string) $post->post_content, $result['content'] );
		}
		return array( 'items' => LinkIndex::decorate( $items ), 'cursor' => $found['cursor'] );
	}

	/**
	 * @param int[] $ids Posts chosen from the preview (at most BATCH).
	 */
	public static function apply( array $spec, array $ids ): array {
		global $wpdb;
		Schema::ensure();
		$batch   = md5( wp_generate_uuid4() );
		$changed = 0;
		$skipped = array();
		$summary = mb_substr( $spec['action'] . ': ' . ( 'anchor' === $spec['action'] ? $spec['anchor_from'] . ' > ' . $spec['anchor_to'] : $spec['find'] . ( 'url' === $spec['action'] ? ' > ' . $spec['replace'] : '' ) ), 0, 191 );
		foreach ( array_slice( array_unique( array_map( 'intval', $ids ) ), 0, self::BATCH ) as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$reason = self::blocked( $post );
			if ( '' !== $reason ) {
				$skipped[] = array( 'id' => $id, 'reason' => $reason );
				continue;
			}
			$before = (string) $post->post_content;
			$result = self::transform( $before, (string) get_permalink( $post ), $spec );
			if ( ! $result['count'] ) {
				continue;
			}
			// The history is written first: a change must never exist without a way back.
			$saved = $wpdb->insert(
				Schema::table( 'link_history' ),
				array(
					'batch'          => $batch,
					'post_id'        => $id,
					'summary'        => $summary,
					'content_before' => $before,
					'after_hash'     => '',
					'user_id'        => get_current_user_id(),
					'created_at'     => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			if ( ! $saved ) {
				$skipped[] = array( 'id' => $id, 'reason' => __( 'The history could not be saved, nothing was changed.', 'ux-studio' ) );
				continue;
			}
			$history = (int) $wpdb->insert_id;
			$error   = self::write( $id, $result['content'] );
			if ( '' !== $error ) {
				$wpdb->delete( Schema::table( 'link_history' ), array( 'id' => $history ) );
				$skipped[] = array( 'id' => $id, 'reason' => $error );
				continue;
			}
			// Hash of what was really stored (save filters may adjust it).
			$wpdb->update( Schema::table( 'link_history' ), array( 'after_hash' => md5( (string) get_post( $id )->post_content ) ), array( 'id' => $history ) );
			++$changed;
		}
		return array( 'batch' => $changed ? $batch : '', 'changed' => $changed, 'skipped' => $skipped );
	}

	private static function write( int $id, string $content ): string {
		wp_save_post_revision( $id );
		$result = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $content ) ), true );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		Queue::push( LinkIndex::JOB, 'post:' . $id, array( 'id' => $id ), 5 );
		return '';
	}

	public static function revert( string $batch ): array {
		global $wpdb;
		Schema::ensure();
		$table    = Schema::table( 'link_history' );
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE batch = %s AND reverted_at IS NULL ORDER BY id DESC", $batch ), ARRAY_A );
		$reverted = 0;
		$skipped  = array();
		foreach ( $rows as $row ) {
			$id   = (int) $row['post_id'];
			$post = get_post( $id );
			if ( ! $post || '' !== self::blocked( $post ) ) {
				$skipped[] = array( 'id' => $id, 'reason' => __( 'You cannot edit this content.', 'ux-studio' ) );
				continue;
			}
			if ( md5( (string) $post->post_content ) !== $row['after_hash'] ) {
				$skipped[] = array( 'id' => $id, 'reason' => __( 'Edited since the change, restore it from the revisions.', 'ux-studio' ) );
				continue;
			}
			$error = self::write( $id, (string) $row['content_before'] );
			if ( '' !== $error ) {
				$skipped[] = array( 'id' => $id, 'reason' => $error );
				continue;
			}
			$wpdb->update( $table, array( 'reverted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row['id'] ) );
			++$reverted;
		}
		return array( 'reverted' => $reverted, 'skipped' => $skipped );
	}

	public static function history(): array {
		global $wpdb;
		Schema::ensure();
		$table = Schema::table( 'link_history' );
		return (array) $wpdb->get_results( "SELECT batch, MIN(summary) AS summary, MIN(created_at) AS created_at, COUNT(*) AS posts, SUM(reverted_at IS NOT NULL) AS reverted FROM {$table} GROUP BY batch ORDER BY created_at DESC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Old history is dropped by the maintenance tool. */
	public static function purge( int $days = 90 ): void {
		global $wpdb;
		Schema::ensure();
		$table = Schema::table( 'link_history' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
