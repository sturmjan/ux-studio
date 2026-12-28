<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Compatibility layer (Seo\Compat): off while the old plugin runs, blocks, shortcodes, template functions, filter
 * bridge, structured data of FAQ / HowTo, old sitemap addresses, block conversion. No WordPress, no database:
 *
 *   php tests/seo-compat.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/helpers/seo-wp.php';
\UxStudio\Autoloader::register();

use UxStudio\Seo\Compat\BlockConverter;
use UxStudio\Seo\Compat\Blocks;
use UxStudio\Seo\Compat\CompatPart;
use UxStudio\Seo\Compat\Filters;
use UxStudio\Seo\Compat\Shortcodes;
use UxStudio\Seo\Compat\SitemapRedirects;
use UxStudio\Seo\Compat\SwitchState;
use UxStudio\Seo\Breadcrumbs\Trail;
use UxStudio\Seo\Compat\Usage;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;

final class WP_Block_Type_Registry {
	public static array $blocks = array();
	public static function get_instance(): self { static $i; return $i ??= new self(); }
	public function is_registered( $name ): bool { return isset( self::$blocks[ $name ] ); }
}
function register_block_type( $name, array $args = array() ) { WP_Block_Type_Registry::$blocks[ $name ] = $args; }
function shortcode_exists( $code ) { return isset( Site::$shortcodes[ $code ] ); }
function add_shortcode( $code, $cb ) { Site::$shortcodes[ $code ] = $cb; }
function get_post_ancestors( $post ) { return array(); }
function get_post_type_object( $type ) { return null; }
function get_post_type_archive_link( $type ) { return false; }
function get_the_terms( $post, $taxonomy ) { return 'category' === $taxonomy ? array( get_term( 1 ), get_term( 2 ) ) : false; }
function get_term_link( $term ) { return 'https://example.test/category/' . $term->term_id . '/'; }
function get_the_ID() { return $GLOBALS['uxs_post'] ?? 0; }
function is_post_publicly_viewable( $id ) { return 'publish' === get_post( $id )->post_status; }
function current_user_can( $cap, $id = 0 ) { return false; }
function post_password_required( $id ) { return '' !== get_post( $id )->post_password; }
function wp_get_attachment_image( $id, $size = '' ) { return '<img data-id="' . (int) $id . '" />'; }
function wp_get_attachment_url( $id ) { return 'https://example.test/up/' . (int) $id . '.jpg'; }

