<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' ) { exit; }
/**
 * Standalone test of the wave protection helpers.
 *
 *   php tests/bot-throttle-wave.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../includes/Modules/BotThrottle/WaveGuard.php';

use UxStudio\Modules\BotThrottle\WaveGuard;

$fail  = 0;
$check = static function ( string $name, bool $ok ) use ( &$fail ): void {
	$fail += $ok ? 0 : 1;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
};
$now = 1800000000;
$t   = WaveGuard::token( 'secret', 'UA', $now );
$check( 'own token is valid', WaveGuard::valid( $t, 'secret', 'UA', $now + 60 ) );
$check( 'other User-Agent', ! WaveGuard::valid( $t, 'secret', 'UA2', $now ) );
$check( 'other secret', ! WaveGuard::valid( $t, 'x', 'UA', $now ) );
$check( 'expired', ! WaveGuard::valid( $t, 'secret', 'UA', $now + WaveGuard::TTL + 1 ) );
$check( 'stretched expiry', ! WaveGuard::valid( ( $now + 10 * WaveGuard::TTL ) . strstr( $t, '.' ), 'secret', 'UA', $now ) );
$check( 'garbage', ! WaveGuard::valid( 'abc', 'secret', 'UA', $now ) );
$page = WaveGuard::page( $t, true, 'n', 'cs', 'Wait', 'NoScript', '</script>' );
$check( 'token not readable in source', false === strpos( $page, $t ) && false !== strpos( $page, strrev( $t ) ) );
$check( 'text cannot close the script', 1 === substr_count( $page, '</script>' ) );
foreach ( array( '/feed/', '/clanek/feed', '/sitemap_index.xml', '/robots.txt', '/wp-json/wc/v3' ) as $uri ) {
	$check( "skipped $uri", WaveGuard::skipped_request( $uri, array(), array() ) );
}
$check( 'skipped wc-ajax', WaveGuard::skipped_request( '/?wc-ajax=x', array( 'wc-ajax' => 'x' ), array() ) );
$check( 'skip path', WaveGuard::skipped_request( '/platba/navrat', array(), array( '/platba/' ) ) );
$check( 'article is checked', ! WaveGuard::skipped_request( '/clanek/?a=1', array( 'a' => 1 ), array( '' ) ) );
$check( 'feedback page is checked', ! WaveGuard::skipped_request( '/feedback/', array(), array() ) );
exit( $fail ? 1 : 0 );
