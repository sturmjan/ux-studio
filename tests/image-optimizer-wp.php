<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Image Optimizer against a real WordPress (PLAN.md 41): every rule that protects the pictures.
 * Creates its own attachments and removes them. Use a disposable site:
 *
 *   wp eval-file tests/image-optimizer-wp.php
 *
 * @package UxStudio
 */

// phpcs:disable

use UxStudio\Modules\ImageOptimizer\Files;
use UxStudio\Modules\ImageOptimizer\HtaccessDelivery;
use UxStudio\Modules\ImageOptimizer\Module;
use UxStudio\Modules\ImageOptimizer\Optimizer;
use UxStudio\Modules\ImageOptimizer\PictureDelivery;
use UxStudio\Modules\ImageOptimizer\UnusedScanner;

require_once ABSPATH . 'wp-admin/includes/image.php';
// The test drives the optimizer itself, whatever the site has set for new uploads.
remove_all_filters( 'wp_generate_attachment_metadata', 20 );

$failed = 0;
$ok     = static function ( string $name, $condition, $info = '' ) use ( &$failed ) {
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $name . ( $condition || '' === $info ? '' : ' [' . ( is_string( $info ) ? $info : wp_json_encode( $info ) ) . ']' ) . PHP_EOL;
	$failed += $condition ? 0 : 1;
};

$uploads = wp_upload_dir();
$dir     = $uploads['path'];
$made    = array();

/** A photo-like picture: smooth gradients with a little noise. */
$picture = static function ( int $w, int $h, int $seed = 1 ) {
	mt_srand( $seed );
	$image = imagecreatetruecolor( $w, $h );
	for ( $x = 0; $x < $w; $x += 2 ) {
		for ( $y = 0; $y < $h; $y += 2 ) {
			$n = mt_rand( 0, 20 );
			imagefilledrectangle( $image, $x, $y, $x + 1, $y + 1, imagecolorallocate( $image, ( $x + $n ) % 256, ( $y + $n ) % 256, ( $seed * 40 + $n ) % 256 ) );
		}
	}
	return $image;
};
$attach = static function ( string $file, string $mime ) use ( &$made ) {
	$id = wp_insert_attachment( array( 'post_mime_type' => $mime, 'post_title' => wp_basename( $file ), 'post_status' => 'inherit' ), $file );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	$made[] = $id;
	return $id;
};
$jpeg = static function ( string $name, int $w = 900, int $h = 600, int $q = 97, int $seed = 1 ) use ( $dir, $picture, $attach ) {
	imagejpeg( $picture( $w, $h, $seed ), $dir . '/' . $name, $q );
	return $attach( $dir . '/' . $name, 'image/jpeg' );
};

$stored_modules = get_option( 'uxstudio_active_modules' );
$mk             = static function ( array $settings = array() ) {
	$meta = json_decode( (string) file_get_contents( UXSTUDIO_PATH . 'includes/Modules/ImageOptimizer/meta.json' ), true );
	$m    = new Module( 'image-optimizer', $meta );
	$m->save_settings( $settings + array( 'quality' => 82, 'max_width' => 0, 'convert_to_webp' => true, 'convert_to_avif' => false, 'delivery_mode' => 'off', 'auto_optimize' => false ) );
	return $m;
};
$module    = $mk();
$optimizer = new Optimizer();
$run       = static function ( int $id, int $max = 0, array $opts = array() ) use ( $optimizer ) {
	clearstatcache();
	return $optimizer->optimize( $id, 82, true, $max, false, $opts );
};

// ---- naming: photo.jpg and photo.png never share a copy ------------------------------------------
$a  = $jpeg( 'uxt-photo.jpg' );
imagepng( $picture( 900, 600, 3 ), $dir . '/uxt-photo.png' );
$b  = $attach( $dir . '/uxt-photo.png', 'image/png' );
$ra = $run( $a );
$rb = $run( $b );
$ok( 'jpg optimized', ! is_wp_error( $ra ) && $ra['webp_done'], is_wp_error( $ra ) ? $ra->get_error_message() : $ra );
$ok( 'png optimized', ! is_wp_error( $rb ) && $rb['webp_done'], is_wp_error( $rb ) ? $rb->get_error_message() : $rb );
$ok( 'separate copies', is_file( $dir . '/uxt-photo.jpg.webp' ) && is_file( $dir . '/uxt-photo.png.webp' ) && md5_file( $dir . '/uxt-photo.jpg.webp' ) !== md5_file( $dir . '/uxt-photo.png.webp' ) );
$ok( 'backup uses the new name', is_file( $dir . '/uxt-photo.uxs-original.jpg' ) );
$ok( 'no temporary files left', ! glob( $dir . '/*.uxs-tmp' ) );
$ok( 'backups are closed to visitors', false !== strpos( (string) file_get_contents( $uploads['basedir'] . '/.htaccess' ), 'uxs-(original|previous)' ) );

