<?php
/**
 * Sanitisers shared by the settings and the per-object data.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * sanitize_text_field() removes "%xx" sequences, which would turn %date% or %category% into garbage, so
 * values that may hold template variables are cleaned here instead.
 */
final class Clean {

	/**
	 * One line of plain text, variables kept.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Max characters.
	 */
	public static function template( $value, int $max = 1000 ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = wp_check_invalid_utf8( (string) $value );
		$value = wp_strip_all_tags( $value );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		$value = trim( (string) preg_replace( '/\s{2,}/', ' ', $value ) );
		return mb_substr( $value, 0, $max );
	}

	/**
	 * Absolute http(s) URL or ''.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function url( $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! preg_match( '#^https?://[^\s<>"]+$#i', $value ) ) {
			return '';
		}
		return esc_url_raw( $value, array( 'http', 'https' ) );
	}

	/**
	 * Robots directives. Only values that differ from "inherit" are returned.
	 *
	 * @param mixed $value Raw value.
	 * @return array<string, bool|int|string>
	 */
	public static function robots( $value ): array {
		$out = array();
		if ( ! is_array( $value ) ) {
			return $out;
		}
		foreach ( array( 'index', 'follow' ) as $key ) {
			if ( isset( $value[ $key ] ) && '' !== $value[ $key ] ) {
				$out[ $key ] = filter_var( $value[ $key ], FILTER_VALIDATE_BOOLEAN );
			}
		}
		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $key ) {
			if ( ! empty( $value[ $key ] ) && filter_var( $value[ $key ], FILTER_VALIDATE_BOOLEAN ) ) {
				$out[ $key ] = true;
			}
		}
		foreach ( array( 'max_snippet', 'max_video_preview' ) as $key ) {
			if ( isset( $value[ $key ] ) && is_numeric( $value[ $key ] ) ) {
				$out[ $key ] = max( -1, (int) $value[ $key ] );
			}
		}
		if ( isset( $value['max_image_preview'] ) && in_array( $value['max_image_preview'], array( 'none', 'standard', 'large' ), true ) ) {
			$out['max_image_preview'] = $value['max_image_preview'];
		}
		return $out;
	}

	/**
	 * Custom verification tags: only <meta name|property content> survive, rebuilt from their attributes.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function meta_tags( $value ): string {
		if ( ! is_scalar( $value ) || ! preg_match_all( '/<meta\s[^>]*>/i', (string) $value, $tags ) ) {
			return '';
		}
		$out = array();
		foreach ( array_slice( $tags[0], 0, 20 ) as $tag ) {
			preg_match_all( '/\b(name|property|content)\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $attrs, PREG_SET_ORDER );
			$found = array();
			foreach ( $attrs as $attr ) {
				$found[ strtolower( $attr[1] ) ] = $attr[3] !== '' ? $attr[3] : ( $attr[4] ?? '' );
			}
			$kind = isset( $found['name'] ) ? 'name' : ( isset( $found['property'] ) ? 'property' : '' );
			if ( '' !== $kind && isset( $found['content'] ) ) {
				$out[] = sprintf( '<meta %s="%s" content="%s" />', $kind, esc_attr( $found[ $kind ] ), esc_attr( $found['content'] ) );
			}
		}
		return implode( "\n", $out );
	}

	/**
	 * A verification code; a whole pasted <meta> tag is reduced to its content.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function code( $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( preg_match( '/content\s*=\s*["\']([^"\']*)["\']/i', $value, $m ) ) {
			$value = $m[1];
		}
		return mb_substr( (string) preg_replace( '/[^A-Za-z0-9_\-=.:+\/]/', '', $value ), 0, 200 );
	}

	/**
	 * Free structured data (schema, news, video, product): keys reduced to safe characters, strings to plain text.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $depth Current depth.
	 * @return mixed
	 */
	public static function deep( $value, int $depth = 0 ) {
		if ( is_array( $value ) ) {
			if ( $depth > 6 ) {
				return array();
			}
			$out = array();
			foreach ( array_slice( $value, 0, 100, true ) as $key => $item ) {
				$key         = is_int( $key ) ? $key : (string) preg_replace( '/[^A-Za-z0-9_@:.\-]/', '', (string) $key );
				$out[ $key ] = self::deep( $item, $depth + 1 );
			}
			return $out;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}
		return self::multiline( (string) $value );
	}

	/**
	 * Multi-line plain text, variables kept.
	 *
	 * @param string $value Raw value.
	 */
	public static function multiline( string $value ): string {
		return mb_substr( trim( wp_strip_all_tags( wp_check_invalid_utf8( $value ) ) ), 0, 5000 );
	}
}
