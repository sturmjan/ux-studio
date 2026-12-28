<?php
/**
 * Before / after comparison of a list of addresses, stored with the run.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Option `uxstudio_migration_compare_<run id>`: rows[url] = { label, source, before?, after? }.
 * Deleted together with the run's snapshot.
 */
final class Compare {

	public const MAX_URLS = 50;

	public const PHASES = array( 'before', 'after' );

	public const FIELDS = array( 'title', 'description', 'canonical', 'robots', 'og', 'schema' );

	private const PREFIX    = 'uxstudio_migration_compare_';
	private const MAX_VALUE = 1000;

	/**
	 * Option of a run.
	 *
	 * @param string $run_id Run id.
	 */
	private static function option_name( string $run_id ): string {
		return self::PREFIX . Snapshot::clean_id( $run_id );
	}

	/**
	 * Drop a run's comparison.
	 *
	 * @param string $run_id Run id.
	 */
	public static function delete( string $run_id ): void {
		delete_option( self::option_name( $run_id ) );
	}

	/**
	 * Sources of a run that can compare pages.
	 *
	 * @param string $run_id Run id.
	 * @return array<string, ComparesPages>
	 */
	private static function sources( string $run_id ): array {
		$record = History::find( $run_id );
		$out    = array();
		foreach ( (array) ( $record['sources'] ?? array() ) as $row ) {
			$source = SourceRegistry::get( (string) ( $row['id'] ?? '' ) );
			if ( $source instanceof ComparesPages ) {
				$out[ (string) $row['id'] ] = $source;
			}
		}
		return $out;
	}

	/**
	 * Only addresses of this site are compared.
	 *
	 * @param string $url Address.
	 */
	private static function local( string $url ): bool {
		$home = strtolower( (string) parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return preg_match( '#^https?://#i', $url ) && strtolower( (string) parse_url( $url, PHP_URL_HOST ) ) === $home;
	}

	/**
	 * Normalized page data.
	 *
	 * @param array<string, mixed> $data Raw.
	 * @return array<string, mixed>
	 */
	private static function clean( array $data ): array {
		$cut = static fn( $v ): string => mb_substr( trim( (string) $v ), 0, self::MAX_VALUE );
		$og  = array();
		foreach ( (array) ( $data['og'] ?? array() ) as $key => $value ) {
			$og[ (string) $key ] = $cut( $value );
		}
		ksort( $og );
		$schema = array_values( array_unique( array_map( $cut, (array) ( $data['schema'] ?? array() ) ) ) );
		sort( $schema );
		return array(
			'title'       => $cut( $data['title'] ?? '' ),
			'description' => $cut( $data['description'] ?? '' ),
			'canonical'   => $cut( $data['canonical'] ?? '' ),
			'robots'      => $cut( $data['robots'] ?? '' ),
			'og'          => $og,
			'schema'      => $schema,
		);
	}

	/**
	 * Capture one phase, as many addresses as fit into the time budget.
	 *
	 * @param string $run_id  Run id.
	 * @param string $phase   `before` or `after`.
	 * @param bool   $restart Capture this phase again from the start.
	 * @return array<string, mixed>|\WP_Error view() plus `done`, `processed`, `total`.
	 */
	public static function capture( string $run_id, string $phase, bool $restart ) {
		$run_id  = Snapshot::clean_id( $run_id );
		$sources = self::sources( $run_id );
		if ( ! $sources || ! in_array( $phase, self::PHASES, true ) ) {
			return new \WP_Error( 'uxstudio_migration_no_compare', __( 'This run has nothing to compare.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$record = History::find( $run_id );
		if ( 'before' === $phase && ! empty( $record['switched'] ) && empty( $record['switch_reverted'] ) ) {
			return new \WP_Error( 'uxstudio_migration_compare_late', __( 'The switch already happened, the old pages can no longer be recorded.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		$rows = self::rows( $run_id );
		if ( ! $rows ) {
			foreach ( $sources as $id => $source ) {
				foreach ( $source->compare_urls() as $entry ) {
					$url = (string) ( $entry['url'] ?? '' );
					if ( count( $rows ) < self::MAX_URLS && ! isset( $rows[ $url ] ) && self::local( $url ) ) {
						$rows[ $url ] = array(
							'label'  => (string) ( $entry['label'] ?? '' ),
							'source' => (string) $id,
						);
					}
				}
			}
		}
		if ( $restart ) {
			foreach ( $rows as $url => $row ) {
				unset( $rows[ $url ][ $phase ] );
			}
		}
		$deadline = Budget::deadline();
		foreach ( $rows as $url => $row ) {
			if ( isset( $row[ $phase ] ) || ! isset( $sources[ $row['source'] ] ) ) {
				continue;
			}
			try {
				$rows[ $url ][ $phase ] = self::clean( $sources[ $row['source'] ]->capture_page( (string) $url, $phase ) );
			} catch ( \Throwable $e ) {
				$rows[ $url ][ $phase ] = array( 'error' => $e->getMessage() );
			}
			if ( Budget::now() >= $deadline ) {
				break;
			}
		}
		update_option( self::option_name( $run_id ), $rows, false );
		$processed = count( array_filter( $rows, static fn( array $r ): bool => isset( $r[ $phase ] ) ) );
		return self::view( $run_id ) + array(
			'done'      => $processed >= count( $rows ),
			'processed' => $processed,
			'total'     => count( $rows ),
		);
	}

	/**
	 * Stored rows.
	 *
	 * @param string $run_id Run id.
	 * @return array<string, array<string, mixed>>
	 */
	private static function rows( string $run_id ): array {
		$rows = get_option( self::option_name( $run_id ), array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * What the wizard shows: both phases and the fields that differ.
	 *
	 * @param string $run_id Run id.
	 * @return array{supported:bool,rows:array<int, array<string, mixed>>}
	 */
	public static function view( string $run_id ): array {
		$out = array();
		foreach ( self::rows( $run_id ) as $url => $row ) {
			$before = $row['before'] ?? null;
			$after  = $row['after'] ?? null;
			$diff   = array();
			$error  = (string) ( $before['error'] ?? $after['error'] ?? '' );
			if ( null !== $before && null !== $after && '' === $error ) {
				foreach ( self::FIELDS as $field ) {
					if ( $before[ $field ] !== $after[ $field ] ) {
						$diff[] = $field;
					}
				}
			}
			$out[] = array(
				'url'    => (string) $url,
				'label'  => (string) ( $row['label'] ?? '' ),
				'before' => $before,
				'after'  => $after,
				'diff'   => $diff,
				'error'  => $error,
			);
		}
		return array(
			'supported' => array() !== self::sources( $run_id ),
			'rows'      => $out,
		);
	}
}
