<?php
/**
 * Icons REST controller.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\IconLibraries;

use UxStudio\Rest\Controller;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET         uxstudio/v1/icons           state: libraries, wizard, last scan, icons of the site
 * GET         uxstudio/v1/icons/search    search the catalogue
 * GET         uxstudio/v1/icons/render    markup of a stored icon
 * POST/DELETE uxstudio/v1/icons/set       add / remove one icon
 * POST        uxstudio/v1/icons/scan      look for libraries the site already loads
 * POST        uxstudio/v1/icons/wizard    store the choices
 */
final class RestController extends Controller {

	public function register_routes(): void {
		$ref = array( 'ref' => array( 'required' => true, 'type' => 'string' ) );

		// Editors pick icons while writing; everything that changes what the site loads stays with the administrator.
		$this->route( '/icons/search', 'GET', array( $this, 'search' ), array(), 'edit_posts' );
		$this->route( '/icons/render', 'GET', array( $this, 'render' ), $ref, 'edit_posts' );
		$this->route( '/icons/set', 'POST', array( $this, 'add' ), $ref, 'edit_posts' );
		$this->route( '/icons/set', 'DELETE', array( $this, 'remove' ), $ref );
		$this->route( '/icons', 'GET', array( $this, 'state' ) );
		$this->route( '/icons/scan', 'POST', array( $this, 'scan' ) );
		$this->route( '/icons/wizard', 'POST', array( $this, 'wizard' ) );
	}

	public function state() {
		$libraries = array();
		foreach ( Catalog::libraries() as $id => $library ) {
			$full        = Catalog::full( $id );
			$libraries[] = array(
				'id'      => $id,
				'label'   => $library['label'],
				'license' => $library['license'],
				'full_kb' => $full ? (int) round( array_sum( array_column( $full['files'], 'size' ) ) / 1024 ) : null,
			);
		}
		$icons = array();
		foreach ( array_keys( IconStore::all() ) as $ref ) {
			$icons[] = array( 'ref' => $ref, 'svg' => Renderer::render( $ref, array( 'size' => '24' ) ) );
		}
		$choices = Loader::choices();
		return $this->ok(
			array(
				'libraries' => $libraries,
				'icons'     => $icons,
				'max'       => IconStore::MAX,
				'scan'      => Detector::last(),
				'choices'   => array( 'done' => $choices['done'], 'libs' => (object) $choices['libs'], 'fingerprint' => $choices['fingerprint'] ),
			)
		);
	}

	public function search( WP_REST_Request $request ) {
		return $this->ok(
			Catalog::search(
				substr( sanitize_text_field( (string) $request->get_param( 'q' ) ), 0, 80 ),
				sanitize_key( (string) $request->get_param( 'library' ) ),
				60,
				max( 0, (int) $request->get_param( 'offset' ) )
			)
		);
	}

	public function render( WP_REST_Request $request ) {
		return $this->ok( array( 'svg' => Renderer::render( (string) $request->get_param( 'ref' ), array( 'size' => '24' ) ) ) );
	}

	public function add( WP_REST_Request $request ) {
		$ref    = (string) $request->get_param( 'ref' );
		// Anyone who writes may use a stored icon; downloading another one takes the right to add files.
		if ( ! isset( IconStore::all()[ $ref ] ) && ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'uxstudio_icons_forbidden', __( 'You can use only icons that are already on the website.', 'ux-studio' ), array( 'status' => 403 ) );
		}
		$result = IconStore::add( $ref );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->ok( array( 'ref' => $ref, 'svg' => Renderer::render( $ref, array( 'size' => '24' ) ) ) );
	}

	public function remove( WP_REST_Request $request ) {
		IconStore::remove( (string) $request->get_param( 'ref' ) );
		return $this->ok( true );
	}

	/**
	 * One page per call; the screen calls until "done".
	 */
	public function scan( WP_REST_Request $request ) {
		if ( $request->get_param( 'restart' ) ) {
			Detector::start();
		}
		$step = Detector::step();
		// If the administrator leaves the screen, cron finishes the scan.
		if ( ! $step['done'] && ! wp_next_scheduled( Module::CRON_ONCE ) ) {
			wp_schedule_single_event( time() + 300, Module::CRON_ONCE );
		}
		return $this->ok( $step );
	}

	public function wizard( WP_REST_Request $request ) {
		$libs      = $request->get_param( 'libs' );
		$confirmed = $request->get_param( 'confirmed' );
		$result    = Loader::save( is_array( $libs ) ? $libs : array(), is_array( $confirmed ) ? array_map( 'strval', $confirmed ) : array() );
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		return $this->state();
	}
}
