<?php
/**
 * Next-gen (WebP/AVIF) delivery via an uploads-scoped .htaccess rewrite.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ImageOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Writes/removes a marker-delimited block in wp-content/uploads/.htaccess that
 * serves a pre-generated .avif/.webp sibling when the browser advertises
 * support and the file exists on disk. All writes go through WordPress'
 * insert_with_markers() (which only ever replaces the region between our own
 * BEGIN/END markers, so existing rules are never clobbered) and are hard-gated
 * to the uploads directory - the target path is realpath-verified to sit inside
 * wp_upload_dir()['basedir'] before any write, so a misconfiguration can never
 * touch the site-root .htaccess. On Apache the rules take effect immediately;
 * on nginx .htaccess is ignored (see status()['server_note']).
 */
final class HtaccessDelivery {

	private const MARKER    = 'UX1 Studio Image Optimizer';
	private const LOCK      = 'uxstudio_io_htaccess_lock';
	private const LOCK_TIME = 30;

	/** Changes whenever rules() does, so existing sites get the new block. */
	private const VERSION = '# uxs-io rules 3';

	private const BACKUP_MARKER = 'UX1 Studio Image Backups';

	/**
	 * Absolute path to the uploads .htaccess, or a WP_Error-free empty string if
	 * the uploads dir cannot be resolved safely.
	 */
	private function htaccess_path(): string {
		$uploads = wp_upload_dir();
		if ( empty( $uploads['basedir'] ) ) {
			return '';
		}
		$real_base = realpath( $uploads['basedir'] );
		if ( false === $real_base ) {
			return '';
		}
		return $real_base . '/.htaccess';
	}

	/**
	 * Confirm the resolved .htaccess path really lives inside uploads. When the
	 * file does not yet exist we validate its parent directory instead.
	 *
	 * @param string $path Candidate path.
	 */
	private function is_safe_target( string $path ): bool {
		if ( '' === $path ) {
			return false;
		}
		$real_base = realpath( wp_upload_dir()['basedir'] );
		if ( false === $real_base ) {
			return false;
		}
		$check = is_file( $path ) ? realpath( $path ) : realpath( dirname( $path ) );
		if ( false === $check ) {
			return false;
		}
		return 0 === strpos( $check, $real_base );
	}

