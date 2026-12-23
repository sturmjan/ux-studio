<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of the ux1-bundle writer and the encryption of its secrets (docs/UX1-BUNDLE.md).
 *
 *   php tests/bundle.php
 *
 * Needs no WordPress and no database (needs the zip and openssl extensions). Exits non-zero when any case fails.
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'UXSTUDIO_PATH', dirname( __DIR__ ) . '/' );

require_once dirname( __DIR__ ) . '/includes/Autoloader.php';
\UxStudio\Autoloader::register();

use UxStudio\Core\Bundle\Cipher;
use UxStudio\Core\Bundle\Writer;

$failures = 0;
$assert   = static function ( string $name, bool $ok ) use ( &$failures ): void {
	if ( ! $ok ) {
		++$failures;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
};

$key    = 'fixture-one-time-key-0123456789';
$source = str_repeat( 'a', 32 );
$block  = Cipher::encrypt( array( 'content-sync' => array( 'node_api_key' => 'made-up-secret-value' ) ), $key, $source );
$raw    = base64_decode( $block['data'] );
$open   = static function ( string $pass, string $aad ) use ( $block, $raw ) {
	$derived = openssl_pbkdf2( $pass, base64_decode( $block['salt'] ), 32, $block['iterations'], 'sha256' );
	return openssl_decrypt( substr( $raw, 0, -16 ), 'aes-256-gcm', $derived, OPENSSL_RAW_DATA, base64_decode( $block['iv'] ), substr( $raw, -16 ), $aad );
};
$assert( 'secrets open with the key and the source', false !== strpos( (string) $open( $key, "ux1-bundle:1:secrets:$source" ), 'made-up-secret-value' ) );
$assert( 'wrong key fails', false === $open( $key . 'x', "ux1-bundle:1:secrets:$source" ) );
$assert( 'another source fails', false === $open( $key, 'ux1-bundle:1:secrets:other' ) );
$assert( 'no plain text in the block', false === strpos( json_encode( $block ), 'made-up-secret-value' ) );
try {
	Cipher::encrypt( array(), 'short', $source );
	$assert( 'short key refused', false );
} catch ( \RuntimeException $e ) {
	$assert( 'short key refused', true );
}

$path     = sys_get_temp_dir() . '/uxstudio-bundle-' . bin2hex( random_bytes( 6 ) ) . '.zip';
$manifest = Writer::write(
	$path,
	array( 'id' => $source, 'cms' => 'wordpress' ),
	array( 'redirects' => array( 'settings' => array(), 'records' => array( array( 'key' => '1', 'source' => "/a\xB1" ), array( 'key' => '2' ) ) ) ),
	array( array( 'module' => 'forms', 'item' => 'module', 'reason' => 'none' ) ),
	$block,
	'2026-01-01T00:00:00Z'
);
$zip = new ZipArchive();
$assert( 'archive opens', true === $zip->open( $path ) );
$matches = true;
foreach ( $manifest['files'] as $name => $info ) {
	$content = (string) $zip->getFromName( $name );
	$matches = $matches && strlen( $content ) === $info['bytes'] && hash( 'sha256', $content ) === $info['sha256'];
}
$assert( 'checksums match', $matches );
$assert( 'every entry is listed', $zip->numFiles === count( $manifest['files'] ) + 1 );
$assert( 'record count', 2 === $manifest['files']['modules/redirects/data.ndjson']['records'] );
$assert( 'empty settings are an object', '{}' === $zip->getFromName( 'modules/redirects/settings.json' ) );
$assert( 'invalid UTF-8 keeps the record', 2 === substr_count( (string) $zip->getFromName( 'modules/redirects/data.ndjson' ), "\n" ) );
$zip->close();
try {
	Writer::write( $path, array(), array(), array(), null, '' );
	$assert( 'existing file is not overwritten', false );
} catch ( \RuntimeException $e ) {
	$assert( 'existing file is not overwritten', true );
}
unlink( $path );

exit( $failures > 0 ? 1 : 0 );
