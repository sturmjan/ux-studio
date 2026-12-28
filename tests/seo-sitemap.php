<?php
/**
 * XML sitemaps: routing, chunk planning, files, invalidation of one chunk, exclusions, HTML list.
 * Needs no WordPress: php tests/seo-sitemap.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';
define( 'ARRAY_A', 'ARRAY_A' );

use UxStudio\Seo\Config;
use UxStudio\Seo\Sitemap\Generator;
use UxStudio\Seo\Sitemap\Html;
use UxStudio\Seo\Sitemap\SitemapPart;
use UxStudio\Seo\Sitemap\Sources;
use UxStudio\Seo\Sitemap\Store;
use UxStudio\Seo\Sitemap\Xml;

$tmp = sys_get_temp_dir() . '/uxs-sitemap-test-' . getmypid();
function wp_upload_dir( $a = null, $b = true ) { return array( 'basedir' => $GLOBALS['tmp'] ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_generate_password( $n = 8, $s = true ) { return substr( md5( uniqid( '', true ) ), 0, $n ); }
function get_post_types( $a = array(), $o = 'names' ) { $types = array(); foreach ( array( 'post', 'page', 'attachment' ) as $n ) { $types[ $n ] = (object) array( 'name' => $n, 'labels' => (object) array( 'name' => ucfirst( $n ) . 's' ) ); } return $types; }
function get_taxonomies( $a = array(), $o = 'names' ) { return array(); }
function shortcode_atts( $d, $a ) { return array_intersect_key( $a, $d ) + $d; }
function get_object_taxonomies( $t ) { return array(); }

/** Answers the two sitemap queries from a list of published IDs. */
final class Sitemap_Wpdb {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $users = 'wp_users', $usermeta = 'wp_usermeta', $term_taxonomy = 'wp_term_taxonomy', $terms = 'wp_terms', $postmeta = 'wp_postmeta', $termmeta = 'wp_termmeta', $last_error = '';
	/** IDs set to "index" one by one. */
	public array $forced = array();
	public array $ids = array( 'post' => array(), 'page' => array() );
	public array $log = array();
	public function prepare( $sql, ...$args ) { $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args; return $sql . ' -- ' . json_encode( $args ); }
	public function query( $sql ) { $this->log[] = $sql; return 1; }
	public function delete( $t, $w, $f = null ) { return 1; }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function get_var( $sql ) { $this->log[] = $sql; return $this->forced ? $this->forced[0] : null; }
	private function match( string $sql ): array {
		list( $text, $json ) = explode( ' -- ', $sql );
		$args  = json_decode( $json, true );
		$limit = array_pop( $args );
		$to    = preg_match( '/ <= %d/', $text ) ? array_pop( $args ) : 0;
		$from  = array_pop( $args );
		$type  = array_shift( $args );
		$ids   = array_filter( $this->ids[ $type ] ?? array(), static fn ( $id ) => $id > $from && ( ! $to || $id <= $to ) && ! in_array( $id, $args, true ) );
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}
	public function get_row( $sql, $o = null ) { $this->log[] = $sql; $ids = $this->match( $sql ); return array( 'c' => count( $ids ), 'last' => $ids ? max( $ids ) : null, 'lm' => $ids ? '2026-04-0' . ( 1 + max( $ids ) % 9 ) . ' 08:00:00' : null ); }
	/** Terms with a parent. */
	public array $tree = array();
	public $termmeta_name = 'wp_termmeta';
	public function get_col( $sql ) { $this->log[] = $sql; return array(); }
	public function get_results( $sql, $o = null ) { $this->log[] = $sql; if ( str_contains( $sql, 'parent > 0' ) ) { return $this->tree; } return array_map( static fn ( $id ) => array( 'id' => $id, 'm' => '2026-04-01 08:00:00' ), $this->match( $sql ) ); }
}
$db              = new Sitemap_Wpdb();
$GLOBALS['wpdb'] = $db;
add_filter( 'uxstudio_seo_settings_schema', array( SitemapPart::class, 'schema' ), 10, 2 );

function add_posts( array $ids ): void {
	foreach ( $ids as $id ) {
		$GLOBALS['t']['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_title' => 'Post ' . $id ) );
		$GLOBALS['wpdb']->ids['post'][] = $id;
	}
}
add_posts( array( 1, 2, 3, 4, 5 ) );
Config::update( 'sitemap', array( 'per_page' => 2 ) );

