<?php
/**
 * Indexes published posts/pages (+ ACF fields, when present) into
 * uxstudio_ai_assistant_content_index for chatbot search.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use UxStudio\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Ported from the legacy ai-assistant module's ContentIndexer. Full
 * reindexing runs in small batches scheduled via wp_schedule_single_event()
 * (see queue_reindex()/process_batch(), driven by KnowledgeBootstrap's cron
 * hook) rather than in one long-running request.
 */
final class ContentIndexer {

	private const QUEUE_OPTION = 'uxstudio_ai_assistant_content_queue';
	private const TOTAL_OPTION = 'uxstudio_ai_assistant_content_total';
	private const BATCH_SIZE   = 20;

	/** Post field, filled in by hand: the last day the post applies (Y-m-d). Wins over the derived one. */
	public const META_VALID_UNTIL = 'uxstudio_ai_valid_until';

	/** Post field written by the indexer: the last day derived from the title and the first paragraph. */
	public const META_VALID_UNTIL_AUTO = '_uxstudio_ai_valid_until_auto';

	/** Post types indexed by default. */
	private const DEFAULT_POST_TYPES = array( 'post', 'page' );

	/**
	 * Search of the indexed pages and posts. The query is first reduced to its keywords (no stop words, no time words
	 * like "dnes" or "otevírací doba"), each keyword is widened by the site's synonym vocabulary (setting
	 * "search_synonyms") and searched as a word stem, so "běžky" finds "Běžkujeme". Candidates come from the FULLTEXT
	 * index AND from an OR search over all stems; they are ordered by how many keywords they hold.
	 *
	 * $newest: only posts and events (not pages), newest first, those older than a season left out while a newer one
	 * exists. $latest: the single newest post of the topic.
	 *
	 * Called by the chat engine - the return shape (associative arrays keyed like the table columns, plus numeric
	 * 'relevance', 'post_date', 'post_modified') is part of the cross-module contract.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function search( string $query, int $limit, bool $newest = false, bool $latest = false ): array {
		global $wpdb;

		$query = trim( $query );
		if ( '' === $query ) {
			return array();
		}

		$settings = new Settings( 'uxstudio_ai_assistant' );
		$plan     = QueryPlanner::plan( $query, QueryPlanner::parse_synonyms( (string) $settings->get( 'search_synonyms', '' ) ) );
		$terms    = $plan['terms'];
		$stems    = $plan['stems'];
		$ft_text  = '' !== $plan['text'] ? $plan['text'] : $query;

		$table  = "{$wpdb->prefix}uxstudio_ai_assistant_content_index";
		$limit  = max( 1, $limit );
		$recent = $newest || $latest;
		$pool   = $recent ? 60 : max( 20, $limit * 4 );

		// Posts and events only when the visitor asks for the latest news; pages and listings are reference material.
		$type_sql    = '';
		$type_params = array();
		if ( $recent ) {
			$undated = array_values( (array) apply_filters( 'uxstudio_ai_assistant_undated_post_types', array( 'page', 'listing' ) ) );
			if ( ! empty( $undated ) ) {
				$type_sql    = ' AND ci.post_type NOT IN (' . implode( ',', array_fill( 0, count( $undated ), '%s' ) ) . ')';
				$type_params = $undated;
			}
		}

		$select = "SELECT ci.*, p.post_date, p.post_modified FROM {$table} ci INNER JOIN {$wpdb->posts} p ON p.ID = ci.post_id AND p.post_status = 'publish'";

		$seen    = array();
		$results = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $type_sql / $where are built from %s placeholders only.
		$ft_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ci.*, p.post_date, p.post_modified, MATCH(ci.post_title, ci.content_text) AGAINST(%s IN NATURAL LANGUAGE MODE) AS relevance
				 FROM {$table} ci INNER JOIN {$wpdb->posts} p ON p.ID = ci.post_id AND p.post_status = 'publish'
				 WHERE MATCH(ci.post_title, ci.content_text) AGAINST(%s IN NATURAL LANGUAGE MODE){$type_sql}
				 ORDER BY relevance DESC
				 LIMIT %d",
				...array_merge( array( $ft_text, $ft_text ), $type_params, array( $pool ) )
			),
			ARRAY_A
		);
		self::merge_rows( $ft_rows, $results, $seen, 'post_id' );

		if ( ! empty( $stems ) ) {
			list( $where, $params ) = self::like_where( $stems, array( 'ci.post_title', 'ci.content_text', 'ci.attributes' ) );
			$order                  = $recent ? 'p.post_date DESC' : 'ci.indexed_at DESC';
			$like_rows              = $wpdb->get_results(
				$wpdb->prepare( "{$select} WHERE ({$where}){$type_sql} ORDER BY {$order} LIMIT %d", ...array_merge( $params, $type_params, array( $pool ) ) ),
				ARRAY_A
			);
			self::merge_rows( $like_rows, $results, $seen, 'post_id' );
		}
		// phpcs:enable

		$now     = (int) current_time( 'timestamp' );
		$results = self::score_by_keywords( $results, $terms, $recent );
		$results = self::attach_validity( $results );

		if ( $latest ) {
			return ContentRecency::latest_of_topic( $results, $now );
		}

		$level   = (string) $settings->get( 'recency_boost', ContentRecency::LEVEL_NORMAL );
		$results = ContentRecency::rank( $results, $newest, $level, $now );

		return array_slice( $results, 0, $limit );
	}

	/**
	 * Puts the number of held keywords into 'relevance' (with the FULLTEXT score as a minor part) and, when the
	 * visitor wants the latest news, keeps only the rows that hold (nearly) the most keywords - the newest post that
	 * mentions only "půjčovna" must not beat the one about "půjčovna Husky".
	 *
	 * @param array<int, array<string, mixed>> $rows   Candidates.
	 * @param array<int, string[]>             $terms  Terms of QueryPlanner::plan().
	 * @param bool                             $strict Drop the rows with weak keyword coverage.
	 * @return array<int, array<string, mixed>>
	 */
	private static function score_by_keywords( array $rows, array $terms, bool $strict ): array {
		$n = count( $terms );
		if ( 0 === $n || empty( $rows ) ) {
			return $rows;
		}
		$max_ft = 0.0;
		foreach ( $rows as $row ) {
			$max_ft = max( $max_ft, (float) ( $row['relevance'] ?? 0 ) );
		}
		$best = 0;
		foreach ( $rows as $i => $row ) {
			$body                = (string) ( $row['content_text'] ?? '' ) . ' ' . (string) ( $row['attributes'] ?? '' );
			$matched             = QueryPlanner::matched( $terms, (string) ( $row['post_title'] ?? '' ), $body );
			$rows[ $i ]['_held'] = QueryPlanner::matched_terms( $terms, (string) ( $row['post_title'] ?? '' ), $body );
			$ft                  = $max_ft > 0 ? (float) ( $row['relevance'] ?? 0 ) / $max_ft : 0.0;
			$rows[ $i ]['relevance'] = 100 * ( 0.6 * ( $matched / ( 1.5 * $n ) ) + 0.4 * $ft );
			$best                = max( $best, $rows[ $i ]['_held'] );
		}
		if ( $strict && $best > 0 ) {
			$need = $n >= 3 ? max( 1, $best - 1 ) : $best;
			$kept = array_values( array_filter( $rows, static fn( array $r ): bool => $r['_held'] >= $need ) );
			$rows = ! empty( $kept ) ? $kept : $rows;
		}
		foreach ( $rows as &$row ) {
			unset( $row['_held'] );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Adds 'valid_until' (Y-m-d) to dated rows that say until when they apply: the field "uxstudio_ai_valid_until"
	 * of the post, or a date in its title / the start of its text (see ContentRecency::valid_until()).
	 *
	 * @param array<int, array<string, mixed>> $rows Rows with post_date.
	 * @return array<int, array<string, mixed>>
	 */
	private static function attach_validity( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( ContentRecency::is_dated_type( (string) ( $row['post_type'] ?? '' ) ) ) {
				$ids[] = (int) $row['post_id'];
			}
		}
		if ( empty( $ids ) ) {
			return $rows;
		}
		update_meta_cache( 'post', $ids );
		foreach ( $rows as $i => $row ) {
			if ( ! in_array( (int) $row['post_id'], $ids, true ) ) {
				continue;
			}
			// The field filled in by hand wins over the date derived at indexing; a post indexed before 0.34.1
			// has none and is derived here.
			$manual = (string) get_post_meta( (int) $row['post_id'], self::META_VALID_UNTIL, true );
			$auto   = (string) get_post_meta( (int) $row['post_id'], self::META_VALID_UNTIL_AUTO, true );
			$until  = ContentRecency::valid_until(
				(string) ( $row['post_title'] ?? '' ),
				(string) ( $row['content_text'] ?? '' ),
				'' !== $manual ? $manual : $auto,
				(string) ( $row['post_date'] ?? '' )
			);
			if ( null !== $until ) {
				$rows[ $i ]['valid_until'] = $until;
			}
		}
		return $rows;
	}

	/**
	 * Index a single published post; removes it from the index if it is no
	 * longer published or has become password-protected. The index feeds the
	 * public chat, so protected content must never land in it.
	 */
	public function index_post( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->get_allowed_post_types(), true ) ) {
			return;
		}

