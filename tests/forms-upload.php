<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Test of a submission with a file field (one file, several files) and with a signature.
 *
 *   wp --skip-plugins=wp-mail-smtp eval-file tests/forms-upload.php
 *
 * A command line has no real HTTP upload, so is_uploaded_file() and move_uploaded_file() are replaced inside the Forms
 * namespace. Creates submissions of a made-up form and deletes them with their files again. No e-mail is sent.
 *
 * @package UxStudio
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'UxStudio\\Modules\\Forms\\is_uploaded_file' ) ) {
	// eval(): a file run by `wp eval-file` cannot declare a namespace itself.
	eval( 'namespace UxStudio\\Modules\\Forms; function is_uploaded_file( $p ) { return is_file( $p ); } function move_uploaded_file( $a, $b ) { return rename( $a, $b ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
}

$dir = dirname( __DIR__ ) . '/includes/Modules/Forms/';
foreach ( array( 'Availability', 'ScaleFields', 'Fields', 'FileStorage', 'Submissions' ) as $class ) {
	if ( ! class_exists( 'UxStudio\\Modules\\Forms\\' . $class ) ) {
		require_once $dir . $class . '.php';
	}
}

$failures = 0;
$assert   = static function ( string $name, bool $ok, string $detail = '' ) use ( &$failures ): void {
	if ( ! $ok ) {
		++$failures;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' => ' . $detail ) . PHP_EOL;
};

$tmp = static function (): string {
	$path = tempnam( sys_get_temp_dir(), 'uxs' );
	file_put_contents( $path, "plain text\n" );
	return $path;
};

$form_id = 2000000000;
$send    = static function ( array $field, array $input, array $files ) use ( $form_id ) {
	try {
		return \UxStudio\Modules\Forms\Submissions::submit( array( 'id' => $form_id, 'title' => 'Upload test', 'fields' => array( $field ), 'settings' => array() ), $input, $files );
	} catch ( \Throwable $e ) {
		return new WP_Error( 'thrown', $e->getMessage() );
	}
};
$detail  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_message() : (string) wp_json_encode( $r );
$field   = static fn( string $type, bool $multiple = false ): array => array( 'type' => $type, 'key' => 'doc', 'label' => 'Doc', 'accept' => array( 'txt' ), 'multiple' => $multiple );

$one = $send( $field( 'file' ), array(), array( 'file_doc' => array( 'name' => 'cv.txt', 'type' => 'text/plain', 'tmp_name' => $tmp(), 'error' => 0, 'size' => 11 ) ) );
$assert( 'one file is stored', ! is_wp_error( $one ) && 'cv.txt' === ( $one['values']['doc']['original_name'] ?? '' ), $detail( $one ) );

$two = $send( $field( 'file', true ), array(), array( 'file_doc' => array( 'name' => array( 'a.txt', 'b.txt' ), 'type' => array( 'text/plain', 'text/plain' ), 'tmp_name' => array( $tmp(), $tmp() ), 'error' => array( 0, 0 ), 'size' => array( 11, 11 ) ) ) );
$assert( 'several files are stored', ! is_wp_error( $two ) && 2 === count( $two['values']['doc'] ?? array() ), $detail( $two ) );

$png  = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$sign = $send( $field( 'signature' ), array( 'doc' => $png ), array() );
$assert( 'a signature is stored', ! is_wp_error( $sign ) && 'image/png' === ( $sign['values']['doc']['mime'] ?? '' ), $detail( $sign ) );

\UxStudio\Modules\Forms\Submissions::delete_for_form( $form_id );

echo $failures ? "FAILED: $failures" . PHP_EOL : 'OK' . PHP_EOL;
if ( $failures ) {
	exit( 1 );
}
