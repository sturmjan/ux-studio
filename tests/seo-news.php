<?php
/**
 * News: sitemap entries, query limits, NewsArticle default.
 * Needs no WordPress: php tests/seo-news.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\News\NewsPart;
use UxStudio\Seo\Sitemap\Xml;

function wp_upload_dir( $a = null, $b = true ) { return array( 'basedir' => sys_get_temp_dir() . '/uxs-news-test' ); }
function post_type_exists( $t ) { return ! empty( $GLOBALS['t']['news_type'] ) && 'news' === $t; }
function wp_schedule_event( $at, $r, $h ) { $GLOBALS['t']['cron'][ $h ] = $at; return true; }

final class News_Wpdb {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $term_relationships = 'wp_term_relationships', $term_taxonomy = 'wp_term_taxonomy';
	public array $rows = array(), $log = array();
	public function prepare( $sql, ...$args ) { $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args; return $sql . ' -- ' . json_encode( $args ); }
	public function get_results( $sql ) { $this->log[] = $sql; return $this->rows; }
}
$db              = new News_Wpdb();
$GLOBALS['wpdb'] = $db;

NewsPart::boot();
$t = &$GLOBALS['t'];
$t['posts'][10] = new WP_Post( array( 'ID' => 10, 'post_title' => 'A &amp; <b>B</b>' ) );
$t['posts'][11] = new WP_Post( array( 'ID' => 11, 'post_title' => 'Out' ) );
$t['meta']['post'][11]['_uxstudio_seo'] = array( 'news' => array( 'exclude' => true ) );
$db->rows = array(
	(object) array( 'ID' => 10, 'post_title' => 'A &amp; <b>B</b>', 'post_date_gmt' => '2026-12-26 08:00:00' ),
	(object) array( 'ID' => 11, 'post_title' => 'Out', 'post_date_gmt' => '2026-12-26 07:00:00' ),
);

$entries = NewsPart::entries();
is_same( 'excluded article left out', 1, count( $entries ) );
$xml = Xml::urlset( $entries, array( 'news' => NewsPart::NAMESPACE ) );
check( 'well formed news xml', false !== simplexml_load_string( $xml ) );
check( 'publication, language, date, title', str_contains( $xml, '<news:name>Acme &amp; Co</news:name>' ) && str_contains( $xml, '<news:language>cs</news:language>' ) && str_contains( $xml, '2026-12-26T08:00:00+00:00' ) && str_contains( $xml, '<news:title>A &amp; B</news:title>' ) );
$sql = $db->log[0];
check( 'at most 1000 of the last 48 hours', str_contains( $sql, 'LIMIT %d' ) && str_contains( $sql, ',1000]' ) && str_contains( $sql, 'post_date_gmt >= %s' ) && str_contains( $sql, "post_password = ''" ) );
Config::update( 'news', array( 'excluded_terms' => '4, 5', 'post_types' => array( 'post', 'book' ), 'publication_name' => 'Daily' ) );
NewsPart::entries();
$sql = end( $db->log );
check( 'terms and types in the query', str_contains( $sql, 'NOT EXISTS' ) && str_contains( $sql, '"post","book"' ) && str_contains( $sql, ',4,5,' ) );
check( 'publication name', str_contains( NewsPart::entries()[0]['extra'], '<news:name>Daily</news:name>' ) );

is_same( 'languages', array( 'zh-cn', 'zh-tw', 'de' ), array( NewsPart::language( 'zh_CN' ), NewsPart::language( 'zh_TW' ), NewsPart::language( 'de_DE_formal' ) ) );

Config::update( 'general', array( 'enabled' => true, 'parts' => array( 'news' => true ) ) );
is_same( 'NewsArticle by default', 'NewsArticle', Config::runtime( 'titles.pt.book.schema' ) );
Config::update( 'titles', array( 'pt' => array( 'post' => array( 'schema' => 'Article' ) ) ) );
is_same( 'own choice stays', 'Article', Config::runtime( 'titles.pt.post.schema' ) );
Config::update( 'general', array( 'parts' => array( 'news' => false ) ) );
is_same( 'part off: no NewsArticle', null, Config::runtime( 'titles.pt.book.schema' ) );

is_same( 'sitemap name', 'news', NewsPart::sitemap_name() );
$t['news_type'] = true;
is_same( 'a post type called news keeps its sitemap', 'google-news', NewsPart::sitemap_name() );
done();
