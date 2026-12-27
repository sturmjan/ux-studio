<?php
/**
 * Icons module: single icons from several libraries, inline on the front end.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\IconLibraries;

use UxStudio\Modules\BaseModule;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * By default the site loads no library at all: the icons in use are stored locally and printed as inline SVG.
 * Loading a whole library is a choice made in the wizard (see Loader).
 */
final class Module extends BaseModule {

	public const CRON_ONCE    = 'uxstudio_icons_rescan';
	private const CRON_WEEKLY = 'uxstudio_icons_weekly';

	/** @var bool Other modules (Menu Icons) offer the icons only while this module runs. */
	private static bool $booted = false;

	public static function active(): bool {
		return self::$booted;
	}

	public function boot(): void {
		self::$booted = true;

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_shortcode( 'uxs_icon', array( $this, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( Loader::class, 'enqueue' ) );
		add_filter( 'style_loader_tag', array( Loader::class, 'integrity' ), 10, 2 );

		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'save_post', array( $this, 'collect_from_content' ), 20, 2 );
		add_action( 'media_buttons', array( $this, 'classic_button' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor' ) );

		// A new theme or plugin may bring its own copy of a library.
		foreach ( array( 'activated_plugin', 'after_switch_theme', 'upgrader_process_complete' ) as $hook ) {
			add_action( $hook, array( $this, 'schedule_rescan' ) );
		}
		add_action( self::CRON_ONCE, array( $this, 'rescan' ) );
		add_action( self::CRON_WEEKLY, array( $this, 'rescan' ) );
		add_action( 'admin_init', array( $this, 'ensure_weekly' ) );
		add_action( self::CRON_WEEKLY, array( Loader::class, 'refresh' ) );
		add_action( 'upgrader_process_complete', array( $this, 'schedule_refresh' ) );
		add_action( 'uxstudio_icons_refresh', array( Loader::class, 'refresh' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	public function on_disable(): void {
		wp_clear_scheduled_hook( self::CRON_ONCE );
		wp_clear_scheduled_hook( self::CRON_WEEKLY );
		wp_clear_scheduled_hook( 'uxstudio_icons_refresh' );
	}

	public function register_rest_routes(): void {
		( new RestController() )->register_routes();
	}

	public function rest_controller(): ?string {
		return RestController::class;
	}

	public function schedule_rescan(): void {
		if ( Loader::choices()['done'] && ! wp_next_scheduled( self::CRON_ONCE ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_ONCE );
		}
	}

	/** The updated plugin files are used only from the next request on, so the download waits for cron. */
	public function schedule_refresh(): void {
		if ( ! wp_next_scheduled( 'uxstudio_icons_refresh' ) ) {
			wp_schedule_single_event( time() + 30, 'uxstudio_icons_refresh' );
		}
	}

	public function ensure_weekly(): void {
		if ( ! wp_next_scheduled( self::CRON_WEEKLY ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::CRON_WEEKLY );
		}
	}

	/**
	 * Background scan, one page per cron run. Also finishes a scan the administrator walked away from.
	 */
	public function rescan(): void {
		if ( ! Detector::running() && ! Loader::choices()['done'] ) {
			return;
		}
		if ( ! Detector::step()['done'] && ! wp_next_scheduled( self::CRON_ONCE ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_ONCE );
		}
	}

	/**
	 * Tell the administrator when a library we load now also arrives from somewhere else. Nothing changes by itself.
	 */
	public function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$choices = Loader::choices();
		$scan    = Detector::last();
		$page    = admin_url( 'admin.php?page=ux-studio#/module?id=icon-libraries' );
		if ( ! $choices['done'] ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'UX1 Studio icons: check what your website already loads and choose what to use.', 'ux-studio' )
				. ' <a href="' . esc_url( $page ) . '">' . esc_html__( 'Finish setup', 'ux-studio' ) . '</a></p></div>';
			return;
		}
		$twice = null === $scan ? array() : Loader::new_duplicates( $scan['found'] );
		if ( ! $twice ) {
			return;
		}
		$libraries = Catalog::libraries();
		$names     = implode( ', ', array_map( static fn( $id ) => $libraries[ $id ]['label'] ?? $id, $twice ) );
		echo '<div class="notice notice-warning"><p>'
			/* translators: %s: library names */
			. esc_html( sprintf( __( 'UX1 Studio icons: your theme or a plugin now also loads %s, so it is loaded twice.', 'ux-studio' ), $names ) )
			. ' <a href="' . esc_url( $page ) . '">' . esc_html__( 'Review', 'ux-studio' ) . '</a></p></div>';
	}

	/**
	 * [uxs_icon name="lucide:house" size="24" color="#000000" label="Home" class="x"]
	 *
	 * @param array|string $atts Attributes.
	 */
	public function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'name' => '', 'size' => '', 'color' => '', 'label' => '', 'class' => '' ), (array) $atts, 'uxs_icon' );
		return Renderer::render( (string) $atts['name'], $atts );
	}

