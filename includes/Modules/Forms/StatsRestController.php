<?php
/**
 * REST routes of the per-form statistics.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

use UxStudio\Rest\Controller;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * `/forms/hit` is public (the form's script has no login and no nonce, so it works from cached pages) and listed in
 * Module::allow_public_routes(). `/forms/{id}/statistics` is for the builder.
 */
final class StatsRestController extends Controller {

	private Module $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function register_routes(): void {
		register_rest_route(
			self::NS,
			'/forms/hit',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'hit' ),
				'permission_callback' => '__return_true',
			)
		);

		$this->route(
			'/forms/(?P<id>\d+)/statistics',
			'GET',
			array( $this, 'statistics' ),
			array(
				'id'   => array( 'required' => true, 'type' => 'integer' ),
				'days' => array( 'required' => false, 'type' => 'integer' ),
			),
			$this->module->capability()
		);
	}

	/**
	 * Body { id, e: view|start|step, s }. Requests that are only unwanted (bot, editor, over the limit) get the same
	 * answer as counted ones; a malformed one or an unknown form is refused.
	 */
	public function hit( WP_REST_Request $request ) {
		if ( Stats::rate_limited() || ! Stats::should_count() ) {
			return $this->ok( array( 'ok' => true ) );
		}

		$id = $request->get_param( 'id' );
		if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) {
			return $this->invalid();
		}
		$form = $this->module->get_form( (int) $id );
		if ( null === $form || 'active' !== $form['status'] ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'This form is not available.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		$event = $request->get_param( 'e' );
		$step  = Stats::valid_step( $event, $request->get_param( 's' ), $form );
		if ( null === $step ) {
			return $this->invalid();
		}

		Stats::increment( (int) $form['id'], (string) $event, $step );
		return $this->ok( array( 'ok' => true ) );
	}

	public function statistics( WP_REST_Request $request ) {
		$form = $this->module->get_form( (int) $request->get_param( 'id' ) );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( Stats::report( $form, (int) $request->get_param( 'days' ) ) );
	}

	private function invalid(): WP_Error {
		return new WP_Error( 'uxstudio_forms_stats_invalid', __( 'Invalid statistics event.', 'ux-studio' ), array( 'status' => 400 ) );
	}
}
