<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from Yoast SEO: settings, meta, term data of one option, redirects (Premium format as read by the
 * source, NOT verified against a real install), rollback, second run, 20 000 objects. No WordPress, no database:
 *
 *   php tests/seo-migration-yoast.php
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

const SLUG = 'wordpress-seo';

function get_plugins() { return array( 'wordpress-seo/wp-seo.php' => array( 'Name' => 'Yoast SEO', 'Version' => '1.0' ) ); }

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

function fixtures( int $posts, int $terms, int $users ): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins'] = array( 'wordpress-seo/wp-seo.php' );
	$o['wpseo'] = array( 'googleverify' => 'g-1', 'ahrefsverify' => 'a"1', 'enable_xml_sitemap' => true, 'enable_index_now' => true, 'index_now_key' => '0123456789abcdef', 'remove_feed_global' => true );
	$o['wpseo_titles'] = array(
		'separator' => 'sc-ndash',
		'title-home-wpseo' => '%%sitename%% %%page%%',
		'metadesc-home-wpseo' => 'Home',
		'title-post' => '%%title%% %%sep%% %%sitename%%',
		'metadesc-post' => '',
		'noindex-post' => false,
		'schema-article-type-post' => 'BlogPosting',
		'title-page' => '%%title%%',
		'noindex-page' => true,
		'title-ptarchive-product' => '%%pt_plural%%',
		'title-tax-category' => '%%term_title%% %%sep%%',
		'title-author-wpseo' => '%%name%%',
		'title-search-wpseo' => '%%searchphrase%%',
		'company_or_person' => 'company',
		'company_name' => 'Acme',
		'breadcrumbs-enable' => true,
		'breadcrumbs-sep' => '>',
		'breadcrumbs-archiveprefix' => 'Archiv',
		'stripcategorybase' => true,
		'disable-author' => false,
		'rssafter' => 'Post on %%sitename%%',
	);
	$o['wpseo_social'] = array( 'twitter_site' => 'acme', 'facebook_site' => 'https://fb.example/acme', 'opengraph' => true, 'instagram_url' => 'https://ig.example/acme' );

	for ( $i = 1; $i <= $posts; $i++ ) {
		Site::$posts[ $i ] = new WP_Post( array( 'ID' => $i, 'post_title' => "Post $i", 'post_name' => "post-$i" ) );
		Site::$meta['post'][ $i ] = array( '_yoast_wpseo_title' => "Title $i %%sep%% %%sitename%%" );
	}
	$category = array();
	for ( $i = 1; $i <= $terms; $i++ ) {
		Site::$terms[ $i ] = new WP_Term( array( 'term_id' => $i, 'name' => "Term $i", 'taxonomy' => 'category' ) );
		$category[ $i ] = array( 'wpseo_title' => "Term $i %%sep%%", 'wpseo_desc' => "Term $i description", 'wpseo_noindex' => 'default' );
	}
	$category[ $terms + 9 ] = array( 'wpseo_title' => 'Deleted term' );
	$o['wpseo_taxonomy_meta'] = array( 'category' => $category, 'post_tag' => array( 1 => array( 'wpseo_title' => 'Wrong taxonomy' ) ) );
	for ( $i = 1; $i <= $users; $i++ ) {
		Site::$users[ $i ] = new WP_User( array( 'ID' => $i, 'display_name' => "User $i" ) );
		Site::$meta['user'][ $i ] = array( 'wpseo_title' => "Author $i" );
	}

	Site::$meta['post'][1] = array(
		'_yoast_wpseo_title' => '%%title%%',
		'_yoast_wpseo_metadesc' => 'Desc 50 % %%sitename%%',
		'_yoast_wpseo_focuskw' => 'main',
		'_yoast_wpseo_focuskeywords' => '[{"keyword":"second"}]',
		'_yoast_wpseo_meta-robots-noindex' => '1',
		'_yoast_wpseo_meta-robots-nofollow' => '1',
		'_yoast_wpseo_meta-robots-adv' => 'noarchive,nosnippet',
		'_yoast_wpseo_opengraph-title' => 'OG',
		'_yoast_wpseo_twitter-title' => 'TW',
		'_yoast_wpseo_primary_category' => '2',
		'_yoast_wpseo_is_cornerstone' => '1',
		'_yoast_wpseo_schema_page_type' => 'AboutPage',
	);
	Site::$meta['post'][2]['_yoast_wpseo_meta-robots-noindex'] = '2';
	Site::$meta['post'][3]['_yoast_wpseo_redirect'] = 'https://example.test/elsewhere';

	Site::$options['wpseo-premium-redirects-base'] = array(
		array( 'origin' => 'old', 'url' => 'new', 'type' => 301, 'format' => 'plain' ),
		array( 'origin' => '^news/(.*)', 'url' => '/blog/$1', 'type' => 302, 'format' => 'regex' ),
		array( 'origin' => 'gone', 'url' => '', 'type' => 410, 'format' => 'plain' ),
	);
}

