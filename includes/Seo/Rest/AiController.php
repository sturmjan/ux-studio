<?php
/**
 * REST routes of the AI part.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Core\Security;
use UxStudio\Rest\Controller;
use UxStudio\Seo\Ai\Abilities;
use UxStudio\Seo\Ai\AiError;
use UxStudio\Seo\Ai\Jobs;
use UxStudio\Seo\Ai\Proposals;
use UxStudio\Seo\Ai\Rules;
use UxStudio\Seo\Ai\Writer;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Base uxstudio/v1/seo/ai/. Everything needs manage_options except suggest (edit capability of the object).
 * Approvals also demand the REST nonce, so only a request from a logged-in browser page can give one.
 *
 * GET  audit, list          POST suggest
 * GET|POST jobs             POST jobs/estimate
 * GET  jobs/<id>            GET jobs/<id>/items
 * POST jobs/<id>/(approve|reject|pause|resume|cancel|retry|revert)
 * GET|POST rules            DELETE rules/<id>
 * GET  proposals/<id>       POST proposals/<id>/(approve|reject)
 */
final class AiController extends Controller {

	public function register_routes(): void {
		$this->endpoint( 'audit', 'GET', static fn () => Abilities::run( 'audit', array() ) );
		$this->endpoint( 'list', 'GET', static fn ( WP_REST_Request $r ) => Abilities::run( 'list', $r->get_query_params() ) );
		register_rest_route(
			self::NS,
			'/seo/ai/suggest',
			array(
				'methods'             => 'POST',
				// Costs money: counts as a write.
				'callback'            => fn ( WP_REST_Request $r ) => Security::check_write_rate_limit()
					? $this->guard( static fn () => Abilities::run( 'suggest', (array) $r->get_json_params() ) )
					: new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) ),
				// The same JSON body the callback works on, so the check cannot be given other values.
				'permission_callback' => static function ( WP_REST_Request $r ): bool {
					$body = (array) $r->get_json_params();
					return Writer::can( (string) ( $body['type'] ?? '' ), (int) ( $body['id'] ?? 0 ) );
				},
			)
		);

		$this->endpoint( 'jobs', 'GET', static fn () => Jobs::all() );
		$this->endpoint( 'jobs', 'POST', static fn ( WP_REST_Request $r ) => Jobs::create( (array) $r->get_json_params(), get_current_user_id() ) );
		$this->endpoint( 'jobs/estimate', 'POST', static fn ( WP_REST_Request $r ) => Jobs::estimate( (array) $r->get_json_params() ) );
		$id = 'jobs/(?P<job>\d+)';
		$this->endpoint( $id, 'GET', static fn ( WP_REST_Request $r ) => Jobs::get( self::url_id( $r, 'job' ) ) );
		$this->endpoint( $id . '/items', 'GET', static fn ( WP_REST_Request $r ) => Jobs::items( self::url_id( $r, 'job' ), sanitize_key( (string) $r->get_param( 'status' ) ), (int) $r->get_param( 'after' ), (int) ( $r->get_param( 'limit' ) ?: 50 ) ) );
		foreach ( array( 'pause', 'resume', 'cancel', 'retry' ) as $verb ) {
			$this->endpoint( $id . '/' . $verb, 'POST', static fn ( WP_REST_Request $r ) => Jobs::$verb( self::url_id( $r, 'job' ) ) );
		}
		$this->endpoint( $id . '/approve', 'POST', fn ( WP_REST_Request $r ) => Jobs::approve( $this->generated( $r ), self::rows( $r ), self::edits( $r ) ), true );
		$this->endpoint( $id . '/reject', 'POST', fn ( WP_REST_Request $r ) => Jobs::reject( $this->generated( $r ), self::rows( $r ) ) );
		$this->endpoint( $id . '/revert', 'POST', static fn ( WP_REST_Request $r ) => Jobs::revert( self::url_id( $r, 'job' ), self::rows( $r ) ), true );

		$this->endpoint( 'rules', 'GET', static fn () => Rules::all() );
		$this->endpoint( 'rules', 'POST', static fn ( WP_REST_Request $r ) => Rules::save( (array) $r->get_json_params() ) );
		$this->endpoint(
			'rules/(?P<rule>[a-z0-9_\-]+)',
			'DELETE',
			static function ( WP_REST_Request $r ) {
				Rules::delete( (string) ( $r->get_url_params()['rule'] ?? '' ) );
				return Rules::all();
			}
		);

		$proposal = 'proposals/(?P<proposal>\d+)';
		$this->endpoint( $proposal, 'GET', static fn ( WP_REST_Request $r ) => Proposals::view( self::url_id( $r, 'proposal' ), get_current_user_id() ) );
		$this->endpoint( $proposal . '/approve', 'POST', static fn ( WP_REST_Request $r ) => Proposals::approve( self::url_id( $r, 'proposal' ), get_current_user_id(), self::rows( $r ), self::edits( $r ) ), true );
		$this->endpoint( $proposal . '/reject', 'POST', static fn ( WP_REST_Request $r ) => Proposals::reject( self::url_id( $r, 'proposal' ), get_current_user_id() ), true );
	}

	/**
	 * @param bool $click Demands a valid REST nonce (application passwords and tokens have none).
	 */
	private function endpoint( string $path, string $method, callable $callback, bool $click = false ): void {
		$this->route(
			'/seo/ai/' . $path,
			$method,
			fn ( WP_REST_Request $r ) => $click && ! wp_verify_nonce( (string) $r->get_header( 'x_wp_nonce' ), 'wp_rest' )
				? new WP_Error( 'uxstudio_seo_ai_nonce', __( 'Reload the page and confirm again.', 'ux-studio' ), array( 'status' => 403 ) )
				: $this->guard( static fn () => $callback( $r ) )
		);
	}

	private function guard( callable $work ) {
		try {
			return $this->ok( $work() );
		} catch ( AiError $e ) {
			return new WP_Error( 'uxstudio_seo_ai_' . $e->error_code, $e->getMessage(), array( 'status' => $e->status ) );
		}
	}

	/** Ids come from the address only: get_param() would let a body value win over it. */
	private static function url_id( WP_REST_Request $r, string $name ): int {
		return (int) ( $r->get_url_params()[ $name ] ?? 0 );
	}

	/** Proposals of the chat are approved through their own route (owner only). */
	private function generated( WP_REST_Request $r ): int {
		$job = Jobs::get( self::url_id( $r, 'job' ) );
		if ( 'generate' !== $job['kind'] ) {
			throw new AiError( 'forbidden', __( 'Only the results of bulk jobs can be applied this way.', 'ux-studio' ), 403 );
		}
		return $job['id'];
	}

	/** Ticked rows; null when the request names none (= all). */
	private static function rows( WP_REST_Request $r ): ?array {
		$rows = $r->get_param( 'items' );
		return is_array( $rows ) ? array_map( 'intval', $rows ) : null;
	}

	private static function edits( WP_REST_Request $r ): array {
		$out = array();
		foreach ( (array) $r->get_param( 'edits' ) as $id => $value ) {
			if ( is_string( $value ) ) {
				$out[ (int) $id ] = mb_substr( $value, 0, 600 );
			}
		}
		return $out;
	}
}
