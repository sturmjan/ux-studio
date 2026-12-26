<?php
/**
 * REST of the online shop screen.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Woo\Permalinks;
use UxStudio\Seo\Woo\ProductData;
use UxStudio\Seo\Woo\WooPart;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/woo/status    is WooCommerce active, addresses kept because of a collision
 * POST uxstudio/v1/seo/woo/rebuild   compute product data again
 */
final class WooController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/woo/status', 'GET', array( $this, 'status' ) );
		$this->route( '/seo/woo/rebuild', 'POST', array( $this, 'rebuild' ) );
	}

	public function status() {
		$active     = WooPart::active();
		$collisions = array();
		foreach ( $active ? (array) get_option( Permalinks::COLLISIONS, array() ) : array() as $path => $type ) {
			$collisions[] = array(
				'path' => str_starts_with( (string) $path, 'p:' ) ? substr( (string) $path, 2 ) : (string) $path,
				'with' => (string) $type,
			);
		}
		return $this->ok(
			array(
				'active'     => $active,
				'collisions' => array_slice( $collisions, 0, 100 ),
			)
		);
	}

	public function rebuild() {
		if ( WooPart::active() ) {
			ProductData::rebuild_all();
		}
		return $this->ok( true );
	}
}
