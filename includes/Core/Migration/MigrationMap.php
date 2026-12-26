<?php
/**
 * Mapping table `uxstudio_migration_map`: what in the source ended up where in UX1 Studio.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

use UxStudio\Core\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Unique on (source_plugin, source_key, target_type), so a re-run updates the same
 * row instead of adding a second one - the basis of idempotent migrations with data
 * (F3: redirects, snippets, folders ...). Settings-only sources record
 * `setting` rows (target_id = `<option>:<key>`), which also tells the admin what a
 * run touched.
 */
final class MigrationMap {

	public const MODULE  = 'core-migration';
	public const VERSION = 1;

	/** Full table name. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_migration_map';
	}

	/**
	 * Create the table when missing (cheap on repeat calls, see DB::ensure_module_tables).
	 */
	public static function ensure_table(): void {
		DB::ensure_module_tables(
			self::MODULE,
			self::VERSION,
			static function (): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				$table   = self::table();
				dbDelta(
					"CREATE TABLE {$table} (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						source_plugin VARCHAR(64) NOT NULL,
						source_key VARCHAR(191) NOT NULL,
						target_type VARCHAR(32) NOT NULL,
						target_id VARCHAR(191) NOT NULL DEFAULT '',
						run_id VARCHAR(32) NOT NULL DEFAULT '',
						created_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						UNIQUE KEY source_map (source_plugin, source_key, target_type),
						KEY run_id (run_id)
					) {$charset};"
				);
			}
		);
	}

	/**
	 * Record (or update) one mapping.
	 *
	 * @param string $source_plugin Plugin slug.
	 * @param string $source_key    Identifier of the source object.
	 * @param string $target_type   `setting`, later `redirect`, `snippet`, ...
	 * @param string $target_id     Identifier in UX1 Studio.
	 * @param string $run_id        Run that wrote it.
	 */
	public static function put( string $source_plugin, string $source_key, string $target_type, string $target_id, string $run_id ): void {
		global $wpdb;
		self::ensure_table();
		// REPLACE honours the unique key, so a repeated run overwrites instead of duplicating.
		$wpdb->replace(
			self::table(),
			array(
				'source_plugin' => substr( $source_plugin, 0, 64 ),
				'source_key'    => substr( $source_key, 0, 191 ),
				'target_type'   => substr( $target_type, 0, 32 ),
				'target_id'     => substr( $target_id, 0, 191 ),
				'run_id'        => substr( $run_id, 0, 32 ),
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Record many mappings at once (one REPLACE per 500 rows).
	 *
	 * @param string                                        $source_plugin Plugin slug.
	 * @param array<int, array{0:string,1:string,2:string}> $rows          Source key, target type, target id.
	 * @param string                                        $run_id        Run that writes them.
	 * @return bool False when a query failed.
	 */
	public static function put_many( string $source_plugin, array $rows, string $run_id ): bool {
		global $wpdb;
		self::ensure_table();
		$table = self::table();
		$now   = current_time( 'mysql' );
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $row ) {
				array_push( $values, substr( $source_plugin, 0, 64 ), substr( $row[0], 0, 191 ), substr( $row[1], 0, 32 ), substr( $row[2], 0, 191 ), substr( $run_id, 0, 32 ), $now );
			}
			$holes = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s, %s, %s, %s)' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one placeholder group per row.
			if ( false === $wpdb->query( $wpdb->prepare( "REPLACE INTO {$table} (source_plugin, source_key, target_type, target_id, run_id, created_at) VALUES {$holes}", $values ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Number of rows of a run.
	 *
	 * @param string $run_id Run id.
	 */
	public static function count_of_run( string $run_id ): int {
		global $wpdb;
		self::ensure_table();
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE run_id = %s", substr( $run_id, 0, 32 ) ) );
	}

	/**
	 * The newest rows of a run (a chunked rollback removes them one chunk after another).
	 *
	 * @param string $run_id Run id.
	 * @param int    $limit  Max rows.
	 * @return array<int, array{id:string,source_plugin:string,source_key:string,target_type:string,target_id:string}>
	 */
	public static function chunk_of_run( string $run_id, int $limit ): array {
		global $wpdb;
		self::ensure_table();
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_plugin, source_key, target_type, target_id FROM {$table} WHERE run_id = %s ORDER BY id DESC LIMIT %d", substr( $run_id, 0, 32 ), $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete rows by id.
	 *
	 * @param int[] $ids Row ids.
	 * @return bool False when the query failed.
	 */
	public static function delete_ids( array $ids ): bool {
		global $wpdb;
		$list = implode( ',', array_map( 'intval', $ids ) );
		if ( '' === $list ) {
			return true;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, integer list.
		return false !== $wpdb->query( "DELETE FROM {$table} WHERE id IN ({$list})" );
	}

	/**
	 * Target of an earlier mapping, or null.
	 *
	 * @param string $source_plugin Plugin slug.
	 * @param string $source_key    Source object id.
	 * @param string $target_type   Target type.
	 */
	public static function get( string $source_plugin, string $source_key, string $target_type ): ?string {
		global $wpdb;
		self::ensure_table();
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT target_id FROM {$table} WHERE source_plugin = %s AND source_key = %s AND target_type = %s", $source_plugin, $source_key, $target_type ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Rows a run wrote (the rollback walks them to undo objects that live in core tables).
	 *
	 * @param string $run_id Run id.
	 * @return array<int, array{source_plugin:string,source_key:string,target_type:string,target_id:string}>
	 */
	public static function rows_of_run( string $run_id ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}
		self::ensure_table();
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source_plugin, source_key, target_type, target_id FROM {$table} WHERE run_id = %s ORDER BY id DESC", substr( $run_id, 0, 32 ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Forget the rows a run wrote (after its rollback they would describe data that is gone).
	 *
	 * @param string $run_id Run id.
	 */
	public static function delete_run( string $run_id ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		self::ensure_table();
		$wpdb->delete( self::table(), array( 'run_id' => substr( $run_id, 0, 32 ) ), array( '%s' ) );
	}
}
