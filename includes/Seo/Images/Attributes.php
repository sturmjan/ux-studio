<?php
/**
 * Values and tags of the image texts.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Images;

use UxStudio\Seo\Links\Html;

defined( 'ABSPATH' ) || exit;

final class Attributes {

	public const CASES = array( 'none', 'lower', 'upper', 'title', 'sentence' );

	/** "my-red_car-1024x768-scaled.jpg" => "my red car". */
	public static function filename_text( string $src ): string {
		$name = (string) parse_url( $src, PHP_URL_PATH );
		$name = rawurldecode( (string) preg_replace( '#^.*/#', '', $name ) );
		$name = (string) preg_replace( '/\.[a-z0-9]{2,5}$/i', '', $name );
		$name = (string) preg_replace( '/(-\d+x\d+|-scaled|-rotated|-e\d{10,})+$/i', '', $name );
		return trim( (string) preg_replace( '/[\s_\-+.]+/u', ' ', $name ) );
	}

	public static function letter_case( string $text, string $mode ): string {
		switch ( $mode ) {
			case 'lower':
				return mb_strtolower( $text );
			case 'upper':
				return mb_strtoupper( $text );
			case 'title':
				return (string) preg_replace_callback( '/(^|\s)(\p{Ll})/u', static fn ( array $m ): string => $m[1] . mb_strtoupper( $m[2] ), $text );
			case 'sentence':
				return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
			default:
				return $text;
		}
	}

	/**
	 * Fill missing attributes of one <img> tag. An existing alt or title is never replaced.
	 *
	 * @param string        $tag     Raw tag.
	 * @param callable|null $alt     Returns the alt text; null = leave alt alone.
	 * @param callable|null $title   Returns the title; null = leave title alone.
	 * @param bool          $keep_empty alt="" means decorative and stays.
	 */
	public static function fill_tag( string $tag, ?callable $alt, ?callable $title, bool $keep_empty = true ): string {
		$attrs      = Html::attributes( $tag );
		$decorative = in_array( $attrs['role']['value'] ?? '', array( 'presentation', 'none' ), true ) || 'true' === ( $attrs['aria-hidden']['value'] ?? '' );
		if ( $decorative ) {
			return $tag;
		}
		if ( $alt && ( ! isset( $attrs['alt'] ) || ( ! $keep_empty && '' === trim( $attrs['alt']['value'] ) ) ) ) {
			$value = (string) $alt();
			if ( '' !== $value ) {
				$tag = Html::set_attribute( $tag, 'alt', $value );
			}
		}
		if ( $title && '' === trim( $attrs['title']['value'] ?? '' ) ) {
			$value = (string) $title();
			if ( '' !== $value ) {
				$tag = Html::set_attribute( $tag, 'title', $value );
			}
		}
		return $tag;
	}
}
