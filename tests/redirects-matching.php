<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test: match types (exact, contains, starts, ends, regex), their order, code 451, loop protection
 * across types, the compiled state and its size limit, scheduling, trash and bulk actions.
 *
 *   php tests/redirects-matching.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/fixtures/redirects-wp.php';

use UxStudio\Modules\Redirects\Actions;
use UxStudio\Modules\Redirects\Conditions;
use UxStudio\Modules\Redirects\Engine;
use UxStudio\Modules\Redirects\Repository;
use UxStudio\Modules\Redirects\Schedule;
use UxStudio\Modules\Redirects\Trash;
use UxStudio\Modules\Redirects\Url;

$add = static function ( array $in, string $conflict = 'error' ): array {
	$r = Repository::save( $in, $conflict );
	return $r + array( 'codes' => array_column( $r['errors'], 'code' ) );
};
$hit = static function ( string $url, ?array $ctx = null ): ?array {
	$p = Url::parse_source( $url );
	$m = Repository::match( $p['path'], $p['query'], $ctx ?? Conditions::blank_context(), $p['path_cs'] );
	return $m ? array( (int) $m['rule']['id'], $m['target'] ) : null;
};

/* ── Matching matrix ── */
uxs_reset();
$exact    = $add( array( 'source' => '/blog/presny', 'target' => '/t-exact' ) )['id'];
$contains = $add( array( 'source' => 'Akce-2020', 'match_type' => 'contains', 'target' => '/t-contains' ) )['id'];
$starts   = $add( array( 'source' => 'stary/', 'match_type' => 'starts', 'target' => '/t-starts' ) )['id'];
$ends     = $add( array( 'source' => '.HTML/', 'match_type' => 'ends', 'target' => '/t-ends' ) )['id'];
$query    = $add( array( 'source' => 'ref=old', 'match_type' => 'contains', 'target' => '/t-query' ) )['id'];
$regex    = $add( array( 'source' => '^/p/(\d+)', 'match_type' => 'regex', 'target' => '/produkt/$1' ) )['id'];
ok( 'all five match types are saved', $exact && $contains && $starts && $ends && $query && $regex );
$T = 'https://example.test';
ok( 'contains: anywhere in the path, any case', array( $contains, "$T/t-contains" ) === $hit( '/x/velka-AKCE-2020-leto' ) && null === $hit( '/x/akce-2021' ) );
ok( 'contains looks at the path only (campaign tags never break or cause a match)', null === $hit( '/x?utm=akce-2020' ) );
ok( 'starts: leading slash added, only the beginning', array( $starts, "$T/t-starts" ) === $hit( '/stary/clanek' ) && null === $hit( '/x/stary/clanek' ) && null === $hit( '/stary' ) );
ok( 'ends: trailing slash of the pattern and of the request ignored', array( $ends, "$T/t-ends" ) === $hit( '/a/b.html/' ) && array( $ends, "$T/t-ends" ) === $hit( '/c.Html?utm=1' ) && null === $hit( '/c.htmls' ) );
ok( 'a pattern that names a query is compared with the query too', array( $query, "$T/t-query" ) === $hit( '/x?b=2&ref=old' ) && null === $hit( '/ref-old' ) );
ok( 'regex keeps working with captures', array( $regex, "$T/produkt/42" ) === $hit( '/p/42' ) );
ok( 'WordPress system paths are never taken by a text pattern', null === $hit( '/wp-json/akce-2020' ) && null === $hit( '/wp-login.php/akce-2020' ) );
$cs = $add( array( 'source' => 'VIP', 'match_type' => 'contains', 'target' => '/t-vip', 'case_sensitive' => true ) )['id'];
ok( 'case sensitive text pattern', array( $cs, "$T/t-vip" ) === $hit( '/klub-VIP' ) && null === $hit( '/klub-vip' ) );
ok( 'too broad patterns are refused', in_array( 'pattern_too_broad', $add( array( 'source' => '/', 'match_type' => 'starts', 'target' => '/x' ) )['codes'], true ) && in_array( 'pattern_too_broad', $add( array( 'source' => 'a', 'match_type' => 'contains', 'target' => '/x' ) )['codes'], true ) );
ok( 'unknown match type is refused', in_array( 'invalid_match_type', $add( array( 'source' => '/x', 'match_type' => 'glob', 'target' => '/y' ) )['codes'], true ) );

