<?php
/**
 * Resolved title, description, robots, canonical and social values, and the queue's data writes.
 * Needs no WordPress: php tests/seo-resolver.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Index;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;

seed();
$of = static fn ( int $id ) => new Resolver( Context::for_post( $id ) );

is_same( 'default title', 'Hello world - Acme & Co', $of( 10 )->title() );
is_same( 'default description', 'First paragraph of the article. Second.', $of( 10 )->description() );
is_same( 'source default', 'default', $of( 10 )->source( 'title' ) );
is_same( 'canonical', 'https://example.test/10/', $of( 10 )->canonical() );

Config::update( 'titles', array( 'separator' => '|', 'pt' => array( 'post' => array( 'title' => 'Read: %title% %sep% %sitename%' ) ) ) );
is_same( 'template title', 'Read: Hello world | Acme & Co', $of( 10 )->title() );
is_same( 'source template', 'template', $of( 10 )->source( 'title' ) );
Meta::update( 'post', 10, array( 'title' => 'Own %sep% %sitename%', 'description' => 'Own description', 'canonical' => 'https://other.test/a/' ) );
is_same( 'object title', 'Own | Acme & Co', $of( 10 )->title() );
is_same( 'object description', 'Own description', $of( 10 )->description() );
is_same( 'source object', 'object', $of( 10 )->source( 'title' ) );
is_same( 'object canonical', 'https://other.test/a/', $of( 10 )->canonical() );

add_filter( 'uxstudio_seo_title', static fn ( $title, Context $c ) => 'post' === $c->kind ? $title . '!' : $title, 10, 2 );
is_same( 'title filter', 'Own | Acme & Co!', $of( 10 )->title() );

// Robots.
is_same( 'robots default', array( 'index' => true, 'follow' => true, 'noarchive' => false, 'noimageindex' => false, 'nosnippet' => false, 'max_snippet' => -1, 'max_video_preview' => -1, 'max_image_preview' => 'large' ), $of( 10 )->robots() );
check( 'empty term hidden', false === ( new Resolver( Context::for_term( 6 ) ) )->robots()['index'] );
check( 'term with posts shown', true === ( new Resolver( Context::for_term( 5 ) ) )->robots()['index'] );
check( 'the index never stores the empty rule', true === ( new Resolver( Context::for_term( 6 ) ) )->index_robots()['index'] );
// Only subcategories have posts.
$GLOBALS['t']['hierarchical']['category'] = true;
$GLOBALS['t']['terms'][7] = new WP_Term( array( 'term_id' => 7, 'slug' => 'sub', 'parent' => 6, 'count' => 0 ) );
$GLOBALS['t']['terms'][8] = new WP_Term( array( 'term_id' => 8, 'slug' => 'subsub', 'parent' => 7, 'count' => 0 ) );
check( 'empty with empty subcategories', false === ( new Resolver( Context::for_term( 6 ) ) )->robots()['index'] );
$GLOBALS['t']['terms'][8]->count = 2;
check( 'content in a subcategory keeps the parent indexed', true === ( new Resolver( Context::for_term( 6 ) ) )->robots()['index'] );
$GLOBALS['t']['queries'] = 0;
( new Resolver( Context::for_term( 5 ) ) )->robots();
is_same( 'no query for a term with posts', 0, $GLOBALS['t']['queries'] );
$GLOBALS['t']['terms'][9] = new WP_Term( array( 'term_id' => 9, 'taxonomy' => 'product_cat', 'slug' => 'p', 'count' => 0 ) );
$GLOBALS['t']['meta']['term'][9]['product_count_product_cat'] = '4';
check( 'WooCommerce count of a product category', ! \UxStudio\Seo\TermContent::is_empty( $GLOBALS['t']['terms'][9] ) );
$GLOBALS['t']['meta']['term'][9]['product_count_product_cat'] = '0';
check( 'WooCommerce says empty', \UxStudio\Seo\TermContent::is_empty( $GLOBALS['t']['terms'][9] ) );
unset( $GLOBALS['t']['terms'][7], $GLOBALS['t']['terms'][8], $GLOBALS['t']['terms'][9] );
check( 'search hidden', false === ( new Resolver( new Context( 'search' ) ) )->robots()['index'] );
check( '404 hidden', false === ( new Resolver( new Context( '404' ) ) )->robots()['index'] );
Config::update( 'titles', array( 'tax' => array( 'category' => array( 'robots' => array( 'index' => false, 'max_snippet' => 20 ) ) ) ) );
$term = ( new Resolver( Context::for_term( 5 ) ) )->robots();
check( 'template robots', false === $term['index'] && 20 === $term['max_snippet'] );
Meta::update( 'term', 5, array( 'robots' => array( 'index' => true ) ) );
check( 'object robots beat the template', true === ( new Resolver( Context::for_term( 5 ) ) )->robots()['index'] );
$GLOBALS['t']['options']['blog_public'] = '0';
check( 'site hidden wins', false === ( new Resolver( Context::for_term( 5 ) ) )->robots()['index'] );
unset( $GLOBALS['t']['options']['blog_public'] );

// Pagination.
$GLOBALS['wp_query']   = (object) array( 'max_num_pages' => 3 );
$GLOBALS['wp_rewrite'] = new class() { public $pagination_base = 'page'; public function using_permalinks() { return true; } };
$second                = new Resolver( new Context( 'term', 5, 'category', 2, $GLOBALS['t']['terms'][5] ) );
is_same( 'paged canonical', 'https://example.test/c/news/page/2/', $second->canonical() );
is_same( 'paged title', 'News & more | Page 2 of 3 | Acme & Co', $second->title() );

// Home and archives.
is_same( 'home', 'Acme & Co | We make things', ( new Resolver( Context::for_home() ) )->title() );
is_same( 'archive', 'Books | Acme & Co', ( new Resolver( Context::for_archive( 'book' ) ) )->title() );
is_same( 'archive canonical', 'https://example.test/books/', ( new Resolver( Context::for_archive( 'book' ) ) )->canonical() );
is_same( 'other prints nothing', '', ( new Resolver( new Context( 'other' ) ) )->title() );

// Unsaved templates.
$entry = array( 'title' => 'Preview %title%', 'description' => 'About %title%' ) + Config::template( 'pt', 'post' );
is_same( 'preview of a sample ignores its own texts', array( 'Preview Hello world!', 'About Hello world' ), array( Resolver::preview( Context::for_post( 10 ), $entry, false )->title(), Resolver::preview( Context::for_post( 10 ), $entry, false )->description() ) );
is_same( 'own texts win when the page prints them', 'Own description', Resolver::preview( Context::for_post( 10 ), $entry, true )->description() );
is_same( 'empty template: the default', 'Hello world | Acme & Co!', Resolver::preview( Context::for_post( 10 ), array( 'title' => '' ) + $entry, false )->title() );

// Translated front pages and "index.php" permalinks.
$translated = new Resolver( new Context( 'home', 10, 'page', 1, $GLOBALS['t']['posts'][10] ) );
is_same( 'static front page: its own address', 'https://example.test/10/', $translated->permalink() );
is_same( 'static front page, page 2', 'https://example.test/10/page/2/', ( new Resolver( new Context( 'home', 10, 'page', 2, $GLOBALS['t']['posts'][10] ) ) )->permalink() );
$wpml = static fn ( $url ) => 'https://example.test/de';
add_filter( 'wpml_home_url', $wpml );
is_same( 'latest posts: home of the language', 'https://example.test/de/', ( new Resolver( new Context( 'home' ) ) )->canonical() );
$GLOBALS['t']['hooks']['wpml_home_url'] = array();
$plain = $GLOBALS['wp_rewrite'];
$GLOBALS['wp_rewrite'] = new class() { public $pagination_base = 'page', $index = 'index.php'; public function using_permalinks() { return true; } public function using_index_permalinks() { return true; } };
is_same( 'paged home gets index.php', 'https://example.test/index.php/page/2/', ( new Resolver( new Context( 'home', 0, '', 2 ) ) )->canonical() );
is_same( 'other addresses have it already', 'https://example.test/index.php/c/news/page/2/', $second->paged( 'https://example.test/index.php/c/news/', 2 ) );
$GLOBALS['wp_rewrite'] = $plain;

// Current request.
$GLOBALS['t']['is']     = array( 'is_singular' => true );
$GLOBALS['t']['object'] = $GLOBALS['t']['posts'][10];
is_same( 'current post', 'post', Context::current()->kind );
$GLOBALS['t']['is'] = array( 'is_front_page' => true );
is_same( 'static front page reads the page', array( 'home', 10 ), array( Context::current()->kind, Context::current()->id ) );
$GLOBALS['t']['is'] = array( 'is_front_page' => true, 'is_home' => true );
is_same( 'posts on front', array( 'home', 0 ), array( Context::current()->kind, Context::current()->id ) );

// Social values and images.
$og = $of( 10 )->og();
is_same( 'og type', 'article', $og['type'] );
is_same( 'og url follows canonical', 'https://other.test/a/', $og['url'] );
is_same( 'no image', null, $og['image'] );
update_post_meta( 10, '_thumbnail_id', 150 );
is_same( 'featured image', 'https://example.test/img/150.jpg', $of( 10 )->og()['image']['url'] );
Index::touch( 'post', 10 );
$queries = $GLOBALS['t']['queries'];
is_same( 'cached image', 1200, $of( 10 )->og()['image']['width'] );
is_same( 'no attachment lookup after indexing', $queries, $GLOBALS['t']['queries'] );
Meta::update( 'post', 10, array( 'og' => array( 'image_url' => 'https://cdn.test/own.png', 'title' => 'Social %title%' ) ) );
is_same( 'own image wins', 'https://cdn.test/own.png', $of( 10 )->og()['image']['url'] );
is_same( 'own social title', 'Social Hello world', $of( 10 )->og()['title'] );
is_same( 'x follows og', 'Social Hello world', $of( 10 )->x()['title'] );
Meta::update( 'post', 10, array( 'x' => array( 'use_og' => false, 'title' => 'On X', 'card' => 'summary' ) ) );
is_same( 'x own title', array( 'On X', 'summary' ), array( $of( 10 )->x()['title'], $of( 10 )->x()['card'] ) );
add_filter( 'uxstudio_seo_og_image', static fn ( $image, Context $c ) => array( 'url' => 'https://gen.test/g.png' ), 10, 2 );
is_same( 'image generation can replace the image', 'https://gen.test/g.png', $of( 10 )->og()['image']['url'] );

// Sharing text without any description: the excerpt, while the meta description stays empty.
Meta::update( 'post', 10, array( 'description' => null, 'og' => array( 'description' => null ) ) );
Config::update( 'titles', array( 'pt' => array( 'post' => array( 'description' => '' ) ) ) );
is_same( 'meta description empty', '', $of( 10 )->description() );
is_same( 'og description from the excerpt', 'First paragraph of the article. Second.', $of( 10 )->og()['description'] );
is_same( 'x description follows', 'First paragraph of the article. Second.', $of( 10 )->x()['description'] );

// Index writes one row and leaves the link counters alone.
$sql = implode( "\n", array_filter( $GLOBALS['wpdb']->log, static fn ( $q ) => str_contains( $q, 'uxstudio_seo_index' ) ) );
check( 'index upsert', str_contains( $sql, 'INSERT INTO wp_uxstudio_seo_index' ) && ! str_contains( $sql, 'links_in' ) );
done();
