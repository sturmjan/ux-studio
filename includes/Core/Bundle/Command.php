<?php
/**
 * WP-CLI: wp uxstudio bundle export.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

use UxStudio\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Exports this site for UX1 Studio on EmDash.
 */
final class Command {

	public const KEY_ENV = 'UXSTUDIO_BUNDLE_KEY';

	/**
	 * Report what on this site would not survive the move to EmDash. Reads only.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default) or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp uxstudio bundle readiness
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function readiness( array $args, array $assoc ): void {
		try {
			$findings = Readiness::scan();
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		if ( 'json' === ( $assoc['format'] ?? '' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $findings ) );
			return;
		}
		if ( ! $findings ) {
			\WP_CLI::success( 'Nothing found that would stop the move. Check the site anyway: features of the theme are not detected.' );
			return;
		}
		$rows = array_map( static fn( array $f ): array => $f + array( 'count' => '' ), $findings );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'severity', 'id', 'count', 'reason' ) );
		$blockers = count( array_filter( $findings, static fn( array $f ): bool => Readiness::BLOCKER === $f['severity'] ) );
		\WP_CLI::log( sprintf( '%d blockers, %d warnings.', $blockers, count( $findings ) - $blockers ) );
	}

	/**
	 * Write a ux1-bundle with the data the EmDash plugin can receive.
	 *
	 * ## OPTIONS
	 *
	 * --output=<file>
	 * : ZIP file to create, outside the web root. It holds personal data (addresses, logs).
	 *
	 * [--include-secrets]
	 * : Add secrets, encrypted with the one-time key from the environment variable UXSTUDIO_BUNDLE_KEY
	 * (at least 24 characters). The key is never taken from the command line.
	 *
	 * ## EXAMPLES
	 *
	 *     UXSTUDIO_BUNDLE_KEY="$(openssl rand -hex 24)" wp uxstudio bundle export --output=/root/site.ux1.zip --include-secrets
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function export( array $args, array $assoc ): void {
		$output = (string) ( $assoc['output'] ?? '' );
		$dir    = '' === $output ? false : realpath( dirname( $output ) );
		if ( false === $dir ) {
			\WP_CLI::error( 'The directory of --output does not exist.' );
		}
		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		if ( PublicRoots::contains( $dir, ABSPATH, WP_CONTENT_DIR, (string) get_option( 'siteurl' ), $document_root ) ) {
			\WP_CLI::error( 'Write the bundle outside the web root: it contains personal data.' );
		}
		$key = null;
		if ( ! empty( $assoc['include-secrets'] ) ) {
			$key = (string) getenv( self::KEY_ENV );
			if ( strlen( $key ) < Cipher::MIN_KEY ) {
				\WP_CLI::error( sprintf( 'Set %s to a one-time key of at least %d characters.', self::KEY_ENV, Cipher::MIN_KEY ) );
			}
		}
		try {
			$result = ( new Exporter( Plugin::instance()->modules ) )->export( $output, $key );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		foreach ( $result['manifest']['modules'] as $module ) {
			\WP_CLI::log( sprintf( '%s: %d records', $module['id'], $module['records'] ) );
		}
		\WP_CLI::log( sprintf( '%d notes about what is not transferred are in report.json.', count( $result['report'] ) ) );
		$blockers = count( array_filter( $result['readiness'], static fn( array $f ): bool => Readiness::BLOCKER === $f['severity'] ) );
		if ( $blockers ) {
			\WP_CLI::warning( sprintf( '%d migration blockers, see "wp uxstudio bundle readiness".', $blockers ) );
		}
		if ( filesize( $output ) > 8 * 1024 * 1024 ) {
			\WP_CLI::warning( 'The bundle is over 8 MiB, the EmDash importer will refuse it.' );
		}
		\WP_CLI::success( 'Bundle written: ' . $output );
	}

	/**
	 * Export the content, users, menus, redirects and module settings for the EmDash site importer.
	 *
	 * ## OPTIONS
	 *
	 * --output=<dir>
	 * : New or empty directory outside the web root. It holds personal data.
	 *
	 * [--keep-types=<list>]
	 * : Non-public post types to export nevertheless, separated by commas. They become drafts.
	 *
	 * ## EXAMPLES
	 *
	 *     wp uxstudio bundle site --output=/root/site-export
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Options.
	 */
	public function site( array $args, array $assoc ): void {
		Site\SiteExport::cli( (string) ( $assoc['output'] ?? '' ), (string) ( $assoc['keep-types'] ?? '' ) );
	}
}
