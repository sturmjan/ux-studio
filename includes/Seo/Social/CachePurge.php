<?php
/**
 * Empties the page cache of one address before networks are asked to fetch it.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Every call is guarded, so a cache that is not installed costs nothing. Other caches and CDNs hook the action
 * uxstudio_seo_purge_url( $url, $type, $id ).
 */
final class CachePurge {

	/** Caches without a per-address call were already emptied in this request. */
	private static bool $all_cleared = false;

	/**
	 * @param string $url  Page address.
	 * @param string $type post|term|user|home|archive.
	 * @param int    $id   Object id (0 when there is none).
	 * @return string[] Names of the caches that were told.
	 */
	public static function url( string $url, string $type = '', int $id = 0 ): array {
		$done = array();
		if ( '' === $url ) {
			return $done;
		}
		$post = 'post' === $type && $id > 0;

		if ( $post && function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $id );
		}
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_url' ) ) {
			do_action( 'litespeed_purge_url', $url );
			$done[] = 'LiteSpeed';
		}
		if ( $post && function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $id );
			$done[] = 'WP Rocket';
		} elseif ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( $url );
			$done[] = 'WP Rocket';
		}
		if ( function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
			$done[] = 'W3 Total Cache';
		}
		if ( function_exists( 'wpsc_delete_url_cache' ) ) {
			wpsc_delete_url_cache( $url );
			$done[] = 'WP Super Cache';
		}
		if ( $post && function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			wpfc_clear_post_cache_by_id( $id );
			$done[] = 'WP Fastest Cache';
		}
		if ( class_exists( 'Cache_Enabler' ) || has_action( 'cache_enabler_clear_page_cache_by_url' ) ) {
			do_action( 'cache_enabler_clear_page_cache_by_url', $url );
			$done[] = 'Cache Enabler';
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url );
			$done[] = 'SiteGround Optimizer';
		}
		if ( ! self::$all_cleared && ( defined( 'BREEZE_VERSION' ) || has_action( 'breeze_clear_all_cache' ) ) ) {
			self::$all_cleared = true;
			do_action( 'breeze_clear_all_cache' );
			$done[] = 'Breeze';
		}
		if ( $post && class_exists( '\CF\WordPress\Hooks' ) && method_exists( '\CF\WordPress\Hooks', 'purgeCacheByRelevantURLs' ) ) {
			try {
				( new \CF\WordPress\Hooks() )->purgeCacheByRelevantURLs( $id );
				$done[] = 'Cloudflare';
			} catch ( \Throwable $e ) {
				// A broken third party must not stop the refresh.
				error_log( 'UX1 Studio SEO, Cloudflare purge: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		do_action( 'uxstudio_seo_purge_url', $url, $type, $id );
		return $done;
	}
}
