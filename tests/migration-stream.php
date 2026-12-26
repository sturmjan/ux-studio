<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of the base for large migration sources (AbstractStreamSource): a synthetic run over
 * 100,000 rows (constant memory per batch), interruption and resume, chunked verification and rollback,
 * bulk map writes, readiness, comparison and the SEO catalog group. No WordPress, no database:
 *
 *   php tests/migration-stream.php
 *
 * The fake database keeps what was written in preallocated byte strings, so the memory the test measures
 * belongs to the code under test and not to the fixture.
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$root = dirname( __DIR__ );
define( 'UXSTUDIO_PATH', $root . '/' );

const POSTS = 60000;
const TERMS = 20000;
const USERS = 10000;
const ROWS  = 10000;

$GLOBALS['uxs_options'] = array( 'uxstudio_module_db_versions' => array( 'core_migration' => 1 ) );

class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = '' ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}

/** Written data and mapping rows as byte strings indexed by object id. */
class Store {
	public static array $data = array();
	public static array $map  = array();
	public static array $runs = array( '' );
	public static function reset(): void {
		foreach ( array( 'post' => POSTS, 'term' => TERMS, 'user' => USERS, 'row' => ROWS ) as $type => $n ) {
			self::$data[ $type ] = str_repeat( "\0", $n + 1 );
			self::$map[ $type ]  = str_repeat( "\0", $n + 1 );
		}
		self::$runs = array( '' );
	}
	public static function run_no( string $run ): int {
		$i = array_search( $run, self::$runs, true );
		if ( false === $i ) {
			self::$runs[] = $run;
			$i            = count( self::$runs ) - 1;
		}
		return $i;
	}
	public static function written(): int {
		return array_sum( array_map( static fn( $s ) => substr_count( $s, "\1" ), self::$data ) );
	}
	public static function mapped( string $run ): int {
		return array_sum( array_map( static fn( $s ) => substr_count( $s, chr( self::run_no( $run ) ) ), self::$map ) );
	}
}
Store::reset();

class FakeWpdb {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $postmeta   = 'wp_postmeta';
	public $termmeta   = 'wp_termmeta';
	public $usermeta   = 'wp_usermeta';
	public $last_error = '';
	/** Largest number of rows one REPLACE carried / number of REPLACE statements. */
	public $widest   = 0;
	public $replaces = 0;
	public $fail_reads = false;

	private const TYPES = array( 'postmeta' => 'post', 'termmeta' => 'term', 'usermeta' => 'user', 'tablerow' => 'row' );
	private const SIZES = array( 'wp_postmeta' => POSTS, 'wp_termmeta' => TERMS, 'wp_usermeta' => USERS );

