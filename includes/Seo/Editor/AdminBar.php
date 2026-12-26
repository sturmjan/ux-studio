<?php
/**
 * SEO item of the admin bar.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/** Score of the page in front of the user, with links to edit it. Runs only when the bar is drawn. */
final class AdminBar {

	public static function register(): void {
		add_action( 'admin_bar_menu', array( self::class, 'add' ), 90 );
	}

	/** @param \WP_Admin_Bar $bar Bar. */
	public static function add( $bar ): void {
		$post = null;
		if ( ! is_admin() ) {
			$post = is_singular() ? get_queried_object() : null;
		} else {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$post   = $screen && 'post' === $screen->base ? get_post() : null;
		}
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) || ! in_array( $post->post_type, Objects::post_types(), true ) ) {
			return;
		}
		$score = (int) Meta::get( 'post', (int) $post->ID )['score'];
		$bar->add_node(
			array(
				'id'    => 'uxstudio-seo',
				/* translators: %s: score from 0 to 100, or a dash. */
				'title' => esc_html( sprintf( __( 'SEO: %s', 'ux-studio' ), $score ? (string) $score : '-' ) ),
				'href'  => (string) get_edit_post_link( $post->ID, 'raw' ),
			)
		);
		if ( current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'parent' => 'uxstudio-seo',
					'id'     => 'uxstudio-seo-bulk',
					'title'  => esc_html__( 'Bulk editor', 'ux-studio' ),
					'href'   => admin_url( 'admin.php?page=ux-studio#/module?id=ai-markdown&tab=bulk-editor' ),
				)
			);
		}
	}
}
