<?php
/**
 * Settings of the sharing tools (part of the "social" section).
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

defined( 'ABSPATH' ) || exit;

/**
 * The Facebook app secret is not here: it is stored encrypted by the REST route seo/social/keys.
 */
final class SharingSettings {

	/**
	 * Filter uxstudio_seo_settings_schema.
	 *
	 * @param array  $fields  Fields.
	 * @param string $section Section id.
	 */
	public static function schema( $fields, $section ): array {
		$fields = (array) $fields;
		if ( 'social' !== $section ) {
			return $fields;
		}
		$f = static fn ( string $key, string $type, string $label, $default, array $extra = array() ): array => array(
			'key'     => $key,
			'type'    => $type,
			'label'   => $label,
			'default' => $default,
		) + $extra;

		$layouts   = array(
			'photo' => __( 'Photo with title', 'ux-studio' ),
			'strip' => __( 'Photo with a logo band', 'ux-studio' ),
			'split' => __( 'Colour panel beside the photo', 'ux-studio' ),
			'plain' => __( 'Title on a colour', 'ux-studio' ),
		);
		$positions = array(
			'top-left'     => __( 'Top left', 'ux-studio' ),
			'top-right'    => __( 'Top right', 'ux-studio' ),
			'center'       => __( 'Centre', 'ux-studio' ),
			'bottom-left'  => __( 'Bottom left', 'ux-studio' ),
			'bottom-right' => __( 'Bottom right', 'ux-studio' ),
		);

		$fields[] = $f( 'refresh_enabled', 'toggle', __( 'Refresh previews and search engines after a change', 'ux-studio' ), true );
		$fields[] = $f( 'refresh_indexnow', 'toggle', __( 'Send changed pages to IndexNow', 'ux-studio' ), true );
		$fields[] = $f( 'square', 'toggle', __( 'Make a square variant too', 'ux-studio' ), false );
		$fields[] = array(
			'key'    => 'template',
			'type'   => 'group',
			'label'  => __( 'Image template', 'ux-studio' ),
			'fields' => array(
				$f( 'enabled', 'toggle', __( 'Draw an image for pages that have none', 'ux-studio' ), false ),
				$f( 'layout', 'select', __( 'Layout', 'ux-studio' ), 'photo', array( 'options' => $layouts ) ),
				$f( 'bg', 'color', __( 'Background colour', 'ux-studio' ), Template::DEFAULTS['bg'] ),
				$f( 'fg', 'color', __( 'Text colour', 'ux-studio' ), Template::DEFAULTS['fg'] ),
				$f( 'accent', 'color', __( 'Accent colour', 'ux-studio' ), Template::DEFAULTS['accent'] ),
				$f( 'overlay', 'number', __( 'Darkening of the photo (%)', 'ux-studio' ), 55 ),
				$f( 'show_site', 'toggle', __( 'Show the site name', 'ux-studio' ), true ),
				$f( 'site_name', 'text', __( 'Site name in the image', 'ux-studio' ), '' ),
				$f( 'logo_id', 'media', __( 'Logo', 'ux-studio' ), 0 ),
				$f( 'font_id', 'media', __( 'Font file (TTF or OTF)', 'ux-studio' ), 0 ),
				$f( 'play_icon', 'toggle', __( 'Play icon', 'ux-studio' ), false ),
				$f( 'play_position', 'select', __( 'Play icon position', 'ux-studio' ), 'center', array( 'options' => $positions ) ),
				$f( 'watermark_id', 'media', __( 'Watermark', 'ux-studio' ), 0 ),
				$f( 'watermark_position', 'select', __( 'Watermark position', 'ux-studio' ), 'top-right', array( 'options' => $positions ) ),
				$f( 'watermark_scale', 'number', __( 'Watermark width (% of the image)', 'ux-studio' ), 18 ),
			),
		);
		return $fields;
	}
}
