<?php
/**
 * The font of generated images.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Order: TTF/OTF chosen in the media library, the filter uxstudio_seo_og_font, the bundled Noto Sans Bold
 * (SIL Open Font License, assets/fonts/OFL-NotoSans.txt), a common font installed on the server.
 */
final class Fonts {

	private const BUNDLED = 'assets/fonts/NotoSans-Bold.ttf';

	private const SYSTEM = array(
		'/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
		'/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
		'/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf',
		'/usr/share/fonts/TTF/DejaVuSans-Bold.ttf',
		'/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
		'/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf',
		'/Library/Fonts/Arial Bold.ttf',
		'C:/Windows/Fonts/arialbd.ttf',
	);

	public static function supported(): bool {
		return function_exists( 'imagettftext' ) && function_exists( 'imagettfbbox' );
	}

	/** @return string Font file, '' when there is none. */
	public static function path( int $attachment_id = 0 ): string {
		$own = '';
		if ( $attachment_id > 0 && function_exists( 'get_attached_file' ) ) {
			$file = (string) get_attached_file( $attachment_id );
			if ( preg_match( '/\.(ttf|otf)$/i', $file ) && is_file( $file ) ) {
				$own = $file;
			}
		}
		$path = (string) apply_filters( 'uxstudio_seo_og_font', $own );
		if ( '' !== $path && is_file( $path ) ) {
			return $path;
		}
		$bundled = defined( 'UXSTUDIO_PATH' ) ? array( UXSTUDIO_PATH . self::BUNDLED ) : array();
		foreach ( array_merge( $bundled, self::SYSTEM ) as $candidate ) {
			// open_basedir hosts warn on paths outside.
			if ( @is_file( $candidate ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return $candidate;
			}
		}
		return '';
	}

	/** Administrators may upload TTF and OTF files to the media library. */
	public static function register_uploads(): void {
		add_filter( 'upload_mimes', array( self::class, 'mimes' ) );
		add_filter( 'wp_check_filetype_and_ext', array( self::class, 'check_type' ), 10, 3 );
	}

	/**
	 * @param array<string, string> $mimes Allowed types.
	 * @return array<string, string>
	 */
	public static function mimes( $mimes ) {
		if ( current_user_can( 'manage_options' ) ) {
			$mimes['ttf'] = 'font/ttf';
			$mimes['otf'] = 'font/otf';
		}
		return $mimes;
	}

	/** File type detection disagrees between servers about fonts, so the file's signature decides. */
	public static function check_type( $data, $file, $filename ) {
		$ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
		if ( ( 'ttf' !== $ext && 'otf' !== $ext ) || ! current_user_can( 'manage_options' ) || ! is_readable( (string) $file ) ) {
			return $data;
		}
		$head = (string) file_get_contents( (string) $file, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( "\x00\x01\x00\x00" === $head || 'OTTO' === $head || 'true' === $head ) {
			$data['ext']  = $ext;
			$data['type'] = 'font/' . $ext;
		}
		return $data;
	}
}
