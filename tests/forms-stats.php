<?php
/**
 * Standalone test of the per-form statistics (PLAN.md 50.4): what is counted and what is left out, validation of the
 * public beacon, the funnel report and the SQL of the counters. WordPress is stubbed.
 *
 *   php tests/forms-stats.php
 *
 * Exits non-zero when any case fails. Nothing is written anywhere.
 *
 * @package UxStudio
 */

namespace UxStudio\Core {
	// Test only: never runs over HTTP (the release zip also excludes tests/).
	if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }

	final class Settings {
		public function __construct( string $option ) {}
		public function get( string $key, $default = null ) { return $GLOBALS['bot_throttle_on']; }
	}
	final class ClientIp {
		public static function get( string $mode = 'auto' ): string { return '203.0.113.7'; }
	}
}

namespace UxStudio\Modules\BotThrottle {
	final class Guard {
		public static function exceeded( string $context, int $max, int $window, int $ban ): bool { $GLOBALS['guard'][] = $context; return $GLOBALS['guard_banned']; }
	}
}

namespace UxStudio\Rest {
	abstract class Controller {
		public const NS = 'uxstudio/v1';
		protected function ok( $data ) { return $data; }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'MINUTE_IN_SECONDS', 60 );

	function __( $t ) { return $t; }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function home_url() { return 'https://www.example.cz/blog'; }
	function rest_url( $path ) { return 'https://www.example.cz/blog/wp-json/' . $path; }
	function esc_url_raw( $u ) { return $u; }
	function is_admin() { return $GLOBALS['is_admin']; }
	function wp_doing_ajax() { return $GLOBALS['ajax']; }
	function is_preview() { return $GLOBALS['is_preview']; }
	function is_customize_preview() { return false; }
	function apply_filters( $hook, $value ) { return $value; }
	function wp_validate_auth_cookie() { return $GLOBALS['cookie_user']; }
	function user_can( $id, $cap ) { return 1 === $id; }
	function current_user_can( $cap ) { return $GLOBALS['current_can']; }
	function wp_salt() { return 'salt'; }
	function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
	function set_transient( $k, $v ) { $GLOBALS['transients'][ $k ] = $v; }
	function current_time( $format ) { return gmdate( $format, strtotime( '2026-03-02 12:00:00 UTC' ) ); }

