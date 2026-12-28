<?php
/**
 * Small per-page records of the sharing tools.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * A page is named by a reference: post:12, term:3, user:4, home:0 or archive:<post type>. Records of posts, terms
 * and users are meta rows (primed by WordPress, so reading costs no query); the homepage without a page and the
 * archives have no object and live in one option.
 */
final class Store {

	public const IMAGE  = '_uxstudio_seo_og_file';
	public const STATUS = '_uxstudio_seo_social';

	/** Reference of a page, '' for pages that are not tracked (search, 404, dates). */
	public static function ref( Context $context ): string {
		$type = $context->meta_type();
		if ( '' !== $type ) {
			return $type . ':' . $context->id;
		}
		if ( 'home' === $context->kind ) {
			return 'home:0';
		}
		return 'archive' === $context->kind && '' !== $context->subtype ? 'archive:' . $context->subtype : '';
	}

	/** @return array{0:string,1:string} Type and id or name. */
	public static function split( string $ref ): array {
		$parts = explode( ':', $ref, 2 );
		return array( $parts[0], $parts[1] ?? '' );
	}

	public static function context( string $ref ): Context {
		list( $type, $id ) = self::split( $ref );
		switch ( $type ) {
			case 'post':
				return Context::for_post( (int) $id );
			case 'term':
				return Context::for_term( (int) $id );
			case 'user':
				return Context::for_user( (int) $id );
			case 'home':
				return Context::for_home();
			case 'archive':
				return Context::for_archive( sanitize_key( $id ) );
			default:
				return new Context( 'other' );
		}
	}

	private static function option( string $key ): string {
		return ltrim( $key, '_' ) . '_static';
	}

	public static function get( string $ref, string $key ): array {
		list( $type, $id ) = self::split( $ref );
		if ( in_array( $type, array( 'post', 'term', 'user' ), true ) ) {
			$value = get_metadata( $type, (int) $id, $key, true );
		} else {
			// Public requests read the images from the compiled runtime (autoloaded), never by a query.
			$all   = self::IMAGE === $key ? Config::runtime( 'og_static', array() ) : get_option( self::option( $key ), array() );
			$value = is_array( $all ) ? ( $all[ $ref ] ?? null ) : null;
		}
		return is_array( $value ) ? $value : array();
	}

	public static function set( string $ref, string $key, array $value ): void {
		list( $type, $id ) = self::split( $ref );
		if ( in_array( $type, array( 'post', 'term', 'user' ), true ) ) {
			if ( $value ) {
				update_metadata( $type, (int) $id, $key, wp_slash( $value ) );
			} else {
				delete_metadata( $type, (int) $id, $key );
			}
			return;
		}
		$all = (array) get_option( self::option( $key ), array() );
		if ( $value ) {
			$all[ $ref ] = $value;
		} else {
			unset( $all[ $ref ] );
		}
		update_option( self::option( $key ), $all, false );
		if ( self::IMAGE === $key ) {
			Config::compile();
		}
	}

	/**
	 * Filter uxstudio_seo_runtime: images of the pages without an object.
	 *
	 * @param array $runtime Runtime.
	 */
	public static function runtime( $runtime ): array {
		$runtime = (array) $runtime;
		$all     = (array) get_option( self::option( self::IMAGE ), array() );
		$small   = array();
		foreach ( $all as $ref => $data ) {
			$small[ $ref ] = array_intersect_key( (array) $data, array_flip( array( 'url', 'width', 'height', 'type', 'alt', 'kind', 'from', 'square' ) ) );
		}
		if ( $small ) {
			$runtime['og_static'] = $small;
		}
		return $runtime;
	}
}
