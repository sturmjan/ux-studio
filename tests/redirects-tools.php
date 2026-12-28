<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test: 404 monitor (exclusions, modes, flood cap, export), 404 fallback, .htaccess and nginx export,
 * CSV round trip, Importer::import_rows(), the public PHP API, the offers after removed posts and the abilities.
 *
 *   php tests/redirects-tools.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/fixtures/redirects-wp.php';

use UxStudio\Core\Settings;
use UxStudio\Modules\Redirects\Abilities;
use UxStudio\Modules\Redirects\Api;
use UxStudio\Modules\Redirects\Conditions;
use UxStudio\Modules\Redirects\Exporter;
use UxStudio\Modules\Redirects\Fallback;
use UxStudio\Modules\Redirects\Importer;
use UxStudio\Modules\Redirects\NotFoundLog;
use UxStudio\Modules\Redirects\Offers;
use UxStudio\Modules\Redirects\Repository;

$db   = $GLOBALS['wpdb'];
$rows = static fn() => $db->get_results( 'SELECT * FROM wp_uxstudio_redirects_404 ORDER BY id' );
$add  = static fn( array $in ) => Repository::save( $in, 'error' );

/* ── 404 monitor ── */
uxs_reset();
NotFoundLog::configure( array( 'exclude' => "# comment\n/feed\nends: .php\nexact: /exact/\nstarts: /tmp\nregex: ^/a\\d+$" ) );
ok( 'exclusions: every comparison, a bare line means contains', NotFoundLog::excluded( '/x/Feed' ) && NotFoundLog::excluded( '/a/b.PHP' ) && NotFoundLog::excluded( '/exact' ) && NotFoundLog::excluded( '/tmp/1' ) && NotFoundLog::excluded( '/a42' ) && ! NotFoundLog::excluded( '/x/tmp' ) && ! NotFoundLog::excluded( '/exactly' ) && ! NotFoundLog::excluded( '/ok' ) );
NotFoundLog::queue( '/gone', 'https://ref.test/1', 'Bot' );
NotFoundLog::queue( '/x.php' );
ok( 'nothing is written before shutdown', array() === $rows() && ! empty( $GLOBALS['uxs_actions']['shutdown'] ) );
NotFoundLog::flush();
NotFoundLog::queue( '/gone', 'https://ref.test/2', 'Other' );
NotFoundLog::flush();
$r = $rows();
ok( 'simple mode: one row per address, excluded ones skipped', 1 === count( $r ) && 2 === (int) $r[0]['hits'] && 'https://ref.test/2' === $r[0]['referrer'], $r );
uxs_reset();
NotFoundLog::configure( array( 'mode' => 'advanced' ) );
foreach ( array( 'https://ref.test/1', 'https://ref.test/2', 'https://ref.test/1' ) as $ref ) {
	NotFoundLog::queue( '/gone', $ref, 'Bot' );
	NotFoundLog::flush();
}
$r = $rows();
ok( 'advanced mode: one row per address, referrer and browser', 2 === count( $r ) && 2 === (int) $r[0]['hits'], $r );
uxs_reset();
NotFoundLog::configure( array( 'per_minute' => 5 ) );
$before = count( $db->queries );
for ( $i = 0; $i < 50; $i++ ) {
	NotFoundLog::queue( "/flood-$i" );
	NotFoundLog::flush();
}
$writes = array_filter( array_slice( $db->queries, $before ), static fn( $q ) => str_starts_with( $q, 'INSERT INTO wp_uxstudio_redirects_404' ) );
ok( 'flood cap: at most N writes per minute', 5 === count( $writes ) && 5 === count( $rows() ) );
$GLOBALS['uxs_transients']['uxstudio_404_rate'] = array( 1, 5 );
NotFoundLog::queue( '/next-minute' );
NotFoundLog::flush();
ok( 'the cap starts again in the next minute', 6 === count( $rows() ) );
ok( 'CSV export of the log', str_starts_with( NotFoundLog::export_csv(), 'url,hits,first_seen' ) && str_contains( NotFoundLog::export_csv(), '/flood-0' ) );
NotFoundLog::configure( array( 'limit' => 100 ) );
for ( $i = 0; $i < 110; $i++ ) {
	$db->insert( 'wp_uxstudio_redirects_404', array( 'url_hash' => sha1( "t$i" ), 'url' => "/t$i", 'first_seen' => $GLOBALS['uxs_now'], 'last_seen' => $GLOBALS['uxs_now'] ) );
}
NotFoundLog::cleanup( 0 );
ok( 'row limit is enforced', 100 === count( $rows() ) );
NotFoundLog::configure( array( 'ignore_query' => true ) );
function is_404() { return true; }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function wp_doing_cron() { return false; }
function rest_get_url_prefix() { return 'wp-json'; }
$GLOBALS['pagenow']          = 'index.php';
$_SERVER['REQUEST_METHOD']   = 'GET';
$_SERVER['REQUEST_URI']      = '/Missing?utm=1';
uxs_reset();
NotFoundLog::record();
NotFoundLog::flush();
ok( 'ignore query parameters', '/missing' === $rows()[0]['url'], $rows() );
NotFoundLog::configure( array() );

