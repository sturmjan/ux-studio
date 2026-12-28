<?php
/**
 * The organization or person the site stands for, compiled for public requests.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Local;

use UxStudio\Seo\Social\Image;

defined( 'ABSPATH' ) || exit;

/**
 * Source: the settings section `entity`. Compiled into the runtime (filter uxstudio_seo_runtime), so that the
 * schema graph and the contact shortcode need no query.
 */
final class Entity {

	/**
	 * @param array $runtime Runtime being compiled.
	 * @param array $stored  Saved settings.
	 * @return array<string, mixed>
	 */
	public static function runtime( $runtime, $stored ): array {
		$runtime = (array) $runtime;
		$entity  = (array) ( $stored['entity'] ?? array() );
		$logo    = Image::from_attachment( (int) ( $entity['logo_id'] ?? 0 ) );
		unset( $entity['logo_id'] );
		if ( $logo ) {
			$entity['logo'] = array(
				'url'    => $logo['url'],
				'width'  => $logo['width'],
				'height' => $logo['height'],
			);
		}
		foreach ( array( 'address', 'geo' ) as $group ) {
			if ( isset( $entity[ $group ] ) ) {
				$entity[ $group ] = array_filter( (array) $entity[ $group ], 'strlen' );
			}
		}
		$entity = array_filter( $entity );
		if ( $entity ) {
			$runtime['entity'] = $entity;
		}
		return $runtime;
	}
}
