<?php
/**
 * Link to the module settings and a live editor (a dialog) at the bottom of the wp-admin dashboard.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\DashboardWidgets;

defined( 'ABSPATH' ) || exit;

/**
 * Shown only to administrators (`manage_options`) on the dashboard (index.php), only while the module is on.
 * The dialog hides the widgets that are on the page right now (the box disappears at once) and brings back the hidden
 * ones; every change goes through the same REST route as the module screen (`POST dashboard-widgets/rules`), so the
 * module settings are updated right away. A widget that is brought back needs a reload to appear.
 */
final class LiveEditor {

	/**
	 * Hook the dashboard screen.
	 */
	public function boot(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_footer-index.php', array( $this, 'render' ) );
	}

	/**
	 * Address of the module screen.
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=ux-studio#/module?id=dashboard-widgets' );
	}

	/**
	 * Cache-busting version: the plugin version plus the file's modification time.
	 *
	 * @param string $ext css or js.
	 */
	private static function ver( string $ext ): string {
		$file  = UXSTUDIO_PATH . 'assets/' . $ext . '/dashboard-widgets-live.' . $ext;
		$mtime = is_readable( $file ) ? (int) filemtime( $file ) : 0;
		return UXSTUDIO_VERSION . '.' . $mtime;
	}

	/**
	 * Script and style (dashboard only, administrators only).
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue( $hook ): void {
		if ( 'index.php' !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_style( 'uxstudio-dw-live', UXSTUDIO_URL . 'assets/css/dashboard-widgets-live.css', array(), self::ver( 'css' ) );
		wp_enqueue_script( 'uxstudio-dw-live', UXSTUDIO_URL . 'assets/js/dashboard-widgets-live.js', array(), self::ver( 'js' ), true );
		wp_localize_script(
			'uxstudio-dw-live',
			'uxsDwLive',
			array(
				'rest'  => esc_url_raw( rest_url( 'uxstudio/v1/dashboard-widgets/rules' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'  => array(
					'widget'   => __( 'Widget', 'ux-studio' ),
					'enabled'  => __( 'Enabled', 'ux-studio' ),
					'shown'    => __( 'Shown', 'ux-studio' ),
					'showTo'   => __( 'Show to', 'ux-studio' ),
					'everybody' => __( 'Everybody', 'ux-studio' ),
					'moduleOff' => __( 'Module off', 'ux-studio' ),
					'none'     => __( 'Nothing here.', 'ux-studio' ),
					'loading'  => __( 'Loading…', 'ux-studio' ),
					'reload'   => __( 'Reload the dashboard', 'ux-studio' ),
					'reloadN'  => __( 'The widget will appear after the page is reloaded.', 'ux-studio' ),
					'saving'   => __( 'Saving…', 'ux-studio' ),
					'saved'    => __( 'Saved in the module settings.', 'ux-studio' ),
					'error'    => __( 'Saving failed. Try again or use the module settings.', 'ux-studio' ),
				),
			)
		);
	}

	/**
	 * The bar with the link and the button, and the empty dialog the script fills.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div id="uxs-dw-live-bar" class="uxs-dw-live-bar" hidden>
			<a href="<?php echo esc_url( self::settings_url() ); ?>"><?php esc_html_e( 'Dashboard settings', 'ux-studio' ); ?></a>
			<button type="button" class="button" id="uxs-dw-live-open"><?php esc_html_e( 'Edit the dashboard here', 'ux-studio' ); ?></button>
		</div>
		<dialog id="uxs-dw-live-dialog" class="uxs-dw-live-dialog" aria-labelledby="uxs-dw-live-title">
			<h2 id="uxs-dw-live-title"><?php esc_html_e( 'Edit the dashboard', 'ux-studio' ); ?></h2>
			<div id="uxs-dw-live-body"></div>
			<p id="uxs-dw-live-note" class="uxs-dw-live-note" role="status" aria-live="polite"></p>
			<p class="uxs-dw-live-actions" id="uxs-dw-live-actions">
				<a href="<?php echo esc_url( self::settings_url() ); ?>"><?php esc_html_e( 'All dashboard settings', 'ux-studio' ); ?></a>
				<button type="button" class="button" id="uxs-dw-live-close"><?php esc_html_e( 'Close', 'ux-studio' ); ?></button>
			</p>
		</dialog>
		<?php
	}
}
