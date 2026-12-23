<?php
/**
 * Encryption of the secrets of a ux1-bundle with a one-time key supplied by the user.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * AES-256-GCM with a PBKDF2-SHA256 key, readable by WebCrypto on the other side (Node and Workers,
 * which caps PBKDF2 at 100 000 iterations; the minimum key length carries the rest of the strength).
 * The associated data binds the block to the source of the bundle.
 */
final class Cipher {

	public const MIN_KEY    = 24;
	public const ITERATIONS = 100000;

	/**
	 * Encrypt the secrets map (module id => key => value).
	 *
	 * @param array<string, array<string, string>> $secrets   Secrets.
	 * @param string                               $key       One-time key.
	 * @param string                               $source_id Source id of the manifest.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the key is too short or OpenSSL fails.
	 */
	public static function encrypt( array $secrets, string $key, string $source_id ): array {
		if ( strlen( $key ) < self::MIN_KEY || strlen( $key ) > 1024 ) {
			throw new \RuntimeException( sprintf( 'The one-time key must have %d to 1024 bytes.', self::MIN_KEY ) );
		}
		$salt    = random_bytes( 16 );
		$iv      = random_bytes( 12 );
		$derived = openssl_pbkdf2( $key, $salt, 32, self::ITERATIONS, 'sha256' );
		$tag     = '';
		$cipher  = openssl_encrypt( (string) json_encode( $secrets ), 'aes-256-gcm', (string) $derived, OPENSSL_RAW_DATA, $iv, $tag, self::aad( $source_id ) );
		if ( false === $derived || false === $cipher ) {
			throw new \RuntimeException( 'Encryption of the secrets failed.' );
		}
		return array(
			'cipher'     => 'aes-256-gcm',
			'kdf'        => 'pbkdf2-sha256',
			'iterations' => self::ITERATIONS,
			'salt'       => base64_encode( $salt ),
			'iv'         => base64_encode( $iv ),
			'data'       => base64_encode( $cipher . $tag ),
		);
	}

	/** Associated data of the block. */
	private static function aad( string $source_id ): string {
		return 'ux1-bundle:1:secrets:' . $source_id;
	}
}