// Routes.
is_same( 'index route', 'index', SitemapPart::route( 'sitemap_index.xml' )['type'] );
is_same( 'chunk route', array( 'type' => 'chunk', 'name' => 'post', 'number' => 3 ), SitemapPart::route( 'post-sitemap3.xml' ) );
is_same( 'single file route', 1, SitemapPart::route( 'product_cat-sitemap.xml' )['number'] );
is_same( 'core sitemap redirects', 'redirect', SitemapPart::route( 'wp-sitemap-posts-post-1.xml' )['type'] );
is_same( 'alias redirects', 'redirect', SitemapPart::route( 'sitemap.xml' )['type'] );
is_same( 'stylesheet', 'xsl', SitemapPart::route( 'main-sitemap.xsl' )['type'] );
is_same( 'no traversal', null, SitemapPart::route( '../post-sitemap.xml' ) );
is_same( 'other address', null, SitemapPart::route( 'about/' ) );

// Planning with keyset ranges.
$source = Sources::all()['post'];
$plan   = Generator::plan( $source );
is_same( 'three chunks', array( array( 0, 2, 2 ), array( 2, 4, 2 ), array( 4, 0, 1 ) ), array_map( static fn ( $c ) => array( $c['from'], $c['to'], $c['count'] ), $plan ) );
check( 'attachments never listed', ! isset( Sources::all()['attachment'] ) );

// A missing file is built on demand, only its chunk.
$entry = SitemapPart::entry( array( 'type' => 'chunk', 'name' => 'post', 'number' => 2 ) );
check( 'chunk built', str_contains( $entry['body'], '<loc>https://example.test/3/</loc>' ) && str_contains( $entry['body'], '<loc>https://example.test/4/</loc>' ) && ! str_contains( $entry['body'], '/1/' ) );
check( 'etag and time', '"' . md5( $entry['body'] ) . '"' === $entry['etag'] && $entry['modified'] > 0 );
check( 'only the asked file', ! is_file( Store::file( 'post', 1 ) ) && ! is_file( Store::file( 'post', 3 ) ) );
check( 'valid xml', false !== simplexml_load_string( $entry['body'] ) );
is_same( 'unknown chunk', null, SitemapPart::entry( array( 'type' => 'chunk', 'name' => 'post', 'number' => 9 ) ) );
is_same( 'unknown name', null, SitemapPart::entry( array( 'type' => 'chunk', 'name' => 'nothing', 'number' => 1 ) ) );

$index = SitemapPart::entry( array( 'type' => 'index' ) )['body'];
check( 'index lists numbered files', str_contains( $index, '/post-sitemap1.xml' ) && str_contains( $index, '/post-sitemap3.xml' ) );
check( 'no empty sitemap in the index', ! str_contains( $index, '/page-sitemap1.xml' ) );
check( 'home of a blog front page is in the page sitemap', str_contains( $index, '/page-sitemap.xml' ) );
check( 'no temporary files left', array() === glob( Store::dir() . '/*.tmp' ) );

// Invalidation: only the chunk of the object.
Generator::build( 'post', 1 );
Generator::build( 'post', 3 );
$before = file_get_contents( Store::file( 'post', 1 ) );
$db->log = array();
SitemapPart::invalidate( 'post', 3 );
check( 'queues the chunk of ID 3', (bool) preg_grep( '/sitemap_chunk.*post:2/', $db->log ) );
SitemapPart::invalidate( 'post', 999 );
check( 'new IDs fall into the open chunk', (bool) preg_grep( '/post:3/', $db->log ) );
$db->ids['post'] = array( 1, 2, 4, 5 );
Generator::refresh( 'post', 2 );
check( 'rebuilt without the removed post', ! str_contains( file_get_contents( Store::file( 'post', 2 ) ), '/3/' ) );
is_same( 'other files untouched', $before, file_get_contents( Store::file( 'post', 1 ) ) );
is_same( 'count updated', 1, Store::manifest()['post'][1]['count'] );

// The open chunk splits when it overflows.
add_posts( array( 6, 7 ) );
Generator::refresh( 'post', 3 );
is_same( 'split', array( array( 4, 6, 2 ), array( 6, 0, 1 ) ), array_map( static fn ( $c ) => array( $c['from'], $c['to'], $c['count'] ), array_slice( Store::manifest()['post'], 2 ) ) );
check( 'new file written', str_contains( file_get_contents( Store::file( 'post', 4 ) ), '/7/' ) );

