<?php
/**
 * Instagram Feed module - direct Instagram Graph API integration with OAuth
 * connection management, media sideloading, cron refresh and themed feeds.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\InstagramFeed;

use UxStudio\Core\CentralApp\Gateway;
use UxStudio\Core\ActivityLog;
use UxStudio\Core\Security;
use UxStudio\Modules\BaseModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Two ways to sign in. 'central' (default): the UX1 Instagram app, through UX1 Network app, which holds the
 * app secret and hands the long-lived token over once. 'own': the admin's Meta app, talked to directly. In both
 * the token is stored encrypted on this site, and media and token refresh go straight to Instagram.
 *
 * Feature-detected gracefully: with no token configured nothing fatals - the
 * SPA shows a "connect" state and the shortcode renders an admin-only notice.
 */
final class Module extends BaseModule {

	use ManagesSources;

	private const SECRET_YOUTUBE_KEY = 'uxstudio_secret_youtube_api_key';
	private const SECRET_APP_SECRET = 'uxstudio_secret_instagram_app_secret';
	private const SECRET_TOKEN      = 'uxstudio_secret_instagram_token';
	private const RETURN_ARG        = 'uxstudio_ig_return';
	private const OPTION_CONNECTION = 'uxstudio_instagram_connection';
	private const CRON_HOOK         = 'uxstudio_instagram_feed_cron';
	private const OAUTH_ACTION      = 'uxstudio_ig_oauth_return';
	private const STATE_PREFIX      = 'uxstudio_ig_oauth_state_';
	private const STATE_TTL         = 900;
	private const META_IG_ID        = '_uxstudio_ig_media_id';
	private const META_SOURCE       = '_uxstudio_ig_source_url';
	private const MAX_BYTES         = 52428800; // 50 MB.

	/** Frontend script handle. */
	private const SCRIPT_HANDLE = 'uxstudio-instagram-feed';

	/** Whether the frontend <style> block has already been printed this request. */
	private static bool $style_printed = false;

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_post_' . self::OAUTH_ACTION, array( $this, 'handle_oauth_return' ) );
		add_action( 'init', array( $this, 'forward_broker_return' ) );
		add_action( self::CRON_HOOK, array( $this, 'cron_run' ) );
		add_shortcode( 'uxstudio_instagram', array( $this, 'render_shortcode' ) );
		add_shortcode( 'uxstudio_social', array( $this, 'render_shortcode' ) );
		// Legacy alias - embedded in existing content.
		add_shortcode( 'ux1_instagram', array( $this, 'render_shortcode' ) );

		$this->ensure_schedule();

