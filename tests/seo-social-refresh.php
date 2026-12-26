<?php
/**
 * Refresh of caches and networks: order, dedupe, "no change = no send", throttling.
 * Needs no WordPress: php tests/seo-social-refresh.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-social-stubs.php';

use UxStudio\Modules\IndexingNotice\SocialQueue;
use UxStudio\Seo\Config;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Social\OgImages;
use UxStudio\Seo\Social\Refresh;
use UxStudio\Seo\Social\Store;

seed();
$GLOBALS['t']['files'][150] = picture( 'featured.jpg', 1600, 900 );
$GLOBALS['t']['meta']['post'][10]['_thumbnail_id'] = 150;
update_option( Config::OPTION, array( 'enabled' => true ) );
update_option( Config::RUNTIME_OPTION, array( 'enabled' => true ) );
$legacy = array( 'social' => false, 'indexnow' => false, 'source' => 'own', 'app_id' => '1234567890', 'secret' => 'abc' );
add_filter( 'uxstudio_seo_legacy_sharing', static function () use ( &$legacy ) { return $legacy; } );
add_filter( 'uxstudio_seo_og_image', array( OgImages::class, 'filter' ), 10, 2 );
add_action( 'uxstudio_seo_purge_url', static function ( $url ) {
	$built = (bool) glob( $GLOBALS['t']['tmp'] . '/uxstudio-seo/og/post-10-*' );
	$GLOBALS['t']['log'][] = 'purge ' . $url . ( $built ? ' (image ready)' : '' );
}, 10, 1 );

$log = static function (): array { $l = $GLOBALS['t']['log']; $GLOBALS['t']['log'] = array(); return $l; };
$due = static function (): void {
	$s = get_option( Refresh::STATE );
	foreach ( $s['items'] as &$item ) { $item['due'] = 0; }
	$s['sent'] = array();
	update_option( Refresh::STATE, $s );
};
$url = 'https://example.test/10/';

// Save: image and cache at once, networks later.
is_same( 'queued', 'queued', Refresh::process( 'post:10' )['state'] );
is_same( 'image first, then purge, nothing sent yet', array( "purge {$url} (image ready)" ), $log() );
check( 'status queued', 'queued' === Store::get( 'post:10', Store::STATUS )['facebook']['status'] );
Refresh::drain();
is_same( 'not due yet', array(), $log() );
$due();
Refresh::drain();
is_same( 'facebook then indexnow', array( "facebook {$url}", "indexnow {$url}" ), $log() );
$status = Store::get( 'post:10', Store::STATUS );
is_same( 'sent', 'sent', $status['state'] );
is_same( 'what Facebook returned', 'Seen by Facebook', $status['facebook']['title'] );
is_same( 'queue empty', array(), Refresh::state()['items'] );

// No change = no send, no purge.
is_same( 'unchanged', 'unchanged', Refresh::process( 'post:10' )['state'] );
is_same( 'silent', array(), $log() );

// A content change keeps the preview: IndexNow only.
$GLOBALS['t']['posts'][10]->post_modified_gmt = '2026-05-01 00:00:00';
Refresh::process( 'post:10' );
$due();
Refresh::drain();
is_same( 'content only', array( "purge {$url} (image ready)", "indexnow {$url}" ), $log() );
is_same( 'Facebook answer kept', 'ok', Store::get( 'post:10', Store::STATUS )['facebook']['status'] );

// Two changes before the run make one send with the latest state.
Meta::update( 'post', 10, array( 'title' => 'Nový titulek' ) );
Refresh::process( 'post:10' );
Meta::update( 'post', 10, array( 'title' => 'Ještě novější' ) );
Refresh::process( 'post:10' );
is_same( 'one entry', 1, count( Refresh::state()['items'] ) );
$log();
$due();
Refresh::drain();
is_same( 'sent once', array( "facebook {$url}", "indexnow {$url}" ), $log() );

// "Refresh now" sends even without a change, at once.
is_same( 'forced', 'sent', Refresh::process( 'post:10', true, 'manual' )['state'] );
is_same( 'order when forced', array( "purge {$url} (image ready)", "facebook {$url}", "indexnow {$url}" ), $log() );

// Terms work too.
Refresh::process( 'term:5' );
$due();
Refresh::drain();
is_same( 'term', array( 'purge https://example.test/c/news/ (image ready)', 'facebook https://example.test/c/news/', 'indexnow https://example.test/c/news/' ), $log() );

// A walk over pages never tracked only takes note.
$GLOBALS['t']['posts'][12] = new WP_Post( array( 'ID' => 12, 'post_title' => 'Old page', 'post_author' => 3 ) );
is_same( 'baseline', 'baseline', Refresh::process( 'post:12', false, 'sweep' )['state'] );
is_same( 'nothing sent', array(), $log() );
is_same( 'then unchanged', 'unchanged', Refresh::process( 'post:12', false, 'sweep' )['state'] );

// A walk after a title template change: the index knows the old values, so the page is announced.
$GLOBALS['t']['posts'][13] = new WP_Post( array( 'ID' => 13, 'post_title' => 'Indexed page', 'post_author' => 3 ) );
$GLOBALS['wpdb']->index_fp = str_repeat( '0', 40 );
is_same( 'differs from the index: sent', 'queued', Refresh::process( 'post:13', false, 'sweep' )['state'] );
$GLOBALS['wpdb']->index_fp = '';
$due();
Refresh::drain();
$log();

// Password, noindex, discouraged site.
$GLOBALS['t']['posts'][12]->post_password = 'x';
is_same( 'password', 'password', Refresh::process( 'post:12', true )['reason'] );
$GLOBALS['t']['posts'][12]->post_password = '';
Meta::update( 'post', 12, array( 'robots' => array( 'index' => false ) ) );
is_same( 'noindex', 'noindex', Refresh::process( 'post:12' )['reason'] );
update_option( 'blog_public', 0 );
is_same( 'discouraged', 'not_public_site', Refresh::process( 'post:10', true )['reason'] );
update_option( 'blog_public', 1 );
$log();

// Rate limit: the rest of the batch waits, one call only.
$legacy['indexnow'] = true; // Indexing & Sharing does IndexNow for posts.
$GLOBALS['t']['fb'] = array( 'code' => 400, 'body' => json_encode( array( 'error' => array( 'code' => 4, 'message' => 'limit' ) ) ) );
foreach ( array( 20, 21, 22 ) as $id ) {
	$GLOBALS['t']['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_title' => "P{$id}", 'post_author' => 3 ) );
	Refresh::process( "post:{$id}" );
}
$log();
$due();
Refresh::drain();
is_same( 'one call after a limit answer', 1, count( $log() ) );
is_same( 'all three wait', 3, count( Refresh::state()['items'] ) );
is_same( 'retry reported', 'retry', Store::get( 'post:21', Store::STATUS )['facebook']['status'] );
for ( $i = 0; $i < 3; $i++ ) { $due(); Refresh::drain(); }
is_same( 'given up after three tries', array(), Refresh::state()['items'] );
is_same( 'error state', 'error', Store::get( 'post:21', Store::STATUS )['state'] );
$log();
unset( $GLOBALS['t']['fb'] );

// Batches stay within the limit of SocialQueue.
for ( $i = 100; $i < 100 + SocialQueue::BATCH_OWN + 5; $i++ ) {
	$GLOBALS['t']['posts'][ $i ] = new WP_Post( array( 'ID' => $i, 'post_title' => "B{$i}", 'post_author' => 3 ) );
	Refresh::process( "post:{$i}" );
}
$log();
$due();
Refresh::drain();
is_same( 'one batch', SocialQueue::BATCH_OWN, count( $log() ) );
is_same( 'rest waits', 5, count( Refresh::state()['items'] ) );

// The walk pauses while much is waiting.
$s = Refresh::state();
for ( $i = 0; $i < Refresh::BACKLOG; $i++ ) { $s = SocialQueue::add( $s, "https://example.test/q{$i}/", 1, time(), array( 'social' ) ) + array( 'refs' => array() ); }
update_option( Refresh::STATE, $s );
$before = count( $GLOBALS['wpdb']->log );
Refresh::handle_sweep( array( 'type' => 'post', 'cursor' => 0 ) );
check( 'walk put back, not continued', str_contains( implode( "\n", array_slice( $GLOBALS['wpdb']->log, $before ) ), 'social_sweep' ) );
is_same( 'walk sends nothing itself', array(), $log() );
delete_t_state();

// Network app mode: posts are left to Indexing & Sharing.
$legacy = array( 'social' => true, 'indexnow' => true, 'source' => 'ca', 'app_id' => '1234567890', 'secret' => 'abc' );
Meta::update( 'post', 10, array( 'title' => 'CA' ) );
is_same( 'handled elsewhere', 'handled', Refresh::process( 'post:10' )['state'] );
is_same( 'their steps stay', array( 'social', 'indexnow' ), Refresh::legacy_steps( array( 'social', 'indexnow' ) ) );
$legacy['source'] = 'own';
is_same( 'own keys: their social step is taken over', array( 'indexnow' ), Refresh::legacy_steps( array( 'social', 'indexnow' ) ) );
$status = Refresh::status( 'post:10' );
is_same( 'networks', array( 'facebook', 'indexnow', 'instagram', 'linkedin', 'pinterest', 'other' ), array_column( $status['networks'], 'id' ) );
check( 'manual link', str_contains( $status['networks'][3]['link'], rawurlencode( $url ) ) );

// Switched off: triggers queue nothing.
update_option( Config::OPTION, array( 'enabled' => true, 'social' => array( 'refresh_enabled' => false ) ) );
$before = count( $GLOBALS['wpdb']->log );
Refresh::on_post( 10 );
is_same( 'off', $before, count( $GLOBALS['wpdb']->log ) );
done();

function delete_t_state(): void {
	unset( $GLOBALS['t']['options'][ Refresh::STATE ] );
}
