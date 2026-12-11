<?php
/**
 * Service Requests module - internal requests for changes/work on the site,
 * with media-library-backed attachments.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ServiceRequests;

use UxStudio\Core\ActivityLog;
use UxStudio\Core\CentralApp\SiteKey;
use UxStudio\Modules\BaseModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Ported/redesigned from the legacy service-requests module as a group-C
 * module with its own SPA screen. Works on its own; when the site is paired
 * with UX1 Network app every request is also sent there.
 *
 * Attachments are private (see Files): stored outside the media library in a
 * folder the web server refuses to serve, and downloaded only through an
 * authenticated route. Only random keys come from the client, never a path.
 */
final class Module extends BaseModule {

	private const STATUSES = array( 'open', 'in_progress', 'done', 'rejected' );

	/**
	 * Accepted from the submit form; anything else falls back to the default.
	 * Deliberately narrower than UX1 Network app's own list - `incident` is an
	 * operator's classification, not something a client picks.
	 */
	private const TYPES      = array( 'bug', 'change', 'question', 'task' );
	private const PRIORITIES = array( 'low', 'normal', 'high', 'critical' );

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_head', array( $this, 'menu_styles' ) );

		\UxStudio\Core\DB::ensure_module_tables(
			'service-requests',
			3,
			function ( int $from ): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_service_requests (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						created_at DATETIME NOT NULL,
						title VARCHAR(255) NOT NULL DEFAULT '',
						description LONGTEXT NULL,
						status VARCHAR(20) NOT NULL DEFAULT 'open',
						requester_email VARCHAR(255) NOT NULL DEFAULT '',
						requester_name VARCHAR(255) NOT NULL DEFAULT '',
						requester_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						page_url VARCHAR(500) NOT NULL DEFAULT '',
						type VARCHAR(20) NOT NULL DEFAULT 'bug',
						priority VARCHAR(10) NOT NULL DEFAULT 'normal',
						environment LONGTEXT NULL,
						attachment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						files LONGTEXT NULL,
						requester_phone VARCHAR(50) NOT NULL DEFAULT '',
						budget VARCHAR(100) NOT NULL DEFAULT '',
						deadline DATE NULL,
						admin_note LONGTEXT NULL,
						revisions LONGTEXT NULL,
						updated_at DATETIME NULL,
						central_ticket_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						central_number VARCHAR(20) NOT NULL DEFAULT '',
						central_status VARCHAR(20) NULL,
						central_thread LONGTEXT NULL,
						sync_state VARCHAR(10) NOT NULL DEFAULT 'pending',
						sync_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
						sync_error VARCHAR(500) NOT NULL DEFAULT '',
						last_try_at DATETIME NULL,
						synced_at DATETIME NULL,
						PRIMARY KEY  (id),
						KEY status (status),
						KEY sync_state (sync_state, central_ticket_id)
					) {$charset};"
				);