	public function esc_like( $s ) { return $s; }
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback( '/%[sd]/', static function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . $v . "'";
		}, $sql );
	}
	public function get_var( $sql ) {
		if ( preg_match( "/SHOW TABLES LIKE '([^']*)'/", $sql, $m ) ) { return 'wp_legacy_redirects' === $m[1] ? $m[1] : null; }
		if ( preg_match( '/COUNT\(DISTINCT \w+\) FROM (wp_\w+)/', $sql, $m ) ) { return self::SIZES[ $m[1] ]; }
		if ( str_contains( $sql, 'COUNT(*) FROM wp_legacy_redirects' ) ) { return ROWS; }
		if ( preg_match( "/COUNT\(\*\) FROM wp_uxstudio_migration_map WHERE run_id = '([^']*)'/", $sql, $m ) ) { return Store::mapped( $m[1] ); }
		return null;
	}
	public function get_col( $sql ) {
		if ( $this->fail_reads ) { $this->last_error = 'server has gone away'; return array(); }
		if ( preg_match( '/SELECT DISTINCT \w+ FROM (wp_\w+) WHERE .* > (\d+) ORDER BY \w+ LIMIT (\d+)/', $sql, $m ) ) {
			$from = (int) $m[2] + 1;
			$to   = min( self::SIZES[ $m[1] ], (int) $m[2] + (int) $m[3] );
			return $from > $to ? array() : range( $from, $to );
		}
		return array();
	}
	public function get_results( $sql, $output = null ) {
		if ( preg_match( '/AS object_id, meta_key, meta_value FROM wp_\w+ WHERE \w+ IN \(([\d,]+)\)/', $sql, $m ) ) {
			return array_map( static fn( $id ) => array( 'object_id' => $id, 'meta_key' => 'rank_math_title', 'meta_value' => 'Title ' . $id ), explode( ',', $m[1] ) );
		}
		if ( preg_match( '/FROM wp_legacy_redirects WHERE id > (\d+) ORDER BY id LIMIT (\d+)/', $sql, $m ) ) {
			$out = array();
			for ( $id = (int) $m[1] + 1; $id <= min( ROWS, (int) $m[1] + (int) $m[2] ); $id++ ) { $out[] = array( 'id' => (string) $id, 'url' => '/old-' . $id ); }
			return $out;
		}
		if ( preg_match( "/FROM wp_uxstudio_migration_map WHERE run_id = '([^']*)' ORDER BY id DESC(?: LIMIT (\d+))?/", $sql, $m ) ) {
			$char = chr( Store::run_no( $m[1] ) );
			$max  = isset( $m[2] ) ? (int) $m[2] : PHP_INT_MAX;
			$out  = array();
			foreach ( array_reverse( self::TYPES, true ) as $type => $store ) {
				$pos = strrpos( Store::$map[ $store ], $char );
				while ( false !== $pos && $pos > 0 && count( $out ) < $max ) {
					if ( Store::$map[ $store ][ $pos ] === $char ) {
						$out[] = array(
							'id'            => (string) ( array_search( $store, array_values( self::TYPES ), true ) * 1000000 + $pos ),
							'source_plugin' => 'fake-seo',
							'source_key'    => $type . ':' . $pos,
							'target_type'   => $type,
							'target_id'     => 'tablerow' === $type ? 'uxstudio_redirects|' . $pos : $pos . '|_uxstudio_seo',
						);
					}
					--$pos;
				}
			}
			return $out;
		}
		return array();
	}
	public function query( $sql ) {
		if ( str_starts_with( $sql, 'REPLACE INTO wp_uxstudio_migration_map' ) ) {
			preg_match_all( "/\('fake-seo', '[^']*', '(\w+)', '([^']*)', '(\w+)', '[^']*'\)/", $sql, $rows, PREG_SET_ORDER );
			++$this->replaces;
			$this->widest = max( $this->widest, count( $rows ) );
			foreach ( $rows as $r ) {
				$id = 'tablerow' === $r[1] ? (int) explode( '|', $r[2] )[1] : (int) $r[2];
				Store::$map[ self::TYPES[ $r[1] ] ][ $id ] = chr( Store::run_no( $r[3] ) );
			}
			return count( $rows );
		}
		if ( preg_match( '/^DELETE FROM wp_uxstudio_migration_map WHERE id IN \(([\d,]+)\)/', $sql, $m ) ) {
			$stores = array_values( self::TYPES );
			foreach ( explode( ',', $m[1] ) as $id ) { Store::$map[ $stores[ intdiv( (int) $id, 1000000 ) ] ][ (int) $id % 1000000 ] = "\0"; }
			return 1;
		}
		return 0;
	}
	public function insert( $table, $data, $format = null ) {
		if ( 'wp_uxstudio_redirects' === $table ) { Store::$data['row'][ (int) $data['id'] ] = "\1"; }
		return 1;
	}
	public function replace( $table, $data ) { return 1; }
	public function delete( $table, $where, $format = null ) {
		if ( 'wp_uxstudio_redirects' === $table ) { Store::$data['row'][ (int) $where['id'] ] = "\0"; return 1; }
		return 0;
	}
}
$GLOBALS['wpdb'] = new FakeWpdb();

