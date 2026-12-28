<?php
/**
 * Background regeneration of the markdown cache.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiMarkdown;

defined( 'ABSPATH' ) || exit;

/**
 * Two jobs, both bounded by a time budget and continued by a single cron event:
 * the full run ("Regenerate all", resumable keyset batches, cursor in an option) and the rows marked stale by saves
 * (content_hash = ''). A stale or missing copy is also rebuilt lazily on access, so neither job is required.
 */
final class Regenerator {

	public const BATCH_HOOK = 'uxstudio_ai_markdown_regenerate_batch';
	public const STALE_HOOK = 'uxstudio_ai_markdown_regenerate_stale';

	private const STATE = 'uxstudio_ai_markdown_regen';
	private const LOCK  = 'uxstudio_ai_markdown_regen_lock';

	/** IDs read per query. */
	private const BATCH = 50;

	/** Seconds after which a lock of a died request is taken over. */
	private const LOCK_TIMEOUT = 300;

	private Module $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	/**
	 * Progress of the current or last full run.
	 *
	 * @return array{running:bool,processed:int,regenerated:int,total:int}
	 */
	public static function progress(): array {
		$state = self::state();
		return array(
			'running'     => $state['running'],
			'processed'   => $state['processed'],
			'regenerated' => $state['regenerated'],
			'total'       => $state['total'],
		);
	}

	/**
	 * Start a full run, or continue the one in progress, for at most $budget seconds.
	 *
	 * @return array{running:bool,processed:int,regenerated:int,total:int}
	 */
	public function run( float $budget = 10.0 ): array {
		if ( ! self::lock() ) {
			// Another request is working; make sure the chain cannot end with it.
			if ( self::state()['running'] && ! wp_next_scheduled( self::BATCH_HOOK ) ) {
				wp_schedule_single_event( time() + 60, self::BATCH_HOOK );
			}
			return self::progress();
		}
		try {
			$state = self::state();
			if ( ! $state['running'] ) {
				$this->purge_ineligible();
				$this->module->flush_index();
				$state = array(
					'running'     => true,
					'cursor'      => 0,
					'processed'   => 0,
					'regenerated' => 0,
					'total'       => $this->count_posts(),
				);
				update_option( self::STATE, $state, false );
			}
			$this->work( $state, $budget );
		} finally {
			delete_option( self::LOCK );
		}
		return self::progress();
	}

	/** Cron callback of the full run. */
	public function cron_batch(): void {
		if ( self::state()['running'] ) {
			$this->run( self::budget( 20.0 ) );
		}
	}

	/**
	 * @param array{running:bool,cursor:int,processed:int,regenerated:int,total:int} $state Run state.
	 */
	private function work( array $state, float $budget ): void {
		$end = microtime( true ) + self::budget( $budget );

		// Scheduled before the work, so a fatal error does not end the run.
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		wp_schedule_single_event( time() + 60, self::BATCH_HOOK );

		do {
			$ids = $this->next_ids( $state['cursor'] );
			if ( function_exists( '_prime_post_caches' ) && $ids ) {
				_prime_post_caches( $ids, false, true );
			}
			foreach ( $ids as $id ) {
				// The cursor moves first: a post that kills the request is skipped next time.
				$state['cursor'] = $id;
				++$state['processed'];
				update_option( self::STATE, $state, false );
				if ( $this->regenerate_safely( $id ) ) {
					++$state['regenerated'];
				}
				if ( microtime( true ) >= $end ) {
					update_option( self::STATE, $state, false );
					wp_clear_scheduled_hook( self::BATCH_HOOK );
					wp_schedule_single_event( time() + 5, self::BATCH_HOOK );
					return;
				}
			}
		} while ( $ids );

		$state['running'] = false;
		update_option( self::STATE, $state, false );
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		$this->module->flush_index();
		$this->module->warm_llms();
		$this->module->warm_sitemap();
	}

