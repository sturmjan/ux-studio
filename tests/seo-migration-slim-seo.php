<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Migration from Slim SEO: settings, variables, posts, terms, redirects, rollback, second run, switched off
 * features, missing and broken data. Data shaped after the source of version 4.11.8, not after a real install.
 * No WordPress, no database:
 *
 *   php tests/seo-migration-slim-seo.php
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

const SLUG = 'slim-seo';

/** The queries of posts without a common key prefix, everything else goes to the shared fake. */
final class SlimWpdb {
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
	/** Former addresses, one row each: meta_id is the id of the post. */
	private static function old_links( int $after ): array {
		$out = array();
		foreach ( Site::$meta['post'] as $id => $meta ) {
			if ( $id > $after && '' !== (string) ( $meta['_ss_old_permalink'] ?? '' ) ) {
				$out[] = array( 'meta_id' => $id, 'post_id' => $id, 'meta_value' => $meta['_ss_old_permalink'] );
			}
		}
		return $out;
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
		if ( preg_match( '/SELECT meta_id, post_id, meta_value .* AND meta_id > (\d+) /', $sql, $m ) ) {
			return self::old_links( (int) $m[1] );
		}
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
$GLOBALS['wpdb'] = new SlimWpdb( $GLOBALS['wpdb'] );

function get_plugins() { return array( 'slim-seo/slim-seo.php' => array( 'Name' => 'Slim SEO', 'Version' => '4.11.8' ) ); }
function get_bloginfo( $key = 'name' ) { return 'description' === $key ? 'Tag line' : 'Blog'; }
function get_post_types( $args = array() ) { return array( 'post' => 'post', 'page' => 'page', 'book' => 'book', 'attachment' => 'attachment' ); }
function get_taxonomies( $args = array() ) { return array( 'category' => 'category', 'post_tag' => 'post_tag' ); }
function get_taxonomy( $name ) { return (object) array( 'labels' => (object) array( 'singular_name' => ucfirst( $name ) ), 'object_type' => array( 'post' ) ); }
function get_post_type_object( $name ) { return (object) array( 'name' => $name, 'has_archive' => 'book' === $name, 'labels' => (object) array( 'name' => ucfirst( $name ) . 's', 'singular_name' => ucfirst( $name ) ) ); }
function get_post_type_archive_link( $type ) { return "https://example.test/{$type}s/"; }
function get_term_link( $term ) { return 'https://example.test/category/t' . $term->term_id . '/'; }
function get_author_posts_url( $id ) { return 'https://example.test/author/u' . $id . '/'; }
function get_users( $args = array() ) { return array( 1 ); }
function current_theme_supports( $feature ) { return true; }
function get_theme_mod( $name ) { return 'custom_logo' === $name ? 70 : false; }
function attachment_url_to_postid( $url ) { return array( 'https://example.test/up/share.jpg' => 40, 'https://example.test/up/post.jpg' => 41 )[ $url ] ?? 0; }
function wp_get_attachment_url( $id ) { return array( 40 => 'https://example.test/up/share.jpg', 41 => 'https://example.test/up/post.jpg' )[ $id ] ?? false; }
function url_to_postid( $url ) { return str_contains( $url, '/taken' ) ? 2 : 0; }
if ( ! function_exists( 'untrailingslashit' ) ) { function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); } }

$tick = 0.0;
Budget::set_clock( static function () use ( &$tick ): float { return $tick += 0.4; } );
SettingsWriter::set_schema_resolver( static fn( string $m ) => null );

