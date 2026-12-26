<?php
/**
 * robots.txt: matching as in RFC 9309, validation and the composed virtual file.
 * Needs no WordPress: php tests/seo-robots.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Urls\Robots;
use UxStudio\Seo\Urls\RobotsRules;

function site_url() { return 'https://example.test'; }

$txt = "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\nDisallow: /*.pdf$\nDisallow: /private\n\nUser-agent: GPTBot\nUser-agent: CCBot\nDisallow: /\n\nUser-agent: Googlebot\nDisallow: /nogoogle/\n\nUser-agent: Googlebot-Image\nAllow: /\n";
$ok  = static fn ( string $bot, string $url ) => RobotsRules::test( $txt, $bot, $url )['allowed'];

check( 'plain page', $ok( 'bingbot', 'https://example.test/about/' ) );
check( 'admin blocked', ! $ok( 'bingbot', '/wp-admin/options.php' ) );
check( 'longer allow wins', $ok( 'bingbot', '/wp-admin/admin-ajax.php?action=x' ) );
check( 'end anchor matches', ! $ok( 'bingbot', '/files/a.pdf' ) );
check( 'end anchor does not match a query', $ok( 'bingbot', '/files/a.pdf?dl=1' ) );
check( 'prefix match', ! $ok( 'bingbot', '/private-offer' ) );
check( 'named group blocks all', ! $ok( 'GPTBot', '/' ) );
check( 'group with two agents', ! $ok( 'CCBot/2.0', '/about/' ) );
check( 'own group replaces the star group', $ok( 'Googlebot', '/wp-admin/x' ) );
check( 'own group rule', ! $ok( 'Mozilla/5.0 (compatible; Googlebot/2.1)', '/nogoogle/page' ) );
check( 'most specific agent wins', $ok( 'Googlebot-Image', '/nogoogle/page' ) );
check( 'robots.txt is always allowed', $ok( 'GPTBot', '/robots.txt' ) );
is_same( 'matched rule', '/private', RobotsRules::test( $txt, 'x', '/private/a' )['rule']['path'] );
is_same( 'matched agent', '*', RobotsRules::test( $txt, 'x', '/' )['agent'] );
check( 'no groups at all', RobotsRules::test( '', 'x', '/a' )['allowed'] );
check( 'empty disallow allows', RobotsRules::test( "User-agent: *\nDisallow:\n", 'x', '/a' )['allowed'] );
check( 'tie: allow wins', RobotsRules::test( "User-agent: *\nDisallow: /a\nAllow: /a\n", 'x', '/a' )['allowed'] );
check( 'star in the middle', RobotsRules::matches( '/a/*/c', '/a/b/b/c/d' ) );
check( 'star in the middle, miss', ! RobotsRules::matches( '/a/*/c', '/a/b' ) );
check( 'anchored after star', RobotsRules::matches( '/*ab$', '/xabab' ) );
check( 'anchored exact', RobotsRules::matches( '/a$', '/a' ) && ! RobotsRules::matches( '/a$', '/ab' ) );
$start = microtime( true );
RobotsRules::matches( str_repeat( '*a', 200 ) . 'b', str_repeat( 'a', 5000 ) );
check( 'hostile pattern stays fast', microtime( true ) - $start < 0.5 );

$problems = RobotsRules::validate( "Disallow: /x\nnonsense\nUser-agent: *\nDisallow: /\nDisallow: wp\nSitemap: /s.xml\nFoo: 1\n" );
is_same( 'problem lines', array( 1, 2, 4, 5, 6, 7 ), array_column( $problems, 'line' ) );
is_same( 'blocking everything is a warning', 'warning', $problems[2]['level'] );
is_same( 'clean file', array(), RobotsRules::validate( $txt ) );

// Composed file.
$base = Robots::core_default();
$out  = Robots::compose( $base, array( 'content' => '', 'blocked_bots' => array( 'GPTBot', 'Nobody' ), 'sitemap_line' => true ) );
check( 'keeps the default', str_contains( $out, 'Disallow: /wp-admin/' ) );
check( 'blocks the chosen bot only', str_contains( $out, "User-agent: GPTBot\nDisallow: /" ) && ! str_contains( $out, 'Nobody' ) && ! str_contains( $out, 'ClaudeBot' ) );
check( 'sitemap line', str_contains( $out, 'Sitemap: https://example.test/sitemap_index.xml' ) );
check( 'the composed text is valid', array() === RobotsRules::validate( $out ) );
check( 'tester sees the block', ! RobotsRules::test( $out, 'GPTBot', '/' )['allowed'] && RobotsRules::test( $out, 'Googlebot', '/' )['allowed'] );
$own = Robots::compose( $base, array( 'content' => "User-agent: *\r\nDisallow: /x\r\nSitemap: https://example.test/sitemap_index.xml", 'blocked_bots' => array(), 'sitemap_line' => true ) );
is_same( 'own content replaces the default, no second sitemap line', "User-agent: *\nDisallow: /x\nSitemap: https://example.test/sitemap_index.xml\n", $own );

is_same( 'a hidden site keeps the text of WordPress', 'core', Robots::filter( 'core', '0' ) );
add_filter( 'uxstudio_seo_output_allowed', static fn () => false );
is_same( 'another SEO plugin: nothing added', 'core', Robots::filter( 'core', '1' ) );
done();
