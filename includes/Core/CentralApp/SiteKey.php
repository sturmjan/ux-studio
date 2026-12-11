<?php
/**
 * The site's own signing key (Ed25519) for talking to UX1 Network app without pairing.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\CentralApp;

use UxStudio\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * A site that is not paired has no shared key, so it cannot sign with HMAC. It signs with its OWN key instead:
 *
 *  - the secret key is created on first use and stays in this database (encrypted like the other secrets);
 *    it is never sent anywhere,
 *  - the public key is sent with every call and is also shown, to anyone, at
 *    `/wp-json/uxstudio/v1/identity` - UX1 Network app reads it from there to check that the key belongs to
 *    this very site (the same idea as domain validation at Let's Encrypt),
 *  - what is signed is the same text as with HMAC: METHOD \n URL \n TIMESTAMP \n NONCE \n sha256(body).
 *
 * The signature proves the call comes from whoever controls this site and that nobody changed it on the way. It does
 * not prove the sender is a particular person: a call is made only by an administrator (REST route with
 * manage_options), but whoever takes over the site or its database takes the key as well - exactly as with the
 * shared key of the pairing.
 *
 * WordPress ships a pure PHP fallback of libsodium (sodium_compat), so this works even where the extension is off.
 */
final class SiteKey {

	/** Option with the secret key (encrypted). */
	private const SECRET_OPTION = 'uxstudio_site_signing_key';

	/**
	 * Can this server sign at all?
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_sign_keypair' ) && function_exists( 'sodium_crypto_sign_detached' );
	}

	/**
	 * Secret key (64 bytes, raw), created on first use. Empty string when signing is not possible.
	 */
	private static function secret(): string {
		if ( ! self::available() ) {
			return '';
		}
		$stored = Security::get_secret( self::SECRET_OPTION );
		$raw    = '' !== $stored ? base64_decode( $stored, true ) : false;
		if ( false !== $raw && SODIUM_CRYPTO_SIGN_SECRETKEYBYTES === strlen( $raw ) ) {
			return $raw;
		}
		$raw = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
		Security::store_secret( self::SECRET_OPTION, base64_encode( $raw ) );
		return $raw;
	}

	/**
	 * Public key, base64 (44 characters). Empty string when signing is not possible.
	 */
	public static function public_key(): string {
		$secret = self::secret();
		return '' === $secret ? '' : base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) );
	}

	/**
	 * Detached signature of a text, base64. Empty string when signing is not possible.
	 *
	 * @param string $payload Text to sign.
	 */
	public static function sign( string $payload ): string {
		$secret = self::secret();
		return '' === $secret ? '' : base64_encode( sodium_crypto_sign_detached( $payload, $secret ) );
	}

	/**
	 * Throw the key away; a new one is made on next use (UX1 Network app learns it by the same check).
	 */
	public static function reset(): void {
		delete_option( self::SECRET_OPTION );
	}
}
