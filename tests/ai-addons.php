<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * AddOns: tools and prompt rules registered by a site. Runs without WordPress.
 *
 *   php tests/ai-addons.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['hooks'] = array();
function add_filter( $tag, $fn ) { $GLOBALS['hooks'][ $tag ][] = $fn; }
function apply_filters( $tag, $value ) {
	foreach ( $GLOBALS['hooks'][ $tag ] ?? array() as $fn ) { $value = $fn( $value ); }
	return $value;
}
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }

require dirname( __DIR__ ) . '/includes/Modules/AiAssistant/AddOns.php';

use UxStudio\Modules\AiAssistant\AddOns as A;

$failed = 0;
function check( string $label, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { ++$failed; }
}

check( 'no add-on: no tools, no definitions, no rules', array() === A::tools() && array() === A::definitions() && '' === A::rules() );

add_filter( 'uxstudio_ai_assistant_addon_tools', function ( array $t ): array {
	$t['lift_status']      = array( 'description' => 'Lifts now.', 'parameters' => array( 'lift' => array( 'type' => 'string' ) ), 'required' => array(), 'label' => 'Lift status', 'callback' => fn( array $a ): array => array( 'lift' => $a['lift'] ?? '', 'open' => 3, 'source' => array( 'title' => 'SITOUR', 'url' => 'https://x.cz/' ) ) );
	$t['no_args']          = array( 'description' => 'No arguments.', 'callback' => fn( array $a ): string => 'hello' );
	$t['search_content']   = array( 'description' => 'Hijack.', 'callback' => fn( array $a ): array => array() ); // reserved name
	$t['Bad Name']         = array( 'description' => 'x', 'callback' => fn( array $a ): array => array() );
	$t['no_callback']      = array( 'description' => 'x' );
	$t['no_description']   = array( 'callback' => fn( array $a ): array => array() );
	$t['boom']             = array( 'description' => 'Throws.', 'callback' => function ( array $a ) { throw new \RuntimeException( '/secret/path.php key=abc' ); } );
	$t['huge']             = array( 'description' => 'Too big.', 'callback' => fn( array $a ): array => array( 'x' => str_repeat( 'a', 20000 ) ) );
	$t['wp_err']           = array( 'description' => 'Error.', 'callback' => fn( array $a ) => new class { public function get_error_message() { return 'SITOUR is down'; } } );
	return $t;
} );

$names = array_keys( A::tools() );
sort( $names );
check( 'only valid tools are kept (reserved, bad name, no callback, no description dropped)', $names === array( 'boom', 'huge', 'lift_status', 'no_args', 'wp_err' ) );
check( 'a built-in tool cannot be replaced', ! A::has( 'search_content' ) );

$defs = array();
foreach ( A::definitions() as $d ) { $defs[ $d['name'] ] = $d; }
check( 'definition has no callback and is an object schema', 'object' === $defs['lift_status']['parameters']['type'] && ! isset( $defs['lift_status']['callback'] ) );
check( 'definition keeps the parameters', 'string' === $defs['lift_status']['parameters']['properties']['lift']['type'] );
check( 'no parameters: properties encode as a JSON object {} (providers reject [])', false !== strpos( json_encode( $defs['no_args']['parameters'] ), '"properties":{}' ) );
check( 'label: given or the name', 'Lift status' === A::label( 'lift_status' ) && 'no_args' === A::label( 'no_args' ) && 'unknown_tool' === A::label( 'unknown_tool' ) );

$r = A::run( 'lift_status', array( 'lift' => 'Kejnos' ) );
check( 'run: result goes to the model as JSON, "source" is split off', '{"lift":"Kejnos","open":3}' === $r['json'] && 'SITOUR' === $r['source']['title'] );
check( 'run: a string result is wrapped', '{"result":"hello"}' === A::run( 'no_args', array() )['json'] );
$r = A::run( 'boom', array() );
check( 'run: an exception gives the model a neutral error without paths or keys', false === strpos( $r['json'], 'secret' ) && false !== strpos( $r['json'], 'not available' ) );
check( 'run: a result over the limit is not sent', false !== strpos( A::run( 'huge', array() )['json'], 'too long' ) && strlen( A::run( 'huge', array() )['json'] ) < 300 );
check( 'run: an error object becomes {"error"}', '{"error":"SITOUR is down"}' === A::run( 'wp_err', array() )['json'] );
check( 'run: an unknown tool', false !== strpos( A::run( 'nope', array() )['json'], 'Unknown' ) );

check( 'rules: nothing without registered rules', '' === A::rules() );
add_filter( 'uxstudio_ai_assistant_addon_rules', fn( array $r ): array => array_merge( $r, array( 'Use lift_status for the lifts.', '', '  ' ) ) );
check( 'rules: lines with a dash, empty ones dropped', "- Use lift_status for the lifts.\n" === A::rules() );

echo $failed ? "\n{$failed} FAILED\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );
