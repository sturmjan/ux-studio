<?php
/**
 * Trash of redirect rules: a deleted rule moves to its own table and can be restored.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Trashed rules leave the rules table entirely, so no query of the engine, the audit, the export or the site
 * transfer can ever see them by mistake, and their source is free for a new rule.
 */
final class Trash {

	/** Days a trashed rule is kept. */
	public const KEEP_DAYS = 30;

	/** Table name. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_redirects_trash';
	}

	/** Table schema (dbDelta). */
	public static function schema(): string {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		return "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL,
			source VARCHAR(2000) NOT NULL DEFAULT '',
			data LONGTEXT NOT NULL,
			deleted_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY deleted_at (deleted_at)
		) {$charset};";
	}

	/**
	 * Move rules to the trash.
	 *
	 * @param array<int, mixed> $ids Rule ids.
	 * @return int Rules moved.
	 */
	public static function move( array $ids ): int {
		global $wpdb;
		$moved = array();
		foreach ( self::clean_ids( $ids ) as $id ) {
			$row = Repository::get( $id );
			if ( ! $row ) {
				continue;
			}
			$json = wp_json_encode( $row );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ok = false !== $json && false !== $wpdb->replace(
				self::table(),
				array(
					'id'         => $id,
					'source'     => (string) $row['source'],
					'data'       => $json,
					'deleted_at' => current_time( 'mysql' ),
				)
			);
			if ( $ok ) {
				$moved[] = $id;
			}
		}
		// Only what really landed in the trash is removed from the rules.
		return $moved ? Repository::delete( $moved ) : 0;
	}

	/**
	 * Bring rules back. A rule that was on is switched on again only when it still passes validation
	 * (no loop with the rules added meanwhile); otherwise it stays switched off.
	 *
	 * @param array<int, mixed> $ids Trashed rule ids.
	 * @return array{restored:int, errors:array<int, array{id:int, message:string}>}
	 */
	public static function restore( array $ids ): array {
		global $wpdb;
		$restored = 0;
		$errors   = array();
		foreach ( self::clean_ids( $ids ) as $id ) {
			$table = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$json = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$table} WHERE id = %d", $id ) );
			$row  = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( Repository::find_by_hash( (string) $row['source_hash'], (string) ( $row['cond_key'] ?? '' ) ) ) {
				$errors[] = array(
					'id'      => $id,
					'message' => __( 'Another redirect already handles this source. Delete it first.', 'ux-studio' ),
				);
				continue;
			}
			$was_on         = (bool) (int) ( $row['enabled'] ?? 0 );
			$row['enabled'] = 0;
			$row['live']    = Schedule::is_live( (string) ( $row['starts_at'] ?? '' ), (string) ( $row['ends_at'] ?? '' ), current_time( 'mysql' ) ) ? 1 : 0;
			if ( Repository::get( $id ) ) {
				unset( $row['id'] );
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			if ( false === $wpdb->insert( Repository::table(), $row ) ) {
				$errors[] = array(
					'id'      => $id,
					'message' => __( 'The redirect could not be restored.', 'ux-studio' ),
				);
				continue;
			}
			$new_id = isset( $row['id'] ) ? $id : (int) $wpdb->insert_id;
			$wpdb->delete( self::table(), array( 'id' => $id ) );
			// phpcs:enable
			++$restored;
			if ( $was_on ) {
				$result = Repository::save(
					array(
						'id'      => $new_id,
						'enabled' => true,
						'flatten' => false,
					)
				);
				if ( 'error' === $result['status'] ) {
					$errors[] = array(
						'id'      => $new_id,
						/* translators: %s: reason */
						'message' => sprintf( __( 'Restored, but left switched off: %s', 'ux-studio' ), (string) $result['errors'][0]['message'] ),
					);
				}
			}
		}
		if ( $restored ) {
			Repository::refresh_state();
			Schedule::plan();
		}
		return array(
			'restored' => $restored,
			'errors'   => $errors,
		);
	}

	/**
	 * Delete trashed rules for good.
	 *
	 * @param array<int, mixed>|null $ids Ids (null = empty the trash).
	 */
	public static function purge( ?array $ids = null ): int {
		global $wpdb;
		$table = self::table();
		if ( null === $ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->query( "DELETE FROM {$table}" );
		}
		$ids = self::clean_ids( $ids );
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$in})", ...$ids ) );
	}

	/**
	 * Trashed rules, newest first.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Offset.
	 * @return array{items:array<int, array<string, mixed>>, total:int}
	 */
	public static function list( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY deleted_at DESC, id DESC LIMIT %d OFFSET %d", max( 1, min( 500, $limit ) ), max( 0, $offset ) ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$rule    = (array) json_decode( (string) $row['data'], true );
			$items[] = array(
				'id'         => (int) $row['id'],
				'source'     => (string) $row['source'],
				'match_type' => (string) ( $rule['match_type'] ?? 'exact' ),
				'target'     => (string) ( $rule['target'] ?? '' ),
				'code'       => (int) ( $rule['code'] ?? 301 ),
				'group'      => (string) ( $rule['group_name'] ?? '' ),
				'hits'       => (int) ( $rule['hits'] ?? 0 ),
				'deleted_at' => (string) $row['deleted_at'],
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Positive, unique ids, at most BULK_MAX.
	 *
	 * @param array<int, mixed> $ids Raw ids.
	 * @return int[]
	 */
	private static function clean_ids( array $ids ): array {
		return array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) ) ), 0, Repository::BULK_MAX );
	}
}
