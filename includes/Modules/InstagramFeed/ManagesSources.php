<?php
/**
 * Sources other than Instagram: adding, signing in, synchronising and their profiles.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\InstagramFeed;

use UxStudio\Core\ActivityLog;
use UxStudio\Core\CentralApp\Gateway;
use UxStudio\Core\Security;
use UxStudio\Modules\InstagramFeed\Sources\Accounts;
use UxStudio\Modules\InstagramFeed\Sources\PublicFeeds;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Used by Module, which owns the media cache and the sideloading.
 */
trait ManagesSources {

	/**
	 * Every connected source, Instagram first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_sources(): array {
		global $wpdb;
		$counts = array();
		foreach ( (array) $wpdb->get_results( "SELECT source_key, COUNT(*) AS n FROM {$wpdb->prefix}uxstudio_instagram_media GROUP BY source_key", ARRAY_A ) as $row ) {
			$counts[ $row['source_key'] ] = (int) $row['n'];
		}

		$list = array();
		foreach ( $this->source_profiles() as $key => $profile ) {
			$source = SourceStore::get( $key ) ?? array();
			$list[] = array(
				'key'       => $key,
				'network'   => $profile['network'],
				'label'     => $profile['username'],
				'url'       => $profile['url'],
				'avatar'    => $profile['avatar'],
				'media'     => $counts[ $key ] ?? 0,
				'synced_at' => (string) ( $source['synced_at'] ?? '' ),
				'error'     => (string) ( $source['error'] ?? '' ),
			);
		}
		return $list;
	}

	/**
	 * Profiles by source key, in the shape the renderer takes.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function source_profiles(): array {
		$all = array();
		// The cached posts keep their name and avatar even while the token cannot be read.
		if ( $this->get_connection() ) {
			$all['instagram'] = $this->instagram_profile();
		}
		foreach ( SourceStore::all() as $key => $source ) {
			$profile = (array) ( $source['profile'] ?? array() );
			foreach ( array( 'avatar', 'banner' ) as $picture ) {
				$id                  = (int) ( $profile[ $picture . '_id' ] ?? 0 );
				$url                 = $id ? wp_get_attachment_image_url( $id, 'banner' === $picture ? 'full' : 'thumbnail' ) : false;
				$profile[ $picture ] = $url ? $url : '';
			}
			$all[ $key ] = self::profile_shape( (string) $source['type'], $profile );
		}
		return $all;
	}

	/**
	 * @param string $network Network.
	 * @param array  $data    Whatever is known.
	 * @return array<string, mixed>
	 */
	private static function profile_shape( string $network, array $data ): array {
		$number = static fn ( string $key ): ?int => isset( $data[ $key ] ) ? (int) $data[ $key ] : null;

		return array(
			'network'   => $network,
			'username'  => (string) ( $data['username'] ?? '' ),
			'name'      => (string) ( $data['name'] ?? '' ),
			'avatar'    => (string) ( $data['avatar'] ?? '' ),
			'banner'    => (string) ( $data['banner'] ?? '' ),
			'url'       => (string) ( $data['url'] ?? '' ),
			'posts'     => $number( 'posts' ),
			'followers' => $number( 'followers' ),
			'follows'   => $number( 'follows' ),
			'views'     => $number( 'views' ),
		);
	}

