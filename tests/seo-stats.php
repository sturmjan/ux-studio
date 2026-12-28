<?php
/**
 * Standalone test of the statistics part: collection steps, limits, PageSpeed, report, CSV. `php tests/seo-stats.php`.
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stats-stubs.php';

use UxStudio\Seo\Parts;
use UxStudio\Seo\Stats\Google;
use UxStudio\Seo\Stats\Inspect;
use UxStudio\Seo\Stats\Mail;
use UxStudio\Seo\Stats\PageSpeed;
use UxStudio\Seo\Stats\Reports;
use UxStudio\Seo\Stats\State;
use UxStudio\Seo\Stats\StatsPart;
use UxStudio\Seo\Stats\Sync;

function db(): T_Stats_Wpdb { return $GLOBALS['wpdb']; }
function reset_log(): void { db()->log = array(); $GLOBALS['t']['http'] = array(); }
function settings( array $stats ): void { $GLOBALS['t']['options']['uxstudio_seo'] = array( 'enabled' => true, 'stats' => $stats ); }

is_same( 'the part never loads on public pages', false, Parts::all()['stats']['front'] );
is_same( 'and is off by default', false, Parts::all()['stats']['default'] );
StatsPart::boot();
foreach ( array( 'wp_head', 'wp_footer', 'template_redirect', 'wp_enqueue_scripts', 'the_content', 'shutdown' ) as $hook ) {
	check( "no hook $hook", empty( $GLOBALS['t']['hooks'][ $hook ] ) );
}
is_same( 'boot writes nothing', array(), db()->log );
$schema = StatsPart::schema( array(), 'stats' );
is_same( 'report is off by default', 'off', array_column( $schema, 'default', 'key' )['report_frequency'] );

settings( array( 'property' => 'https://example.test/', 'ga4_property' => '123' ) );
Google::save( t_service_account()['json'] );

// Days are Pacific.
is_same( 'Pacific day', '2026-03-09', Sync::day_ago( 1, strtotime( '2026-03-11 03:00:00 UTC' ) ) );

// One step = one request.
$answers = array();
$GLOBALS['t']['responder'] = static function ( $url, $args ) use ( &$answers ) {
	return str_contains( $url, 'oauth2' ) ? t_response( array( 'access_token' => 't' ) ) : array_shift( $answers );
};
$api = static fn () => count( array_filter( $GLOBALS['t']['http'], static fn ( $r ) => ! str_contains( $r['url'], 'oauth2' ) ) );

reset_log();
$answers = array( t_response( array( 'rows' => array( array( 'keys' => array( '2026-03-01' ), 'clicks' => 3, 'impressions' => 10, 'position' => 2.5 ) ) ) ) );
is_same( 'step ok', true, Sync::day( array( 'day' => '2026-03-01', 'step' => 'total', 'row' => 0 ) ) );
is_same( 'one API request', 1, $api() );
check( 'the day is replaced first', str_starts_with( db()->log[0], 'DELETE FROM wp_uxstudio_seo_stats_days' ) );
$insert = db()->find( 'INSERT INTO wp_uxstudio_seo_stats_days' );
check( 'upsert with weighted position', 1 === count( $insert ) && str_contains( $insert[0], 'ON DUPLICATE KEY UPDATE' ) && str_contains( $insert[0], '["2026-03-01","total","",3,10,25' ), $insert );
is_same( 'continues with devices', array( 'day' => '2026-03-01', 'step' => 'device', 'row' => 0 ), t_pushes( Sync::JOB_DAY )[0]['payload'] );

reset_log();
$row     = array( 'keys' => array( 'https://example.test/a/', "=cmd|' /C calc'!A0" ), 'clicks' => 1, 'impressions' => 4, 'position' => 7 );
$answers = array( t_response( array( 'rows' => array_fill( 0, 5000, $row ) ) ) );
Sync::day( array( 'day' => '2026-03-01', 'step' => 'query', 'row' => 0 ) );
is_same( 'a full page asks for the next one', 5000, t_pushes( Sync::JOB_DAY )[0]['payload']['row'] );
is_same( 'inserts are chunked', 25, count( db()->find( 'INSERT INTO wp_uxstudio_seo_stats_queries' ) ) );
check( 'body asks for page and query', '["page","query"]' === json_encode( json_decode( end( $GLOBALS['t']['http'] )['args']['body'], true )['dimensions'] ) );

reset_log();
$answers = array( t_response( array( 'rows' => array( $row ) ) ) );
Sync::day( array( 'day' => '2026-03-01', 'step' => 'query', 'row' => 5000 ) );
is_same( 'a continuation does not delete', array(), db()->find( 'DELETE' ) );
is_same( 'the day is finished', '2026-03-01', State::get( 'last_day' ) );

reset_log();
$answers = array( t_response( array( 'rows' => array( $row ) ) ) );
Sync::day( array( 'day' => '2026-03-01', 'step' => 'query', 'row' => 45000 ) );
is_same( 'the row cap holds', 0, count( t_pushes( Sync::JOB_DAY ) ) );

reset_log();
$answers = array( t_response( array() ) );
Sync::day( array( 'day' => '2026-03-02', 'step' => 'total', 'row' => 0 ) );
is_same( 'an empty day needs no further requests', 0, count( t_pushes() ) );

reset_log();
$answers = array( t_response( array( 'error' => array( 'message' => 'Quota exceeded' ) ), 429 ) );
is_same( 'a failure is retried by the queue', false, Sync::day( array( 'day' => '2026-03-01', 'step' => 'page', 'row' => 0 ) ) );
check( 'and remembered without deleting data', str_contains( State::get( 'error' )['message'], 'Quota' ) && ! db()->find( 'DELETE' ) );

// GA4.
reset_log();
$answers = array( t_response( array( 'rows' => array( array( 'dimensionValues' => array( array( 'value' => '20260301' ), array( 'value' => 'example.test' ), array( 'value' => '/a/' ) ), 'metricValues' => array( array( 'value' => '9' ) ) ), array( 'dimensionValues' => array( array( 'value' => '20260301' ), array( 'value' => '(not set)' ), array( 'value' => '(not set)' ) ), 'metricValues' => array( array( 'value' => '2' ) ) ) ) ) ) );
Sync::ga( array( 'start' => '2026-03-01', 'end' => '2026-03-02', 'offset' => 0 ) );
$body = json_decode( end( $GLOBALS['t']['http'] )['args']['body'], true );
is_same( 'organic search only', 'Organic Search', $body['dimensionFilter']['filter']['stringFilter']['value'] );
$ga = db()->find( 'INSERT INTO wp_uxstudio_seo_stats_ga' );
check( 'path joined with the host, unusable rows skipped', str_contains( $ga[0], json_encode( array( '2026-03-01', md5( 'https://example.test/a/' ), 9 ) ) ), $ga );

// Backfill in weeks.
reset_log();
is_same( 'backfill step', true, Sync::backfill_step( array( 'next' => '2026-03-20', 'until' => '2026-03-01' ) ) );
is_same( 'seven days at a time', 7, count( t_pushes( Sync::JOB_DAY ) ) );
is_same( 'then goes on', '2026-03-13', t_pushes( Sync::JOB_BACKFILL )[0]['payload']['next'] );
reset_log();
Sync::backfill_step( array( 'next' => '2026-03-03', 'until' => '2026-03-01' ) );
is_same( 'last days', 3, count( t_pushes( Sync::JOB_DAY ) ) );
is_same( 'backfill ends', null, State::get( 'backfill' ) );
is_same( 'and summaries follow', 1, count( t_pushes( Sync::JOB_ROLLUP ) ) );

// Summaries wait for the collection, then go one by one.
reset_log();
db()->answer = static fn ( $kind, $sql ) => str_contains( $sql, 'COUNT(*) FROM wp_uxstudio_seo_queue' ) ? '3' : null;
Sync::rollup( array( 'i' => 0, 'waits' => 0 ) );
is_same( 'waits', 1, t_pushes( Sync::JOB_ROLLUP )[0]['payload']['waits'] );
reset_log();
db()->answer = static fn ( $kind, $sql ) => str_contains( $sql, 'MAX(day)' ) ? '2026-03-31' : null;
Sync::rollup( array( 'i' => 0, 'waits' => 0 ) );
is_same( 'next period', 1, t_pushes( Sync::JOB_ROLLUP )[0]['payload']['i'] );
$sum = db()->find( 'INSERT INTO wp_uxstudio_seo_stats_summary' );
check( 'period borders', 1 === count( $sum ) && str_contains( $sum[0], '"2026-03-24","2026-03-24"' ) && str_contains( $sum[0], '"2026-03-17","2026-03-31"' ), $sum );
db()->answer = null;

// Daily event.
reset_log();
StatsPart::daily();
is_same( 'three latest days', 3, count( t_pushes( Sync::JOB_DAY ) ) );
is_same( 'no request in the event itself', 0, count( $GLOBALS['t']['http'] ) );

// Retention.
reset_log();
Sync::retention();
is_same( 'four fact tables and the terms', 5, count( db()->find( 'DELETE FROM' ) ) );
check( 'bounded', count( db()->find( 'LIMIT' ) ) === 5 );

// URL Inspection quota.
reset_log();
is_same( 'own host with www', true, Inspect::own_url( 'https://www.example.test/x' ) );
is_same( 'foreign host', false, Inspect::own_url( 'https://evil.test/x' ) );
is_same( 'no other schemes', false, Inspect::own_url( 'file://example.test/x' ) );
$foreign = Inspect::check( 'https://evil.test/' );
check( 'foreign address refused without a request', is_wp_error( $foreign ) && 0 === count( $GLOBALS['t']['http'] ) );
$answers = array( t_response( array( 'inspectionResult' => array( 'indexStatusResult' => array( 'verdict' => 'PASS', 'coverageState' => 'Submitted and indexed', 'lastCrawlTime' => '2026-03-01T10:00:00Z', 'googleCanonical' => 'https://example.test/a/' ) ) ) ) );
$r = Inspect::check( 'https://example.test/a/' );
is_same( 'verdict stored', 'PASS', $r['verdict'] );
is_same( 'crawl time in UTC', '2026-03-01 10:00:00', $r['crawled_at'] );
is_same( 'counted', 1, Inspect::used() );
settings( array( 'property' => 'https://example.test/', 'inspect_daily' => 1 ) );
reset_log();
is_same( 'rotation stops at the quota', true, Inspect::job( array( 'url' => 'https://example.test/b/' ) ) );
is_same( 'without a request', 0, count( $GLOBALS['t']['http'] ) );
State::set( 'quota', array( 'day' => gmdate( 'Y-m-d' ), 'used' => 2000 ) );
check( 'hard limit on demand too', is_wp_error( Inspect::check( 'https://example.test/a/' ) ) );

// PageSpeed.
reset_log();
PageSpeed::save_key( 'SECRET-KEY-123' );
check( 'key encrypted', str_starts_with( $GLOBALS['t']['options'][ PageSpeed::SECRET ], 'uxs1:' ) );
$answers = array( t_response( array( 'lighthouseResult' => array( 'categories' => array( 'performance' => array( 'score' => 0.87 ) ), 'audits' => array( 'largest-contentful-paint' => array( 'numericValue' => 2345.6 ), 'cumulative-layout-shift' => array( 'numericValue' => 0.0123 ) ) ), 'loadingExperience' => array( 'overall_category' => 'FAST' ) ) ) );
$m = PageSpeed::run( 'https://example.test/a/', 'mobile' );
is_same( 'score', 87, $m['score'] );
is_same( 'LCP', 2346, $m['lcp'] );
is_same( 'CLS', 0.012, $m['cls'] );
$sent = end( $GLOBALS['t']['http'] );
check( 'key in a header, never in the address', 'SECRET-KEY-123' === $sent['args']['headers']['X-Goog-Api-Key'] && ! str_contains( $sent['url'], 'SECRET' ) && str_contains( $sent['url'], 'strategy=MOBILE' ) );
$answers = array( t_response( array( 'error' => array( 'message' => 'bad key SECRET-KEY-123' ) ), 400 ) );
check( 'key removed from errors', ! str_contains( PageSpeed::run( 'https://example.test/a/', 'desktop' )->get_error_message(), 'SECRET' ) );
check( 'unknown strategy', is_wp_error( PageSpeed::run( 'https://example.test/a/', 'x' ) ) );
check( 'foreign page', is_wp_error( PageSpeed::run( 'https://evil.test/', 'mobile' ) ) );

// CSV export.
db()->answer = static function ( $kind, $sql ) {
	if ( 'results' === $kind && str_contains( $sql, 'stats_summary' ) ) {
		return array( array( 'hash' => md5( 'x' ), 'value' => '=1+1', 'clicks' => 2, 'impressions' => 4, 'pos_sum' => 12, 'prev_clicks' => 1, 'prev_impressions' => 0, 'prev_pos_sum' => 0, 'sessions' => 0, 'pages' => 2 ) );
	}
	return null;
};
$csv = Reports::csv( 'query', 28 );
check( 'formula cannot run', str_contains( $csv['csv'], "'=1+1" ), $csv['csv'] );
check( 'position computed', str_contains( $csv['csv'], ',2,4,3,' ), $csv['csv'] );
is_same( 'unknown period falls back', 28, Reports::period( 999 ) );
db()->log = array();
Reports::items( 'query', 7, array( 'sort' => 'drop table', 'search' => "a%'", 'cannibal' => true ) );
check( 'unknown order is not used', ! db()->find( 'drop table' ) );
check( 'search goes through prepare, competing pages filtered', (bool) db()->find( 's.pages > 1' ) && (bool) db()->find( 't.value LIKE %s' ) );
db()->answer = null;

// Report.
is_same( 'recipients validated', array( 'A@B.cz', 'c@d.cz' ), Mail::recipients( array( 'a@b.cz', 'A@B.cz', 'bad', "x@y.cz\nBcc: z@z.cz", ' c@d.cz ' ) ) );
settings( array( 'report_frequency' => 'off' ) );
is_same( 'off is never due', false, Mail::due( 2000000000 ) );
settings( array( 'report_frequency' => 'weekly' ) );
State::set( 'last_report', 1000000 );
is_same( 'not yet', false, Mail::due( 1000000 + 5 * 86400 ) );
is_same( 'due', true, Mail::due( 1000000 + 7 * 86400 ) );
$totals = array( 'clicks' => 10, 'impressions' => 100, 'ctr' => 10.0, 'position' => 4.0, 'sessions' => 0 );
$html   = Mail::render( array( 'from' => '2026-03-01', 'to' => '2026-03-07', 'current' => $totals, 'previous' => $totals, 'series' => array( array( 'day' => '2026-03-01', 'clicks' => 5, 'current' => true ) ), 'winners' => array( array( 'value' => '<script>x</script>', 'clicks' => 3, 'prev_clicks' => 1 ) ), 'losers' => array() ) );
check( 'escaped', ! str_contains( $html, '<script' ) && str_contains( $html, '&lt;script' ) );
check( 'no external resources or images', ! preg_match( '/<img|<link|url\(|src=|<svg/i', $html ) );
check( 'no data, nothing sent', is_wp_error( Mail::send( array( 'a@b.cz' ) ) ) && ! $GLOBALS['t']['mail'] );
check( 'no recipient', is_wp_error( Mail::send( array( 'bad' ) ) ) );

// Nothing in the period before: no change is shown instead of the current value as growth.
db()->log    = array();
db()->answer = null;
is_same( 'nothing to compare with', array( 'search' => false, 'sessions' => false ), Reports::compare( 28, '2026-03-28' ) );
check( 'the window before the period is asked', (bool) db()->find( '["total","2026-01-31","2026-02-28"]' ), db()->log );
db()->answer = static fn ( $kind, $sql ) => 'var' === $kind && str_contains( $sql, 'stats_days' ) ? '1' : null;
is_same( 'search data before, no visits', array( 'search' => true, 'sessions' => false ), Reports::compare( 28, '2026-03-28' ) );
db()->answer = null;
is_same( 'no data at all', array( 'search' => false, 'sessions' => false ), Reports::compare( 7 ) );
$data = array( 'from' => '2026-03-01', 'to' => '2026-03-07', 'current' => $totals, 'previous' => array_fill_keys( array_keys( $totals ), 0 ), 'series' => array( array( 'day' => '2026-03-01', 'clicks' => 5, 'current' => true ) ), 'winners' => array( array( 'value' => 'a', 'clicks' => 3, 'prev_clicks' => 0 ) ), 'losers' => array(), 'compare' => array( 'search' => false, 'sessions' => false ) );
$html = Mail::render( $data );
check( 'report: dash with a note, no invented growth', str_contains( $html, '- (no data for the period before)' ) && ! str_contains( $html, '+10' ) && ! str_contains( $html, '+3' ), $html );

done();
