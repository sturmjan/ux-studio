<?php
/**
 * Template functions of the old plugins, declared in the global namespace only when nobody else did.
 *
 * @package UxStudio
 */

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Context;
use UxStudio\Seo\Compat\VariableConverter;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'uxstudio_seo_compat_functions' ) ) {
	/**
	 * @param string[] $origins Plugins to stand in for.
	 */
	function uxstudio_seo_compat_functions( array $origins ): void {
		if ( in_array( VariableConverter::RANK_MATH, $origins, true ) ) {
			if ( ! function_exists( 'rank_math_get_breadcrumbs' ) ) {
				function rank_math_get_breadcrumbs( $args = array() ) {
					return Render::html( Context::current(), (array) $args );
				}
			}
			if ( ! function_exists( 'rank_math_the_breadcrumbs' ) ) {
				function rank_math_the_breadcrumbs( $args = array() ) {
					echo Render::html( Context::current(), (array) $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
				}
			}
		}
		if ( in_array( VariableConverter::YOAST, $origins, true ) && ! function_exists( 'yoast_breadcrumb' ) ) {
			function yoast_breadcrumb( $before = '', $after = '', $display = true ) {
				$html = Render::html( Context::current() );
				$html = '' !== $html ? $before . $html . $after : '';
				if ( $display ) {
					echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped, before/after come from the theme.
				}
				return $html;
			}
		}
	}
}
