<?php
/**
 * What the structured data tests need on top of seo-stubs.php. Not a test.
 *
 * @package UxStudio
 */

// phpcs:disable
if ( PHP_SAPI !== 'cli' ) { exit; }

// Stricter than the shared stand-in: the block tests feed hostile markup through it.
function wp_kses_post( $s ) { return wp_kses( $s, array_flip( array( 'p', 'br', 'a', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'h3', 'h4', 'span', 'img' ) ) ); }

require __DIR__ . '/seo-stubs.php';

define( 'UXSTUDIO_URL', 'https://example.test/wp-content/plugins/ux-studio/' );
define( 'UXSTUDIO_VERSION', '0' );

$GLOBALS['t']['shortcodes'] = array();
$GLOBALS['t']['blocks']     = array();
$GLOBALS['t']['styles']     = array();
$GLOBALS['t']['updated']    = array();

function sanitize_title( $s ) { $s = strtr( mb_strtolower( $s ), array( 'č' => 'c', 'ř' => 'r', 'ž' => 'z', 'š' => 's', 'á' => 'a', 'í' => 'i', 'é' => 'e', 'ě' => 'e', 'ů' => 'u', 'ú' => 'u', 'ý' => 'y' ) ); return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $s ), '-' ); }
function parse_blocks( $content ) {
	preg_match_all( '#<!-- wp:([a-z-]+/[a-z-]+) (?:(\{.*?\}) )?/?-->#s', (string) $content, $m, PREG_SET_ORDER );
	return array_map( static fn ( $b ) => array( 'blockName' => $b[1], 'attrs' => json_decode( $b[2] ?? '{}', true ) ?: array(), 'innerBlocks' => array() ), $m );
}
function has_block( $name, $post ) { return str_contains( (string) $post->post_content, '<!-- wp:' . $name . ' ' ); }
function shortcode_atts( $pairs, $atts, $tag = '' ) { return array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) ); }
function register_block_type( $name, $args ) { $GLOBALS['t']['blocks'][ $name ] = $args; }
function wp_style_is( $h, $list ) { return isset( $GLOBALS['t']['styles'][ $h ] ); }
function wp_register_style( $h, $src, $deps = array(), $v = false ) { $GLOBALS['t']['styles'][ $h ] = array( 'css' => '', 'queued' => false ); }
function wp_add_inline_style( $h, $css ) { $GLOBALS['t']['styles'][ $h ]['css'] .= $css; }
function wp_enqueue_style( $h ) { $GLOBALS['t']['styles'][ $h ]['queued'] = true; }
function wp_register_script( ...$a ) {}
function wp_set_script_translations( ...$a ) {}
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function antispambot( $e ) { return $e; }
function is_post_publicly_viewable( $p ) { return 'publish' === $p->post_status; }
function post_password_required( $p ) { return '' !== (string) $p->post_password; }
function is_object_in_taxonomy( $type, $tax ) { return in_array( $tax, array( 'category', 'post_tag' ), true ) && 'post' === $type; }
function get_post_status( $id ) { return get_post( (int) $id )->post_status ?? false; }
function wp_update_post( $data ) { $GLOBALS['t']['updated'][] = $data; return $data['ID']; }
function wp_schedule_event( $at, $recurrence, $hook ) { $GLOBALS['t']['cron'][ $hook ] = $at; return true; }
function wp_get_nav_menu_items( $menu ) { return array( (object) array( 'title' => 'Shop', 'url' => 'https://example.test/shop/', 'menu_item_parent' => 0 ) ); }

/** The nodes of a graph by type. */
function of_type( array $nodes, string $type ): array {
	return array_values( array_filter( $nodes, static fn ( $n ) => $type === $n['@type'] ) );
}
