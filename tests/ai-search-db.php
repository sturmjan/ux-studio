<?php
/**
 * ContentIndexer::search() against a real MySQL (a temporary database, a minimal $wpdb): the questions of the
 * benecko.info report with posts like the ones on that site. Needs a local MySQL (XAMPP: root, no password).
 *
 *   php tests/ai-search-db.php
 *
 * @package UxStudio
 */

// phpcs:disable

namespace UxStudio\Core {
	class Settings {
		public static array $values = array();
		public function __construct( string $group = '' ) {}
		public function get( string $key, $default = null ) { return self::$values[ $key ] ?? $default; }
	}
}

namespace {
	// Test only: never runs over HTTP (the release zip also excludes tests/).
	if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
	define( 'ABSPATH', __DIR__ . '/' );
	const DAY_IN_SECONDS = 86400;

	mysqli_report( MYSQLI_REPORT_OFF );
	$db = @new mysqli( getenv( 'UXS_TEST_DB_HOST' ) ?: '127.0.0.1', getenv( 'UXS_TEST_DB_USER' ) ?: 'root', getenv( 'UXS_TEST_DB_PASS' ) ?: '', '', 3306 );
	if ( $db->connect_errno ) {
		echo "SKIP no local MySQL ({$db->connect_error})\n";
		exit( 0 );
	}
	$db->query( 'DROP DATABASE IF EXISTS uxs_ai_test' );
	$db->query( 'CREATE DATABASE uxs_ai_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci' );
	$db->select_db( 'uxs_ai_test' );
	$db->set_charset( 'utf8mb4' );