/* ── Order ── */
uxs_reset();
$p1 = $add( array( 'source' => '/shop', 'match_type' => 'starts', 'target' => '/first' ) )['id'];
$p2 = $add( array( 'source' => 'item', 'match_type' => 'contains', 'target' => '/second' ) )['id'];
ok( 'patterns of equal position: older first', $p1 === $hit( '/shop/item' )[0] );
Repository::save( array( 'id' => $p2, 'position' => -1 ) );
ok( 'lower position first, across match types', $p2 === $hit( '/shop/item' )[0] );
$e = $add( array( 'source' => '/shop/item', 'target' => '/exact' ) )['id'];
ok( 'an exact rule beats every pattern', $e === $hit( '/shop/item' )[0] && $p2 === $hit( '/shop/other-item' )[0] );
Repository::delete( array( $p2 ) );
$p3 = $add( array( 'source' => 'item', 'match_type' => 'contains', 'target' => '/members', 'position' => -5, 'conditions' => array( array( 'type' => 'login', 'value' => 'in' ) ) ) )['id'];
ok( 'conditions apply to patterns: guests fall through to the next one', $p1 === $hit( '/shop/x-item' )[0] && $p3 === $hit( '/shop/x-item', array( 'logged_in' => true ) + Conditions::blank_context() )[0] );

/* ── Runtime loop guard ── */
uxs_reset();
$loop = $add( array( 'source' => 'ref=old', 'match_type' => 'contains', 'target' => '/landing' ) )['id'];
$rule = Repository::get( $loop );
ok( 'a carried query that the pattern catches again is seen as a loop', Engine::loops_back( $rule, "$T/landing?ref=old" ) && ! Engine::loops_back( $rule, "$T/landing" ) );
$re = $add( array( 'source' => '^/shop(.*)', 'match_type' => 'regex', 'target' => '/shop-new$1' ) )['id'];
ok( 'a regex that catches its own captured target is seen as a loop', Engine::loops_back( Repository::get( $re ), "$T/shop-new/x" ) && ! Engine::loops_back( Repository::get( $re ), 'https://elsewhere.test/shop' ) );

/* ── 451 ── */
uxs_reset();
$r = $add( array( 'source' => '/zakaz', 'code' => 451, 'target' => '/ignored' ) );
$row = Repository::get( $r['id'] );
ok( '451 needs no target and stores none', 'created' === $r['status'] && '' === $row['target'] && '' === $hit( '/zakaz' )[1] );
ok( 'other codes are still refused', in_array( 'invalid_code', $add( array( 'source' => '/a', 'target' => '/b', 'code' => 418 ) )['codes'], true ) );

/* ── Loops across match types ── */
uxs_reset();
ok( 'a pattern whose target it matches itself is a loop', in_array( 'loop', $add( array( 'source' => '/blog', 'match_type' => 'starts', 'target' => '/blog-new' ) )['codes'], true ) );
$add( array( 'source' => '/b', 'target' => '/a-page' ) );
ok( 'exact rule back into a new pattern is a loop', in_array( 'loop', $add( array( 'source' => '/a-p', 'match_type' => 'starts', 'target' => '/b' ) )['codes'], true ) );
uxs_reset();
$add( array( 'source' => 'news', 'match_type' => 'contains', 'target' => '/archive' ) );
$r = $add( array( 'source' => '/archive', 'target' => '/news' ) );
ok( 'target caught by a pattern that leads back is a loop', in_array( 'loop', $r['codes'], true ), $r );
$r = $add( array( 'source' => '/old', 'target' => '/old-news' ) );
ok( 'a chain through a pattern is not flattened', 'created' === $r['status'] && '/old-news' === Repository::get( $r['id'] )['target'], $r );

