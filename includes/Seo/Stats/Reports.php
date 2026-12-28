<?php
/**
 * Read side of the statistics: totals, lists, details and the CSV export.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Core\Csv;
use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

final class Reports {

	public const PER_PAGE = 50;
	public const CSV_ROWS = 5000;

	private const BUCKETS = array( '1-3' => 3.5, '4-10' => 10.5, '11-20' => 20.5, '21-50' => 50.5, '51+' => 100000 );

	public static function period( $value ): int {
		$value = (int) $value;
		return in_array( $value, Sync::PERIODS, true ) ? $value : 28;
	}

	/** Average position from a weighted sum. */
	private static function position( $sum, $impressions ): float {
		return $impressions ? round( (float) $sum / (int) $impressions, 1 ) : 0.0;
	}

	public static function end(): string {
		global $wpdb;
		$days = Schema::table( 'stats_days' );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(day) FROM {$days} WHERE dim = %s", 'total' ) );
	}

	/** @return array{clicks:int,impressions:int,ctr:float,position:float,sessions:int} */
	private static function totals( string $after, string $until ): array {
		global $wpdb;
		$days = Schema::table( 'stats_days' );
		$ga   = Schema::table( 'stats_ga' );
		$r    = (array) $wpdb->get_row( $wpdb->prepare( "SELECT SUM(clicks) c, SUM(impressions) i, SUM(pos_sum) p FROM {$days} WHERE dim = %s AND day > %s AND day <= %s", 'total', $after, $until ), ARRAY_A );
		$i    = (int) ( $r['i'] ?? 0 );
		$c    = (int) ( $r['c'] ?? 0 );
		return array(
			'clicks'      => $c,
			'impressions' => $i,
			'ctr'         => $i ? round( 100 * $c / $i, 2 ) : 0.0,
			'position'    => self::position( $r['p'] ?? 0, $i ),
			'sessions'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(sessions) FROM {$ga} WHERE day > %s AND day <= %s", $after, $until ) ),
		);
	}

	/**
	 * Is there anything to compare a period with? Without it a change would only repeat the current value.
	 *
	 * @return array{search:bool,sessions:bool}
	 */
	public static function compare( int $period, ?string $end = null ): array {
		global $wpdb;
		$end = $end ?? self::end();
		if ( '' === $end ) {
			return array( 'search' => false, 'sessions' => false );
		}
		$mid   = Sync::add_days( $end, -$period );
		$start = Sync::add_days( $end, -2 * $period );
		$days  = Schema::table( 'stats_days' );
		$ga    = Schema::table( 'stats_ga' );
		return array(
			'search'   => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$days} WHERE dim = %s AND day > %s AND day <= %s LIMIT 1", 'total', $start, $mid ) ),
			'sessions' => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$ga} WHERE day > %s AND day <= %s LIMIT 1", $start, $mid ) ),
		);
	}

	/** @return array<string, mixed> */
	public static function overview( int $period ): array {
		Schema::ensure();
		global $wpdb;
		$end = self::end();
		if ( '' === $end ) {
			return array( 'empty' => true, 'period' => $period );
		}
		$mid   = Sync::add_days( $end, -$period );
		$start = Sync::add_days( $end, -2 * $period );
		$days  = Schema::table( 'stats_days' );

		$series = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT day, clicks, impressions, pos_sum FROM {$days} WHERE dim = %s AND day > %s AND day <= %s ORDER BY day", 'total', $start, $end ), ARRAY_A ) as $r ) {
			$series[] = array(
				'day'         => $r['day'],
				'clicks'      => (int) $r['clicks'],
				'impressions' => (int) $r['impressions'],
				'position'    => self::position( $r['pos_sum'], $r['impressions'] ),
				'current'     => $r['day'] > $mid,
			);
		}
		$split = array();
		foreach ( array( 'device', 'country' ) as $dim ) {
			$split[ $dim ] = array_map(
				static fn ( array $r ): array => array( 'value' => $r['value'], 'clicks' => (int) $r['c'], 'impressions' => (int) $r['i'] ),
				(array) $wpdb->get_results( $wpdb->prepare( "SELECT value, SUM(clicks) c, SUM(impressions) i FROM {$days} WHERE dim = %s AND day > %s AND day <= %s GROUP BY value ORDER BY c DESC, i DESC LIMIT 10", $dim, $mid, $end ), ARRAY_A )
			);
		}
		return array(
			'empty'     => false,
			'period'    => $period,
			'from'      => Sync::add_days( $mid, 1 ),
			'to'        => $end,
			'current'   => self::totals( $mid, $end ),
			'previous'  => self::totals( $start, $mid ),
			'compare'   => self::compare( $period, $end ),
			'series'    => $series,
			'devices'   => $split['device'],
			'countries' => $split['country'],
			'buckets'   => self::buckets( $period ),
			'winners'   => self::items( 'page', $period, array( 'sort' => 'gain', 'per_page' => 5 ) )['items'],
			'losers'    => self::items( 'page', $period, array( 'sort' => 'loss', 'per_page' => 5 ) )['items'],
		);
	}

	/** Queries by position, now and before. */
	public static function buckets( int $period ): array {
		global $wpdb;
		$summary = Schema::table( 'stats_summary' );
		$out     = array();
		$low     = 0;
		foreach ( self::BUCKETS as $label => $high ) {
			$count = static function ( string $prefix ) use ( $wpdb, $summary, $period, $low, $high ): int {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix is '' or 'prev_'.
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$summary} WHERE period = %d AND kind = %s AND {$prefix}impressions > 0 AND {$prefix}pos_sum / {$prefix}impressions >= %f AND {$prefix}pos_sum / {$prefix}impressions < %f", $period, 'query', $low, $high ) );
			};
			$out[] = array( 'label' => $label, 'current' => $count( '' ), 'previous' => $count( 'prev_' ) );
			$low   = $high;
		}
		return $out;
	}

	/**
	 * Pages or queries of a period.
	 *
	 * @param array<string, mixed> $args sort (clicks|impressions|position|gain|loss), search, page, per_page, cannibal.
	 * @return array<string, mixed>
	 */
	public static function items( string $kind, int $period, array $args = array() ): array {
		Schema::ensure();
		global $wpdb;
		$kind    = 'query' === $kind ? 'query' : 'page';
		$summary = Schema::table( 'stats_summary' );
		$terms   = Schema::table( 'stats_terms' );
		$per     = max( 1, min( self::CSV_ROWS, (int) ( $args['per_page'] ?? self::PER_PAGE ) ) );
		$page    = max( 1, (int) ( $args['page'] ?? 1 ) );

		$where  = 's.period = %d AND s.kind = %s';
		$values = array( $period, $kind );
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$where   .= ' AND t.value LIKE %s';
			$values[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$sort  = (string) ( $args['sort'] ?? 'clicks' );
		$order = array(
			'clicks'      => 's.clicks DESC, s.impressions DESC',
			'impressions' => 's.impressions DESC',
			'position'    => 's.pos_sum / NULLIF(s.impressions, 0) IS NULL, s.pos_sum / NULLIF(s.impressions, 0)',
			'gain'        => 'CAST(s.clicks AS SIGNED) - CAST(s.prev_clicks AS SIGNED) DESC, s.impressions DESC',
			'loss'        => 'CAST(s.clicks AS SIGNED) - CAST(s.prev_clicks AS SIGNED), s.prev_clicks DESC',
		);
		if ( 'gain' === $sort ) {
			$where .= ' AND s.clicks > s.prev_clicks';
		} elseif ( 'loss' === $sort ) {
			$where .= ' AND s.clicks < s.prev_clicks';
		}
		if ( ! empty( $args['cannibal'] ) ) {
			$kind_min = max( 1, (int) Config::get( 'stats.cannibal_min', 20 ) );
			$where   .= ' AND s.pages > 1 AND s.impressions >= %d';
			$values[] = $kind_min;
		}
		$join = "FROM {$summary} s JOIN {$terms} t ON t.hash = s.hash WHERE {$where}";
		// phpcs:disable WordPress.DB.PreparedSQL -- names, clauses and ordering are literals above.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$join}", $values ) );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT s.*, t.value {$join} ORDER BY " . ( $order[ $sort ] ?? $order['clicks'] ) . ' LIMIT %d OFFSET %d', array_merge( $values, array( $per, ( $page - 1 ) * $per ) ) ),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'items'    => array_map( array( self::class, 'shape' ), $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
		);
	}

	/** @param array<string, mixed> $r Summary row. */
	private static function shape( array $r ): array {
		return array(
			'hash'             => $r['hash'],
			'value'            => $r['value'],
			'clicks'           => (int) $r['clicks'],
			'impressions'      => (int) $r['impressions'],
			'position'         => self::position( $r['pos_sum'], $r['impressions'] ),
			'prev_clicks'      => (int) $r['prev_clicks'],
			'prev_impressions' => (int) $r['prev_impressions'],
			'prev_position'    => self::position( $r['prev_pos_sum'], $r['prev_impressions'] ),
			'sessions'         => (int) $r['sessions'],
			'pages'            => (int) $r['pages'],
		);
	}

	public static function term( string $hash ): string {
		global $wpdb;
		$terms = Schema::table( 'stats_terms' );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$terms} WHERE hash = %s", $hash ) );
	}

	/** Daily clicks, impressions and position of one page or query. */
	private static function history( string $table, string $column, string $hash, string $after ): array {
		global $wpdb;
		$name = Schema::table( $table );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(clicks) c, SUM(impressions) i, SUM(pos_sum) p FROM {$name} WHERE {$column} = %s AND day > %s GROUP BY day ORDER BY day", $hash, $after ), ARRAY_A );
		return array_map(
			static fn ( array $r ): array => array( 'day' => $r['day'], 'clicks' => (int) $r['c'], 'impressions' => (int) $r['i'], 'position' => self::position( $r['p'], $r['i'] ) ),
			$rows
		);
	}

	/** Queries of a page, or pages of a query, within the period. */
	private static function related( string $by, string $hash, string $other, string $after ): array {
		global $wpdb;
		$queries = Schema::table( 'stats_queries' );
		$terms   = Schema::table( 'stats_terms' );
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT q.{$other} hash, t.value, SUM(q.clicks) c, SUM(q.impressions) i, SUM(q.pos_sum) p FROM {$queries} q JOIN {$terms} t ON t.hash = q.{$other} WHERE q.{$by} = %s AND q.day > %s GROUP BY q.{$other}, t.value ORDER BY c DESC, i DESC LIMIT 50", $hash, $after ), ARRAY_A );
		return array_map(
			static fn ( array $r ): array => array( 'hash' => $r['hash'], 'value' => $r['value'], 'clicks' => (int) $r['c'], 'impressions' => (int) $r['i'], 'position' => self::position( $r['p'], $r['i'] ) ),
			$rows
		);
	}

	/** @return array<string, mixed>|null Detail of one page. */
	public static function page_detail( string $hash, int $period ): ?array {
		Schema::ensure();
		$url = self::term( $hash );
		if ( '' === $url ) {
			return null;
		}
		global $wpdb;
		$end     = self::end() ?: gmdate( 'Y-m-d' );
		$inspect = Schema::table( 'stats_inspect' );
		$psi     = Schema::table( 'stats_psi' );
		$ga      = Schema::table( 'stats_ga' );
		$post    = function_exists( 'url_to_postid' ) ? url_to_postid( $url ) : 0;
		return array(
			'url'        => $url,
			'post_id'    => $post,
			'title'      => $post ? get_the_title( $post ) : '',
			'edit_url'   => $post ? (string) get_edit_post_link( $post, 'raw' ) : '',
			'history'    => self::history( 'stats_pages', 'page_hash', $hash, Sync::add_days( $end, -2 * $period ) ),
			'queries'    => self::related( 'page_hash', $hash, 'query_hash', Sync::add_days( $end, -$period ) ),
			'sessions'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(sessions) FROM {$ga} WHERE page_hash = %s AND day > %s", $hash, Sync::add_days( $end, -$period ) ) ),
			'inspection' => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$inspect} WHERE page_hash = %s", $hash ), ARRAY_A ),
			'pagespeed'  => (array) $wpdb->get_results( $wpdb->prepare( "SELECT strategy, score, lcp, cls, tbt, fcp, speed_index, field, checked_at FROM {$psi} WHERE page_hash = %s ORDER BY id DESC LIMIT 20", $hash ), ARRAY_A ),
		);
	}

	/** @return array<string, mixed>|null Detail of one query: which pages compete for it. */
	public static function query_detail( string $hash, int $period ): ?array {
		Schema::ensure();
		$query = self::term( $hash );
		if ( '' === $query ) {
			return null;
		}
		$end = self::end() ?: gmdate( 'Y-m-d' );
		return array(
			'query'   => $query,
			'pages'   => self::related( 'query_hash', $hash, 'page_hash', Sync::add_days( $end, -$period ) ),
			'history' => self::history( 'stats_queries', 'query_hash', $hash, Sync::add_days( $end, -2 * $period ) ),
		);
	}

	/** @return string[] Tracked keywords as Search Console writes queries (lower case). */
	public static function tracked_keywords(): array {
		$list = array_map( static fn ( $k ): string => mb_strtolower( trim( (string) $k ) ), (array) Config::get( 'stats.tracked', array() ) );
		return array_values( array_unique( array_filter( $list ) ) );
	}

	/** @return array<int, array<string, mixed>> */
	public static function tracked( int $period ): array {
		Schema::ensure();
		global $wpdb;
		$summary = Schema::table( 'stats_summary' );
		$end     = self::end() ?: gmdate( 'Y-m-d' );
		$out     = array();
		foreach ( self::tracked_keywords() as $keyword ) {
			$hash  = md5( $keyword );
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$summary} WHERE period = %d AND kind = %s AND hash = %s", $period, 'query', $hash ), ARRAY_A );
			$item  = self::shape( array_merge( array_fill_keys( array( 'clicks', 'impressions', 'pos_sum', 'prev_clicks', 'prev_impressions', 'prev_pos_sum', 'sessions', 'pages' ), 0 ), (array) $row, array( 'hash' => $hash, 'value' => $keyword ) ) );
			$item['history'] = self::history( 'stats_queries', 'query_hash', $hash, Sync::add_days( $end, -2 * $period ) );
			$out[]           = $item;
		}
		return $out;
	}

	/** @return array{filename:string,csv:string} */
	public static function csv( string $kind, int $period, array $args = array() ): array {
		$kind  = 'query' === $kind ? 'query' : 'page';
		$items = self::items( $kind, $period, array( 'per_page' => self::CSV_ROWS, 'page' => 1 ) + $args )['items'];
		$out   = fopen( 'php://temp', 'r+' );
		fputcsv( $out, array( $kind, 'clicks', 'impressions', 'position', 'previous_clicks', 'previous_impressions', 'previous_position', 'organic_sessions' ), ',', '"', '' );
		foreach ( $items as $i ) {
			fputcsv( $out, Csv::safe_row( array( $i['value'], $i['clicks'], $i['impressions'], $i['position'], $i['prev_clicks'], $i['prev_impressions'], $i['prev_position'], $i['sessions'] ) ), ',', '"', '' );
		}
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out );
		return array(
			'filename' => "seo-{$kind}-{$period}d-" . gmdate( 'Y-m-d' ) . '.csv',
			'csv'      => $csv,
		);
	}
}
