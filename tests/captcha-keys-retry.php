<?php
/**
 * CaptchaKeysAutoProvision: a new connection ends the wait after a failed attempt.
 *
 * Run: php tests/captcha-keys-retry.php
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
require __DIR__ . '/../includes/Modules/SecurityOptimization/CaptchaKeysAutoProvision.php';

use UxStudio\Modules\SecurityOptimization\CaptchaKeysAutoProvision as Auto;

$failed = 0;
$assert = static function ( string $name, bool $ok ) use ( &$failed ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
	$failed += $ok ? 0 : 1;
};

$error = array(
	'time'    => 1000,
	'message' => 'not registered',
);
$assert( 'connected again after the failure', Auto::connected_since_failure( $error, 1001 ) );
$assert( 'connection older than the failure keeps the wait', ! Auto::connected_since_failure( $error, 999 ) );
$assert( 'same second keeps the wait', ! Auto::connected_since_failure( $error, 1000 ) );
$assert( 'never prepared keeps the wait', ! Auto::connected_since_failure( $error, 0 ) );
$assert( 'no failure (a running attempt) keeps the lock', ! Auto::connected_since_failure( false, 2000 ) );

exit( $failed ? 1 : 0 );