// Exclusions.
Config::update( 'sitemap', array( 'exclude_posts' => '4, 5' ) );
$q = Sources::query( $source );
check( 'excluded ids, password, noindex and canonical in the query', str_contains( $q['sql'], 'NOT IN' ) && str_contains( $q['sql'], "post_password = ''" ) && str_contains( $q['sql'], 'i.noindex' ) && str_contains( $q['sql'], 'canonical_other' ) && in_array( 4, $q['args'], true ) );
Config::update( 'sitemap', array( 'exclude_roles' => array( 'subscriber' ) ) );
check( 'excluded roles', in_array( '%"subscriber"%', Sources::query( array( 'kind' => 'author' ) )['args'], true ) );
Config::update( 'titles', array( 'pt' => array( 'page' => array( 'robots' => array( 'index' => false ) ) ) ) );
check( 'a noindex type has no sitemap', ! isset( Sources::all()['page'] ) );
$db->forced = array( 9 );
$forced     = Sources::all()['page'] ?? array();
check( 'an item forced to index brings its type back', ! empty( $forced['forced_only'] ) );
$q = Sources::query( $forced );
check( 'only forced items are listed', str_contains( $q['sql'], 'EXISTS (SELECT 1 FROM wp_postmeta' ) && ! str_contains( $q['sql'], 'i.noindex' ) && in_array( '%s:5:"index";b:1;%', $q['args'], true ) );
is_same( 'no extra addresses of a hidden type', array(), Generator::extras( $forced ) );
$db->forced = array();
Config::update( 'sitemap', array( 'excluded_types' => array( 'post' ) ) );
check( 'excluded type', ! isset( Sources::all()['post'] ) );
Config::update( 'sitemap', array( 'excluded_types' => array(), 'exclude_posts' => '' ) );

// Changed settings drop everything (with SEO on; off, nothing is queued).
Config::update( 'general', array( 'enabled' => true ) );
SitemapPart::on_settings( 'sitemap' );
check( 'files removed', ! is_file( Store::file( 'post', 1 ) ) && array() === Store::manifest() );

// Empty terms: the index does not know them, the query decides.
$terms_of = static fn ( string $taxonomy ): array => Sources::query( array( 'kind' => 'term', 'subtype' => $taxonomy ) );
$db->tree = array();
check( 'empty terms left out', str_contains( $terms_of( 'post_tag' )['sql'], 'AND (tt.count > 0)' ) );
$GLOBALS['t']['hierarchical'] = array( 'category' => true, 'product_cat' => true );
// 20 > 21 > 22 (with posts), 23 > 24 (empty).
$db->tree = array(
	array( 'term_id' => 21, 'parent' => 20, 'count' => 0 ),
	array( 'term_id' => 22, 'parent' => 21, 'count' => 3 ),
	array( 'term_id' => 24, 'parent' => 23, 'count' => 0 ),
);
$q = $terms_of( 'category' );
check( 'parents of full subcategories listed', str_contains( $q['sql'], 'tt.count > 0 OR tt.term_id IN (%d,%d)' ) && in_array( 20, $q['args'], true ) && in_array( 21, $q['args'], true ) && ! in_array( 23, $q['args'], true ) );
$q = $terms_of( 'product_cat' );
check( 'product categories follow the WooCommerce count', str_contains( $q['sql'], 'product_count_product_cat' ) && str_contains( $q['sql'], 'IF(tt.term_id IN (%d,%d), 1, 0)' ) );
Config::update( 'sitemap', array( 'empty_terms' => true ) );
$q = $terms_of( 'category' );
check( 'listed empty terms keep only the forced ones while they are noindex', str_contains( $q['sql'], 'OR EXISTS (SELECT 1 FROM wp_termmeta' ) && substr_count( $q['sql'], '%' . 's' ) + substr_count( $q['sql'], '%d' ) === count( $q['args'] ) );
Config::update( 'titles', array( 'noindex_empty_terms' => false ) );
check( 'all terms when empty ones are indexed', ! str_contains( $terms_of( 'category' )['sql'], 'tt.count' ) );
Config::update( 'titles', array( 'noindex_empty_terms' => true ) );
Config::update( 'sitemap', array( 'empty_terms' => false ) );

// The finished index rebuild drops the sitemap built meanwhile.
$GLOBALS['t']['hooks']['uxstudio_seo_index_rebuilt'] = array();
add_action( 'uxstudio_seo_index_rebuilt', array( SitemapPart::class, 'flush' ) );
Generator::build( 'post', 1 );
$db->log = array();
\UxStudio\Seo\Bootstrap::rebuild( array( 'type' => 'post', 'cursor' => 0 ), 'all' );
check( 'posts done: terms follow, sitemap kept', is_file( Store::file( 'post', 1 ) ) && (bool) preg_grep( '/index_rebuild.*term/', $db->log ) );
\UxStudio\Seo\Bootstrap::rebuild( array( 'type' => 'term', 'cursor' => 0 ), 'all' );
check( 'last batch flushes the sitemap', ! is_file( Store::file( 'post', 1 ) ) && (bool) preg_grep( '/sitemap_rebuild/', $db->log ) );

