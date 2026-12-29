<?php
/**
 * Provider-agnostic tool (function-calling) definitions for the chat, used
 * when the "Turn on MCP (tool calling)" setting is on - see AiProviderInterface
 * ::chat_with_tools()/::format_tool_results(). When it is off, ChatEngine
 * falls back to plain RAG context injection via PromptBuilder instead.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use UxStudio\Core\Settings;
use UxStudio\Modules\AiAssistant\Rag\VectorSearch;

defined( 'ABSPATH' ) || exit;

/**
 * Every tool wraps one of the contracted search methods on KnowledgeManager/
 * FaqManager/ContentIndexer/ProductIndexer (owned by a different wave of this
 * module). Tool results are returned as JSON strings so any provider's
 * format_tool_results() can embed them as plain tool_result content.
 */
final class ChatTools {

	/**
	 * @return array<int, array{name:string,description:string,parameters:array<string, mixed>}>
	 */
	public static function get_definitions( string $chat_target ): array {
		$tools = array(
			array(
				'name'        => 'search_knowledge',
				'description' => __( 'Search the internal knowledge base (manual entries and uploaded documents) for information relevant to the visitor\'s question.', 'ux-studio' ),
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'query' => array(
							'type'        => 'string',
							'description' => __( 'Search query, in the visitor\'s own words.', 'ux-studio' ),
						),
					),
					'required'   => array( 'query' ),
				),
			),
			array(
				'name'        => 'search_faq',
				'description' => __( 'Search frequently asked questions for a matching question/answer pair.', 'ux-studio' ),
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'query' => array(
							'type'        => 'string',
							'description' => __( 'Search query.', 'ux-studio' ),
						),
					),
					'required'   => array( 'query' ),
				),
			),
			array(
				'name'        => 'search_content',
				'description' => __( 'Search the site\'s pages and posts for information relevant to the visitor\'s question. Posts carry a publication date: prefer the newest and mention its date.', 'ux-studio' ),
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'query'  => array(
							'type'        => 'string',
							'description' => __( 'Search query.', 'ux-studio' ),
						),
						'newest' => array(
							'type'        => 'boolean',
							'description' => __( 'Set true to get posts and news newest first (pages are left out) - for "what is new" questions.', 'ux-studio' ),
						),
						'latest_of_topic' => array(
							'type'        => 'boolean',
							'description' => __( 'DEFAULT CHOICE for any question about how things are NOW: "how is / how are ...", "is it open", "until when is ... open today", "what are the conditions", "is ... running", anything with today / now / currently (rental, lifts, trails, snow, weather, opening hours, operation). Returns only the single newest post about the topic, with its date; a post marked EXPIRED no longer applies. Use it instead of newest unless the visitor wants a list of news. Query: short keywords of the topic (for example "půjčovna Husky", "běžky"), not the whole question.', 'ux-studio' ),
						),
					),
					'required'   => array( 'query' ),
				),
			),
		);

		if ( ProductIndexer::is_woocommerce_active() ) {
			$tools[] = array(
				'name'        => 'search_products',
				'description' => __( 'Search the shop\'s product catalog. Returns product id, name, price and stock status. Reference a result in your reply with a [product:ID] tag.', 'ux-studio' ),
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'query' => array(
							'type'        => 'string',
							'description' => __( 'Search query describing what the visitor is looking for.', 'ux-studio' ),
						),
					),
					'required'   => array( 'query' ),
				),
			);
			$tools[] = array(
				'name'        => 'get_product_details',
				'description' => __( 'Fetch full details for one specific product by its numeric id.', 'ux-studio' ),
				'parameters'  => array(
					'type'       => 'object',
					'properties' => array(
						'product_id' => array(
							'type'        => 'integer',
							'description' => __( 'Product id.', 'ux-studio' ),
						),
					),
					'required'   => array( 'product_id' ),
				),
			);
		}

		// Tools of the site (see AddOns): they follow the built-in ones.
		return array_merge( $tools, AddOns::definitions() );
	}

	/**
	 * Dispatches one tool call and returns its result as a JSON string,
	 * ready to hand to AiProviderInterface::format_tool_results().
	 *
	 * @param array<string, mixed> $arguments Arguments as decoded from the provider's tool_use payload.
	 */
	public static function execute( string $name, array $arguments, string $chat_target ): string {
		$query = sanitize_text_field( (string) ( $arguments['query'] ?? '' ) );

		switch ( $name ) {
			case 'search_knowledge':
				return self::record( self::stamp_updated( KnowledgeManager::search( $query, 5, $chat_target ), 'title' ) );

			case 'search_faq':
				return self::record( self::stamp_updated( FaqManager::search( $query, 5, $chat_target ), 'question' ) );

			case 'search_content':
				// Not whole pages: the part of each page that answers the question (a 17,000-character price list drowns the one
				// row that is asked for).
				$latest = ! empty( $arguments['latest_of_topic'] );
				$plan   = QueryPlanner::plan( $query, QueryPlanner::parse_synonyms( (string) ( new Settings( 'uxstudio_ai_assistant' ) )->get( 'search_synonyms', '' ) ) );
				$words  = '' !== $plan['text'] ? $plan['text'] : $query; // Keywords plus the synonyms of the site.
				// The vector chunks carry no order by date, so for the latest news only the dated posts are used.
				$chunks = $latest ? array() : self::rag_content( $words, $chat_target );
				return self::record( array_merge( $chunks, self::content_snippets( ContentIndexer::search( $query, 5, ! empty( $arguments['newest'] ), $latest ), $words ) ) );

			case 'search_products':
				if ( ! ProductIndexer::is_woocommerce_active() ) {
					return self::encode( array() );
				}
				return self::encode( ProductIndexer::search( $query, 10 ) );

			case 'get_product_details':
				if ( ! ProductIndexer::is_woocommerce_active() ) {
					return self::encode( null );
				}
				$product_id = absint( $arguments['product_id'] ?? 0 );
				return self::encode( $product_id > 0 ? ProductIndexer::get_by_product_id( $product_id ) : null );

			default:
				if ( AddOns::has( $name ) ) {
					$run = AddOns::run( $name, $arguments );
					if ( null !== $run['source'] && ( '' !== $run['source']['title'] || '' !== $run['source']['url'] ) ) {
						// Live data of the site: dated today, so it is a current source of the answer.
						$now    = (int) current_time( 'timestamp' );
						$source = ContentRecency::source_record( array( 'title' => $run['source']['title'], 'url' => $run['source']['url'], 'type' => 'live', 'date' => gmdate( 'Y-m-d', $now ) ), $now );
						self::$sources[ $source['url'] . '|' . $source['title'] ] = $source;
					}
					return $run['json'];
				}
				return self::encode( array( 'error' => __( 'Unknown tool.', 'ux-studio' ) ) );
		}
	}

	/** @var array<int, array<string, mixed>> What the answer being built was taken from (see take_sources()). */
	private static array $sources = array();

	/**
	 * Returns what the tool calls since the last call found (title, address, date, stale) and forgets it. The chat
	 * engine saves this with the assistant message so the admin can see which post an answer came from.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function take_sources(): array {
		$sources       = ContentRecency::select_sources( array_values( self::$sources ) );
		self::$sources = array();
		return $sources;
	}

	/**
	 * Encodes a result for the model and remembers its rows as sources.
	 *
	 * @param array<int, array<string, mixed>> $rows Result rows.
	 */
	private static function record( array $rows ): string {
		$now = (int) current_time( 'timestamp' );
		foreach ( $rows as $row ) {
			$source = ContentRecency::source_record( $row, $now );
			if ( '' === $source['title'] && '' === $source['url'] ) {
				continue;
			}
			$key                   = $source['url'] . '|' . $source['title'];
			self::$sources[ $key ] = $source;
		}
		self::$sources = array_slice( self::$sources, -20, null, true );
		return self::encode( $rows );
	}

	/**
	 * FAQ and knowledge rows carry the date of their last edit: an old answer about opening hours must not look
	 * as current as a new one.
	 *
	 * @param array<int, array<string, mixed>> $rows      Rows of FaqManager/KnowledgeManager::search().
	 * @param string                           $title_key Column holding the title of the row.
	 * @return array<int, array<string, mixed>>
	 */
	private static function stamp_updated( array $rows, string $title_key ): array {
		foreach ( $rows as &$row ) {
			$updated = (string) ( $row['updated_at'] ?? '' );
			$line    = ContentRecency::updated_line( $updated );
			if ( '' !== $line ) {
				$row['updated'] = $line;
				$row['date']    = substr( $updated, 0, 10 );
			}
			$row['title'] = (string) ( $row['title'] ?? $row[ $title_key ] ?? '' );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Human-readable label for a tool call, for admin-facing activity display.
	 */
	public static function get_label( string $name ): string {
		$labels = array(
			'search_knowledge'    => __( 'Knowledge base search', 'ux-studio' ),
			'search_faq'          => __( 'FAQ search', 'ux-studio' ),
			'search_content'      => __( 'Site content search', 'ux-studio' ),
			'search_products'     => __( 'Product search', 'ux-studio' ),
			'get_product_details' => __( 'Product details', 'ux-studio' ),
		);
		return $labels[ $name ] ?? AddOns::label( $name );
	}

	/**
	 * @param mixed $data Value to JSON-encode for a tool result.
	 */
	/**
	 * Page chunks found by MEANING (the vector search of RAG Training), when the vectors exist: they find "celodenní
	 * skipas" in the row "1 den (9-17)" where the keyword search cannot. Best chunks first, each short.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function rag_content( string $query, string $chat_target ): array {
		if ( ! class_exists( VectorSearch::class ) || ! VectorSearch::is_available( $chat_target ) ) {
			return array();
		}
		try {
			$hits = ( new VectorSearch( $chat_target ) )->hybrid_search( $query, 4, 'content' );
		} catch ( \Throwable $e ) {
			return array();
		}
		$out = array();
		foreach ( $hits as $hit ) {
			$text = trim( (string) ( $hit['chunk_text'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$meta  = (array) ( $hit['metadata'] ?? array() );
			$post  = ! empty( $hit['source_id'] ) ? get_post( (int) $hit['source_id'] ) : null;
			$line  = $post ? ContentRecency::date_line( $post->post_type, $post->post_date, $post->post_modified ) : '';
			$text  = mb_strlen( $text ) > 1500 ? mb_substr( $text, 0, 1500 ) . '…' : $text;
			$item  = array(
				'title'   => (string) ( $meta['title'] ?? '' ),
				'url'     => (string) ( $meta['url'] ?? '' ),
				'type'    => 'match',
				'content' => ( '' !== $line ? $line . "\n" : '' ) . $text,
			);
			if ( '' !== $line && $post ) {
				$item['date'] = substr( $post->post_date, 0, 10 );
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Content search rows reduced to what the model needs: title, address, kind and the matching part of the text.
	 *
	 * @param array<int, array<string, mixed>> $rows  Rows of ContentIndexer::search().
	 * @param string                           $query The model's query.
	 * @return array<int, array<string, string>>
	 */
	private static function content_snippets( array $rows, string $query ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$type = (string) ( $row['post_type'] ?? '' );
			$until = isset( $row['valid_until'] ) ? (string) $row['valid_until'] : null;
			$line  = ContentRecency::date_line( $type, (string) ( $row['post_date'] ?? '' ), (string) ( $row['post_modified'] ?? '' ), $until );
			$item  = array(
				'title'   => (string) ( $row['post_title'] ?? '' ),
				'url'     => (string) ( $row['permalink'] ?? '' ),
				'type'    => $type,
				'content' => ( '' !== $line ? $line . "\n" : '' ) . ContentText::snippet( (string) ( $row['content_text'] ?? '' ), $query ),
			);
			if ( '' !== $line ) {
				$item['date']     = substr( (string) $row['post_date'], 0, 10 );
				$item['modified'] = substr( (string) ( $row['post_modified'] ?? '' ), 0, 10 );
				if ( null !== $until ) {
					$item['valid_until'] = $until;
					$item['expired']     = ContentRecency::is_expired( $until, (int) current_time( 'timestamp' ) );
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/** Unescaped unicode: with the default every Czech letter reached the model as six bytes of escape. */
	private static function encode( $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
