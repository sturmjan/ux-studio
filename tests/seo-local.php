<?php
/**
 * Branches: compilation, LocalBusiness nodes, maps without requests, finder, KML, place lookup.
 * Needs no WordPress: php tests/seo-local.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-schema-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Local\Branches;
use UxStudio\Seo\Local\BranchViews;
use UxStudio\Seo\Local\Geo;
use UxStudio\Seo\Local\LocalPart;

$GLOBALS['t']['is']['is_front_page'] = true;
$GLOBALS['t']['is']['is_home']       = true;
function get_posts( $a ) { return array_values( array_filter( $GLOBALS['t']['posts'], static fn ( $p ) => $p->post_type === $a['post_type'] && 'publish' === $p->post_status ) ); }
function get_post_type( $id ) { return get_post( (int) $id )->post_type ?? false; }
function delete_option( $n ) { unset( $GLOBALS['t']['options'][ $n ] ); return true; }
function shortcode_exists( $t ) { return isset( $GLOBALS['t']['shortcodes'][ $t ] ); }
function do_shortcode( $s ) { return '<table>' . esc_html( $s ) . '</table>'; }
function rest_url( $p = '' ) { return 'https://example.test/wp-json/' . $p; }
function esc_attr__( $t, $d = '' ) { return esc_attr( $t ); }
function esc_html__( $t, $d = '' ) { return esc_html( $t ); }
function wp_safe_remote_get( $url, $args ) { $GLOBALS['t']['http'][] = $url; return array( 'code' => 200, 'body' => '[{"lat":"50.1","lon":"14.4"}]' ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_unslash( $v ) { return $v; }

$t = &$GLOBALS['t'];
$t['posts'][50] = new WP_Post( array( 'ID' => 50, 'post_type' => 'uxstudio_location', 'post_title' => 'Prague "centre"' ) );
$t['posts'][51] = new WP_Post( array( 'ID' => 51, 'post_type' => 'uxstudio_location', 'post_title' => 'Brno' ) );
$t['posts'][60] = new WP_Post( array( 'ID' => 60, 'post_type' => 'page', 'post_title' => 'Prague' ) );
$t['meta']['post'][50] = array(
	'_uxstudio_oh_lat'   => '50.08',
	'_uxstudio_oh_lng'   => '14.42',
	'_uxstudio_oh_phone' => '+420 111 222 333',
	'_uxstudio_oh_hours' => '{"mon":[{"open":"09:00","close":"17:00"}]}',
);
$t['meta']['post'][51] = array( '_uxstudio_oh_address' => 'Kolista 1, Brno <script>' );

add_filter( 'uxstudio_seo_settings_schema', array( LocalPart::class, 'settings_schema' ), 10, 2 );
Branches::boot();
BranchViews::boot();
Geo::boot();
check( 'blocks registered', isset( $t['blocks']['uxstudio/branch-finder'] ) );

Branches::save_extra( 50, array( 'street' => 'Na Prikope 1', 'city' => 'Praha', 'zip' => '11000', 'country' => 'CZ', 'type' => 'Store', 'page_id' => '60', 'email' => 'not-an-email', 'junk' => 'x' ) );
$extra = Branches::extra( 50 );
check( 'validated extra fields', ! isset( $extra['email'], $extra['junk'] ) && 60 === $extra['page_id'] );
Branches::save_extra( 51, array( 'type' => 'Spaceport' ) );
is_same( 'unknown type refused', array(), Branches::extra( 51 ) );

$all = Branches::all();
is_same( 'compiled branches', 2, count( $all ) );
is_same( 'hours from the Opening Hours data', '09:00', $all[50]['hours']['mon'][0]['open'] );
is_same( 'pages in the runtime', array( 50 ), Config::runtime( 'local.pages' )[60] );
is_same( 'address in parts', 'Na Prikope 1, 11000 Praha, CZ', Branches::address_line( $all[50] ) );

$node = Branches::node( 50, $all[50] );
is_same( 'node', array( 'Store', 'https://example.test/#uxstudio-oh-50', 'Praha', 'https://example.test/60/' ), array( $node['@type'], $node['@id'], $node['address']['addressLocality'], $node['url'] ) );
check( 'geo and hours', 50.08 === $node['geo']['latitude'] && 'Monday' === $node['openingHoursSpecification'][0]['dayOfWeek'] );

is_same( 'branch page shows its branch', array( 50 ), array_keys( Branches::on_page( new Context( 'post', 60, 'page', 1, $t['posts'][60] ) ) ) );
is_same( 'front page shows all', 2, count( Branches::on_page( new Context( 'home' ) ) ) );
is_same( 'other pages show none', array(), Branches::on_page( new Context( 'post', 1, 'post', 1, new WP_Post( array( 'ID' => 1 ) ) ) ) );
$merged = Branches::schema( array( array( '@type' => 'LocalBusiness', '@id' => 'https://example.test/#uxstudio-oh-50', 'name' => 'old' ) ) );
is_same( 'the Opening Hours node is completed, not doubled', array( 2, 'Store' ), array( count( $merged ), $merged[0]['@type'] ) );

// Views.
$map = BranchViews::map( array( 'id' => 50 ) );
check( 'no frame before the click', ! str_contains( $map, '<iframe' ) && ! str_contains( $map, ' src="https' ) );
check( 'button and plain link', str_contains( $map, 'data-uxs-map="https://www.openstreetmap.org/export/embed.html' ) && str_contains( $map, 'https://www.openstreetmap.org/?mlat=50.08' ) );
check( 'script only once', str_contains( $map, '<script>' ) && ! str_contains( BranchViews::map( array( 'id' => 50 ) ), '<script>' ) );
is_same( 'Mapy.com is a link only', '', BranchViews::map_urls( $all[50], 'mapy' )['embed'] );
is_same( 'link provider has no frame', '', BranchViews::map_urls( $all[50], 'link' )['embed'] );
check( 'address escaped', str_contains( BranchViews::address( array( 'id' => 50 ) ), 'Prague &quot;centre&quot;' ) );
is_same( 'unknown branch', '', BranchViews::address( array( 'id' => 999 ) ) );
$t['shortcodes']['opening_hours'] = 'x';
check( 'hours come from the module', str_contains( BranchViews::hours( array( 'id' => 50 ) ), '[opening_hours id=&quot;50&quot;]' ) );
$finder = BranchViews::finder();
check( 'finder lists every branch', 2 === substr_count( $finder, '<li' ) && str_contains( $finder, 'data-lat="50.08"' ) && str_contains( $finder, 'data-geocode=""' ) && ! str_contains( $finder, '<script>alert' ) );

// KML and sitemap.
$kml = Geo::kml( $all );
check( 'kml is well formed with placed branches only', false !== simplexml_load_string( $kml ) && 1 === substr_count( $kml, '<Placemark>' ) && str_contains( $kml, '14.42,50.08' ) );
is_same( 'geo sitemap', 'https://example.test/locations.kml', Geo::sitemaps( array() )['geo']['entries']()[0]['loc'] );

// Lookup.
$t['transients'] = array();
is_same( 'lookup', array( 'lat' => 50.1, 'lng' => 14.4 ), Geo::lookup( 'Praha' ) );
check( 'fixed server, escaped query', str_starts_with( $t['http'][0], 'https://nominatim.openstreetmap.org/search?' ) );
is_same( 'too short', null, Geo::lookup( 'a' ) );

Config::update( 'local', array( 'map_provider' => 'evil', 'geocoder' => 'nominatim' ) );
is_same( 'runtime keeps valid choices', array( 'nominatim', 'osm' ), array( Config::runtime( 'local.geocoder' ), Config::runtime( 'local.map_provider', 'osm' ) ) );
done();