	/**
	 * Mark one saved post stale. With $generate a row is created when missing and a cron run is planned.
	 */
	public static function mark_stale( int $post_id, bool $generate ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'uxstudio_ai_markdown_cache';
		if ( ! $generate ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET content_hash = '' WHERE post_id = %d", $post_id ) );
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (post_id, content_hash, markdown_content, generated_at) VALUES (%d, '', NULL, %s)
				ON DUPLICATE KEY UPDATE content_hash = ''",
				$post_id,
				current_time( 'mysql', true )
			)
		);
		if ( ! wp_next_scheduled( self::STALE_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::STALE_HOOK );
		}
	}

	/** Cron callback: rebuild the stale rows. */
	public function cron_stale(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'uxstudio_ai_markdown_cache';
		$end   = microtime( true ) + self::budget( 20.0 );

		wp_schedule_single_event( time() + 60, self::STALE_HOOK );
		do {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE content_hash = %s ORDER BY post_id LIMIT %d", '', self::BATCH ) ) );
			foreach ( $ids as $id ) {
				// Not '' any more, so a post that kills the request is not retried by cron (it still is on access).
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET content_hash = 'building' WHERE post_id = %d", $id ) );
				$this->regenerate_safely( $id );
				if ( microtime( true ) >= $end ) {
					wp_clear_scheduled_hook( self::STALE_HOOK );
					wp_schedule_single_event( time() + 5, self::STALE_HOOK );
					return;
				}
			}
		} while ( $ids );
		wp_clear_scheduled_hook( self::STALE_HOOK );
	}

	/** Remove events, state and lock (module switched off). */
	public static function clear(): void {
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		wp_clear_scheduled_hook( self::STALE_HOOK );
		delete_option( self::STATE );
		delete_option( self::LOCK );
	}

	/** Seconds one request may work: the wanted budget, at most half of the PHP time limit. */
	private static function budget( float $wanted ): float {
		$limit = (int) ini_get( 'max_execution_time' );
		return $limit > 0 ? min( $wanted, $limit / 2 ) : $wanted;
	}

	private function regenerate_safely( int $id ): bool {
		try {
			return null !== $this->module->regenerate( $id );
		} catch ( \Throwable $e ) {
			error_log( 'UX1 Studio AI Markdown, post ' . $id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
	}

	/**
	 * @return array{running:bool,cursor:int,processed:int,regenerated:int,total:int}
	 */
	private static function state(): array {
		$state = get_option( self::STATE );
		$state = is_array( $state ) ? $state : array();
		return array(
			'running'     => ! empty( $state['running'] ),
			'cursor'      => (int) ( $state['cursor'] ?? 0 ),
			'processed'   => (int) ( $state['processed'] ?? 0 ),
			'regenerated' => (int) ( $state['regenerated'] ?? 0 ),
			'total'       => (int) ( $state['total'] ?? 0 ),
		);
	}

	/** add_option() is atomic (unique option name), so only one request gets the lock. */
	private static function lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK ) < self::LOCK_TIMEOUT ) {
			return false;
		}
		delete_option( self::LOCK );
		return add_option( self::LOCK, time(), '', false );
	}

	/**
	 * @return array<int, int> Next published, unprotected posts after the cursor.
	 */
	private function next_ids( int $cursor ): array {
		global $wpdb;
		$types = $this->module->enabled_post_types();
		if ( ! $types ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds placeholders only.
				$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_password = '' AND post_type IN ({$in}) ORDER BY ID LIMIT %d", array_merge( array( $cursor ), $types, array( self::BATCH ) ) )
			)
		);
	}

	private function count_posts(): int {
		global $wpdb;
		$types = $this->module->enabled_post_types();
		if ( ! $types ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in holds placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ({$in})", $types ) );
	}

	/** Remove cached markdown of posts that are gone, unpublished or password protected. */
	private function purge_ineligible(): void {
		global $wpdb;
		$wpdb->query(
			"DELETE c FROM {$wpdb->prefix}uxstudio_ai_markdown_cache c
			 LEFT JOIN {$wpdb->posts} p ON p.ID = c.post_id
			 WHERE p.ID IS NULL OR p.post_status <> 'publish' OR p.post_password <> ''"
		);
	}
}
