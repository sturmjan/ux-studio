<?php
/**
 * Breadcrumb trail for the functions, shortcodes and blocks of the old plugins.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * The breadcrumbs part can take over with the filter uxstudio_seo_breadcrumbs_html; otherwise a plain trail is built
 * from data WordPress already has.
 */
final class Trail {

	public static function html( array $args = array() ): string {
		$context = Context::current();
		$html    = apply_filters( 'uxstudio_seo_breadcrumbs_html', null, $context, $args );
		if ( is_string( $html ) ) {
			return $html;
		}
		$items = (array) apply_filters( 'uxstudio_seo_breadcrumbs', self::items( $context ), $context );
		if ( count( $items ) < 2 ) {
			return '';
		}
		$separator = isset( $args['separator'] ) && is_scalar( $args['separator'] ) ? (string) $args['separator'] : '»';
		$last      = count( $items ) - 1;
		$out       = array();
		foreach ( array_values( $items ) as $i => $item ) {
			$label = esc_html( (string) ( $item['label'] ?? '' ) );
			$url   = (string) ( $item['url'] ?? '' );
			$out[] = $i < $last && '' !== $url ? '<a href="' . esc_url( $url ) . '">' . $label . '</a>' : '<span aria-current="page">' . $label . '</span>';
		}
		return '<nav class="uxs-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumbs', 'ux-studio' ) . '">' . implode( ' <span class="uxs-sep">' . esc_html( $separator ) . '</span> ', $out ) . '</nav>';
	}

	/** @return array<int, array{label:string,url:string}> */
	public static function items( Context $context ): array {
		$items  = array( self::item( __( 'Home', 'ux-studio' ), home_url( '/' ) ) );
		$object = $context->object;
		if ( 'home' === $context->kind ) {
			return $items;
		}
		if ( $object instanceof \WP_Post ) {
			if ( 'page' !== $object->post_type ) {
				$type    = get_post_type_object( $object->post_type );
				$archive = 'post' !== $object->post_type ? get_post_type_archive_link( $object->post_type ) : false;
				if ( $type && $archive ) {
					$items[] = self::item( (string) $type->labels->name, (string) $archive );
				}
				$taxonomy = 'product' === $object->post_type ? 'product_cat' : 'category';
				$terms    = get_the_terms( $object, $taxonomy );
				if ( is_array( $terms ) && $terms ) {
					$primary = (int) ( Meta::get( 'post', (int) $object->ID )['primary'][ $taxonomy ] ?? 0 );
					$term    = $terms[0];
					foreach ( $terms as $candidate ) {
						if ( (int) $candidate->term_id === $primary ) {
							$term = $candidate;
						}
					}
					$items = array_merge( $items, self::term_path( $term ) );
				}
			}
			foreach ( array_reverse( (array) get_post_ancestors( $object ) ) as $parent ) {
				$items[] = self::item( self::title( (int) $parent ), (string) get_permalink( $parent ) );
			}
			$items[] = self::item( self::title( (int) $object->ID ), '' );
		} elseif ( $object instanceof \WP_Term ) {
			$items = array_merge( $items, self::term_path( $object ) );
		} elseif ( $object instanceof \WP_User ) {
			$items[] = self::item( $object->display_name, '' );
		} elseif ( 'archive' === $context->kind && $object ) {
			$items[] = self::item( (string) $object->labels->name, '' );
		} elseif ( 'search' === $context->kind ) {
			$items[] = self::item( (string) ( $context->extra['search'] ?? '' ), '' );
		} elseif ( '404' === $context->kind ) {
			$items[] = self::item( __( 'Page not found', 'ux-studio' ), '' );
		}
		return $items;
	}

	private static function title( int $id ): string {
		$own = (string) Meta::get( 'post', $id )['breadcrumb'];
		return '' !== $own ? $own : wp_strip_all_tags( get_the_title( $id ) );
	}

	/** @return array<int, array{label:string,url:string}> */
	private static function term_path( object $term ): array {
		$out  = array();
		$seen = array();
		while ( $term && ! isset( $seen[ $term->term_id ] ) ) {
			$seen[ $term->term_id ] = true;
			$url                    = get_term_link( $term );
			array_unshift( $out, self::item( $term->name, is_string( $url ) ? $url : '' ) );
			$term = $term->parent ? get_term( $term->parent, $term->taxonomy ) : null;
			$term = $term instanceof \WP_Term ? $term : null;
		}
		return $out;
	}

	private static function item( string $label, string $url ): array {
		return array(
			'label' => $label,
			'url'   => $url,
		);
	}
}
