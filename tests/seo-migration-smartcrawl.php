<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from SmartCrawl: variables, settings with built-in defaults, meta, term data of one option, redirects of
 * its table and of post meta, stand-ins, second run, rollback. No WordPress, no database:
 *
 *   php tests/seo-migration-smartcrawl.php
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
use UxStudio\Core\Migration\Sources\SmartcrawlSource;
use UxStudio\Seo\Compat\Usage;
use UxStudio\Seo\Compat\VariableConverter;
use UxStudio\Seo\Compat\Foreign\Smartcrawl;

const SLUG = 'smartcrawl-seo';

/** The queries of this source that the fake database does not know. */
final class SmartcrawlWpdb {
	public function __construct( private FakeWpdb $db ) {}
	public function __get( $name ) { return $this->db->$name; }
	public function __set( $name, $value ) { $this->db->$name = $value; }
	public function __call( $name, $args ) { return $this->db->$name( ...$args ); }
	private function ids(): array {
		$ids = array();
		foreach ( Site::$meta['post'] as $id => $keys ) {
			foreach ( array_keys( $keys ) as $key ) {
				if ( str_starts_with( $key, '_wds_' ) || str_starts_with( $key, 'wds_primary_' ) ) { $ids[] = $id; break; }
			}
		}
		sort( $ids );
		return $ids;
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'COUNT(DISTINCT post_id)' ) && str_contains( $sql, ' OR meta_key LIKE ' ) ) { return count( $this->ids() ); }
		return $this->db->get_var( $sql );
	}
	public function get_col( $sql ) {
		if ( preg_match( '/SELECT DISTINCT post_id FROM wp_postmeta WHERE \(.* AND post_id > (\d+) ORDER BY post_id LIMIT (\d+)/', $sql, $m ) ) {
			return array_slice( array_values( array_filter( $this->ids(), static fn( $id ) => $id > (int) $m[1] ) ), 0, (int) $m[2] );
		}
		return $this->db->get_col( $sql );
	}
	public function get_results( $sql, $output = null ) {
		if ( preg_match( '/AS object_id, meta_key, meta_value FROM wp_postmeta WHERE post_id IN \(([\d,]+)\) AND \(/', $sql, $m ) ) {
			$out = array();
			foreach ( explode( ',', $m[1] ) as $id ) {
				foreach ( Site::$meta['post'][ (int) $id ] ?? array() as $k => $v ) {
					if ( str_starts_with( $k, '_wds_' ) || str_starts_with( $k, 'wds_primary_' ) ) { $out[] = array( 'object_id' => $id, 'meta_key' => $k, 'meta_value' => is_array( $v ) ? serialize( $v ) : (string) $v ); }
				}
			}
			return $out;
		}
		return $this->db->get_results( $sql, $output );
	}
}
$GLOBALS['wpdb'] = new SmartcrawlWpdb( $GLOBALS['wpdb'] );

function get_plugins() { return array( 'smartcrawl-seo/wpmu-dev-seo.php' => array( 'Name' => 'SmartCrawl', 'Version' => '3.17.3' ) ); }
function get_post_types( $args = array() ) { return isset( $args['has_archive'] ) ? array( 'product' => 'product' ) : array( 'post' => 'post', 'page' => 'page', 'product' => 'product' ); }
function get_taxonomies( $args = array() ) { return array( 'category' => 'category', 'post_tag' => 'post_tag', 'post_format' => 'post_format' ); }
function taxonomy_exists( $name ) { return in_array( $name, array( 'category', 'post_tag', 'genre' ), true ); }
function post_type_exists( $name ) { return in_array( $name, array( 'post', 'page', 'product' ), true ); }
function wp_get_attachment_url( $id ) { return 5 === (int) $id ? 'https://example.test/uploads/og.jpg' : false; }
function attachment_url_to_postid( $url ) { return str_ends_with( $url, 'og.jpg' ) ? 5 : 0; }
function get_bloginfo( $what = 'name' ) { return 'Test site'; }
function shortcode_exists( $code ) { return isset( Site::$shortcodes[ $code ] ); }
function add_shortcode( $code, $callback ) { Site::$shortcodes[ $code ] = $callback; }

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

/* ── Variables ── */
$unknown = array();
$differs = array();
$convert = static function ( string $text ) use ( &$unknown, &$differs ): string {
	return VariableConverter::convert( $text, 'smartcrawl', $unknown, $differs );
};
check( 'plain variables', '%title% %sep% %sitename% %search_query% %term%' === $convert( '%%title%% %%sep%% %%sitename%% %%searchphrase%% %%term_title%%' ) );
check( 'fields and taxonomies keep their case', '%customfield(My_Field)% %customterm(Genre)% %customterm_desc(genre)%' === $convert( '%%cf_My_Field%% %%ct_Genre%% %%ct_desc_genre%%' ) );
check( 'percent signs, hashtags and braces stay', 'Sale 50 % off #tag {{x}} 100 %% sure %C5%99' === $convert( 'Sale 50 % off #tag {{x}} 100 %% sure %C5%99' ) && array() === $unknown );
check( 'unknown token is kept and counted', 'A %%bp_group_name%%' === $convert( 'A %%bp_group_name%%' ) && 1 === ( $unknown['%%bp_group_name%%'] ?? 0 ) );
$differs = array();
check( 'differing ones are counted', '%page% %category% %modified(Y-m-d H:i:s)%' === $convert( '%%spell_page%% %%category%% %%modified%%' ) && isset( $differs['%%category%%'], $differs['%%spell_page%%'] ) );

/* ── Regular expressions ── */
$home = 'https://example.test/blog';
check( 'regex with the home address', array( '^/news/(.*)$', true ) === SmartcrawlSource::path_regex( 'https://example.test/blog/news/(.*)', $home ), json_encode( SmartcrawlSource::path_regex( 'https://example.test/blog/news/(.*)', $home ) ) );
check( 'regex with an escaped and optional scheme', array( '^/news$', true ) === SmartcrawlSource::path_regex( '^https?://(?:x)', $home ) || array( '^\/news$', true ) === SmartcrawlSource::path_regex( '^https?:\/\/example\.test\/blog\/news$', $home ), json_encode( SmartcrawlSource::path_regex( '^https?:\/\/example\.test\/blog\/news$', $home ) ) );
check( 'regex with a leading wildcard', array( '^.*/old$', true ) === SmartcrawlSource::path_regex( '.*/old', $home ) );
check( 'regex that never matched', false === SmartcrawlSource::path_regex( '/old/(.*)', $home )[1] && false === SmartcrawlSource::path_regex( 'https://other.test/a', $home )[1] );

function fixtures(): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins'] = array( 'smartcrawl-seo/wpmu-dev-seo.php' );
	$o['wds_settings_options'] = array( 'onpage' => 1, 'social' => 1, 'sitemap' => 1 );
	$o['wds_onpage_options'] = array(
		'preset-separator' => 'dash-l',
		'separator' => '',
		'title-home' => '%%sitename%%',
		'title-post' => '%%title%% %%sep%% %%sitename%%',
		'title-page' => '',
		'title-category' => '%%category%% archive',
		'meta_robots-noindex-page' => true,
		'meta_robots-nofollow-post_tag' => true,
		'meta_robots-noindex-product' => true,
		'meta_robots-product-subsequent_pages' => true,
		'og-active-post' => true,
		'og-title-post' => 'OG %%title%%',
		'og-images-post' => array( 5 ),
		'og-active-page' => false,
		'twitter-active-post' => true,
		'twitter-title-post' => 'X %%title%%',
		'enable-author-archive' => false,
		'enable-date-archive' => true,
	);
	$o['wds_social_options'] = array( 'og-enable' => true, 'twitter-card-enable' => true, 'twitter-card-type' => 'summary', 'twitter_username' => '@acme', 'schema_type' => 'Organization', 'organization_name' => 'Acme', 'organization_logo' => 'https://example.test/uploads/og.jpg', 'sitename' => 'Test site', 'instagram_url' => 'https://ig.example/acme', 'pinterest-verify' => '<meta name="p:domain_verify" content="pin1" />' );
	$o['wds_sitemap_options'] = array( 'verification-google-meta' => '<meta name="google-site-verification" content="g1" />', 'additional-metas' => array( '<meta name="x-a" content="b" />' ), 'post_types-page-not_in_sitemap' => true, 'taxonomies-post_tag-not_in_sitemap' => true, 'items-per-sitemap' => 500 );
	$o['wds-sitemap-ignore_post_ids'] = array( 7, 8 );
	$o['wds-advanced'] = array(
		'active' => true,
		'breadcrumbs' => array( 'active' => true, 'separator' => 'less-than', 'labels' => array( 'search' => 'Found %%searchphrase%%' ) ),
		'redirects' => array( 'active' => true, 'attachments' => true ),
		'robots' => array( 'active' => true, 'custom_directives' => "User-agent: *\nDisallow: /x", 'sitemap_directive_disabled' => false ),
	);
	$o['wds_taxonomy_meta'] = array(
		'category' => array(
			1 => array( 'wds_title' => 'Cat %%sep%%', 'wds_desc' => 'Cat desc', 'wds_noindex' => true, 'wds_canonical' => 'https://example.test/c/', 'opengraph' => array( 'title' => 'Cat OG', 'disabled' => false ) ),
			9 => array( 'wds_title' => 'Deleted' ),
		),
		'post_tag' => array( 2 => array( 'wds_override_nofollow' => true ), 1 => array( 'wds_title' => 'Wrong taxonomy' ) ),
	);
	Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'taxonomy' => 'category', 'name' => 'One' ) );
	Site::$terms[2] = new WP_Term( array( 'term_id' => 2, 'taxonomy' => 'post_tag', 'name' => 'Two' ) );
	foreach ( array( 1 => 'post', 2 => 'page', 3 => 'post', 4 => 'post' ) as $id => $type ) {
		Site::$posts[ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_name' => "post-$id" ) );
	}
	Site::$meta['post'][1] = array(
		'_wds_title' => '%%title%%',
		'_wds_metadesc' => 'Desc 50 % %%sitename%%',
		'_wds_canonical' => 'https://example.test/canon/',
		'_wds_focus-keywords' => 'main, second',
		'_wds_meta-robots-noindex' => '1',
		'_wds_meta-robots-index' => '1',
		'_wds_meta-robots-nofollow' => '1',
		'_wds_meta-robots-adv' => 'noarchive,nosnippet',
		'_wds_opengraph' => array( 'title' => 'OG', 'images' => array( '5' ) ),
		'_wds_twitter' => array( 'title' => 'TW' ),
		'wds_primary_category' => '1',
	);
	// A page is hidden by its template: only the "index" box counts.
	Site::$meta['post'][2] = array( '_wds_meta-robots-index' => '1', '_wds_meta-robots-noindex' => '1' );
	Site::$meta['post'][3] = array( '_wds_redirect' => 'https://example.test/elsewhere' );
	Site::$meta['post'][4] = array( 'wds_primary_category' => '1' );

	Site::$tables['smartcrawl_redirects'] = array(
		1 => array( 'id' => 1, 'source' => '/old', 'path' => '/old', 'destination' => '"\/new"', 'type' => 301, 'options' => '', 'rules' => '[]' ),
		2 => array( 'id' => 2, 'source' => 'https://example.test/news/(.*)', 'path' => 'regex', 'destination' => '"\/blog\/$1"', 'type' => 302, 'options' => 'regex', 'rules' => '' ),
		3 => array( 'id' => 3, 'source' => '/gone', 'path' => '/gone', 'destination' => '', 'type' => 410, 'options' => '', 'rules' => '' ),
		4 => array( 'id' => 4, 'source' => 'https://example.test/to-post', 'path' => '/to-post', 'destination' => '{"id":1,"type":"post"}', 'type' => 301, 'options' => '', 'rules' => '{"x":1}' ),
		5 => array( 'id' => 5, 'source' => 'never/(.*)', 'path' => 'regex', 'destination' => '"\/n"', 'type' => 301, 'options' => 'regex', 'rules' => '' ),
	);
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
$options = static fn() => serialize( array_filter( Site::$options, static fn( $k ) => str_starts_with( $k, 'wds' ), ARRAY_FILTER_USE_KEY ) );

fixtures();
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $row( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $row( $state )['errors'] ?? array() ) );

