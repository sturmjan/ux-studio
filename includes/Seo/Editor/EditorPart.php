<?php
/**
 * The editor side of the SEO module: panel, saving, lists, bulk editor.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Config;
use UxStudio\Seo\Part;
use UxStudio\Seo\Rest\EditorController;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the REST routes and settings always (the admin screen needs them), the screens only with the SEO
 * master switch on. On the public site nothing but the admin bar item is hooked.
 */
final class EditorPart implements Part {

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'settings_schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_rest_patch', array( Saving::class, 'filter_rest_patch' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );

		if ( ! Config::enabled() ) {
			return;
		}
		AdminBar::register();
		ScoreShortcode::register();
		// Hooks of saving fire on writes only. A REST save boots the part before REST_REQUEST is defined.
		Saving::register();
		if ( ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		// The new panel replaces the old score sidebar, never both.
		add_filter( 'uxstudio_seo_editor_active', '__return_true' );
		add_filter( 'uxstudio_seo_social_tab_covers', array( self::class, 'covers_social' ), 10, 2 );
		Assets::register();
		Lists::register();
		DashboardWidget::register();
	}

	public static function rest(): void {
		( new EditorController() )->register_routes();
		if ( Config::enabled() ) {
			Saving::register_rest_field();
		}
	}

	/**
	 * Settings section `editor`: who may edit what, and on which content the panel is shown.
	 *
	 * @param array  $fields  Schema fields.
	 * @param string $section Section id.
	 * @return array
	 */
	public static function settings_schema( $fields, $section ) {
		if ( 'editor' !== $section ) {
			return $fields;
		}
		$toggles = array();
		foreach ( Access::labels() as $key => $label ) {
			$toggles[] = array( 'key' => $key, 'type' => 'toggle', 'label' => $label );
		}
		return array(
			array( 'key' => 'roles', 'type' => 'map', 'label' => __( 'Permissions by role', 'ux-studio' ), 'fields' => $toggles ),
			array( 'key' => 'off_post_types', 'type' => 'list', 'label' => __( 'Content types without the SEO panel', 'ux-studio' ), 'default' => array() ),
			array( 'key' => 'off_taxonomies', 'type' => 'list', 'label' => __( 'Taxonomies without the SEO panel', 'ux-studio' ), 'default' => array() ),
		);
	}

	/** Does the Social tab of the panel stand in for other boxes of this post for the current user? */
	public static function covers_social( $covers, $post ): bool {
		return $covers || ( is_object( $post ) && in_array( $post->post_type, Objects::post_types(), true ) && ! empty( Access::sections()['social'] ) );
	}
}
