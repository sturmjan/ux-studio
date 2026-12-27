<?php
/**
 * Bulk jobs: estimate, scan, generate, approve, apply, revert. php tests/seo-ai-jobs.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-ai-stubs.php';

use UxStudio\Seo\Ai\Jobs;
use UxStudio\Seo\Ai\Rules;
use UxStudio\Seo\Ai\Suggester;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Queue;

seed_site();
$fake        = new Fake_Provider();
$fake->reply = static function ( $system, $user ) {
	preg_match( '/Title: (.*)/', $user, $m );
	preg_match( '/Fields: ([a-z_, ]+)/', $system, $f );
	$values = array();
	foreach ( explode( ', ', trim( $f[1] ) ) as $field ) {
		$values[ $field ] = "{$field} of {$m[1]}";
	}
	return array( 'values' => $values );
};
Jobs::set_suggester_factory( static fn () => new Suggester( $fake, 'fake-1' ) );
Queue::handler( Jobs::QUEUE_JOB, array( Jobs::class, 'run' ), 5 );
/** Let the worker run until the job stops moving. */
$work = static function ( int $id ): array {
	for ( $i = 0; $i < 20 && in_array( Jobs::get( $id )['status'], array( 'scanning', 'running', 'applying' ), true ); $i++ ) {
		Jobs::run( array( 'job_id' => $id ) );
	}
	return Jobs::get( $id );
};
$title = static fn ( int $id ) => Meta::get( 'post', $id )['title'];
$items = static fn ( int $job, string $status = '' ) => Jobs::items( $job, $status, 0, 100 );

Meta::update( 'post', 10, array( 'title' => 'Hand written' ) );

// Estimate asks nothing.
$estimate = Jobs::estimate( array( 'fields' => array( 'title' ) ) );
is_same( 'count', 3, $estimate['count'] );
check( 'cost', $estimate['cost_usd'] > 0 );
is_same( 'no AI request for an estimate', 0, count( $fake->calls ) );

