<?php
/**
 * The path from the home page to a page, as data.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Breadcrumbs;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * Trail::for( Context ) returns array<int, array{label:string,url:string}> of plain text labels, the current page
 * last. The same data feed the visible breadcrumbs and the structured data.
 */
final class Trail {

	/** Settings with their defaults (also the schema of the section). */
	public static function option( string $key ): mixed {
		$value = Config::runtime( 'breadcrumbs.' . $key );
		if ( null !== $value ) {
			return $value;
		}
		return self::default_value( $key );
	}

	/** @return array<string, mixed> */
	public static function defaults(): array {
		$defaults = array();
		foreach ( array( 'separator', 'show_home', 'home_label', 'prefix_archive', 'prefix_search', 'label_404', 'blog_page', 'ancestors', 'primary_term', 'hide_current' ) as $key ) {
			$defaults[ $key ] = self::default_value( $key );
		}
		return $defaults;
	}

	/** One default: a page reads several of them, so only the text it needs is translated. */
	private static function default_value( string $key ): mixed {
		switch ( $key ) {
			case 'separator':
				return '/';
			case 'home_label':
				return __( 'Home', 'ux-studio' );
			case 'prefix_archive':
				/* translators: %s: name of the archive (keep it). */
				return __( 'Archive: %s', 'ux-studio' );
			case 'prefix_search':
				/* translators: %s: the searched phrase (keep it). */
				return __( 'Search results for %s', 'ux-studio' );
			case 'label_404':
				return __( 'Page not found', 'ux-studio' );
			case 'show_home':
			case 'blog_page':
			case 'ancestors':
			case 'primary_term':
				return true;
			case 'hide_current':
				return false;
			default:
				return null;
		}
	}

	/**
	 * @return array<int, array{label:string,url:string}>
	 */
	public static function for( Context $context ): array {
		$items = array();
		if ( self::option( 'show_home' ) || 'home' === $context->kind ) {
			$items[] = self::item( (string) self::option( 'home_label' ), home_url( '/' ) );
		}
		if ( 'home' !== $context->kind ) {
			$items = array_merge( $items, self::path( $context ) );
		}
		/**
		 * The breadcrumbs of a page.
		 *
		 * @param array<int, array{label:string,url:string}> $items   Trail.
		 * @param Context                                    $context Page.
		 */
		return array_values( (array) apply_filters( 'uxstudio_seo_breadcrumbs', $items, $context ) );
	}

