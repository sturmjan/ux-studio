<?php
/**
 * Standalone test: AI Markdown module (llms.txt cache and 304, eligibility, save hook, resumable regeneration).
 *
 *   php tests/ai-markdown-module.php
 *
 * Needs no WordPress and no database (posts, options, transients, cron and $wpdb are stubbed).
 * Exits non-zero when any case fails.
 *
 * @package UxStudio
 */

// phpcs:disable

namespace UxStudio\Seo {
	/** Stands in for the SEO settings: only the switch that publishes authors. */
	class Config {
		public static function author_public(): bool { return ! empty( $GLOBALS['author_public'] ); }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'KB_IN_BYTES', 1024 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'WEEK_IN_SECONDS', 604800 );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['posts'] = $GLOBALS['meta'] = $GLOBALS['options'] = $GLOBALS['transients'] = $GLOBALS['cron'] = $GLOBALS['filters'] = $GLOBALS['cache'] = array();

	class WP_Post {
		public $post_title = 'T', $post_content = '<p>Body</p>', $post_status = 'publish', $post_password = '', $post_type = 'post', $post_modified_gmt = '2026-01-01 00:00:00', $post_author = 1;
		public function __construct( public int $ID, array $data = array() ) { foreach ( $data as $k => $v ) { $this->$k = $v; } }
	}
	class WP {}