/* ── Compiled state ── */
uxs_reset();
$add( array( 'source' => '/e', 'target' => '/f' ) );
$add( array( 'source' => 'zz-small', 'match_type' => 'contains', 'target' => '/f' ) );
$state = $GLOBALS['uxs_options']['uxstudio_redirects_state'];
ok( 'exact rules are only counted, patterns are kept', 1 === $state['exact'] && 1 === count( $state['regex'] ) );
ok( 'state keeps only what the engine needs', ! isset( $state['regex'][0]['note'], $state['regex'][0]['hits'], $state['regex'][0]['source'] ) );
ok( 'a small state is autoloaded', true === $GLOBALS['uxs_autoload']['uxstudio_redirects_state'] );
for ( $i = 0; $i < 80; $i++ ) {
	$add( array( 'source' => "pattern-number-$i", 'match_type' => 'contains', 'target' => '/f' ) );
}
ok( 'a big state leaves autoload', false === $GLOBALS['uxs_autoload']['uxstudio_redirects_state'] );
$before = count( $GLOBALS['wpdb']->queries );
$hit( '/nothing-here' );
$spent = array_slice( $GLOBALS['wpdb']->queries, $before );
ok( 'a request costs exactly one indexed lookup, however many patterns there are', 1 === count( $spent ) && str_contains( $spent[0], 'source_hash IN' ), $spent );
$now = $GLOBALS['uxs_now'];
$GLOBALS['wpdb']->query( 'DELETE FROM wp_uxstudio_redirects' );
for ( $i = 0; $i < Repository::MAX_PATTERN_RULES; $i++ ) {
	$GLOBALS['wpdb']->insert( 'wp_uxstudio_redirects', array( 'source' => "n$i", 'source_key' => "n$i", 'source_hash' => sha1( "n$i" ), 'match_type' => 'contains', 'target' => '/f', 'created_at' => $now, 'updated_at' => $now ) );
}
Repository::refresh_state();
ok( 'the number of active pattern rules is capped', in_array( 'pattern_limit', $add( array( 'source' => 'one-too-many', 'match_type' => 'contains', 'target' => '/f' ) )['codes'], true ) );
ok( 'a switched-off pattern and an exact rule are still accepted', 'created' === $add( array( 'source' => 'one-too-many', 'match_type' => 'contains', 'target' => '/f', 'enabled' => false ) )['status'] && 'created' === $add( array( 'source' => '/plain', 'target' => '/f' ) )['status'] );

/* ── Schedule ── */
uxs_reset();
$r = $add( array( 'source' => '/soon', 'target' => '/x', 'starts_at' => '2026-12-27T08:00', 'ends_at' => '2026-12-28 08:00' ) );
$id = $r['id'];
ok( 'a future rule is stored but does not redirect', 'created' === $r['status'] && null === $hit( '/soon' ) && 'scheduled' === Repository::format( Repository::get( $id ) )['schedule'] );
ok( 'one cron event is planned for the start', strtotime( '2026-12-27 08:00:00 UTC' ) === $GLOBALS['uxs_events'][ Schedule::HOOK ] );
$GLOBALS['uxs_now'] = '2026-12-27 08:00:30';
ok( 'until cron runs nothing changes (no date check on requests)', null === $hit( '/soon' ) );
Schedule::apply();
ok( 'cron switches it on and plans the end', array( $id, "$T/x" ) === $hit( '/soon' ) && strtotime( '2026-12-28 08:00:00 UTC' ) === $GLOBALS['uxs_events'][ Schedule::HOOK ] );
$GLOBALS['uxs_now'] = '2026-12-28 09:00:00';
Schedule::apply();
ok( 'cron switches it off at the end, the rule stays enabled', null === $hit( '/soon' ) && 1 === (int) Repository::get( $id )['enabled'] && 'expired' === Repository::format( Repository::get( $id ) )['schedule'] && empty( $GLOBALS['uxs_events'][ Schedule::HOOK ] ) );
ok( 'list filters by schedule', 1 === Repository::list( array( 'schedule' => 'expired' ) )['total'] && 0 === Repository::list( array( 'schedule' => 'scheduled' ) )['total'] );
ok( 'end before start and nonsense dates are refused', in_array( 'invalid_schedule', $add( array( 'source' => '/q', 'target' => '/x', 'starts_at' => '2027-01-02', 'ends_at' => '2027-01-01' ) )['codes'], true ) && in_array( 'invalid_date', $add( array( 'source' => '/q', 'target' => '/x', 'starts_at' => 'tomorrow' ) )['codes'], true ) );
Repository::save( array( 'id' => $id, 'note' => 'n' ) );
ok( 'partial update keeps the window', '2026-12-28 08:00:00' === Repository::get( $id )['ends_at'] );
Repository::save( array( 'id' => $id, 'starts_at' => '', 'ends_at' => '' ) );
ok( 'clearing the dates brings the rule back', array( $id, "$T/x" ) === $hit( '/soon' ) );
uxs_reset();
$up = $add( array( 'source' => '/u1', 'target' => '/u2' ) )['id'];
$add( array( 'source' => '/u2', 'target' => '/u3', 'ends_at' => '2027-01-01' ) );
ok( 'a temporary rule never re-points older ones', '/u2' === Repository::get( $up )['target'] );
$n = $add( array( 'source' => '/u0', 'target' => '/u2' ) );
ok( 'and a chain is not flattened through it', '/u2' === Repository::get( $n['id'] )['target'], $n );

