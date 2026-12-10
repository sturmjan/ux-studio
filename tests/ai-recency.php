<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * ContentRecency: date lines, recency boost (three levels), "newest first" and the source record of an answer.
 * Runs without WordPress, so the boost can be tuned without asking the live chat.
 *
 *   php tests/ai-recency.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );

function apply_filters( $tag, $value ) { return $value; }
function get_locale() { return 'cs_CZ'; }
function get_option( $name, $default = false ) { return $default; }
function wp_date( $format, $ts ) { return date( $format, $ts ); }

require dirname( __DIR__ ) . '/includes/Modules/AiAssistant/ContentRecency.php';

use UxStudio\Modules\AiAssistant\ContentRecency as R;

$failed = 0;
function check( string $label, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { ++$failed; }
}
function ids( array $rows ): string { return implode( ',', array_column( $rows, 'post_id' ) ); }

$now = strtotime( '2026-12-10 12:00:00' );

// The real case from benecko.info: last season's message matches the text better than this season's.
$old_post = array( 'post_id' => 1, 'post_type' => 'post', 'post_date' => '2025-12-19 10:00:00', 'relevance' => 10.0 );
$new_post = array( 'post_id' => 2, 'post_type' => 'post', 'post_date' => '2026-12-02 10:00:00', 'relevance' => 8.0 );
$page     = array( 'post_id' => 3, 'post_type' => 'page', 'post_date' => '2019-01-01 10:00:00', 'relevance' => 9.0 );

check( 'normal: newer post beats a better text match from last season', ids( R::rank( array( $old_post, $new_post ), false, 'normal', $now ) ) === '2,1' );
check( 'off: text match only', ids( R::rank( array( $old_post, $new_post ), false, 'off', $now ) ) === '1,2' );

// A year-old message (13 months) is pushed down, a page of the same relevance is not.
$stale = array( 'post_id' => 4, 'post_type' => 'post', 'post_date' => '2025-11-01 10:00:00', 'relevance' => 9.5 );
check( 'normal: post older than 12 months loses to a page of similar relevance', ids( R::rank( array( $stale, $page ), false, 'normal', $now ) ) === '3,4' );
check( 'pages are never boosted by age (2019 page keeps its place)', ids( R::rank( array( $page, $new_post ), false, 'off', $now ) ) === '3,2' );

// Strong pushes harder than normal: 10 vs 6 relevance, the newer one wins only when strong.
$a = array( 'post_id' => 5, 'post_type' => 'post', 'post_date' => '2026-03-01 10:00:00', 'relevance' => 10.0 );
$b = array( 'post_id' => 6, 'post_type' => 'post', 'post_date' => '2026-12-08 10:00:00', 'relevance' => 7.0 );
check( 'normal: much better match from March still wins', ids( R::rank( array( $a, $b ), false, 'normal', $now ) ) === '5,6' );
check( 'strong: the post of two days ago wins', ids( R::rank( array( $a, $b ), false, 'strong', $now ) ) === '6,5' );

// Rows without a score (LIKE fallbacks) are ranked too.
$like = array( 'post_id' => 7, 'post_type' => 'post', 'post_date' => '2026-12-09 10:00:00' );
check( 'rows without relevance do not break ranking', ids( R::rank( array( $old_post, $like ), false, 'normal', $now ) ) !== '' );

// newest = true (a season = 365 days).
$ancient = array( 'post_id' => 9, 'post_type' => 'post', 'post_date' => '2025-06-01 10:00:00', 'relevance' => 12.0 );
$rows    = R::rank( array( $ancient, $page, $new_post, $a ), true, 'normal', $now );
check( 'newest: dated posts newest first, pages after them', ids( $rows ) === '2,5,3' );
check( 'newest: a post older than a season is dropped when newer ones exist', false === strpos( ids( $rows ), '9' ) );
check( 'newest: a post of 356 days is still inside the season', false !== strpos( ids( R::rank( array( $old_post, $new_post ), true, 'normal', $now ) ), '1' ) );
$only_old = R::rank( array( $ancient, array( 'post_id' => 8, 'post_type' => 'post', 'post_date' => '2024-01-01 10:00:00', 'relevance' => 5.0 ) ), true, 'normal', $now );
check( 'newest: when nothing recent exists the old ones stay (the model warns by date)', count( $only_old ) === 2 );
check( 'newest: sorted by date, not by relevance', ids( R::rank( array( $a, $b ), true, 'off', $now ) ) === '6,5' );

// Date lines.
check( 'date_line: Czech format for a post', 'Publikováno 2. 12. 2026' === R::date_line( 'post', '2026-12-02 10:00:00', '2026-12-02 10:00:00' ) );
check( 'date_line: shows the edit date when it differs', 'Publikováno 2. 12. 2026, upraveno 5. 12. 2026' === R::date_line( 'post', '2026-12-02 10:00:00', '2026-12-05 08:00:00' ) );
check( 'date_line: none for a page', '' === R::date_line( 'page', '2026-12-02 10:00:00', '2026-12-02 10:00:00' ) );
check( 'updated_line: FAQ / knowledge entry', 'Aktualizováno 2. 12. 2026' === R::updated_line( '2026-12-02 10:00:00' ) );
check( 'updated_line: empty date gives nothing', '' === R::updated_line( '' ) );

// Source record of an answer.
$src = R::source_record( array( 'title' => 'Zpráva', 'url' => 'https://x.cz/z', 'type' => 'post', 'date' => '2026-11-01' ), $now );
check( 'source_record: older than 14 days is flagged', true === $src['stale'] );
$src = R::source_record( array( 'title' => 'Zpráva', 'url' => 'https://x.cz/z', 'type' => 'post', 'date' => '2026-12-05' ), $now );
check( 'source_record: five days old is not', false === $src['stale'] );
$src = R::source_record( array( 'title' => 'Otázka', 'date' => '2025-01-01' ), $now );
check( 'source_record: FAQ entry (no type) is never flagged', false === $src['stale'] );

