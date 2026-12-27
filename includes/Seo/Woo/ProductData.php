<?php
/**
 * Product data computed when a product changes, so that a product page only reads one meta value.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Woo;

use UxStudio\Seo\Config;
use UxStudio\Seo\Index;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Sitemap\SitemapPart;

defined( 'ABSPATH' ) || exit;

/**
 * Meta `_uxstudio_seo_product_data` = { v, node (JSON-LD without @id, URLs of the page and seller),
 * og { price, currency, availability, brand, sku } }.
 */
final class ProductData {

	public const KEY     = '_uxstudio_seo_product_data';
	public const JOB     = 'woo_product_data';
	public const VERSION = 1;

	private const MAX_VARIANTS = 50;
	private const MAX_REVIEWS  = 10;

	/** @var array<int, bool> Products to compute at the end of the request. */
	private static array $dirty = array();

	public static function boot(): void {
		Queue::handler( self::JOB, array( self::class, 'job' ), 1 );
		if ( ! Config::enabled() ) {
			return;
		}
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ) as $hook ) {
			add_action( $hook, array( self::class, 'touch' ) );
		}
		add_action( 'woocommerce_product_set_stock_status', array( self::class, 'touch' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( self::class, 'touch' ) );
		add_action( 'comment_post', array( self::class, 'on_comment' ), 99 );
		add_action( 'edit_comment', array( self::class, 'on_comment' ), 99 );
		add_action( 'wp_set_comment_status', array( self::class, 'on_comment' ), 99 );
	}

	/** Remember a product (or the parent of a variation) for the end of the request. */
	public static function touch( $id ): void {
		$id = (int) $id;
		if ( 'product_variation' === get_post_type( $id ) ) {
			$id = (int) wp_get_post_parent_id( $id );
		}
		if ( $id <= 0 || 'product' !== get_post_type( $id ) ) {
			return;
		}
		if ( ! self::$dirty ) {
			add_action( 'shutdown', array( self::class, 'flush' ) );
		}
		self::$dirty[ $id ] = true;
	}

	public static function on_comment( $comment_id ): void {
		$comment = get_comment( $comment_id );
		if ( $comment && 'product' === get_post_type( (int) $comment->comment_post_ID ) ) {
			self::touch( (int) $comment->comment_post_ID );
		}
	}

	public static function flush(): void {
		$ids         = array_keys( self::$dirty );
		self::$dirty = array();
		foreach ( $ids as $n => $id ) {
			// A bulk edit of thousands of products goes through the queue instead.
			if ( $n >= 20 ) {
				Queue::push( self::JOB, 'one:' . $id, array( 'id' => $id ) );
				continue;
			}
			self::save( $id );
		}
	}

	/** Compute every product again in the background. */
	public static function rebuild_all(): void {
		Queue::push( self::JOB, 'all', array( 'cursor' => 0 ) );
	}

	public static function job( array $payload ): void {
		if ( ! empty( $payload['id'] ) ) {
			self::save( (int) $payload['id'] );
			return;
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT %d", (int) ( $payload['cursor'] ?? 0 ), 25 ) );
		foreach ( $ids as $id ) {
			self::save( (int) $id );
		}
		if ( 25 === count( $ids ) ) {
			Queue::push( self::JOB, 'all', array( 'cursor' => (int) end( $ids ) ) );
		}
	}

	/** Compute and store one product; also refreshes its index row (its visibility may have changed). */
	public static function save( int $id ): void {
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return;
		}
		update_post_meta( $id, self::KEY, wp_slash( self::build( $product ) ) );
		if ( Config::enabled() ) {
			Index::touch( 'post', $id );
			if ( Parts::enabled( 'sitemap' ) ) {
				SitemapPart::invalidate( 'product', $id );
			}
		}
	}

	/**
	 * Stored data, or computed now for a simple product that has none yet (no write on a public request).
	 *
	 * @return array{node:array,og:array}|null
	 */
	public static function get( int $id ): ?array {
		$data = get_post_meta( $id, self::KEY, true );
		if ( is_array( $data ) && self::VERSION === (int) ( $data['v'] ?? 0 ) ) {
			return $data;
		}
		$product = wc_get_product( $id );
		return $product ? self::build( $product, true ) : null;
	}

	/**
	 * @param object $product WC_Product.
	 * @param bool   $live    Computed during a page view: no reviews and no variants (they would cost queries).
	 * @return array{v:int,node:array,og:array}
	 */
	public static function build( object $product, bool $live = false ): array {
		$id          = (int) $product->get_id();
		$description = trim( (string) $product->get_short_description() );
		$description = '' !== $description ? $description : (string) $product->get_description();
		$description = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $description ) ) ) );

		$brand = self::brand( $product );
		$node  = array(
			'@type'       => 'Product',
			'name'        => trim( html_entity_decode( wp_strip_all_tags( (string) $product->get_name() ), ENT_QUOTES, 'UTF-8' ) ),
			'description' => mb_substr( html_entity_decode( $description, ENT_QUOTES, 'UTF-8' ), 0, 5000 ),
			'sku'         => (string) $product->get_sku(),
			'image'       => self::images( array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', (array) $product->get_gallery_image_ids() ) ) ),
		);
		if ( '' !== $brand ) {
			$node['brand'] = array(
				'@type' => 'Brand',
				'name'  => $brand,
			);
		}
		$node += self::identifiers( $product );

		$variable = $product->is_type( 'variable' );
		if ( $variable ) {
			$variants = $live ? array() : self::variants( $product, $node['name'] );
			if ( $variants ) {
				$node['@type']          = 'ProductGroup';
				$node['productGroupID'] = '' !== $node['sku'] ? $node['sku'] : (string) $id;
				$varies                 = array();
				foreach ( $variants as $variant ) {
					foreach ( array( 'color', 'size', 'material', 'pattern' ) as $property ) {
						if ( isset( $variant[ $property ] ) ) {
							$varies[ $property ] = 'https://schema.org/' . $property;
						}
					}
				}
				if ( $varies ) {
					$node['variesBy'] = array_values( $varies );
				}
				$node['hasVariant'] = $variants;
			} else {
				$min = (string) $product->get_variation_price( 'min', true );
				$max = (string) $product->get_variation_price( 'max', true );
				if ( '' !== $min ) {
					$node['offers'] = array(
						'@type'         => 'AggregateOffer',
						'lowPrice'      => self::money( $min ),
						'highPrice'     => self::money( '' !== $max ? $max : $min ),
						'priceCurrency' => (string) get_woocommerce_currency(),
						'offerCount'    => max( 1, count( (array) $product->get_children() ) ),
						'availability'  => self::availability( (string) $product->get_stock_status() ),
					);
				}
			}
		} else {
			$offer = self::offer( $product );
			if ( $offer ) {
				$node['offers'] = $offer;
			}
		}

		$count = (int) $product->get_review_count();
		if ( $count > 0 && (float) $product->get_average_rating() > 0 ) {
			$node['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (float) $product->get_average_rating(),
				'reviewCount' => $count,
				'bestRating'  => 5,
				'worstRating' => 1,
			);
			$reviews = $live ? array() : self::reviews( $id );
			if ( $reviews ) {
				$node['review'] = $reviews;
			}
		}
		$node = array_filter( $node, static fn ( $v ): bool => '' !== $v && array() !== $v );

		$price = $variable ? (string) $product->get_variation_price( 'min', true ) : ( '' === (string) $product->get_price() ? '' : (string) wc_get_price_to_display( $product ) );
		$og    = array_filter(
			array(
				'price'        => '' !== $price ? self::money( $price ) : '',
				'currency'     => '' !== $price ? (string) get_woocommerce_currency() : '',
				'availability' => array(
					'instock'     => 'in stock',
					'outofstock'  => 'out of stock',
					'onbackorder' => 'available for order',
				)[ (string) $product->get_stock_status() ] ?? '',
				'brand'        => $brand,
				'sku'          => (string) $product->get_sku(),
			),
			'strlen'
		);
		return array(
			'v'    => self::VERSION,
			'node' => $node,
			'og'   => $og,
		);
	}

	private static function money( $value ): string {
		return number_format( (float) $value, function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2, '.', '' );
	}

	public static function availability( string $status ): string {
		$map = array(
			'instock'     => 'InStock',
			'outofstock'  => 'OutOfStock',
			'onbackorder' => 'BackOrder',
		);
		return 'https://schema.org/' . ( $map[ $status ] ?? 'InStock' );
	}

	private static function offer( object $product ): ?array {
		if ( '' === (string) $product->get_price() ) {
			return null;
		}
		$offer = array(
			'@type'         => 'Offer',
			'price'         => self::money( wc_get_price_to_display( $product ) ),
			'priceCurrency' => (string) get_woocommerce_currency(),
			'availability'  => self::availability( (string) $product->get_stock_status() ),
			'itemCondition' => 'https://schema.org/NewCondition',
		);
		$sale  = $product->is_on_sale() ? $product->get_date_on_sale_to() : null;
		if ( $sale ) {
			$offer['priceValidUntil'] = $sale->date( 'Y-m-d' );
		} elseif ( Config::runtime( 'woo.price_valid_year', true ) ) {
			$offer['priceValidUntil'] = ( (int) gmdate( 'Y' ) + 1 ) . '-12-31';
		}
		return $offer;
	}

	/** @return string[] */
	private static function images( array $ids ): array {
		$out = array();
		foreach ( array_slice( array_unique( array_filter( $ids ) ), 0, 10 ) as $id ) {
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src ) {
				$out[] = (string) $src[0];
			}
		}
		return $out;
	}

	/** Brand: the chosen taxonomy or attribute, else the common ones. */
	public static function brand( object $product ): string {
		$own        = sanitize_key( (string) Config::runtime( 'woo.brand_taxonomy', '' ) );
		$candidates = array_filter( array( $own, 'product_brand', 'pa_brand', 'pa_znacka' ) );
		foreach ( $candidates as $name ) {
			foreach ( array( $name, 'pa_' . $name ) as $taxonomy ) {
				if ( ! taxonomy_exists( $taxonomy ) ) {
					continue;
				}
				$terms = get_the_terms( (int) $product->get_id(), $taxonomy );
				if ( is_array( $terms ) && $terms ) {
					return html_entity_decode( (string) reset( $terms )->name, ENT_QUOTES, 'UTF-8' );
				}
			}
		}
		// A custom attribute typed on the product itself.
		return '' !== $own ? trim( (string) $product->get_attribute( $own ) ) : '';
	}

	/**
	 * gtin, mpn, isbn: the custom field named in the settings, then the fields of UX1 Studio, then WooCommerce.
	 *
	 * @return array<string, string>
	 */
	public static function identifiers( object $product ): array {
		$out = array();
		foreach ( array( 'gtin', 'mpn', 'isbn' ) as $key ) {
			$value  = '';
			$custom = (string) Config::runtime( 'woo.' . $key . '_meta', '' );
			if ( '' !== $custom ) {
				$value = (string) get_post_meta( (int) $product->get_id(), $custom, true );
			}
			if ( '' === $value ) {
				$value = (string) get_post_meta( (int) $product->get_id(), '_uxstudio_seo_' . $key, true );
			}
			if ( '' === $value && 'gtin' === $key && method_exists( $product, 'get_global_unique_id' ) ) {
				$value = (string) $product->get_global_unique_id();
			}
			$value = trim( $value );
			if ( 'mpn' !== $key ) {
				$value = (string) preg_replace( '/[\s\-]+/', '', $value );
				if ( ! preg_match( 'gtin' === $key ? '/^(\d{8}|\d{12,14})$/' : '/^(\d{9}[\dXx]|\d{13})$/', $value ) ) {
					$value = '';
				}
			}
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		if ( ! isset( $out['gtin'] ) && isset( $out['isbn'] ) && 13 === strlen( $out['isbn'] ) ) {
			$out['gtin'] = $out['isbn'];
		}
		return $out;
	}

	/** @return array<int, array<string, mixed>> */
	private static function variants( object $product, string $name ): array {
		$out = array();
		foreach ( array_slice( (array) $product->get_children(), 0, self::MAX_VARIANTS ) as $child ) {
			$variation = wc_get_product( (int) $child );
			if ( ! $variation || 'publish' !== $variation->get_status() ) {
				continue;
			}
			$item    = array( '@type' => 'Product' );
			$labels  = array();
			$related = array();
			foreach ( (array) $variation->get_attributes() as $key => $value ) {
				$value = (string) $value;
				if ( '' === $value ) {
					continue;
				}
				if ( taxonomy_exists( (string) $key ) ) {
					$term  = get_term_by( 'slug', $value, (string) $key );
					$value = $term ? (string) $term->name : $value;
				}
				$value    = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
				$labels[] = $value;
				$property = self::property( (string) $key );
				if ( '' !== $property ) {
					$related[ $property ] = $value;
				}
			}
			$item['name'] = $labels ? $name . ' - ' . implode( ', ', $labels ) : $name;
			$sku          = (string) $variation->get_sku();
			if ( '' !== $sku ) {
				$item['sku'] = $sku;
			}
			$item += self::identifiers( $variation ) + $related;
			$image = self::images( array( (int) $variation->get_image_id() ) );
			if ( $image ) {
				$item['image'] = $image[0];
			}
			$offer = self::offer( $variation );
			if ( ! $offer ) {
				continue;
			}
			$item['offers'] = $offer;
			$out[]          = $item;
		}
		return $out;
	}

	/** The schema.org property an attribute stands for. */
	public static function property( string $attribute ): string {
		$key = strtolower( (string) preg_replace( '/^(attribute_)?(pa_)?/', '', $attribute ) );
		return array(
			'color'    => 'color',
			'colour'   => 'color',
			'barva'    => 'color',
			'size'     => 'size',
			'velikost' => 'size',
			'material' => 'material',
			'pattern'  => 'pattern',
			'vzor'     => 'pattern',
		)[ $key ] ?? '';
	}

	/** Approved reviews with a rating, newest first. */
	private static function reviews( int $product_id ): array {
		$out = array();
		foreach ( (array) get_comments(
			array(
				'post_id' => $product_id,
				'status'  => 'approve',
				'type'    => 'review',
				'number'  => self::MAX_REVIEWS,
				'parent'  => 0,
			)
		) as $comment ) {
			$rating = (int) get_comment_meta( (int) $comment->comment_ID, 'rating', true );
			$author = trim( wp_strip_all_tags( (string) $comment->comment_author ) );
			if ( $rating < 1 || $rating > 5 || '' === $author ) {
				continue;
			}
			$out[] = array(
				'@type'         => 'Review',
				'author'        => array(
					'@type' => 'Person',
					'name'  => $author,
				),
				'datePublished' => gmdate( 'Y-m-d', strtotime( $comment->comment_date_gmt . ' UTC' ) ),
				'reviewBody'    => mb_substr( trim( wp_strip_all_tags( (string) $comment->comment_content ) ), 0, 2000 ),
				'reviewRating'  => array(
					'@type'       => 'Rating',
					'ratingValue' => $rating,
					'bestRating'  => 5,
					'worstRating' => 1,
				),
			);
		}
		return $out;
	}
}
