<?php
/**
 * Background collection: Search Console days, Analytics sessions, backfill, summaries and retention.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Every queue item does at most one request to Google and pushes its continuation, so memory and time of one
 * step stay small and an interrupted collection goes on where it stopped. Days are Pacific time, as Google's.
 */
final class Sync {

	public const JOB_DAY       = 'stats_day';
	public const JOB_GA        = 'stats_ga';
	public const JOB_BACKFILL  = 'stats_backfill';
	public const JOB_ROLLUP    = 'stats_rollup';
	public const JOB_RETENTION = 'stats_retention';

	public const PERIODS = array( 7, 28, 90 );

	private const ROWS     = 5000;
	private const MAX_ROWS = 50000;
	private const INSERT   = 200;

	private const STEPS = array(
		'total'   => array( 'date' ),
		'device'  => array( 'device' ),
		'country' => array( 'country' ),
		'page'    => array( 'page' ),
		'query'   => array( 'page', 'query' ),
	);

	public static function register(): void {
		Queue::handler( self::JOB_DAY, array( self::class, 'day' ), 20 );
		Queue::handler( self::JOB_GA, array( self::class, 'ga' ), 5 );
		Queue::handler( self::JOB_BACKFILL, array( self::class, 'backfill_step' ), 1 );
		Queue::handler( self::JOB_ROLLUP, array( self::class, 'rollup' ), 8 );
		Queue::handler( self::JOB_RETENTION, array( self::class, 'retention' ), 3 );
	}

	/** Y-m-d of the day `$ago` days back in Google's time zone. */
	public static function day_ago( int $ago, ?int $now = null ): string {
		$date = new \DateTime( '@' . ( $now ?? time() ) );
		$date->setTimezone( new \DateTimeZone( 'America/Los_Angeles' ) );
		return $date->modify( "-{$ago} days" )->format( 'Y-m-d' );
	}

	public static function add_days( string $day, int $n ): string {
		return gmdate( 'Y-m-d', strtotime( $day . ' UTC' ) + $n * 86400 );
	}

	/** Queue the newest days. Final data lags about two days; three days are read so a missed run is repaired. */
	public static function collect_recent(): void {
		if ( ! Google::ready() ) {
			return;
		}
		foreach ( array( 2, 3, 4 ) as $ago ) {
			self::push_day( self::day_ago( $ago ) );
		}
		if ( '' !== Google::ga4_property() ) {
			self::push_ga( self::day_ago( 4 ), self::day_ago( 1 ) );
		}
		self::push_rollup( 120 );
		Queue::push( self::JOB_RETENTION, 'all', array(), 300 );
	}

	private static function push_day( string $day ): void {
		Queue::push( self::JOB_DAY, $day, array( 'day' => $day, 'step' => 'total', 'row' => 0 ) );
	}

	private static function push_ga( string $start, string $end ): void {
		Queue::push( self::JOB_GA, $start, array( 'start' => $start, 'end' => $end, 'offset' => 0 ) );
	}

	public static function push_rollup( int $delay = 0 ): void {
		Queue::push( self::JOB_ROLLUP, 'all', array( 'i' => 0, 'waits' => 0 ), $delay );
	}

	/** Load history, newest first, a week of days at a time. */
	public static function backfill( int $months ): void {
		$months = max( 1, min( 16, $months ) );
		$from   = self::day_ago( 5 );
		$until  = self::day_ago( $months * 30 );
		State::set( 'backfill', array( 'next' => $from, 'until' => $until ) );
		Queue::push( self::JOB_BACKFILL, 'all', array( 'next' => $from, 'until' => $until ) );
		if ( '' !== Google::ga4_property() ) {
			// One request per month of history.
			for ( $i = 0; $i < $months; $i++ ) {
				self::push_ga( self::add_days( $from, -30 * ( $i + 1 ) + 1 ), self::add_days( $from, -30 * $i ) );
			}
		}
	}

	public static function backfill_step( array $payload ): bool {
		$next  = (string) ( $payload['next'] ?? '' );
		$until = (string) ( $payload['until'] ?? '' );
		if ( ! Google::ready() || '' === $next || $next < $until ) {
			State::set( 'backfill', null );
			return true;
		}
		for ( $i = 0; $i < 7 && $next >= $until; $i++ ) {
			self::push_day( $next );
			$next = self::add_days( $next, -1 );
		}
		if ( $next >= $until ) {
			State::set( 'backfill', array( 'next' => $next, 'until' => $until ) );
			Queue::push( self::JOB_BACKFILL, 'all', array( 'next' => $next, 'until' => $until ), 120 );
		} else {
			State::set( 'backfill', null );
			self::push_rollup( 300 );
		}
		return true;
	}

