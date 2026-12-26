<?php
/**
 * Extends seo-stubs.php for the tests of the AI part: a SQLite backed $wpdb (the job queries really run), users
 * with capabilities and a fake AI provider. Not a test.
 *
 * @package UxStudio
 */

// phpcs:disable
namespace UxStudio\Rest {
	if ( PHP_SAPI !== 'cli' ) { exit; }
	function register_rest_route( $ns, $path, $args ) { $GLOBALS['t']['routes'][] = array( $path, $args ); return true; }
}

namespace UxStudio\Seo\Rest {
	function register_rest_route( $ns, $path, $args ) { $GLOBALS['t']['routes'][] = array( $path, $args ); return true; }
}

namespace {
	// Declared before the shared stubs, which then leave their simpler versions out.
	class WP_REST_Response { public function __construct( public $data = null ) {} }
	class WP_REST_Request implements ArrayAccess {
		public function __construct( public array $url = array(), public array $body = array(), public array $headers = array() ) {}
		public function get_url_params() { return $this->url; }
		public function get_json_params() { return $this->body; }
		public function get_query_params() { return array(); }
		public function get_param( $k ) { return $this->body[ $k ] ?? $this->url[ $k ] ?? null; }
		public function get_header( $k ) { return $this->headers[ $k ] ?? null; }
		public function offsetExists( $k ): bool { return null !== $this->get_param( $k ); }
		public function offsetGet( $k ): mixed { return $this->get_param( $k ); }
		public function offsetSet( $k, $v ): void {}
		public function offsetUnset( $k ): void {}
	}

	require __DIR__ . '/seo-stubs.php';

	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['t']['user']   = 1;
	$GLOBALS['t']['caps']   = array( '*' );
	$GLOBALS['t']['routes'] = array();

	/** Capabilities of the current user: '*', 'manage_options' or 'edit_post:10'. */
	function current_user_can( $cap, $id = 0 ) {
		$caps = $GLOBALS['t']['caps'];
		return in_array( '*', $caps, true ) || in_array( $id ? "{$cap}:{$id}" : $cap, $caps, true );
	}
	function is_user_logged_in() { return $GLOBALS['t']['user'] > 0; }
	function wp_verify_nonce( $n, $a ) { return 'good' === $n; }
	function number_format_i18n( $n, $d = 0 ) { return number_format( $n, $d ); }
	function current_time( $t ) { return 'mysql' === $t ? gmdate( 'Y-m-d H:i:s' ) : ( 'timestamp' === $t ? time() : gmdate( $t ) ); }
	function get_post_types( $args = array(), $output = 'names' ) { return array( 'post' => 'post', 'page' => 'page' ); }
	function get_taxonomies( $args = array(), $output = 'names' ) { return array( 'category' => 'category' ); }
	function get_posts( $args ) { return array_values( array_filter( $GLOBALS['t']['posts'], static fn ( $p ) => 'publish' === $p->post_status ) ); }
	function dbDelta( $sql ) {}

	/** The part of $wpdb the SEO code uses, on an in-memory SQLite database. */
	final class Sqlite_Wpdb {
		public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $users = 'wp_users', $term_taxonomy = 'wp_term_taxonomy', $last_error = '', $insert_id = 0;
		public PDO $db;

		public function __construct() {
			$this->db = new PDO( 'sqlite::memory:' );
			$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->db->sqliteCreateFunction( 'CHAR_LENGTH', 'mb_strlen' );
			$schema = array(
				'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)',
				'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_mime_type TEXT)',
				'CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT)',
				"CREATE TABLE wp_uxstudio_seo_queue (id INTEGER PRIMARY KEY, job TEXT, job_key TEXT, payload TEXT, revision INTEGER DEFAULT 0, attempts INTEGER DEFAULT 0, run_at TEXT, UNIQUE(job, job_key))",
				"CREATE TABLE wp_uxstudio_seo_index (object_type TEXT, object_id INTEGER, subtype TEXT, noindex INTEGER, canonical_other INTEGER, score INTEGER, keyword_hash TEXT, title_hash TEXT, description_hash TEXT, has_title INTEGER, has_description INTEGER, has_og_image INTEGER, links_in INTEGER DEFAULT 0, links_out INTEGER DEFAULT 0, links_external INTEGER DEFAULT 0, og_fingerprint TEXT, modified_gmt TEXT, updated_at TEXT, PRIMARY KEY (object_type, object_id))",
				"CREATE TABLE wp_uxstudio_seo_jobs (id INTEGER PRIMARY KEY, kind TEXT, status TEXT, user_id INTEGER DEFAULT 0, params TEXT, scan_cursor INTEGER DEFAULT 0, scanned INTEGER DEFAULT 0, calls INTEGER DEFAULT 0, input_tokens INTEGER DEFAULT 0, output_tokens INTEGER DEFAULT 0, message TEXT DEFAULT '', created_at TEXT, updated_at TEXT)",
				"CREATE TABLE wp_uxstudio_seo_job_items (id INTEGER PRIMARY KEY, job_id INTEGER, object_type TEXT, object_id INTEGER, field TEXT, old_value TEXT, old_source TEXT DEFAULT '', new_value TEXT, status TEXT, flags TEXT DEFAULT '', error TEXT DEFAULT '', updated_at TEXT)",
			);
			foreach ( $schema as $sql ) {
				$this->db->exec( $sql );
			}
		}

