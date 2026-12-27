<?php
/**
 * A small WordPress stand-in for the standalone tests of the SEO module (tests/seo-*.php). Not a test.
 *
 * @package UxStudio
 */

// phpcs:disable
if ( PHP_SAPI !== 'cli' ) { exit; }

define( 'ABSPATH', __DIR__ . '/' );
define( 'UXSTUDIO_PATH', dirname( __DIR__, 2 ) . '/' );
define( 'KB_IN_BYTES', 1024 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['t'] = array(
	'options' => array(), 'autoload' => array(), 'meta' => array(), 'posts' => array(), 'terms' => array(), 'users' => array(),
	'post_terms' => array(), 'hooks' => array(), 'is' => array(), 'vars' => array(), 'object' => null, 'queries' => 0, 'fail' => 0, 'ran' => 0,
);

class WP_Post { public $ID = 0, $post_type = 'post', $post_title = '', $post_content = '', $post_excerpt = '', $post_password = '', $post_status = 'publish', $post_parent = 0, $post_author = 0, $post_date = '2026-03-05 10:00:00', $post_modified_gmt = '2026-04-01 08:00:00'; public function __construct( array $a = array() ) { foreach ( $a as $k => $v ) { $this->$k = $v; } } }
class WP_Term { public $term_id = 0, $taxonomy = 'category', $name = '', $slug = '', $description = '', $count = 1, $parent = 0; public function __construct( array $a = array() ) { foreach ( $a as $k => $v ) { $this->$k = $v; } } }
class WP_User { public $ID = 0, $display_name = '', $description = ''; public function __construct( array $a = array() ) { foreach ( $a as $k => $v ) { $this->$k = $v; } } }
class WP_Error { public function __construct( public $code = '', public $message = '', public $data = null ) {} public function get_error_code() { return $this->code; } public function get_error_message() { return $this->message; } }
/** Like core: get_param() prefers the body over the address. */
if ( ! class_exists( 'WP_REST_Request', false ) ) { class WP_REST_Request { public function __construct( private array $url = array(), private array $body = array() ) {} public function get_url_params() { return $this->url; } public function get_json_params() { return $this->body; } public function get_param( $k ) { return $this->body[ $k ] ?? $this->url[ $k ] ?? null; } } }
if ( ! class_exists( 'WP_REST_Response', false ) ) { class WP_REST_Response { public function __construct( public $data = null ) {} } }
if ( ! function_exists( 'current_user_can' ) ) { function current_user_can( $cap, ...$args ) { $GLOBALS['t']['checked'] = array( $cap, ...$args ); return in_array( array( $cap, ...$args ), $GLOBALS['t']['caps'] ?? array(), true ); } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }

function __( $t, $d = '' ) { return $t; }
function _n( $a, $b, $n, $d = '' ) { return 1 === $n ? $a : $b; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['t']['hooks'][ $h ][ $p ][] = array( $cb, $n ); return true; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { return add_filter( $h, $cb, $p, $n ); }
function add_shortcode( $tag, $cb ) { $GLOBALS['t']['shortcodes'][ $tag ] = $cb; }
function has_filter( $h, $cb = false ) {
	if ( false === $cb ) { return ! empty( $GLOBALS['t']['hooks'][ $h ] ); }
	foreach ( $GLOBALS['t']['hooks'][ $h ] ?? array() as $p => $list ) {
		foreach ( $list as $c ) { if ( $c[0] === $cb ) { return $p; } }
	}
	return false;
}
function remove_filter( $h, $cb, $p = 10 ) {
	foreach ( $GLOBALS['t']['hooks'][ $h ][ $p ] ?? array() as $i => $c ) { if ( $c[0] === $cb ) { unset( $GLOBALS['t']['hooks'][ $h ][ $p ][ $i ] ); } }
	return true;
}
function remove_action( $h, $cb, $p = 10 ) { return true; }
function apply_filters( $h, $v, ...$args ) {
	$list = $GLOBALS['t']['hooks'][ $h ] ?? array();
	ksort( $list );
	foreach ( $list as $callbacks ) { foreach ( $callbacks as $c ) { $v = call_user_func_array( $c[0], array_slice( array_merge( array( $v ), $args ), 0, $c[1] ) ); } }
	return $v;
}
function do_action( $h, ...$args ) {
	$list = $GLOBALS['t']['hooks'][ $h ] ?? array();
	ksort( $list );
	foreach ( $list as $callbacks ) { foreach ( $callbacks as $c ) { call_user_func_array( $c[0], array_slice( $args, 0, $c[1] ) ); } }
}

function get_option( $n, $d = false ) { if ( has_filter( 'pre_option_' . $n ) ) { return apply_filters( 'pre_option_' . $n, false ); } return $GLOBALS['t']['options'][ $n ] ?? $d; }
function update_option( $n, $v, $a = null ) { $GLOBALS['t']['options'][ $n ] = $v; $GLOBALS['t']['autoload'][ $n ] = false !== $a; return true; }
function wp_load_alloptions() { return array_filter( $GLOBALS['t']['options'], static fn ( $k ) => $GLOBALS['t']['autoload'][ $k ] ?? true, ARRAY_FILTER_USE_KEY ); }
function maybe_serialize( $v ) { return is_array( $v ) ? serialize( $v ) : $v; }

function get_metadata( $type, $id, $key, $single = false ) { return $GLOBALS['t']['meta'][ $type ][ $id ][ $key ] ?? ( $single ? '' : array() ); }
function unslash_deep_t( $v ) { return is_array( $v ) ? array_map( 'unslash_deep_t', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function update_metadata( $type, $id, $key, $v ) { $GLOBALS['t']['meta'][ $type ][ $id ][ $key ] = unslash_deep_t( $v ); do_action( 'updated_' . $type . '_meta', 1, $id, $key, unslash_deep_t( $v ) ); return true; }
function delete_metadata( $type, $id, $key ) { unset( $GLOBALS['t']['meta'][ $type ][ $id ][ $key ] ); return true; }
function get_post_meta( $id, $k = '', $s = false ) { return get_metadata( 'post', $id, $k, $s ); }
function update_post_meta( $id, $k, $v ) { return update_metadata( 'post', $id, $k, $v ); }
function delete_post_meta( $id, $k ) { return delete_metadata( 'post', $id, $k ); }
function get_term_meta( $id, $k, $s = false ) { return get_metadata( 'term', $id, $k, $s ); }

function wp_check_invalid_utf8( $s ) { return $s; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) preg_replace( '/<(script|style)[^>]*>.*?<\/\1>/is', '', (string) $s ) ) ); }
function sanitize_text_field( $s ) { $s = wp_strip_all_tags( $s ); return trim( (string) preg_replace( '/%[a-f0-9]{2}/i', '', (string) preg_replace( '/[\r\n\t ]+/', ' ', $s ) ) ); }
function sanitize_textarea_field( $s ) { return wp_strip_all_tags( $s ); }
function sanitize_key( $s ) { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_hex_color( $s ) { return $s; }
if ( ! function_exists( 'wp_kses_post' ) ) { function wp_kses_post( $s ) { return $s; } }
function absint( $v ) { return abs( (int) $v ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return esc_attr( $s ); }
function esc_url( $s ) { return esc_attr( $s ); }
function esc_url_raw( $s, $p = null ) { return (string) $s; }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function strip_shortcodes( $s ) { return (string) preg_replace( '/\[[^\]]*\]/', '', $s ); }
function get_current_user_id() { return $GLOBALS['t']['uid'] ?? 7; }
function get_post_time( $f, $gmt, $p ) { return gmdate( $f, strtotime( $p->post_date . ' UTC' ) ); }
function get_post_modified_time( $f, $gmt, $p ) { return gmdate( $f, strtotime( $p->post_modified_gmt . ' UTC' ) ); }
function wp_next_scheduled( $h ) { return $GLOBALS['t']['cron'][ $h ] ?? false; }
function wp_schedule_single_event( $at, $h ) { $GLOBALS['t']['cron'][ $h ] = $at; return true; }
function wp_unschedule_event( $at, $h ) { unset( $GLOBALS['t']['cron'][ $h ] ); return true; }
function register_rest_route( ...$a ) { return true; }

if ( ! function_exists( 'is_taxonomy_hierarchical' ) ) { function is_taxonomy_hierarchical( $t ) { return ! empty( $GLOBALS['t']['hierarchical'][ $t ] ); } }
if ( ! function_exists( 'get_term_children' ) ) { function get_term_children( $id, $tax ) { $out = array(); foreach ( $GLOBALS['t']['terms'] as $term ) { if ( $term->taxonomy === $tax && (int) $term->parent === (int) $id ) { $out = array_merge( $out, array( $term->term_id ), get_term_children( $term->term_id, $tax ) ); } } return $out; } }
if ( ! function_exists( 'get_terms' ) ) { function get_terms( $args ) { ++$GLOBALS['t']['queries']; $out = array(); foreach ( $args['include'] ?? array() as $id ) { if ( ! empty( $GLOBALS['t']['terms'][ $id ]->count ) ) { $out[] = $id; } } return array_slice( $out, 0, $args['number'] ?? 100 ); } }

function get_bloginfo( $k = 'name' ) { return 'description' === $k ? 'We make things' : 'Acme &amp; Co'; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function get_locale() { return 'cs_CZ'; }
function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, $ts ?? gmmktime( 12, 0, 0, 5, 17, 2026 ) ); }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( $s, '/' ); }
function user_trailingslashit( $s ) { return trailingslashit( $s ); }
function add_query_arg( $k, $v, $u ) { return $u . ( str_contains( $u, '?' ) ? '&' : '?' ) . $k . '=' . $v; }

function get_post( $p = null ) { if ( null === $p ) { return $GLOBALS['t']['current'] ?? null; } return $p instanceof WP_Post ? $p : ( $GLOBALS['t']['posts'][ (int) $p ] ?? null ); }
function get_term( $id ) { return $GLOBALS['t']['terms'][ (int) $id ] ?? null; }
function get_userdata( $id ) { return $GLOBALS['t']['users'][ (int) $id ] ?? false; }
function get_the_title( $p ) { $post = get_post( $p ); return $post ? $post->post_title : ''; }
if ( ! function_exists( 'is_object_in_taxonomy' ) ) { function is_object_in_taxonomy( $type, $tax ) { return in_array( $tax, array( 'category', 'post_tag' ), true ) ? 'page' !== $type : true; } }
function get_the_terms( $post, $tax ) { return $GLOBALS['t']['post_terms'][ $post->ID ][ $tax ] ?? false; }
function get_permalink( $p ) { $post = get_post( $p ); return $post ? 'https://example.test/' . $post->ID . '/' : false; }
function get_term_link( $t ) { return 'https://example.test/c/' . $t->slug . '/'; }
function get_author_posts_url( $id ) { return 'https://example.test/author/' . $id . '/'; }
function get_the_date( $f, $post ) { return gmdate( $f ?: 'j. n. Y', strtotime( $post->post_date . ' UTC' ) ); }
function get_the_modified_date( $f, $post ) { return gmdate( $f ?: 'j. n. Y', strtotime( $post->post_modified_gmt . ' UTC' ) ); }
function get_the_author_meta( $k, $id ) { $u = get_userdata( $id ); return $u ? $u->$k : ''; }
function get_post_thumbnail_id( $p ) { return (int) get_post_meta( $p->ID, '_thumbnail_id', true ); }
function get_post_type_object( $t ) { return in_array( $t, array( 'post', 'page', 'book' ), true ) ? (object) array( 'name' => $t, 'public' => true, 'labels' => (object) array( 'name' => ucfirst( $t ) . 's', 'singular_name' => ucfirst( $t ) ) ) : null; }
function get_post_type_archive_link( $t ) { return 'https://example.test/' . $t . 's/'; }
function is_post_type_viewable( $t ) { return true; }
function is_taxonomy_viewable( $t ) { return true; }
function taxonomy_exists( $t ) { return false; }
function wp_get_attachment_image_src( $id, $size ) { ++$GLOBALS['t']['queries']; return 100 <= $id ? array( "https://example.test/img/{$id}.jpg", 1200, 630 ) : false; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function wp_is_post_revision( $id ) { return ! empty( $GLOBALS['t']['revisions'][ (int) $id ] ); }
function wp_is_post_autosave( $id ) { return false; }
function get_transient( $k ) { return false; }
function set_transient( $k, $v, $t = 0 ) { return true; }

foreach ( array( 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_singular', 'is_category', 'is_tag', 'is_tax', 'is_author', 'is_post_type_archive', 'is_date', 'is_feed', 'is_admin', 'wp_doing_cron' ) as $fn ) {
	eval( "function {$fn}() { return ! empty( \$GLOBALS['t']['is']['{$fn}'] ); }" );
}
function did_action( $h ) { return 1; }
function doing_action( $h = null ) { return ! empty( $GLOBALS['t']['doing'][ $h ] ); }
function __return_true() { return true; }
function get_the_post_thumbnail_url( $p, $size = 'post-thumbnail' ) { return false; }
function wp_kses( $s, $allowed ) {
	$s = strip_tags( (string) preg_replace( '#<(script|style)\b.*?</\1>#is', '', (string) $s ), '<' . implode( '><', array_keys( $allowed ) ) . '>' );
	return (string) preg_replace( array( '/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i' ), array( '', '$1=$2$2' ), $s );
}
function get_query_var( $k, $d = '' ) { return $GLOBALS['t']['vars'][ $k ] ?? $d; }
function get_queried_object() { return $GLOBALS['t']['object']; }
function get_search_query( $e = true ) { return $GLOBALS['t']['vars']['s'] ?? ''; }

/** Pretends every module table is at its version and records the writes to the SEO tables. */
final class T_Wpdb {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $users = 'wp_users', $term_taxonomy = 'wp_term_taxonomy', $last_error = '';
	public array $log = array();
	public function prepare( $sql, ...$args ) { $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args; return $sql . ' -- ' . json_encode( $args ); }
	public function query( $sql ) { $this->log[] = $sql; return 1; }
	public function delete( $table, $where, $f = null ) { $this->log[] = 'DELETE ' . $table . ' ' . json_encode( $where ); return 1; }
	public function get_col( $sql ) { return array(); }
}
$GLOBALS['wpdb'] = new T_Wpdb();
$GLOBALS['t']['options']['uxstudio_module_db_versions'] = array( 'seo_index' => 1, 'seo_queue' => 1 );

require_once UXSTUDIO_PATH . 'includes/Autoloader.php';
\UxStudio\Autoloader::register();

function check( string $name, bool $ok, $detail = null ): void {
	++$GLOBALS['t']['ran'];
	if ( ! $ok ) {
		++$GLOBALS['t']['fail'];
		echo "FAIL {$name}" . ( null === $detail ? '' : ' => ' . var_export( $detail, true ) ) . "\n";
	}
}
function is_same( string $name, $expected, $actual ): void { check( $name, $expected === $actual, $actual ); }
function done(): void {
	echo ( $GLOBALS['t']['fail'] ? 'FAILED ' : 'OK ' ) . ( $GLOBALS['t']['ran'] - $GLOBALS['t']['fail'] ) . '/' . $GLOBALS['t']['ran'] . "\n";
	exit( $GLOBALS['t']['fail'] ? 1 : 0 );
}

/** A post with category, author and everything the tests read. */
function seed(): void {
	$t = &$GLOBALS['t'];
	$t['users'][3] = new WP_User( array( 'ID' => 3, 'display_name' => 'Jane Doe', 'description' => 'Writes things' ) );
	$t['terms'][5] = new WP_Term( array( 'term_id' => 5, 'name' => 'News &amp; more', 'slug' => 'news', 'description' => '<p>All the news</p>', 'count' => 4 ) );
	$t['terms'][6] = new WP_Term( array( 'term_id' => 6, 'name' => 'Offers', 'slug' => 'offers', 'count' => 0 ) );
	$t['posts'][10] = new WP_Post( array( 'ID' => 10, 'post_title' => 'Hello world', 'post_content' => '<p>First paragraph of the article.</p>[gallery]<p>Second.</p>', 'post_author' => 3 ) );
	$t['post_terms'][10]['category'] = array( $t['terms'][5], $t['terms'][6] );
}
