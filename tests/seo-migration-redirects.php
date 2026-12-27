<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Redirects of the SEO migration through the REAL importer (on SQLite), with the statuses it really returns: a run
 * without explicit options imports them, verification fails while they are missing.
 *
 *   php tests/seo-migration-redirects.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/fixtures/redirects-wp.php';

use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Core\Migration\Runner;
use UxStudio\Core\Migration\Sources\RankMathSource;

$GLOBALS['wpdb']->create( 'CREATE TABLE wp_uxstudio_migration_map (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
source_plugin VARCHAR(64) NOT NULL,
source_key VARCHAR(191) NOT NULL,
target_type VARCHAR(32) NOT NULL,
target_id VARCHAR(191) NOT NULL,
run_id VARCHAR(32) NOT NULL,
created_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY source_item (source_plugin,source_key,target_type)
);' );
$GLOBALS['uxs_options']['uxstudio_module_db_versions'] = array( 'redirects' => 4, 'core_migration' => 2 );

$source = new RankMathSource( 'seo-by-rank-math' );
$call   = static function ( string $method, ...$args ) use ( $source ) {
	$m = new ReflectionMethod( $source, $method );
	$m->setAccessible( true );
	return $m->invoke( $source, ...$args );
};
$items = array();
foreach ( array( 'old-a', 'old-b', 'old-c' ) as $i => $pattern ) {
	$items[] = array(
		'cursor' => $i + 1,
		'key'    => (string) ( $i + 1 ),
		'label'  => '/new',
		'rows'   => RankMathSource::redirect_rows( array( 'sources' => serialize( array( array( 'pattern' => $pattern, 'comparison' => 'exact' ) ) ), 'url_to' => '/new', 'header_code' => 301, 'status' => 'active' ) ),
	);
}

$options = Runner::clean_options( $source, array() );
ok( 'declared defaults apply when no option is sent', true === ( $options['redirects'] ?? null ) && false === ( $options['replace'] ?? null ), $options );

ok( 'a rule that does not exist yet is planned', 'create' === $call( 'inspect_item', 'redirects', $items[0] )['status'], $call( 'inspect_item', 'redirects', $items[0] ) );
$check = $call( 'verify_stream_item', 'redirects', $items[0] );
ok( 'verification fails while the rule is missing', false === $check['ok'] && '' !== $check['detail'], $check );

