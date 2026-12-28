<?php
/**
 * The block uxstudio/related: the same list as the [uxstudio_related] shortcode, rendered by PHP.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

defined( 'ABSPATH' ) || exit;

/** Registered by the links part only, so a switched off part offers and loads nothing. */
final class RelatedBlock {

	public const NAME   = 'uxstudio/related';
	public const SCRIPT = 'uxstudio-seo-related-block';

	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		if ( is_admin() ) {
			self::register_script();
		}
		register_block_type(
			self::NAME,
			array(
				'api_version'           => 3,
				// No default of `title`: a missing one gives the heading of the shortcode, an empty one none.
				'attributes'            => array(
					'count' => array(
						'type'    => 'number',
						'default' => 5,
					),
					'title' => array( 'type' => 'string' ),
				),
				'editor_script_handles' => array( self::SCRIPT ),
				'render_callback'       => array( self::class, 'render' ),
			)
		);
	}

	/** @param array<string, mixed> $attributes count, title. */
	public static function render( $attributes ): string {
		return Related::shortcode( array_intersect_key( (array) $attributes, array_flip( array( 'count', 'title' ) ) ) );
	}

	/** The editor script is the webpack entry `seo-related-block`. */
	private static function register_script(): void {
		$files = defined( 'UXSTUDIO_PATH' ) ? array_merge( glob( UXSTUDIO_PATH . 'build/seo-related-block.*.js' ) ?: array(), glob( UXSTUDIO_PATH . 'build/seo-related-block.js' ) ?: array() ) : array();
		if ( ! $files || ! defined( 'UXSTUDIO_URL' ) ) {
			return;
		}
		$file  = basename( $files[0] );
		$asset = UXSTUDIO_PATH . 'build/' . preg_replace( '/\.js$/', '.asset.php', $file );
		$asset = is_readable( $asset ) ? include $asset : array(
			'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			'version'      => UXSTUDIO_VERSION,
		);
		wp_register_script( self::SCRIPT, UXSTUDIO_URL . 'build/' . $file, $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::SCRIPT, 'ux-studio', UXSTUDIO_PATH . 'languages' );
	}
}
