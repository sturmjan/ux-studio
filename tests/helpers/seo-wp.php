<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * A small WordPress in memory for the tests of the SEO migration and compatibility: options, posts, terms, users,
 * meta, hooks and the queries the migration sources run.
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'UXSTUDIO_PATH', dirname( __DIR__, 2 ) . '/' );

class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = '' ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WP_Post {
	public $ID = 0, $post_type = 'post', $post_status = 'publish', $post_content = '', $post_password = '', $post_title = '', $post_name = '', $post_excerpt = '', $post_author = 1, $post_parent = 0, $post_date = '2026-01-01 10:00:00', $post_modified = '2026-01-02 10:00:00', $post_date_gmt = '2026-01-01 10:00:00', $post_modified_gmt = '2026-01-02 10:00:00';
	public function __construct( array $a = array() ) { foreach ( $a as $k => $v ) { $this->$k = $v; } }
}
class WP_Term {
	public $term_id = 0, $taxonomy = 'category', $name = '', $slug = '', $description = '', $parent = 0, $count = 1;
	public function __construct( array $a = array() ) { foreach ( $a as $k => $v ) { $this->$k = $v; } }
}
class WP_User {
	public $ID = 0, $display_name = '', $description = '';
	public function __construct( array $a = array() ) { foreach ( $a as $k => $v ) { $this->$k = $v; } }
}

/** Everything the fake site holds. */
final class Site {
	public static array $options = array();
	public static array $posts   = array();
	public static array $terms   = array();
	public static array $users   = array();
	public static array $meta    = array( 'post' => array(), 'term' => array(), 'user' => array() );
	/** Plugin and own tables: name without prefix => rows keyed by id. */
	public static array $tables  = array();
	public static array $hooks   = array();
	public static array $shortcodes = array();
	/** "type:id" whose next write dies (interrupted run). */
	public static string $die_at = '';
	public static int $queries   = 0;

	public static function reset(): void {
		self::$options = array( 'uxstudio_module_db_versions' => array( 'core_migration' => 2 ) );
		self::$posts = self::$terms = self::$users = self::$tables = array();
		self::$meta = array( 'post' => array(), 'term' => array(), 'user' => array() );
		self::$die_at = '';
	}

	/** Meta of every object as one comparable string. */
	public static function dump_meta(): string {
		$out = self::$meta;
		foreach ( $out as &$objects ) {
			foreach ( $objects as $id => $keys ) {
				if ( ! $keys ) { unset( $objects[ $id ] ); } else { ksort( $objects[ $id ] ); }
			}
			ksort( $objects );
		}
		return serialize( $out );
	}
}

