<?php
/**
 * Head output: title, description, robots, canonical, prev/next, verification tags.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Head;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Part;
use UxStudio\Seo\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Everything goes through WordPress hooks; there is no output buffer.
 */
final class MetaPart implements Part {

	private static ?Resolver $resolver = null;

	public static function boot(): void {
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 15 );
		add_filter( 'wp_robots', array( self::class, 'robots' ), 20 );
		add_action( 'wp_head', array( self::class, 'replace_core_canonical' ), 0 );
		add_action( 'wp_head', array( self::class, 'head' ), 1 );
	}

	/** Values of the main query, shared by the parts that print into the head. */
	public static function resolver(): Resolver {
		return self::$resolver ??= new Resolver( Context::current() );
	}

	/** Forget the computed values (the query changed: tests, previews). */
	public static function reset(): void {
		self::$resolver = null;
	}

	/**
	 * @param string $title Title set by somebody else.
	 */
	public static function document_title( $title ): string {
		if ( is_feed() ) {
			return (string) $title;
		}
		$own = self::resolver()->title();
		// Core prints this value as it is.
		return '' !== $own ? esc_html( $own ) : (string) $title;
	}

	/**
	 * @param array $robots Directives of core and other plugins.
	 * @return array
	 */
	public static function robots( $robots ): array {
		$robots   = (array) $robots;
		$resolver = self::resolver();
		$context  = $resolver->context();
		if ( 'other' === $context->kind ) {
			return $robots;
		}
		$own = $resolver->robots();

		unset( $robots['follow'], $robots['nofollow'] );
		if ( ! $own['index'] ) {
			unset( $robots['index'] );
			$robots['noindex'] = true;
		} elseif ( $resolver->forced_index() || 'search' === $context->kind ) {
			// Only then: a noindex added by somebody else (cart, checkout) stays.
			if ( '0' !== (string) get_option( 'blog_public', '1' ) ) {
				unset( $robots['noindex'] );
			}
		}
		$robots[ $own['follow'] ? 'follow' : 'nofollow' ] = true;
		if ( empty( $robots['noindex'] ) ) {
			$robots['index'] = true;
		}
		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
			if ( $own[ $flag ] ) {
				$robots[ $flag ] = true;
			}
		}
		unset( $robots['max-snippet'], $robots['max-video-preview'], $robots['max-image-preview'] );
		if ( empty( $robots['noindex'] ) ) {
			if ( ! $own['nosnippet'] ) {
				$robots['max-snippet'] = (string) $own['max_snippet'];
			}
			$robots['max-video-preview'] = (string) $own['max_video_preview'];
			$robots['max-image-preview'] = (string) $own['max_image_preview'];
		}
		return $robots;
	}

	public static function replace_core_canonical(): void {
		remove_action( 'wp_head', 'rel_canonical' );
	}

	public static function head(): void {
		$resolver = self::resolver();
		$context  = $resolver->context();

		$description = $resolver->description();
		if ( '' !== $description ) {
			echo '<meta name="description" content="' . esc_attr( $description ) . '" />' . "\n";
		}

		$author = self::author_name( $context );
		if ( '' !== $author ) {
			echo '<meta name="author" content="' . esc_attr( $author ) . '" />' . "\n";
		}

		$canonical = $resolver->canonical();
		// A page hidden from search gets no canonical of its own.
		if ( '' !== $canonical && ( $resolver->robots()['index'] || $canonical !== $resolver->permalink() ) ) {
			echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
		}

		if ( $context->is_listing() ) {
			$total = (int) ( $GLOBALS['wp_query']->max_num_pages ?? 0 );
			$base  = self::first_page( $resolver );
			if ( '' !== $base && $context->page > 1 && $context->page <= $total ) {
				echo '<link rel="prev" href="' . esc_url( $resolver->paged( $base, $context->page - 1 ) ) . '" />' . "\n";
			}
			if ( '' !== $base && $context->page < $total ) {
				echo '<link rel="next" href="' . esc_url( $resolver->paged( $base, $context->page + 1 ) ) . '" />' . "\n";
			}
		}

		if ( is_front_page() && $context->page < 2 ) {
			self::verification();
		}
	}

	/** Name of the author of the shown content; '' for pages and lists, and unless the author is published. */
	public static function author_name( Context $context ): string {
		$post = $context->object;
		if ( ! Config::author_public() || 'post' !== $context->kind || ! empty( $context->extra['posts_page'] ) || ! $post instanceof \WP_Post || 'page' === $post->post_type || (int) $post->post_author <= 0 ) {
			return '';
		}
		return trim( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) );
	}

	/** Address of page 1 of the listing. */
	private static function first_page( Resolver $resolver ): string {
		$c = $resolver->context();
		if ( 'search' === $c->kind ) {
			return '';
		}
		return ( new Resolver( new Context( $c->kind, $c->id, $c->subtype, 1, $c->object, $c->extra ) ) )->permalink();
	}

	private static function verification(): void {
		$names = array(
			'google'    => 'google-site-verification',
			'bing'      => 'msvalidate.01',
			'yandex'    => 'yandex-verification',
			'baidu'     => 'baidu-site-verification',
			'pinterest' => 'p:domain_verify',
			'norton'    => 'norton-safeweb-site-verification',
		);
		foreach ( $names as $key => $name ) {
			$code = (string) Config::runtime( 'verification.' . $key, '' );
			if ( '' !== $code ) {
				echo '<meta name="' . esc_attr( $name ) . '" content="' . esc_attr( $code ) . '" />' . "\n";
			}
		}
		$custom = (string) Config::runtime( 'verification.custom', '' );
		if ( '' !== $custom ) {
			echo $custom . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rebuilt with esc_attr() in Clean::meta_tags().
		}
	}
}