// ---- optimize again does not degrade --------------------------------------------------------------
$first = md5_file( $dir . '/uxt-photo.jpg' );
$run( $a );
$run( $a );
$ok( 'optimize again gives the same bytes', md5_file( $dir . '/uxt-photo.jpg' ) === $first );

$nb = $jpeg( 'uxt-nobackup.jpg', 900, 600, 97, 5 );
$run( $nb, 0, array( 'backup' => false ) );
$once = md5_file( $dir . '/uxt-nobackup.jpg' );
$run( $nb, 0, array( 'backup' => false ) );
$run( $nb );
$ok( 'without backup the file is never encoded twice', md5_file( $dir . '/uxt-nobackup.jpg' ) === $once );

// ---- a bigger output is thrown away ----------------------------------------------------------------
$low    = $jpeg( 'uxt-low.jpg', 900, 600, 20, 7 );
$before = md5_file( $dir . '/uxt-low.jpg' );
$run( $low );
$ok( 'bigger JPEG thrown away', md5_file( $dir . '/uxt-low.jpg' ) === $before );
$copy = Files::find_copy( $dir . '/uxt-low.jpg', 'webp' );
$ok( 'a copy is only kept when smaller', null === $copy || filesize( $copy ) < filesize( $dir . '/uxt-low.jpg' ) );

// ---- restore ----------------------------------------------------------------------------------------
$c        = $jpeg( 'uxt-restore.jpg', 900, 600, 97, 9 );
$original = md5_file( $dir . '/uxt-restore.jpg' );
$run( $c, 400 );
$meta = wp_get_attachment_metadata( $c );
$ok( 'resize updates the metadata', 400 === (int) $meta['width'], $meta['width'] );
$optimizer->restore( $c );
clearstatcache();
$meta = wp_get_attachment_metadata( $c );
$ok( 'restore brings the original back', md5_file( $dir . '/uxt-restore.jpg' ) === $original );
$ok( 'restore updates the metadata', 900 === (int) $meta['width'], $meta['width'] );
$ok( 'restore removes the copies', null === Files::find_copy( $dir . '/uxt-restore.jpg', 'webp' ) );

// ---- backups made by the previous version ("-original") -----------------------------------------------------
$z = $jpeg( 'uxt-legacy.jpg', 900, 600, 97, 41 );
copy( $dir . '/uxt-legacy.jpg', $dir . '/uxt-legacy-original.jpg' );
update_post_meta( $z, Optimizer::META_OPTIMIZED_SIZE, 1 );
$optimizer->restore( $z );
wp_delete_attachment( $z, true );
$ok( 'an old backup goes away with the attachment, also after restore', ! is_file( $dir . '/uxt-legacy-original.jpg' ) );

$y = $jpeg( 'uxt-again.jpg', 900, 600, 97, 42 );
$run( $y );
$optimizer->restore( $y );
imagejpeg( $picture( 500, 500, 43 ), $dir . '/uxt-again.jpg', 97 );
$run( $y );
$size = getimagesize( $dir . '/uxt-again.jpg' );
$ok( 'replaced after restore: the new image wins', 500 === $size[0], $size[0] );

// ---- a real "-original" upload is not a backup ------------------------------------------------------
$real = $jpeg( 'uxt-own-original.jpg', 300, 200, 90, 11 );
$d    = $jpeg( 'uxt-own.jpg', 900, 600, 97, 12 );
$mine = md5_file( $dir . '/uxt-own.jpg' );
$ok( 'no backup reported', ! $optimizer->has_backup( $d ) );
$run( $d );
$optimizer->restore( $d );
$ok( 'restore returns this image, not the other upload', md5_file( $dir . '/uxt-own.jpg' ) === $mine );
wp_delete_attachment( $d, true );
$ok( 'deleting keeps the other upload', is_file( $dir . '/uxt-own-original.jpg' ) );

