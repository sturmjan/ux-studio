<?php
/**
 * Which image a page is shared with.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Order: own image of the object, featured image, term image, template image, default image of the site, first
 * image of the content. The single entry point is resolve(); image generation hooks in through the filter
 * uxstudio_seo_og_image.
 *
 * Attachment data is cached in post/term/user meta when the object is indexed, because reading an attachment on a
 * public request would cost queries.
 */
final class Image {

	public const CACHE_KEY = '_uxstudio_seo_og_cache';

	/**
	 * @param Context $context Page.
	 * @param array   $meta    Object data (Meta::get()).
	 * @param array   $entry   Template entry.
	 * @return array{url:string,width:int,height:int,alt:string,type:string}|null
	 */
	public static function resolve( Context $context, array $meta, array $entry ): ?array {
		$image = self::custom( $context, (int) $meta['og']['image_id'], (string) $meta['og']['image_url'] );
		if ( ! $image ) {
			$image = self::custom( $context, self::own_attachment( $context ), '' );
		}
		if ( ! $image && ! empty( $entry['og_image_data'] ) ) {
			$image = (array) $entry['og_image_data'];
		}
		if ( ! $image ) {
			$default = Config::runtime( 'social.default_image' );
			$image   = is_array( $default ) ? $default : self::first_in_content( $context );
		}

		/**
		 * Replace the sharing image.
		 *
		 * @param array|null $image   {url,width,height,alt,type} or null.
		 * @param Context    $context Page.
		 */
		$image = apply_filters( 'uxstudio_seo_og_image', $image, $context );
		return is_array( $image ) && ! empty( $image['url'] ) ? $image + array( 'width' => 0, 'height' => 0, 'alt' => '', 'type' => '' ) : null;
	}

	/** Featured image of a post, image of a term (WooCommerce categories and others use thumbnail_id). */
	public static function own_attachment( Context $context ): int {
		if ( $context->object instanceof \WP_Post ) {
			return 'attachment' === $context->object->post_type ? (int) $context->object->ID : (int) get_post_thumbnail_id( $context->object );
		}
		if ( ! empty( $context->extra['meta_post'] ) ) {
			return (int) get_post_meta( (int) $context->extra['meta_post'], '_thumbnail_id', true );
		}
		if ( $context->object instanceof \WP_Term ) {
			return (int) get_term_meta( $context->id, 'thumbnail_id', true );
		}
		return 0;
	}

	/**
	 * A chosen image, by attachment (cached data first) or by address.
	 */
	public static function custom( Context $context, int $attachment_id, string $url ): ?array {
		if ( $attachment_id > 0 ) {
			$type = $context->meta_type();
			if ( '' !== $type ) {
				$cache = get_metadata( $type, $context->id, self::CACHE_KEY, true );
				foreach ( is_array( $cache ) ? array( $cache, $cache['featured'] ?? null ) : array() as $hit ) {
					if ( is_array( $hit ) && (int) ( $hit['id'] ?? 0 ) === $attachment_id && ! empty( $hit['url'] ) ) {
						unset( $hit['featured'] );
						return $hit;
					}
				}
			}
			$image = self::from_attachment( $attachment_id );
			if ( $image ) {
				return $image;
			}
		}
		return '' !== $url ? array( 'url' => $url, 'width' => 0, 'height' => 0, 'alt' => '', 'type' => '' ) : null;
	}

	/**
	 * @return array{id:int,url:string,width:int,height:int,alt:string,type:string}|null
	 */
	public static function from_attachment( int $id ): ?array {
		if ( $id <= 0 || ! function_exists( 'wp_get_attachment_image_src' ) ) {
			return null;
		}
		$src = wp_get_attachment_image_src( $id, 'full' );
		if ( ! $src || empty( $src[0] ) ) {
			return null;
		}
		return array(
			'id'     => $id,
			'url'    => (string) $src[0],
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
			'alt'    => trim( wp_strip_all_tags( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) ),
			'type'   => (string) get_post_mime_type( $id ),
		);
	}

	/** Remember the data of the image an object shares (called when it is indexed, never on a public request). */
	public static function refresh_cache( Context $context, int $chosen_id ): void {
		$type = $context->meta_type();
		if ( '' === $type ) {
			return;
		}
		$featured = self::own_attachment( $context );
		$image    = self::from_attachment( $chosen_id > 0 ? $chosen_id : $featured );
		if ( $image && $chosen_id > 0 && $featured > 0 && $featured !== $chosen_id ) {
			// The structured data shows the featured image: keep it too, so a page view reads no attachment.
			$image['featured'] = self::from_attachment( $featured );
		}
		if ( $image ) {
			update_metadata( $type, $context->id, self::CACHE_KEY, wp_slash( $image ) );
		} else {
			delete_metadata( $type, $context->id, self::CACHE_KEY );
		}
	}

	private static function first_in_content( Context $context ): ?array {
		if ( ! $context->object instanceof \WP_Post || '' !== (string) $context->object->post_password ) {
			return null;
		}
		if ( ! preg_match( '/<img\b[^>]*?\ssrc=["\']([^"\']+)["\']/i', (string) $context->object->post_content, $m ) ) {
			return null;
		}
		$url = esc_url_raw( $m[1], array( 'http', 'https' ) );
		return '' !== $url && preg_match( '#^https?://#i', $url ) ? array( 'url' => $url, 'width' => 0, 'height' => 0, 'alt' => '', 'type' => '' ) : null;
	}
}
