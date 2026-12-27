<?php
/**
 * Base of the sources with large data (100 000+ rows).
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * The data is a sequence of STREAMS (post meta, term meta, user meta, a table ...). A stream is
 * counted with COUNT(*) and read with a keyset cursor (`id > cursor ORDER BY id LIMIT n`), so memory
 * per batch is constant. One request runs batches until the time budget is spent, the Runner keeps the
 * small cursor, a reload or a killed request carries on from it.
 *
 * Data goes DIRECTLY into new keys of a feature whose output is still switched off: nothing is staged
 * per id. Therefore a source of this kind must never write a key the live site already reads.
 *
 * Contract of an item returned by read_stream(): `cursor` (positive int, strictly ascending), `key`
 * (unique within the stream, stable between runs), `label` (optional) and whatever the writer needs.
 *
 * Idempotency and rollback: inspect_item() says what would happen, the mapping rows of everything about
 * to be CREATED are written in bulk BEFORE the data (a killed request therefore never leaves data the
 * rollback does not know about), then write_item() stores it. A repeated batch finds the data there
 * (`same`) and records nothing.
 */
abstract class AbstractStreamSource extends AbstractSource {

	/** Items per batch. */
	protected const BATCH = 200;

	/** Up to this many objects verify() checks everything itself, in the same request. */
	protected const SYNC_VERIFY = 500;

	private const VERIFY_PREFIX = 'uxstudio_migration_sverify_';
	private const MAX_PROBLEMS  = 12;
	private const MAX_ERRORS    = 5;
	private const MAX_BAD       = 15;

	/** @var array<string, int> Counts by stream and options, per instance. */
	private array $counts = array();

	/* ── To implement ── */

	/**
	 * Id of the UX1 Studio module the data belongs to (independent of the overlap catalog).
	 */
	abstract protected function module_id(): string;

	/**
	 * Streams in the order they run.
	 *
	 * @param array<string, bool> $options Chosen source options.
	 * @return array<string, string> Stream id => translated plural label.
	 */
	abstract protected function streams( array $options ): array;

	/**
	 * Number of items of a stream (a COUNT query, never a load).
	 *
	 * @param string              $stream  Stream id.
	 * @param array<string, bool> $options Chosen source options.
	 */
	abstract protected function count_stream( string $stream, array $options ): int;

	/**
	 * Up to `$limit` items with `cursor > $after`, ascending. Fewer than `$limit` = the stream ends.
	 * Must throw when the query fails (an empty answer means "finished").
	 *
	 * @param string              $stream  Stream id.
	 * @param int                 $after   Cursor of the last item handled (0 = start).
	 * @param int                 $limit   Max items.
	 * @param array<string, bool> $options Chosen source options.
	 * @return array<int, array<string, mixed>>
	 */
	abstract protected function read_stream( string $stream, int $after, int $limit, array $options ): array;

	/**
	 * What writing the item would do. Reads only.
	 *
	 * @param string               $stream Stream id.
	 * @param array<string, mixed> $item   Item.
	 * @return array{status:string,maps?:array<int, array{0:string,1:string,2?:string}>,message?:string}
	 *         status: `create` (with `maps`: what the rollback has to remove), `same`, `conflict`
	 *         (UX1 Studio has another value, kept) or `skip` (cannot be moved, `message` says why).
	 */
	abstract protected function inspect_item( string $stream, array $item ): array;

	/**
	 * Store an item inspect_item() reported as `create`. Throws on failure.
	 *
	 * @param string               $stream Stream id.
	 * @param array<string, mixed> $item   Item.
	 */
	abstract protected function write_item( string $stream, array $item ): void;

	/* ── Overridable ── */

	/**
	 * Called in a real run for an item nothing is written for, with what inspect_item() returned (a source may
	 * still have to note something for its switch). `create` items do not come here.
	 *
	 * @param string               $stream Stream id.
	 * @param array<string, mixed> $item   Item.
	 * @param array<string, mixed> $result Result of inspect_item().
	 * @param string               $run_id Run id.
	 */
	protected function keep_item( string $stream, array $item, array $result, string $run_id ): void {}

	/**
	 * Undo one mapping row of this source. Override for own row types (for example a merge into an
	 * existing value); the built-in types are postmeta, termmeta, usermeta and tablerow.
	 *
	 * @param string $type Mapping row type.
	 * @param string $id   Mapping row target id.
	 */
	public function revert_row( string $type, string $id ): bool {
		return Revert::one( $type, $id );
	}

