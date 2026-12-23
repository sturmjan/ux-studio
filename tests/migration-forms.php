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
function get_option( $name, $default = false ) { return 'admin_email' === $name ? 'admin@example.test' : $default; }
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

echo $failed ? "{$failed} FAILED\n" : "ALL PASSED\n";
exit( $failed ? 1 : 0 );
