<?php
/**
 * REST routes of the site analyzer.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Stats\Analysis\PageCheck;
use UxStudio\Seo\Stats\Analysis\SiteAnalyzer;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * uxstudio/v1/seo/analysis/... needs manage_options. Checking an address counts against the write limit.
 */
final class AnalysisController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/analysis', 'GET', array( $this, 'show' ) );
		$this->route( '/seo/analysis/start', 'POST', array( $this, 'start' ) );
		$this->route( '/seo/analysis/page', 'POST', array( $this, 'page' ) );
		$this->route( '/seo/analysis/(?P<id>\d+)', 'GET', array( $this, 'one' ) );
	}

	public function show() {
		return $this->ok(
			array(
				'status'  => SiteAnalyzer::status(),
				'latest'  => SiteAnalyzer::read( 0, 'site' ),
				'history' => SiteAnalyzer::history( 'site' ),
				'pages'   => SiteAnalyzer::history( 'page' ),
			)
		);
	}

	public function start() {
		$result = SiteAnalyzer::start();
		return is_wp_error( $result ) ? $result : $this->ok( SiteAnalyzer::status() );
	}

	public function page( WP_REST_Request $request ) {
		$result = PageCheck::run( (string) $request->get_param( 'url' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->ok( SiteAnalyzer::read( SiteAnalyzer::save( 'page', $result['url'], $result['results'] ) ) );
	}

	public function one( WP_REST_Request $request ) {
		$result = SiteAnalyzer::read( (int) ( $request->get_url_params()['id'] ?? 0 ) );
		return $result ? $this->ok( $result ) : new WP_Error( 'uxstudio_seo_not_found', __( 'Not found.', 'ux-studio' ), array( 'status' => 404 ) );
	}
}
