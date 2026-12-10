<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * QueryPlanner: keywords of a question, synonyms of the site, stems and how many keywords a text holds.
 * Runs without WordPress.
 *
 *   php tests/ai-query.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/Modules/AiAssistant/QueryPlanner.php';

use UxStudio\Modules\AiAssistant\QueryPlanner as Q;

$failed = 0;
function check( string $label, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { ++$failed; }
}
function kw( string $q ): string { return implode( ',', Q::keywords( $q ) ); }

// The three questions of the report: only the topic stays.
check( 'keywords: "Do kolika má dnes otevřeno půjčovna Husky?"', 'půjčovna,husky' === kw( 'Do kolika má dnes otevřeno půjčovna Husky?' ) );
check( 'keywords: "Jak jsou na tom běžky?"', 'běžky' === kw( 'Jak jsou na tom běžky?' ) );
check( 'keywords: "Je dnes v provozu lanovka?"', 'lanovka' === kw( 'Je dnes v provozu lanovka?' ) );
check( 'keywords: "půjčovna Husky otevírací doba"', 'půjčovna,husky' === kw( 'půjčovna Husky otevírací doba' ) );
check( 'keywords: numbers stay ("skipas 3 dny")', 'skipas,3,dny' === kw( 'skipas 3 dny' ) );
check( 'keywords: a query made only of stop words still searches for something', '' !== kw( 'kdy je otevřeno' ) );
check( 'keywords: no diacritics typed', 'pujcovna,husky' === kw( 'kdy je dnes otevrena pujcovna Husky' ) || 'pujcovna,husky,otevrena' === kw( 'kdy je dnes otevrena pujcovna Husky' ) );

// Stems and folding.
check( 'fold: removes diacritics', 'bezkujeme' === Q::fold( 'Běžkujeme' ) );
check( 'stem: "běžky" is a prefix of the stem family of "běžkujeme"', 0 === strpos( Q::stem( 'běžkujeme' ), Q::stem( 'běžky' ) ) );
check( 'stem: declension "půjčovnu" ~ "půjčovna"', Q::stem( 'půjčovnu' ) === Q::stem( 'půjčovna' ) );

// Without synonyms "běžky" already finds "Běžkujeme" (prefix), "běžecké tratě" only through the vocabulary.
$plain = Q::plan( 'běžky' );
check( 'plan: one term for one keyword', 1 === count( $plain['terms'] ) );
check( 'matched: "běžky" finds the post "Běžkujeme"', Q::matched( $plain['terms'], 'Běžkujeme', 'Stav tratí.' ) > 0 );
check( 'matched: without vocabulary "běžky" does not find "běžecké tratě"', 0 === Q::matched_terms( $plain['terms'], 'Běžecké tratě', 'Upravené stopy.' ) );

$groups = Q::parse_synonyms( "běžky, běžkování, běžkujeme, běžecké tratě\npůjčovna, půjčovny, zápůjčka\njen jedno\n\n" );
check( 'parse_synonyms: one group per line, a line with a single word is ignored', 2 === count( $groups ) && 4 === count( $groups[0] ) );
$plan = Q::plan( 'Jak jsou na tom běžky?', $groups );
check( 'plan: vocabulary widens the keyword', 1 === count( $plan['terms'] ) && count( $plan['terms'][0] ) >= 4 );
check( 'plan: synonym words go to the FULLTEXT / vector text', false !== strpos( $plan['text'], 'běžkujeme' ) && false !== strpos( $plan['text'], 'tratě' ) );
check( 'matched: with vocabulary "běžky" finds "Běžecké tratě"', Q::matched_terms( $plan['terms'], 'Běžecké tratě', 'Upravené stopy.' ) === 1 );
check( 'matched: an unrelated post does not match', 0 === Q::matched_terms( $plan['terms'], 'Bowling', 'Dráhy a ceník.' ) );

$plan2 = Q::plan( 'Do kolika má dnes otevřeno půjčovna Husky?', $groups );
check( 'plan: two keywords = two terms, the synonym group only on "půjčovna"', 2 === count( $plan2['terms'] ) && count( $plan2['terms'][0] ) > count( $plan2['terms'][1] ) );
$full = Q::matched( $plan2['terms'], 'Víkendový provoz skiareálu', 'Půjčovna Husky: so 8-16, ne 8-15.' );
$part = Q::matched( $plan2['terms'], 'Ceník', 'Půjčovna lyží, ceny.' );
check( 'matched: the post that holds both keywords scores higher than the one with one', $full > $part && $part > 0 );
check( 'matched: a title hit counts more than a text hit', Q::matched( $plan2['terms'], 'Půjčovna Husky', '' ) > Q::matched( $plan2['terms'], 'Zprávy', 'Půjčovna Husky' ) );

echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );
