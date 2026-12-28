<?php
/**
 * Head values of one public address, for headless front ends.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Tools;

use UxStudio\Core\ClientIp;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Resolver;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Head {

	private const LIMIT  = 60;
	private const WINDOW = 60;
	private const TTL    = 600;

	/** The address if it belongs to this site, '' otherwise. */
	public static function own_url( string $url ): string {
		if ( strlen( $url ) > 2000 || ! preg_match( '#^https?://[^\s<>"]+$#i', $url ) ) {
			return '';
		}
		$given = parse_url( $url );
		$home  = parse_url( home_url( '/' ) );
		if ( ! $given || isset( $given['user'] ) || isset( $given['pass'] )
			|| strtolower( $given['host'] ?? '' ) !== strtolower( $home['host'] ?? '' )
			|| ( $given['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
			return '';
		}
		return (string) preg_replace( '/#.*$/', '', $url );
	}

	private static function same( $a, string $b ): bool {
		return is_string( $a ) && untrailingslashit( $a ) === untrailingslashit( $b );
	}

	/** Publicly viewable object behind the address, or null. */
	public static function context( string $url ): ?Context {
		if ( self::same( home_url( '/' ), $url ) ) {
			$context = Context::for_home();
			return self::viewable( $context ) ? $context : null;
		}
		$id = (int) url_to_postid( $url );
		if ( $id > 0 ) {
			$context = Context::for_post( $id );
			return self::viewable( $context ) && self::same( get_permalink( $id ), $url ) ? $context : null;
		}
		$slug = sanitize_title( (string) preg_replace( '#^.*/#', '', rtrim( (string) parse_url( $url, PHP_URL_PATH ), '/' ) ) );
		if ( '' === $slug ) {
			return null;
		}
		$taxonomies = array_values( array_filter( get_taxonomies( array( 'public' => true ) ), 'is_taxonomy_viewable' ) );
		$terms      = $taxonomies ? get_terms( array( 'taxonomy' => $taxonomies, 'slug' => $slug, 'hide_empty' => true, 'number' => 10 ) ) : array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( self::same( get_term_link( $term ), $url ) ) {
				return Context::for_term( (int) $term->term_id );
			}
		}
		foreach ( get_post_types( array( 'public' => true, 'has_archive' => true ) ) as $type ) {
			if ( self::same( get_post_type_archive_link( $type ), $url ) ) {
				return Context::for_archive( $type );
			}
		}
		$user = get_user_by( 'slug', $slug );
		if ( $user && self::same( get_author_posts_url( (int) $user->ID ), $url ) && count_user_posts( (int) $user->ID, 'post', true ) > 0 ) {
			return Context::for_user( (int) $user->ID );
		}
		return null;
	}

	/** Only published, unprotected content of a viewable type. */
	public static function viewable( Context $context ): bool {
		if ( ! in_array( $context->kind, array( 'post', 'home' ), true ) || 0 === $context->id ) {
			return 'other' !== $context->kind;
		}
		$post = $context->object;
		return $post instanceof \WP_Post && 'publish' === $post->post_status && '' === (string) $post->post_password && is_post_type_viewable( $post->post_type );
	}

	private static function limited(): bool {
		$key   = 'uxstudio_seo_head_' . md5( (string) ClientIp::get() );
		$count = (int) get_transient( $key );
		if ( $count >= self::LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, self::WINDOW );
		return false;
	}

	/** @return array|WP_Error */
	public static function get( string $url ) {
		$missing = new WP_Error( 'uxstudio_seo_not_found', __( 'Not found.', 'ux-studio' ), array( 'status' => 404 ) );
		if ( ! Config::enabled() || ! Coexist::output_allowed() ) {
			return $missing;
		}
		if ( self::limited() ) {
			return new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) );
		}
		$url = self::own_url( $url );
		if ( '' === $url ) {
			return $missing;
		}
		// The settings are part of the key, so a saved change shows at once.
		$key    = 'uxstudio_seo_headv_' . md5( $url . '|' . maybe_serialize( get_option( Config::RUNTIME_OPTION, array() ) ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && ( empty( $cached['id'] ) || 'publish' === get_post_status( $cached['id'] ) ) ) {
			return $cached['head'];
		}
		$context = self::context( $url );
		if ( ! $context ) {
			return $missing;
		}
		$resolver = new Resolver( $context );
		$head     = array(
			'title'       => $resolver->title(),
			'description' => $resolver->description(),
			'robots'      => $resolver->robots(),
			'canonical'   => $resolver->canonical(),
			'og'          => $resolver->og(),
			'x'           => $resolver->x(),
		);
		$post     = $context->object instanceof \WP_Post ? (int) $context->object->ID : 0;
		set_transient( $key, array( 'id' => $post, 'head' => $head ), self::TTL );
		return $head;
	}
}
