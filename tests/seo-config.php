<?php
/**
 * SEO settings, compiled runtime, parts and coexistence. Needs no WordPress: php tests/seo-config.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Parts;

$stored  = static fn () => $GLOBALS['t']['options'][ Config::OPTION ] ?? array();
$runtime = static fn () => $GLOBALS['t']['options'][ Config::RUNTIME_OPTION ] ?? array();

check( 'off by default', false === Config::enabled() );
is_same( 'get default', '-', Config::get( 'titles.separator' ) );
is_same( 'get default of a type', '%title% %page% %sep% %sitename%', Config::get( 'titles.pt.page.title' ) );
is_same( 'parts default', true, Parts::enabled( 'meta' ) );
is_same( 'parts default off', false, Parts::enabled( 'news' ) );
check( 'meta part exists, sitemap not yet needed', Parts::available( 'meta' ) && Parts::available( 'social' ) );
check( 'all contract ids', array() === array_diff( array( 'meta', 'social', 'sitemap', 'urls', 'breadcrumbs', 'schema', 'images', 'links', 'local', 'woo', 'news', 'video', 'stats', 'ai', 'compat', 'editor', 'tools' ), array_keys( Parts::all() ) ) );

Config::update( 'general', array( 'enabled' => true, 'parts' => array( 'social' => false, 'meta' => true, 'bogus' => true ) ) );
is_same( 'only non-defaults stored', array( 'enabled' => true, 'parts' => array( 'social' => false ) ), $stored() );
check( 'enabled', Config::enabled() );
is_same( 'part switched off', false, Parts::enabled( 'social' ) );
check( 'runtime autoloaded, settings not', true === $GLOBALS['t']['autoload'][ Config::RUNTIME_OPTION ] && false === $GLOBALS['t']['autoload'][ Config::OPTION ] );

Config::update( 'titles', array( 'separator' => '-', 'capitalize' => false, 'pt' => array( 'post' => array( 'title' => "%title% %date% %sep% <i>x</i>", 'description' => '', 'og_title' => '' ) ), 'home' => array( 'title' => '%sitename%' ), 'nonsense' => 1 ) );
check( 'templates cleaned and pruned', array( 'pt' => array( 'post' => array( 'title' => '%title% %date% %sep% x', 'description' => '' ) ), 'home' => array( 'title' => '%sitename%' ) ) == $stored()['titles'], $stored()['titles'] );
is_same( 'general kept', true, $stored()['enabled'] );
is_same( 'an explicitly empty description stays empty', '', Config::template( 'pt', 'post' )['description'] );
Config::update( 'titles', array( 'pt' => array( 'post' => array( 'title' => null, 'description' => null ) ), 'home' => array(), 'robots_default' => array( 'index' => 'false', 'max_snippet' => '-5', 'max_image_preview' => 'huge' ) ) );
check( 'null resets', ! isset( $stored()['titles']['pt'] ) );
is_same( 'empty object changes nothing', '%sitename%', $stored()['titles']['home']['title'] );
is_same( 'robots cleaned', array( 'index' => false, 'max_snippet' => -1 ), $stored()['titles']['robots_default'] );

Config::update( 'social', array( 'default_image_id' => '120', 'twitter_card' => 'bad', 'facebook_url' => 'ftp://x', 'twitter_site' => '@acme' ) );
is_same( 'default image resolved into the runtime', 'https://example.test/img/120.jpg', $runtime()['social']['default_image']['url'] );
is_same( 'select falls back', 'summary_large_image', Config::get( 'social.twitter_card' ) );
is_same( 'bad url dropped', '', Config::get( 'social.facebook_url' ) );

Config::update( 'verification', array( 'google' => '<meta name="google-site-verification" content="abc_123" />', 'bing' => '"><script>', 'custom' => '<script>alert(1)</script><meta name="a" content="b&quot;" onload="x"><meta property=\'p\' content=\'q<\'><link href="x">' ) );
is_same( 'code from a pasted tag', 'abc_123', Config::get( 'verification.google' ) );
is_same( 'code characters only', 'script', Config::get( 'verification.bing' ) );
$custom = Config::get( 'verification.custom' );
check( 'only meta tags rebuilt', ! str_contains( $custom, '<script' ) && ! str_contains( $custom, 'onload' ) && ! str_contains( $custom, '<link' ) && 2 === substr_count( $custom, '<meta ' ), $custom );
check( 'attribute escaped', str_contains( $custom, 'q&lt;' ), $custom );

Config::update( 'entity', array( 'type' => 'person', 'name' => 'Jane', 'logo_id' => 101, 'address' => array( 'city' => 'Brno' ), 'profiles' => "https://a.test/x\n\nhttps://b.test/y" ) );
is_same( 'group', 'Brno', Config::get( 'entity.address.city' ) );
is_same( 'list from lines', array( 'https://a.test/x', 'https://b.test/y' ), Config::get( 'entity.profiles' ) );
is_same( 'organization in the runtime', 'https://example.test/img/101.jpg', $runtime()['org']['logo'] );
Config::update( 'entity', array( 'profiles' => array() ) );
is_same( 'list can be emptied', array(), Config::get( 'entity.profiles' ) );

check( 'unknown section', is_wp_error( Config::update( 'nope', array() ) ) );
$big = array();
for ( $i = 0; $i < 40; $i++ ) {
	$big[ "type{$i}" ] = array( 'title' => str_repeat( 'a', 300 ) );
}
$before = $stored();
check( 'runtime limit refused', is_wp_error( Config::update( 'titles', array( 'pt' => $big ) ) ) );
is_same( 'and nothing saved', $before, $stored() );
check( 'runtime within 8 KB', strlen( serialize( $runtime() ) ) <= Config::RUNTIME_LIMIT );

// A part adds its own section.
add_filter( 'uxstudio_seo_settings_schema', static fn ( $f, $s ) => 'sitemap' === $s ? array( array( 'key' => 'limit', 'type' => 'number', 'label' => 'Limit', 'default' => 1000 ) ) : $f, 10, 2 );
add_filter( 'uxstudio_seo_runtime', static function ( $r, $all ) { $r['sitemap'] = $all['sitemap'] ?? array(); return $r; }, 10, 2 );
Config::update( 'sitemap', array( 'limit' => '200' ) );
is_same( 'part section', 200, Config::runtime( 'sitemap.limit' ) );

is_same( 'no other plugin', '', Coexist::other_plugin() );
check( 'output allowed', Coexist::output_allowed() );
define( 'WPSEO_VERSION', '25' );
is_same( 'yoast', 'yoast', Coexist::other_plugin() );
check( 'output blocked', ! Coexist::output_allowed() );
// Safe preview: the switched state is answered from memory, nothing is written.
$GLOBALS['t']['options'][ \UxStudio\Seo\Compat\SwitchState::DEFERRED ] = array( 'breadcrumbs' => array( 'separator' => '>>' ) );
Config::update( 'general', array( 'enabled' => false ) );
$before = $GLOBALS['t']['options'];
\UxStudio\Seo\Compat\SwitchState::preview( array( 'schema' => true, 'social' => false ) );
check( 'preview: output on', Config::enabled() );
is_same( 'preview: parts of the old plugin', false, Parts::enabled( 'social' ) );
is_same( 'preview: waiting settings applied', '>>', Config::get( 'breadcrumbs.separator' ) );
is_same( 'preview: parts add their values', '>>', Config::runtime( 'breadcrumbs.separator' ) );
check( 'preview: nothing written', $before === $GLOBALS['t']['options'] );

done();
