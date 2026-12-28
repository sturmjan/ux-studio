<?php
/**
 * Background queue of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

use UxStudio\Core\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Table uxstudio_seo_queue, unique on job + key. One cron event runs the worker for up to 20 seconds; an item
 * gets three attempts. A handler is `function( array $payload, string $key )`; returning false or a WP_Error, or
 * throwing, is a failure. A handler may push its own job and key again (continuation).
 */
final class Queue {

	public const HOOK         = 'uxstudio_seo_queue';
	private const LOCK        = 'uxstudio_seo_queue_lock';
	private const BUDGET      = 20;
	private const ATTEMPTS    = 3;
	private const LOCK_EXPIRY = 120;

	/** @var array<string, array{callback:callable,batch:int}> */
	private static array $handlers = array();

	public static function init(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/** Create the table when missing. */
	public static function ensure(): void {
		DB::ensure_module_tables(
			'seo-queue',
			1,
			static function (): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_queue (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						job VARCHAR(64) NOT NULL,
						job_key VARCHAR(120) NOT NULL,
						payload LONGTEXT NULL,
						revision INT UNSIGNED NOT NULL DEFAULT 0,
						attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
						run_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						UNIQUE KEY job_key (job,job_key),
						KEY run_at (run_at)
					) {$charset};"
				);
			}
		);
	}

	/**
	 * @param string   $job   Job name.
	 * @param callable $fn    Handler of one item.
	 * @param int      $batch Max items of this job in one worker run.
	 */
	public static function handler( string $job, callable $fn, int $batch = 20 ): void {
		self::$handlers[ $job ] = array(
			'callback' => $fn,
			'batch'    => max( 1, $batch ),
		);
	}

	/**
	 * Add an item, or replace the payload of the waiting one with the same job and key.
	 */
	public static function push( string $job, string $key, array $payload = array(), int $delay = 0 ): void {
		self::ensure();
		global $wpdb;
		$run_at = time() + max( 0, $delay );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}uxstudio_seo_queue (job, job_key, payload, run_at) VALUES (%s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE payload = VALUES(payload), run_at = VALUES(run_at), attempts = 0, revision = revision + 1",
				$job,
				substr( $key, 0, 120 ),
				(string) wp_json_encode( $payload ),
				gmdate( 'Y-m-d H:i:s', $run_at )
			)
		);
		self::schedule( $run_at );
	}

	private static function schedule( int $at ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next && $next <= $at ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		wp_schedule_single_event( $at, self::HOOK );
	}

	/** Atomic lock: only one worker at a time, a dead one expires. */
	private static function lock(): bool {
		global $wpdb;
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", self::LOCK, time() ) ) ) {
			return true;
		}
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND option_value < %d", time(), self::LOCK, time() - self::LOCK_EXPIRY ) );
	}

	private static function unlock(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) );
	}

	/** Cron worker. */
	public static function run(): void {
		if ( ! self::$handlers ) {
			return;
		}
		self::ensure();
		if ( ! self::lock() ) {
			self::schedule( time() + MINUTE_IN_SECONDS );
			return;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'uxstudio_seo_queue';
		$jobs  = array_keys( self::$handlers );
		$in    = implode( ',', array_fill( 0, count( $jobs ), '%s' ) );
		$start = microtime( true );
		$done  = array_fill_keys( $jobs, 0 );
		try {
			while ( microtime( true ) - $start < self::BUDGET ) {
				$open = array_keys( array_filter( self::$handlers, static fn ( array $h, string $job ): bool => $done[ $job ] < $h['batch'], ARRAY_FILTER_USE_BOTH ) );
				if ( ! $open ) {
					break;
				}
				$open_in = implode( ',', array_fill( 0, count( $open ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				$item = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE job IN ({$open_in}) AND run_at <= %s ORDER BY run_at, id LIMIT 1", array_merge( $open, array( gmdate( 'Y-m-d H:i:s' ) ) ) ), ARRAY_A );
				if ( ! $item ) {
					break;
				}
				self::process( $item );
				++$done[ $item['job'] ];
			}
		} finally {
			self::unlock();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(run_at) FROM {$table} WHERE job IN ({$in})", $jobs ) );
			if ( $next ) {
				self::schedule( max( time() + 5, (int) strtotime( $next . ' UTC' ) ) );
			}
		}
	}

	private static function process( array $item ): void {
		global $wpdb;
		$table    = $wpdb->prefix . 'uxstudio_seo_queue';
		$id       = (int) $item['id'];
		$attempts = (int) $item['attempts'] + 1;
		if ( $attempts > self::ATTEMPTS ) {
			// The last attempt ended fatally.
			$wpdb->delete( $table, array( 'id' => $id, 'revision' => (int) $item['revision'] ) );
			return;
		}
		// Counted before the handler runs, so that a fatal error still uses up an attempt.
		$wpdb->update( $table, array( 'attempts' => $attempts, 'run_at' => gmdate( 'Y-m-d H:i:s', time() + 5 * MINUTE_IN_SECONDS * $attempts ) ), array( 'id' => $id ) );

		try {
			$result = call_user_func( self::$handlers[ $item['job'] ]['callback'], (array) json_decode( (string) $item['payload'], true ), (string) $item['job_key'] );
			$ok     = false !== $result && ! is_wp_error( $result );
		} catch ( \Throwable $e ) {
			$ok = false;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'UX1 Studio SEO queue, job ' . $item['job'] . ': ' . $e->getMessage() );
		}

		if ( $ok || $attempts >= self::ATTEMPTS ) {
			// Unless the item was pushed again meanwhile.
			$wpdb->delete( $table, array( 'id' => $id, 'revision' => (int) $item['revision'] ) );
		}
	}
}