/* ── Fallback ── */
$fallback = static function ( array $settings ): Fallback {
	$GLOBALS['uxs_options']['uxstudio_redirects'] = $settings;
	return new Fallback( new Settings( 'uxstudio_redirects' ) );
};
$_SERVER['REQUEST_URI'] = '/missing';
ok( 'fallback off by default', '' === $fallback( array() )->target() );
ok( 'fallback to homepage', 'https://example.test/' === $fallback( array( 'fallback_404' => 'home' ) )->target() );
ok( 'fallback to a path or http address only', 'https://example.test/nf/' === $fallback( array( 'fallback_404' => 'custom', 'fallback_404_url' => '/nf/' ) )->target() && '' === $fallback( array( 'fallback_404' => 'custom', 'fallback_404_url' => '//evil.test' ) )->target() && '' === $fallback( array( 'fallback_404' => 'custom', 'fallback_404_url' => 'javascript:alert(1)' ) )->target() );
$_SERVER['REQUEST_URI'] = '/nf';
ok( 'fallback never redirects an address to itself', '' === $fallback( array( 'fallback_404' => 'custom', 'fallback_404_url' => '/nf/' ) )->target() );
$GLOBALS['uxs_options']['uxstudio_active_modules'] = array( 'redirect-404-to-homepage' );
ok( 'the homepage module takes precedence', Fallback::other_module_active() );

/* ── Server configuration export ── */
uxs_reset();
$add( array( 'source' => '/Old Page.html', 'target' => '/new/' ) );
$add( array( 'source' => '/q?b=2&a=1', 'target' => '/q-new' ) );
$add( array( 'source' => '/gone', 'code' => 410 ) );
$add( array( 'source' => '/law', 'code' => 451 ) );
$add( array( 'source' => '^/p/(\d+)$', 'match_type' => 'regex', 'target' => '/produkt/$1' ) );
$add( array( 'source' => 'sleva', 'match_type' => 'contains', 'target' => '/akce/?x=$y%20' ) );
$add( array( 'source' => '/secret', 'target' => '/in', 'conditions' => array( array( 'type' => 'login', 'value' => 'in' ) ) ) );
$add( array( 'source' => '/off', 'target' => '/x', 'enabled' => false ) );
$ht = Exporter::htaccess();
$ng = Exporter::nginx();
ok( 'htaccess: exact rule escaped, case insensitive', str_contains( $ht, 'RewriteRule ^old\ page\.html/?$ https://example.test/new/ [R=301,NE,L,NC]' ), $ht );
ok( 'htaccess: 410 and 451', str_contains( $ht, '^gone/?$ - [G,L,NC]' ) && str_contains( $ht, '^law/?$ - [R=451,L,NC]' ), $ht );
ok( 'htaccess: regex anchored without the leading slash, capture kept', str_contains( $ht, 'RewriteRule ^p/(\d+)$ https://example.test/produkt/$1 [' ), $ht );
ok( 'htaccess: a literal $ and % in a target are escaped', str_contains( $ht, '/akce/?x=\$y\%20' ), $ht );
ok( 'htaccess: query condition', str_contains( $ht, 'RewriteCond %{QUERY_STRING} ^a\=1&b\=2$' ), $ht );
$GLOBALS['uxs_options']['uxstudio_redirects'] = array( 'pass_query' => false );
ok( 'query carrying follows the module setting', str_contains( Exporter::htaccess(), 'https://example.test/new/ [R=301,NE,QSD,L,NC]' ) && ! str_contains( Exporter::nginx(), '$is_args' ) );
unset( $GLOBALS['uxs_options']['uxstudio_redirects'] );
ok( 'conditional and switched-off rules are not exported', ! str_contains( $ht, 'secret' ) && ! str_contains( $ht, 'off/' ) && str_contains( $ht, '# skipped rule' ) && ! str_contains( $ng, 'secret' ) );
ok( 'nginx: exact, 410, regex', str_contains( $ng, 'if ($uri ~* "^/old page\.html/?$") { return 301 "https://example.test/new/$is_args$args"; }' ) && str_contains( $ng, 'if ($uri ~* "^/gone/?$") { return 410; }' ) && str_contains( $ng, 'if ($uri ~* "^/p/(\d+)$") { return 301 "https://example.test/produkt/$1"; }' ), $ng );
ok( 'nginx: no variable injection from a literal target', str_contains( $ng, '?x=%24y' ), $ng );
$evil = array( array( 'id' => 9, 'match_type' => 'exact', 'source_key' => "/a\nRewriteRule .* /x", 'target' => '/b', 'code' => 301, 'target_post_id' => 0, 'conditions' => '', 'enabled' => 1 ) );
ok( 'control characters can never add a directive', ! str_contains( Exporter::htaccess( $evil ), "\nRewriteRule .*" ) && ! str_contains( Exporter::nginx( $evil ), 'RewriteRule' ) );
$q = array( array( 'id' => 1, 'match_type' => 'exact', 'source_key' => '/a"b', 'target' => '/c', 'code' => 301, 'target_post_id' => 0, 'conditions' => '' ) );
ok( 'quotes are escaped', str_contains( Exporter::htaccess( $q ), 'a\"b' ) && str_contains( Exporter::nginx( $q ), 'a\"b' ) );