$source = $options();
$state  = run_all();
$run    = $state['id'];
check( 'real run finishes without errors', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'output stays off', empty( $o['enabled'] ) );
check( 'separator preset', "\u{2014}" === ( $t['separator'] ?? '' ), json_encode( $t['separator'] ?? null ) );
check( 'built-in title of an empty template', '%title% %sep% %sitename%' === ( $t['pt']['page']['title'] ?? '' ) && false === ( $t['pt']['page']['robots']['index'] ?? null ), json_encode( $t['pt']['page'] ?? null ) );
check( 'category template names the term', '%term% archive' === ( $t['tax']['category']['title'] ?? '' ), json_encode( $t['tax']['category'] ?? null ) );
check( 'tag defaults and nofollow', str_starts_with( $t['tax']['post_tag']['title'] ?? '%term%', '%term%' ) && false === ( $t['tax']['post_tag']['robots']['follow'] ?? null ), json_encode( $t['tax'] ?? null ) );
check( 'rule of further pages only is not applied', ! isset( $t['pt']['product']['robots'] ), json_encode( $t['pt']['product'] ?? null ) );
check( 'social template only where active', 'OG %title%' === ( $t['pt']['post']['og_title'] ?? '' ) && 5 === ( $t['pt']['post']['og_image'] ?? 0 ) && ! isset( $t['pt']['page']['og_title'] ) );
check( 'archive switched off, no format taxonomy', false === ( $t['author']['robots']['index'] ?? null ) && ! isset( $t['date']['robots'] ) && ! isset( $t['tax']['post_format'] ) && false === ( $t['noindex_empty_terms'] ?? null ) );
check( 'social', 'acme' === ( $o['social']['twitter_site'] ?? '' ) && 'summary' === ( $o['social']['twitter_card'] ?? '' ), json_encode( $o['social'] ?? null ) );
check( 'verification', 'g1' === ( $o['verification']['google'] ?? '' ) && 'pin1' === ( $o['verification']['pinterest'] ?? '' ) && str_contains( $o['verification']['custom'] ?? '', 'x-a' ), json_encode( $o['verification'] ?? null ) );
check( 'entity', 'Acme' === ( $o['entity']['name'] ?? '' ) && 5 === ( $o['entity']['logo_id'] ?? 0 ) && array( 'https://ig.example/acme' ) === ( $o['entity']['profiles'] ?? array() ) && ! isset( $o['entity']['site_name'] ), json_encode( $o['entity'] ?? null ) );
$all = array_replace_recursive( $o, $d );
check( 'sitemap', 500 === ( $all['sitemap']['per_page'] ?? 0 ) && array( 'page' ) === ( $all['sitemap']['excluded_types'] ?? null ) && array( 'post_tag' ) === ( $all['sitemap']['excluded_taxonomies'] ?? null ) && '7,8' === ( $all['sitemap']['exclude_posts'] ?? '' ) && false === ( $all['sitemap']['images'] ?? null ), json_encode( $all['sitemap'] ?? null ) );
check( 'breadcrumbs', '‹' === ( $all['breadcrumbs']['separator'] ?? '' ) && 'Found %s' === ( $all['breadcrumbs']['prefix_search'] ?? '' ) && 'Archive for %s' === ( $all['breadcrumbs']['prefix_archive'] ?? '' ), json_encode( $all['breadcrumbs'] ?? null ) );
check( 'robots.txt', str_contains( $all['robots']['content'] ?? '', 'Disallow: /x' ), json_encode( $all['robots'] ?? null ) );

$m = $seo( 'post', 1 );
check( 'post data', '%title%' === $m['title'] && 'Desc 50 % %sitename%' === $m['description'] && 'https://example.test/canon/' === $m['canonical'] && array( 'main', 'second' ) === $m['keywords'] && false === $m['robots']['index'] && false === $m['robots']['follow'] && true === $m['robots']['noarchive'] && true === $m['robots']['nosnippet'] && 1 === $m['primary']['category'], json_encode( $m ) );
check( 'social data of a post', 'OG' === $m['og']['title'] && 5 === $m['og']['image_id'] && 'TW' === $m['x']['title'] && false === $m['x']['use_og'], json_encode( $m ) );
check( 'forced index against the template', true === ( $seo( 'post', 2 )['robots']['index'] ?? null ), json_encode( $seo( 'post', 2 ) ) );
check( 'post with a primary category only', 1 === ( $seo( 'post', 4 )['primary']['category'] ?? 0 ) );
$term = $seo( 'term', 1 );
check( 'term data from the one option', 'Cat %sep%' === ( $term['title'] ?? '' ) && 'Cat desc' === $term['description'] && false === $term['robots']['index'] && 'Cat OG' === $term['og']['title'], json_encode( $term ) );
check( 'term overrides the nofollow of its taxonomy', array( 'follow' => true ) === ( $seo( 'term', 2 )['robots'] ?? null ), json_encode( $seo( 'term', 2 ) ) );
check( 'deleted term is skipped', array() === $seo( 'term', 9 ) );
check( 'source data untouched', $source === $options() );

