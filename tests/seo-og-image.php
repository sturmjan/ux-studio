<?php
/**
 * Sharing images with real GD output. Needs no WordPress: php tests/seo-og-image.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-social-stubs.php';

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Social\Derivative;
use UxStudio\Seo\Social\Fonts;
use UxStudio\Seo\Social\OgImages;
use UxStudio\Seo\Social\Store;
use UxStudio\Seo\Social\Template;

if ( ! Derivative::has_gd() ) { echo "SKIP: no GD\n"; exit( 0 ); }

$rgb = static function ( $img, int $x, int $y ): array {
	$c = imagecolorsforindex( $img, imagecolorat( $img, $x, $y ) );
	return array( $c['red'] > 180, $c['green'] > 180, $c['blue'] > 180 );
};
$red = array( true, false, false ); $green = array( false, true, false ); $blue = array( false, false, true ); $white = array( true, true, true );

// Geometry.
is_same( 'wide source, centre', array( 1048, 0, 1905, 1000 ), Derivative::cover_rect( 4000, 1000, 1200, 630 ) );
is_same( 'focal left edge', 0, Derivative::cover_rect( 4000, 1000, 1200, 630, 0.0 )[0] );
is_same( 'focal right edge', 2095, Derivative::cover_rect( 4000, 1000, 1200, 630, 1.0 )[0] );
is_same( 'tall source', array( 0, 0, 1000, 525 ), Derivative::cover_rect( 1000, 3000, 1200, 630, 0.5, 0.0 ) );
check( 'memory guard: huge', ! Derivative::fits_memory( 12000, 12000, 1 << 28, 0 ) );
check( 'memory guard: no limit but too many pixels', ! Derivative::fits_memory( 20000, 20000, -1, 0 ) );
check( 'memory guard: ordinary', Derivative::fits_memory( 4000, 3000, 1 << 28, 0 ) );

// Focal point decides what stays.
$wide = picture( 'wide.jpg', 3000, 600 );
$hash = md5_file( $wide );
foreach ( array( array( 0.0, $red ), array( 0.5, $green ), array( 1.0, $blue ) ) as $case ) {
	$img = Derivative::canvas( $wide, 1200, 630, array( $case[0], 0.5 ) );
	is_same( 'focal ' . $case[0], $case[1], $rgb( $img, 600, 315 ) );
}

// Size, weight, format.
$noise = picture( 'noise.jpg', 2400, 1400, 'jpeg', true );
$made  = Derivative::make( $noise );
$info  = getimagesizefromstring( $made['data'] );
is_same( 'size 1200x630', array( 1200, 630 ), array( $info[0], $info[1] ) );
check( 'noisy photo under 300 KB', strlen( $made['data'] ) <= Derivative::MAX_BYTES, strlen( $made['data'] ) );
is_same( 'jpeg', 'image/jpeg', $made['mime'] );
$one = Derivative::make( $wide, 630, 630 );
is_same( 'square', array( 630, 630 ), array_slice( getimagesizefromstring( $one['data'] ), 0, 2 ) );
$png = Derivative::make( picture( 'flat.png', 1600, 900, 'png' ) );
is_same( 'flat PNG stays PNG', 'image/png', $png['mime'] );
$alpha = imagecreatefromstring( Derivative::make( picture( 'alpha.png', 800, 500, 'alpha' ) )['data'] );
is_same( 'transparency becomes white', $white, $rgb( $alpha, 10, 10 ) );
if ( function_exists( 'imagewebp' ) ) {
	is_same( 'webp source', 1200, getimagesizefromstring( Derivative::make( picture( 'a.webp', 1300, 700, 'webp' ) )['data'] )[0] );
}
if ( function_exists( 'imageavif' ) ) {
	$avif = @Derivative::make( picture( 'a.avif', 900, 600, 'avif' ) );
	check( 'avif source (or a clear error)', is_wp_error( $avif ) || 'image/jpeg' === $avif['mime'] );
}
file_put_contents( $GLOBALS['t']['tmp'] . '/src/broken.jpg', 'not an image' );
check( 'broken file is an error', is_wp_error( Derivative::make( $GLOBALS['t']['tmp'] . '/src/broken.jpg' ) ) );
is_same( 'original untouched', $hash, md5_file( $wide ) );

// Line breaking.
$len = static fn ( string $s ): int => mb_strlen( $s ) * 10;
is_same( 'wrap', array( 'Příliš žluťoučký', 'kůň úpěl' ), Template::wrap( 'Příliš  žluťoučký kůň úpěl', 160, $len ) );
is_same( 'long word broken', array( 'abcde', 'fghij', 'k' ), Template::wrap( 'abcdefghijk', 50, $len ) );

// Templates.
$font = Fonts::path();
if ( '' !== $font && Fonts::supported() ) {
	$fit = Template::fit( 'Ďábelské ódy', $font, 1000, 400 );
	is_same( 'short title keeps the big size', 72, $fit['size'] );
	$fit = Template::fit( str_repeat( 'Velmi dlouhý nadpis o příliš žluťoučkém koni ', 12 ), $font, 1000, 300 );
	check( 'long title: smaller, limited, shortened', 32 === $fit['size'] && count( $fit['lines'] ) <= 4 && str_ends_with( end( $fit['lines'] ), '…' ), $fit );
	$logo = picture( 'logo.png', 400, 100, 'png' );
	foreach ( Template::LAYOUTS as $layout ) {
		$img = Template::render( array( 'layout' => $layout, 'title' => 'Žluťoučký kůň', 'site_name' => 'Acme', 'photo' => $wide, 'logo' => $logo, 'watermark' => $logo, 'play_icon' => true, 'font' => $font ) );
		check( "layout {$layout}", ! is_wp_error( $img ) && 1200 === imagesx( $img ) && 630 === imagesy( $img ) );
	}
	$img = Template::render( array( 'layout' => 'plain', 'title' => 'x', 'bg' => '#00ff00', 'play_icon' => true, 'play_position' => 'center', 'font' => $font, 'show_site' => false ) );
	is_same( 'background colour', $green, $rgb( $img, 5, 5 ) );
	is_same( 'play triangle in the middle', $white, $rgb( $img, 600, 315 ) );
	$img = Template::render( array( 'layout' => 'plain', 'title' => '', 'bg' => '#000000', 'watermark' => picture( 'wm.png', 90, 90, 'png' ), 'watermark_position' => 'bottom-right', 'font' => $font, 'show_site' => false ) );
	check( 'watermark position', array( false, false, false ) !== $rgb( $img, 1200 - 50, 630 - 50 ) );
	check( 'missing font is an error', is_wp_error( Template::render( array( 'title' => 'x', 'font' => '/nope.ttf' ) ) ) );
} else {
	echo "note: no font on this machine, template drawing not tested\n";
}

// Stored derivative of a page.
seed();
add_filter( 'uxstudio_seo_og_image', array( OgImages::class, 'filter' ), 10, 2 );
$src = picture( 'featured.jpg', 2000, 900 );
$GLOBALS['t']['files'][150] = $src;
$GLOBALS['t']['meta']['post'][10]['_thumbnail_id'] = 150;
$original = 'https://example.test/img/150.jpg';
$og_url   = static fn (): string => (string) ( ( new Resolver( Context::for_post( 10 ) ) )->image()['url'] ?? '' );

is_same( 'original until the file exists', $original, $og_url() );
is_same( 'source: featured', 'featured', OgImages::source( Context::for_post( 10 ) )['source'] );
$data = OgImages::build( 'post:10' );
$dir  = OgImages::directory()['path'];
check( 'file written with a hash in the name', 1 === preg_match( '/^post-10-[0-9a-f]{10}\.jpg$/', $data['file'] ) && is_file( "$dir/{$data['file']}" ), $data );
is_same( 'hash of the content', substr( sha1_file( "$dir/{$data['file']}" ), 0, 10 ), substr( $data['file'], 8, 10 ) );
is_same( 'resolver uses the derivative', 'https://example.test/up/uxstudio-seo/og/' . $data['file'], $og_url() );
$queries = $GLOBALS['wpdb']->log;
$og_url();
is_same( 'no SQL for reading', $queries, $GLOBALS['wpdb']->log );
$mtime = filemtime( "$dir/{$data['file']}" );
is_same( 'nothing changed: same file', $data['file'], OgImages::build( 'post:10' )['file'] );

Meta::update( 'post', 10, array( 'og' => array( 'focal' => array( 0.0, 0.5 ) ) ) );
$second = OgImages::build( 'post:10' );
check( 'focal point gives a new address', $second['file'] !== $data['file'] );
check( 'old file stays for the grace period', is_file( "$dir/{$data['file']}" ) );
is_same( 'nothing deleted yet', 0, OgImages::cleanup( time() + 29 * DAY_IN_SECONDS ) );
is_same( 'deleted after it', 1, OgImages::cleanup( time() + 31 * DAY_IN_SECONDS ) );
check( 'current file stays', is_file( "$dir/{$second['file']}" ) && ! is_file( "$dir/{$data['file']}" ) );

// Another source than the derivative was made from: the original until rebuilt.
$GLOBALS['t']['files'][151] = picture( 'other.jpg', 1400, 800 );
$GLOBALS['t']['meta']['post'][10]['_thumbnail_id'] = 151;
delete_metadata( 'post', 10, '_uxstudio_seo_og_cache' );
is_same( 'changed featured image falls back', 'https://example.test/img/151.jpg', $og_url() );

// Template for pages without an image.
$GLOBALS['t']['posts'][11] = new WP_Post( array( 'ID' => 11, 'post_title' => 'Bez obrázku', 'post_author' => 3 ) );
is_same( 'no image, template off', array(), OgImages::build( 'post:11' ) );
is_same( 'source: none', 'none', OgImages::source( Context::for_post( 11 ) )['source'] );
if ( '' !== $font && Fonts::supported() ) {
	update_option( Config::OPTION, array( 'social' => array( 'template' => array( 'enabled' => true, 'layout' => 'plain' ) ) ) );
	is_same( 'source: template', 'template', OgImages::source( Context::for_post( 11 ) )['source'] );
	$tpl = OgImages::build( 'post:11' );
	is_same( 'template kind', 'template', $tpl['kind'] ?? '' );
	is_same( 'resolver uses the generated image', $tpl['url'], ( new Resolver( Context::for_post( 11 ) ) )->image()['url'] );
	Meta::update( 'post', 11, array( 'title' => 'Jiný titulek' ) );
	check( 'new title, new image', OgImages::build( 'post:11' )['file'] !== $tpl['file'] );
}

// Checks.
$codes = static fn ( array $checks ): array => array_column( $checks, 'code' );
is_same( 'good image', array(), OgImages::checks( array( 'width' => 1200, 'height' => 630 ), 100000 ) );
is_same( 'small, odd, heavy', array( 'too_small', 'ratio', 'heavy' ), $codes( OgImages::checks( array( 'width' => 400, 'height' => 400 ), 400000 ) ) );
is_same( 'missing', array( 'missing' ), $codes( OgImages::checks( null ) ) );

// Pages without an object are read from the runtime.
add_filter( 'uxstudio_seo_runtime', array( Store::class, 'runtime' ) );
Store::set( 'archive:book', Store::IMAGE, array( 'url' => 'u', 'width' => 1200, 'height' => 630, 'type' => 'image/jpeg', 'kind' => 'template', 'from' => '', 'file' => 'f' ) );
is_same( 'archive image from the runtime', 'u', ( new Resolver( Context::for_archive( 'book' ) ) )->image()['url'] ?? '' );
done();