	/** One request of one day. */
	public static function day( array $payload ): bool {
		$day  = (string) ( $payload['day'] ?? '' );
		$step = (string) ( $payload['step'] ?? 'total' );
		$row  = max( 0, (int) ( $payload['row'] ?? 0 ) );
		if ( ! Google::ready() || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || ! isset( self::STEPS[ $step ] ) ) {
			return true;
		}
		$response = Google::search(
			array(
				'startDate'  => $day,
				'endDate'    => $day,
				'dimensions' => self::STEPS[ $step ],
				'rowLimit'   => self::ROWS,
				'startRow'   => $row,
			)
		);
		if ( is_wp_error( $response ) ) {
			State::error( 'search_console', $response->get_error_message() );
			return false;
		}
		Schema::ensure();
		$rows = (array) ( $response['rows'] ?? array() );
		if ( 0 === $row ) {
			self::clear_day( $day, $step );
		}
		self::store( $day, $step, $rows );

		if ( self::ROWS === count( $rows ) && $row + self::ROWS < self::MAX_ROWS ) {
			Queue::push( self::JOB_DAY, $day, array( 'day' => $day, 'step' => $step, 'row' => $row + self::ROWS ) );
			return true;
		}
		$names = array_keys( self::STEPS );
		$next  = $names[ (int) array_search( $step, $names, true ) + 1 ] ?? '';
		// A day without data (too fresh, or before the property) needs no further requests.
		if ( '' !== $next && ! ( 'total' === $step && ! $rows ) ) {
			Queue::push( self::JOB_DAY, $day, array( 'day' => $day, 'step' => $next, 'row' => 0 ) );
		} elseif ( '' === $next && $day > (string) State::get( 'last_day', '' ) ) {
			State::set( 'last_day', $day );
		}
		return true;
	}

