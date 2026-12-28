<?php
/**
 * Inline SVG output of a stored icon.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\IconLibraries;

use UxStudio\Modules\MenuIcons\SvgSanitizer;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	/** @var array<string, string> Sanitized body per icon, built once per request. */
	private static array $cache = array();

	/**
	 * Markup of one icon, '' when the site does not have it.
	 *
	 * @param string $ref  Icon reference.
	 * @param array  $args size (number or CSS length), label (empty = decorative), class, color (hex).
	 */
	public static function render( string $ref, array $args = array() ): string {
		if ( ! isset( self::$cache[ $ref ] ) ) {
			$icon = IconStore::get( $ref );
			if ( null === $icon ) {
				return '';
			}
			$attrs = '';
			foreach ( (array) ( $icon['a'] ?? array() ) as $name => $value ) {
				$attrs .= ' ' . preg_replace( '/[^a-z-]/', '', (string) $name ) . '="' . esc_attr( (string) $value ) . '"';
			}
			// Sanitized again: the option can also arrive by import or content sync.
			self::$cache[ $ref ] = SvgSanitizer::sanitize( '<svg viewBox="' . esc_attr( (string) $icon['vb'] ) . '"' . $attrs . '>' . $icon['i'] . '</svg>', IconStore::MAX_SVG );
		}
		if ( '' === self::$cache[ $ref ] ) {
			return '';
		}

		$size  = self::size( (string) ( $args['size'] ?? '' ) );
		$class = 'uxs-icon';
		foreach ( preg_split( '/\s+/', (string) ( $args['class'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $extra ) {
			$class .= ' ' . sanitize_html_class( $extra );
		}
		$style = 'display:inline-block;vertical-align:-.125em;flex-shrink:0';
		$color = sanitize_hex_color( (string) ( $args['color'] ?? '' ) );
		if ( $color ) {
			$style .= ';color:' . $color;
		}
		$label = trim( (string) ( $args['label'] ?? '' ) );
		$a11y  = '' === $label ? 'aria-hidden="true"' : 'role="img" aria-label="' . esc_attr( $label ) . '"';

		return '<svg class="' . esc_attr( $class ) . '" width="' . $size . '" height="' . $size . '" style="' . $style . '" focusable="false" ' . $a11y
			. substr( self::$cache[ $ref ], 4 );
	}

	/**
	 * @param string $size Requested size.
	 */
	private static function size( string $size ): string {
		if ( ! preg_match( '/^\d{1,4}(\.\d{1,3})?(px|em|rem|%)?$/D', $size ) ) {
			return '1em';
		}
		return $size;
	}
}
