<?php
/**
 * Images that must not be re-encoded.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ImageOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Re-encoding would damage an animation (only the first frame survives), a CMYK picture (colours), a
 * picture with a wide-gamut profile when only GD is available (the profile is lost), or run out of memory.
 */
final class Inspector {

	/** Hard limit of pixels, whatever the library. */
	private const MAX_PIXELS = 80000000;

	/**
	 * Why the file must be left alone; '' when it can be processed.
	 *
	 * @param string $path Absolute file path.
	 * @param string $mime Mime type.
	 */
	public static function skip_reason( string $path, string $mime ): string {
		$size = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $size ) ) {
			return __( 'The file cannot be read as an image.', 'ux-studio' );
		}
		if ( self::is_animated( $path, $mime ) ) {
			return __( 'Animated image: only the first frame would survive, so it was left as it is.', 'ux-studio' );
		}
		if ( 'image/jpeg' === $mime && 4 === (int) ( $size['channels'] ?? 3 ) ) {
			return __( 'CMYK image: the colours would change, so it was left as it is.', 'ux-studio' );
		}

		$pixels = (int) $size[0] * (int) $size[1];
		$limit  = (int) apply_filters( 'uxstudio_io_max_pixels', self::MAX_PIXELS );
		if ( $pixels > $limit || ( ! extension_loaded( 'imagick' ) && ! self::fits_in_memory( $pixels ) ) ) {
			return __( 'The image is too large for this server to process safely.', 'ux-studio' );
		}
		if ( ! extension_loaded( 'imagick' ) && self::has_wide_gamut_profile( $path, $mime ) ) {
			return __( 'The image has a colour profile that would be lost on this server (Imagick is missing), so it was left as it is.', 'ux-studio' );
		}

		return '';
	}

	/**
	 * @param string $path Absolute file path.
	 * @param string $mime Mime type.
	 */
	public static function is_animated( string $path, string $mime ): bool {
		if ( 'image/webp' === $mime ) {
			$head = (string) file_get_contents( $path, false, null, 0, 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			// Extended format: the animation bit of the VP8X flags. A colour profile can push "ANIM" far away.
			if ( 'VP8X' === substr( $head, 12, 4 ) && strlen( $head ) > 20 ) {
				return 0 !== ( ord( $head[20] ) & 0x02 );
			}
			return false;
		}
		if ( 'image/png' === $mime ) {
			// The animation control chunk precedes the image data.
			$head = (string) file_get_contents( $path, false, null, 0, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = strpos( $head, 'IDAT' );
			return false !== strpos( false === $data ? $head : substr( $head, 0, $data ), 'acTL' );
		}
		if ( 'image/gif' !== $mime ) {
			return false;
		}

		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return false;
		}
		$frames = 0;
		$tail   = '';
		while ( $frames < 2 && ! feof( $handle ) ) {
			$chunk = $tail . (string) fread( $handle, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			// Graphic control extension followed by an image descriptor or another extension = one frame.
			$frames += (int) preg_match_all( '/\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $chunk );
			$tail    = substr( $chunk, -9 );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $frames > 1;
	}

	/**
	 * GD needs about 5 bytes per pixel, and two bitmaps while resizing.
	 *
	 * @param int $pixels Width x height.
	 */
	private static function fits_in_memory( int $pixels ): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return true;
		}
		// wp_raise_memory_limit() runs before the work, so count with what it can reach.
		$limit = max( $limit, wp_convert_hr_to_bytes( (string) WP_MAX_MEMORY_LIMIT ) );

		return $pixels * 10 < $limit - memory_get_usage( true );
	}

	/**
	 * @param string $path Absolute file path.
	 * @param string $mime Mime type.
	 */
	private static function has_wide_gamut_profile( string $path, string $mime ): bool {
		if ( 'image/jpeg' !== $mime ) {
			return false;
		}
		$head  = (string) file_get_contents( $path, false, null, 0, 196608 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$start = strpos( $head, 'ICC_PROFILE' );
		if ( false === $start ) {
			return false;
		}
		$profile = substr( $head, $start, 4096 );

		// Profile descriptions are ASCII (v2) or UTF-16 (v4).
		return false === strpos( $profile, 'sRGB' ) && false === strpos( $profile, "s\0R\0G\0B" );
	}
}
