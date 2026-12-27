<?php
/**
 * REST routes of the statistics.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Config;
use UxStudio\Seo\Stats\Google;
use UxStudio\Seo\Stats\Inspect;
use UxStudio\Seo\Stats\Mail;
use UxStudio\Seo\Stats\PageSpeed;
use UxStudio\Seo\Stats\Reports;
use UxStudio\Seo\Stats\Schema;
use UxStudio\Seo\Stats\State;
use UxStudio\Seo\Stats\Sync;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * uxstudio/v1/seo/stats/... everything needs manage_options. Settings themselves are saved through
 * seo/settings/stats. Secrets go in, never out.
 */
final class StatsController extends Controller {

	public function register_routes(): void {
		$hash = '(?P<hash>[a-f0-9]{32})';
		$this->route( '/seo/stats/status', 'GET', array( $this, 'status' ) );
		$this->route( '/seo/stats/credentials', 'POST', array( $this, 'credentials' ) );
		$this->route( '/seo/stats/credentials', 'DELETE', array( $this, 'disconnect' ) );
		$this->route( '/seo/stats/psi-key', 'POST', array( $this, 'psi_key' ) );
		$this->route( '/seo/stats/test', 'POST', array( $this, 'test' ) );
		$this->route( '/seo/stats/sync', 'POST', array( $this, 'sync' ) );
		$this->route( '/seo/stats/overview', 'GET', array( $this, 'overview' ) );
		$this->route( '/seo/stats/items', 'GET', array( $this, 'items' ) );
		$this->route( '/seo/stats/tracked', 'GET', array( $this, 'tracked' ) );
		$this->route( '/seo/stats/export', 'GET', array( $this, 'export' ) );
		$this->route( '/seo/stats/page/' . $hash, 'GET', array( $this, 'page' ) );
		$this->route( '/seo/stats/query/' . $hash, 'GET', array( $this, 'query' ) );
		$this->route( '/seo/stats/page/' . $hash . '/inspect', 'POST', array( $this, 'inspect' ) );
		$this->route( '/seo/stats/page/' . $hash . '/pagespeed', 'POST', array( $this, 'pagespeed' ) );
		$this->route( '/seo/stats/measure', 'POST', array( $this, 'measure' ) );
		$this->route( '/seo/stats/report/preview', 'GET', array( $this, 'preview' ) );
		$this->route( '/seo/stats/report/test', 'POST', array( $this, 'report_test' ) );
	}

