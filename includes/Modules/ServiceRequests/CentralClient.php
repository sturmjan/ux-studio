<?php
/**
 * Signed HTTP client for UX1 Network app's ticket API.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ServiceRequests;

use UxStudio\Core\CentralApp\Gateway;
use UxStudio\Core\CentralApp\SiteIdentity;
use UxStudio\Core\CentralApp\SiteKey;
use UxStudio\Core\Security;
use UxStudio\Core\Settings;
use UxStudio\Modules\ContentSync\HmacAuth;
use UxStudio\Modules\ContentSync\Module as ContentSyncModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to `?page=ticket_api` on UX1 Network app.
 *
 * Deliberately reuses the EXISTING hub<->node credentials and signature
 * scheme rather than introducing a third channel:
 *   - secret: the node_api_key (ContentSyncModule::SECRET_NODE_KEY), the same
 *     shared key UX1 Network app already uses to call this site,
 *   - signature: HmacAuth::sign(), i.e.
 *     METHOD \n URL \n TIMESTAMP \n NONCE \n sha256(body).
 *
 * UX1 Network app verifies with HmacAuth::signWithNonce() and burns the
 * signature in its `hmac_nonces` table, so a captured request cannot be
 * replayed. Nothing here needs new pairing or a new key in settings.
 *
 * The URL that gets signed must be byte-identical to what UX1 Network app
 * reconstructs from its own $_SERVER['REQUEST_URI'] - that is why the query
 * string is built once, into a string, and both signed and sent as-is.
 */
final class CentralClient {

	private const TIMEOUT = 20;

	/** Transient: UX1 Network app does not know this unpaired site, so sending is paused for a day. */
	public const UNREGISTERED_FLAG = 'uxstudio_sr_unregistered';

	/**
	 * Is the channel usable at all? Paired (central URL + node key present), or - when the site is not paired -
	 * able to sign with its own key (setting "send_unpaired", on by default).
	 */
	public static function is_configured(): bool {
		return 'none' !== self::mode() && ! SiteIdentity::is_paused();
	}

	/**
	 * How calls are signed: 'paired' (HMAC with the shared key), 'identity' (Ed25519 key of the site, see
	 * CentralApp\SiteKey) or 'none'.
	 */
	public static function mode(): string {
		list( $url, $secret ) = self::credentials();
		if ( '' !== $url && '' !== $secret ) {
			return 'paired';
		}
		$settings = new Settings( 'uxstudio_service_requests' );
		if ( ! (bool) $settings->get( 'send_unpaired', true ) || ! SiteKey::available() || false !== get_transient( self::UNREGISTERED_FLAG ) ) {
			return 'none';
		}
		return 'identity';
	}

	/**
	 * Base URL of UX1 Network app. A site that is not paired uses the public address of the UX1 Network app
	 * (constant UXSTUDIO_CENTRAL_APP_URL or the filter uxstudio_central_app_url change it).
	 */
	public static function central_url(): string {
		$paired = self::credentials()[0];
		if ( '' !== $paired ) {
			return $paired;
		}
		$default = defined( 'UXSTUDIO_CENTRAL_APP_URL' ) ? (string) UXSTUDIO_CENTRAL_APP_URL : 'https://app.ux1.cz';
		return (string) apply_filters( 'uxstudio_central_app_url', $default );
	}

	/**
	 * Signature headers of a call, by mode. Both modes sign the same text (HmacAuth::canonical()).
	 *
	 * @param string $mode      paired|identity.
	 * @param string $secret    Shared key (paired mode).
	 * @param string $method    HTTP method.
	 * @param string $url       Full URL.
	 * @param string $raw       Raw body (file bytes for an upload).
	 * @param int    $timestamp Unix time.
	 * @param string $nonce     One-time value.
	 * @return array<string, string>
	 */
	private static function auth_headers( string $mode, string $secret, string $method, string $url, string $raw, int $timestamp, string $nonce ): array {
		$common = array(
			HmacAuth::HEADER_TIMESTAMP => (string) $timestamp,
			HmacAuth::HEADER_NONCE     => $nonce,
		);
		if ( 'identity' === $mode ) {
			return $common + array(
				'X-UX1-Identity-Key'       => SiteKey::public_key(),
				'X-UX1-Identity-Signature' => SiteKey::sign( HmacAuth::canonical( $method, $url, $raw, $timestamp, $nonce ) ),
			);
		}
		return $common + array( HmacAuth::HEADER_SIGNATURE => HmacAuth::sign( $method, $url, $raw, $timestamp, $nonce, $secret ) );
	}