/** Flat blocks are enough for these tests. */
function parse_blocks( string $content ): array {
	$out    = array();
	$offset = 0;
	preg_match_all( '#<!-- wp:([a-z0-9/\-]+)(?: (\{.*?\}))? (/)?-->(?:(.*?)<!-- /wp:\1 -->)?#s', $content, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	$free = static function ( string $html ) use ( &$out ): void {
		if ( '' !== $html ) { $out[] = array( 'blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => $html, 'innerContent' => array( $html ) ); }
	};
	foreach ( $m as $b ) {
		$free( substr( $content, $offset, $b[0][1] - $offset ) );
		$name  = str_contains( $b[1][0], '/' ) ? $b[1][0] : 'core/' . $b[1][0];
		$inner = $b[4][0] ?? '';
		$out[] = array( 'blockName' => $name, 'attrs' => json_decode( $b[2][0] ?? '', true ) ?: array(), 'innerBlocks' => array(), 'innerHTML' => $inner, 'innerContent' => array( $inner ), 'raw' => $b[0][0] );
		$offset = $b[0][1] + strlen( $b[0][0] );
	}
	$free( substr( $content, $offset ) );
	return $out;
}
function serialize_blocks( array $blocks ): string {
	return implode( '', array_map( static fn( $b ) => $b['raw'] ?? implode( '', $b['innerContent'] ), $blocks ) );
}

$block = static fn( string $name, array $attrs, string $inner = '' ) => '<!-- wp:' . $name . ' ' . json_encode( $attrs, JSON_UNESCAPED_SLASHES ) . ' -->' . $inner . '<!-- /wp:' . $name . ' -->';
$faq   = array( 'questions' => array(
	array( 'id' => 'q1', 'title' => 'Why?', 'content' => 'Because<script>alert(1)</script>.', 'visible' => true, 'imageUrl' => 'https://example.test/a.jpg' ),
	array( 'id' => 'q2', 'title' => 'Hidden', 'content' => 'x', 'visible' => false ),
) );
$howto = array( 'hasDuration' => true, 'hours' => '1', 'minutes' => '30', 'description' => 'How', 'steps' => array(
	array( 'id' => 's1', 'title' => 'One', 'content' => 'Do it', 'visible' => true, 'imageID' => 5 ),
) );
$yoast = array( 'questions' => array( array( 'id' => 'y1', 'jsonQuestion' => '<strong>Y?</strong>', 'jsonAnswer' => 'Yes' ) ) );

/* ── Inactive ── */
Site::$queries = 0;
CompatPart::boot();
do_action( 'init' );
/* The admin, AJAX and cron can activate the old plugin again: nothing may be declared there. */
foreach ( array( 'is_admin', 'ajax', 'cron' ) as $where ) {
	$GLOBALS['uxs_where'] = $where;
	do_action( 'template_redirect' );
}
check( 'nothing declared outside a public page', ! function_exists( 'rank_math_get_breadcrumbs' ) && ! function_exists( 'yoast_breadcrumb' ) && ! shortcode_exists( 'rank_math_breadcrumb' ) && ! isset( WP_Block_Type_Registry::$blocks['rank-math/faq-block'] ) );
$GLOBALS['uxs_where'] = '';
do_action( 'template_redirect' );
check( 'blocks of both plugins registered without a scan', isset( WP_Block_Type_Registry::$blocks['rank-math/faq-block'], WP_Block_Type_Registry::$blocks['yoast/faq-block'], WP_Block_Type_Registry::$blocks['yoast-seo/breadcrumbs'] ) );
check( 'shortcodes and template functions', shortcode_exists( 'rank_math_breadcrumb' ) && shortcode_exists( 'wpseo_breadcrumb' ) && function_exists( 'rank_math_the_breadcrumbs' ) && function_exists( 'yoast_breadcrumb' ) );
check( 'registering runs no query', 0 === Site::$queries, (string) Site::$queries );

/* Scan of the site narrows it down. */
Site::$options[ Usage::OPTION ] = array( 'origin' => 'yoast', 'hooks' => array(), 'unsupported' => array() );
check( 'the stored scan decides which plugin is stood in for', array( 'yoast' ) === CompatPart::origins() );
function current_theme_supports( $feature ) { return in_array( $feature, $GLOBALS['uxs_supports'] ?? array(), true ); }
$GLOBALS['uxs_supports'] = array( 'rank-math-breadcrumbs' );
check( 'theme support of the other plugin adds it', CompatPart::theme_breadcrumbs( 'rank-math' ) && ! CompatPart::theme_breadcrumbs( 'yoast' ) && array( 'yoast', 'rank-math' ) === CompatPart::origins(), json_encode( CompatPart::origins() ) );
$GLOBALS['uxs_supports'] = array();
add_filter( 'uxstudio_seo_html_sitemap', array( \UxStudio\Seo\Sitemap\Html::class, 'stand_in' ) );
check( 'an HTML sitemap somebody else made is kept', '<ul></ul>' === apply_filters( 'uxstudio_seo_html_sitemap', '<ul></ul>' ) );

/* A block somebody else registered is left alone. */
WP_Block_Type_Registry::$blocks = array( 'rank-math/faq-block' => array( 'mine' => true ) );
Blocks::register( array( 'rank-math' ) );
check( 'foreign registration kept', array( 'mine' => true ) === WP_Block_Type_Registry::$blocks['rank-math/faq-block'] );

/* ── Render ── */
$html = Blocks::faq( $faq );
check( 'FAQ: visible questions, image, script removed', str_contains( $html, 'Why?' ) && str_contains( $html, 'a.jpg' ) && ! str_contains( $html, 'Hidden' ) && ! str_contains( $html, '<script' ) && str_contains( $html, 'id="rank-math-faq"' ), $html );
check( 'FAQ: a wrong heading tag is replaced', str_contains( Blocks::faq( $faq + array( 'titleWrapper' => 'script' ) ), '<h3 ' ) );
$html = Blocks::howto( $howto );
check( 'HowTo: steps, attachment image, time', str_contains( $html, 'Do it' ) && str_contains( $html, 'data-id="5"' ) && str_contains( $html, '1 h 30 min' ), $html );
check( 'empty blocks print nothing', '' === Blocks::faq( array() ) && '' === Blocks::howto( array() ) );

/* ── Structured data ── */
$content = 'Intro ' . $block( 'rank-math/faq-block', $faq ) . $block( 'rank-math/howto-block', $howto ) . $block( 'yoast/faq-block', $yoast, '<div>y</div>' );
$nodes   = Blocks::nodes( parse_blocks( $content ) );
$types   = array_column( $nodes, '@type' );
check( 'one FAQPage with both sources, one HowTo', array( 'FAQPage', 'HowTo' ) === $types && array( 'Why?', 'Y?' ) === array_column( $nodes[0]['mainEntity'], 'name' ) && 'PT1H30M' === $nodes[1]['totalTime'], json_encode( $nodes ) );
$post    = new WP_Post( array( 'ID' => 7, 'post_content' => $content, 'post_title' => 'Seven' ) );
$context = new Context( 'post', 7, 'post', 1, $post );
check( 'graph gets the nodes', 3 === count( Blocks::schema_graph( array( array( '@type' => 'WebPage' ) ), $context ) ) );
$merged = Blocks::schema_graph( array( array( '@type' => 'FAQPage', 'mainEntity' => array( array( 'name' => 'Own' ) ) ) ), $context );
check( 'questions join an existing FAQPage', 1 === count( array_keys( array_column( $merged, '@type' ), 'FAQPage', true ) ) && 3 === count( $merged[0]['mainEntity'] ), json_encode( $merged ) );
$post->post_password = 'secret';
check( 'protected content stays out of the graph', 1 === count( Blocks::schema_graph( array( array( '@type' => 'WebPage' ) ), $context ) ) );
$post->post_password = '';

/* ── Shortcodes ── */
Site::$posts[7] = $post;
Site::$meta['post'][7]['_uxstudio_seo'] = array( 'schema' => array( array( 'id' => 's-1', 'type' => 'Recipe', 'data' => array( '@type' => 'Recipe', 'name' => 'Cake', 'headline' => '%title%' ) ) ) );
$out = Shortcodes::rich_snippet( array( 'post_id' => 7 ) );
check( 'rich snippet lists stored values, no variables', str_contains( $out, 'Cake' ) && ! str_contains( $out, '%title%' ), $out );
$post->post_password = 'secret';
check( 'rich snippet of a protected post is empty', '' === Shortcodes::rich_snippet( array( 'post_id' => 7 ) ) );
$post->post_password = '';
$post->post_status   = 'private';
check( 'rich snippet of a private post is empty for a visitor', '' === Shortcodes::rich_snippet( array( 'post_id' => 7 ) ) );
$post->post_status = 'publish';
Site::$options['uxstudio_seo'] = array( 'entity' => array( 'name' => 'A <b>', 'phone' => '123' ) );
check( 'contact data is escaped', str_contains( Shortcodes::contact(), 'A &lt;b&gt;' ) && str_contains( Shortcodes::contact(), '123' ) );

/* ── Breadcrumbs ── */
Site::$terms[1] = new WP_Term( array( 'term_id' => 1, 'name' => 'Main' ) );
Site::$terms[2] = new WP_Term( array( 'term_id' => 2, 'name' => 'Other' ) );
Site::$meta['post'][7]['_uxstudio_seo'] = array( 'primary' => array( 'category' => 2 ) );
$labels = array_column( Trail::for( $context ), 'label' );
check( 'trail uses the primary category', array( 'Home', 'Other', 'Seven' ) === $labels, json_encode( $labels ) );

/* ── Filter bridge ── */
Site::$hooks = array();
add_filter( 'rank_math/frontend/title', static fn( $t ) => $t . ' | bridged' );
add_filter( 'wpseo_robots', static fn( $r ) => 'noindex, follow' );
add_filter( 'wpseo_metadesc', static function () { throw new TypeError( 'expects a presentation' ); } );
add_filter( 'wpseo_opengraph_title', static fn( $t ) => 'OG ' . $t );
Filters::bridge();
check( 'value filter', 'T | bridged' === apply_filters( 'uxstudio_seo_title', 'T', $context ) );
$r = apply_filters( 'uxstudio_seo_robots', array( 'index' => true, 'follow' => true ), $context );
check( 'robots string filter', false === $r['index'] && true === $r['follow'], json_encode( $r ) );
check( 'a failing old callback keeps our value', 'D' === apply_filters( 'uxstudio_seo_description', 'D', $context ) );
check( 'open graph key filter', 'OG x' === apply_filters( 'uxstudio_seo_og', array( 'title' => 'x' ), $context )['title'] );
check( 'no bridge without an old callback', empty( Site::$hooks['uxstudio_seo_canonical'] ) );

/* ── Old sitemap addresses ── */
foreach ( array( '/sitemap_index.xml', '/post-sitemap.xml', '/product-sitemap2.xml', '/main-sitemap.xsl', '/news-sitemap.xml', '/locations.kml' ) as $path ) {
	check( "old address $path", SitemapRedirects::is_old( $path ) );
}
foreach ( array( '/wp-sitemap.xml', '/wp-sitemap-posts-post-1.xml', '/about/', '/feed.xml', '/a/post-sitemap.xml.php' ) as $path ) {
	check( "left alone $path", ! SitemapRedirects::is_old( $path ) );
}

/* ── Block conversion ── */
$res = BlockConverter::convert_content( $content );
check( 'three blocks converted, structured data kept', 3 === $res['converted'] && ! str_contains( $res['content'], 'rank-math/' ) && ! str_contains( $res['content'], 'yoast/' ) && str_contains( $res['content'], 'wp:details' ) && str_contains( $res['content'], '<h3 class="wp-block-heading">One</h3>' ) && ! str_contains( $res['content'], '<script' ) && 3 === count( $res['schema'] ), $res['content'] );
check( 'content without such blocks is unchanged', 'x' === BlockConverter::convert_content( 'x' )['content'] );
function wp_revisions_enabled( $post ) { return 41 !== (int) $post->ID; }
foreach ( array( 40, 41 ) as $id ) { Site::$posts[ $id ] = new WP_Post( array( 'ID' => $id, 'post_content' => $content ) ); }
$counted = BlockConverter::convert_post( 40, true );
check( 'counting reports the blocks and writes nothing', 3 === $counted['converted'] && $content === Site::$posts[40]->post_content, json_encode( $counted ) );
check( 'counting already says what cannot be converted', BlockConverter::convert_post( 41, true ) instanceof WP_Error );
if ( ! class_exists( 'WP_REST_Request', false ) ) { class WP_REST_Request { public function get_param( $key ) { return null; } } }
if ( ! function_exists( 'rest_sanitize_boolean' ) ) { function rest_sanitize_boolean( $value ) { return (bool) $value; } }
if ( ! function_exists( 'rest_ensure_response' ) ) { function rest_ensure_response( $value ) { return $value; } }
$batch = BlockConverter::rest_batch( new WP_REST_Request() );
check( 'the answer has the envelope the screens expect', isset( $batch['data']['items'], $batch['data']['cursor'], $batch['data']['done'] ), json_encode( $batch ) );
unset( Site::$posts[40], Site::$posts[41] );

/* ── Switch state ── */
Site::$options = array( 'uxstudio_seo_deferred' => array( 'nothing_yet' => array( 'a' => 1 ) ) );
SwitchState::enable( array( 'meta' => true, 'sitemap' => false ) );
check( 'enable switches the output and the parts', Config::enabled() && false === ( Site::$options['uxstudio_seo']['parts']['sitemap'] ?? null ), json_encode( Site::$options['uxstudio_seo'] ?? null ) );
check( 'unknown sections keep waiting', isset( Site::$options['uxstudio_seo_deferred']['nothing_yet'] ) );
SwitchState::disable();
check( 'disable restores the previous state', ! Config::enabled() && ! isset( Site::$options['uxstudio_seo']['parts'] ), json_encode( Site::$options['uxstudio_seo'] ?? null ) );

/* wpml-config */
$xml = simplexml_load_file( UXSTUDIO_PATH . 'wpml-config.xml' );
check( 'wpml-config.xml is valid and names the meta key', $xml && '_uxstudio_seo' === (string) $xml->{'custom-fields'}->{'custom-field'} );
$texts = array();
foreach ( $xml->xpath( 'admin-texts/key[@name="uxstudio_seo_runtime"]/key[@name="titles"]/key' ) as $key ) {
	$texts[] = (string) $key['name'];
}
check( 'every group of templates can be translated', array( 'home', 'search', 'error404', 'author', 'date', 'pt', 'archive', 'tax' ) === $texts );

/* Nothing while the old plugin runs (its constant cannot be taken back, so this goes last). */
Site::$hooks = Site::$shortcodes = array();
define( 'WPSEO_VERSION', '27.0' );
CompatPart::boot();
check( 'old plugin active: nothing is hooked', array() === Site::$hooks && array() === Site::$shortcodes );

finish();
