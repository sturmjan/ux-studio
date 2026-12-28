<?php
/**
 * Asks the web server for test files to see whether next-gen copies are delivered.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ImageOptimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrite rules can be present and still do nothing (nginx, AllowOverride off, a CDN that ignores
 * Accept). So a PNG and fake copies with their own content are put into uploads and requested over HTTP.
 */
final class DeliveryTest {

	private const DIR = 'uxstudio-io-test';

	/**
	 * @param string   $mode    'htaccess', 'picture' or 'off'.
	 * @param string[] $formats Formats switched on in the settings.
	 * @return array{ok:bool,mode:string,checks:array<int,array{label:string,ok:bool,message:string}>}
	 */
	public function run( string $mode, array $formats ): array {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( (string) $uploads['basedir'] ) . self::DIR;
		if ( 'off' === $mode ) {
			return $this->result( $mode, array( $this->check( __( 'Delivery', 'ux-studio' ), false, __( 'Delivery of newer formats is switched off in the settings.', 'ux-studio' ) ) ) );
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return $this->result( $mode, array( $this->check( __( 'Delivery', 'ux-studio' ), false, __( 'The uploads folder is not writable.', 'ux-studio' ) ) ) );
		}

		$name  = 'test-' . wp_generate_password( 8, false ) . '.png';
		$files = array(
			$name           => (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ),
			$name . '.webp' => 'uxs-webp',
			$name . '.avif' => 'uxs-avif',
		);

		$checks = array();
		try {
			foreach ( $files as $file => $content ) {
				file_put_contents( $dir . '/' . $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			$url     = trailingslashit( (string) $uploads['baseurl'] ) . self::DIR . '/' . $name;
			foreach ( $formats as $format ) {
				$checks[] = 'htaccess' === $mode ? $this->check_rewrite( $url, $format ) : $this->check_type( $url . '.' . $format, $format );
			}
			if ( 'htaccess' === $mode ) {
				$response = $this->fetch( $url, 'image/png' );
				$ok       = ! is_wp_error( $response ) && 'image/png' === $this->type( $response );
				$checks[] = $this->check(
					__( 'Browser without support', 'ux-studio' ),
					$ok,
					$ok ? __( 'Gets the original image.', 'ux-studio' ) : __( 'Does not get the original image.', 'ux-studio' )
				);
			}
		} finally {
			foreach ( array_keys( $files ) as $file ) {
				if ( is_file( $dir . '/' . $file ) ) {
					@unlink( $dir . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		return $this->result( $mode, $checks );
	}

	/**
	 * The original URL must answer with the copy.
	 *
	 * @param string $url    Test image URL.
	 * @param string $format 'webp' or 'avif'.
	 */
	private function check_rewrite( string $url, string $format ): array {
		$label    = strtoupper( $format );
		$response = $this->fetch( $url, 'image/' . $format );
		if ( is_wp_error( $response ) ) {
			return $this->check( $label, false, $response->get_error_message() );
		}
		if ( 'uxs-' . $format !== wp_remote_retrieve_body( $response ) ) {
			return $this->check( $label, false, __( 'The server sends the original image: the rewrite rules are not applied (nginx, AllowOverride, or a cache in front of the site).', 'ux-studio' ) );
		}
		if ( 'image/' . $format !== $this->type( $response ) ) {
			return $this->check( $label, false, __( 'The copy is sent with a wrong content type.', 'ux-studio' ) );
		}
		if ( false === stripos( implode( ',', (array) wp_remote_retrieve_header( $response, 'vary' ) ), 'accept' ) ) {
			return $this->check( $label, false, __( 'The copy is delivered, but without the "Vary: Accept" header: a cache may serve it to browsers that cannot show it.', 'ux-studio' ) );
		}

		return $this->check( $label, true, __( 'Delivered.', 'ux-studio' ) );
	}

	/**
	 * For the picture tag the copy only has to be served as an image.
	 *
	 * @param string $url    Copy URL.
	 * @param string $format 'webp' or 'avif'.
	 */
	private function check_type( string $url, string $format ): array {
		$response = $this->fetch( $url, 'image/' . $format );
		$ok       = ! is_wp_error( $response )
			&& 200 === (int) wp_remote_retrieve_response_code( $response )
			&& 'image/' . $format === $this->type( $response );

		return $this->check(
			strtoupper( $format ),
			$ok,
			$ok ? __( 'Delivered.', 'ux-studio' ) : __( 'The server does not serve this file type as an image.', 'ux-studio' )
		);
	}

	/**
	 * @param string $url    URL on this site.
	 * @param string $accept Accept header.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function fetch( string $url, string $accept ) {
		return wp_remote_get(
			add_query_arg( 'uxs', wp_rand(), $url ),
			array(
				'headers'     => array( 'Accept' => $accept ),
				'timeout'     => 8,
				'redirection' => 2,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $response HTTP response.
	 */
	private function type( array $response ): string {
		return trim( strtolower( (string) strtok( (string) wp_remote_retrieve_header( $response, 'content-type' ), ';' ) ) );
	}

	private function check( string $label, bool $ok, string $message ): array {
		return array(
			'label'   => $label,
			'ok'      => $ok,
			'message' => $message,
		);
	}

	/**
	 * @param string $mode   Delivery mode.
	 * @param array  $checks Checks.
	 */
	private function result( string $mode, array $checks ): array {
		return array(
			'ok'     => ! empty( $checks ) && ! in_array( false, array_column( $checks, 'ok' ), true ),
			'mode'   => $mode,
			'checks' => $checks,
		);
	}
}
