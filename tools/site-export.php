<?php
/**
 * Exports a WordPress site for EmDash without installing anything into it:
 *
 *   wp eval-file /path/to/ux-studio/tools/site-export.php /path/outside/webroot/export [non-public,types,to,keep]
 *
 * With UX1 Studio installed, `wp uxstudio bundle site --output=<dir>` does the same.
 *
 * @package UxStudio
 */

defined( 'ABSPATH' ) || exit;

$uxstudio_site_dir = (string) ( $args[0] ?? '' );
if ( '' === $uxstudio_site_dir ) {
	\WP_CLI::error( 'Name the output directory: wp eval-file site-export.php <directory>' );
}
// Classes for the SEO data. A site with UX1 Studio has its own, maybe older ones, and those stay in charge.
if ( ! defined( 'UXSTUDIO_PATH' ) ) {
	define( 'UXSTUDIO_PATH', dirname( __DIR__ ) . '/' );
	require_once UXSTUDIO_PATH . 'includes/Autoloader.php';
	\UxStudio\Autoloader::register();
}
// The copy of the plugin on the site, when it has one, must not be mixed with these files.
foreach ( array( 'PublicRoots', 'Site/SiteWriter', 'Site/SiteFields', 'Site/SiteModules', 'Site/SiteSeo', 'Site/SiteExport' ) as $uxstudio_file ) {
	$uxstudio_class = 'UxStudio\\Core\\Bundle\\' . str_replace( '/', '\\', $uxstudio_file );
	if ( ! class_exists( $uxstudio_class, false ) ) {
		require_once dirname( __DIR__ ) . "/includes/Core/Bundle/{$uxstudio_file}.php";
	}
}
\UxStudio\Core\Bundle\Site\SiteExport::cli( $uxstudio_site_dir, (string) ( $args[1] ?? '' ) );
