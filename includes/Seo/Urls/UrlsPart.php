<?php
/**
 * Addresses and indexing: category base, archives, attachments, replytocom, feeds, term descriptions, robots.txt.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Urls;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Part;

defined( 'ABSPATH' ) || exit;

/**
 * The switches are compiled into the runtime, the feed texts are read only in a feed. Rewrite rules are written
 * again only after a settings change (or a change of categories while the base is removed).
 */
final class UrlsPart implements Part {

	/** Switches a public request needs. */
	private const RUNTIME = array( 'strip_category_base', 'disable_date', 'disable_author', 'author_base', 'attachment_redirect', 'attachment_url', 'remove_replytocom', 'term_shortcodes' );

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		// After Bootstrap has booted newly switched-on parts.
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'on_settings' ), 20 );
		Robots::boot();

		if ( self::option( 'strip_category_base', false ) ) {
			CategoryBase::boot();
		}
		$base = (string) self::option( 'author_base', '' );
		if ( '' !== $base ) {
			add_action( 'init', array( self::class, 'author_base' ), 20 );
		}
		add_action( 'template_redirect', array( self::class, 'redirects' ), 1 );
		if ( self::option( 'term_shortcodes', false ) ) {
			add_filter( 'term_description', 'do_shortcode', 11 );
			add_filter( 'category_description', 'do_shortcode', 11 );
		}
		Feed::boot();
	}

	/**
	 * @param string $key     Switch.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function option( string $key, $default ) {
		return Config::runtime( 'urls.' . $key, $default );
	}

	public static function schema( array $fields, string $section ): array {
		if ( 'urls' !== $section ) {
			return $fields;
		}
		$field = static fn ( string $key, string $type, string $label, $default, array $extra = array() ): array => compact( 'key', 'type', 'label', 'default' ) + $extra;
		return array(
			$field( 'strip_category_base', 'toggle', __( 'Remove the category base from addresses', 'ux-studio' ), false ),
			$field( 'disable_date', 'toggle', __( 'Switch off date archives', 'ux-studio' ), false ),
			$field( 'disable_author', 'toggle', __( 'Switch off author archives', 'ux-studio' ), false ),
			$field( 'author_base', 'text', __( 'Base of author addresses', 'ux-studio' ), '' ),
			$field(
				'attachment_redirect',
				'select',
				__( 'Attachment pages', 'ux-studio' ),
				'off',
				array(
					'options' => array(
						'off'    => __( 'Leave them', 'ux-studio' ),
						'parent' => __( 'Redirect to the parent content', 'ux-studio' ),
					),
				)
			),
			$field( 'attachment_url', 'url', __( 'Where to send attachments without a parent', 'ux-studio' ), '' ),
			$field( 'remove_replytocom', 'toggle', __( 'Remove replytocom from comment links', 'ux-studio' ), false ),
			$field( 'term_shortcodes', 'toggle', __( 'Shortcodes in category and tag descriptions', 'ux-studio' ), false ),
			$field( 'rss_before', 'richtext', __( 'Text before feed items', 'ux-studio' ), '' ),
			$field( 'rss_after', 'richtext', __( 'Text after feed items', 'ux-studio' ), '' ),
		);
	}

	/** Public values of the section. */
	public static function runtime( array $runtime, array $stored ): array {
		$urls = array_intersect_key( (array) ( $stored['urls'] ?? array() ), array_flip( self::RUNTIME ) );
		if ( isset( $urls['author_base'] ) ) {
			$urls['author_base'] = sanitize_title( (string) $urls['author_base'] );
		}
		if ( $urls ) {
			$runtime['urls'] = $urls;
		}
		return $runtime;
	}

	public static function on_settings( string $section ): void {
		if ( 'urls' === $section || 'general' === $section ) {
			// WordPress writes the rules again on the next request, with the hooks of that request.
			delete_option( 'rewrite_rules' );
		}
	}

	public static function author_base(): void {
		global $wp_rewrite;
		if ( $wp_rewrite && Coexist::output_allowed() ) {
			$wp_rewrite->author_base = sanitize_title( (string) self::option( 'author_base', '' ) );
		}
	}

	/**
	 * Where the current request should go, '' to leave it.
	 */
	public static function target(): string {
		if ( self::option( 'disable_date', false ) && is_date() ) {
			return home_url( '/' );
		}
		if ( self::option( 'disable_author', false ) && is_author() ) {
			return home_url( '/' );
		}
		$base = (string) self::option( 'author_base', '' );
		if ( '' !== $base && 'author' !== $base && is_404() ) {
			$path = (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$home = rtrim( (string) parse_url( home_url(), PHP_URL_PATH ), '/' );
			if ( preg_match( '#^' . preg_quote( $home, '#' ) . '/author/([^/]+)(/.*)?$#', $path, $m ) ) {
				return home_url( '/' . $base . '/' . $m[1] . ( $m[2] ?? '/' ) );
			}
		}
		if ( 'parent' === self::option( 'attachment_redirect', 'off' ) && is_attachment() ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post ) {
				$parent = $post->post_parent ? get_post( $post->post_parent ) : null;
				if ( $parent && 'publish' === $parent->post_status && is_post_type_viewable( $parent->post_type ) ) {
					return (string) get_permalink( $parent );
				}
				$default = (string) self::option( 'attachment_url', '' );
				return '' !== $default ? $default : home_url( '/' );
			}
		}
		if ( self::option( 'remove_replytocom', false ) && isset( $_GET['replytocom'] ) && is_singular() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$url = (string) get_permalink( get_queried_object() );
			$id  = absint( $_GET['replytocom'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return '' !== $url ? $url . ( $id ? '#comment-' . $id : '' ) : '';
		}
		return '';
	}

	public static function redirects(): void {
		if ( ! Coexist::output_allowed() || is_preview() ) {
			return;
		}
		$target = self::target();
		if ( '' !== $target ) {
			// The default address for attachments is chosen by the administrator and may be on another site.
			wp_redirect( esc_url_raw( $target ), 301 ); // phpcs:ignore WordPress.Security.SafeRedirect
			exit;
		}
	}
}