final class FakeWpdb {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $termmeta = 'wp_termmeta', $usermeta = 'wp_usermeta', $terms = 'wp_terms';
	public $term_relationships = '', $term_taxonomy = 'wp_term_taxonomy';
	public $last_error = '';
	public $insert_id = 0;
	private const META = array( 'wp_postmeta' => 'post', 'wp_termmeta' => 'term', 'wp_usermeta' => 'user' );
	private array $keys = array();

	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function get_charset_collate() { return ''; }
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$i = 0;
		return preg_replace_callback( '/%[sdf]/', static function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace( "'", "''", (string) $v ) . "'";
		}, $sql );
	}
	private static function unq( string $v ): string { return str_replace( "''", "'", $v ); }
	private static function like( string $v ): string { return rtrim( stripslashes( self::unq( $v ) ), '%' ); }

	/** @return array<int,string> Sorted ids of objects with a meta key starting with the prefix. */
	private function ids( string $type, string $prefix ): array {
		$ids = array();
		foreach ( Site::$meta[ $type ] as $id => $keys ) {
			foreach ( $keys as $k => $v ) {
				if ( str_starts_with( $k, $prefix ) ) { $ids[] = $id; break; }
			}
		}
		sort( $ids );
		return $ids;
	}
	private static function raw( $v ): string { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : (string) $v; }

	public function get_var( $sql ) {
		++Site::$queries;
		if ( preg_match( "/SHOW TABLES LIKE '([^']*)'/", $sql, $m ) ) { return isset( Site::$tables[ substr( $m[1], 3 ) ] ) ? $m[1] : null; }
		if ( preg_match( "/COUNT\(DISTINCT \w+\) FROM (wp_\w+) WHERE meta_key LIKE '([^']*)'/", $sql, $m ) ) { return count( $this->ids( self::META[ $m[1] ], self::like( $m[2] ) ) ); }
		if ( preg_match( "/COUNT\(\*\) FROM wp_postmeta WHERE meta_key = '([^']*)' AND meta_value <> ''/", $sql, $m ) ) {
			return count( array_filter( Site::$meta['post'], static fn ( $keys ) => '' !== (string) ( $keys[ $m[1] ] ?? '' ) ) );
		}
		if ( preg_match( "/COUNT\(\*\) FROM wp_posts WHERE post_type = '(\w+)'/", $sql, $m ) ) { return count( array_filter( Site::$posts, static fn ( $p ) => $p->post_type === $m[1] ) ); }
		if ( preg_match( "/COUNT\(\*\) FROM wp_uxstudio_migration_map WHERE run_id = '([^']*)'/", $sql, $m ) ) { return count( $this->map_rows( $m[1] ) ); }
		if ( preg_match( '/COUNT\(\*\) FROM wp_(\w+)/', $sql, $m ) ) { return count( Site::$tables[ $m[1] ] ?? array() ); }
		if ( preg_match( "/SELECT id FROM wp_uxstudio_redirects_404 WHERE url_hash = '(\w+)'/", $sql, $m ) ) {
			foreach ( Site::$tables['uxstudio_redirects_404'] ?? array() as $id => $row ) { if ( $row['url_hash'] === $m[1] ) { return $id; } }
			return null;
		}
		return null;
	}
	public function get_col( $sql ) {
		++Site::$queries;
		if ( preg_match( "/SELECT DISTINCT \w+ FROM (wp_\w+) WHERE meta_key IN \(([^)]*)\) LIMIT (\d+)/", $sql, $m ) ) {
			$keys = array_map( static fn ( $k ) => trim( $k, " '" ), explode( ',', $m[2] ) );
			$ids  = array_keys( array_filter( Site::$meta[ self::META[ $m[1] ] ], static fn ( $have ) => (bool) array_intersect( $keys, array_keys( $have ) ) ) );
			return array_slice( $ids, 0, (int) $m[3] );
		}
		if ( preg_match( "/SELECT DISTINCT \w+ FROM (wp_\w+) WHERE meta_key IN \(([^)]*)\) AND \w+ > (\d+) ORDER BY \w+ LIMIT (\d+)/", $sql, $m ) ) {
			$keys = array_map( static fn ( $k ) => trim( $k, " '" ), explode( ',', $m[2] ) );
			$ids  = array_keys( array_filter( Site::$meta[ self::META[ $m[1] ] ], static fn ( $have, $id ) => $id > (int) $m[3] && array_intersect( $keys, array_keys( $have ) ), ARRAY_FILTER_USE_BOTH ) );
			sort( $ids );
			return array_slice( $ids, 0, (int) $m[4] );
		}
		if ( preg_match( "/SELECT DISTINCT \w+ FROM (wp_\w+) WHERE meta_key LIKE '([^']*)' AND \w+ > (\d+) ORDER BY \w+ LIMIT (\d+)/", $sql, $m ) ) {
			// Sorted once per prefix: the tests read many batches of an unchanged source.
			$key = $m[1] . '|' . $m[2] . '|' . count( Site::$meta[ self::META[ $m[1] ] ] );
			$this->keys[ $key ] ??= $this->ids( self::META[ $m[1] ], self::like( $m[2] ) );
			$out = array();
			foreach ( $this->keys[ $key ] as $id ) {
				if ( $id > (int) $m[3] ) { $out[] = $id; if ( count( $out ) >= (int) $m[4] ) { break; } }
			}
			return $out;
		}
		if ( preg_match( "/SELECT ID FROM wp_posts WHERE post_type = '(\w+)' .* AND ID > (\d+) ORDER BY ID LIMIT (\d+)/", $sql, $m ) ) {
			$ids = array_keys( array_filter( Site::$posts, static fn ( $p ) => $p->post_type === $m[1] && $p->ID > (int) $m[2] ) );
			sort( $ids );
			return array_slice( $ids, 0, (int) $m[3] );
		}
		return array();
	}
	private function map_rows( string $run ): array {
		return array_filter( Site::$tables['uxstudio_migration_map'] ?? array(), static fn ( $r ) => $r['run_id'] === $run );
	}
	public function get_results( $sql, $output = null ) {
		++Site::$queries;
		if ( preg_match( "/AS object_id, meta_key, meta_value FROM (wp_\w+) WHERE \w+ IN \(([\d,]+)\) AND meta_key LIKE '([^']*)'/", $sql, $m ) ) {
			$prefix = self::like( $m[3] );
			$out = array();
			foreach ( explode( ',', $m[2] ) as $id ) {
				foreach ( Site::$meta[ self::META[ $m[1] ] ][ (int) $id ] ?? array() as $k => $v ) {
					if ( str_starts_with( $k, $prefix ) ) { $out[] = array( 'object_id' => $id, 'meta_key' => $k, 'meta_value' => self::raw( $v ) ); }
				}
			}
			return $out;
		}
		if ( preg_match( "/SELECT post_id, meta_value FROM wp_postmeta WHERE meta_key = '([^']*)' AND meta_value <> '' AND post_id > (\d+) ORDER BY post_id LIMIT (\d+)/", $sql, $m ) ) {
			$out = array();
			$ids = array_keys( Site::$meta['post'] );
			sort( $ids );
			foreach ( $ids as $id ) {
				$v = (string) ( Site::$meta['post'][ $id ][ $m[1] ] ?? '' );
				if ( $id > (int) $m[2] && '' !== $v && count( $out ) < (int) $m[3] ) { $out[] = array( 'post_id' => $id, 'meta_value' => $v ); }
			}
			return $out;
		}
		if ( preg_match( "/FROM wp_uxstudio_migration_map WHERE run_id = '([^']*)' ORDER BY id DESC(?: LIMIT (\d+))?/", $sql, $m ) ) {
			$rows = array_reverse( array_values( $this->map_rows( $m[1] ) ) );
			return isset( $m[2] ) ? array_slice( $rows, 0, (int) $m[2] ) : $rows;
		}
		if ( preg_match( '/SELECT \* FROM wp_(\w+) WHERE id > (\d+) ORDER BY id LIMIT (\d+)/', $sql, $m ) ) {
			$rows = Site::$tables[ $m[1] ] ?? array();
			ksort( $rows );
			return array_slice( array_values( array_filter( $rows, static fn ( $r ) => (int) $r['id'] > (int) $m[2] ) ), 0, (int) $m[3] );
		}
		return array();
	}
	public function query( $sql ) {
		++Site::$queries;
		if ( str_starts_with( $sql, 'REPLACE INTO wp_uxstudio_migration_map' ) ) {
			preg_match_all( "/\('((?:[^']|'')*)', '((?:[^']|'')*)', '((?:[^']|'')*)', '((?:[^']|'')*)', '((?:[^']|'')*)', '[^']*'\)/", $sql, $rows, PREG_SET_ORDER );
			foreach ( $rows as $r ) {
				$this->replace( 'wp_uxstudio_migration_map', array( 'source_plugin' => self::unq( $r[1] ), 'source_key' => self::unq( $r[2] ), 'target_type' => self::unq( $r[3] ), 'target_id' => self::unq( $r[4] ), 'run_id' => self::unq( $r[5] ) ) );
			}
			return count( $rows );
		}
		if ( preg_match( '/^DELETE FROM wp_uxstudio_migration_map WHERE id IN \(([\d,]+)\)/', $sql, $m ) ) {
			foreach ( explode( ',', $m[1] ) as $id ) { unset( Site::$tables['uxstudio_migration_map'][ (int) $id ] ); }
			return 1;
		}
		return 0;
	}
	private static function next_id( string $table ): int {
		static $last = array();
		return $last[ $table ] = ( $last[ $table ] ?? 0 ) + 1;
	}
	public function insert( $table, $data, $format = null ) {
		$name = substr( $table, 3 );
		$this->insert_id = (int) ( $data['id'] ?? self::next_id( $name ) );
		Site::$tables[ $name ][ $this->insert_id ] = array( 'id' => $this->insert_id ) + $data;
		return 1;
	}
	public function replace( $table, $data, $format = null ) {
		$name = substr( $table, 3 );
		if ( 'uxstudio_migration_map' === $name ) {
			static $unique = array();
			$key = $data['source_plugin'] . "\0" . $data['source_key'] . "\0" . $data['target_type'];
			if ( isset( $unique[ $key ] ) ) { unset( Site::$tables[ $name ][ $unique[ $key ] ] ); }
			$this->insert( $table, $data );
			$unique[ $key ] = $this->insert_id;
			return 1;
		}
		return $this->insert( $table, $data );
	}
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$name = substr( $table, 3 );
		$id   = (int) $where['id'];
		if ( ! isset( Site::$tables[ $name ][ $id ] ) ) { return 0; }
		Site::$tables[ $name ][ $id ] = $data + Site::$tables[ $name ][ $id ];
		return 1;
	}
	public function delete( $table, $where, $format = null ) {
		$name = substr( $table, 3 );
		if ( isset( $where['run_id'] ) ) {
			foreach ( Site::$tables[ $name ] ?? array() as $id => $row ) { if ( $row['run_id'] === $where['run_id'] ) { unset( Site::$tables[ $name ][ $id ] ); } }
			return 1;
		}
		if ( ! isset( $where['id'] ) ) { return 0; }
		$found = isset( Site::$tables[ $name ][ (int) $where['id'] ] );
		unset( Site::$tables[ $name ][ (int) $where['id'] ] );
		return $found ? 1 : 0;
	}
}
$GLOBALS['wpdb'] = new FakeWpdb();

