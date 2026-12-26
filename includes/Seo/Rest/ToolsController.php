<?php
/**
 * REST routes of the tools part.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Tools\CsvData;
use UxStudio\Seo\Tools\Head;
use UxStudio\Seo\Tools\Maintenance;
use UxStudio\Seo\Tools\Transfer;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * uxstudio/v1/seo/tools/... needs manage_options; uxstudio/v1/seo/head is public and rate limited.
 */
final class ToolsController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/tools/status', 'GET', array( $this, 'status' ) );
		$this->route( '/seo/tools/maintenance', 'POST', array( $this, 'maintenance' ) );
		$this->route( '/seo/tools/export', 'GET', array( $this, 'export' ) );
		$this->route( '/seo/tools/import', 'POST', array( $this, 'import' ) );
		$this->route( '/seo/tools/csv/export', 'GET', array( $this, 'csv_export' ) );
		$this->route( '/seo/tools/csv/import', 'POST', array( $this, 'csv_import' ) );
		register_rest_route(
			self::NS,
			'/seo/head',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'head' ),
				// Public on purpose: it returns only what the page itself shows to anybody.
				'permission_callback' => '__return_true',
			)
		);
	}

	public function head( WP_REST_Request $request ) {
		$result = Head::get( (string) $request->get_param( 'url' ) );
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	public function status() {
		return $this->ok( Maintenance::status() );
	}

	public function maintenance( WP_REST_Request $request ) {
		$result = Maintenance::run( sanitize_key( (string) $request->get_param( 'action' ) ) );
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	public function export() {
		return $this->ok( Transfer::export() );
	}

	public function import( WP_REST_Request $request ) {
		$result = Transfer::import( (string) $request->get_param( 'json' ), (bool) $request->get_param( 'dry_run' ) );
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	public function csv_export( WP_REST_Request $request ) {
		$type = (string) $request->get_param( 'type' );
		if ( ! in_array( $type, Meta::TYPES, true ) ) {
			return new WP_Error( 'uxstudio_seo_bad_type', __( 'Unknown object type.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return $this->ok( CsvData::export( $type, max( 0, (int) $request->get_param( 'cursor' ) ) ) );
	}

	public function csv_import( WP_REST_Request $request ) {
		$result = CsvData::import(
			(string) $request->get_param( 'type' ),
			(string) $request->get_param( 'csv' ),
			(bool) $request->get_param( 'dry_run' ),
			(int) $request->get_param( 'offset' )
		);
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}
}
