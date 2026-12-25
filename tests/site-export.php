<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Standalone test of the ux1-site export: files and manifest, custom fields, no secrets (docs/UX1-SITE.md).
 *
 *   php tests/site-export.php
 *
 * Needs no WordPress and no database. Exits non-zero when any case fails.
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
require_once dirname( __DIR__ ) . '/includes/Autoloader.php';
define( 'UXSTUDIO_PATH', dirname( __DIR__ ) . '/' );
\UxStudio\Autoloader::register();

use UxStudio\Core\Bundle\Site\SiteFields;
use UxStudio\Core\Bundle\Site\SiteModules;
use UxStudio\Core\Bundle\Site\SiteWriter;

$options = array(
	'uxstudio_active_modules'   => array( 'top-bar', 'white-label' ),
	'uxstudio_top_bar'          => array( 'interval' => 5, 'api_key' => 'PLACEHOLDER_KEY', 'nested' => array( 'client_secret' => 'PLACEHOLDER_NESTED' ), 'turnstile_site_key' => 'public' ),
	'uxstudio_secret_something' => 'PLACEHOLDER_OPTION',
);
function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }

$wpdb = new class() {
	public $prefix = 'wp_';
	public $posts = 'wp_posts';
	public $options = 'wp_options';
	public function get_results() { return array(); }
	public function get_col() { return array( 'uxstudio_secret_something' ); }
	public function get_var() { return null; }
	public function prepare( $query ) { return $query; }
	public function esc_like( $text ) { return $text; }
};

$failures = 0;
$assert   = static function ( string $name, bool $ok ) use ( &$failures ): void {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	$failures += $ok ? 0 : 1;
};

$dir = sys_get_temp_dir() . '/uxstudio-site-' . bin2hex( random_bytes( 6 ) );
$out = new SiteWriter( $dir );
( new SiteModules( $out ) )->export();
$out->record( 'content', array( 'id' => 1 ) );
$out->note( 'thing', 'Reason.', 2 );
$out->note( 'thing', 'Reason.', 3 );
$result   = $out->finish( array( 'url' => 'https://example.test/' ) );
$manifest = json_decode( (string) file_get_contents( $dir . '/manifest.json' ), true );
$all      = '';
foreach ( glob( $dir . '/*' ) as $file ) {
	$all .= (string) file_get_contents( $file );
}
$assert( 'manifest names the format', 'ux1-site' === $manifest['format'] && 1 === $manifest['schema_version'] );
$assert( 'checksums match', hash_file( 'sha256', $dir . '/content.ndjson' ) === $manifest['files']['content.ndjson']['sha256'] );
$assert( 'no secret value is written', false === strpos( $all, 'PLACEHOLDER' ) );
$assert( 'public key stays', false !== strpos( $all, '"turnstile_site_key":"public"' ) );
$items = array_column( $result['report'], 'item' );
$assert( 'secrets are named', ! array_diff( array( 'secret:top-bar.api_key', 'secret:top-bar.client_secret', 'secret:something' ), $items ) );
$assert( 'module without a counterpart is reported', in_array( 'module:white-label', $items, true ) );
$assert( 'counts add up', 5 === array_column( $result['report'], 'count', 'item' )['thing'] );
try {
	new SiteWriter( $dir );
	$assert( 'a used directory is refused', false );
} catch ( \RuntimeException $e ) {
	$assert( 'a used directory is refused', true );
}
array_map( 'unlink', glob( $dir . '/*' ) );
rmdir( $dir );

$fields = new SiteFields();
$prop   = new ReflectionProperty( SiteFields::class, 'defs' );
$prop->setAccessible( true );
$sub = array( 'name' => 'title', 'label' => 'Title', 'type' => 'text' );
$prop->setValue( $fields, array( 'field_r' => array( 'name' => 'rows', 'label' => 'Rows', 'type' => 'repeater', 'sub' => array( $sub ), 'sub_of' => false ) ) );
$read = $fields->read(
	'page',
	array(
		'rows'          => array( '2' ),
		'_rows'         => array( 'field_r' ),
		'rows_0_title'  => array( 'A' ),
		'_rows_0_title' => array( 'field_t' ),
		'rows_1_title'  => array( 'B' ),
		'_rows_1_title' => array( 'field_t' ),
		'color'         => array( 'red' ),
		'_private'      => array( 'x' ),
	)
);
$assert( 'repeater is read and its rows are not repeated', array( 'rows' => array( array( 'title' => 'A' ), array( 'title' => 'B' ) ), 'color' => 'red' ) === $read );
$assert( 'hidden meta is counted', isset( $fields->hidden['_private'] ) );

