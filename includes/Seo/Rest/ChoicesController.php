<?php
/**
 * Options of the selects of the SEO settings.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Choices;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET uxstudio/v1/seo/choices/<pages|menus|terms|post_types>?keep=1,2   manage_options
 *
 * A list and not a map: the order of the names survives JSON.
 */
final class ChoicesController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/choices/(?P<kind>pages|menus|terms|post_types)', 'GET', array( $this, 'choices' ) );
	}

	public function choices( WP_REST_Request $request ) {
		$keep    = array_slice( array_filter( array_map( 'intval', explode( ',', (string) $request->get_param( 'keep' ) ) ) ), 0, 200 );
		$options = match ( (string) ( $request->get_url_params()['kind'] ?? '' ) ) {
			'pages'      => Choices::pages( $keep ),
			'menus'      => Choices::menus(),
			'terms'      => Choices::terms( $keep ),
			'post_types' => Choices::post_types(),
			default      => array(),
		};
		$out = array();
		foreach ( $options as $id => $label ) {
			$out[] = array(
				'id'    => (string) $id,
				'label' => $label,
			);
		}
		return $this->ok( $out );
	}
}