/* ── Options ── */
function get_option( $name, $default = false ) { $pre = apply_filters( 'pre_option_' . $name, false ); return false !== $pre ? $pre : ( array_key_exists( $name, Site::$options ) ? Site::$options[ $name ] : $default ); }
function update_option( $name, $value, $autoload = null ) { Site::$options[ $name ] = $value; return true; }
function delete_option( $name ) { unset( Site::$options[ $name ] ); return true; }
function wp_load_alloptions() { return Site::$options; }
function delete_transient( $name ) { return true; }
function get_transient( $name ) { return false; }
function set_transient( $name, $value, $ttl = 0 ) { return true; }
function maybe_serialize( $v ) { return is_array( $v ) || is_object( $v ) ? serialize( $v ) : $v; }

/* ── Hooks ── */
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { Site::$hooks[ $hook ][ $priority ][] = array( $cb, $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function has_filter( $hook, $cb = false ) {
	if ( false === $cb ) { return ! empty( Site::$hooks[ $hook ] ); }
	foreach ( Site::$hooks[ $hook ] ?? array() as $priority => $list ) {
		foreach ( $list as $entry ) { if ( $entry[0] === $cb ) { return $priority; } }
	}
	return false;
}
function remove_filter( $hook, $cb, $priority = 10 ) {
	foreach ( Site::$hooks[ $hook ][ $priority ] ?? array() as $i => $entry ) { if ( $entry[0] === $cb ) { unset( Site::$hooks[ $hook ][ $priority ][ $i ] ); } }
	return true;
}
function apply_filters( $hook, $value, ...$rest ) {
	if ( empty( Site::$hooks[ $hook ] ) ) { return $value; }
	$all = Site::$hooks[ $hook ];
	ksort( $all );
	foreach ( $all as $list ) {
		foreach ( $list as $entry ) { $value = $entry[0]( ...array_slice( array_merge( array( $value ), $rest ), 0, max( 1, $entry[1] ) ) ); }
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	foreach ( Site::$hooks[ $hook ] ?? array() as $list ) {
		foreach ( $list as $entry ) { $entry[0]( ...array_slice( $args, 0, $entry[1] ) ); }
	}
}

/* ── Objects and meta ── */
function get_post( $id = null ) { if ( $id instanceof WP_Post ) { return $id; } return Site::$posts[ (int) $id ] ?? null; }
if ( ! function_exists( 'get_post_status' ) ) { function get_post_status( $id ) { $p = get_post( $id ); return $p ? ( $p->post_status ?: 'publish' ) : false; } }
function get_post_type( $id ) { $p = get_post( $id ); return $p ? $p->post_type : false; }
function get_term( $id, $taxonomy = '' ) { return Site::$terms[ (int) $id ] ?? null; }
function get_userdata( $id ) { return Site::$users[ (int) $id ] ?? false; }
function get_the_title( $id = 0 ) { $p = get_post( $id ); return $p ? $p->post_title : ''; }
function get_permalink( $id = 0 ) { $p = get_post( $id ); return $p ? 'https://example.test/' . ( $p->post_name ?: 'p' . $p->ID ) . '/' : false; }
function get_metadata( $type, $id, $key = '', $single = false ) {
	$all = Site::$meta[ $type ][ (int) $id ] ?? array();
	if ( '' === $key ) { return array_map( static fn ( $v ) => array( is_array( $v ) ? serialize( $v ) : $v ), $all ); }
	if ( ! array_key_exists( $key, $all ) ) { return $single ? '' : array(); }
	return $single ? $all[ $key ] : array( $all[ $key ] );
}
function get_post_meta( $id, $key = '', $single = false ) { return get_metadata( 'post', $id, $key, $single ); }
function add_metadata( $type, $id, $key, $value, $unique = false ) {
	if ( isset( Site::$meta[ $type ][ (int) $id ][ $key ] ) && $unique ) { return false; }
	return update_metadata( $type, $id, $key, $value );
}
function update_metadata( $type, $id, $key, $value ) {
	if ( '_uxstudio_seo' === $key && Site::$die_at === $type . ':' . $id ) { throw new RuntimeException( 'killed' ); }
	Site::$meta[ $type ][ (int) $id ][ $key ] = wp_unslash( $value );
	return true;
}
function delete_metadata( $type, $id, $key ) { $had = isset( Site::$meta[ $type ][ (int) $id ][ $key ] ); unset( Site::$meta[ $type ][ (int) $id ][ $key ] ); return $had; }
function update_post_meta( $id, $key, $value ) { return update_metadata( 'post', $id, $key, $value ); }
function delete_post_meta( $id, $key ) { return delete_metadata( 'post', $id, $key ); }
function delete_term_meta( $id, $key ) { return delete_metadata( 'term', $id, $key ); }
function delete_user_meta( $id, $key ) { return delete_metadata( 'user', $id, $key ); }

/* ── Text ── */
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function __( $t, $d = '' ) { return $t; }
function esc_html__( $t, $d = '' ) { return $t; }
function esc_attr__( $t, $d = '' ) { return $t; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return preg_match( '#^\s*(javascript|data|vbscript):#i', (string) $s ) ? '' : esc_html( $s ); }
function esc_url_raw( $s ) { return preg_match( '#^\s*(javascript|data|vbscript):#i', (string) $s ) ? '' : trim( (string) $s ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_strip_all_tags( $s, $breaks = false ) { return trim( strip_tags( (string) $s ) ); }
function wp_kses_post( $s ) { return preg_replace( '#<script\b.*?</script>|\son\w+="[^"]*"#is', '', (string) $s ); }
function wp_kses( $s, $allowed = array() ) { return strip_tags( (string) $s, '<meta><' . implode( '><', array_keys( (array) $allowed ) ) . '>' ); }
function wp_check_invalid_utf8( $s ) { return (string) $s; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wpautop( $s ) { return '' === trim( (string) $s ) ? '' : '<p>' . trim( (string) $s ) . '</p>'; }
function absint( $v ) { return abs( (int) $v ); }
function rest_sanitize_boolean( $v ) { return ! in_array( $v, array( false, 'false', '0', 0, '' ), true ); }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function current_time( $type ) { return '2026-12-26 12:00:00'; }
function wp_date( $fmt, $ts = null ) { return gmdate( $fmt, $ts ?? time() ); }
function get_current_user_id() { return 1; }
function is_admin() { return 'is_admin' === ( $GLOBALS['uxs_where'] ?? '' ); }
function wp_doing_ajax() { return 'ajax' === ( $GLOBALS['uxs_where'] ?? '' ); }
function wp_doing_cron() { return 'cron' === ( $GLOBALS['uxs_where'] ?? '' ); }
function is_404() { return false; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function home_url( $p = '' ) { return ( $GLOBALS['uxs_home'] ?? 'https://example.test' ) . $p; }

require_once UXSTUDIO_PATH . 'includes/Autoloader.php';
Site::reset();

/** Prints PASS / FAIL and counts failures. */
function check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['uxs_failures'] = ( $GLOBALS['uxs_failures'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' => ' . $detail ) . PHP_EOL;
}
function finish(): void {
	$f = $GLOBALS['uxs_failures'] ?? 0;
	echo PHP_EOL . ( $f ? "$f FAILED" : 'ALL PASSED' ) . PHP_EOL;
	exit( $f ? 1 : 0 );
}
