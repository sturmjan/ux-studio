<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Shared bootstrap of the standalone redirect tests: a few WordPress functions and a $wpdb that runs the module's
 * real SQL on an in-memory SQLite database (the few MySQL-only forms are translated). Tables are built from the
 * module's own schema() strings.
 *
 * @package UxStudio
 */

// phpcs:disable

if ( ! class_exists( 'SQLite3' ) ) {
	echo "SKIP: the sqlite3 extension is not available.\n";
	exit( 0 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'UXSTUDIO_PATH', dirname( __DIR__, 2 ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'KB_IN_BYTES', 1024 );

$GLOBALS['uxs_now']        = '2026-12-26 12:00:00';
$GLOBALS['uxs_options']    = array();
$GLOBALS['uxs_autoload']   = array();
$GLOBALS['uxs_transients'] = array();
$GLOBALS['uxs_actions']    = array();
$GLOBALS['uxs_events']     = array();
$GLOBALS['uxs_posts']      = array();

class UxsSqliteDb {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $last_error = '';
	public $queries   = array();
	private SQLite3 $db;

	public function __construct() {
		$this->db = new SQLite3( ':memory:' );
		$this->db->enableExceptions( true );
		$this->db->createFunction( 'CHAR_LENGTH', static fn( $s ) => mb_strlen( (string) $s ) );
	}
	/** Extra SQL function (MySQL functions a test needs). */
	public function func( string $name, callable $fn ): void { $this->db->createFunction( $name, $fn ); }
	public function get_charset_collate() { return ''; }
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function create( string $schema ): void {
		preg_match( '/CREATE TABLE (\S+) \((.*)\)\s*;/s', $schema, $m );
		list( , $table, $body ) = $m;
		$cols = array();
		$keys = array();
		foreach ( preg_split( '/,\s*\n/', trim( $body ) ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^(UNIQUE )?KEY (\w+)\s+\((.+)\)$/', $line, $k ) ) {
				$keys[] = array( $k[1], $k[2], $k[3] );
				continue;
			}
			if ( str_starts_with( $line, 'PRIMARY KEY' ) ) {
				$auto = false;
				foreach ( $cols as $c ) { $auto = $auto || str_contains( $c, 'PRIMARY KEY' ); }
				if ( ! $auto ) { $cols[] = str_replace( '  ', ' ', $line ); }
				continue;
			}
			$line   = str_replace( ' UNSIGNED', '', $line );
			$line   = preg_replace( '/^(\w+) BIGINT NOT NULL AUTO_INCREMENT$/', '$1 INTEGER PRIMARY KEY AUTOINCREMENT', $line );
			$cols[] = $line;
		}
		$this->db->exec( "CREATE TABLE {$table} (" . implode( ', ', $cols ) . ')' );
		foreach ( $keys as $k ) {
			$this->db->exec( 'CREATE ' . $k[0] . "INDEX {$table}_{$k[1]} ON {$table} ({$k[2]})" );
		}
	}
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : $this->quote( $v );
		}, $sql );
	}
	private function quote( $v ): string {
		return null === $v ? 'NULL' : "'" . str_replace( "'", "''", (string) $v ) . "'";
	}
	private function translate( string $sql ): string {
		if ( preg_match( "/^SHOW TABLES LIKE '(.*)'$/", $sql, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . stripslashes( $m[1] ) . "'";
		}
		if ( str_contains( $sql, 'ON DUPLICATE KEY UPDATE' ) ) {
			$sql = str_replace( 'ON DUPLICATE KEY UPDATE', 'ON CONFLICT(url_hash) DO UPDATE SET', $sql );
			$sql = preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $sql );
			$sql = str_replace( 'IF(', 'iif(', $sql );
		}
		if ( preg_match( '/^DELETE FROM (\S+) ((?:WHERE .*)?ORDER BY .* LIMIT \d+)$/s', $sql, $m ) ) {
			$sql = "DELETE FROM {$m[1]} WHERE id IN (SELECT id FROM {$m[1]} {$m[2]})";
		}
		if ( str_contains( $sql, ' LIKE ' ) ) {
			$sql = preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
		}
		return $sql;
	}
	public function get_results( $sql, $output = null ) {
		$this->queries[] = $sql;
		$res  = $this->db->query( $this->translate( $sql ) );
		$rows = array();
		while ( $row = $res->fetchArray( SQLITE3_ASSOC ) ) { $rows[] = $row; }
		return $rows;
	}
	public function get_row( $sql, $output = null ) { return $this->get_results( $sql )[0] ?? null; }
	public function get_var( $sql ) {
		$row = $this->get_row( $sql );
		return $row ? array_values( $row )[0] : null;
	}
	public function query( $sql ) {
		$this->queries[] = $sql;
		$this->db->exec( $this->translate( $sql ) );
		$this->insert_id = str_starts_with( $sql, 'INSERT' ) ? $this->db->lastInsertRowID() : $this->insert_id;
		return $this->db->changes();
	}
	private function write( string $verb, $table, array $data ) {
		$sql = "{$verb} INTO {$table} (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'quote' ), $data ) ) . ')';
		$this->queries[] = $sql;
		try { $this->db->exec( $sql ); } catch ( Exception $e ) { $this->last_error = $e->getMessage(); return false; }
		$this->insert_id = $this->db->lastInsertRowID();
		return 1;
	}
	public function insert( $table, $data ) { return $this->write( 'INSERT', $table, $data ); }
	public function replace( $table, $data ) { return $this->write( 'INSERT OR REPLACE', $table, $data ); }
	public function update( $table, $data, $where ) {
		$set = array();
		foreach ( $data as $k => $v ) { $set[] = "$k = " . $this->quote( $v ); }
		$cond = array();
		foreach ( $where as $k => $v ) { $cond[] = "$k = " . $this->quote( $v ); }
		return $this->query( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $cond ) );
	}
	public function delete( $table, $where ) {
		$cond = array();
		foreach ( $where as $k => $v ) { $cond[] = "$k = " . $this->quote( $v ); }
		return $this->query( "DELETE FROM {$table} WHERE " . implode( ' AND ', $cond ) );
	}
}
$GLOBALS['wpdb'] = new UxsSqliteDb();

