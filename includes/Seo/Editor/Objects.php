<?php
/**
 * On which content the panel, columns and bulk editor work.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

final class Objects {

	/** Public types that have no page a search engine would show. */
	private const SKIP_TYPES = array( 'attachment', 'elementor_library', 'e-landing-page-hidden' );

	/** @return array<string, string> Public post types, name => label. */
	public static function all_post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( ! in_array( $type->name, self::SKIP_TYPES, true ) ) {
				$out[ $type->name ] = (string) $type->labels->name;
			}
		}
		return $out;
	}

	/** @return array<string, string> Public taxonomies, name => label. */
	public static function all_taxonomies(): array {
		$out = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( 'post_format' !== $taxonomy->name ) {
				$out[ $taxonomy->name ] = (string) $taxonomy->labels->name;
			}
		}
		return $out;
	}

	/** @return string[] Post types switched on. */
	public static function post_types(): array {
		$off = (array) Config::get( 'editor.off_post_types', array() );
		return array_values( (array) apply_filters( 'uxstudio_seo_editor_post_types', array_values( array_diff( array_keys( self::all_post_types() ), $off ) ) ) );
	}

	/** @return string[] Taxonomies switched on. */
	public static function taxonomies(): array {
		$off = (array) Config::get( 'editor.off_taxonomies', array() );
		return array_values( (array) apply_filters( 'uxstudio_seo_editor_taxonomies', array_values( array_diff( array_keys( self::all_taxonomies() ), $off ) ) ) );
	}
}