	/**
	 * Write (or refresh) the delivery rules. Enabled formats are passed in so
	 * the block only advertises what we actually generate.
	 *
	 * @param bool $webp Serve .webp siblings.
	 * @param bool $avif Serve .avif siblings.
	 * @return bool True on success.
	 */
	public function write( bool $webp, bool $avif ): bool {
		if ( \UxStudio\Core\Migration\Preview::is_active() ) {
			return false;
		}
		if ( ! $webp && ! $avif ) {
			return $this->remove();
		}

		$path = $this->htaccess_path();
		if ( ! $this->is_safe_target( $path ) ) {
			return false;
		}

		// Serialize concurrent writers to avoid a torn .htaccess.
		if ( false !== get_transient( self::LOCK ) ) {
			return $this->is_active();
		}
		set_transient( self::LOCK, time(), self::LOCK_TIME );

		try {
			if ( ! function_exists( 'insert_with_markers' ) ) {
				require_once ABSPATH . 'wp-admin/includes/misc.php';
			}
			return (bool) insert_with_markers( $path, self::MARKER, $this->rules( $webp, $avif ) );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Remove our marker block, leaving any other rules intact.
	 */
	public function remove(): bool {
		if ( \UxStudio\Core\Migration\Preview::is_active() ) {
			return false;
		}
		$path = $this->htaccess_path();
		if ( '' === $path || ! is_file( $path ) ) {
			return true;
		}
		if ( ! $this->is_safe_target( $path ) ) {
			return false;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return (bool) insert_with_markers( $path, self::MARKER, array() ) && $this->purge();
	}

	/**
	 * Whether the block in uploads/.htaccess is the one this version writes.
	 */
	public function is_current(): bool {
		$path = $this->htaccess_path();
		if ( ! $this->is_active() ) {
			return false;
		}

		return false !== strpos( (string) file_get_contents( $path ), self::VERSION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Backups are untouched originals (with GPS and other metadata), so visitors
	 * must not fetch them. Apache/LiteSpeed only.
	 */
	public function protect_backups(): void {
		static $done = false;
		$path        = $this->htaccess_path();
		if ( $done || \UxStudio\Core\Migration\Preview::is_active() || ! $this->is_safe_target( $path ) ) {
			return;
		}
		$done = true;
		if ( is_file( $path ) && false !== strpos( (string) file_get_contents( $path ), '# BEGIN ' . self::BACKUP_MARKER ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		insert_with_markers(
			$path,
			self::BACKUP_MARKER,
			array(
				'<IfModule mod_authz_core.c>',
				'  <FilesMatch "\.uxs-(original|previous)\.[A-Za-z0-9]+$">',
				'    Require all denied',
				'  </FilesMatch>',
				'</IfModule>',
			)
		);
	}

	/**
	 * Remove our block INCLUDING its BEGIN/END marker lines (remove() leaves the
	 * empty markers behind, which is_active() would still report as present).
	 * Used when the module is switched off.
	 */
	public function purge(): bool {
		$path = $this->htaccess_path();
		if ( '' === $path || ! is_file( $path ) ) {
			return true;
		}
		if ( ! $this->is_safe_target( $path ) || ! is_writable( $path ) ) {
			return false;
		}
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $content ) ) {
			return false;
		}
		$marker  = preg_quote( self::MARKER, '/' );
		$cleaned = preg_replace( '/^# BEGIN ' . $marker . '\R.*?^# END ' . $marker . '\R?/ms', '', $content );
		if ( ! is_string( $cleaned ) || $cleaned === $content ) {
			return true;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- same direct write insert_with_markers() does, target realpath-verified above.
		return false !== file_put_contents( $path, $cleaned, LOCK_EX );
	}

	/**
	 * Whether our marker block is currently present in uploads/.htaccess.
	 */
	public function is_active(): bool {
		$path = $this->htaccess_path();
		if ( '' === $path || ! is_file( $path ) || ! $this->is_safe_target( $path ) ) {
			return false;
		}
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_string( $content ) && false !== strpos( $content, self::MARKER );
	}

	/**
	 * Delivery status for the SPA.
	 *
	 * @return array{active:bool,writable:bool,path:string,server_note:string}
	 */
	public function status(): array {
		$path     = $this->htaccess_path();
		$uploads  = wp_upload_dir();
		$dir_ok   = ! empty( $uploads['basedir'] ) && is_writable( $uploads['basedir'] );
		$file_ok  = '' === $path || ! is_file( $path ) || is_writable( $path );
		$is_apache = false !== stripos( (string) ( $_SERVER['SERVER_SOFTWARE'] ?? '' ), 'apache' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			|| false !== stripos( (string) ( $_SERVER['SERVER_SOFTWARE'] ?? '' ), 'litespeed' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		return array(
			'active'      => $this->is_active(),
			'writable'    => $dir_ok && $file_ok,
			'path'        => $path,
			'server_note' => $is_apache
				? ''
				: __( 'The web server does not look like Apache/LiteSpeed; .htaccess rules may be ignored (e.g. on nginx). Configure next-gen delivery at the server level instead.', 'ux-studio' ),
		);
	}

	/**
	 * Build the rewrite rules as an array of lines for insert_with_markers().
	 * AVIF is preferred over WebP (smaller) and therefore matched first; the
	 * [L] flag stops further rewriting once a match is served.
	 *
	 * "photo.jpg.webp" is the current naming. "photo.webp" (earlier versions) is
	 * only used when no sibling with another extension could own it.
	 *
	 * @param bool $webp Include WebP rules.
	 * @param bool $avif Include AVIF rules.
	 * @return string[]
	 */
	private function rules( bool $webp, bool $avif ): array {
		$formats = array_keys( array_filter( array( 'avif' => $avif, 'webp' => $webp ) ) );
		$legacy  = array(
			'jpe?g' => array( 'png', 'gif' ),
			'png'   => array( 'jpg', 'jpeg', 'gif' ),
			'gif'   => array( 'jpg', 'jpeg', 'png' ),
		);
		$lines   = array( self::VERSION, '<IfModule mod_rewrite.c>', '  RewriteEngine On' );

		// Sharing images are fetched by networks as the JPEG or PNG the page names.
		$sharing = '  RewriteCond %{REQUEST_URI} !/uxstudio-seo/og/';

		foreach ( $formats as $format ) {
			$lines[] = $sharing;
			$lines[] = '  RewriteCond %{HTTP_ACCEPT} image/' . $format;
			$lines[] = '  RewriteCond %{REQUEST_FILENAME}.' . $format . ' -f';
			$lines[] = '  RewriteRule ^(.+\.(?:jpe?g|png|gif))$ $1.' . $format . ' [NC,T=image/' . $format . ',L]';

			foreach ( $legacy as $extension => $others ) {
				$lines[] = $sharing;
				$lines[] = '  RewriteCond %{HTTP_ACCEPT} image/' . $format;
				$lines[] = '  RewriteCond %{REQUEST_FILENAME} ^(.+)\.' . $extension . '$ [NC]';
				$lines[] = '  RewriteCond %1.' . $format . ' -f';
				foreach ( $others as $other ) {
					$lines[] = '  RewriteCond %1.' . $other . ' !-f';
				}
				$lines[] = '  RewriteRule ^(.+)\.' . $extension . '$ $1.' . $format . ' [NC,T=image/' . $format . ',L]';
			}
		}

		$lines[] = '</IfModule>';

		// The rewritten response matches by its new extension, so both are listed.
		$lines[] = '<IfModule mod_headers.c>';
		$lines[] = '  <FilesMatch "(?i)\.(jpe?g|png|gif|webp|avif)$">';
		$lines[] = '    Header merge Vary Accept';
		$lines[] = '  </FilesMatch>';
		$lines[] = '</IfModule>';

		$lines[] = '<IfModule mod_mime.c>';
		foreach ( $formats as $format ) {
			$lines[] = '  AddType image/' . $format . ' .' . $format;
		}
		$lines[] = '</IfModule>';

		return $lines;
	}
}
