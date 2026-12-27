<?php
/**
 * Import of structured data: HTML, JSON-LD, references, cleaning, the SSRF guard of addresses.
 * Needs no WordPress: php tests/seo-schema-import.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-schema-stubs.php';
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ $h ] ?? ''; }

use UxStudio\Core\PinnedHttp;
use UxStudio\Seo\Schema\Import;

seed();
$json = json_encode( array( '@context' => 'https://schema.org', '@graph' => array(
	array( '@type' => 'WebSite', '@id' => '#site', 'name' => 'Other' ),
	array( '@type' => 'Person', '@id' => '#jane', 'name' => 'Jane <b>Doe</b>' ),
	array( '@type' => 'Recipe', 'name' => 'Soup', 'author' => array( '@id' => '#jane' ), 'prepTime' => '20 minutes', 'cookTime' => 'PT1H', 'image' => array( 'https://cdn.test/a.jpg', 'https://cdn.test/b.jpg' ), 'recipeIngredient' => array( 'water', 'salt' ), 'recipeInstructions' => array( 'Boil.', array( '@type' => 'HowToStep', 'text' => 'Serve.' ) ), 'video' => array( '@type' => 'VideoObject' ) ),
	array( '@type' => 'Vehicle', 'name' => '<script>x()</script>Car', '@id' => '#car', 'engine' => array( '@type' => 'EngineSpecification', 'power' => 90 ) ),
) ) );
$html = '<html><script>var a="<script type=application/ld+json>";</scr' . 'ipt><script type="application/ld+json">' . $json . '</script><script type="application/ld+json">{broken</script></html>';

$r     = Import::from_code( $html );
$items = is_wp_error( $r ) ? array() : array_column( $r['items'], null, 'type' );
is_same( 'recipe and the custom type', array( 'Recipe', 'Vehicle' ), array_keys( $items ) );
$recipe = $items['Recipe']['data'] ?? array();
is_same( 'referenced author becomes a name', 'Jane Doe', $recipe['author'] ?? '' );
is_same( 'first image', 'https://cdn.test/a.jpg', $recipe['image'] ?? '' );
is_same( 'list as lines', "water\nsalt", $recipe['ingredients'] ?? '' );
is_same( 'steps from strings and objects', array( 'Boil.', 'Serve.' ), array_column( $recipe['instructions'] ?? array(), 'text' ) );
check( 'invalid duration left out and named', ! isset( $recipe['prepTime'] ) && 'PT1H' === ( $recipe['cookTime'] ?? '' ) && in_array( 'prepTime', $items['Recipe']['skipped'], true ) );
check( 'unmapped property named', in_array( 'video', $items['Recipe']['skipped'], true ) );
$car = $items['Vehicle']['data'] ?? array();
check( 'custom cleaned, no identifiers', 'Car' === ( $car['name'] ?? '' ) && ! isset( $car['@id'] ) && 90 === ( $car['engine']['power'] ?? 0 ), $car );
check( 'own parts of a page ignored', in_array( 'WebSite', $r['ignored'], true ) );

$product = Import::from_code( '{"@type":"Product","name":"P","offers":[{"@type":"Offer","price":"10,5","availability":"http://schema.org/InStock","url":"javascript:alert(1)"}]}' );
is_same( 'offer read through a list', array( 'name' => 'P', 'price' => '10,5', 'availability' => 'https://schema.org/InStock' ), $product['items'][0]['data'] ?? null );

check( 'nothing to import', is_wp_error( Import::from_code( '<p>hi</p>' ) ) );
check( 'too large', is_wp_error( Import::from_code( str_repeat( 'a', Import::MAX_BYTES + 1 ) ) ) );

$asked = array();
PinnedHttp::set_resolver( static fn ( string $host ) => 'good.test' === $host ? array( '93.184.216.34' ) : array( '127.0.0.1' ) );
PinnedHttp::set_transport( static function ( string $url, array $args ) use ( &$asked, $json ) {
	$asked[] = $url;
	if ( str_ends_with( $url, '/away' ) ) {
		return array( 'code' => 302, 'headers' => array( 'location' => 'http://internal.test/' ) );
	}
	return array( 'code' => 200, 'body' => $json );
} );
check( 'private address refused', is_wp_error( Import::from_url( 'http://internal.test/' ) ) && array() === $asked );
check( 'redirect to a private address refused', is_wp_error( Import::from_url( 'http://good.test/away' ) ) && array( 'http://good.test/away' ) === $asked );
check( 'other schemes refused', is_wp_error( Import::from_url( 'file:///etc/passwd' ) ) );
check( 'public address imported', ! is_wp_error( Import::from_url( 'https://good.test/page' ) ) );
done();