function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['uxs_options'] ) ? $GLOBALS['uxs_options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['uxs_options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['uxs_options'][ $name ] ); return true; }
function delete_transient( $name ) { return true; }
function get_transient( $name ) { return false; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( $hook, ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function current_time( $type ) { return '2026-12-26 12:00:00'; }
function get_current_user_id() { return 1; }
function wp_date( $fmt, $ts = null ) { return gmdate( $fmt, $ts ?? time() ); }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_plugins() { return array( 'seo-by-rank-math/rank-math.php' => array( 'Name' => 'Rank Math SEO', 'Version' => '1.0' ) ); }
function metadata_exists( $type, $id, $key ) { return "\1" === Store::$data[ $type ][ $id ]; }
function get_metadata( $type, $id, $key, $single = false ) { return 'Title ' . $id; }
function add_metadata( $type, $id, $key, $value, $unique = false ) {
	if ( $GLOBALS['uxs_die_at'] === $type . ':' . $id ) { throw new RuntimeException( 'killed' ); }
	Store::$data[ $type ][ $id ] = "\1";
	return true;
}
function delete_post_meta( $id, $key ) { Store::$data['post'][ $id ] = "\0"; return true; }
function delete_term_meta( $id, $key ) { Store::$data['term'][ $id ] = "\0"; return true; }
function delete_user_meta( $id, $key ) { Store::$data['user'][ $id ] = "\0"; return true; }
$GLOBALS['uxs_die_at'] = '';

require_once $root . '/includes/Autoloader.php';
\UxStudio\Autoloader::register();

use UxStudio\Core\Migration\AbstractStreamSource;
use UxStudio\Core\Migration\Budget;
use UxStudio\Core\Migration\Catalog;
use UxStudio\Core\Migration\Compare;
use UxStudio\Core\Migration\ComparesPages;
use UxStudio\Core\Migration\History;
use UxStudio\Core\Migration\Mapping;
use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Core\Migration\Overlaps;
use UxStudio\Core\Migration\Readiness;
use UxStudio\Core\Migration\ReportsReadiness;
use UxStudio\Core\Migration\Runner;
use UxStudio\Core\Migration\SettingsWriter;
use UxStudio\Core\Migration\SourceRegistry;

/** A source shaped like the coming SEO ones: meta of three types plus a plugin table. */
class FakeSeoSource extends AbstractStreamSource implements ReportsReadiness, ComparesPages {
	protected function map( bool $active ): Mapping { return new Mapping(); }
	protected function module_id(): string { return 'ai-markdown'; }
	protected function streams( array $options ): array {
		return array( 'posts' => 'Posts', 'terms' => 'Terms', 'users' => 'Users', 'redirects' => 'Redirects' );
	}
	private const META = array( 'posts' => 'post', 'terms' => 'term', 'users' => 'user' );
	protected function count_stream( string $stream, array $options ): int {
		return 'redirects' === $stream ? $this->count_rows( 'legacy_redirects' ) : $this->count_meta_objects( self::META[ $stream ], 'rank_math_' );
	}
	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		return 'redirects' === $stream ? $this->read_rows( 'legacy_redirects', 'id', $after, $limit ) : $this->read_meta_objects( self::META[ $stream ], 'rank_math_', $after, $limit );
	}
	protected function inspect_item( string $stream, array $item ): array {
		if ( 'redirects' === $stream ) {
			$id = $item['cursor'];
			return "\1" === Store::$data['row'][ $id ] ? array( 'status' => 'same' ) : array( 'status' => 'create', 'maps' => array( array( 'tablerow', 'uxstudio_redirects|' . $id ) ) );
		}
		$type = self::META[ $stream ];
		return metadata_exists( $type, $item['id'], '_uxstudio_seo' )
			? array( 'status' => 'same' )
			: array( 'status' => 'create', 'maps' => array( array( $type . 'meta', $item['id'] . '|_uxstudio_seo' ) ) );
	}
	protected function write_item( string $stream, array $item ): void {
		if ( 'redirects' === $stream ) {
			global $wpdb;
			$wpdb->insert( $wpdb->prefix . 'uxstudio_redirects', array( 'id' => $item['cursor'] ) );
			return;
		}
		add_metadata( self::META[ $stream ], $item['id'], '_uxstudio_seo', array( 'title' => $item['meta']['rank_math_title'] ), true );
	}
	public function readiness(): array {
		return array(
			array( 'id' => 'meta', 'status' => 'moved', 'label' => 'Post titles', 'count' => POSTS ),
			array( 'status' => 'differs', 'label' => 'Breadcrumbs', 'examples' => array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) ),
			array( 'status' => 'whatever', 'label' => 'Unknown status' ),
			array( 'status' => 'moved', 'label' => '' ),
		);
	}
	public function compare_urls(): array {
		return array( array( 'url' => 'https://example.test/', 'label' => 'Home' ), array( 'url' => 'https://example.test/a/' ), array( 'url' => 'https://elsewhere.test/' ) );
	}
	public function capture_page( string $url, string $phase ): array {
		return array(
			'title'  => 'after' === $phase && str_ends_with( $url, '/a/' ) ? 'New' : 'Old',
			'robots' => 'index',
			'og'     => array( 'og:type' => 'website' ),
			'schema' => 'after' === $phase ? array( 'WebPage', 'Organization' ) : array( 'Organization', 'WebPage' ),
		);
	}
}