		\UxStudio\Core\DB::ensure_module_tables(
			'instagram-feed',
			3,
			function ( int $from ): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				// Feeds: display definitions. Config is stored as JSON in `settings`.
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_instagram_feeds (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						created_at DATETIME NOT NULL,
						name VARCHAR(255) NOT NULL DEFAULT '',
						settings LONGTEXT NULL,
						PRIMARY KEY  (id)
					) {$charset};"
				);
				// Media cache. New columns (instagram_id, media_type, ...) are added
				// on upgrade by dbDelta; legacy columns (feed_id) are preserved.
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_instagram_media (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						feed_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						instagram_id VARCHAR(64) NOT NULL DEFAULT '',
						media_type VARCHAR(32) NOT NULL DEFAULT 'IMAGE',
						media_url VARCHAR(1000) NOT NULL DEFAULT '',
						thumbnail_url VARCHAR(1000) NOT NULL DEFAULT '',
						permalink VARCHAR(1000) NOT NULL DEFAULT '',
						caption TEXT NULL,
						hashtags TEXT NULL,
						attachment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						video_attachment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						media_timestamp DATETIME NULL,
						like_count INT NULL,
						comments_count INT NULL,
						is_hidden TINYINT(1) NOT NULL DEFAULT 0,
						synced_at DATETIME NOT NULL,
						source_key VARCHAR(48) NOT NULL DEFAULT 'instagram',
						title VARCHAR(500) NOT NULL DEFAULT '',
						embed_url VARCHAR(500) NOT NULL DEFAULT '',
						view_count BIGINT NULL,
						duration INT NULL,
						PRIMARY KEY  (id),
						KEY source_key (source_key),
						KEY instagram_id (instagram_id),
						KEY media_timestamp (media_timestamp)
					) {$charset};"
				);
			}
		);
	}

	/**
	 * Register the module REST controller.
	 */
	public function register_rest_routes(): void {
		( new RestController( $this ) )->register_routes();
	}

	/**
	 * REST controller class.
	 */
	public function rest_controller(): ?string {
		return RestController::class;
	}

	/**
	 * Settings schema for the generic renderer / embedded Settings tab. The app
	 * secret is write-only (routed to Security::store_secret in save_settings).
	 */
	public function settings_schema(): array {
		return array(
			array(
				'key'     => 'app_id',
				'type'    => 'text',
				'label'   => __( 'Instagram app ID', 'ux-studio' ),
				'help'    => __( 'The app ID of your Instagram app. You find it in the Meta App Dashboard, in the section "API setup with Instagram login".', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'app_secret',
				'type'    => 'text',
				'label'   => __( 'Instagram app secret', 'ux-studio' ),
				'help'    => __( 'Stored encrypted. Leave blank to keep the current secret.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'youtube_api_key',
				'type'    => 'text',
				'label'   => __( 'YouTube API key', 'ux-studio' ),
				'help'    => __( 'Optional. Without it a channel shows its 15 latest videos and no subscriber count. Stored encrypted; leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'sync_interval',
				'type'    => 'select',
				'label'   => __( 'Sync interval', 'ux-studio' ),
				'help'    => __( 'How often posts are refreshed via WP-Cron.', 'ux-studio' ),
				'default' => 'hourly',
				'options' => array(
					'hourly'     => __( 'Hourly', 'ux-studio' ),
					'twicedaily' => __( 'Twice daily', 'ux-studio' ),
					'daily'      => __( 'Daily', 'ux-studio' ),
				),
			),
			array(
				'key'     => 'sync_limit',
				'type'    => 'number',
				'label'   => __( 'Items per sync', 'ux-studio' ),
				'help'    => __( 'Maximum number of recent posts pulled from each source per sync (1-100).', 'ux-studio' ),
				'default' => 25,
			),
		);
	}

	/**
	 * Intercept the app secret before it reaches the plain settings option;
	 * reschedule cron if the interval changed. Everything else goes through the
	 * normal schema-based save.
	 *
	 * @param array $input Raw input.
	 */
	public function save_settings( array $input ): array {
		if ( array_key_exists( 'app_secret', $input ) && '' !== (string) $input['app_secret'] ) {
			Security::store_secret( self::SECRET_APP_SECRET, (string) $input['app_secret'] );
		}
		unset( $input['app_secret'] );
		if ( array_key_exists( 'youtube_api_key', $input ) && '' !== trim( (string) $input['youtube_api_key'] ) ) {
			Security::store_secret( self::SECRET_YOUTUBE_KEY, trim( (string) $input['youtube_api_key'] ) );
		}
		unset( $input['youtube_api_key'] );

		$values = parent::save_settings( $input );

		$this->reschedule();

		return $values;
	}

	/**
	 * Never leak secrets back to the client; expose only booleans.
	 */
	public function settings_values(): array {
		$values                   = parent::settings_values();
		$values['app_secret']      = '';
		$values['has_app_secret']  = '' !== Security::get_secret( self::SECRET_APP_SECRET );
		$values['youtube_api_key'] = '';
		return $values;
	}

	// ─── Connection / OAuth ─────────────────────────────────────────────

	/**
	 * Connection + module status for the SPA header.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$connection = $this->get_connection();
		$app_id     = (string) $this->settings->get( 'app_id', '' );

		return array(
			'connected'             => '' !== $this->get_token() && ! empty( $connection ),
			'username'              => (string) ( $connection['username'] ?? '' ),
			'account_type'          => (string) ( $connection['account_type'] ?? '' ),
			'connected_at'          => (string) ( $connection['connected_at'] ?? '' ),
			'token_expires_at'      => (string) ( $connection['token_expires_at'] ?? '' ),
			'has_app_id'            => '' !== $app_id,
			'has_app_secret'        => '' !== Security::get_secret( self::SECRET_APP_SECRET ),
			'media_count'           => $this->media_count( 'instagram' ),
			'has_youtube_key'       => '' !== Security::get_secret( self::SECRET_YOUTUBE_KEY ),
			'ca_active'             => Gateway::is_active(),
			'redirect_uri'          => $this->redirect_uri(),
			'mode'                  => $this->connect_mode(),
		);
	}

	/**
	 * How "Connect Instagram" works on this site: 'own' (the admin filled in their own Meta app), 'central'
	 * (the UX1 app, signed in through UX1 Network app), 'paused' (the link to it is paused) or 'none'.
	 */
	private function connect_mode(): string {
		if ( '' !== (string) $this->settings->get( 'app_id', '' ) && '' !== Security::get_secret( self::SECRET_APP_SECRET ) ) {
			return 'own';
		}
		if ( Gateway::is_active() ) {
			return 'central';
		}
		return Gateway::is_paired() ? 'paused' : 'none';
	}

	/**
	 * Build the browser authorization URL.
	 *
	 * @return array{auth_url:string}|WP_Error
	 */
	public function build_auth_url() {
		$mode = $this->connect_mode();
		if ( 'none' === $mode ) {
			return new WP_Error(
				'uxstudio_ig_not_configured',
				__( 'Connect this site to UX1 Network app first, or enter your own Instagram app.', 'ux-studio' ),
				array( 'status' => 400 )
			);
		}

		if ( 'paused' === $mode ) {
			return Gateway::paused_error();
		}

		$state = bin2hex( random_bytes( 16 ) );
		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user_id' => get_current_user_id(),
				'mode'    => $mode,
			),
			self::STATE_TTL
		);

		if ( 'own' === $mode ) {
			$app_id = (string) $this->settings->get( 'app_id', '' );
			return array( 'auth_url' => ( new InstagramClient() )->authorize_url( $app_id, $this->redirect_uri(), $state ) );
		}

		$answer = $this->broker(
			'start',
			array(
				// Through the public address: that is the one UX1 Network app knows; wp-admin may live elsewhere.
				'return_url' => add_query_arg( self::RETURN_ARG, '1', home_url( '/' ) ),
				'state'      => $state,
			)
		);
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}

		return array( 'auth_url' => (string) ( $answer['auth_url'] ?? '' ) );
	}

	/**
	 * Signed call to the Instagram broker of UX1 Network app.
	 *
	 * @param string               $action 'start' or 'claim'.
	 * @param array<string, mixed> $body   Request body.
	 * @return array<string, mixed>|WP_Error
	 */
	private function broker( string $action, array $body ) {
		$response = Gateway::post(
			'instagram_broker',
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
	 * The return from UX1 Network app lands on the public address; pass it on to the admin handler, which
	 * checks the user and the one-shot state. Nothing is done with the values here.
	 */
	public function forward_broker_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only forwarded, verified by handle_oauth_return().
		if ( ! isset( $_GET[ self::RETURN_ARG ] ) ) {
			return;
		}
		$args = array();
		foreach ( array( 'state', 'ticket', 'error' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$args[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) );
			}
		}
		// phpcs:enable
		nocache_headers();
		wp_redirect( add_query_arg( $args, $this->redirect_uri() ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- own admin URL.
		exit;
	}

	/**
	 * OAuth redirect handler (admin_post). Verifies state, obtains the long-lived token (from UX1 Network app,
	 * or from Instagram when the site has its own app), stores it encrypted and records the connection,
	 * then redirects back to the SPA. Never fatals.
	 */
	public function handle_oauth_return(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ux-studio' ) );
		}

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['state'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['error'] ) ) : '';

		if ( '' !== $error ) {
			$this->oauth_fail( $error );
		}

		$stored = '' === $state ? false : get_transient( self::STATE_PREFIX . $state );
		if ( ! is_array( $stored ) ) {
			$this->oauth_fail( 'bad_state' );
		}
		delete_transient( self::STATE_PREFIX . $state );

		if ( (int) ( $stored['user_id'] ?? 0 ) !== get_current_user_id() ) {
			$this->oauth_fail( 'user_mismatch' );
		}

		if ( 'social' === ( $stored['mode'] ?? '' ) ) {
			$ticket = isset( $_GET['ticket'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ticket'] ) ) : '';
			$added  = $this->claim_social( (string) ( $stored['network'] ?? '' ), $ticket );
			if ( $added instanceof WP_Error ) {
				$this->oauth_fail( $added->get_error_code() );
			}
			wp_safe_redirect( admin_url( 'admin.php?page=ux-studio&social_connected=1' ) . '#/module?id=instagram-feed' );
			exit;
		}

		$account = 'central' === ( $stored['mode'] ?? '' ) ? $this->claim_account() : $this->exchange_account();
		if ( $account instanceof WP_Error ) {
			$this->oauth_fail( $account->get_error_code() );
		}

		Security::store_secret( self::SECRET_TOKEN, $account['access_token'] );

		$this->set_connection(
			array(
				'ig_user_id'       => $account['ig_user_id'],
				'username'         => $account['username'],
				'account_type'     => $account['account_type'],
				'connected_at'     => current_time( 'mysql', true ),
				'token_expires_at' => $account['expires_in'] > 0 ? gmdate( 'Y-m-d H:i:s', time() + $account['expires_in'] ) : '',
			)
		);

		ActivityLog::log( 'instagram-feed', 'connected', 'account', 0, array( 'username' => $account['username'] ) );

		wp_safe_redirect( admin_url( 'admin.php?page=ux-studio&ig_connected=1' ) . '#/module?id=instagram-feed' );
		exit;
	}

	/**
	 * Fetch the account UX1 Network app signed in, with the one-time ticket from the return address.
	 *
	 * @return array{access_token:string,expires_in:int,ig_user_id:string,username:string,account_type:string}|WP_Error
	 */
	private function claim_account() {
		$ticket = isset( $_GET['ticket'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ticket'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-shot state is checked by the caller.
		$answer = $this->broker( 'claim', array( 'ticket' => $ticket ) );
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}
		if ( empty( $answer['access_token'] ) ) {
			return new WP_Error( 'uxstudio_ig_no_token', __( 'Instagram did not return an access token.', 'ux-studio' ) );
		}

		return array(
			'access_token' => (string) $answer['access_token'],
			'expires_in'   => (int) ( $answer['expires_in'] ?? 0 ),
			'ig_user_id'   => (string) ( $answer['ig_user_id'] ?? '' ),
			'username'     => (string) ( $answer['username'] ?? '' ),
			'account_type' => (string) ( $answer['account_type'] ?? '' ),
		);
	}

	/**
	 * Own-app flow: exchange the authorization code with Instagram directly.
	 *
	 * @return array{access_token:string,expires_in:int,ig_user_id:string,username:string,account_type:string}|WP_Error
	 */
	private function exchange_account() {
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-shot state is checked by the caller.
		if ( '' === $code ) {
			return new WP_Error( 'missing_params', __( 'Instagram did not return an access token.', 'ux-studio' ) );
		}

		$app_id     = (string) $this->settings->get( 'app_id', '' );
		$app_secret = Security::get_secret( self::SECRET_APP_SECRET );
		$client     = new InstagramClient();

		$short = $client->exchange_code( $app_id, $app_secret, $this->redirect_uri(), $code );
		if ( $short instanceof WP_Error ) {
			return $short;
		}

		$long = $client->exchange_long_lived( $app_secret, $short['access_token'] );
		// Long-lived exchange failing is non-fatal - fall back to the short token.
		$token      = $long instanceof WP_Error ? $short['access_token'] : $long['access_token'];
		$expires_in = $long instanceof WP_Error ? 0 : $long['expires_in'];

		$profile = $client->fetch_profile( $token );
		$profile = $profile instanceof WP_Error ? array() : $profile;

		return array(
			'access_token' => $token,
			'expires_in'   => $expires_in,
			'ig_user_id'   => (string) ( $profile['id'] ?? $short['user_id'] ),
			'username'     => (string) ( $profile['username'] ?? '' ),
			'account_type' => (string) ( $profile['account_type'] ?? '' ),
		);
	}

	/**
	 * Redirect back to the SPA with an error code and stop. Never returns.
	 *
	 * @param string $code Short error code.
	 */
	private function oauth_fail( string $code ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=ux-studio&ig_error=' . rawurlencode( $code ) ) . '#/module?id=instagram-feed' );
		exit;
	}

	/**
	 * Disconnect: forget the token + connection and clear cached media.
	 *
	 * @return array{connected:bool}
	 */
	public function disconnect(): array {
		Security::store_secret( self::SECRET_TOKEN, '' );
		delete_option( self::OPTION_CONNECTION );

		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}uxstudio_instagram_media", array( 'source_key' => 'instagram' ), array( '%s' ) );

		ActivityLog::log( 'instagram-feed', 'disconnected', 'account', 0 );

		return array( 'connected' => false );
	}

	// ─── Sync ────────────────────────────────────────────────────────────

	/**
	 * Pull recent media from Instagram and upsert/sideload it locally.
	 *
	 * @return array{fetched:int,new:int,updated:int,failed:int}|WP_Error
	 */
	public function sync() {
		$total  = array( 'fetched' => 0, 'new' => 0, 'updated' => 0, 'failed' => 0 );
		$error  = null;
		$worked = false;
		$keys   = array_keys( SourceStore::all() );
		if ( '' !== $this->get_token() ) {
			array_unshift( $keys, 'instagram' );
		}
		if ( ! $keys ) {
			return new WP_Error( 'uxstudio_ig_not_connected', __( 'No source is connected. Add one first.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		foreach ( $keys as $key ) {
			$stats = 'instagram' === $key ? $this->sync_instagram() : $this->sync_source( $key );
			if ( $stats instanceof WP_Error ) {
				$error = $stats;
				++$total['failed'];
				continue;
			}
			$worked = true;
			foreach ( $total as $name => $value ) {
				$total[ $name ] = $value + $stats[ $name ];
			}
		}
		return ! $worked && $error ? $error : $total;
	}

	/**
	 * Pull recent media of the Instagram account.
	 *
	 * @return array{fetched:int,new:int,updated:int,failed:int}|WP_Error
	 */
	private function sync_instagram() {
		$token = $this->get_token();
		if ( '' === $token ) {
			return new WP_Error(
				'uxstudio_ig_not_connected',
				__( 'No Instagram account connected. Connect an account first.', 'ux-studio' ),
				array( 'status' => 400 )
			);
		}

		$limit = max( 1, min( 100, (int) $this->settings->get( 'sync_limit', 25 ) ) );
		$items = ( new InstagramClient() )->fetch_media( $token, $limit );
		if ( $items instanceof WP_Error ) {
			ActivityLog::log( 'instagram-feed', 'sync_error', 'account', 0, array( 'message' => $items->get_error_message() ) );
			return $items;
		}

		$this->sync_profile( $token );

		$stats = array(
			'fetched' => count( $items ),
			'new'     => 0,
			'updated' => 0,
			'failed'  => 0,
		);

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				++$stats['failed'];
				continue;
			}
			try {
				$result = $this->upsert_media( $item );
				if ( 'new' === $result ) {
					++$stats['new'];
				} elseif ( 'updated' === $result ) {
					++$stats['updated'];
				}
			} catch ( \Throwable $e ) {
				++$stats['failed'];
			}
		}

		ActivityLog::log( 'instagram-feed', 'sync', 'account', 0, $stats );

		return $stats;
	}

	/**
	 * Refresh the name, counters and picture shown in feed headers. A failure
	 * keeps what is already stored.
	 *
	 * @param string $token Access token.
	 */
	private function sync_profile( string $token ): void {
		$profile = ( new InstagramClient() )->fetch_profile_details( $token );
		if ( $profile instanceof WP_Error ) {
			return;
		}
		$connection = $this->get_connection();
		foreach ( array( 'name', 'media_count', 'followers_count', 'follows_count' ) as $key ) {
			if ( isset( $profile[ $key ] ) ) {
				$connection[ $key ] = 'name' === $key ? sanitize_text_field( (string) $profile[ $key ] ) : (int) $profile[ $key ];
			}
		}
		$picture = (string) ( $profile['profile_picture_url'] ?? '' );
		if ( '' !== $picture ) {
			// The address is signed and changes; its path changes only with the picture.
			$avatar = $this->sideload( $picture, 'avatar-' . md5( (string) wp_parse_url( $picture, PHP_URL_PATH ) ) );
			if ( $avatar ) {
				$connection['avatar_id'] = $avatar;
			}
		}
		$this->set_connection( $connection );
	}

	/**
	 * Cron callback: refresh a soon-to-expire token, then sync.
	 */
	public function cron_run(): void {
		$this->maybe_refresh_token();
		$result = $this->sync();
		unset( $result );
	}

	/**
	 * Refresh the long-lived token when it is within 14 days of expiry.
	 */
	private function maybe_refresh_token(): void {
		$token = $this->get_token();
		if ( '' === $token ) {
			return;
		}
		$connection = $this->get_connection();
		$expires    = (string) ( $connection['token_expires_at'] ?? '' );
		if ( '' === $expires ) {
			return;
		}
		$expires_ts = strtotime( $expires . ' UTC' );
		if ( false === $expires_ts || $expires_ts - time() > 14 * DAY_IN_SECONDS ) {
			return;
		}

		$refreshed = ( new InstagramClient() )->refresh( $token );
		if ( $refreshed instanceof WP_Error ) {
			return;
		}
		Security::store_secret( self::SECRET_TOKEN, $refreshed['access_token'] );
		$connection['token_expires_at'] = $refreshed['expires_in'] > 0
			? gmdate( 'Y-m-d H:i:s', time() + $refreshed['expires_in'] )
			: $expires;
		$this->set_connection( $connection );
	}

	// ─── Media persistence + sideload ─────────────────────────────────────

	/**
	 * Upsert one Graph media item by its instagram id, sideloading assets.
	 *
	 * @param array $item Raw Graph API item.
	 * @return 'new'|'updated'|'skip'
	 */
	private function upsert_media( array $item ): string {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_instagram_media";

		$instagram_id = (string) ( $item['id'] ?? '' );
		if ( '' === $instagram_id ) {
			return 'skip';
		}

		$type          = (string) ( $item['media_type'] ?? 'IMAGE' );
		$media_url     = (string) ( $item['media_url'] ?? '' );
		$thumbnail_url = (string) ( $item['thumbnail_url'] ?? '' );
		$permalink     = (string) ( $item['permalink'] ?? '' );
		$caption       = isset( $item['caption'] ) ? (string) $item['caption'] : '';
		$hashtags      = $this->extract_hashtags( $caption );

		$timestamp = isset( $item['timestamp'] ) ? strtotime( (string) $item['timestamp'] ) : false;
		$mysql_ts  = $timestamp ? gmdate( 'Y-m-d H:i:s', $timestamp ) : null;

		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, attachment_id, video_attachment_id FROM {$table} WHERE source_key = 'instagram' AND instagram_id = %s", $instagram_id ),
			ARRAY_A
		);
		$is_new = null === $existing;

		// Sideload only when we do not yet have a local attachment.
		$attachment_id       = (int) ( $existing['attachment_id'] ?? 0 );
		$video_attachment_id = (int) ( $existing['video_attachment_id'] ?? 0 );

		if ( 0 === $attachment_id ) {
			if ( ( 'VIDEO' === $type || 'REELS' === $type ) && '' !== $thumbnail_url ) {
				$attachment_id = (int) $this->sideload( $thumbnail_url, $instagram_id . '-thumb' );
			} elseif ( '' !== $media_url ) {
				$attachment_id = (int) $this->sideload( $media_url, $instagram_id );
			}
		}
		if ( 0 === $video_attachment_id && ( 'VIDEO' === $type || 'REELS' === $type ) && '' !== $media_url ) {
			$video_attachment_id = (int) $this->sideload( $media_url, $instagram_id . '-video' );
		}

		$row = array(
			'instagram_id'        => $instagram_id,
			'media_type'          => $type,
			'media_url'           => esc_url_raw( $media_url ),
			'thumbnail_url'       => esc_url_raw( $thumbnail_url ),
			'permalink'           => esc_url_raw( $permalink ),
			'caption'             => '' !== $caption ? $caption : null,
			'hashtags'            => empty( $hashtags ) ? null : wp_json_encode( $hashtags ),
			'attachment_id'       => $attachment_id,
			'video_attachment_id' => $video_attachment_id,
			'media_timestamp'     => $mysql_ts,
			'like_count'          => isset( $item['like_count'] ) ? (int) $item['like_count'] : null,
			'comments_count'      => isset( $item['comments_count'] ) ? (int) $item['comments_count'] : null,
			'synced_at'           => current_time( 'mysql', true ),
		);

		if ( $is_new ) {
			$wpdb->insert( $table, $row );
			return 'new';
		}

		$wpdb->update( $table, $row, array( 'id' => (int) $existing['id'] ) );
		return 'updated';
	}

	/**
	 * Download a remote URL into the media library once (deduped by slug meta),
	 * returning its attachment id or 0 on failure.
	 *
	 * @param string $url  Remote URL.
	 * @param string $slug Stable per-item slug.
	 */
	private function sideload( string $url, string $slug ): int {
		if ( '' === $url ) {
			return 0;
		}

		global $wpdb;
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				self::META_IG_ID,
				$slug
			)
		);
		if ( $existing ) {
			return (int) $existing;
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return 0;
		}
		if ( (int) filesize( $tmp ) > self::MAX_BYTES ) {
			wp_delete_file( $tmp );
			return 0;
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		// Some CDNs end their addresses in ".image" and the like, which WordPress refuses as a file type.
		if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'mov' ), true ) ) {
			$ext = 'jpg';
		}
		$file = array(
			'name'     => 'social-' . preg_replace( '/[^a-z0-9\-_]/i', '', $slug ) . '.' . $ext,
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload( $file, 0 );
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $tmp );
			return 0;
		}

		update_post_meta( $attachment_id, self::META_IG_ID, $slug );
		update_post_meta( $attachment_id, self::META_SOURCE, esc_url_raw( $url ) );

		return (int) $attachment_id;
	}

	// ─── Media queries (admin + frontend) ─────────────────────────────────

	/**
	 * Cached media rows, newest first.
	 *
	 * @param int  $limit          Max rows.
	 * @param bool $include_hidden Include rows flagged hidden.
	 * @return array<int, array<string, mixed>>
	 */
	public function list_media( int $limit = 60, bool $include_hidden = true ): array {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_instagram_media";
		$limit = max( 1, min( 200, $limit ) );

		$where = $include_hidden ? '1=1' : 'is_hidden = 0';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY media_timestamp DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit
			),
			ARRAY_A
		);

		return array_map( array( $this, 'format_media_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Total cached media count.
	 */
	private function media_count( string $source = '' ): int {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_instagram_media";
		if ( '' === $source ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE source_key = %s", $source ) );
	}

	/**
	 * Toggle a cached media item's hidden flag.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function toggle_hidden( int $id ) {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_instagram_media";
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Media item not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$wpdb->update( $table, array( 'is_hidden' => (int) $row['is_hidden'] ? 0 : 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return $this->format_media_row( (array) $row );
	}

	// ─── Feeds (display definitions) ───────────────────────────────────────

	/**
	 * All feed definitions, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_feeds(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT id, created_at, name, settings FROM {$wpdb->prefix}uxstudio_instagram_feeds ORDER BY id DESC",
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		return array_map( array( $this, 'format_feed_row' ), $rows );
	}

	/**
	 * Create a feed.
	 *
	 * @param string $name   Feed label.
	 * @param array  $config Raw display config.
	 * @return array<string, mixed>
	 */
	public function create_feed( string $name, array $config ): array {
		global $wpdb;
		$wpdb->insert(
			"{$wpdb->prefix}uxstudio_instagram_feeds",
			array(
				'created_at' => current_time( 'mysql', true ),
				'name'       => mb_substr( sanitize_text_field( $name ), 0, 255 ),
				'settings'   => wp_json_encode( FeedRenderer::normalize( $this->guard_script( $config, '' ) ) ),
			),
			array( '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		ActivityLog::log( 'instagram-feed', 'feed_created', 'feed', $id );
		return (array) $this->get_feed( $id );
	}

	/**
	 * Update a feed.
	 *
	 * @param int    $id     Feed id.
	 * @param string $name   Feed label.
	 * @param array  $config Raw display config.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_feed( int $id, string $name, array $config ) {
		$current = $this->get_feed( $id );
		if ( null === $current ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Feed not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		global $wpdb;
		$wpdb->update(
			"{$wpdb->prefix}uxstudio_instagram_feeds",
			array(
				'name'     => mb_substr( sanitize_text_field( $name ), 0, 255 ),
				'settings' => wp_json_encode( FeedRenderer::normalize( $this->guard_script( $config, (string) $current['config']['custom_js'] ) ) ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		ActivityLog::log( 'instagram-feed', 'feed_updated', 'feed', $id );
		return (array) $this->get_feed( $id );
	}

	/**
	 * A script on a public page needs the same right as writing one into a post.
	 *
	 * @param array  $config Submitted config.
	 * @param string $stored Script saved before.
	 * @return array
	 */
	private function guard_script( array $config, string $stored ): array {
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$config['custom_js'] = $stored;
		}
		return $config;
	}

	/**
	 * Delete a feed.
	 *
	 * @param int $id Feed id.
	 * @return array{deleted:int}|WP_Error
	 */
	public function delete_feed( int $id ) {
		if ( null === $this->get_feed( $id ) ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Feed not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}uxstudio_instagram_feeds", array( 'id' => $id ), array( '%d' ) );
		ActivityLog::log( 'instagram-feed', 'feed_deleted', 'feed', $id );
		return array( 'deleted' => $id );
	}

	/**
	 * One feed by id.
	 *
	 * @param int $id Feed id.
	 */
	public function get_feed( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, created_at, name, settings FROM {$wpdb->prefix}uxstudio_instagram_feeds WHERE id = %d", $id ),
			ARRAY_A
		);
		return is_array( $row ) ? $this->format_feed_row( $row ) : null;
	}

	// ─── Shortcode / rendering ─────────────────────────────────────────────

	/**
	 * Frontend shortcode: [uxstudio_instagram id="1" theme="grid" limit="12"].
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'               => 0,
				'theme'            => '',
				'limit'            => 0,
				'cols'             => 0,
				'gap'              => -1,
				'show_caption'     => '',
				'show_likes'       => '',
				'show_follow'      => '',
				'include_hashtags' => '',
				'exclude_hashtags' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'uxstudio_instagram'
		);

		// Resolve the feed config: explicit id, else the first feed, else defaults.
		$config = null;
		$id     = (int) $atts['id'];
		if ( $id > 0 ) {
			$feed = $this->get_feed( $id );
			$config = $feed ? $feed['config'] : null;
		} else {
			$feeds  = $this->list_feeds();
			// Without a saved feed the shortcode shows everything that is connected.
			$config = ! empty( $feeds ) ? $feeds[0]['config'] : FeedRenderer::normalize( array( 'sources' => '' ) );
		}

		if ( null === $config ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<div class="uxstudio-ig-empty">' . esc_html__( 'Feed not found. Create one in the Social Feed screen.', 'ux-studio' ) . '</div>';
			}
			return '';
		}

		// Inline overrides.
		if ( in_array( $atts['theme'], FeedRenderer::THEMES, true ) ) {
			$config['theme'] = (string) $atts['theme'];
		}
		if ( (int) $atts['limit'] > 0 ) {
			$config['item_limit'] = (int) $atts['limit'];
		}
		if ( (int) $atts['cols'] > 0 ) {
			$config['cols_desktop'] = (int) $atts['cols'];
			$config['cols_mode']    = 'manual';
		}
		if ( (int) $atts['gap'] >= 0 ) {
			$config['gap_px'] = (int) $atts['gap'];
		}
		if ( '' !== $atts['show_caption'] ) {
			$config['show_caption'] = (bool) filter_var( $atts['show_caption'], FILTER_VALIDATE_BOOLEAN );
		}
		if ( '' !== $atts['show_likes'] ) {
			$config['show_likes']    = (bool) filter_var( $atts['show_likes'], FILTER_VALIDATE_BOOLEAN );
			$config['show_comments'] = $config['show_likes'];
		}
		if ( '' !== $atts['show_follow'] ) {
			$config['show_follow'] = (bool) filter_var( $atts['show_follow'], FILTER_VALIDATE_BOOLEAN );
		}
		if ( '' !== $atts['include_hashtags'] ) {
			$config['include_hashtags'] = (string) $atts['include_hashtags'];
		}
		if ( '' !== $atts['exclude_hashtags'] ) {
			$config['exclude_hashtags'] = (string) $atts['exclude_hashtags'];
		}

		// Asking for text or counters on a picture-only feed needs a style that draws them.
		if ( 'clean' === $config['post_style'] ) {
			if ( '' !== $atts['show_caption'] && $config['show_caption'] ) {
				$config['post_style'] = 'caption';
			} elseif ( '' !== $atts['show_likes'] && $config['show_likes'] ) {
				$config['post_style'] = 'overlay';
			}
		}

		return $this->render_feed( $config );
	}

	/**
	 * Render a feed config to HTML from the local media cache.
	 *
	 * @param array $config Normalized feed config.
	 */
	private function render_feed( array $config ): string {
		$items = $this->query_feed_items( $config );

		if ( empty( $items ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<div class="uxstudio-ig-empty">' . esc_html__( 'This feed has no posts yet. Connect a source and run a sync in the Social Feed screen.', 'ux-studio' ) . '</div>';
			}
			return '';
		}

		$language = (string) $config['language'];
		$switched = 'auto' !== $language && $language !== determine_locale() && switch_to_locale( $language );
		$sources  = $this->feed_sources( $config );
		$markup   = FeedRenderer::render( $config, $this->display_items( $items, $sources ), $sources );
		if ( $switched ) {
			restore_previous_locale();
		}

		$style = '';
		if ( ! self::$style_printed ) {
			self::$style_printed = true;
			$style = '<style id="uxstudio-instagram-css">' . FeedRenderer::stylesheet() . '</style>';
		}
		wp_enqueue_script( self::SCRIPT_HANDLE, $this->script_url(), array(), $this->script_version(), true );

		return $style . $markup;
	}

	/**
	 * A standalone HTML page of an unsaved feed for the editor. Sample posts
	 * stand in until the account has been synced.
	 *
	 * @param array $config Raw feed config.
	 * @return array{html:string,sample:bool,can_script:bool}
	 */
	public function preview( array $config ): array {
		$config  = FeedRenderer::normalize( $config );
		// The preview frame cannot show instagram.com itself.
		if ( 'same_tab' === $config['click'] ) {
			$config['click'] = 'new_tab';
		}
		$sources = $this->feed_sources( $config );
		$rows    = $this->query_feed_items( $config );
		$sample  = ! $rows && ! $this->has_cached_media( $config );
		$items   = $this->display_items( $rows, $sources );

		if ( $sample ) {
			// Stand-ins for the networks the feed asks for, so a template can be judged before connecting.
			$wanted   = $this->wanted_networks( $config );
			$profiles = array();
			foreach ( $wanted as $network ) {
				$profiles[ $network ] = self::profile_shape(
					$network,
					array(
						'username'  => 'your.account',
						'name'      => __( 'Sample profile', 'ux-studio' ),
						'url'       => 'https://www.' . $network . '.com/',
						'posts'     => 128,
						'followers' => 2450,
						'follows'   => 'instagram' === $network || 'tiktok' === $network ? 180 : null,
					)
				);
			}
			$sources = $sources ? $sources : $profiles;
			$items   = $this->sample_items( min( FeedRenderer::reveals_more( $config ) ? $config['item_limit'] * 2 : $config['item_limit'], 24 ), $sources );
		}

		// A script is not run for someone who could not have saved it.
		$config   = $this->guard_script( $config, '' );
		$language = (string) $config['language'];
		$switched = 'auto' !== $language && $language !== determine_locale() && switch_to_locale( $language );
		$body     = $items
			? FeedRenderer::render( $config, $items, $sources )
			: '<p>' . esc_html__( 'No post matches these filters.', 'ux-studio' ) . '</p>';
		if ( $switched ) {
			restore_previous_locale();
		}

		return array(
			'html'   => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
				. '<style>body{margin:0;padding:24px;background:#fff;font:15px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#17171a}a{color:#2271b1}' . FeedRenderer::stylesheet() . '</style></head><body>'
				. $body
				. '<script src="' . esc_url( add_query_arg( 'ver', $this->script_version(), $this->script_url() ) ) . '"></script></body></html>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- standalone preview document.
			'sample'     => $sample,
			'can_script' => current_user_can( 'unfiltered_html' ),
		);
	}

	/**
	 * Changes with the file too, so a browser never pairs new markup with an old script.
	 */
	private function script_version(): string {
		return UXSTUDIO_VERSION . '-' . (int) filemtime( __DIR__ . '/assets/feed.js' );
	}

	/**
	 * Address of the frontend script.
	 */
	private function script_url(): string {
		return UXSTUDIO_URL . 'includes/Modules/InstagramFeed/assets/feed.js';
	}

	/**
	 * Keys chosen in a feed; empty means every connected source. A bare network name stands for all of its
	 * sources (templates say "YouTube" before any channel exists); a name matching nothing stays, so such a
	 * feed shows nothing rather than everything.
	 *
	 * @param array $config Config.
	 * @return array<int, string>
	 */
	private function chosen_keys( array $config ): array {
		$keys = array();
		$all  = array_keys( SourceStore::all() );
		foreach ( array_filter( explode( ',', (string) $config['sources'] ) ) as $key ) {
			$matching = array_filter( $all, static fn ( string $stored ): bool => 0 === strpos( $stored, $key . '-' ) );
			$keys     = array_merge( $keys, $matching ? array_values( $matching ) : array( $key ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Profiles of the sources a feed draws from, in the order chosen.
	 *
	 * @param array $config Config.
	 * @return array<string, array<string, mixed>>
	 */
	private function feed_sources( array $config ): array {
		$all  = $this->source_profiles();
		$keys = $this->chosen_keys( $config );
		if ( ! $keys ) {
			return $all;
		}
		$chosen = array();
		foreach ( $keys as $key ) {
			if ( isset( $all[ $key ] ) ) {
				$chosen[ $key ] = $all[ $key ];
			}
		}
		return $chosen;
	}

	/**
	 * Networks a feed without content asks for, taken from the chosen keys.
	 *
	 * @param array $config Config.
	 * @return array<int, string>
	 */
	private function wanted_networks( array $config ): array {
		$networks = array();
		foreach ( $this->chosen_keys( $config ) as $key ) {
			$network = strtok( $key, '-' );
			if ( in_array( $network, Networks::ALL, true ) ) {
				$networks[] = $network;
			}
		}
		return $networks ? array_values( array_unique( $networks ) ) : array( 'instagram' );
	}

	/**
	 * Whether the chosen sources have anything cached (filters may still hide all of it).
	 *
	 * @param array $config Config.
	 */
	private function has_cached_media( array $config ): bool {
		$keys = $this->chosen_keys( $config );
		if ( ! $keys ) {
			return $this->media_count() > 0;
		}
		foreach ( $keys as $key ) {
			if ( $this->media_count( $key ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Media rows in the shape the renderer takes. Videos play from the local copy, or embedded from the network.
	 *
	 * @param array $rows    Formatted media rows.
	 * @param array $sources Profiles by source key.
	 * @return array<int, array<string, mixed>>
	 */
	private function display_items( array $rows, array $sources ): array {
		$items = array();
		foreach ( $rows as $item ) {
			$key     = (string) $item['source_key'];
			$video   = (int) $item['video_attachment_id'] > 0 ? wp_get_attachment_url( (int) $item['video_attachment_id'] ) : false;
			$items[] = array(
				'source'    => $key,
				'profile'   => $sources[ $key ] ?? self::profile_shape( (string) strtok( $key, '-' ), array() ),
				'image'     => $this->item_image_url( $item ),
				'video'     => $video ? $video : '',
				'embed'     => (string) $item['embed_url'],
				'permalink' => (string) $item['permalink'],
				'title'     => (string) $item['title'],
				'caption'   => (string) $item['caption'],
				'type'      => (string) $item['media_type'],
				'time'      => '' !== (string) $item['media_timestamp'] ? (int) strtotime( $item['media_timestamp'] . ' UTC' ) : 0,
				'likes'     => $item['like_count'],
				'comments'  => $item['comments_count'],
				'views'     => $item['view_count'],
				'duration'  => $item['duration'],
			);
		}
		return $items;
	}

	/**
	 * The connected Instagram account as shown in feed headers.
	 *
	 * @return array<string, mixed>
	 */
	private function instagram_profile(): array {
		$connection = $this->get_connection();
		$avatar     = ! empty( $connection['avatar_id'] ) ? wp_get_attachment_image_url( (int) $connection['avatar_id'], 'thumbnail' ) : false;
		$username   = (string) ( $connection['username'] ?? '' );

		return self::profile_shape(
			'instagram',
			array(
				'username'  => $username,
				'name'      => $connection['name'] ?? '',
				'avatar'    => $avatar ? $avatar : '',
				'url'       => '' !== $username ? 'https://www.instagram.com/' . $username : '',
				'posts'     => $connection['media_count'] ?? null,
				'followers' => $connection['followers_count'] ?? null,
				'follows'   => $connection['follows_count'] ?? null,
			)
		);
	}

	/**
	 * Placeholder posts for the preview of a feed with no media yet.
	 *
	 * @param int   $count   How many.
	 * @param array $sources Profiles by source key, taking turns.
	 * @return array<int, array<string, mixed>>
	 */
	private function sample_items( int $count, array $sources ): array {
		$colors = array( array( '#f9a8d4', '#7c3aed' ), array( '#fde68a', '#ea580c' ), array( '#a7f3d0', '#0f766e' ), array( '#bfdbfe', '#1d4ed8' ), array( '#fecaca', '#be123c' ), array( '#e9d5ff', '#4338ca' ) );
		$types  = array( 'IMAGE', 'CAROUSEL_ALBUM', 'IMAGE', 'VIDEO' );
		$keys   = array_keys( $sources );
		$items  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$key     = $keys[ $i % count( $keys ) ];
			$network = (string) $sources[ $key ]['network'];
			$video   = 'youtube' === $network || 'tiktok' === $network;
			$pair    = $colors[ $i % count( $colors ) ];
			$width   = 600;
			$height  = 'youtube' === $network ? 338 : array( 600, 750, 480 )[ $i % 3 ];
			$svg     = sprintf(
				'<svg xmlns="http://www.w3.org/2000/svg" width="%6$d" height="%1$d"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop stop-color="%2$s"/><stop offset="1" stop-color="%3$s"/></linearGradient></defs><rect width="%6$d" height="%1$d" fill="url(#g)"/><circle cx="%4$d" cy="%5$d" r="120" fill="#fff" opacity=".25"/></svg>',
				$height,
				$pair[0],
				$pair[1],
				150 + ( $i * 90 ) % 300,
				150 + ( $i * 60 ) % 200,
				$width
			);
			$items[] = array(
				'source'    => $key,
				'profile'   => $sources[ $key ],
				'image'     => 'data:image/svg+xml;base64,' . base64_encode( $svg ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- image data URI.
				'video'     => '',
				'embed'     => '',
				'permalink' => 'https://www.' . $network . '.com/',
				/* translators: %d: number of the sample post */
				'title'     => $video ? sprintf( __( 'Sample video %d', 'ux-studio' ), $i + 1 ) : '',
				'caption'   => __( 'Sample post. Your own photos and captions appear here after the first sync. #sample', 'ux-studio' ),
				'type'      => $video ? 'VIDEO' : $types[ $i % count( $types ) ],
				'time'      => time() - $i * 3 * DAY_IN_SECONDS,
				'likes'     => 340 - $i * 7,
				'comments'  => 24 - $i % 20,
				'views'     => $video ? 12500 - $i * 310 : null,
				'duration'  => $video ? 95 + $i * 37 : null,
			);
		}
		return $items;
	}

	/**
	 * Query + filter media rows for a feed config (media type + hashtags).
	 *
	 * @param array $config Normalized feed config.
	 * @return array<int, array<string, mixed>>
	 */
	private function query_feed_items( array $config ): array {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_instagram_media";

		$where  = array( 'is_hidden = 0' );
		$params = array();

		$keys = $this->chosen_keys( $config );
		if ( $keys ) {
			$where[] = 'source_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')';
			$params  = $keys;
		}

		$types = array_values( array_filter( array_map( 'trim', explode( ',', (string) $config['media_types'] ) ) ) );
		// All three switched on also covers posts that are text only.
		if ( ! empty( $types ) && array_diff( array( 'IMAGE', 'VIDEO', 'CAROUSEL_ALBUM' ), $types ) ) {
			if ( in_array( 'VIDEO', $types, true ) ) {
				$types[] = 'REELS';
			}
			$where[]  = 'media_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$params   = array_merge( $params, $types );
		}

		$limit    = max( 1, min( 200, (int) $config['item_limit'] ) );
		$params[] = FeedRenderer::reveals_more( $config ) ? max( $limit, FeedRenderer::LOAD_MORE_MAX ) : $limit;

		$orders = array(
			'newest'   => 'media_timestamp DESC, id DESC',
			'oldest'   => 'media_timestamp ASC, id ASC',
			'likes'    => 'like_count DESC, media_timestamp DESC',
			'comments' => 'comments_count DESC, media_timestamp DESC',
			'random'   => 'RAND()',
		);

		$sql  = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY ' . $orders[ $config['sort'] ] . ' LIMIT %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = array_map( array( $this, 'format_media_row' ), is_array( $rows ) ? $rows : array() );

		$include = $this->normalize_tags( (string) $config['include_hashtags'] );
		$exclude = $this->normalize_tags( (string) $config['exclude_hashtags'] );
		if ( empty( $include ) && empty( $exclude ) ) {
			return $rows;
		}

		return array_values(
			array_filter(
				$rows,
				static function ( array $item ) use ( $include, $exclude ): bool {
					$tags = array_map( 'strtolower', (array) $item['hashtags'] );
					if ( ! empty( $exclude ) && array_intersect( $tags, $exclude ) ) {
						return false;
					}
					if ( ! empty( $include ) && ! array_intersect( $tags, $include ) ) {
						return false;
					}
					return true;
				}
			)
		);
	}

	/**
	 * Best display URL for an item: local attachment, else CDN thumbnail/url.
	 *
	 * @param array $item Formatted media row.
	 */
	private function item_image_url( array $item ): string {
		$attachment_id = (int) $item['attachment_id'];
		if ( $attachment_id > 0 ) {
			$src = wp_get_attachment_image_url( $attachment_id, 'large' );
			if ( is_string( $src ) && '' !== $src ) {
				return $src;
			}
		}
		if ( '' !== (string) $item['thumbnail_url'] ) {
			return (string) $item['thumbnail_url'];
		}
		return (string) $item['media_url'];
	}

	// ─── Helpers ───────────────────────────────────────────────────────────

	/**
	 * Extract lowercased, unique hashtags from a caption.
	 *
	 * @param string $caption Caption text.
	 * @return array<int, string>
	 */
	private function extract_hashtags( string $caption ): array {
		if ( '' === $caption ) {
			return array();
		}
		preg_match_all( '/#([\p{L}0-9_]+)/u', $caption, $matches );
		return array_values( array_unique( array_map( 'mb_strtolower', $matches[1] ?? array() ) ) );
	}

	/**
	 * Normalize a comma list of hashtags for comparison.
	 *
	 * @param string $raw Raw comma list.
	 * @return array<int, string>
	 */
	private function normalize_tags( string $raw ): array {
		$parts = array_filter( array_map( static fn ( $t ) => strtolower( ltrim( trim( (string) $t ), '#' ) ), explode( ',', $raw ) ) );
		return array_values( $parts );
	}

	/**
	 * Format a raw media DB row for output.
	 *
	 * @param array $row Raw row.
	 * @return array<string, mixed>
	 */
	private function format_media_row( array $row ): array {
		$hashtags = array();
		if ( ! empty( $row['hashtags'] ) ) {
			$decoded  = json_decode( (string) $row['hashtags'], true );
			$hashtags = is_array( $decoded ) ? $decoded : array();
		}
		return array(
			'id'                  => (int) ( $row['id'] ?? 0 ),
			'source_key'          => (string) ( $row['source_key'] ?? 'instagram' ),
			'title'               => (string) ( $row['title'] ?? '' ),
			'embed_url'           => (string) ( $row['embed_url'] ?? '' ),
			'view_count'          => isset( $row['view_count'] ) ? (int) $row['view_count'] : null,
			'duration'            => isset( $row['duration'] ) ? (int) $row['duration'] : null,
			'instagram_id'        => (string) ( $row['instagram_id'] ?? '' ),
			'media_type'          => (string) ( $row['media_type'] ?? 'IMAGE' ),
			'media_url'           => (string) ( $row['media_url'] ?? '' ),
			'thumbnail_url'       => (string) ( $row['thumbnail_url'] ?? '' ),
			'permalink'           => (string) ( $row['permalink'] ?? '' ),
			'caption'             => isset( $row['caption'] ) ? (string) $row['caption'] : '',
			'hashtags'            => $hashtags,
			'attachment_id'       => (int) ( $row['attachment_id'] ?? 0 ),
			'video_attachment_id' => (int) ( $row['video_attachment_id'] ?? 0 ),
			'media_timestamp'     => (string) ( $row['media_timestamp'] ?? '' ),
			'like_count'          => isset( $row['like_count'] ) ? (int) $row['like_count'] : null,
			'comments_count'      => isset( $row['comments_count'] ) ? (int) $row['comments_count'] : null,
			'is_hidden'           => ! empty( $row['is_hidden'] ),
			'synced_at'           => (string) ( $row['synced_at'] ?? '' ),
		);
	}

	/**
	 * Format a raw feed DB row for output (decode config).
	 *
	 * @param array $row Raw row.
	 * @return array<string, mixed>
	 */
	private function format_feed_row( array $row ): array {
		$config = array();
		if ( ! empty( $row['settings'] ) ) {
			$decoded = json_decode( (string) $row['settings'], true );
			$config  = is_array( $decoded ) ? $decoded : array();
		}
		return array(
			'id'         => (int) ( $row['id'] ?? 0 ),
			'created_at' => (string) ( $row['created_at'] ?? '' ),
			'name'       => (string) ( $row['name'] ?? '' ),
			'config'     => FeedRenderer::normalize( $config ),
		);
	}

	/**
	 * Read the connection metadata (non-secret).
	 *
	 * @return array<string, mixed>
	 */
	private function get_connection(): array {
		$raw = get_option( self::OPTION_CONNECTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Persist connection metadata (non-secret).
	 *
	 * @param array $data Connection fields.
	 */
	private function set_connection( array $data ): void {
		update_option( self::OPTION_CONNECTION, $data, false );
	}

	/**
	 * Read the decrypted access token, if any.
	 */
	private function get_token(): string {
		return Security::get_secret( self::SECRET_TOKEN );
	}

	/**
	 * The OAuth redirect URI (must be registered in the Meta app).
	 */
	private function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=' . self::OAUTH_ACTION );
	}

	/**
	 * Schedule the sync cron if not already scheduled.
	 */
	private function ensure_schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$interval = $this->cron_interval();
			wp_schedule_event( time() + 300, $interval, self::CRON_HOOK );
		}
	}

	/**
	 * Reschedule the cron (called after the interval setting changes).
	 */
	private function reschedule(): void {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
		wp_schedule_event( time() + 300, $this->cron_interval(), self::CRON_HOOK );
	}

	/**
	 * Validated WP-Cron schedule slug from settings.
	 */
	private function cron_interval(): string {
		$interval = (string) $this->settings->get( 'sync_interval', 'hourly' );
		return in_array( $interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ? $interval : 'hourly';
	}
}
