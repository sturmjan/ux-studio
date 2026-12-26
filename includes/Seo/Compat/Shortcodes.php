<?php
/**
 * Shortcodes of the old plugins.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * A shortcode somebody else registered is left alone. What has no counterpart prints nothing instead of its own code.
 */
final class Shortcodes {

	/**
	 * @param string[] $origins Plugins to stand in for.
	 */
	public static function register( array $origins ): void {
		$codes = array();
		if ( in_array( VariableConverter::RANK_MATH, $origins, true ) ) {
			$codes += array(
				'rank_math_breadcrumb'     => 'breadcrumb',
				'rank_math_rich_snippet'   => 'rich_snippet',
				'rank_math_review_snippet' => 'rich_snippet',
				'rank_math_contact_info'   => 'contact',
				'rank_math_html_sitemap'   => 'html_sitemap',
			);
		}
		if ( in_array( VariableConverter::YOAST, $origins, true ) ) {
			$codes += array(
				'wpseo_breadcrumb'    => 'breadcrumb',
				'wpseo_address'       => 'contact',
				'wpseo_map'           => 'none',
				'wpseo_opening_hours' => 'none',
				'wpseo_sitemap'       => 'html_sitemap',
			);
		}
		foreach ( $codes as $code => $method ) {
			if ( ! shortcode_exists( $code ) ) {
				add_shortcode( $code, array( self::class, $method ) );
			}
		}
	}

	public static function breadcrumb(): string {
		return Render::html( Context::current() );
	}

	public static function none(): string {
		return '';
	}

	public static function html_sitemap(): string {
		return (string) apply_filters( 'uxstudio_seo_html_sitemap', '' );
	}

	/** Name, address, phone and e-mail of the site's organization. */
	public static function contact(): string {
		$entity  = (array) Config::get( 'entity', array() );
		$address = array_filter( array_map( 'strval', (array) ( $entity['address'] ?? array() ) ) );
		$rows    = array_filter(
			array(
				(string) ( $entity['name'] ?? '' ),
				implode( ', ', $address ),
				(string) ( $entity['phone'] ?? '' ),
				(string) ( $entity['email'] ?? '' ),
			)
		);
		return $rows ? '<address class="uxs-contact">' . implode( '<br />', array_map( 'esc_html', $rows ) ) . '</address>' : '';
	}

	/**
	 * Visible list of the values of a structured data block of the post.
	 *
	 * @param array|string $atts id, post_id.
	 */
	public static function rich_snippet( $atts ): string {
		$atts    = (array) $atts;
		$post_id = (int) ( $atts['post_id'] ?? 0 );
		$post_id = $post_id ? $post_id : (int) get_the_ID();
		// Only what a visitor may read.
		if ( ! $post_id || ! is_post_publicly_viewable( $post_id ) && ! current_user_can( 'edit_post', $post_id ) || post_password_required( $post_id ) ) {
			return '';
		}
		$wanted = (string) ( $atts['id'] ?? '' );
		$out    = '';
		foreach ( (array) Meta::get( 'post', $post_id )['schema'] as $schema ) {
			if ( '' !== $wanted && sanitize_key( $wanted ) !== $schema['id'] ) {
				continue;
			}
			$rows = '';
			foreach ( (array) ( $schema['data'] ?? array() ) as $key => $value ) {
				if ( is_string( $value ) && '' !== $value && '@' !== substr( (string) $key, 0, 1 ) && false === strpos( $value, '%' ) ) {
					$rows .= '<dt>' . esc_html( ucfirst( (string) $key ) ) . '</dt><dd>' . wp_kses_post( $value ) . '</dd>';
				}
			}
			if ( '' !== $rows ) {
				$out .= '<div class="uxs-snippet uxs-snippet-' . esc_attr( strtolower( $schema['type'] ) ) . '"><dl>' . $rows . '</dl></div>';
			}
		}
		return $out;
	}
}
