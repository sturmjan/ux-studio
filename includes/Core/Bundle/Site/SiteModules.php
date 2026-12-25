<?php
/**
 * Settings and data of the UX1 Studio modules that UX1 Studio on EmDash has too.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Reads options and tables directly, so it also works when UX1 Studio is switched off. Secrets are
 * never read into the export; their names go to the report.
 */
final class SiteModules {

	/** Modules of the EmDash plugin whose settings keys match the WordPress ones. */
	public const SHARED = array(
		'consent', 'pixel-tag-manager', 'redirect-404-to-homepage', 'ai-markdown', 'forms', 'opening-hours',
		'review-aggregator', 'google-review-request', 'top-bar', 'analytics', 'popup-manager', 'exit-popup',
		'service-requests', 'maintenance-mode', 'email-health', 'indexing-notice', 'dashboard-widgets', 'guide',
		'stock-photos', 'auto-image-upload', 'disable-video-uploads', 'svg-upload', 'code-snippets',
		'external-permalinks', 'link-manager', 'auto-unpublish', 'notice-board', 'export-posts', 'export-users',
		'download-files', 'instagram-feed', 'dns-manager', 'push-notifications',
	);

	/** Settings keys that hold a secret. */
	private const SECRET = '/secret|passw|token|api_?key|apikey|private|licen[sc]e|salt|credential|(^|_)key$/i';
	private const PUBLIC_KEYS = array( 'turnstile_site_key' );

	private SiteWriter $out;

	public function __construct( SiteWriter $out ) {
		$this->out = $out;
	}

	public function export(): void {
		$active  = (array) get_option( 'uxstudio_active_modules', array() );
		$modules = array();
		foreach ( self::SHARED as $id ) {
			$stored  = get_option( 'uxstudio_' . str_replace( '-', '_', $id ), null );
			$enabled = in_array( $id, $active, true );
			$data    = $this->data( $id );
			if ( null === $stored && ! $enabled && ! $data ) {
				continue;
			}
			$modules[ $id ] = array(
				'enabled'  => $enabled,
				'settings' => (object) $this->clean( $id, (array) ( $stored ?? array() ) ),
				'data'     => (object) $data,
			);
		}
		$this->out->json( 'modules', (object) $modules );

		foreach ( $active as $id ) {
			if ( ! in_array( $id, self::SHARED, true ) && ! in_array( $id, array( 'redirects', 'email-log', 'activity-log', 'security-optimization', 'bot-throttle', 'content-sync' ), true ) ) {
				$this->out->note( 'module:' . $id, 'The EmDash plugin has no module that receives this UX1 Studio module.' );
			}
		}
		if ( array_intersect( $active, array( 'security-optimization', 'bot-throttle', 'content-sync', 'email-log', 'activity-log' ) ) ) {
			$this->out->note( 'ux1-bundle', 'Security, bot throttle, content sync and the logs travel in the ux1-bundle (wp uxstudio bundle export): run it too.' );
		}
		global $wpdb;
		foreach ( (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'uxstudio\\_secret\\_%' AND option_value <> ''" ) as $name ) {
			$this->out->note( 'secret:' . substr( $name, strlen( 'uxstudio_secret_' ) ), 'A secret is stored on the source. It is not exported: enter it by hand in EmDash.' );
		}
	}

	/**
	 * Settings without secrets; nested lists are cleaned too.
	 *
	 * @param array<int|string, mixed> $values Stored settings.
	 * @return array<int|string, mixed>
	 */
	private function clean( string $id, array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( is_string( $key ) && preg_match( self::SECRET, $key ) && ! in_array( $key, self::PUBLIC_KEYS, true ) ) {
				unset( $values[ $key ] );
				if ( '' !== $value && false !== $value && null !== $value && array() !== $value && ! is_bool( $value ) ) {
					$this->out->note( "secret:{$id}.{$key}", 'A secret is stored on the source. It is not exported: enter it by hand in EmDash.' );
				}
			} elseif ( is_array( $value ) ) {
				$values[ $key ] = $this->clean( $id, $value );
			}
		}
		return $values;
	}

	/** @return array<int, array<string, mixed>> Rows of a UX1 table, nothing when it does not exist. */
	private function rows( string $table, string $columns = '*', string $where = '1=1' ): array {
		global $wpdb;
		$name = $wpdb->prefix . $table;
		if ( $name !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
			return array();
		}
		return (array) $wpdb->get_results( "SELECT {$columns} FROM {$name} WHERE {$where} ORDER BY id ASC LIMIT 5000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- constants of this class.
	}

	/** @return array<int, object> */
	private function posts( string $type ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_status, post_date_gmt FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY ID ASC", $type ) );
	}

	/** @return mixed */
	private function meta_json( int $post, string $key ) {
		$value = get_post_meta( $post, $key, true );
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			return null === $decoded ? $value : $decoded;
		}
		return $value;
	}

