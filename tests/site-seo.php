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

use UxStudio\Core\Bundle\Site\SiteExport;
use UxStudio\Core\Bundle\Site\SiteSeo;
use UxStudio\Core\Bundle\Site\SiteWriter;

function wp_get_attachment_url( $id ) { return 'https://example.test/up/' . (int) $id . '.jpg'; }
function get_plugins() { return $GLOBALS['uxs_plugins'] ?? array( 'wordpress-seo/wp-seo.php' => array( 'Name' => 'Yoast SEO', 'Version' => '1.0' ) ); }

$export = static function (): array {
	$dir = sys_get_temp_dir() . '/uxstudio-seo-' . bin2hex( random_bytes( 6 ) );
	$out = new SiteWriter( $dir );
	$seo = new SiteSeo( $out, array( 'post', 'page' ), array( 'category' ) );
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

/* ── Limits of the whole site, the front page, private content ── */
$site = static function ( array $titles, array $more = array() ) use ( $export ): array {
	Site::reset();
	Site::$options['active_plugins'] = array( 'wordpress-seo/wp-seo.php' );
	Site::$options['blogname']       = 'Blog';
	Site::$options['wpseo_titles']   = $titles;
	Site::$options                   = $more + Site::$options;
	foreach ( array( 1 => 'post', 5 => 'page', 6 => 'page', 7 => 'complaint', 8 => 'post' ) as $id => $type ) {
		Site::$posts[ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_title' => 'Entry ' . $id, 'post_status' => 8 === $id ? 'trash' : 'publish' ) );
	}
	Site::$meta['post'][7] = array( '_yoast_wpseo_metadesc' => 'Private complaint' );
	Site::$meta['post'][8] = array( '_yoast_wpseo_metadesc' => 'In the trash' );
	\UxStudio\Core\Migration\PluginInfo::flush();
	foreach ( \UxStudio\Core\Migration\SourceRegistry::all() as $source ) { if ( method_exists( $source, 'forget' ) ) { $source->forget(); } }
	return $export();
};
$front = array( 'show_on_front' => 'page', 'page_on_front' => 5 );
$x     = $site( array(), $front + array( 'uxstudio_seo' => array( 'titles' => array( 'pt' => array( 'page' => array( 'robots' => array( 'index' => false ) ) ) ) ) ) );
check( 'the front page of a hidden type stays visible', ! isset( $x['rows']['post5'] ) && false === ( $x['rows']['post6']['robots']['index'] ?? null ), json_encode( $x['rows'] ) );
$yoast = $site( array( 'title-page' => '%%title%%', 'noindex-page' => true ), $front );
check( 'Yoast hides the front page with the pages', false === ( $yoast['rows']['post5']['robots']['index'] ?? null ), json_encode( $yoast['rows'] ) );
check( 'types that are not exported and the trash stay out', ! isset( $x['rows']['post7'] ) && ! isset( $x['rows']['post8'] ), json_encode( $x['rows'] ) );
$x = $site( array(), array( 'uxstudio_seo' => array( 'titles' => array( 'robots_default' => array( 'index' => false, 'max_snippet' => -1, 'noarchive' => true ) ) ) ) );
check( 'a site hidden as a whole hides every entry', array( 'index' => false, 'noarchive' => true ) === ( $x['rows']['post1']['robots'] ?? null ) && isset( $x['rows']['post5'], $x['rows']['post6'] ), json_encode( $x['rows'] ) );

/* ── Canonical, organization ── */
$x = $site( array( 'company_or_person' => 'company', 'company_logo_id' => 3 ), array( 'wpseo_social' => array( 'facebook_site' => 'https://facebook.com/acme' ) ) );
$e = $x['settings']['options']['uxstudio_seo']['entity'];
check( 'organization without a name takes the name of the site, Facebook is a profile', 'Blog' === ( $e['name'] ?? '' ) && in_array( 'https://facebook.com/acme', $e['profiles'] ?? array(), true ), json_encode( $e ) );
check( 'addresses of this site are relative in any scheme', '/a/' === SiteExport::relative( 'http://example.test/a/' ) && '/' === SiteExport::relative( 'https://example.test' ) && 'https://example.tested/a' === SiteExport::relative( 'https://example.tested/a' ) );

/* ── Which plugin ── */
$GLOBALS['uxs_plugins'] = array( 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' => array( 'Name' => 'AIOSEO Pro', 'Version' => '5.0' ) );
$x = $site( array( 'title-post' => 'Old %%title%%' ), array( 'active_plugins' => array( 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ), 'aioseo_options' => json_encode( array( 'searchAppearance' => array( 'global' => array( 'separator' => '-', 'siteTitle' => '#site_title' ) ) ) ) ) );
check( 'the active paid edition wins over data left by an older plugin', 'all-in-one-seo-pack' === $x['settings']['source'], $x['settings']['source'] );
$GLOBALS['uxs_plugins'] = array();
$x = $site( array(), array( 'active_plugins' => array(), 'wpseo_titles' => false ) );
Site::$options = array( 'active_plugins' => array() );
Site::$meta    = array( 'post' => array( 1 => array( 'redirect' => 'thank-you' ) ), 'term' => array(), 'user' => array() );
$x = $export();
check( 'a generic field called redirect is not The SEO Framework', 'ux-studio' === $x['settings']['source'] && array() === $x['redirects'], json_encode( array( $x['settings']['source'], $x['redirects'] ) ) );
unset( $GLOBALS['uxs_plugins'] );

/* ── Variables in another syntax ── */
$slim = \UxStudio\Core\Migration\SourceRegistry::get( 'slim-seo' );
check( 'leftover variables are named', array( '{{ post.custom_field._price }}' ) === $slim->leftovers( '%title% - {{ post.custom_field._price }}' ), json_encode( $slim->leftovers( '%title% - {{ post.custom_field._price }}' ) ) );

Site::reset();
\UxStudio\Core\Migration\PluginInfo::flush();
$x = $export();
check( 'a site without SEO data', array() === $x['rows'] && 'ux-studio' === $x['settings']['source'] && array() === $x['redirects'] );

finish();
