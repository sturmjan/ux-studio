<?php
/**
 * Template function of The SEO Framework, in the global namespace and only when nobody else declared it.
 *
 * @package UxStudio
 */

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tsf_breadcrumb' ) ) {
	/**
	 * @param array|string $atts Only `class` is honoured.
	 */
	function tsf_breadcrumb( $atts = array() ) {
		$atts = is_array( $atts ) ? $atts : array();
		return Render::html( Context::current(), array( 'class' => $atts['class'] ?? 'tsf-breadcrumb' ) );
	}
}
