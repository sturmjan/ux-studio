<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from The SEO Framework: settings with their built-in defaults, composed titles, posts, terms, users,
 * three state robots, redirects, rollback, second run, missing and broken data. Data shaped after the source of
 * version 5.2.3, not after a real install. No WordPress, no database:
 *
 *   php tests/seo-migration-tsf.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/helpers/seo-wp.php';
require __DIR__ . '/helpers/seo-fake-redirects.php';
\UxStudio\Autoloader::register();

use UxStudio\Core\Migration\Budget;
use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Core\Migration\Revert;
use UxStudio\Core\Migration\Runner;
use UxStudio\Core\Migration\SettingsWriter;
use UxStudio\Core\Migration\SourceRegistry;
use UxStudio\Seo\Context;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Compat\VariableConverter;

const SLUG = 'autodescription';

/** The queries of posts without a common key prefix, everything else goes to the shared fake. */
final class TsfWpdb {
	public function __construct( private FakeWpdb $inner ) {}
	public function __get( $name ) { return $this->inner->$name; }
	public function __set( $name, $value ) { $this->inner->$name = $value; }
	public function __call( $name, $args ) { return $this->inner->$name( ...$args ); }
	private static function ids( string $sql ): array {
		preg_match( '/meta_key IN \(([^)]*)\) OR meta_key LIKE/', $sql, $m );
		$keys = array_map( static fn ( $k ) => trim( $k, " '" ), explode( ',', $m[1] ) );
		$ids  = array();
		foreach ( Site::$meta['post'] as $id => $meta ) {
			foreach ( array_keys( $meta ) as $key ) {
				if ( in_array( $key, $keys, true ) || str_starts_with( $key, '_primary_term_' ) ) { $ids[] = (int) $id; break; }
			}
		}
		sort( $ids );
		return $ids;
	}
	public function get_var( $sql ) {
		return str_contains( $sql, 'COUNT(DISTINCT post_id)' ) ? count( self::ids( $sql ) ) : $this->inner->get_var( $sql );
	}
	public function get_col( $sql ) {
		if ( preg_match( '/SELECT DISTINCT post_id .* AND post_id > (\d+) ORDER BY post_id LIMIT (\d+)/', $sql, $m ) ) {
			return array_slice( array_values( array_filter( self::ids( $sql ), static fn ( $id ) => $id > (int) $m[1] ) ), 0, (int) $m[2] );
		}
		return $this->inner->get_col( $sql );
	}
	public function get_results( $sql, $output = null ) {
		if ( preg_match( '/SELECT post_id AS object_id, meta_key, meta_value .* post_id IN \(([\d,]+)\)/', $sql, $m ) ) {
			$out = array();
			foreach ( explode( ',', $m[1] ) as $id ) {
				foreach ( Site::$meta['post'][ (int) $id ] ?? array() as $key => $value ) {
					$out[] = array( 'object_id' => $id, 'meta_key' => $key, 'meta_value' => is_array( $value ) ? serialize( $value ) : (string) $value );
				}
			}
			return $out;
		}
		return $this->inner->get_results( $sql, $output );
	}
}
$GLOBALS['wpdb'] = new TsfWpdb( $GLOBALS['wpdb'] );

function get_plugins() { return array( 'autodescription/autodescription.php' => array( 'Name' => 'The SEO Framework', 'Version' => '5.2.3' ) ); }
function get_bloginfo( $key = 'name' ) { return 'description' === $key ? 'Tag line' : 'Blog'; }
function get_post_types( $args = array() ) { return array( 'post' => 'post', 'page' => 'page', 'book' => 'book' ); }
function get_taxonomies( $args = array() ) { return array( 'category' => 'category', 'post_tag' => 'post_tag', 'genre' => 'genre' ); }
function get_taxonomy( $name ) { return (object) array( 'labels' => (object) array( 'singular_name' => ucfirst( $name ) ), 'object_type' => array( 'genre' === $name ? 'book' : 'post' ) ); }
function get_post_type_object( $name ) { return (object) array( 'name' => $name, 'has_archive' => 'book' === $name, 'labels' => (object) array( 'name' => ucfirst( $name ) . 's', 'singular_name' => ucfirst( $name ) ) ); }
function get_post_type_archive_link( $type ) { return "https://example.test/{$type}s/"; }
function get_term_link( $term ) { return 'https://example.test/category/t' . $term->term_id . '/'; }
function get_author_posts_url( $id ) { return 'https://example.test/author/u' . $id . '/'; }

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

