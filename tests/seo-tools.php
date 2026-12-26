<?php
/**
 * SEO tools: settings transfer, CSV, head endpoint checks. Needs no WordPress: php tests/seo-tools.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Core\Csv;
use UxStudio\Seo\Config;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Tools\CsvData;
use UxStudio\Seo\Tools\Head;
use UxStudio\Seo\Tools\Transfer;

function get_post_types( $a = array(), $o = 'names' ) { return array( 'post' => 'post' ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }

seed();
$GLOBALS['t']['caps'] = array( array( 'edit_post', 10 ) );

// Settings.
Config::update( 'general', array( 'enabled' => true, 'parts' => array( 'social' => false ) ) );
Config::update( 'titles', array( 'home' => array( 'title' => 'Home %sep% %sitename%' ) ) );
$GLOBALS['t']['options'][ Config::OPTION ]['social'] = array( 'twitter_site' => '@a', 'api_key' => 'SECRET1', 'nested' => array( 'client_secret' => 'SECRET2' ) );
$export = Transfer::export();
check( 'no secrets in the export', ! str_contains( json_encode( $export ), 'SECRET' ) );
check( 'sections', isset( $export['sections']['general']['enabled'], $export['sections']['titles'], $export['sections']['social'] ) );

foreach ( array( '', 'not json', '{}', '{"format":"x","version":1,"sections":{}}', '{"format":"uxstudio-seo-settings","version":9,"sections":{}}', str_repeat( ' ', 600000 ) ) as $bad ) {
	check( 'rejected file ' . substr( $bad, 0, 20 ), is_wp_error( Transfer::import( $bad ) ) );
}
$file = array( 'format' => Transfer::FORMAT, 'version' => 1, 'sections' => array( 'titles' => array( 'separator' => '|', 'bogus' => 1 ), 'nope' => array( 'a' => 1 ), '../x' => array(), 'social' => 'text' ) );
$before = $GLOBALS['t']['options'][ Config::OPTION ];
$dry    = Transfer::import( json_encode( $file ), true );
is_same( 'dry run report', array( 'applied' => array( 'titles' ), 'skipped' => array( 'nope', '../x', 'social' ) ), $dry );
is_same( 'dry run writes nothing', $before, $GLOBALS['t']['options'][ Config::OPTION ] );
Transfer::import( json_encode( $file ) );
is_same( 'section replaced and validated', array( 'separator' => '|' ), $GLOBALS['t']['options'][ Config::OPTION ]['titles'] );
$saved = $GLOBALS['t']['options'][ Config::OPTION ];
$huge  = array();
for ( $i = 0; $i < 40; $i++ ) { $huge[ "type{$i}" ] = array( 'title' => str_repeat( 'x', 300 ) ); }
check( 'too large import fails', is_wp_error( Transfer::import( array( 'format' => Transfer::FORMAT, 'version' => 1, 'sections' => array( 'titles' => array( 'pt' => $huge ) ) ) ) ) );
is_same( 'and restores the settings', $saved, $GLOBALS['t']['options'][ Config::OPTION ] );

// CSV.
foreach ( array( '=1+1', '+A1', '-2', '@SUM(A1)', "\tx" ) as $evil ) {
	check( 'guarded ' . trim( $evil ), "'" === Csv::safe_cell( $evil )[0] );
}
Meta::update( 'post', 10, array( 'title' => '=HYPERLINK("http://evil")', 'description' => 'Line "one", two', 'keywords' => array( 'a', 'b' ), 'robots' => array( 'index' => false ) ) );
$csv  = CsvData::line( CsvData::COLUMNS ) . CsvData::line( CsvData::row( 'post', 10, '=cmd', 'https://example.test/10/' ) );
check( 'export is formula safe', str_contains( $csv, "'=HYPERLINK" ) && str_contains( $csv, "'=cmd" ), $csv );
$rows = CsvData::parse( $csv );
is_same( 'round trip strips the guard', '=HYPERLINK("http://evil")', $rows[0]['title'] );
$same = CsvData::import( 'post', $csv, false );
is_same( 'unchanged export changes nothing', 0, $same['changed'] );

$in  = "\xEF\xBB\xBFid;title;noindex;canonical;keywords\n10;New title;no;https://example.test/c;x|y\n999;Ghost;;;\n10;;maybe;javascript:alert(1);\n";
$dry = CsvData::import( 'post', $in, true );
is_same( 'dry run count', 1, $dry['changed'] );
is_same( 'skipped lines', array( 3, 4 ), array_column( $dry['skipped'], 'line' ) );
is_same( 'dry run writes nothing', '=HYPERLINK("http://evil")', Meta::get( 'post', 10 )['title'] );
CsvData::import( 'post', $in, false );
$meta = Meta::get( 'post', 10 );
is_same( 'imported', array( 'New title', true, array( 'x', 'y' ), 'import', 'Line "one", two' ), array( $meta['title'], $meta['robots']['index'], $meta['keywords'], $meta['source'], $meta['description'] ) );
CsvData::import( 'post', "id,title\n10,!clear\n", false );
is_same( 'clear marker', '', Meta::get( 'post', 10 )['title'] );
$GLOBALS['t']['caps'] = array();
is_same( 'no right, no write', 0, CsvData::import( 'post', "id,title\n10,Hack\n", false )['changed'] );
check( 'bad csv', is_wp_error( CsvData::parse( 'a,b' ) ) && is_wp_error( CsvData::parse( "\xff\xfe" ) ) && is_wp_error( CsvData::parse( str_repeat( 'a', CsvData::MAX_BYTES + 1 ) ) ) );
check( 'bad type', is_wp_error( CsvData::import( 'option', $in ) ) );

// Head endpoint: only addresses of this site.
is_same( 'own', 'https://example.test/x?a=1', Head::own_url( 'https://example.test/x?a=1#f' ) );
foreach ( array( 'https://other.test/', 'https://example.test.evil.test/', 'https://user@example.test/', 'https://example.test:8080/', 'file:///etc/passwd', 'https://example.test/a b' ) as $url ) {
	is_same( "foreign {$url}", '', Head::own_url( $url ) );
}
foreach ( array( array( 'post_status' => 'private' ), array( 'post_status' => 'draft' ), array( 'post_password' => 'x' ) ) as $i => $props ) {
	$GLOBALS['t']['posts'][ 50 + $i ] = new WP_Post( array( 'ID' => 50 + $i ) + $props );
	check( "not viewable {$i}", ! Head::viewable( \UxStudio\Seo\Context::for_post( 50 + $i ) ) );
}
check( 'published is viewable', Head::viewable( \UxStudio\Seo\Context::for_post( 10 ) ) );
done();
