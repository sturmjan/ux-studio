<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from Rank Math: settings, meta, schema, redirects, 404 log, conflicts, interruption, rollback, second run,
 * readiness and switching, over 20 000 synthetic objects. No WordPress, no database:
 *
 *   php tests/seo-migration-rankmath.php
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
use UxStudio\Core\Migration\Sources\RankMathSource;
use UxStudio\Core\Migration\Staging;

const SLUG = 'seo-by-rank-math';

function get_plugins() { return array( 'seo-by-rank-math/rank-math.php' => array( 'Name' => 'Rank Math SEO', 'Version' => '1.0' ) ); }

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

function fixtures( int $posts, int $terms, int $users ): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins'] = array( 'seo-by-rank-math/rank-math.php' );
	$o['rank_math_modules'] = array( 'sitemap', 'rich-snippet', 'redirections', 'instant-indexing', '404-monitor', 'link-counter' );
	$o['rank-math-options-titles'] = array(
		'title_separator' => '|',
		'capitalize_titles' => 'off',
		'robots_global' => array( 'index', 'noarchive' ),
		'advanced_robots_global' => array( 'max-snippet' => '-1', 'max-image-preview' => 'large' ),
		'noindex_search' => 'on',
		'pt_post_title' => '%title% %sep% %sitename%',
		'pt_post_description' => 'Sleva 50 % %excerpt%',
		'pt_post_custom_robots' => 'on',
		'pt_post_robots' => array( 'noindex' ),
		'pt_post_default_rich_snippet' => 'article',
		'pt_post_default_article_type' => 'BlogPosting',
		'pt_page_title' => '%title% %post_author%',
		'pt_page_custom_robots' => 'off',
		'pt_page_robots' => array( 'noindex' ),
		'tax_category_title' => '%term% %sep% %sitename%',
		'homepage_title' => '%sitename% %page%',
		'homepage_description' => '',
		'knowledgegraph_type' => 'company',
		'knowledgegraph_name' => 'Acme s.r.o.',
		'phone' => '+420 123 456 789',
		'social_url_twitter' => 'https://x.example/acme',
		'twitter_card_type' => 'summary_large_image',
		'disable_author_archives' => 'on',
	);
	$o['rank-math-options-general'] = array(
		'google_verify' => 'abc123', 'breadcrumbs' => 'on', 'breadcrumbs_separator' => '/', 'nofollow_external_links' => 'on', 'new_window_external_links' => 'off', 'nofollow_exclude_domains' => "a.example\nb.example", 'add_img_alt' => 'on', 'img_alt_format' => '%title% %filename%', 'add_img_title' => 'on', 'img_title_format' => '%filename%',
		'robots_txt_content' => "User-agent: *\nDisallow: /x", 'rss_after_content' => 'Source',
	);
	$o['rank-math-options-sitemap'] = array( 'items_per_page' => 200, 'pt_post_sitemap' => 'on', 'pt_page_sitemap' => 'off' );
	$o['rank-math-options-instant-indexing'] = array( 'indexnow_api_key' => 'abcdef0123456789abcdef0123456789', 'bing_post_types' => array( 'post' ) );

	for ( $i = 1; $i <= $posts; $i++ ) {
		Site::$posts[ $i ] = new WP_Post( array( 'ID' => $i, 'post_title' => "Post $i", 'post_name' => "post-$i" ) );
		Site::$meta['post'][ $i ] = array( 'rank_math_title' => "Title $i %sep% %sitename%" );
	}
	for ( $i = 1; $i <= $terms; $i++ ) {
		Site::$terms[ $i ] = new WP_Term( array( 'term_id' => $i, 'name' => "Term $i", 'taxonomy' => 'category' ) );
		Site::$meta['term'][ $i ] = array( 'rank_math_description' => "Term $i description" );
	}
	for ( $i = 1; $i <= $users; $i++ ) {
		Site::$users[ $i ] = new WP_User( array( 'ID' => $i, 'display_name' => "User $i" ) );
		Site::$meta['user'][ $i ] = array( 'rank_math_title' => "Author $i" );
	}

	// One post with everything.
	Site::$meta['post'][1] = array(
		'rank_math_title' => '%title% %sep% %sitename%',
		'rank_math_description' => 'Desc with %post_author% and 50 %',
		'rank_math_focus_keyword' => 'one, two',
		'rank_math_robots' => array( 'noindex', 'nofollow' ),
		'rank_math_advanced_robots' => array( 'max-snippet' => 120 ),
		'rank_math_canonical_url' => 'https://example.test/canonical/',
		'rank_math_facebook_title' => 'FB title',
		'rank_math_twitter_use_facebook' => 'off',
		'rank_math_twitter_title' => 'X title',
		'rank_math_primary_category' => '3',
		'rank_math_pillar_content' => 'on',
		'rank_math_seo_score' => '82',
		'rank_math_schema_BlogPosting' => array( '@type' => 'BlogPosting', 'headline' => '%title%', 'metadata' => array( 'shortcode' => 's-abc', 'isPrimary' => '1', 'type' => 'template' ) ),
	);
	// Hostile serialized data must not become an object.
	Site::$meta['post'][2]['rank_math_advanced_robots'] = 'O:8:"stdClass":1:{s:1:"a";i:1;}';
	// Own value that is kept unless "replace".
	Site::$meta['post'][3]['_uxstudio_seo'] = array( 'title' => 'My own title', 'breadcrumb' => 'Kept' );
	Site::$meta['post'][3]['rank_math_title'] = 'Their title';
	Site::$meta['post'][3]['rank_math_description'] = 'Their description';
	// Orphan meta of a deleted post.
	Site::$meta['post'][ $posts + 50 ] = array( 'rank_math_title' => 'Orphan' );

	Site::$tables['rank_math_redirections'] = array(
		1 => array( 'id' => 1, 'sources' => serialize( array( array( 'pattern' => 'old-page', 'comparison' => 'exact' ), array( 'pattern' => '^shop/(\d+)', 'comparison' => 'regex' ) ) ), 'url_to' => 'new-page', 'header_code' => 301, 'status' => 'active', 'hits' => 7 ),
		2 => array( 'id' => 2, 'sources' => serialize( array( array( 'pattern' => 'gone', 'comparison' => 'start', 'ignore' => 'case' ) ) ), 'url_to' => '', 'header_code' => 410, 'status' => 'inactive' ),
		3 => array( 'id' => 3, 'sources' => serialize( array( array( 'pattern' => 'trashed', 'comparison' => 'exact' ) ) ), 'url_to' => '/x', 'header_code' => 301, 'status' => 'trashed' ),
	);
	Site::$tables['rank_math_404_logs'] = array( 1 => array( 'id' => 1, 'uri' => 'missing', 'times_accessed' => 4, 'accessed' => '2026-12-01 10:00:00', 'referer' => '', 'user_agent' => 'bot' ) );

	$p = $posts + 100;
	Site::$posts[ $p ] = new WP_Post( array( 'ID' => $p, 'post_type' => 'rank_math_schema', 'post_title' => 'Product template' ) );
	Site::$meta['post'][ $p ] = array( 'rank_math_schema_Product' => array( '@type' => 'Product', 'name' => '%title%', 'metadata' => array( 'shortcode' => 's-p', 'title' => 'P' ) ) );
}

