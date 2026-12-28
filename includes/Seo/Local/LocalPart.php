<?php
/**
 * Local SEO: business type, the contact shortcode, branches.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Local;

use UxStudio\Seo\Config;
use UxStudio\Seo\Part;
use UxStudio\Seo\Schema\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * [uxstudio_contact show="name,address,phone,email,profiles"]
 *
 * Plain markup without CSS; the opening hours come from the Opening Hours module ([opening_hours]).
 */
final class LocalPart implements Part {

	private const FIELDS = array( 'name', 'address', 'phone', 'email', 'url', 'profiles' );

	public static function boot(): void {
		add_filter( 'uxstudio_seo_runtime', array( Entity::class, 'runtime' ), 10, 2 );
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'settings_schema' ), 10, 2 );
		add_shortcode( 'uxstudio_contact', array( self::class, 'contact' ) );
		Branches::boot();
		BranchViews::boot();
		Geo::boot();
	}

	/**
	 * The free text "business type" becomes a list of the known types.
	 *
	 * @param array  $fields  Schema fields.
	 * @param string $section Section id.
	 * @return array
	 */
	public static function settings_schema( $fields, $section ): array {
		$fields = (array) $fields;
		if ( 'local' === $section ) {
			return self::local_schema();
		}
		if ( 'entity' !== $section ) {
			return $fields;
		}
		$options = array( '' => __( 'Not a local business', 'ux-studio' ) );
		foreach ( array_merge( Registry::LOCAL_TYPES, array( 'Restaurant' ) ) as $type ) {
			$options[ $type ] = 'Restaurant' === $type ? __( 'Restaurant', 'ux-studio' ) : Registry::local_label( $type );
		}
		foreach ( $fields as $i => $field ) {
			if ( 'business_type' === ( $field['key'] ?? '' ) ) {
				$fields[ $i ]['type']    = 'select';
				$fields[ $i ]['options'] = $options;
			}
		}
		return $fields;
	}

	/** Settings of the branches. */
	private static function local_schema(): array {
		return array(
			array(
				'key'     => 'map_provider',
				'type'    => 'select',
				'label'   => __( 'Map service', 'ux-studio' ),
				'default' => 'osm',
				'options' => array(
					'osm'    => 'OpenStreetMap',
					'google' => 'Google Maps',
					'mapy'   => __( 'Mapy.com (link only)', 'ux-studio' ),
					'link'   => __( 'Link only, no embedded map', 'ux-studio' ),
				),
			),
			array(
				'key'     => 'geocoder',
				'type'    => 'select',
				'label'   => __( 'Search by a typed place', 'ux-studio' ),
				'default' => 'off',
				'options' => array(
					'off'       => __( 'Match the text against the addresses of the branches', 'ux-studio' ),
					'nominatim' => __( 'Look the place up in OpenStreetMap (sends the typed text there)', 'ux-studio' ),
				),
			),
			array(
				'key'     => 'schema_home',
				'type'    => 'toggle',
				'label'   => __( 'Describe all branches on the home page', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'kml',
				'type'    => 'toggle',
				'label'   => __( 'Publish locations.kml and a geo sitemap', 'ux-studio' ),
				'default' => true,
			),
		);
	}

	/**
	 * @param array|string $atts Shortcode attributes.
	 */
	public static function contact( $atts ): string {
		$atts   = shortcode_atts( array( 'show' => 'name,address,phone,email' ), (array) $atts, 'uxstudio_contact' );
		$show   = array_intersect( array_map( 'trim', explode( ',', (string) $atts['show'] ) ), self::FIELDS );
		$entity = (array) Config::runtime( 'entity', array() );
		$lines  = array();

		foreach ( $show as $field ) {
			switch ( $field ) {
				case 'name':
					if ( ! empty( $entity['name'] ) ) {
						$lines[] = '<strong class="uxs-contact__name">' . esc_html( $entity['name'] ) . '</strong>';
					}
					break;
				case 'address':
					$a    = (array) ( $entity['address'] ?? array() );
					$town = trim( ( $a['zip'] ?? '' ) . ' ' . ( $a['city'] ?? '' ) );
					$full = implode( ', ', array_filter( array( $a['street'] ?? '', $town, $a['region'] ?? '', $a['country'] ?? '' ), 'strlen' ) );
					if ( '' !== $full ) {
						$lines[] = '<span class="uxs-contact__address">' . esc_html( $full ) . '</span>';
					}
					break;
				case 'phone':
					if ( ! empty( $entity['phone'] ) ) {
						$lines[] = '<a class="uxs-contact__phone" href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', (string) $entity['phone'] ) ) . '">' . esc_html( $entity['phone'] ) . '</a>';
					}
					break;
				case 'email':
					if ( ! empty( $entity['email'] ) && is_email( $entity['email'] ) ) {
						$email   = antispambot( (string) $entity['email'] );
						$lines[] = '<a class="uxs-contact__email" href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';
					}
					break;
				case 'url':
					if ( ! empty( $entity['url'] ) ) {
						$lines[] = '<a class="uxs-contact__url" href="' . esc_url( $entity['url'] ) . '">' . esc_html( $entity['url'] ) . '</a>';
					}
					break;
				case 'profiles':
					foreach ( (array) ( $entity['profiles'] ?? array() ) as $profile ) {
						$lines[] = '<a class="uxs-contact__profile" href="' . esc_url( $profile ) . '" rel="me noopener">' . esc_html( (string) preg_replace( '#^https?://(www\.)?#', '', $profile ) ) . '</a>';
					}
					break;
			}
		}
		return $lines ? '<address class="uxs-contact">' . implode( '<br />', $lines ) . '</address>' : '';
	}
}
