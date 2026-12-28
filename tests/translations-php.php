<?php
/**
 * WordPress prefers <domain>-<locale>.l10n.php to the .mo, so a forgotten one would hide new translations.
 *
 * Run: php tests/translations-php.php
 */

$failed = 0;
foreach ( glob( __DIR__ . '/../languages/ux-studio-*.mo' ) as $mo ) {
	$php   = preg_replace( '/\.mo$/', '.l10n.php', $mo );
	$data  = (string) file_get_contents( $mo );
	$head  = unpack( 'V5', $data ); // magic, revision, count, offset of originals, offset of translations.
	$texts = is_file( $php ) ? ( require $php )['messages'] : array();
	$wrong = 0;
	for ( $i = 0; $i < $head[3]; $i++ ) {
		$from = unpack( 'V2', $data, $head[4] + 8 * $i );
		$to   = unpack( 'V2', $data, $head[5] + 8 * $i );
		$id   = substr( $data, $from[2], $from[1] );
		if ( '' === $id ) {
			continue; // The header.
		}
		$id     = explode( "\0", $id )[0]; // Plural forms are stored under the singular.
		$wrong += ( $texts[ $id ] ?? null ) === substr( $data, $to[2], $to[1] ) ? 0 : 1;
	}
	$failed += $wrong ? 1 : 0;
	echo ( $wrong ? 'FAIL ' : 'ok   ' ) . basename( $php ) . ": {$wrong} of {$head[3]} texts differ from the .mo\n";
}
if ( $failed ) {
	echo "Run: wp i18n make-php languages/ux-studio-cs_CZ.po languages/\n";
}
exit( $failed ? 1 : 0 );
