<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' ) { exit; }
/**
 * Test of the builder's live preview (PLAN.md 50.4): the posted definition is sanitized, nothing that runs or
 * submits reaches the document, and the public rendering stays as it was. Standalone, with stubs of the few
 * WordPress functions used; nothing is stored.
 *
 *   php tests/forms-preview.php
 *
 * @package UxStudio
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'UXSTUDIO_VERSION', 'test' );

function __( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_html__( $text ) { return esc_html( $text ); }
function esc_html_e( $text ) { echo esc_html( $text ); }
function esc_url( $url ) { return 0 === stripos( (string) $url, 'javascript:' ) ? '' : esc_attr( $url ); }
function esc_url_raw( $url ) { return 0 === stripos( (string) $url, 'javascript:' ) ? '' : (string) $url; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function sanitize_textarea_field( $text ) { return sanitize_text_field( $text ); }
// Crude stand-ins: enough to see that the renderer's inputs went through them.
function wp_kses( $html ) { return preg_replace( '#<script\b.*?</script>#is', '', (string) $html ); }
function wp_kses_post( $html ) { return wp_kses( $html ); }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_generate_password( $length = 12 ) { return substr( str_repeat( 'abcdefgh', 4 ), 0, $length ); }
function rest_url( $path = '' ) { return 'https://site.test/wp-json/' . $path; }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function apply_filters( $hook, $value ) { return $value; }
function current_time() { return '2026-01-01'; }
function wp_register_script() {}
function wp_enqueue_script() {}
function wp_script_is() { return false; }

/** Stands in for the module: records what the preview hands to the sanitizer. */
$dir = dirname( __DIR__ ) . '/includes/Modules/Forms/';
eval( 'namespace UxStudio\Modules\Forms; final class Module {
	const LAYOUTS = array( "plain", "card", "inline" );
	public array $calls = array();
	public function guard_settings( array $in, array $old ): array { $this->calls[] = "guard"; return $in; }
	public function sanitize_settings( $s ): array { $this->calls[] = "sanitize"; return (array) $s; }
}
final class AfterSubmit {
	const ICON_SVG = "";
	public static function default_message() { return "Thanks"; }
	public static function box_html( $d ) { return ""; }
	public static function done_css() { return ""; }
	public static function client_tracking( $t ) { return (object) array(); }
	public static function hook_script( $id, $code ) { return "<script>" . $code . "</script>"; }
}
final class Submissions { const HONEYPOT_FIELD = "hp"; }' );
foreach ( array( 'ScaleFields', 'Fields', 'FileStorage', 'Stats', 'PublicRenderer', 'Preview' ) as $class ) {
	require_once $dir . $class . '.php';
}

use UxStudio\Modules\Forms\Module;
use UxStudio\Modules\Forms\Preview;
use UxStudio\Modules\Forms\PublicRenderer;

$failures = 0;
$assert   = static function ( string $name, bool $ok ) use ( &$failures ): void {
	$failures += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
};
$has = static fn( string $haystack, string $needle ): bool => false !== strpos( $haystack, $needle );

$saved = array(
	'id'          => 7,
	'title'       => 'Saved title',
	'description' => '',
	'fields'      => array(),
	'settings'    => array( 'layout' => 'card', 'tracking' => array( 'custom_js' => 'alert("hook")' ) ),
);
$module = new Module();
$posted = array(
	'title'  => 'New <script>x()</script><b>title</b>',
	'fields' => array(
		array( 'type' => 'text', 'key' => 'name', 'label' => 'Name <img src=x onerror=y>', 'width' => 49 ),
		array( 'type' => 'text', 'key' => 'name', 'label' => 'Twice' ),
		array( 'type' => 'evil', 'key' => 'no', 'label' => 'Unknown type' ),
		array( 'type' => 'html', 'key' => 'h', 'html' => '<p>ok</p><script>bad()</script>' ),
		array( 'type' => 'step', 'key' => 's', 'label' => 'Second' ),
		array( 'type' => 'captcha', 'key' => 'c' ),
	),
);
$form   = Preview::form( $saved, $posted, $module );

$assert( 'title is sanitized like on save', 'New x()title' === $form['title'] );
$assert( 'unknown field type is dropped', 5 === count( $form['fields'] ) );
$assert( 'duplicate keys are made unique', 'name_2' === $form['fields'][1]['key'] );
$assert( 'width snaps to an allowed step', 50 === $form['fields'][0]['width'] );
$assert( 'tracking and the custom script never reach a preview', ! isset( $form['settings']['tracking'] ) );
$assert( 'stored settings are used when none are posted', array() === $module->calls && 'card' === $form['settings']['layout'] );
Preview::form( $saved, array( 'settings' => array( 'layout' => 'plain' ) ), $module );
$assert( 'posted settings go through the same guard and sanitizer', array( 'guard', 'sanitize' ) === $module->calls );
$assert( 'a posted definition that is not a list gives no fields', array() === Preview::form( $saved, array( 'fields' => 'x' ), $module )['fields'] );

$doc = Preview::document( $form );
$assert( 'the document draws the unsaved fields', $has( $doc, 'data-uxs-field="name_2"' ) && $has( $doc, '>Twice' ) );
$assert( 'no script or markup from the definition', ! $has( $doc, 'bad()' ) && ! $has( $doc, 'onerror' ) && ! $has( $doc, 'alert("hook")' ) );
$assert( 'CSP forbids requests and form posts', $has( $doc, 'default-src &#039;none&#039;' ) && $has( $doc, 'form-action &#039;none&#039;' ) && ! $has( $doc, 'connect-src' ) );
$assert( 'there is no submit endpoint in the config', $has( $doc, '"restUrl":""' ) && ! $has( $doc, 'forms\/submit' ) );
$assert( 'CAPTCHA is only a placeholder', $has( $doc, 'uxs-fp-captcha-placeholder' ) );
$assert( 'multi-step markup is there', 2 === substr_count( $doc, '<fieldset class="uxs-fp-step"' ) );
$assert( 'the submit guard is registered before the runtime', strpos( $doc, "addEventListener( 'submit'" ) < strpos( $doc, 'window.UxStudioForms = ' ) );
$assert( 'the runtime is printed once', 1 === substr_count( $doc, 'window.UxStudioForms = ' ) );
$assert( 'styles are printed on every preview', $has( Preview::document( $form ), '.uxs-fp-row{display:grid' ) );

$form['fields'] = array_slice( $form['fields'], 0, 1 );
$public         = ( new PublicRenderer() )->render( $form );
$assert( 'public render still has styles, the runtime and the submit endpoint', $has( $public, '.uxs-fp-row{display:grid' ) && $has( $public, 'window.UxStudioForms = ' ) && $has( $public, 'forms\/submit' ) );

echo $failures ? "$failures failure(s)\n" : "All form preview checks passed\n";
exit( $failures ? 1 : 0 );
