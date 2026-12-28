<?php
/**
 * Collects what the EmDash connector can receive and writes it as a ux1-bundle.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

use UxStudio\Core\Modules;
use UxStudio\Core\Security;
use UxStudio\Modules\ContentSync\Module as ContentSync;
use UxStudio\Modules\Redirects\NotFoundLog;
use UxStudio\Modules\Redirects\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Strictly read only: get_option() and SELECT, nothing else. Only listed keys and columns are exported
 * (a whitelist), everything else is named in the report with the reason.
 */
final class Exporter {

	public const MAX_REDIRECTS = 20000;
	public const MAX_EMAILS    = 5000;
	public const MAX_ACTIVITY  = 1000;
	public const ACTIVITY_DAYS = 30;
	private const REVIEW_BATCH = 1000;

	/** Settings of each module that the importer understands. */
	private const SETTINGS = array(
		'email-log'             => array( 'retention_days' ),
		'security-optimization' => array( 'security_headers', 'enable_hsts', 'csp_mode', 'csp_custom_allowlist', 'ip_firewall_allowlist' ),
		'bot-throttle'          => array( 'enabled', 'requests_per_minute', 'blacklist_ua', 'whitelist_ip' ),
		'content-sync'          => array( 'central_app_url' ),
	);

	private const NOTES = array(
		'email-log'             => 'Message bodies, headers and attachment names are not transferred: the EmDash log stores none of them. The "detect source" option has no counterpart.',
		'activity-log'          => 'Only entries of the last 30 days, at most 1000, without extra details. The retention setting is fixed in EmDash (30 days).',
		'security-optimization' => 'Only security headers, HSTS, CSP mode and extra sources, and the firewall allowlist. IP and country bans, custom login URL, login limits, two factor, CAPTCHA, upload guard, CSP violations and .htaccess rules have no counterpart.',
		'bot-throttle'          => 'Only the request limit, blocked user agents and allowed addresses. Category rules, the request log, counters and existing bans are not transferred.',
		'content-sync'          => 'Only the address of UX1 Network app and, with secrets, the node key. Sites, SSO settings and the synchronization log are not transferred.',
		'redirects'             => 'Hit counters are not transferred.',
		'reviews'               => 'Product reviews with rating, sub-ratings, author name, text, date, status and replies. E-mail, IP address, photos, videos, votes and review forms are not transferred. Import them with the ux1-marketing plugin after the products.',
	);

	private const REASONS = array(
		'pixel-tag-manager' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'consent' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'ai-markdown' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'opening-hours' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'review-aggregator' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'google-review-request' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'redirect-404-to-homepage' => 'Settings and data are not transferred. The ux1-marketing plugin of EmDash has this feature: set it up there by hand.',
		'forms'                    => 'Forms and their submissions are not transferred and stay on the source: recreate the forms in the EmDash forms module (ux1-marketing).',
		'smtp-email'               => 'The EmDash plugin sends no mail itself: configure an email provider plugin in EmDash.',
		'performance-optimization' => 'The EmDash plugin only audits performance; optimization settings have no counterpart.',
	);

	private Modules $modules;

	/** @var array<int, array<string, mixed>> */
	private array $report = array();

	/** @var array<string, array<string, string>> */
	private array $secrets = array();

	public function __construct( Modules $modules ) {
		$this->modules = $modules;
	}

