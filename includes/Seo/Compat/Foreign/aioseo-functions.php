<?php
/**
 * Template functions of All in One SEO, declared in the global namespace only when nobody else did.
 *
 * @package UxStudio
 */

use UxStudio\Seo\Compat\Foreign\Aioseo;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'aioseo_breadcrumbs' ) ) {
	function aioseo_breadcrumbs( $echo = true ) {
		$html = Aioseo::breadcrumbs();
		if ( ! $echo ) {
			return $html;
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
	}
}
if ( ! function_exists( 'aioseo_html_sitemap' ) ) {
	function aioseo_html_sitemap( $attributes = array(), $echo = true ) {
		$html = Aioseo::html_sitemap();
		if ( ! $echo ) {
			return $html;
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
	}
}
