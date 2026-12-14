<?php
/**
 * Standalone test: modules that are on right after a fresh install (Core\Modules::seed_defaults()).
 *
 *   php tests/default-modules.php
 *
 * Needs no WordPress and no database (the option functions are stubbed). Exits non-zero when any case fails.
 *
 * @package UxStudio
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['opts']    = array();
	$GLOBALS['filters'] = array();

	function get_option( string $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function add_option( string $k, $v ) { if ( array_key_exists( $k, $GLOBALS['opts'] ) ) { return false; } $GLOBALS['opts'][ $k ] = $v; return true; }
	function apply_filters( string $tag, $value ) { return isset( $GLOBALS['filters'][ $tag ] ) ? ( $GLOBALS['filters'][ $tag ] )( $value ) : $value; }

	require __DIR__ . '/../includes/Core/Modules.php';

	$ok = 0; $bad = 0;
	$t = function ( string $name, bool $cond, $info = '' ) use ( &$ok, &$bad ) {
		if ( $cond ) { ++$ok; echo "PASS $name\n"; } else { ++$bad; echo "FAIL $name " . json_encode( $info ) . "\n"; }
	};

	use UxStudio\Core\Modules;

	// Fresh site: nothing saved yet.
	Modules::seed_defaults();
	$t( 'fresh install: Service Requests and Admin Customiser are switched on', array( 'service-requests', 'admin-customiser' ) === get_option( 'uxstudio_active_modules' ), get_option( 'uxstudio_active_modules' ) );
	$t( 'fresh install: the login screen customisation is on, in the current default layout', array( 'login_customization_enabled' => true, 'login_style' => 'split' ) === get_option( 'uxstudio_admin_customiser' ), get_option( 'uxstudio_admin_customiser' ) );
	$t( 'fresh install: a module without default settings gets no option row', false === get_option( 'uxstudio_service_requests', false ) );

	// A second activation must not touch what the user did meanwhile.
	$GLOBALS['opts']['uxstudio_active_modules'] = array( 'forms', 'redirects' );
	Modules::seed_defaults();
	$t( 'reactivation: the saved choice stays as it is', array( 'forms', 'redirects' ) === get_option( 'uxstudio_active_modules' ) );

	// Everything turned off on purpose is still a saved choice.
	$GLOBALS['opts']['uxstudio_active_modules'] = array();
	Modules::seed_defaults();
	$t( 'an empty list is a choice too: nothing is switched on again', array() === get_option( 'uxstudio_active_modules' ) );

	// Update of a site that has had the plugin for a long time: option exists, nothing changes.
	$GLOBALS['opts']['uxstudio_active_modules'] = array( 'security-optimization' );
	Modules::seed_defaults();
	$t( 'existing site: Service Requests is NOT added behind its back', array( 'security-optimization' ) === get_option( 'uxstudio_active_modules' ) );

	// Saved settings of a default module are not overwritten (an option row can exist without the module list).
	$GLOBALS['opts'] = array( 'uxstudio_admin_customiser' => array( 'login_customization_enabled' => false ) );
	Modules::seed_defaults();
	$t( 'settings that already exist are kept as they are', array( 'login_customization_enabled' => false ) === get_option( 'uxstudio_admin_customiser' ) );

	// Default settings are written only for modules that are on by default.
	$GLOBALS['opts']    = array();
	$GLOBALS['filters'] = array( 'uxstudio_default_modules' => static fn( $d ) => array( 'service-requests' ) );
	Modules::seed_defaults();
	$t( 'a module that is not on by default gets no default settings', false === get_option( 'uxstudio_admin_customiser', false ) );
	$GLOBALS['filters'] = array();

	// The filter changes the default list; garbage is dropped.
	$GLOBALS['opts'] = array();
	$GLOBALS['filters']['uxstudio_default_modules'] = static fn( $d ) => array_merge( $d, array( 'forms', '', 123 ) );
	Modules::seed_defaults();
	$t( 'filter extends the defaults, empty values are dropped, ids are strings', array( 'service-requests', 'admin-customiser', 'forms', '123' ) === get_option( 'uxstudio_active_modules' ), get_option( 'uxstudio_active_modules' ) );
	$GLOBALS['filters'] = array();
	$GLOBALS['opts']    = array();
	$GLOBALS['filters']['uxstudio_default_modules'] = static fn( $d ) => array();
	Modules::seed_defaults();
	$t( 'filter can switch the default off (empty list saved)', array() === get_option( 'uxstudio_active_modules' ) );

	$t( 'the default module really exists', is_file( __DIR__ . '/../includes/Modules/ServiceRequests/meta.json' ) && 'service-requests' === json_decode( file_get_contents( __DIR__ . '/../includes/Modules/ServiceRequests/meta.json' ), true )['id'] );

	echo "\n" . ( $bad ? "$bad FAILED" : 'ALL PASSED' ) . "\n";
	exit( $bad ? 1 : 0 );
}
