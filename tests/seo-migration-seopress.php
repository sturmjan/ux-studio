<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from SEOPress: variables, settings, post and term meta, redirects (standalone rules and options of the
 * paid version are NOT verified against a real install), rollback, second run, damaged data, compatibility.
 * No WordPress, no database:
 *
 *   php tests/seo-migration-seopress.php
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
use UxStudio\Seo\Compat\Foreign\Seopress;
use UxStudio\Seo\Compat\VariableConverter;

const SLUG = 'wp-seopress';

/** The queries of the source which the shared fake does not answer. */
final class SpWpdb {
	public function __construct( private FakeWpdb $inner ) {}
	public function __get( $name ) { return $this->inner->$name; }
	public function __isset( $name ) { return isset( $this->inner->$name ); }
	public function get_results( $sql, $output = null ) { return $this->inner->get_results( $sql, $output ); }
	public function __call( $name, $args ) { return $this->inner->$name( ...$args ); }
	public function get_var( $sql ) {
		if ( preg_match( "/^SELECT COUNT\(DISTINCT post_id\) FROM wp_postmeta WHERE meta_key IN \((.*)\) AND meta_value <> ''$/", $sql, $m ) ) {
			$keys = array_map( static fn( $k ) => trim( $k, " '" ), explode( ',', $m[1] ) );
			return count( array_filter( Site::$meta['post'] ?? array(), static fn( $have ) => (bool) array_filter( array_intersect_key( $have, array_flip( $keys ) ) ) ) );
		}
		return $this->inner->get_var( $sql );
	}
}
$GLOBALS['wpdb'] = new SpWpdb( $GLOBALS['wpdb'] );

final class WP_Block_Type_Registry {
	public static array $blocks = array();
	public static function get_instance(): self { static $i; return $i ??= new self(); }
	public function is_registered( $name ): bool { return isset( self::$blocks[ $name ] ); }
}
function register_block_type( $name, array $args = array() ) { WP_Block_Type_Registry::$blocks[ $name ] = $args; }
function shortcode_exists( $code ) { return isset( Site::$shortcodes[ $code ] ); }
function add_shortcode( $code, $cb ) { Site::$shortcodes[ $code ] = $cb; }
function get_plugins() { return array( 'wp-seopress/seopress.php' => array( 'Name' => 'SEOPress' ) ); }
function get_post_types( $args = array() ) { return array( 'post' => 'post', 'page' => 'page', 'movie' => 'movie' ); }
function get_taxonomies( $args = array() ) { return array( 'category' => 'category', 'genre' => 'genre' ); }
function get_post_type_object( $type ) { return (object) array( 'has_archive' => 'movie' === $type ); }
function get_post_status( $id ) { return get_post( $id )->post_status ?? false; }
function get_term_link( $term ) { return 'https://example.test/category/t' . (int) $term . '/'; }
function wp_get_attachment_url( $id ) { return 'https://example.test/up/' . (int) $id . '.jpg'; }
function attachment_url_to_postid( $url ) { return preg_match( '#/up/(\d+)\.jpg$#', $url, $m ) ? (int) $m[1] : 0; }
function wp_get_attachment_image( $id, $size = '' ) { return '<img src="x' . (int) $id . '">'; }
function parse_blocks( string $content ): array {
	preg_match_all( '#<!-- wp:([a-z0-9/\-]+)(?: (\{.*?\}))? -->(.*?)<!-- /wp:\1 -->#s', $content, $m, PREG_SET_ORDER );
	return array_map( static fn( $b ) => array( 'blockName' => $b[1], 'attrs' => json_decode( $b[2], true ) ?: array(), 'innerBlocks' => array(), 'innerHTML' => $b[3] ), $m );
}

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