		if ( ! self::is_public( $post ) ) {
			$this->remove_post( $post_id );
			return;
		}

		$this->index_single_post( $post );
	}

	/**
	 * Remove a post from the index (and its derived RAG vectors).
	 */
	public function remove_post( int $post_id ): void {
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}uxstudio_ai_assistant_content_index", array( 'post_id' => $post_id ), array( '%d' ) );
		$wpdb->delete( "{$wpdb->prefix}uxstudio_ai_assistant_vectors", array( 'source_type' => 'content', 'source_id' => $post_id ), array( '%s', '%d' ) );
	}

	/**
	 * Published and not password-protected - the only posts the public chat may see.
	 */
	public static function is_public( \WP_Post $post ): bool {
		return 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/**
	 * Drop index rows (and their vectors) whose post is gone, unpublished or
	 * password-protected - e.g. rows indexed before protected posts were
	 * excluded. Runs at the start of every full reindex.
	 *
	 * @return int Number of removed posts.
	 */
	public function purge_non_public(): int {
		global $wpdb;
		$ids = $wpdb->get_col(
			"SELECT ci.post_id FROM {$wpdb->prefix}uxstudio_ai_assistant_content_index ci
			 LEFT JOIN {$wpdb->posts} p ON p.ID = ci.post_id
			 WHERE p.ID IS NULL OR p.post_status <> 'publish' OR p.post_password <> ''"
		);
		foreach ( (array) $ids as $post_id ) {
			$this->remove_post( (int) $post_id );
		}
		return count( (array) $ids );
	}

	/**
	 * Build the reindex queue and schedule the first batch.
	 *
	 * @return array{queued:int,total:int}
	 */
	public function queue_reindex(): array {
		$this->purge_non_public();

		$ids = get_posts(
			array(
				'post_type'      => $this->get_allowed_post_types(),
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$ids = array_map( 'intval', $ids );

		update_option( self::QUEUE_OPTION, $ids, false );
		update_option( self::TOTAL_OPTION, count( $ids ), false );

		if ( ! empty( $ids ) && ! wp_next_scheduled( KnowledgeBootstrap::CRON_CONTENT ) ) {
			wp_schedule_single_event( time() + 5, KnowledgeBootstrap::CRON_CONTENT );
		}

		return array( 'queued' => count( $ids ), 'total' => count( $ids ) );
	}

	/**
	 * Process one batch of the reindex queue; reschedules itself while items remain.
	 */
	public function process_batch(): void {
		$queue = (array) get_option( self::QUEUE_OPTION, array() );
		if ( empty( $queue ) ) {
			return;
		}

		$batch = array_splice( $queue, 0, self::BATCH_SIZE );
		foreach ( $batch as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post ) {
				continue;
			}
			// Re-checked here: the post may have changed since it was queued.
			if ( self::is_public( $post ) ) {
				$this->index_single_post( $post );
			} else {
				$this->remove_post( (int) $post_id );
			}
		}

		update_option( self::QUEUE_OPTION, $queue, false );

		if ( ! empty( $queue ) ) {
			wp_schedule_single_event( time() + 5, KnowledgeBootstrap::CRON_CONTENT );
		}
	}

	/**
	 * Current reindex progress.
	 *
	 * @return array{queued:int,total:int,done:int,running:bool}
	 */
	public function queue_status(): array {
		$queue  = (array) get_option( self::QUEUE_OPTION, array() );
		$total  = (int) get_option( self::TOTAL_OPTION, 0 );
		$queued = count( $queue );

		return array(
			'queued'  => $queued,
			'total'   => $total,
			'done'    => max( 0, $total - $queued ),
			'running' => $queued > 0,
		);
	}

	/**
	 * Index stats for the admin UI.
	 *
	 * @return array{total:int,breakdown:array<string,int>,last_indexed:?string}
	 */
	public function get_index_stats(): array {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_ai_assistant_content_index";

		$total        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$last_indexed = $wpdb->get_var( "SELECT MAX(indexed_at) FROM {$table}" );

		$breakdown = array();
		$rows      = $wpdb->get_results( "SELECT post_type, COUNT(*) AS cnt FROM {$table} GROUP BY post_type ORDER BY cnt DESC", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$breakdown[ $row['post_type'] ] = (int) $row['cnt'];
		}

		return array( 'total' => $total, 'breakdown' => $breakdown, 'last_indexed' => $last_indexed ?: null );
	}

	/**
	 * Post types eligible for indexing.
	 *
	 * @return array<int, string>
	 */
	public function get_allowed_post_types(): array {
		/**
		 * Filters the post types indexed for the AI assistant chatbot.
		 *
		 * @param array<int, string> $post_types Allowed post types.
		 */
		return (array) apply_filters( 'uxstudio_ai_assistant_index_post_types', AssistantConfig::index_post_types( self::DEFAULT_POST_TYPES ) );
	}

	/**
	 * Index one WP_Post, replacing any existing row for the same post id.
	 */
	private function index_single_post( \WP_Post $post ): void {
		global $wpdb;

		$post_id = $post->ID;

		$categories = array();
		foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $tax ) {
			$terms = wp_get_post_terms( $post_id, $tax );
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$categories[] = $term->name;
				}
			}
		}

		$attrs = function_exists( 'get_field_objects' ) ? self::get_acf_fields( $post_id ) : array();

		// Text with its structure kept (table cells " | ", rows and paragraphs on their own lines, no shortcodes).
		$content_text = ContentText::clean( $post->post_content );
		if ( ! empty( $post->post_excerpt ) ) {
			$content_text = ContentText::clean( $post->post_excerpt ) . "\n" . $content_text;
		}
		if ( ! empty( $attrs ) ) {
			$content_text .= "\n" . implode( "\n", array_values( $attrs ) );
		}

		$wpdb->replace(
			"{$wpdb->prefix}uxstudio_ai_assistant_content_index",
			array(
				'post_id'      => $post_id,
				'post_type'    => $post->post_type,
				'post_title'   => $post->post_title,
				'content_text' => $content_text,
				'categories'   => wp_json_encode( array_values( array_unique( $categories ) ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'attributes'   => wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'image_url'    => get_the_post_thumbnail_url( $post_id, 'medium' ) ?: '',
				'permalink'    => (string) get_permalink( $post_id ),
				'indexed_at'   => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		// The last day a news post applies, derived from its title and first paragraph ("5.-6.12."). The field
		// filled in by hand (META_VALID_UNTIL) is never touched and wins when the chat reads it.
		$auto = ContentRecency::is_dated_type( $post->post_type ) ? ContentRecency::valid_until( $post->post_title, $content_text, '', $post->post_date ) : null;
		if ( null !== $auto ) {
			update_post_meta( $post_id, self::META_VALID_UNTIL_AUTO, $auto );
		} else {
			delete_post_meta( $post_id, self::META_VALID_UNTIL_AUTO );
		}
	}

	/**
	 * ACF field values for a post, as sanitized key => text-value pairs.
	 *
	 * @return array<string, string>
	 */
	private static function get_acf_fields( int $post_id ): array {
		$result        = array();
		$field_objects = get_field_objects( $post_id );

		if ( empty( $field_objects ) || ! is_array( $field_objects ) ) {
			return $result;
		}

		$skip_types = AssistantConfig::acf_skip_types();

		foreach ( $field_objects as $field ) {
			$label = $field['label'] ?? $field['name'] ?? '';
			$value = $field['value'] ?? '';
			$type  = $field['type'] ?? '';

			if ( '' === $value || null === $value || false === $value ) {
				continue;
			}
			if ( in_array( $type, $skip_types, true ) ) {
				continue;
			}

			$text_value = self::acf_value_to_text( $value );
			if ( '' !== $text_value ) {
				$result[ sanitize_title( $label ?: $field['name'] ) ] = $text_value;
			}
		}

		return $result;
	}

	/**
	 * Convert an ACF field value of any shape to a plain-text representation.
	 *
	 * @param mixed $value Field value.
	 */
	private static function acf_value_to_text( $value ): string {
		if ( is_string( $value ) ) {
			$clean = wp_strip_all_tags( $value );
			return self::is_useful_value( $clean ) ? $clean : '';
		}
		if ( is_numeric( $value ) ) {
			return (string) $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		if ( is_array( $value ) ) {
			if ( isset( $value[0] ) && is_string( $value[0] ) ) {
				return implode( ', ', $value );
			}
			if ( isset( $value['title'] ) ) {
				return wp_strip_all_tags( (string) $value['title'] );
			}
			if ( isset( $value['label'] ) ) {
				return wp_strip_all_tags( (string) $value['label'] );
			}
			$parts = array();
			foreach ( $value as $item ) {
				if ( is_string( $item ) ) {
					$parts[] = wp_strip_all_tags( $item );
				} elseif ( is_array( $item ) ) {
					foreach ( $item as $sub ) {
						if ( is_string( $sub ) ) {
							$parts[] = wp_strip_all_tags( $sub );
						}
					}
				}
			}
			return implode( ', ', array_filter( $parts ) );
		}
		return '';
	}

	/**
	 * Filters out empty/junk-looking values before they get indexed.
	 */
	private static function is_useful_value( string $value ): bool {
		$trimmed = trim( $value );
		if ( '' === $trimmed || '0' === $trimmed ) {
			return false;
		}
		return ! in_array( mb_strtolower( $trimmed ), array( 'null', 'n/a', '-', '--', '---', 'none' ), true );
	}

	/**
	 * Build a "(colA LIKE %s OR colB LIKE %s ...) OR (...)" WHERE fragment (with
	 * bound params) matching any stem against any of the given columns.
	 *
	 * @param array<int, string> $stems   Search stems.
	 * @param array<int, string> $columns Column names (trusted, never user input).
	 * @return array{0: string, 1: array<int, string>}
	 */
	private static function like_where( array $stems, array $columns ): array {
		global $wpdb;

		$conditions = array();
		$params     = array();
		foreach ( $stems as $stem ) {
			$escaped   = $wpdb->esc_like( $stem );
			$col_parts = array_fill( 0, count( $columns ), '%s' );
			$conditions[] = '(' . implode(
				' OR ',
				array_map( static fn( string $col ): string => "{$col} LIKE %s", $columns )
			) . ')';
			foreach ( $columns as $ignored ) {
				$params[] = '%' . $escaped . '%';
			}
		}

		return array( implode( ' OR ', $conditions ), $params );
	}

	/**
	 * Merge DB rows into the accumulator, deduplicated by an id column.
	 *
	 * @param array<int, array<string, mixed>>|null $rows       Rows to merge in.
	 * @param array<int, array<string, mixed>>       $results    Accumulator (by reference).
	 * @param array<int|string, bool>                $seen       Seen ids (by reference).
	 * @param string                                  $id_column  Column used as the dedupe key.
	 */
	private static function merge_rows( ?array $rows, array &$results, array &$seen, string $id_column ): void {
		foreach ( (array) $rows as $row ) {
			$id = (int) $row[ $id_column ];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$results[]   = $row;
		}
	}
}
