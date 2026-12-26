<?php
/**
 * Category base, archive and attachment redirects, feed texts, runtime values, IndexNow for removed addresses.
 * Needs no WordPress: php tests/seo-urls.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';
define( 'ARRAY_A', 'ARRAY_A' );

use UxStudio\Modules\IndexingNotice\SocialQueue;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Urls\CategoryBase;
use UxStudio\Seo\Urls\Feed;
use UxStudio\Seo\Urls\UrlsPart;

function wp_unslash( $v ) { return $v; }
function delete_option( $n ) { unset( $GLOBALS['t']['options'][ $n ] ); $GLOBALS['deleted'][] = $n; return true; }
function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' ); }
function is_attachment() { return ! empty( $GLOBALS['t']['is']['is_attachment'] ); }
function is_preview() { return false; }
function get_page_uri( $id ) { return $GLOBALS['uris'][ $id ] ?? ''; }

final class Urls_Wpdb {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $terms = 'wp_terms', $term_taxonomy = 'wp_term_taxonomy', $last_error = '';
	public array $categories = array(), $pages = array();
	public function prepare( $sql, ...$args ) { return $sql; }
	public function query( $sql ) { return 1; }
	public function get_results( $sql, $o = null ) { return str_contains( $sql, 'post_name IN' ) ? $this->pages : $this->categories; }
}
$db              = new Urls_Wpdb();
$GLOBALS['wpdb'] = $db;
$db->categories  = array(
	array( 'term_id' => 1, 'slug' => 'news', 'parent' => 0 ),
	array( 'term_id' => 2, 'slug' => 'offers', 'parent' => 1 ),
	array( 'term_id' => 3, 'slug' => 'about', 'parent' => 0 ),
);
$db->pages       = array( array( 'ID' => 20, 'post_type' => 'page', 'post_name' => 'about' ) );
$GLOBALS['uris'] = array( 20 => 'about' );
$GLOBALS['wp_rewrite'] = new class() { public $pagination_base = 'page', $author_base = 'author'; public $struct = '/category/%category%'; public function get_category_permastruct() { return $this->struct; } public function using_permalinks() { return true; } };

// Category base.
$GLOBALS['t']['options']['uxstudio_seo_runtime'] = array( 'enabled' => false );
is_same( 'SEO output off: links stay', 'https://example.test/category/news/', CategoryBase::term_link( 'https://example.test/category/news/', null, 'category' ) );
$GLOBALS['t']['options']['uxstudio_seo_runtime'] = array( 'enabled' => true );
$GLOBALS['t']['autoload']['uxstudio_seo_runtime'] = true;
is_same( 'structure', array( '', 'category' ), CategoryBase::structure() );
$GLOBALS['wp_rewrite']->struct = '/blog/category/%category%';
is_same( 'structure with a front', array( 'blog/', 'category' ), CategoryBase::structure() );
$GLOBALS['wp_rewrite']->struct = '/category/%category%';
is_same( 'paths', array( 1 => 'news', 2 => 'news/offers', 3 => 'about' ), CategoryBase::paths() );
is_same( 'page collision', array( 'about' => 'page' ), CategoryBase::collisions( array_values( CategoryBase::paths() ) ) );

$rules = CategoryBase::rules( array( '^category/(.+?)/?$' => 'index.php?category_name=$matches[1]' ) );
$keys  = array_keys( $rules );
check( 'no rule for the colliding category', ! preg_grep( '/about/', $keys ) );
check( 'child before parent', array_search( '^(news/offers)/?$', $keys, true ) < array_search( '^(news)/?$', $keys, true ) );
is_same( 'rules of WordPress stay, last', '^category/(.+?)/?$', end( $keys ) );
is_same( 'collisions remembered', array( 'about' => 'page' ), get_option( CategoryBase::COLLISIONS ) );
$match = static function ( string $path ) use ( $rules ): string {
	foreach ( $rules as $regex => $query ) {
		if ( preg_match( '#' . $regex . '#', $path, $m ) ) {
			return preg_replace_callback( '/\$matches\[(\d)\]/', static fn ( $x ) => $m[ $x[1] ] ?? '', $query );
		}
	}
	return '';
};
is_same( 'plain', 'index.php?category_name=news/offers', $match( 'news/offers/' ) );
is_same( 'page 2', 'index.php?category_name=news&paged=2', $match( 'news/page/2/' ) );
is_same( 'feed', 'index.php?category_name=news&feed=rss2', $match( 'news/feed/rss2/' ) );
is_same( 'feed short', 'index.php?category_name=news&feed=feed', $match( 'news/feed/' ) );
is_same( 'a page is not caught', '', $match( 'about/' ) );

is_same( 'link shortened', 'https://example.test/news/offers/', CategoryBase::term_link( 'https://example.test/category/news/offers/', null, 'category' ) );
is_same( 'colliding link keeps the base', 'https://example.test/category/about/', CategoryBase::term_link( 'https://example.test/category/about/', null, 'category' ) );
is_same( 'other taxonomies untouched', 'https://example.test/category/x/', CategoryBase::term_link( 'https://example.test/category/x/', null, 'post_tag' ) );
is_same( 'front kept', 'https://example.test/blog/news/', CategoryBase::shorten( 'https://example.test/blog/category/news/', 'blog/', 'category', array() ) );

$_SERVER['REQUEST_URI'] = '/about/';
is_same( 'a page made later wins', array( 'pagename' => 'about' ), CategoryBase::request( array( 'category_name' => 'about' ) ) );
$_SERVER['REQUEST_URI'] = '/category/about/';
is_same( 'but the base address is the category', array( 'category_name' => 'about' ), CategoryBase::request( array( 'category_name' => 'about' ) ) );

CategoryBase::on_category();
check( 'new categories write the rules again', in_array( 'rewrite_rules', $GLOBALS['deleted'], true ) );

// Settings and runtime.
add_filter( 'uxstudio_seo_settings_schema', array( UrlsPart::class, 'schema' ), 10, 2 );
add_filter( 'uxstudio_seo_runtime', array( UrlsPart::class, 'runtime' ), 10, 2 );
Config::update( 'general', array( 'enabled' => true ) );
Config::update( 'urls', array( 'disable_date' => true, 'author_base' => 'Team Members', 'rss_after' => '<strong>After</strong> %postlink%', 'attachment_redirect' => 'parent', 'remove_replytocom' => true ) );
is_same( 'switches in the runtime', 'team-members', Config::runtime( 'urls.author_base' ) );
is_same( 'feed texts are not autoloaded', null, Config::runtime( 'urls.rss_after' ) );
UrlsPart::on_settings( 'titles' );
$GLOBALS['deleted'] = array();
UrlsPart::on_settings( 'urls' );
is_same( 'rules written again only for these settings', array( 'rewrite_rules' ), $GLOBALS['deleted'] );

// Redirects.
seed();
$GLOBALS['t']['is'] = array( 'is_date' => true );
is_same( 'date archives', 'https://example.test/', UrlsPart::target() );
$GLOBALS['t']['is']     = array( 'is_404' => true );
$_SERVER['REQUEST_URI'] = '/author/jane/page/2/';
is_same( 'old author address', 'https://example.test/team-members/jane/page/2/', UrlsPart::target() );
$GLOBALS['t']['is']     = array( 'is_attachment' => true );
$GLOBALS['t']['object'] = new WP_Post( array( 'ID' => 30, 'post_type' => 'attachment', 'post_parent' => 10 ) );
is_same( 'attachment to its parent', 'https://example.test/10/', UrlsPart::target() );
$GLOBALS['t']['object'] = new WP_Post( array( 'ID' => 31, 'post_type' => 'attachment' ) );
is_same( 'attachment without a parent', 'https://example.test/', UrlsPart::target() );
$GLOBALS['t']['is']     = array( 'is_singular' => true );
$GLOBALS['t']['object'] = $GLOBALS['t']['posts'][10];
$_GET['replytocom']     = '8';
is_same( 'replytocom', 'https://example.test/10/#comment-8', UrlsPart::target() );
unset( $_GET['replytocom'] );
is_same( 'nothing to do', '', UrlsPart::target() );

// Feed text.
$text = Feed::expand( '<em>%title%</em> from %bloglink% %nothing%', Context::for_post( 10 ) );
is_same( 'variables in HTML', '<em>Hello world</em> from <a href="https://example.test/">Acme &amp; Co</a> ', $text );

// IndexNow queue of removed addresses.
$queue = SocialQueue::add( array(), 'https://example.test/a/', 5, 1000, array( 'social', 'indexnow' ) );
$queue = SocialQueue::add( $queue, 'https://example.test/a/', 5, 1001, array( 'indexnow' ), true );
is_same( 'gone replaces the steps', array( true, array( 'indexnow' ) ), array( $queue['items']['https://example.test/a/']['gone'] ?? false, $queue['items']['https://example.test/a/']['steps'] ) );
$retry = SocialQueue::settle( $queue, 'https://example.test/a/', array( 'indexnow' => 60 ), 2000 );
check( 'gone survives a retry', ! empty( $retry['items']['https://example.test/a/']['gone'] ) );
$again = SocialQueue::add( $queue, 'https://example.test/a/', 5, 1002, array( 'indexnow' ) );
check( 'published again', empty( $again['items']['https://example.test/a/']['gone'] ) );
done();
