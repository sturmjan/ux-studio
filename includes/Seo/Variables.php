<?php
/**
 * Template variables.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Syntax %name% and %name(args)%, case-insensitive (%%name%% is read the same way). A literal % stays. Unknown
 * tokens are removed. Empty values never leave doubled separators.
 */
final class Variables {

	private const TOKEN = '/(%%?)([a-zA-Z][a-zA-Z0-9_]*)(?:\(((?:(?!\)%).)*)\))?\1/u';

	/** Characters treated as separators when an empty value leaves them next to each other. */
	private const SEPARATORS = '-|–—·•»«~*/:';

	/** @var array<string, array{callback:callable,label:string}> */
	private static array $custom = array();

	/**
	 * Add a variable.
	 *
	 * @param string   $name     Name without %.
	 * @param callable $callback function( Context $context, string $args ): string.
	 * @param string   $label    Label for the UI.
	 */
	public static function register( string $name, callable $callback, string $label = '' ): void {
		self::$custom[ strtolower( $name ) ] = array(
			'callback' => $callback,
			'label'    => '' !== $label ? $label : $name,
		);
	}

	/**
	 * @param string  $template Text with variables.
	 * @param Context $context  Page the values come from.
	 */
	public static function replace( string $template, Context $context ): string {
		if ( '' === $template ) {
			return '';
		}
		$separator = (string) Config::runtime( 'titles.separator', '-' );
		$values    = array();
		$empty     = false;

		// Values are held aside while separators are tidied, so nothing inside a value is ever touched.
		$out = (string) preg_replace_callback(
			self::TOKEN,
			static function ( array $m ) use ( $context, $separator, &$values, &$empty ): string {
				$name = strtolower( $m[2] );
				if ( 'sep' === $name ) {
					return $separator;
				}
				$value = self::value( $name, $m[3] ?? '', $context );
				$value = null === $value ? '' : trim( (string) preg_replace( '/[\s\x00-\x1F]+/u', ' ', $value ) );
				if ( '' === $value ) {
					$empty = true;
					return '';
				}
				$values[] = $value;
				return "\x02" . ( count( $values ) - 1 ) . "\x03";
			},
			str_replace( array( "\x02", "\x03" ), '', $template )
		);

		if ( $empty ) {
			$set = preg_quote( self::SEPARATORS . $separator, '/' );
			$out = (string) preg_replace( '/\s+/u', ' ', $out );
			$out = (string) preg_replace( '/(?<= |^)([' . $set . '])(?: [' . $set . '])+(?= |$)/u', '$1', $out );
			$out = (string) preg_replace( '/^ ?[' . $set . '](?= |$)|(?<= |^)[' . $set . '] ?$/u', '', trim( $out ) );
			$out = str_replace( array( '()', '[]' ), '', $out );
		}
		$out = trim( (string) preg_replace( '/\s+/u', ' ', $out ) );

		return (string) preg_replace_callback(
			'/\x02(\d+)\x03/',
			static fn ( array $m ): string => $values[ (int) $m[1] ] ?? '',
			$out
		);
	}

	/**
	 * Names in the template that are not variables.
	 *
	 * @return string[]
	 */
	public static function unknown( string $template ): array {
		if ( ! preg_match_all( self::TOKEN, $template, $matches ) ) {
			return array();
		}
		$known = array_column( self::list(), 'name' );
		return array_values( array_unique( array_diff( array_map( 'strtolower', $matches[2] ), $known ) ) );
	}

