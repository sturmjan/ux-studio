<?php
/**
 * Product node of the schema graph, product:* Open Graph tags and the admin fields for GTIN, MPN and ISBN.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Woo;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Head\MetaPart;
use UxStudio\Seo\Parts;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the Product JSON-LD of WooCommerce: its filters return nothing while the schema graph is printed.
 */
final class ProductOutput {

	public static function boot(): void {
		add_filter( 'uxstudio_seo_schema_graph', array( self::class, 'graph' ), 10, 2 );
		foreach ( array( 'product', 'review', 'website', 'breadcrumblist' ) as $type ) {
			add_filter( 'woocommerce_structured_data_' . $type, array( self::class, 'silence' ), 99 );
		}
		add_action( 'wp_head', array( self::class, 'open_graph' ), 3 );

		if ( ! Config::enabled() ) {
			return;
		}
		add_action( 'woocommerce_product_options_sku', array( self::class, 'product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( self::class, 'save_product' ) );
		add_action( 'woocommerce_variation_options_pricing', array( self::class, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( self::class, 'save_variation' ), 10, 2 );
	}

	private static function replaces(): bool {
		return Config::enabled() && Coexist::output_allowed() && WooPart::option( 'schema' ) && apply_filters( 'uxstudio_seo_schema_active', false );
	}

	/** @param mixed $data Structured data of WooCommerce. */
	public static function silence( $data ) {
		return self::replaces() ? array() : $data;
	}

	/**
	 * @param array   $nodes   Graph.
	 * @param Context $context Page.
	 * @return array
	 */
	public static function graph( $nodes, $context ): array {
		$nodes = (array) $nodes;
		$post  = $context->object instanceof \WP_Post ? $context->object : null;
		if ( ! $post || 'product' !== $post->post_type || 'post' !== $context->kind || '' !== (string) $post->post_password || ! WooPart::option( 'schema' ) ) {
			return $nodes;
		}
		$custom = null;
		$rest   = array();
		foreach ( $nodes as $node ) {
			$type = $node['@type'] ?? '';
			if ( 'Product' !== $type && 'ProductGroup' !== $type ) {
				$rest[] = $node;
			} elseif ( ! str_ends_with( (string) ( $node['@id'] ?? '' ), '#schema-default' ) ) {
				$custom ??= $node;
			}
		}
		// "none" as the schema type of products switches the automatic node off.
		if ( ! $custom && 'none' === strtolower( (string) Config::runtime( 'titles.pt.product.schema', '' ) ) ) {
			return $rest;
		}
		$data = ProductData::get( (int) $post->ID );
		if ( ! $data ) {
			return $nodes;
		}
		$url  = (string) get_permalink( $post );
		$node = $data['node'];
		if ( $custom ) {
			// What a person entered wins over the shop data.
			$group = 'ProductGroup' === $node['@type'];
			$node  = $custom + $node;
			if ( $group ) {
				$node['@type'] = 'ProductGroup';
				unset( $node['offers'] );
			}
		}
		$node['@id'] = $url . '#product';
		$node['url'] = $url;
		$seller      = array( '@id' => home_url( '/#' . ( 'person' === Config::runtime( 'entity.type', 'organization' ) ? 'person' : 'organization' ) ) );
		if ( isset( $node['offers']['@type'] ) ) {
			$node['offers'] += array(
				'url'    => $url,
				'seller' => $seller,
			);
		}
		foreach ( $node['hasVariant'] ?? array() as $i => $variant ) {
			$node['hasVariant'][ $i ]['offers'] += array(
				'url'    => $url,
				'seller' => $seller,
			);
		}
		foreach ( $rest as $i => $other ) {
			if ( ( $other['@id'] ?? '' ) === $url . '#webpage' ) {
				$node['mainEntityOfPage'] = array( '@id' => $other['@id'] );
			}
		}
		$rest[] = $node;
		return $rest;
	}

	public static function open_graph(): void {
		if ( ! is_singular( 'product' ) || ! Parts::enabled( 'social' ) ) {
			return;
		}
		$context = MetaPart::resolver()->context();
		$data    = $context->id > 0 ? ProductData::get( $context->id ) : null;
		$post    = $context->object;
		if ( ! $data || ! $post instanceof \WP_Post || '' !== (string) $post->post_password ) {
			return;
		}
		$tags = array(
			'product:price:amount'   => $data['og']['price'] ?? '',
			'product:price:currency' => $data['og']['currency'] ?? '',
			'product:availability'   => $data['og']['availability'] ?? '',
			'product:brand'          => $data['og']['brand'] ?? '',
			'product:retailer_item_id' => $data['og']['sku'] ?? '',
		);
		foreach ( $tags as $name => $value ) {
			if ( '' !== (string) $value ) {
				echo '<meta property="' . esc_attr( $name ) . '" content="' . esc_attr( (string) $value ) . '" />' . "\n";
			}
		}
	}

	private static function labels(): array {
		$labels = array(
			'mpn'  => __( 'Manufacturer number (MPN)', 'ux-studio' ),
			'isbn' => __( 'ISBN', 'ux-studio' ),
		);
		// WooCommerce 9.2 and newer has its own GTIN field.
		if ( ! method_exists( 'WC_Product', 'get_global_unique_id' ) ) {
			$labels = array( 'gtin' => __( 'GTIN (EAN)', 'ux-studio' ) ) + $labels;
		}
		return $labels;
	}

	public static function product_fields(): void {
		global $post;
		foreach ( self::labels() as $key => $label ) {
			woocommerce_wp_text_input(
				array(
					'id'    => '_uxstudio_seo_' . $key,
					'label' => $label,
					'value' => $post ? (string) get_post_meta( $post->ID, '_uxstudio_seo_' . $key, true ) : '',
				)
			);
		}
	}

	/** WooCommerce has checked its nonce before this hook. */
	public static function save_product( $post_id ): void {
		if ( ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		foreach ( array_keys( self::labels() ) as $key ) {
			$name = '_uxstudio_seo_' . $key;
			if ( isset( $_POST[ $name ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				self::store( (int) $post_id, $name, sanitize_text_field( (string) wp_unslash( $_POST[ $name ] ) ) ); // phpcs:ignore
			}
		}
		ProductData::touch( (int) $post_id );
	}

	public static function variation_fields( $loop, $variation_data, $variation ): void {
		foreach ( self::labels() as $key => $label ) {
			woocommerce_wp_text_input(
				array(
					'id'            => '_uxstudio_seo_' . $key . '_' . (int) $loop,
					'name'          => '_uxstudio_seo_var_' . $key . '[' . (int) $loop . ']',
					'label'         => $label,
					'value'         => (string) get_post_meta( (int) $variation->ID, '_uxstudio_seo_' . $key, true ),
					'wrapper_class' => 'form-row form-row-full',
				)
			);
		}
	}

	public static function save_variation( $variation_id, $loop ): void {
		if ( ! current_user_can( 'edit_post', (int) wp_get_post_parent_id( (int) $variation_id ) ) ) {
			return;
		}
		foreach ( array_keys( self::labels() ) as $key ) {
			$name = '_uxstudio_seo_var_' . $key;
			if ( isset( $_POST[ $name ][ $loop ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by WooCommerce.
				self::store( (int) $variation_id, '_uxstudio_seo_' . $key, sanitize_text_field( (string) wp_unslash( $_POST[ $name ][ $loop ] ) ) ); // phpcs:ignore
			}
		}
		ProductData::touch( (int) $variation_id );
	}

	private static function store( int $id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $id, $key );
		} else {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}
}
