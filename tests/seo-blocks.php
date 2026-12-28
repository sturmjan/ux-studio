<?php
/**
 * FAQ, How-to, TOC and Schema blocks, the schema shortcode and their graph nodes.
 * Needs no WordPress: php tests/seo-blocks.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-schema-stubs.php';

use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Schema\Blocks;
use UxStudio\Seo\Schema\Graph;

seed();
Blocks::register();
is_same( 'four blocks', array( 'uxstudio/faq', 'uxstudio/howto', 'uxstudio/toc', 'uxstudio/schema' ), array_keys( $GLOBALS['t']['blocks'] ) );
check( 'server rendered', is_callable( $GLOBALS['t']['blocks']['uxstudio/faq']['render_callback'] ) );
check( 'CSS up to 1 KB', strlen( Blocks::CSS ) <= 1024, strlen( Blocks::CSS ) );
check( 'no CSS before a block renders', array() === $GLOBALS['t']['styles'] );
is_same( 'empty block keeps saved markup', '<p>saved</p>', Blocks::render_faq( array(), '<p>saved</p>' ) );
check( 'still no CSS', array() === $GLOBALS['t']['styles'] );

$evil = '</script><script>alert(1)</script>';
$faq  = array( 'items' => array(
	array( 'question' => 'Why? ' . $evil, 'answer' => '<p>Because <a href="javascript:alert(1)" onclick="x()">so</a></p>' . $evil, 'imageUrl' => 'javascript:alert(2)' ),
	array( 'question' => 'No answer', 'answer' => '' ),
) );
$html = Blocks::render_faq( $faq );
check( 'faq markup', str_contains( $html, 'uxs-faq__question' ) && 1 === substr_count( $html, 'uxs-faq__item' ), $html );
check( 'faq escaped', ! str_contains( $html, '<script' ) && ! str_contains( $html, 'onclick' ) && ! str_contains( $html, 'javascript:' ), $html );
check( 'CSS queued', $GLOBALS['t']['styles'][ Blocks::STYLE ]['queued'] );

$howto = array( 'name' => 'Build it', 'totalTime' => 'PT1H', 'steps' => array( array( 'title' => '<i>One</i>', 'text' => 'Cut' . $evil, 'imageUrl' => 'https://example.test/a.jpg' ) ) );
$html  = Blocks::render_howto( $howto );
check( 'howto', str_contains( $html, '<ol><li class="uxs-howto__step"><strong>One</strong>' ) && str_contains( $html, 'src="https://example.test/a.jpg"' ) && ! str_contains( $html, '<script' ), $html );

// TOC.
$content = '<!-- wp:uxstudio/toc {"maxLevel":3} --><!-- /wp:uxstudio/toc --><h2>Příprava</h2><h3>Nářadí</h3><h4>Deep</h4><h2 id="own">Own</h2><h2>Příprava</h2>';
$GLOBALS['t']['posts'][30] = new WP_Post( array( 'ID' => 30, 'post_title' => 'Guide', 'post_content' => $content ) );
$GLOBALS['t']['current']   = $GLOBALS['t']['posts'][30];
$toc = Blocks::render_toc( array( 'maxLevel' => 3, 'title' => 'Obsah <x>' ) );
check( 'toc links', str_contains( $toc, 'href="#priprava"' ) && str_contains( $toc, 'href="#naradi"' ) && str_contains( $toc, 'href="#own"' ) && str_contains( $toc, 'href="#priprava-2"' ) && ! str_contains( $toc, 'Deep' ), $toc );
$anchored = Blocks::add_anchors( $content );
check( 'anchors match', str_contains( $anchored, '<h2 id="priprava">' ) && str_contains( $anchored, '<h2 id="priprava-2">' ) && str_contains( $anchored, '<h3 id="naradi">' ), $anchored );
is_same( 'own id kept', 1, substr_count( $anchored, 'id="own"' ) );
$GLOBALS['t']['current'] = $GLOBALS['t']['posts'][10];
is_same( 'no anchors without a toc', '<h2>X</h2>', Blocks::add_anchors( '<h2>X</h2>' ) );

// Blocks feed the graph.
$attrs = static fn ( array $a ): string => json_encode( $a, JSON_HEX_TAG | JSON_HEX_AMP );
$GLOBALS['t']['posts'][31] = new WP_Post( array( 'ID' => 31, 'post_title' => 'Blocks', 'post_author' => 3, 'post_content' =>
	'<!-- wp:uxstudio/faq ' . $attrs( $faq ) . ' --><!-- wp:uxstudio/faq ' . $attrs( array( 'items' => array( array( 'question' => 'Second?', 'answer' => 'Yes' ) ) ) ) . ' -->'
	. '<!-- wp:uxstudio/howto ' . $attrs( $howto ) . ' --><!-- wp:uxstudio/schema ' . $attrs( array( 'schemaType' => 'Book', 'data' => array( 'name' => 'My %title%', 'author' => 'A' ) ) ) . ' -->' ) );
$nodes = Graph::build( Context::for_post( 31 ) );
$faqs  = of_type( $nodes, 'FAQPage' );
is_same( 'one FAQPage', 1, count( $faqs ) );
is_same( 'all questions', 2, count( $faqs[0]['mainEntity'] ) );
is_same( 'answer node', 'Answer', $faqs[0]['mainEntity'][0]['acceptedAnswer']['@type'] );
is_same( 'how-to step', 'HowToStep', of_type( $nodes, 'HowTo' )[0]['step'][0]['@type'] ?? null );
is_same( 'block text is not a template', 'My %title%', of_type( $nodes, 'Book' )[0]['name'] ?? null );
$json = Graph::json( $nodes );
check( 'no breakout', ! str_contains( $json, '</script' ) && ! str_contains( $json, '<script' ) );

// Schema block and shortcode, visible output.
Meta::update( 'post', 10, array( 'schema' => array( array( 'id' => 'rec', 'type' => 'Recipe', 'data' => array( 'name' => 'Soup' . $evil, 'ingredients' => "water\nsalt", 'instructions' => array( array( 'text' => 'Boil' ) ) ) ) ) ) );
$out = Blocks::shortcode( array( 'id' => 'rec' ) );
check( 'shortcode output', str_contains( $out, '<h3>Soup' ) && str_contains( $out, '<li>water</li>' ) && str_contains( $out, 'Boil' ) && ! str_contains( $out, '<script' ), $out );
is_same( 'block by reference', $out, Blocks::render_schema( array( 'schemaId' => 'rec' ) ) );
is_same( 'unknown id', '', Blocks::shortcode( array( 'id' => 'nope' ) ) );
$GLOBALS['t']['posts'][10]->post_status = 'draft';
is_same( 'another draft is not shown', '', Blocks::shortcode( array( 'id' => 'rec', 'post_id' => 10 ) ) );
$custom = Blocks::render_schema( array( 'schemaType' => 'Vehicle', 'data' => array( 'fuel' => '<img src=x onerror=1>' ) ) );
check( 'custom type escaped', str_contains( $custom, '&lt;img' ) && ! str_contains( $custom, '<img' ), $custom );

done();
