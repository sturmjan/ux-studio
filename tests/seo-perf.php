<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Performance budget of the SEO output (docs/seo-contract.md 1.5). Needs WordPress with published content and UX1
 * Studio loading THIS checkout; writes nothing (the switch is faked through pre_option):
 *
 *   wp eval-file tests/seo-perf.php --skip-plugins=wp-mail-smtp
 *
 * Renders <head> of a post, a page, the home page and a category with the SEO parts off and on, each from a cold
 * object cache, and compares queries, time and memory. Off and on alternate and the fastest of many runs counts,
 * so that a busy computer does not decide the result. Exits non-zero over budget.
 *
 * @package UxStudio
 */

// phpcs:disable
defined( 'ABSPATH' ) || exit;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Head\MetaPart;
use UxStudio\Seo\Parts;

if ( ! class_exists( MetaPart::class ) ) {
	WP_CLI::error( 'UX1 Studio with the SEO module is not loaded.' );
}
if ( '' !== Coexist::other_plugin() ) {
	WP_CLI::error( 'Deactivate the other SEO plugin first: ' . Coexist::other_plugin() );
}

$failures = 0;
$check    = static function ( string $name, bool $ok, string $detail ) use ( &$failures ): void {
	$failures += $ok ? 0 : 1;
	WP_CLI::log( ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ' (' . $detail . ')' );
};

// The switch must really be off for the baseline: run this on a site with SEO output off.
if ( Config::enabled() ) {
	WP_CLI::error( 'Switch the SEO output off first, the baseline is measured without it.' );
}

$pages = array( 'home' => array( 'args' => array(), 'singular' => false ) );
foreach ( array( 'post', 'page' ) as $type ) {
	$ids = get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids' ) );
	if ( $ids ) {
		$pages[ $type ] = array( 'args' => 'page' === $type ? array( 'page_id' => $ids[0] ) : array( 'p' => $ids[0] ), 'singular' => true );
	}
}
$terms = get_terms( array( 'taxonomy' => 'category', 'number' => 1, 'hide_empty' => true ) );
if ( $terms && ! is_wp_error( $terms ) ) {
	$pages['category'] = array( 'args' => array( 'cat' => $terms[0]->term_id ), 'singular' => false );
}

$render = static function ( array $args ): array {
	global $wpdb, $wp_query, $wp_the_query;
	wp_cache_flush();
	wp_load_alloptions();
	$wp_the_query = new WP_Query();
	$wp_query     = $wp_the_query;
	$wp_query->query( $args ? $args : array( 'post_type' => 'post' ) );
	if ( ! $args ) {
		$wp_query->is_home = true;
	}
	$wp_query->get_queried_object();
	if ( $wp_query->is_singular() && $wp_query->post ) {
		get_userdata( (int) $wp_query->post->post_author ); // WP::register_globals() does the same on a real page.
	}
	MetaPart::reset();

	$queries = $wpdb->num_queries;
	$memory  = memory_get_usage();
	$start   = microtime( true );
	ob_start();
	echo '<title>' . wp_get_document_title() . '</title>';
	do_action( 'wp_head' );
	$html = ob_get_clean();
	return array(
		'ms'      => ( microtime( true ) - $start ) * 1000,
		'queries' => $wpdb->num_queries - $queries,
		'bytes'   => max( 0, memory_get_usage() - $memory ),
		'html'    => $html,
	);
};

// Two sets of hooks: without SEO and with every public part of it.
$copy_hooks = static fn (): array => array_map( static fn ( $hook ) => clone $hook, $GLOBALS['wp_filter'] );
$hooks      = array( 'off' => $copy_hooks() );
// The compiled settings as the public site reads them, only switched on.
$runtime = array( 'enabled' => true ) + (array) get_option( Config::RUNTIME_OPTION, array() );
add_filter( 'pre_option_' . Config::RUNTIME_OPTION, static fn ( $value ) => $runtime );
foreach ( $pages as $page ) {
	$render( $page['args'] ); // Caches of WordPress itself must not count.
}
$loaded = memory_get_usage();
Parts::boot( true );
foreach ( $pages as $page ) {
	$render( $page['args'] );
}
$classes     = max( 0, memory_get_usage() - $loaded );
$hooks['on'] = $copy_hooks();

$best = array( 'off' => array(), 'on' => array() );
foreach ( $pages as $name => $page ) {
	for ( $i = 0; $i < 60; $i++ ) {
		foreach ( $i % 2 ? array( 'on', 'off' ) : array( 'off', 'on' ) as $state ) {
			$GLOBALS['wp_filter'] = array_map( static fn ( $hook ) => clone $hook, $hooks[ $state ] );
			$run                  = $render( $page['args'] );
			if ( ! isset( $best[ $state ][ $name ] ) || $run['ms'] < $best[ $state ][ $name ]['ms'] ) {
				$best[ $state ][ $name ] = $run;
			}
		}
	}
}
list( 'off' => $off, 'on' => $on ) = $best;

foreach ( $pages as $name => $page ) {
	$extra = $on[ $name ]['queries'] - $off[ $name ]['queries'];
	// One query by primary key is allowed: the names of the terms in the breadcrumbs.
	$check( "{$name}: extra queries", $extra <= 1, $off[ $name ]['queries'] . ' -> ' . $on[ $name ]['queries'] );
	$ms = $on[ $name ]['ms'] - $off[ $name ]['ms'];
	$check( "{$name}: extra time up to 2 ms", $ms <= 2.0, round( $off[ $name ]['ms'], 2 ) . ' -> ' . round( $on[ $name ]['ms'], 2 ) . ' ms' );
	$check( "{$name}: output present", str_contains( $on[ $name ]['html'], 'property="og:title"' ), strlen( $on[ $name ]['html'] ) . ' bytes' );
}
$check( 'memory up to 1 MB', $classes <= MB_IN_BYTES, round( $classes / 1024 ) . ' KB' );

$autoload = strlen( (string) maybe_serialize( get_option( 'uxstudio_seo_runtime', array() ) ) ) + strlen( (string) maybe_serialize( get_option( 'uxstudio_ai_markdown', array() ) ) );
$check( 'autoloaded options of the module up to 10 KB', $autoload <= 10 * KB_IN_BYTES, $autoload . ' bytes' );

if ( $failures ) {
	WP_CLI::error( $failures . ' over budget.' );
}
WP_CLI::success( 'Within budget.' );
