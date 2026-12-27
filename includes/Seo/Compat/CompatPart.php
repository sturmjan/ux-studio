<?php
/**
 * Keeps content and code of Rank Math / Yoast working after they are gone.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Compat\Foreign\Registry;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Part;

defined( 'ABSPATH' ) || exit;

/**
 * Does nothing while the old plugin is active. What is registered follows the scan stored by the migration; without
 * one both plugins are covered (hooks only, no queries).
 */
final class CompatPart implements Part {

	/** Theme support that switches breadcrumbs on in the old plugins. */
	private const THEME_SUPPORT = array(
		VariableConverter::RANK_MATH => 'rank-math-breadcrumbs',
		VariableConverter::YOAST     => 'yoast-seo-breadcrumbs',
	);

	/** Does the theme ask for the breadcrumbs of this plugin? */
	public static function theme_breadcrumbs( string $origin ): bool {
		return isset( self::THEME_SUPPORT[ $origin ] ) && function_exists( 'current_theme_supports' ) && current_theme_supports( self::THEME_SUPPORT[ $origin ] );
	}

	public static function boot(): void {
		if ( '' !== Coexist::other_plugin() ) {
			return;
		}
		// Not earlier: a function declared in the admin would make activating the old plugin again a fatal error.
		add_action( 'template_redirect', array( self::class, 'front' ), 1 );
		add_action( 'wp', array( Filters::class, 'bridge' ) );
		add_action( 'template_redirect', array( SitemapRedirects::class, 'maybe' ), 20 );
		add_filter( 'uxstudio_seo_schema_graph', array( Blocks::class, 'schema_graph' ), 20, 2 );
		add_action( 'rest_api_init', array( BlockConverter::class, 'register_routes' ) );
		if ( Config::enabled() ) {
			add_action( 'admin_init', array( SwitchState::class, 'apply_deferred' ) );
		}
	}

	/** Declare the stand-ins when a public page is being rendered, never anywhere a plugin can be activated. */
	public static function front(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		// The old plugin may have been loaded after the parts were booted.
		if ( '' !== Coexist::other_plugin() ) {
			return;
		}
		self::register();
	}

	/** Plugins to stand in for. */
	public static function origins(): array {
		$usage = array();
		// Autoloaded: looking into the loaded options never costs a query.
		if ( isset( wp_load_alloptions()[ Usage::OPTION ] ) ) {
			$usage = (array) get_option( Usage::OPTION, array() );
		}
		$origin = (string) ( $usage['origin'] ?? '' );
		if ( '' === $origin ) {
			return array( VariableConverter::RANK_MATH, VariableConverter::YOAST );
		}
		// A theme may still call the functions of the other plugin, which it declared support for.
		return array_values( array_unique( array_merge( array( $origin ), array_filter( array_keys( self::THEME_SUPPORT ), array( self::class, 'theme_breadcrumbs' ) ) ) ) );
	}

	/** Blocks, shortcodes and template functions. */
	public static function register(): void {
		$origins = self::origins();
		Blocks::register( $origins );
		Shortcodes::register( $origins );
		require_once __DIR__ . '/TemplateFunctions.php';
		uxstudio_seo_compat_functions( $origins );
		foreach ( $origins as $origin ) {
			$foreign = Registry::get( $origin );
			if ( $foreign ) {
				$foreign::register();
			}
		}
	}
}
