<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Every schema type migrated from Rank Math (JSON-LD shaped rows) has to come out of the graph with its values,
 * not only be stored. Also the name of the website.
 *
 *   php tests/seo-migration-schema.php
 *
 * @package UxStudio
 */

// phpcs:disable

require __DIR__ . '/fixtures/seo-schema-stubs.php';

use UxStudio\Seo\Compat\SchemaData;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Schema\Graph;
use UxStudio\Seo\Schema\SchemaPart;
use UxStudio\Core\Migration\Sources\RankMathSource;

seed();
SchemaPart::boot();

$source  = new RankMathSource( 'seo-by-rank-math' );
$schemas = new ReflectionMethod( $source, 'schemas' );
$schemas->setAccessible( true );

$author = array( '@type' => 'Person', 'name' => 'Jan Autor' );
$offer  = array( '@type' => 'Offer', 'price' => '199', 'priceCurrency' => 'CZK', 'availability' => 'InStock', 'url' => 'https://shop.test/buy' );
$rating = array( '@type' => 'Review', 'reviewRating' => array( '@type' => 'Rating', 'ratingValue' => '4.5' ) );
$place  = array( '@type' => 'PostalAddress', 'streetAddress' => 'Ulice 1', 'addressLocality' => 'Praha', 'postalCode' => '11000', 'addressCountry' => 'CZ' );

