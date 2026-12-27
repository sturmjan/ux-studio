<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from Squirrly SEO: variables, patterns with built-in defaults, rows of the qss table matched by their
 * hash, post meta, redirects, second run, rollback. No WordPress, no database:
 *
 *   php tests/seo-migration-squirrly.php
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
use UxStudio\Seo\Compat\VariableConverter;

const SLUG = 'squirrly-seo';

/** The queries of this source that the fake database does not know. */
final class SquirrlyWpdb {
	public function __construct( private FakeWpdb $db ) {}
	public function __get( $name ) { return $this->db->$name; }
	public function __set( $name, $value ) { $this->db->$name = $value; }
	public function __call( $name, $args ) { return $this->db->$name( ...$args ); }
	public function get_var( $sql ) {
		if ( preg_match( '/^SELECT seo FROM wp_qss WHERE id = (\d+)/', $sql, $m ) ) { return Site::$tables['qss'][ (int) $m[1] ]['seo'] ?? null; }
		return $this->db->get_var( $sql );
	}
	public function get_results( $sql, $output = null ) {
		if ( preg_match( '/FROM wp_qss WHERE blog_id = (\d+) AND id > (\d+) ORDER BY id LIMIT (\d+)/', $sql, $m ) ) {
			$rows = array_filter( Site::$tables['qss'] ?? array(), static fn( $r ) => $r['blog_id'] === (int) $m[1] && $r['id'] > (int) $m[2] );
			ksort( $rows );
			return array_slice( array_values( $rows ), 0, (int) $m[3] );
		}
		return $this->db->get_results( $sql, $output );
	}
}
$GLOBALS['wpdb'] = new SquirrlyWpdb( $GLOBALS['wpdb'] );

function get_plugins() { return array( 'squirrly-seo/squirrly.php' => array( 'Name' => 'Squirrly SEO', 'Version' => '14.2.20' ) ); }
function get_post_types( $args = array() ) { return isset( $args['has_archive'] ) ? array( 'product' => 'product' ) : array( 'post' => 'post', 'page' => 'page', 'product' => 'product', 'book' => 'book' ); }
function get_taxonomies( $args = array() ) { return array( 'category' => 'category', 'post_tag' => 'post_tag', 'genre' => 'genre', 'post_format' => 'post_format' ); }
function wp_get_attachment_url( $id ) { return 5 === (int) $id ? 'https://example.test/uploads/og.jpg' : false; }
function attachment_url_to_postid( $url ) { return str_ends_with( $url, 'og.jpg' ) ? 5 : 0; }
function get_current_blog_id() { return 1; }

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

/* ── Variables ── */
$unknown = array();
$differs = array();
$convert = static function ( string $text ) use ( &$unknown, &$differs ): string {
	return VariableConverter::convert( $text, 'squirrly', $unknown, $differs );
};
check( 'plain variables', '%title% %sep% %sitename% %search_query% %term%' === $convert( '{{title}} {{sep}} {{sitename}} {{searchphrase}} {{term_title}}' ) );
check( 'custom field keeps its case, percent form of known names', '%customfield(My_Field)% %title%' === $convert( '{{customfield(My_Field)}} %%title%%' ) );
check( 'percent signs, hashtags and single braces stay', 'Sale 50 % off #tag {x} {{ not one }} %C5%99 %%other%%' === $convert( 'Sale 50 % off #tag {x} {{ not one }} %C5%99 %%other%%' ) && array() === $unknown );
check( 'unknown token is kept and counted', 'A {{term404}}' === $convert( 'A {{term404}}' ) && 1 === ( $unknown['{{term404}}'] ?? 0 ) );
check( 'differing ones are counted', '%page% %category%' === $convert( '{{page}} {{primary_category}}' ) && isset( $differs['{{primary_category}}'] ) );

function row( int $id, string $hash, array $post, array $seo, string $url = '' ): void {
	Site::$tables['qss'][ $id ] = array( 'id' => $id, 'blog_id' => 1, 'URL' => $url, 'url_hash' => $hash, 'post' => serialize( $post + array( 'ID' => 0, 'post_type' => '', 'term_id' => 0, 'taxonomy' => '' ) ), 'seo' => serialize( $seo ) );
}

