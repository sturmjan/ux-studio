<?php
/**
 * Google service account: the signed JWT and its exchange for an access token.
 *
 * @package UxStudio
 */

namespace UxStudio\Core;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * One implementation for every feature that reads Google APIs with a service account. The token address is
 * fixed on purpose: `token_uri` of the uploaded JSON is never used, so the file cannot redirect requests.
 */
final class GoogleAuth {

	public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

	/**
	 * Parse a service account JSON.
	 *
	 * @param string $json File content.
	 * @return array{client_email:string,private_key:string}|null Null when it is not a usable key file.
	 */
	public static function parse( string $json ): ?array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ! is_string( $data['client_email'] ?? null ) || ! is_string( $data['private_key'] ?? null ) ) {
			return null;
		}
		if ( ! str_contains( $data['client_email'], '@' ) || ! function_exists( 'openssl_pkey_get_private' ) || ! openssl_pkey_get_private( $data['private_key'] ) ) {
			return null;
		}
		return array(
			'client_email' => $data['client_email'],
			'private_key'  => $data['private_key'],
		);
	}

	/**
	 * Claim set of the JWT.
	 *
	 * @param string $client_email Service account.
	 * @param string $scope        Space separated scopes.
	 * @param int    $now          Unix time.
	 * @return array<string, mixed>
	 */
	public static function claims( string $client_email, string $scope, int $now ): array {
		return array(
			'iss'   => $client_email,
			'scope' => $scope,
			'aud'   => self::TOKEN_URL,
			'iat'   => $now,
			'exp'   => $now + 3600,
		);
	}

	/**
	 * Signed JWT (RS256), '' when the key does not work.
	 *
	 * @param array{client_email:string,private_key:string} $account Parsed file.
	 * @param string                                        $scope   Scopes.
	 * @param int                                           $now     Unix time.
	 */
	public static function jwt( array $account, string $scope, int $now ): string {
		$input = self::b64url( (string) wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.'
			. self::b64url( (string) wp_json_encode( self::claims( (string) $account['client_email'], $scope, $now ) ) );
		$key   = openssl_pkey_get_private( (string) $account['private_key'] );
		$sign  = '';
		if ( ! $key || ! openssl_sign( $input, $sign, $key, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}
		return $input . '.' . self::b64url( $sign );
	}

	/**
	 * Exchange the JWT for an access token.
	 *
	 * @param array{client_email:string,private_key:string} $account Parsed file.
	 * @param string                                        $scope   Scopes.
	 * @return string|WP_Error Token.
	 */
	public static function token( array $account, string $scope ) {
		$jwt = self::jwt( $account, $scope, time() );
		if ( '' === $jwt ) {
			return new WP_Error( 'uxstudio_google_key', __( 'The private key of the service account cannot be used.', 'ux-studio' ) );
		}
		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$detail = is_array( $body ) ? (string) ( $body['error_description'] ?? $body['error'] ?? '' ) : '';
			/* translators: %s: message from Google. */
			return new WP_Error( 'uxstudio_google_token', sprintf( __( 'Google did not issue an access token. %s', 'ux-studio' ), substr( $detail, 0, 200 ) ) );
		}
		return (string) $body['access_token'];
	}

	private static function b64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
