<?php
/**
 * Indexes published posts/pages (+ ACF fields, when present) into
 * uxstudio_ai_assistant_content_index for chatbot search.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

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

	/** Post types indexed by default. */
	private const DEFAULT_POST_TYPES = array( 'post', 'page' );

	/**
	 * FULLTEXT search with LIKE fallbacks (attributes, then title/content/attributes).
	 * Called by the chat engine - the return shape (associative arrays keyed
	 * like the table columns, plus a numeric 'relevance' on FULLTEXT hits) is
	 * part of the cross-module contract and must not change without updating
	 * the caller.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function search( string $query, int $limit, bool $newest = false ): array {
		global $wpdb;

		$query = trim( $query );
		if ( '' === $query ) {
			return array();
		}

		$table = "{$wpdb->prefix}uxstudio_ai_assistant_content_index";
		$limit = max( 1, $limit );
		$stems = self::extract_stems( self::significant_words( $query ) );

		$seen    = array();
		$results = array();
		// A wider pool than the answer needs: recency can only promote a newer post that was a candidate at all.
		$half    = max( 3, (int) ceil( $limit / 2 ), $limit * 2 );

		$ft_results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *, MATCH(post_title, content_text) AGAINST(%s IN NATURAL LANGUAGE MODE) AS relevance
				 FROM {$table}
				 WHERE MATCH(post_title, content_text) AGAINST(%s IN NATURAL LANGUAGE MODE)
				 ORDER BY relevance DESC
				 LIMIT %d",
				$query,
				$query,
				$half
			),
			ARRAY_A
		);
		self::merge_rows( $ft_results, $results, $seen, 'post_id' );

		if ( count( $results ) < $limit && ! empty( $stems ) ) {
			list( $where, $params ) = self::like_where( $stems, array( 'attributes' ) );
			$params[]               = $limit;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where built from %s placeholders only.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ({$where}) ORDER BY indexed_at DESC LIMIT %d", ...$params ), ARRAY_A );
			self::merge_rows( $rows, $results, $seen, 'post_id' );
		}

		if ( count( $results ) < $limit && ! empty( $stems ) ) {
			list( $where, $params ) = self::like_where( $stems, array( 'post_title', 'content_text', 'attributes' ) );
			$params[]               = $limit;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ({$where}) ORDER BY indexed_at DESC LIMIT %d", ...$params ), ARRAY_A );
			self::merge_rows( $rows, $results, $seen, 'post_id' );
		}

		$results = self::attach_dates( $results );
		$results = self::rank_by_recency( $results, $newest );

		return array_slice( $results, 0, $limit );
	}

	/** Types without a publication date that matters: pages are reference material, not news. */
	private static function is_dated_type( string $post_type ): bool {
		$undated = (array) apply_filters( 'uxstudio_ai_assistant_undated_post_types', array( 'page', 'listing' ) );
		return ! in_array( $post_type, $undated, true );
	}

	/**
	 * Adds post_date and post_modified (read from the posts table, so they are always current and need no reindex).
	 *
	 * @param array<int, array<string, mixed>> $rows Search rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function attach_dates( array $rows ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', array_column( $rows, 'post_id' ) ) ) );
		if ( empty( $ids ) ) {
			return $rows;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$dates = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_date, post_modified FROM {$wpdb->posts} WHERE ID IN ({$placeholders})", ...$ids ), OBJECT_K );
		foreach ( $rows as &$row ) {
			$d                    = $dates[ (int) $row['post_id'] ] ?? null;
			$row['post_date']     = $d ? (string) $d->post_date : '';
			$row['post_modified'] = $d ? (string) $d->post_modified : '';
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Recency boost for dated types (posts, events): at similar relevance the newer wins, anything older than 12 months
	 * is lightly pushed down. Pages are not touched. With $newest the dated rows go strictly newest first.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows with post_date.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rank_by_recency( array $rows, bool $newest ): array {
		if ( count( $rows ) < 2 ) {
			return $rows;
		}
		$now     = (int) current_time( 'timestamp' );
		$max_rel = 0.0;
		foreach ( $rows as $row ) {
			$max_rel = max( $max_rel, (float) ( $row['relevance'] ?? 0 ) );
		}
		foreach ( $rows as $i => &$row ) {
			$ts    = '' !== (string) ( $row['post_date'] ?? '' ) ? (int) strtotime( (string) $row['post_date'] ) : 0;
			$base  = isset( $row['relevance'] ) && $max_rel > 0 ? (float) $row['relevance'] / $max_rel : 0.4; // LIKE hits have no score.
			$boost = 1.0;
			if ( $ts > 0 && self::is_dated_type( (string) ( $row['post_type'] ?? '' ) ) ) {
				$age   = max( 0, $now - $ts ) / DAY_IN_SECONDS;
				$boost = $age <= 365 ? 1.5 - 0.5 * ( $age / 365 ) : 0.8;
			}
			$row['_ts']    = $ts;
			$row['_score'] = $base * $boost;
			$row['_pos']   = $i;
		}
		unset( $row );

		usort(
			$rows,
			static function ( array $a, array $b ) use ( $newest ): int {
				if ( $newest ) {
					$a_dated = self::is_dated_type( (string) $a['post_type'] );
					$b_dated = self::is_dated_type( (string) $b['post_type'] );
					if ( $a_dated !== $b_dated ) {
						return $a_dated ? -1 : 1;
					}
					if ( $a_dated && $a['_ts'] !== $b['_ts'] ) {
						return $b['_ts'] <=> $a['_ts'];
					}
				}
				return ( $b['_score'] <=> $a['_score'] ) ?: ( $a['_pos'] <=> $b['_pos'] );
			}
		);
		foreach ( $rows as &$row ) {
			unset( $row['_ts'], $row['_score'], $row['_pos'] );
		}
		return $rows;
	}

	/** "2. 12. 2026" for Czech sites, the site's own date format otherwise. */
	public static function format_date( string $mysql_date ): string {
		$ts = strtotime( $mysql_date );
		if ( ! $ts ) {
			return '';
		}
		$format = 0 === strpos( get_locale(), 'cs' ) ? 'j. n. Y' : (string) get_option( 'date_format', 'Y-m-d' );
		return wp_date( $format, $ts );
	}

	/** First line for the model: "Publikováno 2. 12. 2026" (+ the edit date when it differs), empty for pages. */
	public static function date_line( string $post_type, string $post_date, string $post_modified ): string {
		if ( '' === $post_date || ! self::is_dated_type( $post_type ) ) {
			return '';
		}
		$cs   = 0 === strpos( get_locale(), 'cs' );
		$line = ( $cs ? 'Publikováno ' : 'Published ' ) . self::format_date( $post_date );
		$mod  = self::format_date( $post_modified );
		if ( '' !== $mod && substr( $post_modified, 0, 10 ) !== substr( $post_date, 0, 10 ) ) {
			$line .= ( $cs ? ', upraveno ' : ', updated ' ) . $mod;
		}
		return $line;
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
	 * Words of at least 3 characters from a query string.
	 *
	 * @return array<int, string>
	 */
	private static function significant_words( string $query ): array {
		$words = preg_split( '/\s+/', $query );
		return array_values( array_filter( array_map( 'trim', (array) $words ), static fn( string $w ): bool => mb_strlen( $w ) >= 3 ) );
	}

	/**
	 * Rough Czech-declension-aware stemming (strips common noun/adjective
	 * suffixes) so LIKE fallbacks still match declined search terms.
	 *
	 * @param array<int, string> $words Significant words.
	 * @return array<int, string>
	 */
	private static function extract_stems( array $words ): array {
		$suffixes = array( 'ších', 'ními', 'ích', 'ých', 'ách', 'ech', 'ími', 'ové', 'ého', 'ému', 'ými', 'ním', 'ům', 'em', 'ém', 'ým', 'ím', 'ám', 'mi', 'ou', 'ky', 'ny', 'ty', 'ry', 'ly', 'ů', 'í', 'é', 'ý', 'á', 'ě', 'y', 'i', 'u' );

		$stems = array();
		foreach ( $words as $word ) {
			$len = mb_strlen( $word );
			if ( $len < 3 ) {
				continue;
			}
			$stem = $word;
			foreach ( $suffixes as $suffix ) {
				$suff_len = mb_strlen( $suffix );
				if ( $len <= $suff_len ) {
					continue;
				}
				if ( mb_substr( $word, -$suff_len ) === $suffix ) {
					$candidate = mb_substr( $word, 0, $len - $suff_len );
					if ( mb_strlen( $candidate ) >= 3 ) {
						$stem = $candidate;
						break;
					}
				}
			}
			$stems[] = $stem;
		}

		return array_values( array_unique( $stems ) );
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
