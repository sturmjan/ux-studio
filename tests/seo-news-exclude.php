<?php
/**
 * The "leave out of the news sitemap" switch and the branch names handed to the block editor.
 * Needs no WordPress: php tests/seo-news-exclude.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Editor\Access;
use UxStudio\Seo\Local\BranchViews;
use UxStudio\Seo\Local\Branches;
use UxStudio\Seo\Meta;
use UxStudio\Seo\News\NewsPart;

function wp_get_current_user() { return (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) ); }
function user_can( $user, $cap ) { return true; }
function post_type_exists( $t ) { return false; }
function wp_add_inline_script( $handle, $js, $position ) { $GLOBALS['t']['inline'] = array( $handle, $js, $position ); return true; }

$GLOBALS['wpdb'] = new class() {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $term_relationships = 'wp_term_relationships', $term_taxonomy = 'wp_term_taxonomy', $last_error = '';
	public function prepare( $sql, ...$args ) { return $sql; }
	public function query( $sql ) { return 1; }
	public function replace( $t, $row ) { return 1; }
	public function delete( $t, $where ) { return 1; }
	public function get_row( $sql ) { return null; }
	public function get_var( $sql ) { return null; }
	public function get_col( $sql ) { return array(); }
	public function get_results( $sql ) { return array( (object) array( 'ID' => 10, 'post_title' => 'A', 'post_date_gmt' => '2026-12-26 08:00:00' ) ); }
};
$GLOBALS['t']['posts'][10] = new WP_Post( array( 'ID' => 10, 'post_title' => 'A' ) );

is_same( 'listed by default', 1, count( NewsPart::entries() ) );

// What the panel sends when the box is checked, then unchecked.
$patch = Access::filter_patch( array( 'news' => array( 'exclude' => true ) ) );
Meta::update( 'post', 10, $patch );
is_same( 'stored through the meta layer', array( 'exclude' => true ), Meta::get( 'post', 10 )['news'] );
is_same( 'left out of the news sitemap', 0, count( NewsPart::entries() ) );
Meta::update( 'post', 10, array( 'news' => array( 'exclude' => null ) ) );
is_same( 'unchecked stores nothing', array(), Meta::get( 'post', 10 )['news'] );
is_same( 'listed again', 1, count( NewsPart::entries() ) );

$GLOBALS['t']['options'][ Branches::OPTION ] = array( 5 => array( 'name' => 'Brno </script>' ) );
BranchViews::editor_data();
list( $handle, $js, $position ) = $GLOBALS['t']['inline'];
check( 'branch names before the block script, safe in a script tag', BranchViews::SCRIPT === $handle && 'before' === $position && str_contains( $js, '"id":5,"name":"Brno' ) && ! str_contains( $js, '</script>' ), $js );
done();