/* ── Variables ── */
$unknown = array();
$differs = array();
$convert = static function ( string $text ) use ( &$unknown, &$differs ): string {
	return VariableConverter::convert( $text, 'seopress', $unknown, $differs );
};
check( 'variables', '%title% %sep% %sitename%' === $convert( '%%post_title%% %%sep%% %%sitetitle%%' ) && '%customfield(my-Key)% %customterm(genre)%' === $convert( '%%_cf_my-Key%% %%_ct_genre%%' ) && '"%search_query%" %term_description%' === $convert( '%%search_keywords%% %%_category_description%%' ) && ! $unknown && ! $differs, json_encode( array( $unknown, $differs ) ) );
$plain = 'Sale 50 % off 100%% #hashtag {{ x }} %title%';
check( 'ordinary text is left alone', $plain === $convert( $plain ) && ! $unknown, $convert( $plain ) );
check( 'unknown token stays and is counted', '%%_ucf_job%% %%nope%%' === $convert( '%%_ucf_job%% %%nope%%' ) && array( '%%_ucf_job%%' => 1, '%%nope%%' => 1 ) === $unknown, json_encode( $unknown ) );
check( 'bare page number', '%page%' === $convert( '%%current_pagination%%' ) && array( '%%current_pagination%%' => 1 ) === $differs );

/* ── Fixtures ── */
function fixtures( int $posts = 6 ): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins'] = array( 'wp-seopress/seopress.php' );
	$o['seopress_toggle'] = array( 'toggle-titles' => '1', 'toggle-social' => '1', 'toggle-xml-sitemap' => '1', 'toggle-advanced' => '1', 'toggle-robots' => '1' );
	$o['seopress_titles_option_name'] = array(
		'seopress_titles_sep' => '|',
		'seopress_titles_home_site_title' => '%%sitetitle%% %%sep%% %%tagline%%',
		'seopress_titles_home_site_desc' => 'Welcome',
		'seopress_titles_single_titles' => array(
			'post' => array( 'title' => '%%post_title%% %%sep%% %%post_category%%' ),
			'page' => array( 'noindex' => '1', 'title' => '%%post_title%%' ),
		),
		'seopress_titles_tax_titles' => array( 'category' => array( 'title' => '%%_category_title%%', 'nofollow' => '1' ) ),
		'seopress_titles_archives_author_noindex' => '1',
		'seopress_titles_archives_author_disable' => '1',
		'seopress_titles_archives_404_title' => 'Not found %%sep%% %%sitetitle%%',
		'seopress_titles_archives_search_title_noindex' => '1',
		'seopress_titles_attachments_noindex' => '1',
		'seopress_titles_paged_noindex' => '1',
	);
	$o['seopress_social_option_name'] = array(
		'seopress_social_facebook_og' => '1', 'seopress_social_twitter_card' => '1', 'seopress_social_twitter_card_img_size' => 'large',
		'seopress_social_facebook_img' => 'https://example.test/up/9.jpg', 'seopress_social_accounts_twitter' => '@acme',
		'seopress_social_accounts_facebook' => 'https://facebook.com/acme', 'seopress_social_knowledge_type' => 'Organization',
		'seopress_social_knowledge_name' => 'Acme', 'seopress_social_knowledge_img' => 'https://example.test/up/7.jpg',
		'seopress_social_knowledge_locality' => 'Town', 'seopress_social_accounts_extra' => "https://a.example",
	);
	$o['seopress_advanced_option_name'] = array( 'seopress_advanced_advanced_google' => 'g-1', 'seopress_advanced_advanced_seznam' => 's-1', 'seopress_advanced_advanced_category_url' => '1', 'seopress_advanced_advanced_attachments' => '1', 'seopress_advanced_advanced_replytocom' => '1' );
	$o['seopress_xml_sitemap_option_name'] = array( 'seopress_xml_sitemap_general_enable' => '1', 'seopress_xml_sitemap_img_enable' => '1', 'seopress_xml_sitemap_post_types_list' => array( 'post' => array( 'include' => '1' ), 'page' => array( 'include' => '1' ) ) );
	$o['seopress_instant_indexing_option_name'] = array( 'seopress_instant_indexing_bing_api_key' => 'abcdef0123456789abcdef0123456789' );

	for ( $i = 1; $i <= $posts; $i++ ) {
		Site::$posts[ $i ] = new WP_Post( array( 'ID' => $i, 'post_title' => "Post $i", 'post_name' => "post-$i", 'post_status' => 'publish' ) );
		Site::$meta['post'][ $i ] = array( '_seopress_titles_title' => "Title $i %%sep%% %%sitetitle%%" );
	}
	Site::$meta['post'][1] = array(
		'_seopress_titles_title' => '%%post_title%%', '_seopress_titles_desc' => 'Desc 50 % %%sitename%%', '_seopress_robots_canonical' => 'https://example.test/c/',
		'_seopress_robots_index' => 'yes', '_seopress_robots_snippet' => 'yes', '_seopress_robots_imageindex' => 'yes',
		'_seopress_analysis_target_kw' => 'main, second', '_seopress_robots_primary_cat' => '2', '_seopress_robots_primary_term_genre' => '5', '_seopress_robots_breadcrumbs' => 'Crumb',
		'_seopress_social_fb_title' => 'OG', '_seopress_social_fb_img' => 'https://cdn.example/og.jpg', '_seopress_social_twitter_title' => 'TW',
		'_seopress_pro_schemas_manual' => 'a:0:{}',
	);
	Site::$meta['post'][2] = array( '_seopress_robots_index' => 'index', '_seopress_robots_follow' => 'yes' );
	Site::$meta['post'][3] = array( '_seopress_redirections_enabled' => 'yes', '_seopress_redirections_value' => '/target' );
	Site::$meta['post'][4] = array( '_seopress_redirections_type' => '410' );
	Site::$meta['post'][5] = array( '_seopress_redirections_enabled' => 'yes', '_seopress_redirections_value' => '/x', '_seopress_redirections_logged_status' => 'only_logged_in' );
	Site::$posts[20] = new WP_Post( array( 'ID' => 20, 'post_type' => 'seopress_404', 'post_title' => '^news/(.*)', 'post_status' => 'publish' ) );
	Site::$meta['post'][20] = array( '_seopress_redirections_type' => '302', '_seopress_redirections_value' => '/blog/$1', '_seopress_redirections_enabled_regex' => 'yes' );
	Site::$posts[21] = new WP_Post( array( 'ID' => 21, 'post_type' => 'seopress_404', 'post_title' => 'log-entry', 'post_status' => 'publish' ) );
	Site::$meta['post'][21] = array( '_seopress_redirections_logged_status' => 'both' );

	Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'name' => 'News', 'taxonomy' => 'category' ) );
	Site::$meta['term'][1] = array( '_seopress_titles_title' => '%%term_title%% %%sep%%', '_seopress_robots_index' => 'yes', '_seopress_redirections_enabled' => 'yes', '_seopress_redirections_type' => '301', '_seopress_redirections_value' => 'https://example.test/n/' );
	Site::$users[1] = new WP_User( array( 'ID' => 1 ) );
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

