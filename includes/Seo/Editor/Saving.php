<?php
/**
 * Saving the values of the panel.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * The panel only ever sends a patch of what the user changed, so two people editing different fields do not
 * overwrite each other. Block editor: REST field `uxstudio_seo` saved together with the post (autosaves do not
 * process additional fields). Classic editor, terms and users: a hidden JSON field with its own nonce.
 */
final class Saving {

	public const REST_FIELD = 'uxstudio_seo';
	public const INPUT      = 'uxstudio_seo_patch';
	public const OBJECT     = 'uxstudio_seo_object';
	public const NONCE      = 'uxstudio_seo_nonce';
	public const ACTION     = 'uxstudio_seo_save';

	public static function register(): void {
		add_action( 'save_post', array( self::class, 'save_post' ), 10, 1 );
		add_action( 'edited_term', array( self::class, 'save_term' ), 10, 1 );
		add_action( 'personal_options_update', array( self::class, 'save_user' ) );
		add_action( 'edit_user_profile_update', array( self::class, 'save_user' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'lock_modified' ), 99, 2 );
	}

	public static function register_rest_field(): void {
		register_rest_field(
			Objects::post_types(),
			self::REST_FIELD,
			array(
				// The values are read at page load; the field only carries changes back.
				'get_callback'    => static fn () => new \stdClass(),
				'update_callback' => array( self::class, 'update_rest_field' ),
				'schema'          => array(
					'type'                 => 'object',
					'context'              => array( 'edit' ),
					'additionalProperties' => true,
				),
			)
		);
	}

	/**
	 * @param mixed    $value Patch.
	 * @param \WP_Post $post  Saved post.
	 */
	public static function update_rest_field( $value, $post ): bool {
		if ( is_array( $value ) && $value && current_user_can( 'edit_post', $post->ID ) ) {
			self::apply( 'post', (int) $post->ID, $value );
		}
		return true;
	}

	/**
	 * Write a patch of the panel. The caller has already checked the right to edit the object.
	 *
	 * @param string $type  post|term|user.
	 * @param int    $id    Object id.
	 * @param array  $patch Patch; `_source` says who wrote the texts (manual|ai|rule).
	 * @return bool Something was written.
	 */
	public static function apply( string $type, int $id, array $patch ): bool {
		$source = (string) ( $patch['_source'] ?? 'manual' );
		$patch  = Access::filter_patch( $patch );
		if ( ! $patch ) {
			return false;
		}
		Meta::update( $type, $id, $patch, in_array( $source, array( 'manual', 'ai', 'rule' ), true ) ? $source : 'manual' );
		return true;
	}

	/** Role limits also apply to POST seo/meta. */
	public static function filter_rest_patch( $patch ): array {
		return Access::filter_patch( (array) $patch );
	}

	/** The patch of the submitted form when it belongs to this object and the nonce is good. */
	private static function submitted( int $id ): ?array {
		if ( ! isset( $_POST[ self::INPUT ], $_POST[ self::NONCE ], $_POST[ self::OBJECT ] ) || (int) $_POST[ self::OBJECT ] !== $id ) {
			return null;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::ACTION ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, every value is sanitised in Meta.
		$patch = json_decode( (string) wp_unslash( $_POST[ self::INPUT ] ), true );
		return is_array( $patch ) && $patch ? $patch : null;
	}

	public static function save_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$patch = self::submitted( $post_id );
		if ( null !== $patch && current_user_can( 'edit_post', $post_id ) ) {
			self::apply( 'post', $post_id, $patch );
		}
	}

	public static function save_term( $term_id ): void {
		$patch = self::submitted( (int) $term_id );
		if ( null !== $patch && current_user_can( 'edit_term', (int) $term_id ) ) {
			self::apply( 'term', (int) $term_id, $patch );
		}
	}

	public static function save_user( $user_id ): void {
		$patch = self::submitted( (int) $user_id );
		if ( null !== $patch && current_user_can( 'edit_user', (int) $user_id ) ) {
			self::apply( 'user', (int) $user_id, $patch );
		}
	}

	/** Keep the modification date of a post whose date is locked. */
	public static function lock_modified( $data, $postarr ) {
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( $id <= 0 || 'revision' === ( $data['post_type'] ?? '' ) || empty( Meta::get( 'post', $id )['lock_modified'] ) ) {
			return $data;
		}
		$post = get_post( $id );
		if ( $post && 'publish' === $post->post_status && '0000-00-00 00:00:00' !== $post->post_modified_gmt ) {
			$data['post_modified']     = $post->post_modified;
			$data['post_modified_gmt'] = $post->post_modified_gmt;
		}
		return $data;
	}
}
