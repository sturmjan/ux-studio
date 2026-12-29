<?php
/**
 * Content of signed-in accounts: a Facebook page, a TikTok account, a LinkedIn company page.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\InstagramFeed\Sources;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads with the access token stored on this site; items and profiles have the shape of PublicFeeds.
 */
final class Accounts {

	private const TIMEOUT          = 25;
	private const FACEBOOK         = 'https://graph.facebook.com/v23.0/';
	private const TIKTOK           = 'https://open.tiktokapis.com/v2/';
	private const LINKEDIN         = 'https://api.linkedin.com/rest/';
	private const LINKEDIN_VERSION = '202611';

	/**
	 * @param array  $source Source with keys type and ref (page or organization id).
	 * @param int    $limit  Items wanted.
	 * @param string $token  Access token.
	 * @return array{items:array<int, array<string, mixed>>,profile:array<string, mixed>}|WP_Error
	 */
	public static function fetch( array $source, int $limit, string $token ) {
		switch ( $source['type'] ) {
			case 'facebook':
				return self::facebook( (string) $source['ref'], $limit, $token );
			case 'tiktok':
				return self::tiktok( $limit, $token );
			case 'linkedin':
				return self::linkedin( (string) $source['ref'], $limit, $token );
		}
		return new WP_Error( 'uxstudio_social_network', __( 'Unknown network.', 'ux-studio' ), array( 'status' => 400 ) );
	}

	// ─── Facebook ───────────────────────────────────────────────────────