	private static function clear_day( string $day, string $step ): void {
		global $wpdb;
		if ( 'page' === $step || 'query' === $step ) {
			$table = Schema::table( 'page' === $step ? 'stats_pages' : 'stats_queries' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day = %s", $day ) );
			return;
		}
		$table = Schema::table( 'stats_days' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day = %s AND dim = %s", $day, $step ) );
	}

	/**
	 * Upsert the rows of one response.
	 *
	 * @param array<int, mixed> $rows API rows.
	 */
	private static function store( string $day, string $step, array $rows ): void {
		$facts = array();
		$terms = array();
		foreach ( $rows as $r ) {
			$keys        = array_map( 'strval', (array) ( $r['keys'] ?? array() ) );
			$impressions = (int) round( (float) ( $r['impressions'] ?? 0 ) );
			$numbers     = array( (int) round( (float) ( $r['clicks'] ?? 0 ) ), $impressions, (float) ( $r['position'] ?? 0 ) * $impressions );
			if ( count( $keys ) !== count( self::STEPS[ $step ] ) ) {
				continue;
			}
			if ( 'page' === $step ) {
				$terms[ md5( $keys[0] ) ] = array( 'page', $keys[0] );
				$facts[]                  = array_merge( array( $day, md5( $keys[0] ) ), $numbers );
			} elseif ( 'query' === $step ) {
				$terms[ md5( $keys[0] ) ] = array( 'page', $keys[0] );
				$terms[ md5( $keys[1] ) ] = array( 'query', $keys[1] );
				$facts[]                  = array_merge( array( $day, md5( $keys[0] ), md5( $keys[1] ) ), $numbers );
			} else {
				$facts[] = array_merge( array( $day, $step, 'total' === $step ? '' : substr( $keys[0], 0, 40 ) ), $numbers );
			}
		}
		self::terms( $terms );
		$map = array(
			'page'  => array( 'stats_pages', array( 'day', 'page_hash' ) ),
			'query' => array( 'stats_queries', array( 'day', 'page_hash', 'query_hash' ) ),
		);
		list( $table, $key ) = $map[ $step ] ?? array( 'stats_days', array( 'day', 'dim', 'value' ) );
		self::upsert( $table, array_merge( $key, array( 'clicks', 'impressions', 'pos_sum' ) ), $facts, 'clicks = VALUES(clicks), impressions = VALUES(impressions), pos_sum = VALUES(pos_sum)' );
	}

	/** @param array<string, array{0:string,1:string}> $terms hash => kind, value. */
	private static function terms( array $terms ): void {
		$rows = array();
		foreach ( $terms as $hash => $term ) {
			$rows[] = array( (string) $hash, $term[0], mb_substr( $term[1], 0, 2000 ) );
		}
		self::upsert( 'stats_terms', array( 'hash', 'kind', 'value' ), $rows, 'kind = VALUES(kind)' );
	}

	/**
	 * Multi-row insert. Table, columns and the update clause are literals of this class.
	 *
	 * @param array<int, array<int, int|float|string>> $rows Values in the order of the columns.
	 */
	private static function upsert( string $table, array $columns, array $rows, string $update ): void {
		global $wpdb;
		foreach ( array_chunk( $rows, self::INSERT ) as $chunk ) {
			$values = array();
			$holder = array();
			foreach ( $chunk as $row ) {
				$holder[] = '(' . implode( ',', array_map( static fn ( $v ): string => is_int( $v ) ? '%d' : ( is_float( $v ) ? '%f' : '%s' ), $row ) ) . ')';
				array_push( $values, ...$row );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Schema::table( $table ) . ' (' . implode( ',', $columns ) . ') VALUES ' . implode( ',', $holder ) . ' ON DUPLICATE KEY UPDATE ' . $update, $values ) );
		}
	}

	/** Organic search sessions per landing page and day. */
	public static function ga( array $payload ): bool {
		$start  = (string) ( $payload['start'] ?? '' );
		$end    = (string) ( $payload['end'] ?? '' );
		$offset = max( 0, (int) ( $payload['offset'] ?? 0 ) );
		if ( '' === Google::ga4_property() || '' === $start || '' === $end ) {
			return true;
		}
		$response = Google::report(
			array(
				'dateRanges'      => array( array( 'startDate' => $start, 'endDate' => $end ) ),
				'dimensions'      => array( array( 'name' => 'date' ), array( 'name' => 'hostName' ), array( 'name' => 'landingPagePlusQueryString' ) ),
				'metrics'         => array( array( 'name' => 'sessions' ) ),
				'dimensionFilter' => array(
					'filter' => array(
						'fieldName'    => 'sessionDefaultChannelGroup',
						'stringFilter' => array( 'matchType' => 'EXACT', 'value' => 'Organic Search' ),
					),
				),
				'limit'           => (string) self::ROWS,
				'offset'          => (string) $offset,
			)
		);
		if ( is_wp_error( $response ) ) {
			State::error( 'analytics', $response->get_error_message() );
			return false;
		}
		Schema::ensure();
		global $wpdb;
		if ( 0 === $offset ) {
			$table = Schema::table( 'stats_ga' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day >= %s AND day <= %s", $start, $end ) );
		}
		$scheme = (string) ( wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ?: 'https' );
		$facts  = array();
		$terms  = array();
		$rows   = (array) ( $response['rows'] ?? array() );
		foreach ( $rows as $r ) {
			$date = (string) ( $r['dimensionValues'][0]['value'] ?? '' );
			$host = (string) ( $r['dimensionValues'][1]['value'] ?? '' );
			$path = (string) ( $r['dimensionValues'][2]['value'] ?? '' );
			if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $date, $m ) || '' === $host || ! str_starts_with( $path, '/' ) ) {
				continue;
			}
			$url                  = $scheme . '://' . strtolower( $host ) . $path;
			$terms[ md5( $url ) ] = array( 'page', $url );
			$facts[]              = array( "{$m[1]}-{$m[2]}-{$m[3]}", md5( $url ), (int) ( $r['metricValues'][0]['value'] ?? 0 ) );
		}
		self::terms( $terms );
		self::upsert( 'stats_ga', array( 'day', 'page_hash', 'sessions' ), $facts, 'sessions = sessions + VALUES(sessions)' );
		if ( self::ROWS === count( $rows ) && $offset + self::ROWS < self::MAX_ROWS * 4 ) {
			Queue::push( self::JOB_GA, $start, array( 'start' => $start, 'end' => $end, 'offset' => $offset + self::ROWS ) );
		}
		return true;
	}

	/** Items of the collection still waiting. */
	public static function pending(): int {
		global $wpdb;
		Queue::ensure();
		$table = $wpdb->prefix . 'uxstudio_seo_queue';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE job IN (%s, %s, %s)", self::JOB_DAY, self::JOB_GA, self::JOB_BACKFILL ) );
	}

