<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * POST /ai-assistant/contact: the order of the protections (switch, honeypot, time trap, conversation, text rules,
 * captcha, repeat) and the 403 of the switched-off contact form and operator call. Doubles instead of WordPress.
 *
 *   php tests/ai-contact-protection.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
$root = dirname( __DIR__ );
define( 'UXSTUDIO_PATH', $root . '/' );

eval( 'namespace UxStudio\Core; final class Settings { public static array $values = array(); public function __construct( string $o ) {} public function get( string $k, $d = null ) { return self::$values[ $k ] ?? $d; } public function all(): array { return self::$values; } }' );
eval( 'namespace UxStudio\Core; final class Security { public static function get_secret( string $o ): string { return "secret"; } public static function check_write_rate_limit(): bool { return true; } }' );
eval( 'namespace UxStudio\Core; final class ClientIp { public static function get( string $m = "auto" ): string { return "203.0.113.7"; } }' );
class WP_Error { public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {} }
class WP_REST_Response { public function __construct( public $data = null, public int $status = 200 ) {} }
class WP_REST_Request {
	public function __construct( private array $params = array() ) {}
	public function get_param( string $k ) { return $this->params[ $k ] ?? null; }
}
function __( $t, $d = null ) { return $t; }
function esc_html__( $t, $d = null ) { return $t; }
function esc_html( $t ) { return $t; }
function wp_salt( $s = 'auth' ) { return 'salt'; }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_textarea_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_email( $v ) { return trim( (string) $v ); }
function esc_url_raw( $v ) { return (string) $v; }
function is_email( $v ) { return (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', (string) $v ); }
function current_time( $t ) { return '2026-12-09 10:00:00'; }
function get_bloginfo( $k ) { return 'Test'; }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function absint( $v ) { return abs( (int) $v ); }
function wp_mail( $to, $subject, $body, $headers = array() ) { $GLOBALS['mails'][] = $to; return true; }
$GLOBALS['mails'] = array();
$options = array(); $transients = array();
function get_option( $k, $d = false ) { global $options; return $options[ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { global $options; $options[ $k ] = $v; return true; }
function get_transient( $k ) { global $transients; return $transients[ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { global $transients; $transients[ $k ] = $v; return true; }
function wp_remote_post( $url, $args ) { $GLOBALS['captcha_calls'][] = array( $url, $args ); return $GLOBALS['captcha_reply']; }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return $r['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
$GLOBALS['captcha_calls'] = array();
$GLOBALS['captcha_reply'] = array( 'code' => 200, 'body' => '{"success":true}' );

final class Db {
	public string $prefix = 'wp_';
	public array $inserted = array();
	public array $conversations = array( 'sess-ok' => '[{"role":"user","content":"Kolik stojí skipas?"},{"role":"assistant","content":"740 Kč"}]', 'sess-empty' => '[]' );
	public function prepare( string $q, ...$a ) { return $q . '|' . ( $a[0] ?? '' ); }
	public function get_var( $sql ) { $sid = substr( $sql, strrpos( $sql, '|' ) + 1 ); return $this->conversations[ $sid ] ?? null; }
	public function insert( $table, $row ) { $this->inserted[] = array( $table, $row ); return 1; }
}
$GLOBALS['wpdb'] = new Db();

require $root . '/includes/Autoloader.php';
\UxStudio\Autoloader::register();

use UxStudio\Core\Settings;
use UxStudio\Modules\AiAssistant\ChatRestController;
use UxStudio\Modules\AiAssistant\HandoffRestController;
use UxStudio\Modules\AiAssistant\SpamGuard;

$failed = 0;
function check( string $name, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . PHP_EOL;
	if ( ! $ok ) { ++$failed; }
}
function code( $r ): string { return $r instanceof WP_Error ? $r->code : ( $r instanceof WP_REST_Response ? ( ( $r->data['data']['success'] ?? false ) ? 'success' : 'response' ) : 'other' ); }
function saved(): int { return count( array_filter( $GLOBALS['wpdb']->inserted, fn( $r ) => str_contains( $r[0], 'inquiries' ) ) ); }
function spam_rows(): int { return count( array_filter( $GLOBALS['wpdb']->inserted, fn( $r ) => str_contains( $r[0], 'error_log' ) && 'spam' === $r[1]['error_type'] ) ); }

function form( array $over = array() ): array {
	static $n = 0;
	++$n;
	return array_merge(
		array(
			'name' => 'Jan', 'email' => 'jan@example.cz', 'phone' => '', 'message' => 'Dobrý den, chtěl bych se zeptat na pobyt č. ' . $n . '.',
			'session_id' => 'sess-ok', 'page_url' => 'https://x.cz/', 'uxs_website' => '',
			'form_token' => SpamGuard::make_token( 'form', 'sess-ok', time() - 10 ),
		),
		$over
	);
}

$c = new ChatRestController();
$send = fn( array $p ) => $c->contact( new WP_REST_Request( $p ) );

Settings::$values = array();
check( 'a good message is accepted and stored', 'success' === code( $send( form() ) ) && 1 === saved() );

$before = saved();
$spam_before = spam_rows();
check( 'honeypot filled in: told it worked, nothing stored', 'success' === code( $send( form( array( 'uxs_website' => 'http://spam.example' ) ) ) ) && $before === saved() );
check( 'honeypot: the attempt is logged as spam', spam_rows() === $spam_before + 1 );
check( 'no token: refused', 'uxstudio_spam' === code( $send( form( array( 'form_token' => '' ) ) ) ) );
check( 'token too fresh (robot posts at once): refused', 'uxstudio_spam' === code( $send( form( array( 'form_token' => SpamGuard::make_token( 'form', 'sess-ok', time() ) ) ) ) ) );
check( 'token of another session: refused', 'uxstudio_spam' === code( $send( form( array( 'form_token' => SpamGuard::make_token( 'form', 'sess-other', time() - 10 ) ) ) ) ) );
check( 'token expired: refused', 'uxstudio_spam' === code( $send( form( array( 'form_token' => SpamGuard::make_token( 'form', 'sess-ok', time() - 8000 ) ) ) ) ) );
check( 'no conversation yet: refused', 'uxstudio_spam' === code( $send( form( array( 'session_id' => 'sess-empty', 'form_token' => SpamGuard::make_token( 'form', 'sess-empty', time() - 10 ) ) ) ) ) );
check( 'unknown session: refused', 'uxstudio_spam' === code( $send( form( array( 'session_id' => 'sess-nope', 'form_token' => SpamGuard::make_token( 'form', 'sess-nope', time() - 10 ) ) ) ) ) );
check( 'html in the message: refused', 'uxstudio_spam' === code( $send( form( array( 'message' => 'Ahoj <b>kup</b> teď' ) ) ) ) );
check( 'three links: refused', 'uxstudio_spam' === code( $send( form( array( 'message' => 'http://a.cz http://b.cz http://c.cz' ) ) ) ) );
Settings::$values = array( 'spam_banned_words' => 'casino' );
check( 'banned word: refused', 'uxstudio_spam' === code( $send( form( array( 'message' => 'Best Casino bonus' ) ) ) ) );
Settings::$values = array();

// Captcha
Settings::$values = array( 'spam_captcha_provider' => 'turnstile', 'spam_captcha_site_key' => '0xKEY' );
check( 'captcha on, no answer: refused', 'uxstudio_captcha' === code( $send( form() ) ) );
$GLOBALS['captcha_reply'] = array( 'code' => 200, 'body' => '{"success":false}' );
check( 'captcha on, provider says no: refused', 'uxstudio_captcha' === code( $send( form( array( 'captcha_token' => 'bad' ) ) ) ) );
$GLOBALS['captcha_reply'] = new WP_Error( 'http', 'timeout' );
check( 'captcha on, provider unreachable: refused', 'uxstudio_captcha' === code( $send( form( array( 'captcha_token' => 'x' ) ) ) ) );
$GLOBALS['captcha_reply'] = array( 'code' => 200, 'body' => '{"success":true}' );
$GLOBALS['captcha_calls'] = array();
check( 'captcha on, provider says yes: accepted', 'success' === code( $send( form( array( 'captcha_token' => 'good' ) ) ) ) );
check( 'captcha: the secret and the answer go to the provider', 1 === count( $GLOBALS['captcha_calls'] ) && str_contains( $GLOBALS['captcha_calls'][0][0], 'turnstile' ) && 'good' === $GLOBALS['captcha_calls'][0][1]['body']['response'] && 'secret' === $GLOBALS['captcha_calls'][0][1]['body']['secret'] );
Settings::$values = array();

// Repeat
$same = form( array( 'message' => 'Úplně stejná zpráva' ) );
$send( $same );
$count = saved();
check( 'the same message again: not stored twice', 'success' === code( $send( $same ) ) && $count === saved() );

// Switched off
Settings::$values = array( 'widget_contact_enabled' => false );
check( 'contact switched off: 403 before anything else', 'uxstudio_contact_off' === code( $send( form() ) ) );
Settings::$values = array( 'handoff_enabled' => false );
$h   = new HandoffRestController();
$hr  = $h->request_handoff( new WP_REST_Request( array( 'session_id' => 'sess-ok' ) ) );
$hm  = $h->customer_message( new WP_REST_Request( array( 'session_id' => 'sess-ok', 'message' => 'x' ) ) );
$hp  = $h->customer_poll( new WP_REST_Request( array( 'session_id' => 'sess-ok', 'since' => 0 ) ) );
$hc  = $h->cancel_request( new WP_REST_Request( array( 'session_id' => 'sess-ok' ) ) );
check( 'operator off: request, message, poll and cancel are 403', 403 === $hr->status && 403 === $hm->status && 403 === $hp->status && 403 === $hc->status );

// Protected chat needs the pass
Settings::$values = array( 'spam_protect_chat' => true );
$hr = $h->request_handoff( new WP_REST_Request( array( 'session_id' => 'sess-ok' ) ) );
check( 'protected chat: operator request without a pass is 403', 403 === $hr->status );


// Prompt: no offer of "support" / "the operator" when neither the operator call nor the e-mail form exists
use UxStudio\Modules\AiAssistant\PromptTemplates;
Settings::$values = array();
check( 'prompt: offers support while a way to it exists', str_contains( PromptTemplates::rules( 'cs', true ), 'kontaktování podpory' ) && str_contains( PromptTemplates::rules( 'en', false ), 'contact of the operator' ) );
Settings::$values = array( 'handoff_enabled' => false, 'widget_contact_enabled' => false );
$off = PromptTemplates::rules( 'cs', true ) . PromptTemplates::rules( 'en', true ) . PromptTemplates::rules( 'cs', false ) . PromptTemplates::rules( 'en', false );
check( 'prompt: with both switched off nothing mentions support or the operator', ! preg_match( '/podpor|provozovatel|support|operator/i', $off ) );
Settings::$values = array( 'handoff_enabled' => false );
check( 'prompt: one way left (the e-mail form) keeps the offer', str_contains( PromptTemplates::rules( 'cs', true ), 'kontaktování podpory' ) );

echo $failed ? "\n{$failed} failed\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
