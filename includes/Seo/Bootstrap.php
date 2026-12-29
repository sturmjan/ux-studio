<?php
/**
 * Entry point of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

use UxStudio\Core\Migration\PreviewBoot;
use UxStudio\Core\Settings;
use UxStudio\Seo\Rest\CoreController;

defined( 'ABSPATH' ) || exit;

/**
 * Called by the ai-markdown module (shown as "SEO"). With the master switch off nothing is printed: only the
 * REST routes of the admin screen and the legacy key sync are registered.
 */
final class Bootstrap {

	/** Queue job that fills the index after SEO is switched on. */
	public const REBUILD_JOB = 'index_rebuild';

	/** Version of the rules by which the index is computed; a higher one recomputes the rows of the terms. */
	private const INDEX_RULES        = 2;
	private const INDEX_RULES_OPTION = 'uxstudio_seo_index_rules';

	private static bool $booted = false;

	/**
	 * The module counts and cuts text with mbstring; WordPress only stands in for mb_substr and mb_strlen.
	 */
	public static function supported(): bool {
		return (bool) apply_filters( 'uxstudio_seo_supported', function_exists( 'mb_strtolower' ) && function_exists( 'mb_strrpos' ) && function_exists( 'mb_strtoupper' ) );
	}

	public static function unsupported_message(): string {
		return __( 'SEO needs the PHP extension mbstring, which this server does not have. Ask your hosting provider to switch it on.', 'ux-studio' );
	}

	/**
	 * @param Settings $module_settings Settings of the owning module (unused: SEO has its own option).
	 */
	public static function boot( Settings $module_settings ): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// Without mbstring only the settings screen works, and says why.
		if ( ! self::supported() ) {
			add_action( 'rest_api_init', array( self::class, 'rest' ), 1 );
			add_action( 'admin_notices', array( self::class, 'unsupported_notice' ) );
			return;
		}

		Meta::init();
		Queue::init();
		add_action( 'rest_api_init', array( self::class, 'rest' ), 1 );
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'settings_saved' ) );

		self::preview_output();

		if ( Config::enabled() ) {
			Index::init();
			Queue::handler( self::REBUILD_JOB, array( self::class, 'rebuild' ), 10 );
			add_action( 'init', array( self::class, 'boot_parts' ), 5 );
		}
	}

	/**
	 * A safe preview of the migration shows the old plugin switched off, so the output staged for the switch has
	 * to be on for that request.
	 */
	private static function preview_output(): void {
		// Public pages only: the admin screens would ask for tables and an index that exist after the switch.
		if ( is_admin() || ! class_exists( PreviewBoot::class, false ) || ! PreviewBoot::is_active() ) {
			return;
		}
		foreach ( (array) ( PreviewBoot::context()['staged']['activations'] ?? array() ) as $row ) {
			if ( is_array( $row ) && 'seo' === ( $row['kind'] ?? '' ) ) {
				Compat\SwitchState::preview( (array) ( $row['data']['output'] ?? array() ) );
				return;
			}
		}
	}

	public static function unsupported_notice(): void {
		if ( Config::enabled() && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( self::unsupported_message() ) . '</p></div>';
		}
	}

	/** Public requests get only front parts, and none while another SEO plugin is active. */
	public static function boot_parts(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			self::upgrade_index();
			Parts::boot();
		} elseif ( Coexist::output_allowed() ) {
			Parts::boot( true );
		}
	}

	/** REST routes. Parts are booted for the admin screen even while the master switch is off. */
	public static function rest(): void {
		if ( self::supported() && ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin() ) ) {
			Parts::boot();
		}
		( new CoreController() )->register_routes();
		( new Rest\ChoicesController() )->register_routes();
	}

	/**
	 * Rows of terms written by older rules (noindex stored for a term that was empty at that moment) are
	 * computed again, once. Only in the admin, cron and CLI; the option is autoloaded.
	 */
	public static function upgrade_index(): void {
		if ( (int) get_option( self::INDEX_RULES_OPTION, 0 ) >= self::INDEX_RULES ) {
			return;
		}
		// A key of its own, so that a waiting rebuild of everything is not replaced.
		Queue::push( self::REBUILD_JOB, 'terms', array( 'type' => 'term', 'cursor' => 0 ) );
		update_option( self::INDEX_RULES_OPTION, self::INDEX_RULES, true );
	}

	public static function settings_saved( string $section ): void {
		if ( 'general' !== $section || ! Config::get( 'enabled', false ) || ! self::supported() ) {
			return;
		}
		// Parts booted now may add their public values.
		Parts::boot();
		Config::compile();
		Queue::handler( self::REBUILD_JOB, array( self::class, 'rebuild' ), 10 );
		Queue::push( self::REBUILD_JOB, 'all', array( 'type' => 'post', 'cursor' => 0 ) );
	}

	/**
	 * Queue handler: posts, then terms.
	 *
	 * @param array  $payload type, cursor.
	 * @param string $key     Key of the queue item.
	 */
	public static function rebuild( array $payload, string $key = 'all' ): void {
		$type   = (string) ( $payload['type'] ?? 'post' );
		$cursor = Index::rebuild_batch( (int) ( $payload['cursor'] ?? 0 ), 50, $type );
		if ( 0 === $cursor ) {
			if ( 'post' !== $type ) {
				// The index is complete: a sitemap built meanwhile may miss what was not in it yet.
				do_action( 'uxstudio_seo_index_rebuilt' );
				return;
			}
			$type = 'term';
		}
		Queue::push( self::REBUILD_JOB, $key, array( 'type' => $type, 'cursor' => $cursor ) );
	}
}
