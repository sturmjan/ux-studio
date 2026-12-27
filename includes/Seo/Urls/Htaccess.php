<?php
/**
 * Editor of the site's .htaccess with history and automatic restore.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Urls;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Only on Apache and LiteSpeed, only where WordPress allows editing files, and on a network only for a super admin
 * (the file is shared by all sites). The previous versions live in the database, so nothing with server rules ends
 * up under the web root. After every write the site asks for its own home page; a server error brings the previous
 * file back at once. Without a working self request the editor refuses to write, because it could not tell.
 */
final class Htaccess {

	public const HISTORY = 'uxstudio_seo_htaccess_history';
	public const KEEP    = 5;
	public const MAX     = 102400;
	private const LOCK   = 'uxs_htaccess_lock';

	/** @var string|null Test seam. */
	private static ?string $path = null;

	public static function set_path( ?string $path ): void {
		self::$path = $path;
	}

	public static function path(): string {
		if ( null !== self::$path ) {
			return self::$path;
		}
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	/** Why the editor is not offered, '' when it is. */
	public static function unavailable(): string {
		if ( is_multisite() && ! is_super_admin() ) {
			return __( 'On a network only a super administrator can edit this file.', 'ux-studio' );
		}
		if ( ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) || ! wp_is_file_mod_allowed( 'uxstudio_htaccess' ) ) {
			return __( 'Editing files is switched off in the configuration of WordPress.', 'ux-studio' );
		}
		$server = strtolower( sanitize_text_field( wp_unslash( (string) ( $_SERVER['SERVER_SOFTWARE'] ?? '' ) ) ) );
		if ( ! str_contains( $server, 'apache' ) && ! str_contains( $server, 'litespeed' ) ) {
			return __( 'This web server does not read .htaccess files.', 'ux-studio' );
		}
		return '';
	}

	private static function read(): string {
		$path = self::path();
		return is_file( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	private static function writable(): bool {
		$path = self::path();
		return is_file( $path ) ? wp_is_writable( $path ) : wp_is_writable( dirname( $path ) );
	}

	/** @return array<string, mixed> */
	public static function status(): array {
		$reason = self::unavailable();
		if ( '' !== $reason ) {
			return array( 'available' => false, 'reason' => $reason );
		}
		$content = self::read();
		$history = array();
		foreach ( self::history() as $version ) {
			$history[] = array(
				'id'   => $version['id'],
				'time' => $version['time'],
				'user' => $version['user'],
				'size' => strlen( $version['content'] ),
			);
		}
		return array(
			'available' => true,
			'reason'    => '',
			'writable'  => self::writable(),
			'content'   => $content,
			'hash'      => md5( $content ),
			'history'   => $history,
		);
	}

	/** @return array<int, array{id:string,time:int,user:string,content:string}> Newest first. */
	private static function history(): array {
		return array_values( array_filter( (array) get_option( self::HISTORY, array() ), static fn ( $v ): bool => is_array( $v ) && isset( $v['id'], $v['content'] ) ) );
	}

	/** Content of one stored version, null when there is none. */
	public static function version( string $id ): ?string {
		foreach ( self::history() as $version ) {
			if ( $version['id'] === $id ) {
				return base64_decode( $version['content'], true ) ?: '';
			}
		}
		return null;
	}

	/** Keep the current file; base64 so that no byte is changed by the database. */
	private static function remember( string $content ): bool {
		$history = self::history();
		$packed  = base64_encode( $content ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( $history && $history[0]['content'] === $packed ) {
			return true;
		}
		$user = wp_get_current_user();
		array_unshift(
			$history,
			array(
				'id'      => substr( md5( uniqid( '', true ) ), 0, 12 ),
				'time'    => time(),
				'user'    => (string) ( $user->user_login ?? '' ),
				'content' => $packed,
			)
		);
		update_option( self::HISTORY, array_slice( $history, 0, self::KEEP ), false );
		return $history[0]['content'] === ( self::history()[0]['content'] ?? null );
	}

	/** Does the home page answer without a server error? */
	private static function healthy(): bool {
		$response = wp_remote_get(
			add_query_arg( 'uxs_check', wp_generate_password( 8, false ), home_url( '/' ) ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code > 0 && $code < 500;
	}

	/** Write through a temporary file, so the server never reads half of the rules. */
	private static function put( string $content ): bool {
		$path = self::path();
		// Apache does not serve names starting with ".ht".
		$temp = $path . '.uxs-' . wp_generate_password( 8, false );
		if ( strlen( $content ) !== file_put_contents( $temp, $content, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			return false;
		}
		$mode = is_file( $path ) ? fileperms( $path ) & 0777 : 0644;
		@chmod( $temp, $mode ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! @rename( $temp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			return false;
		}
		return true;
	}

	/**
	 * @param string $content New content.
	 * @param string $hash    md5 of the content the editor started from.
	 * @return true|WP_Error
	 */
	public static function save( string $content, string $hash ) {
		$reason = self::unavailable();
		if ( '' !== $reason ) {
			return new WP_Error( 'uxstudio_htaccess_unavailable', $reason, array( 'status' => 403 ) );
		}
		if ( strlen( $content ) > self::MAX || str_contains( $content, "\0" ) ) {
			return new WP_Error( 'uxstudio_htaccess_invalid', __( 'The content is too large or not a text.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( get_transient( self::LOCK ) ) {
			return new WP_Error( 'uxstudio_htaccess_busy', __( 'Another change of the file is running.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		set_transient( self::LOCK, 1, 60 );
		try {
			return self::write( $content, $hash );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/** @return true|WP_Error */
	private static function write( string $content, string $hash ) {
		$before  = self::read();
		$existed = is_file( self::path() );
		if ( md5( $before ) !== $hash ) {
			return new WP_Error( 'uxstudio_htaccess_changed', __( 'The file was changed in the meantime. Reload it and repeat your change.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		if ( ! self::writable() ) {
			return new WP_Error( 'uxstudio_htaccess_readonly', __( 'The file cannot be written.', 'ux-studio' ), array( 'status' => 500 ) );
		}
		if ( ! self::healthy() ) {
			return new WP_Error( 'uxstudio_htaccess_loopback', __( 'The site cannot request its own home page, so a broken file would not be noticed. Nothing was changed.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		if ( ! self::remember( $before ) ) {
			return new WP_Error( 'uxstudio_htaccess_backup', __( 'The previous version could not be stored. Nothing was changed.', 'ux-studio' ), array( 'status' => 500 ) );
		}
		ignore_user_abort( true );
		if ( ! self::put( $content ) ) {
			return new WP_Error( 'uxstudio_htaccess_readonly', __( 'The file cannot be written.', 'ux-studio' ), array( 'status' => 500 ) );
		}
		if ( self::healthy() ) {
			return true;
		}
		$restored = $existed ? self::put( $before ) : @unlink( self::path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		return new WP_Error(
			'uxstudio_htaccess_restored',
			$restored
				? __( 'The site answered with an error after the change, so the previous file was restored.', 'ux-studio' )
				: __( 'The site answered with an error after the change and the previous file could not be restored. Restore .htaccess by FTP.', 'ux-studio' ),
			array( 'status' => 409 )
		);
	}
}