$prop->setValue( $fields, array(
	'field_p' => array( 'name' => 'gate', 'label' => 'Gate', 'type' => 'password', 'sub_of' => false ),
	'field_g' => array( 'name' => 'mail', 'label' => 'Mail', 'type' => 'group', 'sub' => array( array( 'name' => 'smtp_pwd', 'label' => 'P', 'type' => 'text' ), array( 'name' => 'host', 'label' => 'H', 'type' => 'text' ) ), 'sub_of' => false ),
) );
$read = $fields->read(
	'page',
	array(
		'gate'       => array( 'PLACEHOLDER_A' ),
		'_gate'      => array( 'field_p' ),
		'mail'       => array( '' ),
		'_mail'      => array( 'field_g' ),
		'mail_host'  => array( 'h' ),
		'stripe_key' => array( 'PLACEHOLDER_B' ),
		'auth_salt'  => array( 'PLACEHOLDER_C' ),
		'config'     => array( serialize( array( 'api_key' => 'PLACEHOLDER_D', 'title' => 't' ) ) ),
		'author'     => array( 'me' ),
	)
);
$assert( 'secret fields and meta are left out', false === strpos( json_encode( $read ), 'PLACEHOLDER' ) && 'me' === $read['author'] && array( 'host' => 'h' ) === $read['mail'] && array( 'title' => 't' ) === $read['config'] );
$assert( 'skipped secrets are named', isset( $fields->secrets['gate'], $fields->secrets['stripe_key'], $fields->secrets['config.api_key'] ) );
$assert( 'a public site key is not a secret', ! SiteFields::is_secret( 'turnstile_site_key' ) && SiteFields::is_secret( 'smtp_pass' ) );
$object = SiteFields::decode( 'O:8:"stdClass":1:{s:1:"a";i:1;}' );
$assert( 'objects are never instantiated', ! is_object( $object ) );

function esc_url( $url ) { return $url; }
function esc_html( $text ) { return htmlspecialchars( $text ); }
function wpautop( $text ) { return "<p>{$text}</p>"; }
$export = ( new ReflectionClass( \UxStudio\Core\Bundle\Site\SiteExport::class ) )->newInstanceWithoutConstructor();
$method = new ReflectionMethod( $export, 'bricks' );
$method->setAccessible( true );
$html = $method->invoke(
	$export,
	array(
		array( 'name' => 'heading', 'settings' => array( 'text' => 'Title', 'tag' => 'h1' ) ),
		array( 'name' => 'text-basic', 'settings' => array( 'text' => 'Body' ) ),
		array( 'name' => 'image', 'settings' => array( 'image' => array( 'url' => 'https://example.test/a.jpg' ) ) ),
	)
);
$assert( 'texts and images of a Bricks page move', false !== strpos( $html, '<h1>Title</h1>' ) && false !== strpos( $html, '<p>Body</p>' ) && false !== strpos( $html, 'a.jpg' ) );

$inner = ( new ReflectionClass( \UxStudio\Core\Bundle\Site\SiteExport::class ) )->newInstanceWithoutConstructor();
$guard = new ReflectionMethod( $inner, 'protected_file' );
$guard->setAccessible( true );
$base = sys_get_temp_dir() . '/uxstudio-uploads-' . bin2hex( random_bytes( 6 ) );
mkdir( $base . '/closed/2026', 0700, true );
file_put_contents( $base . '/closed/.htaccess', "Require all denied\n" );
file_put_contents( $base . '/.htaccess', "<Files *.php>\ndeny from all\n</Files>\n" );
$is = static fn( string $file ): bool => $guard->invoke( $inner, $file, $base );
$assert( 'protected folders are recognised', $is( 'closed/2026/a.zip' ) && $is( 'woocommerce_uploads/2026/a.zip' ) && $is( 'edd/a.pdf' ) && $is( '/srv/private/a.pdf' ) );
$assert( 'a rule for PHP files only does not close the uploads', ! $is( '2026/01/a.jpg' ) );
unlink( $base . '/closed/.htaccess' );
unlink( $base . '/.htaccess' );
rmdir( $base . '/closed/2026' );
rmdir( $base . '/closed' );
rmdir( $base );

$types = array();
foreach ( array( 'post' => array( true, true ), 'testimonial' => array( false, false ), 'kept' => array( false, false ), 'nf_sub' => array( true, false ), 'gone' => null ) as $name => $flags ) {
	if ( null !== $flags ) {
		$types[ $name ] = (object) array( 'publicly_queryable' => $flags[0], 'public' => $flags[0], '_builtin' => $flags[1], 'hierarchical' => false, 'has_archive' => false, 'labels' => (object) array( 'name' => $name, 'singular_name' => $name ) );
	}
}
function get_post_type_object( $name ) { global $types; return $types[ $name ] ?? null; }
function post_type_supports() { return false; }
$wpdb = new class() {
	public $posts = 'wp_posts';
	public function get_results() { return array_map( static fn( string $type ) => (object) array( 'post_type' => $type, 'n' => 1 ), array( 'post', 'testimonial', 'kept', 'nf_sub', 'feedback', 'gone' ) ); }
};
$dir    = sys_get_temp_dir() . '/uxstudio-site-' . bin2hex( random_bytes( 6 ) );
$writer = new SiteWriter( $dir );
foreach ( array( 'out' => $writer, 'keep' => array( 'kept', 'nf_sub' ) ) as $property => $value ) {
	$set = new ReflectionProperty( $inner, $property );
	$set->setAccessible( true );
	$set->setValue( $inner, $value );
}
$method = new ReflectionMethod( $inner, 'post_types' );
$method->setAccessible( true );
$found = $method->invoke( $inner );
$assert( 'only public and explicitly kept types are exported', array( 'post', 'kept' ) === array_keys( $found ) && false === $found['kept']['public'] );
$writer->finish( array() );
array_map( 'unlink', glob( $dir . '/*' ) );
rmdir( $dir );

exit( $failures ? 1 : 0 );
