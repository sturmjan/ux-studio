<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Third-Party Login: the default allowed role (administrator while the list was never saved), a saved list is not
 * changed, an emptied list hides the login buttons, the missing-roles state.
 *
 *   php tests/third-party-login-defaults.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
eval( 'namespace UxStudio\Modules { abstract class BaseModule { public $settings; } } namespace { class WP_User {} }' );
eval( 'namespace UxStudio\Core; final class Settings { public array $values = array(); public function all(): array { return $this->values; } public function get( string $k, $d = null ) { return $this->values[ $k ] ?? $d; } }' );
eval( 'namespace UxStudio\Core; final class Security { public static function get_secret( string $o ): string { return "secret"; } }' );

eval( 'namespace UxStudio\Core\CentralApp; final class Gateway { public static function credentials(): array { return array( "", "" ); } public static function is_active(): bool { return false; } }' );

function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = null ) { return $s; }
function esc_url( $s ) { return (string) $s; }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $s ) ); }
function __( $s, $d = null ) { return $s; }
function home_url( $p = '' ) { return 'https://x.test' . $p; }
function wp_login_url() { return 'https://x.test/wp-login.php'; }
function add_query_arg( $a, $b = null ) { $base = is_array( $a ) ? $b : $b; return ( is_array( $a ) ? $b : $base ) . '?' . http_build_query( is_array( $a ) ? $a : array( $a => $b ) ); }

require_once __DIR__ . '/../includes/Modules/ThirdPartyLogin/Module.php';

use UxStudio\Core\Settings;
use UxStudio\Modules\ThirdPartyLogin\Module;

$fail = 0;
function check( $label, $ok ) { global $fail; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { ++$fail; } }

function module( array $values ): Module {
	$m           = ( new ReflectionClass( Module::class ) )->newInstanceWithoutConstructor();
	$m->settings = new Settings();
	$m->settings->values = $values;
	return $m;
}

$base = array( 'central_app_url' => 'https://app.test', 'enabled_providers' => array( 'google' ) );

check( 'never saved: only the administrator is allowed', array( 'administrator' ) === module( $base )->allowed_roles() );
check( 'never saved: the administrator passes the gate, an editor does not', Module::any_role_allowed( array( 'administrator' ), module( $base )->allowed_roles() ) && ! Module::any_role_allowed( array( 'editor' ), module( $base )->allowed_roles() ) );
check( 'saved list is not changed', array( 'editor', 'subscriber' ) === module( $base + array( 'allowed_roles' => array( 'editor', 'subscriber' ) ) )->allowed_roles() );
check( 'saved EMPTY list stays empty (nobody)', array() === module( $base + array( 'allowed_roles' => array() ) )->allowed_roles() );

check( 'default roles: no missing-roles state', ! module( $base )->roles_missing() );
check( 'emptied list with a provider on: missing roles', module( $base + array( 'allowed_roles' => array() ) )->roles_missing() );
check( 'emptied list but no provider: not reported', ! module( array( 'allowed_roles' => array() ) )->roles_missing() );

check( 'buttons are drawn with the default role', '' !== module( $base )->login_buttons_html() );
check( 'buttons are NOT drawn when the list was emptied', '' === module( $base + array( 'allowed_roles' => array() ) )->login_buttons_html() );
check( 'buttons are NOT drawn without the UX1 Network app address', '' === module( array( 'enabled_providers' => array( 'google' ) ) )->login_buttons_html() );

$schema = array();
foreach ( module( $base )->settings_schema() as $f ) { $schema[ $f['key'] ] = $f; }
check( 'the schema default shows the administrator selected', array( 'administrator' ) === $schema['allowed_roles']['default'] );
check( 'auto-created accounts can never be administrators', ! isset( $schema['auto_create_role']['options']['administrator'] ) );

echo $fail ? "\n{$fail} failed\n" : "\nall passed\n";
exit( $fail ? 1 : 0 );