	/** Items per batch. */
	protected function batch_size(): int {
		return static::BATCH;
	}

	protected function changes_behavior(): bool {
		return false;
	}

	/* ── Module ── */

	public function target_module(): string {
		return $this->module_id();
	}

	public function match_type(): string {
		$entry = Catalog::entry_for( $this->slug, $this->module_id() );
		return (string) ( $entry['type'] ?? Catalog::TYPE_PARTIAL );
	}

	/* ── Counts ── */

	/**
	 * Counts of the non-empty streams.
	 *
	 * @param array<string, bool> $options Options.
	 * @return array<string, int>
	 */
	private function stream_counts( array $options ): array {
		$out = array();
		foreach ( array_keys( $this->streams( $options ) ) as $stream ) {
			$key = $stream . '|' . implode( ',', array_keys( array_filter( $options ) ) );
			if ( ! isset( $this->counts[ $key ] ) ) {
				$this->counts[ $key ] = $this->count_stream( (string) $stream, $options );
			}
			$out[ (string) $stream ] = $this->counts[ $key ];
		}
		return $out;
	}

	public function forget(): void {
		$this->counts = array();
		parent::forget();
	}

	protected function data_plan( array $options ): array {
		$labels = $this->streams( $options );
		$rows   = array();
		foreach ( $this->stream_counts( $options ) as $stream => $count ) {
			$rows[] = array(
				'key'   => $stream,
				'label' => (string) $labels[ $stream ],
				'count' => $count,
			);
		}
		return $rows;
	}

	protected function data_total( array $options ): int {
		return (int) array_sum( $this->stream_counts( $options ) );
	}

	protected function has_data(): bool {
		return parent::has_data() || $this->data_total( $this->default_options() ) > 0;
	}

	/* ── Batches ── */

	/**
	 * Read the next batch and move the position. Skips over finished streams.
	 *
	 * @param array{stream:int,after:int}  $position Position, updated in place.
	 * @param array<int, string>           $ids      Stream ids.
	 * @param array<string, bool>          $options  Options.
	 * @return array{0:string,1:array<int, array<string, mixed>>} Stream id and items.
	 */
	private function next_batch( array &$position, array $ids, array $options ): array {
		$stream = $ids[ $position['stream'] ];
		$limit  = max( 1, $this->batch_size() );
		$items  = $this->read_stream( $stream, $position['after'], $limit, $options );
		$last   = $position['after'];
		foreach ( $items as $item ) {
			if ( (int) ( $item['cursor'] ?? 0 ) <= $last ) {
				// Without a strictly rising cursor the run would never end.
				throw new \RuntimeException( 'Stream "' . $stream . '" returned items out of cursor order.' );
			}
			$last = (int) $item['cursor'];
		}
		if ( count( $items ) < $limit ) {
			$position = array(
				'stream' => $position['stream'] + 1,
				'after'  => 0,
			);
		} else {
			$position['after'] = $last;
		}
		return array( $stream, $items );
	}

