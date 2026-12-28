<?php
/**
 * Image texts of the SEO module. Needs no WordPress: php tests/seo-images.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Images\Attributes;
use UxStudio\Seo\Images\Bulk;
use UxStudio\Seo\Images\ImagesPart;

function metadata_exists( $type, $id, $key ) { return isset( $GLOBALS['t']['meta'][ $type ][ $id ][ $key ] ); }

is_same( 'file name', 'my red car', Attributes::filename_text( 'https://x.test/a/my-red_car-1024x768.jpg?v=1' ) );
is_same( 'scaled', 'žlutý kůň', Attributes::filename_text( '/u/%C5%BElut%C3%BD-k%C5%AF%C5%88-scaled.webp' ) );
is_same( 'case sentence', 'Červený dům', Attributes::letter_case( 'červený dům', 'sentence' ) );
is_same( 'case title', 'Červený Dům', Attributes::letter_case( 'červený dům', 'title' ) );
is_same( 'case upper', 'ŽÁBA', Attributes::letter_case( 'žába', 'upper' ) );

$alt = static fn () => 'A "new" text';
is_same( 'missing alt', '<img src="a.jpg" alt="A &quot;new&quot; text">', Attributes::fill_tag( '<img src="a.jpg">', $alt, null ) );
is_same( 'existing alt', '<img src="a.jpg" alt="Kept">', Attributes::fill_tag( '<img src="a.jpg" alt="Kept">', $alt, null ) );
is_same( 'decorative kept', '<img alt="" src="a.jpg" />', Attributes::fill_tag( '<img alt="" src="a.jpg" />', $alt, null ) );
check( 'empty alt filled when allowed', str_contains( Attributes::fill_tag( '<img alt="" src="a.jpg" />', $alt, null, false ), 'new' ) );
is_same( 'presentation role untouched', '<img role="presentation" src="a.jpg">', Attributes::fill_tag( '<img role="presentation" src="a.jpg">', $alt, $alt, false ) );
is_same( 'title added', '<img src="a.jpg" alt="x" title="T" />', Attributes::fill_tag( '<img src="a.jpg" alt="x" />', $alt, static fn () => 'T' ) );
is_same( 'title kept', '<img alt="x" title="Own">', Attributes::fill_tag( '<img alt="x" title="Own">', $alt, static fn () => 'T' ) );

seed();
ImagesPart::register_variables();
Config::update( 'general', array( 'enabled' => true, 'parts' => array( 'images' => true ) ) );
add_filter( 'uxstudio_seo_settings_schema', array( ImagesPart::class, 'schema' ), 10, 2 );
add_filter( 'uxstudio_seo_runtime', array( ImagesPart::class, 'runtime' ), 10, 2 );
$GLOBALS['t']['object'] = null;
$saved = Config::update( 'images', array( 'alt_format' => '%filename% %sep% %title%', 'alt_case' => 'sentence', 'title' => true ) );
check( 'saved', ! is_wp_error( $saved ) );
is_same( 'runtime compiled', 'sentence', Config::runtime( 'images.alt_case' ) );
// No current post: the empty title must not leave a lonely separator.
is_same( 'format', 'Red car', ImagesPart::text( 'alt', 'https://x.test/red-car.jpg', 0 ) );
$tag = ImagesPart::content_tag( '<img src="https://x.test/red-car.jpg">', 'the_content', 0 );
check( 'content tag', str_contains( $tag, 'alt="Red car"' ) && str_contains( $tag, 'title="red car"' ), $tag );
$GLOBALS['t']['meta']['post'][120]['_wp_attachment_image_alt'] = 'From library';
check( 'library alt wins', str_contains( ImagesPart::content_tag( '<img src="x.jpg">', '', 120 ), 'alt="From library"' ) );
$attr = ImagesPart::attachment_attributes( array( 'src' => 'https://x.test/a-b.jpg', 'alt' => '' ), (object) array( 'ID' => 121 ) );
is_same( 'attachment alt', 'A b', $attr['alt'] );
$GLOBALS['t']['meta']['post'][122]['_wp_attachment_image_alt'] = '';
is_same( 'stored empty alt stays', '', ImagesPart::attachment_attributes( array( 'src' => 'a.jpg', 'alt' => '' ), (object) array( 'ID' => 122 ) )['alt'] );
is_same( 'no queries', 0, $GLOBALS['t']['queries'] );
is_same( 'avatar off by default', '', ImagesPart::avatar( array( 'alt' => '' ), 3 )['alt'] );

is_same( 'proposal from title', 'Summer garden', Bulk::propose( 'summer-garden', 'IMG_2041.jpg', 0 ) );
is_same( 'camera names skipped', '', Bulk::propose( 'IMG_2041', 'DSC 0001.jpg', 0 ) );
is_same( 'parent title as last resort', 'Hello world', Bulk::propose( 'IMG_2041', 'IMG_2041.jpg', 10 ) );
check( 'AI without a provider key is an error, not a crash', Bulk::ai_available() && is_wp_error( Bulk::ai( 1 ) ) );
done();