		public function get_charset_collate() { return ''; }
		private function quote( $v ) { return $this->db->quote( (string) $v ); }

		public function prepare( $sql, ...$args ) {
			$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
			return preg_replace_callback(
				'/%[dsf]/',
				function ( $m ) use ( &$args ) {
					$v = array_shift( $args );
					return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : $this->quote( $v ) );
				},
				$sql
			);
		}

		private function run( $sql ) {
			if ( str_contains( $sql, 'SHOW TABLES' ) ) {
				return null;
			}
			if ( str_contains( $sql, 'ON DUPLICATE KEY UPDATE' ) ) {
				$sql = str_replace( 'INSERT INTO', 'INSERT OR REPLACE INTO', preg_replace( '/\s+ON DUPLICATE KEY UPDATE.*$/s', '', $sql ) );
			}
			return $this->db->query( str_replace( 'INSERT IGNORE', 'INSERT OR IGNORE', $sql ) );
		}

		public function query( $sql ) { $s = $this->run( $sql ); return $s ? $s->rowCount() : 0; }
		public function get_var( $sql ) { $s = $this->run( $sql ); $v = $s ? $s->fetchColumn() : false; return false === $v ? null : $v; }
		public function get_col( $sql ) { $s = $this->run( $sql ); return $s ? $s->fetchAll( PDO::FETCH_COLUMN ) : array(); }
		public function get_results( $sql, $o = null ) { $s = $this->run( $sql ); return $s ? $s->fetchAll( PDO::FETCH_ASSOC ) : array(); }
		public function get_row( $sql, $o = null ) { return $this->get_results( $sql )[0] ?? null; }

		public function insert( $table, $data, $format = null ) {
			$this->db->query( "INSERT INTO {$table} (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'quote' ), $data ) ) . ')' );
			$this->insert_id = (int) $this->db->lastInsertId();
			return 1;
		}
		private function pairs( $data, $glue ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[] = $k . ' = ' . $this->quote( $v );
			}
			return implode( $glue, $out );
		}
		public function update( $table, $data, $where ) { return $this->query( "UPDATE {$table} SET " . $this->pairs( $data, ', ' ) . ' WHERE ' . $this->pairs( $where, ' AND ' ) ); }
		public function delete( $table, $where, $f = null ) { return $this->query( "DELETE FROM {$table} WHERE " . $this->pairs( $where, ' AND ' ) ); }
	}

	$GLOBALS['wpdb'] = new Sqlite_Wpdb();
	$GLOBALS['t']['options']['uxstudio_module_db_versions'] = array( 'seo_index' => 1, 'seo_queue' => 1, 'seo_jobs' => 1 );

	/** Answers with what the test queued, or with $reply( system, user ). */
	final class Fake_Provider implements \UxStudio\Modules\AiAssistant\Providers\AiProviderInterface {
		public array $calls = array();
		public array $queue = array();
		public $reply = null;
		public function get_id(): string { return 'claude'; }
		public function get_label(): string { return 'Fake'; }
		public function get_models(): array { return array( 'fake-1' => 'Fake' ); }
		public function generate_content( string $system_prompt, string $user_prompt, string $model, array $options = array() ): array {
			$this->calls[] = array( 'system' => $system_prompt, 'user' => $user_prompt );
			$out = $this->queue ? array_shift( $this->queue ) : ( $this->reply )( $system_prompt, $user_prompt );
			if ( $out instanceof \Throwable ) {
				throw $out;
			}
			return array( 'content' => is_string( $out ) ? $out : json_encode( $out ), 'usage' => array( 'input_tokens' => 1000, 'output_tokens' => 100 ) );
		}
		public function stream_chat( array $messages, string $model, callable $on_chunk, array $options = array() ): void {}
		public function get_last_stream_usage(): array { return array( 'input_tokens' => 0, 'output_tokens' => 0 ); }
		public function chat_with_tools( array $messages, string $model, array $tools = array(), array $options = array() ): array { return array(); }
		public function format_tool_results( array $tool_results ): array { return array(); }
		public function test_connection( string $model ): array { return array( 'success' => true ); }
	}

	/** SEO on, three published posts in the index, the SEO module "enabled". */
	function seed_site(): void {
		seed();
		$t = &$GLOBALS['t'];
		$t['options']['uxstudio_seo'] = array( 'enabled' => true );
		$t['posts'][11] = new WP_Post( array( 'ID' => 11, 'post_title' => 'Cabin rental', 'post_content' => '<p>A cabin for 6 people, 1 200 Kč per night.</p>', 'post_author' => 3 ) );
		$t['posts'][12] = new WP_Post( array( 'ID' => 12, 'post_title' => 'Ski school', 'post_content' => '<p>Lessons for children.</p>', 'post_author' => 3 ) );
		\UxStudio\Core\Mcp\Registry::set_module_checker( static fn () => true );
		\UxStudio\Core\Mcp\Registry::reset();
		foreach ( array( 10, 11, 12 ) as $id ) {
			\UxStudio\Seo\Index::touch( 'post', $id );
		}
	}

	function fails( string $name, string $code, callable $fn ): void {
		try {
			$fn();
			check( $name, false, 'no error' );
		} catch ( \UxStudio\Seo\Ai\AiError $e ) {
			is_same( $name, $code, $e->error_code );
		}
	}
}
