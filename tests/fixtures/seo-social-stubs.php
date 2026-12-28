<?php
/**
 * More WordPress stand-ins for the tests of the sharing images and the refresh. Not a test.
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/seo-stubs.php';

define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['t']['tmp']   = str_replace( '\\', '/', sys_get_temp_dir() ) . '/uxs-og-' . getmypid();
$GLOBALS['t']['files'] = array();
$GLOBALS['t']['log']   = array();
$GLOBALS['t']['http']  = array();
@mkdir( $GLOBALS['t']['tmp'] . '/src', 0777, true );
register_shutdown_function( static function (): void {
	$walk = static function ( string $dir ) use ( &$walk ): void {
		foreach ( (array) glob( $dir . '/*' ) as $f ) { is_dir( $f ) ? $walk( $f ) : @unlink( $f ); }
		@rmdir( $dir );
	};
	$walk( $GLOBALS['t']['tmp'] );
} );

function wp_upload_dir() { return array( 'basedir' => $GLOBALS['t']['tmp'], 'baseurl' => 'https://example.test/up' ); }
function get_attached_file( $id ) { return $GLOBALS['t']['files'][ (int) $id ] ?? ''; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function sanitize_file_name( $f ) { return preg_replace( '/[^A-Za-z0-9._\-]/', '-', $f ); }
function has_action( $h, $cb = false ) { return has_filter( $h ); }
function get_post_types( $args = array(), $output = 'names' ) { return array( 'post' => 'post', 'page' => 'page' ); }
function get_site_transient( $k ) { return false; }
function sanitize_url( $u ) { return $u; }
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['t']['log'][]  = str_contains( $url, 'facebook' ) ? 'facebook ' . $args['body']['id'] : 'indexnow ' . implode( ',', json_decode( $args['body'], true )['urlList'] );
	$GLOBALS['t']['http'][] = array( $url, $args );
	if ( str_contains( $url, 'facebook' ) ) {
		return $GLOBALS['t']['fb'] ?? array( 'code' => 200, 'body' => json_encode( array( 'title' => 'Seen by Facebook', 'image' => array( array( 'url' => 'https://example.test/x.jpg' ) ) ) ) );
	}
	return array( 'code' => 202, 'body' => '' );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

/** A picture: left third red, middle green, right third blue (or random noise). */
function picture( string $name, int $w, int $h, string $format = 'jpeg', bool $noise = false ): string {
	$img = imagecreatetruecolor( $w, $h );
	imagealphablending( $img, false );
	imagesavealpha( $img, true );
	if ( 'alpha' === $format ) {
		imagefill( $img, 0, 0, imagecolorallocatealpha( $img, 0, 0, 0, 127 ) );
		$format = 'png';
	} else {
		foreach ( array( array( 255, 0, 0 ), array( 0, 255, 0 ), array( 0, 0, 255 ) ) as $i => $c ) {
			imagefilledrectangle( $img, (int) ( $w * $i / 3 ), 0, (int) ( $w * ( $i + 1 ) / 3 ) - 1, $h, imagecolorallocate( $img, ...$c ) );
		}
	}
	if ( $noise ) {
		mt_srand( 5 );
		for ( $y = 0; $y < $h; $y += 2 ) {
			for ( $x = 0; $x < $w; $x += 2 ) {
				imagefilledrectangle( $img, $x, $y, $x + 1, $y + 1, mt_rand( 0, 0xFFFFFF ) );
			}
		}
	}
	$path = $GLOBALS['t']['tmp'] . '/src/' . $name;
	$fn   = 'image' . $format;
	$fn( $img, $path );
	return $path;
}

/** The activity log also inserts rows. */
function current_time( $f ) { return gmdate( 'Y-m-d H:i:s' ); }
$GLOBALS['wpdb'] = new class() {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $users = 'wp_users', $term_taxonomy = 'wp_term_taxonomy', $last_error = '';
	public $log = array();
	public $index_fp = '';
	public function prepare( $sql, ...$args ) { $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args; return $sql . ' -- ' . json_encode( $args ); }
	public function query( $sql ) { $this->log[] = $sql; return 1; }
	public function insert( $table, $row, $f = null ) { $this->log[] = 'INSERT ' . $table; return 1; }
	public function delete( $table, $where, $f = null ) { $this->log[] = 'DELETE ' . $table . ' ' . json_encode( $where ); return 1; }
	public function get_col( $sql ) { return array(); }
	public function get_var( $sql ) { return str_contains( $sql, 'og_fingerprint' ) ? $this->index_fp : ''; }
};