	function __( $t ) { return $t; }
	function _n( $a, $b, $n ) { return 1 === $n ? $a : $b; }
	function home_url( $p = '/' ) { return 'https://e.test' . $p; }
	function determine_locale() { return 'en_US'; }
	function get_locale() { return 'en_US'; }
	function get_bloginfo( $k ) { return 'name' === $k ? 'Site' : 'Tagline'; }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $s ) ) ); }
	function absint( $v ) { return abs( (int) $v ); }
	function maybe_serialize( $v ) { return serialize( $v ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }

	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? $GLOBALS['options'][ $k ] : $d; }
	function update_option( $k, $v ) { $GLOBALS['options'][ $k ] = $v; return true; }
	function add_option( $k, $v ) { if ( array_key_exists( $k, $GLOBALS['options'] ) ) { return false; } $GLOBALS['options'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); }
	function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl ) { $GLOBALS['transients'][ $k ] = $v; }
	function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); }

	function wp_next_scheduled( $h ) { return $GLOBALS['cron'][ $h ] ?? false; }
	function wp_schedule_single_event( $at, $h ) { $GLOBALS['cron'][ $h ] = $at; }
	function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['cron'][ $h ] ); }

	function apply_filters( $tag, $value, ...$args ) { return isset( $GLOBALS['filters'][ $tag ] ) ? $GLOBALS['filters'][ $tag ]( $value, ...$args ) : $value; }
	function current_time( $type ) { return gmdate( 'Y-m-d H:i:s' ); }

	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function get_post_meta( $id, $key ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function get_post_types() { $o = array(); foreach ( array( 'post', 'page', 'attachment', 'hidden' ) as $n ) { $o[ $n ] = (object) array( 'name' => $n, 'label' => ucfirst( $n ) ); } return $o; }
	function get_post_type_object( $n ) { return (object) array( 'labels' => (object) array( 'name' => ucfirst( $n ) . 's' ) ); }
	function is_post_type_viewable( $n ) { return in_array( $n, array( 'post', 'page', 'attachment' ), true ); }
	function get_taxonomies() { return array(); }
	function get_posts( $a ) {
		$GLOBALS['queries'][] = $a;
		$out = array();
		foreach ( $GLOBALS['posts'] as $p ) {
			if ( in_array( $p->post_type, (array) $a['post_type'], true ) && 'publish' === $p->post_status && '' === $p->post_password && ! in_array( $p->ID, $a['post__not_in'], true ) ) { $out[] = $p->ID; }
		}
		rsort( $out );
		return array_slice( $out, $a['offset'] ?? 0, $a['posts_per_page'] );
	}
	function get_the_title( $id ) { return $GLOBALS['posts'][ $id ]->post_title; }
	function get_permalink( $p ) { return 'https://e.test/?p=' . ( is_object( $p ) ? $p->ID : $p ); }
	function add_query_arg( $k, $v, $url ) { return $url . '&' . $k . '=' . $v; }
	function get_the_date( $f, $p ) { return '2026-01-01'; }
	function get_the_modified_date( $f, $p ) { return '2026-01-01'; }
	function get_the_author_meta() { return 'Author Name'; }
	function wp_is_post_revision( $id ) { return 'revision' === ( $GLOBALS['posts'][ $id ]->post_type ?? '' ); }
	function wp_is_post_autosave( $id ) { return false; }

	/** The cache table as an array: post_id => row. */
	class FakeWpdb {
		public $prefix = 'wp_', $posts = 'wp_posts';
		public function prepare( $sql, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
			return array( $sql, $args );
		}
		public function query( $q ) {
			[ $sql, $a ] = is_array( $q ) ? $q : array( $q, array() );
			if ( str_contains( $sql, "markdown_content, generated_at)" ) && str_contains( $sql, "VALUES (%d, '', NULL" ) ) {
				$GLOBALS['cache'][ $a[0] ] = array_merge( $GLOBALS['cache'][ $a[0] ] ?? array( 'markdown_content' => null, 'generated_at' => $a[1] ), array( 'content_hash' => '' ) );
			} elseif ( str_starts_with( $sql, 'INSERT' ) ) {
				$GLOBALS['cache'][ $a[0] ] = array( 'content_hash' => $a[1], 'markdown_content' => $a[2], 'generated_at' => $a[3] );
			} elseif ( str_contains( $sql, "SET content_hash = ''" ) && isset( $GLOBALS['cache'][ $a[0] ] ) ) {
				$GLOBALS['cache'][ $a[0] ]['content_hash'] = '';
			} elseif ( str_contains( $sql, "SET content_hash = 'building'" ) ) {
				$GLOBALS['cache'][ $a[0] ]['content_hash'] = 'building';
			}
		}
		public function get_row( $q ) { return $GLOBALS['cache'][ $q[1][0] ] ?? null; }
		public function delete( $table, $where ) { unset( $GLOBALS['cache'][ $where['post_id'] ] ); }
		public function get_col( $q ) {
			[ $sql, $a ] = $q;
			if ( str_contains( $sql, 'content_hash = %s' ) ) {
				return array_keys( array_filter( $GLOBALS['cache'], fn ( $r ) => '' === $r['content_hash'] ) );
			}
			$cursor = array_shift( $a );
			$limit  = array_pop( $a );
			$ids    = array_filter( array_keys( $GLOBALS['posts'] ), fn ( $id ) => $id > $cursor && 'publish' === $GLOBALS['posts'][ $id ]->post_status && '' === $GLOBALS['posts'][ $id ]->post_password && in_array( $GLOBALS['posts'][ $id ]->post_type, $a, true ) );
			sort( $ids );
			return array_slice( $ids, 0, $limit );
		}
		public function get_var( $q ) { return count( $GLOBALS['posts'] ); }
	}
	$wpdb = new FakeWpdb();
	$GLOBALS['wpdb'] = $wpdb;

	$inc = __DIR__ . '/../includes/';
	require $inc . 'Core/Settings.php';
	require $inc . 'Core/Retention.php';
	require $inc . 'Modules/BaseModule.php';
	require $inc . 'Modules/IndexingNotice/Eligibility.php';
	foreach ( array( 'HtmlToMarkdown', 'IndexCache', 'Regenerator', 'Module' ) as $class ) {
		require $inc . 'Modules/AiMarkdown/' . $class . '.php';
	}

	use UxStudio\Modules\AiMarkdown\Module;
	use UxStudio\Modules\AiMarkdown\IndexCache;
	use UxStudio\Modules\AiMarkdown\Regenerator;

	$ok = 0; $bad = 0;
	$t = function ( string $name, bool $cond, $info = '' ) use ( &$ok, &$bad ) {
		if ( $cond ) { ++$ok; echo "PASS $name\n"; } else { ++$bad; echo "FAIL $name " . json_encode( $info ) . "\n"; }
	};
	$call = function ( object $o, string $method, ...$args ) { $m = new ReflectionMethod( $o, $method ); $m->setAccessible( true ); return $m->invoke( $o, ...$args ); };
	$module = function ( array $settings = array() ) {
		$GLOBALS['options']['uxstudio_ai_markdown'] = $settings;
		return new Module( 'ai-markdown', array() );
	};

	$GLOBALS['posts'] = array(
		1 => new WP_Post( 1, array( 'post_title' => 'One' ) ),
		2 => new WP_Post( 2, array( 'post_title' => 'Two', 'post_type' => 'page' ) ),
		3 => new WP_Post( 3, array( 'post_title' => 'Rank noindex' ) ),
		4 => new WP_Post( 4, array( 'post_title' => 'Yoast noindex' ) ),
		5 => new WP_Post( 5, array( 'post_title' => 'Protected', 'post_password' => 'x' ) ),
		6 => new WP_Post( 6, array( 'post_title' => 'Not viewable', 'post_type' => 'hidden' ) ),
		7 => new WP_Post( 7, array( 'post_title' => 'Draft', 'post_status' => 'draft' ) ),
	);
	$GLOBALS['meta'] = array( 3 => array( 'rank_math_robots' => array( 'noindex' ) ), 4 => array( '_yoast_wpseo_meta-robots-noindex' => '1' ) );

	// Eligibility.
	$m = $module();
	$t( 'eligible post and page', $m->is_eligible( 1 ) && $m->is_eligible( 2 ) );
	$t( 'noindex (Rank Math, Yoast) left out', ! $m->is_eligible( 3 ) && ! $m->is_eligible( 4 ) );
	$t( 'password, non-viewable, draft left out', ! $m->is_eligible( 5 ) && ! $m->is_eligible( 6 ) && ! $m->is_eligible( 7 ) );
	$GLOBALS['filters']['uxstudio_ai_markdown_eligible'] = fn ( $v, $p ) => 1 === $p->ID ? false : true;
	$t( 'filter decides about noindex', ! $m->is_eligible( 1 ) && $m->is_eligible( 3 ) );
	$t( 'filter cannot expose a protected post', ! $m->is_eligible( 5 ) && ! $m->is_eligible( 7 ) );
	$GLOBALS['filters'] = array();

	// llms.txt content.
	$llms = $m->warm_llms();
	$t( 'default llms.txt', "# Site\n\n> Tagline\n\n- [Two](https://e.test/?p=2&format=markdown)\n- [One](https://e.test/?p=1&format=markdown)\n" === $llms, $llms );
	IndexCache::flush();
	$llms = $module( array( 'llms_post_types' => array( 'post' ), 'llms_text_before' => 'Intro', 'llms_text_after' => "Outro\r\nline" ) )->warm_llms();
	$t( 'selected types and extra texts', "# Site\n\n> Tagline\n\nIntro\n\n- [One](https://e.test/?p=1&format=markdown)\n\nOutro\nline\n" === $llms, $llms );
	IndexCache::flush();
	$GLOBALS['posts'][8] = new WP_Post( 8, array( 'post_title' => 'Newer' ) );
	$llms = $module( array( 'llms_limit' => 1 ) )->warm_llms();
	$t( 'limit per post type', str_contains( $llms, 'Newer' ) && str_contains( $llms, 'Two' ) && ! str_contains( $llms, '[One]' ), $llms );
	unset( $GLOBALS['posts'][8] );
	IndexCache::flush();
	$GLOBALS['queries'] = array();
	$t( 'no enabled type lists no posts', ! str_contains( $module( array( 'excluded_post_types' => array( 'post', 'page', 'attachment' ) ) )->warm_llms(), '- [' ) && array() === $GLOBALS['queries'] );

	// Cache and conditional requests.
	IndexCache::flush();
	$builds = 0;
	$build  = function () use ( &$builds ) { ++$builds; return "body\n"; };
	$e1     = IndexCache::get( IndexCache::LLMS, 60, $build );
	$e2     = IndexCache::get( IndexCache::LLMS, 60, $build );
	$t( 'built once, then cached', 1 === $builds && $e1 === $e2 );
	$t( 'ETag of the body', '"' . md5( "body\n" ) . '"' === $e1['etag'] );
	$date = gmdate( 'D, d M Y H:i:s', $e1['modified'] ) . ' GMT';
	$t( 'no condition: 200', ! IndexCache::not_modified( $e1, array() ) );
	$t( 'If-None-Match hit (weak, gzip suffix, list)', IndexCache::not_modified( $e1, array( 'HTTP_IF_NONE_MATCH' => '"x", W/' . substr( $e1['etag'], 0, -1 ) . '-gzip"' ) ) );
	$t( 'If-None-Match miss wins over date', ! IndexCache::not_modified( $e1, array( 'HTTP_IF_NONE_MATCH' => '"x"', 'HTTP_IF_MODIFIED_SINCE' => $date ) ) );
	$t( 'If-Modified-Since hit', IndexCache::not_modified( $e1, array( 'HTTP_IF_MODIFIED_SINCE' => $date ) ) );
	$t( 'If-Modified-Since older', ! IndexCache::not_modified( $e1, array( 'HTTP_IF_MODIFIED_SINCE' => 'Mon, 01 Jan 2001 00:00:00 GMT' ) ) );
	$t( 'POST never 304', ! IndexCache::not_modified( $e1, array( 'REQUEST_METHOD' => 'POST', 'HTTP_IF_NONE_MATCH' => '*' ) ) );
	$GLOBALS['transients'][ IndexCache::SITEMAP ] = 'old string value';
	$t( 'old string transient is rebuilt', "body\n" === IndexCache::get( IndexCache::SITEMAP, 60, $build )['body'] );

	// Save hook: nothing generated, only marked.
	$m = $module();
	$GLOBALS['cache'] = $GLOBALS['cron'] = array();
	$m->warm_llms();
	$m->maybe_invalidate_cache( 1, $GLOBALS['posts'][1] );
	$t( 'save: llms.txt dropped', ! isset( $GLOBALS['transients'][ IndexCache::LLMS ] ) );
	$t( 'save: row stale, not generated', '' === $GLOBALS['cache'][1]['content_hash'] && null === $GLOBALS['cache'][1]['markdown_content'] );
	$t( 'save: cron planned', isset( $GLOBALS['cron'][ Regenerator::STALE_HOOK ] ) );
	$m->maybe_invalidate_cache( 6, $GLOBALS['posts'][6] );
	$t( 'save: non-viewable type ignored', ! isset( $GLOBALS['cache'][6] ) );
	$GLOBALS['cache'][5] = array( 'content_hash' => 'h', 'markdown_content' => 'secret', 'generated_at' => '2026-01-01 00:00:00' );
	$m->maybe_invalidate_cache( 5, $GLOBALS['posts'][5] );
	$t( 'save: protected post loses its copy', ! isset( $GLOBALS['cache'][5] ) );
	$m->maybe_invalidate_cache( 3, $GLOBALS['posts'][3] );
	( new Regenerator( $m ) )->cron_stale();
	$t( 'cron: stale row generated', str_contains( (string) $GLOBALS['cache'][1]['markdown_content'], "# One\n\nBody\n" ), $GLOBALS['cache'] );
	$t( 'author: left out unless the owner publishes it', ! str_contains( (string) $GLOBALS['cache'][1]['markdown_content'], 'Author Name' ), $GLOBALS['cache'] );
	$t( 'cron: noindex row removed', ! isset( $GLOBALS['cache'][3] ) );
	$t( 'cron: event removed when done', ! isset( $GLOBALS['cron'][ Regenerator::STALE_HOOK ] ) );

	$GLOBALS['cache'] = $GLOBALS['cron'] = array();
	$module( array( 'auto_regenerate' => false ) )->maybe_invalidate_cache( 1, $GLOBALS['posts'][1] );
	$t( 'auto regeneration off: no row, no cron', array() === $GLOBALS['cache'] && array() === $GLOBALS['cron'] );

	// Full regeneration, resumable.
	$m   = $module();
	$run = new Regenerator( $m );
	$GLOBALS['cache'] = $GLOBALS['cron'] = array();
	$p   = $run->run( 0.0 );
	$t( 'batch: stops at the budget', true === $p['running'] && 1 === $p['processed'], $p );
	$t( 'batch: follow-up planned', isset( $GLOBALS['cron'][ Regenerator::BATCH_HOOK ] ) );
	$t( 'batch: lock released', ! isset( $GLOBALS['options']['uxstudio_ai_markdown_regen_lock'] ) );
	$p = $run->run( 0.0 );
	$t( 'batch: continues after the cursor', 2 === $p['processed'] && isset( $GLOBALS['cache'][2] ), $p );
	$GLOBALS['options']['uxstudio_ai_markdown_regen_lock'] = time();
	$t( 'batch: locked run does nothing', 2 === $run->run( 10.0 )['processed'] );
	unset( $GLOBALS['options']['uxstudio_ai_markdown_regen_lock'] );
	$run->cron_batch();
	$p = Regenerator::progress();
	$t( 'batch: finished by cron', false === $p['running'] && 4 === $p['processed'] && 2 === $p['regenerated'], $p );
	$t( 'batch: only eligible posts cached', array( 1, 2 ) === array_keys( $GLOBALS['cache'] ), array_keys( $GLOBALS['cache'] ) );
	$t( 'batch: event removed when done', ! isset( $GLOBALS['cron'][ Regenerator::BATCH_HOOK ] ) );
	$run->cron_batch();
	$t( 'batch: stray cron does not restart', false === Regenerator::progress()['running'] && 4 === Regenerator::progress()['processed'] );

	// Settings and source rules.
	$m->save_settings( array( 'llms_limit' => 999999, 'llms_post_types' => array( 'page', 'nope' ) ) );
	$v = $m->settings_values();
	$t( 'settings are clamped and filtered', 2000 === (int) $v['llms_limit'] && array( 'page' ) === $v['llms_post_types'], $v );
	$source = '';
	foreach ( glob( __DIR__ . '/../includes/Modules/AiMarkdown/*.php' ) as $file ) { $source .= file_get_contents( $file ); }
	$t( 'no unbounded query', ! preg_match( "/'posts_per_page'\s*=>\s*-1/", $source ) );
	$code = file_get_contents( __DIR__ . '/../includes/Modules/AiMarkdown/Module.php' );
	$t( 'markdown answer sends noindex and canonical', str_contains( $code, "header( 'X-Robots-Tag: noindex' );" ) && str_contains( $code, 'rel="canonical"' ) );

	echo "\n$ok passed, $bad failed\n";
	exit( $bad ? 1 : 0 );
}