/** Run a whole migration, returns the last state. */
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
$GLOBALS['theme_dir'] = '';

/* ── Dry run writes nothing ── */
fixtures( 40, 20, 5 );
$before = serialize( Site::$options['uxstudio_seo'] ?? null ) . Site::dump_meta();
$state  = run_all( true );
check( 'dry run finishes', 'done' === $state['status'] && 'done' === $row( $state )['status'], json_encode( $row( $state )['errors'] ?? array() ) );
check( 'dry run writes nothing', $before === serialize( Site::$options['uxstudio_seo'] ?? null ) . Site::dump_meta() && empty( Site::$tables['uxstudio_redirects'] ) );

/* ── Real run ── */
$source_meta = serialize( array_map( static fn( $keys ) => array_filter( $keys, static fn( $k ) => str_starts_with( $k, 'rank_math_' ), ARRAY_FILTER_USE_KEY ), Site::$meta['post'] ) );
$source_opts = serialize( array_intersect_key( Site::$options, array_flip( array( 'rank_math_modules', 'rank-math-options-titles', 'rank-math-options-general', 'rank-math-options-sitemap', 'active_plugins' ) ) ) );
$state = run_all();
$run   = $state['id'];
check( 'real run finishes without errors', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
check( 'output stays switched off', empty( $o['enabled'] ) );
check( 'separator, templates, article type', '|' === ( $t['separator'] ?? '' ) && 'BlogPosting' === ( $t['pt']['post']['schema'] ?? '' ) && '%title% %name%' === ( $t['pt']['page']['title'] ?? '' ), json_encode( $t ) );
check( 'robots of a type count only with custom robots', false === ( $t['pt']['post']['robots']['index'] ?? null ) && empty( $t['pt']['page']['robots'] ), json_encode( $t['pt'] ?? array() ) );
check( 'literal percent in a template survives', str_starts_with( (string) ( $t['pt']['post']['description'] ?? '' ), 'Sleva 50 % ' ), $t['pt']['post']['description'] ?? '' );
check( 'verification, social, entity', 'abc123' === ( $o['verification']['google'] ?? '' ) && 'Acme s.r.o.' === ( $o['entity']['name'] ?? '' ) && array( 'https://x.example/acme' ) === ( $o['entity']['profiles'] ?? array() ), json_encode( $o ) );
check( 'IndexNow key stored', 'abcdef0123456789abcdef0123456789' === get_option( 'uxstudio_indexnow_key' ) );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'sections of missing parts wait, values equal to the default do not', ! isset( $d['breadcrumbs']['separator'] ) && array( 'page' ) === ( $d['sitemap']['excluded_types'] ?? null ) && 'Source' === ( $d['urls']['rss_after'] ?? '' ) && str_contains( $d['robots']['content'] ?? '', 'Disallow: /x' ) && true === ( $d['links']['nofollow_external'] ?? null ), json_encode( $d ) );

