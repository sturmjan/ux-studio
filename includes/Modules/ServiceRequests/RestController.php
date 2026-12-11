<?php
/**
 * Service Requests REST controller.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ServiceRequests;

use UxStudio\Rest\Controller;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET    uxstudio/v1/service-requests/items                 - list: ?status, search, date_from, date_to, orderby, order, page, per_page
 * POST   uxstudio/v1/service-requests/items                 - create a request
 * POST   uxstudio/v1/service-requests/items/bulk            - {action: delete|status, ids[], status?}
 * POST   uxstudio/v1/service-requests/items/{id}            - edit fields (history is kept)
 * DELETE uxstudio/v1/service-requests/items/{id}            - delete a request
 * POST   uxstudio/v1/service-requests/items/{id}/status     - change status
 * POST   uxstudio/v1/service-requests/items/{id}/reply      - client reply into the central thread
 * POST   uxstudio/v1/service-requests/items/{id}/resync     - force a push/pull for this request
 *
 * The module works on its own. When the site is paired with UX1 Network app
 * every request is also sent there; from then on the status and the
 * conversation of a request come from UX1 Network app.
 */
final class RestController extends Controller {

	private Module $module;

	/**
	 * @param Module $module Owning module instance.
	 */
	public function __construct( Module $module ) {
		$this->module = $module;
	}