// "Platí do": the field, the title, the start of the text.
$post_date = '2026-12-02 10:00:00';
check( 'valid_until: range in the title "5.-6.12."', '2026-12-06' === R::valid_until( 'Víkend 5.-6.12.', '', '', $post_date ) );
check( 'valid_until: range with spaces and a year', '2026-12-06' === R::valid_until( 'Provoz 5. - 6. 12. 2026', '', '', $post_date ) );
check( 'valid_until: both ends "5.12.-6.12."', '2026-12-06' === R::valid_until( 'Provoz 5.12.-6.12.', '', '', $post_date ) );
check( 'valid_until: "od 1. 12." is a start, not an end', null === R::valid_until( 'Otevřeno od 1. 12.', '', '', $post_date ) );
check( 'valid_until: "od 5. 12. do 7. 12." ends on the 7th', '2026-12-07' === R::valid_until( 'Provoz od 5. 12. do 7. 12.', '', '', $post_date ) );
check( 'valid_until: a title with no date', null === R::valid_until( 'Víkendový provoz skiareálu', 'Půjčovna Husky otevřena do 16:00.', '', $post_date ) );
check( 'valid_until: "do 6. 12." at the start of the text', '2026-12-06' === R::valid_until( 'Provoz', 'Platí do 6. 12. Půjčovna otevřena do 16:00.', '', $post_date ) );
check( 'valid_until: the field wins', '2026-12-31' === R::valid_until( 'Víkend 5.-6.12.', '', '2026-12-31', $post_date ) );
check( 'valid_until: year rollover (post of 20 Dec, "30.12.-2.1.")', '2027-01-02' === R::valid_until( 'Silvestr 30.12.-2.1.', '', '', '2026-12-20 10:00:00' ) );
check( 'valid_until: an impossible date is ignored', null === R::valid_until( 'Kód 31.2.', '', '', $post_date ) );

check( 'is_expired: yesterday is, today is not', R::is_expired( '2026-12-09', $now ) && ! R::is_expired( '2026-12-10', $now ) && ! R::is_expired( null, $now ) );
$line = R::date_line( 'post', '2026-12-02 10:00:00', '2026-12-02 10:00:00', '2026-12-06', $now );
check( 'date_line: an expired post says UPLYNULO', false !== strpos( $line, 'UPLYNULO' ) && false !== strpos( $line, '6. 12. 2026' ) );
check( 'date_line: a valid one says "platí do"', false !== strpos( R::date_line( 'post', '2026-12-02 10:00:00', '2026-12-02 10:00:00', '2026-12-12', $now ), 'platí do 12. 12. 2026' ) );
check( 'source_record: an expired post is flagged even when fresh', true === R::source_record( array( 'title' => 'x', 'type' => 'post', 'date' => '2026-12-08', 'expired' => true ), $now )['stale'] );

$expired = array( 'post_id' => 20, 'post_type' => 'post', 'post_date' => '2026-12-05 10:00:00', 'relevance' => 9.0, 'valid_until' => '2026-12-06' );
$current = array( 'post_id' => 21, 'post_type' => 'post', 'post_date' => '2026-12-02 10:00:00', 'relevance' => 8.0 );
check( 'rank: an expired post loses to a current one at similar relevance', ids( R::rank( array( $expired, $current ), false, 'normal', $now ) ) === '21,20' );
check( 'rank newest: expired goes after current even when it is newer', ids( R::rank( array( $expired, $current ), true, 'normal', $now ) ) === '21,20' );

// latest_of_topic: one post, the best match of the last 60 days.
$husky_new  = array( 'post_id' => 30, 'post_type' => 'post', 'post_date' => '2026-12-02 10:00:00', 'relevance' => 90.0 );
$husky_old  = array( 'post_id' => 31, 'post_type' => 'post', 'post_date' => '2025-12-19 10:00:00', 'relevance' => 95.0 );
$other_new  = array( 'post_id' => 32, 'post_type' => 'post', 'post_date' => '2026-12-08 10:00:00', 'relevance' => 40.0 );
$a_page     = array( 'post_id' => 33, 'post_type' => 'page', 'post_date' => '2026-12-09 10:00:00', 'relevance' => 99.0 );
$one        = R::latest_of_topic( array( $husky_old, $other_new, $husky_new, $a_page ), $now );
check( 'latest_of_topic: exactly one row', 1 === count( $one ) );
check( 'latest_of_topic: the best match of the last 60 days (not the better-matching old one, not the page)', 30 === $one[0]['post_id'] );
$one = R::latest_of_topic( array( $husky_old, array( 'post_id' => 34, 'post_type' => 'post', 'post_date' => '2026-03-01 10:00:00', 'relevance' => 10.0 ) ), $now );
check( 'latest_of_topic: nothing within 60 days - the newest one (its date warns the model)', 34 === $one[0]['post_id'] );
$one = R::latest_of_topic( array( $expired, $current ), $now );
check( 'latest_of_topic: an expired post is passed over for a current one', 21 === $one[0]['post_id'] );
$one = R::latest_of_topic( array( $expired ), $now );
check( 'latest_of_topic: an expired post is still returned when it is all there is (marked)', 20 === $one[0]['post_id'] );
check( 'latest_of_topic: no rows, no result', array() === R::latest_of_topic( array(), $now ) );

echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );
