<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from All in One SEO: variables, settings with the effective defaults, the own tables (the term and
 * redirect tables of the paid version are NOT verified against a real install), rollback, second run, damaged data,
 * compatibility. No WordPress, no database:
 *
 *   php tests/seo-migration-aioseo.php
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
use UxStudio\Seo\Compat\Foreign\Aioseo;
use UxStudio\Seo\Compat\VariableConverter;

const SLUG = 'all-in-one-seo-pack';

/** The queries of the source which the shared fake does not answer. */
final class AioWpdb {
	public function __construct( private FakeWpdb $inner ) {}
	public function __get( $name ) { return $this->inner->$name; }
	public function __call( $name, $args ) { return $this->inner->$name( ...$args ); }
	public function get_var( $sql ) {
		if ( str_starts_with( $sql, 'SHOW TABLES' ) ) {
			preg_match( "/'([^']*)'/", stripslashes( $sql ), $m );
			return isset( Site::$tables[ substr( $m[1], 3 ) ] ) ? $m[1] : null;
		}
		if ( preg_match( '/^SELECT COUNT\(DISTINCT post_id\) FROM wp_(aioseo_\w+)$/', $sql, $m ) ) {
			return count( array_unique( array_column( Site::$tables[ $m[1] ] ?? array(), 'post_id' ) ) );
		}
		if ( preg_match( '/^SELECT COUNT\(DISTINCT term_id\) FROM wp_(aioseo_\w+)$/', $sql, $m ) ) {
			return count( array_unique( array_column( Site::$tables[ $m[1] ] ?? array(), 'term_id' ) ) );
		}
		return $this->inner->get_var( $sql );
	}
	public function get_results( $sql, $output = null ) {
		if ( preg_match( '/^SELECT \* FROM wp_(aioseo_\w+) WHERE (post_id|term_id) (>|=) (\d+) ORDER BY .* LIMIT (\d+)$/', $sql, $m ) ) {
			$rows = array_values( array_filter( Site::$tables[ $m[1] ] ?? array(), static fn( $r ) => '>' === $m[3] ? $r[ $m[2] ] > (int) $m[4] : (int) $r[ $m[2] ] === (int) $m[4] ) );
			usort( $rows, static fn( $a, $b ) => array( $a[ $m[2] ], $a['id'] ) <=> array( $b[ $m[2] ], $b['id'] ) );
			return array_slice( $rows, 0, (int) $m[5] );
		}
		return $this->inner->get_results( $sql, $output );
	}
}
$GLOBALS['wpdb'] = new AioWpdb( $GLOBALS['wpdb'] );

final class WP_Block_Type_Registry {
	public static array $blocks = array();
	public static function get_instance(): self { static $i; return $i ??= new self(); }
	public function is_registered( $name ): bool { return isset( self::$blocks[ $name ] ); }
}
function register_block_type( $name, array $args = array() ) { WP_Block_Type_Registry::$blocks[ $name ] = $args; }
function shortcode_exists( $code ) { return isset( Site::$shortcodes[ $code ] ); }
function add_shortcode( $code, $cb ) { Site::$shortcodes[ $code ] = $cb; }
function get_plugins() { return array( 'all-in-one-seo-pack/all_in_one_seo_pack.php' => array( 'Name' => 'AIOSEO' ) ); }
function get_post_types( $args = array() ) { return array( 'post' => 'post', 'page' => 'page', 'movie' => 'movie' ); }
function get_taxonomies( $args = array() ) { return array( 'category' => 'category', 'genre' => 'genre' ); }
function get_post_type_object( $type ) { return (object) array( 'has_archive' => 'movie' === $type ); }
function post_type_supports( $type, $feature ) { return 'movie' !== $type; }
function site_url( $path = '' ) { return 'https://example.test' . $path; }
function wp_get_attachment_url( $id ) { return 'https://example.test/up/' . (int) $id . '.jpg'; }
function attachment_url_to_postid( $url ) { return preg_match( '#/up/(\d+)\.jpg$#', $url, $m ) ? (int) $m[1] : 0; }
function parse_blocks( string $content ): array {
	preg_match_all( '#<!-- wp:([a-z0-9/\-]+)(?: (\{.*?\}))? -->(.*?)<!-- /wp:\1 -->#s', $content, $m, PREG_SET_ORDER );
	return array_map( static fn( $b ) => array( 'blockName' => $b[1], 'attrs' => json_decode( $b[2], true ) ?: array(), 'innerBlocks' => array(), 'innerHTML' => $b[3], 'innerContent' => array( $b[3] ) ), $m );
}

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

/* ── Variables ── */
$unknown = array();
$differs = array();
$convert = static function ( string $text ) use ( &$unknown, &$differs ): string {
	return VariableConverter::convert( $text, 'aioseo', $unknown, $differs );
};
check( 'variables', '%title% %sep% %sitename%' === $convert( '#post_title #separator_sa #site_title' ) && '%customfield(my-Key)% %customterm(genre)%' === $convert( '#custom_field-my-Key #tax_name-genre' ) && '%sitedesc% %date(Y)% %excerpt%' === $convert( '#Tagline #post_year #post_excerpt' ) && ! $unknown && ! $differs, json_encode( array( $unknown, $differs ) ) );
$plain = 'Sale 50 % off #hashtag #1 &#35;post_title {{ x }} page#top';
check( 'ordinary text is left alone', $plain === $convert( $plain ) && ! $unknown, $convert( $plain ) . json_encode( $unknown ) );
check( 'unknown token stays and is counted', '#event_venue #description' === $convert( '#event_venue #description' ) && array( '#event_venue' => 1, '#description' => 1 ) === $unknown, json_encode( $unknown ) );
check( 'approximate variable', '%excerpt%' === $convert( '#post_content' ) && array( '#post_content' => 1 ) === $differs );
check( 'a longer name is not cut', '%excerpt_only%!' === $convert( '#post_excerpt_only!' ) );