$by = array_column( array_values( Site::$tables['uxstudio_redirects'] ?? array() ), null, 'source' );
check( 'redirects', '/new' === ( $by['/old']['target'] ?? '' ) && isset( $by['^/news/(.*)$'] ) && 410 === ( $by['/gone']['code'] ?? 0 ) && 'https://example.test/post-1/' === ( $by['/to-post']['target'] ?? '' ) && 'https://example.test/elsewhere' === ( $by['/post-3/']['target'] ?? '' ), json_encode( $by ) );
$rows = array();
foreach ( SourceRegistry::get( SLUG )->normalized_redirects( 0, 50 ) as $item ) {
	foreach ( $item['rows'] as $r ) { $rows[ $r['sources'][0] ] = $r['enabled']; }
}
check( 'a regex that never matched comes switched off', false === ( $rows['^never/(.*)$'] ?? null ) && true === $rows['/old'], json_encode( $rows ) );
check( 'redirect pages continue into post meta', 2 === count( SourceRegistry::get( SLUG )->normalized_redirects( 4, 50 ) ) );

$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$saved = serialize( get_option( 'uxstudio_seo' ) );
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && $saved === serialize( get_option( 'uxstudio_seo' ) ) && 0 === MigrationMap::count_of_run( $again['id'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', array() === $seo( 'post', 1 ) && array() === $seo( 'term', 1 ) && empty( Site::$tables['uxstudio_redirects'] ) );

$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness findings', isset( $report['redirect-rules'], $report['redirect-regex'], $report['attachments'], $report['subsequent-pages'], $report['twitter-templates'], $report['og-off'], $report['stale-terms'] ), json_encode( array_keys( $report ) ) );

/* ── Existing values of UX1 Studio stay ── */
fixtures();
$own = array( 'title' => 'Mine', 'source' => 'manual' );
Site::$meta['post'][1]['_uxstudio_seo'] = $own;
$state = run_all();
check( 'own title is kept, the rest filled', 'Mine' === $seo( 'post', 1 )['title'] && 'https://example.test/canon/' === $seo( 'post', 1 )['canonical'] );
Revert::rows( MigrationMap::rows_of_run( $state['id'] ) );
check( 'rollback gives the own value back', $own == $seo( 'post', 1 ) );

/* ── Missing and broken data ── */
Site::reset();
Site::$options['active_plugins'] = array( 'smartcrawl-seo/wpmu-dev-seo.php' );
$state = run_all();
check( 'no data at all', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state ) ) );
fixtures();
unset( Site::$tables['smartcrawl_redirects'] );
Site::$options['wds_onpage_options']   = 'broken';
Site::$options['wds_taxonomy_meta']    = array( 'category' => 'x' );
Site::$options['wds-advanced']         = false;
Site::$options['wds-redirections']     = array( '/from' => '/to' );
Site::$meta['post'][1]['_wds_opengraph'] = 'garbage';
Site::$meta['post'][1]['_wds_meta-robots-adv'] = array( 'x' );
$state = run_all();
check( 'broken data and no table', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$by = array_column( array_values( Site::$tables['uxstudio_redirects'] ?? array() ), null, 'source' );
check( 'redirects of old versions', '/to' === ( $by['/from']['target'] ?? '' ), json_encode( $by ) );

/* ── Stand-ins ── */
Smartcrawl::register();
check( 'shortcodes and functions', shortcode_exists( 'smartcrawl_breadcrumbs' ) && shortcode_exists( 'smartcrawl_breadcrumb' ) && function_exists( 'smartcrawl_breadcrumbs' ) && function_exists( 'smartcrawl_breadcrumb' ) );
$dir = sys_get_temp_dir() . '/uxs-wds-' . getmypid();
mkdir( $dir );
file_put_contents( $dir . '/functions.php', "<?php add_filter( 'smartcrawl_robots', 'x' ); smartcrawl_breadcrumbs(); smartcrawl_get_value( 'title' );" );
$scan = Usage::scan( 'smartcrawl', array( $dir ) );
unlink( $dir . '/functions.php' );
rmdir( $dir );
check( 'usage scan', array( 'smartcrawl_robots', 'smartcrawl_get_value' ) === array_keys( $scan['unsupported'] ), json_encode( $scan ) );

finish();
