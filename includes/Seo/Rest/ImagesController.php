<?php
/**
 * REST routes of the images part.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Core\Security;
use UxStudio\Rest\Controller;
use UxStudio\Seo\Images\Bulk;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class ImagesController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/images/missing', 'GET', array( $this, 'missing' ), array(), 'upload_files' );
		$this->route( '/seo/images/fill', 'POST', array( $this, 'fill' ), array(), 'upload_files' );
		register_rest_route(
			self::NS,
			'/seo/images/ai/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => fn ( WP_REST_Request $request ) => Security::check_write_rate_limit()
					? $this->ai( $request )
					: new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) ),
				'permission_callback' => static function ( WP_REST_Request $request ): bool {
					$id = (int) ( $request->get_url_params()['id'] ?? 0 );
					return $id > 0 && current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $id );
				},
			)
		);
	}

	public function missing( WP_REST_Request $request ) {
		return $this->ok( Bulk::missing( max( 0, (int) $request->get_param( 'cursor' ) ) ) );
	}

	public function fill( WP_REST_Request $request ) {
		return $this->ok( Bulk::fill( (array) $request->get_param( 'items' ) ) );
	}

	public function ai( WP_REST_Request $request ) {
		$result = Bulk::ai( (int) ( $request->get_url_params()['id'] ?? 0 ) );
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}
}