/* ── Fixtures ── */
function row( int $id, array $values ): array {
	return $values + array( 'id' => $id, 'post_id' => $id, 'robots_default' => 1, 'twitter_use_og' => 1, 'title' => null, 'description' => null );
}
function fixtures( int $posts = 6 ): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins'] = array( 'all-in-one-seo-pack/all_in_one_seo_pack.php' );
	$o['aioseo_options'] = json_encode( array(
		'webmasterTools' => array( 'google' => 'g-1', 'bing' => '', 'miscellaneousVerification' => '<meta name="x-verify" content="1">' ),
		'searchAppearance' => array(
			'global' => array( 'separator' => '&#8211;', 'siteTitle' => '#site_title #separator_sa #tagline', 'metaDescription' => 'Home', 'schema' => array( 'siteRepresents' => 'organization', 'organizationName' => 'Acme', 'organizationLogo' => 'https://example.test/up/7.jpg', 'websiteName' => '#site_title', 'phone' => '+1' ) ),
			'archives' => array( 'author' => array( 'show' => false ) ),
			'advanced' => array( 'removeCategoryBase' => true ),
		),
		'social' => array(
			'facebook' => array( 'general' => array( 'enable' => true, 'defaultImagePosts' => 'https://example.test/up/9.jpg' ), 'homePage' => array( 'title' => 'OG home' ) ),
			'twitter' => array( 'general' => array( 'defaultCardType' => 'summary' ) ),
			'profiles' => array( 'urls' => array( 'twitterUrl' => 'https://x.com/acme', 'facebookPageUrl' => 'https://facebook.com/acme' ), 'additionalUrls' => "https://a.example\nhttps://b.example" ),
		),
		'sitemap' => array( 'general' => array( 'linksPerIndex' => 500, 'postTypes' => array( 'all' => false, 'included' => array( 'post', 'page' ) ), 'advancedSettings' => array( 'excludePosts' => array( '{"type":"post","value":5}', 8 ) ) ) ),
		'tools' => array( 'robots' => array( 'enable' => true, 'rules' => array( '{"userAgent":"*","directive":"disallow","fieldValue":"/private/"}', '{"userAgent":"BadBot","directive":"disallow","fieldValue":"/"}', 'broken' ) ) ),
		'breadcrumbs' => array( 'separator' => '&raquo;', 'archiveFormat' => 'Archive of #breadcrumb_archive_post_type_name', 'showCurrentItem' => false ),
	) );
	$o['aioseo_options_dynamic'] = json_encode( array( 'searchAppearance' => array(
		'postTypes' => array(
			'post' => array( 'title' => '#post_title | #taxonomy_title', 'metaDescription' => '#post_excerpt', 'schemaType' => 'Article', 'articleType' => 'NewsArticle' ),
			'page' => array( 'show' => false, 'title' => '#post_title', 'metaDescription' => '' ),
			'attachment' => array( 'redirectAttachmentUrls' => 'attachment_parent' ),
		),
		'taxonomies' => array( 'category' => array( 'advanced' => array( 'robotsMeta' => array( 'default' => false, 'noindex' => false, 'nofollow' => true, 'maxSnippet' => 20 ) ) ) ),
	) ) );
	$o['aioseo_options_localized'] = array( 'searchAppearance_global_metaDescription' => 'Home translated' );

	for ( $i = 1; $i <= $posts; $i++ ) {
		Site::$posts[ $i ] = new WP_Post( array( 'ID' => $i, 'post_title' => "Post $i", 'post_name' => "post-$i" ) );
		Site::$tables['aioseo_posts'][ $i ] = row( $i, array( 'title' => "Title $i #separator_sa #site_title" ) );
	}
	Site::$tables['aioseo_posts'][1] = row( 1, array(
		'title' => '#post_title #taxonomy_title', 'description' => 'Desc 50 % #site_title #not_a_tag_x', 'canonical_url' => 'https://example.test/c/',
		'robots_default' => 0, 'robots_noindex' => 1, 'robots_nofollow' => 0, 'robots_noarchive' => 1, 'robots_max_snippet' => -1, 'robots_max_imagepreview' => 'standard',
		'focus_keyword' => 'main', 'additional_keywords' => '[{"word":"second","score":1}]', 'primary_term' => '{"category":2}', 'pillar_content' => 1,
		'og_title' => 'OG', 'og_image_type' => 'custom_image', 'og_image_custom_url' => 'https://cdn.example/og.jpg',
		'twitter_use_og' => 0, 'twitter_title' => 'TW', 'twitter_card' => 'summary',
		'schema' => '{"graphs":[{"graphName":"AboutPage"},{"graphName":"Product"},{"graphName":"FAQPage","properties":{"questions":[{"question":"Q?","answer":"A"}]}}]}',
	) );
	Site::$tables['aioseo_posts'][2] = row( 2, array( 'robots_default' => 0 ) );
	Site::$tables['aioseo_posts'][3] = row( 3, array( 'twitter_title' => 'ignored', 'twitter_use_og' => 1, 'schema' => '{broken', 'keyphrases' => '{"focus":{"keyphrase":"legacy"}}', 'primary_term' => 'nonsense' ) );
	Site::$tables['aioseo_posts'][99] = row( 99, array( 'title' => 'Deleted post' ) );

	Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'name' => 'News', 'taxonomy' => 'category' ) );
	Site::$tables['aioseo_terms'][1] = array( 'id' => 1, 'term_id' => 1, 'title' => '#taxonomy_title #separator_sa', 'robots_default' => 0, 'robots_noindex' => 1 );
	Site::$users[1] = new WP_User( array( 'ID' => 1 ) );
	Site::$meta['user'][1] = array( 'aioseo_twitter_url' => 'https://x.com/me' );
	Site::$tables['aioseo_redirects'] = array(
		1 => array( 'id' => 1, 'source_url' => '/old', 'target_url' => '/new', 'type' => 301, 'regex' => 0, 'enabled' => 1 ),
		2 => array( 'id' => 2, 'source_url' => '^news/(.*)', 'target_url' => '/blog/$1', 'type' => 302, 'regex' => 1, 'enabled' => 0 ),
		3 => array( 'id' => 3, 'source_url' => '/gone', 'target_url' => '', 'type' => 410, 'regex' => 0, 'enabled' => 1 ),
		4 => array( 'id' => 4, 'source_url' => '/cond', 'target_url' => '/x', 'type' => 301, 'regex' => 0, 'enabled' => 1, 'custom_rules' => '[{"type":"ip"}]' ),
	);
}

