<?php
/**
 * Standalone test of the site analyzer: page tests, SSRF guard, scoring. `php tests/seo-analysis.php`.
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stats-stubs.php';

use UxStudio\Core\PinnedHttp;
use UxStudio\Seo\Stats\Analysis\Checks;
use UxStudio\Seo\Stats\Analysis\Html;
use UxStudio\Seo\Stats\Analysis\PageCheck;
use UxStudio\Seo\Stats\Analysis\SiteAnalyzer;

$page = '<!DOCTYPE html><html lang="cs"><head><meta charset="utf-8"><title>Příliš žluťoučký kůň úpěl ďábelské ódy v lese</title>'
	. '<meta name="description" content="' . str_repeat( 'popis ', 15 ) . '"><meta name="viewport" content="width=device-width">'
	. '<link rel="canonical" href="https://shop.test/x/"><meta property="og:title" content="a"><meta property="og:image" content="b">'
	. '<script type="application/ld+json">{"@graph":[{"@type":"WebPage"},{"@type":"Organization"}]}</script></head>'
	. '<body><h1>Nadpis</h1><img src="a.jpg"><img src="b.jpg" alt=""><p>' . str_repeat( 'slovo ', 320 ) . '</p><script>var hidden = "x y z";</script></body></html>';

$h = Html::parse( $page );
is_same( 'UTF-8 title', 'Příliš žluťoučký kůň úpěl ďábelské ódy v lese', $h['title'] );
is_same( 'one h1', 1, $h['h1'] );
is_same( 'schema types', array( 'WebPage', 'Organization' ), $h['schema'] );
is_same( 'only the missing alt', array( 'a.jpg' ), $h['no_alt'] );
is_same( 'words without scripts', 321, $h['words'] );
$by = static fn ( array $results ): array => array_column( $results, 'status', 'id' );
$ok = $by( PageCheck::page_results( $h, 'https://shop.test/x' ) );
is_same( 'good page', array( 'pass', 'pass', 'pass', 'pass', 'pass' ), array( $ok['title'], $ok['h1'], $ok['noindex'], $ok['canonical'], $ok['schema'] ) );
$bad = $by( PageCheck::page_results( Html::parse( '<html><head><meta name="robots" content="noindex"></head><body><h1>a</h1><h1>b</h1></body></html>' ), 'https://shop.test/' ) );
is_same( 'bad page', array( 'fail', 'fail', 'warn', 'fail' ), array( $bad['title'], $bad['description'], $bad['h1'], $bad['noindex'] ) );
is_same( 'header noindex', 'fail', $by( PageCheck::page_results( $h, 'https://shop.test/x', 'noindex, nofollow' ) )['noindex'] );
is_same( 'empty document', 0, Html::parse( '' )['h1'] );

is_same( 'whole site blocked', true, PageCheck::blocks_all( "User-agent: *\nDisallow: /" ) );
is_same( 'group of two agents', true, PageCheck::blocks_all( "User-agent: *\nUser-agent: Bingbot\nDisallow: /" ) );
is_same( 'another robot only', false, PageCheck::blocks_all( "User-agent: BadBot\nDisallow: /\n\nUser-agent: *\nDisallow: /wp-admin/" ) );

$score = Checks::score( array( Checks::result( 'title', 'pass' ), Checks::result( 'h1', 'fail' ), Checks::result( 'https', 'warn' ), Checks::result( 'index_data', 'info' ) ) );
is_same( 'weighted score', array( 'score' => 57, 'passed' => 1, 'warnings' => 1, 'failed' => 1 ), $score );
is_same( 'every check has texts', array(), array_diff( array_keys( Checks::WEIGHTS ), array_keys( Checks::texts() ) ) );
is_same( 'failures first', 'h1', Checks::describe( array( Checks::result( 'title', 'pass' ), Checks::result( 'h1', 'fail' ) ) )[0]['id'] );
is_same( 'samples capped', 20, count( Checks::result( 'h1', 'fail', 99, array_fill( 0, 99, array( 'label' => 'x' ) ) )['items'] ) );

$acc = array( 'scanned' => 0, 'thin' => array( 0, array() ), 'h1' => array( 0, array() ), 'alt' => array( 0, array() ) );
SiteAnalyzer::content( $acc, 1, 'Short', '<h1>x</h1><img src="a" alt=""><p>few words</p>' );
SiteAnalyzer::content( $acc, 2, 'Long', '<img src="a" alt="A dog">' . str_repeat( 'slovo ', 400 ) );
is_same( 'content counts', array( 2, 1, 1, 1 ), array( $acc['scanned'], $acc['thin'][0], $acc['h1'][0], $acc['alt'][0] ) );

is_same( 'scheme added', 'https://shop.test', PageCheck::clean_url( 'shop.test' ) );
is_same( 'other schemes refused', '', PageCheck::clean_url( 'file:///etc/passwd' ) );
is_same( 'credentials refused', '', PageCheck::clean_url( 'http://a:b@shop.test/' ) );

// SSRF: private addresses, also as a redirect target.
$dns = array( 'shop.test' => array( '93.184.216.34' ), 'internal.test' => array( '10.0.0.5' ), 'mixed.test' => array( '93.184.216.34', '127.0.0.1' ) );
PinnedHttp::set_resolver( static fn ( string $host ) => $dns[ $host ] ?? ( filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : array() ) );
PinnedHttp::set_transport( static fn ( string $url, array $args ) => t_http( $url, $args ) );
$routes = array();
$GLOBALS['t']['responder'] = static function ( $url ) use ( &$routes, $page ) {
	return $routes[ $url ] ?? t_response( '', 404 );
};
foreach ( array( 'http://internal.test/', 'http://127.0.0.1/', 'http://169.254.169.254/latest/', 'http://[::1]/', 'https://mixed.test/' ) as $target ) {
	$GLOBALS['t']['http'] = array();
	check( "blocked $target", is_wp_error( PageCheck::run( $target ) ) && ! $GLOBALS['t']['http'] );
}
$routes = array( 'https://shop.test/' => t_response( '', 302, array( 'location' => 'http://internal.test/admin' ) ) );
$GLOBALS['t']['http'] = array();
check( 'redirect into the network is blocked', is_wp_error( PageCheck::run( 'https://shop.test/' ) ) );
is_same( 'only the public hop was requested', 1, count( $GLOBALS['t']['http'] ) );

$routes = array(
	'https://shop.test/a'          => t_response( '', 301, array( 'location' => '/b' ) ),
	'https://shop.test/b'          => t_response( '', 301, array( 'location' => 'https://shop.test/x/' ) ),
	'https://shop.test/x/'         => t_response( $page ),
	'https://shop.test/robots.txt' => t_response( "User-agent: *\nDisallow: /cart\nSitemap: https://shop.test/sm.xml" ),
	'https://shop.test/sm.xml'     => t_response( '<?xml version="1.0"?><urlset></urlset>' ),
);
$run = PageCheck::run( 'https://shop.test/a' );
is_same( 'final address', 'https://shop.test/x/', $run['url'] );
$status = $by( $run['results'] );
is_same( 'chain reported', array( 'fail', 'pass', 'pass', 'pass' ), array( $status['redirects'], $status['robots_txt'], $status['sitemap'], $status['status_code'] ) );
$routes = array( 'https://shop.test/l' => t_response( '', 302, array( 'location' => '/l' ) ) );
check( 'redirect loop ends', is_wp_error( PageCheck::run( 'https://shop.test/l' ) ) );
check( 'size is limited', 2097152 >= $GLOBALS['t']['http'][ array_key_last( $GLOBALS['t']['http'] ) ]['args']['limit_response_size'] );

// Without the master switch there is nothing to analyze.
check( 'needs SEO on', is_wp_error( SiteAnalyzer::start() ) );
$GLOBALS['t']['options']['uxstudio_seo'] = array( 'enabled' => true );
is_same( 'starts in the queue', true, SiteAnalyzer::start() );
is_same( 'queued', 'stats_analysis', t_pushes()[0]['job'] );
is_same( 'running', true, SiteAnalyzer::status()['running'] );

done();
