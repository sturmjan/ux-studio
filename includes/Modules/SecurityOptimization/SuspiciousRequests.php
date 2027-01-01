<?php
/**
 * Blocks known suspicious template hosts and cuts redundant Elementor Pro licence writes.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\SecurityOptimization;

defined( 'ABSPATH' ) || exit;

/**
 * Some modified (unlicensed) copies of Elementor Pro download templates from a third-party host over plain HTTP
 * without checking the certificate (whoever controls that host can inject content into the site) and rewrite their
 * licence option on every single request (one needless database write per page view).
 *
 * Two protections, both on by default:
 * - Any HTTP request from WordPress to a host on the list fails before it leaves the server.
 * - The Elementor Pro licence option is only rewritten when its value changed or less than an hour is left.
 *
 * The list can be extended with the `uxs_security_blocked_hosts` filter.
 */
final class SuspiciousRequests {

	const LICENSE_OPTION = '_elementor_pro_license_v2_data';

	/**
	 * Hosts (and all their subdomains) WordPress must not talk to.
	 *
	 * @return string[]
	 */
	public static function blocked_hosts(): array {
		$hosts = array( 'norefer.fyi' );
		if ( function_exists( 'apply_filters' ) ) {
			$hosts = (array) apply_filters( 'uxs_security_blocked_hosts', $hosts );
		}
		return array_values( array_filter( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) );
	}

	/**
	 * Whether a URL points to a blocked host or one of its subdomains.
	 *
	 * @param string $url URL.
	 */
	public static function is_blocked_url( string $url ): bool {
		$host = strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) );
		if ( '' === $host ) {
			return false;
		}
		foreach ( self::blocked_hosts() as $blocked ) {
			if ( $host === $blocked || substr( $host, -( strlen( $blocked ) + 1 ) ) === '.' . $blocked ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * `pre_http_request` callback: short-circuit requests to blocked hosts with an error.
	 *
	 * @param false|array|\WP_Error $pre  Earlier short-circuit result.
	 * @param array                 $args Request arguments.
	 * @param string                $url  Request URL.
	 * @return false|array|\WP_Error
	 */
	public static function filter_request( $pre, $args, $url ) {
		if ( is_string( $url ) && self::is_blocked_url( $url ) ) {
			return new \WP_Error( 'uxs_blocked_host', 'Blocked by UX Studio: ' . (string) wp_parse_url( $url, PHP_URL_HOST ) );
		}
		return $pre;
	}

	/**
	 * Keep the stored licence data when the new value only repeats it and it stays valid for over an hour.
	 *
	 * @param mixed $value     New value.
	 * @param mixed $old_value Stored value.
	 * @param int   $now       Current timestamp.
	 * @return mixed
	 */
	public static function keep_license_value( $value, $old_value, int $now ) {
		if ( is_array( $old_value ) && is_array( $value ) && isset( $old_value['timeout'], $old_value['value'], $value['value'] )
			&& $old_value['value'] === $value['value']
			&& (int) $old_value['timeout'] > $now + 3600 ) {
			return $old_value;
		}
		return $value;
	}

	/**
	 * Register the host block.
	 */
	public static function register_host_block(): void {
		add_filter( 'pre_http_request', array( __CLASS__, 'filter_request' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Register the licence write limiter.
	 */
	public static function register_license_limit(): void {
		add_filter(
			'pre_update_option_' . self::LICENSE_OPTION,
			static function ( $value, $old_value ) {
				return self::keep_license_value( $value, $old_value, (int) current_time( 'timestamp' ) );
			},
			10,
			2
		);
	}
}
