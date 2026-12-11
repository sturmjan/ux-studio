<?php
namespace {
	if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
}
/**
 * Standalone test of Migrator::remap_smtp_secrets(): the UX1 SMTP settings (plain secrets, Gmail OAuth blob,
 * mailer id `gmail_api`) become the UX1 Studio shape (encrypted secrets, own OAuth option, mailer `gmail`).
 * Needs no WordPress and no database:
 *
 *   php tests/migration-smtp-secrets.php
 *
 * @package UxStudio
 */

// phpcs:disable

namespace UxStudio\Core {
	class Security {
		public static function store_secret( string $o, string $v ): void { $GLOBALS['opt'][ $o ] = 'enc:' . $v; }
		public static function get_secret( string $o ): string { return isset( $GLOBALS['opt'][ $o ] ) ? substr( (string) $GLOBALS['opt'][ $o ], 4 ) : ''; }
	}
	class Settings {
		public static function should_autoload( $v ): bool { return true; }
	}
}

namespace UxStudio\Modules\SmtpEmail {
	class Module {
		public static function secret_fields(): array {
			return array( 'password' => 'uxstudio_secret_smtp_password', 'gmail_client_secret' => 'uxstudio_secret_smtp_gmail_client_secret' );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['opt'] = array();
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opt'] ) ? $GLOBALS['opt'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opt'][ $k ] = $v; return true; }
	function add_option( $k, $v, $d = '', $a = null ) { if ( array_key_exists( $k, $GLOBALS['opt'] ) ) { return false; } $GLOBALS['opt'][ $k ] = $v; return true; }

	require dirname( __DIR__ ) . '/includes/Core/Migrator.php';

	$fail = 0;
	$ok   = static function ( bool $c, string $m ) use ( &$fail ) { echo ( $c ? 'ok   ' : 'FAIL ' ) . $m . "\n"; if ( ! $c ) { $fail++; } };
	$run  = static function ( bool $dry = false ): array {
		$m = new ReflectionMethod( \UxStudio\Core\Migrator::class, 'remap_smtp_secrets' );
		$m->setAccessible( true );
		$log = array();
		$m->invokeArgs( null, array( &$log, $dry ) );
		return $log;
	};

	$GLOBALS['opt']['uxstudio_smtp_email'] = array(
		'mailer'              => 'gmail_api',
		'from_email'          => 'a@example.com',
		'password'            => '',
		'gmail_client_secret' => 'CLIENT-SECRET',
		'gmail_oauth'         => array( 'email' => 'a@example.com', 'refresh_token' => 'REFRESH', 'access_token' => 'OLD', 'expires' => 1, 'status' => 'connected' ),
	);

	$run( true );
	$ok( 'gmail_api' === $GLOBALS['opt']['uxstudio_smtp_email']['mailer'], 'dry run changes nothing' );

	$run();
	$s = $GLOBALS['opt']['uxstudio_smtp_email'];
	$ok( 'gmail' === $s['mailer'], 'mailer gmail_api -> gmail' );
	$ok( 'a@example.com' === $s['from_email'], 'other settings kept' );
	$ok( ! isset( $s['gmail_client_secret'], $s['gmail_oauth'] ) && ! array_key_exists( 'password', $s ), 'plain secrets removed from the settings' );
	$ok( 'CLIENT-SECRET' === \UxStudio\Core\Security::get_secret( 'uxstudio_secret_smtp_gmail_client_secret' ), 'client secret stored encrypted' );
	$ok( 'REFRESH' === \UxStudio\Core\Security::get_secret( 'uxstudio_secret_smtp_gmail_refresh_token' ), 'refresh token stored encrypted' );
	$o = $GLOBALS['opt']['uxstudio_smtp_gmail_oauth'] ?? array();
	$ok( 'a@example.com' === ( $o['email'] ?? '' ) && '' === ( $o['access_token'] ?? 'x' ) && 0 === ( $o['expires'] ?? 1 ), 'OAuth option created without the stale access token' );

	// Idempotent and never overwrites what the operator already stored in UX1 Studio.
	\UxStudio\Core\Security::store_secret( 'uxstudio_secret_smtp_gmail_refresh_token', 'NEWER' );
	$GLOBALS['opt']['uxstudio_smtp_email']['gmail_oauth'] = array( 'email' => 'a@example.com', 'refresh_token' => 'OLDER' );
	$run();
	$ok( 'NEWER' === \UxStudio\Core\Security::get_secret( 'uxstudio_secret_smtp_gmail_refresh_token' ), 'an existing secret is not overwritten' );

	$run();
	$ok( 'gmail' === $GLOBALS['opt']['uxstudio_smtp_email']['mailer'], 'second run is stable' );

	echo $fail ? "\n$fail FAILED\n" : "\nALL OK\n";
	exit( $fail ? 1 : 0 );
}
