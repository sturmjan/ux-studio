<?php
/**
 * Names of the files the Image Optimizer writes next to an image.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ImageOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * WebP/AVIF copies are "<name>.<ext>.webp", so "photo.jpg" and "photo.png" never share one. Copies made
 * by earlier versions ("<name>.webp") are still served and cleaned up, but only when they cannot belong
 * to another image: a sibling with a different extension or a separately uploaded file of that name.
 *
 * Backups are "<name>.uxs-original.<ext>". The older "<name>-original.<ext>" is accepted only for images
 * this module has already processed, so a real upload of that name is never mistaken for a backup.
 */
final class Files {

	private const SOURCE_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'JPG', 'JPEG', 'PNG', 'GIF' );

	/** @var array<string, bool> Per request: relative uploads path => belongs to an attachment. */
	private static array $registered = array();

	/**
	 * The copy of an image in a next-gen format.
	 *
	 * @param string $file      Absolute image path.
	 * @param string $extension 'webp' or 'avif'.
	 */
	public static function copy_path( string $file, string $extension ): string {
		return $file . '.' . $extension;
	}

	/**
	 * Where earlier versions put the copy.
	 *
	 * @param string $file      Absolute image path.
	 * @param string $extension 'webp' or 'avif'.
	 */
	public static function legacy_copy_path( string $file, string $extension ): string {
		$info = pathinfo( $file );
		return $info['dirname'] . '/' . $info['filename'] . '.' . $extension;
	}

	/**
	 * Existing copy of an image (current name first, then an unambiguous old one), or null.
	 *
	 * @param string $file      Absolute image path.
	 * @param string $extension 'webp' or 'avif'.
	 */
	public static function find_copy( string $file, string $extension ): ?string {
		if ( self::is_copy_source( $file ) ) {
			$path = self::copy_path( $file, $extension );
			if ( is_file( $path ) ) {
				return $path;
			}
			$legacy = self::legacy_copy_path( $file, $extension );
			if ( is_file( $legacy ) && self::legacy_copy_is_ours( $file, $legacy ) ) {
				return $legacy;
			}
		}

		return null;
	}

	/**
	 * Remove every copy of an image that provably belongs to it.
	 *
	 * @param string $file Absolute image path.
	 */
	public static function delete_copies( string $file ): void {
		self::delete_copies_of( $file, 'webp' );
		self::delete_copies_of( $file, 'avif' );
	}

	/**
	 * @param string $file      Absolute image path.
	 * @param string $extension 'webp' or 'avif'.
	 */
	public static function delete_copies_of( string $file, string $extension ): void {
		while ( null !== ( $path = self::find_copy( $file, $extension ) ) ) {
			if ( ! @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			}
		}
	}

	/**
	 * Only JPEG, PNG and GIF images get copies.
	 *
	 * @param string $file Absolute image path.
	 */
	public static function is_copy_source( string $file ): bool {
		return 1 === preg_match( '/\.(jpe?g|png|gif)$/i', $file );
	}

	/**
	 * @param string $file   Absolute image path.
	 * @param string $legacy Old style copy path.
	 */
	private static function legacy_copy_is_ours( string $file, string $legacy ): bool {
		$info = pathinfo( $file );
		$stem = $info['dirname'] . '/' . $info['filename'];
		foreach ( self::SOURCE_EXTENSIONS as $extension ) {
			// Case-insensitive file systems report the image itself for another spelling of its extension.
			if ( 0 !== strcasecmp( $extension, $info['extension'] ?? '' ) && is_file( $stem . '.' . $extension ) ) {
				return false;
			}
		}

		// "photo-300x200.webp" may be a thumbnail of a separately uploaded "photo.webp".
		$parent = (string) preg_replace( '/-\d+x\d+(\.[^.\/]+)$/', '$1', $legacy );

		return ! self::is_attachment( $legacy ) && ( $parent === $legacy || ! self::is_attachment( $parent ) );
	}

	/**
	 * Whether a file is the attached file of a media library item.
	 *
	 * @param string $path Absolute path.
	 */
	public static function is_attachment( string $path ): bool {
		global $wpdb;

		$uploads = wp_get_upload_dir();
		$base    = (string) realpath( (string) $uploads['basedir'] );
		$base    = wp_normalize_path( '' !== $base ? $base : (string) $uploads['basedir'] );
		$full    = wp_normalize_path( $path );
		if ( 0 !== strpos( $full, $base . '/' ) ) {
			return false;
		}
		$relative = substr( $full, strlen( $base ) + 1 );

		if ( ! isset( self::$registered[ $relative ] ) ) {
			self::$registered[ $relative ] = (bool) $wpdb->get_var(
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative )
			);
		}

		return self::$registered[ $relative ];
	}

	/**
	 * @param string $file Absolute image path.
	 */
	public static function backup_path( string $file ): string {
		$info = pathinfo( $file );
		return $info['dirname'] . '/' . $info['filename'] . '.uxs-original.' . ( $info['extension'] ?? '' );
	}

	/**
	 * Existing backup of an image, or null.
	 *
	 * @param string $file      Absolute image path.
	 * @param bool   $processed Whether this module has processed the attachment before.
	 */
	public static function find_backup( string $file, bool $processed ): ?string {
		$path = self::backup_path( $file );
		if ( is_file( $path ) ) {
			return $path;
		}
		if ( ! $processed ) {
			return null;
		}
		$info   = pathinfo( $file );
		$legacy = $info['dirname'] . '/' . $info['filename'] . '-original.' . ( $info['extension'] ?? '' );

		return is_file( $legacy ) && ! self::is_attachment( $legacy ) ? $legacy : null;
	}

	/**
	 * Set a backup aside because the image was replaced since it was made. Nothing is destroyed: it is
	 * renamed, and goes away only with the attachment.
	 *
	 * @param string $file   Absolute image path.
	 * @param string $backup Existing backup of it.
	 */
	public static function retire_backup( string $file, string $backup ): void {
		@rename( $backup, self::previous_path( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * @param string $file Absolute image path.
	 */
	public static function previous_path( string $file ): string {
		return str_replace( '.uxs-original.', '.uxs-previous.', self::backup_path( $file ) );
	}

	/**
	 * Write a file through a temporary one, so an interrupted encoder never leaves a broken image behind.
	 *
	 * @param string   $target Final absolute path.
	 * @param callable $writer Receives the temporary path, returns true on success.
	 * @param callable $keep   Optional: receives the size of the new file, returns false to throw it away.
	 */
	public static function write( string $target, callable $writer, ?callable $keep = null ): bool {
		$tmp = $target . '.uxs-tmp';
		try {
			$ok = (bool) $writer( $tmp );
			clearstatcache( true, $tmp );
			if ( ! $ok || ! is_file( $tmp ) || (int) filesize( $tmp ) < 1 ) {
				return false;
			}
			if ( null !== $keep && ! $keep( (int) filesize( $tmp ) ) ) {
				return false;
			}
			$permissions = is_file( $target ) ? fileperms( $target ) : false;
			if ( false !== $permissions ) {
				@chmod( $tmp, $permissions & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			$done = @rename( $tmp, $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			clearstatcache( true, $target );
			return $done;
		} finally {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * @param string $from Source file.
	 * @param string $to   Target file, replaced atomically.
	 */
	public static function copy_over( string $from, string $to ): bool {
		return self::write(
			$to,
			static function ( string $tmp ) use ( $from ): bool {
				return @copy( $from, $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		);
	}
}
