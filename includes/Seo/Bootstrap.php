<?php
/**
 * Entry point of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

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

	private static bool $booted = false;

	/**
	 * @param Settings $module_settings Settings of the owning module (unused: SEO has its own option).
	 */
	public static function boot( Settings $module_settings ): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Meta::init();
		Queue::init();
		add_action( 'rest_api_init', array( self::class, 'rest' ), 1 );
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'settings_saved' ) );

		if ( Config::enabled() ) {
			Index::init();
			Queue::handler( self::REBUILD_JOB, array( self::class, 'rebuild' ), 10 );
			add_action( 'init', array( self::class, 'boot_parts' ), 5 );
		}
	}

	/** Public requests get only front parts, and none while another SEO plugin is active. */
	public static function boot_parts(): void {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			Parts::boot();
		} elseif ( Coexist::output_allowed() ) {
			Parts::boot( true );
		}
	}

	/** REST routes. Parts are booted for the admin screen even while the master switch is off. */
	public static function rest(): void {
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin() ) {
			Parts::boot();
		}
		( new CoreController() )->register_routes();
		( new Rest\ChoicesController() )->register_routes();
	}

	public static function settings_saved( string $section ): void {
		if ( 'general' !== $section || ! Config::get( 'enabled', false ) ) {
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
	 * @param array $payload type, cursor.
	 */
	public static function rebuild( array $payload ): void {
		$type   = (string) ( $payload['type'] ?? 'post' );
		$cursor = Index::rebuild_batch( (int) ( $payload['cursor'] ?? 0 ), 50, $type );
		if ( 0 === $cursor ) {
			if ( 'post' !== $type ) {
				return;
			}
			$type = 'term';
		}
		Queue::push( self::REBUILD_JOB, 'all', array( 'type' => $type, 'cursor' => $cursor ) );
	}
}
