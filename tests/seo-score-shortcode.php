<?php
/**
 * [uxstudio_seo_score]. Needs no WordPress: php tests/seo-score-shortcode.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';
if ( ! function_exists( 'shortcode_atts' ) ) { function shortcode_atts( $d, $a, $t = '' ) { return array_intersect_key( $a, $d ) + $d; } }
function wp_register_style( ...$a ) {}
function wp_add_inline_style( ...$a ) {}
function wp_enqueue_style( $h ) { $GLOBALS['styles'][] = $h; }

use UxStudio\Seo\Editor\ScoreShortcode;

seed();
$GLOBALS['styles'] = array();
is_same( 'no score, nothing', '', ScoreShortcode::render( array( 'id' => 10 ) ) );
is_same( 'and no style', array(), $GLOBALS['styles'] );
update_post_meta( 10, '_uxstudio_ai_seo_score', '83' );
$html = ScoreShortcode::render( array( 'id' => 10, 'label' => '<b>x</b>' ) );
check( 'score with escaped label', str_contains( $html, '83 / 100' ) && str_contains( $html, 'uxs-score--good' ) && str_contains( $html, '&lt;b&gt;' ) );
is_same( 'style only where used', array( 'uxstudio-seo-score' ), $GLOBALS['styles'] );
$GLOBALS['t']['posts'][10]->post_password = 'x';
is_same( 'protected content', '', ScoreShortcode::render( array( 'id' => 10 ) ) );
done();