/* A foreign regex must not be able to close a quote or a line and smuggle a directive in. */
$rx = static fn( string $key, string $target = '/c' ): array => array( array( 'id' => 5, 'match_type' => 'regex', 'source_key' => $key, 'target' => $target, 'code' => 301, 'target_post_id' => 0, 'conditions' => '' ) );
$bs = chr( 92 );
foreach ( array(
	'backslash before a quote' => '^/a' . $bs . '"; return 200 x; #',
	'backslash at the end'     => '^/a' . $bs,
	'backslash before a space' => '^/a' . $bs . ' [P]',
) as $name => $key ) {
	$h = Exporter::htaccess( $rx( $key ) );
	$n = Exporter::nginx( $rx( $key ) );
	ok( "$name: left out with a reason", str_contains( $h, '# skipped rule #5' ) && str_contains( $n, '# skipped rule #5' ) && ! str_contains( $h, 'RewriteRule' ) && ! str_contains( $n, 'return ' ), $h . $n );
}
ok( 'a backslash in the target is left out', str_contains( Exporter::nginx( $rx( '^/a$', '/b' . $bs ) ), '# skipped' ) && str_contains( Exporter::htaccess( $rx( '^/a$', '/b' . $bs ) ), '# skipped' ) );
$h = Exporter::htaccess( $rx( '^/a' . $bs . $bs . '"b$' ) );
ok( 'an even run keeps the quote escaped', str_contains( $h, 'a' . $bs . $bs . $bs . '"b$' ), $h );
ok( 'a leading apostrophe cannot open a quoted argument', str_contains( Exporter::htaccess( $rx( "'x" ) ), 'RewriteRule ' . $bs . "'x " ) );
ok( 'other variables in a regex target are not interpolated by nginx', str_contains( Exporter::nginx( $rx( '^/a$', '/b?c=$http_cookie' ) ), '%24http_cookie' ) );