	/**
	 * Inspect, record and write one batch.
	 *
	 * @param string                           $stream  Stream id.
	 * @param array<int, array<string, mixed>> $items   Items.
	 * @param string                           $run_id  Run id.
	 * @param bool                             $dry_run Write nothing.
	 * @param array<string, mixed>             $cursor  Running totals, updated in place.
	 * @param string[]                         $errors  Errors of this request, appended.
	 * @return array{written:int,unchanged:int}
	 */
	private function process( string $stream, array $items, string $run_id, bool $dry_run, array &$cursor, array &$errors ): array {
		$written = 0;
		$same    = 0;
		$todo    = array();
		$maps    = array();
		$count   = static function ( string $status ) use ( &$cursor, $stream ): void {
			$cursor['stats'][ $stream ][ $status ] = (int) ( $cursor['stats'][ $stream ][ $status ] ?? 0 ) + 1;
		};
		$problem = function ( array $item, string $message ) use ( &$cursor ): void {
			if ( '' !== $message && count( $cursor['problems'] ) < self::MAX_PROBLEMS ) {
				$cursor['problems'][] = (string) ( $item['label'] ?? $item['key'] ) . ': ' . $message;
			}
		};
		$fail    = function ( array $item, \Throwable $e ) use ( &$cursor, &$errors, $count, $problem ): void {
			$count( 'error' );
			$problem( $item, $e->getMessage() );
			if ( (int) $cursor['errors'] < self::MAX_ERRORS ) {
				++$cursor['errors'];
				$errors[] = $e->getMessage();
			}
		};

		foreach ( $items as $item ) {
			try {
				$res = $this->inspect_item( $stream, $item );
			} catch ( \Throwable $e ) {
				$fail( $item, $e );
				continue;
			}
			if ( ! $dry_run && 'create' !== ( $res['status'] ?? 'skip' ) ) {
				try {
					$this->keep_item( $stream, $item, $res, $run_id );
				} catch ( \Throwable $e ) {
					$fail( $item, $e );
					continue;
				}
			}
			switch ( (string) ( $res['status'] ?? 'skip' ) ) {
				case 'create':
					$todo[] = $item;
					foreach ( array_values( (array) ( $res['maps'] ?? array() ) ) as $n => $map ) {
						// A third element keeps the row of this run apart from the same object's row of another run.
						$maps[] = array( $stream . ':' . $item['key'] . ( $n > 0 ? '#' . $n : '' ) . ( $map[2] ?? '' ), (string) $map[0], (string) $map[1] );
					}
					break;
				case 'same':
					++$same;
					$count( 'unchanged' );
					break;
				case 'conflict':
					++$same;
					$count( 'skipped' );
					$problem( $item, __( 'UX1 Studio already has a different value here, it is kept.', 'ux-studio' ) );
					break;
				default:
					++$same;
					$count( 'skipped' );
					$problem( $item, (string) ( $res['message'] ?? '' ) );
			}
		}

		if ( ! $dry_run && $maps && ! MigrationMap::put_many( $this->slug, $maps, $run_id ) ) {
			// No record, no write: the rollback could not remove the data.
			throw new \RuntimeException( __( 'The list of created items could not be saved, nothing more was written.', 'ux-studio' ) );
		}
		foreach ( $todo as $item ) {
			try {
				if ( ! $dry_run ) {
					$this->write_item( $stream, $item );
				}
				++$written;
				$count( 'created' );
			} catch ( \Throwable $e ) {
				$fail( $item, $e );
			}
		}
		return array(
			'written'   => $written,
			'unchanged' => $same,
		);
	}

	public function migrate( array $state, bool $dry_run ): array {
		$options = (array) ( $state['options'] ?? array() ) + $this->default_options();
		$cursor  = $state['cursor'] ?? null;
		$total   = $this->data_total( $options );

		if ( null === $cursor ) {
			$result = $this->migrate_settings( $state, $dry_run );
			if ( 0 === $total ) {
				return $result;
			}
			return array(
				'done'      => false,
				'progress'  => 0,
				'total'     => $total,
				'processed' => 0,
				'cursor'    => array(
					'stream'   => 0,
					'after'    => 0,
					'seen'     => 0,
					'stats'    => array(),
					'problems' => array(),
					'errors'   => 0,
				),
			) + $result;
		}

		$cursor   = (array) $cursor;
		$ids      = array_map( 'strval', array_keys( $this->streams( $options ) ) );
		$position = array(
			'stream' => (int) $cursor['stream'],
			'after'  => (int) $cursor['after'],
		);
		$written  = 0;
		$same     = 0;
		$errors   = array();
		$deadline = Budget::deadline();
		$cached   = function_exists( 'wp_suspend_cache_addition' ) ? wp_suspend_cache_addition( true ) : null;
		try {
			if ( ! $dry_run ) {
				$this->prepare_data();
			}
			while ( $position['stream'] < count( $ids ) ) {
				list( $stream, $items ) = $this->next_batch( $position, $ids, $options );
				$done                   = $this->process( $stream, $items, (string) ( $state['run_id'] ?? '' ), $dry_run, $cursor, $errors );
				$written               += $done['written'];
				$same                  += $done['unchanged'];
				$cursor['seen']        += count( $items );
				if ( Budget::now() >= $deadline ) {
					break;
				}
			}
		} finally {
			if ( null !== $cached ) {
				wp_suspend_cache_addition( false );
			}
		}

		$finished = $position['stream'] >= count( $ids );
		$cursor   = array_merge( $cursor, $position );
		$seen     = (int) $cursor['seen'];
		return array(
			'done'      => $finished,
			'progress'  => $finished ? 100 : (int) min( 99, floor( 100 * $seen / max( 1, $total ) ) ),
			'total'     => $total,
			'processed' => $finished ? max( $seen, $total ) : $seen,
			'written'   => $written,
			'unchanged' => $same,
			'staged'    => 0,
			'cursor'    => $cursor,
			'items'     => $finished ? $this->stream_rows( (array) $cursor['stats'], (array) $cursor['problems'], $options ) : array(),
			'errors'    => $errors,
		);
	}