/* type => array( stored node, values that must appear in the printed node ) */
$cases = array(
	'Article'             => array( array( 'headline' => 'Headline A', 'description' => 'Desc A', 'author' => $author, 'articleSection' => 'Section A', 'datePublished' => '%date(Y-m-d\TH:i:sP)%' ), array( 'Headline A', 'Desc A', 'Jan Autor', 'Section A' ) ),
	'Product'             => array( array( 'name' => 'Prod', 'sku' => 'SKU1', 'brand' => array( '@type' => 'Brand', 'name' => 'BrandX' ), 'offers' => $offer, 'review' => $rating + array( 'positiveNotes' => array( '@type' => 'ItemList', 'itemListElement' => array( array( '@type' => 'ListItem', 'name' => 'Nice' ) ) ) ) ), array( 'Prod', 'SKU1', 'BrandX', 199, 'CZK', 'InStock', 'https://shop.test/buy', 4.5, 'Nice' ) ),
	'Recipe'              => array( array( 'name' => 'Cake', 'author' => $author, 'prepTime' => 'PT10M', 'recipeYield' => '4', 'nutrition' => array( '@type' => 'NutritionInformation', 'calories' => '270 kcal' ), 'recipeIngredient' => array( 'Flour', 'Eggs' ), 'recipeInstructions' => array( array( '@type' => 'HowToSection', 'name' => 'Dough', 'itemListElement' => array( array( '@type' => 'HowtoStep', 'text' => 'Mix it' ) ) ), array( '@type' => 'HowToStep', 'text' => 'Bake it' ) ) ), array( 'Cake', 'Jan Autor', 'PT10M', '270 kcal', 'Flour', 'Eggs', 'Mix it', 'Bake it' ) ),
	'Event'               => array( array( 'name' => 'Fest', 'startDate' => '2027-05-01', 'eventAttendanceMode' => 'OfflineEventAttendanceMode', 'eventStatus' => 'EventScheduled', 'location' => array( '@type' => 'Place', 'name' => 'Hall', 'address' => $place ), 'performer' => array( '@type' => 'Person', 'name' => 'Band' ), 'offers' => $offer ), array( 'Fest', '2027-05-01', 'Hall', 'Ulice 1', 'Band', 'OfflineEventAttendanceMode', 'EventScheduled', 199 ) ),
	'Course'              => array( array( 'name' => 'Course N', 'description' => 'Learn', 'provider' => array( '@type' => 'Organization', 'name' => 'School' ), 'hasCourseInstance' => array( '@type' => 'CourseInstance', 'courseMode' => 'Online', 'courseWorkload' => 'PT5H' ), 'offers' => $offer ), array( 'Course N', 'Learn', 'School', 'Online', 'PT5H' ) ),
	'Book'                => array( array( 'name' => 'Tome', 'author' => $author, 'hasPart' => array( array( '@type' => 'Book', 'isbn' => '978-1', 'bookEdition' => 'Second', 'bookFormat' => 'Hardcover' ) ) ), array( 'Tome', 'Jan Autor', '978-1', 'Second', 'Hardcover' ) ),
	'JobPosting'          => array( array( 'title' => 'Developer', 'description' => 'Code', 'datePosted' => '2026-12-01', 'hiringOrganization' => array( '@type' => 'Organization', 'name' => 'Firm' ), 'baseSalary' => array( '@type' => 'MonetaryAmount', 'currency' => 'CZK', 'value' => array( '@type' => 'QuantitativeValue', 'value' => '50000', 'unitText' => 'MONTH' ) ), 'jobLocation' => array( '@type' => 'Place', 'address' => $place ) ), array( 'Developer', 'Code', '2026-12-01', 'Firm', 'CZK', 50000, 'MONTH', 'Praha' ) ),
	'MusicGroup'          => array( array( 'name' => 'Group', 'genre' => 'Rock', 'sameAs' => array( 'https://band.test/' ) ), array( 'Group', 'Rock', 'https://band.test/' ) ),
	'MusicAlbum'          => array( array( 'name' => 'Album', 'byArtist' => array( '@type' => 'MusicGroup', 'name' => 'Artist' ), 'track' => array( array( '@type' => 'MusicRecording', 'name' => 'Song', 'duration' => 'PT3M' ) ) ), array( 'Album', 'Artist', 'Song', 'PT3M' ) ),
	'VideoObject'         => array( array( 'name' => 'Clip', 'thumbnailUrl' => 'https://img.test/t.jpg', 'uploadDate' => '2026-11-11', 'embedUrl' => 'https://video.test/e', 'duration' => 'PT2M' ), array( 'Clip', 'https://img.test/t.jpg', '2026-11-11', 'https://video.test/e', 'PT2M' ) ),
	'Person'              => array( array( 'name' => 'Eva', 'jobTitle' => 'Boss', 'email' => 'eva@example.test', 'address' => $place ), array( 'Eva', 'Boss', 'eva@example.test', 'Ulice 1' ) ),
	'Service'             => array( array( 'name' => 'Cleaning', 'serviceType' => 'Home', 'offers' => $offer ), array( 'Cleaning', 'Home', 199 ) ),
	'SoftwareApplication' => array( array( 'name' => 'App', 'operatingSystem' => 'Android', 'applicationCategory' => 'GameApplication', 'offers' => $offer, 'review' => $rating ), array( 'App', 'Android', 'GameApplication', 199, 4.5 ) ),
	'Restaurant'          => array( array( 'name' => 'Bistro', 'telephone' => '+420 1', 'priceRange' => '$$', 'servesCuisine' => array( 'Czech' ), 'address' => $place, 'geo' => array( '@type' => 'GeoCoordinates', 'latitude' => '50.1', 'longitude' => '14.4' ), 'openingHoursSpecification' => array( array( '@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array( 'Monday' ), 'opens' => '08:00', 'closes' => '17:00' ) ) ), array( 'Bistro', '+420 1', '$$', 'Czech', 'Ulice 1', 50.1, 14.4, '08:00' ) ),
	'Review'              => array( array( 'itemReviewed' => array( '@type' => 'Book', 'name' => 'Thing' ), 'reviewRating' => array( '@type' => 'Rating', 'ratingValue' => '3', 'bestRating' => '5' ), 'author' => $author, 'reviewBody' => 'Fine' ), array( 'Thing', 'Book', 3, 'Jan Autor', 'Fine' ) ),
	'FAQPage'             => array( array( 'mainEntity' => array( array( '@type' => 'Question', 'name' => 'Why?', 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => 'Because.' ) ) ) ), array( 'Why?', 'Because.' ) ),
	'HowTo'               => array( array( 'name' => 'Fix it', 'totalTime' => 'PT1H', 'step' => array( array( '@type' => 'HowToStep', 'name' => 'First', 'text' => 'Open' ) ) ), array( 'Fix it', 'PT1H', 'First', 'Open' ) ),
	'Dataset'             => array( array( 'name' => 'Data', 'description' => 'Numbers', 'license' => 'https://lic.test/', 'creator' => array( '@type' => 'Organization', 'name' => 'Lab' ), 'distribution' => array( array( '@type' => 'DataDownload', 'encodingFormat' => 'CSV', 'contentUrl' => 'https://data.test/a.csv' ) ) ), array( 'Data', 'Numbers', 'https://lic.test/', 'Lab', 'CSV', 'https://data.test/a.csv' ) ),
	'ClaimReview'         => array( array( 'claimReviewed' => 'Sky is green', 'url' => 'https://fact.test/', 'author' => array( '@type' => 'Organization', 'name' => 'Checkers' ), 'datePublished' => '2026-10-10', 'reviewRating' => array( '@type' => 'Rating', 'ratingValue' => '1', 'alternateName' => 'False' ), 'itemReviewed' => array( '@type' => 'Claim', 'author' => array( '@type' => 'Person', 'name' => 'Claimer' ), 'datePublished' => '2026-09-09' ) ), array( 'Sky is green', 'Checkers', 'False', 'Claimer', '2026-09-09' ) ),
	'Movie'               => array( array( 'name' => 'Film', 'image' => array( '@type' => 'ImageObject', 'url' => 'https://img.test/f.jpg' ), 'director' => array( '@type' => 'Person', 'name' => 'Director D' ), 'dateCreated' => '2025-01-01' ), array( 'Film', 'https://img.test/f.jpg', 'Director D', '2025-01-01' ) ),
	'PodcastEpisode'      => array( array( 'name' => 'Episode', 'timeRequired' => 'PT30M', 'associatedMedia' => array( '@type' => 'MediaObject', 'contentUrl' => 'https://audio.test/e.mp3' ), 'partOfSeries' => array( '@type' => 'PodcastSeries', 'name' => 'Series S' ) ), array( 'Episode', 'PT30M', 'https://audio.test/e.mp3', 'Series S' ) ),
);

/** All scalar values of a node, schema.org URLs also by their last part. */
function values_of( $node, array &$out = array() ): array {
	foreach ( (array) $node as $value ) {
		if ( is_array( $value ) ) {
			values_of( $value, $out );
		} else {
			$out[] = (string) $value;
			if ( str_starts_with( (string) $value, 'https://schema.org/' ) ) {
				$out[] = substr( (string) $value, 19 );
			}
		}
	}
	return $out;
}

foreach ( $cases as $type => $case ) {
	list( $node, $expected ) = $case;
	$rows = $schemas->invoke( $source, array( 'rank_math_schema_' . $type => array( '@type' => $type, 'metadata' => array( 'shortcode' => 's1', 'isPrimary' => '1', 'type' => 'template' ) ) + $node ) );
	$GLOBALS['t']['meta']['post'][10] = array();
	Meta::update( 'post', 10, array( 'schema' => $rows ) );
	$graph  = Graph::build( Context::for_post( 10 ) );
	$found  = array_values( array_filter( $graph, static fn ( $n ) => in_array( $type, (array) $n['@type'], true ) ) );
	$values = values_of( $found );
	$lost   = array_values( array_filter( $expected, static fn ( $v ) => ! in_array( (string) $v, $values, true ) && ! str_contains( implode( "\n", $values ), (string) $v ) ) );
	check( "{$type} is printed with its values", (bool) $found && ! $lost, array( 'lost' => $lost, 'node' => $found, 'stored' => $rows[0]['data'] ) );
}

/* The exact row of the live test. */
$faq = SchemaData::fields( 'FAQPage', array( '@type' => 'FAQPage', 'mainEntity' => array( array( '@type' => 'Question', 'name' => 'Q', 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => 'A' ) ) ) ) );
is_same( 'FAQ uses the fields of our type', array( 'questions' => array( array( 'name' => 'Q', 'answer' => 'A' ) ) ), $faq );
is_same( 'unknown types keep their properties', array( 'fuel' => 'diesel' ), SchemaData::fields( 'Vehicle', array( '@type' => 'Vehicle', 'fuel' => 'diesel' ) ) );

/* Name of the website. */
$GLOBALS['t']['meta']['post'][10] = array();
$site = static function (): array {
	$nodes = of_type( Graph::build( Context::for_post( 10 ) ), 'WebSite' );
	return array( $nodes[0]['name'] ?? '', $nodes[0]['alternateName'] ?? '' );
};
is_same( 'without a setting the site title is used', array( 'Acme & Co', '' ), $site() );
Config::update( 'entity', array( 'site_name' => 'Chalupy', 'site_alternate_name' => 'Chalupy CZ' ) );
is_same( 'website name of the setting', array( 'Chalupy', 'Chalupy CZ' ), $site() );
is_same( 'og:site_name too', 'Chalupy', ( new Resolver( Context::for_post( 10 ) ) )->og()['site_name'] ?? null );

/* Comparison before the switch: the @type list the page will have. */
$url = 'https://example.test/hello-world/';
$GLOBALS['t']['options']['rank_math_modules'] = array( 'rich-snippet' );
$GLOBALS['t']['options']['uxstudio_seo_compare_ctx'] = array( $url => array( 'Post', 'post', 10, '' ) );
$GLOBALS['t']['posts'][10]->post_content = '<!-- wp:rank-math/faq-block {"questions":[{"title":"Q","content":"A","visible":true}]} /-->';
$types = ( new RankMathSource( 'seo-by-rank-math' ) )->capture_page( $url, 'after' )['schema'];
check( 'computed types of the new page', ! array_diff( array( 'WebSite', 'WebPage', 'Organization', 'BlogPosting', 'FAQPage', 'Question', 'Answer' ), $types ) && count( $types ) === count( array_unique( $types ) ), $types );
is_same( 'the stand-ins added for it are removed again', false, has_filter( 'uxstudio_seo_schema_graph', array( \UxStudio\Seo\Compat\Blocks::class, 'schema_graph' ) ) );
$GLOBALS['t']['options']['rank_math_modules'] = array();
is_same( 'no structured data module, no types', array(), ( new RankMathSource( 'seo-by-rank-math' ) )->capture_page( $url, 'after' )['schema'] );
$head = RankMathSource::read_head( '<script type="application/ld+json">{"@graph":[{"@type":["Organization","Person"]},{"@type":"WebPage","author":{"@type":"Person"}}]}</script>' );
is_same( 'types of the old page, lists included', array( 'Organization', 'Person', 'WebPage' ), $head['schema'] );

done();
