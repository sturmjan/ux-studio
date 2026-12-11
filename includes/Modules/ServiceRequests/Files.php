<?php
/**
 * Private storage of service request attachments.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ServiceRequests;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Attachments of a request are NOT media library items: those have a public
 * URL. They live in a folder that the web server refuses to serve and are
 * handed out only by the download route, to a logged-in administrator.
 *
 * - The file on disk is named by a random 32-hex key and has no extension, so
 *   even a server that ignores the deny rules would never run it as a script.
 * - The original name, size and type live in the request row; no path ever
 *   comes from the client - only keys that must match ^[a-f0-9]{32}$.
 * - A file is uploaded first (pending: a one-day claim held for the uploader)
 *   and only attached to a request by key, so nobody can attach somebody
 *   else's pending upload or a file of another request.
 * - The folder is protected by .htaccess (Apache) and an empty index.html. On
 *   nginx the deny rule is ignored: point the `uxstudio_service_requests_dir`
 *   filter (or the UXSTUDIO_PRIVATE_DIR constant) to a folder outside the web
 *   root, or deny the folder in the server config.
 */
final class Files {

	/** Largest single file, in bytes. */
	public const MAX_SIZE = 10 * MB_IN_BYTES;

	/** Files per request. */
	public const MAX_FILES = 10;

	/** Pending upload claim lifetime. */
	private const PENDING_TTL = DAY_IN_SECONDS;

	/** Transient prefix of a pending upload. */
	private const PENDING_PREFIX = 'uxsr_up_';

