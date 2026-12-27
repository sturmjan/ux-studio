<?php
/**
 * Template functions of SmartCrawl, declared in the global namespace only when nobody else did.
 *
 * @package UxStudio
 */

use UxStudio\Seo\Breadcrumbs\Render;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'uxstudio_seo_smartcrawl_functions' ) ) {
	function uxstudio_seo_smartcrawl_functions(): void {
		if ( ! function_exists( 'smartcrawl_breadcrumbs' ) ) {
			function smartcrawl_breadcrumbs( $before = '', $after = '', $should_echo = true ) {
				$html = Render::html();
				$html = '' !== $html ? $before . $html . $after : '';
				if ( $should_echo ) {
					echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped, before/after come from the theme.
					return '';
				}
				return $html;
			}
		}
		if ( ! function_exists( 'smartcrawl_breadcrumb' ) ) {
			function smartcrawl_breadcrumb( $before = '', $after = '', $should_echo = true ) {
				return smartcrawl_breadcrumbs( $before, $after, $should_echo );
			}
		}
	}
}
