<?php
/**
 * Template functions of SEOPress, declared in the global namespace only when nobody else did.
 *
 * @package UxStudio
 */

use UxStudio\Seo\Compat\Foreign\Seopress;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'seopress_display_breadcrumbs' ) ) {
	// Of the paid version, not verified against its source.
	function seopress_display_breadcrumbs( $echo = true ) {
		$html = Seopress::breadcrumbs();
		if ( ! $echo ) {
			return $html;
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped.
	}
}
