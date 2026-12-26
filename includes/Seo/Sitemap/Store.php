<?php
/**
 * Generated sitemap files and their manifest.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Sitemap;

defined( 'ABSPATH' ) || exit;

/**
 * uploads/uxstudio-sitemaps/<hash of the home address>/. A file is written beside its target and renamed over it,
 * so a reader always gets a whole document. The manifest (chunk boundaries) is a file too, so that building a
 * missing chunk on a visitor's request writes nothing into the database.
 */
final class Store {

	private const FOLDER   = 'uxstudio-sitemaps';
	private const MANIFEST = 'manifest.json.php';
	private const GUARD    = "<?php exit; ?>\n";

	public static function root(): string {
		$uploads = wp_upload_dir( null, false );
		return rtrim( (string) ( $uploads['basedir'] ?? '' ), '/\\' ) . '/' . self::FOLDER;
	}

	/** Folder of the current home address (a domain or language with its own address gets its own copy). */
	public static function dir(): string {
		return self::root() . '/' . substr( md5( home_url( '/' ) ), 0, 12 );
	}

	/** File name of a chunk; 'index' is the sitemap index. */
	public static function file( string $name, int $chunk = 0 ): string {
		$name = (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $name ) );
		return self::dir() . '/' . $name . ( $chunk > 0 ? '-' . $chunk : '' ) . '.xml';
	}

	/** Atomic write. */
	public static function write( string $path, string $content ): bool {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! is_file( self::root() . '/index.html' ) ) {
			@file_put_contents( self::root() . '/index.html', '' ); // phpcs:ignore
		}
		$temp = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
		if ( strlen( $content ) !== @file_put_contents( $temp, $content ) ) { // phpcs:ignore
			@unlink( $temp ); // phpcs:ignore
			return false;
		}
		if ( @rename( $temp, $path ) ) { // phpcs:ignore
			return true;
		}
		// Some file systems refuse to rename over an open file.
		@unlink( $path ); // phpcs:ignore
		$ok = @rename( $temp, $path ); // phpcs:ignore
		if ( ! $ok ) {
			@unlink( $temp ); // phpcs:ignore
		}
		return $ok;
	}

	public static function delete( string $path ): void {
		if ( is_file( $path ) ) {
			@unlink( $path ); // phpcs:ignore
		}
	}

	/** Remove the files of every home address. */
	public static function purge(): void {
		foreach ( (array) glob( self::root() . '/*', GLOB_ONLYDIR ) as $dir ) {
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				self::delete( $file );
			}
		}
	}

	/**
	 * @return array<string, array<int, array{from:int,to:int,count:int,lastmod:string}>> name => chunks
	 */
	public static function manifest(): array {
		$file = self::dir() . '/' . self::MANIFEST;
		if ( ! is_file( $file ) ) {
			return array();
		}
		$data = json_decode( substr( (string) file_get_contents( $file ), strlen( self::GUARD ) ), true ); // phpcs:ignore
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Save the chunks of one sitemap (merged into the current manifest).
	 *
	 * @param string                                                          $name   Sitemap name.
	 * @param array<int, array{from:int,to:int,count:int,lastmod:string}>|null $chunks Null removes it.
	 */
	public static function remember( string $name, ?array $chunks ): void {
		$manifest = self::manifest();
		if ( null === $chunks ) {
			unset( $manifest[ $name ] );
		} else {
			$manifest[ $name ] = array_values( $chunks );
		}
		self::write( self::dir() . '/' . self::MANIFEST, self::GUARD . wp_json_encode( $manifest ) );
	}
}
