<?php
/**
 * Breadcrumb trails and their HTML.
 * Needs no WordPress: php tests/seo-breadcrumbs.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Breadcrumbs\BreadcrumbsPart;
use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Breadcrumbs\Trail;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;

function esc_attr__( $t, $d = '' ) { return $t; }
function get_year_link( $y ) { return "https://example.test/{$y}/"; }
function get_month_link( $y, $m ) { return "https://example.test/{$y}/{$m}/"; }
function get_day_link( $y, $m, $d ) { return "https://example.test/{$y}/{$m}/{$d}/"; }

seed();
$t = &$GLOBALS['t'];
$t['terms'][7] = new WP_Term( array( 'term_id' => 7, 'name' => 'Local', 'slug' => 'local', 'parent' => 5 ) );
$t['post_terms'][10]['category'] = array( $t['terms'][6], $t['terms'][7] );
$t['posts'][40] = new WP_Post( array( 'ID' => 40, 'post_type' => 'page', 'post_title' => 'About' ) );
$t['posts'][41] = new WP_Post( array( 'ID' => 41, 'post_type' => 'page', 'post_title' => 'Team', 'post_parent' => 40 ) );
$t['posts'][50] = new WP_Post( array( 'ID' => 50, 'post_type' => 'page', 'post_title' => 'Blog' ) );

add_filter( 'uxstudio_seo_settings_schema', array( BreadcrumbsPart::class, 'schema' ), 10, 2 );
add_filter( 'uxstudio_seo_runtime', array( BreadcrumbsPart::class, 'runtime' ), 10, 2 );
$labels = static fn ( Context $c ) => array_column( Trail::for( $c ), 'label' );

is_same( 'post: first category', array( 'Home', 'Offers', 'Hello world' ), $labels( Context::for_post( 10 ) ) );
Meta::update( 'post', 10, array( 'primary' => array( 'category' => 7 ), 'breadcrumb' => 'Short' ) );
is_same( 'post: primary term with ancestors and own label', array( 'Home', 'News & more', 'Local', 'Short' ), $labels( Context::for_post( 10 ) ) );
is_same( 'urls', array( 'https://example.test/', 'https://example.test/c/news/', 'https://example.test/c/local/', 'https://example.test/10/' ), array_column( Trail::for( Context::for_post( 10 ) ), 'url' ) );
is_same( 'page with parent', array( 'Home', 'About', 'Team' ), $labels( Context::for_post( 41 ) ) );
is_same( 'term', array( 'Home', 'News & more', 'Local' ), $labels( Context::for_term( 7 ) ) );
is_same( 'home', array( 'Home' ), $labels( Context::for_home() ) );
is_same( 'search', array( 'Home', 'Search results for tea' ), $labels( new Context( 'search', 0, '', 1, null, array( 'search' => 'tea' ) ) ) );
is_same( '404', array( 'Home', 'Page not found' ), $labels( new Context( '404' ) ) );
is_same( 'post type archive', array( 'Home', 'Archive: Books' ), $labels( Context::for_archive( 'book' ) ) );
is_same( 'month archive', array( 'Home', '2026', 'Archive: March 2026' ), $labels( new Context( 'date', 0, '', 1, null, array( 'year' => 2026, 'month' => 3 ) ) ) );

$t['options']['show_on_front']  = 'page';
$t['options']['page_on_front']  = 40;
$t['options']['page_for_posts'] = 50;
is_same( 'blog page', array( 'Home', 'Blog', 'News & more', 'Local', 'Short' ), $labels( Context::for_post( 10 ) ) );

Config::update( 'breadcrumbs', array( 'home_label' => 'Start', 'separator' => '>', 'blog_page' => false, 'ancestors' => false, 'primary_term' => false, 'prefix_search' => 'Found: %s' ) );
is_same( 'settings', array( 'Start', 'Offers', 'Short' ), $labels( Context::for_post( 10 ) ) );
is_same( 'prefix', array( 'Start', 'Found: tea' ), $labels( new Context( 'search', 0, '', 1, null, array( 'search' => 'tea' ) ) ) );

$html = Render::html( Context::for_post( 10 ) );
check( 'markup', str_contains( $html, '<nav class="uxs-breadcrumbs"' ) && str_contains( $html, '<li aria-current="page">Short</li>' ) && str_contains( $html, '&gt;</span>' ) );
check( 'style once', str_contains( $html, '<style>' ) && ! str_contains( Render::html( Context::for_post( 10 ) ), '<style>' ) );
check( 'no script, no structured data', ! str_contains( $html, '<script' ) );
is_same( 'nothing on the home page', '', Render::html( Context::for_home() ) );
Config::update( 'breadcrumbs', array( 'hide_current' => true, 'show_home' => false ) );
$hidden = Render::html( Context::for_post( 10 ) );
check( 'current page hidden', ! str_contains( $hidden, 'Short' ) && ! str_contains( $hidden, 'aria-current' ) && str_contains( $hidden, 'Offers' ) );

add_filter( 'uxstudio_seo_breadcrumbs', static fn ( $items ) => array_merge( $items, array( array( 'label' => 'Extra', 'url' => '' ) ) ) );
check( 'filter', in_array( 'Extra', $labels( Context::for_post( 41 ) ), true ) );
done();