	/** @return array<string, mixed> */
	private function data( string $id ): array {
		$data = array();
		switch ( $id ) {
			case 'popup-manager':
				foreach ( $this->posts( 'uxstudio_popup' ) as $post ) {
					$data['popups'][] = array(
						'key'       => (int) $post->ID,
						'title'     => $post->post_title,
						'status'    => 'publish' === $post->post_status ? 'publish' : 'draft',
						'created'   => (int) strtotime( $post->post_date_gmt . ' UTC' ),
						'content'   => $this->meta_json( (int) $post->ID, '_uxstudio_popup_content' ),
						'trigger'   => $this->meta_json( (int) $post->ID, '_uxstudio_popup_trigger' ),
						'targeting' => $this->meta_json( (int) $post->ID, '_uxstudio_popup_targeting' ),
					);
				}
				break;
			case 'opening-hours':
				foreach ( $this->posts( 'uxstudio_location' ) as $post ) {
					$item = array(
						'key'    => (int) $post->ID,
						'title'  => $post->post_title,
						'status' => $post->post_status,
					);
					foreach ( array( 'address', 'phone', 'lat', 'lng', 'hours', 'exceptions', 'announcements', 'override_until', 'override_reason', 'ordering' ) as $field ) {
						$item[ $field ] = $this->meta_json( (int) $post->ID, '_uxstudio_oh_' . $field );
					}
					$data['locations'][] = $item;
				}
				break;
			case 'code-snippets':
				foreach ( $this->rows( 'uxstudio_code_snippets' ) as $row ) {
					$data['snippets'][] = array(
						'key'          => (int) $row['id'],
						'name'         => $row['title'],
						'type'         => $row['type'],
						'run_location' => $row['run_location'],
						'post_types'   => $row['post_types'],
						'conditions'   => $row['conditions'],
						'enabled'      => (bool) (int) $row['enabled'],
						'code'         => $this->snippet_code( (string) $row['file_path'], (string) $row['type'] ),
					);
				}
				break;
			case 'notice-board':
				foreach ( $this->rows( 'uxstudio_notice_board_categories' ) as $row ) {
					$data['categories'][] = array(
						'slug'  => $row['slug'],
						'name'  => $row['name'],
						'order' => (int) $row['sort_order'],
					);
				}
				foreach ( $this->rows( 'uxstudio_notice_board' ) as $row ) {
					$data['notices'][] = array(
						'key'          => (int) $row['id'],
						'title'        => $row['title'],
						'body'         => $row['body'],
						'category'     => $row['category'],
						'reference'    => $row['reference'],
						'attachments'  => array_map( 'intval', (array) json_decode( (string) $row['attachments'], true ) ),
						'publish_date' => substr( (string) $row['publish_date'], 0, 10 ),
						'expiry_date'  => substr( (string) $row['expiry_date'], 0, 10 ),
						'archived'     => (bool) (int) $row['is_archived'],
					);
				}
				foreach ( $this->rows( 'uxstudio_notice_board_subscriptions', '*', 'confirmed = 1' ) as $row ) {
					$data['subscribers'][] = array(
						'email'      => $row['email'],
						'categories' => array_values( (array) json_decode( (string) $row['categories'], true ) ),
					);
				}
				break;
			case 'exit-popup':
				foreach ( $this->rows( 'uxstudio_exit_popup_emails', 'id, created_at, email, page_url' ) as $row ) {
					$data['subscribers'][] = array(
						'email'      => $row['email'],
						'page_url'   => $row['page_url'],
						'created_at' => get_gmt_from_date( $row['created_at'], 'Y-m-d\TH:i:s\Z' ),
					);
				}
				break;
			case 'download-files':
				foreach ( $this->rows( 'uxstudio_download_files' ) as $row ) {
					$data['files'][] = array(
						'key'           => (int) $row['id'],
						'title'         => $row['title'],
						'attachment'    => (int) $row['attachment_id'],
						'category'      => (string) ( $row['category'] ?? '' ),
						'require_login' => (bool) (int) $row['require_login'],
						'count'         => (int) $row['download_count'],
						'post_id'       => (int) ( $row['post_id'] ?? 0 ),
					);
				}
				break;
		}
		return $data;
	}

	/** The user's code from a stored snippet file, without the generated header and wrapper. */
	private function snippet_code( string $path, string $type ): string {
		$real = realpath( $path );
		if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) ) ) ) {
			$this->out->note( 'module:code-snippets', 'The file of a snippet is missing: its code is not exported.', 1 );
			return '';
		}
		$content = (string) file_get_contents( $real );
		$end     = strpos( $content, '*/' );
		$code    = false === $end ? $content : ltrim( substr( $content, $end + 2 ), "\r\n" );
		if ( 'php' !== $type ) {
			$code = (string) preg_replace( '/^\s*\?>\r?\n?/', '', $code );
		}
		if ( ( 'js' === $type && preg_match( '/<script[^>]*>\s*(.*?)(?:\r?\n)?<\/script>\s*$/is', $code, $m ) )
			|| ( 'css' === $type && preg_match( '/<style[^>]*>\s*(.*?)(?:\r?\n)?<\/style>\s*$/is', $code, $m ) ) ) {
			return $m[1];
		}
		return $code;
	}
}
