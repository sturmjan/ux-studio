<?php
/**
 * Per-object SEO data. Needs no WordPress: php tests/seo-meta.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Modules\AiAssistant\SeoManager;
use UxStudio\Seo\Meta;

seed();
$row = static fn () => $GLOBALS['t']['meta']['post'][10][ Meta::KEY ] ?? null;

is_same( 'empty object: inherit', '', Meta::get( 'post', 10 )['title'] );
is_same( 'empty robots inherit', null, Meta::get( 'post', 10 )['robots']['index'] );
is_same( 'nothing stored by reading', null, $row() );

// Fallback to the old keys.
$GLOBALS['t']['meta']['post'][10] = array( '_uxstudio_ai_seo_title' => 'Old title', '_uxstudio_ai_seo_keywords' => 'b, c', '_uxstudio_ai_seo_focus_keyword' => 'a', '_uxstudio_ai_seo_score' => '70' );
is_same( 'legacy title', 'Old title', Meta::get( 'post', 10 )['title'] );
is_same( 'legacy keywords, focus first', array( 'a', 'b', 'c' ), Meta::get( 'post', 10 )['keywords'] );
is_same( 'legacy score', 70, Meta::get( 'post', 10 )['score'] );

// First write moves the legacy values into the new row.
Meta::update( 'post', 10, array( 'robots' => array( 'index' => false, 'nosnippet' => true ) ) );
is_same( 'legacy moved', 'Old title', $row()['title'] );
is_same( 'robots stored', array( 'index' => false, 'nosnippet' => true ), $row()['robots'] );
Meta::update( 'post', 10, array( 'robots' => array( 'follow' => false ) ) );
is_same( 'deep merge', array( 'index' => false, 'follow' => false, 'nosnippet' => true ), $row()['robots'] );
Meta::update( 'post', 10, array( 'robots' => array( 'index' => null, 'nosnippet' => false ) ) );
is_same( 'null and false remove', array( 'follow' => false ), $row()['robots'] );

// Variables survive the sanitiser (sanitize_text_field would cut "%da" and "%ca").
Meta::update( 'post', 10, array( 'title' => "%title% %date% <b>%category%</b>\n" ) );
is_same( 'variables kept, tags gone', '%title% %date% %category%', $row()['title'] );
is_same( 'legacy mirror is resolved text', 'Hello world 5. 3. 2026 News & more', get_post_meta( 10, '_uxstudio_ai_seo_title', true ) );
is_same( 'source', 'manual', $row()['source'] );
is_same( 'history holds the previous value', 'Old title', Meta::history( 'post', 10 )[0]['title'] );

// Sanitising.
Meta::update( 'post', 10, array( 'canonical' => 'javascript:alert(1)', 'score' => 500, 'evil' => 'x', 'og' => array( 'focal' => array( 2, -1 ), 'image_id' => '12' ), 'x' => array( 'card' => 'nope', 'use_og' => false ), 'primary' => array( 'category' => '5', 'tag' => 0 ) ) );
check( 'bad canonical dropped', ! isset( $row()['canonical'] ) );
check( 'unknown key dropped', ! isset( $row()['evil'] ) );
is_same( 'score clamped', 100, $row()['score'] );
is_same( 'focal clamped', array( 1.0, 0.0 ), $row()['og']['focal'] );
is_same( 'x', array( 'use_og' => false ), $row()['x'] );
is_same( 'primary', array( 'category' => 5 ), $row()['primary'] );
is_same( 'backslashes survive', 'A \\ B', Meta::update( 'post', 10, array( 'breadcrumb' => 'A \\ B' ) )['breadcrumb'] );

// null deletes a key and its legacy copy.
Meta::update( 'post', 10, array( 'title' => null ) );
is_same( 'title removed', '', Meta::get( 'post', 10 )['title'] );
is_same( 'legacy removed', '', get_post_meta( 10, '_uxstudio_ai_seo_title', true ) );

for ( $i = 1; $i <= 14; $i++ ) {
	Meta::update( 'post', 10, array( 'title' => "T{$i}" ) );
}
is_same( 'history is limited', 10, count( Meta::history( 'post', 10 ) ) );
is_same( 'newest first', 'T13', Meta::history( 'post', 10 )[0]['title'] );

// A write of the old editor panel reaches the new row.
Meta::init();
update_post_meta( 10, '_uxstudio_ai_seo_description', 'From the old panel' );
is_same( 'legacy write followed', 'From the old panel', Meta::get( 'post', 10 )['description'] );

// The focus keyword and score of the old panel reach the row, the other keywords stay.
Meta::update( 'post', 10, array( 'keywords' => array( 'one', 'two' ) ) );
is_same( 'focus mirrored for the old panel', 'one', get_post_meta( 10, '_uxstudio_ai_seo_focus_keyword', true ) );
update_post_meta( 10, '_uxstudio_ai_seo_focus_keyword', 'new' );
is_same( 'focus replaces only the first', array( 'new', 'two' ), Meta::get( 'post', 10 )['keywords'] );
update_post_meta( 10, '_uxstudio_ai_seo_score', 55 );
is_same( 'score follows', 55, Meta::get( 'post', 10 )['score'] );

// Preview never writes.
$before = $row();
$seen   = Meta::preview( 'post', 10, array( 'title' => 'Unsaved' ), static fn () => Meta::get( 'post', 10 )['title'] );
is_same( 'preview value', 'Unsaved', $seen );
is_same( 'preview wrote nothing', $before, $row() );

// Terms and users.
Meta::update( 'term', 5, array( 'title' => 'Term title' ) );
is_same( 'term meta', 'Term title', Meta::get( 'term', 5 )['title'] );
Meta::update( 'term', 5, array( 'title' => null ) );
check( 'empty row is deleted', ! isset( $GLOBALS['t']['meta']['term'][5][ Meta::KEY ] ) );

// REST: the object in the address is the one checked and written, whatever the body says.
$GLOBALS['t']['caps'] = array( array( 'edit_post', 10 ) );
$api     = new \UxStudio\Seo\Rest\CoreController();
$foreign = new WP_REST_Request( array( 'type' => 'post', 'id' => '99' ), array( 'id' => 10, 'title' => 'hijack' ) );
function wp_get_current_user() { return (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) ); }
function user_can( $user, $cap ) { return 'manage_options' === $cap; }
check( 'body id cannot borrow a permission', ! $api->can_edit_object( $foreign ) );
is_same( 'checked the object of the address', array( 'edit_post', 99 ), $GLOBALS['t']['checked'] );
check( 'own object allowed', $api->can_edit_object( new WP_REST_Request( array( 'type' => 'post', 'id' => '10' ), array( 'id' => 99 ) ) ) );
check( 'unknown type refused', ! $api->can_edit_object( new WP_REST_Request( array(), array( 'type' => 'option', 'id' => 1 ) ) ) );

// REST: who wrote the texts survives the role filter, and only own sources are believed.
add_filter( 'uxstudio_seo_rest_patch', static fn ( array $p ) => array_diff_key( $p, array( '_source' => 1 ) ) );
foreach ( array( 'ai' => 'ai', 'rule' => 'rule', 'import' => 'manual', '' => 'manual' ) as $sent => $stored ) {
	$api->save_meta( new WP_REST_Request( array( 'type' => 'post', 'id' => '10' ), array( 'title' => "Title {$sent}", '_source' => $sent ) ) );
	is_same( "REST source '{$sent}'", $stored, $row()['source'] );
}
$GLOBALS['t']['hooks']['uxstudio_seo_rest_patch'] = array();

// REST: unsaved templates filled with a real page (settings screens), for administrators only.
function get_posts( $args ) { $out = array(); foreach ( $GLOBALS['t']['posts'] as $p ) { if ( $args['post_type'] === $p->post_type ) { $out[] = $p; } } return array_slice( $out, 0, $args['numberposts'] ); }
function get_taxonomy( $name ) { return 'category' === $name ? (object) array( 'name' => $name, 'public' => true ) : false; }
function get_site_icon_url( $size = 512 ) { return ''; }
function get_month_link( $y, $m ) { return "https://example.test/{$y}/{$m}/"; }
function get_search_link( $q ) { return 'https://example.test/?s=' . rawurlencode( $q ); }
$GLOBALS['t']['uid'] = 3;
$templates = static fn ( string $type, string $subtype, array $values ) => new WP_REST_Request( array(), array( 'type' => $type, 'subtype' => $subtype, 'templates' => $values ) );
$GLOBALS['t']['caps'] = array( array( 'edit_post', 10 ) );
check( 'templates need manage_options', ! $api->can_edit_object( $templates( 'pt', 'post', array() ) ) );
check( 'also with an own object in the request', ! $api->can_edit_object( new WP_REST_Request( array(), array( 'type' => 'post', 'id' => 10, 'templates' => array() ) ) ) );
$GLOBALS['t']['caps'] = array( array( 'manage_options' ) );
check( 'administrator allowed', $api->can_edit_object( $templates( 'pt', 'post', array() ) ) );
$before = $GLOBALS['t']['meta']['post'][10];
$out    = $api->resolve( $templates( 'pt', 'post', array( 'title' => 'Read <b>%title%</b> %date% %sep% %sitename%', 'description' => '', 'og_title' => 'Share %title%', 'og_description' => array( 'x' ) ) ) );
$out    = $out->data['data'];
check( 'sample used', '' !== $out['sample'] && str_contains( $out['title'], $out['sample'] ) );
check( 'markup stripped, variables kept', ! str_contains( $out['title'], '<' ) && ! str_contains( $out['title'], '%' ) && str_starts_with( $out['title'], 'Read ' ) );
is_same( 'social title from its template', 'Share ' . $out['sample'], $out['og_title'] );
is_same( 'own texts of the sample ignored', array( 'title' => false, 'description' => false ), $out['own'] );
is_same( 'nothing written', $before, $GLOBALS['t']['meta']['post'][10] );
foreach ( array( array( 'post', '' ), array( 'pt', 'nothing' ), array( 'tax', 'nothing' ), array( 'home', 'x' ) ) as $bad ) {
	check( 'refused: ' . implode( ' ', $bad ), $api->resolve( $templates( $bad[0], $bad[1], array() ) ) instanceof WP_Error );
}
foreach ( array( 'home', 'author', 'date', 'search', 'error404' ) as $kind ) {
	check( 'preview of ' . $kind, '' !== $api->resolve( $templates( $kind, '', array() ) )->data['data']['title'] );
}
$GLOBALS['t']['caps'] = array( array( 'edit_post', 10 ) );

// SeoManager keeps its API.
SeoManager::save_meta( 10, array( 'seo_title' => 'By AI', 'seo_keywords' => 'x, y' ) );
is_same( 'save_meta/get_meta', array( 'seo_title' => 'By AI', 'seo_description' => 'From the old panel', 'seo_keywords' => 'x, y' ), SeoManager::get_meta( 10 ) );
is_same( 'save_meta source', 'ai', $row()['source'] );
is_same( 'legacy key written', 'By AI', get_post_meta( 10, '_uxstudio_ai_seo_title', true ) );
check( 'has_seo_title', SeoManager::has_seo_title( 10 ) );
define( 'SEOPRESS_VERSION', '8.0' );
is_same( 'SEOPress detected', 'SEOPress', SeoManager::detect_seo_plugin() );
SeoManager::save_meta( 10, array( 'seo_title' => 'Synced' ) );
is_same( 'third party key synced', 'Synced', get_post_meta( 10, '_seopress_titles_title', true ) );
done();
