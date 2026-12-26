<?php
/**
 * HTML of the breadcrumbs.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Breadcrumbs;

use UxStudio\Seo\Context;
use UxStudio\Seo\Head\MetaPart;

defined( 'ABSPATH' ) || exit;

/**
 * An ordered list with a few lines of inline style, printed once per request. No script, no structured data (that
 * comes from the schema part).
 */
final class Render {

	private static bool $styled = false;

	/** @param array<string, mixed> $args class: extra class of the wrapper. */
	public static function html( ?Context $context = null, array $args = array() ): string {
		$items = Trail::for( $context ?? MetaPart::resolver()->context() );
		if ( Trail::option( 'hide_current' ) && count( $items ) > 1 ) {
			array_pop( $items );
			$current = false;
		} else {
			$current = true;
		}
		// A lone home link says nothing.
		if ( count( $items ) < ( $current ? 2 : 1 ) ) {
			return '';
		}

		$separator = '<span class="uxs-breadcrumbs__sep" aria-hidden="true">' . esc_html( (string) Trail::option( 'separator' ) ) . '</span>';
		$out       = '';
		$last      = count( $items ) - 1;
		foreach ( $items as $i => $item ) {
			$label = esc_html( $item['label'] );
			if ( $current && $i === $last ) {
				$out .= '<li aria-current="page">' . $label . '</li>';
				continue;
			}
			$out .= '<li>' . ( '' !== $item['url'] ? '<a href="' . esc_url( $item['url'] ) . '">' . $label . '</a>' : $label ) . ( $i < $last || ! $current ? $separator : '' ) . '</li>';
		}

		$class = 'uxs-breadcrumbs' . ( ! empty( $args['class'] ) ? ' ' . preg_replace( '/[^A-Za-z0-9_\- ]/', '', (string) $args['class'] ) : '' );
		return self::style() . '<nav class="' . esc_attr( $class ) . '" aria-label="' . esc_attr__( 'Breadcrumbs', 'ux-studio' ) . '"><ol>' . $out . '</ol></nav>';
	}

	private static function style(): string {
		if ( self::$styled ) {
			return '';
		}
		self::$styled = true;
		return '<style>.uxs-breadcrumbs ol{display:flex;flex-wrap:wrap;list-style:none;margin:0;padding:0}.uxs-breadcrumbs li{margin:0}.uxs-breadcrumbs__sep{margin:0 .5em;opacity:.6}</style>';
	}
}