$m = $seo( 'post', 1 );
check( 'post: title, description, robots, limits, canonical', '%title% %sep% %sitename%' === $m['title'] && 'Desc with %name% and 50 %' === $m['description'] && false === $m['robots']['index'] && false === $m['robots']['follow'] && 120 === $m['robots']['max_snippet'] && 'https://example.test/canonical/' === $m['canonical'], json_encode( $m ) );
check( 'post: keywords, primary, pillar, score, source', array( 'one', 'two' ) === $m['keywords'] && 3 === $m['primary']['category'] && true === $m['pillar'] && 82 === $m['score'] && 'import' === $m['source'] );
check( 'post: X does not use the Facebook data', 'FB title' === $m['og']['title'] && 'X title' === $m['x']['title'] && false === $m['x']['use_og'] );
check( 'post: schema row with id, primary and variables', 's-abc' === $m['schema'][0]['id'] && 'BlogPosting' === $m['schema'][0]['type'] && true === $m['schema'][0]['primary'] && 'template' === $m['schema'][0]['source'] && '%title%' === $m['schema'][0]['data']['headline'], json_encode( $m['schema'] ?? null ) );
check( 'hostile serialized value is ignored', empty( $seo( 'post', 2 )['robots'] ) );
check( 'own value is kept, empty one filled', 'My own title' === $seo( 'post', 3 )['title'] && 'Their description' === $seo( 'post', 3 )['description'], json_encode( $seo( 'post', 3 ) ) );
check( 'orphan meta is skipped', array() === $seo( 'post', 90 ) );
check( 'term and user data', 'Term 7 description' === $seo( 'term', 7 )['description'] && 'Author 5' === $seo( 'user', 5 )['title'] );
check( 'source data untouched', $source_meta === serialize( array_map( static fn( $keys ) => array_filter( $keys, static fn( $k ) => str_starts_with( $k, 'rank_math_' ), ARRAY_FILTER_USE_KEY ), Site::$meta['post'] ) ) && $source_opts === serialize( array_intersect_key( Site::$options, array_flip( array( 'rank_math_modules', 'rank-math-options-titles', 'rank-math-options-general', 'rank-math-options-sitemap', 'active_plugins' ) ) ) ) );

$red = array_values( Site::$tables['uxstudio_redirects'] );
check( 'redirects: both sources of one row, anchored regex, 410, trash left out', 3 === count( $red ) && '/old-page' === $red[0]['source'] && '/new-page' === $red[0]['target'] && '^/shop/(\d+)' === $red[1]['source'] && '/gone' === $red[2]['source'] && '' === $red[2]['target'] && 410 === $red[2]['code'], json_encode( $red ) );
check( 'redirects are imported switched off', array( 0, 0, 0 ) === array_column( $red, 'enabled' ) );
check( '404 log not moved without the option', empty( Site::$tables['uxstudio_redirects_404'] ) );
$tpl = (array) get_option( 'uxstudio_seo_schema_templates', array() );
check( 'schema template stored', 1 === count( $tpl ) && 'Product' === $tpl[0]['type'] && false === $tpl[0]['enabled'] && '%title%' === $tpl[0]['data']['name'], json_encode( $tpl ) );

