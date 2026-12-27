<?php
/**
 * Options of the selects of the settings, so that nobody has to type an ID.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Lists are bounded. What is already chosen is always among the options, else saving the form would drop it.
 * Keys are IDs; admin use only.
 */
final class Choices {

	private const LIMIT = 500;

	/**
	 * @param int[] $keep Chosen IDs.
	 * @return array<int, string>
	 */
	public static function pages( array $keep = array() ): array {
		$out = array();
		if ( ! function_exists( 'get_posts' ) ) {
			return $out;
		}
		$args  = array(
			'post_type'        => 'page',
			'post_status'      => 'publish',
			'orderby'          => 'title',
			'order'            => 'ASC',
			'numberposts'      => self::LIMIT,
			'suppress_filters' => false,
		);
		$pages = get_posts( $args );
		$keep  = array_diff( array_filter( array_map( 'intval', $keep ) ), array_map( static fn ( $p ): int => (int) $p->ID, $pages ) );
		foreach ( array_merge( $pages, array_filter( array_map( 'get_post', $keep ) ) ) as $page ) {
			$title                    = trim( wp_strip_all_tags( (string) $page->post_title ) );
			$out[ (int) $page->ID ] = '' !== $title ? $title : '#' . (int) $page->ID;
		}
		return $out;
	}

	/** @return array<int, string> */
	public static function menus(): array {
		$out = array();
		foreach ( function_exists( 'wp_get_nav_menus' ) ? (array) wp_get_nav_menus() : array() as $menu ) {
			$out[ (int) $menu->term_id ] = (string) $menu->name;
		}
		return $out;
	}

	/**
	 * Categories and tags of the public taxonomies, "Name (taxonomy)".
	 *
	 * @param int[] $keep Chosen IDs.
	 * @return array<int, string>
	 */
	public static function terms( array $keep = array() ): array {
		$out = array();
		if ( ! function_exists( 'get_terms' ) ) {
			return $out;
		}
		$taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
		unset( $taxonomies['post_format'] );
		$args  = array(
			'taxonomy'   => array_keys( $taxonomies ),
			'hide_empty' => false,
			'number'     => self::LIMIT,
			'orderby'    => 'name',
		);
		$found = get_terms( $args );
		$terms = is_array( $found ) ? $found : array();
		$keep  = array_diff( array_filter( array_map( 'intval', $keep ) ), array_map( static fn ( $t ): int => (int) $t->term_id, $terms ) );
		if ( $keep ) {
			$more  = get_terms( array( 'include' => array_values( $keep ) ) + $args );
			$terms = array_merge( $terms, is_array( $more ) ? $more : array() );
		}
		foreach ( $terms as $term ) {
			$label                         = (string) ( $taxonomies[ $term->taxonomy ]->labels->singular_name ?? $term->taxonomy );
			$out[ (int) $term->term_id ] = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ) . ' (' . $label . ')';
		}
		return $out;
	}

	/** @return array<string, string> Public content types that have their own pages. */
	public static function post_types(): array {
		$out = array();
		foreach ( function_exists( 'get_post_types' ) ? get_post_types( array( 'public' => true ), 'objects' ) : array() as $name => $type ) {
			if ( 'attachment' !== $name ) {
				$out[ $name ] = (string) $type->labels->name;
			}
		}
		return $out;
	}
}
