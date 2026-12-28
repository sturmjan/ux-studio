<?php
/**
 * Whole library stylesheets, only for libraries the administrator asked for in the wizard.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\IconLibraries;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Loader {

	public const OPTION = 'uxstudio_icon_wizard';

	/**
	 * @return array{done:bool,libs:array<string,array{source:string}>,fingerprint:string}
	 */
	public static function choices(): array {
		$stored = get_option( self::OPTION, array() );
		return array(
			'done'        => ! empty( $stored['done'] ),
			'libs'        => is_array( $stored['libs'] ?? null ) ? $stored['libs'] : array(),
			'fingerprint' => (string) ( $stored['fingerprint'] ?? '' ),
			'seen'        => is_array( $stored['seen'] ?? null ) ? $stored['seen'] : array(),
		);
	}

	/**
	 * Libraries we load that now arrive from a place the administrator has not seen.
	 *
	 * @param array<string, array> $found Scan findings.
	 * @return string[]
	 */
	public static function new_duplicates( array $found ): array {
		$choices = self::choices();
		$new     = array();
		foreach ( array_keys( $choices['libs'] ) as $id ) {
			if ( array_diff( (array) ( $found[ $id ]['sources'] ?? array() ), (array) ( $choices['seen'][ $id ] ?? array() ) ) ) {
				$new[] = (string) $id;
			}
		}
		return $new;
	}

	/**
	 * Store the wizard answers. Only libraries to load whole are listed; each needs an explicit source and, when the
	 * site already loads it, an explicit confirmation that a second copy is wanted.
	 *
	 * @param array    $libs      Library id => array{source:'local'|'cdn'}.
	 * @param string[] $confirmed Libraries the user agreed to load a second time.
	 * @return true|WP_Error
	 */
	public static function save( array $libs, array $confirmed ) {
		$scan = Detector::last();
		if ( null === $scan ) {
			return new WP_Error( 'uxstudio_icons_no_scan', __( 'Scan the website first.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		// An unread website would look like one without any library: nothing may be loaded on that basis.
		if ( $libs && ! Detector::readable( $scan ) ) {
			return new WP_Error( 'uxstudio_icons_unreadable', __( 'No page of the website could be read, so it is not known what it already loads. Whole libraries cannot be turned on until a check succeeds.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		$clean = array();
		foreach ( $libs as $id => $choice ) {
			$full   = Catalog::full( (string) $id );
			$source = is_array( $choice ) ? (string) ( $choice['source'] ?? '' ) : '';
			if ( null === $full || ! in_array( $source, array( 'local', 'cdn' ), true ) ) {
				return new WP_Error( 'uxstudio_icons_choice', __( 'Choose where to load the library from.', 'ux-studio' ), array( 'status' => 400 ) );
			}
			if ( isset( $scan['found'][ $id ] ) && ! in_array( $id, $confirmed, true ) ) {
				return new WP_Error(
					'uxstudio_icons_duplicate',
					__( 'The website already loads this library. Confirm that you want to load it a second time.', 'ux-studio' ),
					array( 'status' => 409, 'library' => $id )
				);
			}
			if ( 'local' === $source ) {
				$installed = self::install( (string) $id );
				if ( is_wp_error( $installed ) ) {
					return $installed;
				}
			}
			$clean[ $id ] = array( 'source' => $source );
		}
		$seen = array();
		foreach ( array_keys( $clean ) as $id ) {
			$seen[ $id ] = array_values( (array) ( $scan['found'][ $id ]['sources'] ?? array() ) );
		}
		update_option( self::OPTION, array( 'done' => true, 'libs' => $clean, 'fingerprint' => $scan['fingerprint'], 'seen' => $seen ), true );
		return true;
	}

	/**
	 * Directory and address of the local copy of a library.
	 *
	 * @return array{dir:string,url:string}
	 */
	private static function location( string $library, array $full ): array {
		$uploads = wp_upload_dir();
		$path    = '/uxstudio-icons/' . $library . '-' . $full['version'];
		return array( 'dir' => $uploads['basedir'] . $path, 'url' => set_url_scheme( $uploads['baseurl'] . $path ) );
	}

	/**
	 * Newest local copy of another version of a library, or null.
	 *
	 * @return array{dir:string,url:string}|null
	 */
	private static function older_copy( string $library, array $full ): ?array {
		$uploads = wp_upload_dir();
		$found   = glob( $uploads['basedir'] . '/uxstudio-icons/' . $library . '-*', GLOB_ONLYDIR );
		usort( $found, 'strnatcmp' );
		foreach ( array_reverse( (array) $found ) as $dir ) {
			if ( is_file( $dir . '/' . $full['css'] ) ) {
				return array( 'dir' => $dir, 'url' => set_url_scheme( $uploads['baseurl'] . '/uxstudio-icons/' . basename( $dir ) ) );
			}
		}
		return null;
	}

	/**
	 * Fetch local libraries whose current version is not on disk yet (after a plugin update).
	 */
	public static function refresh(): void {
		foreach ( self::choices()['libs'] as $library => $choice ) {
			$full = Catalog::full( (string) $library );
			if ( null !== $full && 'local' === ( $choice['source'] ?? '' ) && ! is_file( self::location( (string) $library, $full )['dir'] . '/' . $full['css'] ) ) {
				self::install( (string) $library );
			}
		}
	}

	/**
	 * Download the stylesheet and fonts, verifying each file.
	 *
	 * @return true|WP_Error
	 */
	public static function install( string $library ) {
		$full = Catalog::full( $library );
		if ( null === $full ) {
			return new WP_Error( 'uxstudio_icons_choice', __( 'This library has no stylesheet.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$dir = self::location( $library, $full )['dir'];
		foreach ( $full['files'] as $file ) {
			// The list is ours; the check keeps anything but styles and fonts out of uploads.
			if ( ! preg_match( '#^[a-z0-9/_.-]+\.(css|woff2)$#i', $file['path'] ) || false !== strpos( $file['path'], '..' ) ) {
				return new WP_Error( 'uxstudio_icons_path', __( 'Unexpected file in the library.', 'ux-studio' ), array( 'status' => 500 ) );
			}
			$target = $dir . '/' . $file['path'];
			if ( is_file( $target ) && IconStore::verify( (string) file_get_contents( $target ), $file['hash'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				continue;
			}
			$response = wp_safe_remote_get( Catalog::cdn_url( $full, $file['path'] ), array( 'timeout' => 30, 'redirection' => 0, 'limit_response_size' => 5242880 ) );
			$body     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! IconStore::verify( $body, $file['hash'] ) ) {
				return new WP_Error( 'uxstudio_icons_download', __( 'The library could not be downloaded or failed the checksum.', 'ux-studio' ), array( 'status' => 502 ) );
			}
			if ( ! wp_mkdir_p( dirname( $target ) ) || false === file_put_contents( $target, $body, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return new WP_Error( 'uxstudio_icons_write', __( 'The uploads folder is not writable.', 'ux-studio' ), array( 'status' => 500 ) );
			}
		}
		return true;
	}

	/**
	 * Front end stylesheets.
	 */
	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only switches our own assets off for the scan.
		if ( isset( $_GET[ Detector::PARAM ] ) ) {
			return;
		}
		$choices = self::choices();
		if ( ! $choices['done'] ) {
			return;
		}
		foreach ( $choices['libs'] as $library => $choice ) {
			$full = Catalog::full( (string) $library );
			if ( null === $full ) {
				continue;
			}
			if ( 'cdn' === ( $choice['source'] ?? '' ) ) {
				wp_enqueue_style( 'uxs-icons-' . $library, Catalog::cdn_url( $full, $full['css'] ), array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the version is in the path.
				continue;
			}
			$location = self::location( (string) $library, $full );
			// After an update that brought a newer version, the previous local copy serves until the new one is there.
			// Without any copy (moved site) nothing is loaded: never fall back to the CDN without being asked.
			if ( ! is_file( $location['dir'] . '/' . $full['css'] ) ) {
				$location = self::older_copy( (string) $library, $full ) ?? $location;
			}
			if ( is_file( $location['dir'] . '/' . $full['css'] ) ) {
				wp_enqueue_style( 'uxs-icons-' . $library, $location['url'] . '/' . $full['css'], array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			}
		}
	}

	/**
	 * Subresource integrity for the CDN stylesheets.
	 *
	 * @param string $tag    Link tag.
	 * @param string $handle Style handle.
	 */
	public static function integrity( string $tag, string $handle ): string {
		if ( 0 !== strpos( $handle, 'uxs-icons-' ) || false === strpos( $tag, 'cdn.jsdelivr.net' ) ) {
			return $tag;
		}
		$full = Catalog::full( substr( $handle, 10 ) );
		foreach ( $full['files'] ?? array() as $file ) {
			if ( $file['path'] === $full['css'] ) {
				return str_replace( ' href=', ' integrity="sha256-' . esc_attr( $file['hash'] ) . '" crossorigin="anonymous" href=', $tag );
			}
		}
		return $tag;
	}
}
