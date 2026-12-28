<?php
/**
 * REST routes of the links part.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Modules\Redirects\Api as RedirectsApi;
use UxStudio\Rest\Controller;
use UxStudio\Seo\Config;
use UxStudio\Seo\Links\Changes;
use UxStudio\Seo\Links\Checker;
use UxStudio\Seo\Links\KeywordMap;
use UxStudio\Seo\Links\LinkIndex;
use UxStudio\Seo\Links\LinksPart;
use UxStudio\Seo\Links\Related;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Everything under uxstudio/v1/seo/links/ needs manage_options, except the suggestions of one post (edit_post).
 */
final class LinksController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/links/report', 'GET', array( $this, 'report' ) );
		$this->route( '/seo/links/scan', 'POST', array( $this, 'scan' ) );
		$this->route( '/seo/links/broken', 'GET', array( $this, 'broken' ) );
		$this->route( '/seo/links/broken/action', 'POST', array( $this, 'broken_action' ) );
		$this->route( '/seo/links/broken/redirect', 'POST', array( $this, 'redirect' ) );
		$this->route_readonly( '/seo/links/changes/preview', array( $this, 'preview' ) );
		$this->route( '/seo/links/changes/apply', 'POST', array( $this, 'apply' ) );
		$this->route( '/seo/links/changes/revert', 'POST', array( $this, 'revert' ) );
		$this->route( '/seo/links/changes/history', 'GET', array( $this, 'history' ) );
		$this->route( '/seo/links/keywords', 'GET', array( $this, 'keywords' ) );
		$this->route( '/seo/links/keywords', 'POST', array( $this, 'save_keywords' ) );
		register_rest_route(
			self::NS,
			'/seo/links/suggest/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);
	}

	/** The post comes from the address only: get_param() would prefer a value of the body. */
	public function can_edit( WP_REST_Request $request ): bool {
		$id = (int) ( $request->get_url_params()['id'] ?? 0 );
		return $id > 0 && current_user_can( 'edit_post', $id );
	}

	public function suggest( WP_REST_Request $request ) {
		$id = (int) ( $request->get_url_params()['id'] ?? 0 );
		return $this->ok( Related::suggest( $id, mb_substr( sanitize_text_field( (string) $request->get_param( 'keyword' ) ), 0, 100 ) ) );
	}

	public function report( WP_REST_Request $request ) {
		$view = (string) $request->get_param( 'view' );
		$view = in_array( $view, array( 'links', 'orphans', 'anchors', 'redirected' ), true ) ? $view : 'links';
		$data = LinkIndex::report(
			$view,
			array(
				'search' => sanitize_text_field( (string) $request->get_param( 'search' ) ),
				'kind'   => sanitize_key( (string) $request->get_param( 'kind' ) ),
				'target' => (int) $request->get_param( 'target' ),
				'page'   => (int) $request->get_param( 'page' ),
			)
		);
		return $this->ok(
			$data + array(
				'scan'        => (array) get_option( LinkIndex::STATE, array() ),
				'enabled'     => (bool) Config::get( 'enabled', false ),
				'handed_over' => LinksPart::handed_over(),
			)
		);
	}

	private function needs_queue(): ?WP_Error {
		return Config::get( 'enabled', false ) ? null : new WP_Error( 'uxstudio_seo_off', __( 'Switch SEO output on first, the background queue runs only then.', 'ux-studio' ), array( 'status' => 400 ) );
	}

	public function scan() {
		$off = $this->needs_queue();
		if ( $off ) {
			return $off;
		}
		LinkIndex::start_scan();
		return $this->ok( array( 'queued' => true ) );
	}

	public function broken( WP_REST_Request $request ) {
		return $this->ok(
			Checker::report( sanitize_key( (string) $request->get_param( 'state' ) ), (int) $request->get_param( 'page' ) )
				+ array(
					'check_enabled' => (bool) Config::get( 'links.check_enabled', false ),
					'can_redirect'  => $this->can_redirect(),
				)
		);
	}

	private function can_redirect(): bool {
		return in_array( 'redirects', (array) get_option( 'uxstudio_active_modules', array() ), true ) && class_exists( RedirectsApi::class ) && RedirectsApi::can_manage();
	}

	public function broken_action( WP_REST_Request $request ) {
		$hash   = (string) $request->get_param( 'url_hash' );
		$action = sanitize_key( (string) $request->get_param( 'action' ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $hash ) || ! in_array( $action, array( 'ignore', 'unignore', 'recheck' ), true ) ) {
			return new WP_Error( 'uxstudio_seo_bad_action', __( 'Unknown action.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		Checker::act( $action, $hash );
		return $this->ok( array( 'done' => $action ) );
	}

	/** Redirect of a broken address of this site. */
	public function redirect( WP_REST_Request $request ) {
		$from = (string) $request->get_param( 'from' );
		$to   = esc_url_raw( (string) $request->get_param( 'to' ), array( 'http', 'https' ) );
		$home = wp_parse_url( home_url( '/' ) );
		$url  = wp_parse_url( $from );
		if ( ! $this->can_redirect() || '' === $to || empty( $url['path'] ) || strtolower( $url['host'] ?? '' ) !== strtolower( $home['host'] ?? '' ) ) {
			return new WP_Error( 'uxstudio_seo_no_redirect', __( 'A redirect can be created only for addresses of this site, with the Redirects module on.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$result = RedirectsApi::create(
			array(
				'source' => $url['path'] . ( isset( $url['query'] ) ? '?' . $url['query'] : '' ),
				'target' => $to,
				'code'   => 301,
			)
		);
		if ( 'error' === $result['status'] ) {
			return new WP_Error( 'uxstudio_seo_redirect_failed', $result['errors'][0]['message'] ?? __( 'The redirect could not be saved.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return $this->ok( $result );
	}

	public function preview( WP_REST_Request $request ) {
		$spec = Changes::spec( (array) $request->get_json_params() );
		return is_wp_error( $spec ) ? $spec : $this->ok( Changes::preview( $spec, max( 0, (int) $request->get_param( 'cursor' ) ) ) );
	}

	public function apply( WP_REST_Request $request ) {
		$spec = Changes::spec( (array) $request->get_json_params() );
		return is_wp_error( $spec ) ? $spec : $this->ok( Changes::apply( $spec, array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) );
	}

	public function revert( WP_REST_Request $request ) {
		$batch = (string) $request->get_param( 'batch' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $batch ) ) {
			return new WP_Error( 'uxstudio_seo_bad_action', __( 'Unknown action.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return $this->ok( Changes::revert( $batch ) );
	}

	public function history() {
		return $this->ok( Changes::history() );
	}

	public function keywords() {
		return $this->ok( KeywordMap::rows() );
	}

	public function save_keywords( WP_REST_Request $request ) {
		return $this->ok( KeywordMap::save( (array) $request->get_param( 'rows' ) ) );
	}
}
