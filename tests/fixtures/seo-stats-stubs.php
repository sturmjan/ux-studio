<?php
/**
 * Additions to seo-stubs.php for the statistics and analyzer tests: fake HTTP, a recording $wpdb, a runtime
 * generated RSA key. Not a test.
 *
 * @package UxStudio
 */

// phpcs:disable
if ( PHP_SAPI !== 'cli' ) { exit; }

require_once __DIR__ . '/seo-stubs.php';

if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }

$GLOBALS['t']['http']      = array();
$GLOBALS['t']['responder'] = null;
$GLOBALS['t']['mail']      = array();

if ( ! function_exists( 't_http' ) ) {
	function t_http( string $url, array $args ) {
		$GLOBALS['t']['http'][] = array( 'url' => $url, 'args' => $args );
		$r = ( $GLOBALS['t']['responder'] )( $url, $args );
		return $r;
	}
	/** A response as the responder returns it. */
	function t_response( $body, int $code = 200, array $headers = array() ): array {
		return array( 'response' => array( 'code' => $code ), 'body' => is_string( $body ) ? $body : json_encode( $body ), 'headers' => $headers );
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) { function wp_remote_post( $u, $a = array() ) { return t_http( $u, $a + array( 'method' => 'POST' ) ); } }
if ( ! function_exists( 'wp_remote_get' ) ) { function wp_remote_get( $u, $a = array() ) { return t_http( $u, $a + array( 'method' => 'GET' ) ); } }
if ( ! function_exists( 'wp_safe_remote_request' ) ) { function wp_safe_remote_request( $u, $a = array() ) { return t_http( $u, $a ); } }
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) { function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; } }
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) { function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; } }
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) { function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ $h ] ?? ''; } }
if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); } }
if ( ! function_exists( 'delete_transient' ) ) { function delete_transient( $k ) { return true; } }
if ( ! function_exists( 'delete_option' ) ) { function delete_option( $k ) { unset( $GLOBALS['t']['options'][ $k ] ); return true; } }
if ( ! function_exists( 'wp_salt' ) ) { function wp_salt( $s = '' ) { return 'test-salt'; } }
if ( ! function_exists( 'is_email' ) ) { function is_email( $e ) { return false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false; } }
if ( ! function_exists( 'wp_mail' ) ) { function wp_mail( $to, $s, $b, $h = array() ) { $GLOBALS['t']['mail'][] = compact( 'to', 's', 'b', 'h' ); return true; } }
if ( ! function_exists( 'number_format_i18n' ) ) { function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); } }
if ( ! function_exists( 'wp_specialchars_decode' ) ) { function wp_specialchars_decode( $s, $f = ENT_QUOTES ) { return htmlspecialchars_decode( $s, $f ); } }
if ( ! function_exists( 'esc_html__' ) ) { function esc_html__( $t, $d = '' ) { return esc_html( $t ); } }
if ( ! function_exists( 'get_edit_post_link' ) ) { function get_edit_post_link( $id, $c = 'display' ) { return 'https://example.test/wp-admin/post.php?post=' . $id . '&action=edit'; } }

/** Records every statement; `answer` returns what a read gives back. */
final class T_Stats_Wpdb {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $users = 'wp_users', $term_taxonomy = 'wp_term_taxonomy', $last_error = '', $insert_id = 1;
	public array $log = array();
	public $answer = null;
	public function prepare( $sql, ...$args ) { $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args; return $sql . ' -- ' . json_encode( $args ); }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function get_charset_collate() { return ''; }
	private function read( string $kind, string $sql, $empty ) { $this->log[] = $sql; $a = $this->answer ? ( $this->answer )( $kind, $sql ) : null; return $a ?? $empty; }
	public function query( $sql ) { $this->log[] = $sql; return 1; }
	public function get_var( $sql ) { return $this->read( 'var', $sql, null ); }
	public function get_row( $sql, $o = null ) { return $this->read( 'row', $sql, null ); }
	public function get_results( $sql, $o = null ) { return $this->read( 'results', $sql, array() ); }
	public function get_col( $sql ) { return $this->read( 'col', $sql, array() ); }
	public function insert( $t, $row ) { $this->log[] = 'INSERT ' . $t . ' ' . json_encode( $row ); return 1; }
	public function replace( $t, $row ) { $this->log[] = 'REPLACE ' . $t . ' ' . json_encode( $row ); return 1; }
	public function delete( $t, $where ) { $this->log[] = 'DELETE ' . $t . ' ' . json_encode( $where ); return 1; }
	/** Statements containing a string. */
	public function find( string $needle ): array { return array_values( array_filter( $this->log, static fn ( $s ) => str_contains( $s, $needle ) ) ); }
}
$GLOBALS['wpdb'] = new T_Stats_Wpdb();
$GLOBALS['t']['options']['uxstudio_module_db_versions'] = array( 'seo_index' => 1, 'seo_queue' => 1, 'seo_stats' => 1, 'seo_links' => 1 );

/** Queue pushes recorded so far: job, key, payload. */
function t_pushes( string $job = '' ): array {
	$out = array();
	foreach ( $GLOBALS['wpdb']->find( 'INSERT INTO wp_uxstudio_seo_queue' ) as $sql ) {
		$args = json_decode( substr( $sql, strrpos( $sql, ' -- [' ) + 4 ), true );
		if ( '' === $job || $args[0] === $job ) {
			$out[] = array( 'job' => $args[0], 'key' => $args[1], 'payload' => json_decode( $args[2], true ) );
		}
	}
	return $out;
}

/** A service account file with a key made now (the repository holds no key). */
function t_service_account(): array {
	static $cache = null;
	if ( null === $cache ) {
		$config = array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA );
		foreach ( array( getenv( 'OPENSSL_CONF' ), dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf', dirname( PHP_BINARY ) . '/extras/openssl/openssl.cnf' ) as $file ) {
			if ( $file && is_file( $file ) ) {
				$config['config'] = $file;
				break;
			}
		}
		$key = openssl_pkey_new( $config );
		openssl_pkey_export( $key, $pem, null, $config );
		$cache = array(
			'json'   => json_encode( array( 'type' => 'service_account', 'client_email' => 'robot@project.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://attacker.example/token' ) ),
			'public' => openssl_pkey_get_details( $key )['key'],
		);
	}
	return $cache;
}
