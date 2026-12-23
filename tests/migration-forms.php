<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of migration path A: the form converters (Contact Form 7, WPForms, Fluent Forms), the
 * Rank Math regular expressions, the EmDash readiness evaluation and its place in report.json. The fixtures
 * follow the formats read in the plugins' own source. Needs no WordPress and no database:
 *
 *   php tests/migration-forms.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 === strpos( $class, 'UxStudio\\' ) ) {
			require dirname( __DIR__ ) . '/includes/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
		}
	}
);

function __( $text ) { return $text; }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function get_option( $name, $default = false ) {
	if ( 'rank_math_modules' === $name ) { return $GLOBALS['uxs_modules'] ?? $default; }
	return 'admin_email' === $name ? 'admin@example.test' : $default;
}
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function get_bloginfo() { return 'Test site'; }
function home_url() { return 'https://example.test'; }

use UxStudio\Core\Bundle\Readiness;
use UxStudio\Core\Bundle\Writer;
use UxStudio\Core\Migration\Sources\AbstractFormsSource;
use UxStudio\Core\Migration\Sources\ContactForm7Source;
use UxStudio\Core\Migration\Sources\FluentFormsSource;
use UxStudio\Core\Migration\Sources\RedirectsSource;
use UxStudio\Core\Migration\Sources\WpFormsSource;

$failed = 0;
function check( string $name, $got, $want ): void {
	global $failed;
	if ( $got === $want ) {
		echo "PASS {$name}\n";
		return;
	}
	++$failed;
	echo "FAIL {$name}: " . var_export( $got, true ) . "\n";
}
function source( string $class ) {
	return ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
}

// Contact Form 7.
$cf7 = source( ContactForm7Source::class )->convert(
	5,
	'Contact',
	array(
		'form'     => "<label>Your name\n [text* your-name]</label>\n<label>Your e-mail\n [email* your-email]</label>\n"
			. "[select topic first_as_label \"Pick\" \"A\" \"B|b@example.test\"]\n[[text escaped]]\n[password secret]\n[submit \"Send\"]",
		'mail'     => array(
			'recipient'          => '[_site_admin_email]',
			'sender'             => '[_site_title] <web@example.test>',
			'subject'            => 'From [your-name]',
			'body'               => "Line one\nLine two",
			'additional_headers' => "Reply-To: [your-email]\nBcc: x@example.test",
		),
		'mail_2'   => array( 'active' => false, 'recipient' => 'no@example.test' ),
		'messages' => array( 'mail_sent_ok' => 'Thanks <b>' ),
		'extra'    => '',
	)
);
check( 'cf7 keys', array_column( $cf7['fields'], 'key' ), array( 'your-name', 'your-email', 'topic' ) );
check( 'cf7 labels', array( $cf7['fields'][0]['label'], $cf7['fields'][0]['required'] ), array( 'Your name', true ) );
check( 'cf7 select', array( $cf7['fields'][2]['placeholder'], array_column( $cf7['fields'][2]['options'], 'value' ) ), array( 'Pick', array( 'A', 'B' ) ) );
check( 'cf7 submit', $cf7['settings']['submit_text'], 'Send' );
$mail = $cf7['settings']['actions'][0];
check( 'cf7 one active mail', count( $cf7['settings']['actions'] ), 1 );
check( 'cf7 mail', array( $mail['to'], $mail['from_name'], $mail['from_email'], $mail['reply_to'], $mail['subject'] ), array( 'admin@example.test', 'Test site', 'web@example.test', '{your-email}', 'From {your-name}' ) );
check( 'cf7 message keeps lines', $mail['message'], "<p>Line one<br />\nLine two</p>" );
check( 'cf7 confirmation escaped', $cf7['settings']['after_submit']['message'], 'Thanks &lt;b&gt;' );
check( 'cf7 reports losses', count( $cf7['lost'] ), 3 );

$stored = AbstractFormsSource::convert_values( $cf7, array( 'your-name' => 'Eva', 'secret' => 'hunter2', 'gone' => 'kept' ) );
check( 'entry values, no password', $stored['values'], array( 'your-name' => 'Eva', 'gone' => 'kept' ) );

