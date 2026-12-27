<?php
/**
 * With the master switch off (and with another SEO plugin active) no output hook is registered.
 * Needs no WordPress: php tests/seo-output-off.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Core\Settings;
use UxStudio\Seo\Bootstrap;
use UxStudio\Seo\Config;
use UxStudio\Seo\Head\MetaPart;
use UxStudio\Seo\Parts;

$output_hooks = array( 'pre_get_document_title', 'wp_robots', 'wp_head', 'jetpack_enable_open_graph', 'save_post', 'wp_after_insert_post', 'template_redirect', 'parse_request' );
$registered   = static fn () => array_values( array_intersect( $output_hooks, array_keys( $GLOBALS['t']['hooks'] ) ) );

Bootstrap::boot( new Settings( 'uxstudio_ai_markdown' ) );
do_action( 'init' );
is_same( 'no output hook while off', array(), $registered() );
check( 'no option written', array() === array_diff( array_keys( $GLOBALS['t']['options'] ), array( 'uxstudio_module_db_versions' ) ) );
is_same( 'no query', array(), $GLOBALS['wpdb']->log );
$_SERVER['REQUEST_URI'] = '/';
do_action( 'rest_api_init' ); // Outside REST and admin: boots no part.
is_same( 'nothing from an internal rest_api_init on a public page', array(), $registered() );

// Parts booted for the admin screen while SEO is off register no hook that writes content data.
$writes = array( 'save_post', 'save_post_page', 'wp_after_insert_post', 'deleted_post', 'trashed_post', 'set_object_terms', 'created_term', 'edited_term', 'delete_term', 'created_category', 'edited_category', 'delete_category', 'profile_update', 'transition_post_status', 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'wp_update_nav_menu', 'uxstudio_seo_indexed', 'uxstudio_seo_meta_updated', 'comment_post', 'woocommerce_process_product_meta' );
$kept   = $GLOBALS['t']['hooks'];
$GLOBALS['t']['hooks'] = array();
foreach ( Parts::all() as $id => $part ) {
	if ( Parts::available( $id ) && ! in_array( $id, array( 'breadcrumbs', 'editor', 'local' ), true ) ) {
		$part['class']::boot();
	}
}
\UxStudio\Seo\Local\Branches::boot();
is_same( 'no write hook while off', array(), array_values( array_intersect( $writes, array_keys( $GLOBALS['t']['hooks'] ) ) ) );
check( 'settings screens keep working', ! empty( $GLOBALS['t']['hooks']['uxstudio_seo_settings_schema'] ) );
$GLOBALS['t']['hooks'] = $kept;

// Without mbstring nothing but the settings screen is booted (checked before Bootstrap runs again).
add_filter( 'uxstudio_seo_supported', static fn () => false );
check( 'missing mbstring is reported', ! Bootstrap::supported() );
$GLOBALS['t']['hooks']['uxstudio_seo_supported'] = array();
check( 'mbstring here', Bootstrap::supported() );

// Switched on: the public site gets the output hooks.
Config::update( 'general', array( 'enabled' => true ) );
Bootstrap::boot_parts();
check( 'hooks once enabled', in_array( 'wp_head', $registered(), true ) && in_array( 'pre_get_document_title', $registered(), true ) );

// The head itself.
seed();
$GLOBALS['t']['is']     = array( 'is_singular' => true );
$GLOBALS['t']['object'] = $GLOBALS['t']['posts'][10];
$GLOBALS['t']['posts'][10]->post_title = 'Quotes " <and> tags';
MetaPart::reset();
ob_start();
do_action( 'wp_head' );
$head = ob_get_clean();
check( 'description', str_contains( $head, '<meta name="description" content="' ), $head );
check( 'canonical', str_contains( $head, '<link rel="canonical" href="https://example.test/10/" />' ), $head );
check( 'open graph', str_contains( $head, 'property="og:title"' ) && str_contains( $head, 'name="twitter:card"' ), $head );
check( 'escaped', ! str_contains( $head, '<and>' ) && ! str_contains( $head, 'content="Quotes " ' ), $head );
check( 'document title escaped', ! str_contains( MetaPart::document_title( '' ), '<' ) );
$robots = MetaPart::robots( array( 'max-image-preview' => 'large' ) );
check( 'robots', ! empty( $robots['follow'] ) && ! empty( $robots['index'] ) && '-1' === $robots['max-snippet'] );
check( 'somebody else\'s noindex stays', ! empty( MetaPart::robots( array( 'noindex' => true ) )['noindex'] ) );

// Another SEO plugin: front parts are not booted on the public site.
$GLOBALS['t']['hooks'] = array();
$ref = new ReflectionProperty( Parts::class, 'booted' );
$ref->setAccessible( true );
$ref->setValue( null, array() );
define( 'RANK_MATH_VERSION', '1' );
Bootstrap::boot_parts();
is_same( 'silent next to Rank Math', array(), $registered() );
done();
