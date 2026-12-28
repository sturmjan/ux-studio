<?php
/**
 * Product schema of Easy Digital Downloads.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * A download page gets a Product node from the registry builder with the price of the shop, unless a schema was
 * chosen for it by hand or the content type says "none". The own Product data of the shop plugin is switched off.
 */
final class Edd {

	public static function boot(): void {
		add_filter( 'uxstudio_seo_schema_graph', array( self::class, 'graph' ), 10, 2 );
		add_filter( 'edd_generate_download_structured_data', array( self::class, 'silence' ), 99 );
	}

	private static function active(): bool {
		return function_exists( 'edd_get_download_price' ) && function_exists( 'edd_get_currency' )
			&& 'none' !== strtolower( (string) Config::runtime( 'titles.pt.download.schema', '' ) );
	}

	/** @param mixed $data Structured data of the shop plugin. */
	public static function silence( $data ) {
		return self::active() && Config::enabled() && Coexist::output_allowed() ? array() : $data;
	}

	/**
	 * @param array   $nodes   Graph.
	 * @param Context $context Page.
	 * @return array
	 */
	public static function graph( $nodes, $context ): array {
		$nodes = (array) $nodes;
		$post  = $context->object instanceof \WP_Post ? $context->object : null;
		if ( ! $post || 'download' !== $post->post_type || 'post' !== $context->kind || '' !== (string) $post->post_password || ! self::active() ) {
			return $nodes;
		}
		$rest = array();
		foreach ( $nodes as $node ) {
			if ( 'Product' !== ( $node['@type'] ?? '' ) ) {
				$rest[] = $node;
			} elseif ( ! str_ends_with( (string) ( $node['@id'] ?? '' ), '#schema-default' ) ) {
				return $nodes; // Entered by a person.
			}
		}

		$id     = (int) $post->ID;
		$prices = array();
		if ( function_exists( 'edd_has_variable_prices' ) && edd_has_variable_prices( $id ) ) {
			foreach ( (array) edd_get_variable_prices( $id ) as $price ) {
				if ( isset( $price['amount'] ) && is_numeric( $price['amount'] ) ) {
					$prices[] = (float) $price['amount'];
				}
			}
		}
		if ( ! $prices ) {
			$prices = array( (float) edd_get_download_price( $id ) );
		}
		$currency = (string) edd_get_currency();
		$sku      = function_exists( 'edd_get_download_sku' ) ? (string) edd_get_download_sku( $id ) : '';
		$node     = Builder::node(
			'Product',
			array(
				'price'         => (string) min( $prices ),
				'priceCurrency' => $currency,
				'availability'  => 'https://schema.org/InStock',
				'sku'           => '-' === $sku ? '' : $sku,
			),
			$context
		);
		if ( ! $node ) {
			return $nodes;
		}
		$url = (string) get_permalink( $post );
		if ( count( array_unique( $prices ) ) > 1 ) {
			$node['offers'] = array(
				'@type'         => 'AggregateOffer',
				'lowPrice'      => min( $prices ),
				'highPrice'     => max( $prices ),
				'priceCurrency' => $currency,
				'offerCount'    => count( $prices ),
				'availability'  => 'https://schema.org/InStock',
			);
		}
		$node['@id'] = $url . '#product';
		$node['url'] = $url;
		// The builder's review without a rating or notes would only repeat the author.
		unset( $node['review'] );
		foreach ( $rest as $other ) {
			if ( ( $other['@id'] ?? '' ) === $url . '#webpage' ) {
				$node['mainEntityOfPage'] = array( '@id' => $other['@id'] );
			}
		}
		$rest[] = $node;
		return $rest;
	}
}