	/**
	 * Export to a new ZIP file.
	 *
	 * @param string      $path ZIP to create.
	 * @param string|null $key  One-time key: secrets go in, encrypted. Null: they are left out and reported.
	 * @return array{manifest:array<string,mixed>,report:array<int,array<string,mixed>>,readiness:array<int,array<string,mixed>>}
	 * @throws \RuntimeException When the file cannot be written or the key is unusable.
	 */
	public function export( string $path, ?string $key = null ): array {
		$this->report  = array();
		$this->secrets = array();
		$enabled       = $this->modules->enabled_ids();
		$modules       = array();

		$this->add( $modules, 'redirects', $this->redirects( in_array( 'redirects', $enabled, true ) ) );
		$this->add( $modules, 'email-log', $this->email_log() );
		$this->add( $modules, 'activity-log', $this->activity_log() );
		$this->add( $modules, 'reviews', $this->reviews() );
		foreach ( array( 'security-optimization', 'bot-throttle', 'content-sync' ) as $id ) {
			if ( in_array( $id, $enabled, true ) ) {
				$this->add( $modules, $id, array( 'settings' => $this->settings( $id ), 'records' => array() ) );
			}
		}
		if ( in_array( 'bot-throttle', $enabled, true ) ) {
			$this->secret( 'bot-throttle', 'central_report_secret', (string) ( $this->stored( 'bot-throttle' )['central_report_secret'] ?? '' ) );
		}
		if ( in_array( 'content-sync', $enabled, true ) ) {
			$this->secret( 'content-sync', 'node_api_key', Security::get_secret( ContentSync::SECRET_NODE_KEY ) );
		}

		$this->report_others( array_keys( $modules ), $enabled );
		// The importer on EmDash shows `not_transferred`, so the findings are listed there too.
		$readiness = Readiness::scan();
		foreach ( array_slice( $readiness, 0, 500 ) as $finding ) {
			$this->not_transferred( 'site', $finding['id'], ucfirst( $finding['severity'] ) . ': ' . mb_substr( $finding['reason'], 0, 980 ), $finding['count'] ?? null );
		}

		$home      = strtolower( untrailingslashit( home_url() ) );
		$source_id = substr( hash( 'sha256', $home ), 0, 32 );
		$block     = null;
		if ( $this->secrets ) {
			if ( null !== $key ) {
				$block = Cipher::encrypt( $this->secrets, $key, $source_id );
			} else {
				foreach ( $this->secrets as $module => $values ) {
					$this->not_transferred( $module, 'secrets', 'Secrets left out (no one-time key given): ' . implode( ', ', array_keys( $values ) ) . '.' );
				}
			}
		}

		$manifest = Writer::write(
			$path,
			array(
				'id'             => $source_id,
				'cms'            => 'wordpress',
				'cms_version'    => (string) get_bloginfo( 'version' ),
				'url'            => home_url( '/' ),
				'plugin_version' => defined( 'UXSTUDIO_VERSION' ) ? UXSTUDIO_VERSION : '',
			),
			$modules,
			$this->report,
			$block,
			gmdate( 'Y-m-d\TH:i:s\Z' ),
			$readiness
		);
		return array(
			'manifest'  => $manifest,
			'report'    => $this->report,
			'readiness' => $readiness,
		);
	}

	/**
	 * Keep a module only when it has something to transfer.
	 *
	 * @param array<string, mixed> $modules Collected modules.
	 * @param string               $id      Module id.
	 * @param array{settings:array<string,mixed>,records:array<int,array<string,mixed>>} $data Data.
	 */
	private function add( array &$modules, string $id, array $data ): void {
		if ( ! $data['settings'] && ! $data['records'] ) {
			return;
		}
		$modules[ $id ] = $data;
		if ( isset( self::NOTES[ $id ] ) ) {
			$this->not_transferred( $id, 'partial', self::NOTES[ $id ] );
		}
	}

	private function not_transferred( string $module, string $item, string $reason, ?int $count = null ): void {
		$entry = array(
			'module' => $module,
			'item'   => $item,
			'reason' => $reason,
		);
		if ( null !== $count ) {
			$entry['count'] = $count;
		}
		$this->report[] = $entry;
	}

	private function secret( string $module, string $key, string $value ): void {
		if ( '' !== $value ) {
			$this->secrets[ $module ][ $key ] = $value;
		}
	}

	/** @return array<string, mixed> Stored option of a module. */
	private function stored( string $id ): array {
		return (array) get_option( 'uxstudio_' . str_replace( '-', '_', $id ), array() );
	}

	/**
	 * Effective values of the listed keys: stored, else the default of the schema.
	 *
	 * @return array<string, mixed>
	 */
	private function settings( string $id ): array {
		$stored   = $this->stored( $id );
		$defaults = array();
		$instance = $this->modules->instance( $id );
		foreach ( $instance ? $instance->settings_schema() : array() as $field ) {
			if ( isset( $field['key'] ) && array_key_exists( 'default', $field ) ) {
				$defaults[ $field['key'] ] = $field['default'];
			}
		}
		$out = array();
		foreach ( self::SETTINGS[ $id ] ?? array() as $key ) {
			if ( array_key_exists( $key, $stored ) ) {
				$out[ $key ] = $stored[ $key ];
			} elseif ( array_key_exists( $key, $defaults ) ) {
				$out[ $key ] = $defaults[ $key ];
			}
		}
		return $out;
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Rows of a fixed table. A failed query stops the export: an empty list must never stand for an error.
	 *
	 * @param string $sql Prepared or constant SQL.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException On a database error.
	 */
	private function rows( string $sql ): array {
		global $wpdb;
		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the callers.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Database read failed: ' . $wpdb->last_error );
		}
		return $rows;
	}

