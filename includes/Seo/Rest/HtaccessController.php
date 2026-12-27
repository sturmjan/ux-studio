<?php
/**
 * REST of the .htaccess editor.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Urls\Htaccess;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/htaccess          content, hash, history (without contents) or why it is not available
 * POST uxstudio/v1/seo/htaccess          { content, hash }
 * POST uxstudio/v1/seo/htaccess/restore  { version, hash }
 * All manage_options; Htaccess checks the server, the file switches and the network role again.
 */
final class HtaccessController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/htaccess', 'GET', array( $this, 'status' ) );
		$this->route( '/seo/htaccess', 'POST', array( $this, 'save' ) );
		$this->route( '/seo/htaccess/restore', 'POST', array( $this, 'restore' ) );
	}

	public function status() {
		return $this->ok( Htaccess::status() );
	}

	public function save( WP_REST_Request $request ) {
		$content = $request->get_param( 'content' );
		if ( ! is_string( $content ) ) {
			return new WP_Error( 'uxstudio_htaccess_invalid', __( 'The content is too large or not a text.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		// Server rules are not HTML: nothing is stripped, only the line ends are unified.
		$result = Htaccess::save( str_replace( "\r\n", "\n", $content ), (string) $request->get_param( 'hash' ) );
		return is_wp_error( $result ) ? $result : $this->ok( Htaccess::status() );
	}

	public function restore( WP_REST_Request $request ) {
		$content = Htaccess::unavailable() ? null : Htaccess::version( sanitize_key( (string) $request->get_param( 'version' ) ) );
		if ( null === $content ) {
			return new WP_Error( 'uxstudio_htaccess_missing', __( 'This version is not available.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$result = Htaccess::save( $content, (string) $request->get_param( 'hash' ) );
		return is_wp_error( $result ) ? $result : $this->ok( Htaccess::status() );
	}
}
