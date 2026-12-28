<?php
/**
 * Old sitemap addresses, which search engines keep asking for.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Parts;

defined( 'ABSPATH' ) || exit;

/**
 * Only for an address that would otherwise be a 404, so anything our sitemap part serves (it uses the same names
 * as Rank Math and Yoast) is never touched.
 */
final class SitemapRedirects {

	/** Index, per type files, news / video / local, stylesheets and KML of Rank Math and Yoast. */
	private const PATTERN = '#^/(sitemap_index\.xml|sitemap\.xml|(?!wp-)[a-z0-9_\-]+-sitemap\d*\.xml|(main-)?sitemap\.xsl|[a-z0-9_\-]*locations\.kml)$#i';

	/**
	 * @param string $path Request path below the home address.
	 */
	public static function is_old( string $path ): bool {
		return (bool) preg_match( self::PATTERN, $path );
	}

	public static function maybe(): void {
		if ( ! is_404() ) {
			return;
		}
		$path = (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against a pattern.
		$home = rtrim( (string) parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && str_starts_with( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		if ( ! self::is_old( $path ) ) {
			return;
		}
		$target = (string) apply_filters( 'uxstudio_seo_sitemap_path', Parts::enabled( 'sitemap' ) ? '/sitemap_index.xml' : '/wp-sitemap.xml' );
		if ( '' !== $target && $target !== $path ) {
			wp_safe_redirect( home_url( $target ), 301 );
			exit;
		}
	}
}
