<?php
/**
 * Category addresses without the /category/ base.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Urls;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

/**
 * One group of rewrite rules per category, put before the rules of pages and posts. A category whose path is also
 * the address of a page or post keeps its base, so nothing gets hidden. The rules of WordPress with the base stay,
 * and such requests are redirected (301) to the short address. The list of collisions is a small option
 * (path => page|post), so a public request needs no query for it.
 */
final class CategoryBase {

	public const COLLISIONS = 'uxstudio_seo_category_collisions';

	public static function boot(): void {
		add_filter( 'category_rewrite_rules', array( self::class, 'rules' ) );
		add_filter( 'term_link', array( self::class, 'term_link' ), 10, 3 );
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'template_redirect', array( self::class, 'redirect' ), 1 );
		if ( ! Config::enabled() ) {
			return;
		}
		foreach ( array( 'created_category', 'edited_category', 'delete_category' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_category' ) );
		}
		add_action( 'save_post', array( self::class, 'on_post' ), 30, 2 );
	}

	/** The parts are also booted for the admin screen while SEO output is off: then nothing may change. */
	private static function active(): bool {
		return Config::enabled() && Coexist::output_allowed();
	}

	/** The permalink structure of categories, e.g. "blog/category/": [ front, base ]. */
	public static function structure(): array {
		global $wp_rewrite;
		$base   = trim( (string) get_option( 'category_base' ), '/' );
		$base   = '' !== $base ? $base : 'category';
		$struct = trim( (string) ( $wp_rewrite ? $wp_rewrite->get_category_permastruct() : $base . '/%category%' ), '/' );
		$prefix = trim( (string) strstr( $struct, '%category%', true ), '/' );
		if ( $prefix === $base || str_ends_with( $prefix, '/' . $base ) ) {
			$front = trim( substr( $prefix, 0, -strlen( $base ) ), '/' );
		} else {
			$front = $prefix;
		}
		return array( '' !== $front ? $front . '/' : '', $base );
	}

	/**
	 * Paths of all categories, e.g. "news/offers" (keyset batches).
	 *
	 * @return array<int, string> term id => path
	 */
	public static function paths(): array {
		global $wpdb;
		$terms  = array();
		$cursor = 0;
		do {
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.term_id, t.slug, tt.parent FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'category' AND t.term_id > %d ORDER BY t.term_id LIMIT %d",
					$cursor,
					500
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$cursor                      = (int) $row['term_id'];
				$terms[ (int) $row['term_id'] ] = array( (string) $row['slug'], (int) $row['parent'] );
			}
		} while ( 500 === count( $rows ) );