	$db->query( "CREATE TABLE wp_posts (ID bigint unsigned PRIMARY KEY, post_status varchar(20), post_date datetime, post_modified datetime)" );
	$db->query(
		"CREATE TABLE wp_uxstudio_ai_assistant_content_index (
			id bigint unsigned NOT NULL AUTO_INCREMENT, post_id bigint unsigned NOT NULL, post_type varchar(20) NOT NULL DEFAULT 'post',
			post_title varchar(500) NOT NULL DEFAULT '', content_text longtext, categories text, attributes text,
			image_url varchar(500) DEFAULT '', permalink varchar(500) DEFAULT '', indexed_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id), UNIQUE KEY post_id (post_id), KEY post_type (post_type), FULLTEXT KEY ft_content (post_title, content_text)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
	);

	/** The three methods of wpdb that ContentIndexer::search() uses. */
	class FakeWpdb {
		public string $prefix = 'wp_';
		public string $posts  = 'wp_posts';
		public function __construct( private mysqli $db ) {}
		public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
		public function prepare( string $query, ...$args ): string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
			$i = 0;
			return (string) preg_replace_callback(
				'/%[sd]/',
				function ( array $m ) use ( &$i, $args ) {
					$v = $args[ $i++ ] ?? '';
					return '%d' === $m[0] ? (string) (int) $v : "'" . $this->db->real_escape_string( (string) $v ) . "'";
				},
				$query
			);
		}
		public function get_results( string $sql, $output = ARRAY_A ) {
			$res = $this->db->query( $sql );
			if ( ! $res ) { fwrite( STDERR, "SQL error: {$this->db->error}\n$sql\n" ); return array(); }
			return $res->fetch_all( MYSQLI_ASSOC );
		}
	}
	const ARRAY_A = 'ARRAY_A';
	$wpdb = new FakeWpdb( $db );

	function apply_filters( $tag, $value ) { return $value; }
	function current_time( $type ) { return strtotime( '2026-12-10 12:00:00' ); }
	function get_locale() { return 'cs_CZ'; }
	function get_option( $name, $default = false ) { return $default; }
	function wp_date( $format, $ts ) { return date( $format, $ts ); }
	function update_meta_cache( $type, $ids ) {}
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['uxs_meta'][ $id ][ $key ] ?? ''; }
	$GLOBALS['uxs_meta'] = array();

	$base = dirname( __DIR__ ) . '/includes/Modules/AiAssistant/';
	require $base . 'QueryPlanner.php';
	require $base . 'ContentRecency.php';
	require $base . 'ContentIndexer.php';

	$failed = 0;
	function check( string $label, bool $ok ): void {
		global $failed;
		echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
		if ( ! $ok ) { ++$failed; }
	}
	function add( int $id, string $type, string $title, string $date, string $text ): void {
		global $db;
		$db->query( "INSERT INTO wp_posts VALUES ($id, 'publish', '$date', '$date')" );
		$st = $db->prepare( "INSERT INTO wp_uxstudio_ai_assistant_content_index (post_id, post_type, post_title, content_text, permalink) VALUES (?,?,?,?,?)" );
		$url = 'https://example.test/' . $id . '/';
		$st->bind_param( 'issss', $id, $type, $title, $text, $url );
		$st->execute();
	}
	function ids( array $rows ): string { return implode( ',', array_column( $rows, 'post_id' ) ); }
	function search( string $q, int $limit = 5, bool $newest = false, bool $latest = false ): array {
		return \UxStudio\Modules\AiAssistant\ContentIndexer::search( $q, $limit, $newest, $latest );
	}

	// The site: pages (reference), last season's news, this season's news.
	add( 1, 'page', 'Ceník', '2020-01-01 10:00:00', 'Ceník skipasů a půjčovna lyží Husky. Půjčovna otevírací doba podle sezóny. Skipas 1 den 740 Kč.' );
	add( 2, 'page', 'Bowling', '2020-01-01 10:00:00', 'Bowling a půjčovna bot. Rezervace drah. Otevírací doba bowlingu denně od 14 hodin.' );
	add( 3, 'post', 'Lyžařské školy i půjčovna v provozu', '2025-12-19 10:00:00', 'Půjčovna Husky otevřena od 9 do 16 hodin. Lyžařské školy v provozu, otevírací doba půjčovny.' );
	add( 4, 'post', 'Víkendový provoz skiareálu', '2026-12-02 10:00:00', 'O víkendu je v provozu lanovka a vlek. Půjčovna Husky je otevřena v sobotu a v neděli od 8 do 16 hodin.' );
	add( 5, 'post', 'Běžecké tratě', '2026-03-02 10:00:00', 'Upravené běžecké tratě v okolí, stopa je klasická i bruslařská.' );
	add( 6, 'post', 'Běžkujeme', '2026-11-27 10:00:00', 'Stopy jsou upravené, sněhu je dost, lze vyrazit na dlouhé trasy.' );
	add( 7, 'post', 'Mikulášská 5.-6.12.', '2026-12-01 10:00:00', 'Mikuláš na sjezdovce. Půjčovna Husky otevřena dlouho do večera.' );
	add( 8, 'post', 'Skibus o víkendu', '2026-12-02 10:00:00', "(5.-6.12.) Skibus jezdí z parkoviště každou hodinu.
Další informace." );
	add( 9, 'post', 'Slavnost 5.-6.12.', '2026-12-02 10:00:00', 'Slavnost sněhuláků pro děti.' );
	add( 10, 'post', 'Bruslení', '2026-12-02 10:00:00', 'Bruslení na zamrzlém rybníku, ledová plocha.' );
	$GLOBALS['uxs_meta'][9]['uxstudio_ai_valid_until']        = '2026-12-31';
	$GLOBALS['uxs_meta'][10]['_uxstudio_ai_valid_until_auto'] = '2026-12-20';
	for ( $i = 100; $i < 130; $i++ ) {
		add( $i, 'post', 'Aktualita číslo ' . $i, '2026-0' . ( 1 + $i % 9 ) . '-1' . ( $i % 9 ) . ' 10:00:00', 'Obecná zpráva o dění v obci číslo ' . $i . ', parkování a doprava.' );
	}

	// The report: with the whole question the newest post was not found.
	$q = 'Do kolika má dnes otevřeno půjčovna Husky?';
	$r = search( $q, 5, true );
	check( 'newest: "' . $q . '" -> the post of 2 Dec 2026 first', '4' === (string) ( $r[0]['post_id'] ?? '' ) );
	check( 'newest: pages (Ceník, Bowling) are not among the results', ! array_intersect( array( 1, 2 ), array_map( 'intval', array_column( $r, 'post_id' ) ) ) );
	check( 'newest: the expired Mikulášská post (5.-6.12.) stays in the results but after the newer current post', in_array( 7, array_map( 'intval', array_column( $r, 'post_id' ) ), true ) && array_search( 7, array_map( 'intval', array_column( $r, 'post_id' ) ), true ) > array_search( 4, array_map( 'intval', array_column( $r, 'post_id' ) ), true ) );
	check( 'newest: each row has post_date', ! empty( $r[0]['post_date'] ) );

	$r = search( 'půjčovna Husky otevírací doba', 5, true );
	check( 'newest: "půjčovna Husky otevírací doba" -> 2 Dec 2026 first', '4' === (string) ( $r[0]['post_id'] ?? '' ) );
	$r = search( 'půjčovna Husky', 5, true );
	check( 'newest: "půjčovna Husky" -> 2 Dec 2026 first (as before)', '4' === (string) ( $r[0]['post_id'] ?? '' ) );

	// latest_of_topic: exactly one.
	$r = search( 'Do kolika má dnes otevřeno půjčovna Husky?', 5, false, true );
	check( 'latest_of_topic: exactly one row', 1 === count( $r ) );
	check( 'latest_of_topic: the post of 2 Dec 2026 (not the expired Mikulášská, not last season, not a page)', '4' === (string) ( $r[0]['post_id'] ?? '' ) );

	// "běžky" and "Běžkujeme".
	$r = search( 'Jak jsou na tom běžky?', 5, true );
	check( 'newest: "Jak jsou na tom běžky?" -> "Běžkujeme" of 27 Nov first', '6' === (string) ( $r[0]['post_id'] ?? '' ) );
	check( 'newest: without the vocabulary "Běžecké tratě" is not offered for "běžky"', ! in_array( 5, array_map( 'intval', array_column( $r, 'post_id' ) ), true ) );

	\UxStudio\Core\Settings::$values['search_synonyms'] = "běžky, běžkování, běžkujeme, běžecké tratě\npůjčovna, půjčovny, zápůjčka";
	$r = search( 'Jak jsou na tom běžky?', 5, true );
	$got = array_map( 'intval', array_column( $r, 'post_id' ) );
	check( 'newest + vocabulary: both "Běžkujeme" and "Běžecké tratě", the newer first', array( 6, 5 ) === array_slice( $got, 0, 2 ) );
	$r = search( 'běžecké tratě', 5 );
	check( 'normal search + vocabulary: "běžecké tratě" also finds "Běžkujeme"', in_array( 6, array_map( 'intval', array_column( $r, 'post_id' ) ), true ) );
	\UxStudio\Core\Settings::$values = array();

	// Normal search keeps working: pages are in, the question is simplified, order is by keywords held.
	$r = search( 'Do kolika má dnes otevřeno půjčovna Husky?', 5 );
	$got = array_map( 'intval', array_column( $r, 'post_id' ) );
	check( 'normal: a question made of stop words and a topic still finds the topic', in_array( 4, $got, true ) && in_array( 1, $got, true ) );
	check( 'normal: nothing for a query that matches nothing', array() === search( 'xyzzy plugh', 5 ) );

	// Validity: from the first paragraph, the field by hand wins, the value stored at indexing is used.
	$r = search( 'skibus', 5 );
	check( 'valid_until: "(5.-6.12.)" in the text of the post -> 2026-12-06', '2026-12-06' === ( $r[0]['valid_until'] ?? '' ) );
	$r = search( 'slavnost sněhuláků', 5 );
	check( 'valid_until: the field filled in by hand wins over the title (5.-6.12.)', '2026-12-31' === ( $r[0]['valid_until'] ?? '' ) );
	$r = search( 'bruslení rybník', 5 );
	check( 'valid_until: the value stored at indexing is used', '2026-12-20' === ( $r[0]['valid_until'] ?? '' ) );
	$r = search( 'Husky', 5, false, true );
	check( 'valid_until: a post with no date has none', ! isset( $r[0]['valid_until'] ) );

	$db->query( 'DROP DATABASE uxs_ai_test' );
	echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
	exit( $failed ? 1 : 0 );
}
