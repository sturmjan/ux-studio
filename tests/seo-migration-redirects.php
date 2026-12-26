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
$GLOBALS['uxs_options']['uxstudio_module_db_versions'] = array( 'redirects' => 4, 'core_migration' => 1 );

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

echo PHP_EOL . ( $GLOBALS['uxs_failures'] ? $GLOBALS['uxs_failures'] . ' FAILED' : 'ALL PASSED' ) . PHP_EOL;
exit( $GLOBALS['uxs_failures'] ? 1 : 0 );
