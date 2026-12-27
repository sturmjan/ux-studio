<?php
namespace UxStudio\Modules\Redirects;

// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Stand-in for the Redirects module in the migration tests: the importer has its own tests (redirects-*.php), here
 * only the rows handed to it and what is done with its ids matter. Loaded before the autoloader is asked for these.
 *
 * @package UxStudio
 */

// phpcs:disable

final class Importer {
	public static function import_rows( array $rows, string $origin, array $opts = array() ): array {
		$summary = array();
		$created = array();
		foreach ( $rows as $row ) {
			$source = (string) $row['sources'][0];
			$exists = false;
			foreach ( \Site::$tables['uxstudio_redirects'] ?? array() as $have ) {
				$exists = $exists || ( $have['source'] === $source && $have['match'] === $row['match'] );
			}
			if ( $exists ) {
				$summary['skipped'] = ( $summary['skipped'] ?? 0 ) + 1;
				continue;
			}
			// Same statuses as Repository::save(): a dry run only says what it would do.
			$status             = empty( $opts['dry_run'] ) ? 'created' : 'would_create';
			$summary[ $status ] = ( $summary[ $status ] ?? 0 ) + 1;
			if ( empty( $opts['dry_run'] ) ) {
				global $wpdb;
				$wpdb->insert( 'wp_uxstudio_redirects', array( 'source' => $source, 'match' => $row['match'], 'target' => $row['target'], 'code' => $row['code'], 'origin' => $origin, 'enabled' => 0 ) );
				$created[] = $wpdb->insert_id;
			}
		}
		return array( 'summary' => $summary, 'results' => array(), 'created_ids' => $created, 'activate_ids' => $created );
	}
}

final class Module {
	public static function ensure_tables(): void {}
}

final class Repository {
	public static function table(): string { return 'wp_uxstudio_redirects'; }
	public static function get( int $id ): ?array { return \Site::$tables['uxstudio_redirects'][ $id ] ?? null; }
	public static function refresh_state(): array { return array(); }
}

final class NotFoundLog {
	public static function table(): string { return 'wp_uxstudio_redirects_404'; }
}