	/**
	 * Result rows of a finished data phase, one per stream plus the first problems.
	 *
	 * @param array<string, array<string, int>> $stats    Counts per stream and status.
	 * @param string[]                          $problems Problems.
	 * @param array<string, bool>               $options  Options.
	 * @return array<int, array<string, mixed>>
	 */
	private function stream_rows( array $stats, array $problems, array $options ): array {
		$labels = $this->streams( $options );
		$texts  = array(
			'created'   => __( 'created', 'ux-studio' ),
			'unchanged' => __( 'already there', 'ux-studio' ),
			'skipped'   => __( 'skipped', 'ux-studio' ),
			'error'     => __( 'failed', 'ux-studio' ),
		);
		$row    = static fn( string $key, string $label, string $to, bool $write, bool $dropped ): array => array(
			'module'  => '',
			'key'     => $key,
			'label'   => $label,
			'secret'  => false,
			'from'    => '',
			'to'      => $to,
			'changed' => $write,
			'write'   => $write,
			'dropped' => $dropped,
			'staged'  => false,
			'origin'  => $key,
			'target'  => $key,
		);
		$rows   = array();
		foreach ( $stats as $stream => $counts ) {
			$parts = array();
			foreach ( $texts as $status => $text ) {
				if ( ! empty( $counts[ $status ] ) ) {
					$parts[] = $counts[ $status ] . ' ' . $text;
				}
			}
			$rows[] = $row( 'data:' . $stream, (string) ( $labels[ $stream ] ?? $stream ), implode( ', ', $parts ), ! empty( $counts['created'] ), false );
		}
		foreach ( $problems as $i => $text ) {
			$rows[] = $row( 'problem:' . $i, __( 'Skipped', 'ux-studio' ), (string) $text, false, true );
		}
		return $rows;
	}

	/* ── Verification ── */

	/**
	 * Is one item correctly in UX1 Studio?
	 *
	 * @param string               $stream Stream id.
	 * @param array<string, mixed> $item   Item.
	 * @return array{ok:bool,detail:string}
	 */
	protected function verify_stream_item( string $stream, array $item ): array {
		$status = (string) ( $this->inspect_item( $stream, $item )['status'] ?? 'skip' );
		if ( 'create' === $status ) {
			return array(
				'ok'     => false,
				'detail' => __( 'The value is not in UX1 Studio.', 'ux-studio' ),
			);
		}
		if ( 'conflict' === $status ) {
			return array(
				'ok'     => false,
				'detail' => __( 'UX1 Studio has a different value here.', 'ux-studio' ),
			);
		}
		return array(
			'ok'     => true,
			'detail' => '',
		);
	}

	/** Option holding the verification of this source. */
	private function verify_option(): string {
		return self::VERIFY_PREFIX . $this->slug;
	}

	/** Forget the verification (a new run or a rollback changed the data). */
	public function reset_verify(): void {
		delete_option( $this->verify_option() );
	}

	/** Whether a finished verification is stored or none is needed. */
	public function is_verified(): bool {
		$state = get_option( $this->verify_option(), null );
		return ( is_array( $state ) && ! empty( $state['done'] ) )
			|| $this->data_total( Runner::options_of( $this->slug ) + $this->default_options() ) <= static::SYNC_VERIFY;
	}

	/**
	 * One request of the verification.
	 *
	 * @param bool $restart Start from the beginning.
	 * @return array{done:bool,progress:int,processed:int,total:int,checks:array<int, array<string, mixed>>}
	 */
	public function verify_step( bool $restart ): array {
		$this->forget();
		$options = Runner::options_of( $this->slug ) + $this->default_options();
		$total   = $this->data_total( $options );
		$state   = $restart ? null : get_option( $this->verify_option(), null );
		if ( ! is_array( $state ) ) {
			$mapping = $this->mapping();
			$state   = array(
				'done'   => false,
				'stream' => 0,
				'after'  => 0,
				'seen'   => 0,
				'ok'     => 0,
				'failed' => 0,
				'bad'    => array(),
				'checks' => $mapping->is_empty() ? array() : SettingsWriter::verify( $mapping ),
			);
		}
		if ( empty( $state['done'] ) ) {
			$state = $this->verify_batches( $state, $options );
			update_option( $this->verify_option(), $state, false );
		}
		$done = ! empty( $state['done'] );
		return array(
			'done'      => $done,
			'progress'  => $done ? 100 : (int) min( 99, floor( 100 * $state['seen'] / max( 1, $total ) ) ),
			'processed' => (int) $state['seen'],
			'total'     => max( $total, (int) $state['seen'] ),
			'checks'    => $done ? $state['checks'] : array(),
		);
	}