// WPForms.
$wpf = source( WpFormsSource::class )->convert(
	7,
	'Order',
	array(
		'fields'   => array(
			'0' => array( 'id' => '0', 'type' => 'name', 'label' => 'Name', 'format' => 'first-last', 'required' => '1' ),
			'1' => array( 'id' => '1', 'type' => 'email', 'label' => 'Email' ),
			'2' => array( 'id' => '2', 'type' => 'payment-single', 'label' => 'Price' ),
		),
		'settings' => array(
			'submit_text'         => 'Go',
			'notification_enable' => '1',
			'notifications'       => array( '1' => array( 'email' => '{admin_email}', 'subject' => 'New {field_id="1"}', 'replyto' => '{field_id="1"}', 'message' => '{all_fields}' ) ),
			'confirmations'       => array( '1' => array( 'type' => 'redirect', 'redirect' => 'https://example.test/thanks' ) ),
		),
	)
);
check( 'wpforms name split', array_column( $wpf['fields'], 'key' ), array( 'name_first', 'name_last', 'email' ) );
check( 'wpforms mail', array( $wpf['settings']['actions'][0]['to'], $wpf['settings']['actions'][0]['reply_to'] ), array( 'admin@example.test', '{email}' ) );
check( 'wpforms redirect', $wpf['settings']['after_submit']['redirect_url'], 'https://example.test/thanks' );
check( 'wpforms unsupported field reported', count( $wpf['lost'] ), 1 );

// Fluent Forms.
$fluent = source( FluentFormsSource::class )->convert(
	3,
	'Signup',
	array(
		'fields'       => array(
			array(
				'element' => 'input_name',
				'attributes' => array( 'name' => 'names' ),
				'fields'  => array(
					'first_name' => array( 'element' => 'input_text', 'attributes' => array( 'name' => 'first_name' ), 'settings' => array( 'label' => 'First', 'visible' => true ) ),
					'last_name'  => array( 'element' => 'input_text', 'attributes' => array( 'name' => 'last_name' ), 'settings' => array( 'label' => 'Last', 'visible' => false ) ),
				),
			),
			array( 'element' => 'input_email', 'attributes' => array( 'name' => 'email' ), 'settings' => array( 'label' => 'Email', 'validation_rules' => array( 'required' => array( 'value' => true ) ) ) ),
		),
		'submitButton' => array( 'settings' => array( 'button_ui' => array( 'text' => 'Join' ) ) ),
	),
	array( 'confirmation' => array( 'redirectTo' => 'samePage', 'messageToShow' => 'Done' ) ),
	array(
		array( 'enabled' => true, 'sendTo' => array( 'type' => 'field', 'field' => 'email' ), 'subject' => 'Hi {inputs.names}', 'message' => '{all_data}' ),
		array( 'enabled' => true, 'sendTo' => array( 'type' => 'email', 'email' => 'x@example.test' ), 'conditionals' => array( 'status' => true ) ),
		array( 'enabled' => false, 'sendTo' => array( 'type' => 'email', 'email' => 'off@example.test' ) ),
	)
);
check( 'fluent keys', array_column( $fluent['fields'], 'key' ), array( 'names_first_name', 'email' ) );
check( 'fluent only the unconditional mail', array_column( $fluent['settings']['actions'], 'to' ), array( '{email}' ) );
check( 'fluent subject', $fluent['settings']['actions'][0]['subject'], 'Hi {names_first_name}' );
check( 'fluent conditional mail reported', count( $fluent['lost'] ), 1 );

// Rank Math regular expressions, matched by UX1 against a path with a leading slash.
check( 'regex start', RedirectsSource::rank_math_regex( '^shop/(.*)' ), '^/shop/(.*)' );
check( 'regex end', RedirectsSource::rank_math_regex( 'page$' ), 'page(?=\?|$)' );
check( 'regex negated class', RedirectsSource::rank_math_regex( '^p/[^/]+$' ), '^/p/[^/]+(?=\?|$)' );
check( 'regex anchored alternative refused', RedirectsSource::rank_math_regex( '^a|b' ), '' );

// Readiness.
list( $tags, $blocks ) = Readiness::parse( 'As said [sic] [rev_slider alias="x"] [box]y[/box] <!-- wp:acme/thing /--> <!-- wp:paragraph -->', array( 'rev_slider' ) );
check( 'parse', array( $tags, $blocks ), array( array( 'rev_slider', 'box' ), array( 'acme/thing' ) ) );
$findings = Readiness::evaluate(
	array(
		'plugins'    => array( 'woocommerce', 'contact-form-7' ),
		'theme'      => 'twentytwentyfive',
		'shortcodes' => array( 'rev_slider' => 2, 'box' => 1 ),
		'blocks'     => array( 'fluentfom/guten-block' => 1, 'acme/thing' => 1 ),
		'builders'   => array( 'elementor' => 3 ),
		'unread'     => 0,
	)
);
$severity = array_column( $findings, 'severity', 'id' );
ksort( $severity );
check(
	'readiness severities',
	$severity,
	array(
		'block:acme/thing' => 'warning',
		'contact-form-7'   => 'warning',
		'elementor'        => 'blocker',
		'fluentform'       => 'warning',
		'revslider'        => 'blocker',
		'shortcode:box'    => 'warning',
		'woocommerce'      => 'blocker',
	)
);
check( 'blockers first', $findings[0]['severity'], 'blocker' );

