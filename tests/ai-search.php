<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * AI Search: what a public search may return, input limits, rate limits. Runs without WordPress and without a
 * database (stubs).
 *
 *   php tests/ai-search.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );

	class WP_Post {
		public $ID, $post_type = 'post', $post_status = 'publish', $post_password = '', $post_title = '', $post_content = '', $post_excerpt = '';
		function __construct( array $data ) { foreach ( $data as $k => $v ) { $this->$k = $v; } }
	}
	class WP_REST_Request implements ArrayAccess {
		function __construct( private array $p = array() ) {}
		function offsetExists( $k ): bool { return isset( $this->p[ $k ] ); }
		function offsetGet( $k ): mixed { return $this->p[ $k ] ?? null; }
		function offsetSet( $k, $v ): void { $this->p[ $k ] = $v; }
		function offsetUnset( $k ): void { unset( $this->p[ $k ] ); }
	}
	class WP_REST_Response {
		public $headers = array();
		function __construct( public $data = null, public $status = 200 ) {}
		function header( $k, $v ) { $this->headers[ $k ] = $v; }
	}

	$GLOBALS['posts'] = $GLOBALS['routes'] = $GLOBALS['transients'] = array();
	$GLOBALS['opts']  = array();

	function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
	function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; }
	function wp_salt() { return 'salt'; }
	function apply_filters( $t, $v ) { return $v; }
	function register_rest_route( $ns, $route, $args ) { $GLOBALS['routes'][ $route ] = $args; }
	function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ) ) ); }
	function strip_shortcodes( $s ) { return preg_replace( '/\[[^\]]*\]/', '', $s ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function _prime_post_caches() {}
	function is_post_type_viewable( $t ) { return in_array( $t, array( 'post', 'page', 'product' ), true ); }
	function get_the_title( $p ) { return $p->post_title; }
	function get_permalink( $p ) { return 'https://example.test/?p=' . $p->ID; }
	function get_the_post_thumbnail_url() { return false; }
	function get_post_type_object( $t ) { return (object) array( 'labels' => (object) array( 'singular_name' => ucfirst( $t ) ) ); }

	spl_autoload_register(
		static function ( $class ) {
			$file = dirname( __DIR__ ) . '/includes/' . str_replace( array( 'UxStudio\\', '\\' ), array( '', '/' ), $class ) . '.php';
			if ( is_file( $file ) ) { require $file; }
		}
	);

	use UxStudio\Core\Modules;
	use UxStudio\Modules\AiSearch\Module;
	use UxStudio\Modules\AiSearch\RestController;
	use UxStudio\Modules\AiSearch\SearchService;

	$failed = 0;
	function check( string $label, bool $ok ): void {
		global $failed;
		echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
		if ( ! $ok ) { ++$failed; }
	}

	check( 'the module is not on after a fresh install', ! in_array( 'ai-search', Modules::DEFAULT_ACTIVE, true ) );

	check( 'query: an array from the address bar is ignored', '' === SearchService::clean_query( array( 'x' ) ) );
	check( 'query: tags stripped and cut to the maximum', SearchService::MAX_QUERY === mb_strlen( SearchService::clean_query( '<b>' . str_repeat( 'á', 500 ) . '</b>' ) ) );
	check( 'highlight: markup is escaped around the marks', '&lt;i&gt; <mark>dress</mark>' === SearchService::highlight( '<i> dress', 'dress' ) );

	// What may be returned, whatever the index says.
	$add = static function ( array $p ) { $GLOBALS['posts'][ $p['ID'] ] = new WP_Post( $p ); };
	$add( array( 'ID' => 1, 'post_title' => 'Public dress', 'post_content' => 'Text [secret_shortcode] of the page' ) );
	$add( array( 'ID' => 2, 'post_title' => 'Draft dress', 'post_status' => 'draft' ) );
	$add( array( 'ID' => 3, 'post_title' => 'Private dress', 'post_status' => 'private' ) );
	$add( array( 'ID' => 4, 'post_title' => 'Locked dress', 'post_password' => 'x' ) );
	$add( array( 'ID' => 5, 'post_title' => 'Internal dress', 'post_type' => 'internal_note' ) );
	$finish     = new ReflectionMethod( SearchService::class, 'finish' );
	$finish->setAccessible( true );
	$candidates = array( array_map( static fn( $id ) => array( 'id' => $id ), array( 1, 2, 3, 4, 5, 99 ) ) );
	$items      = $finish->invoke( null, $candidates, 'dress', 10 );
	check( 'only the published public post is returned (no draft, private, password, hidden type, deleted)', array( 1 ) === array_column( $items, 'id' ) );
	check( 'the excerpt comes from the live post without shortcodes', 'Text  of the page' === $items[0]['snippet'] || 'Text of the page' === $items[0]['snippet'] );

	// Public routes: bounded input, rate limit per IP.
	$module     = ( new ReflectionClass( Module::class ) )->newInstanceWithoutConstructor();
	$controller = new RestController( $module );
	$controller->register_routes();
	$routes = $GLOBALS['routes'];
	check( 'two public GET routes', array( '/ai-search/suggest', '/ai-search/search' ) === array_keys( $routes ) );
	foreach ( $routes as $path => $route ) {
		check( "$path: the query has a length limit that is validated", 200 === $route['args']['q']['maxLength'] && 'rest_validate_request_arg' === $route['args']['q']['validate_callback'] );
	}
	foreach ( array( 'suggest' => array( 'search_suggest', RestController::SUGGEST_LIMIT ), 'search' => array( 'search', RestController::SEARCH_LIMIT ) ) as $method => $cfg ) {
		for ( $i = 0; $i < $cfg[1]; $i++ ) {
			\UxStudio\Modules\AiAssistant\PublicGuard::hit( $cfg[0], $cfg[1], 60 );
		}
		check( "$method: refused with 429 over the limit", 429 === $controller->$method( new WP_REST_Request( array( 'q' => 'dress' ) ) )->status );
	}

	// A search must never cost AI credits.
	$code = '';
	foreach ( glob( dirname( __DIR__ ) . '/includes/Modules/AiSearch/*.php' ) as $file ) {
		$code .= file_get_contents( $file );
	}
	check( 'no AI provider or vector search is used', ! preg_match( '/ProviderFactory|ChatEngine|ChatTools|VectorSearch|wp_remote_/', $code ) );

	exit( $failed ? 1 : 0 );
