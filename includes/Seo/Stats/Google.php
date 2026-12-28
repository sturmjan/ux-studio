<?php
/**
 * Connection to Search Console, URL Inspection and the Analytics Data API with the site's own service account.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Core\GoogleAuth;
use UxStudio\Core\Security;
use UxStudio\Seo\Config;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The key file lives only in the encrypted secret store. Nothing but the client e-mail ever leaves this class.
 */
final class Google {

	public const SECRET = 'uxstudio_secret_seo_google';

	public const SCOPE_GSC = 'https://www.googleapis.com/auth/webmasters.readonly';
	public const SCOPE_GA  = 'https://www.googleapis.com/auth/analytics.readonly';

	private const TOKEN_CACHE = 'uxstudio_seo_google_token_';

	/** @return true|WP_Error */
	public static function save( string $json ) {
		$account = strlen( $json ) <= 20000 ? GoogleAuth::parse( $json ) : null;
		if ( ! $account ) {
			return new WP_Error( 'uxstudio_seo_bad_key', __( 'This is not a service account key file (JSON with client_email and private_key).', 'ux-studio' ), array( 'status' => 400 ) );
		}
		self::forget_tokens();
		Security::store_secret( self::SECRET, (string) wp_json_encode( $account ) );
		return true;
	}

	public static function remove(): void {
		self::forget_tokens();
		delete_option( self::SECRET );
	}

	private static function forget_tokens(): void {
		delete_transient( self::TOKEN_CACHE . md5( self::SCOPE_GSC ) );
		delete_transient( self::TOKEN_CACHE . md5( self::SCOPE_GA ) );
	}

	/** @return array{client_email:string,private_key:string}|null */
	private static function account(): ?array {
		$json = Security::get_secret( self::SECRET );
		return '' === $json ? null : GoogleAuth::parse( $json );
	}

	public static function email(): string {
		$account = self::account();
		return $account ? $account['client_email'] : '';
	}

	/** Search Console property as Google writes it (`https://example.com/` or `sc-domain:example.com`). */
	public static function property(): string {
		return (string) Config::get( 'stats.property', '' );
	}

	public static function ga4_property(): string {
		return (string) preg_replace( '/\D+/', '', (string) Config::get( 'stats.ga4_property', '' ) );
	}

	public static function ready(): bool {
		return '' !== self::property() && '' !== Security::get_secret( self::SECRET );
	}

	/** @return string|WP_Error */
	private static function token( string $scope ) {
		$cache  = self::TOKEN_CACHE . md5( $scope );
		$cached = get_transient( $cache );
		if ( is_string( $cached ) && '' !== $cached ) {
			return Security::unseal( $cached );
		}
		$account = self::account();
		if ( ! $account ) {
			return new WP_Error( 'uxstudio_seo_not_connected', __( 'No service account key is stored.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		$token = GoogleAuth::token( $account, $scope );
		if ( ! is_wp_error( $token ) ) {
			set_transient( $cache, Security::seal( $token ), 50 * MINUTE_IN_SECONDS );
		}
		return $token;
	}

	/**
	 * One authorised request. Addresses are built here from constants, never taken from input.
	 *
	 * @param array<string, mixed>|null $body JSON body, null = GET.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function call( string $url, ?array $body, string $scope ) {
		$token = self::token( $scope );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'timeout'             => 30,
			'limit_response_size' => 8 * 1024 * 1024,
			'headers'             => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		$response = null === $body ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 || ! is_array( $data ) ) {
			$message = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';
			/* translators: 1: HTTP status, 2: message from Google. */
			return new WP_Error( 'uxstudio_seo_google', sprintf( __( 'Google answered with status %1$d. %2$s', 'ux-studio' ), $code, substr( $message, 0, 200 ) ), array( 'status' => 502 ) );
		}
		return $data;
	}

	/** @return array<int, array{url:string,permission:string}>|WP_Error */
	public static function sites() {
		$data = self::call( 'https://www.googleapis.com/webmasters/v3/sites', null, self::SCOPE_GSC );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( (array) ( $data['siteEntry'] ?? array() ) as $site ) {
			if ( 'siteUnverifiedUser' !== ( $site['permissionLevel'] ?? '' ) ) {
				$out[] = array(
					'url'        => (string) ( $site['siteUrl'] ?? '' ),
					'permission' => (string) ( $site['permissionLevel'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $body Search analytics request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function search( array $body ) {
		return self::call( 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( self::property() ) . '/searchAnalytics/query', $body, self::SCOPE_GSC );
	}

	/** @return array<string, mixed>|WP_Error */
	public static function inspect( string $url ) {
		return self::call(
			'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
			array(
				'inspectionUrl' => $url,
				'siteUrl'       => self::property(),
			),
			self::SCOPE_GSC
		);
	}

	/**
	 * @param array<string, mixed> $body runReport request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function report( array $body ) {
		$id = self::ga4_property();
		if ( '' === $id ) {
			return new WP_Error( 'uxstudio_seo_no_ga4', __( 'No Analytics property is set.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		return self::call( 'https://analyticsdata.googleapis.com/v1beta/properties/' . $id . ':runReport', $body, self::SCOPE_GA );
	}

	/**
	 * Check the key, list the Search Console properties and, with a property id, one Analytics request.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function test() {
		$sites = self::sites();
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}
		$out = array(
			'sites' => $sites,
			'ga4'   => null,
		);
		if ( '' !== self::ga4_property() ) {
			$ga         = self::report(
				array(
					'dateRanges' => array( array( 'startDate' => '7daysAgo', 'endDate' => 'yesterday' ) ),
					'metrics'    => array( array( 'name' => 'sessions' ) ),
				)
			);
			$out['ga4'] = is_wp_error( $ga )
				? array( 'ok' => false, 'message' => $ga->get_error_message() )
				: array( 'ok' => true, 'message' => '' );
		}
		return $out;
	}
}
