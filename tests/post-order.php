<?php
/**
 * Standalone test: dragging a filtered or paginated list keeps the other rows where they are.
 *
 *   php tests/post-order.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/Modules/BaseModule.php';
require __DIR__ . '/../includes/Modules/PostTypeOrder/Module.php';

use UxStudio\Modules\PostTypeOrder\Module;

$bad = 0;
$t   = function ( string $name, $got, $want ) use ( &$bad ) {
	if ( $got === $want ) {
		echo "PASS $name\n";
	} else {
		++$bad;
		echo "FAIL $name " . json_encode( $got ) . "\n";
	}
};

$all = array( 10, 20, 30, 40, 50 );
$t( 'whole list', Module::merge_order( $all, array( 50, 10, 20, 30, 40 ) ), array( 50, 10, 20, 30, 40 ) );
$t( 'filtered rows stay in their places', Module::merge_order( $all, array( 40, 20 ) ), array( 10, 40, 30, 20, 50 ) );
$t( 'second page does not move to the top', Module::merge_order( $all, array( 50, 40 ) ), array( 10, 20, 30, 50, 40 ) );
$t( 'unknown id', Module::merge_order( $all, array( 20, 99 ) ), null );
$t( 'duplicate id', Module::merge_order( $all, array( 20, 20 ) ), null );

exit( $bad ? 1 : 0 );