function run_all( bool $dry = false, array $options = array() ): array {
	$state = Runner::start( array( SLUG ), $dry, $options ? array( SLUG => $options ) : array() );
	if ( is_wp_error( $state ) ) { check( 'run starts', false, $state->get_error_message() ); exit( 1 ); }
	do { $state = Runner::step(); } while ( 'running' === $state['status'] );
	return $state;
}
$row = static fn( array $state ) => $state['per_source'][ SLUG ];
$seo = static function ( string $type, int $id ): array {
	$value = get_metadata( $type, $id, '_uxstudio_seo', true );
	return is_array( $value ) ? $value : array();
};

fixtures( 40, 10, 3 );
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $row( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $row( $state )['errors'] ?? array() ) );

$source = serialize( array_intersect_key( Site::$options, array_flip( array( 'wpseo', 'wpseo_titles', 'wpseo_social', 'wpseo_taxonomy_meta', 'wpseo-premium-redirects-base' ) ) ) );
$state  = run_all();
$run    = $state['id'];
check( 'real run finishes without errors', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
check( 'output stays off', empty( $o['enabled'] ) );
check( 'separator token', "\u{2013}" === ( $t['separator'] ?? '' ), json_encode( $t['separator'] ?? null ) );
check( 'templates converted', '%title% %sep% %sitename%' === ( $t['pt']['post']['title'] ?? '%title% %sep% %sitename%' ) && 'BlogPosting' === ( $t['pt']['post']['schema'] ?? '' ) && false === ( $t['pt']['page']['robots']['index'] ?? null ) && '%term% %sep%' === ( $t['tax']['category']['title'] ?? '' ) && '%search_query%' === ( $t['search']['title'] ?? '' ), json_encode( $t ) );
check( 'verification incl. custom tag', 'g-1' === ( $o['verification']['google'] ?? '' ) && str_contains( $o['verification']['custom'] ?? '', 'ahrefs-site-verification' ), json_encode( $o['verification'] ?? null ) );
check( 'entity and social', 'Acme' === ( $o['entity']['name'] ?? '' ) && array( 'https://ig.example/acme' ) === ( $o['entity']['profiles'] ?? array() ) && 'acme' === ( $o['social']['twitter_site'] ?? '' ) );
check( 'IndexNow key', '0123456789abcdef' === get_option( 'uxstudio_indexnow_key' ) );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'sections of missing parts wait', '>' === ( $d['breadcrumbs']['separator'] ?? '' ) && 'Archiv %s' === ( $d['breadcrumbs']['prefix_archive'] ?? '' ) && str_contains( $d['urls']['rss_after'] ?? '', '%sitename%' ), json_encode( $d ) );

