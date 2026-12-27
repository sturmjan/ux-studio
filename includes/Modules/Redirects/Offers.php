<?php
/**
 * Offer of a redirect when a published post is trashed or deleted. Nothing is redirected automatically: the
 * removed address is remembered and the administrator decides.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class Offers {

	private const OPTION = 'uxstudio_redirects_offers';

	/** Max remembered addresses (newest kept). */
	private const MAX = 50;

	/** Max notices printed on one screen. */
	private const SHOWN = 3;

	/** admin-post action of the notice buttons. */
	public const ACTION = 'uxstudio_redirects_offer';

	/** Hooks. */
	public static function register(): void {
		add_action( 'wp_trash_post', array( self::class, 'remember' ), 10, 1 );
		add_action( 'before_delete_post', array( self::class, 'remember' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'forget' ), 10, 1 );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Remember a published post that is about to disappear (runs before the status changes).
	 *
	 * @param int $post_id Post id.
	 */
	public static function remember( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! is_object( $post ) ) {
			return;
		}
		if ( 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$path = Api::post_path( (int) $post->ID );
		if ( '' === $path ) {
			return;
		}
		$parts = explode( '?', $path, 2 );
		if ( Repository::match( $parts[0], $parts[1] ?? '', Conditions::blank_context() ) ) {
			return; // A rule already answers this address.
		}
		$offers                    = self::all();
		$offers[ (int) $post->ID ] = array(
			'post_id' => (int) $post->ID,
			'path'    => $path,
			'title'   => (string) $post->post_title,
			'time'    => current_time( 'mysql' ),
		);
		if ( count( $offers ) > self::MAX ) {
			$offers = array_slice( $offers, -self::MAX, null, true );
		}
		update_option( self::OPTION, $offers, false );
	}

	/**
	 * Drop an offer (restored post, dismissed, or handled).
	 *
	 * @param int $post_id Post id.
	 */
	public static function forget( $post_id ): void {
		$offers = self::all();
		if ( isset( $offers[ (int) $post_id ] ) ) {
			unset( $offers[ (int) $post_id ] );
			update_option( self::OPTION, $offers, false );
		}
	}

	/**
	 * Open offers keyed by post id.
	 *
	 * @return array<int, array{post_id:int, path:string, title:string, time:string}>
	 */
	public static function all(): array {
		$offers = get_option( self::OPTION, array() );
		return is_array( $offers ) ? $offers : array();
	}

	/**
	 * Offers still worth showing, newest first. An address that shows published content again needs no redirect,
	 * its offer is dropped here (admin screens only).
	 *
	 * @param int $limit Most offers to return.
	 * @return array<int, array{post_id:int, path:string, title:string, time:string}>
	 */
	public static function open( int $limit = self::MAX ): array {
		$out = array();
		foreach ( array_reverse( self::all(), true ) as $post_id => $offer ) {
			if ( count( $out ) >= $limit ) {
				break;
			}
			if ( self::taken( (string) $offer['path'] ) ) {
				self::forget( $post_id );
				continue;
			}
			$out[ $post_id ] = $offer;
		}
		return $out;
	}

	/** Does published content answer the address? */
	private static function taken( string $path ): bool {
		$id = (int) url_to_postid( home_url( $path ) );
		// The address is compared too: url_to_postid() may guess from a part of it.
		return $id > 0 && 'publish' === get_post_status( $id ) && Api::post_path( $id ) === $path;
	}

	/**
	 * Answer an offer with a status code (410/451), or just dismiss it.
	 *
	 * @param int    $post_id Post id.
	 * @param string $do      gone|dismiss.
	 */
	public static function resolve( int $post_id, string $do ): bool {
		$offer = self::all()[ $post_id ] ?? null;
		if ( ! $offer ) {
			return false;
		}
		if ( 'gone' === $do ) {
			$result = Repository::save(
				array(
					'source' => $offer['path'],
					'code'   => 410,
					/* translators: %s: post title */
					'note'   => sprintf( __( 'Removed content: %s', 'ux-studio' ), $offer['title'] ),
				),
				'skip'
			);
			if ( 'error' === $result['status'] ) {
				return false;
			}
		}
		self::forget( $post_id );
		return true;
	}

	/** Admin address of the module page with the old URL prefilled. */
	public static function form_url( string $path ): string {
		return admin_url( 'admin.php?page=ux-studio#/module?id=redirects&source=' . rawurlencode( $path ) );
	}

	/** Admin notices. */
	public static function notices(): void {
		if ( ! Api::can_manage() ) {
			return;
		}
		foreach ( self::open( self::SHOWN ) as $post_id => $offer ) {
			$link = static fn( string $do ): string => wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&post=' . (int) $post_id . '&do=' . $do ), self::ACTION . '_' . (int) $post_id );
			printf(
				'<div class="notice notice-warning"><p>%1$s <code>%2$s</code></p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button" href="%5$s">%6$s</a> <a class="button-link" href="%7$s">%8$s</a></p></div>',
				/* translators: %s: post title */
				esc_html( sprintf( __( 'UX1 Studio: "%s" was removed and its address now shows an error. Redirect it?', 'ux-studio' ), $offer['title'] ) ),
				esc_html( $offer['path'] ),
				esc_url( self::form_url( $offer['path'] ) ),
				esc_html__( 'Create redirect', 'ux-studio' ),
				esc_url( $link( 'gone' ) ),
				esc_html__( 'Mark as removed (410)', 'ux-studio' ),
				esc_url( $link( 'dismiss' ) ),
				esc_html__( 'Dismiss', 'ux-studio' )
			);
		}
	}

	/** Handle a notice button. */
	public static function handle(): void {
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		if ( ! Api::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ux-studio' ), 403 );
		}
		check_admin_referer( self::ACTION . '_' . $post_id );
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( in_array( $do, array( 'gone', 'dismiss' ), true ) ) {
			self::resolve( $post_id, $do );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
