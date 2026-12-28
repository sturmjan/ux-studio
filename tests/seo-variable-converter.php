<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Seo\Compat\VariableConverter: Rank Math %x% / %x(args)% and Yoast %%x%% into our variables.
 *
 *   php tests/seo-variable-converter.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/helpers/seo-wp.php';
\UxStudio\Autoloader::register();

use UxStudio\Seo\Compat\VariableConverter as V;

$run = static function ( string $text, string $flavor ) {
	$unknown = array();
	$differs = array();
	return array( V::convert( $text, $flavor, $unknown, $differs ), $unknown, $differs );
};
$eq = static function ( string $flavor, string $in, string $want ) use ( $run ): void {
	$got = $run( $in, $flavor )[0];
	check( "$flavor: $in", $got === $want, "got '$got', want '$want'" );
};

/* Rank Math */
$eq( 'rank-math', '%title% %sep% %sitename%', '%title% %sep% %sitename%' );
$eq( 'rank-math', '%post_author% %searchphrase% %postname%', '%name% %search_query% %title%' );
$eq( 'rank-math', 'Sleva 50 %', 'Sleva 50 %' );
$eq( 'rank-math', '100 % bavlna, 20% sleva', '100 % bavlna, 20% sleva' );
$eq( 'rank-math', 'Sleva 50% na %title%', 'Sleva 50% na %title%' );
$eq( 'rank-math', '/kategorie/%C5%A1aty', '/kategorie/%C5%A1aty' );
check( 'rank-math: percent-encoded address is not reported', array() === $run( '%C5%A1', 'rank-math' )[1] );
check( 'rank-math: unknown token kept and reported', '%nonsense_token%' === $run( '%nonsense_token%', 'rank-math' )[0] && array_key_exists( '%nonsense_token%', $run( '%nonsense_token%', 'rank-math' )[1] ), json_encode( $run( '%nonsense_token%', 'rank-math' ) ) );
check( 'rank-math: args survive', str_contains( $run( '%date(d.m.Y)%', 'rank-math' )[0], '(d.m.Y)' ), $run( '%date(d.m.Y)%', 'rank-math' )[0] );
check( 'rank-math: custom field', str_starts_with( $run( '%customfield(price)%', 'rank-math' )[0], '%customfield(price)' ) );

/* Yoast */
$eq( 'yoast', '%%title%% %%sep%% %%sitename%%', '%title% %sep% %sitename%' );
$eq( 'yoast', '%%category%% %%tag%%', '%categories% %tags%' );
$eq( 'yoast', 'Sleva 50 % %%sitename%%', 'Sleva 50 % %sitename%' );
$eq( 'yoast', '100%% spokojenost', '100%% spokojenost' );
check( 'yoast: ct_desc_ before ct_', $run( '%%ct_desc_barva%%', 'yoast' )[0] !== $run( '%%ct_barva%%', 'yoast' )[0] && str_contains( $run( '%%ct_desc_barva%%', 'yoast' )[0], 'barva' ), $run( '%%ct_desc_barva%%', 'yoast' )[0] . ' / ' . $run( '%%ct_barva%%', 'yoast' )[0] );
check( 'yoast: custom field', str_starts_with( $run( '%%cf_cena%%', 'yoast' )[0], '%customfield(cena)' ), $run( '%%cf_cena%%', 'yoast' )[0] );
check( 'yoast: a behaviour difference is reported', array() !== $run( '%%term_hierarchy%%', 'yoast' )[2] );
check( 'yoast: unknown token kept and reported', str_contains( $run( 'x %%mystery%%', 'yoast' )[0], 'mystery' ) && $run( 'x %%mystery%%', 'yoast' )[1] );
$eq( 'yoast', 'no variables at all', 'no variables at all' );
$twice = $run( $run( '%%title%% %%sep%% %%sitename%%', 'yoast' )[0], 'yoast' )[0];
check( 'yoast: converting twice changes nothing', '%title% %sep% %sitename%' === $twice, $twice );

check( 'separator tokens', '-' === V::yoast_separator( 'sc-dash' ) && "\u{2013}" === V::yoast_separator( 'sc-ndash' ) && '|' === V::yoast_separator( 'sc-pipe' ) || '|' === V::yoast_separator( 'pipe' ) );
check( 'unknown separator falls back to a dash', '-' === V::yoast_separator( 'sc-whatever' ) );
check( 'empty string', '' === $run( '', 'yoast' )[0] );
finish();