	/**
	 * Request fields, shared by create and edit.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function field_args(): array {
		$text = static fn( string $sanitize ): array => array(
			'required'          => false,
			'type'              => 'string',
			'sanitize_callback' => $sanitize,
		);
		return array(
			'description'     => $text( 'sanitize_textarea_field' ),
			'requester_email' => $text( 'sanitize_email' ),
			'requester_phone' => $text( 'sanitize_text_field' ),
			'budget'          => $text( 'sanitize_text_field' ),
			'deadline'        => $text( 'sanitize_text_field' ),
			'page_url'        => $text( 'esc_url_raw' ),
			'type'            => $text( 'sanitize_key' ),
			'priority'        => $text( 'sanitize_key' ),
			'file_keys'       => array(
				'required'          => false,
				'type'              => 'array',
				'items'             => array( 'type' => 'string' ),
				'sanitize_callback' => static fn( $keys ): array => array_values( array_filter( array_map( 'sanitize_key', (array) $keys ), array( Files::class, 'is_key' ) ) ),
			),
		);
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$list_args = array(
			'status'    => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'search'    => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'date_from' => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'date_to'   => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'orderby'   => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
			),
			'order'     => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_key',
			),
			'page'      => array(
				'required'          => false,
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'per_page'  => array(
				'required'          => false,
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
		);
		$this->route( '/service-requests/items', 'GET', array( $this, 'list_items' ), $list_args );

		$this->route(
			'/service-requests/items',
			'POST',
			array( $this, 'create_item' ),
			array_merge(
				array(
					'title' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
				self::field_args()
			)
		);

		$this->route(
			'/service-requests/items/bulk',
			'POST',
			array( $this, 'bulk' ),
			array(
				'action' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
				),
				'ids'    => array(
					'required'          => true,
					'type'              => 'array',
					'items'             => array( 'type' => 'integer' ),
					'sanitize_callback' => static fn( $ids ): array => array_values( array_filter( array_map( 'absint', (array) $ids ) ) ),
				),
				'status' => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
				),
			)
		);

		$this->route( '/service-requests/items/(?P<id>\d+)', 'GET', array( $this, 'get_item' ) );

		$this->route( '/service-requests/files', 'POST', array( $this, 'upload_file' ) );
		$this->route( '/service-requests/files/(?P<id>\d+)/(?P<key>[a-f0-9]{32})', 'GET', array( $this, 'download_file' ) );

		$this->route(
			'/service-requests/items/(?P<id>\d+)',
			'POST',
			array( $this, 'update_item' ),
			array_merge(
				array(
					'title'      => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'admin_note' => array(
						'required' => false,
						'type'     => 'string',
					),
					'status'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
				self::field_args()
			)
		);

		$this->route(
			'/service-requests/items/(?P<id>\d+)',
			'DELETE',
			array( $this, 'delete_item' )
		);

		$this->route(
			'/service-requests/items/(?P<id>\d+)/status',
			'POST',
			array( $this, 'update_status' ),
			array(
				'status' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);

		$this->route(
			'/service-requests/items/(?P<id>\d+)/reply',
			'POST',
			array( $this, 'reply' ),
			array(
				'body' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			)
		);

		$this->route(
			'/service-requests/items/(?P<id>\d+)/resync',
			'POST',
			array( $this, 'resync' )
		);
	}

	/**
	 * Requests filtered, searched, sorted and paged, plus whether the site is paired.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list_items( WP_REST_Request $request ) {
		$result = $this->module->query_items(
			array(
				'status'    => (string) $request->get_param( 'status' ),
				'search'    => (string) $request->get_param( 'search' ),
				'date_from' => (string) $request->get_param( 'date_from' ),
				'date_to'   => (string) $request->get_param( 'date_to' ),
				'orderby'   => (string) $request->get_param( 'orderby' ),
				'order'     => (string) $request->get_param( 'order' ),
				'page'      => (int) $request->get_param( 'page' ),
				'per_page'  => (int) $request->get_param( 'per_page' ),
			)
		);
		$result['sync_enabled'] = $this->module->sync_enabled();
		$result['sync_mode']    = CentralClient::mode();
		return $this->ok( $result );
	}

	/**
	 * Upload one file (multipart field `file`). It is private and pending until a request claims it by key.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function upload_file( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) || ! is_array( $files['file'] ) ) {
			return new WP_Error( 'uxstudio_no_file', __( 'No file was sent.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$stored = Files::store_upload( $files['file'] );
		return $stored instanceof WP_Error ? $stored : $this->ok( $stored );
	}

	/**
	 * Stream a file of a request to an administrator (forced download, never rendered in the browser).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function download_file( WP_REST_Request $request ) {
		$item = $this->module->get_item( absint( $request->get_param( 'id' ) ) );
		$key  = (string) $request->get_param( 'key' );
		$file = null;
		foreach ( (array) ( $item['attachments'] ?? array() ) as $attachment ) {
			if ( ! empty( $attachment['private'] ) && $attachment['id'] === $key ) {
				$file = $attachment;
			}
		}
		$path = null !== $file ? Files::path( $key ) : '';
		if ( null === $file || '' === $path ) {
			return new WP_Error( 'uxstudio_file_not_found', __( 'File not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . ( '' !== $file['mime'] ? $file['mime'] : 'application/octet-stream' ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n", '\\' ), '', $file['filename'] ) . '"; filename*=UTF-8\'\'' . rawurlencode( $file['filename'] ) );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
	/**
	 * One request with its history and attachments.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_item( WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$item = $this->module->get_item( $id );
		if ( null === $item ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Service request not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		// Opening a request fetches the newest answer from UX1 Network app (at most every 30 s per request), so a
		// reply written there shows up at once instead of at the next 5-minute pass.
		if ( $this->module->sync_enabled() && (int) $item['central_ticket_id'] > 0 ) {
			$synced = (string) ( $item['synced_at'] ?? '' );
			if ( '' === $synced || strtotime( $synced ) < current_time( 'timestamp' ) - 30 ) { // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
				Sync::pull_one( $id );
				$item = (array) $this->module->get_item( $id );
			}
		}

		$item['sync_enabled'] = $this->module->sync_enabled();
		$item['sync_mode']    = CentralClient::mode();
		return $this->ok( $item );
	}

	/**
	 * Create a new request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item( WP_REST_Request $request ) {
		$data = array(
			'title'           => (string) $request->get_param( 'title' ),
			'description'     => (string) $request->get_param( 'description' ),
			'requester_email' => (string) $request->get_param( 'requester_email' ),
			'requester_phone' => (string) $request->get_param( 'requester_phone' ),
			'budget'          => (string) $request->get_param( 'budget' ),
			'deadline'        => (string) $request->get_param( 'deadline' ),
			'file_keys'       => (array) $request->get_param( 'file_keys' ),
			'page_url'        => (string) $request->get_param( 'page_url' ),
			'type'            => (string) $request->get_param( 'type' ),
			'priority'        => (string) $request->get_param( 'priority' ),
		);

		if ( '' === trim( $data['title'] ) ) {
			return new WP_Error( 'uxstudio_empty_title', __( 'The title cannot be empty.', 'ux-studio' ), array( 'status' => 400 ) );
		}

		return $this->ok( $this->module->create_item( $data ) );
	}

	/**
	 * Edit a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update_item( WP_REST_Request $request ) {
		$fields = array();
		foreach ( array( 'title', 'description', 'page_url', 'requester_phone', 'budget', 'deadline', 'admin_note', 'status', 'type', 'priority', 'file_keys' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$fields[ $key ] = $request->get_param( $key );
			}
		}

		$result = $this->module->update_item( absint( $request->get_param( 'id' ) ), $fields );
		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}

	/**
	 * Delete or re-status many requests.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function bulk( WP_REST_Request $request ) {
		$ids    = (array) $request->get_param( 'ids' );
		$action = (string) $request->get_param( 'action' );

		if ( 'delete' === $action ) {
			return $this->ok( array( 'affected' => $this->module->bulk_delete( $ids ) ) );
		}
		if ( 'status' === $action ) {
			$result = $this->module->bulk_status( $ids, (string) $request->get_param( 'status' ) );
			return $result instanceof WP_Error ? $result : $this->ok( array( 'affected' => $result ) );
		}
		return new WP_Error( 'uxstudio_invalid_action', __( 'Unknown action.', 'ux-studio' ), array( 'status' => 400 ) );
	}

	/**
	 * Delete a request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delete_item( WP_REST_Request $request ) {
		$id = absint( $request->get_param( 'id' ) );

		if ( ! $this->module->delete_item( $id ) ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Service request not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * Change a request's status.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update_status( WP_REST_Request $request ) {
		$id     = absint( $request->get_param( 'id' ) );
		$status = (string) $request->get_param( 'status' );

		$result = $this->module->update_status( $id, $status );
		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}

	/**
	 * Client reply, delivered into the central conversation.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function reply( WP_REST_Request $request ) {
		$result = $this->module->reply(
			absint( $request->get_param( 'id' ) ),
			(string) $request->get_param( 'body' )
		);

		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}

	/**
	 * Force a sync pass for this request.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resync( WP_REST_Request $request ) {
		$result = $this->module->resync( absint( $request->get_param( 'id' ) ) );

		return $result instanceof WP_Error ? $result : $this->ok( $result );
	}
}
