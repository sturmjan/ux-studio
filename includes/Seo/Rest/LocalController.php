<?php
/**
 * REST of the branches screen.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Modules\OpeningHours\Module as OpeningHours;
use UxStudio\Rest\Controller;
use UxStudio\Seo\Local\Branches;
use UxStudio\Seo\Schema\Registry;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/local/branches        locations with their extra fields
 * POST uxstudio/v1/seo/local/branches/<id>   save the extra fields of one location
 */
final class LocalController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/local/branches', 'GET', array( $this, 'branches' ) );
		$this->route( '/seo/local/branches/(?P<id>\d+)', 'POST', array( $this, 'save' ) );
	}

	public function branches() {
		if ( ! post_type_exists( OpeningHours::CPT ) ) {
			return $this->ok( array( 'available' => false, 'branches' => array(), 'types' => array() ) );
		}
		Branches::compile();
		$out = array();
		foreach ( Branches::all() as $id => $branch ) {
			$out[] = array(
				'id'      => (int) $id,
				'name'    => (string) ( $branch['name'] ?? '' ),
				'address' => Branches::address_line( $branch ),
				'extra'   => (object) Branches::extra( (int) $id ),
			);
		}
		$types = array(
			''              => __( 'Local business', 'ux-studio' ),
			'Restaurant'    => __( 'Restaurant', 'ux-studio' ),
		);
		foreach ( Registry::LOCAL_TYPES as $type ) {
			if ( 'LocalBusiness' !== $type ) {
				$types[ $type ] = Registry::local_label( $type );
			}
		}
		return $this->ok( array( 'available' => true, 'branches' => $out, 'types' => $types ) );
	}

	public function save( WP_REST_Request $request ) {
		$id = (int) ( $request->get_url_params()['id'] ?? 0 );
		if ( OpeningHours::CPT !== get_post_type( $id ) ) {
			return new WP_Error( 'uxstudio_seo_branch', __( 'Location not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		Branches::save_extra( $id, (array) $request->get_json_params() );
		return $this->ok( (object) Branches::extra( $id ) );
	}
}