function fixtures(): void {
	Site::reset();
	$o = &Site::$options;
	$o['active_plugins']      = array( 'slim-seo/slim-seo.php' );
	$o['permalink_structure'] = '/%category%/%postname%/';
	$o['slim_seo']            = array(
		'home'                   => array( 'title' => '{{ site.title }} {{ sep }} home', 'facebook_image' => 'https://example.test/up/share.jpg' ),
		'post'                   => array( 'title' => '{{ post.title }} {{ sep }} {{ page }} {{ sep }} {{ site.title }}', 'description' => '{{ post.excerpt }} {{ nope.x }}' ),
		'book'                   => array( 'noindex' => 1 ),
		'book_archive'           => array( 'title' => '{{ post_type.labels.plural }} {{ current.year }}' ),
		'category'               => array( 'title' => '{{ term.name }} list' ),
		'author'                 => array( 'noindex' => 1 ),
		'default_facebook_image' => 'https://example.test/up/share.jpg',
		'default_twitter_image'  => 'https://elsewhere.example/t.jpg',
		'twitter_site'           => '@acme',
		'header_code'            => '<script></script>',
		'robots_txt_editable'    => 1,
		'robots_txt_content'     => "User-agent: *\nSitemap: https://example.test/sitemap.xml",
		'redirect_www'           => 'www-to-non',
		'case_sensitive'         => -1,
	);
	$o['ss_redirects']        = array(
		'a' => array( 'type' => 301, 'condition' => 'exact-match', 'from' => 'old', 'to' => 'new/', 'enable' => 1 ),
		'b' => array( 'type' => 302, 'condition' => 'start-with', 'from' => 'go', 'to' => 'https://other.example/', 'enable' => 0 ),
		'c' => array( 'type' => 301, 'condition' => 'regex', 'from' => '^blog/(.*)', 'to' => '$1', 'enable' => 1 ),
		'd' => array( 'type' => 410, 'condition' => 'contain', 'from' => 'dead', 'to' => '', 'enable' => 1 ),
		'e' => 'broken',
	);
	Site::$posts[1] = new WP_Post( array( 'ID' => 1, 'post_title' => 'Own', 'post_name' => 'one' ) );
	Site::$posts[2] = new WP_Post( array( 'ID' => 2, 'post_title' => 'Plain', 'post_name' => 'two' ) );
	Site::$posts[3] = new WP_Post( array( 'ID' => 3, 'post_title' => 'Moved', 'post_name' => 'three' ) );
	Site::$meta['post'][1] = array(
		'slim_seo'                        => array( 'title' => 'Custom {{ sep }} 50 % off', 'description' => 'Desc #tag {{ post.title }}', 'canonical' => 'https://example.test/elsewhere/', 'noindex' => 1, 'facebook_image' => 'https://example.test/up/post.jpg', 'twitter_image' => 'https://example.test/up/share.jpg' ),
		'_slim_seo_primary_term_category' => '2',
	);
	Site::$meta['post'][2] = array( 'slim_seo' => 'broken' );
	Site::$meta['post'][3] = array( '_ss_old_permalink' => 'former' );
	Site::$meta['post'][9] = array( 'slim_seo' => array( 'title' => 'Deleted post' ) );
	Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'name' => 'News' ) );
	Site::$terms[2] = new WP_Term( array( 'term_id' => 2, 'name' => 'Old' ) );
	Site::$meta['term'][1]['slim_seo'] = array( 'title' => 'Term own', 'description' => 'TD', 'noindex' => 1 );
	Site::$users[1] = new WP_User( array( 'ID' => 1, 'display_name' => 'Jan' ) );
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
$out     = VariableConverter::convert( '{{ post.title }} {{sep}} {{ page }} {{ sep }} {{ site.title }}', 'slim-seo', $unknown, $differs );
check( 'variables, the separator of the page number is dropped', '%title% %page% %sep% %sitename%' === $out, $out );
$unknown = array();
$out     = VariableConverter::convert( '50 % #x {{ a b }} {{ user.login }} {{ post.custom_field.price }} {{ current.month }}', 'slim-seo', $unknown, $differs );
check( 'unknown stays, the rest of the text too', '50 % #x {{ a b }} {{ user.login }} %customfield(price)% %currentdate(m)%' === $out && array( '{{ user.login }}' => 1 ) === $unknown, $out . json_encode( $unknown ) );