	/**
	 * What a client may attach (extension => mime). Executables and scripts are not here.
	 *
	 * @return array<string, string>
	 */
	public static function allowed_types(): array {
		$types = array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'gif'          => 'image/gif',
			'webp'         => 'image/webp',
			'pdf'          => 'application/pdf',
			'txt|log'      => 'text/plain',
			'csv'          => 'text/csv',
			'doc'          => 'application/msword',
			'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'          => 'application/vnd.ms-excel',
			'xlsx'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'ppt'          => 'application/vnd.ms-powerpoint',
			'pptx'         => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'odt'          => 'application/vnd.oasis.opendocument.text',
			'ods'          => 'application/vnd.oasis.opendocument.spreadsheet',
			'zip'          => 'application/zip',
		);
		return (array) apply_filters( 'uxstudio_service_requests_allowed_types', $types );
	}

	/**
	 * Folder of the files (created and protected on first use). Empty string when it cannot be made.
	 */
	public static function dir(): string {
		if ( defined( 'UXSTUDIO_PRIVATE_DIR' ) && is_string( UXSTUDIO_PRIVATE_DIR ) && '' !== UXSTUDIO_PRIVATE_DIR ) {
			$dir = rtrim( UXSTUDIO_PRIVATE_DIR, '/\\' ) . '/service-requests';
		} else {
			$uploads = wp_upload_dir( null, false );
			$dir     = rtrim( (string) $uploads['basedir'], '/\\' ) . '/uxstudio-service-requests';
		}
		$dir = (string) apply_filters( 'uxstudio_service_requests_dir', $dir );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		self::protect( $dir );
		return $dir;
	}

	/**
	 * Deny rules and an empty index (idempotent).
	 *
	 * @param string $dir Folder.
	 */
	private static function protect( string $dir ): void {
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "# UX1 Studio: private files of service requests.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$index = $dir . '/index.html';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Whether a value is a file key.
	 *
	 * @param mixed $key Candidate.
	 */
	public static function is_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $key );
	}

	/**
	 * Absolute path of a stored file, or '' when the key is invalid or the file is gone.
	 *
	 * @param string $key File key.
	 */
	public static function path( string $key ): string {
		if ( ! self::is_key( $key ) ) {
			return '';
		}
		$dir = self::dir();
		if ( '' === $dir ) {
			return '';
		}
		$path = $dir . '/' . $key;
		return is_file( $path ) ? $path : '';
	}

	/**
	 * Validate and store one uploaded file ($_FILES entry) as a pending upload of the current user.
	 *
	 * @param array<string, mixed> $file One entry of $_FILES.
	 * @return array{key: string, name: string, size: int, mime: string}|WP_Error
	 */
	public static function store_upload( array $file ) {
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$size = (int) ( $file['size'] ?? 0 );

		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'uxstudio_upload_failed', __( 'The file could not be uploaded.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( $size <= 0 || $size > self::MAX_SIZE ) {
			return new WP_Error( 'uxstudio_upload_size', __( 'The file is empty or larger than 10 MB.', 'ux-studio' ), array( 'status' => 413 ) );
		}

		// Extension AND content must agree with the allow list.
		$check = wp_check_filetype_and_ext( $tmp, $name, self::allowed_types() );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return new WP_Error( 'uxstudio_upload_type', __( 'This type of file is not allowed.', 'ux-studio' ), array( 'status' => 415 ) );
		}

		$dir = self::dir();
		if ( '' === $dir ) {
			return new WP_Error( 'uxstudio_upload_dir', __( 'The folder for attachments cannot be created.', 'ux-studio' ), array( 'status' => 500 ) );
		}

		$key  = bin2hex( random_bytes( 16 ) );
		$dest = $dir . '/' . $key;
		if ( ! move_uploaded_file( $tmp, $dest ) ) {
			return new WP_Error( 'uxstudio_upload_failed', __( 'The file could not be uploaded.', 'ux-studio' ), array( 'status' => 500 ) );
		}
		chmod( $dest, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod

		$entry = array(
			'key'  => $key,
			'name' => $name,
			'size' => $size,
			'mime' => (string) $check['type'],
		);
		set_transient( self::PENDING_PREFIX . $key, array_merge( $entry, array( 'user' => get_current_user_id() ) ), self::PENDING_TTL );
		self::purge_orphans();
		return $entry;
	}

	/**
	 * Turn pending keys of the current user into file entries.
	 *
	 * @param string[] $keys Keys the client wants to attach.
	 * @return array<string, array{key: string, name: string, size: int, mime: string}> Key => entry, only the claimable ones.
	 */
	public static function claim( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			if ( ! self::is_key( $key ) || isset( $out[ $key ] ) ) {
				continue;
			}
			$pending = get_transient( self::PENDING_PREFIX . $key );
			if ( is_array( $pending ) && (int) ( $pending['user'] ?? 0 ) === get_current_user_id() && '' !== self::path( $key ) ) {
				$out[ $key ] = array(
					'key'  => $key,
					'name' => (string) $pending['name'],
					'size' => (int) $pending['size'],
					'mime' => (string) $pending['mime'],
				);
			}
		}
		return $out;
	}

	/**
	 * A claim is spent once the file belongs to a request.
	 *
	 * @param string $key File key.
	 */
	public static function release_claim( string $key ): void {
		delete_transient( self::PENDING_PREFIX . $key );
	}

	/**
	 * Delete a stored file.
	 *
	 * @param string $key File key.
	 */
	public static function delete( string $key ): void {
		$path = self::path( $key );
		if ( '' !== $path ) {
			wp_delete_file( $path );
		}
		self::release_claim( $key );
	}

	/**
	 * Copy a file under its real name into a fresh temp folder (for e-mail attachments).
	 *
	 * @param string $key  File key.
	 * @param string $name Original file name.
	 * @return string Path of the copy, or ''.
	 */
	public static function temp_copy( string $key, string $name ): string {
		$path = self::path( $key );
		if ( '' === $path ) {
			return '';
		}
		$dir = trailingslashit( get_temp_dir() ) . 'uxsr-' . bin2hex( random_bytes( 6 ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$copy = $dir . '/' . sanitize_file_name( $name );
		return copy( $path, $copy ) ? $copy : '';
	}

	/**
	 * Remove temp copies made by temp_copy().
	 *
	 * @param string[] $paths Copy paths.
	 */
	public static function remove_temp_copies( array $paths ): void {
		foreach ( $paths as $path ) {
			if ( false !== strpos( $path, 'uxsr-' ) && is_file( $path ) ) {
				wp_delete_file( $path );
				@rmdir( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
	}

	/**
	 * URL of the download route for the logged-in administrator (cookie auth via the REST nonce).
	 *
	 * @param int    $request_id Request id.
	 * @param string $key        File key.
	 */
	public static function url( int $request_id, string $key ): string {
		return add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'wp_rest' ),
			rest_url( 'uxstudio/v1/service-requests/files/' . $request_id . '/' . $key )
		);
	}

	/**
	 * Files nobody owns any more: uploaded but never attached (claim expired). Runs at most once a day.
	 */
	public static function purge_orphans(): void {
		if ( false !== get_transient( 'uxsr_purge_lock' ) ) {
			return;
		}
		set_transient( 'uxsr_purge_lock', 1, DAY_IN_SECONDS );

		$dir = self::dir();
		if ( '' === $dir ) {
			return;
		}
		global $wpdb;
		$used = array();
		foreach ( (array) $wpdb->get_col( "SELECT files FROM {$wpdb->prefix}uxstudio_service_requests WHERE files IS NOT NULL AND files <> ''" ) as $json ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) json_decode( (string) $json, true ) as $f ) {
				if ( is_array( $f ) && isset( $f['key'] ) ) {
					$used[ (string) $f['key'] ] = true;
				}
			}
		}
		foreach ( (array) glob( $dir . '/*' ) as $path ) {
			$key = basename( (string) $path );
			if ( self::is_key( $key ) && ! isset( $used[ $key ] ) && false === get_transient( self::PENDING_PREFIX . $key ) && filemtime( $path ) < time() - self::PENDING_TTL ) {
				wp_delete_file( $path );
			}
		}
	}
}