$act = Staging::entry( $run )['activations'] ?? array();
check( 'switch entries for the output and the redirects', array( 'redirect', 'seo' ) === array_values( array_unique( array_merge( array_values( array_intersect( array( 'redirect' ), array_column( $act, 'kind' ) ) ), array( 'seo' ) ) ) ) && in_array( 'seo', array_column( $act, 'kind' ), true ) && in_array( 'redirect', array_column( $act, 'kind' ), true ), json_encode( $act ) );

/* ── Waiting sections fit the schemas of the parts ── */
$waiting = get_option( 'uxstudio_seo_deferred' );
$stored  = get_option( 'uxstudio_seo' );
foreach ( array( '\UxStudio\Seo\Sitemap\SitemapPart', '\UxStudio\Seo\Urls\UrlsPart', '\UxStudio\Seo\Urls\Robots', '\UxStudio\Seo\Breadcrumbs\BreadcrumbsPart', '\UxStudio\Seo\Links\LinksPart', '\UxStudio\Seo\Images\ImagesPart' ) as $part ) {
	add_filter( 'uxstudio_seo_settings_schema', array( $part, 'schema' ), 10, 2 );
}
$left = \UxStudio\Seo\Compat\SwitchState::apply_deferred();
$o    = (array) get_option( 'uxstudio_seo', array() );
sort( $left );
check( 'deferred sections are accepted by the parts', array() === $left, json_encode( $left ) );
check( 'values arrive', 200 === (int) ( $o['sitemap']['per_page'] ?? 0 ) && array( 'page' ) === ( $o['sitemap']['excluded_types'] ?? null ) && true === ( $o['urls']['disable_author'] ?? null ) && 'Source' === ( $o['urls']['rss_after'] ?? '' ) && str_contains( $o['robots']['content'] ?? '', 'Disallow: /x' ) && ! isset( $o['breadcrumbs']['separator'] ) && true === ( $o['links']['nofollow_external'] ?? null ) && array( 'a.example', 'b.example' ) === ( $o['links']['exclude_domains'] ?? null ) && '%title% %filename%' === ( $o['images']['alt_format'] ?? '' ) && true === ( $o['images']['title'] ?? null ), json_encode( $o ) );
Site::$hooks = array();
// After a revert the parts are off and nothing waits any more: the saved values must be found, or the next switch
// would keep the old plugin active.
Runner::verify( array( 'seo-by-rank-math' ) );
for ( $i = 0; $i < 20 && empty( Runner::verify_progress()['done'] ); $i++ ) {
	Runner::verify( array( 'seo-by-rank-math' ), true );
}
$checks = Runner::verify( array( 'seo-by-rank-math' ) );
check( 'settings applied by an earlier switch are found while the parts are off', ! str_contains( (string) json_encode( $checks ), 'is not in UX1 Studio' ), json_encode( $checks ) );
update_option( 'uxstudio_seo_deferred', $waiting );
update_option( 'uxstudio_seo', $stored );

/* ── Switch and back ── */
$src = SourceRegistry::get( SLUG );
foreach ( $act as $a ) { $src->activate( $a['kind'], $a['ids'], (array) ( $a['data'] ?? array() ) ); }
$o = (array) get_option( 'uxstudio_seo', array() );
check( 'switch: output and parts on, redirects enabled', ! empty( $o['enabled'] ) && false !== ( $o['parts']['sitemap'] ?? true ) && array( 1, 1, 1 ) === array_column( array_values( Site::$tables['uxstudio_redirects'] ), 'enabled' ), json_encode( $o['parts'] ?? null ) );
foreach ( $act as $a ) { $src->deactivate( $a['kind'], $a['ids'], (array) ( $a['data'] ?? array() ) ); }
$o = (array) get_option( 'uxstudio_seo', array() );
check( 'undo of the switch', empty( $o['enabled'] ) && array( 0, 0, 0 ) === array_column( array_values( Site::$tables['uxstudio_redirects'] ), 'enabled' ) );