/* ── Migration ── */
fixtures();
$before = Site::dump_meta();
$state  = run_all( true );
check( 'dry run writes nothing', 'done' === $row( $state )['status'] && $before === Site::dump_meta() && ! isset( Site::$options['uxstudio_seo'] ), json_encode( $row( $state )['errors'] ?? array() ) );

$source = serialize( Site::$options['slim_seo'] );
$state  = run_all();
$run    = $state['id'];
check( 'real run finishes without errors', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );
$o = (array) get_option( 'uxstudio_seo', array() );
$t = (array) ( $o['titles'] ?? array() );
check( 'output stays off', empty( $o['enabled'] ) );
check( 'home', '%sitename% %sep% home' === ( $t['home']['title'] ?? '' ) && 40 === ( $t['home']['og_image'] ?? 0 ), json_encode( $t['home'] ?? null ) );
check( 'description with an unknown variable', '%excerpt_only% {{ nope.x }}' === ( $t['pt']['post']['description'] ?? '' ), json_encode( $t['pt'] ?? null ) );
check( 'noindex of a type covers its archive', false === ( $t['pt']['book']['robots']['index'] ?? null ) && false === ( $t['archive']['book']['robots']['index'] ?? null ) && '%pt_plural% %currentyear%' === ( $t['archive']['book']['title'] ?? '' ), json_encode( $t ) );
check( 'taxonomy and author', '%term% list' === ( $t['tax']['category']['title'] ?? '' ) && false === ( $t['author']['robots']['index'] ?? null ) && false === ( $t['noindex_protected'] ?? null ), json_encode( $t ) );
check( 'social and entity', 40 === ( $o['social']['default_image_id'] ?? 0 ) && '@acme' === ( $o['social']['twitter_site'] ?? '' ) && 70 === ( $o['entity']['logo_id'] ?? 0 ), json_encode( array( $o['social'] ?? null, $o['entity'] ?? null ) ) );
$d = (array) get_option( 'uxstudio_seo_deferred', array() );
check( 'sections of parts wait', str_contains( $d['urls']['rss_after'] ?? '', '%url%' ) && 'parent' === ( $d['urls']['attachment_redirect'] ?? '' ) && true === ( $d['urls']['disable_author'] ?? null ) && ! isset( $d['urls']['strip_category_base'] ) && str_contains( $d['robots']['content'] ?? '', 'sitemap_index.xml' ) && false === ( $d['sitemap']['authors'] ?? null ) && '%image_title%' === ( $d['images']['alt_format'] ?? '' ), json_encode( $d ) );

$m = $seo( 'post', 1 );
check( 'post data', 'Custom %sep% 50 % off' === $m['title'] && 'Desc #tag %title%' === $m['description'] && 'https://example.test/elsewhere/' === $m['canonical'] && false === $m['robots']['index'] && 2 === $m['primary']['category'], json_encode( $m ) );
check( 'post images', 41 === $m['og']['image_id'] && 40 === $m['x']['image_id'] && false === $m['x']['use_og'], json_encode( $m ) );
check( 'broken and deleted posts are left out', array() === $seo( 'post', 2 ) && array() === $seo( 'post', 9 ) );
$m = $seo( 'term', 1 );
check( 'term data', 'Term own' === $m['title'] && 'TD' === $m['description'] && false === $m['robots']['index'], json_encode( $m ) );
check( 'source untouched', $source === serialize( Site::$options['slim_seo'] ) );

\UxStudio\Seo\Config::compile();
$title = static fn ( Context $c ) => ( new Resolver( $c ) )->title();
check( 'printed: custom title stays as it is', 'Custom - 50 % off' === $title( Context::for_post( 1 ) ), $title( Context::for_post( 1 ) ) );
check( 'printed: template title', 'Plain - Blog' === $title( Context::for_post( 2 ) ), $title( Context::for_post( 2 ) ) );