function run_all( bool $dry = false, array $options = array() ): array {
	$state = Runner::start( array( SLUG ), $dry, $options ? array( SLUG => $options ) : array() );
	if ( is_wp_error( $state ) ) { check( 'run starts', false, $state->get_error_message() ); exit( 1 ); }
	do { $state = Runner::step(); } while ( 'running' === $state['status'] );
	return $state;
}
$per = static fn( array $state ) => $state['per_source'][ SLUG ];
$seo = static function ( string $type, int $id ): array {
	$value = get_metadata( $type, $id, '_uxstudio_seo', true );
	return is_array( $value ) ? $value : array();
};
$tables = static fn() => serialize( array( Site::$tables['aioseo_posts'] ?? null, Site::$tables['aioseo_terms'] ?? null, Site::$options['aioseo_options'] ?? null ) );

fixtures();
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $per( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $per( $state )['errors'] ?? array() ) );

$source = $tables();
$state  = run_all();
$run    = $state['id'];
check( 'real run finishes without errors', 'done' === $per( $state )['status'] && empty( $per( $state )['errors'] ), json_encode( $per( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
check( 'output stays off, source untouched', empty( $o['enabled'] ) && $source === $tables() );
check( 'separator and paged switches', "\u{2013}" === ( $t['separator'] ?? '' ) && true === ( $t['noindex_paged'] ?? false ) && false === ( $t['noindex_protected'] ?? null ), json_encode( $t ) );
check( 'post template: category on a single content', str_starts_with( $t['pt']['post']['title'] ?? '', '%title% | %category%' ) && 'NewsArticle' === ( $t['pt']['post']['schema'] ?? '' ), json_encode( $t['pt']['post'] ?? null ) );
check( 'hidden type, empty description falls back to the excerpt', false === ( $t['pt']['page']['robots']['index'] ?? null ) && '%excerpt%' === ( $t['pt']['page']['description'] ?? '%excerpt%' ), json_encode( $t['pt']['page'] ?? null ) );
check( 'effective default of a type without stored values', str_starts_with( $t['pt']['movie']['title'] ?? '', '%title% %sep% %sitename%' ) && str_starts_with( $t['archive']['movie']['title'] ?? '', '%title% %sep% %sitename%' ) && str_starts_with( $t['tax']['genre']['title'] ?? '', '%term% %sep% %sitename%' ), json_encode( $t ) );
check( 'taxonomy robots', true === ( $t['tax']['category']['robots']['index'] ?? null ) && false === ( $t['tax']['category']['robots']['follow'] ?? null ) && 20 === ( $t['tax']['category']['robots']['max_snippet'] ?? 0 ), json_encode( $t['tax']['category'] ?? null ) );
check( 'home with translated description and social title', 'Home translated' === ( $t['home']['description'] ?? '' ) && 'OG home' === ( $t['home']['og_title'] ?? '' ) && ! isset( $t['home']['robots'] ), json_encode( $t['home'] ?? null ) );
check( 'author archive hidden', false === ( $t['author']['robots']['index'] ?? null ) );
check( 'social and verification', 9 === ( $o['social']['default_image_id'] ?? 0 ) && 'summary' === ( $o['social']['twitter_card'] ?? '' ) && 'acme' === ( $o['social']['twitter_site'] ?? '' ) && 'g-1' === ( $o['verification']['google'] ?? '' ) && str_contains( $o['verification']['custom'] ?? '', 'x-verify' ), json_encode( array( $o['social'] ?? null, $o['verification'] ?? null ) ) );
check( 'entity', 'Acme' === ( $o['entity']['name'] ?? '' ) && 7 === ( $o['entity']['logo_id'] ?? 0 ) && '+1' === ( $o['entity']['phone'] ?? '' ) && ! isset( $o['entity']['site_name'] ) && 4 === count( $o['entity']['profiles'] ?? array() ), json_encode( $o['entity'] ?? null ) );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'breadcrumbs', "\u{00BB}" === ( $d['breadcrumbs']['separator'] ?? '' ) && 'Archive of %s' === ( $d['breadcrumbs']['prefix_archive'] ?? '' ) && true === ( $d['breadcrumbs']['hide_current'] ?? false ), json_encode( $d['breadcrumbs'] ?? null ) );
check( 'addresses and the default feed footer', true === ( $d['urls']['strip_category_base'] ?? false ) && 'parent' === ( $d['urls']['attachment_redirect'] ?? '' ) && 'The post %postlink% first appeared on %bloglink%.' === ( $d['urls']['rss_after'] ?? '' ), json_encode( $d['urls'] ?? null ) );
check( 'sitemap', 500 === ( $d['sitemap']['per_page'] ?? 0 ) && array( 'movie' ) === ( $d['sitemap']['excluded_types'] ?? null ) && '5,8' === ( $d['sitemap']['exclude_posts'] ?? '' ) && false === ( $d['sitemap']['authors'] ?? null ), json_encode( $d['sitemap'] ?? null ) );
$robots = (string) ( $d['robots']['content'] ?? '' );
check( 'own robots rules added to the WordPress ones', str_contains( $robots, 'Disallow: /private/' ) && str_contains( $robots, 'wp-admin' ) && str_contains( $robots, "User-agent: BadBot\nDisallow: /" ), $robots );

$m = $seo( 'post', 1 );
check( 'post data', '%title% %category%' === $m['title'] && 'Desc 50 % %sitename% #not_a_tag_x' === $m['description'] && 'https://example.test/c/' === $m['canonical'] && array( 'main', 'second' ) === $m['keywords'] && 2 === $m['primary']['category'] && true === $m['pillar'], json_encode( $m ) );
check( 'own robots', false === $m['robots']['index'] && true === $m['robots']['follow'] && true === $m['robots']['noarchive'] && 'standard' === $m['robots']['max_image_preview'] && ! isset( $m['robots']['max_snippet'] ), json_encode( $m['robots'] ) );
check( 'social data', 'OG' === $m['og']['title'] && 'https://cdn.example/og.jpg' === $m['og']['image_url'] && 'TW' === $m['x']['title'] && false === $m['x']['use_og'] && 'summary' === $m['x']['card'], json_encode( array( $m['og'] ?? null, $m['x'] ?? null ) ) );
check( 'page type and FAQ schema', array( 'AboutPage', 'FAQPage' ) === array_column( $m['schema'], 'type' ), json_encode( $m['schema'] ?? null ) );
check( 'custom robots without noindex force indexing', true === ( $seo( 'post', 2 )['robots']['index'] ?? null ) && true === $seo( 'post', 2 )['robots']['follow'] );
check( 'default robots and unused X values are not taken', array( 'keywords' => array( 'legacy' ) ) === $seo( 'post', 3 ), json_encode( $seo( 'post', 3 ) ) );
check( 'term data', '%term% %sep%' === ( $seo( 'term', 1 )['title'] ?? '' ) && false === ( $seo( 'term', 1 )['robots']['index'] ?? null ), json_encode( $seo( 'term', 1 ) ) );
check( 'authors have nothing to move', array() === $seo( 'user', 1 ) );

$red = array_column( array_values( Site::$tables['uxstudio_redirects'] ?? array() ), null, 'source' );
check( 'redirects: plain, regex, gone, no conditional one', 3 === count( $red ) && '/new' === ( $red['/old']['target'] ?? '' ) && isset( $red['^/news/(.*)'] ) && 410 === ( $red['/gone']['code'] ?? 0 ), json_encode( $red ) );

$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && 0 === MigrationMap::count_of_run( $again['id'] ) && 3 === count( Site::$tables['uxstudio_redirects'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', array() === $seo( 'post', 1 ) && array() === $seo( 'term', 1 ) && empty( Site::$tables['uxstudio_redirects'] ) );

SourceRegistry::get( SLUG )->forget();
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness', str_contains( $report['premium-redirects']['detail'] ?? '', 'not verified' ) && 1 === ( $report['schema-custom']['count'] ?? 0 ) && isset( $report['terms-unverified'], $report['behaviour'] ), json_encode( array_keys( $report ) ) );

/* ── Values of UX1 Studio are kept ── */
fixtures( 4 );
Site::$meta['post'][4]['_uxstudio_seo'] = array( 'title' => 'Ours', 'source' => 'manual' );
Site::$options['uxstudio_seo'] = array( 'titles' => array( 'separator' => '|' ) );
run_all();
check( 'own values win', 'Ours' === $seo( 'post', 4 )['title'] && '|' === get_option( 'uxstudio_seo' )['titles']['separator'] );
run_all( false, array( 'replace' => true ) );
check( 'replace takes the old ones', str_starts_with( $seo( 'post', 4 )['title'], 'Title 4' ) && "\u{2013}" === get_option( 'uxstudio_seo' )['titles']['separator'] );

/* ── Missing and damaged data ── */
fixtures( 2 );
unset( Site::$tables['aioseo_posts'], Site::$tables['aioseo_terms'], Site::$tables['aioseo_redirects'] );
Site::$options['aioseo_options_dynamic'] = '{broken';
Site::$options['aioseo_options_localized'] = 'x';
Site::$meta['post'][2] = array( '_aioseo_title' => '#post_title backup' );
$state = run_all();
check( 'no tables, damaged option: the backup meta is used', 'done' === $per( $state )['status'] && empty( $per( $state )['errors'] ) && '%title% backup' === ( $seo( 'post', 2 )['title'] ?? '' ), json_encode( $per( $state )['errors'] ?? array() ) );
Site::reset();
$source = SourceRegistry::get( SLUG );
$source->forget();
check( 'nothing stored, nothing built', array() === $source->normalized_settings() );

/* ── FAQ data only after Pro ── */
fixtures( 1 );
$source = SourceRegistry::get( SLUG );
$source->forget();
unset( Site::$tables['aioseo_terms'] );
$source->activate( 'seo', array(), array( 'output' => array() ) );
check( 'free version: no FAQ data', false === get_option( Aioseo::FAQ_OPTION ) );
Site::$options['active_plugins'][] = 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php';
$source->activate( 'seo', array(), array( 'output' => array() ) );
check( 'Pro: FAQ data on', 1 === get_option( Aioseo::FAQ_OPTION ) );

/* ── Compatibility ── */
Aioseo::register();
check( 'blocks, shortcodes, functions', isset( WP_Block_Type_Registry::$blocks['aioseo/faq'], WP_Block_Type_Registry::$blocks['aioseo/table-of-contents'], WP_Block_Type_Registry::$blocks['aioseo/breadcrumbs'] ) && shortcode_exists( 'aioseo_breadcrumbs' ) && shortcode_exists( 'aioseo_html_sitemap' ) && function_exists( 'aioseo_breadcrumbs' ) && function_exists( 'aioseo_html_sitemap' ) );
check( 'table of contents', '<div class="wp-block-aioseo-table-of-contents"><ul><li><a class="aioseo-toc-item" href="#a">Edited</a><ul><li><a class="aioseo-toc-item" href="#b">B</a></li></ul></li></ul></div>' === Aioseo::toc( array( 'headings' => array( array( 'anchor' => 'a', 'content' => 'A', 'editedContent' => 'Edited', 'headings' => array( array( 'anchor' => 'b', 'content' => 'B' ) ) ), array( 'hidden' => true ) ) ) ) );
check( 'hidden FAQ block', '' === Aioseo::faq( array( 'hidden' => true ), '<p>x</p>' ) && '<p>x</p>' === Aioseo::faq( array(), '<p>x</p>' ) );
$content = '<!-- wp:aioseo/faq {"question":"Why?"} --><div class="wp-block-aioseo-faq"><h3 class="aioseo-faq-block-question">Why?</h3><div class="aioseo-faq-block-answer"><p>Because.</p></div></div><!-- /wp:aioseo/faq -->';
$graph   = Aioseo::schema_graph( array(), \UxStudio\Seo\Context::for_post( 1 ) );
Site::$posts[1]->post_content = $content;
$graph = Aioseo::schema_graph( array(), \UxStudio\Seo\Context::for_post( 1 ) );
check( 'FAQPage from the block', 'FAQPage' === ( $graph[0]['@type'] ?? '' ) && 'Why?' === $graph[0]['mainEntity'][0]['name'] && 'Because.' === $graph[0]['mainEntity'][0]['acceptedAnswer']['text'], json_encode( $graph ) );

finish();