foreach ( $items as $item ) {
	if ( 'create' === $call( 'inspect_item', 'redirects', $item )['status'] ) {
		$call( 'write_item', 'redirects', $item );
	}
}
$count = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_uxstudio_redirects' );
ok( 'all rules are stored, switched off', 3 === $count && 0 === (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_uxstudio_redirects WHERE enabled = 1' ), $count );
ok( 'verification passes afterwards', true === $call( 'verify_stream_item', 'redirects', $items[2] )['ok'] );
ok( 'a second run finds them', 'same' === $call( 'inspect_item', 'redirects', $items[1] )['status'] );

/* ── A later run takes over rules that still wait for their switch ── */
use UxStudio\Core\Migration\Sources\RedirectsSource;
use UxStudio\Core\Migration\Staging;
use UxStudio\Modules\Redirects\Repository;

$db    = $GLOBALS['wpdb'];
$all   = static fn (): array => array_map( 'intval', array_column( $db->get_results( 'SELECT id FROM wp_uxstudio_redirects ORDER BY id' ), 'id' ) );
$on    = static fn (): array => array_map( 'intval', array_column( $db->get_results( 'SELECT id FROM wp_uxstudio_redirects WHERE enabled = 1 ORDER BY id' ), 'id' ) );
$later = static function ( string $run ) use ( $call, $items ): array {
	foreach ( $items as $item ) {
		$res = $call( 'inspect_item', 'redirects', $item );
		$call( 'keep_item', 'redirects', $item, $res, $run );
	}
	return array_map( 'intval', Staging::entry( $run )['activations'][0]['ids'] ?? array() );
};

// Run A ended (or was killed) with the rules switched off; run B is the one that gets switched.
ok( 'a later run lists the waiting rules for its own switch', $all() === $later( 'rb' ), $later( 'rb' ) );
ok( 'the switch of the later run turns them on', 3 === $source->activate( 'redirect', $all() ) && $all() === $on(), $on() );
$first = $all()[0];
$db->query( 'UPDATE wp_uxstudio_redirects SET enabled = 0 WHERE id = ' . $first );
ok( 'a rule a person switched off afterwards is not taken again', array() === $later( 'rc' ), $later( 'rc' ) );
ok( 'undoing the switch leaves that one marked and the others wait again', 2 === $source->deactivate( 'redirect', $all() ) && array_slice( $all(), 1 ) === $later( 'rd' ), $later( 'rd' ) );

// The same for the sources of redirect plugins, which recognise their rules by the mapping table.
$GLOBALS['uxs_options']['uxstudio_active_modules'] = array( 'redirects' );
$srm  = new RedirectsSource( 'safe-redirect-manager' );
$run  = static function ( string $method, ...$args ) use ( $srm ) {
	$m = new ReflectionMethod( $srm, $method );
	$m->setAccessible( true );
	return $m->invoke( $srm, ...$args );
};
$rule = array( 'key' => 'srm:1', 'source' => '/srm-old', 'match_type' => 'exact', 'target' => '/srm-new', 'code' => 301, 'enabled' => true, 'note' => '', 'position' => 0 );
$made = $run( 'apply_item', $rule, array( 'options' => array() ) );
ok( 'created switched off and listed for the switch', 'created' === $made['status'] && ( $made['activate'] ?? '' ) === ( $made['map_id'] ?? '-' ), $made );
MigrationMap::put( 'safe-redirect-manager', 'srm:1', 'redirect', $made['map_id'], 'ra' );
$again = $run( 'apply_item', $rule, array( 'options' => array() ) );
ok( 'a second run lists it too', 'unchanged' === $again['status'] && $made['map_id'] === ( $again['activate'] ?? '' ), $again );
$changed = $run( 'apply_item', array( 'target' => '/elsewhere' ) + $rule, array( 'options' => array() ) );
ok( 'also when the old plugin has another target meanwhile', 'skipped' === $changed['status'] && $made['map_id'] === ( $changed['activate'] ?? '' ), $changed );
$srm->activate( 'redirect', array( $made['map_id'] ) );
$db->query( 'UPDATE wp_uxstudio_redirects SET enabled = 0 WHERE id = ' . (int) $made['map_id'] );
ok( 'switched off by hand after a switch: left alone', ! isset( $run( 'apply_item', $rule, array( 'options' => array() ) )['activate'] ) );
Repository::save( array( 'source' => '/csv', 'target' => '/x', 'enabled' => false, 'origin' => 'import' ), 'skip' );
$csv = array( 'key' => 'srm:2', 'source' => '/csv', 'target' => '/x' ) + $rule;
ok( 'a switched-off rule of the CSV import is not the migration\'s', ! isset( $run( 'apply_item', $csv, array( 'options' => array() ) )['activate'] ) );

/* ── Rollback does not leave the engine with the old snapshot ── */
use UxStudio\Core\Migration\Revert;
use UxStudio\Core\Migration\Snapshot;

$stale = array( 'exact' => 0, 'regex' => array() );
Repository::save( array( 'source' => '^/mine/(.*)', 'match_type' => 'regex', 'target' => '/y' ), 'skip' );
$GLOBALS['uxs_options']['uxstudio_redirects_state'] = $stale;
Revert::rows( array( array( 'source_plugin' => 'x', 'target_type' => 'tablerow', 'target_id' => 'uxstudio_redirects|' . $first ) ) );
ok( 'deleting imported rows rebuilds the engine snapshot', 1 === count( Repository::state()['regex'] ) && ! in_array( $first, $all(), true ), Repository::state() );
$GLOBALS['uxs_options'][ Snapshot::option_name( 'rz' ) ] = array( 'options' => array( 'uxstudio_redirects_state' => array( 'exists' => true, 'value' => $stale ) ), 'tables' => array() );
Snapshot::rollback( 'rz' );
ok( 'a rollback that restores the old snapshot rebuilds it too', 1 === count( Repository::state()['regex'] ), Repository::state() );

/* ── SEO data edited after a run ── */
$db->func( 'MD5', static fn( $v ) => null === $v ? null : md5( (string) $v ) );
$db->func( 'SUBSTRING_INDEX', static function ( $s, $sep, $n ) {
	$parts = explode( $sep, (string) $s );
	return implode( $sep, $n > 0 ? array_slice( $parts, 0, (int) $n ) : array_slice( $parts, (int) $n ) );
} );
foreach ( array( 'post' => 'meta_id', 'term' => 'meta_id', 'user' => 'umeta_id' ) as $type => $pk ) {
	$db->query( "CREATE TABLE wp_{$type}meta ({$pk} INTEGER PRIMARY KEY, {$type}_id INTEGER, meta_key TEXT, meta_value TEXT)" );
	$db->{$type . 'meta'} = "wp_{$type}meta";
}
$db->query( 'ALTER TABLE wp_uxstudio_migration_map ADD COLUMN after_hash CHAR(32) NULL' );
$meta = static function ( string $type, int $id, string $value ) use ( $db ): void {
	$db->insert( "wp_{$type}meta", array( "{$type}_id" => $id, 'meta_key' => '_uxstudio_seo', 'meta_value' => $value ) );
};
$meta( 'post', 1, 'created' );
$meta( 'post', 2, 'merged' );
$meta( 'term', 3, 'created' );
$meta( 'user', 4, 'merged' );
MigrationMap::put( 'x', 'posts:1', 'postmeta', '1|_uxstudio_seo', 'rm' );
MigrationMap::put( 'x', 'posts:2@rm', 'seorestore', 'post|2|rm', 'rm' );
MigrationMap::put( 'x', 'terms:3', 'termmeta', '3|_uxstudio_seo', 'rm' );
MigrationMap::put( 'x', 'users:4@rm', 'seorestore', 'user|4|rm', 'rm' );
ok( 'an unfinished run cannot be checked', array( 'changed' => 0, 'unknown' => 4 ) === MigrationMap::changed_objects( 'rm' ), MigrationMap::changed_objects( 'rm' ) );
MigrationMap::seal_objects( 'rm' );
ok( 'nothing changed right after the run', array( 'changed' => 0, 'unknown' => 0 ) === MigrationMap::changed_objects( 'rm' ), MigrationMap::changed_objects( 'rm' ) );
$db->query( "UPDATE wp_postmeta SET meta_value = 'edited' WHERE post_id = 2" );
$db->query( 'DELETE FROM wp_termmeta WHERE term_id = 3' );
$db->query( "UPDATE wp_usermeta SET meta_value = 'edited' WHERE user_id = 4" );
ok( 'edited and deleted objects are counted', array( 'changed' => 3, 'unknown' => 0 ) === MigrationMap::changed_objects( 'rm' ), MigrationMap::changed_objects( 'rm' ) );

echo PHP_EOL . ( $GLOBALS['uxs_failures'] ? $GLOBALS['uxs_failures'] . ' FAILED' : 'ALL PASSED' ) . PHP_EOL;
exit( $GLOBALS['uxs_failures'] ? 1 : 0 );
