<?php
/**
 * Elementor widget.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Breadcrumbs;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded only from the elementor/widgets/register hook, so the parent class exists.
 */
final class ElementorWidget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'uxstudio-breadcrumbs';
	}

	public function get_title() {
		return __( 'Breadcrumbs', 'ux-studio' );
	}

	public function get_icon() {
		return 'eicon-product-breadcrumbs';
	}

	public function get_categories() {
		return array( 'general' );
	}

	protected function render() {
		$html = Render::html();
		if ( '' === $html && class_exists( '\Elementor\Plugin' ) && \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			$html = '<p>' . esc_html__( 'Breadcrumbs appear on the public page.', 'ux-studio' ) . '</p>';
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Render.
	}
}