	/**
	 * Add a YouTube channel / playlist or a Pinterest profile / board and load it.
	 *
	 * @param string $network Network.
	 * @param string $address What the admin typed.
	 * @return array{key:string}|WP_Error
	 */
	public function add_source( string $network, string $address ) {
		if ( ! in_array( $network, Networks::BY_URL, true ) ) {
			return new WP_Error( 'uxstudio_social_network', __( 'Unknown network.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$parsed = PublicFeeds::parse( $network, $address );
		if ( $parsed instanceof WP_Error ) {
			return $parsed;
		}

		$key = SourceStore::key( $network, $parsed['ref'] );
		// Adding a connected source again only reloads it; a passing error must not remove it.
		$existed = null !== SourceStore::get( $key );
		if ( ! $existed ) {
			SourceStore::save(
				$key,
				array(
					'type' => $network,
					'kind' => $parsed['kind'],
					'ref'  => $parsed['ref'],
				)
			);
		}
		$result = $this->sync_source( $key );
		if ( $result instanceof WP_Error ) {
			if ( ! $existed ) {
				SourceStore::delete( $key );
			}
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}

		// A handle turns into a channel id only now, so the same channel can arrive under two keys.
		$added = SourceStore::get( $key );
		foreach ( SourceStore::all() as $other => $source ) {
			if ( ! $existed && $other !== $key && $added && $source['type'] === $network && ( $source['kind'] ?? '' ) === $added['kind'] && ( $source['ref'] ?? '' ) === $added['ref'] ) {
				$this->remove_source( $key );
				return new WP_Error( 'uxstudio_social_duplicate', __( 'This source is already connected.', 'ux-studio' ), array( 'status' => 400 ) );
			}
		}
		ActivityLog::log( 'instagram-feed', 'connected', 'account', 0, array( 'network' => $network ) );
		return array( 'key' => $key );
	}

	/**
	 * Forget a source, its tokens and its cached posts.
	 *
	 * @param string $key Source key.
	 * @return array{removed:string}|WP_Error
	 */
	public function remove_source( string $key ) {
		if ( 'instagram' === $key ) {
			$this->disconnect();
			return array( 'removed' => $key );
		}
		if ( null === SourceStore::get( $key ) ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Source not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		global $wpdb;
		SourceStore::delete( $key );
		$wpdb->delete( "{$wpdb->prefix}uxstudio_instagram_media", array( 'source_key' => $key ), array( '%s' ) );
		ActivityLog::log( 'instagram-feed', 'disconnected', 'account', 0 );
		return array( 'removed' => $key );
	}

	/**
	 * Sign-in address for Facebook, TikTok or LinkedIn, through UX1 Network app.
	 *
	 * @param string $network Network.
	 * @return array{auth_url:string}|WP_Error
	 */
	public function build_social_auth_url( string $network ) {
		if ( ! in_array( $network, Networks::OAUTH, true ) ) {
			return new WP_Error( 'uxstudio_social_network', __( 'Unknown network.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( ! Gateway::is_active() ) {
			return Gateway::is_paired()
				? Gateway::paused_error()
				: new WP_Error( 'uxstudio_ig_not_configured', __( 'Connect this site to UX1 Network app first.', 'ux-studio' ), array( 'status' => 400 ) );
		}

		$state = bin2hex( random_bytes( 16 ) );
		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user_id' => get_current_user_id(),
				'mode'    => 'social',
				'network' => $network,
			),
			self::STATE_TTL
		);

		$answer = $this->social_broker(
			'start',
			array(
				'network'    => $network,
				'return_url' => add_query_arg( self::RETURN_ARG, '1', home_url( '/' ) ),
				'state'      => $state,
			)
		);
		return $answer instanceof WP_Error ? $answer : array( 'auth_url' => (string) ( $answer['auth_url'] ?? '' ) );
	}

	/**
	 * Take over the accounts UX1 Network app signed in: every page or company becomes a source.
	 *
	 * @param string $network Network.
	 * @param string $ticket  One-time ticket.
	 * @return int|WP_Error Number of sources added.
	 */
	private function claim_social( string $network, string $ticket ) {
		$answer = $this->social_broker(
			'claim',
			array(
				'network' => $network,
				'ticket'  => $ticket,
			)
		);
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}

		$added = 0;
		foreach ( (array) ( $answer['accounts'] ?? array() ) as $account ) {
			$ref   = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $account['id'] ?? '' ) );
			$token = (string) ( $account['access_token'] ?? $answer['access_token'] ?? '' );
			if ( '' === $ref || '' === $token ) {
				continue;
			}
			$key     = SourceStore::key( $network, $ref );
			$expires = (int) ( $answer['expires_in'] ?? 0 );
			// A Facebook page token from a long-lived sign-in does not expire.
			$expires = 'facebook' === $network ? 0 : $expires;

			SourceStore::store_tokens( $key, $token, (string) ( $answer['refresh_token'] ?? '' ) );
			SourceStore::save(
				$key,
				array(
					'type'       => $network,
					'kind'       => 'account',
					'ref'        => $ref,
					'expires_at' => $expires > 0 ? time() + $expires : 0,
					'profile'    => array( 'username' => sanitize_text_field( (string) ( $account['name'] ?? '' ) ) ),
				)
			);
			$this->sync_source( $key );
			++$added;
		}

		if ( 0 === $added ) {
			return new WP_Error( 'uxstudio_social_no_account', __( 'No page or account was returned.', 'ux-studio' ) );
		}
		ActivityLog::log( 'instagram-feed', 'connected', 'account', 0, array( 'network' => $network ) );
		return $added;
	}

	/**
	 * @param string               $action 'start', 'claim' or 'refresh'.
	 * @param array<string, mixed> $body   Request body.
	 * @return array<string, mixed>|WP_Error
	 */
	private function social_broker( string $action, array $body ) {
		$response = Gateway::post(
			'social_broker',
			$body,
			array(
				'action'   => $action,
				'site_url' => home_url( '/' ),
			)
		);
		if ( $response instanceof WP_Error ) {
			return $response;
		}
		if ( $response['code'] < 200 || $response['code'] >= 300 || empty( $response['body']['success'] ) ) {
			$message = (string) ( $response['body']['error'] ?? '' );
			if ( '' === $message ) {
				/* translators: %d: HTTP status code */
				$message = sprintf( __( 'UX1 Network app returned HTTP %d.', 'ux-studio' ), $response['code'] );
			}
			return new WP_Error( 'uxstudio_ig_broker', $message, array( 'status' => 502 ) );
		}
		return $response['body'];
	}

	/**
	 * A valid access token, renewed through UX1 Network app when it is about to run out.
	 *
	 * @param string $key    Source key.
	 * @param array  $source Stored source.
	 */
	private function fresh_token( string $key, array $source ): string {
		$token   = SourceStore::access_token( $key );
		$expires = (int) ( $source['expires_at'] ?? 0 );
		// TikTok tokens live a day, LinkedIn ones two months.
		$margin = 'tiktok' === $source['type'] ? 2 * HOUR_IN_SECONDS : 7 * DAY_IN_SECONDS;
		if ( 0 === $expires || $expires - time() > $margin ) {
			return $token;
		}
		$refresh = SourceStore::refresh_token( $key );
		if ( '' === $refresh || ! Gateway::is_active() ) {
			return $token;
		}
		$answer = $this->social_broker(
			'refresh',
			array(
				'network'       => $source['type'],
				'refresh_token' => $refresh,
			)
		);
		if ( $answer instanceof WP_Error || empty( $answer['access_token'] ) ) {
			return $token;
		}
		$source['expires_at'] = time() + (int) ( $answer['expires_in'] ?? DAY_IN_SECONDS );
		if ( SourceStore::update( $key, $source ) ) {
			SourceStore::store_tokens( $key, (string) $answer['access_token'], (string) ( $answer['refresh_token'] ?? '' ) );
		}
		return (string) $answer['access_token'];
	}

	/**
	 * Fetch one source into the media cache. A failure is remembered on the source and keeps what is cached.
	 *
	 * @param string $key Source key.
	 * @return array{fetched:int,new:int,updated:int,failed:int}|WP_Error
	 */
	private function sync_source( string $key ) {
		$source = SourceStore::get( $key );
		if ( null === $source ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Source not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$limit = max( 1, min( 100, (int) $this->settings->get( 'sync_limit', 25 ) ) );

		if ( in_array( $source['type'], Networks::BY_URL, true ) ) {
			$result = PublicFeeds::fetch( $source, $limit, Security::get_secret( self::SECRET_YOUTUBE_KEY ) );
		} else {
			$result = Accounts::fetch( $source, $limit, $this->fresh_token( $key, $source ) );
			$source = SourceStore::get( $key ) ?? $source;
		}

		if ( $result instanceof WP_Error ) {
			$source['error'] = $result->get_error_message();
			SourceStore::update( $key, $source );
			ActivityLog::log( 'instagram-feed', 'sync_error', 'account', 0, array( 'message' => $result->get_error_message() ) );
			return $result;
		}

		$stats = array(
			'fetched' => count( $result['items'] ),
			'new'     => 0,
			'updated' => 0,
			'failed'  => 0,
		);
		foreach ( $result['items'] as $item ) {
			try {
				$done = $this->upsert_item( $key, $item );
				if ( 'skip' !== $done ) {
					++$stats[ $done ];
				}
			} catch ( \Throwable $e ) {
				++$stats['failed'];
			}
		}

		$source['ref']       = $result['ref'] ?? $source['ref'];
		$source['kind']      = $result['kind'] ?? $source['kind'];
		$source['profile']   = $this->stored_profile( $key, $result['profile'], (array) ( $source['profile'] ?? array() ) );
		$source['synced_at'] = current_time( 'mysql', true );
		$source['error']     = '';
		if ( ! SourceStore::update( $key, $source ) ) {
			// Removed while we were downloading: its posts go too.
			global $wpdb;
			$wpdb->delete( "{$wpdb->prefix}uxstudio_instagram_media", array( 'source_key' => $key ), array( '%s' ) );
		}

		return $stats;
	}

	/**
	 * Profile to store: text cleaned, pictures copied to the media library.
	 *
	 * @param string $key      Source key.
	 * @param array  $profile  Fetched profile.
	 * @param array  $previous Stored before.
	 * @return array<string, mixed>
	 */
	private function stored_profile( string $key, array $profile, array $previous ): array {
		foreach ( array( 'username', 'name' ) as $text ) {
			if ( isset( $profile[ $text ] ) ) {
				$previous[ $text ] = sanitize_text_field( (string) $profile[ $text ] );
			}
		}
		if ( ! empty( $profile['url'] ) ) {
			$previous['url'] = esc_url_raw( (string) $profile['url'] );
		}
		foreach ( array( 'posts', 'followers', 'follows', 'views' ) as $number ) {
			if ( array_key_exists( $number, $profile ) ) {
				$previous[ $number ] = null === $profile[ $number ] ? null : (int) $profile[ $number ];
			}
		}
		foreach ( array( 'avatar', 'banner' ) as $picture ) {
			$url = (string) ( $profile[ $picture ] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			// Signed addresses change; their path changes only with the picture.
			$id = $this->sideload( $url, $key . '-' . $picture . '-' . md5( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			if ( $id ) {
				$previous[ $picture . '_id' ] = $id;
			}
		}
		return $previous;
	}

	/**
	 * Insert or update one post of a source.
	 *
	 * @param string $key  Source key.
	 * @param array  $item Normalized item.
	 * @return 'new'|'updated'|'skip'
	 */
	private function upsert_item( string $key, array $item ): string {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_instagram_media";

		$external = mb_substr( (string) $item['id'], 0, 64 );
		if ( '' === $external ) {
			return 'skip';
		}
		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, attachment_id FROM {$table} WHERE source_key = %s AND instagram_id = %s", $key, $external ),
			ARRAY_A
		);
		$attachment = (int) ( $existing['attachment_id'] ?? 0 );
		if ( 0 === $attachment && '' !== (string) $item['image'] ) {
			$slug  = $key . '-' . preg_replace( '/[^A-Za-z0-9_-]/', '-', $external );
			$image = (string) $item['image'];
			// The standard YouTube thumbnail has black bars; the widescreen one does not exist for every video.
			if ( false !== strpos( $image, 'i.ytimg.com/' ) ) {
				$attachment = $this->sideload( str_replace( '/hqdefault.', '/maxresdefault.', $image ), $slug );
			}
			if ( 0 === $attachment ) {
				$attachment = $this->sideload( $image, $slug );
			}
		}

		$caption  = (string) $item['caption'];
		$hashtags = $this->extract_hashtags( $caption );
		// An address cut short would not work, and one too long for its column would lose the whole post.
		$url = static function ( $address, int $max ): string {
			$address = esc_url_raw( (string) $address );
			return strlen( $address ) > $max ? '' : $address;
		};
		$row      = array(
			'source_key'      => $key,
			'instagram_id'    => $external,
			'media_type'      => (string) $item['type'],
			'thumbnail_url'   => $url( $item['image'], 1000 ),
			'permalink'       => $url( $item['permalink'], 1000 ),
			'embed_url'       => $url( $item['embed'], 500 ),
			'title'           => mb_substr( sanitize_text_field( (string) $item['title'] ), 0, 500 ),
			'caption'         => '' !== $caption ? sanitize_textarea_field( $caption ) : null,
			'hashtags'        => $hashtags ? wp_json_encode( $hashtags ) : null,
			'attachment_id'   => $attachment,
			'media_timestamp' => $item['time'] ? gmdate( 'Y-m-d H:i:s', (int) $item['time'] ) : null,
			'like_count'      => $item['likes'],
			'comments_count'  => $item['comments'],
			'view_count'      => $item['views'],
			'duration'        => $item['duration'],
			'synced_at'       => current_time( 'mysql', true ),
		);

		if ( null === $existing ) {
			if ( false === $wpdb->insert( $table, $row ) ) {
				throw new \RuntimeException( 'Post not stored.' );
			}
			return 'new';
		}
		if ( false === $wpdb->update( $table, $row, array( 'id' => (int) $existing['id'] ) ) ) {
			throw new \RuntimeException( 'Post not stored.' );
		}
		return 'updated';
	}
}
