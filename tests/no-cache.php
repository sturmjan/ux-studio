<?php
/**
 * Standalone test: Core\NoCache keeps uxstudio/ REST responses out of LiteSpeed and other caches.
 *
 *   php tests/no-cache.php
 *
 * Needs no WordPress (REST classes and hooks are stubbed). Exits non-zero when any case fails.
 *
 * @package UxStudio
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['actions'] = array();
	function do_action( string $tag, ...$args ) { $GLOBALS['actions'][] = array( $tag, $args ); }

	class WP_REST_Response {
		public $headers = array();
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		public function get_headers() { return $this->headers; }
	}
	class WP_REST_Request {
		public function __construct( private string $route, private string $method = 'GET' ) {}
		public function get_route() { return $this->route; }
		public function get_method() { return $this->method; }
	}

	require __DIR__ . '/../includes/Core/NoCache.php';

	use UxStudio\Core\NoCache;

	$ok = 0; $bad = 0;
	$t = function ( string $name, bool $cond, $info = '' ) use ( &$ok, &$bad ) {
		if ( $cond ) { ++$ok; echo "PASS $name\n"; } else { ++$bad; echo "FAIL $name " . json_encode( $info ) . "\n"; }
	};

	$r = NoCache::filter_rest( new WP_REST_Response(), null, new WP_REST_Request( '/uxstudio/v1/shield/challenge' ) );
	$t( 'challenge: LiteSpeed header', ( $r->headers['X-LiteSpeed-Cache-Control'] ?? '' ) === 'no-cache', $r->headers );
	$t( 'challenge: Cache-Control no-store', str_contains( $r->headers['Cache-Control'] ?? '', 'no-store' ), $r->headers );
	$t( 'challenge: litespeed hook called', in_array( 'litespeed_control_set_nocache', array_column( $GLOBALS['actions'], 0 ), true ) );
	$t( 'challenge: DONOTCACHEPAGE', defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );

	$p = new WP_REST_Response();
	$p->header( 'Cache-Control', 'public, max-age=300' );
	$r = NoCache::filter_rest( $p, null, new WP_REST_Request( '/uxstudio/v1/notice-board/open-data' ) );
	$t( 'deliberate public cache is kept', $r->headers['Cache-Control'] === 'public, max-age=300' && ! isset( $r->headers['X-LiteSpeed-Cache-Control'] ), $r->headers );

	$r = NoCache::filter_rest( new WP_REST_Response(), null, new WP_REST_Request( '/wp/v2/posts' ) );
	$t( 'foreign route untouched', array() === $r->headers, $r->headers );

	$p = new WP_REST_Response();
	$p->header( 'Cache-Control', 'public, max-age=300' );
	$r = NoCache::filter_rest( $p, null, new WP_REST_Request( '/uxstudio/v1/x', 'POST' ) );
	$t( 'POST is always no-cache', isset( $r->headers['X-LiteSpeed-Cache-Control'] ), $r->headers );

	echo "\n$ok passed, $bad failed\n";
	exit( $bad ? 1 : 0 );
}
