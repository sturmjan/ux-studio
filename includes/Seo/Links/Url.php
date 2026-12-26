<?php
/**
 * Address helpers of the links features.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Modules\LinkManager\LinkRules;

defined( 'ABSPATH' ) || exit;

final class Url {

	/** Is this an address that can be followed (not mailto:, tel:, #anchor, javascript: ...)? */
	public static function is_web( string $href ): bool {
		$href = trim( $href );
		if ( '' === $href || '#' === $href[0] || '?' === $href[0] ) {
			return false;
		}
		return ! preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $href, $m ) || in_array( strtolower( $m[1] ), array( 'http', 'https' ), true );
	}

	/**
	 * Absolute form without fragment, scheme and host lower case. '' for addresses that are not web addresses.
	 *
	 * @param string $href Address as written.
	 * @param string $base Address of the page it is written on (or the site address).
	 */
	public static function normalize( string $href, string $base ): string {
		if ( ! self::is_web( $href ) ) {
			return '';
		}
		$href = trim( (string) preg_replace( '/#.*$/s', '', trim( $href ) ) );
		$b    = parse_url( $base ) ?: array();
		$root = ( $b['scheme'] ?? 'https' ) . '://' . ( $b['host'] ?? '' ) . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		if ( str_starts_with( $href, '//' ) ) {
			$href = ( $b['scheme'] ?? 'https' ) . ':' . $href;
		} elseif ( str_starts_with( $href, '/' ) ) {
			$href = $root . $href;
		} elseif ( ! preg_match( '#^https?://#i', $href ) ) {
			$dir  = (string) preg_replace( '#[^/]*$#', '', (string) ( $b['path'] ?? '/' ) );
			$href = $root . ( '' === $dir ? '/' : $dir ) . $href;
		}
		if ( ! preg_match( '#^(https?)://([^/?]+)(.*)$#is', $href, $m ) ) {
			return '';
		}
		$path = '' === $m[3] || '?' === $m[3][0] ? '/' . $m[3] : $m[3];
		return strtolower( $m[1] ) . '://' . strtolower( $m[2] ) . $path;
	}

	/** Host without www, lower case. */
	public static function host( string $url ): string {
		$parts = LinkRules::parts( $url );
		return $parts ? $parts['host'] : '';
	}

	public static function is_image( string $url ): bool {
		return (bool) preg_match( '#\.(jpe?g|png|gif|webp|avif|svg|bmp|tiff?)$#i', (string) parse_url( $url, PHP_URL_PATH ) );
	}
}
