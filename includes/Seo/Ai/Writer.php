<?php
/**
 * The only way AI changes reach the site: one value of one object.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Seo\Clean;
use UxStudio\Seo\Config;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * Values are strings (structured ones as JSON), so that "has it changed meanwhile?" is one comparison. Slugs,
 * content and statuses are not fields and can never be written.
 */
final class Writer {

	public const META_FIELDS = array( 'title', 'description', 'keywords', 'og_title', 'og_description', 'og_image', 'schema' );

	/** May the current user change this object? */
	public static function can( string $type, int $id ): bool {
		if ( 'settings' === $type ) {
			return current_user_can( 'manage_options' );
		}
		$cap = array(
			'post'       => 'edit_post',
			'attachment' => 'edit_post',
			'term'       => 'edit_term',
			'user'       => 'edit_user',
		)[ $type ] ?? '';
		return '' !== $cap && $id > 0 && current_user_can( $cap, $id );
	}

	public static function valid( string $type, string $field ): bool {
		if ( 'settings' === $type ) {
			return 1 === preg_match( '~^(home|search|error404|author|date|(pt|tax|archive)\.[a-z0-9_\-]+)\.(title|description|og_title|og_description)$~', $field );
		}
		if ( 'attachment' === $type ) {
			return 'alt' === $field;
		}
		return in_array( $type, Meta::TYPES, true ) && in_array( $field, self::META_FIELDS, true );
	}

	public static function read( string $type, int $id, string $field ): string {
		if ( 'settings' === $type ) {
			return (string) Config::get( 'titles.' . $field, '' );
		}
		if ( 'attachment' === $type ) {
			return (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
		}
		$meta = Meta::get( $type, $id );
		switch ( $field ) {
			case 'keywords':
				return implode( ', ', $meta['keywords'] );
			case 'og_title':
				return (string) $meta['og']['title'];
			case 'og_description':
				return (string) $meta['og']['description'];
			case 'og_image':
				$image = array_filter(
					array(
						'image_id' => (int) $meta['og']['image_id'],
						'focal'    => $meta['og']['focal'],
						'template' => (string) $meta['og']['template'],
					)
				);
				return $image ? (string) wp_json_encode( $image ) : '';
			case 'schema':
				return $meta['schema'] ? (string) wp_json_encode( $meta['schema'] ) : '';
			default:
				return (string) $meta[ $field ];
		}
	}

	/** Who wrote title/description last ('' when unknown). */
	public static function source( string $type, int $id ): string {
		return in_array( $type, Meta::TYPES, true ) ? (string) Meta::get( $type, $id )['source'] : '';
	}

	/**
	 * Written by a person, or by nobody knows whom: only title and description carry a source, any other
	 * existing value counts as hand written.
	 */
	public static function is_manual( string $type, int $id, string $field ): bool {
		if ( '' === self::read( $type, $id, $field ) ) {
			return false;
		}
		return ! in_array( $field, array( 'title', 'description' ), true ) || in_array( self::source( $type, $id ), array( '', 'manual' ), true );
	}

	/**
	 * @param string $source manual|ai|import|rule.
	 * @return string The value as stored.
	 */
	public static function write( string $type, int $id, string $field, string $value, string $source = 'ai' ): string {
		if ( ! self::valid( $type, $field ) ) {
			throw new AiError( 'invalid_field', __( 'This field cannot be changed.', 'ux-studio' ) );
		}
		if ( 'settings' === $type ) {
			$parts = explode( '.', $field );
			$key   = array_pop( $parts );
			$patch = array( $key => '' === $value ? null : $value );
			foreach ( array_reverse( $parts ) as $part ) {
				$patch = array( $part => $patch );
			}
			$saved = Config::update( 'titles', $patch );
			if ( is_wp_error( $saved ) ) {
				throw new AiError( 'invalid_settings', $saved->get_error_message() );
			}
		} elseif ( 'attachment' === $type ) {
			$value = sanitize_text_field( $value );
			if ( '' === $value ) {
				delete_post_meta( $id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $value ) );
			}
		} else {
			$value = in_array( $field, array( 'og_image', 'schema' ), true ) ? $value : Clean::template( $value, 600 );
			Meta::update( $type, $id, self::patch( $type, $id, $field, $value ), self::effective_source( $type, $id, $field, $source ) );
		}
		return self::read( $type, $id, $field );
	}

	/** One source covers title and description: writing one must not make a hand written other one "AI". */
	private static function effective_source( string $type, int $id, string $field, string $source ): string {
		if ( 'title' === $field || 'description' === $field ) {
			$other = 'title' === $field ? 'description' : 'title';
			if ( self::is_manual( $type, $id, $other ) ) {
				return 'manual';
			}
		}
		return in_array( $source, array( 'manual', 'ai', 'import', 'rule' ), true ) ? $source : 'manual';
	}

	private static function patch( string $type, int $id, string $field, string $value ): array {
		$empty = '' === $value;
		switch ( $field ) {
			case 'keywords':
				return array( 'keywords' => $empty ? null : Meta::split_keywords( $value ) );
			case 'og_title':
				return array( 'og' => array( 'title' => $empty ? null : $value ) );
			case 'og_description':
				return array( 'og' => array( 'description' => $empty ? null : $value ) );
			case 'og_image':
				$data = (array) json_decode( $value, true );
				return array(
					'og' => array(
						'image_id' => isset( $data['image_id'] ) ? (int) $data['image_id'] : null,
						'focal'    => isset( $data['focal'] ) ? (array) $data['focal'] : null,
						'template' => isset( $data['template'] ) ? (string) $data['template'] : null,
					),
				);
			case 'schema':
				$list = json_decode( $value, true );
				return array( 'schema' => $empty || ! is_array( $list ) ? null : $list );
			default:
				return array( $field => $empty ? null : $value );
		}
	}
}
