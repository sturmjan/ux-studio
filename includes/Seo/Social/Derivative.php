<?php
/**
 * Crop, resize and encode of a sharing image.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * GD does the work; Imagick decodes what GD cannot (or what would not fit in memory) and does everything on a
 * server without GD. The source file is only read.
 */
final class Derivative {

	public const WIDTH      = 1200;
	public const HEIGHT     = 630;
	public const MAX_BYTES  = 307200;
	public const MAX_PIXELS = 50000000;

	/**
	 * Largest area of the target ratio inside the source, centred on the focal point as far as the edges allow.
	 *
	 * @return array{0:int,1:int,2:int,3:int} x, y, width, height.
	 */
	public static function cover_rect( int $sw, int $sh, int $tw, int $th, float $fx = 0.5, float $fy = 0.5 ): array {
		if ( $sw * $th > $sh * $tw ) {
			$h = $sh;
			$w = max( 1, (int) round( $sh * $tw / $th ) );
		} else {
			$w = $sw;
			$h = max( 1, (int) round( $sw * $th / $tw ) );
		}
		$x = (int) round( max( 0.0, min( 1.0, $fx ) ) * $sw - $w / 2 );
		$y = (int) round( max( 0.0, min( 1.0, $fy ) ) * $sh - $h / 2 );
		return array( max( 0, min( $sw - $w, $x ) ), max( 0, min( $sh - $h, $y ) ), $w, $h );
	}

	public static function has_gd(): bool {
		return function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagejpeg' );
	}

	public static function has_imagick(): bool {
		return class_exists( '\Imagick' );
	}

	/** Would a decoded bitmap of this size fit in the memory that is left? */
	public static function fits_memory( int $width, int $height, ?int $limit = null, ?int $used = null ): bool {
		if ( $width <= 0 || $height <= 0 || $width * $height > self::MAX_PIXELS ) {
			return false;
		}
		if ( null === $limit ) {
			$raw   = trim( (string) ini_get( 'memory_limit' ) );
			$limit = (int) $raw;
			$unit  = strtoupper( substr( $raw, -1 ) );
			$limit *= 'G' === $unit ? 1073741824 : ( 'M' === $unit ? 1048576 : ( 'K' === $unit ? 1024 : 1 ) );
		}
		if ( $limit <= 0 ) {
			return true;
		}
		$used = $used ?? memory_get_usage( true );
		// 4 bytes per pixel plus overhead, and room for the canvas and the encoder.
		return $width * $height * 5 + 16 * 1048576 < $limit - $used;
	}

	private static function too_large(): WP_Error {
		return new WP_Error( 'uxstudio_seo_og_memory', __( 'The image is too large to be processed on this server.', 'ux-studio' ) );
	}

	private static function unreadable(): WP_Error {
		return new WP_Error( 'uxstudio_seo_og_read', __( 'The image file cannot be read.', 'ux-studio' ) );
	}

	/**
	 * The image cropped to the focal point and scaled to exactly the target size.
	 *
	 * @param string     $path  Source file.
	 * @param array|null $focal [x, y] 0..1.
	 * @param string     $background Hex colour under transparent areas.
	 * @return \GdImage|WP_Error
	 */
	public static function canvas( string $path, int $tw, int $th, ?array $focal = null, string $background = '#ffffff' ) {
		$source = self::load( $path, $tw, $th );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		list( $x, $y, $w, $h ) = self::cover_rect( imagesx( $source ), imagesy( $source ), $tw, $th, (float) ( $focal[0] ?? 0.5 ), (float) ( $focal[1] ?? 0.5 ) );

		$canvas = imagecreatetruecolor( $tw, $th );
		imagefill( $canvas, 0, 0, self::color( $canvas, $background ) );
		imagealphablending( $canvas, true );
		imagecopyresampled( $canvas, $source, 0, 0, $x, $y, $tw, $th, $w, $h );
		imagedestroy( $source );
		return $canvas;
	}