$zip_path = sys_get_temp_dir() . '/uxs-forms-' . getmypid() . '.zip';
Writer::write( $zip_path, array(), array(), array(), null, '2026-01-01T00:00:00+00:00', $findings );
$zip = new ZipArchive();
$zip->open( $zip_path );
$report = json_decode( (string) $zip->getFromName( 'report.json' ), true );
$zip->close();
unlink( $zip_path );
check( 'report.json carries readiness', count( $report['readiness'] ), count( $findings ) );

// Code review of 9912125.
$GLOBALS['uxs_modules'] = array( 'redirections' );

$redirect_wpf = static fn( string $url ): array => source( WpFormsSource::class )->convert( 1, 't', array( 'fields' => array(), 'settings' => array( 'confirmations' => array( '1' => array( 'type' => 'redirect', 'redirect' => $url ) ) ) ) );
$redirect_fl  = static fn( string $url ): array => source( FluentFormsSource::class )->convert( 1, 't', array(), array( 'confirmation' => array( 'redirectTo' => 'customUrl', 'customUrl' => $url ) ), array() );
foreach ( array( 'wpforms' => $redirect_wpf, 'fluent' => $redirect_fl ) as $name => $convert ) {
	check( "1 {$name} external redirect allowed", $convert( 'https://pay.other.test/x' )['settings']['after_submit']['redirect_external'] ?? null, true );
	check( "1 {$name} same host redirect", $convert( 'https://example.test/x' )['settings']['after_submit']['redirect_external'] ?? null, false );
	$dynamic = $convert( 'https://pay.other.test/?m={x}' );
	check( "1 {$name} dynamic redirect reported", array( $dynamic['settings']['after_submit']['mode'], count( $dynamic['lost'] ) ), array( 'replace', 1 ) );
}

$cf7_mail = static fn( array $mail, string $form = '[email your-email]' ): array => source( ContactForm7Source::class )->convert( 1, 't', array( 'form' => $form, 'mail' => $mail, 'mail_2' => array(), 'messages' => array(), 'extra' => '' ) );
$m        = $cf7_mail( array( 'recipient' => 'a@x.test', 'body' => 'From: <[your-email]> <office@x.test>' ) );
check( '2 angle brackets survive a plain text body', $m['settings']['actions'][0]['message'], '<p>From: &lt;{your-email}&gt; &lt;office@x.test&gt;</p>' );
$m = $cf7_mail( array( 'recipient' => 'a@x.test', 'body' => '<p>Hi</p>', 'use_html' => true ) );
check( '2 html body untouched', $m['settings']['actions'][0]['message'], '<p>Hi</p>' );

$m = $cf7_mail( array( 'recipient' => 'a@x.test, "Doe, Jan" <jan@x.test>, Office <[your-email]>', 'additional_headers' => 'Reply-To: Visitor <[your-email]>' ) );
check( '3 cf7 one e-mail per recipient', array_column( $m['settings']['actions'], 'to' ), array( 'a@x.test', 'jan@x.test', '{your-email}' ) );
check( '3 cf7 reply-to address extracted', $m['settings']['actions'][0]['reply_to'], '{your-email}' );
$m = $cf7_mail( array( 'recipient' => 'a1@x.test,a2@x.test,a3@x.test,a4@x.test,a5@x.test,a6@x.test' ) );
check( '3 the five action limit is reported', array( count( $m['settings']['actions'] ), count( $m['lost'] ) ), array( 5, 1 ) );
$m = $cf7_mail( array( 'recipient' => 'nobody' ) );
check( '3 no usable recipient: no e-mail to the admin by accident', array( $m['settings']['actions'], count( $m['lost'] ) ), array( array(), 1 ) );
$w = static fn( array $note ): array => source( WpFormsSource::class )->convert( 1, 't', array( 'fields' => array(), 'settings' => array( 'notification_enable' => '1', 'notifications' => array( '1' => $note ) ) ) );
check( '3 wpforms recipient list', array_column( $w( array( 'email' => 'a@x.test,b@x.test' ) )['settings']['actions'], 'to' ), array( 'a@x.test', 'b@x.test' ) );
$f = source( FluentFormsSource::class )->convert( 1, 't', array(), array(), array( array( 'sendTo' => array( 'type' => 'email', 'email' => 'a@x.test, B <b@x.test>' ) ) ) );
check( '3 fluent recipient list', array_column( $f['settings']['actions'], 'to' ), array( 'a@x.test', 'b@x.test' ) );

