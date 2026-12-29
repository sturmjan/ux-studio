<?php
/**
 * YouTube and Pinterest content that needs no sign-in: public RSS, and for YouTube optionally the Data API
 * with the site's own key.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\InstagramFeed\Sources;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Every address requested here is built from a validated handle or id on a fixed host; the address the
 * admin typed is only parsed, never fetched.
 *
 * Items come back as: id, type, image, video, embed, permalink, title, caption, time, likes, comments,
 * views, duration. A profile as: username, name, avatar, banner, url, posts, followers, views.
 */
final class PublicFeeds {

	private const TIMEOUT = 20;
	private const AGENT   = 'Mozilla/5.0 (compatible; UX1Studio feed)';

	/**
	 * Read what the admin typed.
	 *
	 * @param string $network 'youtube' or 'pinterest'.
	 * @param string $input   Address, handle or id.
	 * @return array{kind:string,ref:string}|WP_Error
	 */
	public static function parse( string $network, string $input ) {
		$input = trim( $input );
		// "youtube.com/@name" without the scheme is as good as the full address.
		if ( preg_match( '~^(?:[a-z0-9-]+\.)?(?:youtube\.com|pinterest\.[a-z.]{2,6})/~i', $input ) ) {
			$input = 'https://' . $input;
		}
		if ( 'youtube' === $network ) {
			if ( preg_match( '~[?&]list=([A-Za-z0-9_-]{10,64})~', $input, $m ) ) {
				return array(
					'kind' => 'playlist',
					'ref'  => $m[1],
				);
			}
			if ( preg_match( '~^(?:https?://(?:www\.|m\.)?youtube\.com/channel/)?(UC[A-Za-z0-9_-]{22})(?:[/?].*)?$~', $input, $m ) ) {
				return array(
					'kind' => 'channel',
					'ref'  => $m[1],
				);
			}
			if ( preg_match( '~^(?:https?://(?:www\.|m\.)?youtube\.com/)?@([\p{L}0-9_.-]{3,60})(?:[/?].*)?$~u', $input, $m ) ) {
				return array(
					'kind' => 'handle',
					'ref'  => $m[1],
				);
			}
		} elseif ( preg_match( '~^(?:https?://(?:[a-z]{2,3}\.)?pinterest\.[a-z.]{2,6}/)?@?([A-Za-z0-9_]{3,60})(?:/([A-Za-z0-9_%-]{1,120}))?/?(?:\?.*)?$~', $input, $m ) ) {
			$board = $m[2] ?? '';
			return array(
				'kind' => '' === $board || '_created' === $board || '_saved' === $board ? 'user' : 'board',
				'ref'  => $m[1] . ( '' === $board || '_created' === $board || '_saved' === $board ? '' : '/' . $board ),
			);
		}

		return new WP_Error(
			'uxstudio_social_address',
			'youtube' === $network
				? __( 'Enter the address of a YouTube channel (youtube.com/@name) or of a playlist.', 'ux-studio' )
				: __( 'Enter the address of a Pinterest profile or board.', 'ux-studio' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * @param array  $source  Source with keys type, kind, ref.
	 * @param int    $limit   Items wanted.
	 * @param string $api_key YouTube Data API key, '' to use the public feed.
	 * @return array{items:array<int, array<string, mixed>>,profile:array<string, mixed>,ref:string,kind:string}|WP_Error
	 */
	public static function fetch( array $source, int $limit, string $api_key = '' ) {
		if ( 'pinterest' === $source['type'] ) {
			return self::pinterest( $source, $limit );
		}
		return '' !== $api_key ? self::youtube_api( $source, $limit, $api_key ) : self::youtube_rss( $source, $limit );
	}

	// ─── YouTube without a key ──────────────────────────────────────────

	/**
	 * The public feed: the latest 15 videos with views and likes, no subscriber counts.
	 *
	 * @param array $source Source.
	 * @param int   $limit  Items wanted.
	 * @return array|WP_Error
	 */
	private static function youtube_rss( array $source, int $limit ) {
		$kind = (string) $source['kind'];
		$ref  = (string) $source['ref'];
		$page = null;

		if ( 'playlist' !== $kind ) {
			$page = self::youtube_page( 'handle' === $kind ? '@' . rawurlencode( $ref ) : 'channel/' . $ref );
			if ( 'handle' === $kind ) {
				if ( $page instanceof WP_Error ) {
					return $page;
				}
				if ( ! preg_match( '~(?:channel_id=|"externalId":"|"channelId":")(UC[A-Za-z0-9_-]{22})~', $page, $m ) ) {
					return new WP_Error( 'uxstudio_social_missing', __( 'This YouTube channel was not found.', 'ux-studio' ), array( 'status' => 404 ) );
				}
				$ref  = $m[1];
				$kind = 'channel';
			}
		}

		$xml = self::xml( 'https://www.youtube.com/feeds/videos.xml?' . ( 'playlist' === $kind ? 'playlist_id=' : 'channel_id=' ) . $ref );
		if ( $xml instanceof WP_Error ) {
			return $xml;
		}

		$items = array();
		foreach ( $xml->entry as $entry ) {
			$yt    = $entry->children( 'http://www.youtube.com/xml/schemas/2015' );
			$media = $entry->children( 'http://search.yahoo.com/mrss/' )->group;
			$id    = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $yt->videoId );
			if ( '' === $id ) {
				continue;
			}
			$community = $media->children( 'http://search.yahoo.com/mrss/' )->community;
			$likes     = $community->starRating ? (int) $community->starRating->attributes()->count : null;
			$views     = $community->statistics ? (int) $community->statistics->attributes()->views : null;
			$items[]   = self::youtube_item(
				$id,
				(string) $entry->title,
				(string) $media->children( 'http://search.yahoo.com/mrss/' )->description,
				(string) $entry->published,
				array(
					'likes' => $likes,
					'views' => $views,
				)
			);
			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		$name    = (string) $xml->title;
		$profile = array(
			// A playlist goes by its own title, so it can be told from its channel.
			'username' => 'playlist' === $kind ? $name : (string) ( $xml->author->name ?? $name ),
			'name'     => $name,
			'url'      => 'playlist' === $kind ? 'https://www.youtube.com/playlist?list=' . $ref : 'https://www.youtube.com/channel/' . $ref,
		);
		if ( is_string( $page ) && preg_match( '~<meta property="og:image" content="([^"]+)"~', $page, $m ) ) {
			$profile['avatar'] = html_entity_decode( $m[1] );
		}

		return array(
			'items'   => $items,
			'profile' => $profile,
			'ref'     => $ref,
			'kind'    => $kind,
		);
	}

	/**
	 * A channel page, asked for past the cookie consent screen.
	 *
	 * @param string $path Path below youtube.com.
	 * @return string|WP_Error
	 */
	private static function youtube_page( string $path ) {
		return self::request( 'https://www.youtube.com/' . $path, array( 'Cookie' => 'SOCS=CAI; CONSENT=YES+1' ) );
	}

	/**
	 * @param string $id      Video id.
	 * @param string $title   Title.
	 * @param string $text    Description.
	 * @param string $time    ISO date.
	 * @param array  $numbers Optional likes, comments, views, duration.
	 * @return array<string, mixed>
	 */
	private static function youtube_item( string $id, string $title, string $text, string $time, array $numbers ): array {
		return array_merge(
			array(
				'id'        => $id,
				'type'      => 'VIDEO',
				'image'     => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
				'video'     => '',
				'embed'     => 'https://www.youtube-nocookie.com/embed/' . $id,
				'permalink' => 'https://www.youtube.com/watch?v=' . $id,
				'title'     => $title,
				'caption'   => $text,
				'time'      => (int) strtotime( $time ),
				'likes'     => null,
				'comments'  => null,
				'views'     => null,
				'duration'  => null,
			),
			$numbers
		);
	}

	// ─── YouTube with a key ─────────────────────────────────────────────

	/**
	 * @param array  $source Source.
	 * @param int    $limit  Items wanted.
	 * @param string $key    API key.
	 * @return array|WP_Error
	 */
	private static function youtube_api( array $source, int $limit, string $key ) {
		$kind = (string) $source['kind'];
		$ref  = (string) $source['ref'];

		$profile = array();
		if ( 'playlist' === $kind ) {
			$list = self::api( 'playlists', array( 'part' => 'snippet,contentDetails', 'id' => $ref ), $key );
			if ( $list instanceof WP_Error ) {
				return $list;
			}
			$item = $list['items'][0] ?? null;
			if ( ! $item ) {
				return new WP_Error( 'uxstudio_social_missing', __( 'This YouTube playlist was not found.', 'ux-studio' ), array( 'status' => 404 ) );
			}
			$playlist = $ref;
			$profile  = array(
				'username' => (string) $item['snippet']['title'],
				'name'     => (string) ( $item['snippet']['channelTitle'] ?? '' ),
				'url'      => 'https://www.youtube.com/playlist?list=' . $ref,
				'posts'    => (int) ( $item['contentDetails']['itemCount'] ?? 0 ),
			);
		}

		if ( 'playlist' !== $kind ) {
			$query  = array( 'part' => 'snippet,statistics,contentDetails,brandingSettings' );
			$query += 'handle' === $kind ? array( 'forHandle' => '@' . $ref ) : array( 'id' => $ref );
			$found  = self::api( 'channels', $query, $key );
			if ( $found instanceof WP_Error ) {
				return $found;
			}
			$channel = $found['items'][0] ?? null;
			if ( ! $channel ) {
				return new WP_Error( 'uxstudio_social_missing', __( 'This YouTube channel was not found.', 'ux-studio' ), array( 'status' => 404 ) );
			}
			$ref      = (string) $channel['id'];
			$kind     = 'channel';
			$playlist = (string) ( $channel['contentDetails']['relatedPlaylists']['uploads'] ?? '' );
			$stats    = $channel['statistics'] ?? array();
			$banner   = (string) ( $channel['brandingSettings']['image']['bannerExternalUrl'] ?? '' );
			$profile  = array(
				'username'  => (string) $channel['snippet']['title'],
				'name'      => (string) ( $channel['snippet']['customUrl'] ?? '' ),
				'avatar'    => (string) ( $channel['snippet']['thumbnails']['medium']['url'] ?? '' ),
				'banner'    => '' !== $banner ? $banner . '=w1600' : '',
				'url'       => 'https://www.youtube.com/channel/' . $ref,
				'posts'     => (int) ( $stats['videoCount'] ?? 0 ),
				'followers' => empty( $stats['hiddenSubscriberCount'] ) ? (int) ( $stats['subscriberCount'] ?? 0 ) : null,
				'views'     => (int) ( $stats['viewCount'] ?? 0 ),
			);
		}

		$entries = self::api( 'playlistItems', array( 'part' => 'contentDetails', 'playlistId' => $playlist, 'maxResults' => min( 50, $limit ) ), $key );
		if ( $entries instanceof WP_Error ) {
			return $entries;
		}
		$ids = array();
		foreach ( (array) ( $entries['items'] ?? array() ) as $entry ) {
			$ids[] = (string) ( $entry['contentDetails']['videoId'] ?? '' );
		}
		$ids   = array_filter( $ids );
		$items = array();
		if ( $ids ) {
			$videos = self::api( 'videos', array( 'part' => 'snippet,statistics,contentDetails', 'id' => implode( ',', $ids ) ), $key );
			if ( $videos instanceof WP_Error ) {
				return $videos;
			}
			foreach ( (array) ( $videos['items'] ?? array() ) as $video ) {
				$stats   = $video['statistics'] ?? array();
				$items[] = self::youtube_item(
					(string) $video['id'],
					(string) ( $video['snippet']['title'] ?? '' ),
					(string) ( $video['snippet']['description'] ?? '' ),
					(string) ( $video['snippet']['publishedAt'] ?? '' ),
					array(
						'likes'    => isset( $stats['likeCount'] ) ? (int) $stats['likeCount'] : null,
						'comments' => isset( $stats['commentCount'] ) ? (int) $stats['commentCount'] : null,
						'views'    => isset( $stats['viewCount'] ) ? (int) $stats['viewCount'] : null,
						'duration' => self::seconds( (string) ( $video['contentDetails']['duration'] ?? '' ) ),
					)
				);
			}
		}

		return array(
			'items'   => $items,
			'profile' => $profile,
			'ref'     => $ref,
			'kind'    => $kind,
		);
	}

	/**
	 * @param string $endpoint Data API resource.
	 * @param array  $query    Parameters.
	 * @param string $key      API key.
	 * @return array|WP_Error
	 */
	private static function api( string $endpoint, array $query, string $key ) {
		$url  = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), 'https://www.googleapis.com/youtube/v3/' . $endpoint );
		$body = self::request( $url, array( 'X-Goog-Api-Key' => $key ) );
		if ( $body instanceof WP_Error ) {
			return $body;
		}
		$data = json_decode( $body, true );
		return is_array( $data ) ? $data : new WP_Error( 'uxstudio_social_answer', __( 'The network sent an answer that could not be read.', 'ux-studio' ), array( 'status' => 502 ) );
	}

	/**
	 * ISO 8601 duration to seconds.
	 *
	 * @param string $iso E.g. PT1H2M3S.
	 */
	private static function seconds( string $iso ): ?int {
		if ( ! preg_match( '/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $iso, $m ) ) {
			return null;
		}
		return (int) ( $m[1] ?? 0 ) * DAY_IN_SECONDS + (int) ( $m[2] ?? 0 ) * HOUR_IN_SECONDS + (int) ( $m[3] ?? 0 ) * MINUTE_IN_SECONDS + (int) ( $m[4] ?? 0 );
	}

	// ─── Pinterest ──────────────────────────────────────────────────────

	/**
	 * @param array $source Source.
	 * @param int   $limit  Items wanted.
	 * @return array|WP_Error
	 */
	private static function pinterest( array $source, int $limit ) {
		$ref = (string) $source['ref'];
		$url = 'board' === $source['kind'] ? "https://www.pinterest.com/{$ref}.rss" : "https://www.pinterest.com/{$ref}/feed.rss";
		$xml = self::xml( $url );
		if ( $xml instanceof WP_Error ) {
			return $xml;
		}

		$items = array();
		foreach ( $xml->channel->item as $entry ) {
			$link = (string) $entry->link;
			if ( ! preg_match( '~/pin/(\d+)~', $link, $pin ) ) {
				continue;
			}
			$html  = (string) $entry->description;
			$image = preg_match( '~<img[^>]+src="(https://i\.pinimg\.com/[^"]+)"~', $html, $img ) ? str_replace( '/236x/', '/736x/', $img[1] ) : '';
			$text  = trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5 ) );
			$title = trim( (string) $entry->title );

			$items[] = array(
				'id'        => $pin[1],
				'type'      => 'IMAGE',
				'image'     => $image,
				'video'     => '',
				'embed'     => '',
				'permalink' => 'https://www.pinterest.com/pin/' . $pin[1] . '/',
				'title'     => $title,
				'caption'   => '' !== $text ? $text : $title,
				'time'      => (int) strtotime( (string) $entry->pubDate ),
				'likes'     => null,
				'comments'  => null,
				'views'     => null,
				'duration'  => null,
			);
			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		return array(
			'items'   => $items,
			'profile' => array(
				'username' => (string) $xml->channel->title,
				'name'     => '',
				'url'      => 'https://www.pinterest.com/' . $ref . '/',
			),
			'ref'     => $ref,
			'kind'    => (string) $source['kind'],
		);
	}

	// ─── Transport ──────────────────────────────────────────────────────

	/**
	 * @param string                $url     Address on a fixed host.
	 * @param array<string, string> $headers Extra headers.
	 * @return string|WP_Error
	 */
	private static function request( string $url, array $headers = array() ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'user-agent'          => self::AGENT,
				'headers'             => $headers,
				'limit_response_size' => 5 * MB_IN_BYTES,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$data    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$message = (string) ( $data['error']['message'] ?? '' );
			if ( '' === $message ) {
				/* translators: %d: HTTP status code */
				$message = sprintf( __( 'The network returned HTTP %d.', 'ux-studio' ), $code );
			}
			return new WP_Error( 'uxstudio_social_http', wp_strip_all_tags( $message ), array( 'status' => 502 ) );
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * @param string $url Feed address.
	 * @return \SimpleXMLElement|WP_Error
	 */
	private static function xml( string $url ) {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return new WP_Error( 'uxstudio_social_xml', __( 'This server is missing the PHP extension SimpleXML.', 'ux-studio' ), array( 'status' => 500 ) );
		}
		$body = self::request( $url );
		if ( $body instanceof WP_Error ) {
			return $body;
		}
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return false === $xml ? new WP_Error( 'uxstudio_social_answer', __( 'The network sent an answer that could not be read.', 'ux-studio' ), array( 'status' => 502 ) ) : $xml;
	}
}