function options( array $change = array() ): string {
	return json_encode( array_replace( array(
		'sq_use' => 0, // Has no effect on the public site.
		'sq_auto_metas' => 1,
		'sq_auto_pattern' => 1,
		'sq_auto_sitemap' => 1,
		'sq_auto_jsonld' => 1,
		'sq_auto_facebook' => 1,
		'sq_auto_twitter' => 1,
		'sq_auto_robots' => 1,
		'sq_auto_webmasters' => 1,
		'sq_auto_tracking' => 1,
		'sq_og_image' => 'https://example.test/uploads/og.jpg',
		'sq_noindex_empty_terms' => 1,
		'indexnow_key' => 'abcdef0123456789',
		'patterns' => array(
			'post' => array( 'sep' => 'sc-ndash', 'title' => '{{title}} {{sep}} {{sitename}}' ),
			'category' => array( 'sep' => 'sc-ndash', 'title' => '{{category}} {{sep}} {{sitename}}' ),
			'page' => array( 'sep' => 'sc-bull', 'title' => '{{title}} {{sep}} {{sitename}}', 'noindex' => 1, 'do_sitemap' => 0 ),
			'tax-genre' => array( 'nofollow' => 1 ),
		),
		'socials' => array( 'twitter_site' => 'https://twitter.com/acme', 'twitter_card_type' => 'summary', 'facebook_site' => 'https://fb.example/acme', 'fbadminapp' => '123' ),
		'codes' => array( 'google_wt' => 'g1', 'bing_wt' => '' ),
		'sq_jsonld' => array( 'Organization' => array( 'name' => 'Acme', 'logo' => array( 'url' => 'https://example.test/uploads/og.jpg' ), 'contactPoint' => array( 'telephone' => '123' ), 'address' => array( 'addressLocality' => 'Brno' ), 'place' => array( 'geo' => array( 'latitude' => '49', 'longitude' => '16' ) ) ) ),
		'sq_robots_permission' => array( 'User-agent: *', 'Disallow: /wp-admin/' ),
	), $change ) );
}

function fixtures( array $change = array() ): void {
	Site::reset();
	Site::$options['active_plugins'] = array( 'squirrly-seo/squirrly.php' );
	Site::$options['sq_options'] = options( $change );
	Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'taxonomy' => 'category', 'name' => 'One' ) );
	foreach ( array( 1 => 'post', 2 => 'page', 3 => 'post', 4 => 'post', 6 => 'book' ) as $id => $type ) {
		Site::$posts[ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_name' => "post-$id" ) );
	}
	Site::$users[7] = (object) array( 'ID' => 7, 'display_name' => 'Jane' );
	row( 1, md5( '1' ), array( 'ID' => 1, 'post_type' => 'post' ), array(
		'doseo' => 1, 'title' => '{{title}} &#038; more', 'description' => 'Desc 50 % {{sitename}}', 'keywords' => 'main,second',
		'canonical' => 'https://example.test/canon/', 'noindex' => 1, 'nofollow' => 0, 'nositemap' => 1, 'primary_category' => 1,
		'og_title' => 'OG', 'og_media' => 'https://example.test/uploads/og.jpg', 'tw_title' => 'TW', 'tw_type' => 'summary',
		'jsonld' => '<script type="application/ld+json">{"@type":"Recipe","name":"Soup"}</script>', 'jsonld_types' => array( 'article', 'recipe' ),
		'redirect' => '', 'redirect_type' => 301,
	) );
	row( 2, md5( 'category1' ), array( 'post_type' => 'category', 'term_id' => 1, 'taxonomy' => 'category' ), array( 'title' => 'Cat {{sep}}', 'noindex' => 'yes' ) );
	row( 3, md5( 'profile7' ), array( 'ID' => 7, 'post_type' => 'profile' ), array( 'description' => 'About Jane' ) );
	row( 4, md5( 'wp_homepage' ), array( 'post_type' => 'home' ), array( 'title' => 'Welcome', 'description' => 'Home text' ) );
	row( 5, md5( 'post3' ), array( 'ID' => 3, 'post_type' => 'post' ), array( 'redirect' => 'https://example.test/elsewhere', 'redirect_type' => 302 ) );
	row( 6, md5( '99' ), array( 'ID' => 99, 'post_type' => 'post' ), array( 'title' => 'Deleted' ), 'https://example.test/gone/' );
	row( 7, md5( 'something' ), array( 'ID' => 2, 'post_type' => 'page' ), array( 'title' => 'Wrong hash' ), 'https://example.test/x/' );
	row( 8, md5( 'bookarchive' ), array( 'post_type' => 'archive-book' ), array() );
	row( 9, md5( '4' ), array( 'ID' => 4, 'post_type' => 'post' ), array( 'doseo' => 0, 'title' => 'Off' ) );
	row( 10, md5( 'search' ), array( 'post_type' => 'search' ), array( 'title' => 'Results' ) );
	Site::$meta['post'][1]['_sq_title'] = 'Meta title loses against the row';
	Site::$meta['post'][6] = array( '_sq_title' => 'From meta', '_sq_keywords' => 'a, b' );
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

fixtures();
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $row( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $row( $state )['errors'] ?? array() ) );

