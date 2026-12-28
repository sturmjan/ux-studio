<?php
/**
 * Per-form statistics: views, started, submissions and the step people reach (PLAN.md 50.4).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

use UxStudio\Core\ClientIp;
use UxStudio\Core\Settings;
use UxStudio\Modules\BotThrottle\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Only daily totals are stored: (form, day, metric, step) => count. No cookies, no browser storage, no IP address,
 * no user agent and no field value ever reaches the table, so there is nothing to ask consent for.
 *
 * `view`, `start` and `step` come from the public beacon (the script of the form, so full page caching does not
 * matter and no nonce is involved). `submit` is counted by the server when a submission is accepted. Bots and
 * logged-in editors are left out of all of them.
 */
final class Stats {

	/** Events the public beacon may send; `submit` is server-side only. */
	public const BEACON_EVENTS = array( 'view', 'start', 'step' );

	/** A single counter never grows past this. */
	public const MAX_HITS = 1000000;

	/** How long daily rows are kept (days), filter `uxstudio_forms_stats_retention_days`. */
	public const RETENTION_DAYS = 400;

	/** Ranges the admin can ask for (days). */
	public const PERIODS = array( 7, 30, 90, 365 );

	private const BOT_PATTERN = '/(?<!cu)bot\b|(?<!cu)bot[\/;)-]|crawl|spider|slurp|headless|phantomjs|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitoring|facebookexternalhit|preview|curl\/|wget|python|go-http|java\/|okhttp|httpclient|axios|node-fetch/i';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_form_stats';
	}

	/** Called from Module::migrate(). */
	public static function migrate(): void {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				form_id BIGINT UNSIGNED NOT NULL,
				day DATE NOT NULL,
				metric VARCHAR(10) NOT NULL,
				step SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				hits INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (form_id,day,metric,step),
				KEY day (day)
			) {$charset};"
		);
	}

	/**
	 * Address the form's script reports to, '' when this rendering must not be counted: admin screens, REST renders
	 * (block editor and builder previews), post previews, the Customizer and the Elementor editor. Logged-in users
	 * are not decided here (the markup may be cached) but when the event arrives.
	 *
	 * @param array $form Full form array.
	 */
	public static function beacon_url( array $form ): string {
		$preview = ( is_admin() && ! wp_doing_ajax() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( function_exists( 'is_preview' ) && is_preview() )
			|| ( function_exists( 'is_customize_preview' ) && is_customize_preview() )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to count.
			|| isset( $_GET['elementor-preview'] )
			|| ( wp_doing_ajax() && current_user_can( 'edit_pages' ) );

		/**
		 * Whether this rendering of a form reports statistics.
		 *
		 * @param bool  $collect Default: false for previews.
		 * @param array $form    Full form array.
		 */
		$collect = (bool) apply_filters( 'uxstudio_forms_collect_stats', ! $preview, $form );

		return $collect ? esc_url_raw( rest_url( 'uxstudio/v1/forms/hit' ) ) : '';
	}

	/**
	 * Is the current request a visitor worth counting? False for bots, admins/editors and foreign or sandboxed pages
	 * (a sandboxed preview iframe sends `Origin: null`).
	 */
	public static function should_count(): bool {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( self::is_bot( $ua ) || ! self::origin_allowed() ) {
			return false;
		}
		// The beacon carries no nonce (cached HTML would hold an expired one), so REST treats everybody as logged
		// out. The login cookie alone is enough to leave editors out: the only effect is that nothing is counted.
		$user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $user_id > 0 && user_can( $user_id, 'edit_pages' ) ) {
			return false;
		}
		return ! current_user_can( 'edit_pages' );
	}

	public static function is_bot( string $user_agent ): bool {
		return '' === trim( $user_agent ) || 1 === preg_match( self::BOT_PATTERN, $user_agent );
	}

	private static function origin_allowed(): bool {
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( (string) $_SERVER['HTTP_ORIGIN'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === $origin ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false; // "null" (sandboxed iframe, file://) or garbage.
		}
		$own     = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$request = strtolower( (string) wp_parse_url( 'http://' . (string) ( $_SERVER['HTTP_HOST'] ?? '' ), PHP_URL_HOST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return $host === $own || $host === $request;
	}

	/**
	 * Burst guard of the public beacon (shared Bot Throttle infrastructure). When Bot Throttle is switched off the
	 * endpoint still has its own cap, keyed by a salted hash that lives for a minute and is not part of the statistics.
	 */
	public static function rate_limited(): bool {
		if ( (bool) ( new Settings( 'uxstudio_bot_throttle' ) )->get( 'enabled', true ) ) {
			return Guard::exceeded( 'forms_stats', 120, 60, 600 );
		}
		$key   = 'uxs_fstats_' . substr( hash( 'sha256', ClientIp::get( 'auto' ) . '|' . intdiv( time(), 60 ) . '|' . wp_salt() ), 0, 32 );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, MINUTE_IN_SECONDS );
		return $count > 120;
	}

	/**
	 * Step titles the way the public form splits them (see PublicRenderer::split_steps()): one entry for a
	 * single-step form.
	 *
	 * @param array $fields Form fields.
	 * @return array<int, string> Titles, '' where the step has none.
	 */
	public static function step_titles( array $fields ): array {
		$titles = array( '' );
		$filled = array( false );
		foreach ( $fields as $field ) {
			if ( 'step' === ( $field['type'] ?? '' ) ) {
				$titles[] = (string) ( $field['step_title'] ?? '' );
				$filled[] = false;
				continue;
			}
			$filled[ count( $filled ) - 1 ] = true;
		}
		if ( count( $titles ) > 1 && ! $filled[0] ) {
			array_shift( $titles );
		}
		return $titles;
	}

	/**
	 * Validates one beacon event against the form. Returns the step to store, or null when the event is not valid.
	 *
	 * @param mixed $event Raw event name.
	 * @param mixed $step  Raw step index (0 based; only used by `step`).
	 * @param array $form  Full form array.
	 */
	public static function valid_step( $event, $step, array $form ): ?int {
		if ( ! is_string( $event ) || ! in_array( $event, self::BEACON_EVENTS, true ) ) {
			return null;
		}
		if ( 'step' !== $event ) {
			return 0;
		}
		if ( ! is_int( $step ) && ! ( is_string( $step ) && ctype_digit( $step ) ) ) {
			return null;
		}
		$step = (int) $step;
		return $step >= 1 && $step < count( self::step_titles( (array) ( $form['fields'] ?? array() ) ) ) ? $step : null;
	}

	/** Atomic +1 of one daily counter. */
	public static function increment( int $form_id, string $metric, int $step = 0 ): void {
		global $wpdb;
		$table = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (form_id, day, metric, step, hits) VALUES (%d, %s, %s, %d, 1)
				ON DUPLICATE KEY UPDATE hits = LEAST(hits + 1, %d)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$form_id,
				current_time( 'Y-m-d' ),
				$metric,
				$step,
				self::MAX_HITS
			)
		);
	}

	/** One accepted submission (not a honeypot discard). */
	public static function record_submission( int $form_id ): void {
		if ( self::should_count() ) {
			self::increment( $form_id, 'submit' );
		}
	}

	/**
	 * Totals, daily series and the step funnel of one form.
	 *
	 * @param array $form Full form array.
	 * @param int   $days One of self::PERIODS.
	 * @return array{days:int,totals:array,daily:array,steps:array}
	 */
	public static function report( array $form, int $days ): array {
		global $wpdb;
		$days  = in_array( $days, self::PERIODS, true ) ? $days : 30;
		$today = current_time( 'Y-m-d' );
		$from  = gmdate( 'Y-m-d', strtotime( $today . ' UTC' ) - ( $days - 1 ) * DAY_IN_SECONDS );
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT day, metric, step, hits FROM {$table} WHERE form_id = %d AND day >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $form['id'],
				$from
			),
			ARRAY_A
		);

		return self::build_report( is_array( $rows ) ? $rows : array(), self::step_titles( (array) $form['fields'] ), $today, $days );
	}

	/**
	 * @param array  $rows   Rows { day, metric, step, hits }.
	 * @param array  $titles Result of step_titles().
	 * @param string $today  Y-m-d, the last day of the series.
	 * @return array{days:int,totals:array,daily:array,steps:array}
	 */
	public static function build_report( array $rows, array $titles, string $today, int $days ): array {
		$keys   = array(
			'view'   => 'views',
			'start'  => 'starts',
			'submit' => 'submissions',
		);
		$zero   = array(
			'views'       => 0,
			'starts'      => 0,
			'submissions' => 0,
		);
		$totals = $zero;
		$daily  = array();
		$end    = strtotime( $today . ' UTC' );
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$day           = gmdate( 'Y-m-d', $end - $i * DAY_IN_SECONDS );
			$daily[ $day ] = array( 'day' => $day ) + $zero;
		}

		$reached = array();
		foreach ( $rows as $row ) {
			$day = (string) $row['day'];
			if ( ! isset( $daily[ $day ] ) ) {
				continue;
			}
			$metric = (string) $row['metric'];
			$hits   = (int) $row['hits'];
			if ( isset( $keys[ $metric ] ) ) {
				$totals[ $keys[ $metric ] ]        += $hits;
				$daily[ $day ][ $keys[ $metric ] ] += $hits;
			} elseif ( 'step' === $metric ) {
				$reached[ (int) $row['step'] ] = ( $reached[ (int) $row['step'] ] ?? 0 ) + $hits;
			}
		}

		// The funnel only makes sense with more than one step. Step 1 is reached by everybody who started.
		$steps = array();
		if ( count( $titles ) > 1 ) {
			foreach ( $titles as $index => $title ) {
				$count = 0 === $index ? $totals['starts'] : ( $reached[ $index ] ?? 0 );
				$next  = $index === count( $titles ) - 1 ? $totals['submissions'] : ( $reached[ $index + 1 ] ?? 0 );
				$steps[] = array(
					'index'   => $index,
					'title'   => (string) $title,
					'reached' => $count,
					'dropped' => max( 0, $count - $next ),
				);
			}
		}

		return array(
			'days'   => $days,
			'totals' => $totals,
			'daily'  => array_values( $daily ),
			'steps'  => $steps,
		);
	}

	/** Daily cron (shares Retention::CRON_HOOK): drops rows older than the retention period. */
	public static function prune(): void {
		global $wpdb;
		$days  = max( 1, (int) apply_filters( 'uxstudio_forms_stats_retention_days', self::RETENTION_DAYS ) );
		$table = self::table();
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE day < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' UTC' ) - $days * DAY_IN_SECONDS )
			)
		);
	}

	public static function delete_for_form( int $form_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'form_id' => $form_id ), array( '%d' ) );
	}
}