	private function count_rows( string $table ): int {
		$rows = $this->rows( "SELECT COUNT(*) AS n FROM {$table}" );
		return (int) ( $rows[0]['n'] ?? 0 );
	}

	/** Site local DATETIME to ISO 8601 UTC. */
	private function utc( string $local ): string {
		return (string) get_gmt_from_date( $local, 'Y-m-d\TH:i:s\Z' );
	}

	/** A URL of this site becomes a path, anything else stays as it is. */
	private function relative( string $url ): string {
		$home = untrailingslashit( home_url() );
		if ( 0 === strcasecmp( $url, $home ) ) {
			return '/';
		}
		if ( 0 === stripos( $url, $home . '/' ) ) {
			return substr( $url, strlen( $home ) );
		}
		return $url;
	}

	/** @return array{settings:array<string,mixed>,records:array<int,array<string,mixed>>} */
	private function redirects( bool $active ): array {
		global $wpdb;
		$out     = array(
			'settings' => array(),
			'records'  => array(),
		);

		$log = NotFoundLog::table();
		if ( $this->table_exists( $log ) ) {
			$count = $this->count_rows( $log );
			if ( $count > 0 ) {
				$this->not_transferred( 'redirects', '404-log', 'EmDash offers plugins no API to write its 404 log.', $count );
			}
		}
		$table = Repository::table();
		if ( ! $this->table_exists( $table ) ) {
			return $out;
		}
		$total = $this->count_rows( $table );
		if ( $total > self::MAX_REDIRECTS ) {
			$this->not_transferred( 'redirects', 'rules', 'Over the limit of one bundle.', $total - self::MAX_REDIRECTS );
		}
		foreach ( $this->rows( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id ASC LIMIT %d", self::MAX_REDIRECTS ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$regex  = 'regex' === $row['match_type'];
			$target = $regex ? (string) $row['target'] : $this->relative( Repository::resolve_target( $row ) );
			$query  = (string) ( $row['query_mode'] ?? '' );

			$out['records'][] = array(
				'key'            => (string) $row['id'],
				'source'         => $this->relative( (string) $row['source'] ),
				'destination'    => $target,
				'type'           => (int) $row['code'],
				// Rules of a switched off module do nothing on the source, so they arrive switched off.
				'enabled'        => $active && (bool) (int) $row['enabled'],
				'match'          => (string) $row['match_type'],
				'query_mode'     => '' === $query ? 'default' : $query,
				'case_sensitive' => (bool) (int) ( $row['case_sensitive'] ?? 0 ),
				'conditions'     => ! in_array( (string) ( $row['conditions'] ?? '' ), array( '', '[]', '{}', 'null' ), true ),
			);
		}
		if ( ! $active && $out['records'] ) {
			$this->not_transferred( 'redirects', 'enabled-state', 'The module is switched off on the source, so all rules are imported switched off.' );
		}
		return $out;
	}

	/** @return array{settings:array<string,mixed>,records:array<int,array<string,mixed>>} */
	private function email_log(): array {
		global $wpdb;
		$enabled = in_array( 'email-log', $this->modules->enabled_ids(), true );
		$out     = array(
			'settings' => $enabled ? $this->settings( 'email-log' ) : array(),
			'records'  => array(),
		);
		$table   = $wpdb->prefix . 'uxstudio_email_log';
		if ( ! $this->table_exists( $table ) ) {
			return $out;
		}
		$total = $this->count_rows( $table );
		if ( $total > self::MAX_EMAILS ) {
			$this->not_transferred( 'email-log', 'entries', 'Only the newest entries fit the EmDash log.', $total - self::MAX_EMAILS );
		}
		$rows = $this->rows( $wpdb->prepare( "SELECT id, created_at, to_email, subject, status, error_message, source FROM {$table} ORDER BY id DESC LIMIT %d", self::MAX_EMAILS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( array_reverse( $rows ) as $row ) {
			$out['records'][] = array(
				'key'        => (string) $row['id'],
				'created_at' => $this->utc( (string) $row['created_at'] ),
				'to'         => (string) $row['to_email'],
				'subject'    => (string) $row['subject'],
				'source'     => (string) $row['source'],
				'status'     => (string) $row['status'],
				'error'      => mb_substr( (string) $row['error_message'], 0, 500 ),
			);
		}
		return $out;
	}

	/** @return array{settings:array<string,mixed>,records:array<int,array<string,mixed>>} */
	private function activity_log(): array {
		global $wpdb;
		$out   = array(
			'settings' => array(),
			'records'  => array(),
		);
		$table = $wpdb->prefix . 'uxstudio_activity_log';
		if ( ! $this->table_exists( $table ) ) {
			return $out;
		}
		$since = wp_date( 'Y-m-d H:i:s', time() - self::ACTIVITY_DAYS * DAY_IN_SECONDS );
		$rows  = $this->rows( $wpdb->prepare( "SELECT * FROM {$table} WHERE created_at >= %s ORDER BY id DESC LIMIT %d", $since, self::MAX_ACTIVITY ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$older = $this->count_rows( $table ) - count( $rows );
		if ( $older > 0 ) {
			$this->not_transferred( 'activity-log', 'entries', 'Older than 30 days or over 1000: EmDash would delete them at once.', $older );
		}
		$emails = array();
		foreach ( array_reverse( $rows ) as $row ) {
			$user = (int) $row['user_id'];
			if ( ! isset( $emails[ $user ] ) ) {
				$data            = $user > 0 ? get_userdata( $user ) : false;
				$emails[ $user ] = $data ? (string) $data->user_email : '';
			}
			$meta   = json_decode( (string) $row['meta'], true );
			$target = (string) $row['object_type'];
			if ( (int) $row['object_id'] > 0 ) {
				$target .= '/' . (int) $row['object_id'];
			}
			$out['records'][] = array(
				'key'        => (string) $row['id'],
				'created_at' => $this->utc( (string) $row['created_at'] ),
				'actor'      => $emails[ $user ],
				'action'     => mb_substr( $row['module'] . '.' . $row['action'], 0, 60 ),
				'target'     => mb_substr( $target, 0, 200 ),
				'ip'         => is_array( $meta ) && isset( $meta['ip'] ) && is_string( $meta['ip'] ) ? mb_substr( $meta['ip'], 0, 45 ) : '',
			);
		}
		return $out;
	}

	/**
	 * Product reviews of WooCommerce, whether or not the shop is still active. Reads the comment tables only.
	 *
	 * @return array{settings:array<string,mixed>,records:array<int,array<string,mixed>>}
	 */
	private function reviews(): array {
		global $wpdb;
		$out   = array(
			'settings' => array(),
			'records'  => array(),
		);
		$empty = 0;
		$over  = 0;
		$before = PHP_INT_MAX;
		$where  = "c.comment_type = 'review' AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft')";
		$from  = "{$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID";
		do {
			$rows = $this->rows( $wpdb->prepare( "SELECT c.comment_ID, c.comment_post_ID, c.comment_author, c.comment_content, c.comment_date, c.comment_date_gmt, c.comment_approved, p.post_name, p.post_title FROM {$from} WHERE {$where} AND c.comment_approved IN ('0','1') AND c.comment_ID < %d ORDER BY c.comment_ID DESC LIMIT %d", $before, self::REVIEW_BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $rows ) {
				break;
			}
			$ids     = array_map( static fn( array $row ): int => (int) $row['comment_ID'], $rows );
			$before  = (int) end( $ids );
			$list    = implode( ',', $ids ); // Integers only.
			$meta    = array();
			$replies = array();
			foreach ( $this->rows( "SELECT comment_id, meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id IN ({$list}) AND meta_key IN ('rating','verified','ivole_c_questions') ORDER BY meta_id ASC" ) as $entry ) {
				// The first value, like get_comment_meta() with a single result.
				$meta[ (int) $entry['comment_id'] ][ $entry['meta_key'] ] ??= (string) $entry['meta_value'];
			}
			foreach ( $this->rows( "SELECT comment_parent, comment_author, comment_content, comment_date, comment_date_gmt FROM {$wpdb->comments} WHERE comment_parent IN ({$list}) AND comment_approved = '1' AND comment_type IN ('','comment') ORDER BY comment_ID ASC" ) as $reply ) {
				$replies[ (int) $reply['comment_parent'] ][] = array(
					'author'  => (string) $reply['comment_author'],
					'content' => (string) $reply['comment_content'],
					'date'    => $this->comment_time( $reply ),
				);
			}
			foreach ( $rows as $row ) {
				$id     = (int) $row['comment_ID'];
				$record = Reviews::record(
					array(
						'id'         => $id,
						'product_id' => $row['comment_post_ID'],
						'slug'       => $row['post_name'],
						'title'      => $row['post_title'],
						'author'     => $row['comment_author'],
						'content'    => $row['comment_content'],
						'date'       => $this->comment_time( $row ),
						'approved'   => $row['comment_approved'],
					),
					$meta[ $id ] ?? array(),
					$replies[ $id ] ?? array()
				);
				if ( null === $record ) {
					++$empty;
				} elseif ( count( $out['records'] ) >= Reviews::MAX ) {
					++$over;
				} else {
					$out['records'][] = $record;
				}
			}
		} while ( count( $rows ) === self::REVIEW_BATCH );

		// Newest first up to here, so that the limits drop the oldest; the file is written oldest first.
		$fit            = Reviews::fit( $out['records'] );
		$heavy          = count( $out['records'] ) - $fit;
		$out['records'] = array_reverse( array_slice( $out['records'], 0, $fit ) );
		if ( $heavy > 0 ) {
			$this->not_transferred( 'reviews', 'size', 'The oldest reviews did not fit the size limit of one bundle.', $heavy );
		}
		if ( $empty > 0 ) {
			$this->not_transferred( 'reviews', 'empty', 'Reviews without rating, text and reply have nothing to show and were left out.', $empty );
		}
		if ( $over > 0 ) {
			$this->not_transferred( 'reviews', 'entries', 'The oldest reviews are over the limit of one bundle.', $over );
		}
		$rest = array(
			array( 'reviews', 'spam', 'Reviews marked as spam or in the trash were left out.', "SELECT COUNT(*) AS n FROM {$from} WHERE {$where} AND c.comment_approved NOT IN ('0','1')" ),
			array( 'reviews', 'no-product', 'Reviews of content that is not an existing product were left out.', "SELECT COUNT(*) AS n FROM {$wpdb->comments} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_type = 'review' AND c.comment_approved IN ('0','1') AND (p.ID IS NULL OR p.post_type <> 'product' OR p.post_status IN ('trash','auto-draft'))" ),
			array( 'content', 'orphan-comments', 'Comments that belong to no existing post or page (leftovers in the database) cannot be transferred by any importer.', "SELECT COUNT(*) AS n FROM {$wpdb->comments} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.ID IS NULL AND c.comment_type IN ('','comment') AND c.comment_approved IN ('0','1')" ),
		);
		foreach ( $rest as list( $module, $item, $reason, $sql ) ) {
			$count = (int) ( $this->rows( $sql )[0]['n'] ?? 0 );
			if ( $count > 0 ) {
				$this->not_transferred( $module, $item, $reason, $count );
			}
		}
		return $out;
	}

	/** @param array<string, mixed> $row Comment with comment_date and comment_date_gmt. */
	private function comment_time( array $row ): string {
		$gmt = (string) $row['comment_date_gmt'];
		if ( '' === $gmt || 0 === strpos( $gmt, '0000' ) ) {
			$local = (string) $row['comment_date'];
			return '' === $local || 0 === strpos( $local, '0000' ) ? '' : $this->utc( $local );
		}
		return str_replace( ' ', 'T', $gmt ) . 'Z';
	}

	/**
	 * Name every other module that is switched on or has stored settings.
	 *
	 * @param string[] $exported Module ids in the bundle.
	 * @param string[] $enabled  Enabled module ids.
	 */
	private function report_others( array $exported, array $enabled ): void {
		foreach ( $this->modules->all() as $id => $meta ) {
			if ( in_array( $id, $exported, true ) || ! empty( $meta['virtual'] ) || Modules::is_group( $meta ) ) {
				continue;
			}
			$on = in_array( $id, $enabled, true );
			if ( ! $on && ! $this->stored( $id ) ) {
				continue;
			}
			if ( array_key_exists( $id, self::SETTINGS ) || in_array( $id, array( 'redirects', 'activity-log', 'reviews' ), true ) ) {
				$reason = $on ? 'Nothing to transfer.' : 'The module is switched off: its settings are not in effect and were not transferred.';
			} else {
				$reason = self::REASONS[ $id ] ?? 'The EmDash plugin has no module that can receive this.';
			}
			$this->not_transferred( $id, $on ? 'module' : 'stored-settings', $reason );
		}
		$this->not_transferred( 'content', 'content', 'Posts, pages, media, ordinary comments, menus and users are not part of the bundle: use the WordPress importer of EmDash.' );
	}
}