		$out = array();
		foreach ( $terms as $id => $term ) {
			$path   = array( $term[0] );
			$parent = $term[1];
			for ( $depth = 0; $parent && isset( $terms[ $parent ] ) && $depth < 20; $depth++ ) {
				array_unshift( $path, $terms[ $parent ][0] );
				$parent = $terms[ $parent ][1];
			}
			$out[ $id ] = implode( '/', $path );
		}
		return $out;
	}

	/**
	 * Which of the paths are also addresses of pages or posts.
	 *
	 * @param string[] $paths Category paths.
	 * @return array<string, string> path => page|post
	 */
	public static function collisions( array $paths ): array {
		global $wpdb;
		$out       = array();
		$permalink = trim( (string) get_option( 'permalink_structure' ), '/' );
		foreach ( array_chunk( $paths, 200 ) as $batch ) {
			$slugs = array_values( array_unique( array_map( 'basename', $batch ) ) );
			$in    = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_name FROM {$wpdb->posts} WHERE post_name IN ({$in}) AND post_type IN ('page','post') AND post_status IN ('publish','private','future','draft','pending')", $slugs ), ARRAY_A );
			foreach ( $rows as $row ) {
				if ( 'page' === $row['post_type'] ) {
					$uri = (string) get_page_uri( (int) $row['ID'] );
					if ( in_array( $uri, $batch, true ) ) {
						$out[ $uri ] = 'page';
					}
				} elseif ( '%postname%' === $permalink && in_array( $row['post_name'], $batch, true ) ) {
					$out[ $row['post_name'] ] ??= 'post';
				}
			}
		}
		return $out;
	}

	/**
	 * Rules of one category.
	 *
	 * @return array<string, string>
	 */
	public static function rules_for( string $front, string $path, string $pagination = 'page' ): array {
		$match = '^' . $front . '(' . preg_quote( $path, '#' ) . ')';
		$query = 'index.php?category_name=$matches[1]';
		return array(
			$match . '/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$' => $query . '&feed=$matches[2]',
			$match . '/embed/?$'                              => $query . '&embed=true',
			$match . '/' . $pagination . '/?([0-9]{1,})/?$'   => $query . '&paged=$matches[2]',
			$match . '/?$'                                    => $query,
		);
	}

	/**
	 * @param array<string, string> $rules Rules of WordPress (with the base).
	 * @return array<string, string>
	 */
	public static function rules( $rules ): array {
		$rules = (array) $rules;
		if ( ! self::active() ) {
			return $rules;
		}
		global $wp_rewrite;
		list( $front ) = self::structure();
		$paths         = self::paths();
		$collisions    = self::collisions( array_values( $paths ) );
		update_option( self::COLLISIONS, $collisions, true );

		$own = array();
		// Longer paths first, so that a parent never swallows its child.
		usort( $paths, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $paths as $path ) {
			if ( ! isset( $collisions[ $path ] ) ) {
				$own += self::rules_for( $front, $path, (string) ( $wp_rewrite->pagination_base ?? 'page' ) );
			}
		}
		return $own + $rules;
	}

	/** The address without the base, unless it would collide. */
	public static function shorten( string $url, string $front, string $base, array $collisions ): string {
		$needle = '/' . $front . $base . '/';
		$at     = strpos( $url, $needle );
		if ( false === $at ) {
			return $url;
		}
		$path = trim( (string) preg_replace( '/[?#].*$/', '', substr( $url, $at + strlen( $needle ) ) ), '/' );
		if ( '' === $path || isset( $collisions[ $path ] ) ) {
			return $url;
		}
		return substr_replace( $url, '/' . $front, $at, strlen( $needle ) );
	}

	public static function term_link( $url, $term = null, $taxonomy = '' ): string {
		if ( 'category' !== $taxonomy || ! self::active() ) {
			return (string) $url;
		}
		list( $front, $base ) = self::structure();
		return self::shorten( (string) $url, $front, $base, (array) get_option( self::COLLISIONS, array() ) );
	}

	/**
	 * A page created after the rules were written wins over the category.
	 *
	 * @param array<string, mixed> $vars Query variables.
	 */
	public static function request( $vars ): array {
		$vars = (array) $vars;
		$path = trim( (string) ( $vars['category_name'] ?? '' ), '/' );
		if ( '' === $path ) {
			return $vars;
		}
		$type = ( (array) get_option( self::COLLISIONS, array() ) )[ $path ] ?? '';
		if ( '' === $type || self::has_base() ) {
			return $vars;
		}
		unset( $vars['category_name'] );
		$vars[ 'page' === $type ? 'pagename' : 'name' ] = $path;
		return $vars;
	}

	/** Was the address asked for with the category base? */
	private static function has_base(): bool {
		list( $front, $base ) = self::structure();
		$path                 = (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return str_contains( $path, '/' . $front . $base . '/' );
	}

	/** 301 from the old address with the base. */
	public static function redirect(): void {
		if ( ! is_category() || ! Coexist::output_allowed() || is_preview() || ! self::has_base() ) {
			return;
		}
		list( $front, $base ) = self::structure();
		$uri                  = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$home                 = preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url( '/' ) );
		$target               = self::shorten( $home . $uri, $front, $base, self::redirect_collisions() );
		if ( $target !== $home . $uri ) {
			wp_safe_redirect( esc_url_raw( $target ), 301 );
			exit;
		}
	}

	/** Collisions, also for addresses with /page/2/ or /feed/ behind the path. */
	private static function redirect_collisions(): array {
		$collisions = (array) get_option( self::COLLISIONS, array() );
		$path       = trim( (string) get_query_var( 'category_name' ), '/' );
		if ( isset( $collisions[ $path ] ) ) {
			// Make shorten() keep the whole requested address.
			list( $front, $base ) = self::structure();
			$uri                  = (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$rest                 = strstr( $uri, '/' . $front . $base . '/' );
			$collisions[ trim( substr( (string) $rest, strlen( '/' . $front . $base . '/' ) ), '/' ) ] = 'keep';
		}
		return $collisions;
	}

	/** New, renamed or removed categories need new rules (written by WordPress on the next request). */
	public static function on_category(): void {
		delete_option( 'rewrite_rules' );
	}

	/** Keep the collision list right when a page or post takes (or frees) the address of a category. */
	public static function on_post( $post_id, $post = null ): void {
		if ( ! $post || ! in_array( $post->post_type, array( 'page', 'post' ), true ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$known = (array) get_option( self::COLLISIONS, array() );
		// Nothing to do unless the slug is the slug of a category, or some address is kept already.
		if ( ! $known && ! get_term_by( 'slug', $post->post_name, 'category' ) ) {
			return;
		}
		$paths = self::paths();
		$now   = self::collisions( array_values( $paths ) );
		if ( $now !== $known ) {
			update_option( self::COLLISIONS, $now, true );
			delete_option( 'rewrite_rules' );
		}
	}
}