/* ── Verify and second run ── */
$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && 0 === MigrationMap::count_of_run( $again['id'] ) && 3 === count( Site::$tables['uxstudio_redirects'] ), MigrationMap::count_of_run( $again['id'] ) . '' );

/* ── Rollback ── */
$done = Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback removes what the run created', array() === $seo( 'post', 1 ) && array() === $seo( 'term', 7 ) && array() === $seo( 'user', 5 ) && empty( Site::$tables['uxstudio_redirects'] ), (string) $done );
check( 'rollback restores a filled value', array( 'title' => 'My own title', 'breadcrumb' => 'Kept' ) === $seo( 'post', 3 ), json_encode( $seo( 'post', 3 ) ) );

/* ── Replace ── */
fixtures( 10, 2, 1 );
$state = run_all( false, array( 'replace' => true ) );
check( 'replace: their title wins, other own values stay', 'Their title' === $seo( 'post', 3 )['title'] && 'Kept' === $seo( 'post', 3 )['breadcrumb'], json_encode( $seo( 'post', 3 ) ) );
Revert::rows( MigrationMap::rows_of_run( $state['id'] ) );
check( 'replace: rollback brings the old value back', 'My own title' === $seo( 'post', 3 )['title'] );

/* ── 404 log ── */
fixtures( 3, 1, 1 );
$state = run_all( false, array( 'log404' => true ) );
$log   = array_values( Site::$tables['uxstudio_redirects_404'] ?? array() );
check( '404 log moved on request', 1 === count( $log ) && '/missing' === $log[0]['url'] && 4 === $log[0]['hits'], json_encode( $log ) );
Revert::rows( MigrationMap::rows_of_run( $state['id'] ) );
check( '404 log rolled back', empty( Site::$tables['uxstudio_redirects_404'] ) );

