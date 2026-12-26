<?php
/**
 * Schema templates with display conditions.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Seo\Clean;
use UxStudio\Seo\Context;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Templates live in the option `uxstudio_seo_schema_templates` (not autoloaded). On every save the enabled ones are
 * compiled into the small autoloaded option `uxstudio_seo_schema_compiled`, so a page view decides which apply
 * without a single query.
 *
 * A rule is `{ type, value }`: all, singular, post_type (post type), post (id), taxonomy (taxonomy: its archives
 * and content that has a term of it), term (id: its archive and content that has it), archive (post type, '' for
 * any listing), home. A template applies when some include rule matches and no exclude rule does.
 */
final class Templates {

	public const OPTION   = 'uxstudio_seo_schema_templates';
	public const COMPILED = 'uxstudio_seo_schema_compiled';
	public const LIMIT    = 4096;

	public const RULES = array( 'all', 'singular', 'post_type', 'post', 'taxonomy', 'term', 'archive', 'home' );

	/** @return array<int, array<string, mixed>> */
	public static function all(): array {
		return array_values( (array) get_option( self::OPTION, array() ) );
	}

	/**
	 * Create or change a template.
	 *
	 * @param array $input { id?, name, type, data, enabled, include, exclude }.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save( array $input ) {
		$type = Builder::type_name( (string) ( $input['type'] ?? '' ) );
		if ( '' === $type ) {
			return new WP_Error( 'uxstudio_seo_schema_type', __( 'Choose a type.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$templates = self::all();
		$id        = sanitize_key( (string) ( $input['id'] ?? '' ) );
		if ( '' === $id ) {
			$id = 't' . substr( md5( uniqid( '', true ) ), 0, 10 );
		}
		$item = array(
			'id'      => $id,
			'name'    => mb_substr( sanitize_text_field( (string) ( $input['name'] ?? '' ) ), 0, 100 ),
			'type'    => $type,
			'data'    => Clean::deep( (array) ( $input['data'] ?? array() ) ),
			'enabled' => ! isset( $input['enabled'] ) || filter_var( $input['enabled'], FILTER_VALIDATE_BOOLEAN ),
			'include' => self::rules( $input['include'] ?? array() ),
			'exclude' => self::rules( $input['exclude'] ?? array() ),
		);
		$found = false;
		foreach ( $templates as $i => $existing ) {
			if ( ( $existing['id'] ?? '' ) === $id ) {
				$templates[ $i ] = $item;
				$found           = true;
			}
		}
		if ( ! $found ) {
			$templates[] = $item;
		}
		$result = self::store( $templates );
		return is_wp_error( $result ) ? $result : $item;
	}

	public static function delete( string $id ): bool {
		$templates = self::all();
		$left      = array_values( array_filter( $templates, static fn ( array $t ): bool => ( $t['id'] ?? '' ) !== $id ) );
		if ( count( $left ) === count( $templates ) ) {
			return false;
		}
		self::store( $left );
		return true;
	}

	/**
	 * @return true|WP_Error
	 */
	private static function store( array $templates ) {
		$compiled = self::compile( $templates );
		if ( strlen( (string) maybe_serialize( $compiled ) ) > self::LIMIT ) {
			return new WP_Error( 'uxstudio_seo_too_large', __( 'The schema templates are too long to be saved. Shorten or remove some of them.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		update_option( self::OPTION, $templates, false );
		$option             = (array) get_option( self::COMPILED, array() );
		$option['templates'] = $compiled;
		update_option( self::COMPILED, $option, true );
		return true;
	}

	/** @return array<int, array<string, mixed>> Only what a public request needs. */
	public static function compile( array $templates ): array {
		$out = array();
		foreach ( $templates as $template ) {
			if ( empty( $template['enabled'] ) || empty( $template['include'] ) ) {
				continue;
			}
			$out[] = array(
				'id'      => $template['id'],
				'type'    => $template['type'],
				'data'    => $template['data'],
				'include' => $template['include'],
				'exclude' => $template['exclude'],
			);
		}
		return $out;
	}

	/**
	 * A part of the compiled option, read only when it is autoloaded (never a query).
	 *
	 * @param string $key templates|navigation.
	 * @return array
	 */
	public static function compiled( string $key ): array {
		if ( ! has_filter( 'pre_option_' . self::COMPILED ) && ! isset( wp_load_alloptions()[ self::COMPILED ] ) ) {
			return array();
		}
		return (array) ( ( (array) get_option( self::COMPILED, array() ) )[ $key ] ?? array() );
	}

	/**
	 * Templates that apply to a page.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function matching( Context $context ): array {
		return array_values( array_filter( self::compiled( 'templates' ), static fn ( array $t ): bool => self::matches( $t, $context ) ) );
	}

	public static function matches( array $template, Context $context ): bool {
		foreach ( (array) ( $template['exclude'] ?? array() ) as $rule ) {
			if ( self::rule( $rule, $context ) ) {
				return false;
			}
		}
		foreach ( (array) ( $template['include'] ?? array() ) as $rule ) {
			if ( self::rule( $rule, $context ) ) {
				return true;
			}
		}
		return false;
	}

	private static function rule( array $rule, Context $c ): bool {
		$value = (string) ( $rule['value'] ?? '' );
		$post  = $c->object instanceof \WP_Post ? $c->object : null;
		switch ( $rule['type'] ?? '' ) {
			case 'all':
				return true;
			case 'singular':
				return null !== $post && empty( $c->extra['posts_page'] );
			case 'post_type':
				return null !== $post && empty( $c->extra['posts_page'] ) && $post->post_type === $value;
			case 'post':
				return null !== $post && (int) $value === (int) $post->ID;
			case 'taxonomy':
				if ( 'term' === $c->kind ) {
					return $c->subtype === $value;
				}
				// Terms of the queried post are already in the object cache.
				return (bool) self::terms_of( $post, $value );
			case 'term':
				if ( 'term' === $c->kind ) {
					return (int) $value === $c->id;
				}
				if ( ! $post ) {
					return false;
				}
				foreach ( self::terms_of( $post, (string) ( $rule['taxonomy'] ?? 'category' ) ) as $term ) {
					if ( $term instanceof \WP_Term && (int) $term->term_id === (int) $value ) {
						return true;
					}
				}
				return false;
			case 'archive':
				if ( '' === $value ) {
					return $c->is_listing();
				}
				return 'archive' === $c->kind && $c->subtype === $value;
			case 'home':
				return 'home' === $c->kind;
			default:
				return false;
		}
	}

	/**
	 * Terms of the queried post: already in the object cache for the taxonomies of its type.
	 *
	 * @return array<int, \WP_Term>
	 */
	private static function terms_of( ?\WP_Post $post, string $taxonomy ): array {
		if ( ! $post || ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
			return array();
		}
		$terms = get_the_terms( $post, $taxonomy );
		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * @param mixed $input Raw rules.
	 * @return array<int, array{type:string,value:string,taxonomy?:string}>
	 */
	private static function rules( $input ): array {
		$out = array();
		foreach ( array_slice( (array) $input, 0, 30 ) as $rule ) {
			if ( ! is_array( $rule ) || ! in_array( $rule['type'] ?? '', self::RULES, true ) ) {
				continue;
			}
			$clean = array(
				'type'  => (string) $rule['type'],
				'value' => sanitize_key( (string) ( $rule['value'] ?? '' ) ),
			);
			if ( in_array( $clean['type'], array( 'post_type', 'post', 'taxonomy', 'term' ), true ) && '' === $clean['value'] ) {
				continue;
			}
			if ( 'term' === $clean['type'] ) {
				$term              = get_term( (int) $clean['value'] );
				$clean['taxonomy'] = $term instanceof \WP_Term ? $term->taxonomy : sanitize_key( (string) ( $rule['taxonomy'] ?? 'category' ) );
			}
			$out[] = $clean;
		}
		return $out;
	}
}
