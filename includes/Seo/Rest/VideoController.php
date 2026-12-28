<?php
/**
 * REST of the video screen.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Video\VideoPart;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/video/status   published content with videos
 * POST uxstudio/v1/seo/video/scan     look for videos in existing content (background)
 */
final class VideoController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/video/status', 'GET', array( $this, 'status' ) );
		$this->route( '/seo/video/scan', 'POST', array( $this, 'scan' ) );
	}

	public function status() {
		return $this->ok(
			array(
				'posts'  => VideoPart::count(),
				'output' => Config::enabled(),
			)
		);
	}

	public function scan() {
		if ( ! Config::enabled() ) {
			return new WP_Error( 'uxstudio_seo_off', __( 'Switch the SEO output on first.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		Queue::push( VideoPart::SCAN_JOB, 'all', array( 'cursor' => 0 ) );
		return $this->ok( true );
	}
}
