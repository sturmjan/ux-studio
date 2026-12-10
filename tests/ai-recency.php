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

echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );
