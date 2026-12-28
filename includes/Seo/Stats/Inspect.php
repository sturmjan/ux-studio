<?php
/**
 * URL Inspection: on demand and in a slow rotation within a daily quota.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Seo\Config;
use UxStudio\Seo\Index;
use UxStudio\Seo\Queue;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Inspect {

	public const JOB = 'stats_inspect';

	/** Google allows 2000 per property and day. */
	private const HARD_LIMIT = 2000;
	private const AGAIN_DAYS = 14;

	public static function register(): void {
		Queue::handler( self::JOB, array( self::class, 'job' ), 10 );
	}

	public static function limit(): int {
		return max( 0, min( self::HARD_LIMIT, (int) Config::get( 'stats.inspect_daily', 50 ) ) );
	}

	public static function used(): int {
		$quota = (array) State::get( 'quota', array() );
		return ( $quota['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (int) ( $quota['used'] ?? 0 ) : 0;
	}

	private static function count_one(): void {
		State::set(
			'quota',
			array(
				'day'  => gmdate( 'Y-m-d' ),
				'used' => self::used() + 1,
			)
		);
	}

	/**
	 * Is the address a page of this site (same host, www ignored)?
	 */
	public static function own_url( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = static fn ( string $u ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
		return in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $host( $url ) && $host( $url ) === $host( home_url( '/' ) );
	}

	/** @return array<string, mixed>|WP_Error Stored row. */
	public static function check( string $url ) {
		if ( ! Google::ready() ) {
			return new WP_Error( 'uxstudio_seo_not_connected', __( 'Connect Search Console first.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		if ( ! self::own_url( $url ) ) {
			return new WP_Error( 'uxstudio_seo_foreign_url', __( 'Only addresses of this site can be checked.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( self::used() >= self::HARD_LIMIT ) {
			return new WP_Error( 'uxstudio_seo_quota', __( 'The daily quota of URL Inspection is used up.', 'ux-studio' ), array( 'status' => 429 ) );
		}
		self::count_one();
		$response = Google::inspect( $url );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$r       = (array) ( $response['inspectionResult']['indexStatusResult'] ?? array() );
		$text    = static fn ( string $key, int $max ): string => mb_substr( sanitize_text_field( (string) ( $r[ $key ] ?? '' ) ), 0, $max );
		$crawled = strtotime( (string) ( $r['lastCrawlTime'] ?? '' ) );
		$row     = array(
			'page_hash'        => md5( $url ),
			'url'              => $url,
			'verdict'          => $text( 'verdict', 24 ),
			'coverage'         => $text( 'coverageState', 191 ),
			'robots'           => $text( 'robotsTxtState', 40 ),
			'indexing'         => $text( 'indexingState', 40 ),
			'fetch_state'      => $text( 'pageFetchState', 40 ),
			'google_canonical' => esc_url_raw( (string) ( $r['googleCanonical'] ?? '' ) ),
			'crawled_at'       => $crawled ? gmdate( 'Y-m-d H:i:s', $crawled ) : null,
			'checked_at'       => gmdate( 'Y-m-d H:i:s' ),
		);
		Schema::ensure();
		global $wpdb;
		$wpdb->replace( Schema::table( 'stats_inspect' ), $row );
		return $row;
	}

	/** Fill the queue with the addresses that wait the longest, up to the rest of today's quota. */
	public static function rotate(): void {
		$limit = min( 200, self::limit() - self::used() );
		if ( $limit <= 0 || ! Google::ready() ) {
			return;
		}
		Schema::ensure();
		Index::ensure();
		global $wpdb;
		$summary = Schema::table( 'stats_summary' );
		$terms   = Schema::table( 'stats_terms' );
		$inspect = Schema::table( 'stats_inspect' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$urls = (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.value FROM {$summary} s JOIN {$terms} t ON t.hash = s.hash LEFT JOIN {$inspect} i ON i.page_hash = s.hash WHERE s.period = 28 AND s.kind = %s AND (i.checked_at IS NULL OR i.checked_at < %s) ORDER BY i.checked_at IS NOT NULL, i.checked_at, s.impressions DESC LIMIT %d", 'page', gmdate( 'Y-m-d H:i:s', time() - self::AGAIN_DAYS * 86400 ), (int) ceil( $limit / 2 ) ) );

		// The other half: published content Google may not show at all, taken in turns.
		$cursor = (int) State::get( 'inspect_cursor', 0 );
		$index  = $wpdb->prefix . 'uxstudio_seo_index';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM {$index} WHERE object_type = %s AND noindex = 0 AND object_id > %d ORDER BY object_id LIMIT %d", 'post', $cursor, $limit - count( $urls ) ) ) );
		State::set( 'inspect_cursor', $ids ? end( $ids ) : 0 );
		foreach ( $ids as $id ) {
			$url = get_permalink( $id );
			if ( $url ) {
				$urls[] = $url;
			}
		}
		foreach ( array_unique( $urls ) as $url ) {
			Queue::push( self::JOB, md5( $url ), array( 'url' => $url ) );
		}
	}

	public static function job( array $payload ): bool {
		if ( self::used() >= self::limit() ) {
			return true;
		}
		$result = self::check( (string) ( $payload['url'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			State::error( 'inspection', $result->get_error_message() );
			// A foreign or unconnected address will not get better with another attempt.
			return 'uxstudio_seo_google' !== $result->get_error_code();
		}
		return true;
	}
}