	class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
	}
	class WP_REST_Request {
		public function __construct( private array $p ) {}
		public function get_param( $k ) { return $this->p[ $k ] ?? null; }
	}

	$GLOBALS['wpdb'] = new class() {
		public string $prefix = 'wp_';
		public array $queries = array();
		public function prepare( $sql, ...$args ) {
			return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args );
		}
		public function query( $sql ) { $this->queries[] = $sql; return 1; }
		public function delete( $table, $where ) { $this->queries[] = "DELETE {$table} " . json_encode( $where ); return 1; }
	};

	require dirname( __DIR__ ) . '/includes/Modules/Forms/Stats.php';

	use UxStudio\Modules\Forms\Stats;

	$failures = 0;
	$assert   = static function ( string $name, bool $ok, string $detail = '' ) use ( &$failures ): void {
		if ( ! $ok ) {
			++$failures;
		}
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' => ' . $detail ) . PHP_EOL;
	};
	$reset = static function (): void {
		$GLOBALS['is_admin']        = false;
		$GLOBALS['ajax']            = false;
		$GLOBALS['is_preview']      = false;
		$GLOBALS['cookie_user']     = 0;
		$GLOBALS['current_can']     = false;
		$GLOBALS['bot_throttle_on'] = true;
		$GLOBALS['guard_banned']    = false;
		$GLOBALS['guard']           = array();
		$GLOBALS['transients']      = array();
		$GLOBALS['wpdb']->queries   = array();
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';
		$_SERVER['HTTP_HOST']       = 'www.example.cz';
		unset( $_SERVER['HTTP_ORIGIN'], $_GET['elementor-preview'] );
	};
	$reset();

	/* ── who is counted ── */
	$assert( 'count: an ordinary browser', Stats::should_count() );
	foreach ( array( '', 'Googlebot/2.1 (+http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; bingbot/2.0)', 'Mozilla/5.0 HeadlessChrome/131.0', 'curl/8.4.0', 'facebookexternalhit/1.1', 'python-requests/2.31', 'Chrome-Lighthouse' ) as $ua ) {
		$assert( 'bot: ' . ( '' === $ua ? '(empty)' : $ua ), Stats::is_bot( $ua ) );
	}
	$assert( 'bot: a Cubot phone is not a bot', ! Stats::is_bot( 'Mozilla/5.0 (Linux; Android 12; CUBOT P50) Mobile Safari/537.36' ) );

	$GLOBALS['cookie_user'] = 1;
	$assert( 'count: an editor known only by the login cookie is left out', ! Stats::should_count() );
	$GLOBALS['cookie_user'] = 2;
	$assert( 'count: a logged-in subscriber is counted', Stats::should_count() );
	$reset();

	$_SERVER['HTTP_ORIGIN'] = 'https://www.example.cz';
	$assert( 'origin: own site', Stats::should_count() );
	$_SERVER['HTTP_ORIGIN'] = 'null';
	$assert( 'origin: a sandboxed preview iframe (null) is left out', ! Stats::should_count() );
	$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
	$assert( 'origin: a foreign site is left out', ! Stats::should_count() );
	$reset();

	/* ── previews get no beacon address ── */
	$form = array( 'id' => 5, 'status' => 'active', 'fields' => array() );
	$assert( 'preview: front end reports', 'https://www.example.cz/blog/wp-json/uxstudio/v1/forms/hit' === Stats::beacon_url( $form ) );
	$GLOBALS['is_admin'] = true;
	$assert( 'preview: an admin screen does not', '' === Stats::beacon_url( $form ) );
	$GLOBALS['ajax'] = true;
	$assert( 'preview: a visitor loading the form over admin-ajax does', '' !== Stats::beacon_url( $form ) );
	$GLOBALS['current_can'] = true;
	$assert( 'preview: an editor over admin-ajax does not', '' === Stats::beacon_url( $form ) );
	$reset();
	$GLOBALS['is_preview'] = true;
	$assert( 'preview: a post preview does not', '' === Stats::beacon_url( $form ) );
	$reset();
	$_GET['elementor-preview'] = '12';
	$assert( 'preview: the Elementor editor does not', '' === Stats::beacon_url( $form ) );
	$reset();

	/* ── steps and validation ── */
	$multi = array(
		'fields' => array(
			array( 'type' => 'step', 'step_title' => 'You' ),
			array( 'type' => 'text' ),
			array( 'type' => 'step', 'step_title' => 'Order' ),
			array( 'type' => 'text' ),
			array( 'type' => 'step' ),
		),
	);
	$assert( 'steps: a leading step field opens no empty step', array( 'You', 'Order', '' ) === Stats::step_titles( $multi['fields'] ) );
	$assert( 'steps: fields before the first step field are step 1', array( '', 'B' ) === Stats::step_titles( array( array( 'type' => 'text' ), array( 'type' => 'step', 'step_title' => 'B' ) ) ) );
	$assert( 'steps: a form without steps has one', array( '' ) === Stats::step_titles( array( array( 'type' => 'text' ) ) ) );
	$assert( 'valid: view and start', 0 === Stats::valid_step( 'view', 99, $multi ) && 0 === Stats::valid_step( 'start', null, $multi ) );
	$assert( 'valid: a step inside the form', 2 === Stats::valid_step( 'step', 2, $multi ) && 1 === Stats::valid_step( 'step', '1', $multi ) );
	$bad = array( array( 'step', 0 ), array( 'step', 3 ), array( 'step', -1 ), array( 'step', '1.5' ), array( 'step', array( 1 ) ), array( 'step', null ), array( 'submit', 0 ), array( 'x', 0 ), array( array( 'view' ), 0 ) );
	foreach ( $bad as $case ) {
		$assert( 'invalid: ' . json_encode( $case ), null === Stats::valid_step( $case[0], $case[1], $multi ) );
	}
	$assert( 'invalid: a step of a single-step form', null === Stats::valid_step( 'step', 1, $form ) );

	/* ── counters ── */
	Stats::increment( 5, 'step', 2 );
	$sql = $GLOBALS['wpdb']->queries[0];
	$assert( 'sql: one atomic, capped upsert', false !== strpos( $sql, "VALUES (5, '2026-03-02', 'step', 2, 1)" ) && false !== strpos( $sql, 'ON DUPLICATE KEY UPDATE hits = LEAST(hits + 1, 1000000)' ), $sql );
	$reset();
	Stats::prune();
	$assert( 'retention: rows older than 400 days are removed', false !== strpos( $GLOBALS['wpdb']->queries[0], "day < '2025-01-26'" ), $GLOBALS['wpdb']->queries[0] );
	$reset();
	Stats::record_submission( 5 );
	$assert( 'submission: counted for a visitor', 1 === count( $GLOBALS['wpdb']->queries ) );
	$reset();
	$GLOBALS['cookie_user'] = 1;
	Stats::record_submission( 5 );
	$assert( 'submission: not counted for an editor', array() === $GLOBALS['wpdb']->queries );
	$reset();

	/* ── rate limit ── */
	$assert( 'limit: Bot Throttle Guard is used', ! Stats::rate_limited() && array( 'forms_stats' ) === $GLOBALS['guard'] );
	$GLOBALS['guard_banned'] = true;
	$assert( 'limit: a banned address is refused', Stats::rate_limited() );
	$reset();
	$GLOBALS['bot_throttle_on'] = false;
	$limited = 0;
	for ( $i = 0; $i < 130; $i++ ) {
		$limited += Stats::rate_limited() ? 1 : 0;
	}
	// The window is one minute; a run across the boundary starts a second bucket.
	$assert( 'limit: with Bot Throttle off the own cap still applies', $limited > 0 && $limited <= 10 && array() === $GLOBALS['guard'], (string) $limited );
	$assert( 'limit: the key holds no address', false === strpos( implode( '', array_keys( $GLOBALS['transients'] ) ), '203.0.113' ) );
	$reset();

	/* ── report ── */
	$row    = static fn( string $day, string $metric, int $hits, int $step = 0 ): array => array( 'day' => $day, 'metric' => $metric, 'hits' => (string) $hits, 'step' => (string) $step );
	$report = Stats::build_report(
		array(
			$row( '2026-03-01', 'view', 100 ),
			$row( '2026-03-02', 'view', 20 ),
			$row( '2026-03-01', 'start', 40 ),
			$row( '2026-03-01', 'step', 25, 1 ),
			$row( '2026-03-02', 'step', 5, 1 ),
			$row( '2026-03-02', 'step', 18, 2 ),
			$row( '2026-03-02', 'submit', 12 ),
			$row( '2025-01-01', 'view', 999 ),
		),
		array( 'You', 'Order', 'Done' ),
		'2026-03-02',
		7
	);
	$assert( 'report: totals inside the period only', array( 'views' => 120, 'starts' => 40, 'submissions' => 12 ) === $report['totals'], json_encode( $report['totals'] ) );
	$assert( 'report: a gapless daily series across a month boundary', 7 === count( $report['daily'] ) && '2026-02-24' === $report['daily'][0]['day'] && 20 === $report['daily'][6]['views'] );
	$assert( 'report: reached per step', array( 40, 30, 18 ) === array_column( $report['steps'], 'reached' ), json_encode( $report['steps'] ) );
	$assert( 'report: where people stop', array( 10, 12, 6 ) === array_column( $report['steps'], 'dropped' ), json_encode( $report['steps'] ) );
	$single = Stats::build_report( array( $row( '2026-03-02', 'submit', 3 ) ), array( '' ), '2026-03-02', 7 );
	$assert( 'report: no funnel for a single-step form, never a negative number', array() === $single['steps'] );

	/* ── beacon endpoint ── */
	require dirname( __DIR__ ) . '/includes/Modules/Forms/StatsRestController.php';
	$module = null;
	eval( 'namespace UxStudio\Modules\Forms; final class Module { public function get_form( int $id ): ?array { return $GLOBALS["forms"][ $id ] ?? null; } }' );
	$GLOBALS['forms'] = array(
		5 => array( 'id' => 5, 'status' => 'active', 'fields' => $multi['fields'] ),
		6 => array( 'id' => 6, 'status' => 'draft', 'fields' => array() ),
	);
	$api  = new \UxStudio\Modules\Forms\StatsRestController( new \UxStudio\Modules\Forms\Module() );
	$send = static function ( array $body ) use ( $api ) {
		$GLOBALS['wpdb']->queries = array();
		$result = $api->hit( new WP_REST_Request( $body ) );
		return array( $result instanceof WP_Error ? $result->data['status'] : 200, count( $GLOBALS['wpdb']->queries ) );
	};
	$assert( 'beacon: a view of a published form is counted', array( 200, 1 ) === $send( array( 'id' => 5, 'e' => 'view' ) ) );
	$assert( 'beacon: a draft form is refused', array( 404, 0 ) === $send( array( 'id' => 6, 'e' => 'view' ) ) );
	$assert( 'beacon: an unknown form is refused', array( 404, 0 ) === $send( array( 'id' => 7, 'e' => 'view' ) ) );
	$assert( 'beacon: a malformed id is refused', array( 400, 0 ) === $send( array( 'id' => '5abc', 'e' => 'view' ) ) );
	$assert( 'beacon: a submit cannot be faked', array( 400, 0 ) === $send( array( 'id' => 5, 'e' => 'submit' ) ) );
	$assert( 'beacon: an out of range step is refused', array( 400, 0 ) === $send( array( 'id' => 5, 'e' => 'step', 's' => 9 ) ) );
	$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1';
	$assert( 'beacon: a bot gets the usual answer and is not counted', array( 200, 0 ) === $send( array( 'id' => 5, 'e' => 'view' ) ) );
	$reset();
	$GLOBALS['guard_banned'] = true;
	$assert( 'beacon: over the limit nothing is counted', array( 200, 0 ) === $send( array( 'id' => 5, 'e' => 'view' ) ) );

	echo PHP_EOL . ( $failures ? $failures . ' FAILED' : 'ALL PASSED' ) . PHP_EOL;
	exit( $failures ? 1 : 0 );
}
