<?php
/**
 * WordPress dashboard widget with the state of titles and descriptions.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Index;

defined( 'ABSPATH' ) || exit;

/** Server rendered; one aggregate query and one query for the weakest pages. */
final class DashboardWidget {

	public static function register(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'add' ) );
	}

	public static function add(): void {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'uxstudio_seo_widget', __( 'SEO overview', 'ux-studio' ), array( self::class, 'render' ) );
	}

	public static function render(): void {
		global $wpdb;
		Index::ensure();
		$table = $wpdb->prefix . 'uxstudio_seo_index';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
		$row  = $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(has_title = 0) AS no_title, SUM(has_description = 0) AS no_description, SUM(noindex = 1) AS noindex, ROUND(AVG(NULLIF(score, 0))) AS score FROM {$table} WHERE object_type = 'post'", ARRAY_A );
		$weak = $wpdb->get_results( "SELECT object_id, score FROM {$table} WHERE object_type = 'post' AND score > 0 AND noindex = 0 ORDER BY score ASC LIMIT 5", ARRAY_A );
		// phpcs:enable
		if ( empty( $row['total'] ) ) {
			echo '<p>' . esc_html__( 'No published content is indexed yet.', 'ux-studio' ) . '</p>';
			return;
		}
		$numbers = array(
			__( 'Published pages', 'ux-studio' )               => (int) $row['total'],
			__( 'Average score', 'ux-studio' )                 => (int) $row['score'],
			__( 'Title from the template', 'ux-studio' )       => (int) $row['no_title'],
			__( 'Description from the template', 'ux-studio' ) => (int) $row['no_description'],
			__( 'Hidden from search engines', 'ux-studio' )    => (int) $row['noindex'],
		);
		echo '<table class="widefat striped" style="border:0">';
		foreach ( $numbers as $label => $number ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td style="text-align:right"><strong>' . esc_html( number_format_i18n( $number ) ) . '</strong></td></tr>';
		}
		echo '</table>';
		if ( $weak ) {
			_prime_post_caches( array_map( 'intval', array_column( $weak, 'object_id' ) ), false, false );
			echo '<p><strong>' . esc_html__( 'Lowest scores', 'ux-studio' ) . '</strong></p><ul>';
			foreach ( $weak as $item ) {
				$id = (int) $item['object_id'];
				if ( current_user_can( 'edit_post', $id ) ) {
					echo '<li><a href="' . esc_url( (string) get_edit_post_link( $id, 'raw' ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a> (' . (int) $item['score'] . ')</li>';
				}
			}
			echo '</ul>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p><a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=ux-studio#/module?id=ai-markdown&tab=bulk-editor' ) ) . '">' . esc_html__( 'Bulk editor', 'ux-studio' ) . '</a></p>';
		}
	}
}