				// Outbox for client replies. Separate from the request row
				// because one request can have several pending messages and a
				// message that failed to send must not block the next one.
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_service_request_outbox (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						request_id BIGINT UNSIGNED NOT NULL,
						external_id VARCHAR(64) NOT NULL DEFAULT '',
						body LONGTEXT NOT NULL,
						author_name VARCHAR(255) NOT NULL DEFAULT '',
						author_email VARCHAR(255) NOT NULL DEFAULT '',
						attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
						last_error VARCHAR(500) NOT NULL DEFAULT '',
						last_try_at DATETIME NULL,
						created_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						KEY request_id (request_id)
					) {$charset};"
				);
			}
		);

		Sync::schedule();
		DashboardWidget::register( $this );
	}

	/**
	 * Own item on the first level of the WordPress menu (not hidden under Tools),
	 * with a bubble for requests that wait for someone: new ones and ones UX1
	 * Network app waits on the client for. Opens the module screen.
	 */
	public function register_menu(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$count = self::attention_count();
		$label = __( 'Service Requests', 'ux-studio' ) . ( $count > 0 ? ' <span class="update-plugins uxs-sr-bubble"><span class="plugin-count">' . (int) $count . '</span></span>' : '' );
		add_menu_page(
			__( 'Service Requests', 'ux-studio' ),
			$label,
			'manage_options',
			'admin.php?page=ux-studio#/module?id=service-requests',
			'',
			'dashicons-sos',
			59
		);
	}

	/**
	 * The bubble in the colour of the UX1 Studio menu bubbles.
	 */
	public function menu_styles(): void {
		echo '<style>#adminmenu .uxs-sr-bubble{background:#2563eb;color:#fff}</style>';
	}

	/**
	 * Stop the 5-minute sync cron when the module is switched off.
	 */
	public function on_disable(): void {
		Sync::unschedule();
	}

	/**
	 * Register the module REST controller.
	 */
	public function register_rest_routes(): void {
		( new RestController( $this ) )->register_routes();

		// Public on purpose: UX1 Network app reads the public key of this site here to check that a key that
		// signs requests of an unpaired site really belongs to it. Only the PUBLIC key and the address are shown.
		register_rest_route(
			'uxstudio/v1',
			'/identity',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () {
					$key = SiteKey::public_key();
					if ( '' === $key ) {
						return new WP_Error( 'uxstudio_no_signing', __( 'This server cannot sign requests.', 'ux-studio' ), array( 'status' => 501 ) );
					}
					$response = rest_ensure_response(
						array(
							'public_key' => $key,
							'site_url'   => home_url( '/' ),
						)
					);
					$response->header( 'Cache-Control', 'no-store' );
					return $response;
				},
			)
		);
	}

	/**
	 * REST controller class.
	 */
	public function rest_controller(): ?string {
		return RestController::class;
	}

	/**
	 * Settings schema for the generic renderer / embedded Settings tab.
	 */
	public function settings_schema(): array {
		return array(
			array(
				'key'     => 'delivery_email',
				'type'    => 'text',
				'label'   => __( 'Notification e-mail', 'ux-studio' ),
				'help'    => __( 'Where notifications about new service requests are sent. Defaults to the site admin e-mail if left blank.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'send_unpaired',
				'type'    => 'toggle',
				'label'   => __( 'Send requests to UX1 Network app even without pairing', 'ux-studio' ),
				'help'    => __( 'A site that is not paired signs every request with its own key and UX1 Network app checks the key on the address of this site. Replies and the status come back the same way. Turn off to keep the requests of an unpaired site only here.', 'ux-studio' ),
				'default' => true,
			),
		);
	}

	/**
	 * Whether tickets are mirrored to UX1 Network app (the site is paired).
	 *
	 * The module is complete without it: every request lives in the local
	 * table and is managed from the admin. Pairing only adds the central copy,
	 * the conversation and the status that UX1 Network app owns.
	 */
	public function sync_enabled(): bool {
		return CentralClient::is_configured();
	}

	/**
	 * Allowed local statuses.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return self::STATUSES;
	}

	/**
	 * Fields a request can be sorted by (query value => SQL order expression).
	 *
	 * @var array<string, string>
	 */
	private const ORDER_COLUMNS = array(
		'created_at'     => 'created_at',
		'title'          => 'title',
		'status'         => 'status',
		'requester_name' => 'requester_name',
		'priority'       => "FIELD(priority, 'critical', 'high', 'normal', 'low')",
		'deadline'       => '(deadline IS NULL), deadline',
	);

	/**
	 * Requests filtered, searched, sorted and paged.
	 *
	 * @param array<string, mixed> $args status, search, date_from, date_to (Y-m-d), orderby, order, page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int, page: int, per_page: int, counts: array<string, int>}
	 */
	public function query_items( array $args = array() ): array {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_service_requests";

		$where  = array( '1=1' );
		$params = array();

		$status = (string) ( $args['status'] ?? '' );
		if ( '' !== $status && in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(title LIKE %s OR description LIKE %s OR requester_name LIKE %s OR requester_email LIKE %s OR central_number LIKE %s OR admin_note LIKE %s OR page_url LIKE %s)';
			$params   = array_merge( $params, array_fill( 0, 7, $like ) );
		}

		$from = self::clean_date( (string) ( $args['date_from'] ?? '' ) );
		if ( '' !== $from ) {
			$where[]  = 'created_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		$to = self::clean_date( (string) ( $args['date_to'] ?? '' ) );
		if ( '' !== $to ) {
			$where[]  = 'created_at <= %s';
			$params[] = $to . ' 23:59:59';
		}

		$where_sql = implode( ' AND ', $where );

		$orderby  = (string) ( $args['orderby'] ?? 'created_at' );
		$order    = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$order_by = self::ORDER_COLUMNS[ $orderby ] ?? self::ORDER_COLUMNS['created_at'];
		// Newest first inside equal values, so the order is stable between pages.
		$order_sql = $order_by . ' ' . $order . ', id DESC';

		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) ( array() === $params ? $wpdb->get_var( $count_sql ) : $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$pages     = max( 1, (int) ceil( $total / $per_page ) );
		$page      = min( $page, $pages );

		$rows_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d";
		$rows     = $wpdb->get_results(
			$wpdb->prepare( $rows_sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		$counts = array_fill_keys( self::STATUSES, 0 );
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['n'];
			}
		}

		return array(
			'items'    => array_map( array( $this, 'format_row' ), is_array( $rows ) ? $rows : array() ),
			'total'    => $total,
			'pages'    => $pages,
			'page'     => $page,
			'per_page' => $per_page,
			'counts'   => $counts,
		);
	}

	/**
	 * All requests, newest first, optionally filtered by status (no paging;
	 * used by the Content Sync node and the dashboard widget).
	 *
	 * @param string $status Optional status filter.
	 * @return array<int, array<string, mixed>>
	 */
	public function list_items( string $status = '' ): array {
		global $wpdb;

		if ( '' !== $status && in_array( $status, self::STATUSES, true ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}uxstudio_service_requests WHERE status = %s ORDER BY id DESC",
					$status
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				"SELECT * FROM {$wpdb->prefix}uxstudio_service_requests ORDER BY id DESC",
				ARRAY_A
			);
		}

		$rows = is_array( $rows ) ? $rows : array();
		return array_map( array( $this, 'format_row' ), $rows );
	}

	/**
	 * One request by id.
	 *
	 * @param int $id Row id.
	 */
	public function get_item( int $id ): ?array {
		$row = $this->get_row( $id );
		return null !== $row ? $this->format_row( $row ) : null;
	}

	/**
	 * Raw row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	private function get_row( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}uxstudio_service_requests WHERE id = %d", $id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * A Y-m-d date or an empty string.
	 *
	 * @param string $value Raw value.
	 */
	private static function clean_date( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Private files of a raw row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<int, array{key: string, name: string, size: int, mime: string}>
	 */
	private function files_of( array $row ): array {
		$out = array();
		foreach ( (array) json_decode( (string) ( $row['files'] ?? '' ), true ) as $f ) {
			if ( is_array( $f ) && Files::is_key( $f['key'] ?? null ) ) {
				$out[] = array(
					'key'  => (string) $f['key'],
					'name' => (string) ( $f['name'] ?? $f['key'] ),
					'size' => (int) ( $f['size'] ?? 0 ),
					'mime' => (string) ( $f['mime'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The files a request should have after an edit: the ones it already has
	 * that are still wanted, plus pending uploads of the current user.
	 *
	 * @param array<int, array{key: string, name: string, size: int, mime: string}> $current Files it has now.
	 * @param mixed                                                                  $keys    Wanted keys, in order.
	 * @return array<int, array{key: string, name: string, size: int, mime: string}>
	 */
	private function resolve_files( array $current, $keys ): array {
		$have    = array_column( $current, null, 'key' );
		$wanted  = array_values( array_unique( array_filter( (array) $keys, array( Files::class, 'is_key' ) ) ) );
		$pending = Files::claim( array_values( array_diff( $wanted, array_keys( $have ) ) ) );
		$out     = array();
		foreach ( $wanted as $key ) {
			$entry = $have[ $key ] ?? ( $pending[ $key ] ?? null );
			if ( null !== $entry && count( $out ) < Files::MAX_FILES ) {
				$out[] = $entry;
			}
		}
		return $out;
	}
	/**
	 * Create a new service request and notify the delivery email.
	 *
	 * @param array $data title, description, requester_email, requester_phone, budget, deadline, page_url, type, priority, file_keys.
	 * @return array<string, mixed>
	 */
	public function create_item( array $data ): array {
		global $wpdb;

		$files = $this->resolve_files( array(), $data['file_keys'] ?? array() );

		$user     = wp_get_current_user();
		$page_url = isset( $data['page_url'] ) ? esc_url_raw( (string) $data['page_url'] ) : '';
		$deadline = self::clean_date( (string) ( $data['deadline'] ?? '' ) );
		$now      = current_time( 'mysql' );

		// The environment snapshot is taken HERE, at submit time. Reading it
		// later would describe the site as it is now, not as it was when the
		// client hit the problem - and that difference is what separates a
		// reproducible bug report from a guessing game.
		$environment = Sync::collect_environment( $page_url );

		$row = array(
			'created_at'        => $now,
			'updated_at'        => $now,
			'title'             => mb_substr( sanitize_text_field( (string) $data['title'] ), 0, 255 ),
			'description'       => isset( $data['description'] ) ? sanitize_textarea_field( (string) $data['description'] ) : null,
			'status'            => 'open',
			'requester_email'   => isset( $data['requester_email'] ) && '' !== (string) $data['requester_email']
				? sanitize_email( (string) $data['requester_email'] )
				: (string) $user->user_email,
			'requester_name'    => (string) ( $user->display_name ? $user->display_name : $user->user_login ),
			'requester_user_id' => (int) $user->ID,
			'requester_phone'   => mb_substr( sanitize_text_field( (string) ( $data['requester_phone'] ?? '' ) ), 0, 50 ),
			'budget'            => mb_substr( sanitize_text_field( (string) ( $data['budget'] ?? '' ) ), 0, 100 ),
			'page_url'          => $page_url,
			'type'              => in_array( (string) ( $data['type'] ?? '' ), self::TYPES, true ) ? (string) $data['type'] : 'bug',
			'priority'          => in_array( (string) ( $data['priority'] ?? '' ), self::PRIORITIES, true ) ? (string) $data['priority'] : 'normal',
			'environment'       => (string) wp_json_encode( $environment ),
			'files'             => (string) wp_json_encode( $files ),
			// Without the central channel the request stays local; when the
			// site is paired later, Sync::run() queues these for delivery.
			'sync_state'        => $this->sync_enabled() ? 'pending' : 'local',
		);
		if ( '' !== $deadline ) {
			$row['deadline'] = $deadline;
		}

		$wpdb->insert( "{$wpdb->prefix}uxstudio_service_requests", $row );

		$id = (int) $wpdb->insert_id;
		foreach ( $files as $file ) {
			Files::release_claim( $file['key'] );
		}

		ActivityLog::log( 'service-requests', 'create', 'service_request', $id );

		$item = (array) $this->get_item( $id );
		$this->notify_new_request( $item );

		// Best-effort immediate push so the usual case feels instant. When the
		// UX1 Network app is unreachable the row simply stays `pending` and the
		// 5-minute cron retries it - the request is never lost, which is the
		// entire reason the local row exists.
		if ( $this->sync_enabled() ) {
			$raw = $this->get_row( $id );
			if ( null !== $raw ) {
				Sync::push_one( $raw );
			}
			$item = (array) $this->get_item( $id );
		}

		return $item;
	}

	/**
	 * Fields an administrator may edit, with how a change is recorded.
	 *
	 * @var string[]
	 */
	private const TRACKED = array( 'title', 'description', 'page_url', 'requester_phone', 'budget', 'deadline', 'admin_note', 'status', 'type', 'priority', 'attachments' );

	/**
	 * Edit a request. Every change is added to the history of the request.
	 *
	 * The status of a request that already exists in UX1 Network app is owned
	 * there (it is refreshed on every sync) and is not changed from here.
	 *
	 * @param int                  $id     Row id.
	 * @param array<string, mixed> $fields Subset of title, description, page_url, requester_phone, budget, deadline, admin_note, status, type, priority, file_keys.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_item( int $id, array $fields ) {
		global $wpdb;

		$row = $this->get_row( $id );
		if ( null === $row ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Service request not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		$new = array();
		if ( array_key_exists( 'title', $fields ) ) {
			$title = mb_substr( sanitize_text_field( (string) $fields['title'] ), 0, 255 );
			if ( '' === $title ) {
				return new WP_Error( 'uxstudio_empty_title', __( 'The title cannot be empty.', 'ux-studio' ), array( 'status' => 400 ) );
			}
			$new['title'] = $title;
		}
		if ( array_key_exists( 'description', $fields ) ) {
			$new['description'] = sanitize_textarea_field( (string) $fields['description'] );
		}
		if ( array_key_exists( 'page_url', $fields ) ) {
			$new['page_url'] = esc_url_raw( (string) $fields['page_url'] );
		}
		if ( array_key_exists( 'requester_phone', $fields ) ) {
			$new['requester_phone'] = mb_substr( sanitize_text_field( (string) $fields['requester_phone'] ), 0, 50 );
		}
		if ( array_key_exists( 'budget', $fields ) ) {
			$new['budget'] = mb_substr( sanitize_text_field( (string) $fields['budget'] ), 0, 100 );
		}
		if ( array_key_exists( 'deadline', $fields ) ) {
			$new['deadline'] = self::clean_date( (string) $fields['deadline'] );
		}
		if ( array_key_exists( 'admin_note', $fields ) ) {
			$new['admin_note'] = sanitize_textarea_field( (string) $fields['admin_note'] );
		}
		if ( array_key_exists( 'type', $fields ) && in_array( (string) $fields['type'], self::TYPES, true ) ) {
			$new['type'] = (string) $fields['type'];
		}
		if ( array_key_exists( 'priority', $fields ) && in_array( (string) $fields['priority'], self::PRIORITIES, true ) ) {
			$new['priority'] = (string) $fields['priority'];
		}
		if ( array_key_exists( 'status', $fields ) ) {
			$status = (string) $fields['status'];
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				return new WP_Error( 'uxstudio_invalid_status', __( 'Invalid status.', 'ux-studio' ), array( 'status' => 400 ) );
			}
			if ( (int) $row['central_ticket_id'] <= 0 || ! $this->sync_enabled() ) {
				$new['status'] = $status;
			}
		}

		$old_files = $this->files_of( $row );
		$new_files = null;
		if ( array_key_exists( 'file_keys', $fields ) ) {
			$new_files = $this->resolve_files( $old_files, $fields['file_keys'] );
		}

		$changes = array();
		foreach ( $new as $key => $value ) {
			$before = (string) ( $row[ $key ] ?? '' );
			if ( $before !== (string) $value ) {
				$changes[ $key ] = array(
					'old' => mb_substr( $before, 0, 200 ),
					'new' => mb_substr( (string) $value, 0, 200 ),
				);
			}
		}
		if ( null !== $new_files && array_column( $new_files, 'key' ) !== array_column( $old_files, 'key' ) ) {
			$changes['attachments'] = array(
				'old' => implode( ', ', array_column( $old_files, 'name' ) ),
				'new' => implode( ', ', array_column( $new_files, 'name' ) ),
			);
		}

		if ( array() === $changes ) {
			return (array) $this->get_item( $id );
		}

		$update = $new;
		unset( $update['deadline'] );
		if ( null !== $new_files ) {
			$update['files'] = (string) wp_json_encode( $new_files );
		}
		$update['revisions']  = (string) wp_json_encode( $this->append_revision( $row, $changes ) );
		$update['updated_at'] = current_time( 'mysql' );

		$wpdb->update( "{$wpdb->prefix}uxstudio_service_requests", $update, array( 'id' => $id ) );

		if ( null !== $new_files ) {
			$kept = array_column( $new_files, 'key' );
			foreach ( $old_files as $file ) {
				if ( ! in_array( $file['key'], $kept, true ) ) {
					Files::delete( $file['key'] );
				}
			}
			foreach ( $new_files as $file ) {
				Files::release_claim( $file['key'] );
			}
		}

		// A date column cannot be written as an empty string.
		if ( array_key_exists( 'deadline', $new ) ) {
			$wpdb->query(
				'' === $new['deadline']
					? $wpdb->prepare( "UPDATE {$wpdb->prefix}uxstudio_service_requests SET deadline = NULL WHERE id = %d", $id )
					: $wpdb->prepare( "UPDATE {$wpdb->prefix}uxstudio_service_requests SET deadline = %s WHERE id = %d", $new['deadline'], $id )
			);
		}

		ActivityLog::log( 'service-requests', 'update', 'service_request', $id, array( 'fields' => array_keys( $changes ) ) );
		if ( isset( $changes['status'] ) ) {
			ActivityLog::log( 'service-requests', 'status_change', 'service_request', $id, array( 'status' => $new['status'] ) );
		}

		return (array) $this->get_item( $id );
	}

	/**
	 * History with one more entry, capped so a long-lived request stays small.
	 *
	 * @param array<string, mixed>                          $row     Raw row.
	 * @param array<string, array{old: string, new: string}> $changes Field => old/new.
	 * @return array<int, array<string, mixed>>
	 */
	private function append_revision( array $row, array $changes ): array {
		$history = json_decode( (string) ( $row['revisions'] ?? '' ), true );
		$history = is_array( $history ) ? $history : array();
		$user    = wp_get_current_user();

		$history[] = array(
			'at'      => current_time( 'mysql' ),
			'user'    => (string) ( $user->display_name ? $user->display_name : $user->user_login ),
			'changes' => $changes,
		);
		return array_slice( $history, -100 );
	}

	/**
	 * Add a client reply to the conversation.
	 *
	 * The message is queued and pushed; it is never kept as a local thread row,
	 * because the thread is a mirror of UX1 Network app. Two copies of the same
	 * text would drift the moment either side edited or deleted anything.
	 *
	 * @param int    $id   Local request id.
	 * @param string $body Message text.
	 * @return array<string, mixed>|WP_Error
	 */
	public function reply( int $id, string $body ) {
		$item = $this->get_item( $id );
		if ( null === $item ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Service request not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		if ( ! $this->sync_enabled() ) {
			return new WP_Error(
				'uxstudio_sync_off',
				__( 'The conversation needs the connection to UX1 Network app. Use the internal note instead.', 'ux-studio' ),
				array( 'status' => 409 )
			);
		}
		if ( (int) $item['central_ticket_id'] <= 0 ) {
			return new WP_Error(
				'uxstudio_not_synced',
				__( 'This request has not reached UX1 Network app yet. Try again once it is submitted.', 'ux-studio' ),
				array( 'status' => 409 )
			);
		}

		$user   = wp_get_current_user();
		$result = Sync::queue_reply(
			$id,
			$body,
			(string) ( $user->display_name ? $user->display_name : $user->user_login ),
			(string) $user->user_email
		);

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		ActivityLog::log( 'service-requests', 'reply', 'service_request', $id );

		Sync::pull_one( $id );
		return (array) $this->get_item( $id );
	}

	/**
	 * Force a sync pass for one request (the refresh / send button in the UI).
	 *
	 * @param int $id Local request id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function resync( int $id ) {
		global $wpdb;

		$item = $this->get_item( $id );
		if ( null === $item ) {
			return new WP_Error( 'uxstudio_not_found', __( 'Service request not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		// A human pressing the button asks for another try, also of a site UX1 Network app did not know before.
		delete_transient( CentralClient::UNREGISTERED_FLAG );
		if ( ! $this->sync_enabled() ) {
			return $item;
		}

		if ( (int) $item['central_ticket_id'] > 0 ) {
			Sync::pull_one( $id );
		} else {
			// A human pressing the button means the cause (wrong key, UX1 Network
			// app down) has just been dealt with, so the backoff must not keep
			// the row waiting - the attempt counter is reset. This is also how a
			// request that was only ever local (or migrated) is sent on demand.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}uxstudio_service_requests
					    SET sync_attempts = 0, sync_state = 'pending', sync_error = ''
					  WHERE id = %d",
					$id
				)
			);
			$row = $this->get_row( $id );
			if ( null !== $row ) {
				Sync::push_one( $row );
			}
		}

		Sync::flush_outbox( 10 );
		return (array) $this->get_item( $id );
	}

	/**
	 * Update a request's status.
	 *
	 * @param int    $id     Row id.
	 * @param string $status One of open|in_progress|done|rejected.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_status( int $id, string $status ) {
		return $this->update_item( $id, array( 'status' => $status ) );
	}

	/**
	 * Apply a status to many requests.
	 *
	 * @param int[]  $ids    Row ids.
	 * @param string $status New status.
	 * @return int|WP_Error Rows changed.
	 */
	public function bulk_status( array $ids, string $status ) {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'uxstudio_invalid_status', __( 'Invalid status.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$done = 0;
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			$before = $this->get_item( $id );
			if ( null === $before || $before['status'] === $status || $before['status_locked'] ) {
				continue;
			}
			if ( ! ( $this->update_item( $id, array( 'status' => $status ) ) instanceof WP_Error ) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Delete many requests.
	 *
	 * @param int[] $ids Row ids.
	 * @return int Rows deleted.
	 */
	public function bulk_delete( array $ids ): int {
		$done = 0;
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			if ( $id > 0 && $this->delete_item( $id ) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Delete a request (does not delete the underlying media attachments).
	 *
	 * @param int $id Row id.
	 */
	public function delete_item( int $id ): bool {
		global $wpdb;

		$row = $this->get_row( $id );
		if ( null === $row ) {
			return false;
		}

		$deleted = $wpdb->delete( "{$wpdb->prefix}uxstudio_service_requests", array( 'id' => $id ), array( '%d' ) );

		if ( $deleted ) {
			// Unsent replies of a request that no longer exists would only fail forever.
			$wpdb->delete( "{$wpdb->prefix}uxstudio_service_request_outbox", array( 'request_id' => $id ), array( '%d' ) );
			foreach ( $this->files_of( $row ) as $file ) {
				Files::delete( $file['key'] );
			}
			ActivityLog::log( 'service-requests', 'delete', 'service_request', $id );
		}

		return (bool) $deleted;
	}

	/**
	 * Requests that need someone's attention: new ones and ones UX1 Network
	 * app is waiting on the client for. Drives the menu bubble.
	 */
	public static function attention_count(): int {
		global $wpdb;
		$table = "{$wpdb->prefix}uxstudio_service_requests";
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'open' OR central_status = 'waiting_client'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Email the configured delivery address (or the site admin) about a new
	 * request: an HTML summary with the attached files. Best-effort: failures
	 * are not surfaced to the API caller.
	 *
	 * @param array $item Formatted request row.
	 */
	private function notify_new_request( array $item ): void {
		$mail = $this->build_notification( $item );
		wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'], $mail['attachments'] );
		Files::remove_temp_copies( $mail['attachments'] );
	}

	/**
	 * The notification e-mail of a request, ready to send.
	 *
	 * @param array $item Formatted request row.
	 * @return array{to: string, subject: string, message: string, headers: string[], attachments: string[]}
	 */
	public function build_notification( array $item ): array {
		$to = (string) $this->settings->get( 'delivery_email', '' );
		if ( '' === $to || ! is_email( $to ) ) {
			$to = (string) get_option( 'admin_email' );
		}

		$subject = sprintf(
			/* translators: 1: request number, 2: request title */
			__( '[Service request #%1$d] %2$s', 'ux-studio' ),
			(int) $item['id'],
			$item['title']
		);

		$rows = array(
			__( 'Title', 'ux-studio' )       => (string) $item['title'],
			__( 'Requester', 'ux-studio' )   => trim( (string) $item['requester_name'] . ' <' . (string) $item['requester_email'] . '>' ),
			__( 'Phone', 'ux-studio' )       => (string) $item['requester_phone'],
			__( 'Page', 'ux-studio' )        => (string) $item['page_url'],
			__( 'Type', 'ux-studio' )        => (string) $item['type'],
			__( 'Urgency', 'ux-studio' )     => (string) $item['priority'],
			__( 'Budget', 'ux-studio' )      => (string) $item['budget'],
			__( 'Deadline', 'ux-studio' )    => (string) $item['deadline'],
			__( 'Description', 'ux-studio' ) => (string) ( $item['description'] ?? '' ),
		);

		$html = '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:14px;max-width:640px;">';
		foreach ( $rows as $label => $value ) {
			if ( '' === trim( $value ) ) {
				continue;
			}
			$html .= '<tr><td style="border-bottom:1px solid #e5e5e5;color:#555;vertical-align:top;white-space:nowrap;"><strong>' . esc_html( $label ) . '</strong></td>'
				. '<td style="border-bottom:1px solid #e5e5e5;">' . nl2br( esc_html( $value ) ) . '</td></tr>';
		}
		$html .= '</table>';

		// Files travel as copies under their real name, up to a total size most mail servers still accept.
		$files = array();
		$total = 0;
		foreach ( (array) $item['attachments'] as $attachment ) {
			if ( $total + (int) $attachment['size'] > 10 * MB_IN_BYTES ) {
				continue;
			}
			$copy = ! empty( $attachment['private'] ) ? Files::temp_copy( (string) $attachment['id'], (string) $attachment['filename'] ) : '';
			if ( '' !== $copy ) {
				$files[] = $copy;
				$total  += (int) $attachment['size'];
			}
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( is_email( (string) $item['requester_email'] ) ) {
			$headers[] = 'Reply-To: ' . $item['requester_email'];
		}

		return array(
			'to'          => $to,
			'subject'     => $subject,
			'message'     => $html,
			'headers'     => $headers,
			'attachments' => $files,
		);
	}

	/**
	 * Normalize a raw DB row for REST output (types).
	 *
	 * @param array $row Raw row from $wpdb.
	 * @return array<string, mixed>
	 */
	private function format_row( array $row ): array {
		$thread      = json_decode( (string) ( $row['central_thread'] ?? '' ), true );
		$environment = json_decode( (string) ( $row['environment'] ?? '' ), true );
		$revisions   = json_decode( (string) ( $row['revisions'] ?? '' ), true );

		$attachments = array();
		foreach ( $this->files_of( $row ) as $file ) {
			$attachments[] = array(
				'id'       => $file['key'],
				// Served by the download route, to a logged-in administrator only.
				'url'      => Files::url( (int) $row['id'], $file['key'] ),
				'filename' => $file['name'],
				'size'     => $file['size'],
				'mime'     => $file['mime'],
				'private'  => true,
			);
		}
		// Requests filed before attachments became private point at a media library item.
		$legacy_id = (int) ( $row['attachment_id'] ?? 0 );
		if ( $legacy_id > 0 && is_string( wp_get_attachment_url( $legacy_id ) ) ) {
			$path          = get_attached_file( $legacy_id );
			$attachments[] = array(
				'id'       => 'media-' . $legacy_id,
				'url'      => (string) wp_get_attachment_url( $legacy_id ),
				'filename' => is_string( $path ) ? wp_basename( $path ) : '',
				'size'     => is_string( $path ) && is_readable( $path ) ? (int) filesize( $path ) : 0,
				'mime'     => (string) get_post_mime_type( $legacy_id ),
				'private'  => false,
			);
		}
		$deadline = (string) ( $row['deadline'] ?? '' );

		return array(
			'id'                => (int) $row['id'],
			'created_at'        => $row['created_at'],
			'updated_at'        => (string) ( $row['updated_at'] ?? '' ),
			'title'             => $row['title'],
			'description'       => $row['description'],
			'status'            => $row['status'],
			// The status of a ticket that exists in UX1 Network app is theirs.
			'status_locked'     => (int) ( $row['central_ticket_id'] ?? 0 ) > 0 && $this->sync_enabled(),
			'requester_email'   => $row['requester_email'],
			'requester_name'    => (string) ( $row['requester_name'] ?? '' ),
			'requester_phone'   => (string) ( $row['requester_phone'] ?? '' ),
			'budget'            => (string) ( $row['budget'] ?? '' ),
			'deadline'          => '0000-00-00' === $deadline ? '' : $deadline,
			'admin_note'        => (string) ( $row['admin_note'] ?? '' ),
			'revisions'         => self::normalize_revisions( $revisions ),
			'page_url'          => (string) ( $row['page_url'] ?? '' ),
			'type'              => (string) ( $row['type'] ?? 'bug' ),
			'priority'          => (string) ( $row['priority'] ?? 'normal' ),
			'environment'       => is_array( $environment ) ? $environment : array(),
			'attachment_id'     => (int) $row['attachment_id'],
			'attachments'       => $attachments,
			// Everything below is UX1 Network app's answer, mirrored here.
			'central_ticket_id' => (int) ( $row['central_ticket_id'] ?? 0 ),
			'central_number'    => (string) ( $row['central_number'] ?? '' ),
			'central_status'    => (string) ( $row['central_status'] ?? '' ),
			'thread'            => is_array( $thread ) ? $thread : array(),
			'sync_state'        => (string) ( $row['sync_state'] ?? 'pending' ),
			'sync_error'        => (string) ( $row['sync_error'] ?? '' ),
			'synced_at'         => $row['synced_at'] ?? null,
		);
	}

	/**
	 * History newest first. Entries migrated from the legacy module use the
	 * keys timestamp / user_name; both shapes come out as at / user / changes.
	 *
	 * @param mixed $revisions Decoded JSON.
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalize_revisions( $revisions ): array {
		$out = array();
		foreach ( is_array( $revisions ) ? $revisions : array() as $rev ) {
			if ( ! is_array( $rev ) || ! is_array( $rev['changes'] ?? null ) ) {
				continue;
			}
			$out[] = array(
				'at'      => (string) ( $rev['at'] ?? $rev['timestamp'] ?? '' ),
				'user'    => (string) ( $rev['user'] ?? $rev['user_name'] ?? '' ),
				'changes' => $rev['changes'],
			);
		}
		return array_reverse( $out );
	}
}