	private function result( $value ) {
		return is_wp_error( $value ) ? $value : $this->ok( $value );
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'uxstudio_seo_not_found', __( 'Not found.', 'ux-studio' ), array( 'status' => 404 ) );
	}

	/** Address parts only, never a value of the body with the same name. */
	private function hash( WP_REST_Request $request ): string {
		return (string) ( $request->get_url_params()['hash'] ?? '' );
	}

	public function status() {
		Schema::ensure();
		$end     = Reports::end();
		$compare = array();
		foreach ( Sync::PERIODS as $period ) {
			$compare[ $period ] = Reports::compare( $period, $end );
		}
		return $this->ok(
			array(
				'seo_enabled' => (bool) Config::get( 'enabled', false ),
				'client_email' => Google::email(),
				'property'     => Google::property(),
				'ga4_property' => Google::ga4_property(),
				'ready'        => Google::ready(),
				'psi_key'      => PageSpeed::has_key(),
				'last_day'     => (string) State::get( 'last_day', '' ),
				'pending'      => Sync::pending(),
				'backfill'     => State::get( 'backfill' ),
				// Totals are in, the summaries behind the lists of pages and queries are not computed yet.
				'preparing'    => ! State::get( 'rolled' ) && '' !== $end,
				'compare'      => $compare,
				'error'        => State::get( 'error' ),
				'inspections'  => array( 'used' => Inspect::used(), 'limit' => Inspect::limit() ),
			)
		);
	}

	public function credentials( WP_REST_Request $request ) {
		$result = Google::save( (string) $request->get_param( 'json' ) );
		return is_wp_error( $result ) ? $result : $this->ok( array( 'client_email' => Google::email() ) );
	}

	public function disconnect() {
		Google::remove();
		return $this->ok( array( 'client_email' => '' ) );
	}

	public function psi_key( WP_REST_Request $request ) {
		PageSpeed::save_key( (string) $request->get_param( 'key' ) );
		return $this->ok( array( 'psi_key' => PageSpeed::has_key() ) );
	}

	public function test() {
		return $this->result( Google::test() );
	}

	/** Queue the newest days, or with `months` the history. */
	public function sync( WP_REST_Request $request ) {
		if ( ! Config::get( 'enabled', false ) ) {
			return new WP_Error( 'uxstudio_seo_off', __( 'Switch SEO on first: the collection runs in its background queue.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		if ( ! Google::ready() ) {
			return new WP_Error( 'uxstudio_seo_not_connected', __( 'Connect Search Console first.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		State::set( 'error', null );
		$months = (int) $request->get_param( 'months' );
		if ( $months > 0 ) {
			Sync::backfill( $months );
		} else {
			Sync::collect_recent();
		}
		return $this->ok( array( 'pending' => Sync::pending() ) );
	}

	public function overview( WP_REST_Request $request ) {
		return $this->ok( Reports::overview( Reports::period( $request->get_param( 'period' ) ) ) );
	}

	private function filters( WP_REST_Request $request ): array {
		return array(
			'sort'     => sanitize_key( (string) $request->get_param( 'sort' ) ),
			'search'   => sanitize_text_field( (string) $request->get_param( 'search' ) ),
			'cannibal' => (bool) $request->get_param( 'cannibal' ),
		);
	}

	public function items( WP_REST_Request $request ) {
		return $this->ok( Reports::items( (string) $request->get_param( 'kind' ), Reports::period( $request->get_param( 'period' ) ), $this->filters( $request ) + array( 'page' => (int) $request->get_param( 'page' ) ) ) );
	}

	public function tracked( WP_REST_Request $request ) {
		return $this->ok( Reports::tracked( Reports::period( $request->get_param( 'period' ) ) ) );
	}

	public function export( WP_REST_Request $request ) {
		return $this->ok( Reports::csv( (string) $request->get_param( 'kind' ), Reports::period( $request->get_param( 'period' ) ), $this->filters( $request ) ) );
	}

	public function page( WP_REST_Request $request ) {
		$detail = Reports::page_detail( $this->hash( $request ), Reports::period( $request->get_param( 'period' ) ) );
		return null === $detail ? $this->not_found() : $this->ok( $detail );
	}

	public function query( WP_REST_Request $request ) {
		$detail = Reports::query_detail( $this->hash( $request ), Reports::period( $request->get_param( 'period' ) ) );
		return null === $detail ? $this->not_found() : $this->ok( $detail );
	}

	public function inspect( WP_REST_Request $request ) {
		$url = Reports::term( $this->hash( $request ) );
		return '' === $url ? $this->not_found() : $this->result( Inspect::check( $url ) );
	}

	public function pagespeed( WP_REST_Request $request ) {
		$url = Reports::term( $this->hash( $request ) );
		return '' === $url ? $this->not_found() : $this->result( PageSpeed::run( $url, (string) $request->get_param( 'strategy' ) ) );
	}

	/** PageSpeed of any address of this site, also one Google does not show yet. */
	public function measure( WP_REST_Request $request ) {
		return $this->result( PageSpeed::run( esc_url_raw( (string) $request->get_param( 'url' ) ), (string) $request->get_param( 'strategy' ) ) );
	}

	public function preview() {
		return $this->ok( array( 'html' => Mail::html( Mail::period() ) ) );
	}

	public function report_test( WP_REST_Request $request ) {
		$to     = (string) $request->get_param( 'email' );
		$result = Mail::send( array( '' !== $to ? $to : (string) wp_get_current_user()->user_email ) );
		return is_wp_error( $result ) ? $result : $this->ok( array( 'sent' => true ) );
	}
}