fixtures();
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $per( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $per( $state )['errors'] ?? array() ) );

$state = run_all();
$run   = $state['id'];
check( 'real run finishes without errors', 'done' === $per( $state )['status'] && empty( $per( $state )['errors'] ), json_encode( $per( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
check( 'output stays off', empty( $o['enabled'] ) );
check( 'separator and switches', '|' === ( $t['separator'] ?? '' ) && true === ( $t['noindex_paged'] ?? false ) && true === ( $t['noindex_protected'] ?? true ) && true === ( $t['noindex_search'] ?? true ), json_encode( $t ) );
check( 'post templates, excerpt as the default description', '%title% %sep% %category%' === ( $t['pt']['post']['title'] ?? '' ) && '%excerpt%' === ( $t['pt']['post']['description'] ?? '%excerpt%' ) && false === ( $t['pt']['page']['robots']['index'] ?? null ), json_encode( $t['pt'] ?? null ) );
check( 'taxonomy templates and robots', '%term%' === ( $t['tax']['category']['title'] ?? '' ) && false === ( $t['tax']['category']['robots']['follow'] ?? null ), json_encode( $t['tax'] ?? null ) );
check( 'home, author, 404', '%sitename% %sep% %sitedesc%' === ( $t['home']['title'] ?? '' ) && 'Welcome' === ( $t['home']['description'] ?? '' ) && false === ( $t['author']['robots']['index'] ?? null ) && 'Not found %sep% %sitename%' === ( $t['error404']['title'] ?? '' ), json_encode( $t ) );
check( 'social and verification', 9 === ( $o['social']['default_image_id'] ?? 0 ) && 'summary_large_image' === ( $o['social']['twitter_card'] ?? 'summary_large_image' ) && 'acme' === ( $o['social']['twitter_site'] ?? '' ) && 'g-1' === ( $o['verification']['google'] ?? '' ) && str_contains( $o['verification']['custom'] ?? '', 'seznam-wmt' ), json_encode( array( $o['social'] ?? null, $o['verification'] ?? null ) ) );
check( 'entity', 'Acme' === ( $o['entity']['name'] ?? '' ) && 7 === ( $o['entity']['logo_id'] ?? 0 ) && 'Town' === ( $o['entity']['address']['city'] ?? '' ) && 3 === count( $o['entity']['profiles'] ?? array() ), json_encode( $o['entity'] ?? null ) );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'addresses', true === ( $d['urls']['strip_category_base'] ?? false ) && true === ( $d['urls']['disable_author'] ?? false ) && true === ( $d['urls']['remove_replytocom'] ?? false ) && 'parent' === ( $d['urls']['attachment_redirect'] ?? '' ), json_encode( $d['urls'] ?? null ) );
check( 'sitemap', array( 'movie' ) === ( $d['sitemap']['excluded_types'] ?? null ) && array( 'category', 'genre' ) === ( $d['sitemap']['excluded_taxonomies'] ?? null ) && false === ( $d['sitemap']['authors'] ?? null ), json_encode( $d['sitemap'] ?? null ) );
check( 'IndexNow key', 'abcdef0123456789abcdef0123456789' === get_option( 'uxstudio_indexnow_key' ), json_encode( get_option( 'uxstudio_indexnow_key' ) ) );

$m = $seo( 'post', 1 );
check( 'post data', '%title%' === $m['title'] && 'Desc 50 % %sitename%' === $m['description'] && 'https://example.test/c/' === $m['canonical'] && array( 'main', 'second' ) === $m['keywords'] && 2 === $m['primary']['category'] && 5 === $m['primary']['genre'] && 'Crumb' === $m['breadcrumb'], json_encode( $m ) );
check( 'robots', false === $m['robots']['index'] && true === $m['robots']['nosnippet'] && true === $m['robots']['noimageindex'], json_encode( $m['robots'] ?? null ) );
check( 'social data, X not filled from Facebook', 'OG' === $m['og']['title'] && 'https://cdn.example/og.jpg' === $m['og']['image_url'] && 'TW' === $m['x']['title'] && false === $m['x']['use_og'], json_encode( array( $m['og'] ?? null, $m['x'] ?? null ) ) );
check( 'forced index and nofollow', true === ( $seo( 'post', 2 )['robots']['index'] ?? null ) && false === ( $seo( 'post', 2 )['robots']['follow'] ?? null ) );
check( 'term data', '%term% %sep%' === ( $seo( 'term', 1 )['title'] ?? '' ) && false === ( $seo( 'term', 1 )['robots']['index'] ?? null ), json_encode( $seo( 'term', 1 ) ) );
check( 'redirect records are no content', array() === $seo( 'post', 20 ) && array() === $seo( 'post', 3 ) && array() === $seo( 'user', 1 ) );

$red = array_column( array_values( Site::$tables['uxstudio_redirects'] ?? array() ), null, 'source' );
check( 'redirects: post, gone, regex rule, term; not the conditional one and the log', 4 === count( $red ) && '/target' === ( $red['/post-3/']['target'] ?? '' ) && 410 === ( $red['/post-4/']['code'] ?? 0 ) && isset( $red['^/news/(.*)'] ), json_encode( $red ) );

$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && 0 === MigrationMap::count_of_run( $again['id'] ) && 4 === count( Site::$tables['uxstudio_redirects'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', array() === $seo( 'post', 1 ) && array() === $seo( 'term', 1 ) && empty( Site::$tables['uxstudio_redirects'] ), json_encode( array( $seo( 'post', 1 ), $seo( 'term', 1 ), Site::$tables['uxstudio_redirects'] ?? null ) ) );

SourceRegistry::get( SLUG )->forget();
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness', 1 === ( $report['schema-custom']['count'] ?? 0 ) && isset( $report['behaviour'] ) && ! isset( $report['premium-unverified'] ), json_encode( array_keys( $report ) ) );

/* ── Values of UX1 Studio are kept ── */
fixtures( 6 );
Site::$meta['post'][6]['_uxstudio_seo'] = array( 'title' => 'Ours', 'source' => 'manual' );
Site::$options['uxstudio_seo'] = array( 'titles' => array( 'separator' => '*' ) );
run_all();
check( 'own values win', 'Ours' === $seo( 'post', 6 )['title'] && '*' === get_option( 'uxstudio_seo' )['titles']['separator'] );
run_all( false, array( 'replace' => true ) );
check( 'replace takes the old ones', str_starts_with( $seo( 'post', 6 )['title'], 'Title 6' ) && '|' === get_option( 'uxstudio_seo' )['titles']['separator'] );

/* ── Missing and damaged data ── */
fixtures( 2 );
Site::$options['seopress_titles_option_name'] = 'broken';
Site::$options['seopress_social_option_name'] = false;
Site::$options['seopress_toggle'] = 'x';
Site::$meta['post'][2] = array( '_seopress_titles_title' => array( 'x' ), '_seopress_titles_desc' => 'Kept', '_seopress_robots_primary_cat' => 'none' );
$state = run_all();
check( 'damaged data does not stop the run', 'done' === $per( $state )['status'] && empty( $per( $state )['errors'] ) && 'Kept' === ( $seo( 'post', 2 )['description'] ?? '' ), json_encode( array( $per( $state )['errors'] ?? array(), $seo( 'post', 2 ) ) ) );
Site::reset();
$source = SourceRegistry::get( SLUG );
$source->forget();
check( 'nothing stored, nothing built', array() === $source->normalized_settings() );

/* ── PRO ── */
fixtures( 1 );
$source = SourceRegistry::get( SLUG );
$source->forget();
$source->activate( 'seo', array(), array( 'output' => array() ) );
check( 'free version: no flag', false === get_option( Seopress::PRO_OPTION ) );
Site::$options['seopress_pro_option_name'] = array( 'seopress_breadcrumbs_enable' => '1', 'seopress_breadcrumbs_separator' => '&raquo;', 'seopress_robots_enable' => '1', 'seopress_robots_file' => "User-agent: *\nDisallow: /p/", 'seopress_rss_after_html' => 'Via %%sitetitle%%' );
$source->forget();
$source->activate( 'seo', array(), array( 'output' => array() ) );
check( 'PRO: flag on', 1 === get_option( Seopress::PRO_OPTION ) );
run_all();
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'PRO settings', "\u{00BB}" === ( $d['breadcrumbs']['separator'] ?? '' ) && str_contains( $d['robots']['content'] ?? '', '/p/' ) && 'Via %sitename%' === ( $d['urls']['rss_after'] ?? '' ), json_encode( $d ) );

/* ── Compatibility ── */
Seopress::register();
check( 'blocks, shortcodes, functions', isset( WP_Block_Type_Registry::$blocks['wpseopress/faq-block'], WP_Block_Type_Registry::$blocks['wpseopress/sitemap'] ) && shortcode_exists( 'seopress_html_sitemap' ) && function_exists( 'seopress_display_breadcrumbs' ) );
$faq = Seopress::legacy_faq( array( 'faqs' => array( array( 'question' => 'Why?', 'answer' => 'Because.' ), array() ), 'listStyle' => 'ul', 'titleWrapper' => 'script' ) );
check( 'legacy FAQ drawn from attributes', str_contains( $faq, '<li class="wpseopress-faq"><div class="wpseopress-faq-question">Why?</div>' ) && ! str_contains( $faq, '<script' ), $faq );
check( 'leaked structured data removed from the saved block', '<p>a</p>' === Seopress::faq( array(), '<p>a</p>{"@context":"https://schema.org","@type":"FAQPage","mainEntity":[{"@type":"Question"}]}' ) && '{"@context":"x","@type":"Other"}' === Seopress::faq( array(), '{"@context":"x","@type":"Other"}' ) );
$content = '<!-- wp:wpseopress/faq-block-v2 {"schema":{"mainEntity":[{"@type":"Question","name":"V2"}]}} --><div></div><!-- /wp:wpseopress/faq-block-v2 -->'
	. '<!-- wp:wpseopress/faq-block {"showFAQScheme":true,"faqs":[{"question":"Old","answer":"A"}]} --><div></div><!-- /wp:wpseopress/faq-block -->';
Site::$posts[1]->post_content = $content;
$graph = Seopress::schema_graph( array(), \UxStudio\Seo\Context::for_post( 1 ) );
check( 'FAQPage from both blocks', 'FAQPage' === ( $graph[0]['@type'] ?? '' ) && array( 'V2', 'Old' ) === array_column( $graph[0]['mainEntity'], 'name' ), json_encode( $graph ) );

finish();