// ---- old style copies ---------------------------------------------------------------------------------
$e = $jpeg( 'uxt-old.jpg', 600, 400, 90, 13 );
file_put_contents( $dir . '/uxt-old.webp', 'x' );
$ok( 'old copy is found', $dir . '/uxt-old.webp' === Files::find_copy( $dir . '/uxt-old.jpg', 'webp' ) );
imagewebp( $picture( 100, 100, 2 ), $dir . '/uxt-shared.webp' );
$attach( $dir . '/uxt-shared.webp', 'image/webp' );
$s = $jpeg( 'uxt-shared.jpg', 600, 400, 97, 14 );
$run( $s );
wp_delete_attachment( $s, true );
$ok( 'an uploaded WebP of the same name survives', is_file( $dir . '/uxt-shared.webp' ) );
wp_delete_attachment( $e, true );
$ok( 'delete removes the old copy', ! is_file( $dir . '/uxt-old.webp' ) );

// ---- replaced image ------------------------------------------------------------------------------------
$f = $jpeg( 'uxt-replaced.jpg', 900, 600, 97, 15 );
$run( $f );
imagejpeg( $picture( 500, 500, 16 ), $dir . '/uxt-replaced.jpg', 97 );
$new = md5_file( $dir . '/uxt-replaced.jpg' );
$run( $f );
$size = getimagesize( $dir . '/uxt-replaced.jpg' );
$ok( 'a replaced image is not overwritten by the old backup', 500 === $size[0], $size[0] );
$ok( 'its backup is the new file, the old one is kept aside', md5_file( $dir . '/uxt-replaced.uxs-original.jpg' ) === $new && is_file( $dir . '/uxt-replaced.uxs-previous.jpg' ) );

// ---- animation and orientation -------------------------------------------------------------------------
$frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
file_put_contents( $dir . '/uxt-anim.gif', "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF" . $frame . $frame . "\x3B" );
$g      = $attach( $dir . '/uxt-anim.gif', 'image/gif' );
$before = md5_file( $dir . '/uxt-anim.gif' );
$r      = $run( $g );
$ok( 'animation is skipped', is_wp_error( $r ) && 'uxstudio_skipped' === $r->get_error_code() && md5_file( $dir . '/uxt-anim.gif' ) === $before );

$h = $jpeg( 'uxt-rotated.jpg', 600, 300, 97, 17 );
// Add EXIF orientation 6 (turn 90 degrees clockwise) after the metadata was generated.
$exif = "Exif\0\0II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0";
$data = file_get_contents( $dir . '/uxt-rotated.jpg' );
file_put_contents( $dir . '/uxt-rotated.jpg', substr( $data, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $data, 2 ) );
$run( $h, 0, array( 'thumbnails' => false ) );
clearstatcache();
$copy = Files::find_copy( $dir . '/uxt-rotated.jpg', 'webp' );
$size = $copy ? getimagesize( $copy ) : array( 0, 0 );
$ok( 'the copy is turned upright', 300 === $size[0] && 600 === $size[1], $size );

// ---- transparency and PNG -> JPEG -----------------------------------------------------------------------
$png = $picture( 600, 400, 19 );
imagealphablending( $png, false );
imagesavealpha( $png, true );
imagesetpixel( $png, 301, 201, imagecolorallocatealpha( $png, 0, 0, 0, 127 ) );
imagepng( $png, $dir . '/uxt-dot.png' );
$i = $attach( $dir . '/uxt-dot.png', 'image/png' );
$run( $i, 0, array( 'png_to_jpg' => true ) );
$ok( 'one transparent pixel keeps the PNG', 'image/png' === get_post_mime_type( $i ) );

// ---- picture tag -------------------------------------------------------------------------------------
$tag = ( new PictureDelivery() )->wrap( '<img src="' . $uploads['url'] . '/uxt-photo.jpg" alt="">' );
$ok( 'picture tag points to the new name', false !== strpos( $tag, 'uxt-photo.jpg.webp' ), $tag );

