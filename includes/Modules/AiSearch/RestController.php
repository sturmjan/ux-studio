<?php
/**
 * Public REST endpoints of the AI Search module.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiSearch;

use UxStudio\Modules\AiAssistant\PublicGuard;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET uxstudio/v1/ai-search/suggest?q=                    - dropdown HTML
 * GET uxstudio/v1/ai-search/search?q=&type=&page=&layout= - results body HTML
 *
 * Both are public like the chat endpoint (no REST nonce: pages with a search field are cached), read-only, make no
 * call to an AI provider, are rate limited per client IP and only return markup built by Renderer. Search results
 * never depend on the logged-in user.
 */
final class RestController {

	private const NS = 'uxstudio/v1';

	/** Requests per minute and client IP. */
	public const SUGGEST_LIMIT = 60;
	public const SEARCH_LIMIT  = 30;

	/** Longer input is refused outright; up to this it is cut to SearchService::MAX_QUERY. */
	private const MAX_RAW_QUERY = 200;

	private Module $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function register_routes(): void {
		$args = array(
			'q' => array(
				'required'          => true,
				'type'              => 'string',
				'maxLength'         => self::MAX_RAW_QUERY,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => array( SearchService::class, 'clean_query' ),
			),
		);
		$key = array(
			'type'              => 'string',
			'maxLength'         => 40,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_key',
		);

		register_rest_route(
			self::NS,
			'/ai-search/suggest',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => '__return_true',
				'args'                => $args,
			)
		);

		register_rest_route(
			self::NS,
			'/ai-search/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'search' ),
				'permission_callback' => '__return_true',
				'args'                => $args + array(
					'type'   => $key,
					'layout' => $key,
					'page'   => array(
						'type'    => 'integer',
						'default' => 1,
					),
				),
			)
		);
	}

	public function suggest( WP_REST_Request $request ): WP_REST_Response {
		if ( ! PublicGuard::hit( 'search_suggest', self::SUGGEST_LIMIT, MINUTE_IN_SECONDS ) ) {
			return $this->limited();
		}

		$q     = SearchService::clean_query( $request['q'] );
		$items = SearchService::suggest( $q, $this->module->suggest_limit() );

		return $this->respond(
			array(
				'html'  => mb_strlen( $q ) < 2 ? '' : ( new Renderer( $this->module ) )->suggestions( $items, $q ),
				'count' => count( $items ),
			)
		);
	}

	public function search( WP_REST_Request $request ): WP_REST_Response {
		if ( ! PublicGuard::hit( 'search', self::SEARCH_LIMIT, MINUTE_IN_SECONDS ) ) {
			return $this->limited();
		}

		return $this->respond(
			array(
				'html' => ( new Renderer( $this->module ) )->results_body(
					SearchService::clean_query( $request['q'] ),
					max( 1, min( 20, (int) $request['page'] ) ),
					(string) $request['type'],
					$this->module->layout( (string) $request['layout'] )
				),
			)
		);
	}

	private function limited(): WP_REST_Response {
		$response = new WP_REST_Response( array( 'code' => 'rate_limited' ), 429 );
		$response->header( 'Retry-After', '60' );
		return $response;
	}

	/**
	 * @param array<string, mixed> $data Payload.
	 */
	private function respond( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, max-age=60' );
		return $response;
	}
}
