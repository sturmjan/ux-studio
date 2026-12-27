<?php
/**
 * WooCommerce: settings, indexing of shop pages, breadcrumbs, the shop page, sitemap.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Woo;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Index;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Part;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Rest\WooController;
use UxStudio\Seo\Sitemap\SitemapPart;

defined( 'ABSPATH' ) || exit;

/**
 * Without WooCommerce only the settings section and the status route exist.
 */
final class WooPart implements Part {

	/** Switches a public request needs, with their defaults. */
	public const FLAGS = array(
		'schema'                => true,
		'price_valid_year'      => true,
		'noindex_hidden'        => true,
		'noindex_filtered'      => true,
		'remove_product_base'   => false,
		'remove_category_base'  => false,
		'remove_parent_slugs'   => false,
	);

	/** Text settings a public request may need. */
	private const TEXTS = array( 'brand_taxonomy', 'gtin_meta', 'mpn_meta', 'isbn_meta' );

	public static function active(): bool {
		return function_exists( 'wc_get_product' ) && function_exists( 'wc_get_page_id' );
	}

	/** @return mixed */
	public static function option( string $key ) {
		return Config::runtime( 'woo.' . $key, self::FLAGS[ $key ] ?? '' );
	}

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'settings_schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		if ( ! self::active() ) {
			return;
		}
		Permalinks::boot();
		ProductData::boot();
		ProductOutput::boot();

		add_filter( 'uxstudio_seo_robots', array( self::class, 'robots' ), 10, 2 );
		add_filter( 'uxstudio_seo_archive_page', array( self::class, 'archive_page' ), 10, 2 );
		add_filter( 'uxstudio_seo_sitemap_archive', array( self::class, 'sitemap_archive' ), 10, 2 );
		add_filter( 'uxstudio_seo_sitemap_images', array( self::class, 'gallery' ), 10, 2 );
		add_filter( 'uxstudio_seo_breadcrumbs', array( self::class, 'breadcrumbs' ), 10, 2 );
		add_filter( 'uxstudio_seo_brand_taxonomies', array( self::class, 'brand_taxonomies' ) );
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'settings_saved' ), 30 );
		if ( Config::enabled() ) {
			add_action( 'uxstudio_seo_meta_updated', array( self::class, 'shop_changed' ), 30, 2 );
			add_action( 'save_post_page', array( self::class, 'page_saved' ), 30 );
		}
	}

	public static function rest(): void {
		( new WooController() )->register_routes();
	}

	/**
	 * @param array  $fields  Schema fields.
	 * @param string $section Section id.
	 * @return array
	 */
	public static function settings_schema( $fields, $section ): array {
		if ( 'woo' !== $section ) {
			return (array) $fields;
		}
		$field = static fn ( string $key, string $type, string $label, $default ): array => compact( 'key', 'type', 'label', 'default' );
		return array(
			$field( 'schema', 'toggle', __( 'Product structured data', 'ux-studio' ), true ),
			$field( 'price_valid_year', 'toggle', __( 'State that prices without a sale end are valid until the end of next year', 'ux-studio' ), true ),
			$field( 'brand_taxonomy', 'text', __( 'Taxonomy or attribute with the brand', 'ux-studio' ), '' ),
			$field( 'gtin_meta', 'text', __( 'Custom field with the GTIN (EAN)', 'ux-studio' ), '' ),
			$field( 'mpn_meta', 'text', __( 'Custom field with the MPN', 'ux-studio' ), '' ),
			$field( 'isbn_meta', 'text', __( 'Custom field with the ISBN', 'ux-studio' ), '' ),
			$field( 'noindex_hidden', 'toggle', __( 'Hide products that are hidden in the shop from search engines', 'ux-studio' ), true ),
			$field( 'noindex_filtered', 'toggle', __( 'Hide filtered, sorted and add to cart addresses from search engines', 'ux-studio' ), true ),
			$field( 'remove_product_base', 'toggle', __( 'Remove the product base from addresses', 'ux-studio' ), false ),
			$field( 'remove_category_base', 'toggle', __( 'Remove the product category base from addresses', 'ux-studio' ), false ),
			$field( 'remove_parent_slugs', 'toggle', __( 'Remove parent categories from category addresses', 'ux-studio' ), false ),
		);
	}

	/**
	 * @param array $runtime Runtime.
	 * @param array $stored  Saved settings.
	 * @return array
	 */
	public static function runtime( $runtime, $stored ): array {
		$runtime = (array) $runtime;
		$woo     = array_intersect_key( (array) ( $stored['woo'] ?? array() ), self::FLAGS + array_flip( self::TEXTS ) );
		// The name of the shop step in breadcrumbs, so that a product page does not load the shop page.
		$shop = self::active() ? (int) wc_get_page_id( 'shop' ) : 0;
		if ( $shop > 0 ) {
			$label = (string) Meta::get( 'post', $shop )['breadcrumb'];
			$label = '' !== $label ? $label : html_entity_decode( wp_strip_all_tags( (string) get_the_title( $shop ) ), ENT_QUOTES, 'UTF-8' );
			if ( '' !== $label ) {
				$woo['shop_label'] = mb_substr( $label, 0, 100 );
			}
		}
		if ( $woo ) {
			$runtime['woo'] = $woo;
		}
		return $runtime;
	}

	public static function page_saved( $post_id ): void {
		if ( (int) wc_get_page_id( 'shop' ) === (int) $post_id ) {
			Config::compile();
		}
	}

	public static function shop_changed( $type, $id ): void {
		if ( 'post' === $type ) {
			self::page_saved( $id );
		}
	}

	/** Ids of the cart, checkout and account pages. */
	public static function private_pages(): array {
		return array_values( array_filter( array_map( static fn ( string $p ): int => (int) wc_get_page_id( $p ), array( 'cart', 'checkout', 'myaccount' ) ), static fn ( int $id ): bool => $id > 0 ) );
	}

	/** Is the product left out of both the catalog and the search of the shop? */
	public static function is_hidden( object $post ): bool {
		$terms = get_the_terms( $post, 'product_visibility' );
		if ( ! is_array( $terms ) ) {
			return false;
		}
		$slugs = array_map( static fn ( $t ): string => (string) $t->slug, $terms );
		return in_array( 'exclude-from-catalog', $slugs, true ) && in_array( 'exclude-from-search', $slugs, true );
	}

	/** Does the address ask for a filtered, sorted or cart changing variant of a page? */
	public static function is_variant_request( array $query ): bool {
		foreach ( array_keys( $query ) as $key ) {
			if ( in_array( $key, array( 'orderby', 'min_price', 'max_price', 'rating_filter', 'add-to-cart' ), true ) || str_starts_with( (string) $key, 'filter_' ) || str_starts_with( (string) $key, 'query_type_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array   $robots  Directives.
	 * @param Context $context Page.
	 * @return array
	 */
	public static function robots( $robots, $context ): array {
		$robots = (array) $robots;
		$post   = $context->object instanceof \WP_Post ? $context->object : null;
		$off    = false;
		if ( $post && in_array( (int) $post->ID, self::private_pages(), true ) ) {
			$off = true;
		} elseif ( $post && 'product' === $post->post_type && self::option( 'noindex_hidden' ) && self::is_hidden( $post ) ) {
			$off = true;
		}
		// Somebody who asked for this very object to be indexed keeps it.
		if ( $off && '' !== $context->meta_type() && true === ( Meta::get( $context->meta_type(), $context->id )['robots']['index'] ?? null ) ) {
			$off = false;
		}
		// Only while the page itself is printed: the index is also written during requests that carry such parameters.
		if ( ! $off && self::option( 'noindex_filtered' ) && doing_action( 'wp_head' ) && ! empty( $_GET ) && self::is_variant_request( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads the names of parameters.
			$off = true;
		}
		if ( $off ) {
			$robots['index'] = false;
		}
		return $robots;
	}

	/**
	 * The shop is an archive of products that has a page of its own with its own SEO data.
	 *
	 * @param int    $id        Page id.
	 * @param string $post_type Post type of the archive.
	 */
	public static function archive_page( $id, $post_type ): int {
		if ( 'product' !== $post_type ) {
			return (int) $id;
		}
		return max( 0, (int) wc_get_page_id( 'shop' ) );
	}

	/** The shop page is listed with the pages, so the product sitemap does not repeat it. */
	public static function sitemap_archive( $listed, $post_type ): bool {
		return 'product' === $post_type && (int) wc_get_page_id( 'shop' ) > 0 ? false : (bool) $listed;
	}

	/**
	 * @param string[] $images Addresses.
	 * @param object   $post   WP_Post.
	 * @return string[]
	 */
	public static function gallery( $images, $post ): array {
		$images = (array) $images;
		if ( 'product' !== $post->post_type ) {
			return $images;
		}
		$ids = array_filter( array_map( 'intval', explode( ',', (string) get_post_meta( $post->ID, '_product_image_gallery', true ) ) ) );
		foreach ( array_slice( $ids, 0, 100 ) as $id ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src ) {
				$images[] = (string) $src[0];
			}
		}
		return array_values( array_unique( $images ) );
	}

	/**
	 * The shop step of the trail carries the name of the shop page, not of the post type.
	 *
	 * @param array   $items   Trail.
	 * @param Context $context Page.
	 * @return array
	 */
	public static function breadcrumbs( $items, $context ): array {
		$items = (array) $items;
		$label = (string) Config::runtime( 'woo.shop_label', '' );
		if ( '' === $label ) {
			return $items;
		}
		$url = null;
		foreach ( $items as $i => $item ) {
			// The first step is the home page.
			if ( 0 === $i ) {
				continue;
			}
			$url ??= (string) get_post_type_archive_link( 'product' );
			if ( (string) $item['url'] === $url ) {
				$items[ $i ]['label'] = $label;
			}
		}
		return $items;
	}

	/** @param string[] $taxonomies Candidates. @return string[] */
	public static function brand_taxonomies( $taxonomies ): array {
		$own = sanitize_key( (string) Config::runtime( 'woo.brand_taxonomy', '' ) );
		return '' !== $own ? array_merge( array( $own ), (array) $taxonomies ) : (array) $taxonomies;
	}

	/** The index and the sitemap follow the new rules. */
	public static function settings_saved( string $section ): void {
		if ( 'woo' !== $section && 'general' !== $section ) {
			return;
		}
		if ( ! Config::enabled() ) {
			return;
		}
		$pages = self::private_pages();
		$shop  = (int) wc_get_page_id( 'shop' );
		foreach ( $shop > 0 ? array_merge( $pages, array( $shop ) ) : $pages as $id ) {
			Index::touch( 'post', $id );
		}
		ProductData::rebuild_all();
		if ( Parts::enabled( 'sitemap' ) ) {
			SitemapPart::flush();
		}
	}
}
