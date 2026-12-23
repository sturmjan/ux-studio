<?php
/**
 * Directories the web server publishes, so that a bundle is never written into one.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the public web root. With WordPress in a subdirectory it lies above ABSPATH.
 */
final class PublicRoots {

	/**
	 * Whether a directory is public.
	 *
	 * @param string $dir           Existing directory to check.
	 * @param string $abspath       WordPress directory.
	 * @param string $content_dir   wp-content directory.
	 * @param string $site_url      Address of the WordPress directory (siteurl).
	 * @param string $document_root Web root reported by the server, empty on the command line.
	 */
	public static function contains( string $dir, string $abspath, string $content_dir, string $site_url, string $document_root = '' ): bool {
		$dir = self::normalize( $dir );
		foreach ( self::of( $abspath, $content_dir, $site_url, $document_root ) as $root ) {
			if ( 0 === stripos( $dir, $root ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Public directories, each with a trailing slash.
	 *
	 * @return string[]
	 */
	private static function of( string $abspath, string $content_dir, string $site_url, string $document_root ): array {
		$wordpress = self::normalize( $abspath );
		$roots     = array( $wordpress, self::normalize( $content_dir ), self::normalize( $document_root ) );

		// The address ends like the directory: what remains in front of it is the web root.
		$path = trim( (string) parse_url( $site_url, PHP_URL_PATH ), '/' );
		if ( '' !== $path && '/' . strtolower( $path ) . '/' === strtolower( substr( $wordpress, -strlen( $path ) - 2 ) ) ) {
			$roots[] = substr( $wordpress, 0, -strlen( $path ) - 1 );
		}

		// An index.php above WordPress that loads it marks a web root too.
		for ( $up = dirname( $wordpress ); dirname( $up ) !== $up; $up = dirname( $up ) ) {
			$index = $up . '/index.php';
			if ( @is_file( $index ) && false !== strpos( (string) @file_get_contents( $index, false, null, 0, 8192 ), 'wp-blog-header.php' ) ) {
				$roots[] = self::normalize( $up );
			}
		}

		// A file system root would refuse every directory.
		return array_values(
			array_filter(
				$roots,
				static function ( string $root ): bool {
					return '' !== $root && ! preg_match( '#^([A-Za-z]:)?/$#', $root );
				}
			)
		);
	}

	/** Resolved path with forward slashes and a trailing slash; empty for an empty input. */
	private static function normalize( string $path ): string {
		if ( '' === $path ) {
			return '';
		}
		$real = realpath( $path );
		return rtrim( str_replace( '\\', '/', false === $real ? $path : $real ), '/' ) . '/';
	}
}