	/** Precompute the summaries, one period and kind per step. */
	public static function rollup( array $payload ): bool {
		$i     = max( 0, (int) ( $payload['i'] ?? 0 ) );
		$waits = max( 0, (int) ( $payload['waits'] ?? 0 ) );
		Schema::ensure();
		if ( 0 === $i && $waits < 12 && self::pending() > 0 ) {
			Queue::push( self::JOB_ROLLUP, 'all', array( 'i' => 0, 'waits' => $waits + 1 ), 300 );
			return true;
		}
		$steps = array();
		foreach ( self::PERIODS as $period ) {
			$steps[] = array( $period, 'page' );
			$steps[] = array( $period, 'query' );
		}
		if ( ! isset( $steps[ $i ] ) ) {
			return true;
		}
		list( $period, $kind ) = $steps[ $i ];
		self::summarise( $period, $kind );
		if ( isset( $steps[ $i + 1 ] ) ) {
			Queue::push( self::JOB_ROLLUP, 'all', array( 'i' => $i + 1, 'waits' => $waits ) );
		} else {
			State::set( 'rolled', time() );
		}
		return true;
	}

	public static function summarise( int $period, string $kind ): void {
		global $wpdb;
		$days = Schema::table( 'stats_days' );
		$end  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(day) FROM {$days} WHERE dim = %s", 'total' ) );
		if ( '' === $end ) {
			return;
		}
		$mid     = self::add_days( $end, -$period );
		$start   = self::add_days( $end, -2 * $period );
		$summary = Schema::table( 'stats_summary' );
		$column  = 'page' === $kind ? 'page_hash' : 'query_hash';
		$source  = Schema::table( 'page' === $kind ? 'stats_pages' : 'stats_queries' );
		$pages   = 'page' === $kind ? '0' : $wpdb->prepare( 'COUNT(DISTINCT IF(day > %s, page_hash, NULL))', $mid );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$summary} WHERE period = %d AND kind = %s", $period, $kind ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- names and $pages are built above.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$summary} (period, kind, hash, clicks, impressions, pos_sum, prev_clicks, prev_impressions, prev_pos_sum, pages)
				SELECT %d, %s, {$column},
					SUM(IF(day > %s, clicks, 0)), SUM(IF(day > %s, impressions, 0)), SUM(IF(day > %s, pos_sum, 0)),
					SUM(IF(day <= %s, clicks, 0)), SUM(IF(day <= %s, impressions, 0)), SUM(IF(day <= %s, pos_sum, 0)),
					{$pages}
				FROM {$source} WHERE day > %s AND day <= %s GROUP BY {$column}",
				$period,
				$kind,
				$mid,
				$mid,
				$mid,
				$mid,
				$mid,
				$mid,
				$start,
				$end
			)
		);
		if ( 'page' === $kind ) {
			$ga = Schema::table( 'stats_ga' );
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$summary} s JOIN (
						SELECT page_hash, SUM(IF(day > %s, sessions, 0)) AS now_s, SUM(IF(day <= %s, sessions, 0)) AS prev_s
						FROM {$ga} WHERE day > %s AND day <= %s GROUP BY page_hash
					) g ON g.page_hash = s.hash
					SET s.sessions = g.now_s, s.prev_sessions = g.prev_s WHERE s.period = %d AND s.kind = %s",
					$mid,
					$mid,
					$start,
					$end,
					$period,
					'page'
				)
			);
		}
		// phpcs:enable
		State::set( 'summary_end', $end );
	}

	/** Delete old days in small portions, then addresses and queries nobody refers to. */
	public static function retention(): bool {
		Schema::ensure();
		global $wpdb;
		$keep   = max( 60, min( 800, (int) Config::get( 'stats.retention_days', 480 ) ) );
		$cutoff = self::day_ago( $keep );
		$more   = false;
		foreach ( Schema::DAILY as $name ) {
			$table = Schema::table( $name );
			$more  = 5000 === (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s LIMIT 5000", $cutoff ) ) || $more;
		}
		$terms   = Schema::table( 'stats_terms' );
		$pages   = Schema::table( 'stats_pages' );
		$queries = Schema::table( 'stats_queries' );
		$ga      = Schema::table( 'stats_ga' );
		$more    = 2000 === (int) $wpdb->query(
			"DELETE FROM {$terms} WHERE NOT EXISTS (SELECT 1 FROM {$queries} q WHERE q.query_hash = {$terms}.hash)
			AND NOT EXISTS (SELECT 1 FROM {$pages} p WHERE p.page_hash = {$terms}.hash)
			AND NOT EXISTS (SELECT 1 FROM {$queries} q2 WHERE q2.page_hash = {$terms}.hash)
			AND NOT EXISTS (SELECT 1 FROM {$ga} g WHERE g.page_hash = {$terms}.hash) LIMIT 2000"
		) || $more;
		if ( $more ) {
			Queue::push( self::JOB_RETENTION, 'all', array(), 30 );
		}
		return true;
	}
}
