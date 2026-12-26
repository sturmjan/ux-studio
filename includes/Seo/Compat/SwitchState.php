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
		self::check( Config::update( 'general', array( 'enabled' => true, 'parts' => $parts ) ) );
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
	}

	/**
	 * Save deferred values of sections that exist by now.
	 *
	 * @return string[] Sections that still wait.
	 */
	public static function apply_deferred(): array {
		$waiting = (array) get_option( self::DEFERRED, array() );
		foreach ( $waiting as $section => $values ) {
			if ( ! Config::schema( (string) $section ) && self::knows( (string) $section ) ) {
				// The part is not booted (it is off, or the output has just been switched on): take its definition.
				$class = self::SECTIONS[ $section ];
				add_filter( 'uxstudio_seo_settings_schema', array( $class, 'schema' ), 10, 2 );
				if ( method_exists( $class, 'runtime' ) ) {
					add_filter( 'uxstudio_seo_runtime', array( $class, 'runtime' ), 10, 2 );
				}
			}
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
