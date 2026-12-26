<?php
/**
 * Open Graph and X card tags.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use UxStudio\Seo\Config;
use UxStudio\Seo\Head\MetaPart;
use UxStudio\Seo\Part;

defined( 'ABSPATH' ) || exit;

/**
 * Printed in the head; uses the same resolved values as the meta part (which may be switched off).
 */
final class SocialPart implements Part {

	public static function boot(): void {
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
		add_filter( 'jetpack_enable_open_graph', '__return_false' );
	}

	public static function head(): void {
		$resolver = MetaPart::resolver();
		$context  = $resolver->context();
		if ( in_array( $context->kind, array( '404', 'other' ), true ) ) {
			return;
		}
		$og = $resolver->og();
		$x  = $resolver->x();

		$tags = array(
			array( 'property', 'og:locale', $og['locale'] ),
			array( 'property', 'og:type', $og['type'] ),
			array( 'property', 'og:title', $og['title'] ),
			array( 'property', 'og:description', $og['description'] ),
			array( 'property', 'og:url', $og['url'] ),
			array( 'property', 'og:site_name', $og['site_name'] ),
		);
		if ( $og['image'] ) {
			$tags[] = array( 'property', 'og:image', $og['image']['url'] );
			$tags[] = array( 'property', 'og:image:width', $og['image']['width'] ?: '' );
			$tags[] = array( 'property', 'og:image:height', $og['image']['height'] ?: '' );
			$tags[] = array( 'property', 'og:image:alt', $og['image']['alt'] );
			$tags[] = array( 'property', 'og:image:type', $og['image']['type'] );
		}
		$post = $context->object instanceof \WP_Post ? $context->object : null;
		if ( 'article' === $og['type'] && $post ) {
			$tags[] = array( 'property', 'article:published_time', (string) get_post_time( 'c', true, $post ) );
			$tags[] = array( 'property', 'article:modified_time', (string) get_post_modified_time( 'c', true, $post ) );
			$tags[] = array( 'property', 'og:updated_time', (string) get_post_modified_time( 'c', true, $post ) );
		}
		$tags[] = array( 'property', 'fb:app_id', (string) Config::runtime( 'social.facebook_app_id', '' ) );
		if ( 'article' === $og['type'] ) {
			$tags[] = array( 'property', 'article:publisher', (string) Config::runtime( 'social.facebook_url', '' ) );
		}

		$tags[] = array( 'name', 'twitter:card', $x['card'] );
		$tags[] = array( 'name', 'twitter:title', $x['title'] );
		$tags[] = array( 'name', 'twitter:description', $x['description'] );
		$tags[] = array( 'name', 'twitter:site', $x['site'] );
		if ( $x['image'] ) {
			$tags[] = array( 'name', 'twitter:image', $x['image']['url'] );
		}
		if ( 'article' === $og['type'] && $post && Config::runtime( 'social.slack_labels', true ) ) {
			$minutes = max( 1, (int) ceil( count( (array) preg_split( '/\s+/u', trim( wp_strip_all_tags( (string) $post->post_content ) ), -1, PREG_SPLIT_NO_EMPTY ) ) / 200 ) );
			$tags[]  = array( 'name', 'twitter:label1', __( 'Reading time', 'ux-studio' ) );
			/* translators: %d: minutes. */
			$tags[] = array( 'name', 'twitter:data1', sprintf( _n( '%d minute', '%d minutes', $minutes, 'ux-studio' ), $minutes ) );
		}

		foreach ( $tags as $tag ) {
			$value = (string) $tag[2];
			if ( '' === $value ) {
				continue;
			}
			$is_url = in_array( $tag[1], array( 'og:url', 'og:image', 'twitter:image', 'article:publisher' ), true );
			echo '<meta ' . esc_attr( $tag[0] ) . '="' . esc_attr( $tag[1] ) . '" content="' . ( $is_url ? esc_url( $value ) : esc_attr( $value ) ) . '" />' . "\n";
		}
	}
}