	private static function item( string $label, string $url ): array {
		return array(
			'label' => trim( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES, 'UTF-8' ) ),
			'url'   => $url,
		);
	}

	private static function prefixed( string $option, string $text ): string {
		$format = (string) self::option( $option );
		return '' !== $format ? str_replace( '%s', $text, $format ) : $text;
	}

	/** Everything after the home page. */
	private static function path( Context $c ): array {
		switch ( $c->kind ) {
			case 'post':
				return self::post( $c );
			case 'term':
				return self::term( $c );
			case 'archive':
				$object = $c->object ?? get_post_type_object( $c->subtype );
				$url    = (string) get_post_type_archive_link( $c->subtype );
				return $object ? array( self::item( self::prefixed( 'prefix_archive', (string) $object->labels->name ), $url ) ) : array();
			case 'author':
				$name = $c->object ? (string) $c->object->display_name : '';
				return array( self::item( self::prefixed( 'prefix_archive', $name ), (string) get_author_posts_url( $c->id ) ) );
			case 'date':
				return self::date( $c );
			case 'search':
				$phrase = (string) ( $c->extra['search'] ?? '' );
				return array( self::item( self::prefixed( 'prefix_search', $phrase ), home_url( '/?s=' . rawurlencode( $phrase ) ) ) );
			case '404':
				return array( self::item( (string) self::option( 'label_404' ), '' ) );
			default:
				return array();
		}
	}

	private static function label( string $type, int $id, string $fallback ): string {
		$own = (string) Meta::get( $type, $id )['breadcrumb'];
		return '' !== $own ? $own : $fallback;
	}

	/** The page listing posts, when it is not the front page. */
	private static function blog(): array {
		$id = (int) get_option( 'page_for_posts' );
		if ( ! self::option( 'blog_page' ) || 'page' !== get_option( 'show_on_front' ) || $id <= 0 || ! get_post( $id ) ) {
			return array();
		}
		return array( self::item( self::label( 'post', $id, (string) get_the_title( $id ) ), (string) get_permalink( $id ) ) );
	}

	private static function archive_of( string $post_type ): array {
		if ( 'post' === $post_type ) {
			return self::blog();
		}
		if ( 'page' === $post_type || 'attachment' === $post_type ) {
			return array();
		}
		$object = get_post_type_object( $post_type );
		$url    = get_post_type_archive_link( $post_type );
		return $object && $url ? array( self::item( (string) $object->labels->name, (string) $url ) ) : array();
	}

	private static function post( Context $c ): array {
		$post = $c->object;
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$current = self::item( self::label( 'post', (int) $post->ID, (string) get_the_title( $post ) ), (string) get_permalink( $post ) );
		if ( ! empty( $c->extra['posts_page'] ) ) {
			return array( $current );
		}

		$items = self::archive_of( $post->post_type );
		if ( 'page' === $post->post_type || (int) $post->post_parent > 0 ) {
			$chain  = array();
			$parent = (int) $post->post_parent;
			for ( $depth = 0; $parent > 0 && $depth < 20; $depth++ ) {
				$above = get_post( $parent );
				if ( ! $above || 'publish' !== $above->post_status ) {
					break;
				}
				array_unshift( $chain, self::item( self::label( 'post', $parent, (string) get_the_title( $above ) ), (string) get_permalink( $above ) ) );
				$parent = (int) $above->post_parent;
			}
			$items = array_merge( $items, $chain );
		}
		$term = self::main_term( $post );
		if ( $term ) {
			$items = array_merge( $items, self::term_chain( $term ) );
		}
		$items[] = $current;
		return $items;
	}

	/** The term a post is filed under in the trail: its primary one, else the first. */
	public static function main_term( object $post ): ?object {
		if ( 'page' === $post->post_type ) {
			return null;
		}
		$taxonomy = (string) ( Config::template( 'pt', $post->post_type )['primary_taxonomy'] ?? '' );
		if ( '' === $taxonomy ) {
			$taxonomy = 'product' === $post->post_type ? 'product_cat' : ( 'post' === $post->post_type ? 'category' : '' );
		}
		$terms = '' !== $taxonomy ? get_the_terms( $post, $taxonomy ) : false;
		if ( ! is_array( $terms ) || ! $terms ) {
			return null;
		}
		if ( self::option( 'primary_term' ) ) {
			$primary = (int) ( Meta::get( 'post', (int) $post->ID )['primary'][ $taxonomy ] ?? 0 );
			foreach ( $terms as $term ) {
				if ( (int) $term->term_id === $primary ) {
					return $term;
				}
			}
		}
		return reset( $terms );
	}

	/** The term and, when switched on, the terms above it. */
	private static function term_chain( object $term ): array {
		$terms = array();
		while ( $term && count( $terms ) < 20 ) {
			$terms[] = $term;
			$term    = self::option( 'ancestors' ) && $term->parent ? get_term( (int) $term->parent ) : null;
			$term    = $term instanceof \WP_Term ? $term : null;
		}
		if ( count( $terms ) > 1 && function_exists( 'update_termmeta_cache' ) ) {
			update_termmeta_cache( array_map( 'intval', array_column( $terms, 'term_id' ) ) ); // The labels, in one query.
		}
		$chain = array();
		foreach ( $terms as $term ) {
			$url = get_term_link( $term );
			if ( is_string( $url ) ) {
				array_unshift( $chain, self::item( self::label( 'term', (int) $term->term_id, (string) $term->name ), $url ) );
			}
		}
		return $chain;
	}

	private static function term( Context $c ): array {
		$term = $c->object;
		if ( ! $term instanceof \WP_Term ) {
			return array();
		}
		$taxonomy = function_exists( 'get_taxonomy' ) ? get_taxonomy( $term->taxonomy ) : null;
		$type     = (string) ( $taxonomy->object_type[0] ?? ( 'category' === $term->taxonomy || 'post_tag' === $term->taxonomy ? 'post' : '' ) );
		return array_merge( '' !== $type ? self::archive_of( $type ) : array(), self::term_chain( $term ) );
	}

	private static function date( Context $c ): array {
		$year  = (int) ( $c->extra['year'] ?? 0 );
		$month = (int) ( $c->extra['month'] ?? 0 );
		$day   = (int) ( $c->extra['day'] ?? 0 );
		// Plain addresses give "m" (202603 or 20260317).
		$m = (string) ( $c->extra['m'] ?? '' );
		if ( ! $year && strlen( $m ) >= 4 ) {
			$year  = (int) substr( $m, 0, 4 );
			$month = (int) substr( $m, 4, 2 );
			$day   = (int) substr( $m, 6, 2 );
		}
		if ( ! $year ) {
			return array();
		}
		$items = self::blog();
		$utc   = new \DateTimeZone( 'UTC' );
		$items[] = self::item( $month ? (string) $year : self::prefixed( 'prefix_archive', (string) $year ), (string) get_year_link( $year ) );
		if ( $month ) {
			$name    = wp_date( 'F', gmmktime( 12, 0, 0, $month, 1, $year ), $utc );
			$items[] = self::item( $day ? $name : self::prefixed( 'prefix_archive', $name . ' ' . $year ), (string) get_month_link( $year, $month ) );
		}
		if ( $day ) {
			$name    = wp_date( (string) get_option( 'date_format', 'j. n. Y' ), gmmktime( 12, 0, 0, $month, $day, $year ), $utc );
			$items[] = self::item( self::prefixed( 'prefix_archive', $name ), (string) get_day_link( $year, $month, $day ) );
		}
		return $items;
	}
}
