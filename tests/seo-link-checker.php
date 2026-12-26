<?php
/**
 * Broken link checker: SSRF, HEAD then GET, throttle, retries. No real requests: php tests/seo-link-checker.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Core\PinnedHttp;
use UxStudio\Seo\Links\Checker;

function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code'] ?? 0; }
function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ $h ] ?? ''; }
function wp_safe_remote_request() { throw new RuntimeException( 'a real request was made' ); }

$log     = array();
$answers = array();
PinnedHttp::set_resolver( static function ( $host ) {
	return array( 'intranet.test' => array( '10.0.0.5' ), 'meta.test' => array( '169.254.169.254' ), 'mixed.test' => array( '93.184.216.34', '127.0.0.1' ), 'gone.test' => array() )[ $host ] ?? array( filter_var( $host, FILTER_VALIDATE_IP ) ? $host : '93.184.216.34' );
} );
PinnedHttp::set_transport( static function ( $url, $args ) use ( &$log, &$answers ) {
	$log[] = array( $args['method'], $url, $args['user-agent'] );
	return $answers[ $args['method'] . ' ' . $url ] ?? array( 'code' => 200 );
} );

foreach ( array( 'http://intranet.test/', 'http://meta.test/latest', 'http://mixed.test/', 'http://127.0.0.1/', 'http://[::1]/', 'ftp://x.test/', 'http://public.test:22/' ) as $url ) {
	is_same( "blocked {$url}", 'skipped', Checker::probe( $url )['outcome'] );
}
is_same( 'nothing was sent', array(), $log );

$answers['HEAD http://public.test/hop'] = array( 'code' => 302, 'headers' => array( 'location' => 'http://intranet.test/admin' ) );
is_same( 'redirect into the private network', 'skipped', Checker::probe( 'http://public.test/hop' )['outcome'] );
is_same( 'only the public hop', 1, count( $log ) );

$log = array();
is_same( 'ok with HEAD only', array( 'ok', 1 ), array( Checker::probe( 'https://public.test/' )['outcome'], count( $log ) ) );
check( 'user agent without personal data', ! str_contains( $log[0][2], 'example.test' ) && ! str_contains( $log[0][2], '@' ) );

$log = array();
$answers['HEAD https://public.test/nohead'] = array( 'code' => 405 );
is_same( 'GET confirms', 'ok', Checker::probe( 'https://public.test/nohead' )['outcome'] );
is_same( 'HEAD then GET', array( 'HEAD', 'GET' ), array_column( $log, 0 ) );

$answers['HEAD https://public.test/404'] = $answers['GET https://public.test/404'] = array( 'code' => 404 );
is_same( 'broken', array( 'outcome' => 'broken', 'code' => 404, 'error' => '' ), Checker::probe( 'https://public.test/404' ) );
is_same( 'rate limited is not broken', 'later', Checker::judge( array( 'code' => 429 ) )['outcome'] );
is_same( 'forbidden is not broken', 'restricted', Checker::judge( array( 'code' => 403 ) )['outcome'] );
is_same( 'unresolvable', 'broken', Checker::probe( 'https://gone.test/' )['outcome'] );

$first = Checker::next_state( 0, 'broken', 2, 14 );
is_same( 'first failure is only suspected', array( 'suspect', 1 ), array( $first['state'], $first['failures'] ) );
is_same( 'second failure is reported', 'broken', Checker::next_state( 1, 'broken', 2, 14 )['state'] );
is_same( 'success resets', array( 'state' => 'ok', 'failures' => 0, 'wait' => 14 * 86400 ), Checker::next_state( 5, 'ok', 2, 14 ) );
is_same( 'later keeps the count', 1, Checker::next_state( 1, 'later' )['failures'] );

Checker::reset_throttle();
check( 'first request', Checker::throttle( 'a.test', 100.0, 3 ) );
check( 'same host too soon', ! Checker::throttle( 'a.test', 101.0, 3 ) );
check( 'other host', Checker::throttle( 'b.test', 101.0, 3 ) );
check( 'after the delay', Checker::throttle( 'a.test', 103.5, 3 ) );
done();