function get_option( $n, $d = false ) { return array_key_exists( $n, $GLOBALS['uxs_options'] ) ? $GLOBALS['uxs_options'][ $n ] : $d; }
function update_option( $n, $v, $a = null ) { $GLOBALS['uxs_options'][ $n ] = $v; $GLOBALS['uxs_autoload'][ $n ] = $a; return true; }
function delete_option( $n ) { unset( $GLOBALS['uxs_options'][ $n ] ); return true; }
function get_transient( $n ) { return $GLOBALS['uxs_transients'][ $n ] ?? false; }
function set_transient( $n, $v, $t = 0 ) { $GLOBALS['uxs_transients'][ $n ] = $v; return true; }
function apply_filters( $h, $v, ...$a ) { return $v; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['uxs_actions'][ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { return true; }
function __( $t, $d = '' ) { return $t; }
function _n( $s, $p, $n, $d = '' ) { return 1 === $n ? $s : $p; }
function current_time( $t ) { return $GLOBALS['uxs_now']; }
function get_gmt_from_date( $s ) { return $s; }
function wp_next_scheduled( $h ) { return $GLOBALS['uxs_events'][ $h ] ?? false; }
function wp_schedule_single_event( $t, $h ) { $GLOBALS['uxs_events'][ $h ] = $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['uxs_events'][ $h ] ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $s ) ); }
function esc_url_raw( $u ) { return (string) $u; }
function rest_sanitize_boolean( $v ) { return is_string( $v ) ? ! in_array( strtolower( $v ), array( '', '0', 'false' ), true ) : (bool) $v; }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function url_to_postid( $u ) { return $GLOBALS['uxs_url_ids'][ $u ] ?? 0; }
function get_post( $id ) { return $GLOBALS['uxs_posts'][ $id ] ?? null; }
function get_post_status( $id ) { return $GLOBALS['uxs_posts'][ $id ]->post_status ?? false; }
function get_permalink( $p ) { $id = is_object( $p ) ? $p->ID : $p; return isset( $GLOBALS['uxs_posts'][ $id ] ) ? home_url( '/' . $GLOBALS['uxs_posts'][ $id ]->post_name . '/' ) : ''; }
function get_the_title( $id ) { return $GLOBALS['uxs_posts'][ $id ]->post_title ?? ''; }
function is_post_type_viewable( $t ) { return true; }
function post_type_exists( $t ) { return true; }

require_once dirname( __DIR__, 2 ) . '/includes/Autoloader.php';
\UxStudio\Autoloader::register();

$GLOBALS['wpdb']->create( \UxStudio\Modules\Redirects\Repository::schema() );
$GLOBALS['wpdb']->create( \UxStudio\Modules\Redirects\NotFoundLog::schema() );
$GLOBALS['wpdb']->create( \UxStudio\Modules\Redirects\Trash::schema() );

/** Empty the rules, trash, log and options between sections. */
function uxs_reset(): void {
	foreach ( array( 'uxstudio_redirects', 'uxstudio_redirects_404', 'uxstudio_redirects_trash' ) as $t ) {
		$GLOBALS['wpdb']->query( "DELETE FROM wp_{$t}" );
	}
	$GLOBALS['uxs_options']    = array();
	$GLOBALS['uxs_transients'] = array();
	$GLOBALS['uxs_events']     = array();
	$GLOBALS['uxs_now']        = '2026-12-26 12:00:00';
}

$GLOBALS['uxs_failures'] = 0;
function ok( string $name, bool $cond, $detail = '' ): void {
	if ( ! $cond ) {
		++$GLOBALS['uxs_failures'];
	}
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( $cond || '' === $detail ? '' : ' => ' . ( is_string( $detail ) ? $detail : json_encode( $detail ) ) ) . PHP_EOL;
}
function uxs_done(): void {
	$f = $GLOBALS['uxs_failures'];
	echo PHP_EOL . ( $f ? "$f FAILED" : 'ALL PASSED' ) . PHP_EOL;
	exit( $f ? 1 : 0 );
}
