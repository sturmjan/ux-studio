<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' ) { exit; }
/**
 * Regression test: a block theme runs wptexturize() over the finished template, which reads every "<" ... ">" inside a
 * script as a tag and turns && into &#038;&#038;. The runtime must contain no "<"; a custom script that does is printed
 * in wp_footer. The printed bytes must stay the ones the CSP hashes are made of. Standalone, with stubs.
 *
 *   php tests/forms-footer-scripts.php
 *
 * @package UxStudio
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'UXSTUDIO_VERSION', 'test' );

$wp = array( 'template' => false, 'ajax' => false, 'footer_done' => false, 'footer_priority' => null, 'hooks' => array() );

function __( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_html__( $text ) { return esc_html( $text ); }
function esc_html_e( $text ) { echo esc_html( $text ); }
function esc_url( $url ) { return esc_attr( $url ); }
function esc_url_raw( $url ) { return (string) $url; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function wp_kses_post( $html ) { return (string) $html; }
function wp_kses( $html ) { return (string) $html; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_generate_password( $length = 12 ) { return substr( str_repeat( 'abcdefgh', 4 ), 0, $length ); }
function rest_url( $path = '' ) { return 'https://site.test/wp-json/' . $path; }
function is_admin() { return false; }
function is_feed() { return false; }
function apply_filters( $hook, $value ) { return $value; }
function current_time() { return '2026-01-01'; }
function current_user_can() { return false; }
function is_user_logged_in() { return false; }
function wp_is_json_request() { return false; }
function wp_register_script() {}
function wp_enqueue_script() {}
function wp_script_is() { return false; }
function wp_doing_ajax() { return $GLOBALS['wp']['ajax']; }
function did_filter( $hook ) { return 'template_include' === $hook && $GLOBALS['wp']['template'] ? 1 : 0; }
function did_action( $hook ) { return 'wp_footer' === $hook && ( $GLOBALS['wp']['footer_done'] || null !== $GLOBALS['wp']['footer_priority'] ) ? 1 : 0; }
function doing_action( $hook ) { return 'wp_footer' === $hook && null !== $GLOBALS['wp']['footer_priority']; }
function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['wp']['hooks'][] = array( $hook, $callback, $priority ); }
$wp_filter = array( 'wp_footer' => new class() { public function current_priority(): int { return (int) $GLOBALS['wp']['footer_priority']; } } );

$dir = dirname( __DIR__ ) . '/includes/Modules/Forms/';
eval( 'namespace UxStudio\Modules\Forms; final class Module { const LAYOUTS = array( "plain", "card", "inline" ); }
final class Submissions { const HONEYPOT_FIELD = "hp"; }' );
foreach ( array( 'ScaleFields', 'Fields', 'FileStorage', 'Stats', 'AfterSubmit', 'PublicRenderer' ) as $class ) {
	require_once $dir . $class . '.php';
}

use UxStudio\Modules\Forms\AfterSubmit;
use UxStudio\Modules\Forms\PublicRenderer;

$failures = 0;
$assert   = static function ( string $name, bool $ok ) use ( &$failures ): void {
	$failures += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
};

$code    = 'if (detail && detail.formId < 10) { window.hookRan = 1; }';
$form    = static fn( int $id ): array => array(
	'id'          => $id,
	'title'       => 'T',
	'description' => '',
	'fields'      => array(),
	'settings'    => array( 'layout' => 'plain', 'tracking' => array( 'custom_js' => $code ) ),
);
$render  = static fn( int $id ): string => ( new PublicRenderer() )->render( $form( $id ) );
$footer  = static function (): string {
	ob_start();
	PublicRenderer::print_footer_scripts();
	return (string) ob_get_clean();
};
$runtime = '<script>' . PublicRenderer::runtime_body() . "</script>\n";
$hook    = static fn( int $id ): string => AfterSubmit::hook_script( $id, $code );
// Markup left next to the form that wptexturize() could break: any script that is not a JSON data block.
$clean   = static fn( string $html ): bool => 0 === preg_match( '#<script(?! type="application/json")#', $html );

$assert( 'the runtime has no "<", so wptexturize() cannot read a tag inside it', false === strpos( PublicRenderer::runtime_body(), '<' ) );

/* ── not a template render: next to the form ── */
$html = $render( 1 );
$assert( 'no template: hook and runtime stay next to the form', str_contains( $html, $hook( 1 ) ) && str_contains( $html, $runtime ) );
$assert( 'no template: nothing is hooked to the footer', array() === $wp['hooks'] );

$wp['template'] = true;
$wp['ajax']     = true;
$assert( 'AJAX: the hook stays next to the form', str_contains( $render( 2 ), $hook( 2 ) ) );
$wp['ajax'] = false;

/* ── template render (block theme) ── */
$a = $render( 3 );
$b = $render( 3 ) . $render( 4 );
$assert( 'template: the runtime stays in the markup, so a cached fragment keeps it', str_contains( $a, $runtime ) );
$assert( 'template: a custom script with "<" is not in the markup', ! str_contains( $a . $b, $hook( 3 ) ) && ! str_contains( $b, $hook( 4 ) ) );
$assert( 'template: the JSON config has no raw & or < to be mangled', 1 === preg_match( '#data-uxs-form-config="[^"]+">(.*?)</script>#s', $a, $m ) && false === strpbrk( $m[1], '&<' ) );
$assert( 'template: one wp_footer callback at priority 1000', 1 === count( $wp['hooks'] ) && 'wp_footer' === $wp['hooks'][0][0] && 1000 === $wp['hooks'][0][2] );
$assert( 'footer: hooks once per form, byte for byte what CSP hashes', $hook( 3 ) . $hook( 4 ) === $footer() );

/* ── a popup printed inside wp_footer, before and after our priority ── */
$wp['footer_priority'] = 10;
$assert( 'inside wp_footer, early: queued for later in the footer', ! str_contains( $render( 5 ), $hook( 5 ) ) && $hook( 5 ) === $footer() );
$wp['footer_priority'] = 1000;
$assert( 'inside wp_footer, too late: next to the form', str_contains( $render( 6 ), $hook( 6 ) ) );
$wp['footer_priority'] = null;
$wp['footer_done']     = true;
$assert( 'after wp_footer: next to the form', str_contains( $render( 7 ), $hook( 7 ) ) );

echo $failures ? "\n$failures FAILED\n" : "\nALL OK\n";
exit( $failures ? 1 : 0 );