/* ── Groups, bulk actions, trash ── */
uxs_reset();
$a = $add( array( 'source' => '/g1', 'target' => '/x', 'group' => 'Campaign' ) )['id'];
$b = $add( array( 'source' => '/g2', 'target' => '/x' ) )['id'];
ok( 'group is stored and filtered', 'Campaign' === Repository::format( Repository::get( $a ) )['group'] && 1 === Repository::list( array( 'group' => 'Campaign' ) )['total'] );
Actions::run( 'set_group', array( $a, $b ), array( 'group' => 'Old' ) );
ok( 'bulk set group', array( array( 'name' => 'Old', 'count' => 2 ) ) === Actions::groups() );
Actions::run( 'disable', array( $a, $b ) );
ok( 'bulk disable stops redirecting', null === $hit( '/g1' ) && null === $hit( '/g2' ) );
ok( 'bulk enable brings them back', 2 === Actions::run( 'enable', array( $a, $b ) )['done'] && $a === $hit( '/g1' )[0] );
$GLOBALS['wpdb']->query( 'UPDATE wp_uxstudio_redirects SET hits = 7' );
ok( 'bulk trash removes the rules from the engine and the list', 2 === Actions::run( 'trash', array( $a, $b ) )['done'] && null === $hit( '/g1' ) && 0 === Repository::list( array() )['total'] && 2 === Trash::list()['total'] );
$c = $add( array( 'source' => '/g2', 'target' => '/y' ) );
ok( 'a trashed source is free for a new rule', 'created' === $c['status'] );
$res = Actions::run( 'restore', array( $a, $b ) );
ok( 'restore brings back id, hits and state', 1 === $res['done'] && $a === $hit( '/g1' )[0] && 7 === (int) Repository::get( $a )['hits'], $res );
ok( 'restore refuses a source that is taken meanwhile', 1 === count( $res['errors'] ) && 1 === Trash::list()['total'] );
ok( 'permanent delete empties the trash item', 1 === Actions::run( 'delete', array( $b ), array( 'trashed' => true ) )['done'] && 0 === Trash::list()['total'] );
uxs_reset();
$a = $add( array( 'source' => '/l1', 'target' => '/l2' ) )['id'];
Trash::move( array( $a ) );
$add( array( 'source' => '/l2', 'target' => '/l1' ) );
$res = Trash::restore( array( $a ) );
ok( 'restoring a rule that would now loop leaves it switched off', 1 === $res['restored'] && 1 === count( $res['errors'] ) && 0 === (int) Repository::get( $a )['enabled'], $res );
Trash::move( array( $a ) );
ok( 'empty trash', 1 === Trash::purge() && 0 === Trash::list()['total'] );

/* ── More pattern rules than the limit: none is left out ── */
uxs_reset();
for ( $i = 1; $i <= Repository::MAX_PATTERN_RULES + 5; $i++ ) {
	$GLOBALS['wpdb']->insert( 'wp_uxstudio_redirects', array( 'source' => "^/many-{$i}$", 'source_key' => "^/many-{$i}$", 'source_hash' => sha1( "many{$i}" ), 'match_type' => 'regex', 'target' => '/x', 'code' => 301, 'enabled' => 1, 'live' => 1, 'position' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ) );
}
$last  = Repository::MAX_PATTERN_RULES + 5;
$state = Repository::refresh_state();
ok( 'all of them stay in the engine', $last === count( $state['regex'] ) && null !== Repository::match( "/many-{$last}", '' ) );
ok( 'a big snapshot is not autoloaded', false === $GLOBALS['uxs_autoload']['uxstudio_redirects_state'] );
$audit = \UxStudio\Modules\Redirects\Tester::audit();
ok( 'the audit warns', in_array( 'pattern_limit', array_column( $audit['issues'], 'code' ), true ), $audit['summary'] );
$refused = Repository::save( array( 'source' => '^/one-more$', 'match_type' => 'regex', 'target' => '/x' ) );
ok( 'new ones are still refused', 'pattern_limit' === ( $refused['errors'][0]['code'] ?? '' ), $refused );

uxs_done();
