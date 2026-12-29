<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Test of the default sender name: "WordPress" becomes the site name, any chosen name stays.
 *
 *   php tests/mail-sender-name.php
 *
 * @package UxStudio
 */

define( 'ABSPATH', __DIR__ );

$GLOBALS['blogname'] = 'Stavby &amp; &quot;Izolace&quot; <CZ>';

function get_option( $key, $default = false ) {
	return 'blogname' === $key ? $GLOBALS['blogname'] : $default;
}
function wp_specialchars_decode( $text, $flags = ENT_NOQUOTES ) {
	return htmlspecialchars_decode( $text, $flags );
}

require dirname( __DIR__ ) . '/includes/Core/MailSender.php';

use UxStudio\Core\MailSender;

$failures = 0;
$assert   = static function ( string $name, string $expected, string $got ) use ( &$failures ): void {
	$ok        = $expected === $got;
	$failures += $ok ? 0 : 1;
	echo ( $ok ? 'OK   ' : 'FAIL ' ) . $name . ( $ok ? '' : " - expected [{$expected}], got [{$got}]" ) . "\n";
};

$assert( 'default is replaced, header characters removed', 'Stavby &  Izolace   CZ', MailSender::from_name( 'WordPress' ) );
$assert( 'empty name is replaced', 'Stavby &  Izolace   CZ', MailSender::from_name( '' ) );
$assert( 'chosen name stays', 'Jan Novak', MailSender::from_name( 'Jan Novak' ) );
$GLOBALS['blogname'] = '';
$assert( 'site without a name keeps the default', 'WordPress', MailSender::from_name( 'WordPress' ) );

exit( $failures ? 1 : 0 );
