<?php
/**
 * Keeps content and code of Rank Math / Yoast working after they are gone.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Part;

defined( 'ABSPATH' ) || exit;

/**
 * Does nothing while the old plugin is active. What is registered follows the scan stored by the migration; without
 * one both plugins are covered (hooks only, no queries).
 */
final class CompatPart implements Part {

	public static function boot(): void {
		if ( '' !== Coexist::other_plugin() ) {
			return;
		}
		add_action( 'init', array( self::class, 'register' ), 20 );
		add_action( 'wp', array( Filters::class, 'bridge' ) );
		add_action( 'template_redirect', array( SitemapRedirects::class, 'maybe' ), 20 );
		add_filter( 'uxstudio_seo_schema_graph', array( Blocks::class, 'schema_graph' ), 20, 2 );
		add_action( 'rest_api_init', array( BlockConverter::class, 'register_routes' ) );
		add_action( 'admin_init', array( SwitchState::class, 'apply_deferred' ) );
	}

	/** Plugins to stand in for. */
	public static function origins(): array {
		$usage = array();
		// Autoloaded: looking into the loaded options never costs a query.
		if ( isset( wp_load_alloptions()[ Usage::OPTION ] ) ) {
			$usage = (array) get_option( Usage::OPTION, array() );
		}
		$origin = (string) ( $usage['origin'] ?? '' );
		return '' !== $origin ? array( $origin ) : array( VariableConverter::RANK_MATH, VariableConverter::YOAST );
	}

	/** Blocks, shortcodes and template functions. */
	public static function register(): void {
		$origins = self::origins();
		Blocks::register( $origins );
		Shortcodes::register( $origins );
		require_once __DIR__ . '/TemplateFunctions.php';
		uxstudio_seo_compat_functions( $origins );
	}
}
