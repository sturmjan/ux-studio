<?php
/**
 * Text before and after the content of feed items.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Urls;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Variables;

defined( 'ABSPATH' ) || exit;

/**
 * HTML with variables. Besides the common ones: %postlink%, %authorlink%, %bloglink%, %blogdesclink%.
 */
final class Feed {

	public static function boot(): void {
		add_filter( 'the_content_feed', array( self::class, 'content' ), 20 );
		add_filter( 'the_excerpt_rss', array( self::class, 'content' ), 20 );
	}

	/**
	 * @param string $content Content of the item.
	 */
	public static function content( $content ): string {
		$post   = get_post();
		$before = (string) Config::get( 'urls.rss_before', '' );
		$after  = (string) Config::get( 'urls.rss_after', '' );
		if ( ! $post || ( '' === $before && '' === $after ) ) {
			return (string) $content;
		}
		$context = Context::for_post( (int) $post->ID );
		return ( '' !== $before ? '<p>' . self::expand( $before, $context ) . '</p>' : '' )
			. $content
			. ( '' !== $after ? '<p>' . self::expand( $after, $context ) . '</p>' : '' );
	}

	/** Replace the variables, leaving the HTML around them as it is. */
	public static function expand( string $template, Context $context ): string {
		return (string) preg_replace_callback(
			'/%([a-z0-9_]+)(\([^%()]*\))?%/i',
			static function ( array $m ) use ( $context ): string {
				$name  = strtolower( $m[1] );
				$post  = $context->object;
				$link  = static fn ( string $url, string $text ): string => '<a href="' . esc_url( $url ) . '">' . esc_html( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) . '</a>';
				$site  = (string) get_bloginfo( 'name' );
				$links = array( 'postlink', 'authorlink', 'bloglink', 'blogdesclink' );
				if ( in_array( $name, $links, true ) && $post instanceof \WP_Post ) {
					switch ( $name ) {
						case 'postlink':
							return $link( (string) get_permalink( $post ), (string) get_the_title( $post ) );
						case 'authorlink':
							return $link( (string) get_author_posts_url( (int) $post->post_author ), (string) get_the_author_meta( 'display_name', (int) $post->post_author ) );
						case 'bloglink':
							return $link( home_url( '/' ), $site );
						default:
							return $link( home_url( '/' ), $site . ' - ' . get_bloginfo( 'description' ) );
					}
				}
				return esc_html( Variables::replace( $m[0], $context ) );
			},
			$template
		);
	}
}
