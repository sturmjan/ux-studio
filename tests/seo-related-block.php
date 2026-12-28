<?php
/**
 * The block of related posts renders what the shortcode renders.
 * Needs no WordPress: php tests/seo-related-block.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Links\LinksPart;
use UxStudio\Seo\Links\Related;
use UxStudio\Seo\Links\RelatedBlock;

function register_block_type( $name, $args ) { $GLOBALS['t']['blocks'][ $name ] = $args; return true; }
function shortcode_atts( $defaults, $atts, $tag = '' ) { return array_intersect_key( $atts, $defaults ) + $defaults; }

check( 'nothing before the links part boots', empty( $GLOBALS['t']['blocks'] ) );
$GLOBALS['t']['doing']['init'] = true;
LinksPart::boot();
do_action( 'init' );
$block = $GLOBALS['t']['blocks']['uxstudio/related'] ?? array();
check( 'registered and rendered by PHP', is_callable( $block['render_callback'] ?? null ) );
check( 'no default heading attribute', ! array_key_exists( 'default', $block['attributes']['title'] ) );

$t = &$GLOBALS['t'];
foreach ( array( 1, 2, 3, 4 ) as $id ) {
	$t['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_title' => "Post <{$id}>" ) );
}
$t['posts'][4]->post_status    = 'private';
$t['current']                  = $t['posts'][1];
$t['meta']['post'][1][ Related::META ] = array( 4, 2, 3 );

is_same( 'same markup as the shortcode', Related::shortcode(), RelatedBlock::render( array() ) );
$html = RelatedBlock::render( array( 'count' => 1, 'title' => 'More <b>', 'other' => 'x' ) );
check( 'count, heading, escaping, private left out', 1 === substr_count( $html, '<li>' ) && str_contains( $html, '<h2>More &lt;b&gt;</h2>' ) && str_contains( $html, 'Post &lt;2&gt;' ) && ! str_contains( $html, 'example.test/4/' ), $html );
check( 'empty heading leaves it out', ! str_contains( RelatedBlock::render( array( 'title' => '' ) ), '<h2>' ) );
$t['current'] = $t['posts'][2];
is_same( 'nothing to show, nothing printed', '', RelatedBlock::render( array() ) );
done();