$m = $seo( 'post', 1 );
check( 'post data', '%title%' === $m['title'] && 'Desc 50 % %sitename%' === $m['description'] && array( 'main', 'second' ) === $m['keywords'] && false === $m['robots']['index'] && false === $m['robots']['follow'] && true === $m['robots']['noarchive'] && true === $m['robots']['nosnippet'] && 2 === $m['primary']['category'] && true === $m['pillar'] && 'AboutPage' === $m['schema'][0]['type'], json_encode( $m ) );
check( 'own X data switches the reuse of Open Graph off', 'OG' === $m['og']['title'] && 'TW' === $m['x']['title'] && false === $m['x']['use_og'] );
check( 'noindex 2 = forced index', true === ( $seo( 'post', 2 )['robots']['index'] ?? null ), json_encode( $seo( 'post', 2 ) ) );
check( 'term data from the one option', 'Term 4 %sep%' === $seo( 'term', 4 )['title'] && 'Term 4 description' === $seo( 'term', 4 )['description'] );
check( 'entry of another taxonomy does not win', 'Term 1 %sep%' === $seo( 'term', 1 )['title'], json_encode( $seo( 'term', 1 ) ) );
check( 'stale term id is skipped', array() === $seo( 'term', 19 ) );
check( 'user data', 'Author 3' === $seo( 'user', 3 )['title'] );
check( 'source options untouched', $source === serialize( array_intersect_key( Site::$options, array_flip( array( 'wpseo', 'wpseo_titles', 'wpseo_social', 'wpseo_taxonomy_meta', 'wpseo-premium-redirects-base' ) ) ) ) );

$red = array_values( Site::$tables['uxstudio_redirects'] ?? array() );
$by  = array_column( $red, null, 'source' );
check( 'redirects: plain, regex, gone and the old per post one', 4 === count( $red ) && '/new' === ( $by['/old']['target'] ?? '' ) && isset( $by['^/news/(.*)'] ) && 410 === ( $by['/gone']['code'] ?? 0 ) && 'https://example.test/elsewhere' === ( $by['/post-3/']['target'] ?? '' ), json_encode( $red ) );

