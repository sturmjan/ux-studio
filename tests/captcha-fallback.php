<?php
/**
 * Standalone test: the keyed CAPTCHA falls back to the Shield (CaptchaVerifier::with_fallback()).
 *
 *   php tests/captcha-fallback.php
 *
 * @package UxStudio
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['transient'] = false;
	function get_transient( $k ) { return $GLOBALS['transient']; }

	require __DIR__ . '/../includes/Modules/SecurityOptimization/CaptchaResolver.php';
	require __DIR__ . '/../includes/Modules/SecurityOptimization/CaptchaVerifier.php';

	$m = new ReflectionMethod( \UxStudio\Modules\SecurityOptimization\CaptchaVerifier::class, 'with_fallback' );
	$m->setAccessible( true );
	$turn = array( 'provider' => 'turnstile', 'source' => 'ca' );

	$ok = 0; $bad = 0;
	$t = function ( string $name, bool $cond, $info = '' ) use ( &$ok, &$bad ) {
		if ( $cond ) { ++$ok; echo "PASS $name\n"; } else { ++$bad; echo "FAIL $name " . json_encode( $info ) . "\n"; }
	};

	$r = $m->invoke( null, $turn );
	$t( 'no fallback: Turnstile stays', 'turnstile' === $r['provider'], $r );
	$GLOBALS['transient'] = time();
	$r = $m->invoke( null, $turn );
	$t( 'fallback on: Shield', 'shield' === $r['provider'] && 'shield' === $r['source'], $r );
	$r = $m->invoke( null, array( 'provider' => 'recaptcha_v3', 'source' => 'own' ) );
	$t( 'fallback on: reCAPTCHA too', 'shield' === $r['provider'], $r );
	$GLOBALS['transient'] = false;
	define( 'UXSTUDIO_CAPTCHA_SHIELD_ONLY', true );
	$r = $m->invoke( null, $turn );
	$t( 'wp-config constant forces Shield', 'shield' === $r['provider'], $r );

	echo "\n$ok passed, $bad failed\n";
	exit( $bad ? 1 : 0 );
}
