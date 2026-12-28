<?php
/**
 * Does a category page show anything? Its own count says nothing about the subcategories.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * The archive of a parent category lists the content of its subcategories too. The resolver (noindex of empty
 * terms) and the sitemap use the same rule; for product categories the count of WooCommerce, which includes the
 * subcategories and leaves out hidden products, decides.
 */
final class TermContent {

	private const WOO_COUNT = 'product_count_product_cat';

	/** Nothing in the term and nothing below it. Costs nothing for a term with content of its own. */
	public static function is_empty( \WP_Term $term ): bool {
		if ( (int) $term->count > 0 ) {
			return false;
		}
		if ( 'product_cat' === $term->taxonomy ) {
			$count = get_term_meta( (int) $term->term_id, self::WOO_COUNT, true );
			if ( is_numeric( $count ) ) {
				return (int) $count <= 0;
			}
		}
		if ( ! is_taxonomy_hierarchical( $term->taxonomy ) ) {
			return true;
		}
		$children = get_term_children( (int) $term->term_id, $term->taxonomy );
		if ( ! is_array( $children ) || ! $children ) {
			return true;
		}
		$full = get_terms(
			array(
				'taxonomy'     => $term->taxonomy,
				'include'      => $children,
				'hide_empty'   => true,
				'hierarchical' => false,
				'number'       => 1,
				'fields'       => 'ids',
			)
		);
		return ! is_array( $full ) || ! $full;
	}

	/**
	 * SQL condition "this term shows something" for a query over term_taxonomy aliased tt.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param array  $args     Arguments of the placeholders, appended to.
	 */
	public static function condition( string $taxonomy, array &$args ): string {
		global $wpdb;
		$below = self::parents_with_content( $taxonomy );
		$in    = '';
		if ( $below ) {
			$in   = 'tt.term_id IN (' . implode( ',', array_fill( 0, count( $below ), '%d' ) ) . ')';
			$args = array_merge( $args, $below );
		}
		if ( 'product_cat' === $taxonomy ) {
			$fallback = '' !== $in ? "IF({$in}, 1, 0)" : '0';
			return "tt.count > 0 OR COALESCE((SELECT wc.meta_value + 0 FROM {$wpdb->termmeta} wc WHERE wc.term_id = tt.term_id AND wc.meta_key = '" . self::WOO_COUNT . "' LIMIT 1), {$fallback}) > 0";
		}
		return 'tt.count > 0' . ( '' !== $in ? " OR {$in}" : '' );
	}

	/**
	 * Ids of all terms that have content somewhere below them (only for building the sitemap).
	 *
	 * @return int[]
	 */
	private static function parents_with_content( string $taxonomy ): array {
		if ( ! is_taxonomy_hierarchical( $taxonomy ) ) {
			return array();
		}
		global $wpdb;
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT term_id, parent, count FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND parent > 0", $taxonomy ), ARRAY_A );
		$parents = array();
		foreach ( $rows as $row ) {
			$parents[ (int) $row['term_id'] ] = (int) $row['parent'];
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['count'] <= 0 ) {
				continue;
			}
			// Stops at a marked ancestor, which also ends a loop in broken data.
			for ( $id = (int) $row['parent']; $id && ! isset( $out[ $id ] ); $id = $parents[ $id ] ?? 0 ) {
				$out[ $id ] = true;
			}
		}
		return array_keys( $out );
	}
}