/* ── CSV round trip ── */
uxs_reset();
$add( array( 'source' => '/c1', 'target' => '/d1', 'group' => 'G', 'starts_at' => '2027-01-01', 'ends_at' => '2027-02-01' ) );
$add( array( 'source' => 'kus', 'match_type' => 'contains', 'code' => 451 ) );
$csv = Importer::export_csv();
ok( 'CSV has the new columns', str_contains( strtok( $csv, "\n" ), 'group,starts_at,ends_at' ), $csv );
uxs_reset();
$res  = Importer::csv( $csv, 'update', false );
$list = Repository::list( array( 'orderby' => 'id', 'order' => 'asc' ) )['items'];
ok( 'CSV round trip keeps match type, code, group and window', 2 === ( $res['summary']['created'] ?? 0 ) && 'G' === $list[0]['group'] && '2027-01-01 00:00:00' === $list[0]['starts_at'] && 'contains' === $list[1]['match_type'] && 451 === $list[1]['code'], array( $res, $list ) );
Importer::csv( "source,target\n/c1,/d2", 'update', false );
ok( 'a CSV without the columns keeps group and window', 'G' === Repository::list( array( 'search' => '/c1' ) )['items'][0]['group'] );

/* ── import_rows ── */
uxs_reset();
$input = array(
	array( 'sources' => array( '/one', '/uno' ), 'match' => 'exact', 'target' => '/target', 'code' => 301, 'enabled' => true, 'hits' => 12, 'group' => 'RM', 'updated' => '2026-01-01 10:00:00' ),
	array( 'sources' => array( '/one' ), 'target' => '/newer-target', 'code' => 302, 'updated' => '2026-02-01 10:00:00' ),
	array( 'sources' => array( 'part' ), 'match' => 'start', 'target' => '/s' ),
	array( 'sources' => array( '/loop-a' ), 'target' => '/loop-b' ),
	array( 'sources' => array( '/loop-b' ), 'target' => '/loop-c' ),
	array( 'sources' => array( '/loop-c' ), 'target' => '/loop-a' ),
	array( 'sources' => array(), 'target' => '/x' ),
	array( 'sources' => array( '/bad' ), 'target' => '/x', 'code' => 999 ),
	array( 'sources' => array( '/off' ), 'code' => 410, 'enabled' => false ),
	'garbage',
);
$dry = Importer::import_rows( $input, 'rank-math', array( 'dry_run' => true ) );
ok( 'dry run writes nothing and already sees the loop', 0 === Repository::list( array() )['total'] && in_array( 'loop', array_merge( ...array_map( static fn( $x ) => array_column( $x['errors'], 'code' ), $dry['results'] ) ), true ), $dry );
$res = Importer::import_rows( $input, 'rank-math' );
ok( 'one rule per source; duplicates, loops and bad rows reported', 1 === $res['summary']['duplicate'] && 6 === $res['summary']['created'] && 3 === $res['summary']['error'] && $dry['summary']['error'] === $res['summary']['error'], $res['summary'] );
$one = Repository::list( array( 'search' => '/one' ) )['items'][0];
ok( 'the newer duplicate wins', '/newer-target' === $one['target'] && 302 === $one['code'] && 'rank-math' === $one['origin'], $one );
$uno = Repository::list( array( 'search' => '/uno' ) )['items'][0];
ok( 'hits, group and updated are kept', 12 === $uno['hits'] && 'RM' === $uno['group'] && '2026-01-01 10:00:00' === $uno['updated_at'], $uno );
ok( 'targets are kept as given (no flattening)', '/loop-b' === Repository::list( array( 'search' => '/loop-a' ) )['items'][0]['target'] );
$again = Importer::import_rows( $input, 'rank-math' );
ok( 'a second run creates nothing', 0 === ( $again['summary']['created'] ?? 0 ) && ( ( $again['summary']['skipped'] ?? 0 ) + ( $again['summary']['unchanged'] ?? 0 ) ) >= 5, $again['summary'] );
$newer = Importer::import_rows( array( array( 'sources' => array( '/uno' ), 'target' => '/older', 'updated' => '2020-01-01' ), array( 'sources' => array( '/one' ), 'target' => '/newest', 'updated' => '2027-01-01' ) ), 'yoast', array( 'on_conflict' => 'newer' ) );
ok( 'on_conflict newer replaces only older rules', 1 === ( $newer['summary']['updated'] ?? 0 ) && 1 === ( $newer['summary']['skipped'] ?? 0 ), $newer['summary'] );
uxs_reset();
$res = Importer::import_rows( array( array( 'sources' => array( '/s1' ), 'target' => '/t' ), array( 'sources' => array( '/s2' ), 'target' => '/t', 'enabled' => false ) ), 'yoast', array( 'enabled' => false ) );
ok( 'staged import creates everything off and lists what should be on', 0 === Repository::list( array( 'enabled' => true ) )['total'] && 1 === count( $res['activate_ids'] ) && 2 === count( $res['created_ids'] ), $res );