/* ── 20 000 objects with an interruption ── */
fixtures( 14000, 4000, 2000 );
$started = microtime( true );
$state   = Runner::start( array( SLUG ), false );
$run     = $state['id'];
for ( $i = 0; $i < 4; $i++ ) { $state = Runner::step(); }
$before        = get_option( Runner::OPTION );
$next          = (int) $before['per_source'][ SLUG ]['cursor']['after'] + 100;
Site::$die_at  = 'post:' . $next;
Runner::step();
Site::$die_at  = '';
Site::$options[ Runner::OPTION ] = $before; // The killed request saved nothing.
$requests = 0;
do { $state = Runner::step(); ++$requests; } while ( 'running' === $state['status'] );
$written = static fn( string $type ) => count( array_filter( Site::$meta[ $type ], static fn( $k ) => isset( $k['_uxstudio_seo'] ) ) );
check( 'interrupted run resumes and finishes', 'done' === $row( $state )['status'], json_encode( $row( $state )['errors'] ?? array() ) );
check( 'all objects written (' . $requests . ' requests, ' . round( microtime( true ) - $started ) . ' s)', 14000 === $written( 'post' ) && 4000 === $written( 'term' ) && 2000 === $written( 'user' ), $written( 'post' ) . '/' . $written( 'term' ) . '/' . $written( 'user' ) );
$n = 0;
do { $step = SourceRegistry::get( SLUG )->verify_step( 0 === $n ); ++$n; } while ( ! $step['done'] );
check( 'chunked verification passes', ! array_filter( $step['checks'], static fn( $c ) => ! $c['ok'] ), json_encode( array_slice( array_values( array_filter( $step['checks'], static fn( $c ) => ! $c['ok'] ) ), 0, 3 ) ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback of the large run leaves only the own value', 1 === $written( 'post' ) && 0 === $written( 'term' ) && 0 === $written( 'user' ), $written( 'post' ) . '/' . $written( 'term' ) . '/' . $written( 'user' ) );

/* ── Readiness and head reading ── */
fixtures( 5, 2, 1 );
$theme = sys_get_temp_dir() . '/uxs-seo-theme-' . getmypid();
@mkdir( $theme );
file_put_contents( $theme . '/functions.php', "<?php\nadd_filter( 'rank_math/frontend/title', 'x' );\nadd_filter( 'rank_math/sitemap/entry', 'y' );\n" );
function get_stylesheet_directory() { return $GLOBALS['theme_dir']; }
function get_template_directory() { return $GLOBALS['theme_dir']; }
$GLOBALS['theme_dir'] = $theme;
Site::$options['rank-math-options-titles']['pt_post_title'] = '%title% %nonsense%';
// As on a site where the output is still off: no part has announced its section.
Site::$hooks = array();
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness: counts', 7 === ( $report['stream-posts']['count'] ?? 0 ) || 6 === ( $report['stream-posts']['count'] ?? 0 ), json_encode( $report['stream-posts'] ?? null ) );
check( 'readiness: unknown variable with example', 'cannot' === ( $report['variables']['status'] ?? '' ) && in_array( '%nonsense%', $report['variables']['examples'], true ) );
check( 'readiness: theme code split into translated and not', str_contains( json_encode( $report['code']['examples'] ?? array() ), 'rank_math\/sitemap\/entry' ) && array( 'rank_math/frontend/title' ) === ( $report['code-hooks']['examples'] ?? array() ), json_encode( $report['code'] ?? null ) );
check( 'readiness: sections are applied at the switch', 'moved' === ( $report['deferred']['status'] ?? '' ) && ! isset( $report['unavailable'] ), json_encode( $report['deferred'] ?? null ) );
unlink( $theme . '/functions.php' );
rmdir( $theme );

/* Objects that keep their UX1 Studio value, also under the old keys. */
fixtures( 3, 0, 0 );
Site::$meta['post'][1]['_uxstudio_ai_seo_title'] = 'Old title of UX1';
Site::$meta['post'][2]['_uxstudio_seo'] = array( 'title' => 'Own title' );
$kept = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' )['kept'] ?? array();
// Post 3 comes with its own title from the fixtures.
check( 'readiness: how many keep the UX1 Studio value', 3 === ( $kept['count'] ?? 0 ), json_encode( $kept ) );

/* Robots are compared by meaning. */
$robots = new ReflectionMethod( RankMathSource::class, 'robots_text' );
$robots->setAccessible( true );
$text = static fn( string $c ) => $robots->invoke( null, $c );
check( 'robots: order, index/follow and default limits do not differ', $text( 'follow, index, max-snippet:-1, max-video-preview:-1, max-image-preview:large' ) === $text( '' ) && $text( 'noindex, follow' ) === $text( 'follow,noindex' ) );
check( 'robots: real differences stay', $text( 'index, max-snippet:120' ) !== $text( 'index' ) && $text( 'noindex' ) !== $text( 'index' ) );

$head = RankMathSource::read_head( '<title>A &amp; B</title><meta name="description" content="D"><meta name="robots" content="follow, index, max-snippet:-1"><link rel="canonical" href="https://example.test/a/"><meta property="og:type" content="article"><script type="application/ld+json">{"@graph":[{"@type":"WebPage"},{"@type":"Organization"}]}</script>' );
check( 'page head is read', 'A & B' === $head['title'] && 'index, follow' === $head['robots'] && 'article' === $head['og']['og:type'] && array( 'WebPage', 'Organization' ) === $head['schema'], json_encode( $head ) );

/* ── Shop addresses without bases: carried over, switched on, flushed, and undone ── */
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) { return null; }
	function wc_get_page_id( $page ) { return 0; }
	function current_theme_supports( $feature ) { return in_array( $feature, $GLOBALS['uxs_supports'] ?? array(), true ); }
}
function shop_fixtures( array $general, array $modules = array( 'woocommerce', 'sitemap' ) ): void {
	fixtures( 2, 1, 1 );
	Site::$hooks = array();
	Site::$options['rank_math_modules'] = $modules;
	Site::$options['rank-math-options-general'] = $general + array( 'breadcrumbs' => 'off' );
}
function switch_run( string $run ): array {
	$src = SourceRegistry::get( SLUG );
	$act = Staging::entry( $run )['activations'] ?? array();
	foreach ( $act as $a ) { $src->activate( $a['kind'], $a['ids'], (array) ( $a['data'] ?? array() ) ); }
	return $act;
}
function undo_run( array $act ): void {
	$src = SourceRegistry::get( SLUG );
	foreach ( $act as $a ) { $src->deactivate( $a['kind'], $a['ids'], (array) ( $a['data'] ?? array() ) ); }
}
$bases = array( 'wc_remove_product_base' => 'on', 'wc_remove_category_base' => 'on', 'wc_remove_category_parent_slugs' => 'on' );
shop_fixtures( $bases );
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'shop bases: no longer listed as lost, waiting for the switch', ! isset( $report['unmapped'] ) && ! isset( $report['product-base'] ) && in_array( 'woo', $report['deferred']['examples'] ?? array(), true ), json_encode( $report ) );
$state = run_all();
Site::$options['rewrite_rules'] = array( 'old' => 'rule' );
$act = switch_run( $state['id'] );
$run_option = (array) get_option( 'uxstudio_seo_runtime', array() );
check( 'shop bases: saved, part on and in the runtime after the switch', true === ( $run_option['woo']['remove_product_base'] ?? null ) && true === ( $run_option['woo']['remove_category_base'] ?? null ) && true === ( $run_option['woo']['remove_parent_slugs'] ?? null ) && true === ( $run_option['parts']['woo'] ?? null ) && ! isset( get_option( 'uxstudio_seo_deferred', array() )['woo'] ), json_encode( $run_option ) );
check( 'shop bases: rewrite rules are dropped at the switch', ! isset( Site::$options['rewrite_rules'] ) );
Site::$options['rewrite_rules'] = array( 'by' => 'the old plugin' );
do_action( 'shutdown' );
check( 'shop bases: and once more at the end of that request', ! isset( Site::$options['rewrite_rules'] ) );
Site::$options['rewrite_rules'] = array( 'ours' => 'rule' );
undo_run( $act );
$run_option = (array) get_option( 'uxstudio_seo_runtime', array() );
check( 'shop bases: undo switches the output and the part off and flushes', empty( $run_option['enabled'] ) && empty( $run_option['parts']['woo'] ) && ! isset( Site::$options['rewrite_rules'] ), json_encode( $run_option ) );
// A second switch after the undo: nothing waits any more, the values still reach the runtime.
Site::$hooks = array();
switch_run( $state['id'] );
$run_option = (array) get_option( 'uxstudio_seo_runtime', array() );
check( 'shop bases: a second switch keeps them', true === ( $run_option['woo']['remove_product_base'] ?? null ), json_encode( $run_option ) );

