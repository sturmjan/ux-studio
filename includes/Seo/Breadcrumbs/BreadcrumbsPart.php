<?php
/**
 * Breadcrumbs: template tag, shortcode, block, Elementor widget.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Breadcrumbs;

use UxStudio\Seo\Part;
use UxStudio\Seo\ServerBlock;

defined( 'ABSPATH' ) || exit;

/**
 * Settings section `breadcrumbs`, compiled into the runtime.
 */
final class BreadcrumbsPart implements Part {

	public static function boot(): void {
		require_once __DIR__ . '/functions.php';
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		add_shortcode( 'uxstudio_breadcrumbs', array( self::class, 'shortcode' ) );
		add_action( 'init', array( self::class, 'block' ) );
		add_action( 'elementor/widgets/register', array( self::class, 'elementor' ) );
	}

	/** @param array|string $atts class. */
	public static function shortcode( $atts = array() ): string {
		return Render::html( null, (array) $atts );
	}

	public static function block(): void {
		ServerBlock::register( 'uxstudio/breadcrumbs', __( 'Breadcrumbs', 'ux-studio' ), __( 'The path from the home page to this page.', 'ux-studio' ), 'arrow-right-alt', array( self::class, 'render_block' ) );
	}

	public static function render_block(): string {
		return Render::html();
	}

	public static function elementor( $widgets_manager ): void {
		$widgets_manager->register( new ElementorWidget() );
	}

	public static function schema( array $fields, string $section ): array {
		if ( 'breadcrumbs' !== $section ) {
			return $fields;
		}
		$labels = array(
			'separator'      => array( 'template', __( 'Separator', 'ux-studio' ) ),
			'show_home'      => array( 'toggle', __( 'Start with the home page', 'ux-studio' ) ),
			'home_label'     => array( 'template', __( 'Name of the home page', 'ux-studio' ) ),
			'prefix_archive' => array( 'template', __( 'Text of archive pages (%s is the name)', 'ux-studio' ) ),
			'prefix_search'  => array( 'template', __( 'Text of search results (%s is the phrase)', 'ux-studio' ) ),
			'label_404'      => array( 'template', __( 'Text of a missing page', 'ux-studio' ) ),
			'blog_page'      => array( 'toggle', __( 'Include the blog page', 'ux-studio' ) ),
			'ancestors'      => array( 'toggle', __( 'Include parent categories', 'ux-studio' ) ),
			'primary_term'   => array( 'toggle', __( 'Use the primary category', 'ux-studio' ) ),
			'hide_current'   => array( 'toggle', __( 'Leave out the current page', 'ux-studio' ) ),
		);
		$out = array();
		foreach ( Trail::defaults() as $key => $default ) {
			$out[] = array(
				'key'     => $key,
				'type'    => $labels[ $key ][0],
				'label'   => $labels[ $key ][1],
				'default' => $default,
			);
		}
		return $out;
	}

	public static function runtime( array $runtime, array $stored ): array {
		if ( ! empty( $stored['breadcrumbs'] ) ) {
			$runtime['breadcrumbs'] = (array) $stored['breadcrumbs'];
		}
		return $runtime;
	}
}
