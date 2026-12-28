<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of the Icons module: catalogue, SVG handling, detection of loaded libraries and the wizard rules.
 *
 *   php tests/icon-libraries.php            offline
 *   php tests/icon-libraries.php --online   also downloads one icon of every set and verifies its checksum
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', __DIR__ );
$GLOBALS['o']    = array();
$GLOBALS['http'] = array();
function get_option( $k, $d = false ) { return $GLOBALS['o'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['o'][ $k ] = $v; return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }
function current_user_can() { return true; }
function delete_option( $k ) { unset( $GLOBALS['o'][ $k ] ); return true; }
function post_type_exists( $t ) { return 'page' === $t; }
function get_posts( $a ) { return array( 7 ); }
function get_permalink( $p ) { return 'https://example.test/newest/'; }
function get_page_by_path( $s ) { return null; }
function apply_filters( $h, $v ) { return $v; }
function add_query_arg( $k, $v, $u ) { return $u . '?' . $k . '=' . $v; }
function wp_remote_get( $u, $a = array() ) {
	$GLOBALS['fetched'][] = $u;
	$path = parse_url( $u, PHP_URL_PATH );
	$code = $GLOBALS['answers'][ $path ] ?? array( 200 );
	$now  = count( $code ) > 1 ? array_shift( $GLOBALS['answers'][ $path ] ) : $code[0];
	return array( 'code' => $now, 'body' => '<style>@font-face{font-family:"bootstrap-icons"}</style>' );
}
function __( $s ) { return $s; }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function sanitize_html_class( $s ) { return preg_replace( '/[^A-Za-z0-9_-]/', '', $s ); }
function sanitize_hex_color( $s ) { return preg_match( '/^#([0-9a-f]{3}){1,2}$/i', $s ) ? $s : null; }
function remove_accents( $s ) { return strtr( $s, array( 'ů' => 'u', 'ú' => 'u', 'í' => 'i', 'é' => 'e', 'á' => 'a', 'č' => 'c', 'ž' => 'z', 'š' => 's', 'ř' => 'r' ) ); }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function content_url() { return 'https://example.test/wp-content'; }
function site_url() { return 'https://example.test'; }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
class WP_Error {
	public $code; public $data;
	public function __construct( $code = '', $message = '', $data = array() ) { $this->code = $code; $this->data = $data; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['http'][] = $url;
	if ( ! empty( $GLOBALS['online'] ) ) {
		$body = @file_get_contents( $url );
		return array( 'code' => false === $body ? 404 : 200, 'body' => (string) $body );
	}
	return array( 'code' => 200, 'body' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M1 1h2"/></svg>' );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

$dir = __DIR__ . '/../includes/Modules/';
require_once $dir . 'MenuIcons/SvgSanitizer.php';
require_once $dir . 'BaseModule.php';
require_once $dir . 'IconLibraries/Module.php';
foreach ( array( 'Catalog', 'IconStore', 'Renderer', 'Detector', 'Loader' ) as $class ) {
	require_once $dir . 'IconLibraries/' . $class . '.php';
}

use UxStudio\Modules\IconLibraries\Catalog;
use UxStudio\Modules\IconLibraries\Detector;
use UxStudio\Modules\IconLibraries\IconStore;
use UxStudio\Modules\IconLibraries\Loader;
use UxStudio\Modules\IconLibraries\Renderer;

$fail = 0;
function check( $label, $ok ) { global $fail; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { ++$fail; } }

// Catalogue.
check( 'every set of every library has icons', array() === array_filter( array_merge( ...array_column( Catalog::libraries(), 'sets' ) ), static function ( $set ) {
	return 0 === Catalog::search( '', Catalog::library_of( $set ) )['total'];
} ) );
check( 'known icon exists', Catalog::has( 'lucide:house' ) && Catalog::has( 'simple:facebook' ) && Catalog::has( 'fa-solid:house' ) );
check( 'traversal and unknown names are refused', ! Catalog::has( 'lucide:../x' ) && ! Catalog::has( 'full:css' ) && ! Catalog::has( "lucide:house\n" ) && null === Catalog::source( 'lucide:nothing-like-this' ) );
check( 'Czech search finds the house', in_array( 'lucide:house', array_column( Catalog::search( 'dům', 'lucide' )['items'], 'ref' ), true ) );
check( 'brand search finds Simple Icons', in_array( 'simple:facebook', array_column( Catalog::search( 'facebook' )['items'], 'ref' ), true ) );
check( 'download address is pinned', 0 === strpos( Catalog::source( 'phosphor-fill:house' )['url'], 'https://cdn.jsdelivr.net/npm/@phosphor-icons/core@2.1.1/assets/fill/house-fill.svg' ) );

// SVG normalisation.
$fa = IconStore::normalize( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512"><!--! Font Awesome --><path fill="currentColor" d="M1 1"/></svg>' );
check( 'licence comment is dropped', $fa && false === strpos( $fa['i'], '<!--' ) );
$simple = IconStore::normalize( '<svg role="img" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><title>X</title><path d="M1 1"/></svg>' );
check( 'title is dropped and the colour follows the text', $simple && 'currentColor' === $simple['a']['fill'] && false === strpos( $simple['i'], 'title' ) );
$lucide = IconStore::normalize( "<!-- @license -->\n<svg class=\"a\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\"><path d=\"M1 1\"/></svg>" );
check( 'stroke icons keep fill none', $lucide && 'none' === $lucide['a']['fill'] && '2' === $lucide['a']['stroke-width'] );
check( 'script is refused', null === IconStore::normalize( '<svg viewBox="0 0 1 1"><script>alert(1)</script></svg>' ) );
check( 'foreignObject is refused', null === IconStore::normalize( '<svg viewBox="0 0 1 1"><foreignObject/></svg>' ) );
$handler = IconStore::normalize( '<svg viewBox="0 0 1 1" onload="alert(1)"><path d="M1 1" onclick="x()"/></svg>' );
check( 'event handlers are removed', $handler && false === strpos( $handler['i'], 'onclick' ) && ! isset( $handler['a']['onload'] ) );

// Store and render.
check( 'nothing is rendered before the icon is added', '' === Renderer::render( 'lucide:house' ) && array() === $GLOBALS['http'] );
check( 'a file with a wrong checksum is refused', is_wp_error( IconStore::add( 'lucide:house' ) ) && null === IconStore::get( 'lucide:house' ) );
$GLOBALS['o'][ IconStore::OPTION ] = array( 'lucide:house' => $lucide, 'lucide:x' => array( 'vb' => '0 0 1 1', 'a' => array(), 'i' => '<script>alert(1)</script>' ) );
$html = Renderer::render( 'lucide:house', array( 'size' => '24', 'color' => '#ff0000', 'label' => 'Home "x"', 'class' => 'a"><b' ) );
check( 'inline svg with size, colour and label', 0 === strpos( $html, '<svg class="uxs-icon ab" width="24"' ) && false !== strpos( $html, 'color:#ff0000' ) && false !== strpos( $html, 'aria-label="Home &quot;x&quot;"' ) );
check( 'decorative by default, bad size falls back', false !== strpos( Renderer::render( 'lucide:house', array( 'size' => '1;x' ) ), 'width="1em"' ) && false !== strpos( Renderer::render( 'lucide:house' ), 'aria-hidden="true"' ) );
check( 'a tampered option cannot print a script', '' === Renderer::render( 'lucide:x' ) );
$GLOBALS['o'][ IconStore::OPTION ] = array_fill_keys( array_map( static function ( $i ) { return 'k' . $i; }, range( 1, IconStore::MAX ) ), $lucide );
check( 'the set has a limit', 'uxstudio_icon_limit' === IconStore::add( 'lucide:mail' )->code );

// Review findings.
$long = '<svg viewBox="0 0 24 24"><path d="' . str_repeat( 'M1 1', 8000 ) . '"/></svg>';
check( 'a long brand logo is usable', null !== IconStore::normalize( $long ) );
check( 'unquoted shortcode attribute is found', array( 'lucide:house' ) === \UxStudio\Modules\IconLibraries\Module::references( '[uxs_icon name=lucide:house]' ) );
$many = '';
for ( $i = 0; $i < 25; $i++ ) { $many .= "[uxs_icon name=\"lucide:i$i\"]"; }
check( 'all named icons are listed', 25 === count( \UxStudio\Modules\IconLibraries\Module::references( $many ) ) );

// Detection.
$files = array(
	'https://example.test/wp-content/plugins/elementor/assets/lib/all.min.css' => '@font-face{font-family:"Font Awesome 5 Free";src:url(a.woff2)}@font-face{font-family:FontAwesome}',
	'https://example.test/wp-content/litespeed/css/abc.css' => "@font-face{font-family:'bootstrap-icons'}",
	'https://example.test/wp-content/themes/shop/style.css' => 'body{font-family:Arial}.lucide-card{color:red}',
);
$read  = static function ( $url ) use ( $files ) { return $files[ strtok( $url, '?' ) ] ?? ''; };
$page  = '<link rel="stylesheet" href="https://example.test/wp-content/plugins/elementor/assets/lib/all.min.css?ver=3">'
	. '<link rel="stylesheet" data-href="https://example.test/wp-content/litespeed/css/abc.css">'
	. '<link rel="stylesheet" href="https://example.test/wp-content/themes/shop/style.css">'
	. '<link rel="stylesheet" id="uxs-icons-tabler-css" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@3/dist/tabler-icons.min.css">'
	. '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Material+Icons">'
	. '<script src="https://unpkg.com/lucide@latest"></script><script>lucide.createIcons();</script>';
$hits  = Detector::analyze( $page, $read );
$by    = array();
foreach ( $hits as $hit ) { $by[ $hit['library'] ][] = $hit; }
check( 'Font Awesome 5 from Elementor', isset( $by['font-awesome'] ) && '5' === $by['font-awesome'][0]['version'] && 'plugin:elementor' === $by['font-awesome'][0]['source'] );
check( 'library inside a merged cache file', 'cache' === ( $by['bootstrap'][0]['source'] ?? '' ) );
check( 'Google Fonts icons and inline Lucide', isset( $by['material'], $by['lucide'] ) );
check( 'our own stylesheet does not count', ! isset( $by['tabler'] ) );
check( 'a class name is not a library', array() === Detector::analyze( '<link rel="stylesheet" href="https://example.test/wp-content/themes/shop/style.css">', $read ) );
check( 'version 4 alone', '4' === Detector::analyze( '<style>@font-face{font-family:\'FontAwesome\'}</style>', $read )[0]['version'] );

// Reading stylesheets from disk.
file_put_contents( __DIR__ . '/.icon-probe.css', 'x{}' );
check( 'a stylesheet of the site is read', 'x{}' === Detector::read_local_css( 'https://example.test/wp-content/.icon-probe.css?ver=1' ) );
check( 'no way out of the folder', '' === Detector::read_local_css( 'https://example.test/wp-content/x/../.icon-probe.css' ) && '' === Detector::read_local_css( 'https://example.test/wp-content/%2e%2e/tests/.icon-probe.css' ) && '' === Detector::read_local_css( 'https://example.test/wp-content/..%5c.icon-probe.css' ) );
unlink( __DIR__ . '/.icon-probe.css' );

// Scan in steps: the home page fails once (cold cache) and gets a second try, the other page never loads.
$GLOBALS['answers'] = array( '/' => array( 500, 200 ), '/newest/' => array( 500 ) );
Detector::start();
$first = Detector::step();
check( 'one page per step, the old result stays', ! $first['done'] && 1 === count( $GLOBALS['fetched'] ) && null === Detector::last() );
for ( $i = 0; $i < 10 && ! ( $step = Detector::step() )['done']; $i++ );
check( 'failed pages are tried twice', 4 === count( $GLOBALS['fetched'] ) );
check( 'the second try counts', isset( $step['scan']['found']['bootstrap'] ) && array( true, false ) === array_column( $step['scan']['pages'], 'ok' ) && ! Detector::running() );
Detector::start();
$job = get_option( Detector::JOB );
$job['queue'][0]['tries'] = 2;
update_option( Detector::JOB, $job );
$GLOBALS['fetched'] = array();
Detector::step();
check( 'a page that killed the process is not requested again', array() === $GLOBALS['fetched'] );
delete_option( Detector::JOB );
delete_option( Detector::OPTION );

// Wizard.
check( 'the choice needs a scan first', 'uxstudio_icons_no_scan' === Loader::save( array(), array() )->code );
$GLOBALS['o'][ Detector::OPTION ] = array( 'pages' => array( array( 'url' => 'x', 'ok' => false ) ), 'found' => array(), 'fingerprint' => 'f0' );
check( 'an unread website blocks whole libraries', 'uxstudio_icons_unreadable' === Loader::save( array( 'bootstrap' => array( 'source' => 'cdn' ) ), array() )->code );
$GLOBALS['o'][ Detector::OPTION ] = array( 'pages' => array( array( 'url' => 'x', 'ok' => true ) ), 'found' => array( 'font-awesome' => array() ), 'fingerprint' => 'f1' );
check( 'no source, no load', 'uxstudio_icons_choice' === Loader::save( array( 'bootstrap' => array() ), array() )->code );
check( 'a second copy needs confirmation', 'uxstudio_icons_duplicate' === Loader::save( array( 'font-awesome' => array( 'source' => 'cdn' ) ), array() )->code );
check( 'confirmed second copy is stored', true === Loader::save( array( 'font-awesome' => array( 'source' => 'cdn' ) ), array( 'font-awesome' ) ) && 'cdn' === Loader::choices()['libs']['font-awesome']['source'] );
check( 'loading nothing is a finished setup', true === Loader::save( array(), array() ) && Loader::choices()['done'] && array() === Loader::choices()['libs'] );
$GLOBALS['o'][ Loader::OPTION ] = array( 'done' => true, 'libs' => array( 'font-awesome' => array( 'source' => 'cdn' ) ), 'seen' => array( 'font-awesome' => array( 'plugin:elementor' ) ) );
check( 'a known second copy is not reported again', array() === Loader::new_duplicates( array( 'font-awesome' => array( 'sources' => array( 'plugin:elementor' ) ), 'bootstrap' => array( 'sources' => array( 'theme:x' ) ) ) ) );
check( 'a new source is reported', array( 'font-awesome' ) === Loader::new_duplicates( array( 'font-awesome' => array( 'sources' => array( 'plugin:elementor', 'theme:x' ) ) ) ) );
$full = Catalog::full( 'font-awesome' );
$tag  = Loader::integrity( "<link rel='stylesheet' href='https://cdn.jsdelivr.net/x.css' />", 'uxs-icons-font-awesome' );
check( 'CDN stylesheet gets an integrity hash', false !== strpos( $tag, 'integrity="sha256-' ) && null !== $full );

if ( in_array( '--online', $argv, true ) ) {
	$GLOBALS['online'] = true;
	$GLOBALS['o']      = array();
	foreach ( Catalog::libraries() as $id => $library ) {
		foreach ( $library['sets'] as $set ) {
			$data = json_decode( file_get_contents( $dir . 'IconLibraries/data/' . $set . '.json' ), true );
			$ref  = $set . ':' . array_key_first( $data['icons'] );
			$res  = IconStore::add( $ref );
			check( 'online ' . $ref . ( is_wp_error( $res ) ? ' ' . $res->code : '' ), true === $res );
		}
	}
}

echo $fail ? "\n$fail failed\n" : "\nAll passed\n";
exit( $fail ? 1 : 0 );