// ---- review findings ------------------------------------------------------------------------------------------
$k = $jpeg( 'uxt-stray.jpg', 600, 400, 97, 31 );
imagejpeg( $picture( 200, 200, 32 ), $dir . '/uxt-stray.uxs-original.jpg', 90 );
$run( $k );
$size = getimagesize( $dir . '/uxt-stray.jpg' );
$ok( 'a stray backup of a deleted image is not used', 600 === $size[0], $size[0] );

$l = $jpeg( 'uxt-regen.jpg', 900, 600, 97, 33 );
$run( $l );
$thumb = $dir . '/uxt-regen-150x150.jpg';
imagejpeg( $picture( 150, 150, 34 ), $thumb, 97 );
$run( $l );
clearstatcache();
$c1 = imagecolorat( imagecreatefromjpeg( $thumb ), 75, 75 );
$ref = $picture( 150, 150, 34 );
$c2 = imagecolorat( $ref, 75, 75 );
$ok( 'a regenerated thumbnail is not replaced by its old backup', abs( ( $c1 & 0xFF ) - ( $c2 & 0xFF ) ) < 30, array( $c1 & 0xFF, $c2 & 0xFF ) );

$m = $jpeg( 'uxt-crash.jpg', 900, 600, 97, 35 );
$run( $m, 0, array( 'backup' => false ) );
$done = get_post_meta( $m, Optimizer::META_THUMB_PRINTS, true );
$ok( 'finished thumbnails are recorded one by one', is_array( $done ) && count( $done ) >= 3, $done );

$gif = imagecreate( 300, 200 );
imagecolorallocate( $gif, 200, 30, 30 );
imagegif( $gif, $dir . '/uxt-static.gif' );
$n = $attach( $dir . '/uxt-static.gif', 'image/gif' );
$ok( 'a static GIF is processed', ! is_wp_error( $run( $n ) ) );

file_put_contents( $dir . '/uxt-anim.webp', 'RIFF' . pack( 'V', 100 ) . 'WEBPVP8X' . pack( 'V', 10 ) . "\x22" . str_repeat( "\0", 9 ) . 'ICCP' . str_repeat( 'x', 200 ) . 'ANIM' );
$ok( 'animated WebP with a profile is recognised', \UxStudio\Modules\ImageOptimizer\Inspector::is_animated( $dir . '/uxt-anim.webp', 'image/webp' ) );
unlink( $dir . '/uxt-anim.webp' );

$delivery = new PictureDelivery();
$delivery->register();
$img      = '<img src="' . $uploads['url'] . '/uxt-photo.jpg" alt="">';
$hand     = '<picture><source media="(max-width:600px)" srcset="m.jpg">' . $img . '</picture>';
$html     = wp_filter_content_tags( $delivery->mark_pictures( $hand . '<p>' . $img . '</p>' ) );
$ok( 'an existing picture is not nested, a plain image is wrapped', 2 === substr_count( $html, '<picture' ) && false === strpos( $html, 'data-uxs-picture' ), $html );

// ---- unused images and custom fields ----------------------------------------------------------------------
$acf  = $jpeg( 'uxt-acf.jpg', 100, 100, 90, 21 );
$gal  = $jpeg( 'uxt-gallery.jpg', 100, 100, 90, 22 );
$ele  = $jpeg( 'uxt-elementor.jpg', 100, 100, 90, 23 );
$free = $jpeg( 'uxt-free.jpg', 100, 100, 90, 24 );
$post = wp_insert_post( array( 'post_title' => 'uxt', 'post_status' => 'publish' ) );
update_post_meta( $post, 'hero', $acf );
update_post_meta( $post, '_hero', 'field_abc123' );
update_post_meta( $post, '_product_image_gallery', (string) $gal );
update_post_meta( $post, '_elementor_data', wp_slash( '[{"settings":{"image":{"url":"x","id":' . $ele . '}}}]' ) );
$unused = ( new UnusedScanner() )->unused_ids( true );
$ok( 'ACF, gallery and Elementor images count as used', ! array_intersect( array( $acf, $gal, $ele ), $unused ), array_intersect( array( $acf, $gal, $ele ), $unused ) );
$ok( 'an unreferenced image is still found', in_array( $free, $unused, true ) );
wp_delete_post( $post, true );

