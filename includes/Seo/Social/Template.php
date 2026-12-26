<?php
/**
 * Draws a sharing image from a template.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Layouts: photo (title over the photo), strip (photo above, band with logo and title), split (colour panel with
 * the title beside the photo), plain (title on a colour). Needs GD with FreeType.
 */
final class Template {

	public const LAYOUTS   = array( 'photo', 'strip', 'split', 'plain' );
	public const POSITIONS = array( 'top-left', 'top-right', 'center', 'bottom-left', 'bottom-right' );

	public const DEFAULTS = array(
		'layout'             => 'photo',
		'title'              => '',
		'site_name'          => '',
		'show_site'          => true,
		'bg'                 => '#1f2937',
		'fg'                 => '#ffffff',
		'accent'             => '#2563eb',
		'overlay'            => 55,
		'logo'               => '',
		'photo'              => '',
		'focal'              => null,
		'font'               => '',
		'play_icon'          => false,
		'play_position'      => 'center',
		'watermark'          => '',
		'watermark_position' => 'top-right',
		'watermark_scale'    => 18,
	);

	/**
	 * Text broken into lines no wider than $width; a word that is wider by itself is broken by characters.
	 *
	 * @param callable $measure fn( string ): int width in pixels.
	 * @return string[]
	 */
	public static function wrap( string $text, int $width, callable $measure ): array {
		$lines = array();
		$line  = '';
		foreach ( (array) preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			$try = '' === $line ? $word : $line . ' ' . $word;
			if ( $measure( $try ) <= $width ) {
				$line = $try;
				continue;
			}
			if ( '' !== $line ) {
				$lines[] = $line;
				$line    = '';
			}
			while ( $measure( $word ) > $width && mb_strlen( $word ) > 1 ) {
				$cut = mb_strlen( $word ) - 1;
				while ( $cut > 1 && $measure( mb_substr( $word, 0, $cut ) ) > $width ) {
					--$cut;
				}
				$lines[] = mb_substr( $word, 0, $cut );
				$word    = mb_substr( $word, $cut );
			}
			$line = $word;
		}
		if ( '' !== $line ) {
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * Largest size at which the text fits the box; at the smallest size it is shortened with an ellipsis.
	 *
	 * @return array{size:int,lines:string[],line_height:int}
	 */
	public static function fit( string $text, string $font, int $width, int $height, int $max = 72, int $min = 32, int $max_lines = 4 ): array {
		$size = $max;
		do {
			$measure     = static function ( string $s ) use ( $font, $size ): int {
				$box = imagettfbbox( $size, 0, $font, $s );
				return $box ? (int) abs( $box[2] - $box[0] ) : 0;
			};
			$lines       = self::wrap( $text, $width, $measure );
			$line_height = (int) round( $size * 1.45 );
			$allowed     = max( 1, min( $max_lines, intdiv( $height, $line_height ) ) );
			if ( count( $lines ) <= $allowed ) {
				return compact( 'size', 'lines', 'line_height' );
			}
			if ( $size <= $min ) {
				break;
			}
			$size = max( $min, $size - 4 );
		} while ( true );

		$lines = array_slice( $lines, 0, $allowed );
		$last  = $lines[ $allowed - 1 ];
		while ( '' !== $last && $measure( $last . '…' ) > $width ) {
			$last = mb_substr( $last, 0, -1 );
		}
		$lines[ $allowed - 1 ] = rtrim( $last ) . '…';
		return compact( 'size', 'lines', 'line_height' );
	}

	/**
	 * @param array $spec See DEFAULTS; photo, logo and watermark are file paths.
	 * @return \GdImage|WP_Error
	 */
	public static function render( array $spec, int $width = Derivative::WIDTH, int $height = Derivative::HEIGHT ) {
		$s    = array_merge( self::DEFAULTS, $spec );
		$font = '' !== $s['font'] ? (string) $s['font'] : Fonts::path();
		if ( ! Derivative::has_gd() || ! Fonts::supported() || ! is_file( $font ) ) {
			return new WP_Error( 'uxstudio_seo_og_font', __( 'No usable font was found. Choose a TTF or OTF file from the media library.', 'ux-studio' ) );
		}
		$layout = in_array( $s['layout'], self::LAYOUTS, true ) ? $s['layout'] : 'photo';
		if ( '' === $s['photo'] ) {
			$layout = 'plain';
		}

		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, Derivative::color( $image, $s['bg'] ) );
		imagealphablending( $image, true );

		$pad  = 64;
		$area = array( 0, 0, $width, $height );
		if ( 'photo' === $layout ) {
			$area = array( 0, 0, $width, $height );
		} elseif ( 'strip' === $layout ) {
			$area = array( 0, 0, $width, (int) round( $height * 0.62 ) );
		} elseif ( 'split' === $layout ) {
			$area = array( (int) round( $width * 0.5 ), 0, $width - (int) round( $width * 0.5 ), $height );
		}
		if ( 'plain' !== $layout ) {
			$photo = Derivative::canvas( (string) $s['photo'], $area[2], $area[3], $s['focal'], $s['bg'] );
			if ( is_wp_error( $photo ) ) {
				imagedestroy( $image );
				return $photo;
			}
			imagecopy( $image, $photo, $area[0], $area[1], 0, 0, $area[2], $area[3] );
			imagedestroy( $photo );
		}

		$overlay = max( 0, min( 100, (int) $s['overlay'] ) );
		if ( 'photo' === $layout && $overlay > 0 ) {
			// Darker towards the bottom, where the title is.
			for ( $y = 0; $y < $height; $y++ ) {
				$strength = $overlay / 100 * ( 0.25 + 0.75 * ( $y / $height ) );
				imageline( $image, 0, $y, $width, $y, Derivative::color( $image, $s['bg'], 127 - (int) round( 127 * $strength ) ) );
			}
		}

		// The box of the title: x, y, width, height.
		if ( 'photo' === $layout ) {
			$box = array( $pad, (int) round( $height * 0.35 ), $width - 2 * $pad, (int) round( $height * 0.65 ) - $pad );
		} elseif ( 'strip' === $layout ) {
			imagefilledrectangle( $image, 0, $area[3], $width, $area[3] + 8, Derivative::color( $image, $s['accent'] ) );
			$box = array( $pad, $area[3] + 24, $width - 2 * $pad, $height - $area[3] - 40 );
		} elseif ( 'split' === $layout ) {
			$box = array( $pad, 130, $area[0] - 2 * $pad, $height - 200 );
		} else {
			imagefilledrectangle( $image, 0, $height - 16, $width, $height, Derivative::color( $image, $s['accent'] ) );
			$box = array( $pad + 16, 130, $width - 2 * ( $pad + 16 ), $height - 220 );
		}

		// Logo: top left, or left of the title in the strip.
		if ( '' !== $s['logo'] ) {
			$max  = 'strip' === $layout ? array( 160, $box[3] - 16 ) : array( 260, 80 );
			$used = self::stamp( $image, (string) $s['logo'], $max[0], $max[1], 'strip' === $layout ? array( $pad, $box[1] + 8 ) : array( $box[0], 40 ) );
			if ( 'strip' === $layout && $used > 0 ) {
				$box[0] += $used + 32;
				$box[2] -= $used + 32;
			}
		}

		$site      = $s['show_site'] ? trim( (string) $s['site_name'] ) : '';
		$site_room = '' !== $site ? 44 : 0;
		$fg        = Derivative::color( $image, $s['fg'] );
		$fit       = self::fit( (string) $s['title'], $font, $box[2], $box[3] - $site_room, 'strip' === $layout ? 46 : 68, 'strip' === $layout ? 26 : 32 );
		$block     = count( $fit['lines'] ) * $fit['line_height'] + $site_room;
		$y         = 'photo' === $layout ? $box[1] + $box[3] - $block : $box[1] + max( 0, intdiv( $box[3] - $block, 2 ) );
		$center    = 'plain' === $layout;
		foreach ( $fit['lines'] as $line ) {
			self::text( $image, $line, $font, $fit['size'], $box, $y + (int) round( $fit['size'] * 1.1 ), $fg, $center );
			$y += $fit['line_height'];
		}
		if ( '' !== $site ) {
			$short = self::fit( $site, $font, $box[2], 40, 24, 18, 1 );
			self::text( $image, $short['lines'][0], $font, $short['size'], $box, $y + 34, $fg, $center );
		}

		if ( $s['play_icon'] ) {
			self::play( $image, (string) $s['play_position'], $area );
		}
		if ( '' !== $s['watermark'] ) {
			$max = (int) round( $width * max( 5, min( 50, (int) $s['watermark_scale'] ) ) / 100 );
			self::stamp( $image, (string) $s['watermark'], $max, $max, null, (string) $s['watermark_position'] );
		}
		return $image;
	}

	private static function text( \GdImage $image, string $line, string $font, int $size, array $box, int $baseline, int $color, bool $center ): void {
		$x = $box[0];
		if ( $center ) {
			$dim = imagettfbbox( $size, 0, $font, $line );
			$x  += $dim ? max( 0, intdiv( $box[2] - (int) abs( $dim[2] - $dim[0] ), 2 ) ) : 0;
		}
		imagettftext( $image, $size, 0, $x, $baseline, $color, $font, $line );
	}

	/** @return array{0:int,1:int} Top left corner of an item of the given size. */
	private static function place( string $position, int $w, int $h, array $area, int $margin = 32 ): array {
		list( $ax, $ay, $aw, $ah ) = $area;
		$x = str_ends_with( $position, 'left' ) ? $ax + $margin : ( str_ends_with( $position, 'right' ) ? $ax + $aw - $w - $margin : $ax + intdiv( $aw - $w, 2 ) );
		$y = str_starts_with( $position, 'top' ) ? $ay + $margin : ( str_starts_with( $position, 'bottom' ) ? $ay + $ah - $h - $margin : $ay + intdiv( $ah - $h, 2 ) );
		return array( $x, $y );
	}

	/**
	 * Put a picture (logo, watermark) into a box, keeping its ratio.
	 *
	 * @return int Width used, 0 when the file cannot be read.
	 */
	private static function stamp( \GdImage $image, string $path, int $max_w, int $max_h, ?array $at, string $position = 'top-left' ): int {
		$stamp = Derivative::load( $path, $max_w, $max_h );
		if ( is_wp_error( $stamp ) ) {
			return 0;
		}
		$scale = min( 1, $max_w / imagesx( $stamp ), $max_h / imagesy( $stamp ) );
		$w     = max( 1, (int) round( imagesx( $stamp ) * $scale ) );
		$h     = max( 1, (int) round( imagesy( $stamp ) * $scale ) );
		$at    = $at ?? self::place( $position, $w, $h, array( 0, 0, imagesx( $image ), imagesy( $image ) ) );
		imagecopyresampled( $image, $stamp, $at[0], $at[1], 0, 0, $w, $h, imagesx( $stamp ), imagesy( $stamp ) );
		imagedestroy( $stamp );
		return $w;
	}

	private static function play( \GdImage $image, string $position, array $area ): void {
		$d            = 140;
		list( $x, $y ) = self::place( $position, $d, $d, $area );
		$cx           = $x + intdiv( $d, 2 );
		$cy           = $y + intdiv( $d, 2 );
		imagefilledellipse( $image, $cx, $cy, $d, $d, Derivative::color( $image, '#000000', 50 ) );
		imagefilledpolygon( $image, array( $cx - 24, $cy - 36, $cx - 24, $cy + 36, $cx + 40, $cy ), Derivative::color( $image, '#ffffff' ) );
	}
}
