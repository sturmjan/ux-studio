<?php
/**
 * .htaccess editor: guards, history, automatic restore. Needs no WordPress: php tests/seo-htaccess.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

$GLOBALS['multi'] = false;
$GLOBALS['mods']  = true;
function is_multisite() { return $GLOBALS['multi']; }
function is_super_admin() { return false; }
function wp_is_file_mod_allowed( $c ) { return $GLOBALS['mods']; }
function wp_unslash( $v ) { return $v; }
function wp_is_writable( $p ) { return is_writable( $p ); }
function delete_transient( $k ) { return true; }
function wp_get_current_user() { return (object) array( 'user_login' => 'admin' ); }
function wp_generate_password( $n = 8, $s = true ) { return substr( md5( uniqid( '', true ) ), 0, $n ); }
/** The "site" is broken whenever the file says BROKEN. */
function wp_remote_get( $url, $args = array() ) {
	if ( ! empty( $GLOBALS['no_loopback'] ) ) {
		return new WP_Error( 'http', 'blocked' );
	}
	return array( 'code' => str_contains( (string) @file_get_contents( $GLOBALS['file'] ), 'BROKEN' ) ? 500 : 200 );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }

use UxStudio\Seo\Urls\Htaccess;

$dir = sys_get_temp_dir() . '/uxs-ht-' . getmypid();
mkdir( $dir );
$GLOBALS['file'] = $dir . '/.htaccess';
file_put_contents( $GLOBALS['file'], "# one\n" );
Htaccess::set_path( $GLOBALS['file'] );
$hash = static fn () => md5( file_get_contents( $GLOBALS['file'] ) );

$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.2';
check( 'nginx: unavailable', '' !== Htaccess::unavailable() && is_wp_error( Htaccess::save( 'x', $hash() ) ) );
$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
is_same( 'apache: available', '', Htaccess::unavailable() );
$GLOBALS['multi'] = true;
check( 'network sub-admin refused', is_wp_error( Htaccess::save( 'x', $hash() ) ) );
$GLOBALS['multi'] = false;
$GLOBALS['mods']  = false;
check( 'file modifications off', is_wp_error( Htaccess::save( 'x', $hash() ) ) );
$GLOBALS['mods'] = true;

check( 'stale editor refused', is_wp_error( Htaccess::save( 'x', md5( 'other' ) ) ) );
check( 'binary refused', is_wp_error( Htaccess::save( "a\0b", $hash() ) ) );
$GLOBALS['no_loopback'] = true;
check( 'no self request: nothing written', is_wp_error( Htaccess::save( "# x\n", $hash() ) ) && "# one\n" === file_get_contents( $GLOBALS['file'] ) );
$GLOBALS['no_loopback'] = false;

is_same( 'saved', true, Htaccess::save( "# two\n", $hash() ) );
is_same( 'content', "# two\n", file_get_contents( $GLOBALS['file'] ) );
$broken = Htaccess::save( "BROKEN\n", $hash() );
check( 'server error restores the file', is_wp_error( $broken ) && 'uxstudio_htaccess_restored' === $broken->get_error_code() && "# two\n" === file_get_contents( $GLOBALS['file'] ) );
is_same( 'no temporary files', array( '.htaccess' ), array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ) );

$status = Htaccess::status();
is_same( 'history newest first', "# two\n", Htaccess::version( $status['history'][0]['id'] ) );
check( 'history without contents', ! isset( $status['history'][0]['content'] ) && false === ( $GLOBALS['t']['autoload'][ Htaccess::HISTORY ] ?? null ) );
for ( $i = 0; $i < 8; $i++ ) {
	Htaccess::save( "# v{$i}\n", $hash() );
}
is_same( 'five versions kept', Htaccess::KEEP, count( Htaccess::status()['history'] ) );

unlink( $GLOBALS['file'] );
rmdir( $dir );
done();
