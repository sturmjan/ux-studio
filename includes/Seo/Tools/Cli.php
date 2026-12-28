<?php
/**
 * wp ux1 seo ...
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Tools;

defined( 'ABSPATH' ) || exit;

final class Cli {

	/**
	 * Show the state of the SEO module.
	 */
	public function status(): void {
		foreach ( Maintenance::status() as $key => $value ) {
			\WP_CLI::line( $key . ': ' . ( is_scalar( $value ) ? (string) (int) $value : (string) wp_json_encode( $value ) ) );
		}
	}

	/**
	 * Queue a new indexing of all content.
	 */
	public function reindex(): void {
		$this->finish( Maintenance::run( 'rebuild_index' ), 'Queued. Run "wp cron event run uxstudio_seo_queue" to process it now.' );
	}

	/**
	 * Clear the sitemap cache.
	 */
	public function sitemap(): void {
		$this->finish( Maintenance::run( 'clear_sitemap' ), 'Sitemap cache cleared.' );
	}

	/**
	 * Export settings (JSON) or SEO data (CSV).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Target file.
	 *
	 * [--type=<type>]
	 * : settings, post, term or user.
	 * ---
	 * default: settings
	 * ---
	 */
	public function export( array $args, array $assoc ): void {
		$type   = (string) ( $assoc['type'] ?? 'settings' );
		$handle = fopen( $args[0], 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			\WP_CLI::error( 'Cannot write the file.' );
		}
		if ( 'settings' === $type ) {
			fwrite( $handle, (string) wp_json_encode( Transfer::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} else {
			$cursor = 0;
			do {
				$batch = CsvData::export( $type, $cursor );
				fwrite( $handle, $batch['csv'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$cursor = $batch['cursor'];
			} while ( $cursor );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		\WP_CLI::success( 'Exported.' );
	}

	/**
	 * Import settings (JSON) or SEO data (CSV).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Source file.
	 *
	 * [--type=<type>]
	 * : settings, post, term or user.
	 * ---
	 * default: settings
	 * ---
	 *
	 * [--dry-run]
	 * : Only report what would change.
	 */
	public function import( array $args, array $assoc ): void {
		$type    = (string) ( $assoc['type'] ?? 'settings' );
		$dry     = ! empty( $assoc['dry-run'] );
		$content = is_readable( $args[0] ) ? (string) file_get_contents( $args[0] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( 'settings' === $type ) {
			$this->finish( Transfer::import( $content, $dry ), 'Settings imported.' );
			return;
		}
		$offset = 0;
		do {
			$result = CsvData::import( $type, $content, $dry, $offset, static fn (): bool => true );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			foreach ( $result['skipped'] as $skip ) {
				\WP_CLI::warning( "Line {$skip['line']}: {$skip['reason']}" );
			}
			\WP_CLI::line( ( $dry ? 'Would change: ' : 'Changed: ' ) . $result['changed'] );
			$offset = $result['next'];
		} while ( $offset );
		\WP_CLI::success( 'Done.' );
	}

	/** @param mixed $result Result or WP_Error. */
	private function finish( $result, string $message ): void {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( $message );
	}
}