// Sitemaps of other parts.
add_filter( 'uxstudio_seo_sitemaps', static fn ( $maps ) => $maps + array( 'news' => array( 'count' => static fn () => 1, 'entries' => static fn () => array( array( 'loc' => 'https://example.test/n/', 'extra' => '<news:news/>' ) ), 'namespaces' => array( 'news' => 'http://www.google.com/schemas/sitemap-news/0.9' ) ) ) );
$news = SitemapPart::entry( array( 'type' => 'chunk', 'name' => 'news', 'number' => 1 ) )['body'];
check( 'custom sitemap', str_contains( $news, '<news:news/>' ) && str_contains( $news, 'xmlns:news=' ) );

// Keyset paging of a sitemap that gives IDs.
$afters = array();
$keyset = array(
	'kind'     => 'custom',
	'per_page' => 2,
	'count'    => static fn () => 3,
	'ids'      => static function ( int $after, int $limit ) use ( &$afters ): array { $afters[] = $after; return array_slice( array_values( array_filter( array( 4, 9, 12 ), static fn ( $id ) => $id > $after ) ), 0, $limit ); },
);
is_same( 'chunks by last ID', array( array( 0, 9, 2 ), array( 9, 12, 1 ) ), array_map( static fn ( $c ) => array( $c['from'], $c['to'], $c['count'] ), Generator::plan( $keyset ) ) );
is_same( 'no offsets', array( 0, 9 ), $afters );

// XML.
$xml = Xml::urlset( array( array( 'loc' => 'https://example.test/?a=1&b="<x>' . "\x01", 'lastmod' => '2026-04-01 08:00:00', 'images' => array( 'https://example.test/a.jpg' ), 'alternates' => array( 'cs' => 'https://example.test/cs/', 'en' => 'https://example.test/en/' ) ) ) );
check( 'escaped and well formed', false !== simplexml_load_string( $xml ) );
check( 'lastmod format', str_contains( $xml, '<lastmod>2026-04-01T08:00:00+00:00</lastmod>' ) );
check( 'image and hreflang', str_contains( $xml, '<image:loc>https://example.test/a.jpg</image:loc>' ) && str_contains( $xml, 'hreflang="en"' ) );
is_same( 'zero date', '', Xml::date( '0000-00-00 00:00:00' ) );
check( 'stylesheet is well formed', false !== simplexml_load_string( Xml::xsl( 'A & B', 'Address', 'Changed' ) ) );

// Images of a post.
$post = new WP_Post( array( 'ID' => 77, 'post_content' => '<img src="/wp-content/a.jpg"><img class="x" src="https://cdn.test/b.jpg">[gallery ids="101,5"]' ) );
update_post_meta( 77, '_thumbnail_id', 100 );
add_filter( 'uxstudio_seo_sitemap_images', static fn ( $images ) => array_merge( $images, array( 'https://example.test/woo.jpg' ) ) );
is_same( 'featured, content, gallery and hook', array( 'https://example.test/img/100.jpg', 'https://example.test/wp-content/a.jpg', 'https://cdn.test/b.jpg', 'https://example.test/img/101.jpg', 'https://example.test/woo.jpg' ), Generator::images( $post ) );

// HTML sitemap.
$tree = Html::tree( array( 1 => array( 'title' => 'A', 'url' => 'u1', 'parent' => 0, 'date' => '' ), 2 => array( 'title' => '<B>', 'url' => 'u2', 'parent' => 1, 'date' => '' ) ), false );
is_same( 'nested and escaped', '<ul><li><a href="u1">A</a><ul><li><a href="u2">&lt;B&gt;</a></li></ul></li></ul>', $tree );
$html = Html::render( array( 'types' => 'post', 'limit' => 3 ) );
is_same( 'limit of the list', 3, substr_count( $html, '<li>' ) );

foreach ( glob( Store::root() . '/*/*' ) as $f ) { unlink( $f ); }
foreach ( glob( Store::root() . '/*' ) as $f ) { is_dir( $f ) ? rmdir( $f ) : unlink( $f ); }
@rmdir( Store::root() ); @rmdir( $tmp );
done();