/* ── Public API and offers ── */
uxs_reset();
$GLOBALS['uxs_posts'][7] = (object) array( 'ID' => 7, 'post_status' => 'publish', 'post_type' => 'post', 'post_name' => 'clanek', 'post_title' => 'Clanek' );
$GLOBALS['uxs_posts'][8] = (object) array( 'ID' => 8, 'post_status' => 'publish', 'post_type' => 'post', 'post_name' => 'jiny', 'post_title' => 'Jiny' );
Offers::remember( 7 );
ok( 'a removed published post is offered, nothing is redirected', isset( Offers::all()[7] ) && '/clanek' === Offers::all()[7]['path'] && 0 === Repository::list( array() )['total'] );
ok( 'offer can be answered with 410', Offers::resolve( 7, 'gone' ) && array() === Offers::all() && 410 === Repository::list( array() )['items'][0]['code'] );
Offers::remember( 7 );
ok( 'an address already covered is not offered again', array() === Offers::all() );
uxs_reset();
Offers::remember( 7 );
Offers::remember( 8 );
$GLOBALS['uxs_posts'][9] = (object) array( 'ID' => 9, 'post_status' => 'draft', 'post_type' => 'page', 'post_name' => 'clanek', 'post_title' => 'Again' );
$GLOBALS['uxs_url_ids'] = array( home_url( '/clanek' ) => 9 );
ok( 'a draft at the address keeps the offer', array( 8, 7 ) === array_keys( Offers::open() ) );
ok( 'the limit is kept', array( 8 ) === array_keys( Offers::open( 1 ) ) );
$GLOBALS['uxs_posts'][9]->post_status = 'publish';
ok( 'published content at the same address drops the offer for good', array( 8 ) === array_keys( Offers::open() ) && array( 8 ) === array_keys( Offers::all() ) );
$GLOBALS['uxs_url_ids'] = array( home_url( '/jiny' ) => 9 );
ok( 'a guess that lives at another address does not count', array( 8 ) === array_keys( Offers::open() ) );
$GLOBALS['uxs_url_ids'] = array();
$r = Api::create( array( 'source' => '/stare', 'to_post' => 8 ) );
ok( 'API: redirect to a post', 'created' === $r['status'] && 8 === (int) Repository::get( $r['id'] )['target_post_id'], $r );
$to = Api::rules_for_post( 8 )['to'];
$r2 = Api::create( array( 'from_post' => 8, 'target' => '/jinam', 'code' => 302 ) );
$around = Api::rules_for_post( 8 );
ok( 'API: rules leading from and to a post', '/jiny' === $around['path'] && array( $r2['id'] ) === array_column( $around['from'], 'id' ) && array( $r['id'] ) === array_column( $to, 'id' ), array( $around, $to ) );
ok( 'API: redirecting the post re-points rules that led to it (no chain)', '/jinam' === Repository::get( $r['id'] )['target'] );
ok( 'API: delete goes to the trash', Api::delete( $r2['id'] ) && null === Repository::get( $r2['id'] ) );

/* ── Abilities ── */
$defs = array_column( Abilities::definitions(), null, 'slug' );
$item = $defs['upsert-rules']['schema']['properties']['items']['items']['properties'];
ok( 'upsert-rules knows the new fields', isset( $item['group'], $item['starts_at'], $item['ends_at'] ) && Repository::MATCH_TYPES === $item['match_type']['enum'] && in_array( 451, $item['code']['enum'], true ) );
ok( 'bulk, trash, restore and export abilities exist', isset( $defs['bulk-rules'], $defs['list-trash'], $defs['restore-rules'], $defs['export-config'] ) );
ok( 'MCP schema accepts the new fields', array() === \UxStudio\Core\Mcp\Schema::validate( $defs['upsert-rules']['schema'], array( 'items' => array( array( 'source' => 'x1', 'match_type' => 'ends', 'code' => 451, 'group' => 'g', 'starts_at' => '2027-01-01', 'ends_at' => '' ) ) ) ) );

uxs_done();
