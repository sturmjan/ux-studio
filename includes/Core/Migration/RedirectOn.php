<?php
/**
 * Which redirect rules created by a migration were already turned on by a switch.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

use UxStudio\Modules\Redirects\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * A rule a migration created switched off waits for a switch. A later run that finds it has to list it for its own
 * switch too, otherwise switching that later run turns the old plugin off and leaves the rule off (404).
 *
 * Decision: a rule that a switch already turned on once and that is off now was turned off by a person, so no later
 * run turns it on again. Only a rule that was never turned on still waits. The mark lives in the mapping table and
 * carries the rule's `created_at`, because an id can be used again after a table was restored from a snapshot.
 * Undoing a switch removes the marks of the rules it turns off.
 */
final class RedirectOn {

	private const PLUGIN = 'uxstudio-redirects';
	private const TYPE   = 'redirect_on';

	/**
	 * Is this rule still waiting for its first switch?
	 *
	 * @param array<string, mixed>|null $rule Rule row.
	 */
	public static function waiting( ?array $rule ): bool {
		return $rule && empty( $rule['enabled'] )
			&& MigrationMap::get( self::PLUGIN, 'rule:' . (int) $rule['id'], self::TYPE ) !== (string) ( $rule['created_at'] ?? '' );
	}

	/**
	 * Remember that a switch turned these rules on.
	 *
	 * @param int[] $ids Rule ids.
	 */
	public static function mark( array $ids ): void {
		foreach ( self::rules( $ids ) as $rule ) {
			MigrationMap::put( self::PLUGIN, 'rule:' . (int) $rule['id'], self::TYPE, (string) ( $rule['created_at'] ?? '' ), '' );
		}
	}

	/**
	 * Forget the marks (the switch that turned the rules on was undone).
	 *
	 * @param int[] $ids Rule ids.
	 */
	public static function forget( array $ids ): void {
		foreach ( $ids as $id ) {
			MigrationMap::delete( self::PLUGIN, 'rule:' . (int) $id, self::TYPE );
		}
	}

	/**
	 * Ids among the given ones that are switched on right now.
	 *
	 * @param int[] $ids Rule ids.
	 * @return int[]
	 */
	public static function enabled_of( array $ids ): array {
		$on = array_filter( self::rules( $ids ), static fn( array $rule ): bool => ! empty( $rule['enabled'] ) );
		return array_values( array_map( static fn( array $rule ): int => (int) $rule['id'], $on ) );
	}

	/**
	 * Rebuild the engine snapshot after rules or the stored snapshot were changed behind the module's back
	 * (rollback). A restored old snapshot would make the engine ignore rules added since the run.
	 */
	public static function refresh_engine(): void {
		global $wpdb;
		if ( ! class_exists( Repository::class ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return;
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Repository::table() ) ) ) { // phpcs:ignore WordPress.DB
			Repository::refresh_state();
		}
	}

	/**
	 * @param int[] $ids Rule ids.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rules( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$table = Repository::table();
		$in    = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, integer list.
		return (array) $wpdb->get_results( "SELECT id, enabled, created_at FROM {$table} WHERE id IN ({$in})", ARRAY_A );
	}
}
