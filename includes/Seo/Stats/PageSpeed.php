<?php
/**
 * PageSpeed Insights: on demand and in rotation, with history.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Core\Security;
use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class PageSpeed {

	public const JOB        = 'stats_psi';
	public const SECRET     = 'uxstudio_secret_seo_psi';
	public const STRATEGIES = array( 'mobile', 'desktop' );

	private const ENDPOINT = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';
	private const KEEP     = 30;

	public static function register(): void {
		// One measurement takes up to a minute.
		Queue::handler( self::JOB, array( self::class, 'job' ), 1 );
	}

	public static function has_key(): bool {
		return '' !== Security::get_secret( self::SECRET );
	}

	public static function save_key( string $key ): void {
		$key = trim( $key );
		if ( '' === $key ) {
			delete_option( self::SECRET );
			return;
		}
		Security::store_secret( self::SECRET, substr( sanitize_text_field( $key ), 0, 200 ) );
	}

	/** @return array<string, mixed>|WP_Error Stored measurement. */
	public static function run( string $url, string $strategy ) {
		if ( ! in_array( $strategy, self::STRATEGIES, true ) ) {
			return new WP_Error( 'uxstudio_seo_bad_strategy', __( 'Unknown device type.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( ! Inspect::own_url( $url ) ) {
			return new WP_Error( 'uxstudio_seo_foreign_url', __( 'Only addresses of this site can be checked.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		// The key travels in a header, so that it can never show up in an error message with the address.
		$headers = array();
		$key     = Security::get_secret( self::SECRET );
		if ( '' !== $key ) {
			$headers['X-Goog-Api-Key'] = $key;
		}
		$response = wp_remote_get(
			self::ENDPOINT . '?' . http_build_query(
				array(
					'url'      => $url,
					'strategy' => strtoupper( $strategy ),
					'category' => 'PERFORMANCE',
				)
			),
			array(
				'timeout'             => 60,
				'headers'             => $headers,
				'limit_response_size' => 6 * 1024 * 1024,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 || ! isset( $data['lighthouseResult'] ) ) {
			$message = (string) ( $data['error']['message'] ?? '' );
			if ( '' !== $key ) {
				$message = str_replace( $key, '***', $message );
			}
			/* translators: 1: HTTP status, 2: message from Google. */
			return new WP_Error( 'uxstudio_seo_psi', sprintf( __( 'PageSpeed answered with status %1$d. %2$s', 'ux-studio' ), $code, substr( $message, 0, 200 ) ), array( 'status' => 502 ) );
		}
		$lh     = (array) $data['lighthouseResult'];
		$metric = static fn ( string $id ): float => (float) ( $lh['audits'][ $id ]['numericValue'] ?? 0 );
		$row    = array(
			'page_hash'   => md5( $url ),
			'url'         => $url,
			'strategy'    => $strategy,
			'score'       => (int) round( 100 * (float) ( $lh['categories']['performance']['score'] ?? 0 ) ),
			'lcp'         => (int) round( $metric( 'largest-contentful-paint' ) ),
			'cls'         => round( min( 999, $metric( 'cumulative-layout-shift' ) ), 3 ),
			'tbt'         => (int) round( $metric( 'total-blocking-time' ) ),
			'fcp'         => (int) round( $metric( 'first-contentful-paint' ) ),
			'speed_index' => (int) round( $metric( 'speed-index' ) ),
			'field'       => substr( sanitize_key( (string) ( $data['loadingExperience']['overall_category'] ?? '' ) ), 0, 12 ),
			'checked_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		Schema::ensure();
		global $wpdb;
		$table = Schema::table( 'stats_psi' );
		$wpdb->insert( $table, $row );
		// Keep the last measurements of each address and device.
		$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE page_hash = %s AND strategy = %s ORDER BY id DESC LIMIT %d, 1", $row['page_hash'], $strategy, self::KEEP ) );
		if ( $old ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE page_hash = %s AND strategy = %s AND id <= %d", $row['page_hash'], $strategy, $old ) );
		}
		return $row;
	}

	/** Queue the most visited pages that were not measured for a week. */
	public static function rotate(): void {
		$daily = max( 0, min( 50, (int) Config::get( 'stats.psi_daily', 0 ) ) );
		if ( ! $daily ) {
			return;
		}
		Schema::ensure();
		global $wpdb;
		$summary = Schema::table( 'stats_summary' );
		$terms   = Schema::table( 'stats_terms' );
		$psi     = Schema::table( 'stats_psi' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$urls = (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.value FROM {$summary} s JOIN {$terms} t ON t.hash = s.hash WHERE s.period = 28 AND s.kind = %s AND NOT EXISTS (SELECT 1 FROM {$psi} p WHERE p.page_hash = s.hash AND p.checked_at > %s) ORDER BY s.clicks DESC, s.impressions DESC LIMIT %d", 'page', gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 ), $daily ) );
		if ( ! $urls ) {
			$urls = array( home_url( '/' ) );
		}
		$delay = 0;
		foreach ( $urls as $url ) {
			foreach ( self::STRATEGIES as $strategy ) {
				Queue::push( self::JOB, $strategy . md5( $url ), array( 'url' => $url, 'strategy' => $strategy ), $delay );
				$delay += 90;
			}
		}
	}

	public static function job( array $payload ): bool {
		$result = self::run( (string) ( $payload['url'] ?? '' ), (string) ( $payload['strategy'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			State::error( 'pagespeed', $result->get_error_message() );
			return 'uxstudio_seo_foreign_url' === $result->get_error_code();
		}
		return true;
	}
}
