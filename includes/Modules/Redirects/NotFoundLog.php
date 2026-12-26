<?php
/**
 * Aggregated 404 log - one row per URL with a hit counter, so the list shows
 * what actually loses traffic (and what an AI agent should map first)
 * instead of a raw request stream. No IP addresses are stored.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class NotFoundLog {

	/** Default cap on rows; the least-hit, oldest rows are dropped above it. */
	public const DEFAULT_LIMIT = 20000;

	/** Default cap of addresses written per minute (flood protection). */
	public const DEFAULT_PER_MINUTE = 60;

	/** Exclusion comparisons. */
	public const COMPARISONS = array( 'exact', 'contains', 'starts', 'ends', 'regex' );

	/** Transient holding [minute, writes]. */
	private const RATE_KEY = 'uxstudio_404_rate';

	/**
	 * Monitor options.
	 *
	 * @var array{mode:string, limit:int, exclude:array<int, array{0:string, 1:string}>, ignore_query:bool, per_minute:int}
	 */
	private static array $config = array(
		'mode'         => 'simple',
		'limit'        => self::DEFAULT_LIMIT,
		'exclude'      => array(),
		'ignore_query' => false,
		'per_minute'   => self::DEFAULT_PER_MINUTE,
	);

	/**
	 * 404s of this request waiting for the end of it.
	 *
	 * @var array<string, array{url:string, referrer:string, agent:string, time:string}>
	 */
	private static array $pending = array();

	private static bool $hooked = false;

	/**
	 * Set the monitor options from the module settings.
	 *
	 * @param array<string, mixed> $options mode (simple|advanced), limit, exclude (text), ignore_query, per_minute.
	 */
	public static function configure( array $options ): void {
		$limit      = (int) ( $options['limit'] ?? self::DEFAULT_LIMIT );
		$per_minute = (int) ( $options['per_minute'] ?? self::DEFAULT_PER_MINUTE );
		self::$config = array(
			'mode'         => 'advanced' === ( $options['mode'] ?? '' ) ? 'advanced' : 'simple',
			'limit'        => max( 100, min( 100000, $limit > 0 ? $limit : self::DEFAULT_LIMIT ) ),
			'exclude'      => self::parse_exclusions( (string) ( $options['exclude'] ?? '' ) ),
			'ignore_query' => ! empty( $options['ignore_query'] ),
			'per_minute'   => max( 1, min( 1000, $per_minute > 0 ? $per_minute : self::DEFAULT_PER_MINUTE ) ),
		);
	}

	/**
	 * One exclusion per line, "comparison: text" (exact, contains, starts, ends, regex); without a comparison
	 * the line means "contains". Lines starting with "#" are comments.
	 *
	 * @param string $text Setting value.
	 * @return array<int, array{0:string, 1:string}>
	 */
	public static function parse_exclusions( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$type = 'contains';
			if ( 1 === preg_match( '/^(' . implode( '|', self::COMPARISONS ) . ')\s*:\s*(.+)$/i', $line, $m ) ) {
				$type = strtolower( $m[1] );
				$line = $m[2];
			}
			$out[] = array( $type, 'regex' === $type ? $line : mb_strtolower( $line, 'UTF-8' ) );
			if ( count( $out ) >= 100 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether an address is on the exclusion list (compared without regard to case).
	 *
	 * @param string $url Normalised path with its query.
	 */
	public static function excluded( string $url ): bool {
		$lower = mb_strtolower( $url, 'UTF-8' );
		foreach ( self::$config['exclude'] as list( $type, $value ) ) {
			$hit = false;
			switch ( $type ) {
				case 'exact':
					$hit = $lower === $value || $lower === rtrim( $value, '/' );
					break;
				case 'starts':
					$hit = str_starts_with( $lower, $value );
					break;
				case 'ends':
					$hit = str_ends_with( $lower, $value );
					break;
				case 'regex':
					$hit = \UxStudio\Core\SafeRegex::match( Repository::delimit( $value ), $url );
					break;
				default:
					$hit = str_contains( $lower, $value );
			}
			if ( $hit ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_redirects_404';
	}

	/**
	 * Table schema (dbDelta).
	 */
	public static function schema(): string {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		return "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url_hash CHAR(40) NOT NULL,
			url VARCHAR(2000) NOT NULL DEFAULT '',
			hits BIGINT UNSIGNED NOT NULL DEFAULT 1,
			first_seen DATETIME NOT NULL,
			last_seen DATETIME NOT NULL,
			referrer VARCHAR(500) NOT NULL DEFAULT '',
			user_agent VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY last_seen (last_seen),
			KEY hits (hits)
		) {$charset};";
	}

	/**
	 * Hook: note the current 404 (template_redirect, front end only). Nothing is written before shutdown.
	 */
	public static function record(): void {
		if ( ! is_404() || Engine::handled() || ! Engine::is_front_get() ) {
			return;
		}
		$request = Url::request();
		if ( Url::is_reserved( $request['path'] ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput
		self::queue(
			Url::key( $request['path'], self::$config['ignore_query'] ? '' : $request['query'] ),
			(string) wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ),
			(string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' )
		);
		// phpcs:enable
	}

	/**
	 * Queue one 404 unless it is excluded.
	 *
	 * @param string $url      Normalised path with query.
	 * @param string $referrer Referrer.
	 * @param string $agent    User agent.
	 */
	public static function queue( string $url, string $referrer = '', string $agent = '' ): void {
		if ( self::excluded( $url ) ) {
			return;
		}
		$referrer = mb_substr( esc_url_raw( $referrer ), 0, 500 );
		$agent    = mb_substr( sanitize_text_field( $agent ), 0, 255 );
		// Simple: one row per address. Advanced: one row per address, referrer and browser.
		$key                   = sha1( 'advanced' === self::$config['mode'] ? $url . "\n" . $referrer . "\n" . $agent : $url );
		self::$pending[ $key ] = array(
			'url'      => mb_substr( $url, 0, 2000 ),
			'referrer' => $referrer,
			'agent'    => $agent,
			'time'     => current_time( 'mysql' ),
		);
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), PHP_INT_MAX );
		}
	}

	/**
	 * Write the queued 404s (shutdown), within the per-minute cap.
	 */
	public static function flush(): void {
		if ( ! self::$pending ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		$pending       = self::$pending;
		self::$pending = array();
		global $wpdb;
		$table = self::table();
		foreach ( $pending as $hash => $hit ) {
			if ( ! self::allow() ) {
				return; // Flood: drop, without a single write.
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (url_hash, url, hits, first_seen, last_seen, referrer, user_agent) VALUES (%s, %s, 1, %s, %s, %s, %s)
					ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = VALUES(last_seen), referrer = IF(VALUES(referrer) = '', referrer, VALUES(referrer)), user_agent = VALUES(user_agent)",
					$hash,
					$hit['url'],
					$hit['time'],
					$hit['time'],
					$hit['referrer'],
					$hit['agent']
				)
			);
			// Every few hundred new rows the cap is enforced without waiting for the daily cleanup.
			if ( (int) $wpdb->insert_id > 0 && 0 === (int) $wpdb->insert_id % 500 ) {
				self::trim( self::$config['limit'] );
			}
		}
	}

	/**
	 * Count one write against the current minute.
	 */
	private static function allow(): bool {
		$minute = (int) floor( time() / 60 );
		$rate   = get_transient( self::RATE_KEY );
		$count  = is_array( $rate ) && (int) ( $rate[0] ?? 0 ) === $minute ? (int) $rate[1] : 0;
		if ( $count >= self::$config['per_minute'] ) {
			return false;
		}
		set_transient( self::RATE_KEY, array( $minute, $count + 1 ), 120 );
		return true;
	}

	/**
	 * Paged list. Each row says whether a rule already covers it.
	 *
	 * @param array<string, mixed> $args search, min_hits, unresolved_only, orderby (hits|last_seen), limit, offset.
	 * @return array{items:array<int, array<string, mixed>>, total:int}
	 */
	public static function list( array $args ): array {
		global $wpdb;
		$table  = self::table();
		$where  = array( 'hits >= %d' );
		$params = array( max( 1, (int) ( $args['min_hits'] ?? 1 ) ) );
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$where[]  = 'url LIKE %s';
			$params[] = '%' . $wpdb->esc_like( mb_strtolower( $search, 'UTF-8' ) ) . '%';
		}
		$orderby = 'last_seen' === ( $args['orderby'] ?? '' ) ? 'last_seen' : 'hits';
		$limit   = max( 1, min( 500, (int) ( $args['limit'] ?? 50 ) ) );
		$offset  = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$sql_w   = implode( ' AND ', $where );
		$unres   = rest_sanitize_boolean( $args['unresolved_only'] ?? false );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}", ...$params ) );
		// With unresolved_only the page is filtered in PHP, so read ahead.
		$fetch = $unres ? min( 2000, $limit * 5 ) : $limit;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY {$orderby} DESC, id DESC LIMIT %d OFFSET %d", ...array_merge( $params, array( $fetch, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$parts = explode( '?', (string) $row['url'], 2 );
			$match = Repository::match( $parts[0], $parts[1] ?? '', Conditions::blank_context() );
			if ( $unres && $match ) {
				continue;
			}
			$items[] = array(
				'id'          => (int) $row['id'],
				'url'         => (string) $row['url'],
				'full_url'    => home_url( (string) $row['url'] ),
				'hits'        => (int) $row['hits'],
				'first_seen'  => (string) $row['first_seen'],
				'last_seen'   => (string) $row['last_seen'],
				'referrer'    => (string) $row['referrer'],
				'user_agent'  => (string) $row['user_agent'],
				'resolved_by' => $match ? (int) $match['rule']['id'] : null,
			);
			if ( count( $items ) >= $limit ) {
				break;
			}
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Delete rows by id, or everything when $ids is empty and $all is true.
	 *
	 * @param array<int, int> $ids Row ids.
	 * @param bool            $all Clear the whole log.
	 */
	public static function delete( array $ids, bool $all = false ): int {
		global $wpdb;
		$table = self::table();
		if ( $all ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->query( "DELETE FROM {$table}" );
		}
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$in})", ...$ids ) );
	}

	/**
	 * The log as CSV (most hit first).
	 */
	public static function export_csv(): string {
		global $wpdb;
		$table = self::table();
		$out   = fopen( 'php://temp', 'r+' );
		fputcsv( $out, array( 'url', 'hits', 'first_seen', 'last_seen', 'referrer', 'user_agent' ), ',', '"', '' );
		for ( $offset = 0; $offset < self::$config['limit']; $offset += 1000 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY hits DESC, id DESC LIMIT %d OFFSET %d", 1000, $offset ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				fputcsv( $out, \UxStudio\Core\Csv::safe_row( array( $row['url'], $row['hits'], $row['first_seen'], $row['last_seen'], $row['referrer'], $row['user_agent'] ) ), ',', '"', '' );
			}
			if ( ! is_array( $rows ) || count( $rows ) < 1000 ) {
				break;
			}
		}
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out );
		return $csv;
	}

	/**
	 * Daily cleanup: retention by last_seen + row cap.
	 *
	 * @param int $days Retention in days (0 = keep).
	 */
	public static function cleanup( int $days ): void {
		if ( $days > 0 ) {
			\UxStudio\Core\Retention::purge( 'uxstudio_redirects_404', $days, 'last_seen' );
		}
		self::trim( self::$config['limit'] );
	}

	/**
	 * Drop the least-hit, oldest rows above the cap.
	 *
	 * @param int $limit Rows to keep.
	 */
	private static function trim( int $limit ): void {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( $count > $limit ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY hits ASC, last_seen ASC LIMIT %d", $count - $limit ) );
		}
		// phpcs:enable
	}
}
