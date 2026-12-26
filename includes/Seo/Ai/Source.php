<?php
/**
 * What the model is told about one object.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Plain values only, so tests and unsaved editor content can build them by hand.
 */
final class Source {

	public const CONTENT_LIMIT = 6000;

	/**
	 * @param string $type post|term|user|attachment.
	 * @return array{type:string,id:int,title:string,content:string,excerpt:string,url:string,keyword:string,kind:string,locale:string,site:string,extra:string}
	 */
	public static function for_object( string $type, int $id ): array {
		if ( 'attachment' === $type ) {
			return self::for_attachment( $id );
		}
		$meta = Meta::get( $type, $id );
		$out  = self::blank( $type, $id );

		if ( 'post' === $type ) {
			$post = get_post( $id );
			if ( ! $post ) {
				throw new AiError( 'not_found', __( 'The page was not found.', 'ux-studio' ), 404 );
			}
			$out['title']   = (string) $post->post_title;
			$out['kind']    = (string) $post->post_type;
			// Password protected text is not sent anywhere.
			if ( '' === (string) $post->post_password ) {
				$out['content'] = self::plain( (string) $post->post_content );
				$out['excerpt'] = self::plain( (string) $post->post_excerpt, 500 );
			}
			$out['url']    = (string) get_permalink( $post );
			$out['locale'] = self::locale( $id );
		} elseif ( 'term' === $type ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				throw new AiError( 'not_found', __( 'The term was not found.', 'ux-studio' ), 404 );
			}
			$out['title']   = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );
			$out['kind']    = (string) $term->taxonomy;
			$out['content'] = self::plain( (string) $term->description );
			$link           = get_term_link( $term );
			$out['url']     = is_string( $link ) ? $link : '';
		} else {
			$user = get_userdata( $id );
			if ( ! $user ) {
				throw new AiError( 'not_found', __( 'The author was not found.', 'ux-studio' ), 404 );
			}
			$out['title']   = (string) $user->display_name;
			$out['kind']    = 'author';
			$out['content'] = self::plain( (string) $user->description );
			$out['url']     = (string) get_author_posts_url( $id );
		}
		$out['keyword'] = (string) ( $meta['keywords'][0] ?? '' );
		return $out;
	}

	private static function for_attachment( int $id ): array {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			throw new AiError( 'not_found', __( 'The image was not found.', 'ux-studio' ), 404 );
		}
		$out          = self::blank( 'attachment', $id );
		$out['kind']  = 'image';
		$out['title'] = (string) $post->post_title;
		$out['url']   = (string) get_permalink( $post );
		$out['extra'] = 'File: ' . basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		$out['excerpt'] = self::plain( (string) $post->post_excerpt, 300 );
		$parent       = $post->post_parent ? get_post( (int) $post->post_parent ) : null;
		if ( $parent && '' === (string) $parent->post_password ) {
			$out['extra']  .= "\nUsed on the page: " . $parent->post_title;
			$out['content'] = self::plain( (string) $parent->post_content, 1500 );
			$out['locale']  = self::locale( (int) $parent->ID );
		}
		return $out;
	}

	/** An object that is not (fully) saved, for the editor panels. */
	public static function blank( string $type = 'post', int $id = 0 ): array {
		return array(
			'type'    => $type,
			'id'      => $id,
			'title'   => '',
			'content' => '',
			'excerpt' => '',
			'url'     => '',
			'keyword' => '',
			'kind'    => $type,
			'locale'  => (string) get_locale(),
			'site'    => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'extra'   => '',
		);
	}

	public static function plain( string $html, int $limit = self::CONTENT_LIMIT ): string {
		$html = (string) preg_replace( '~<!--.*?-->~s', ' ', $html );
		$html = (string) preg_replace( '~</(p|div|h[1-6]|li|tr)>|<br\s*/?>~i', "$0\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( strip_shortcodes( $html ) ), ENT_QUOTES, 'UTF-8' );
		$text = trim( (string) preg_replace( array( '~[ \t\x{00A0}]+~u', '~\s*\n\s*~' ), array( ' ', "\n" ), $text ) );
		return mb_substr( $text, 0, $limit );
	}

	private static function locale( int $post_id ): string {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$code = (string) pll_get_post_language( $post_id, 'locale' );
			if ( '' !== $code ) {
				return $code;
			}
		}
		$wpml = apply_filters( 'wpml_post_language_details', null, $post_id );
		return is_array( $wpml ) && ! empty( $wpml['locale'] ) ? (string) $wpml['locale'] : (string) get_locale();
	}

	/** Title and description as they are printed now. */
	public static function resolved( string $type, int $id ): array {
		$context = 'post' === $type ? Context::for_post( $id ) : ( 'term' === $type ? Context::for_term( $id ) : Context::for_user( $id ) );
		$r       = new Resolver( $context );
		return array(
			'title'       => $r->title(),
			'description' => $r->description(),
		);
	}
}
