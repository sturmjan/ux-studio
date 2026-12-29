<?php
/**
 * Search over the AI Assistant's content and product index.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiSearch;

use UxStudio\Modules\AiAssistant\ContentIndexer;
use UxStudio\Modules\AiAssistant\ContentText;
use UxStudio\Modules\AiAssistant\ProductIndexer;
use UxStudio\Modules\AiAssistant\QueryPlanner;

defined( 'ABSPATH' ) || exit;

/**
 * Keyword search only: ContentIndexer::search() and QueryPlanner (stems and the site's synonyms). No call to an AI
 * provider is made, so a search never costs credits.
 *
 * The index only picks the candidates. It can lag behind an unpublish, so every hit is checked against the live post
 * and everything shown (title, address, excerpt, image, properties) is read from the live post, not from the index.
 * Without the AI Assistant module (or with an empty index) the core WordPress search is used.
 */
final class SearchService {

	public const MAX_QUERY = 100;
	public const MAX_ITEMS = 40;

	/** Keywords of one query that go into the product search. */
	private const MAX_TERMS = 6;

	private static ?bool $has_index = null;

	/**
	 * Trim, strip tags and cap the length of a user-supplied query.
	 *
	 * @param mixed $q Raw input.
	 */
	public static function clean_query( $q ): string {
		if ( ! is_string( $q ) ) {
			return '';
		}
		$q = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $q ) ) ?? '' );
		return mb_substr( $q, 0, self::MAX_QUERY );
	}

	/**
	 * Whether the AI Assistant keeps an index to search (module on and something indexed; the table of a module
	 * that was switched off is no longer updated).
	 */
	public static function has_index(): bool {
		if ( null === self::$has_index ) {
			self::$has_index = false;
			if ( in_array( 'ai-assistant', (array) get_option( 'uxstudio_active_modules', array() ), true ) ) {
				global $wpdb;
				$table = "{$wpdb->prefix}uxstudio_ai_assistant_content_index";
				if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
					self::$has_index = null !== $wpdb->get_var( "SELECT post_id FROM {$table} LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
				}
			}
		}
		return self::$has_index;
	}

	/**
	 * Full search, best matches first.
	 *
	 * @return array<int, array<string, mixed>> Items, see normalise().
	 */
	public static function search( string $q, int $limit = self::MAX_ITEMS ): array {
		$q = self::clean_query( $q );
		if ( mb_strlen( $q ) < 2 ) {
			return array();
		}
		$limit = max( 1, min( self::MAX_ITEMS, $limit ) );

		if ( ! self::has_index() ) {
			return self::wp_query_search( $q, $limit );
		}

		return self::finish( array( self::content_candidates( $q, $limit ), self::product_candidates( $q, $limit ) ), $q, $limit );
	}

	/**
	 * "As you type" suggestions: title matches first, topped up with the full search.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function suggest( string $q, int $limit = 6 ): array {
		$q = self::clean_query( $q );
		if ( mb_strlen( $q ) < 2 ) {
			return array();
		}
		$limit = max( 1, min( 12, $limit ) );

		if ( ! self::has_index() ) {
			return self::wp_query_search( $q, $limit );
		}

		global $wpdb;
		$titles = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->prefix}uxstudio_ai_assistant_content_index
				 WHERE post_title LIKE %s
				 ORDER BY (post_title LIKE %s) DESC, CHAR_LENGTH(post_title) ASC
				 LIMIT %d",
				'%' . $wpdb->esc_like( $q ) . '%',
				$wpdb->esc_like( $q ) . '%',
				$limit
			)
		);
		$titles   = array_map( static fn( $id ): array => array( 'id' => (int) $id ), (array) $titles );
		$products = self::product_candidates( $q, $limit );
		$content  = count( $titles ) + count( $products ) < $limit ? self::content_candidates( $q, $limit ) : array();

		return self::finish( array( array_merge( $titles, $content ), $products ), $q, $limit );
	}

	/**
	 * @return array<int, array{id:int}>
	 */
	private static function content_candidates( string $q, int $limit ): array {
		return array_map(
			static fn( array $row ): array => array( 'id' => (int) $row['post_id'] ),
			ContentIndexer::search( $q, $limit )
		);
	}

	/**
	 * Products from the product index: every keyword (or one of its synonyms) has to be somewhere in the name, SKU,
	 * categories, properties or description; when no product holds them all, those holding the most come first.
	 * Out-of-stock products are included.
	 *
	 * @return array<int, array{id:int,stems:string[]}>
	 */
	private static function product_candidates( string $q, int $limit ): array {
		if ( ! ProductIndexer::is_woocommerce_active() ) {
			return array();
		}

		global $wpdb;
		$synonyms = (string) ( ( (array) get_option( 'uxstudio_ai_assistant', array() ) )['search_synonyms'] ?? '' );
		$terms    = array_slice( QueryPlanner::plan( $q, QueryPlanner::parse_synonyms( $synonyms ) )['terms'], 0, self::MAX_TERMS );
		$stems    = $terms ? array_slice( array_values( array_unique( array_merge( ...$terms ) ) ), 0, 20 ) : array();
		if ( ! $stems ) {
			return array();
		}

		$columns = array( 'name', 'sku', 'categories', 'attributes', 'description_text' );
		$where   = array();
		$params  = array();
		foreach ( $stems as $stem ) {
			foreach ( $columns as $column ) {
				$where[]  = "{$column} LIKE %s";
				$params[] = '%' . $wpdb->esc_like( $stem ) . '%';
			}
		}
		$params[] = '%' . $wpdb->esc_like( $stems[0] ) . '%';
		$params[] = 200;

		$sql  = "SELECT product_id, parent_id, name, sku, categories, attributes, description_text FROM {$wpdb->prefix}uxstudio_ai_assistant_product_index"
			. ' WHERE ' . implode( ' OR ', $where ) . " ORDER BY (name LIKE %s) DESC, (stock_status = 'instock') DESC LIMIT %d";
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed column names and placeholders only.

		$found = array();
		foreach ( $rows as $pos => $row ) {
			$body    = $row['sku'] . ' ' . $row['categories'] . ' ' . $row['attributes'] . ' ' . $row['description_text'];
			$found[] = array(
				'held'  => QueryPlanner::matched_terms( $terms, (string) $row['name'], $body ),
				'score' => QueryPlanner::matched( $terms, (string) $row['name'], $body ),
				'pos'   => $pos,
				'id'    => (int) ( $row['parent_id'] ?: $row['product_id'] ),
			);
		}
		if ( ! $found ) {
			return array();
		}

		usort( $found, static fn( array $a, array $b ): int => array( $b['score'], $a['pos'] ) <=> array( $a['score'], $b['pos'] ) );
		$best = max( array_column( $found, 'held' ) );

		$out = array();
		foreach ( $found as $row ) {
			if ( $row['held'] === $best && ! isset( $out[ $row['id'] ] ) ) {
				$out[ $row['id'] ] = array(
					'id'    => $row['id'],
					'stems' => $stems,
				);
			}
		}
		return array_slice( array_values( $out ), 0, $limit );
	}

	/**
	 * Merge the sources (title hits first, then each source's own order), verify against the live posts, normalise.
	 *
	 * @param array<int, array<int, array{id:int,stems?:string[]}>> $sources Candidate lists, best first.
	 * @return array<int, array<string, mixed>>
	 */
	private static function finish( array $sources, string $q, int $limit ): array {
		$seen = array();
		$all  = array();
		foreach ( $sources as $source => $list ) {
			foreach ( $list as $pos => $c ) {
				if ( $c['id'] > 0 && ! isset( $seen[ $c['id'] ] ) ) {
					$seen[ $c['id'] ] = true;
					$all[]            = $c + array( 'order' => array( $pos, $source ) );
				}
			}
		}
		if ( ! $all ) {
			return array();
		}
		_prime_post_caches( array_keys( $seen ), false, true );

		$needle = QueryPlanner::fold( $q );
		$words  = array_map( array( QueryPlanner::class, 'stem' ), QueryPlanner::keywords( $q ) );
		foreach ( $all as &$c ) {
			$post      = get_post( $c['id'] );
			$title     = $post ? QueryPlanner::fold( $post->post_title ) : '';
			$c['tier'] = false !== strpos( $title, $needle ) ? 0 : 2;
			foreach ( $words as $word ) {
				if ( 2 === $c['tier'] && '' !== $word && false !== strpos( $title, $word ) ) {
					$c['tier'] = 1;
				}
			}
		}
		unset( $c );
		usort( $all, static fn( array $a, array $b ): int => array( $a['tier'], $a['order'] ) <=> array( $b['tier'], $b['order'] ) );

		$items = array();
		foreach ( $all as $c ) {
			$post = get_post( $c['id'] );
			if ( ! $post instanceof \WP_Post || ! self::is_visible( $post ) ) {
				continue;
			}
			$items[] = self::normalise( $post, $q, $c['stems'] ?? array() );
			if ( count( $items ) >= $limit ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Core-search fallback when there is no index.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function wp_query_search( string $q, int $limit ): array {
		$query = new \WP_Query(
			array(
				's'                   => $q,
				'post_status'         => 'publish',
				'post_type'           => 'any',
				'has_password'        => false,
				'posts_per_page'      => $limit,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			if ( self::is_visible( $post ) ) {
				$items[] = self::normalise( $post, $q );
			}
		}
		return $items;
	}

	/**
	 * What any visitor may find: published, no password, a public post type, and for products the catalog visibility.
	 * The answer never depends on who is logged in.
	 */
	public static function is_visible( \WP_Post $post ): bool {
		if ( ! ContentIndexer::is_public( $post ) || ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}
		return 'product' !== $post->post_type || self::product_visible( $post->ID );
	}

	/**
	 * Text a result may quote. A manual excerpt is the author's own teaser; from the content, everything wrapped
	 * in a members-only shortcode or block is cut out. A site with another kind of restriction turns the snippet
	 * off with the `uxstudio_ai_search_show_snippet` filter.
	 */
	public static function public_text( \WP_Post $post ): string {
		if ( ! apply_filters( 'uxstudio_ai_search_show_snippet', true, $post ) ) {
			return '';
		}
		if ( '' !== trim( $post->post_excerpt ) ) {
			return ContentText::clean( $post->post_excerpt );
		}
		return ContentText::clean( self::without_restricted( $post->post_content ) );
	}

	public static function without_restricted( string $content ): string {
		$words = 'member|restrict|protect|private|logged|login|role|paywall|password|subscri|premium|locked';
		// An enclosing shortcode or block named like a restriction, with what is inside; without a closing tag the rest goes.
		$content = (string) preg_replace( '#\[([a-z0-9_-]*(?:' . $words . ')[a-z0-9_-]*)(?=[\s\]])[^\]]*(?<!/)\].*?(?:\[/\1\]|\z)#is', ' ', $content );
		return (string) preg_replace( '#<!--\s+wp:([a-z0-9/_-]*(?:' . $words . ')[a-z0-9/_-]*)\s(?:(?!/-->|-->).)*-->.*?(?:<!--\s+/wp:\1\s+-->|\z)#is', ' ', $content );
	}

	/**
	 * @param string[] $stems Searched word stems (products: to show the matching properties).
	 * @return array<string, mixed>
	 */
	private static function normalise( \WP_Post $post, string $q, array $stems = array() ): array {
		$type    = get_post_type_object( $post->post_type );
		$product = 'product' === $post->post_type && function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : null;
		$text    = self::public_text( $post );

		return array(
			'id'         => $post->ID,
			'title'      => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ),
			'url'        => (string) get_permalink( $post ),
			'type'       => $post->post_type,
			'type_label' => $type ? (string) $type->labels->singular_name : $post->post_type,
			'image'      => (string) get_the_post_thumbnail_url( $post, 'medium' ),
			'snippet'    => self::snippet( $text, $q ),
			'price'      => $product ? (string) $product->get_price_html() : '',
			'props'      => $product && $stems ? self::matched_properties( $product, $stems ) : array(),
		);
	}

	/**
	 * Properties marked "visible on the product page" that hold a searched word (at most 3), so a result shows why
	 * it matched. Hidden properties and custom fields are never shown.
	 *
	 * @param object   $product WC_Product.
	 * @param string[] $stems   Folded word stems.
	 * @return array<int, array{label:string,value:string}>
	 */
	private static function matched_properties( $product, array $stems ): array {
		$out = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! is_object( $attribute ) || ! $attribute->get_visible() ) {
				continue;
			}
			$value  = (string) $product->get_attribute( $attribute->get_name() );
			$folded = QueryPlanner::fold( $value );
			foreach ( $stems as $stem ) {
				if ( '' !== $stem && false !== strpos( $folded, $stem ) ) {
					$out[] = array(
						'label' => (string) wc_attribute_label( $attribute->get_name() ),
						'value' => mb_strlen( $value ) > 60 ? mb_substr( $value, 0, 59 ) . '…' : $value,
					);
					break;
				}
			}
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether WooCommerce lets this product show up in searches (catalog visibility and "hide out of stock").
	 */
	private static function product_visible( int $id ): bool {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return true;
		}
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return false;
		}
		return in_array( $product->get_catalog_visibility(), array( 'visible', 'search' ), true )
			&& ( 'yes' !== get_option( 'woocommerce_hide_out_of_stock_items' ) || $product->is_in_stock() );
	}

	/**
	 * Words of the query worth highlighting.
	 *
	 * @return array<int, string>
	 */
	public static function terms( string $q ): array {
		$words = preg_split( '/\s+/u', $q ) ?: array();
		$words = array_filter( $words, static fn( string $w ): bool => mb_strlen( $w ) >= 2 );
		return array_values( array_unique( $words ) );
	}

	/**
	 * Plain-text excerpt (about 180 characters) around the first hit.
	 */
	public static function snippet( string $text, string $q, int $length = 180 ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) ?? '' );
		if ( mb_strlen( $text ) <= $length ) {
			return $text;
		}

		$start = 0;
		foreach ( self::terms( $q ) as $term ) {
			$pos = mb_stripos( $text, $term );
			if ( false !== $pos ) {
				$start = max( 0, $pos - (int) ( $length / 3 ) );
				break;
			}
		}

		$slice = mb_substr( $text, $start, $length );
		return ( $start > 0 ? '…' : '' ) . trim( $slice ) . ( $start + $length < mb_strlen( $text ) ? '…' : '' );
	}

	/**
	 * Escape $text and wrap occurrences of the query words in <mark>.
	 */
	public static function highlight( string $text, string $q ): string {
		$terms = self::terms( $q );
		if ( ! $terms ) {
			return esc_html( $text );
		}

		usort( $terms, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );
		$pattern = '/(' . implode( '|', array_map( static fn( string $t ): string => preg_quote( $t, '/' ), $terms ) ) . ')/iu';
		$parts   = preg_split( $pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return esc_html( $text );
		}

		$out = '';
		foreach ( $parts as $i => $part ) {
			$out .= ( 1 === $i % 2 ) ? '<mark>' . esc_html( $part ) . '</mark>' : esc_html( $part );
		}
		return $out;
	}
}