	/**
	 * Decode a file into a GD image (turned by its EXIF orientation).
	 *
	 * @param int $min_w Wanted width, lets Imagick decode large JPEG files smaller.
	 * @param int $min_h Wanted height.
	 * @return \GdImage|WP_Error
	 */
	public static function load( string $path, int $min_w = self::WIDTH, int $min_h = self::HEIGHT ) {
		if ( ! self::has_gd() || ! is_file( $path ) ) {
			return self::unreadable();
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken files must not warn.
		$mime = is_array( $info ) ? (string) $info['mime'] : '';
		if ( '' === $mime && str_ends_with( strtolower( $path ), '.avif' ) ) {
			$mime = 'image/avif';
		}
		$decoders = array(
			'image/jpeg' => 'imagecreatefromjpeg',
			'image/png'  => 'imagecreatefrompng',
			'image/gif'  => 'imagecreatefromgif',
			'image/webp' => 'imagecreatefromwebp',
			'image/avif' => 'imagecreatefromavif',
		);
		$width    = is_array( $info ) ? (int) $info[0] : 0;
		$height   = is_array( $info ) ? (int) $info[1] : 0;
		$decoder  = $decoders[ $mime ] ?? '';
		$fits     = 0 === $width || self::fits_memory( $width, $height );

		if ( $fits && '' !== $decoder && function_exists( $decoder ) ) {
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'image' );
			}
			$image = @$decoder( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $image ) {
				return 'image/jpeg' === $mime ? self::orient( $image, $path ) : $image;
			}
		}
		if ( self::has_imagick() ) {
			return self::load_with_imagick( $path, $min_w, $min_h );
		}
		return $fits ? self::unreadable() : self::too_large();
	}

	/** @return \GdImage|WP_Error */
	private static function load_with_imagick( string $path, int $min_w, int $min_h ) {
		try {
			$image = new \Imagick();
			$image->setOption( 'jpeg:size', ( $min_w * 2 ) . 'x' . ( $min_h * 2 ) );
			$image->readImage( $path . '[0]' );
			if ( method_exists( $image, 'autoOrient' ) ) {
				$image->autoOrient();
			}
			if ( $image->getImageWidth() > 2 * $min_w && $image->getImageHeight() > 2 * $min_h ) {
				$scale = max( 2 * $min_w / $image->getImageWidth(), 2 * $min_h / $image->getImageHeight() );
				$image->thumbnailImage( (int) ceil( $image->getImageWidth() * $scale ), (int) ceil( $image->getImageHeight() * $scale ) );
			}
			$image->setImageFormat( 'png' );
			$blob = $image->getImageBlob();
			$image->clear();
			$gd = imagecreatefromstring( $blob );
			return $gd ? $gd : self::unreadable();
		} catch ( \Exception $e ) {
			return self::unreadable();
		}
	}

	private static function orient( \GdImage $image, string $path ): \GdImage {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $image;
		}
		$exif   = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$angles = array( 3 => 180, 6 => -90, 8 => 90 );
		$angle  = $angles[ (int) ( $exif['Orientation'] ?? 0 ) ] ?? 0;
		$turned = $angle ? imagerotate( $image, $angle, 0 ) : false;
		return $turned ? $turned : $image;
	}

	/** Allocate a hex colour; alpha 0 (solid) to 127 (invisible). */
	public static function color( \GdImage $image, string $hex, int $alpha = 0 ): int {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-f]{6}$/i', $hex ) ) {
			$hex = '000000';
		}
		return (int) imagecolorallocatealpha( $image, (int) hexdec( substr( $hex, 0, 2 ) ), (int) hexdec( substr( $hex, 2, 2 ) ), (int) hexdec( substr( $hex, 4, 2 ) ), max( 0, min( 127, $alpha ) ) );
	}

	/**
	 * JPEG (or PNG for graphics that stay small), lowering the quality until it is under the size target.
	 *
	 * @return array{data:string,mime:string,ext:string}
	 */
	public static function encode( \GdImage $image, bool $try_png = false ): array {
		if ( $try_png ) {
			ob_start();
			imagepng( $image, null, 9 );
			$data = (string) ob_get_clean();
			if ( strlen( $data ) <= self::MAX_BYTES ) {
				return array(
					'data' => $data,
					'mime' => 'image/png',
					'ext'  => 'png',
				);
			}
		}
		imageinterlace( $image, true );
		$data = '';
		foreach ( array( 88, 82, 74, 66, 58, 50, 42 ) as $quality ) {
			ob_start();
			imagejpeg( $image, null, $quality );
			$data = (string) ob_get_clean();
			if ( strlen( $data ) <= self::MAX_BYTES ) {
				break;
			}
		}
		return array(
			'data' => $data,
			'mime' => 'image/jpeg',
			'ext'  => 'jpg',
		);
	}

	/**
	 * Source file to the finished bytes.
	 *
	 * @param array|null $focal [x, y].
	 * @return array{data:string,mime:string,ext:string,width:int,height:int}|WP_Error
	 */
	public static function make( string $path, int $tw = self::WIDTH, int $th = self::HEIGHT, ?array $focal = null ) {
		$size = array(
			'width'  => $tw,
			'height' => $th,
		);
		if ( ! self::has_gd() ) {
			$out = self::make_with_imagick( $path, $tw, $th, $focal );
			return is_wp_error( $out ) ? $out : $out + $size;
		}
		$canvas = self::canvas( $path, $tw, $th, $focal );
		if ( is_wp_error( $canvas ) ) {
			return $canvas;
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$out  = self::encode( $canvas, is_array( $info ) && 'image/png' === $info['mime'] );
		imagedestroy( $canvas );
		return $out + $size;
	}

	/** @return array{data:string,mime:string,ext:string}|WP_Error */
	private static function make_with_imagick( string $path, int $tw, int $th, ?array $focal ) {
		if ( ! self::has_imagick() ) {
			return new WP_Error( 'uxstudio_seo_og_engine', __( 'This server has neither GD nor Imagick.', 'ux-studio' ) );
		}
		try {
			$image = new \Imagick( $path . '[0]' );
			if ( method_exists( $image, 'autoOrient' ) ) {
				$image->autoOrient();
			}
			list( $x, $y, $w, $h ) = self::cover_rect( $image->getImageWidth(), $image->getImageHeight(), $tw, $th, (float) ( $focal[0] ?? 0.5 ), (float) ( $focal[1] ?? 0.5 ) );
			$image->cropImage( $w, $h, $x, $y );
			$image->setImagePage( 0, 0, 0, 0 );
			$image->resizeImage( $tw, $th, \Imagick::FILTER_LANCZOS, 1 );
			$image->setImageBackgroundColor( 'white' );
			$image = $image->mergeImageLayers( \Imagick::LAYERMETHOD_FLATTEN );
			$image->setImageFormat( 'jpeg' );
			$image->stripImage();
			$data = '';
			foreach ( array( 88, 76, 64, 52 ) as $quality ) {
				$image->setImageCompressionQuality( $quality );
				$data = $image->getImageBlob();
				if ( strlen( $data ) <= self::MAX_BYTES ) {
					break;
				}
			}
			$image->clear();
			return array(
				'data' => $data,
				'mime' => 'image/jpeg',
				'ext'  => 'jpg',
			);
		} catch ( \Exception $e ) {
			return self::unreadable();
		}
	}
}