$source = serialize( array( Site::$options['sq_options'], Site::$tables['qss'] ) );
$state  = run_all();
$run    = $state['id'];
check( 'real run finishes without errors', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$o   = (array) get_option( 'uxstudio_seo', array() );
$all = array_replace_recursive( $o, (array) get_option( 'uxstudio_seo_deferred', array() ) );
$t   = (array) ( $o['titles'] ?? array() );
check( 'output stays off', empty( $o['enabled'] ) );
check( 'separator of posts is global', "\u{2013}" === ( $t['separator'] ?? '' ) && '%title% %sep% %sitename%' === ( $t['pt']['post']['title'] ?? '' ), json_encode( $t ) );
check( 'own separator of a type is written out', '%title% • %sitename%' === ( $t['pt']['page']['title'] ?? '' ) && false === ( $t['pt']['page']['robots']['index'] ?? null ), json_encode( $t['pt']['page'] ?? null ) );
check( 'built-in pattern of an unknown type', str_starts_with( $t['pt']['book']['title'] ?? '', '%title% %page%' ), json_encode( $t['pt']['book'] ?? null ) );
check( 'term templates name the term', str_starts_with( $t['tax']['category']['title'] ?? '', '%term% %sep%' ) && false === ( $t['tax']['genre']['robots']['follow'] ?? null ), json_encode( $t['tax'] ?? null ) );
check( 'home and search typed in Squirrly', 'Welcome' === ( $t['home']['title'] ?? '' ) && 'Home text' === $t['home']['description'] && 'Results' === ( $t['search']['title'] ?? '' ), json_encode( array( $t['home'] ?? null, $t['search'] ?? null ) ) );
check( 'social', 'acme' === ( $o['social']['twitter_site'] ?? '' ) && 'summary' === ( $o['social']['twitter_card'] ?? '' ) && '123' === ( $o['social']['facebook_app_id'] ?? '' ) && 5 === ( $o['social']['default_image_id'] ?? 0 ), json_encode( $o['social'] ?? null ) );
check( 'verification', 'g1' === ( $o['verification']['google'] ?? '' ), json_encode( $o['verification'] ?? null ) );
check( 'entity', 'Acme' === ( $o['entity']['name'] ?? '' ) && 5 === ( $o['entity']['logo_id'] ?? 0 ) && '123' === ( $o['entity']['phone'] ?? '' ) && 'Brno' === ( $o['entity']['address']['city'] ?? '' ) && '49' === ( $o['entity']['geo']['lat'] ?? '' ) && in_array( 'https://fb.example/acme', $o['entity']['profiles'] ?? array(), true ), json_encode( $o['entity'] ?? null ) );
check( 'sitemap', 500 === ( $all['sitemap']['per_page'] ?? 0 ) && array( 'page', 'book' ) === ( $all['sitemap']['excluded_types'] ?? null ) && array( 'genre' ) === ( $all['sitemap']['excluded_taxonomies'] ?? null ) && '1' === ( $all['sitemap']['exclude_posts'] ?? '' ), json_encode( $all['sitemap'] ?? null ) );
check( 'robots.txt', str_contains( $all['robots']['content'] ?? '', "Disallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php" ), json_encode( $all['robots'] ?? null ) );

$m = $seo( 'post', 1 );
check( 'post data', '%title% & more' === ( $m['title'] ?? '' ) && 'Desc 50 % %sitename%' === $m['description'] && 'https://example.test/canon/' === $m['canonical'] && array( 'main', 'second' ) === $m['keywords'] && array( 'index' => false ) === $m['robots'] && 1 === $m['primary']['category'], json_encode( $m ) );
check( 'social data of a post', 'OG' === ( $m['og']['title'] ?? '' ) && 5 === $m['og']['image_id'] && 'TW' === $m['x']['title'] && false === $m['x']['use_og'], json_encode( $m ) );
check( 'custom JSON-LD', 'Recipe' === ( $m['schema'][0]['type'] ?? '' ), json_encode( $m['schema'] ?? null ) );
check( 'term data', 'Cat %sep%' === ( $seo( 'term', 1 )['title'] ?? '' ) && false === ( $seo( 'term', 1 )['robots']['index'] ?? null ), json_encode( $seo( 'term', 1 ) ) );
check( 'author data', 'About Jane' === ( $seo( 'user', 7 )['description'] ?? '' ), json_encode( $seo( 'user', 7 ) ) );
check( 'post with meta only', 'From meta' === ( $seo( 'post', 6 )['title'] ?? '' ) && array( 'a', 'b' ) === ( $seo( 'post', 6 )['keywords'] ?? null ), json_encode( $seo( 'post', 6 ) ) );
check( 'switched off, wrong hash and deleted stay empty', array() === $seo( 'post', 4 ) && array() === $seo( 'post', 2 ) && array() === $seo( 'post', 99 ) );
check( 'source data untouched', $source === serialize( array( Site::$options['sq_options'], Site::$tables['qss'] ) ) );

$by = array_column( array_values( Site::$tables['uxstudio_redirects'] ?? array() ), null, 'source' );
check( 'redirect of a post', 'https://example.test/elsewhere' === ( $by['/post-3/']['target'] ?? '' ) && 302 === (int) $by['/post-3/']['code'] && 1 === count( $by ), json_encode( $by ) );
check( 'IndexNow key', 'abcdef0123456789' === get_option( 'uxstudio_indexnow_key' ) );

$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$saved = serialize( get_option( 'uxstudio_seo' ) );
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && $saved === serialize( get_option( 'uxstudio_seo' ) ) && 0 === MigrationMap::count_of_run( $again['id'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', array() === $seo( 'post', 1 ) && array() === $seo( 'term', 1 ) && array() === $seo( 'user', 7 ) && empty( Site::$tables['uxstudio_redirects'] ) );

$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness findings', isset( $report['unassigned'], $report['seo-off'], $report['custom-jsonld'], $report['schema-types'], $report['tracking'], $report['sitemap-urls'] ) && 2 === $report['unassigned']['count'], json_encode( array_keys( $report ) ) );

/* ── Existing values of UX1 Studio stay ── */
fixtures();
$own = array( 'title' => 'Mine', 'source' => 'manual' );
Site::$meta['post'][1]['_uxstudio_seo'] = $own;
$state = run_all();
check( 'own title is kept, the rest filled', 'Mine' === $seo( 'post', 1 )['title'] && 'https://example.test/canon/' === $seo( 'post', 1 )['canonical'] );
Revert::rows( MigrationMap::rows_of_run( $state['id'] ) );
check( 'rollback gives the own value back', $own == $seo( 'post', 1 ) );

/* ── Features of the plugin switched off ── */
fixtures( array( 'sq_auto_metas' => 0, 'sq_auto_facebook' => 0, 'sq_auto_twitter' => 0, 'sq_auto_jsonld' => 0, 'sq_auto_redirects' => 0 ) );
$state = run_all();
$o     = (array) get_option( 'uxstudio_seo', array() );
check( 'what is not printed is not transferred', ! isset( $seo( 'post', 1 )['title'] ) && ! isset( $seo( 'post', 1 )['canonical'] ) && ! isset( $seo( 'post', 1 )['og'] ) && ! isset( $o['titles']['pt'] ) && ! isset( $o['entity'] ) && 'done' === $row( $state )['status'], json_encode( $seo( 'post', 1 ) ) );
$rows = SourceRegistry::get( SLUG )->normalized_redirects( 0, 50 );
check( 'redirects of a switched off feature come switched off', false === ( $rows[0]['rows'][0]['enabled'] ?? null ), json_encode( $rows ) );
check( 'finding of switched off titles', isset( array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' )['metas-off'] ) );

fixtures( array( 'sq_auto_pattern' => 0 ) );
run_all();
$t = ( (array) get_option( 'uxstudio_seo', array() ) )['titles'] ?? array();
check( 'without patterns the content itself is printed', '%title%' === ( $t['pt']['post']['title'] ?? '' ) && '%excerpt_only%' === $t['pt']['post']['description'] && '%term%' === $t['tax']['category']['title'] && '& more' === ( $seo( 'post', 1 )['title'] ?? '' ), json_encode( array( $t['pt']['post'] ?? null, $seo( 'post', 1 ) ) ) );

/* ── Values equal to the defaults of UX1 Studio are not stored, so read them directly ── */
fixtures();
SourceRegistry::get( SLUG )->forget();
$n = SourceRegistry::get( SLUG )->normalized_settings()['titles'] ?? array();
check( 'descriptions of the built-in patterns', '%excerpt%' === ( $n['pt']['book']['description'] ?? '' ) && '%term_description%' === ( $n['tax']['category']['description'] ?? '' ) && '%term%' === substr( $n['tax']['genre']['title'] ?? '', 0, 6 ), json_encode( $n ) );

/* ── Missing and broken data ── */
Site::reset();
Site::$options['active_plugins'] = array( 'squirrly-seo/squirrly.php' );
$state = run_all();
check( 'no data at all', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state ) ) );
fixtures();
unset( Site::$tables['qss'] );
Site::$options['sq_options'] = '{broken';
$state = run_all();
check( 'broken options and no table', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
fixtures( array( 'patterns' => 'x', 'socials' => 'x', 'codes' => 3, 'sq_jsonld' => 'x', 'sq_sitemap' => 'x', 'sq_robots_permission' => 'x' ) );
Site::$tables['qss'][1]['seo']  = 'O:8:"stdClass":0:{}';
Site::$tables['qss'][2]['post'] = 'garbage';
Site::$tables['qss'][3]['seo']  = serialize( array( 'title' => array( 'x' ), 'keywords' => array( 'y' ), 'redirect' => array( 1 ) ) );
$state = run_all();
check( 'broken rows', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );

finish();