shop_fixtures( $bases, array( 'sitemap' ) );
$state = run_all();
check( 'shop bases: not carried without the WooCommerce module', ! isset( get_option( 'uxstudio_seo_deferred', array() )['woo'] ) );
shop_fixtures( $bases );
Site::$options['woocommerce_permalinks'] = array( 'product_base' => '/shop/%product_cat%' );
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
$state  = run_all();
$woo    = get_option( 'uxstudio_seo_deferred', array() )['woo'] ?? array();
check( 'shop bases: the category in a product address is reported, the rest moved', 'cannot' === ( $report['product-base']['status'] ?? '' ) && ! isset( $woo['remove_product_base'] ) && true === ( $woo['remove_category_base'] ?? null ), json_encode( array( $woo, $report['product-base'] ?? null ) ) );

/* ── Settings without a counterpart, theme support ── */
shop_fixtures( array( 'breadcrumbs_prefix' => 'You are here', 'breadcrumbs_home_link' => 'https://example.test/x/' ) );
Site::$options['rank-math-options-sitemap'] = array( 'include_featured_image' => 'on', 'html_sitemap' => 'on', 'html_sitemap_display' => 'shortcode' );
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'dropped: only what is really lost', array( 'breadcrumbs_prefix', 'breadcrumbs_home_link' ) === ( $report['unmapped']['examples'] ?? null ), json_encode( $report['unmapped'] ?? null ) );
Site::$options['rank-math-options-sitemap']['html_sitemap_display'] = 'page';
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'dropped: an HTML sitemap on a chosen page is listed', in_array( 'html_sitemap', $report['unmapped']['examples'] ?? array(), true ) );
$state = run_all();
$data  = Staging::entry( $state['id'] )['activations'];
$parts = array_column( $data, 'data' )[0]['output'] ?? array();
check( 'breadcrumbs off and no theme support: part stays off', false === ( $parts['breadcrumbs'] ?? null ), json_encode( $data ) );
$GLOBALS['uxs_supports'] = array( 'rank-math-breadcrumbs' );
shop_fixtures( array() );
$state = run_all();
$parts = array_column( Staging::entry( $state['id'] )['activations'], 'data' )[0]['output'] ?? array();
check( 'a theme with support keeps its breadcrumbs', true === ( $parts['breadcrumbs'] ?? null ), json_encode( $parts ) );
$GLOBALS['uxs_supports'] = array();

finish();
