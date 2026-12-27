<?php
/**
 * Bulk jobs and proposals: AI writes rows, a person approves them, only then the site changes.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Core\DB;
use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Kinds: generate (the queue asks the AI), proposal (rows handed in by chat or MCP), action (one operation that
 * waits for approval, see Proposals).
 *
 * Job status: scanning, running, paused, review, applying, done, cancelled, rejected.
 * Item status: pending, proposed, approved, applying, applied, reverted, rejected, skipped, failed, conflict.
 */
final class Jobs {

	public const QUEUE_JOB = 'ai_job';

	private const SCAN_BATCH    = 100;
	private const OBJECT_BATCH  = 3;
	private const APPLY_BATCH   = 50;
	/** Seconds after which a claimed row counts as left behind by a request that died. */
	private const STALE_APPLY   = 240;
	private const TIME_BUDGET   = 15;
	private const PROMPT_TOKENS = 700;
	private const OUTPUT_TOKENS = 120;

	/** @var callable|null Test seam: fn(): Suggester. */
	private static $factory = null;

	public static function set_suggester_factory( ?callable $factory ): void {
		self::$factory = $factory;
	}

	public static function suggester( string $model = '' ): Suggester {
		return self::$factory ? ( self::$factory )() : new Suggester( null, $model );
	}

