<?php
/**
 * Standalone test: when a connected site gets the keys of UX1 Network app by itself
 * (CaptchaKeysAutoProvision::should_try()).
 *
 *   php tests/captcha-keys-auto.php
 *
 * @package UxStudio
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'HOUR_IN_SECONDS', 3600 );
	require __DIR__ . '/../includes/Modules/SecurityOptimization/CaptchaKeysAutoProvision.php';

	use UxStudio\Modules\SecurityOptimization\CaptchaKeysAutoProvision as A;

	$ok = 0; $bad = 0;
	$t = function ( string $name, bool $cond ) use ( &$ok, &$bad ) {
		if ( $cond ) { ++$ok; echo "PASS $name\n"; } else { ++$bad; echo "FAIL $name\n"; }
	};
	$state = fn( array $o = array() ) => array_merge( array( 'setting' => 'auto', 'connected' => true, 'has_keys' => false ), $o );
	$ctx   = fn( array $o = array() ) => array_merge( array( 'enabled' => true, 'source' => 'manual', 'site_key' => '', 'has_secret' => false ), $o );

	$t( 'ski-smejdir.cz: connected, auto, manual, no keys -> fetch', A::should_try( $state(), $ctx(), false ) );
	$t( 'turnstile + source ca, no keys -> fetch (an earlier failure)', A::should_try( $state( array( 'setting' => 'turnstile' ) ), $ctx( array( 'source' => 'ca' ) ), false ) );
	$t( 'auto + source ca, no keys -> fetch', A::should_try( $state(), $ctx( array( 'source' => 'ca' ) ), false ) );
	$t( 'not connected -> no', ! A::should_try( $state( array( 'connected' => false ) ), $ctx(), false ) );
	$t( 'CAPTCHA off -> no', ! A::should_try( $state(), $ctx( array( 'enabled' => false ) ), false ) );
	$t( 'keys present (own or CA) -> never overwritten', ! A::should_try( $state( array( 'has_keys' => true ) ), $ctx( array( 'site_key' => 'abc', 'has_secret' => true ) ), false ) );
	$t( 'half a pair typed by hand (site key only) -> leave it', ! A::should_try( $state(), $ctx( array( 'site_key' => 'abc' ) ), false ) );
	$t( 'half a pair typed by hand (secret only) -> leave it', ! A::should_try( $state(), $ctx( array( 'has_secret' => true ) ), false ) );
	$t( 'Shield chosen on purpose -> no', ! A::should_try( $state( array( 'setting' => 'shield' ) ), $ctx(), false ) );
	$t( 'turnstile + manual source, no keys -> no (deliberate choice)', ! A::should_try( $state( array( 'setting' => 'turnstile' ) ), $ctx(), false ) );
	$t( 'reCAPTCHA -> no', ! A::should_try( $state( array( 'setting' => 'recaptcha_v3' ) ), $ctx(), false ) );
	$t( 'waiting after a failure -> no', ! A::should_try( $state(), $ctx(), true ) );

	echo "\n$ok passed, $bad failed\n";
	exit( $bad ? 1 : 0 );
}