$red = array();
foreach ( Site::$tables['uxstudio_redirects'] ?? array() as $rule ) {
	$red[ trim( (string) $rule['source'], '/' ) ] = $rule;
}
check( 'rules and the former address', 5 === count( $red ) && str_ends_with( $red['old']['target'] ?? '', '/new/' ) && 'https://example.test/three/' === ( $red['former']['target'] ?? '' ), json_encode( $red ) );
$v = SourceRegistry::get( SLUG )->verify();
check( 'verification passes', ! array_filter( $v, static fn( $c ) => ! $c['ok'] ), json_encode( array_values( array_filter( $v, static fn( $c ) => ! $c['ok'] ) ) ) );
$dump  = Site::dump_meta();
$again = run_all();
check( 'second run changes nothing', $dump === Site::dump_meta() && 0 === MigrationMap::count_of_run( $again['id'] ) && 5 === count( Site::$tables['uxstudio_redirects'] ) );
Revert::rows( MigrationMap::rows_of_run( $run ) );
check( 'rollback', $before === Site::dump_meta() && empty( Site::$tables['uxstudio_redirects'] ) );

/* ── Values of UX1 Studio stay ── */
fixtures();
Site::$meta['post'][1]['_uxstudio_seo'] = array( 'title' => 'Hand written', 'source' => 'manual' );
run_all();
check( 'own title is kept, the rest filled', 'Hand written' === $seo( 'post', 1 )['title'] && 'Desc #tag %title%' === $seo( 'post', 1 )['description'] );
$report = array_column( SourceRegistry::get( SLUG )->readiness(), null, 'id' );
check( 'readiness', isset( $report['variables'], $report['kept'], $report['slim-code'], $report['slim-redirects'], $report['slim-permalinks'], $report['slim-image-order'] ) && in_array( 'redirect_www', $report['settings-dropped']['examples'], true ), json_encode( array_keys( $report ) ) );

/* ── Features switched off, static front page ── */
fixtures();
Site::$options['show_on_front'] = 'page';
Site::$options['page_on_front'] = 2;
Site::$options['slim_seo']      = array(
	'features' => array( 'meta_title', 'no_category_base' ),
	'page'     => array( 'title' => 'P', 'description' => 'PD', 'noindex' => 1 ),
);
$source = SourceRegistry::get( SLUG );
$source->forget();
$s = $source->normalized_settings();
check( 'static front page takes the description of pages, not the title', ! isset( $s['titles']['home']['title'] ) && '' === $s['titles']['home']['description'] && ! isset( $s['titles']['home']['robots'] ), json_encode( $s['titles']['home'] ) );
check( 'switched off features', true === $s['urls']['strip_category_base'] && ! isset( $s['urls']['rss_after'] ) && array( 'alt' => false ) === $s['images'] && ! isset( $s['sitemap'] ), json_encode( $s ) );
$data = $source->normalized( 'posts', 0, 10 )[0]['data'];
check( 'only data of active features', '' !== ( $data['title'] ?? '' ) && '' === ( $data['description'] ?? '' ) && '' === ( $data['canonical'] ?? '' ) && null === ( $data['robots']['index'] ?? null ), json_encode( $data ) );

/* ── No settings, no tables, broken settings ── */
fixtures();
unset( Site::$options['slim_seo'], Site::$options['ss_redirects'] );
Site::$options['active_plugins'] = array();
Site::$tables = array();
SourceRegistry::get( SLUG )->forget();
$state = run_all();
check( 'missing options do not fail', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ) && ! isset( Site::$options['uxstudio_seo']['titles'] ), json_encode( $row( $state )['errors'] ?? array() ) );
fixtures();
Site::$options['slim_seo']     = 'broken';
Site::$options['ss_redirects'] = 'broken';
SourceRegistry::get( SLUG )->forget();
$state = run_all();
check( 'broken options do not fail', 'done' === $row( $state )['status'] && empty( $row( $state )['errors'] ), json_encode( $row( $state )['errors'] ?? array() ) );

finish();