	/**
	 * A shortcode typed by hand: fetch the icon when the content is saved, never when a visitor reads it.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public function collect_from_content( int $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		// The limit applies to what is missing, so every save gets further.
		$missing = array_diff( self::references( $post->post_content ), array_keys( IconStore::all() ) );
		foreach ( array_slice( $missing, 0, 20 ) as $ref ) {
			IconStore::add( $ref );
		}
	}

	/**
	 * Icons named by shortcodes and blocks in a content.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	public static function references( string $content ): array {
		if ( false === strpos( $content, 'uxs_icon' ) && false === strpos( $content, 'uxstudio/icon' ) ) {
			return array();
		}
		preg_match_all( '/\[uxs_icon\b[^\]]*?\bname=(?:\\\\?["\'])?([a-z-]+:[a-z0-9_-]+)/', $content, $short );
		preg_match_all( '/<!-- wp:uxstudio\/icon \{[^}]*?"name":"([a-z-]+:[a-z0-9_-]+)"/', $content, $blocks );
		return array_values( array_unique( array_merge( $short[1], $blocks[1] ) ) );
	}

	public function register_block(): void {
		register_block_type(
			'uxstudio/icon',
			array(
				'api_version'     => 3,
				'attributes'      => array(
					'name'  => array( 'type' => 'string', 'default' => '' ),
					'size'  => array( 'type' => 'string', 'default' => '48' ),
					'color' => array( 'type' => 'string', 'default' => '' ),
					'label' => array( 'type' => 'string', 'default' => '' ),
					'align' => array( 'type' => 'string', 'default' => '' ),
				),
				'render_callback' => array( $this, 'render_block' ),
			)
		);
	}

	/**
	 * @param array $attributes Block attributes.
	 */
	public function render_block( array $attributes ): string {
		$svg = Renderer::render( (string) ( $attributes['name'] ?? '' ), $attributes );
		if ( '' === $svg ) {
			return '';
		}
		$align = in_array( $attributes['align'] ?? '', array( 'left', 'center', 'right' ), true ) ? ' style="text-align:' . $attributes['align'] . '"' : '';
		return '<div class="wp-block-uxstudio-icon"' . $align . '>' . $svg . '</div>';
	}

	/**
	 * The picker shared by the block editor, the classic editor and the menu screen.
	 */
	public static function enqueue_picker(): void {
		$version = defined( 'UXSTUDIO_VERSION' ) ? UXSTUDIO_VERSION : false;
		wp_enqueue_style( 'uxstudio-icon-picker', plugins_url( 'assets/css/picker.css', __FILE__ ), array(), $version );
		wp_enqueue_script( 'uxstudio-icon-picker', plugins_url( 'assets/js/picker.js', __FILE__ ), array( 'wp-api-fetch' ), $version, true );
		$libraries = array();
		foreach ( Catalog::libraries() as $id => $library ) {
			$libraries[ $id ] = $library['label'];
		}
		wp_localize_script(
			'uxstudio-icon-picker',
			'uxStudioIconPicker',
			array(
				'libraries' => $libraries,
				'i18n'      => array(
					'title'   => __( 'Choose an icon', 'ux-studio' ),
					'search'  => __( 'Search, for example: house, phone, facebook', 'ux-studio' ),
					'library' => __( 'Library', 'ux-studio' ),
					'all'     => __( 'All libraries', 'ux-studio' ),
					'more'    => __( 'Show more', 'ux-studio' ),
					'none'    => __( 'Nothing found.', 'ux-studio' ),
					'close'   => __( 'Close', 'ux-studio' ),
					'failed'  => __( 'The icon could not be added.', 'ux-studio' ),
					'note'    => __( 'Previews load from the jsDelivr CDN. Your visitors get only the icons you choose, from your own website.', 'ux-studio' ),
					'icon'    => __( 'Icon', 'ux-studio' ),
					'gone'    => __( 'This icon is no longer on the website.', 'ux-studio' ),
					'choose'  => __( 'Choose icon', 'ux-studio' ),
					'size'    => __( 'Size (px)', 'ux-studio' ),
					'color'   => __( 'Color (hex)', 'ux-studio' ),
					'label'   => __( 'Description for screen readers (empty = decoration)', 'ux-studio' ),
					'align'   => __( 'Alignment', 'ux-studio' ),
				),
			)
		);
	}

	public function enqueue_block_editor(): void {
		self::enqueue_picker();
		wp_enqueue_script(
			'uxstudio-icon-block',
			plugins_url( 'assets/js/block.js', __FILE__ ),
			array( 'uxstudio-icon-picker', 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-rich-text', 'wp-api-fetch' ),
			defined( 'UXSTUDIO_VERSION' ) ? UXSTUDIO_VERSION : false,
			true
		);
	}

	/**
	 * "Add icon" next to "Add media" in the classic editor.
	 *
	 * @param string $editor_id Editor id.
	 */
	public function classic_button( $editor_id = 'content' ): void {
		if ( ! current_user_can( 'edit_posts' ) || ! is_admin() ) {
			return;
		}
		self::enqueue_picker();
		echo '<button type="button" class="button uxs-icon-insert" data-editor="' . esc_attr( (string) $editor_id ) . '">' . esc_html__( 'Add icon', 'ux-studio' ) . '</button>';
	}
}