$failures = 0;
$assert   = static function ( string $name, bool $ok, string $detail = '' ) use ( &$failures ): void {
	if ( ! $ok ) { ++$failures; }
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' => ' . $detail ) . PHP_EOL;
};

SourceRegistry::set_extra( array( 'fake-seo' => FakeSeoSource::class ) );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );
// Every look at the clock takes one "second": a request fits a handful of batches.
$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 1.0; } );

$state_opt = static fn() => $GLOBALS['uxs_options'][ Runner::OPTION ];
$row_of    = static fn( array $state ) => $state['per_source']['fake-seo'];
$total     = POSTS + TERMS + USERS + ROWS;

/* ── Detection and module ── */

$src    = SourceRegistry::get( 'fake-seo' );
$detect = $src->detect();
$counts = array_column( $detect['summary']['data'], 'count', 'key' );
$assert( 'detect counts every stream without reading it', array( 'posts' => POSTS, 'terms' => TERMS, 'users' => USERS, 'redirects' => ROWS ) === $counts, json_encode( $counts ) );
$assert( 'the source names its own module', 'ai-markdown' === $src->target_module() && 'partial' === $src->match_type() );
$assert( 'plan counts 100,000 objects and stages nothing', $total === $src->plan()['counts']['data'] && false === $src->plan()['staged'] );

/* ── Dry run: chunked, writes nothing ── */

$state = Runner::start( array( 'fake-seo' ), true );
$steps = 0;
do { $state = Runner::step(); ++$steps; } while ( 'running' === $state['status'] );
$assert( 'dry run takes many requests, not one', $steps > 20 && $row_of( $state )['written'] === $total, $steps . ' / ' . $row_of( $state )['written'] );
$assert( 'dry run writes no data and no mapping rows', 0 === Store::written() && 0 === $GLOBALS['wpdb']->replaces );

/* ── Real run: memory, interruption, resume ── */

$state = Runner::start( array( 'fake-seo' ), false );
$run   = $state['id'];
$rec   = History::find( $run );
$assert( 'a large run is in the history from its start', ! empty( $rec['unfinished'] ) );
$assert( 'an unfinished run cannot be switched', is_wp_error( \UxStudio\Core\Migration\Switcher::plan( $run ) ) );

Runner::step(); // Settings.
Runner::step();
Runner::step();
$assert( 'one request handles a part and keeps a small cursor', $row_of( $state_opt() )['processed'] > 0 && $row_of( $state_opt() )['processed'] < $total && strlen( serialize( $row_of( $state_opt() )['cursor'] ) ) < 1000 );

// The process dies in the middle of a batch: the state of this request is never saved.
$before               = $state_opt();
$next                 = $row_of( $before )['cursor']['after'] + 300;
$GLOBALS['uxs_die_at'] = 'post:' . $next;
Runner::step();
$GLOBALS['uxs_die_at']                    = '';
$GLOBALS['uxs_options'][ Runner::OPTION ] = $before;
$assert( 'interrupted: the data that was written is all in the mapping table', Store::written() > 0 && Store::mapped( $run ) >= Store::written() + 1, Store::written() . ' / ' . Store::mapped( $run ) );

$usage = array();
$peaks = array();
do {
	$base = memory_get_usage();
	memory_reset_peak_usage();
	$state   = Runner::step();
	$peaks[] = memory_get_peak_usage() - $base;
	$usage[] = memory_get_usage();
} while ( 'running' === $state['status'] );

