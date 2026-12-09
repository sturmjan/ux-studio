<?php
/**
 * Protection of the public chat forms and endpoints against robots and spam.
 *
 * The layers (see ChatRestController::contact()):
 *  - honeypot field, filled in = silently dropped;
 *  - time trap: a signed token that is issued when the form opens and is accepted only after a few seconds and
 *    before it expires, for this chat session only;
 *  - optional captcha (Cloudflare Turnstile, Google reCAPTCHA v3 or hCaptcha), verified on the server;
 *  - the conversation must exist and hold a message;
 *  - text rules: no HTML, a limit of links, banned words, no repeat of the same message from one address.
 * Blocked attempts are written to the error log (type "spam", only a salted hash of the address) and counted.
 *
 * The parts without WordPress state (token, text rules) are static and testable on their own.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use UxStudio\Core\Security;
use UxStudio\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class SpamGuard {

	public const PROVIDERS = array( 'turnstile', 'recaptcha', 'hcaptcha' );

	/** A form token is accepted at the earliest after this many seconds (a person needs longer to write a message). */
	public const MIN_AGE = 3;

	/** ... and at the latest after this many seconds. */
	public const MAX_AGE = 2 * HOUR_IN_SECONDS;

	public const DEFAULT_MAX_LINKS = 2;

	private const COUNTER_OPTION = 'uxstudio_ai_spam_blocked';

	private static function settings(): Settings {
		return new Settings( 'uxstudio_ai_assistant' );
	}

	/* ── Tokens ─────────────────────────────────────────────────────────────── */

	/**
	 * Signed token for one purpose ("form" or "chat") and one chat session.
	 */
	public static function make_token( string $purpose, string $session_id, ?int $time = null ): string {
		$time = $time ?? time();
		return $purpose . '.' . $time . '.' . self::sign( $purpose, $session_id, $time );
	}

	/**
	 * @return string '' when the token is valid, otherwise the reason: missing, invalid, too_fast, expired.
	 */
	public static function check_token( string $token, string $purpose, string $session_id, int $min_age, ?int $now = null ): string {
		$now = $now ?? time();
		if ( '' === $token ) {
			return 'missing';
		}
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) || $parts[0] !== $purpose || ! ctype_digit( $parts[1] ) ) {
			return 'invalid';
		}
		$time = (int) $parts[1];
		if ( ! hash_equals( self::sign( $purpose, $session_id, $time ), $parts[2] ) ) {
			return 'invalid';
		}
		if ( $now - $time < $min_age ) {
			return 'too_fast';
		}
		if ( $now - $time > self::MAX_AGE ) {
			return 'expired';
		}
		return '';
	}

	private static function sign( string $purpose, string $session_id, int $time ): string {
		$key = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'uxstudio';
		return substr( hash_hmac( 'sha256', $purpose . '|' . $session_id . '|' . $time, $key ), 0, 40 );
	}

	/** "Protect the chat itself too": /chat and /handoff/request need a pass (and a captcha when one is set up). */
	public static function protect_chat(): bool {
		return AssistantConfig::flag( 'spam_protect_chat', false );
	}

	/* ── Text rules ─────────────────────────────────────────────────────────── */

	/**
	 * @param string   $text      Text of the visitor.
	 * @param int      $max_links Most links allowed.
	 * @param string[] $banned    Banned words (case-insensitive parts of the text).
	 * @return string '' when the text is fine, otherwise the reason: html, links, banned.
	 */
	public static function check_text( string $text, int $max_links, array $banned = array() ): string {
		if ( 1 === preg_match( '/<\s*[a-z\/!][^>]*>/i', $text ) ) {
			return 'html';
		}
		if ( preg_match_all( '~(?:https?://|www\.)\S+~i', $text ) > $max_links ) {
			return 'links';
		}
		$lower = mb_strtolower( $text );
		foreach ( $banned as $word ) {
			$word = trim( mb_strtolower( $word ) );
			if ( '' !== $word && false !== mb_strpos( $lower, $word ) ) {
				return 'banned';
			}
		}
		return '';
	}

	/** @return string[] */
	public static function banned_words(): array {
		$raw = (string) self::settings()->get( 'spam_banned_words', '' );
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,;]+/', $raw ) ?: array() ) ) );
	}

	public static function max_links(): int {
		return max( 0, (int) self::settings()->get( 'spam_max_links', self::DEFAULT_MAX_LINKS ) );
	}

	/**
	 * The same message from the same address within the last hour is a repeat. Remembers the message when it is new.
	 */
	public static function is_repeat( string $message ): bool {
		$key = 'uxstudio_ais_dup_' . md5( PublicGuard::ip_hash() . '|' . mb_strtolower( preg_replace( '/\s+/', ' ', trim( $message ) ) ) );
		if ( false !== get_transient( $key ) ) {
			return true;
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );
		return false;
	}

	/** Does this chat session hold at least one message of the visitor? */
	public static function session_has_messages( string $session_id ): bool {
		global $wpdb;
		if ( '' === $session_id ) {
			return false;
		}
		$table    = $wpdb->prefix . 'uxstudio_ai_assistant_conversations';
		$messages = $wpdb->get_var( $wpdb->prepare( "SELECT messages FROM {$table} WHERE session_id = %s", $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_string( $messages ) || '' === $messages ) {
			return false;
		}
		foreach ( (array) json_decode( $messages, true ) as $message ) {
			if ( is_array( $message ) && 'user' === ( $message['role'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/* ── Captcha ────────────────────────────────────────────────────────────── */

	public static function provider(): string {
		$provider = (string) self::settings()->get( 'spam_captcha_provider', 'none' );
		return in_array( $provider, self::PROVIDERS, true ) ? $provider : 'none';
	}

	/** Provider and site key for the widget; '' provider when the captcha is off or not completely set. */
	public static function widget_captcha(): array {
		$provider = self::provider();
		$site_key = trim( (string) self::settings()->get( 'spam_captcha_site_key', '' ) );
		if ( 'none' === $provider || '' === $site_key || ! ProviderFactory::has_api_key( 'captcha' ) ) {
			return array( 'provider' => '', 'siteKey' => '' );
		}
		return array( 'provider' => $provider, 'siteKey' => $site_key );
	}

	/**
	 * Verifies a captcha answer with the provider. Without a captcha configured it always passes.
	 *
	 * @return string '' when it passes, otherwise the reason: missing, failed, unreachable.
	 */
	public static function verify_captcha( string $token, string $action ): string {
		$captcha = self::widget_captcha();
		if ( '' === $captcha['provider'] ) {
			return '';
		}
		if ( '' === $token ) {
			return 'missing';
		}

		$secret = Security::get_secret( ProviderFactory::secret_option( 'captcha' ) );
		$urls   = array(
			'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
			'hcaptcha'  => 'https://api.hcaptcha.com/siteverify',
		);
		$body   = array(
			'secret'   => $secret,
			'response' => $token,
			'remoteip' => \UxStudio\Core\ClientIp::get( 'auto' ),
		);
		if ( 'hcaptcha' === $captcha['provider'] ) {
			$body['sitekey'] = $captcha['siteKey'];
		}

		$response = wp_remote_post( $urls[ $captcha['provider'] ], array( 'timeout' => 8, 'body' => $body ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'unreachable';
		}
		return self::captcha_result( $captcha['provider'], (array) json_decode( (string) wp_remote_retrieve_body( $response ), true ), $action );
	}

	/**
	 * Decision on the provider's answer.
	 *
	 * @param array<string, mixed> $answer Decoded JSON of the verification.
	 * @return string '' passes, 'failed' otherwise.
	 */
	public static function captcha_result( string $provider, array $answer, string $action ): string {
		if ( empty( $answer['success'] ) ) {
			return 'failed';
		}
		if ( 'recaptcha' === $provider ) {
			if ( ( $answer['score'] ?? 0 ) < 0.5 ) {
				return 'failed';
			}
			if ( isset( $answer['action'] ) && $answer['action'] !== $action ) {
				return 'failed';
			}
		}
		if ( 'turnstile' === $provider && isset( $answer['action'] ) && '' !== (string) $answer['action'] && $answer['action'] !== $action ) {
			return 'failed';
		}
		return '';
	}

	/* ── Reporting ──────────────────────────────────────────────────────────── */

	/**
	 * Writes a blocked attempt to the error log (type "spam", hash of the address only) and counts it.
	 */
	public static function report( string $where, string $reason ): void {
		ErrorLogger::log(
			array(
				'error_type'    => ErrorLogger::TYPE_SPAM,
				'error_message' => $where . ': ' . $reason,
				'visitor_ip'    => PublicGuard::ip_hash(),
				'quiet'         => true,
			)
		);

		$counter = get_option( self::COUNTER_OPTION, array() );
		$counter = is_array( $counter ) ? $counter : array();
		$today   = gmdate( 'Y-m-d' );
		$counter[ $today ] = (int) ( $counter[ $today ] ?? 0 ) + 1;
		krsort( $counter );
		update_option( self::COUNTER_OPTION, array_slice( $counter, 0, 30, true ), false );
	}

	/** Blocked attempts of the last 30 days. */
	public static function blocked_last_30_days(): int {
		$counter = get_option( self::COUNTER_OPTION, array() );
		return is_array( $counter ) ? (int) array_sum( array_map( 'intval', $counter ) ) : 0;
	}
}