	/**
	 * Verification batches within the time budget.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param array<string, bool>  $options Options.
	 * @return array<string, mixed>
	 */
	private function verify_batches( array $state, array $options ): array {
		$ids      = array_map( 'strval', array_keys( $this->streams( $options ) ) );
		$position = array(
			'stream' => (int) $state['stream'],
			'after'  => (int) $state['after'],
		);
		$deadline = Budget::deadline();
		$cached   = function_exists( 'wp_suspend_cache_addition' ) ? wp_suspend_cache_addition( true ) : null;
		try {
			while ( $position['stream'] < count( $ids ) ) {
				list( $stream, $items ) = $this->next_batch( $position, $ids, $options );
				foreach ( $items as $item ) {
					try {
						$res = $this->verify_stream_item( $stream, $item );
					} catch ( \Throwable $e ) {
						$res = array(
							'ok'     => false,
							'detail' => $e->getMessage(),
						);
					}
					if ( $res['ok'] ) {
						++$state['ok'];
						continue;
					}
					++$state['failed'];
					if ( count( $state['bad'] ) < self::MAX_BAD ) {
						$state['bad'][] = array(
							'label'  => (string) ( $item['label'] ?? $item['key'] ),
							'detail' => (string) $res['detail'],
						);
					}
				}
				$state['seen'] += count( $items );
				if ( Budget::now() >= $deadline ) {
					break;
				}
			}
		} finally {
			if ( null !== $cached ) {
				wp_suspend_cache_addition( false );
			}
		}
		$state = array_merge( $state, $position );
		if ( $position['stream'] < count( $ids ) ) {
			return $state;
		}

		$state['done'] = true;
		if ( $state['seen'] > 0 ) {
			$state['checks'][] = array(
				'id'     => 'data',
				'label'  => __( 'Items', 'ux-studio' ),
				'ok'     => 0 === $state['failed'],
				'detail' => sprintf(
					/* translators: 1: number of objects found in UX1 Studio, 2: number of objects in the old plugin. */
					__( '%1$d of %2$d found in UX1 Studio', 'ux-studio' ),
					$state['ok'],
					$state['ok'] + $state['failed']
				),
			);
			foreach ( $state['bad'] as $i => $row ) {
				$state['checks'][] = array(
					'id'     => 'data-bad:' . $i,
					'label'  => $row['label'],
					'ok'     => false,
					'detail' => $row['detail'],
				);
			}
		}
		if ( ! $state['checks'] ) {
			$state['checks'][] = array(
				'id'     => 'nothing',
				'label'  => __( 'Nothing to compare', 'ux-studio' ),
				'ok'     => true,
				'detail' => '',
			);
		}
		return $state;
	}

	/**
	 * Small sources are checked here and now. Large ones answer from the chunked verification; until it has
	 * finished the transfer counts as incomplete, so the switch keeps the old plugin active.
	 */
	public function verify(): array {
		$this->forget();
		if ( $this->data_total( Runner::options_of( $this->slug ) + $this->default_options() ) <= static::SYNC_VERIFY ) {
			$step = $this->verify_step( true );
			while ( ! $step['done'] ) {
				$step = $this->verify_step( false );
			}
			return $step['checks'];
		}
		$state = get_option( $this->verify_option(), null );
		if ( is_array( $state ) && ! empty( $state['done'] ) ) {
			return $state['checks'];
		}
		return array(
			array(
				'id'     => 'data:pending',
				'label'  => __( 'Items', 'ux-studio' ),
				'ok'     => false,
				'detail' => __( 'The data has not been checked yet. Open the run in the history and let the check finish.', 'ux-studio' ),
			),
		);
	}

	/* ── Keyset readers for WordPress meta and plugin tables ── */