	/**
	 * Every variable for the UI.
	 *
	 * @return array<int, array{name:string,label:string,group:string,args:string}>
	 */
	public static function list(): array {
		$site    = __( 'Site', 'ux-studio' );
		$content = __( 'Content', 'ux-studio' );
		$terms   = __( 'Categories and tags', 'ux-studio' );
		$dates   = __( 'Dates', 'ux-studio' );
		$author  = __( 'Author', 'ux-studio' );
		$other   = __( 'Other', 'ux-studio' );
		$woo     = __( 'Online shop', 'ux-studio' );

		$items = array(
			array( 'sep', __( 'Title separator', 'ux-studio' ), $site, '' ),
			array( 'sitename', __( 'Site title', 'ux-studio' ), $site, '' ),
			array( 'sitedesc', __( 'Tagline', 'ux-studio' ), $site, '' ),
			array( 'org_name', __( 'Organization name', 'ux-studio' ), $site, '' ),
			array( 'org_url', __( 'Organization address', 'ux-studio' ), $site, '' ),
			array( 'org_logo', __( 'Organization logo address', 'ux-studio' ), $site, '' ),
			array( 'title', __( 'Title of the content', 'ux-studio' ), $content, '' ),
			array( 'parent_title', __( 'Title of the parent', 'ux-studio' ), $content, '' ),
			array( 'excerpt', __( 'Excerpt, or the start of the text', 'ux-studio' ), $content, '' ),
			array( 'excerpt_only', __( 'Excerpt only', 'ux-studio' ), $content, '' ),
			array( 'seo_title', __( 'Resolved SEO title', 'ux-studio' ), $content, '' ),
			array( 'seo_description', __( 'Resolved SEO description', 'ux-studio' ), $content, '' ),
			array( 'url', __( 'Address of the page', 'ux-studio' ), $content, '' ),
			array( 'post_thumbnail', __( 'Featured image address', 'ux-studio' ), $content, '' ),
			array( 'filename', __( 'File name', 'ux-studio' ), $content, '' ),
			array( 'id', __( 'ID', 'ux-studio' ), $content, '' ),
			array( 'pt_single', __( 'Content type, singular', 'ux-studio' ), $content, '' ),
			array( 'pt_plural', __( 'Content type, plural', 'ux-studio' ), $content, '' ),
			array( 'focuskw', __( 'Primary keyword', 'ux-studio' ), $content, '' ),
			array( 'keywords', __( 'All keywords', 'ux-studio' ), $content, '' ),
			array( 'customfield', __( 'Custom field', 'ux-studio' ), $content, 'name' ),
			array( 'category', __( 'Category', 'ux-studio' ), $terms, '' ),
			array( 'categories', __( 'All categories', 'ux-studio' ), $terms, 'limit=3&separator=, &exclude=1,2' ),
			array( 'tag', __( 'Tag', 'ux-studio' ), $terms, '' ),
			array( 'tags', __( 'All tags', 'ux-studio' ), $terms, 'limit=3&separator=, &exclude=1,2' ),
			array( 'primary_term', __( 'Primary term', 'ux-studio' ), $terms, 'taxonomy' ),
			array( 'primary_taxonomy_terms', __( 'Primary term of the primary taxonomy', 'ux-studio' ), $terms, '' ),
			array( 'term', __( 'Term name', 'ux-studio' ), $terms, '' ),
			array( 'term_description', __( 'Term description', 'ux-studio' ), $terms, '' ),
			array( 'customterm', __( 'Term of a custom taxonomy', 'ux-studio' ), $terms, 'taxonomy' ),
			array( 'customterm_desc', __( 'Description of a custom taxonomy term', 'ux-studio' ), $terms, 'taxonomy' ),
			array( 'count', __( 'Number of items in the term', 'ux-studio' ), $terms, '' ),
			array( 'date', __( 'Publication date', 'ux-studio' ), $dates, 'F Y' ),
			array( 'modified', __( 'Modification date', 'ux-studio' ), $dates, 'F Y' ),
			array( 'currentdate', __( 'Today', 'ux-studio' ), $dates, '' ),
			array( 'currentday', __( 'Current day', 'ux-studio' ), $dates, '' ),
			array( 'currentmonth', __( 'Current month', 'ux-studio' ), $dates, '' ),
			array( 'currentyear', __( 'Current year', 'ux-studio' ), $dates, '' ),
			array( 'currenttime', __( 'Current time', 'ux-studio' ), $dates, 'H:i' ),
			array( 'name', __( 'Author name', 'ux-studio' ), $author, '' ),
			array( 'userid', __( 'Author ID', 'ux-studio' ), $author, '' ),
			array( 'user_description', __( 'Author biography', 'ux-studio' ), $author, '' ),
			array( 'page', __( 'Page X of Y, from page 2', 'ux-studio' ), $other, '' ),
			array( 'pagenumber', __( 'Page number', 'ux-studio' ), $other, '' ),
			array( 'pagetotal', __( 'Number of pages', 'ux-studio' ), $other, '' ),
			array( 'search_query', __( 'Searched phrase', 'ux-studio' ), $other, '' ),
			array( 'randomword', __( 'One of the words (stable per page)', 'ux-studio' ), $other, 'one|two' ),
		);
		if ( function_exists( 'wc_get_product' ) ) {
			$items[] = array( 'wc_price', __( 'Product price', 'ux-studio' ), $woo, '' );
			$items[] = array( 'wc_sku', __( 'Product code (SKU)', 'ux-studio' ), $woo, '' );
			$items[] = array( 'wc_shortdesc', __( 'Product short description', 'ux-studio' ), $woo, '' );
			$items[] = array( 'wc_brand', __( 'Product brand', 'ux-studio' ), $woo, '' );
		}
		foreach ( self::$custom as $name => $variable ) {
			$items[] = array( $name, $variable['label'], $other, '' );
		}
		return array_map( static fn ( array $i ): array => array_combine( array( 'name', 'label', 'group', 'args' ), $i ), $items );
	}

