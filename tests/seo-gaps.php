<?php
/**
 * Redirect transfer columns and the list of scheduled events. Needs no WordPress: php tests/seo-gaps.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';
function wp_clear_scheduled_hook( $h ) { $GLOBALS['t']['cleared'][] = $h; }

use UxStudio\Core\Transfer\Providers\RedirectsProvider;
use UxStudio\Seo\Cron;

$provider = ( new ReflectionClass( RedirectsProvider::class ) )->newInstanceWithoutConstructor();
$call     = static function ( string $method, array $item ) use ( $provider ) {
	$m = new ReflectionMethod( RedirectsProvider::class, $method );
	$m->setAccessible( true );
	return $m->invoke( $provider, $item );
};

$old = $call( 'clean_item', array( 'source' => '/a', 'target' => '/b' ) );
check( 'older export is accepted', $old['ok'] );
check( 'older export leaves group and schedule alone', ! array_intersect_key( $old['item'], array_flip( array( 'group', 'starts_at', 'ends_at' ) ) ) );
$new = $call( 'clean_item', array( 'source' => '/a', 'target' => '/b', 'group' => ' Sale ', 'starts_at' => '2027-01-01', 'ends_at' => '' ) );
is_same( 'new columns', array( 'Sale', '2027-01-01 00:00:00', '' ), array( $new['item']['group'], $new['item']['starts_at'], $new['item']['ends_at'] ) );
check( 'bad time refused', ! $call( 'clean_item', array( 'source' => '/a', 'starts_at' => 'tomorrow' ) )['ok'] );
check( 'empty values compare like missing ones', ! array_key_exists( 'group', $call( 'comparable', array( 'source' => '/a', 'group' => '' ) ) ) );

Cron::unschedule();
is_same( 'every SEO event is unscheduled', Cron::HOOKS, $GLOBALS['t']['cleared'] );
done();
