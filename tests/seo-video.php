<?php
/**
 * Video: detection, data from the services, queue on save, VideoObject and video sitemap.
 * Needs no WordPress: php tests/seo-video.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Context;
use UxStudio\Seo\Sitemap\Xml;
use UxStudio\Seo\Video\Detector;
use UxStudio\Seo\Video\Metadata;
use UxStudio\Seo\Video\VideoPart;

function wp_safe_remote_get( $url, $args ) { $GLOBALS['t']['http'][] = $url; return $GLOBALS['t']['answer']; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
function attachment_url_to_postid( $url ) { return 0; }

// Detection.
$content = '<!-- wp:embed {"url":"https:\/\/www.youtube.com\/watch?v=dQw4w9WgXcQ","providerNameSlug":"youtube"} -->
https://www.youtube.com/watch?v=dQw4w9WgXcQ
<!-- /wp:embed -->
<iframe src="https://player.vimeo.com/video/123456789?h=1"></iframe>
<a href="https://youtu.be/abcdefghijk">x</a> https://www.youtube.com/shorts/ZZZZZZZZZZZ
https://dai.ly/x8abcde
<!-- wp:videopress/video {"title":"v","guid":"AbCd1234"} /-->
<figure class="wp-block-video"><video controls poster="https://example.test/p.jpg" src="https://example.test/a.mp4"></video></figure>
[video mp4="/wp-content/b.mp4"][/video]';
$found = Detector::find( $content );
is_same( 'providers in order, no duplicates', array( 'youtube', 'vimeo', 'youtube', 'youtube', 'dailymotion', 'videopress', 'file', 'file' ), array_column( $found, 'provider' ) );
is_same( 'ids', array( 'dQw4w9WgXcQ', '123456789', 'abcdefghijk' ), array_slice( array_column( $found, 'id' ), 0, 3 ) );
is_same( 'poster', 'https://example.test/p.jpg', $found[6]['poster'] );
is_same( 'nothing in plain text', array(), Detector::find( 'vimeo.com is a site, youtube too, evilvimeo.com/1234567' ) );
is_same( 'at most ten', 10, count( Detector::find( implode( ' ', array_map( static fn ( $i ) => 'https://vimeo.com/10000' . $i . '0', range( 10, 30 ) ) ) ) ) );

// Requests only to fixed hosts.
check( 'oEmbed address', str_starts_with( Metadata::request_url( 'youtube', 'dQw4w9WgXcQ' ), 'https://www.youtube.com/oembed?format=json&url=https%3A' ) );
is_same( 'bad id asks nothing', '', Metadata::request_url( 'vimeo', '1/../x' ) );
is_same( 'unknown provider asks nothing', '', Metadata::request_url( 'file', 'abcdefg' ) );
is_same( 'durations', array( 'PT1H2M3S', 'PT45S', '' ), array( Metadata::duration( 3723 ), Metadata::duration( 45 ), Metadata::duration( 0 ) ) );
$read = Metadata::read( array( 'provider' => 'vimeo', 'id' => '123456789' ), array( 'title' => '<b>T</b>', 'duration' => 61, 'thumbnail_url' => 'https://i.vimeocdn.com/x.jpg', 'upload_date' => '2025-01-02 03:04:05' ) );
is_same( 'fields of an answer', array( 'T', 61, 'https://player.vimeo.com/video/123456789' ), array( $read['name'], $read['duration'], $read['embed'] ) );
check( 'foreign thumbnail scheme refused', ! isset( Metadata::read( array( 'provider' => 'vimeo', 'id' => '123456789' ), array( 'thumbnail_url' => 'javascript:alert(1)' ) )['thumbnail'] ) );

// Save queues, never asks.
$t = &$GLOBALS['t'];
$post = new WP_Post( array( 'ID' => 70, 'post_title' => 'Film', 'post_content' => 'https://vimeo.com/123456789', 'post_excerpt' => 'About it' ) );
$t['posts'][70] = $post;
VideoPart::detect( $post );
check( 'no request on save', empty( $t['http'] ) );
is_same( 'stored, not fetched', false, VideoPart::stored( 70 )[0]['fetched'] );
check( 'queued', (bool) preg_grep( '/video_meta.*p:70/', $GLOBALS['wpdb']->log ) );

$t['answer'] = array( 'code' => 503 );
is_same( 'server error is retried', false, VideoPart::job( array( 'id' => 70 ) ) );
$t['answer'] = array( 'code' => 200, 'body' => json_encode( array( 'title' => 'Real <name>', 'thumbnail_url' => 'https://i.vimeocdn.com/x.jpg', 'duration' => 90, 'upload_date' => '2025-01-02 03:04:05' ) ) );
is_same( 'fetched', true, VideoPart::job( array( 'id' => 70 ) ) );
$stored = VideoPart::stored( 70 )[0];
check( 'data stored', $stored['fetched'] && 90 === $stored['duration'] );
$GLOBALS['wpdb']->log = array();
VideoPart::detect( $post );
check( 'unchanged content queues nothing', ! preg_grep( '/video_meta/', $GLOBALS['wpdb']->log ) && $stored === VideoPart::stored( 70 )[0] );

// Graph.
$context = new Context( 'post', 70, 'post', 1, $post );
$graph   = VideoPart::graph( array( array( '@type' => 'WebPage', '@id' => 'https://example.test/70/#webpage' ) ), $context );
is_same( 'video object', array( 'VideoObject', 'https://i.vimeocdn.com/x.jpg', 'PT1M30S', 'About it' ), array( $graph[1]['@type'], $graph[1]['thumbnailUrl'], $graph[1]['duration'], $graph[1]['description'] ) );
is_same( 'not doubled', 2, count( VideoPart::graph( $graph, $context ) ) );
$post->post_password = 'x';
is_same( 'nothing from protected content', array(), VideoPart::graph( array(), $context ) );
$post->post_password = '';
is_same( 'no thumbnail, no node', null, VideoPart::complete( array( 'provider' => 'file', 'id' => '', 'url' => 'https://example.test/a.mp4' ), $post, '' ) );

// Sitemap.
$GLOBALS['wpdb'] = new class() {
	public $prefix = 'wp_', $posts = 'wp_posts', $postmeta = 'wp_postmeta';
	public function prepare( $sql, ...$args ) { return $sql . ' -- ' . json_encode( $args ); }
	public function get_col( $sql ) { return array( 70 ); }
	public function get_var( $sql ) { return 1; }
};
$maps = VideoPart::sitemaps( array() );
is_same( 'count', 1, $maps['video']['count']() );
$entries = $maps['video']['entries']( 0, 500 );
$xml     = Xml::urlset( $entries, $maps['video']['namespaces'] );
check( 'video sitemap', false !== simplexml_load_string( $xml ) && str_contains( $xml, '<video:player_loc>https://player.vimeo.com/video/123456789</video:player_loc>' ) && str_contains( $xml, '<video:duration>90</video:duration>' ) );

$post->post_content = 'no video any more';
$GLOBALS['wpdb']    = new T_Wpdb();
VideoPart::detect( $post );
is_same( 'removed video is forgotten', array(), VideoPart::stored( 70 ) );
done();
