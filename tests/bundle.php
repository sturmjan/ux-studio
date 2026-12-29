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
use UxStudio\Core\Bundle\Exporter;
use UxStudio\Core\Bundle\PublicRoots;
use UxStudio\Core\Bundle\Reviews;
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

// The output must stay outside everything the web server publishes.
$base = str_replace( '\\', '/', (string) realpath( sys_get_temp_dir() ) ) . '/uxstudio-roots-' . bin2hex( random_bytes( 6 ) );
foreach ( array( 'public/wp/wp-content', 'public/exports', 'private', 'html/sub/wp', 'html/files', 'plain/wp-content' ) as $dir ) {
	mkdir( "$base/$dir", 0700, true );
}
file_put_contents( "$base/public/index.php", "<?php require __DIR__ . '/wp/wp-blog-header.php';" );
$public = static function ( string $dir, string $abspath, string $url, string $document_root = '' ) use ( $base ): bool {
	return PublicRoots::contains( "$base/$dir", "$base/$abspath/", "$base/$abspath/wp-content", $url, $document_root );
};
$assert( 'WordPress directory refused', $public( 'public/wp', 'public/wp', 'https://a.test/wp' ) );
$assert( 'web root above a subdirectory install refused (index.php)', $public( 'public/exports', 'public/wp', 'https://a.test' ) );
$assert( 'web root above a subdirectory install refused (site address)', $public( 'html/files', 'html/sub/wp', 'https://a.test/sub/wp' ) );
$assert( 'web root from the server refused', $public( 'private', 'plain', 'https://a.test', $base ) );
$assert( 'directory outside the web root allowed', ! $public( 'private', 'public/wp', 'https://a.test/wp' ) );
$assert( 'sibling of an ordinary install allowed', ! $public( 'private', 'plain', 'https://a.test' ) );
unlink( "$base/public/index.php" );
foreach ( array( 'public/wp/wp-content', 'public/wp', 'public/exports', 'public', 'private', 'html/sub/wp', 'html/sub', 'html/files', 'html', 'plain/wp-content', 'plain', '' ) as $dir ) {
	rmdir( "$base/$dir" );
}

// Product reviews (made-up data).
$row      = array( 'id' => 7, 'product_id' => '3', 'slug' => 'stay-one', 'title' => 'Stay one', 'author' => 'Jana T.', 'content' => "<p>Fine &amp; quiet</p><script>x()</script>", 'date' => '2026-01-02T03:04:05Z', 'approved' => '1' );
$question = static function ( string $label, $value, string $type = 'rating' ): object {
	return (object) array( 'type' => $type, 'title' => $label, 'label' => $label, 'value' => $value, 'values' => null );
};
$meta   = array( 'rating' => '4.5', 'verified' => '1', 'ivole_c_questions' => serialize( array( $question( 'Food', '3.5' ), $question( 'Staff', 5 ), $question( 'Skipped', 0 ), $question( 'Note', 'yes', 'text' ) ) ) );
$record = Reviews::record( $row, $meta, array( array( 'author' => 'Office', 'content' => 'Thank you', 'date' => '2026-01-03T00:00:00Z' ) ) );
$assert( 'review rating keeps halves', 4.5 === $record['rating'] );
$assert( 'review sub-ratings without unanswered and text questions', array( array( 'name' => 'Food', 'rating' => 3.5 ), array( 'name' => 'Staff', 'rating' => 5 ) ) === $record['criteria'] );
$assert( 'review text is plain', 'Fine & quiet' === $record['text'] );
$assert( 'review carries status, product and reply', 'approved' === $record['status'] && 'stay-one' === $record['product']['slug'] && 'Office' === $record['replies'][0]['author'] && true === $record['verified'] );
$assert( 'review record has only the listed fields', array( 'key', 'product', 'author', 'rating', 'criteria', 'text', 'date', 'status', 'verified', 'replies' ) === array_keys( $record ) );
$assert( 'an e-mail typed as a name is left out', '' === Reviews::record( array_merge( $row, array( 'author' => 'somebody@example.test' ) ), $meta )['author'] );
$assert( 'a review with nothing to show is left out', null === Reviews::record( array_merge( $row, array( 'content' => ' ', 'approved' => '0' ) ), array( 'verified' => '1' ) ) );
$assert( 'a pending review with text stays pending', 'pending' === Reviews::record( array_merge( $row, array( 'approved' => '0' ) ), array() )['status'] );
$assert( 'a rating of another scale is none', 0 === Reviews::record( $row, array( 'rating' => '80' ) )['rating'] );
$assert( 'a damaged sub-rating value is ignored', array() === Reviews::record( $row, array( 'ivole_c_questions' => 'a:1:{broken' ) )['criteria'] );
$assert( 'sub-ratings serialized twice', 1 === count( Reviews::record( $row, array( 'ivole_c_questions' => serialize( serialize( array( $question( 'Food', 4 ) ) ) ) ) )['criteria'] ) );

$undated = Reviews::record( array_merge( $row, array( 'date' => '-0001-11-30T00:00:00Z' ) ), array(), array( array( 'author' => 'Office', 'content' => 'Thank you', 'date' => '0000-00-00T00:00:00Z' ) ) );
$assert( 'a zero comment date is empty, not year -0001', '' === $undated['date'] && '' === $undated['replies'][0]['date'] );
$assert( 'a valid time is kept', '2026-01-02T03:04:05Z' === Reviews::time( '2026-01-02T03:04:05Z' ) );
$assert( 'an impossible date is empty', '' === Reviews::time( '2026-02-30T00:00:00Z' ) && '' === Reviews::time( '2026-01-02 03:04:05' ) );

$list = array();
for ( $i = 0; $i < 200; $i++ ) {
	$list[] = array( 'key' => (string) $i, 'text' => bin2hex( random_bytes( 500 ) ) );
}
$size = strlen( \UxStudio\Core\Bundle\Writer::line( $list[0] ) );
$assert( 'all reviews that fit are kept', 200 === Reviews::fit( $list ) );
$assert( 'the unpacked size limits the reviews', 10 === Reviews::fit( $list, 10 * $size + 100 ) );
$fit    = Reviews::fit( $list, Reviews::MAX_BYTES, 20000 );
$packed = strlen( (string) gzdeflate( implode( '', array_map( array( \UxStudio\Core\Bundle\Writer::class, 'line' ), array_slice( $list, 0, $fit ) ) ) ) );
$assert( 'the compressed size limits the reviews', $fit > 0 && $fit < 200 && $packed <= 20000 );

$reasons = ( new ReflectionClassConstant( Exporter::class, 'REASONS' ) )->getValue();
$assert( 'forms note does not deny the EmDash forms module', false === strpos( $reasons['forms'], 'has no forms' ) && false !== strpos( $reasons['forms'], 'not transferred' ) );

exit( $failures > 0 ? 1 : 0 );
