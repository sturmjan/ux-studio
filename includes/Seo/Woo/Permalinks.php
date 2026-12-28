<?php
/**
 * Product and product category addresses without bases and parents.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Woo;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Urls\CategoryBase;

defined( 'ABSPATH' ) || exit;

/**
 * Products: no rewrite rules. A one segment request that WordPress reads as a post or a page is widened to
 * products, so new products work at once and other pages pay nothing. Categories: rewrite rules written only
 * when settings or product categories change. Pages, posts and categories win over products of the same name;
 * new slugs are made unique against each other.
 */
final class Permalinks {

	public const COLLISIONS = 'uxstudio_seo_woo_collisions';

	public static function boot(): void {
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'settings_saved' ), 20 );
		$product  = (bool) WooPart::option( 'remove_product_base' );
		$category = (bool) WooPart::option( 'remove_category_base' );
		$parents  = (bool) WooPart::option( 'remove_parent_slugs' );
		if ( ! $product && ! $category && ! $parents ) {
			return;
		}
		if ( $product ) {
			add_filter( 'post_type_link', array( self::class, 'product_link' ), 20, 3 );
			add_filter( 'request', array( self::class, 'request' ), 20 );
			add_action( 'wp', array( self::class, 'query_type' ) );
		}
		if ( $category || $parents ) {
			add_filter( 'term_link', array( self::class, 'term_link' ), 20, 3 );
			foreach ( Config::enabled() ? array( 'created_product_cat', 'edited_product_cat', 'delete_product_cat' ) : array() as $hook ) {
				add_action( $hook, array( self::class, 'flush' ) );
			}
		}
		if ( $category ) {
			add_filter( 'rewrite_rules_array', array( self::class, 'rules' ), 20 );
		}
		add_filter( 'wp_unique_post_slug', array( self::class, 'unique_slug' ), 20, 6 );
		add_action( 'template_redirect', array( self::class, 'redirect' ), 1 );
	}

	/** The parts are also booted for the admin screen while SEO output is off: then nothing may change. */
	private static function active(): bool {
		return Config::enabled() && Coexist::output_allowed() && '' !== (string) get_option( 'permalink_structure' );
	}

	public static function flush(): void {
		delete_option( 'rewrite_rules' );
	}

	public static function settings_saved( string $section ): void {
		if ( 'woo' !== $section && 'general' !== $section ) {
			return;
		}
		// Present in the autoloaded options from now on, so that reading it never costs a query.
		update_option( self::COLLISIONS, self::find_collisions(), true );
		self::flush();
	}

	private static function collisions(): array {
		return (array) get_option( self::COLLISIONS, array() );
	}

	public static function category_base(): string {
		$saved = (array) get_option( 'woocommerce_permalinks', array() );
		$base  = trim( (string) ( $saved['category_base'] ?? '' ), '/' );
		return '' !== $base ? $base : 'product-category';
	}

	/** @return array<int, string> term id => address path of every product category. */
	public static function paths(): array {
		global $wpdb;
		$terms  = array();
		$cursor = 0;
		do {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.term_id, t.slug, tt.parent FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'product_cat' AND t.term_id > %d ORDER BY t.term_id LIMIT %d",
					$cursor,
					500
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$cursor                         = (int) $row['term_id'];
				$terms[ (int) $row['term_id'] ] = array( (string) $row['slug'], (int) $row['parent'] );
			}
		} while ( 500 === count( $rows ) );

		$flat = (bool) WooPart::option( 'remove_parent_slugs' );
		$out  = array();
		foreach ( $terms as $id => $term ) {
			$path   = array( $term[0] );
			$parent = $flat ? 0 : $term[1];
			for ( $depth = 0; $parent && isset( $terms[ $parent ] ) && $depth < 20; $depth++ ) {
				array_unshift( $path, $terms[ $parent ][0] );
				$parent = $terms[ $parent ][1];
			}
			$out[ $id ] = implode( '/', $path );
		}
		return $out;
	}

	/**
	 * Addresses that would hide each other: category paths used by pages or posts, product slugs used by pages,
	 * posts or categories.
	 *
	 * @return array<string, string> path or "p:slug" => page|post|category
	 */
	public static function find_collisions(): array {
		global $wpdb;
		$out   = array();
		$paths = WooPart::option( 'remove_category_base' ) ? self::paths() : array();
		if ( $paths ) {
			$out = CategoryBase::collisions( array_values( $paths ) );
		}
		if ( WooPart::option( 'remove_product_base' ) ) {
			$rows = (array) $wpdb->get_results(
				"SELECT DISTINCT a.post_name, b.post_type FROM {$wpdb->posts} a INNER JOIN {$wpdb->posts} b ON b.post_name = a.post_name AND b.post_type IN ('page','post') AND b.post_status = 'publish' AND b.post_parent = 0 WHERE a.post_type = 'product' AND a.post_status = 'publish' LIMIT 500",
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$out[ 'p:' . $row['post_name'] ] = (string) $row['post_type'];
			}
			foreach ( array_chunk( array_values( $paths ), 200 ) as $batch ) {
				$roots = array_values( array_filter( $batch, static fn ( string $p ): bool => ! str_contains( $p, '/' ) ) );
				if ( ! $roots ) {
					continue;
				}
				$in = implode( ',', array_fill( 0, count( $roots ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_name FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND post_name IN ({$in})", $roots ) ) as $slug ) {
					$out[ 'p:' . $slug ] = 'category';
				}
			}
		}
		return $out;
	}

	public static function product_link( $link, $post = null, $leavename = false ): string {
		if ( ! $post || 'product' !== $post->post_type || ! self::active() || '' === (string) $post->post_name
			|| in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) || isset( self::collisions()[ 'p:' . $post->post_name ] ) ) {
			return (string) $link;
		}
		// The editor of the address keeps the slug as a placeholder.
		return home_url( user_trailingslashit( '/' . ( $leavename ? '%product%' : $post->post_name ) ) );
	}

	/**
	 * @param array $vars Query variables.
	 * @return array
	 */
	public static function request( $vars ): array {
		$vars = (array) $vars;
		if ( is_admin() || ! self::active() || ! empty( $vars['post_type'] ) ) {
			return $vars;
		}
		foreach ( array( 'year', 'monthnum', 'day', 'm', 'feed' ) as $key ) {
			if ( ! empty( $vars[ $key ] ) ) {
				return $vars;
			}
		}
		if ( ! empty( $vars['name'] ) && empty( $vars['category_name'] ) ) {
			// The same single query now looks at posts and products.
			$vars['post_type'] = array( 'post', 'product' );
			return $vars;
		}
		foreach ( array( 'pagename', 'category_name' ) as $key ) {
			$slug = (string) ( $vars[ $key ] ?? '' );
			if ( '' === $slug || str_contains( trim( $slug, '/' ), '/' ) ) {
				continue;
			}
			// WordPress looks the same thing up again; the answer is in the object cache by then.
			$taken = 'pagename' === $key ? get_page_by_path( $slug ) : get_term_by( 'slug', $slug, 'category' );
			if ( ! $taken ) {
				unset( $vars[ $key ] );
				$vars['name']      = $slug;
				$vars['product']   = $slug;
				$vars['post_type'] = 'product';
			}
		}
		return $vars;
	}

	/** Themes expect a string in the post type of a single product. */
	public static function query_type(): void {
		global $wp_query;
		if ( $wp_query && is_array( $wp_query->get( 'post_type' ) ) && is_singular( 'product' ) ) {
			$wp_query->set( 'post_type', 'product' );
		}
	}

	/** The short address of a category, from the address WooCommerce made. */
	public static function shorten( string $url, string $slug, string $base, bool $drop_base, bool $drop_parents, array $collisions ): string {
		$needle = '/' . $base . '/';
		$at     = strpos( $url, $needle );
		if ( false === $at ) {
			return $url;
		}
		$rest = substr( $url, $at + strlen( $needle ) );
		$path = trim( (string) preg_replace( '/[?#].*$/', '', $rest ), '/' );
		if ( $drop_parents && '' !== $slug ) {
			$rest = $slug . ( str_ends_with( $rest, '/' ) ? '/' : '' );
			$path = $slug;
		}
		$keep = ! $drop_base || isset( $collisions[ $path ] );
		return substr( $url, 0, $at ) . ( $keep ? $needle : '/' ) . $rest;
	}

	public static function term_link( $url, $term = null, $taxonomy = '' ): string {
		if ( 'product_cat' !== $taxonomy || ! $term || ! self::active() ) {
			return (string) $url;
		}
		return self::shorten( (string) $url, (string) $term->slug, self::category_base(), (bool) WooPart::option( 'remove_category_base' ), (bool) WooPart::option( 'remove_parent_slugs' ), self::collisions() );
	}

	/**
	 * Rules of a group of categories.
	 *
	 * @param string[] $paths Paths without the base.
	 * @return array<string, string>
	 */
	public static function rules_for( array $paths, string $pagination = 'page' ): array {
		$match = '^(' . implode( '|', array_map( static fn ( string $p ): string => preg_quote( $p, '#' ), $paths ) ) . ')';
		$query = 'index.php?product_cat=$matches[1]';
		return array(
			$match . '/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' => $query . '&feed=$matches[2]',
			$match . '/' . $pagination . '/?([0-9]{1,})/?$'   => $query . '&paged=$matches[2]',
			$match . '/?$'                                    => $query,
		);
	}

	/**
	 * @param array $rules All rules of the site.
	 * @return array
	 */
	public static function rules( $rules ): array {
		$rules = (array) $rules;
		if ( ! self::active() ) {
			return $rules;
		}
		global $wp_rewrite;
		$collisions = self::find_collisions();
		update_option( self::COLLISIONS, $collisions, true );
		$paths = array_values( array_filter( self::paths(), static fn ( string $p ): bool => ! isset( $collisions[ $p ] ) ) );
		// Longer paths first, so that a parent never swallows its child.
		usort( $paths, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$own = array();
		foreach ( array_chunk( $paths, 100 ) as $group ) {
			$own += self::rules_for( $group, (string) ( $wp_rewrite->pagination_base ?? 'page' ) );
		}
		return $own + $rules;
	}

	/** New slugs of pages, posts and products never take each other's address. */
	public static function unique_slug( $slug, $id, $status, $type, $parent, $original = '' ): string {
		$slug = (string) $slug;
		if ( ! WooPart::option( 'remove_product_base' ) || ! self::active() || '' === $slug || (int) $parent > 0 ) {
			return $slug;
		}
		$others = 'product' === $type ? array( 'page', 'post' ) : ( 'page' === $type || 'post' === $type ? array( 'product' ) : array() );
		if ( ! $others ) {
			return $slug;
		}
		$candidate = $slug;
		for ( $n = 2; $n < 50 && self::taken( $candidate, (int) $id, $others, 'product' === $type ); $n++ ) {
			$candidate = $slug . '-' . $n;
		}
		return $candidate;
	}

	private static function taken( string $slug, int $id, array $types, bool $terms ): bool {
		global $wpdb;
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$types = array_values( $types );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type IN ({$in}) AND post_status <> 'trash' AND post_parent = 0 AND ID <> %d LIMIT 1", array_merge( array( $slug ), $types, array( $id ) ) ) );
		return $found || ( $terms && WooPart::option( 'remove_category_base' ) && get_term_by( 'slug', $slug, 'product_cat' ) );
	}

	/**
	 * Where an old address leads, '' when the requested one is right.
	 *
	 * @param string $request Requested path with query.
	 * @param string $link    Address the object has now.
	 */
	public static function target( string $request, string $link ): string {
		$path  = rawurldecode( (string) parse_url( $request, PHP_URL_PATH ) );
		$query = (string) parse_url( $request, PHP_URL_QUERY );
		$now   = trailingslashit( rawurldecode( (string) parse_url( $link, PHP_URL_PATH ) ) );
		// Pagination, comment pages and feeds stay behind the new address.
		$suffix = preg_match( '#/((?:page|comment-page-)/?\d+|feed(?:/[a-z0-9]+)?)/?$#', $path, $m ) ? $m[1] : '';
		$base   = '' !== $suffix ? substr( $path, 0, (int) strrpos( rtrim( $path, '/' ), $m[1] ) ) : $path;
		if ( trailingslashit( $base ) === $now || str_contains( $link, '?' ) ) {
			return '';
		}
		$target = '' !== $suffix ? trailingslashit( $link ) . user_trailingslashit( $suffix ) : $link;
		return '' !== $query ? $target . ( str_contains( $target, '?' ) ? '&' : '?' ) . $query : $target;
	}

	/** 301 from the old address. */
	public static function redirect(): void {
		// An embed keeps its own address: redirected, it would show the whole page inside the frame.
		if ( ! self::active() || is_preview() || is_embed() ) {
			return;
		}
		$request = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path    = (string) parse_url( $request, PHP_URL_PATH );
		// Only "/feed/" endings are carried over to the new address; "/category/rss2/" would lose its feed.
		if ( is_feed() && preg_match( '#/(?:rdf|rss|rss2|atom)/?$#', $path ) && ! preg_match( '#/feed/[a-z0-9]+/?$#', $path ) ) {
			return;
		}
		$link = '';
		if ( WooPart::option( 'remove_product_base' ) && is_singular( 'product' ) ) {
			$link = (string) get_permalink( get_queried_object() );
		} elseif ( ( WooPart::option( 'remove_category_base' ) || WooPart::option( 'remove_parent_slugs' ) ) && is_tax( 'product_cat' ) ) {
			$link = get_term_link( get_queried_object() );
			$link = is_string( $link ) ? $link : '';
		}
		$target = '' !== $link ? self::target( $request, $link ) : '';
		if ( '' !== $target ) {
			wp_safe_redirect( esc_url_raw( $target ), 301 );
			exit;
		}
	}
}
