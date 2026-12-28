<?php
/**
 * Scheduled activation and deactivation of rules.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * A rule with `starts_at` / `ends_at` (site time) carries a `live` flag that says whether its window is open.
 * Nothing is compared on a visitor's request: the engine only reads `live`. One single cron event is planned for
 * the next boundary; the daily cleanup re-applies as a safety net.
 */
final class Schedule {

	public const HOOK = 'uxstudio_redirects_schedule';

	/**
	 * A date from the form or an import ("2026-05-01", "2026-05-01T12:30", with seconds) as a MySQL datetime.
	 * Returns '' for an empty value and null for an unreadable one.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function parse( $value ): ?string {
		$value = trim( (string) $value );
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return '';
		}
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$h = (int) ( $m[4] ?? 0 );
		$i = (int) ( $m[5] ?? 0 );
		$s = (int) ( $m[6] ?? 0 );
		if ( $h > 23 || $i > 59 || $s > 59 ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $m[1], $m[2], $m[3], $h, $i, $s );
	}

	/**
	 * Whether the window is open at a moment.
	 *
	 * @param string $starts Start ('' = no start).
	 * @param string $ends   End ('' = no end).
	 * @param string $now    Moment (site time).
	 */
	public static function is_live( string $starts, string $ends, string $now ): bool {
		return ( '' === $starts || $starts <= $now ) && ( '' === $ends || $ends > $now );
	}

	/**
	 * State of a rule for the UI: none | scheduled | active | expired.
	 *
	 * @param string $starts Start.
	 * @param string $ends   End.
	 * @param string $now    Moment.
	 */
	public static function status( string $starts, string $ends, string $now ): string {
		if ( '' === $starts && '' === $ends ) {
			return 'none';
		}
		if ( '' !== $ends && $ends <= $now ) {
			return 'expired';
		}
		return '' !== $starts && $starts > $now ? 'scheduled' : 'active';
	}

	/**
	 * Cron: open and close windows, rebuild the engine state and plan the next run.
	 */
	public static function apply(): void {
		global $wpdb;
		$table = Repository::table();
		$now   = current_time( 'mysql' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$closed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET live = 0 WHERE live = 1 AND (starts_at > %s OR ends_at <= %s)", $now, $now ) );
		$opened = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET live = 1 WHERE live = 0 AND (starts_at IS NULL OR starts_at <= %s) AND (ends_at IS NULL OR ends_at > %s)", $now, $now ) );
		// phpcs:enable
		if ( $closed || $opened ) {
			Repository::refresh_state();
		}
		self::plan();
	}

	/**
	 * Plan one cron event at the next start or end.
	 */
	public static function plan(): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		global $wpdb;
		$table = Repository::table();
		$now   = current_time( 'mysql' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$starts = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(starts_at) FROM {$table} WHERE starts_at > %s", $now ) );
		$ends   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(ends_at) FROM {$table} WHERE ends_at > %s", $now ) );
		// phpcs:enable
		$next = array_filter( array( $starts, $ends ) );
		wp_clear_scheduled_hook( self::HOOK );
		if ( $next ) {
			$gmt = strtotime( get_gmt_from_date( min( $next ) ) . ' UTC' );
			if ( $gmt ) {
				wp_schedule_single_event( $gmt, self::HOOK );
			}
		}
	}

	/** Remove the planned event. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