	/**
	 * @return string|null Null for an unknown name.
	 */
	private static function value( string $name, string $args, Context $c ): ?string {
		if ( isset( self::$custom[ $name ] ) ) {
			return (string) call_user_func( self::$custom[ $name ]['callback'], $c, $args );
		}
		$post = $c->object instanceof \WP_Post ? $c->object : null;
		$term = $c->object instanceof \WP_Term ? $c->object : null;

		switch ( $name ) {
			case 'sitename':
				return self::plain( get_bloginfo( 'name' ) );
			case 'sitedesc':
				return self::plain( get_bloginfo( 'description' ) );
			case 'org_name':
				return (string) Config::runtime( 'org.name', self::plain( get_bloginfo( 'name' ) ) );
			case 'org_url':
				return (string) Config::runtime( 'org.url', home_url( '/' ) );
			case 'org_logo':
				return (string) Config::runtime( 'org.logo', '' );
			case 'title':
				return self::title( $c );
			case 'parent_title':
				if ( $post && $post->post_parent ) {
					return self::plain( get_the_title( $post->post_parent ) );
				}
				if ( $term && $term->parent ) {
					$parent = get_term( $term->parent );
					return $parent instanceof \WP_Term ? self::plain( $parent->name ) : '';
				}
				return '';
			case 'excerpt':
			case 'excerpt_only':
				return $post ? self::excerpt( $post, 'excerpt_only' === $name ) : '';
			case 'seo_title':
			case 'seo_description':
				static $depth = 0;
				if ( $depth > 0 ) {
					return '';
				}
				++$depth;
				try {
					$resolver = new Resolver( $c );
					return 'seo_title' === $name ? $resolver->title() : $resolver->description();
				} finally {
					--$depth;
				}
			case 'url':
				return ( new Resolver( $c ) )->permalink();
			case 'post_thumbnail':
				return $post ? (string) get_the_post_thumbnail_url( $post, 'full' ) : '';
			case 'filename':
				return $post && 'attachment' === $post->post_type ? wp_basename( (string) get_attached_file( $post->ID ) ) : '';
			case 'id':
				return $c->id ? (string) $c->id : '';
			case 'pt_single':
			case 'pt_plural':
				// The shop: its page is what the archive is called.
				if ( 'pt_plural' === $name && ! empty( $c->extra['meta_post'] ) ) {
					return self::title( $c );
				}
				$type = $c->subtype && 'term' !== $c->kind ? get_post_type_object( $c->subtype ) : null;
				if ( ! $type ) {
					return '';
				}
				return (string) ( 'pt_single' === $name ? $type->labels->singular_name : $type->labels->name );
			case 'focuskw':
			case 'keywords':
				$keywords = '' !== $c->meta_type() ? Meta::get( $c->meta_type(), $c->id )['keywords'] : array();
				return 'focuskw' === $name ? (string) ( $keywords[0] ?? '' ) : implode( ', ', $keywords );
			case 'customfield':
				$key = trim( $args );
				// Protected (underscore) fields are never exposed.
				if ( '' === $key || str_starts_with( $key, '_' ) || '' === $c->meta_type() ) {
					return '';
				}
				$value = get_metadata( $c->meta_type(), $c->id, $key, true );
				return is_scalar( $value ) ? self::plain( (string) $value ) : '';
			case 'category':
				return $term && 'category' === $term->taxonomy ? self::plain( $term->name ) : self::primary_term( $post, 'category' );
			case 'tag':
				return $term && 'post_tag' === $term->taxonomy ? self::plain( $term->name ) : self::primary_term( $post, 'post_tag' );
			case 'categories':
				return self::term_list( $post, $post && 'product' === $post->post_type ? 'product_cat' : 'category', $args );
			case 'tags':
				return self::term_list( $post, $post && 'product' === $post->post_type ? 'product_tag' : 'post_tag', $args );
			case 'primary_term':
				return self::primary_term( $post, sanitize_key( $args ) );
			case 'primary_taxonomy_terms':
				if ( ! $post ) {
					return '';
				}
				$taxonomy = (string) ( Config::template( 'pt', $post->post_type )['primary_taxonomy'] ?? '' );
				return self::primary_term( $post, $taxonomy ? $taxonomy : ( 'product' === $post->post_type ? 'product_cat' : 'category' ) );
			case 'term':
				return $term ? self::plain( $term->name ) : '';
			case 'term_description':
				return $term ? self::shorten( self::plain( $term->description ) ) : '';
			case 'customterm':
				$taxonomy = sanitize_key( $args );
				if ( $term && $term->taxonomy === $taxonomy ) {
					return self::plain( $term->name );
				}
				return self::primary_term( $post, $taxonomy );
			case 'customterm_desc':
				$taxonomy = sanitize_key( $args );
				if ( $term && $term->taxonomy === $taxonomy ) {
					return self::shorten( self::plain( $term->description ) );
				}
				$found = self::primary_term_object( $post, $taxonomy );
				return $found ? self::shorten( self::plain( $found->description ) ) : '';
			case 'count':
				return $term ? (string) (int) $term->count : '';
			case 'date':
				if ( 'date' === $c->kind ) {
					return self::archive_date( $c, $args );
				}
				return $post ? (string) get_the_date( $args, $post ) : '';
			case 'modified':
				return $post ? (string) get_the_modified_date( $args, $post ) : '';
			case 'currentdate':
				return (string) wp_date( '' !== $args ? $args : (string) get_option( 'date_format' ) );
			case 'currentday':
				return (string) wp_date( 'j' );
			case 'currentmonth':
				return (string) wp_date( 'F' );
			case 'currentyear':
				return (string) wp_date( 'Y' );
			case 'currenttime':
				return (string) wp_date( '' !== $args ? $args : (string) get_option( 'time_format' ) );
			case 'name':
			case 'userid':
			case 'user_description':
				$user_id = $c->object instanceof \WP_User ? (int) $c->object->ID : (int) ( $post->post_author ?? 0 );
				if ( ! $user_id ) {
					return '';
				}
				if ( 'userid' === $name ) {
					return (string) $user_id;
				}
				$value = self::plain( (string) get_the_author_meta( 'name' === $name ? 'display_name' : 'description', $user_id ) );
				return 'name' === $name ? $value : self::shorten( $value );
			case 'page':
				if ( $c->page < 2 ) {
					return '';
				}
				$total = max( $c->page, self::page_total( $c ) );
				/* translators: 1: page number, 2: number of pages. */
				return (string) Config::runtime( 'titles.separator', '-' ) . ' ' . sprintf( __( 'Page %1$d of %2$d', 'ux-studio' ), $c->page, $total );
			case 'pagenumber':
				return (string) $c->page;
			case 'pagetotal':
				return (string) max( $c->page, self::page_total( $c ) );
			case 'search_query':
				return self::plain( (string) ( $c->extra['search'] ?? '' ) );
			case 'randomword':
				$words = array_values( array_filter( array_map( 'trim', explode( '|', $args ) ), 'strlen' ) );
				return $words ? $words[ abs( crc32( $c->kind . $c->subtype . $c->id ) ) % count( $words ) ] : '';
			case 'wc_price':
			case 'wc_sku':
			case 'wc_shortdesc':
			case 'wc_brand':
				return self::woo( $name, $post );
			default:
				return null;
		}
	}

