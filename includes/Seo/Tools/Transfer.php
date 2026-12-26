<?php
/**
 * Export and import of all SEO settings (JSON). Never secrets.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Tools;

use UxStudio\Seo\Config;
use UxStudio\Seo\Links\KeywordMap;
use UxStudio\Seo\Parts;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Transfer {

	public const FORMAT = 'uxstudio-seo-settings';

	private const SECRET = '/secret|token|password|api_?key|private/i';

	/** Drop anything that looks like a credential, at any depth. */
	public static function strip_secrets( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && preg_match( self::SECRET, $key ) ) {
				unset( $data[ $key ] );
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::strip_secrets( $value );
			}
		}
		return $data;
	}

	/** @return string[] Keys of the general section as they sit at the top of the option. */
	private static function general_keys(): array {
		return array_column( Config::schema( 'general' ), 'key' );
	}

	public static function export(): array {
		$stored  = self::strip_secrets( (array) get_option( Config::OPTION, array() ) );
		$general = array_intersect_key( $stored, array_flip( self::general_keys() ) );
		return array(
			'format'   => self::FORMAT,
			'version'  => 1,
			'sections' => array( 'general' => $general ) + array_filter( array_diff_key( $stored, $general ), 'is_array' ),
			'keywords' => class_exists( KeywordMap::class ) ? KeywordMap::rows() : array(),
		);
	}

	/**
	 * Every section of the file replaces the saved one; sections of switched-off parts are reported and left alone.
	 *
	 * @return array{applied:string[],skipped:string[]}|WP_Error
	 */
	public static function import( $data, bool $dry_run = false ) {
		if ( is_string( $data ) ) {
			$data = strlen( $data ) > 512 * KB_IN_BYTES ? null : json_decode( $data, true );
		}
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) || 1 !== (int) ( $data['version'] ?? 0 ) || ! is_array( $data['sections'] ?? null ) ) {
			return new WP_Error( 'uxstudio_seo_bad_file', __( 'This is not a UX1 Studio SEO settings file.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$sections = self::strip_secrets( $data['sections'] );
		if ( isset( $sections['general'] ) ) {
			$sections = array( 'general' => $sections['general'] ) + $sections;
		}
		$applied = array();
		$skipped = array();
		$backup  = get_option( Config::OPTION, array() );
		foreach ( $sections as $section => $values ) {
			$section = (string) $section;
			$schema  = preg_match( '/^[a-z0-9_\-]+$/', $section ) ? Config::schema( $section ) : array();
			if ( ! $schema || ! is_array( $values ) ) {
				$skipped[] = $section;
				continue;
			}
			$applied[] = $section;
			if ( $dry_run ) {
				continue;
			}
			$stored = (array) get_option( Config::OPTION, array() );
			if ( 'general' === $section ) {
				$stored = array_diff_key( $stored, array_flip( self::general_keys() ) );
			} else {
				unset( $stored[ $section ] );
			}
			update_option( Config::OPTION, $stored, false );
			$result = Config::update( $section, $values );
			if ( is_wp_error( $result ) ) {
				update_option( Config::OPTION, $backup, false );
				Config::compile();
				return $result;
			}
			if ( 'general' === $section ) {
				// Parts switched on by the file bring their sections.
				Parts::boot();
			}
		}
		if ( ! $dry_run && is_array( $data['keywords'] ?? null ) && class_exists( KeywordMap::class ) ) {
			KeywordMap::save( $data['keywords'] );
		}
		return array( 'applied' => $applied, 'skipped' => $skipped );
	}
}
