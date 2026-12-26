<?php
/**
 * Bulk actions over several rules.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class Actions {

	public const ACTIONS = array( 'enable', 'disable', 'trash', 'restore', 'delete', 'set_group', 'reset_hits' );

	/**
	 * Apply one action to a list of rule ids. "restore" and "delete" with `trashed` work on the trash.
	 *
	 * @param string               $action One of ACTIONS.
	 * @param array<int, mixed>    $ids    Rule ids.
	 * @param array<string, mixed> $args   group (set_group), trashed (delete).
	 * @return array{action:string, done:int, errors:array<int, array{id:int, message:string}>}
	 */
	public static function run( string $action, array $ids, array $args = array() ): array {
		$ids    = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) ) ), 0, Repository::BULK_MAX );
		$done   = 0;
		$errors = array();
		if ( $ids ) {
			switch ( $action ) {
				case 'trash':
					$done = Trash::move( $ids );
					break;
				case 'restore':
					$result = Trash::restore( $ids );
					$done   = $result['restored'];
					$errors = $result['errors'];
					break;
				case 'delete':
					$done = ! empty( $args['trashed'] ) ? Trash::purge( $ids ) : Repository::delete( $ids );
					break;
				case 'reset_hits':
					$done = Repository::reset_hits( $ids );
					break;
				case 'enable':
					// Through save(): switching a rule on must pass the loop checks again.
					foreach ( $ids as $id ) {
						$result = Repository::save(
							array(
								'id'      => $id,
								'enabled' => true,
								'flatten' => false,
							)
						);
						if ( 'error' === $result['status'] ) {
							$errors[] = array(
								'id'      => $id,
								'message' => (string) $result['errors'][0]['message'],
							);
						} else {
							++$done;
						}
					}
					break;
				case 'disable':
				case 'set_group':
					$done = self::update_column( $ids, $action, $args );
					break;
			}
		}
		return array(
			'action' => $action,
			'done'   => $done,
			'errors' => $errors,
		);
	}

	/**
	 * Direct update of a column that cannot make a rule invalid.
	 *
	 * @param int[]                $ids    Ids.
	 * @param string               $action disable|set_group.
	 * @param array<string, mixed> $args   group.
	 */
	private static function update_column( array $ids, string $action, array $args ): int {
		global $wpdb;
		$table = Repository::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$set   = 'disable' === $action ? 'enabled = %d' : 'group_name = %s';
		$value = 'disable' === $action ? 0 : mb_substr( trim( sanitize_text_field( (string) ( $args['group'] ?? '' ) ) ), 0, 100 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$done = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set}, updated_at = %s WHERE id IN ({$in})", $value, current_time( 'mysql' ), ...$ids ) );
		if ( 'disable' === $action ) {
			Repository::refresh_state();
		}
		return $done;
	}

	/**
	 * Groups in use with their rule counts.
	 *
	 * @return array<int, array{name:string, count:int}>
	 */
	public static function groups(): array {
		global $wpdb;
		$table = Repository::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT group_name AS name, COUNT(*) AS total FROM {$table} WHERE group_name <> '' GROUP BY group_name ORDER BY group_name ASC LIMIT 500", ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'name'  => (string) $row['name'],
				'count' => (int) $row['total'],
			);
		}
		return $out;
	}
}