	/**
	 * @param string $page  Page id.
	 * @param int    $limit Items wanted.
	 * @param string $token Page token.
	 * @return array|WP_Error
	 */
	private static function facebook( string $page, int $limit, string $token ) {
		if ( ! preg_match( '/^\d+$/', $page ) ) {
			return new WP_Error( 'uxstudio_social_network', __( 'Unknown network.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$info = self::get( self::FACEBOOK . $page . '?fields=' . rawurlencode( 'name,username,link,fan_count,followers_count,picture.type(large){url},cover{source}' ), $token );
		if ( $info instanceof WP_Error ) {
			return $info;
		}

		$fields = 'id,message,created_time,permalink_url,full_picture,attachments{media_type,title,media},reactions.limit(0).summary(total_count)';
		$base   = self::FACEBOOK . $page . '/published_posts?limit=' . min( 100, $limit ) . '&fields=';
		$posts  = self::get( $base . rawurlencode( $fields . ',comments.limit(0).summary(total_count)' ), $token );
		if ( $posts instanceof WP_Error ) {
			// Comment counts need one more permission; the posts themselves do not.
			$posts = self::get( $base . rawurlencode( $fields ), $token );
		}
		if ( $posts instanceof WP_Error ) {
			return $posts;
		}

		$items = array();
		foreach ( (array) ( $posts['data'] ?? array() ) as $post ) {
			$attachment = $post['attachments']['data'][0] ?? array();
			$kind       = (string) ( $attachment['media_type'] ?? '' );
			$image      = (string) ( $post['full_picture'] ?? '' );
			$caption    = (string) ( $post['message'] ?? '' );
			if ( '' === $caption && '' === $image ) {
				continue;
			}
			$type = 'IMAGE';
			if ( 'video' === $kind ) {
				$type = 'VIDEO';
			} elseif ( 'album' === $kind ) {
				$type = 'CAROUSEL_ALBUM';
			} elseif ( '' === $image ) {
				$type = 'TEXT';
			}
			$link    = (string) ( $post['permalink_url'] ?? '' );
			$items[] = array(
				'id'        => (string) ( $post['id'] ?? '' ),
				'type'      => $type,
				'image'     => $image,
				'video'     => '',
				'embed'     => 'VIDEO' === $type && '' !== $link ? 'https://www.facebook.com/plugins/video.php?show_text=false&href=' . rawurlencode( $link ) : '',
				'permalink' => $link,
				'title'     => (string) ( $attachment['title'] ?? '' ),
				'caption'   => $caption,
				'time'      => (int) strtotime( (string) ( $post['created_time'] ?? '' ) ),
				'likes'     => isset( $post['reactions']['summary']['total_count'] ) ? (int) $post['reactions']['summary']['total_count'] : null,
				'comments'  => isset( $post['comments']['summary']['total_count'] ) ? (int) $post['comments']['summary']['total_count'] : null,
				'views'     => null,
				'duration'  => null,
			);
		}

		return array(
			'items'   => $items,
			'profile' => array(
				'username'  => (string) ( $info['name'] ?? '' ),
				'name'      => (string) ( $info['username'] ?? '' ),
				'avatar'    => (string) ( $info['picture']['data']['url'] ?? '' ),
				'banner'    => (string) ( $info['cover']['source'] ?? '' ),
				'url'       => (string) ( $info['link'] ?? 'https://www.facebook.com/' . $page ),
				'followers' => isset( $info['followers_count'] ) ? (int) $info['followers_count'] : ( isset( $info['fan_count'] ) ? (int) $info['fan_count'] : null ),
			),
		);
	}

	// ─── TikTok ─────────────────────────────────────────────────────────

	/**
	 * @param int    $limit Items wanted.
	 * @param string $token Access token.
	 * @return array|WP_Error
	 */
	private static function tiktok( int $limit, string $token ) {
		$info = self::get( self::TIKTOK . 'user/info/?fields=display_name,username,avatar_url,profile_deep_link,follower_count,following_count,video_count', $token );
		if ( $info instanceof WP_Error ) {
			return $info;
		}
		$user = (array) ( $info['data']['user'] ?? array() );

		$items  = array();
		$cursor = null;
		$fields = 'id,title,video_description,cover_image_url,share_url,embed_link,create_time,like_count,comment_count,view_count,duration';
		do {
			$body = array( 'max_count' => min( 20, $limit - count( $items ) ) );
			if ( null !== $cursor ) {
				$body['cursor'] = $cursor;
			}
			$page = self::read(
				wp_safe_remote_post(
					self::TIKTOK . 'video/list/?fields=' . $fields,
					array(
						'timeout' => self::TIMEOUT,
						'headers' => array(
							'Authorization' => 'Bearer ' . $token,
							'Content-Type'  => 'application/json',
						),
						'body'    => (string) wp_json_encode( $body ),
					)
				)
			);
			if ( $page instanceof WP_Error ) {
				return $page;
			}
			foreach ( (array) ( $page['data']['videos'] ?? array() ) as $video ) {
				$items[] = array(
					'id'        => (string) ( $video['id'] ?? '' ),
					'type'      => 'VIDEO',
					'image'     => (string) ( $video['cover_image_url'] ?? '' ),
					'video'     => '',
					'embed'     => (string) ( $video['embed_link'] ?? '' ),
					'permalink' => (string) ( $video['share_url'] ?? '' ),
					'title'     => (string) ( $video['title'] ?? '' ),
					'caption'   => (string) ( $video['video_description'] ?? '' ),
					'time'      => (int) ( $video['create_time'] ?? 0 ),
					'likes'     => isset( $video['like_count'] ) ? (int) $video['like_count'] : null,
					'comments'  => isset( $video['comment_count'] ) ? (int) $video['comment_count'] : null,
					'views'     => isset( $video['view_count'] ) ? (int) $video['view_count'] : null,
					'duration'  => isset( $video['duration'] ) ? (int) $video['duration'] : null,
				);
			}
			$cursor = $page['data']['cursor'] ?? null;
		} while ( ! empty( $page['data']['has_more'] ) && null !== $cursor && count( $items ) < $limit && ! empty( $page['data']['videos'] ) );

		return array(
			'items'   => $items,
			'profile' => array(
				'username'  => (string) ( $user['username'] ?? $user['display_name'] ?? '' ),
				'name'      => (string) ( $user['display_name'] ?? '' ),
				'avatar'    => (string) ( $user['avatar_url'] ?? '' ),
				'url'       => (string) ( $user['profile_deep_link'] ?? '' ),
				'followers' => isset( $user['follower_count'] ) ? (int) $user['follower_count'] : null,
				'follows'   => isset( $user['following_count'] ) ? (int) $user['following_count'] : null,
				'posts'     => isset( $user['video_count'] ) ? (int) $user['video_count'] : null,
			),
		);
	}

	// ─── LinkedIn ───────────────────────────────────────────────────────

	/**
	 * @param string $organization Organization id.
	 * @param int    $limit        Items wanted.
	 * @param string $token        Access token.
	 * @return array|WP_Error
	 */
	private static function linkedin( string $organization, int $limit, string $token ) {
		if ( ! preg_match( '/^\d+$/', $organization ) ) {
			return new WP_Error( 'uxstudio_social_network', __( 'Unknown network.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$headers = array(
			'LinkedIn-Version'          => self::LINKEDIN_VERSION,
			'X-Restli-Protocol-Version' => '2.0.0',
		);
		$info    = self::get( self::LINKEDIN . 'organizations/' . $organization, $token, $headers );
		if ( $info instanceof WP_Error ) {
			return $info;
		}
		$author = rawurlencode( 'urn:li:organization:' . $organization );
		$posts  = self::get( self::LINKEDIN . 'posts?q=author&author=' . $author . '&count=' . min( 100, $limit ), $token, $headers + array( 'X-RestLi-Method' => 'FINDER' ) );
		if ( $posts instanceof WP_Error ) {
			return $posts;
		}

		$items = array();
		foreach ( (array) ( $posts['elements'] ?? array() ) as $post ) {
			$urn = (string) ( $post['id'] ?? '' );
			if ( ! preg_match( '/^urn:li:[A-Za-z]+:\d+$/', $urn ) ) {
				continue;
			}
			$content = (array) ( $post['content'] ?? array() );
			$media   = (string) ( $content['media']['id'] ?? $content['multiImage']['images'][0]['id'] ?? $content['article']['thumbnail'] ?? '' );
			$image   = '';
			$type    = 'TEXT';
			if ( 0 === strpos( $media, 'urn:li:image:' ) ) {
				$asset = self::get( self::LINKEDIN . 'images/' . rawurlencode( $media ), $token, $headers );
				$image = $asset instanceof WP_Error ? '' : (string) ( $asset['downloadUrl'] ?? '' );
				$type  = isset( $content['multiImage'] ) ? 'CAROUSEL_ALBUM' : 'IMAGE';
			} elseif ( 0 === strpos( $media, 'urn:li:video:' ) ) {
				$asset = self::get( self::LINKEDIN . 'videos/' . rawurlencode( $media ), $token, $headers );
				$image = $asset instanceof WP_Error ? '' : (string) ( $asset['thumbnail'] ?? '' );
				$type  = 'VIDEO';
			}
			// LinkedIn escapes reserved characters and writes hashtags as {hashtag|\#|name}.
			$text = (string) preg_replace( '/\{hashtag\|\\\\?#\|([^}]*)\}/u', '#$1', (string) ( $post['commentary'] ?? '' ) );
			$text = (string) preg_replace( '/@\[([^\]]*)\]\(urn:li:[^)]*\)/u', '$1', $text );
			$text = (string) preg_replace( '/\\\\([\\\\|{}@\[\]()<>#*_~])/', '$1', $text );

			$items[] = array(
				'id'        => $urn,
				'type'      => '' === $image ? 'TEXT' : $type,
				'image'     => $image,
				'video'     => '',
				'embed'     => '',
				'permalink' => 'https://www.linkedin.com/feed/update/' . $urn . '/',
				'title'     => (string) ( $content['article']['title'] ?? '' ),
				'caption'   => $text,
				'time'      => (int) ( ( $post['publishedAt'] ?? $post['createdAt'] ?? 0 ) / 1000 ),
				'likes'     => null,
				'comments'  => null,
				'views'     => null,
				'duration'  => null,
			);
		}

		$vanity = (string) ( $info['vanityName'] ?? $organization );
		$logo   = self::logo( (string) ( $info['logoV2']['cropped'] ?? $info['logoV2']['original'] ?? '' ), $token, $headers );

		return array(
			'items'   => $items,
			'profile' => array(
				'username' => (string) ( $info['localizedName'] ?? $vanity ),
				'name'     => '',
				'avatar'   => $logo,
				'url'      => 'https://www.linkedin.com/company/' . rawurlencode( $vanity ) . '/',
			),
		);
	}

	/**
	 * Address of an organization's logo asset, '' when it cannot be read.
	 *
	 * @param string $asset   Asset URN.
	 * @param string $token   Access token.
	 * @param array  $headers API headers.
	 */
	private static function logo( string $asset, string $token, array $headers ): string {
		if ( ! preg_match( '/^urn:li:(?:digitalmediaAsset|image):([A-Za-z0-9_-]+)$/', $asset, $m ) ) {
			return '';
		}
		$image = self::get( self::LINKEDIN . 'images/' . rawurlencode( 'urn:li:image:' . $m[1] ), $token, $headers );
		return $image instanceof WP_Error ? '' : (string) ( $image['downloadUrl'] ?? '' );
	}

	// ─── Transport ──────────────────────────────────────────────────────

	/**
	 * @param string $url     Address.
	 * @param string $token   Access token.
	 * @param array  $headers Extra headers.
	 * @return array|WP_Error
	 */
	private static function get( string $url, string $token, array $headers = array() ) {
		return self::read(
			wp_safe_remote_get(
				$url,
				array(
					'timeout' => self::TIMEOUT,
					'headers' => array( 'Authorization' => 'Bearer ' . $token ) + $headers,
				)
			)
		);
	}

	/**
	 * @param array|WP_Error $response HTTP response.
	 * @return array|WP_Error
	 */
	private static function read( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			$message = (string) ( $data['error']['message'] ?? $data['message'] ?? '' );
			if ( '' === $message ) {
				/* translators: %d: HTTP status code */
				$message = sprintf( __( 'The network returned HTTP %d.', 'ux-studio' ), $code );
			}
			return new WP_Error( 'uxstudio_social_http', wp_strip_all_tags( $message ), array( 'status' => 502 ) );
		}
		return $data;
	}
}
