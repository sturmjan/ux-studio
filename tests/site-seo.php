<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * SEO data in the ux1-site export: read through the migration sources, texts filled in, own values first.
 *
 *   php tests/site-seo.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/helpers/seo-wp.php';
\UxStudio\Autoloader::register();

use UxStudio\Core\Bundle\Site\SiteSeo;
use UxStudio\Core\Bundle\Site\SiteWriter;

function get_plugins() { return array( 'wordpress-seo/wp-seo.php' => array( 'Name' => 'Yoast SEO', 'Version' => '1.0' ) ); }

$export = static function (): array {
	$dir = sys_get_temp_dir() . '/uxstudio-seo-' . bin2hex( random_bytes( 6 ) );
	$out = new SiteWriter( $dir );
	$seo = new SiteSeo( $out );
	$seo->export();
	$redirects = array();
	$seo->redirects( static function ( ...$row ) use ( &$redirects ) { $redirects[] = $row; } );
	$result = $out->finish( array() );
	$rows   = array();
	foreach ( is_file( $dir . '/seo.ndjson' ) ? file( $dir . '/seo.ndjson' ) : array() as $line ) {
		$row = json_decode( $line, true );
		$rows[ $row['kind'] . $row['id'] ] = $row['meta']['_uxstudio_seo'];
	}
	$settings = json_decode( (string) file_get_contents( $dir . '/seo.json' ), true );
	array_map( 'unlink', glob( $dir . '/*' ) );
	rmdir( $dir );
	return compact( 'seo', 'rows', 'settings', 'redirects', 'result' );
};

Site::reset();
Site::$options['active_plugins'] = array( 'wordpress-seo/wp-seo.php' );
Site::$options['wpseo_titles']   = array( 'separator' => 'sc-pipe', 'title-post' => '%%title%% %%sep%% %%sitename%%', 'title-page' => '%%title%%', 'noindex-page' => true, 'company_or_person' => 'company', 'company_name' => 'Acme' );
Site::$options['wpseo_premium']  = array( 'x' => 1 );
Site::$options['wpseo-premium-redirects-base'] = array(
	array( 'origin' => 'old', 'url' => 'new', 'type' => 301, 'format' => 'plain' ),
	array( 'origin' => '^a/(.*)', 'url' => 'b', 'type' => 302, 'format' => 'regex' ),
);
foreach ( array( 1 => 'post', 2 => 'post', 3 => 'page', 4 => 'post', 5 => 'page', 6 => 'post' ) as $id => $type ) {
	Site::$posts[ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_title' => 'Entry ' . $id ) );
}
Site::$meta['post'][1] = array( '_yoast_wpseo_title' => '%%title%% %%sep%% akce 50 %', '_yoast_wpseo_metadesc' => 'Popis', '_yoast_wpseo_meta-robots-noindex' => '1', '_yoast_wpseo_linkdex' => '70' );
Site::$meta['post'][2] = array( '_yoast_wpseo_title' => 'Yoast', '_uxstudio_seo' => array( 'title' => 'Own', 'source' => 'manual' ) );
Site::$meta['post'][3] = array( '_yoast_wpseo_metadesc' => 'Page' );
Site::$meta['post'][4] = array( '_uxstudio_seo' => array( 'description' => 'Only here' ) );

$x = $export();
check( 'variables are filled in with the separator of the old plugin', 'Entry 1 | akce 50 %' === ( $x['rows']['post1']['title'] ?? '' ), json_encode( $x['rows'] ) );
check( 'no score, no source', ! isset( $x['rows']['post1']['score'], $x['rows']['post1']['source'] ) && ! isset( $x['rows']['post2']['source'] ) );
check( 'own value wins', 'Own' === $x['rows']['post2']['title'] );
check( 'a type hidden by its template hides its entries', false === ( $x['rows']['post3']['robots']['index'] ?? null ) );
check( 'also those without any SEO data', array( 'robots' => array( 'index' => false ) ) === ( $x['rows']['post5'] ?? null ) && ! isset( $x['rows']['post6'] ), json_encode( $x['rows'] ) );
check( 'data of UX1 Studio alone are exported', 'Only here' === ( $x['rows']['post4']['description'] ?? '' ) );
check( 'values for the entry', array( 'title' => 'Entry 1 | akce 50 %', 'description' => 'Popis', 'noindex' => '1' ) === $x['seo']->of( 'post', 1 ), json_encode( $x['seo']->of( 'post', 1 ) ) );
check( 'templates keep their variables', '%title% %sep% %sitename%' === ( $x['settings']['options']['uxstudio_seo']['titles']['pt']['post']['title'] ?? '' ) );
check( 'organization', 'Acme' === ( $x['settings']['options']['uxstudio_seo']['entity']['name'] ?? '' ) );
check( 'redirects', 2 === count( $x['redirects'] ) && '/old' === $x['redirects'][0][0] && false === $x['redirects'][0][4] && true === $x['redirects'][1][4], json_encode( $x['redirects'] ) );

Site::$options['uxstudio_seo_runtime'] = array( 'enabled' => true );
$x = $export();
check( 'after the switch only data of UX1 Studio count', array( 'post2', 'post4' ) === array_keys( $x['rows'] ) && array() === $x['redirects'], json_encode( $x['rows'] ) );

Site::reset();
$x = $export();
check( 'a site without SEO data', array() === $x['rows'] && 'ux-studio' === $x['settings']['source'] && array() === $x['redirects'] );

finish();