	/**
	 * Signed call to the ticket API.
	 *
	 * @param string $action HTTP-level action (`create`, `message`, `list`, `detail`, `ping`).
	 * @param string $method HTTP method.
	 * @param array  $body   JSON body for writes (ignored for GET).
	 * @param array  $query  Extra query parameters.
	 * @return array<string, mixed>|WP_Error Decoded response, or an error.
	 */
	public static function call( string $action, string $method, array $body = array(), array $query = array() ) {
		$blocked = Gateway::guard();
		if ( null !== $blocked ) {
			return $blocked;
		}
		$mode = self::mode();
		if ( 'none' === $mode ) {
			return new WP_Error(
				'uxstudio_tickets_not_configured',
				__( 'The site is not paired with UX1 Network app and sending without pairing is off.', 'ux-studio' ),
				array( 'status' => 424 )
			);
		}
		$central_url = self::central_url();
		$secret      = 'paired' === $mode ? self::credentials()[1] : '';

		$method = strtoupper( $method );
		$query  = array_merge(
			array(
				'page'     => 'ticket_api',
				'action'   => $action,
				'site_url' => home_url( '/' ),
			),
			$query
		);

		$url = untrailingslashit( $central_url ) . '/?' . http_build_query( $query );
		$raw = 'GET' === $method ? '' : (string) wp_json_encode( SiteIdentity::with_site_id( $body ) );

		$timestamp = time();
		$nonce     = bin2hex( random_bytes( 8 ) );
		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array_merge(
				array( 'Content-Type' => 'application/json' ),
				self::auth_headers( $mode, $secret, $method, $url, $raw, $timestamp, $nonce ),
				Gateway::headers()
			),
		);
		if ( 'GET' !== $method ) {
			$args['body'] = $raw;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		Gateway::inspect( $code, $decoded );

		if ( $code < 200 || $code >= 300 || empty( $decoded['success'] ) ) {
			$message = (string) ( $decoded['error'] ?? '' );
			if ( '' === $message ) {
				/* translators: %d: HTTP status code */
				$message = sprintf( __( 'UX1 Network app returned HTTP %d.', 'ux-studio' ), $code );
			}
			// 4xx other than 429 is a permanent problem with THIS request
			// (bad payload, unknown site, wrong key). Retrying it on a timer
			// would just burn the queue forever, so the caller is told to stop.
			$permanent = $code >= 400 && $code < 500 && 429 !== $code;

			return new WP_Error(
				'uxstudio_tickets_http',
				$message,
				array(
					'status'    => $code,
					'permanent' => $permanent,
				)
			);
		}

		return $decoded;
	}

	/**
	 * Upload an attachment. The signature covers the RAW FILE BYTES, not the
	 * multipart body - PHP consumes the body for multipart requests, so
	 * php://input is empty on the receiving end. Same convention as the
	 * opposite direction (SyncClient::upload_file()).
	 *
	 * @param string $external_id Local request id as known to UX1 Network app.
	 * @param string $path        Absolute path of the file to send.
	 * @param string $filename    Name to show in the ticket.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function upload( string $external_id, string $path, string $filename ) {
		$blocked = Gateway::guard();
		if ( null !== $blocked ) {
			return $blocked;
		}
		$mode = self::mode();
		if ( 'none' === $mode ) {
			return new WP_Error( 'uxstudio_tickets_not_configured', __( 'Ticket sync is not configured.', 'ux-studio' ), array( 'status' => 424 ) );
		}
		$central_url = self::central_url();
		$secret      = 'paired' === $mode ? self::credentials()[1] : '';
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'uxstudio_tickets_file', __( 'Attachment is not readable.', 'ux-studio' ), array( 'status' => 400 ) );
		}

		$query = array(
			'page'     => 'ticket_api',
			'action'   => 'attachment',
			'site_url' => home_url( '/' ),
		);
		$url = untrailingslashit( $central_url ) . '/?' . http_build_query( $query );

		$bytes     = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$timestamp = time();
		$nonce     = bin2hex( random_bytes( 8 ) );

		$boundary = wp_generate_password( 24, false );
		$payload  = '';
		$payload .= '--' . $boundary . "\r\n";
		$payload .= 'Content-Disposition: form-data; name="external_id"' . "\r\n\r\n" . $external_id . "\r\n";
		$payload .= '--' . $boundary . "\r\n";
		$payload .= 'Content-Disposition: form-data; name="file"; filename="' . str_replace( '"', '', $filename ) . '"' . "\r\n";
		$payload .= 'Content-Type: application/octet-stream' . "\r\n\r\n";
		$payload .= $bytes . "\r\n";
		$payload .= '--' . $boundary . "--\r\n";

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 45,
				'headers' => array_merge(
					array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
					self::auth_headers( $mode, $secret, 'POST', $url, $bytes, $timestamp, $nonce ),
					Gateway::headers()
				),
				'body'    => $payload,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		Gateway::inspect( $code, $decoded );

		if ( $code < 200 || $code >= 300 || empty( $decoded['success'] ) ) {
			return new WP_Error(
				'uxstudio_tickets_upload',
				(string) ( $decoded['error'] ?? __( 'Attachment upload failed.', 'ux-studio' ) ),
				array( 'status' => $code )
			);
		}

		return $decoded;
	}

	/**
	 * UX1 Network app URL + shared node key.
	 *
	 * Both live in the content-sync module's settings; this module never
	 * stores its own copy, so there is exactly one place to repoint when a
	 * site moves to another UX1 Network app.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function credentials(): array {
		$content_sync = new Settings( 'uxstudio_content_sync' );

		return array(
			(string) $content_sync->get( 'central_app_url', '' ),
			Security::get_secret( ContentSyncModule::SECRET_NODE_KEY ),
		);
	}
}