// Whole flow.
$job = Jobs::create( array( 'fields' => array( 'title' ), 'rules' => array( 'name' => 'r', 'max_title' => 10, 'no_exclamation' => true ) ), 7 );
is_same( 'starts scanning', 'scanning', $job['status'] );
check( 'queued', (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_uxstudio_seo_queue WHERE job = 'ai_job'" ) === 1 );
Queue::run();
$job = $work( $job['id'] );
is_same( 'waits for review', 'review', $job['status'] );
is_same( 'hand written skipped', 1, $job['counts']->skipped );
is_same( 'two proposed', 2, $job['counts']->proposed );
is_same( 'nothing applied before approval', array( 'Hand written', '', '' ), array( $title( 10 ), $title( 11 ), $title( 12 ) ) );
is_same( 'spent', 2000, $job['input_tokens'] );
$rows = $items( $job['id'], 'proposed' );
check( 'rule broken is flagged', in_array( 'too_long', array_column( $rows[0]['flags'], 'type' ), true ) );

// Approve one of two.
Jobs::approve( $job['id'], array( $rows[0]['id'] ) );
is_same( 'approved row written', 'title of Cabin rental', $title( 11 ) );
is_same( 'other row not', '', $title( 12 ) );
is_same( 'marked as AI', 'ai', Meta::get( 'post', 11 )['source'] );
is_same( 'still in review', 'review', Jobs::get( $job['id'] )['status'] );

// Changed meanwhile: not overwritten.
Meta::update( 'post', 12, array( 'title' => 'Typed meanwhile' ) );
Jobs::approve( $job['id'] );
is_same( 'conflict keeps the newer value', 'Typed meanwhile', $title( 12 ) );
is_same( 'conflict recorded', 1, Jobs::get( $job['id'] )['counts']->conflict );
is_same( 'done', 'done', Jobs::get( $job['id'] )['status'] );

// Revert: whole job, only unchanged values.
$r = Jobs::revert( $job['id'] );
is_same( 'reverted', 1, $r['reverted'] );
is_same( 'back to inherit', '', $title( 11 ) );

// Revert refuses a value edited later.
$job = Jobs::create( array( 'fields' => array( 'title' ), 'ids' => array( 11 ) ), 7 );
$job = $work( $job['id'] );
Jobs::approve( $job['id'] );
Meta::update( 'post', 11, array( 'title' => 'Improved by me' ) );
$r = Jobs::revert( $job['id'], array( $items( $job['id'] )[0]['id'] ) );
is_same( 'not reverted', array( 0, 1 ), array( $r['reverted'], $r['conflicts'] ) );
is_same( 'kept', 'Improved by me', $title( 11 ) );

// include_manual, and writing AI text next to a hand written one keeps it protected.
Meta::update( 'post', 11, array( 'title' => null, 'description' => 'My own description' ) );
$job = $work( Jobs::create( array( 'ids' => array( 11 ) ), 7 )['id'] );
is_same( 'description skipped, title proposed', array( 1, 1 ), array( $job['counts']->skipped, $job['counts']->proposed ) );
Jobs::approve( $job['id'] );
is_same( 'own description stays manual', 'manual', Meta::get( 'post', 11 )['source'] );
$job = $work( Jobs::create( array( 'ids' => array( 11 ), 'include_manual' => true ), 7 )['id'] );
is_same( 'included on request', 2, $job['counts']->proposed );
Jobs::cancel( $job['id'] );

// Missing filter and item limit.
$job = $work( Jobs::create( array( 'fields' => array( 'description' ), 'missing' => 'description', 'limit_items' => 1 ), 7 )['id'] );
is_same( 'limit of objects', 1, $job['counts']->proposed );

// A broken answer fails the item, retry repeats it.
$fake->queue[] = 'nonsense';
$job           = $work( Jobs::create( array( 'ids' => array( 12 ), 'fields' => array( 'description' ) ), 7 )['id'] );
is_same( 'failed', 1, $job['counts']->failed );
is_same( 'job goes on to review', 'review', $job['status'] );
Jobs::retry( $job['id'] );
$job = $work( $job['id'] );
is_same( 'retried', 1, $job['counts']->proposed );

// Provider or key trouble pauses and keeps the rows.
$fake->queue[] = new RuntimeException( 'Claude API: HTTP 429: slow down' );
$job           = $work( Jobs::create( array( 'fields' => array( 'og_title' ) ), 7 )['id'] );
is_same( 'paused', 'paused', $job['status'] );
is_same( 'rows stay pending', 3, $job['counts']->pending );
check( 'reason shown', str_contains( $job['message'], '429' ) );
Jobs::resume( $job['id'] );
$job = $work( $job['id'] );
is_same( 'resumed to the end', 3, $job['counts']->proposed );
Jobs::reject( $job['id'] );
is_same( 'rejected', 'rejected', Jobs::get( $job['id'] )['status'] );

// Pause, resume, cancel.
$job = Jobs::create( array( 'fields' => array( 'og_title' ) ), 7 );
Jobs::pause( $job['id'] );
Jobs::run( array( 'job_id' => $job['id'] ) );
is_same( 'paused job does nothing', 0, Jobs::get( $job['id'] )['total'] );
is_same( 'resumes the scan', 'scanning', Jobs::resume( $job['id'] )['status'] );
Jobs::run( array( 'job_id' => $job['id'] ) );
$calls = count( $fake->calls );
Jobs::cancel( $job['id'] );
$job = $work( $job['id'] );
is_same( 'cancelled', 'cancelled', $job['status'] );
is_same( 'no request after cancel', $calls, count( $fake->calls ) );
fails( 'cancelled cannot be approved', 'invalid_status', static fn () => Jobs::approve( $job['id'] ) );

// Cost limit: one request costs 0.0045 USD at the default prices.
$job = $work( Jobs::create( array( 'fields' => array( 'og_title' ), 'limit_cost' => 0.006 ), 7 )['id'] );
is_same( 'stopped by cost', 'paused', $job['status'] );
is_same( 'after one request', 1, $job['requests'] );

// Rule sets.
$set = Rules::save( array( 'name' => 'City at the end', 'title_ends_with' => 'Jilemnice', 'no_exclamation' => true, 'max_title' => 55 ) );
is_same( 'saved', $set, Rules::find( $set['id'] ) );
is_same( 'checked without AI', array( 'exclamation', 'ending' ), array_column( Rules::check( $set, 'title', 'Come!' ), 'type' ) );
is_same( 'ok', array(), Rules::check( $set, 'title', 'Cabin in Jilemnice' ) );
Rules::delete( $set['id'] );
is_same( 'deleted', array(), Rules::all() );
fails( 'unknown rule set', 'invalid_rules', static fn () => Jobs::create( array( 'rules_id' => 'nope' ), 7 ) );

// A request that died between claiming a row and writing it.
Meta::update( 'post', 10, array( 'og_description' => null ) );
$job = $work( Jobs::create( array( 'ids' => array( 10, 11 ), 'fields' => array( 'og_description' ), 'include_manual' => true ), 7 )['id'] );
$ids = array_column( $items( $job['id'], 'proposed' ), 'id' );
$set_item = static function ( int $id, string $status, int $age, string $error = '' ): void {
	$GLOBALS['wpdb']->update( 'wp_uxstudio_seo_job_items', array( 'status' => $status, 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - $age ), 'error' => $error ), array( 'id' => $id ) );
};
$GLOBALS['wpdb']->update( 'wp_uxstudio_seo_jobs', array( 'status' => 'applying' ), array( 'id' => $job['id'] ) );
$set_item( $ids[0], 'applying', 0 );
$set_item( $ids[1], 'approved', 0 );
check( 'a freshly claimed row keeps the job open', Jobs::apply_batch( $job['id'], 50 ) );
is_same( 'job stays applying', 'applying', Jobs::get( $job['id'] )['status'] );
$set_item( $ids[0], 'applying', 3600 );
check( 'nothing left after recovery', ! Jobs::apply_batch( $job['id'], 50 ) );
is_same( 'the stale row was written', array( 2, 'done' ), array( Jobs::get( $job['id'] )['counts']->applied, Jobs::get( $job['id'] )['status'] ) );
// Interrupted after the write: applied, not a conflict. Interrupted twice: failed.
$GLOBALS['wpdb']->update( 'wp_uxstudio_seo_jobs', array( 'status' => 'applying' ), array( 'id' => $job['id'] ) );
$set_item( $ids[0], 'applying', 3600 );
$set_item( $ids[1], 'applying', 3600, 'interrupted' );
Jobs::apply_batch( $job['id'], 50 );
is_same( 'written value counts as applied', 'applied', $items( $job['id'] )[0]['status'] );
is_same( 'second interruption fails the row', 'failed', $items( $job['id'] )[1]['status'] );

$GLOBALS['t']['options']['uxstudio_seo']['enabled'] = false;
fails( 'SEO off', 'seo_off', static fn () => Jobs::create( array(), 7 ) );
done();
