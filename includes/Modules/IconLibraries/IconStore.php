<?php
/**
 * The icons this site uses: downloaded one by one, verified and kept locally.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\IconLibraries;

use UxStudio\Modules\MenuIcons\SvgSanitizer;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Visitors never trigger a download: an icon is fetched only when a signed-in user picks it or saves content that
 * uses it. The stored form is the sanitized inside of the SVG plus the few attributes needed to draw it.
 */
final class IconStore {

	public const OPTION = 'uxstudio_icon_set';

	/** The set is autoloaded, so it has to stay small. */
	public const MAX = 300;

	/** Verified library files; matches the download limit. */
	public const MAX_SVG = 200000;

	private const ATTRS = array( 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin' );

	/**
	 * @return array<string, array{vb:string,a:array<string,string>,i:string}>
	 */
	public static function all(): array {
		$set = get_option( self::OPTION, array() );
		return is_array( $set ) ? $set : array();
	}

	/** The stored set as it is now, not as this request first read it (a download takes seconds). */
	private static function fresh(): array {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );
		return self::all();
	}

	/**
	 * @param string $ref Icon reference.
	 * @return array{vb:string,a:array<string,string>,i:string}|null
	 */
	public static function get( string $ref ): ?array {
		$set = self::all();
		return isset( $set[ $ref ]['vb'], $set[ $ref ]['i'] ) ? $set[ $ref ] : null;
	}

	/**
	 * Make the icon available on the site.
	 *
	 * @param string $ref Icon reference.
	 * @return true|WP_Error
	 */
	public static function add( string $ref ) {
		if ( ! Catalog::has( $ref ) ) {
			return new WP_Error( 'uxstudio_icon_unknown', __( 'Unknown icon.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		if ( null !== self::get( $ref ) ) {
			return true;
		}
		if ( count( self::all() ) >= self::MAX ) {
			return new WP_Error( 'uxstudio_icon_limit', __( 'The icon set is full. Remove icons you no longer use.', 'ux-studio' ), array( 'status' => 409 ) );
		}

		$source   = Catalog::source( $ref );
		$response = wp_safe_remote_get( $source['url'], array( 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => 200000 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'uxstudio_icon_download', __( 'The icon could not be downloaded.', 'ux-studio' ), array( 'status' => 502 ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( ! self::verify( $body, $source['hash'] ) ) {
			return new WP_Error( 'uxstudio_icon_checksum', __( 'The downloaded file does not match its checksum.', 'ux-studio' ), array( 'status' => 502 ) );
		}
		$icon = self::normalize( $body );
		if ( null === $icon ) {
			return new WP_Error( 'uxstudio_icon_invalid', __( 'The icon file cannot be used.', 'ux-studio' ), array( 'status' => 502 ) );
		}

		$set         = self::fresh();
		$set[ $ref ] = $icon;
		ksort( $set );
		update_option( self::OPTION, $set, true );
		return true;
	}

	/**
	 * @param string $ref Icon reference.
	 */
	public static function remove( string $ref ): void {
		$set = self::fresh();
		unset( $set[ $ref ] );
		update_option( self::OPTION, $set, true );
	}

	/**
	 * Does the content start the expected SHA-256 (base64)?
	 *
	 * @param string $body Content.
	 * @param string $hash Expected checksum or its beginning.
	 */
	public static function verify( string $body, string $hash ): bool {
		return strlen( $hash ) >= 22 && 0 === strpos( base64_encode( hash( 'sha256', $body, true ) ), $hash ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Turn a library SVG file into the stored form, or null when anything outside the allowlist is in it.
	 *
	 * @param string $svg File content.
	 * @return array{vb:string,a:array<string,string>,i:string}|null
	 */
	public static function normalize( string $svg ): ?array {
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = '' !== trim( $svg ) && $dom->loadXML( trim( $svg ), LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || ! $dom->documentElement ) {
			return null;
		}

		// Licence comments and titles are expected in library files; the sanitizer refuses them.
		$xpath = new \DOMXPath( $dom );
		foreach ( iterator_to_array( $xpath->query( '//comment() | //*[local-name()="title" or local-name()="desc"]' ) ) as $node ) {
			$node->parentNode->removeChild( $node );
		}
		$clean = SvgSanitizer::sanitize( (string) $dom->saveXML( $dom->documentElement ), self::MAX_SVG );
		if ( '' === $clean || ! $dom->loadXML( $clean, LIBXML_NONET ) ) {
			return null;
		}

		$root  = $dom->documentElement;
		$attrs = array();
		foreach ( self::ATTRS as $name ) {
			if ( $root->hasAttribute( $name ) ) {
				$attrs[ $name ] = $root->getAttribute( $name );
			}
		}
		// Files without fill and stroke (Material, Simple Icons) would be black on every background.
		if ( ! isset( $attrs['fill'] ) && ! isset( $attrs['stroke'] ) ) {
			$attrs['fill'] = 'currentColor';
		}

		$inner = '';
		foreach ( $root->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType ) {
				$inner .= $dom->saveXML( $child );
			}
		}
		$view_box = $root->getAttribute( 'viewBox' );
		if ( '' === $inner || ! preg_match( '/^-?[\d.]+( -?[\d.]+){3}$/D', $view_box ) ) {
			return null;
		}
		return array( 'vb' => $view_box, 'a' => $attrs, 'i' => $inner );
	}
}