$assert( 'the resumed run finishes', 'done' === $state['status'] && 'done' === $row_of( $state )['status'] && $total === $row_of( $state )['processed'], json_encode( $row_of( $state )['errors'] ) );
$assert( 'all 100,000 objects are written exactly once', $total === Store::written() && $total === Store::mapped( $run ), Store::written() . ' / ' . Store::mapped( $run ) );
$n     = count( $usage );
$drift = $usage[ $n - 2 ] - $usage[5];
$assert( 'memory does not grow with the number of rows done (' . $n . ' requests, drift ' . round( $drift / 1024 ) . ' KB)', $n > 50 && $drift < 256 * 1024 );
$assert( 'peak per request stays small (max ' . round( max( $peaks ) / 1048576, 1 ) . ' MB)', max( $peaks ) < 4 * 1048576 );
$assert( 'mapping rows are written in bulk', $GLOBALS['wpdb']->widest === 200 && $GLOBALS['wpdb']->replaces < 600, $GLOBALS['wpdb']->widest . ' / ' . $GLOBALS['wpdb']->replaces );
$items = array_column( $row_of( $state )['items'], 'to', 'key' );
$assert( 'one result row per stream', 4 === count( $items ) && str_contains( $items['data:terms'], 'created' ), json_encode( $items ) );
$assert( 'finished run replaces the unfinished history record', empty( History::find( $run )['unfinished'] ) && 1 === count( History::all() ) );

// Idempotent: a second run creates and records nothing.
$again = Runner::start( array( 'fake-seo' ), false );
do { $again = Runner::step(); } while ( 'running' === $again['status'] );
$assert( 'a second run writes nothing', 0 === $row_of( $again )['written'] && $total === $row_of( $again )['unchanged'] && 0 === Store::mapped( $again['id'] ) && $total === Store::mapped( $run ) );

/* ── Chunked verification ── */

$checks = SourceRegistry::get( 'fake-seo' )->verify();
$assert( 'before the chunked check the transfer counts as incomplete', false === $checks[0]['ok'] && 'data:pending' === $checks[0]['id'] );
$assert( 'the history says which sources still need it', array( 'fake-seo' ) === Runner::history()[0]['needs_verify'] );

Store::$data['term'][7] = "\0"; // One value goes missing.
$out      = Runner::verify( array( 'fake-seo' ) );
$requests = 1;
$percent  = array( Runner::verify_progress()['fake-seo']['progress'] );
$assert( 'the first request does not finish', array() === $out && false === Runner::verify_progress()['fake-seo']['done'] );
while ( ! Runner::verify_progress()['fake-seo']['done'] ) {
	$out       = Runner::verify( array( 'fake-seo' ), true );
	$percent[] = Runner::verify_progress()['fake-seo']['progress'];
	++$requests;
}
$sorted = $percent;
sort( $sorted );
$assert( 'progress rises to 100 over many requests', $requests > 20 && $sorted === $percent && 100 === end( $percent ) );
$data = $out['fake-seo'][0];
$assert( 'result: one missing of 100,000, with an example', false === $data['ok'] && str_contains( $data['detail'], ( $total - 1 ) . ' of ' . $total ) && '7' === $out['fake-seo'][1]['label'], json_encode( $out['fake-seo'] ) );
$assert( 'verify() now answers from the stored result', $out['fake-seo'] === SourceRegistry::get( 'fake-seo' )->verify() );
Store::$data['term'][7] = "\1";

/* ── Comparison ── */

$view = Compare::view( $run );
$assert( 'comparison is offered, empty so far', true === $view['supported'] && array() === $view['rows'] );
$a = Compare::capture( $run, 'before', false );
$b = Compare::capture( $run, 'after', false );
while ( ! $b['done'] ) { $b = Compare::capture( $run, 'after', false ); }
$rows = array_column( $b['rows'], null, 'url' );
$assert( 'foreign addresses are dropped', 2 === count( $rows ) );
$assert( 'differences per field; schema order does not count', array() === $rows['https://example.test/']['diff'] && array( 'title' ) === $rows['https://example.test/a/']['diff'], json_encode( $b['rows'] ) );