	/**
	 * Number of objects having meta with a key prefix.
	 *
	 * @param string $meta_type `post`, `term` or `user`.
	 * @param string $prefix    Meta key prefix.
	 */
	protected function count_meta_objects( string $meta_type, string $prefix ): int {
		global $wpdb;
		list( $table, $column ) = $this->meta_table( $meta_type );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed core table and column.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT {$column}) FROM {$table} WHERE meta_key LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		$this->check_query();
		return $count;
	}

	/**
	 * One page of objects with their meta of a key prefix. Orphans of deleted objects are included
	 * (inspect_item() answers `skip` for them). Objects inside serialized values are dropped.
	 *
	 * @param string $meta_type `post`, `term` or `user`.
	 * @param string $prefix    Meta key prefix.
	 * @param int    $after     Last object id handled.
	 * @param int    $limit     Max objects.
	 * @return array<int, array{cursor:int,key:string,id:int,meta:array<string, mixed>}>
	 */
	protected function read_meta_objects( string $meta_type, string $prefix, int $after, int $limit ): array {
		global $wpdb;
		list( $table, $column ) = $this->meta_table( $meta_type );
		$like                   = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed core table and column, integer list.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$column} FROM {$table} WHERE meta_key LIKE %s AND {$column} > %d ORDER BY {$column} LIMIT %d", $like, $after, $limit ) ) );
		$this->check_query();
		if ( ! $ids ) {
			return array();
		}
		$list = implode( ',', $ids );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$column} AS object_id, meta_key, meta_value FROM {$table} WHERE {$column} IN ({$list}) AND meta_key LIKE %s", $like ), ARRAY_A );
		// phpcs:enable
		$this->check_query();
		$meta = array();
		foreach ( $rows as $row ) {
			$meta[ (int) $row['object_id'] ][ (string) $row['meta_key'] ] = self::decode( (string) $row['meta_value'] );
		}
		return array_map(
			static fn( int $id ): array => array(
				'cursor' => $id,
				'key'    => (string) $id,
				'id'     => $id,
				'meta'   => $meta[ $id ] ?? array(),
			),
			$ids
		);
	}

	/**
	 * Number of rows of a plugin table (0 when it does not exist).
	 *
	 * @param string $table Table without the WordPress prefix.
	 */
	protected function count_rows( string $table ): int {
		global $wpdb;
		$real = $wpdb->prefix . preg_replace( '/[^a-z0-9_]/i', '', $table );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $real ) ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- validated table name.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$real}" );
		$this->check_query();
		return $count;
	}

	/**
	 * One page of table rows by a numeric key.
	 *
	 * @param string $table  Table without the WordPress prefix.
	 * @param string $id_col Primary key column.
	 * @param int    $after  Last id handled.
	 * @param int    $limit  Max rows.
	 * @return array<int, array{cursor:int,key:string,row:array<string, mixed>}>
	 */
	protected function read_rows( string $table, string $id_col, int $after, int $limit ): array {
		global $wpdb;
		$real   = $wpdb->prefix . preg_replace( '/[^a-z0-9_]/i', '', $table );
		$column = (string) preg_replace( '/[^a-z0-9_]/i', '', $id_col );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- validated names.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$real} WHERE {$column} > %d ORDER BY {$column} LIMIT %d", $after, $limit ), ARRAY_A );
		$this->check_query();
		return array_map(
			static fn( array $row ): array => array(
				'cursor' => (int) $row[ $column ],
				'key'    => (string) (int) $row[ $column ],
				'row'    => $row,
			),
			$rows
		);
	}

	/**
	 * Meta table and object column of a type.
	 *
	 * @param string $meta_type `post`, `term` or `user`.
	 * @return array{0:string,1:string}
	 */
	private function meta_table( string $meta_type ): array {
		global $wpdb;
		switch ( $meta_type ) {
			case 'term':
				return array( $wpdb->termmeta, 'term_id' );
			case 'user':
				return array( $wpdb->usermeta, 'user_id' );
			default:
				return array( $wpdb->postmeta, 'post_id' );
		}
	}

	/** A failed query must not look like the end of a stream. */
	private function check_query(): void {
		global $wpdb;
		if ( ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( (string) $wpdb->last_error );
		}
	}

	/**
	 * Foreign meta value: serialized data only as plain arrays / scalars, never objects.
	 *
	 * @param string $value Stored value.
	 * @return mixed
	 */
	protected static function decode( string $value ) {
		if ( ! preg_match( '/^(a:\d+:\{|s:\d+:"|i:-?\d+;|b:[01];|d:[^;]+;|N;|O:\d+:"|C:\d+:")/', $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- no classes are instantiated.
		$out = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( false === $out && 'b:0;' !== $value ) {
			return $value;
		}
		return $out instanceof \__PHP_Incomplete_Class ? '' : $out;
	}
}
