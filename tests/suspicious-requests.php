<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of the suspicious host block and the Elementor Pro licence write limiter.
 * Needs no WordPress and no database:
 *
 *   php tests/suspicious-requests.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
$root = dirname( __DIR__ );
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
class WP_Error { public $code; public function __construct( $code = '', $msg = '' ) { $this->code = $code; } }
require_once $root . '/includes/Modules/SecurityOptimization/SuspiciousRequests.php';

use UxStudio\Modules\SecurityOptimization\SuspiciousRequests as S;

$fail = 0;
$assert = function ( $name, $ok ) use ( &$fail ) { echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; if ( ! $ok ) { $fail++; } };

$assert( 'blocked: exact host', S::is_blocked_url( 'http://norefer.fyi/x.json' ) );
$assert( 'blocked: subdomain', S::is_blocked_url( 'http://wn.norefer.fyi/elementor/templates/5.json' ) );
$assert( 'blocked: upper case and trailing dot', S::is_blocked_url( 'https://WN.NoRefer.FYI./a' ) );
$assert( 'not blocked: similar name', ! S::is_blocked_url( 'https://evilnorefer.fyi/a' ) );
$assert( 'not blocked: host only in the path', ! S::is_blocked_url( 'https://example.com/norefer.fyi' ) );
$assert( 'not blocked: normal host', ! S::is_blocked_url( 'https://api.wordpress.org/core/version-check/1.7/' ) );
$assert( 'not blocked: no host', ! S::is_blocked_url( '/relative' ) );
$assert( 'filter: error for a blocked host', S::filter_request( false, array(), 'http://wn.norefer.fyi/a' ) instanceof WP_Error );
$assert( 'filter: pass through otherwise', false === S::filter_request( false, array(), 'https://example.com/' ) );

$now = 1000000;
$old = array( 'value' => array( 'license' => 'x' ), 'timeout' => $now + 7200 );
$assert( 'licence: same value, valid for 2 h -> old kept', $old === S::keep_license_value( array( 'value' => array( 'license' => 'x' ), 'timeout' => $now + 9000 ), $old, $now ) );
$assert( 'licence: changed value -> written', array( 'value' => 'y', 'timeout' => $now + 9000 ) === S::keep_license_value( array( 'value' => 'y', 'timeout' => $now + 9000 ), $old, $now ) );
$soon = array( 'value' => 'x', 'timeout' => $now + 1800 );
$assert( 'licence: under an hour left -> written', array( 'value' => 'x', 'timeout' => $now + 99999 ) === S::keep_license_value( array( 'value' => 'x', 'timeout' => $now + 99999 ), $soon, $now ) );
$assert( 'licence: no stored value -> written', 'new' === S::keep_license_value( 'new', false, $now ) );

exit( $fail ? 1 : 0 );
