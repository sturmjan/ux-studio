<?php
/**
 * How much the CSP audit collects: who sends, when it sleeps, what is turned away early.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\SecurityOptimization;

defined( 'ABSPATH' ) || exit;

final class CspCollection {

	/** Days of a new audit with every visitor collecting; also the quiet time before it goes to sleep. */
	public const LEARNING_DAYS = 7;

	/** Percent of visitors collecting once the learning days are over (the setting can only lower it). */
	private const LATER_RATE = 10;

	/** How long a plugin or theme update keeps a sleeping audit awake. */
	private const WAKE_SECONDS = 2 * 86400;

	/**
	 * Percent of visitors whose browser sends what it found.
	 *
	 * @param string $mode    Active CSP mode.
	 * @param int    $setting `csp_sample_rate` setting.
	 * @param int    $since   Start of the mode period.
	 * @param int    $now     Current time.
	 */
	public static function rate( string $mode, int $setting, int $since, int $now ): int {
		$setting = max( 0, min( 100, $setting ) );
		if ( 'audit' !== $mode || $now - $since < self::LEARNING_DAYS * 86400 ) {
			return $setting;
		}
		return min( $setting, self::LATER_RATE );
	}

	/**
	 * Is the audit asleep (and not just woken by an update)? The collector then only works one day a week.
	 *
	 * @param array{asleep:int,woke_at:int} $state CSP state.
	 * @param int                           $now   Current time.
	 */
	public static function dozing( array $state, int $now ): bool {
		return ! empty( $state['asleep'] ) && $now - (int) $state['woke_at'] >= self::WAKE_SECONDS;
	}

	/**
	 * Has the audit found nothing new for long enough?
	 *
	 * @param int $since  Start of the mode period.
	 * @param int $newest When the newest source was first seen (0 = none).
	 * @param int $now    Current time.
	 */
	public static function quiet( int $since, int $newest, int $now ): bool {
		return $now - max( $since, $newest ) >= self::LEARNING_DAYS * 86400;
	}

	/**
	 * A report the browser sends on its own (no `c` flag) is only wanted in Enforce mode. Everything else comes
	 * from a page or a tab that still carries an old header, and is not worth loading WordPress for.
	 *
	 * @param string $request_uri Raw REQUEST_URI.
	 * @param bool   $collected   The request carries the collector flag.
	 * @param string $mode        Active CSP mode.
	 */
	public static function turn_away( string $request_uri, bool $collected, string $mode ): bool {
		if ( ! str_contains( rawurldecode( $request_uri ), 'uxstudio/v1/security-optimization/csp-report' ) ) {
			return false;
		}
		return 'off' === $mode || ( 'enforce' !== $mode && ! $collected );
	}

	/**
	 * Answer unwanted reports while the plugin file loads - before the theme, other plugins and the REST server.
	 */
	public static function gate(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! str_contains( $uri, 'csp-report' ) ) {
			return;
		}
		$settings = (array) get_option( 'uxstudio_security_optimization', array() );
		if ( self::turn_away( $uri, isset( $_GET['c'] ), (string) ( $settings['csp_mode'] ?? 'off' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			status_header( 204 );
			exit;
		}
	}
}
