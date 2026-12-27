<?php
/**
 * Turning the SEO output on together with the deactivation of the old plugin, and back.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Bootstrap;
use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Woo\Permalinks;
use UxStudio\Seo\Woo\WooPart;

defined( 'ABSPATH' ) || exit;

/**
 * Called by the migration source through the switch step (Activatable). Settings of parts that do not exist yet
 * wait in the option `uxstudio_seo_deferred` and are saved as soon as their section is known.
 */
final class SwitchState {

	public const STATE    = 'uxstudio_seo_switch_state';
	public const DEFERRED = 'uxstudio_seo_deferred';

	/** Section => class of the part that defines it. */
	private const SECTIONS = array(
		'sitemap'     => 'UxStudio\Seo\Sitemap\SitemapPart',
		'urls'        => 'UxStudio\Seo\Urls\UrlsPart',
		'robots'      => 'UxStudio\Seo\Urls\Robots',
		'breadcrumbs' => 'UxStudio\Seo\Breadcrumbs\BreadcrumbsPart',
		'links'       => 'UxStudio\Seo\Links\LinksPart',
		'images'      => 'UxStudio\Seo\Images\ImagesPart',
		'woo'         => 'UxStudio\Seo\Woo\WooPart',
	);

	/** Can a waiting section be saved at the switch? */
	public static function knows( string $section ): bool {
		return isset( self::SECTIONS[ $section ] ) && class_exists( self::SECTIONS[ $section ] );
	}

	/**
	 * @param array<string, bool> $parts Parts the old plugin had in use.
	 */
	public static function enable( array $parts ): void {
		$stored = (array) get_option( Config::OPTION, array() );
		update_option(
			self::STATE,
			array(
				'enabled' => ! empty( $stored['enabled'] ),
				'parts'   => (array) ( $stored['parts'] ?? array() ),
			),
			false
		);
		self::apply_deferred();
		// Values saved by an earlier switch must reach the runtime even while their part is not booted.
		foreach ( array_keys( array_intersect_key( $stored, self::SECTIONS ) ) as $section ) {
			self::register_section( (string) $section );
		}
		self::check( Config::update( 'general', array( 'enabled' => true, 'parts' => $parts ) ) );
		self::addresses_changed();
		// The SEO module may not be booted in this request (it was just switched on), so the index is queued here.
		if ( class_exists( Queue::class ) && class_exists( Bootstrap::class ) && function_exists( 'wp_next_scheduled' ) ) {
			try {
				Queue::push( Bootstrap::REBUILD_JOB, 'all', array( 'type' => 'post', 'cursor' => 0 ) );
			} catch ( \Throwable $e ) {
				unset( $e ); // The index is rebuilt at the next settings save.
			}
		}
	}

	/** Back to how it was before enable(). */
	public static function disable(): void {
		$state = get_option( self::STATE, null );
		if ( ! is_array( $state ) ) {
			return;
		}
		self::check( Config::update( 'general', array( 'enabled' => null, 'parts' => null ) ) );
		$back = array( 'enabled' => (bool) $state['enabled'] );
		if ( $state['parts'] ) {
			$back['parts'] = $state['parts'];
		}
		self::check( Config::update( 'general', $back ) );
		delete_option( self::STATE );
		self::addresses_changed();
	}

	/**
	 * Category and shop bases come and go with the switch, so WordPress has to write its rewrite rules again. Once
	 * more at the end of the request: the old plugin flushes them while it is being (de)activated.
	 */
	private static function addresses_changed(): void {
		if ( Config::enabled() && class_exists( WooPart::class ) && WooPart::active() && ( WooPart::option( 'remove_product_base' ) || WooPart::option( 'remove_category_base' ) ) ) {
			// Also notes which addresses would hide each other.
			Permalinks::settings_saved( 'woo' );
		}
		self::flush_rules();
		add_action( 'shutdown', array( self::class, 'flush_rules' ) );
	}

	public static function flush_rules(): void {
		delete_option( 'rewrite_rules' );
	}

	/** Fields of a section whose part is not booted, without registering it. */
	public static function definition( string $section ): array {
		$callback = self::knows( $section ) ? self::schema_callback( self::SECTIONS[ $section ] ) : null;
		return $callback ? (array) $callback( array(), $section ) : array();
	}

	private static function schema_callback( string $class ): callable {
		return array( $class, method_exists( $class, 'schema' ) ? 'schema' : 'settings_schema' );
	}

	/** Take the definition of a section whose part is not booted (it is off, or the output has just been switched on). */
	private static function register_section( string $section ): void {
		if ( Config::schema( $section ) || ! self::knows( $section ) ) {
			return;
		}
		$class = self::SECTIONS[ $section ];
		add_filter( 'uxstudio_seo_settings_schema', self::schema_callback( $class ), 10, 2 );
		if ( method_exists( $class, 'runtime' ) ) {
			add_filter( 'uxstudio_seo_runtime', array( $class, 'runtime' ), 10, 2 );
		}
	}

	/**
	 * Save deferred values of sections that exist by now.
	 *
	 * @return string[] Sections that still wait.
	 */
	public static function apply_deferred(): array {
		$waiting = (array) get_option( self::DEFERRED, array() );
		foreach ( $waiting as $section => $values ) {
			self::register_section( (string) $section );
			if ( ! Config::schema( (string) $section ) ) {
				continue;
			}
			$saved = Config::update( (string) $section, (array) $values );
			if ( ! ( $saved instanceof \WP_Error ) ) {
				unset( $waiting[ $section ] );
			}
		}
		if ( $waiting ) {
			update_option( self::DEFERRED, $waiting, false );
		} else {
			delete_option( self::DEFERRED );
		}
		return array_map( 'strval', array_keys( $waiting ) );
	}

	/**
	 * @param mixed $result Result of Config::update().
	 */
	private static function check( $result ): void {
		if ( $result instanceof \WP_Error ) {
			throw new \RuntimeException( $result->get_error_message() );
		}
	}
}