	private static function plain( string $value ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/** Cut at a word boundary. */
	private static function shorten( string $text, int $max = 155 ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( $space > $max / 2 ? mb_substr( $cut, 0, $space ) : $cut, ' ,;:.-' ) . '…';
	}

	private static function title( Context $c ): string {
		if ( $c->object instanceof \WP_Post ) {
			return self::plain( (string) $c->object->post_title );
		}
		if ( $c->object instanceof \WP_Term ) {
			return self::plain( $c->object->name );
		}
		if ( $c->object instanceof \WP_User ) {
			return self::plain( $c->object->display_name );
		}
		if ( ! empty( $c->extra['meta_post'] ) ) {
			return self::plain( (string) get_the_title( (int) $c->extra['meta_post'] ) );
		}
		if ( 'archive' === $c->kind && $c->object ) {
			return (string) $c->object->labels->name;
		}
		if ( 'date' === $c->kind ) {
			return self::archive_date( $c, '' );
		}
		return 'home' === $c->kind ? self::plain( get_bloginfo( 'name' ) ) : '';
	}

	/**
	 * Excerpt without running content filters (no queries, no shortcodes). Never built from protected content.
	 */
	private static function excerpt( \WP_Post $post, bool $manual_only ): string {
		if ( '' !== (string) $post->post_password ) {
			return '';
		}
		if ( '' !== trim( (string) $post->post_excerpt ) ) {
			return self::shorten( self::plain( $post->post_excerpt ) );
		}
		if ( $manual_only ) {
			return '';
		}
		$text = (string) preg_replace( '/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', (string) $post->post_content );
		$text = strip_shortcodes( $text );
		$text = (string) preg_replace( '/<\/(p|h[1-6]|li|div)>/i', ' ', $text );
		return self::shorten( self::plain( $text ) );
	}

	private static function primary_term_object( ?\WP_Post $post, string $taxonomy ): ?object {
		// Asking for the categories of a page would cost a query of its own on every view.
		if ( ! $post || '' === $taxonomy || ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
			return null;
		}
		$terms = get_the_terms( $post, $taxonomy );
		if ( ! is_array( $terms ) || ! $terms ) {
			return null;
		}
		$primary = (int) ( Meta::get( 'post', (int) $post->ID )['primary'][ $taxonomy ] ?? 0 );
		foreach ( $terms as $term ) {
			if ( $primary && (int) $term->term_id === $primary ) {
				return $term;
			}
		}
		return reset( $terms );
	}

	private static function primary_term( ?\WP_Post $post, string $taxonomy ): string {
		$term = self::primary_term_object( $post, $taxonomy );
		return $term ? self::plain( $term->name ) : '';
	}

	/** Terms of the post; args: limit=3&separator=, &exclude=1,2. */
	private static function term_list( ?\WP_Post $post, string $taxonomy, string $args ): string {
		$terms = $post && is_object_in_taxonomy( $post->post_type, $taxonomy ) ? get_the_terms( $post, $taxonomy ) : false;
		if ( ! is_array( $terms ) ) {
			return '';
		}
		$options = array(
			'limit'     => 0,
			'separator' => ', ',
			'exclude'   => '',
		);
		foreach ( '' !== $args ? explode( '&', $args ) : array() as $pair ) {
			$parts = explode( '=', $pair, 2 );
			if ( 2 === count( $parts ) && isset( $options[ trim( $parts[0] ) ] ) ) {
				$options[ trim( $parts[0] ) ] = $parts[1];
			}
		}
		$exclude = array_map( 'intval', explode( ',', (string) $options['exclude'] ) );
		$names   = array();
		foreach ( $terms as $term ) {
			if ( ! in_array( (int) $term->term_id, $exclude, true ) ) {
				$names[] = self::plain( $term->name );
			}
		}
		if ( (int) $options['limit'] > 0 ) {
			$names = array_slice( $names, 0, (int) $options['limit'] );
		}
		return implode( (string) $options['separator'], $names );
	}

	private static function archive_date( Context $c, string $format ): string {
		$year  = (int) ( $c->extra['year'] ?? 0 );
		$month = (int) ( $c->extra['month'] ?? 0 );
		$day   = (int) ( $c->extra['day'] ?? 0 );
		$m     = (string) ( $c->extra['m'] ?? '' );
		if ( ! $year && strlen( $m ) >= 4 ) {
			$year  = (int) substr( $m, 0, 4 );
			$month = (int) substr( $m, 4, 2 );
			$day   = (int) substr( $m, 6, 2 );
		}
		if ( ! $year ) {
			return '';
		}
		if ( '' === $format ) {
			$format = $day ? (string) get_option( 'date_format' ) : ( $month ? 'F Y' : 'Y' );
		}
		return (string) wp_date( $format, gmmktime( 12, 0, 0, $month ? $month : 1, $day ? $day : 1, $year ), new \DateTimeZone( 'UTC' ) );
	}

	private static function page_total( Context $c ): int {
		if ( $c->is_listing() ) {
			return (int) ( $GLOBALS['wp_query']->max_num_pages ?? 1 );
		}
		return $c->object instanceof \WP_Post ? substr_count( (string) $c->object->post_content, '<!--nextpage-->' ) + 1 : 1;
	}

	private static function woo( string $name, ?\WP_Post $post ): string {
		if ( ! $post || 'product' !== $post->post_type || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		if ( 'wc_brand' === $name ) {
			foreach ( (array) apply_filters( 'uxstudio_seo_brand_taxonomies', array( 'product_brand', 'pa_brand', 'pa_znacka' ) ) as $taxonomy ) {
				$brand = taxonomy_exists( $taxonomy ) ? self::primary_term( $post, $taxonomy ) : '';
				if ( '' !== $brand ) {
					return $brand;
				}
			}
			return '';
		}
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return '';
		}
		if ( 'wc_sku' === $name ) {
			return (string) $product->get_sku();
		}
		if ( 'wc_shortdesc' === $name ) {
			return self::shorten( self::plain( strip_shortcodes( (string) $product->get_short_description() ) ) );
		}
		$price = $product->get_price();
		return '' === (string) $price ? '' : str_replace( "\xc2\xa0", ' ', self::plain( (string) wc_price( wc_get_price_to_display( $product ) ) ) );
	}
}
