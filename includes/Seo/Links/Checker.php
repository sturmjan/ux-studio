<?php
/**
 * Broken link checker: background only, HEAD then GET, throttled per host, behind PinnedHttp.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Core\PinnedHttp;
use UxStudio\Modules\LinkManager\LinkRules;
use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;

defined( 'ABSPATH' ) || exit;

final class Checker {

	public const JOB = 'links_check';

	/** No site address, no e-mail: nothing personal in the user agent. */
	public const USER_AGENT = 'Mozilla/5.0 (compatible; UX1Studio-LinkChecker/1.0)';

	private const PER_RUN = 10;
	private const BUDGET  = 12;

	/** @var array<string, float> Last request per host in this process. */
	private static array $last = array();

	/** May the host be asked now? Remembers the request. */
	public static function throttle( string $host, float $now, float $delay ): bool {
		$key  = 'uxstudio_seo_host_' . md5( $host );
		$last = self::$last[ $host ] ?? (float) get_transient( $key );
		if ( $last > 0 && $now - $last < $delay ) {
			return false;
		}
		self::$last[ $host ] = $now;
		set_transient( $key, $now, (int) ceil( $delay ) + 1 );
		return true;
	}

	public static function reset_throttle(): void {
		self::$last = array();
	}

	/**
	 * Ask one address. HEAD first; anything but a success is confirmed with a small GET.
	 *
	 * @return array{outcome:string,code:int,error:string} outcome: ok|broken|restricted|later|skipped.
	 */
	public static function probe( string $url ): array {
		$port = (int) parse_url( $url, PHP_URL_PORT );
		if ( '' === Url::normalize( $url, $url ) || ( $port && ! in_array( $port, array( 80, 443, 8080, 8443 ), true ) ) ) {
			return array( 'outcome' => 'skipped', 'code' => 0, 'error' => 'address not allowed' );
		}
		$args = array(
			'timeout'             => 6,
			'user-agent'          => self::USER_AGENT,
			'limit_response_size' => 2048,
			'reject_unsafe_urls'  => true,
		);
		$ip_ok  = array( PinnedHttp::class, 'is_public_ip' );
		$result = self::judge( PinnedHttp::request( 'HEAD', $url, $args, $ip_ok ) );
		if ( 'ok' === $result['outcome'] || 'skipped' === $result['outcome'] || 'later' === $result['outcome'] ) {
			return $result;
		}
		return self::judge( PinnedHttp::request( 'GET', $url, $args, $ip_ok ) );
	}

	/**
	 * @param array|\WP_Error $response Response.
	 */
	public static function judge( $response ): array {
		if ( is_wp_error( $response ) ) {
			$code = (string) $response->get_error_code();
			return array(
				'outcome' => in_array( $code, array( 'uxstudio_pinned_blocked', 'uxstudio_pinned_scheme' ), true ) ? 'skipped' : 'broken',
				'code'    => 0,
				'error'   => mb_substr( $response->get_error_message(), 0, 191 ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 400 ) {
			$outcome = 'ok';
		} elseif ( 429 === $code || 503 === $code && wp_remote_retrieve_header( $response, 'retry-after' ) ) {
			$outcome = 'later';
		} elseif ( in_array( $code, array( 401, 403, 405, 406, 407, 451, 999 ), true ) ) {
			$outcome = 'restricted';
		} else {
			$outcome = 'broken';
		}
		return array( 'outcome' => $outcome, 'code' => $code, 'error' => '' );
	}

	/**
	 * A failure is reported only after it repeats.
	 *
	 * @return array{state:string,failures:int,wait:int} wait: seconds until the next check.
	 */
	public static function next_state( int $failures, string $outcome, int $threshold = 2, int $interval_days = 14 ): array {
		$interval = max( 1, $interval_days ) * 86400;
		if ( 'broken' === $outcome ) {
			$failures = min( 200, $failures + 1 );
			$broken   = $failures >= max( 1, $threshold );
			return array( 'state' => $broken ? 'broken' : 'suspect', 'failures' => $failures, 'wait' => $broken ? 3 * 86400 : 6 * 3600 );
		}
		if ( 'later' === $outcome ) {
			return array( 'state' => 'pending', 'failures' => $failures, 'wait' => 3600 );
		}
		return array( 'state' => $outcome, 'failures' => 0, 'wait' => $interval );
	}

	/** Add addresses of the link index that are not tracked yet. */
	public static function sync(): void {
		global $wpdb;
		Schema::ensure();
		$links  = Schema::table( 'links' );
		$checks = Schema::table( 'link_checks' );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$checks} (url_hash, url, next_at) SELECT l.url_hash, MIN(l.url), %s FROM {$links} l LEFT JOIN {$checks} c ON c.url_hash = l.url_hash WHERE c.url_hash IS NULL GROUP BY l.url_hash LIMIT 500", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/** Queue handler. */
	public static function job(): void {
		if ( ! Config::get( 'links.check_enabled', false ) ) {
			return;
		}
		global $wpdb;
		self::sync();
		$checks = Schema::table( 'link_checks' );
		$start  = microtime( true );
		$done   = 0;
		$delay  = (float) max( 1, (int) Config::get( 'links.check_delay', 3 ) );
		$ignore = LinkRules::parse_patterns( implode( "\n", (array) Config::get( 'links.check_ignore', array() ) ) );
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$checks} WHERE ignored = 0 AND next_at <= %s ORDER BY next_at LIMIT 100", gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A );
		foreach ( $rows as $row ) {
			if ( $done >= self::PER_RUN || microtime( true ) - $start > self::BUDGET ) {
				break;
			}
			$parts = LinkRules::parts( $row['url'] );
			if ( $parts && LinkRules::listed( $ignore, $parts['host'], $parts['host_path'] ) ) {
				$wpdb->update( $checks, array( 'state' => 'skipped', 'next_at' => gmdate( 'Y-m-d H:i:s', time() + 14 * 86400 ) ), array( 'url_hash' => $row['url_hash'] ) );
				continue;
			}
			if ( ! self::throttle( $parts['host'] ?? '', microtime( true ), $delay ) ) {
				continue;
			}
			self::check( $row );
			++$done;
		}
		$next = $wpdb->get_var( "SELECT MIN(next_at) FROM {$checks} WHERE ignored = 0" );
		if ( $next ) {
			Queue::push( self::JOB, 'run', array(), max( (int) ceil( $delay ) + 30, (int) strtotime( $next . ' UTC' ) - time() ) );
		}
	}

	public static function check( array $row ): array {
		global $wpdb;
		$result = self::probe( (string) $row['url'] );
		$next   = self::next_state( (int) $row['failures'], $result['outcome'], (int) Config::get( 'links.check_retries', 2 ), (int) Config::get( 'links.check_interval', 14 ) );
		$data   = array(
			'state'      => $next['state'],
			'failures'   => $next['failures'],
			'code'       => $result['code'],
			'error'      => $result['error'],
			'checked_at' => gmdate( 'Y-m-d H:i:s' ),
			'next_at'    => gmdate( 'Y-m-d H:i:s', time() + $next['wait'] ),
		);
		$wpdb->update( Schema::table( 'link_checks' ), $data, array( 'url_hash' => $row['url_hash'] ) );
		return $data;
	}

	/**
	 * @param string $action ignore|unignore|recheck.
	 */
	public static function act( string $action, string $hash ): void {
		global $wpdb;
		Schema::ensure();
		$data = array(
			'ignore'   => array( 'ignored' => 1 ),
			'unignore' => array( 'ignored' => 0 ),
			'recheck'  => array( 'state' => 'pending', 'failures' => 0, 'next_at' => gmdate( 'Y-m-d H:i:s' ) ),
		)[ $action ] ?? null;
		if ( $data ) {
			$wpdb->update( Schema::table( 'link_checks' ), $data, array( 'url_hash' => $hash ) );
			Queue::push( self::JOB, 'run' );
		}
	}

	/** @return array{items:array,total:int,page:int,per_page:int,counts:array} */
	public static function report( string $state, int $page ): array {
		global $wpdb;
		Schema::ensure();
		$checks = Schema::table( 'link_checks' );
		$links  = Schema::table( 'links' );
		$state  = in_array( $state, array( 'broken', 'suspect', 'restricted', 'ok', 'pending', 'skipped', 'ignored' ), true ) ? $state : 'broken';
		$where  = 'ignored' === $state ? 'c.ignored = 1' : $wpdb->prepare( 'c.ignored = 0 AND c.state = %s', $state );
		$page   = max( 1, $page );
		// phpcs:disable WordPress.DB.PreparedSQL
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$checks} c WHERE {$where}" );
		$items = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.url_hash, c.url, c.state, c.code, c.error, c.checked_at, (SELECT MIN(source_id) FROM {$links} l WHERE l.url_hash = c.url_hash) AS source_id, (SELECT COUNT(DISTINCT source_id) FROM {$links} l WHERE l.url_hash = c.url_hash) AS sources FROM {$checks} c WHERE {$where} ORDER BY c.checked_at DESC, c.url_hash LIMIT 50 OFFSET %d", ( $page - 1 ) * 50 ), ARRAY_A );
		$counts = (array) $wpdb->get_results( "SELECT IF(ignored = 1, 'ignored', state) AS state, COUNT(*) AS total FROM {$checks} GROUP BY 1", ARRAY_A );
		// phpcs:enable
		return array(
			'items'    => LinkIndex::decorate( $items ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => 50,
			'counts'   => array_map( 'intval', array_column( $counts, 'total', 'state' ) ),
		);
	}
}
