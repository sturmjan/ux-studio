<?php
/**
 * One place that tells every cache layer not to store a response.
 *
 * @package UxStudio
 */

namespace UxStudio\Core;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * A plain `Cache-Control: no-store` is not enough: LiteSpeed Cache (option "cache-rest") stores public GET REST
 * responses and ignores it, so a one-time or time-limited answer (a CAPTCHA challenge, a nonce) was served from the
 * cache for days. LiteSpeed needs its own header / hook, WP Rocket and others need DONOTCACHEPAGE.
 */
final class NoCache {

	public const CONTROL = 'no-store, no-cache, must-revalidate, max-age=0';

	/** Reason sent to LiteSpeed (shows in its debug log). */
	private const REASON = 'uxstudio no-cache';

	/**
	 * Mark the current request as not cacheable (constants and hooks of the cache plugins) and send the headers,
	 * if the output has not started yet. For code that prints its own response.
	 */
	public static function send(): void {
		self::flag();
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: ' . self::CONTROL );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
		}
	}

	/**
	 * Same for a REST response: the headers go on the response object, so they are sent with it.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return WP_REST_Response
	 */
	public static function response( WP_REST_Response $response ): WP_REST_Response {
		self::flag();
		$response->header( 'Cache-Control', self::CONTROL );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $response;
	}

	/**
	 * Hook `rest_post_dispatch`: everything under uxstudio/ is dynamic, so no cache may keep it, unless the
	 * route deliberately sent a public Cache-Control (open data, the consent catalogue).
	 *
	 * @param mixed           $result  Response.
	 * @param mixed           $server  REST server (unused).
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function filter_rest( $result, $server, $request ) {
		unset( $server );
		if ( ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( 0 !== strpos( ltrim( $request->get_route(), '/' ), 'uxstudio/' ) ) {
			return $result;
		}
		$headers = $result->get_headers();
		$control = '';
		foreach ( $headers as $name => $value ) {
			if ( 0 === strcasecmp( (string) $name, 'Cache-Control' ) ) {
				$control = strtolower( (string) $value );
			}
		}
		// A deliberate, public, time-limited cache (its own route says so) is left alone.
		if ( 'GET' === $request->get_method() && false !== strpos( $control, 'public' ) && false === strpos( $control, 'no-' ) ) {
			return $result;
		}
		return self::response( $result );
	}

	/** Constants and actions the cache plugins listen to. */
	private static function flag(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		// LiteSpeed Cache.
		do_action( 'litespeed_control_set_nocache', self::REASON );
	}
}