function fixtures(): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins'] = array( 'autodescription/autodescription.php' );
	$o['show_on_front']  = 'page';
	$o['page_on_front']  = 5;
	// Only what differs from the defaults of the plugin, so that the effective defaults are tested.
	$o['autodescription-site-settings'] = array(
		'title_separator'       => 'ndash',
		'homepage_title'        => 'Welcome',
		'homepage_noindex'      => 0,
		'noindex_post_types'    => array( 'attachment' => 1, 'book' => 1 ),
		'author_noindex'        => 1,
		'paged_noindex'         => 1,
		'max_snippet_length'    => 50,
		'google_verification'   => 'g-1',
		'facebook_verification' => 'f"1',
		'knowledge_name'        => 'Acme',
		'knowledge_instagram'   => 'https://ig.example/acme',
		'twitter_site'          => '@acme',
		'robotstxt_block_ai'    => 1,
		'theme_color'           => '#fff',
		'pta'                   => array( 'book' => array( 'doctitle' => 'All books', 'description' => 'Shelf', 'redirect' => 'https://other.example/books' ) ),
	);
	Site::$posts[1] = new WP_Post( array( 'ID' => 1, 'post_title' => 'Own', 'post_name' => 'one' ) );
	Site::$posts[2] = new WP_Post( array( 'ID' => 2, 'post_title' => 'Plain', 'post_name' => 'two' ) );
	Site::$posts[3] = new WP_Post( array( 'ID' => 3, 'post_title' => 'Gone', 'post_name' => 'three' ) );
	Site::$posts[5] = new WP_Post( array( 'ID' => 5, 'post_title' => 'Front', 'post_type' => 'page', 'post_name' => 'front' ) );
	Site::$meta['post'][1] = array(
		'_genesis_title'         => 'Custom &amp; 50 % off',
		'_genesis_description'   => 'Desc #tag {{x}}',
		'_genesis_canonical_uri' => '/elsewhere/',
		'_genesis_noindex'       => '1',
		'_genesis_nofollow'      => '-1',
		'_genesis_noarchive'     => '1',
		'_twitter_title'         => 'TW',
		'_tsf_twitter_card_type' => 'summary',
		'_social_image_url'      => 'https://example.test/a.jpg',
		'_primary_term_category' => '2',
		'exclude_local_search'   => '1',
	);
	Site::$meta['post'][2] = array( '_tsf_title_no_blogname' => '1', '_genesis_noindex' => '-1' );
	Site::$meta['post'][3] = array( 'redirect' => 'https://example.test/new' );
	Site::$meta['post'][5] = array( '_genesis_title' => 'Page own', '_genesis_description' => 'Page desc' );
	Site::$meta['post'][9] = array( '_genesis_title' => 'Deleted post' );
	Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'name' => 'News' ) );
	Site::$terms[2] = new WP_Term( array( 'term_id' => 2, 'name' => 'Old' ) );
	Site::$meta['term'][1]['autodescription-term-settings'] = array( 'doctitle' => 'Term own', 'description' => 'TD', 'noindex' => 1, 'canonical' => 'https://example.test/c', 'title_no_blog_name' => 1 );
	Site::$meta['term'][2]['autodescription-term-settings'] = array( 'redirect' => '/category/news/' );
	Site::$users[1] = new WP_User( array( 'ID' => 1, 'display_name' => 'Jan' ) );
	Site::$users[2] = new WP_User( array( 'ID' => 2, 'display_name' => 'Eva' ) );
	Site::$meta['user'][1]['autodescription-user-settings'] = array( 'doctitle' => 'About Jan', 'noindex' => -1, 'og_title' => 'Jan social' );
	Site::$meta['user'][2]['autodescription-user-settings'] = 'broken';
}

function run_all( bool $dry = false ): array {
	$state = Runner::start( array( SLUG ), $dry );
	if ( is_wp_error( $state ) ) { check( 'run starts', false, $state->get_error_message() ); exit( 1 ); }
	do { $state = Runner::step(); } while ( 'running' === $state['status'] );
	return $state;
}
$row = static fn( array $state ) => $state['per_source'][ SLUG ];
$seo = static function ( string $type, int $id ): array {
	$value = get_metadata( $type, $id, '_uxstudio_seo', true );
	return is_array( $value ) ? $value : array();
};

