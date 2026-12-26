<?php
/**
 * Template tag of the breadcrumbs.
 *
 * @package UxStudio
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'uxstudio_breadcrumbs' ) ) {
	/**
	 * Print (or return) the breadcrumbs of the current page. Themes call it behind function_exists(), it exists only
	 * while the breadcrumbs part is on.
	 *
	 * @param array<string, mixed> $args echo (default true), class.
	 */
	function uxstudio_breadcrumbs( array $args = array() ): string {
		$html = \UxStudio\Seo\Breadcrumbs\Render::html( null, $args );
		if ( $args['echo'] ?? true ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Render.
		}
		return $html;
	}
}
