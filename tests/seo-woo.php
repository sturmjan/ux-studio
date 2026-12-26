<?php
/**
 * WooCommerce part: product data, schema merge, indexing, addresses, shop page.
 * Needs no WordPress: php tests/seo-woo.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-schema-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Woo\Permalinks;
use UxStudio\Seo\Woo\ProductData;
use UxStudio\Seo\Woo\ProductOutput;
use UxStudio\Seo\Woo\WooPart;

// Without WooCommerce only the settings exist.
WooPart::boot();
check( 'no WooCommerce: settings registered', ! empty( $GLOBALS['t']['hooks']['uxstudio_seo_settings_schema'] ) );
check( 'no WooCommerce: nothing else hooked', empty( $GLOBALS['t']['hooks']['uxstudio_seo_robots'] ) && empty( $GLOBALS['t']['hooks']['request'] ) && empty( $GLOBALS['t']['hooks']['uxstudio_seo_schema_graph'] ) );

eval( 'function wc_get_product( $id ) { return $GLOBALS["t"]["products"][ (int) $id ] ?? null; }
function wc_get_page_id( $p ) { return array( "shop" => 20, "cart" => 21, "checkout" => 22, "myaccount" => 23 )[ $p ] ?? -1; }
function wc_get_price_to_display( $p ) { return $p->get_price(); }
function get_woocommerce_currency() { return "CZK"; }
function wc_get_price_decimals() { return 2; }' );

function delete_option( $n ) { unset( $GLOBALS['t']['options'][ $n ] ); return true; }
function get_comments( $a ) { return $GLOBALS['t']['comments'] ?? array(); }
function get_comment_meta( $id, $k, $s = false ) { return 5; }
function get_term_by( $by, $slug, $tax ) { return $GLOBALS['t']['by_slug'][ $tax ][ $slug ] ?? false; }
function get_page_by_path( $path ) { return $GLOBALS['t']['pages_by_path'][ $path ] ?? null; }
function is_preview() { return false; }

final class T_Date { public function date( $f ) { return '2026-12-31'; } }
final class T_Product {
	public function __construct( public array $d = array() ) {}
	public function __call( $n, $a ) {
		$defaults = array( 'get_status' => 'publish', 'get_children' => array(), 'get_gallery_image_ids' => array(), 'get_attributes' => array(), 'get_attribute' => '', 'is_on_sale' => false, 'get_review_count' => 0, 'get_average_rating' => 0, 'get_stock_status' => 'instock' );
		return array_key_exists( $n, $this->d ) ? $this->d[ $n ] : ( $defaults[ $n ] ?? '' );
	}
	public function is_type( $t ) { return ( $this->d['type'] ?? 'simple' ) === $t; }
	public function get_variation_price( $which, $display = false ) { return 'min' === $which ? '100' : '200'; }
}

// Simple product.
$t = &$GLOBALS['t'];
$simple = new T_Product( array( 'get_id' => 30, 'get_name' => 'Chair', 'get_sku' => 'CH-1', 'get_price' => '999.5', 'get_short_description' => '<p>A <b>nice</b> chair.</p>', 'get_image_id' => 101, 'get_review_count' => 2, 'get_average_rating' => 4.5 ) );
$t['meta']['post'][30]['_uxstudio_seo_gtin'] = '859 1234-567890';
$t['meta']['post'][30]['_uxstudio_seo_mpn']  = 'M-7';
$t['comments'] = array( (object) array( 'comment_ID' => 1, 'comment_author' => 'Eva', 'comment_date_gmt' => '2026-05-01 10:00:00', 'comment_content' => 'Good' ) );
$data = ProductData::build( $simple );
$node = $data['node'];
is_same( 'name and description', array( 'Chair', 'A nice chair.' ), array( $node['name'], $node['description'] ) );
is_same( 'gtin cleaned, mpn kept', array( '8591234567890', 'M-7' ), array( $node['gtin'], $node['mpn'] ) );
is_same( 'offer', array( '999.50', 'CZK', 'https://schema.org/InStock' ), array( $node['offers']['price'], $node['offers']['priceCurrency'], $node['offers']['availability'] ) );
check( 'price valid until the end of next year', str_ends_with( $node['offers']['priceValidUntil'], '-12-31' ) );
is_same( 'rating only from real reviews', array( 2, 4.5, 1 ), array( $node['aggregateRating']['reviewCount'], $node['aggregateRating']['ratingValue'], count( $node['review'] ) ) );
is_same( 'og data', array( '999.50', 'CZK', 'in stock', 'CH-1' ), array( $data['og']['price'], $data['og']['currency'], $data['og']['availability'], $data['og']['sku'] ) );
check( 'live build reads no reviews', empty( ProductData::build( $simple, true )['node']['review'] ) );
$sale = new T_Product( array( 'get_id' => 31, 'get_name' => 'S', 'get_price' => '5', 'is_on_sale' => true, 'get_date_on_sale_to' => new T_Date(), 'get_stock_status' => 'onbackorder' ) );
$offer = ProductData::build( $sale )['node']['offers'];
is_same( 'sale end and backorder', array( '2026-12-31', 'https://schema.org/BackOrder' ), array( $offer['priceValidUntil'], $offer['availability'] ) );
$bad = new T_Product( array( 'get_id' => 32, 'get_name' => 'B' ) );
$t['meta']['post'][32]['_uxstudio_seo_gtin'] = 'abc';
$n32 = ProductData::build( $bad )['node'];
check( 'invalid gtin and missing price are left out', ! isset( $n32['gtin'] ) && ! isset( $n32['offers'] ) && ! isset( $n32['aggregateRating'] ) );

// Variable product.
$t['products'][41] = new T_Product( array( 'get_id' => 41, 'get_sku' => 'V-S', 'get_price' => '100', 'get_attributes' => array( 'pa_velikost' => 's', 'pa_barva' => 'red' ) ) );
$t['products'][42] = new T_Product( array( 'get_id' => 42, 'get_price' => '' ) );
$variable = new T_Product( array( 'type' => 'variable', 'get_id' => 40, 'get_name' => 'Shirt', 'get_sku' => 'V', 'get_children' => array( 41, 42 ) ) );
$v = ProductData::build( $variable )['node'];
is_same( 'product group', array( 'ProductGroup', 'V', 1 ), array( $v['@type'], $v['productGroupID'], count( $v['hasVariant'] ) ) );
is_same( 'varies by', array( 'https://schema.org/color', 'https://schema.org/size' ), $v['variesBy'] );
$live = ProductData::build( $variable, true )['node'];
is_same( 'without variants an aggregate offer', array( 'AggregateOffer', '100.00', '200.00' ), array( $live['offers']['@type'], $live['offers']['lowPrice'], $live['offers']['highPrice'] ) );

// Schema graph.
add_filter( 'uxstudio_seo_schema_active', '__return_true' );
Config::update( 'general', array( 'enabled' => true ) );
$post = new WP_Post( array( 'ID' => 30, 'post_type' => 'product', 'post_title' => 'Chair', 'post_name' => 'chair' ) );
$t['posts'][30] = $post;
$t['meta']['post'][30][ ProductData::KEY ] = $data;
$context = new Context( 'post', 30, 'product', 1, $post );
$graph = ProductOutput::graph( array( array( '@type' => 'WebPage', '@id' => 'https://example.test/30/#webpage' ), array( '@type' => 'Product', '@id' => 'https://example.test/30/#schema-default', 'name' => 'x' ) ), $context );
$products = of_type( $graph, 'Product' );
is_same( 'one product node', 1, count( $products ) );
is_same( 'offer points to the page', 'https://example.test/30/', $products[0]['offers']['url'] );
check( 'seller and main entity', isset( $products[0]['offers']['seller']['@id'] ) && 'https://example.test/30/#webpage' === $products[0]['mainEntityOfPage']['@id'] );
$graph = ProductOutput::graph( array( array( '@type' => 'Product', '@id' => 'u#schema-o1', 'name' => 'My own name' ) ), $context );
is_same( 'own schema wins and is not doubled', array( 1, 'My own name', 'CH-1' ), array( count( $graph ), $graph[0]['name'], $graph[0]['sku'] ) );
is_same( 'WooCommerce output replaced', array(), ProductOutput::silence( array( '@type' => 'Product' ) ) );
$before = $t['queries'];
ProductOutput::graph( array(), $context );
is_same( 'a cached product costs nothing', $before, $t['queries'] );

// Indexing.
$robots = static fn ( $c ) => WooPart::robots( array( 'index' => true ), $c )['index'];
check( 'visible product stays', $robots( $context ) );
$t['post_terms'][30]['product_visibility'] = array( new WP_Term( array( 'slug' => 'exclude-from-catalog' ) ), new WP_Term( array( 'slug' => 'exclude-from-search' ) ) );
check( 'hidden product is noindex', ! $robots( $context ) );
$t['post_terms'][30]['product_visibility'] = array();
foreach ( array( 21, 22, 23 ) as $id ) {
	check( 'shop page ' . $id . ' noindex', ! $robots( new Context( 'post', $id, 'page', 1, new WP_Post( array( 'ID' => $id, 'post_type' => 'page' ) ) ) ) );
}
check( 'filtered request', WooPart::is_variant_request( array( 'filter_color' => 'red' ) ) && WooPart::is_variant_request( array( 'add-to-cart' => '1' ) ) && ! WooPart::is_variant_request( array( 'utm_source' => 'x' ) ) );
$_GET = array( 'orderby' => 'price' );
check( 'the index is not affected by the address', $robots( $context ) );
$t['doing']['wp_head'] = true;
check( 'sorted page is noindex', ! $robots( $context ) );
$t['doing'] = array();
$_GET = array();

// The shop page has its own SEO data.
$t['posts'][20] = new WP_Post( array( 'ID' => 20, 'post_type' => 'page', 'post_title' => 'Our shop' ) );
$t['meta']['post'][20]['_uxstudio_seo'] = array( 'title' => 'Buy furniture', 'description' => 'All of it' );
add_filter( 'uxstudio_seo_archive_page', array( WooPart::class, 'archive_page' ), 10, 2 );
$shop = Context::for_archive( 'product' );
is_same( 'shop archive uses the page', array( 'archive', 20, 'post' ), array( $shop->kind, $shop->id, $shop->meta_type() ) );
$resolver = new Resolver( $shop );
is_same( 'title and description of the page', array( 'Buy furniture', 'All of it' ), array( $resolver->title(), $resolver->description() ) );
unset( $t['meta']['post'][20]['_uxstudio_seo'] );
check( 'template title uses the page name', str_starts_with( ( new Resolver( Context::for_archive( 'product' ) ) )->title(), 'Our shop' ) );
is_same( 'other archives untouched', '', Context::for_archive( 'book' )->meta_type() );

// Addresses.
is_same( 'base and parents removed', 'https://example.test/sofas/', Permalinks::shorten( 'https://example.test/product-category/furniture/sofas/', 'sofas', 'product-category', true, true, array() ) );
is_same( 'base removed', 'https://example.test/furniture/sofas/', Permalinks::shorten( 'https://example.test/product-category/furniture/sofas/', 'sofas', 'product-category', true, false, array() ) );
is_same( 'parents removed', 'https://example.test/product-category/sofas/', Permalinks::shorten( 'https://example.test/product-category/furniture/sofas/', 'sofas', 'product-category', false, true, array() ) );
is_same( 'collision keeps the base', 'https://example.test/product-category/sofas/', Permalinks::shorten( 'https://example.test/product-category/sofas/', 'sofas', 'product-category', true, false, array( 'sofas' => 'page' ) ) );
is_same( 'redirect from the old product address', 'https://example.test/chair/?utm=1', Permalinks::target( '/product/chair/?utm=1', 'https://example.test/chair/' ) );
is_same( 'pagination survives', 'https://example.test/sofas/page/2/', Permalinks::target( '/product-category/sofas/page/2/', 'https://example.test/sofas/' ) );
is_same( 'right address stays', '', Permalinks::target( '/sofas/page/2/', 'https://example.test/sofas/' ) );
$rules = Permalinks::rules_for( array( 'a', 'b/c' ) );
check( 'rules match the paths', (bool) preg_match( '#' . array_keys( $rules )[2] . '#', 'b/c/' ) && ! preg_match( '#' . array_keys( $rules )[2] . '#', 'bb/' ) );

$t['options']['permalink_structure'] = '/%postname%/';
$t['options'][ Permalinks::COLLISIONS ] = array( 'p:taken' => 'page' );
$t['options']['uxstudio_seo_runtime']['woo'] = array( 'remove_product_base' => true );
is_same( 'short product address', 'https://example.test/chair/', Permalinks::product_link( 'https://example.test/product/chair/', $post ) );
is_same( 'colliding product keeps its base', 'x', Permalinks::product_link( 'x', new WP_Post( array( 'post_type' => 'product', 'post_name' => 'taken' ) ) ) );
is_same( 'post request is widened', array( 'post', 'product' ), Permalinks::request( array( 'name' => 'chair' ) )['post_type'] );
$t['pages_by_path']['about'] = new WP_Post();
is_same( 'a page stays a page', array( 'pagename' => 'about' ), Permalinks::request( array( 'pagename' => 'about' ) ) );
is_same( 'unknown page name becomes a product', 'product', Permalinks::request( array( 'pagename' => 'chair' ) )['post_type'] );
is_same( 'deeper paths untouched', array( 'pagename' => 'a/b' ), Permalinks::request( array( 'pagename' => 'a/b' ) ) );

// Gallery images and settings.
$t['meta']['post'][30]['_product_image_gallery'] = '102,103';
is_same( 'gallery in the sitemap', 3, count( WooPart::gallery( array( 'https://example.test/img/101.jpg' ), $post ) ) );
Config::update( 'woo', array( 'remove_category_base' => true, 'brand_taxonomy' => 'maker', 'junk' => 1 ) );
is_same( 'public values only in the runtime', array( 'brand_taxonomy' => 'maker', 'remove_category_base' => true, 'shop_label' => 'Our shop' ), Config::runtime( 'woo' ) );
$t['options']['uxstudio_seo_runtime']['woo']['shop_label'] = 'Our shop';
$trail = WooPart::breadcrumbs( array( array( 'label' => 'Home', 'url' => 'https://example.test/' ), array( 'label' => 'Products', 'url' => 'https://example.test/products/' ) ), $context );
is_same( 'shop step named after the shop page', 'Our shop', $trail[1]['label'] );
is_same( 'brand setting first', 'maker', WooPart::brand_taxonomies( array( 'product_brand' ) )[0] );
done();
