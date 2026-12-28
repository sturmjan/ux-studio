<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of CspGuidance decisions.
 *
 *   php tests/csp-guidance.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }

$dir = dirname( __DIR__ ) . '/includes/Modules/SecurityOptimization/';
require $dir . 'CspRisk.php';
require $dir . 'CspGuidance.php';

use UxStudio\Modules\SecurityOptimization\CspGuidance;

$failed = 0;
function check( string $name, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	$failed += $ok ? 0 : 1;
}

$now = 1800000000;
$day = DAY_IN_SECONDS;
$ago = static fn( int $days ): string => gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
$src = static fn( string $host, int $first, int $hits = 10, string $service = '' ): array => array(
	'directive'    => 'script-src',
	'blocked_host' => $host,
	'service'      => $service,
	'first_seen'   => $ago( $first ),
	'hit_count'    => $hits,
);
$progress = static fn( array $rows, int $days ): array => CspGuidance::inventory_progress( $rows, $now - $days * $day, $now );

check( 'empty list is never ready', ! $progress( array(), 60 )['ready'] );
check( 'too early', ! $progress( array( $src( 'a.example.com', 9 ) ), 10 )['ready'] );
check( 'quiet for a week after two weeks', $progress( array( $src( 'a.example.com', 13 ) ), 14 )['ready'] );
check( 'a new source resets the quiet period', ! $progress( array( $src( 'a.example.com', 19 ), $src( 'b.other.net', 2 ) ), 20 )['ready'] );
check( 'another subdomain is not new', $progress( array( $src( 'a.clarity.ms', 19 ), $src( 'b.clarity.ms', 1 ) ), 20 )['ready'] );
check( 'another country domain of a service is not new', $progress( array( $src( 'www.google.cz', 19, 10, 'Google' ), $src( 'www.google.pl', 1, 10, 'Google' ) ), 20 )['ready'] );
check( 'a source seen once is still new', ! $progress( array( $src( 'a.example.com', 19 ), $src( 'gateway.test', 1, 1 ) ), 20 )['ready'] );
$busy = $progress( array( $src( 'a.example.com', 29 ), $src( 'b.other.net', 1 ) ), 30 );
check( 'a busy site is asked after 30 days anyway', $busy['ready'] && ! $busy['quiet'] );

$row = static fn( array $change = array() ): array => array_merge(
	array(
		'id'             => 1,
		'status'         => 'open',
		'policy_last'    => 'e',
		'candidate_seen' => $ago( 0 ),
		'directive'      => 'script-src',
		'blocked_host'   => 'evil.test',
		'source'         => 'https://evil.test',
		'reporters'      => 2,
	),
	$change
);
$never   = static fn(): bool => false;
$blocked = static fn( array $r, ?callable $allowed = null ): int => count( CspGuidance::blocked_rows( array( $r ), $now - $day, $allowed ?? $never ) );

check( 'blocked script is reported', 1 === $blocked( $row() ) );
check( 'one visitor is not enough', 0 === $blocked( $row( array( 'reporters' => 1 ) ) ) );
check( 'test policy reports are not "blocked"', 0 === $blocked( $row( array( 'policy_last' => 't' ) ) ) );
check( 'resolved is silent', 0 === $blocked( $row( array( 'status' => 'resolved' ) ) ) );
check( 'before Enforce is silent', 0 === $blocked( $row( array( 'candidate_seen' => $ago( 3 ) ) ) ) );
check( 'images are not reported', 0 === $blocked( $row( array( 'directive' => 'img-src' ) ) ) );
check( 'inline code has no source', 0 === $blocked( $row( array( 'source' => '' ) ) ) );
check( 'websocket is not covered by an https host', 1 === $blocked( $row( array( 'directive' => 'connect-src', 'source' => 'wss://evil.test' ) ), static fn(): bool => true ) );
check( 'allowed by now is silent', 0 === $blocked( $row(), static fn(): bool => true ) );

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