	public static function ensure(): void {
		DB::ensure_module_tables(
			'seo-jobs',
			1,
			static function (): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_jobs (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						kind VARCHAR(12) NOT NULL,
						status VARCHAR(12) NOT NULL,
						user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						params LONGTEXT NULL,
						scan_cursor BIGINT UNSIGNED NOT NULL DEFAULT 0,
						scanned INT UNSIGNED NOT NULL DEFAULT 0,
						calls INT UNSIGNED NOT NULL DEFAULT 0,
						input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
						output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
						message TEXT NULL,
						created_at DATETIME NOT NULL,
						updated_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						KEY status (status),
						KEY user_id (user_id)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_job_items (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						job_id BIGINT UNSIGNED NOT NULL,
						object_type VARCHAR(12) NOT NULL,
						object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						field VARCHAR(100) NOT NULL,
						old_value LONGTEXT NULL,
						old_source VARCHAR(10) NOT NULL DEFAULT '',
						new_value LONGTEXT NULL,
						status VARCHAR(12) NOT NULL,
						flags TEXT NULL,
						error VARCHAR(500) NOT NULL DEFAULT '',
						updated_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						KEY job_status (job_id,status),
						KEY job_object (job_id,object_type,object_id)
					) {$charset};"
				);
			}
		);
	}

	private static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_seo_jobs';
	}

	private static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_seo_job_items';
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/** Prices in USD per million tokens (a rough, adjustable assumption). */
	public static function prices(): array {
		return array(
			'input'  => (float) Config::get( 'ai.price_input', 3 ),
			'output' => (float) Config::get( 'ai.price_output', 15 ),
		);
	}

	private static function cost( int $input, int $output ): float {
		$p = self::prices();
		return round( ( $input * $p['input'] + $output * $p['output'] ) / 1000000, 4 );
	}

	/** Validated parameters of a generate job. */
	public static function clean_params( array $in ): array {
		$filter = Finder::clean( (array) ( $in['filter'] ?? $in ) );
		$fields = 'attachment' === $filter['object_type']
			? array( 'alt' )
			: array_values( array_intersect( array( 'title', 'description', 'og_title', 'og_description', 'keywords' ), (array) ( $in['fields'] ?? array( 'title', 'description' ) ) ) );
		if ( ! $fields ) {
			throw new AiError( 'invalid_fields', __( 'Choose what should be written.', 'ux-studio' ) );
		}
		$rules = array();
		if ( ! empty( $in['rules_id'] ) ) {
			$rules = Rules::find( sanitize_key( (string) $in['rules_id'] ) );
			if ( null === $rules ) {
				throw new AiError( 'invalid_rules', __( 'The rule set does not exist.', 'ux-studio' ), 404 );
			}
		}
		if ( is_array( $in['rules'] ?? null ) && $in['rules'] ) {
			$rules = Rules::clean( $in['rules'] );
		}
		return array(
			'filter'         => $filter,
			'fields'         => $fields,
			'rules'          => $rules,
			'include_manual' => ! empty( $in['include_manual'] ),
			'limit_items'    => max( 1, min( 5000, (int) ( $in['limit_items'] ?? 500 ) ) ),
			'limit_cost'     => max( 0.0, (float) ( $in['limit_cost'] ?? 0 ) ),
		);
	}

	/** Count and cost before anything is started. No AI request is made. */
	public static function estimate( array $input ): array {
		$params = self::clean_params( $input );
		$count  = min( $params['limit_items'], Finder::count( $params['filter'] ) );
		$chars  = 0;
		$sample = $count ? Finder::page( $params['filter'], 0, 10 )['ids'] : array();
		foreach ( $sample as $id ) {
			$source = Source::for_object( $params['filter']['object_type'], $id );
			$chars += mb_strlen( $source['content'] . $source['title'] );
		}
		$in  = $count * ( self::PROMPT_TOKENS + (int) ( $sample ? $chars / count( $sample ) / 4 : 0 ) );
		$out = $count * self::OUTPUT_TOKENS * count( $params['fields'] );
		return array(
			'count'         => $count,
			'requests'      => $count,
			'input_tokens'  => $in,
			'output_tokens' => $out,
			'cost_usd'      => self::cost( $in, $out ),
			'prices'        => self::prices(),
		);
	}

	public static function create( array $input, int $user_id ): array {
		if ( ! Config::get( 'enabled', false ) ) {
			throw new AiError( 'seo_off', __( 'Switch SEO on first: bulk jobs need its index and background queue.', 'ux-studio' ), 409 );
		}
		$params = self::clean_params( $input );
		$id     = self::insert_job( 'generate', 'scanning', $user_id, $params );
		self::push( $id );
		return self::get( $id );
	}

	/** A job row; used by Proposals too. */
	public static function insert_job( string $kind, string $status, int $user_id, array $params ): int {
		self::ensure();
		global $wpdb;
		$wpdb->insert(
			self::jobs_table(),
			array(
				'kind'       => $kind,
				'status'     => $status,
				'user_id'    => $user_id,
				'params'     => (string) wp_json_encode( $params ),
				'created_at' => self::now(),
				'updated_at' => self::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** An item row. */
	public static function insert_item( int $job_id, string $type, int $id, string $field, string $status, string $old, string $new = '', array $flags = array(), string $error = '' ): int {
		global $wpdb;
		$wpdb->insert(
			self::items_table(),
			array(
				'job_id'      => $job_id,
				'object_type' => $type,
				'object_id'   => $id,
				'field'       => $field,
				'old_value'   => $old,
				'old_source'  => Writer::source( $type, $id ),
				'new_value'   => $new,
				'status'      => $status,
				'flags'       => $flags ? (string) wp_json_encode( $flags ) : '',
				'error'       => $error,
				'updated_at'  => self::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private static function update_item( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::items_table(), $data + array( 'updated_at' => self::now() ), array( 'id' => $id ) );
	}

	/**
	 * @param string[] $from Change only when the job is in one of these states.
	 */
	public static function set_status( int $id, string $status, string $message = '', array $from = array() ): bool {
		global $wpdb;
		$table = self::jobs_table();
		$where = 'id = %d';
		$args  = array( $status, $message, self::now(), $id );
		if ( $from ) {
			$where .= ' AND status IN (' . implode( ',', array_fill( 0, count( $from ), '%s' ) ) . ')';
			$args   = array_merge( $args, $from );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, message = %s, updated_at = %s WHERE {$where}", $args ) );
	}

	/** @return array<string, mixed>|null Raw job with decoded params. */
	public static function row( int $id ): ?array {
		self::ensure();
		global $wpdb;
		$table = self::jobs_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$row['params'] = (array) json_decode( (string) $row['params'], true );
		return $row;
	}

	private static function require_row( int $id ): array {
		$row = self::row( $id );
		if ( ! $row ) {
			throw new AiError( 'not_found', __( 'The job was not found.', 'ux-studio' ), 404 );
		}
		return $row;
	}

	/** Job with counts per item status and the money spent. */
	public static function get( int $id ): array {
		$row = self::require_row( $id );
		global $wpdb;
		$table  = self::items_table();
		$counts = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$table} WHERE job_id = %d GROUP BY status", $id ), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$counts[ $c['status'] ] = (int) $c['n'];
		}
		return array(
			'id'            => (int) $row['id'],
			'kind'          => $row['kind'],
			'status'        => $row['status'],
			'user_id'       => (int) $row['user_id'],
			'params'        => $row['params'],
			'counts'        => (object) $counts,
			'total'         => array_sum( $counts ),
			'requests'      => (int) $row['calls'],
			'input_tokens'  => (int) $row['input_tokens'],
			'output_tokens' => (int) $row['output_tokens'],
			'cost_usd'      => self::cost( (int) $row['input_tokens'], (int) $row['output_tokens'] ),
			'message'       => (string) $row['message'],
			'created_at'    => $row['created_at'],
			'updated_at'    => $row['updated_at'],
		);
	}

	/** Newest jobs. */
	public static function all( int $limit = 30 ): array {
		self::ensure();
		global $wpdb;
		$table = self::jobs_table();
		$ids   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, min( 100, $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( static fn ( $id ): array => self::get( (int) $id ), $ids );
	}

	/** Items of a job, keyset paged by item id. */
	public static function items( int $job_id, string $status = '', int $after = 0, int $limit = 50 ): array {
		self::ensure();
		global $wpdb;
		$table = self::items_table();
		$where = 'job_id = %d AND id > %d';
		$args  = array( $job_id, $after );
		if ( '' !== $status ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		$args[] = max( 1, min( 500, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id LIMIT %d", $args ), ARRAY_A );
		return array_map( array( self::class, 'item_shape' ), $rows );
	}

	private static function item_shape( array $row ): array {
		$type  = (string) $row['object_type'];
		$id    = (int) $row['object_id'];
		$label = 'settings' === $type ? (string) $row['field'] : '';
		$url   = '';
		if ( 'term' === $type ) {
			$term  = get_term( $id );
			$label = $term instanceof \WP_Term ? $term->name : '#' . $id;
		} elseif ( 'settings' !== $type ) {
			$label = (string) get_the_title( $id );
			$url   = (string) get_permalink( $id );
		}
		return array(
			'id'          => (int) $row['id'],
			'job_id'      => (int) $row['job_id'],
			'object_type' => $type,
			'object_id'   => $id,
			'label'       => html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ),
			'url'         => $url,
			'field'       => (string) $row['field'],
			// The focus keyword, for the score shown next to the texts.
			'keyword'     => in_array( $type, array( 'post', 'term' ), true ) ? trim( explode( ',', Writer::read( $type, $id, 'keywords' ) )[0] ) : '',
			'old'         => (string) $row['old_value'],
			'new'         => (string) $row['new_value'],
			'status'      => (string) $row['status'],
			'flags'       => (array) json_decode( (string) $row['flags'], true ),
			'error'       => (string) $row['error'],
		);
	}

	private static function push( int $id, int $delay = 0 ): void {
		Queue::push( self::QUEUE_JOB, (string) $id, array( 'job_id' => $id ), $delay );
	}

	/** Next step of writing: at once while rows wait, later when only rows claimed by another request are left. */
	private static function push_apply( int $id ): void {
		self::push( $id, self::items( $id, 'approved', 0, 1 ) ? 0 : 60 );
	}

	/** Queue handler: one step of one job. Failures are stored on the job, never thrown to the queue. */
	public static function run( array $payload ): bool {
		$id  = (int) ( $payload['job_id'] ?? 0 );
		$job = self::row( $id );
		if ( ! $job ) {
			return true;
		}
		if ( 'scanning' === $job['status'] ) {
			self::scan( $job );
		} elseif ( 'running' === $job['status'] ) {
			self::generate( $job );
		} elseif ( 'applying' === $job['status'] ) {
			self::apply_batch( $id, self::APPLY_BATCH );
		} else {
			return true;
		}
		$job = self::row( $id );
		if ( $job && in_array( $job['status'], array( 'scanning', 'running' ), true ) ) {
			self::push( $id );
		} elseif ( $job && 'applying' === $job['status'] ) {
			self::push_apply( $id );
		}
		return true;
	}

	private static function scan( array $job ): void {
		global $wpdb;
		$params = $job['params'];
		$filter = $params['filter'];
		$id     = (int) $job['id'];
		$page   = Finder::page( $filter, (int) $job['scan_cursor'], self::SCAN_BATCH );
		$seen   = (int) $job['scanned'];

		foreach ( $page['ids'] as $object ) {
			if ( $seen >= $params['limit_items'] ) {
				$page['cursor'] = 0;
				break;
			}
			$added = false;
			foreach ( $params['fields'] as $field ) {
				$type = $filter['object_type'];
				$old  = Writer::read( $type, $object, $field );
				// A "missing" job never replaces a value that is there.
				if ( $filter['missing'] === $field && '' !== $old ) {
					continue;
				}
				if ( ! $params['include_manual'] && Writer::is_manual( $type, $object, $field ) ) {
					self::insert_item( $id, $type, $object, $field, 'skipped', $old, '', array(), 'manual' );
				} else {
					self::insert_item( $id, $type, $object, $field, 'pending', $old );
					$added = true;
				}
			}
			$seen += $added ? 1 : 0;
		}

		$wpdb->update(
			self::jobs_table(),
			array(
				'scan_cursor' => $page['cursor'] ?: (int) $job['scan_cursor'],
				'scanned'     => $seen,
			),
			array( 'id' => $id )
		);
		if ( 0 === $page['cursor'] ) {
			self::set_status( $id, 'running', '', array( 'scanning' ) );
		}
	}

	private static function generate( array $job ): void {
		global $wpdb;
		$id        = (int) $job['id'];
		$params    = $job['params'];
		$items     = self::items_table();
		$suggester = self::suggester();
		$start     = microtime( true );

		for ( $n = 0; $n < self::OBJECT_BATCH && microtime( true ) - $start < self::TIME_BUDGET; $n++ ) {
			// Re-read: pause and cancel act between two requests.
			$current = self::row( $id );
			if ( ! $current || 'running' !== $current['status'] ) {
				return;
			}
			$next = $wpdb->get_row( $wpdb->prepare( "SELECT object_type, object_id FROM {$items} WHERE job_id = %d AND status = 'pending' ORDER BY id LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $next ) {
				self::set_status( $id, 'review', '', array( 'running' ) );
				return;
			}
			$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, field FROM {$items} WHERE job_id = %d AND status = 'pending' AND object_type = %s AND object_id = %d", $id, $next['object_type'], (int) $next['object_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$limit  = (float) $params['limit_cost'];
			$spent  = self::cost( (int) $current['input_tokens'], (int) $current['output_tokens'] );
			$calls  = (int) $current['calls'];
			// Stop before the request that would cross the limit, judged by the average so far.
			if ( $limit > 0 && $spent + ( $calls ? $spent / $calls : 0 ) >= $limit ) {
				self::set_status( $id, 'paused', __( 'The cost limit of the job was reached.', 'ux-studio' ), array( 'running' ) );
				return;
			}

			try {
				$source = Source::for_object( $next['object_type'], (int) $next['object_id'] );
				try {
					$values = $suggester->meta( $source, array_column( $rows, 'field' ), $params['rules'] );
				} finally {
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::jobs_table() . ' SET calls = calls + 1, input_tokens = input_tokens + %d, output_tokens = output_tokens + %d WHERE id = %d', $suggester->usage['input_tokens'], $suggester->usage['output_tokens'], $id ) );
					$suggester->usage = array(
						'input_tokens'  => 0,
						'output_tokens' => 0,
					);
				}
				foreach ( $rows as $row ) {
					$value = $values[ $row['field'] ];
					self::update_item(
						(int) $row['id'],
						array(
							'status'    => 'proposed',
							'new_value' => $value['text'],
							'flags'     => $value['flags'] ? (string) wp_json_encode( $value['flags'] ) : '',
							'error'     => '',
						)
					);
				}
			} catch ( AiError $e ) {
				// Problems of the account or the key would repeat for every page: stop and keep the rest.
				if ( in_array( $e->error_code, array( 'no_api_key', 'usage_limit', 'provider_error' ), true ) ) {
					self::set_status( $id, 'paused', mb_substr( $e->getMessage(), 0, 500 ), array( 'running' ) );
					return;
				}
				foreach ( $rows as $row ) {
					self::update_item( (int) $row['id'], array( 'status' => 'failed', 'error' => mb_substr( $e->getMessage(), 0, 500 ) ) );
				}
			}
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE job_id = %d AND status = 'pending'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $left ) {
			self::set_status( $id, 'review', '', array( 'running' ) );
		}
	}

	public static function pause( int $id ): array {
		$job = self::require_row( $id );
		if ( in_array( $job['status'], array( 'scanning', 'running' ), true ) ) {
			global $wpdb;
			$params                  = $job['params'];
			$params['resume_status'] = $job['status'];
			$wpdb->update( self::jobs_table(), array( 'params' => (string) wp_json_encode( $params ) ), array( 'id' => $id ) );
			self::set_status( $id, 'paused' );
		}
		return self::get( $id );
	}

	public static function resume( int $id ): array {
		$job = self::require_row( $id );
		if ( 'paused' === $job['status'] ) {
			$to = 'scanning' === ( $job['params']['resume_status'] ?? '' ) ? 'scanning' : 'running';
			self::set_status( $id, $to );
			self::push( $id );
		}
		return self::get( $id );
	}

	public static function cancel( int $id ): array {
		$job = self::require_row( $id );
		if ( in_array( $job['status'], array( 'scanning', 'running', 'paused', 'review' ), true ) ) {
			global $wpdb;
			$items = self::items_table();
			$wpdb->query( $wpdb->prepare( "UPDATE {$items} SET status = 'skipped', error = 'cancelled' WHERE job_id = %d AND status IN ('pending','proposed')", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::set_status( $id, 'cancelled' );
		}
		return self::get( $id );
	}

	/** Failed items go back to the queue. */
	public static function retry( int $id ): array {
		$job = self::require_row( $id );
		if ( 'generate' === $job['kind'] && in_array( $job['status'], array( 'review', 'paused', 'done', 'running' ), true ) ) {
			global $wpdb;
			$items = self::items_table();
			$n     = $wpdb->query( $wpdb->prepare( "UPDATE {$items} SET status = 'pending', error = '' WHERE job_id = %d AND status = 'failed'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $n ) {
				self::set_status( $id, 'running' );
				self::push( $id );
			}
		}
		return self::get( $id );
	}

	/** @return int[] */
	private static function ids( $value ): array {
		return array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $value ) ) ) ), 0, 5000 );
	}

	/**
	 * A person's approval. Only the named rows (or all proposed ones when $item_ids is null).
	 *
	 * @param int[]|null          $item_ids Rows.
	 * @param array<int, string> $edits    Item id => value changed by the person.
	 */
	public static function approve( int $job_id, ?array $item_ids = null, array $edits = array() ): array {
		$job = self::require_row( $job_id );
		if ( ! in_array( $job['status'], array( 'review', 'applying', 'done', 'paused', 'running' ), true ) ) {
			throw new AiError( 'invalid_status', __( 'This job cannot be approved any more.', 'ux-studio' ), 409 );
		}
		$wanted   = null === $item_ids ? null : self::ids( $item_ids );
		$approved = 0;
		$denied   = 0;
		$after    = 0;
		do {
			$batch = self::items( $job_id, 'proposed', $after, 200 );
			foreach ( $batch as $item ) {
				$after = $item['id'];
				if ( null !== $wanted && ! in_array( $item['id'], $wanted, true ) ) {
					continue;
				}
				if ( ! Writer::can( $item['object_type'], $item['object_id'] ) ) {
					++$denied;
					continue;
				}
				$data = array( 'status' => 'approved' );
				if ( isset( $edits[ $item['id'] ] ) && is_string( $edits[ $item['id'] ] ) && $edits[ $item['id'] ] !== $item['new'] ) {
					$data['new_value'] = $edits[ $item['id'] ];
					$data['flags']     = (string) wp_json_encode( array( array( 'type' => 'edited', 'value' => '' ) ) );
				}
				self::update_item( $item['id'], $data );
				++$approved;
			}
		} while ( $batch );

		if ( $approved ) {
			$resume = in_array( $job['status'], array( 'running', 'paused' ), true ) ? $job['status'] : '';
			global $wpdb;
			$params = $job['params'];
			if ( $resume ) {
				$params['after_apply'] = $resume;
				$wpdb->update( self::jobs_table(), array( 'params' => (string) wp_json_encode( $params ) ), array( 'id' => $job_id ) );
			}
			self::set_status( $job_id, 'applying' );
			// Queued before anything is written: should this request die, the worker finishes the job.
			self::push( $job_id, self::STALE_APPLY + 30 );
			if ( self::apply_batch( $job_id, self::APPLY_BATCH ) ) {
				self::push_apply( $job_id );
			}
		}
		return array(
			'approved' => $approved,
			'denied'   => $denied,
			'job'      => self::get( $job_id ),
		);
	}

	public static function reject( int $job_id, ?array $item_ids = null ): array {
		self::require_row( $job_id );
		$wanted = null === $item_ids ? null : self::ids( $item_ids );
		$after  = 0;
		do {
			$batch = self::items( $job_id, 'proposed', $after, 200 );
			foreach ( $batch as $item ) {
				$after = $item['id'];
				if ( null === $wanted || in_array( $item['id'], $wanted, true ) ) {
					self::update_item( $item['id'], array( 'status' => 'rejected' ) );
				}
			}
		} while ( $batch );
		if ( ! self::items( $job_id, 'proposed', 0, 1 ) ) {
			self::set_status( $job_id, null === $item_ids ? 'rejected' : 'done', '', array( 'review' ) );
		}
		return self::get( $job_id );
	}

	/**
	 * Rows a request claimed and never finished (fatal error, time limit) go back to `approved`, once: a row whose
	 * writing kills the request twice fails instead of being tried for ever.
	 */
	private static function recover( int $job_id ): void {
		global $wpdb;
		$table = self::items_table();
		$limit = gmdate( 'Y-m-d H:i:s', time() - self::STALE_APPLY );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', error = %s, updated_at = %s WHERE job_id = %d AND status = 'applying' AND error = 'interrupted' AND updated_at < %s", __( 'Writing the value was interrupted twice.', 'ux-studio' ), self::now(), $job_id, $limit ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'approved', error = 'interrupted', updated_at = %s WHERE job_id = %d AND status = 'applying' AND updated_at < %s", self::now(), $job_id, $limit ) );
		// phpcs:enable
	}

	/** Write approved rows. Returns true when some are left. */
	public static function apply_batch( int $job_id, int $limit ): bool {
		global $wpdb;
		$table = self::items_table();
		self::recover( $job_id );
		foreach ( self::items( $job_id, 'approved', 0, $limit ) as $item ) {
			// Claim the row, so that a parallel request cannot write it twice.
			if ( ! $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'applying', updated_at = %s WHERE id = %d AND status = 'approved'", self::now(), $item['id'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				continue;
			}
			$type = $item['object_type'];
			try {
				$current = Writer::read( $type, $item['object_id'], $item['field'] );
				// The interrupted request may have written the value before it died.
				$written = 'interrupted' === $item['error'] && $current === $item['new'];
				if ( ! $written && $current !== $item['old'] ) {
					self::update_item( $item['id'], array( 'status' => 'conflict', 'error' => __( 'The value was changed meanwhile.', 'ux-studio' ) ) );
					continue;
				}
				$stored = $written ? $current : Writer::write( $type, $item['object_id'], $item['field'], $item['new'] );
				self::update_item( $item['id'], array( 'status' => 'applied', 'new_value' => $stored, 'error' => '' ) );
				do_action( 'uxstudio_seo_ai_applied', $type, $item['object_id'], $item['field'] );
			} catch ( \Throwable $e ) {
				self::update_item( $item['id'], array( 'status' => 'failed', 'error' => mb_substr( $e->getMessage(), 0, 500 ) ) );
			}
		}
		// A claimed row is not done: the job stays open until it is written or recovered.
		if ( self::items( $job_id, 'approved', 0, 1 ) || self::items( $job_id, 'applying', 0, 1 ) ) {
			return true;
		}
		$job  = self::require_row( $job_id );
		$next = (string) ( $job['params']['after_apply'] ?? '' );
		if ( '' === $next ) {
			$next = self::items( $job_id, 'proposed', 0, 1 ) ? 'review' : 'done';
		}
		self::set_status( $job_id, $next, (string) $job['message'], array( 'applying' ) );
		if ( 'running' === $next ) {
			self::push( $job_id );
		}
		return false;
	}

	/**
	 * Put old values back, only where the value is still the one the job wrote.
	 *
	 * @param int[]|null $item_ids Rows, null = the whole job.
	 * @return array{reverted:int,conflicts:int,denied:int,remaining:int}
	 */
	public static function revert( int $job_id, ?array $item_ids = null, int $limit = 200 ): array {
		self::require_row( $job_id );
		$wanted = null === $item_ids ? null : self::ids( $item_ids );
		$out    = array(
			'reverted'  => 0,
			'conflicts' => 0,
			'denied'    => 0,
			'remaining' => 0,
		);
		$after  = 0;
		do {
			$batch = self::items( $job_id, 'applied', $after, 200 );
			foreach ( $batch as $item ) {
				$after = $item['id'];
				if ( null !== $wanted && ! in_array( $item['id'], $wanted, true ) ) {
					continue;
				}
				if ( $out['reverted'] + $out['conflicts'] >= $limit ) {
					++$out['remaining'];
					continue;
				}
				$type = $item['object_type'];
				if ( ! Writer::can( $type, $item['object_id'] ) ) {
					++$out['denied'];
				} elseif ( Writer::read( $type, $item['object_id'], $item['field'] ) !== $item['new'] ) {
					// Stays "applied": the newer value is kept and the row can be looked at again.
					self::update_item( $item['id'], array( 'error' => __( 'The value was changed meanwhile.', 'ux-studio' ) ) );
					++$out['conflicts'];
				} else {
					Writer::write( $type, $item['object_id'], $item['field'], $item['old'], self::old_source( $item['id'] ) );
					self::update_item( $item['id'], array( 'status' => 'reverted', 'error' => '' ) );
					do_action( 'uxstudio_seo_ai_applied', $type, $item['object_id'], $item['field'] );
					++$out['reverted'];
				}
			}
		} while ( $batch );
		return $out;
	}

	private static function old_source( int $item_id ): string {
		global $wpdb;
		$table = self::items_table();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT old_source FROM {$table} WHERE id = %d", $item_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