// ---- bulk: a crash costs a try, not the run; stop works ----------------------------------------------------
delete_option( 'uxstudio_io_lock' );
$j = $jpeg( 'uxt-bulk.jpg', 600, 400, 97, 25 );
update_option( 'uxstudio_io_queue', array( $g, $j ), false );
update_option( 'uxstudio_io_total', 2, false );
update_option( 'uxstudio_io_backup', 1, false );
update_option( 'uxstudio_io_current', array( 'id' => $g, 'tries' => 3 ), false );
delete_option( 'uxstudio_io_errors' );
wp_clear_scheduled_hook( 'uxstudio_io_process_batch' );
$status = $module->bulk_status();
$ok( 'a stalled run is scheduled again', (bool) wp_next_scheduled( 'uxstudio_io_process_batch' ) );
$module->process_batch();
$status = $module->bulk_status();
$ok( 'the run finishes', ! $status['running'], $status );
$ok( 'the crashing image is reported', 1 === $status['failed'] && $g === $status['errors'][0]['id'], $status );
$ok( 'the next image is processed', '' !== (string) get_post_meta( $j, Optimizer::META_OPTIMIZED_SIZE, true ) );
update_option( 'uxstudio_io_queue', array( $j ), false );
$ok( 'stop empties the queue', false === $module->bulk_cancel()['running'] );
$queued = $module->bulk_start();
$ok( 'a skipped image is not queued again', ! in_array( $g, (array) get_option( 'uxstudio_io_queue', array() ), true ) );
$module->bulk_cancel();

// ---- delivery over HTTP ---------------------------------------------------------------------------------------
$module = $mk( array( 'delivery_mode' => 'htaccess' ) );
$ok( 'rules written', ( new HtaccessDelivery() )->is_current() );
$test = $module->delivery_test();
$ok( 'delivery test passes on this server', $test['ok'], $test );
$fetch = static function ( string $url, string $accept ) {
	$r = wp_remote_get( $url, array( 'headers' => array( 'Accept' => $accept ) ) );
	return array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_header( $r, 'content-type' ) );
};
$ok( 'new name delivered', array( 200, 'image/webp' ) === $fetch( $uploads['url'] . '/uxt-photo.jpg', 'image/webp' ) );
file_put_contents( $dir . '/uxt-free.webp', file_get_contents( $dir . '/uxt-photo.jpg.webp' ) );
$ok( 'old name still delivered', array( 200, 'image/webp' ) === $fetch( $uploads['url'] . '/uxt-free.jpg', 'image/webp' ) );
unlink( $dir . '/uxt-free.webp' );
$ok( 'backup is forbidden', 403 === $fetch( $uploads['url'] . '/uxt-photo.uxs-original.jpg', '*/*' )[0] );
$both = $mk( array( 'delivery_mode' => 'htaccess', 'convert_to_avif' => true ) );
if ( Optimizer::supports_avif() ) {
	$test = $both->delivery_test();
	$ok( 'delivery test passes with AVIF', $test['ok'] && 3 === count( $test['checks'] ), $test );
}
$mk( array( 'delivery_mode' => 'off' ) );
$ok( 'switching off removes the block', ! ( new HtaccessDelivery() )->is_active() );

// ---- cleanup ----------------------------------------------------------------------------------------------------
foreach ( $made as $id ) {
	if ( get_post( $id ) ) {
		$optimizer->delete_extras( $id );
		wp_delete_attachment( $id, true );
	}
}
// Only what this module writes: some local set-ups keep the WordPress thumbnails on delete even without plugins.
$left = array_filter( (array) glob( $dir . '/uxt-*' ), static fn( $f ) => (bool) preg_match( '/\.uxs-|-original\.|\.(webp|avif)$/', $f ) && ! str_contains( $f, 'uxt-own-original' ) );
$ok( 'no backups or copies are left behind', ! $left, array_values( $left ) );
array_map( 'unlink', (array) glob( $dir . '/uxt-*' ) );
foreach ( array( 'uxstudio_io_queue', 'uxstudio_io_total', 'uxstudio_io_backup', 'uxstudio_io_current', 'uxstudio_io_errors', 'uxstudio_io_lock' ) as $option ) {
	delete_option( $option );
}
wp_clear_scheduled_hook( 'uxstudio_io_process_batch' );

echo PHP_EOL . ( $failed ? $failed . ' FAILED' : 'ALL PASSED' ) . PHP_EOL;
exit( $failed ? 1 : 0 );
