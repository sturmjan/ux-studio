<?php
/**
 * Signed node routes for moving the site to EmDash, driven by UX1 Network app.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ContentSync;

use UxStudio\Core\Bundle\Cipher;
use UxStudio\Core\Bundle\Exporter;
use UxStudio\Core\Bundle\PublicRoots;
use UxStudio\Core\Bundle\Readiness;
use UxStudio\Core\Bundle\Writer;
use UxStudio\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET  content-sync/node/migration/scan   - readiness findings.
 * POST content-sync/node/migration/export - the ux1-bundle, base64 in JSON.
 *
 * Both only read the site. The export writes one temporary file outside the web root and removes it
 * before answering. Secrets go in only when the caller sends a one-time key (header, encrypted
 * connection only); it is neither stored nor logged. See docs/UX1-BUNDLE.md.
 */
final class MigrationController {

	private const NS   = 'uxstudio/v1';
	private const BASE = '/content-sync/node/migration';

	public const KEY_HEADER = 'X-Ux1-Bundle-Key';

	/** Largest bundle the EmDash importer accepts. */
	public const MAX_BUNDLE = 8 * 1024 * 1024;

	/**
	 * Register the routes.
	 *
	 * @param callable $verify HMAC permission callback of the node.
	 */
	public function register_routes( callable $verify ): void {
		register_rest_route( self::NS, self::BASE . '/scan', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'scan' ),
			'permission_callback' => $verify,
		) );
		register_rest_route( self::NS, self::BASE . '/export', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'export' ),
			'permission_callback' => $verify,
		) );
	}

	/** Readiness findings. */
	public function scan(): WP_REST_Response {
		try {
			$findings = Readiness::scan();
		} catch ( \RuntimeException $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage() ), 500 );
		}
		return $this->answer(
			array(
				'schema_version' => Writer::SCHEMA_VERSION,
				'plugin_version' => defined( 'UXSTUDIO_VERSION' ) ? UXSTUDIO_VERSION : '',
				'readiness'      => array_slice( $findings, 0, 500 ),
			)
		);
	}

	/**
	 * Build the bundle and return it.
	 *
	 * @param WP_REST_Request $request Signed request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function export( WP_REST_Request $request ) {
		$key = (string) $request->get_header( self::KEY_HEADER );
		if ( '' !== $key ) {
			if ( ! is_ssl() && 'local' !== wp_get_environment_type() ) {
				return new WP_Error( 'uxstudio_bundle_https', 'The one-time key is accepted over HTTPS only.', array( 'status' => 400 ) );
			}
			if ( strlen( $key ) < Cipher::MIN_KEY || strlen( $key ) > 1024 ) {
				return new WP_Error( 'uxstudio_bundle_key', sprintf( 'The one-time key must have %d to 1024 bytes.', Cipher::MIN_KEY ), array( 'status' => 400 ) );
			}
		}

		$dir           = realpath( get_temp_dir() );
		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		if ( false === $dir || PublicRoots::contains( $dir, ABSPATH, WP_CONTENT_DIR, (string) get_option( 'siteurl' ), $document_root ) ) {
			return new WP_Error( 'uxstudio_bundle_temp', 'The temporary directory of this server is inside the web root. Use wp uxstudio bundle export instead.', array( 'status' => 500 ) );
		}

		$path = $dir . '/ux1-bundle-' . bin2hex( random_bytes( 16 ) ) . '.zip';
		try {
			( new Exporter( Plugin::instance()->modules ) )->export( $path, '' !== $key ? $key : null );
			clearstatcache( true, $path );
			if ( filesize( $path ) > self::MAX_BUNDLE ) {
				return new WP_Error( 'uxstudio_bundle_size', 'The bundle is over 8 MiB, the EmDash importer would refuse it.', array( 'status' => 413 ) );
			}
			$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'uxstudio_bundle_failed', $e->getMessage(), array( 'status' => 500 ) );
		} finally {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		return $this->answer(
			array(
				'bytes'  => strlen( $bytes ),
				'sha256' => hash( 'sha256', $bytes ),
				'bundle' => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			)
		);
	}

	/**
	 * A response no cache may keep: it holds personal data.
	 *
	 * @param array<string, mixed> $data Body.
	 */
	private function answer( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
