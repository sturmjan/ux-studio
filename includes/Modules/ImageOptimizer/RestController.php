<?php
/**
 * Image Optimizer REST controller.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ImageOptimizer;

use UxStudio\Rest\Controller;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/image-optimizer/status                    - runtime capabilities + delivery status
 * POST uxstudio/v1/image-optimizer/optimize/{attachment_id}  - optimize one image
 * POST uxstudio/v1/image-optimizer/bulk-start                - queue + schedule all unoptimized images (optional body: backup = keep backups of the originals)
 * GET  uxstudio/v1/image-optimizer/bulk-status               - queue progress and failed images
 * POST uxstudio/v1/image-optimizer/bulk-cancel               - stop the run
 * POST uxstudio/v1/image-optimizer/delivery-test             - HTTP check that the copies are delivered
 * POST uxstudio/v1/image-optimizer/restore/{attachment_id}   - restore the backed-up original
 * GET  uxstudio/v1/image-optimizer/unused                    - list unused images (heuristic, read-only)
 * POST uxstudio/v1/image-optimizer/trash-unused              - move selected unused images to trash (recoverable)
 *
 * All routes require manage_options (the default capability gate applied by
 * Controller::route()).
 */
final class RestController extends Controller {

	private Module $module;

	/**
	 * @param Module $module Owning module instance.
	 */
	public function __construct( Module $module ) {
		$this->module = $module;
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$this->route( '/image-optimizer/status', 'GET', array( $this, 'status' ) );
		$this->route(
			'/image-optimizer/optimize/(?P<id>\d+)',
			'POST',
			array( $this, 'optimize' )
		);
		$this->route(
			'/image-optimizer/bulk-start',
			'POST',
			array( $this, 'bulk_start' ),
			array(
				'backup' => array(
					'type'              => 'boolean',
					'sanitize_callback' => 'rest_sanitize_boolean',
				),
			)
		);
		$this->route( '/image-optimizer/bulk-status', 'GET', array( $this, 'bulk_status' ) );
		$this->route( '/image-optimizer/bulk-cancel', 'POST', array( $this, 'bulk_cancel' ) );
		$this->route( '/image-optimizer/delivery-test', 'POST', array( $this, 'delivery_test' ) );
		$this->route(
			'/image-optimizer/restore/(?P<id>\d+)',
			'POST',
			array( $this, 'restore' )
		);
		$this->route(
			'/image-optimizer/unused',
			'GET',
			array( $this, 'unused' ),
			array(
				'page'    => array(
					'sanitize_callback' => 'absint',
					'default'           => 1,
				),
				'refresh' => array(
					'sanitize_callback' => 'rest_sanitize_boolean',
					'default'           => false,
				),
			)
		);
		$this->route(
			'/image-optimizer/trash-unused',
			'POST',
			array( $this, 'trash_unused' ),
			array(
				'ids' => array(
					'required' => true,
					'type'     => 'array',
					'items'    => array( 'type' => 'integer' ),
				),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function status( WP_REST_Request $request ) {
		return $this->ok( $this->module->status() );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function optimize( WP_REST_Request $request ) {
		$id     = absint( $request->get_param( 'id' ) );
		$result = $this->module->optimize( $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->ok( $result );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function bulk_start( WP_REST_Request $request ) {
		$backup = $request->get_param( 'backup' );
		return $this->ok( $this->module->bulk_start( null === $backup ? null : (bool) $backup ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function bulk_status( WP_REST_Request $request ) {
		return $this->ok( $this->module->bulk_status() );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function bulk_cancel( WP_REST_Request $request ) {
		return $this->ok( $this->module->bulk_cancel() );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function delivery_test( WP_REST_Request $request ) {
		return $this->ok( $this->module->delivery_test() );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function restore( WP_REST_Request $request ) {
		$id     = absint( $request->get_param( 'id' ) );
		$result = $this->module->restore( $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->ok( $result );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function unused( WP_REST_Request $request ) {
		$page    = max( 1, (int) $request->get_param( 'page' ) );
		$refresh = (bool) $request->get_param( 'refresh' );
		return $this->ok( $this->module->scan_unused( $page, $refresh ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public function trash_unused( WP_REST_Request $request ) {
		$ids = array_map( 'absint', (array) $request->get_param( 'ids' ) );
		return $this->ok( $this->module->trash_unused( $ids ) );
	}
}
