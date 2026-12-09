<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * SpamGuard: time-trap token, text rules, captcha decision; and the contact endpoint's order of checks on doubles.
 *
 *   php tests/ai-spam-guard.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
$root = dirname( __DIR__ );

function wp_salt( $scheme = 'auth' ) { return 'test-salt'; }

eval( 'namespace UxStudio\Core; final class Settings { public static array $values = array(); public function __construct( string $o ) {} public function get( string $k, $d = null ) { return self::$values[ $k ] ?? $d; } }' );
eval( 'namespace UxStudio\Core; final class Security { public static function get_secret( string $o ): string { return "secret"; } }' );
eval( 'namespace UxStudio\Modules\AiAssistant; final class ProviderFactory { public static function secret_option( string $i ): string { return "x" . $i; } public static function has_api_key( string $i ): bool { return true; } }' );
eval( 'namespace UxStudio\Modules\AiAssistant; final class ErrorLogger { public const TYPE_SPAM = "spam"; public static array $log = array(); public static function log( array $d ): void { self::$log[] = $d; } }' );
eval( 'namespace UxStudio\Modules\AiAssistant; final class PublicGuard { public static function ip_hash(): string { return "iphash"; } }' );
eval( 'namespace UxStudio\Modules\AiAssistant; final class AssistantConfig { public static function flag( string $k, bool $d ): bool { return \UxStudio\Core\Settings::$values[ $k ] ?? $d; } }' );

$options = array();
$transients = array();
function get_option( $k, $d = false ) { global $options; return $options[ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { global $options; $options[ $k ] = $v; return true; }
function get_transient( $k ) { global $transients; return $transients[ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { global $transients; $transients[ $k ] = $v; return true; }

require $root . '/includes/Modules/AiAssistant/SpamGuard.php';

use UxStudio\Modules\AiAssistant\SpamGuard;
use UxStudio\Core\Settings;

$failed = 0;
function check( string $label, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { ++$failed; }
}

$now = 1800000000;
$tok = SpamGuard::make_token( 'form', 'sess-1', $now - 10 );
check( 'token: valid after the minimum age', '' === SpamGuard::check_token( $tok, 'form', 'sess-1', 3, $now ) );
check( 'token: too fast (a robot posts at once)', 'too_fast' === SpamGuard::check_token( SpamGuard::make_token( 'form', 'sess-1', $now - 1 ), 'form', 'sess-1', 3, $now ) );
check( 'token: expired after two hours', 'expired' === SpamGuard::check_token( SpamGuard::make_token( 'form', 'sess-1', $now - 7300 ), 'form', 'sess-1', 3, $now ) );
check( 'token: missing', 'missing' === SpamGuard::check_token( '', 'form', 'sess-1', 3, $now ) );
check( 'token: other session is invalid', 'invalid' === SpamGuard::check_token( $tok, 'form', 'sess-2', 3, $now ) );
check( 'token: other purpose is invalid', 'invalid' === SpamGuard::check_token( $tok, 'chat', 'sess-1', 3, $now ) );
check( 'token: tampered time is invalid', 'invalid' === SpamGuard::check_token( 'form.' . ( $now - 5000 ) . '.' . explode( '.', $tok )[2], 'form', 'sess-1', 3, $now ) );
check( 'token: garbage is invalid', 'invalid' === SpamGuard::check_token( 'abc', 'form', 'sess-1', 3, $now ) );
check( 'token: chat pass has no minimum age', '' === SpamGuard::check_token( SpamGuard::make_token( 'chat', 's', $now ), 'chat', 's', 0, $now ) );

check( 'text: plain text passes', '' === SpamGuard::check_text( 'Dobrý den, zajímá mě cena skipasu.', 2 ) );
check( 'text: html is refused', 'html' === SpamGuard::check_text( 'Ahoj <a href="x">klik</a>', 2 ) );
check( 'text: two links pass, three do not', '' === SpamGuard::check_text( 'https://a.cz a www.b.cz', 2 ) && 'links' === SpamGuard::check_text( 'https://a.cz http://b.cz www.c.cz', 2 ) );
check( 'text: zero links allowed means none', 'links' === SpamGuard::check_text( 'viz https://a.cz', 0 ) );
check( 'text: banned word, any case', 'banned' === SpamGuard::check_text( 'Buy VIAGRA now', 2, array( 'viagra' ) ) && '' === SpamGuard::check_text( 'Buy now', 2, array( 'viagra', '' ) ) );

Settings::$values = array( 'spam_banned_words' => "casino\nseo služby, bitcoin;  ", 'spam_max_links' => 1 );
check( 'banned words: split by line, comma and semicolon', array( 'casino', 'seo služby', 'bitcoin' ) === SpamGuard::banned_words() );
check( 'max links from settings', 1 === SpamGuard::max_links() );

check( 'captcha: turnstile success passes', '' === SpamGuard::captcha_result( 'turnstile', array( 'success' => true ), 'contact' ) );
check( 'captcha: failure is refused', 'failed' === SpamGuard::captcha_result( 'hcaptcha', array( 'success' => false ), 'contact' ) );
check( 'captcha: recaptcha needs a score of 0.5', '' === SpamGuard::captcha_result( 'recaptcha', array( 'success' => true, 'score' => 0.9, 'action' => 'contact' ), 'contact' ) && 'failed' === SpamGuard::captcha_result( 'recaptcha', array( 'success' => true, 'score' => 0.2, 'action' => 'contact' ), 'contact' ) );
check( 'captcha: recaptcha action must match', 'failed' === SpamGuard::captcha_result( 'recaptcha', array( 'success' => true, 'score' => 0.9, 'action' => 'chat' ), 'contact' ) );

Settings::$values = array();
check( 'captcha: none configured passes without a request', '' === SpamGuard::verify_captcha( '', 'contact' ) );
Settings::$values = array( 'spam_captcha_provider' => 'turnstile', 'spam_captcha_site_key' => '' );
check( 'captcha: provider without a site key counts as off', '' === SpamGuard::widget_captcha()['provider'] );
Settings::$values = array( 'spam_captcha_provider' => 'turnstile', 'spam_captcha_site_key' => '0xAAA' );
check( 'captcha: configured is offered to the widget', 'turnstile' === SpamGuard::widget_captcha()['provider'] && '0xAAA' === SpamGuard::widget_captcha()['siteKey'] );
check( 'captcha: configured and no token is refused', 'missing' === SpamGuard::verify_captcha( '', 'contact' ) );

check( 'repeat: first time is new, second time is a repeat', ! SpamGuard::is_repeat( 'Stejná zpráva' ) && SpamGuard::is_repeat( '  stejná   zpráva ' ) );

SpamGuard::report( 'contact', 'honeypot' );
SpamGuard::report( 'contact', 'repeat' );
$last = \UxStudio\Modules\AiAssistant\ErrorLogger::$log[1];
check( 'report: logged as spam with the hash, no raw address', 'spam' === $last['error_type'] && 'iphash' === $last['visitor_ip'] && 'contact: repeat' === $last['error_message'] );
check( 'report: counted for the admin', 2 === SpamGuard::blocked_last_30_days() );

echo $failed ? "\n{$failed} failed\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
