<?php
/**
 * The tools part: export, import, maintenance, headless head values and WP-CLI.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Tools;

use UxStudio\Seo\Part;
use UxStudio\Seo\Rest\ToolsController;

defined( 'ABSPATH' ) || exit;

final class ToolsPart implements Part {

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'ux1 seo', Cli::class );
		}
	}

	public static function rest(): void {
		( new ToolsController() )->register_routes();
	}
}