$n = $w( array( 'email' => 'hr@x.test', 'conditional_logic' => '1', 'conditional_type' => 'go', 'conditionals' => array( array() ) ) );
check( '4 wpforms conditional e-mail skipped', array( $n['settings']['actions'], count( $n['lost'] ) ), array( array(), 1 ) );

$a = $cf7_mail( array(), '[acceptance ok] I accept <a href="/privacy">the policy</a> [/acceptance]' );
check( '5 acceptance keeps links', $a['fields'][0]['placeholder'], 'I accept <a href="/privacy">the policy</a>' );

$form  = array( 'map' => array( 'cv' => array( array( 'key' => 'cv', 'type' => 'file', 'label' => 'CV' ) ), 'two' => array( array( 'key' => 'two', 'type' => 'file', 'label' => 'Two' ) ) ) );
$files = AbstractFormsSource::convert_values( $form, array( 'cv' => 'https://x.test/a.pdf', 'two' => array( 'https://x.test/b.pdf', 'https://x.test/c.pdf' ) ) );
check( '6 file values are visible types', array_column( $files['snapshot'], 'type' ), array( 'url', 'text' ) );

$GLOBALS['wpdb'] = new class() {
	public $prefix = 'wp_';
	public $rows   = array();
	public function get_var() { return 'wp_rank_math_redirections'; }
	public function get_results() { return $this->rows; }
	public function prepare( $sql ) { return $sql; }
	public function esc_like( $s ) { return $s; }
};
$rank = static function ( string $pattern, string $comparison ): array {
	$GLOBALS['wpdb']->rows = array( array( 'id' => 1, 'sources' => serialize( array( array( 'pattern' => $pattern, 'comparison' => $comparison ) ) ), 'url_to' => '/t', 'header_code' => 301, 'hits' => 0, 'status' => 'active', 'last_accessed' => '0000-00-00 00:00:00' ) );
	$source = source( RedirectsSource::class );
	$out    = array( 'items' => array(), 'skipped' => array(), 'flags' => array() );
	$method = new ReflectionMethod( RedirectsSource::class, 'collect_rank_math' );
	$method->setAccessible( true );
	$method->invokeArgs( $source, array( &$out ) );
	return $out;
};
check( '7 module on: active rule stays active', $rank( 'old', 'exact' )['items'][0]['enabled'], true );
$GLOBALS['uxs_modules'] = array( 'sitemap' );
$off = $rank( 'old', 'exact' );
check( '7 module off: not enabled, reported', array( $off['items'][0]['enabled'], $off['flags']['module_off'] ?? 0 ), array( false, 1 ) );
$GLOBALS['uxs_modules'] = array( 'redirections' );
foreach ( array( 'start', 'end', 'contains', 'regex' ) as $comparison ) {
	check( "8 {$comparison}: lost query reported", $rank( 'old', $comparison )['flags']['query_dropped'] ?? 0, 1 );
}
check( '8 exact keeps the query', isset( $rank( 'old', 'exact' )['flags']['query_dropped'] ), false );
foreach ( array( 'start' => '/a@b', 'end' => 'a@b', 'contains' => 'a@b', 'regex' => 'a\\@b' ) as $comparison => $pattern ) {
	$delimited = \UxStudio\Modules\Redirects\Repository::delimit( $rank( ltrim( $pattern, '/' ), $comparison )['items'][0]['source'] );
	check( "9 {$comparison} with @ matches", preg_match( $delimited, '/a@b' ), 1 );
}

$one = Readiness::evaluate( array( 'plugins' => array( 'wpforms', 'polylang-pro' ), 'theme' => '', 'shortcodes' => array( 'wpforms' => 2 ), 'blocks' => array(), 'builders' => array(), 'unread' => 0 ) );
check( '10 free and paid are one plugin', array_column( $one, 'id' ), array( 'polylang', 'wpforms' ) );
check( '10 paid counts as active', (bool) strpos( $one[1]['reason'], '(active' ), true );

$lost = Readiness::evaluate( array( 'plugins' => array( 'woocommerce' ), 'theme' => '', 'shortcodes' => array(), 'blocks' => array(), 'builders' => array(), 'unread' => 0, 'products' => 5, 'comment_types' => array( 'review' => 7 ), 'post_types' => array( 'reference' => 2 ), 'pending_redirects' => array( 'redirection' => 3 ) ) );
check( '11 things the importer drops', array_column( $lost, 'severity', 'id' ), array( 'comments:review' => 'blocker', 'shop-products' => 'blocker', 'woocommerce' => 'blocker', 'post-type:reference' => 'warning', 'redirects:redirection' => 'warning' ) );

echo $failed ? "{$failed} FAILED\n" : "ALL PASSED\n";
exit( $failed ? 1 : 0 );
