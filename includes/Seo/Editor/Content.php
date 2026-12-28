<?php
/**
 * Text that belongs to a page but is not in post_content.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

defined( 'ABSPATH' ) || exit;

/** ACF text fields join the analysed content. */
final class Content {

	private const TEXT = array( 'text', 'textarea', 'wysiwyg' );

	/** HTML made of the ACF text fields of a post, '' without ACF. */
	public static function acf( int $post_id ): string {
		$html = '';
		if ( function_exists( 'get_field_objects' ) && $post_id > 0 ) {
			self::walk( (array) get_field_objects( $post_id, false ), $html, 0 );
		}
		return (string) apply_filters( 'uxstudio_seo_analysis_content', $html, $post_id );
	}

	/**
	 * @param array  $fields Field objects (with `value`, unformatted).
	 * @param string $html   Output.
	 * @param int    $depth  Nesting of groups and repeaters.
	 */
	private static function walk( array $fields, string &$html, int $depth ): void {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$value = $field['value'] ?? null;
			$type  = (string) ( $field['type'] ?? '' );
			if ( in_array( $type, self::TEXT, true ) ) {
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$html .= "\n" . ( 'wysiwyg' === $type ? $value : '<p>' . esc_html( $value ) . '</p>' );
				}
				continue;
			}
			if ( $depth < 3 && is_array( $value ) && ! empty( $field['sub_fields'] ) ) {
				// Unformatted values are keyed by the field keys; a repeater holds a list of rows.
				foreach ( 'group' === $type ? array( $value ) : $value as $row ) {
					$rows = array();
					foreach ( $field['sub_fields'] as $sub ) {
						$sub['value'] = $row[ $sub['key'] ] ?? null;
						$rows[]       = $sub;
					}
					self::walk( $rows, $html, $depth + 1 );
				}
			}
		}
	}
}