/* ── Converter ── */
$unknown = array();
$differs = array();
$text    = 'Sleva 50 % #hashtag {{ x }} %C5%99% %title% %mystery%';
check( 'text stays as written', $text === VariableConverter::convert( $text, 'the-seo-framework', $unknown, $differs ) );
check( 'lookalikes of variables are reported', array( '%mystery%' => 1 ) === $unknown && array( '%title%' => 1 ) === $differs, json_encode( array( $unknown, $differs ) ) );

/* ── Migration ── */
fixtures();
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $row( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $row( $state )['errors'] ?? array() ) );

$source = serialize( Site::$options['autodescription-site-settings'] );
$state  = run_all();
$run    = $state['id'];
check( 'real run finishes without errors', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
check( 'output stays off', empty( $o['enabled'] ) );
check( 'separator', "\u{2013}" === ( $t['separator'] ?? '' ) );
check( 'home title with tagline', 'Welcome %page% %sep% %sitedesc%' === ( $t['home']['title'] ?? '' ) && 'Welcome' === ( $t['home']['og_title'] ?? '' ), json_encode( $t['home'] ?? null ) );
check( 'taxonomy prefix of the generated title', 'Category: %term% %page% %sep% %sitename%' === ( $t['tax']['category']['title'] ?? '' ) && 'Category: %term%' === ( $t['tax']['category']['og_title'] ?? '' ) && 'Genre: %term% %page% %sep% %sitename%' === ( $t['tax']['genre']['title'] ?? '' ), json_encode( $t['tax'] ?? null ) );
check( 'social title of content without the site name', '%title%' === ( $t['pt']['post']['og_title'] ?? '' ) );
check( 'noindex of a content type also covers its taxonomy and archive', false === ( $t['pt']['book']['robots']['index'] ?? null ) && false === ( $t['tax']['genre']['robots']['index'] ?? null ) && false === ( $t['archive']['book']['robots']['index'] ?? null ), json_encode( $t ) );
check( 'default noindex of date archives and attachments', false === ( $t['date']['robots']['index'] ?? null ) && false === ( $t['author']['robots']['index'] ?? null ) && true === ( $t['noindex_subpages'] ?? null ) );
check( 'snippet limit', 50 === ( $t['robots_default']['max_snippet'] ?? null ), json_encode( $t['robots_default'] ?? null ) );
check( 'archive of a content type', 'All books %page% %sep% %sitename%' === ( $t['archive']['book']['title'] ?? '' ) && 'Shelf' === ( $t['archive']['book']['description'] ?? '' ) );
check( 'search and 404 sentences', str_starts_with( $t['search']['title'] ?? '', 'Search Results for' ) && str_contains( $t['search']['title'], '%search_query%' ) && str_starts_with( $t['error404']['title'] ?? '', 'Page not found' ) );
check( 'verification', 'g-1' === ( $o['verification']['google'] ?? '' ) && str_contains( $o['verification']['custom'] ?? '', 'facebook-domain-verification' ) );
check( 'entity and social', 'Acme' === ( $o['entity']['name'] ?? '' ) && array( 'https://ig.example/acme' ) === ( $o['entity']['profiles'] ?? array() ) && '@acme' === ( $o['social']['twitter_site'] ?? '' ) );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'sections of parts wait', str_contains( $d['urls']['rss_after'] ?? '', '%url%' ) && in_array( 'GPTBot', $d['robots']['blocked_bots'] ?? array(), true ) && "\u{203A}" === ( $d['breadcrumbs']['separator'] ?? '' ), json_encode( $d ) );

$m = $seo( 'post', 1 );
check( 'post data', 'Custom & 50 % off %page% %sep% %sitename%' === $m['title'] && 'Desc #tag {{x}}' === $m['description'] && 'https://example.test/elsewhere/' === $m['canonical'] && 2 === $m['primary']['category'] && 'https://example.test/a.jpg' === $m['og']['image_url'], json_encode( $m ) );
check( 'social title of a custom title', 'Custom & 50 % off' === $m['og']['title'] );
check( 'robots yes, no and default', false === $m['robots']['index'] && true === $m['robots']['follow'] && true === $m['robots']['noarchive'], json_encode( $m['robots'] ) );
check( 'own X data', 'TW' === $m['x']['title'] && false === $m['x']['use_og'] && 'summary' === $m['x']['card'] );
$m = $seo( 'post', 2 );
check( 'generated title without the site name, forced index', '%title%' === $m['title'] && true === $m['robots']['index'] && ! isset( $m['robots']['follow'] ), json_encode( $m ) );
check( 'static front page takes the home page title', 'Welcome %page% %sep% %sitedesc%' === $seo( 'post', 5 )['title'] && 'Page desc' === $seo( 'post', 5 )['description'], json_encode( $seo( 'post', 5 ) ) );
check( 'deleted post skipped', array() === $seo( 'post', 9 ) );
$m = $seo( 'term', 1 );
check( 'term data', 'Term own' === $m['title'] && 'TD' === $m['description'] && false === $m['robots']['index'] && 'https://example.test/c' === $m['canonical'], json_encode( $m ) );
$m = $seo( 'user', 1 );
check( 'user data', 'About Jan %page% %sep% %sitename%' === $m['title'] && true === $m['robots']['index'] && 'Jan social' === $m['og']['title'], json_encode( $m ) );
check( 'broken user data is left out', array() === $seo( 'user', 2 ) );
check( 'source untouched', $source === serialize( Site::$options['autodescription-site-settings'] ) );

