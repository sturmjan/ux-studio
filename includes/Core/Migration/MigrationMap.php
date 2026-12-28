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
	public const VERSION = 2;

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
						after_hash CHAR(32) NULL,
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
	 * Delete one mapping.
	 *
	 * @param string $source_plugin Plugin slug.
	 * @param string $source_key    Source object id.
	 * @param string $target_type   Target type.
	 */
	public static function delete( string $source_plugin, string $source_key, string $target_type ): void {
		global $wpdb;
		self::ensure_table();
		$wpdb->delete(
			self::table(),
			array(
				'source_plugin' => $source_plugin,
				'source_key'    => $source_key,
				'target_type'   => $target_type,
			),
			array( '%s', '%s', '%s' )
		);
	}

	/** Meta key of the SEO data whose later edits a rollback would lose. */
	private const SEO_KEY = '_uxstudio_seo';

	/**
	 * Remember how the SEO data of the run's objects looks now (one UPDATE per object type, nothing is loaded).
	 *
	 * @param string $run_id Run id.
	 */
	public static function seal_objects( string $run_id ): void {
		global $wpdb;
		if ( ! isset( $wpdb->postmeta ) ) {
			return;
		}
		self::ensure_table();
		$table = self::table();
		foreach ( self::object_sets( $run_id ) as $set ) {
			// phpcs:ignore WordPress.DB, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed tables and columns, prepared values.
			$wpdb->query( "UPDATE {$table} SET after_hash = {$set['now']} WHERE {$set['where']}" );
		}
	}

	/**
	 * Objects whose SEO data a rollback of the run would overwrite or delete although it changed after the run.
	 *
	 * @param string $run_id Run id.
	 * @return array{changed:int,unknown:int} `unknown`: no fingerprint was stored (the run never finished).
	 */
	public static function changed_objects( string $run_id ): array {
		global $wpdb;
		$out = array(
			'changed' => 0,
			'unknown' => 0,
		);
		if ( ! isset( $wpdb->postmeta ) ) {
			return $out;
		}
		self::ensure_table();
		$table = self::table();
		foreach ( self::object_sets( $run_id ) as $set ) {
			$wpdb->last_error = '';
			// phpcs:disable WordPress.DB, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed tables and columns, prepared values.
			$out['unknown'] += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$set['where']} AND after_hash IS NULL" );
			$out['changed'] += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$set['where']} AND after_hash IS NOT NULL AND after_hash <> {$set['now']}" );
			// phpcs:enable
			if ( '' !== (string) $wpdb->last_error ) {
				// A check that failed must not read as "nothing changed".
				++$out['unknown'];
			}
		}
		return $out;
	}

	/**
	 * The mapping rows of a run that stand for the SEO data of an object, per object type: the condition that picks
	 * them and the SQL of the current fingerprint of the object ('' when it has no data).
	 *
	 * @param string $run_id Run id.
	 * @return array<int, array{where:string,now:string}>
	 */
	private static function object_sets( string $run_id ): array {
		global $wpdb;
		$table = self::table();
		$out   = array();
		foreach ( array( 'post' => array( $wpdb->postmeta, 'post_id', 'meta_id' ), 'term' => array( $wpdb->termmeta, 'term_id', 'meta_id' ), 'user' => array( $wpdb->usermeta, 'user_id', 'umeta_id' ) ) as $type => $spec ) {
			list( $meta, $column, $order ) = $spec;
			// A created row is "id|key", a merged one "type|id|run".
			$rows = array(
				array( "SUBSTRING_INDEX({$table}.target_id, '|', 1)", $type . 'meta', '%' . $wpdb->esc_like( '|' . self::SEO_KEY ) ),
				array( "SUBSTRING_INDEX(SUBSTRING_INDEX({$table}.target_id, '|', 2), '|', -1)", 'seorestore', $wpdb->esc_like( $type . '|' ) . '%' ),
			);
			foreach ( $rows as $row ) {
				list( $object, $target_type, $like ) = $row;
				$out[] = array(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'where' => $wpdb->prepare( 'run_id = %s AND target_type = %s AND target_id LIKE %s', substr( $run_id, 0, 32 ), $target_type, $like ),
					'now'   => "COALESCE((SELECT MD5(m.meta_value) FROM {$meta} m WHERE m.{$column} = CAST({$object} AS UNSIGNED) AND m.meta_key = '" . self::SEO_KEY . "' ORDER BY m.{$order} LIMIT 1), '')",
				);
			}
		}
		return $out;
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