$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && 0 === MigrationMap::count_of_run( $again['id'] ) && 4 === count( Site::$tables['uxstudio_redirects'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', array() === $seo( 'post', 1 ) && array() === $seo( 'term', 4 ) && array() === $seo( 'user', 3 ) && empty( Site::$tables['uxstudio_redirects'] ) );

$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness: premium redirects flagged as unverified', isset( $report['premium-redirects'] ) && str_contains( $report['premium-redirects']['detail'], 'not verified' ) );
check( 'readiness: settings without a counterpart', array( 'remove_feed_global' ) === ( $report['unmapped']['examples'] ?? null ) );
check( 'readiness: deleted terms', 1 === ( $report['stale-terms']['count'] ?? 0 ), json_encode( $report['stale-terms'] ?? null ) );
function current_theme_supports( $feature ) { return in_array( $feature, $GLOBALS['uxs_supports'] ?? array(), true ); }
Site::$options['wpseo_titles']['breadcrumbs-prefix'] = 'You are here';
Site::$options['wpseo_titles']['post_types-post-maintax'] = 'category';
Site::$options['wpseo_titles']['post_types-page-maintax'] = 0;
Site::$options['wpseo_titles']['breadcrumbs-enable'] = false;
SourceRegistry::get( SLUG )->forget();
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness: dropped Yoast settings', array( 'breadcrumbs-prefix' ) === ( $report['settings-dropped']['examples'] ?? null ), json_encode( $report['settings-dropped'] ?? null ) );
$source   = SourceRegistry::get( SLUG );
$sections = new ReflectionMethod( $source, 'build_sections' );
$sections->setAccessible( true );
$parts = new ReflectionMethod( $source, 'parts' );
$parts->setAccessible( true );
$titles = $sections->invoke( $source )['titles'];
check( 'primary taxonomy of the breadcrumbs moves', 'category' === ( $titles['pt']['post']['primary_taxonomy'] ?? '' ) && ! isset( $titles['pt']['page']['primary_taxonomy'] ), json_encode( $titles['pt'] ) );
check( 'breadcrumbs off without theme support', false === $parts->invoke( $source )['breadcrumbs'] );
$GLOBALS['uxs_supports'] = array( 'yoast-seo-breadcrumbs' );
check( 'a theme with support keeps them', true === $parts->invoke( $source )['breadcrumbs'] );
$GLOBALS['uxs_supports'] = array();

/* ── Social templates: the free plugin never prints them ── */
$social = static function ( bool $premium ): array {
	fixtures( 2, 1, 1 );
	if ( ! $premium ) {
		unset( Site::$options['wpseo-premium-redirects-base'] );
	}
	Site::$options['wpseo_titles']['social-title-post'] = '%%title%%';
	Site::$options['wpseo_titles']['social-title-tax-category'] = '%%term_title%% Archivy';
	Site::$options['wpseo_titles']['social-title-page'] = '%%title%% on sale';
	run_all();
	$o = (array) get_option( 'uxstudio_seo', array() );
	return array( $o['titles']['pt']['post']['og_title'] ?? '', $o['titles']['tax']['category']['og_title'] ?? '', $o['titles']['pt']['page']['og_title'] ?? '' );
};
$free = $social( false );
check( 'free: social templates are not imported, whatever their language', '' === $free[0] && '' === $free[1] && '' === $free[2], json_encode( $free ) );
$paid = $social( true );
check( 'premium: social templates are imported', '%title%' === $paid[0] && '' !== $paid[1] && '%title% on sale' === $paid[2], json_encode( $paid ) );

/* ── 20 000 objects with an interruption ── */
fixtures( 14000, 4000, 2000 );
$state = Runner::start( array( SLUG ), false );
$run   = $state['id'];
for ( $i = 0; $i < 4; $i++ ) { $state = Runner::step(); }
$before       = get_option( Runner::OPTION );
Site::$die_at = 'post:' . ( (int) $before['per_source'][ SLUG ]['cursor']['after'] + 100 );
Runner::step();
Site::$die_at = '';
Site::$options[ Runner::OPTION ] = $before;
do { $state = Runner::step(); } while ( 'running' === $state['status'] );
$written = static fn( string $type ) => count( array_filter( Site::$meta[ $type ], static fn( $k ) => isset( $k['_uxstudio_seo'] ) ) );
check( 'large run resumes and finishes', 'done' === $row( $state )['status'] && 14000 === $written( 'post' ) && 4000 === $written( 'term' ) && 2000 === $written( 'user' ), $written( 'post' ) . '/' . $written( 'term' ) . '/' . $written( 'user' ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'large run rolled back', 0 === $written( 'post' ) && 0 === $written( 'term' ) && 0 === $written( 'user' ), $written( 'post' ) . '/' . $written( 'term' ) . '/' . $written( 'user' ) );

/* ── A second run over existing values: hand written flag and both rollbacks ── */
fixtures( 2, 1, 1 );
$original = array( 'title' => 'Hand written', 'source' => 'manual' );
Site::$meta['post'][2] = array( '_yoast_wpseo_metadesc' => 'From Yoast', '_uxstudio_seo' => $original );
$a = run_all();
check( 'added description keeps the manual title protected', 'manual' === $seo( 'post', 2 )['source'] && 'From Yoast' === $seo( 'post', 2 )['description'] && 'Hand written' === $seo( 'post', 2 )['title'], json_encode( $seo( 'post', 2 ) ) );
$after_a = $seo( 'post', 2 );
Site::$meta['post'][2]['_yoast_wpseo_focuskw'] = 'added later';
$b = run_all();
$restores = static fn( string $run ) => count( array_filter( MigrationMap::rows_of_run( $run ), static fn( $r ) => 'seorestore' === $r['target_type'] ) );
check( 'each run keeps its own restore row', 1 === $restores( $a['id'] ) && 1 === $restores( $b['id'] ), $restores( $a['id'] ) . '/' . $restores( $b['id'] ) );
Revert::rows( MigrationMap::rows_of_run( $b['id'] ) );
check( 'undoing the second run goes back to the first', $after_a == $seo( 'post', 2 ), json_encode( $seo( 'post', 2 ) ) );
Revert::rows( MigrationMap::rows_of_run( $a['id'] ) );
check( 'undoing the first run goes back to the original', $original == $seo( 'post', 2 ), json_encode( $seo( 'post', 2 ) ) );

finish();
