<?php
/**
 * Saving of the editor panel and who may write what. Needs no WordPress: php tests/seo-editor.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Editor\Access;
use UxStudio\Seo\Editor\Content;
use UxStudio\Seo\Editor\EditorPart;
use UxStudio\Seo\Editor\Lists;
use UxStudio\Seo\Editor\Saving;
use UxStudio\Seo\Meta;

$GLOBALS['me'] = (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) );
function wp_get_current_user() { return $GLOBALS['me']; }
function user_can( $user, $cap ) { return 'manage_options' === $cap && in_array( 'administrator', $user->roles, true ); }
function wp_unslash( $v ) { return unslash_deep_t( $v ); }
function wp_verify_nonce( $nonce, $action ) { return 'good' === $nonce && Saving::ACTION === $action; }
function register_rest_field( $types, $name, $args ) { $GLOBALS['rest_field'] = array( $types, $name, $args ); }
function get_field_objects( $id, $format = true ) {
	return array(
		'a' => array( 'type' => 'text', 'value' => 'Short <b>text</b>' ),
		'b' => array( 'type' => 'wysiwyg', 'value' => '<p>Rich</p>' ),
		'c' => array( 'type' => 'image', 'value' => 12 ),
		'd' => array( 'type' => 'repeater', 'value' => array( array( 'field_x' => 'Row one' ), array( 'field_x' => 'Row two' ) ), 'sub_fields' => array( array( 'key' => 'field_x', 'type' => 'textarea' ) ) ),
	);
}

seed();
add_filter( 'uxstudio_seo_settings_schema', array( EditorPart::class, 'settings_schema' ), 10, 2 );
$row  = static fn () => $GLOBALS['t']['meta']['post'][10][ Meta::KEY ] ?? array();
$user = static function ( string $role ) { $GLOBALS['me'] = (object) array( 'ID' => 8, 'roles' => array( $role ) ); };
$post = static function ( array $patch, int $object = 10, string $nonce = 'good' ) {
	$_POST = array( Saving::INPUT => addslashes( json_encode( $patch ) ), Saving::NONCE => $nonce, Saving::OBJECT => (string) $object );
};

// Permissions.
is_same( 'administrator may everything', array_fill_keys( Access::SECTIONS, true ), Access::sections() );
is_same( 'administrator keeps keys of other parts, not the source', array( 'video' => array( 'x' ) ), Access::filter_patch( array( 'video' => array( 'x' ), 'source' => 'import' ) ) );
$user( 'editor' );
is_same( 'editor: object fields only', array( 'general' => true, 'social' => true, 'schema' => false, 'advanced' => false, 'links' => false ), Access::sections() );
is_same(
	'patch narrowed to the sections',
	array( 'title' => 'A', 'og' => array( 'title' => 'B' ) ),
	Access::filter_patch( array( 'title' => 'A', 'robots' => array( 'index' => false ), 'canonical' => 'https://evil.test/', 'og' => array( 'title' => 'B' ), 'schema' => array(), 'source' => 'import', 'video' => array( 'x' ) ) )
);
// Role limits of POST seo/meta without the editor part being booted.
$core = new \UxStudio\Seo\Rest\CoreController();
$core->save_meta( new WP_REST_Request( array( 'type' => 'post', 'id' => 10 ), array( 'title' => 'Via REST', 'canonical' => 'https://evil.test/' ) ) );
check( 'REST save applies the role sections', 'Via REST' === $row()['title'] && ! isset( $row()['canonical'] ) );
unset( $GLOBALS['t']['meta']['post'][10] );

// Own account: WordPress grants edit_user to everybody, the author page needs edit_posts too.
$GLOBALS['t']['caps'] = array( array( 'edit_user', 8 ) );
$self = new WP_REST_Request( array( 'type' => 'user', 'id' => 8 ) );
check( 'subscriber: no access to own SEO fields', ! Meta::can_edit( 'user', 8 ) && ! $core->can_edit_object( $self ) && ! \UxStudio\Seo\Ai\Writer::can( 'user', 8 ) && ! ( new \UxStudio\Seo\Rest\SocialController() )->can( new WP_REST_Request( array(), array( 'ref' => 'user:8' ) ) ) );
$post( array( 'title' => 'Mine' ), 8 );
Saving::save_user( 8 );
is_same( 'subscriber cannot save them from the profile', '', Meta::get( 'user', 8 )['title'] );
$GLOBALS['t']['caps'][] = array( 'edit_posts' );
check( 'somebody who writes can', Meta::can_edit( 'user', 8 ) && $core->can_edit_object( $self ) && \UxStudio\Seo\Ai\Writer::can( 'user', 8 ) );
$GLOBALS['t']['caps'] = array();
$_POST = array();
check( 'nothing allowed means nothing written', false === Saving::apply( 'post', 10, array( 'robots' => array( 'index' => false ) ) ) && array() === $row() );

Config::update( 'editor', array( 'roles' => array( 'editor' => array( 'advanced' => true, 'general' => false ) ) ) );
is_same( 'saved role: advanced on, general off', array( 'general' => false, 'social' => true, 'schema' => false, 'advanced' => true, 'links' => false ), Access::sections() );
add_filter( 'uxstudio_seo_capabilities', static fn ( array $s ) => array( 'links' => true ) + $s );
check( 'filter can change the map', Access::can( 'links' ) );
$GLOBALS['t']['hooks']['uxstudio_seo_capabilities'] = array();
Config::update( 'editor', array( 'roles' => array( 'editor' => array( 'advanced' => false, 'general' => true ) ) ) );

// Classic, term and user forms.
$post( array( 'title' => 'From the form', 'score' => 64 ) );
Saving::save_post( 10 );
is_same( 'no edit right, nothing saved', array(), $row() );
$GLOBALS['t']['caps'] = array( array( 'edit_post', 10 ), array( 'edit_term', 5 ), array( 'edit_user', 3 ), array( 'edit_posts' ) );
$post( array( 'title' => 'x' ), 10, 'bad' );
Saving::save_post( 10 );
is_same( 'bad nonce', array(), $row() );
$post( array( 'title' => 'x' ), 11 );
Saving::save_post( 10 );
is_same( 'fields of another object are ignored', array(), $row() );
$GLOBALS['t']['revisions'][10] = true;
$post( array( 'title' => 'x' ) );
Saving::save_post( 10 );
is_same( 'revision is not written', array(), $row() );
unset( $GLOBALS['t']['revisions'][10] );
$post( array( 'title' => 'From the form \\ "quoted"', 'score' => 64 ) );
Saving::save_post( 10 );
is_same( 'saved with slashes intact', 'From the form \\ "quoted"', $row()['title'] );
is_same( 'score stored', 64, $row()['score'] );
is_same( 'source manual', 'manual', $row()['source'] );

$post( array( 'title' => 'AI title', '_source' => 'ai' ) );
Saving::save_post( 10 );
is_same( 'source of an AI suggestion', 'ai', $row()['source'] );
is_same( 'history keeps the previous title', 'From the form \\ "quoted"', Meta::history( 'post', 10 )[0]['title'] );
$post( array( 'title' => 'Forged', '_source' => 'import' ) );
Saving::save_post( 10 );
is_same( 'only known sources', 'manual', $row()['source'] );

$post( array( 'description' => 'Term description' ), 5 );
Saving::save_term( 5 );
is_same( 'term saved', 'Term description', Meta::get( 'term', 5 )['description'] );
$post( array( 'title' => 'Author title' ), 3 );
Saving::save_user( 3 );
is_same( 'user saved', 'Author title', Meta::get( 'user', 3 )['title'] );
$post( array( 'title' => 'Other author' ), 4 );
Saving::save_user( 4 );
is_same( 'user without the right', '', Meta::get( 'user', 4 )['title'] );
$_POST = array();
Saving::save_post( 10 );
is_same( 'a save without the panel changes nothing', 'Forged', $row()['title'] );

// Block editor field: a patch, so fields changed by somebody else survive.
$object = (object) array( 'ID' => 10 );
Meta::update( 'post', 10, array( 'canonical' => 'https://example.test/x/' ) );
Saving::update_rest_field( array( 'description' => 'By the first tab' ), $object );
Saving::update_rest_field( array( 'title' => 'By the second tab' ), $object );
is_same( 'no lost update: description', 'By the first tab', $row()['description'] );
is_same( 'no lost update: canonical', 'https://example.test/x/', $row()['canonical'] );
is_same( 'no lost update: title', 'By the second tab', $row()['title'] );
$GLOBALS['t']['caps'] = array();
Saving::update_rest_field( array( 'title' => 'Intruder' ), $object );
is_same( 'REST field checks edit_post', 'By the second tab', $row()['title'] );
$GLOBALS['t']['caps'] = array( array( 'edit_post', 10 ) );
Saving::update_rest_field( array( 'robots' => array( 'index' => false ) ), $object );
check( 'REST field applies the role limits', ! isset( $row()['robots'] ) );
Saving::update_rest_field( array( 'title' => null ), $object );
check( 'null removes the own title', ! isset( $row()['title'] ) );

// Locked modification date.
$data = array( 'post_type' => 'post', 'post_modified' => '2026-12-26 10:00:00', 'post_modified_gmt' => '2026-12-26 09:00:00' );
is_same( 'not locked: date moves', $data, Saving::lock_modified( $data, array( 'ID' => 10 ) ) );
$user( 'administrator' );
Meta::update( 'post', 10, array( 'lock_modified' => true ) );
$GLOBALS['t']['posts'][10]->post_modified = '2026-04-01 10:00:00';
$locked = Saving::lock_modified( $data, array( 'ID' => 10 ) );
is_same( 'locked: date kept', '2026-04-01 08:00:00', $locked['post_modified_gmt'] );

// Lists.
is_same( 'bulk noindex', array( 'robots' => array( 'index' => false ) ), Lists::bulk_patch( 'uxs_seo_noindex' ) );
is_same( 'foreign bulk action', null, Lists::bulk_patch( 'trash' ) );
is_same( 'filter condition', 'uxsi.has_title = 0', Lists::condition( 'missing_title' ) );
is_same( 'unknown filter', '', Lists::condition( '1=1' ) );

if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types() { return array( 'post' => (object) array( 'name' => 'post', 'labels' => (object) array( 'name' => 'Posts' ) ) ); }
}

// The Social tab stands in for the old sharing box only where the panel really shows it.
$user( 'administrator' );
check( 'box covered for a post with the panel', \UxStudio\Seo\Editor\EditorPart::covers_social( false, $GLOBALS['t']['posts'][10] ) );
check( 'box kept for other content', ! \UxStudio\Seo\Editor\EditorPart::covers_social( false, (object) array( 'post_type' => 'nav_menu_item' ) ) );

// ACF text joins the content.
$acf = Content::acf( 10 );
check( 'acf text escaped', str_contains( $acf, 'Short &lt;b&gt;text' ) );
check( 'acf wysiwyg and repeater', str_contains( $acf, '<p>Rich</p>' ) && str_contains( $acf, 'Row one' ) && str_contains( $acf, 'Row two' ) );
check( 'acf image left out', ! str_contains( $acf, '12' ) );

// The bulk editor scores with what the panel has: featured image, keyword use, product data.
define( 'ARRAY_A', 'ARRAY_A' );
function _prime_post_caches( $ids, $terms = true, $meta = true ) {}
function wp_get_attachment_url( $id ) { return "https://example.test/img/{$id}.jpg"; }
function get_edit_post_link( $id, $context = 'display' ) { return ''; }
$GLOBALS['wpdb'] = new class() {
	public $prefix = 'wp_', $asked = 0;
	public function prepare( $sql, ...$args ) { return $sql; }
	public function query( $sql ) { return 1; }
	public function get_results( $sql, $output = null ) {
		++$this->asked;
		return array(
			array( 'keyword_hash' => md5( 'own word' ), 'total' => '1', 'first' => 'post:21' ),
			array( 'keyword_hash' => md5( 'shared' ), 'total' => '2', 'first' => 'post:21' ),
		);
	}
};
foreach ( array( 21 => 'own word', 22 => 'shared', 23 => '' ) as $id => $word ) {
	$GLOBALS['t']['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => 23 === $id ? 'product' : 'post', 'post_title' => "P{$id}", 'comment_status' => 'open' ) );
	$GLOBALS['t']['caps'][]       = array( 'edit_post', $id );
	if ( '' !== $word ) {
		Meta::update( 'post', $id, array( 'keywords' => array( $word ) ) );
	}
}
update_post_meta( 21, '_thumbnail_id', 150 );
update_post_meta( 150, '_wp_attachment_image_alt', 'A house' );
Meta::update( 'post', 23, array( 'schema' => array( array( 'id' => 's1', 'type' => 'Product', 'data' => array() ) ) ) );
$items = ( new \UxStudio\Seo\Rest\EditorController() )->content( new WP_REST_Request( array(), array( 'kind' => 'post', 'ids' => '21,22,23' ) ) );
$items = $items instanceof WP_REST_Response ? ( $items->data['data'] ?? $items->data ) : $items;
is_same( 'featured image with alt', array( array( 'src' => 'https://example.test/img/150.jpg', 'alt' => 'A house' ) ), $items[0]['images'] );
is_same( 'no image', array(), $items[1]['images'] );
is_same( 'keyword of this page only', false, $items[0]['keywordUsedElsewhere'] );
is_same( 'keyword used elsewhere', true, $items[1]['keywordUsedElsewhere'] );
check( 'no keyword, no verdict', ! array_key_exists( 'keywordUsedElsewhere', $items[2] ) );
is_same( 'product data', array( 'reviewsEnabled' => true, 'hasSchema' => true ), $items[2]['product'] );
check( 'only products', ! isset( $items[0]['product'] ) );
is_same( 'one keyword query for the batch', 1, $GLOBALS['wpdb']->asked );

// Autosave request (last: the constant stays).
define( 'DOING_AUTOSAVE', true );
$post( array( 'title' => 'Autosaved' ) );
Saving::save_post( 10 );
check( 'autosave is not written', ! isset( $row()['title'] ) );

done();