/* The printed titles are those of the old plugin. */
\UxStudio\Seo\Config::compile();
$title = static fn ( Context $c ) => ( new Resolver( $c ) )->title();
$dash  = "\u{2013}";
check( 'printed: custom title', "Custom & 50 % off $dash Blog" === $title( Context::for_post( 1 ) ), $title( Context::for_post( 1 ) ) );
check( 'printed: without the site name', 'Plain' === $title( Context::for_post( 2 ) ), $title( Context::for_post( 2 ) ) );
check( 'printed: front page', "Welcome $dash Tag line" === $title( Context::for_post( 5 ) ), $title( Context::for_post( 5 ) ) );
check( 'printed: term without the site name', 'Term own' === $title( Context::for_term( 1 ) ) );
check( 'printed: generated term title', "Category: Old $dash Blog" === $title( Context::for_term( 2 ) ), $title( Context::for_term( 2 ) ) );

$red = array_column( array_values( Site::$tables['uxstudio_redirects'] ?? array() ), null, 'source' );
check( 'redirects of post, term and archive', 3 === count( $red ) && 'https://example.test/new' === ( $red['/three/']['target'] ?? '' ) && '/category/news/' === ( $red['/category/t2/']['target'] ?? '' ) && isset( $red['/books/'] ), json_encode( $red ) );
$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && 0 === MigrationMap::count_of_run( $again['id'] ) && 3 === count( Site::$tables['uxstudio_redirects'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', $before === Site::dump_meta() && empty( Site::$tables['uxstudio_redirects'] ) );

/* ── Values of UX1 Studio stay ── */
fixtures();
Site::$meta['post'][1]['_uxstudio_seo'] = array( 'title' => 'Hand written', 'source' => 'manual' );
run_all();
check( 'own title is kept, the rest filled', 'Hand written' === $seo( 'post', 1 )['title'] && 'Desc #tag {{x}}' === $seo( 'post', 1 )['description'] );
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness', isset( $report['kept'], $report['tsf-excluded'], $report['tsf-redirects'], $report['tsf-bots'] ) && in_array( 'theme_color', $report['settings-dropped']['examples'], true ), json_encode( array_keys( $report ) ) );

/* ── Other switches ── */
fixtures();
Site::$options['autodescription-site-settings'] = array( 'title_location' => 'left', 'site_title' => 'Shop', 'title_rem_prefixes' => 1, 'social_title_rem_additions' => 0, 'auto_description' => 0, 'disabled_post_types' => array( 'post' => 1 ) );
$source = SourceRegistry::get( SLUG );
$source->forget();
$s = $source->normalized_settings();
check( 'left side, own site name, no prefixes', 'Shop %sep% %term% %page%' === $s['titles']['tax']['category']['title'] && 'Shop' === $s['entity']['site_name'] && '' === $s['titles']['pt']['page']['description'] && ! isset( $s['titles']['pt']['page']['og_title'] ) && ! isset( $s['titles']['pt']['post'] ), json_encode( $s['titles'] ) );
$rows = $source->normalized( 'posts', 0, 10 );
check( 'data of a switched off content type is left out', array() === $rows[0]['data'] );

/* ── No settings, no tables, broken settings ── */
fixtures();
unset( Site::$options['autodescription-site-settings'] );
Site::$tables = array();
$state = run_all();
check( 'missing option does not fail', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ) && ! isset( Site::$options['uxstudio_seo']['titles'] ), json_encode( $row( $state )['errors'] ?? array() ) );
fixtures();
Site::$options['autodescription-site-settings'] = 'broken';
SourceRegistry::get( SLUG )->forget();
$state = run_all();
check( 'broken option does not fail', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ) );

finish();
