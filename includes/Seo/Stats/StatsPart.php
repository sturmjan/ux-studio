<?php
/**
 * The statistics part: Google data, PageSpeed, reports and the site analyzer. Nothing on public pages.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Seo\Part;
use UxStudio\Seo\Config;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Rest\AnalysisController;
use UxStudio\Seo\Rest\StatsController;
use UxStudio\Seo\Stats\Analysis\SiteAnalyzer;

defined( 'ABSPATH' ) || exit;

final class StatsPart implements Part {

	public const DAILY_HOOK = 'uxstudio_seo_stats_daily';

	public static function boot(): void {
		Sync::register();
		Inspect::register();
		PageSpeed::register();
		Mail::register();
		SiteAnalyzer::register();
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'settings_saved' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		// Collecting writes; the settings and reports work while SEO is off too.
		if ( Config::enabled() ) {
			add_action( 'init', array( self::class, 'schedule' ) );
			add_action( self::DAILY_HOOK, array( self::class, 'daily' ) );
		}
	}

	public static function rest(): void {
		( new StatsController() )->register_routes();
		( new AnalysisController() )->register_routes();
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + 900, 'daily', self::DAILY_HOOK );
		}
	}

	public static function daily(): void {
		Sync::collect_recent();
		Inspect::rotate();
		PageSpeed::rotate();
		Mail::schedule_if_due();
	}

	/** Switching the part off removes its cron event. */
	public static function settings_saved( string $section ): void {
		if ( 'general' === $section && ! Parts::enabled( 'stats' ) ) {
			wp_clear_scheduled_hook( self::DAILY_HOOK );
		}
	}

	public static function schema( array $fields, string $section ): array {
		if ( 'stats' !== $section ) {
			return $fields;
		}
		$field = static fn ( string $key, string $type, string $label, $default, array $extra = array() ): array => array( 'key' => $key, 'type' => $type, 'label' => $label, 'default' => $default ) + $extra;
		return array(
			$field( 'property', 'text', __( 'Search Console property', 'ux-studio' ), '' ),
			$field( 'ga4_property', 'text', __( 'Analytics 4 property ID (numbers)', 'ux-studio' ), '' ),
			$field( 'retention_days', 'number', __( 'Keep daily data for (days)', 'ux-studio' ), 480 ),
			$field( 'inspect_daily', 'number', __( 'URL Inspections per day (0 = only on demand)', 'ux-studio' ), 50 ),
			$field( 'psi_daily', 'number', __( 'Pages measured by PageSpeed per day (0 = only on demand)', 'ux-studio' ), 0 ),
			$field( 'cannibal_min', 'number', __( 'Impressions needed to report competing pages', 'ux-studio' ), 20 ),
			$field( 'tracked', 'list', __( 'Tracked keywords (one per line, up to 50)', 'ux-studio' ), array() ),
			$field(
				'report_frequency',
				'select',
				__( 'E-mail report', 'ux-studio' ),
				'off',
				array(
					'options' => array(
						'off'     => __( 'Off', 'ux-studio' ),
						'weekly'  => __( 'Weekly', 'ux-studio' ),
						'monthly' => __( 'Monthly', 'ux-studio' ),
					),
				)
			),
			$field( 'report_recipients', 'list', __( 'Report recipients (one e-mail per line)', 'ux-studio' ), array() ),
		);
	}
}
