<?php
/**
 * Filling missing alternative texts into the media library.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Images;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * AI proposals come from Seo\Ai\Suggester::alt_text( int $attachment_id ): string|WP_Error when that class exists.
 */
final class Bulk {

	private const AI  = 'UxStudio\\Seo\\Ai\\Suggester';
	private const PER = 30;

	public static function ai_available(): bool {
		return class_exists( self::AI ) && method_exists( self::AI, 'alt_text' );
	}

	/** Images without an alternative text, keyset paging. */
	public static function missing( int $cursor ): array {
		global $wpdb;
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_parent FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt'
				WHERE p.ID > %d AND p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND (m.meta_id IS NULL OR m.meta_value = '') GROUP BY p.ID ORDER BY p.ID LIMIT %d",
				$cursor,
				'image/%',
				self::PER
			),
			ARRAY_A
		);
		$items = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['ID'];
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$file    = (string) wp_get_attachment_url( $id );
			$items[] = array(
				'id'       => $id,
				'thumb'    => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
				'file'     => (string) preg_replace( '#^.*/#', '', $file ),
				'proposal' => self::propose( (string) $row['post_title'], $file, (int) $row['post_parent'] ),
			);
		}
		return array(
			'items'  => $items,
			'cursor' => count( $rows ) < self::PER ? 0 : (int) end( $rows )['ID'],
			'ai'     => self::ai_available(),
		);
	}

	/** A readable title of the image, else its file name, else the title of the page it was uploaded to. */
	public static function propose( string $title, string $file, int $parent ): string {
		$name = Attributes::filename_text( $file );
		foreach ( array( Attributes::filename_text( '/' . $title ), $name ) as $text ) {
			// Camera names say nothing.
			if ( '' !== $text && ! preg_match( '/^(img|dsc[nf]?|photo|image|screenshot|screen shot|whatsapp image)?[\s\d]*$/iu', $text ) ) {
				return Attributes::letter_case( $text, 'sentence' );
			}
		}
		return $parent > 0 ? trim( wp_strip_all_tags( (string) get_the_title( $parent ) ) ) : '';
	}

	/**
	 * Write texts, only where there is none.
	 *
	 * @param array $items [ {id, alt} ].
	 */
	public static function fill( array $items ): array {
		$saved = array();
		foreach ( array_slice( $items, 0, 100 ) as $item ) {
			$id  = (int) ( $item['id'] ?? 0 );
			$alt = sanitize_text_field( (string) ( $item['alt'] ?? '' ) );
			if ( $id <= 0 || '' === $alt || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			if ( '' !== trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) ) {
				continue;
			}
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( mb_substr( $alt, 0, 250 ) ) );
			$saved[] = $id;
		}
		return array( 'saved' => $saved );
	}

	public static function ai( int $id ) {
		if ( ! self::ai_available() ) {
			return new WP_Error( 'uxstudio_seo_no_ai', __( 'AI suggestions are not available.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$text = call_user_func( array( self::AI, 'alt_text' ), $id );
		return is_wp_error( $text ) ? $text : array( 'alt' => sanitize_text_field( (string) $text ) );
	}
}
