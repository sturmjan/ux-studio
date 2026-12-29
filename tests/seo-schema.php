<?php
/**
 * Type registry, node builder, validation and the @graph.
 * Needs no WordPress: php tests/seo-schema.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-schema-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Local\LocalPart;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Schema\Builder;
use UxStudio\Seo\Schema\Graph;
use UxStudio\Seo\Schema\Registry;
use UxStudio\Seo\Schema\SchemaPart;

seed();
SchemaPart::boot();
LocalPart::boot();
// The tests below describe a site that publishes its authors; the default (off) is checked at the end.
Config::update( 'titles', array( 'show_author' => true ) );

foreach ( array( 'Article', 'BlogPosting', 'NewsArticle', 'Product', 'Recipe', 'Event', 'Course', 'Book', 'JobPosting', 'MusicGroup', 'MusicAlbum', 'VideoObject', 'Person', 'Service', 'SoftwareApplication', 'Restaurant', 'Review', 'FAQPage', 'HowTo', 'Dataset', 'ClaimReview', 'Movie', 'PodcastEpisode', 'ProfilePage', 'LocalBusiness', 'Store' ) as $type ) {
	check( "registry has {$type}", null !== Registry::get( $type ) );
}
$levels = true;
foreach ( Registry::all() as $type ) {
	foreach ( $type['fields'] as $field ) {
		$levels = $levels && in_array( $field['level'], array( 'required', 'recommended', 'optional' ), true ) && '' !== $field['label'];
	}
}
check( 'every field has a level and a label', $levels );

// Builder.
$c    = Context::for_post( 10 );
$node = Builder::node( 'Product', array( 'price' => '1 290,50', 'priceCurrency' => 'CZK', 'pros' => "light\ncheap" ), $c );
is_same( 'default name', 'Hello world', $node['name'] );
is_same( 'price as number', 1290.5, $node['offers']['price'] );
is_same( 'offer type', 'Offer', $node['offers']['@type'] );
is_same( 'pros', 'cheap', $node['review']['positiveNotes']['itemListElement'][1]['name'] );
is_same( 'review author', 'Jane Doe', $node['review']['author']['name'] );
check( 'no empty rating', ! isset( $node['aggregateRating'] ) );
$bare = Builder::node( 'Product', array(), $c );
check( 'defaults alone make no offer or review', ! isset( $bare['offers'] ) && ! isset( $bare['review'] ) );

$v = Builder::validate( 'Product', array(), $c );
check( 'product needs offer or rating', in_array( 'price', array_column( $v['errors'], 'field' ), true ) );
check( 'product warns about brand', in_array( 'brand', array_column( $v['warnings'], 'field' ), true ) );
$v = Builder::validate( 'Event', array( 'startDate' => 'tomorrow', 'locationName' => 'Hall' ), $c );
check( 'bad date is an error', in_array( 'startDate', array_column( $v['errors'], 'field' ), true ), $v );
$v = Builder::validate( 'FAQPage', array( 'questions' => array( array( 'name' => 'Why?' ) ) ), $c );
check( 'item sub-field required', in_array( 'questions.0.answer', array_column( $v['errors'], 'field' ), true ), $v );
is_same( 'valid article', array(), Builder::validate( 'Article', array(), $c )['errors'] );
is_same( 'duration', 'PT20M', Builder::node( 'Recipe', array( 'prepTime' => 'PT20M' ), $c )['prepTime'] );
check( 'bad duration dropped', ! isset( Builder::node( 'Recipe', array( 'prepTime' => '20 minutes' ), $c )['prepTime'] ) );
check( 'javascript url dropped', ! isset( Builder::node( 'VideoObject', array( 'contentUrl' => 'javascript:alert(1)' ), $c )['contentUrl'] ) );

$custom = Builder::node( 'Vehicle', array( 'name' => '%title%', 'fuel' => 'diesel', '@id' => 'x', 'engine' => array( '@type' => 'EngineSpecification', 'power' => '90' ) ), $c );
is_same( 'custom type', 'Vehicle', $custom['@type'] );
is_same( 'custom variable', 'Hello world', $custom['name'] );
is_same( 'custom nested', 'EngineSpecification', $custom['engine']['@type'] );
check( 'custom cannot set @id', ! isset( $custom['@id'] ) );
is_same( 'extra property', 'blue', Builder::node( 'Book', array( 'extra' => array( 'color' => 'blue', '@type' => 'Evil' ) ), $c )['color'] );
is_same( 'extra keeps type', 'Book', Builder::node( 'Book', array( 'extra' => array( '@type' => 'Evil' ) ), $c )['@type'] );

// Graph of a post.
$nodes = Graph::build( $c );
foreach ( array( 'WebSite', 'Organization', 'WebPage', 'BlogPosting', 'Person', 'BreadcrumbList' ) as $type ) {
	check( "graph has {$type}", 1 === count( of_type( $nodes, $type ) ), array_column( $nodes, '@type' ) );
}
$page    = of_type( $nodes, 'WebPage' )[0];
$article = of_type( $nodes, 'BlogPosting' )[0];
is_same( 'page id', 'https://example.test/10/#webpage', $page['@id'] );
is_same( 'main entity of page', $page['@id'], $article['mainEntityOfPage']['@id'] );
is_same( 'article author ref', 'https://example.test/#/schema/person/3', $article['author']['@id'] );
is_same( 'publisher ref', 'https://example.test/#organization', $article['publisher']['@id'] );
is_same( 'search action', 'https://example.test/?s={search_term_string}', of_type( $nodes, 'WebSite' )[0]['potentialAction']['target']['urlTemplate'] );
$ids = array_column( $nodes, '@id' );
is_same( 'ids unique', count( $ids ), count( array_unique( $ids ) ) );
is_same( 'ids stable', $ids, array_column( Graph::build( Context::for_post( 10 ) ), '@id' ) );

// Entity, contact shortcode, navigation.
Config::update( 'entity', array( 'name' => 'Acme s.r.o.', 'business_type' => 'Store', 'phone' => '+420 111 222 333', 'email' => 'a@example.test', 'address' => array( 'street' => 'Main 1', 'city' => 'Brno' ) ) );
$store = of_type( Graph::build( $c ), 'Store' );
is_same( 'business type', 'Brno', $store[0]['address']['addressLocality'] ?? null );
$contact = LocalPart::contact( array() );
check( 'contact shortcode', str_contains( $contact, 'Acme s.r.o.' ) && str_contains( $contact, 'href="tel:+420111222333"' ) && str_contains( $contact, 'Main 1, Brno' ), $contact );
Config::update( 'entity', array( 'type' => 'person', 'business_type' => '' ) );
is_same( 'person entity', 'https://example.test/#person', of_type( Graph::build( $c ), 'WebSite' )[0]['publisher']['@id'] );
Config::update( 'entity', array( 'type' => 'organization' ) );
Config::update( 'schema', array( 'navigation_menu' => 4, 'website_search' => false, 'contact_page' => 10 ) );
$nodes = Graph::build( $c );
is_same( 'navigation', 'Shop', of_type( $nodes, 'SiteNavigationElement' )[0]['name'] ?? null );
check( 'search action off', ! isset( of_type( $nodes, 'WebSite' )[0]['potentialAction'] ) );
is_same( 'contact page', 1, count( of_type( $nodes, 'ContactPage' ) ) );

// Per object schema replaces the default; several schemas; page variants.
Meta::update( 'post', 10, array( 'schema' => array( array( 'id' => 'a', 'type' => 'Service', 'data' => array() ), array( 'id' => 'b', 'type' => 'Person', 'data' => array() ), array( 'id' => 'c', 'type' => 'AboutPage', 'data' => array() ) ) ) );
$nodes = Graph::build( Context::for_post( 10 ) );
is_same( 'default replaced', 0, count( of_type( $nodes, 'BlogPosting' ) ) );
is_same( 'two schemas', 1, count( of_type( $nodes, 'Service' ) ) );
is_same( 'page variant', 1, count( of_type( $nodes, 'AboutPage' ) ) );
Meta::update( 'post', 10, array( 'schema' => null ) );
Config::update( 'titles', array( 'pt' => array( 'post' => array( 'schema' => 'none' ) ) ) );
is_same( 'default switched off', 0, count( of_type( Graph::build( $c ), 'BlogPosting' ) ) );
Config::update( 'titles', array( 'pt' => array( 'post' => array( 'schema' => 'NewsArticle' ) ) ) );
is_same( 'default per type', 1, count( of_type( Graph::build( $c ), 'NewsArticle' ) ) );

// A page with an article type has author and dates; the page image is the featured one, not the sharing copy.
$GLOBALS['t']['posts'][12] = new WP_Post( array( 'ID' => 12, 'post_type' => 'page', 'post_title' => 'About', 'post_author' => 3 ) );
Config::update( 'titles', array( 'pt' => array( 'page' => array( 'schema' => 'Article' ) ) ) );
update_post_meta( 12, '_thumbnail_id', 150 );
Meta::update( 'post', 12, array( 'og' => array( 'image_id' => 160 ) ) );
$nodes   = Graph::build( Context::for_post( 12 ) );
$article = of_type( $nodes, 'Article' )[0] ?? array();
check( 'page article has author and dates', ! empty( $article['author'] ) && ! empty( $article['datePublished'] ) && ! empty( $article['dateModified'] ), $article );
is_same( 'author node printed', 1, count( of_type( $nodes, 'Person' ) ) );
$images = implode( ' ', array_column( of_type( $nodes, 'ImageObject' ), 'url' ) );
check( 'page image is the featured image', str_contains( $images, '/img/150.jpg' ) && ! str_contains( $images, '/img/160.jpg' ), $images );

// Easy Digital Downloads: the price of the shop, a range for variants.
function edd_get_download_price( $id ) { return 12.5; }
function edd_get_currency() { return 'EUR'; }
function edd_has_variable_prices( $id ) { return ! empty( $GLOBALS['variable'] ); }
function edd_get_variable_prices( $id ) { return array( array( 'amount' => '5' ), array( 'amount' => '9' ) ); }
function edd_get_download_sku( $id ) { return '-'; }
$GLOBALS['t']['posts'][13] = new WP_Post( array( 'ID' => 13, 'post_type' => 'download', 'post_title' => 'Plugin', 'post_author' => 3 ) );
$product = of_type( Graph::build( Context::for_post( 13 ) ), 'Product' )[0] ?? array();
check( 'download is a product with a price', 12.5 === ( $product['offers']['price'] ?? null ) && 'EUR' === $product['offers']['priceCurrency'] && ! isset( $product['sku'] ), $product );
$GLOBALS['variable'] = true;
$offers = of_type( Graph::build( Context::for_post( 13 ) ), 'Product' )[0]['offers'] ?? array();
is_same( 'variants as a range', array( 'AggregateOffer', 5.0, 9.0 ), array( $offers['@type'] ?? '', $offers['lowPrice'] ?? 0, $offers['highPrice'] ?? 0 ) );


Meta::update( 'post', 10, array( 'schema' => array( array( 'id' => 'j', 'type' => 'JobPosting', 'data' => array( 'validThrough' => '2000-01-01' ) ) ) ) );
is_same( 'expired job removed', 0, count( of_type( Graph::build( $c ), 'JobPosting' ) ) );
check( 'today is still valid', ! Graph::expired( array( 'validThrough' => gmdate( 'Y-m-d', time() + 86400 ) ) ) );
$GLOBALS['wpdb'] = new class() extends stdClass {
	public $postmeta = 'wp_postmeta', $prefix = 'wp_';
	public function prepare( $sql, ...$a ) { return $sql; }
	public function get_col( $sql ) { return array( 10 ); }
	public function query( $sql ) { return 1; }
	public function delete( ...$a ) { return 1; }
};
SchemaPart::expire_jobs( array( 'cursor' => 0 ) );
is_same( 'remove mode never unpublishes', array(), $GLOBALS['t']['updated'] );
Config::update( 'schema', array( 'job_expired' => 'unpublish' ) );
check( 'cron scheduled', isset( $GLOBALS['t']['cron'][ SchemaPart::CRON ] ) );
SchemaPart::expire_jobs( array( 'cursor' => 0 ) );
is_same( 'expired job drafted', 'draft', $GLOBALS['t']['updated'][0]['post_status'] ?? null );
Meta::update( 'post', 10, array( 'schema' => null ) );

// Protected content leaks nothing of its own.
$GLOBALS['t']['posts'][11] = new WP_Post( array( 'ID' => 11, 'post_title' => 'Secret', 'post_password' => 'x', 'post_author' => 3, 'post_content' => 'hidden words' ) );
$json = Graph::json( Graph::build( Context::for_post( 11 ) ) );
check( 'protected post', ! str_contains( $json, 'hidden words' ) && ! str_contains( $json, 'BlogPosting' ) && ! str_contains( $json, 'NewsArticle' ), $json );

// Other kinds of pages.
is_same( 'search page', 1, count( of_type( Graph::build( new Context( 'search', 0, '', 1, null, array( 'search' => 'x' ) ) ), 'SearchResultsPage' ) ) );
is_same( 'author page', 1, count( of_type( Graph::build( Context::for_user( 3 ) ), 'ProfilePage' ) ) );
is_same( 'term page', 1, count( of_type( Graph::build( Context::for_term( 5 ) ), 'CollectionPage' ) ) );
is_same( '404 has no page', 0, count( of_type( Graph::build( new Context( '404' ) ), 'WebPage' ) ) );
is_same( 'other prints nothing', array(), Graph::build( new Context( 'other' ) ) );

// Local businesses of the Opening Hours module join the graph.
add_filter( 'uxstudio_seo_schema_local_business', static function ( $items ) {
	$items[] = array( '@context' => 'https://schema.org', '@type' => 'LocalBusiness', '@id' => 'https://example.test/#uxstudio-oh-1', 'name' => 'Branch' );
	return $items;
} );
$branch = of_type( Graph::build( $c ), 'LocalBusiness' )[0] ?? array();
is_same( 'branch keeps id', 'https://example.test/#uxstudio-oh-1', $branch['@id'] ?? null );
check( 'branch without own context', ! isset( $branch['@context'] ) );
check( 'graph marks itself active', (bool) apply_filters( 'uxstudio_seo_schema_active', false ) );

// XSS: data can never leave the script element.
Meta::update( 'post', 10, array( 'title' => '</script><script>alert(1)</script>' ) );
$GLOBALS['t']['posts'][10]->post_title = 'a</script><script>alert(2)</script>';
Config::update( 'entity', array( 'name' => '</script><!--' ) );
ob_start();
SchemaPart::head();
$html = ob_get_clean();
is_same( 'one opening script', 1, substr_count( $html, '<script' ) );
is_same( 'one closing script', 1, substr_count( $html, '</script>' ) );
$json = trim( (string) preg_replace( '#^<script[^>]*>|</script>\s*$#', '', $html ) );
check( 'valid JSON', null !== json_decode( $json, true ) );

// Saved profiles: only a change of what is stored rewrites the posts of that author, in batches.
$db = new class() extends stdClass {
	public $posts = 'wp_posts', $postmeta = 'wp_postmeta', $prefix = 'wp_', $options = 'wp_options';
	public array $ids = array(), $args = array(), $log = array();
	public function prepare( $sql, ...$a ) { $this->args = $a; return $sql; }
	public function get_col( $sql ) { $this->log[] = $sql; return array_slice( array_values( array_filter( $this->ids, fn ( $id ) => $id > $this->args[2] ) ), 0, $this->args[3] ); }
	public function query( $sql ) { $this->log[] = $sql; return 1; }
};
$GLOBALS['wpdb'] = $db;
$db->ids = array( 10, 11 );
$stored  = static fn ( int $id ) => $GLOBALS['t']['meta']['post'][ $id ][ Graph::AUTHOR_CACHE ]['name'] ?? null;
$old     = clone $GLOBALS['t']['users'][3];
SchemaPart::profile_updated( 3, $old );
is_same( 'unchanged profile: nothing read or written', array(), $db->log );
$GLOBALS['t']['users'][3]->display_name = 'Jane Roe';
SchemaPart::profile_updated( 3, $old );
is_same( 'renamed: stored again, not just removed', array( 'Jane Roe', 'Jane Roe' ), array( $stored( 10 ), $stored( 11 ) ) );
is_same( 'only posts of that author', 3, $db->args[1] );
$db->ids = range( 100, 159 );
$db->log = array();
SchemaPart::refresh_author( array( 'id' => 3 ) );
check( 'the rest goes through the queue', 'Jane Roe' === $stored( 149 ) && null === $stored( 150 ) && (bool) preg_grep( '/uxstudio_seo_queue/', $db->log ) );
SchemaPart::refresh_author( array( 'id' => 3, 'cursor' => 149 ) );
is_same( 'second batch', 'Jane Roe', $stored( 159 ) );

// Author not published (the default).
Config::update( 'titles', array( 'show_author' => false ) );
check( 'author off by default', false === Config::author_public() && false === Config::defaults( 'titles' )['show_author'] );
$GLOBALS['t']['posts'][14] = new WP_Post( array( 'ID' => 14, 'post_title' => 'Plain', 'post_author' => 3 ) );
Meta::update( 'post', 14, array( 'schema' => array( array( 'id' => 'x', 'type' => 'BlogPosting', 'data' => array() ) ) ) );
$c     = Context::for_post( 14 );
$nodes = Graph::build( $c );
is_same( 'no author person', array(), of_type( $nodes, 'Person' ) );
check( 'page names no author', ! isset( of_type( $nodes, 'WebPage' )[0]['author'] ) );
is_same( 'article author is the site', 'https://example.test/#organization', of_type( $nodes, 'BlogPosting' )[0]['author']['@id'] );
check( 'name of the author nowhere', ! str_contains( Graph::json( $nodes ), $GLOBALS['t']['users'][3]->display_name ) );
check( 'no author in a built node', ! isset( Builder::node( 'Recipe', array(), $c )['author'] ) && ! isset( Builder::node( 'Recipe', array( 'author' => '%name%' ), $c )['author'] ) );
is_same( 'typed author stays', 'Guest Writer', Builder::node( 'Article', array( 'author' => 'Guest Writer' ), $c )['author']['name'] );
is_same( 'hidden reviewer is not an error', array(), array_values( array_intersect( array( 'author' ), array_column( Builder::validate( 'Review', array( 'ratingValue' => '4' ), $c )['errors'], 'field' ) ) ) );

done();