/* ── Readiness ── */

$findings = Readiness::of( SourceRegistry::get( 'fake-seo' ) );
$assert( 'readiness is normalized', 3 === count( $findings ) && 5 === count( $findings[1]['examples'] ) && 'cannot' === $findings[2]['status'] && POSTS === $findings[0]['count'] );

/* ── Chunked rollback ── */

$chunk    = Runner::rollback( $run );
$requests = 1;
$assert( 'the first request undoes only a part', ! is_wp_error( $chunk ) && false === $chunk['done'] && $chunk['processed'] > 0 && $chunk['processed'] < $total, json_encode( $chunk ) );
$blocked = Runner::start( array( 'fake-seo' ), false );
$assert( 'while undoing an older run: no new real run, no switch', is_wp_error( $blocked ) && 'uxstudio_migration_undoing' === $blocked->get_error_code() && is_wp_error( \UxStudio\Core\Migration\Switcher::plan( $run ) ) );
$assert( 'the history offers to carry on', true === array_column( Runner::history(), 'can_rollback', 'id' )[ $run ] );
$last = 0;
$rises = true;
while ( empty( $chunk['done'] ) ) {
	$rises = $rises && $chunk['processed'] > $last;
	$last  = $chunk['processed'];
	$chunk = Runner::rollback( $run );
	++$requests;
}
$assert( 'undone in many requests with rising progress', $requests > 10 && $rises && $total === $chunk['reverted'] && 100 === $chunk['progress'], $requests . ' / ' . json_encode( $chunk ) );
$assert( 'nothing of the run remains', 0 === Store::written() && 0 === Store::mapped( $run ) );
$assert( 'history: rolled back; comparison and snapshot gone', ! empty( History::find( $run )['rolled_back'] ) && array() === Compare::view( $run )['rows'] );
$assert( 'a second undo is refused', is_wp_error( Runner::rollback( $run ) ) );

/* ── Rollback of a run that never finished ── */

Store::reset();
$state = Runner::start( array( 'fake-seo' ), false );
Runner::step();
Runner::step();
$part = Store::written();
$chunk = Runner::rollback( $state['id'] );
while ( empty( $chunk['done'] ) ) { $chunk = Runner::rollback( $state['id'] ); }
$assert( 'an unfinished run can be undone', $part > 0 && $part === $chunk['reverted'] && 0 === Store::written() );
$assert( 'and it cannot be continued', is_wp_error( Runner::step() ) );

/* ── Failures ── */

$GLOBALS['wpdb']->fail_reads = true;
$state = Runner::start( array( 'fake-seo' ), false );
Runner::step();
$state = Runner::step();
$assert( 'a failed query is an error, not the end of the stream', 'error' === $row_of( $state )['status'] && str_contains( $row_of( $state )['errors'][0], 'gone away' ) );
$GLOBALS['wpdb']->fail_reads = false;
$GLOBALS['wpdb']->last_error = '';

/* ── Catalog: the SEO group ── */

$assert( 'Rank Math and Yoast resolve to the SEO module', 'ai-markdown' === Catalog::entry_for_slug( 'seo-by-rank-math' )['module'] && 'seo' === Catalog::entry_for_slug( 'wordpress-seo' )['group'] );
$assert( 'the IndexNow overlap is still found per module', 'indexing-notice' === Catalog::entry_for( 'wordpress-seo', 'indexing-notice' )['module'] );
$GLOBALS['uxs_options']['active_plugins'] = array( 'seo-by-rank-math/rank-math.php' );
Overlaps::flush();
$assert( 'SEO output off: partial only', 'partial' === Overlaps::for_module( 'ai-markdown' )[0]['group'] );
$GLOBALS['uxs_options']['uxstudio_seo'] = array( 'enabled' => true );
Overlaps::flush();
$full = Overlaps::for_module( 'ai-markdown' );
$assert( 'SEO output on: full overlap, one row', 1 === count( $full ) && 'full' === $full[0]['group'] && 'SEO' === $full[0]['feature'], json_encode( $full ) );

echo PHP_EOL . ( $failures ? "$failures FAILED" : 'ALL PASSED' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
