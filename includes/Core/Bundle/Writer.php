<?php
/**
 * Writes a ux1-bundle ZIP: manifest, per module settings and NDJSON records, report.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * Pure (no WordPress calls), so tests/bundle.php covers it. The format is described in docs/UX1-BUNDLE.md.
 */
final class Writer {

	public const FORMAT         = 'ux1-bundle';
	public const SCHEMA_VERSION = 1;

	/**
	 * Build the archive. The target must not exist yet.
	 *
	 * @param string                                                                        $path       ZIP file to create.
	 * @param array<string, mixed>                                                          $source     Manifest `source`.
	 * @param array<string, array{settings:array<string,mixed>,records:array<int,array<string,mixed>>}> $modules    Module id => data.
	 * @param array<int, array<string, mixed>>                                              $report     Not transferred items.
	 * @param array<string, mixed>|null                                                     $secrets    Encrypted block or null.
	 * @param string                                                                        $created_at ISO 8601 time.
	 * @param array<int, array<string, mixed>>                                              $readiness  EmDash readiness findings (Readiness).
	 * @return array<string, mixed> The manifest.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	public static function write( string $path, array $source, array $modules, array $report, ?array $secrets, string $created_at, array $readiness = array() ): array {
		if ( file_exists( $path ) ) {
			throw new \RuntimeException( 'The output file already exists.' );
		}
		$files   = array();
		$listing = array();
		foreach ( $modules as $id => $data ) {
			$settings = "modules/{$id}/settings.json";
			$records  = "modules/{$id}/data.ndjson";
			$lines    = '';
			foreach ( $data['records'] as $record ) {
				$lines .= self::line( $record );
			}
			$files[ $settings ] = array( self::json( (object) $data['settings'] ), null );
			$files[ $records ]  = array( $lines, count( $data['records'] ) );
			$listing[]          = array(
				'id'      => $id,
				'records' => count( $data['records'] ),
			);
		}
		$files['report.json'] = array( self::json(
			array(
				'not_transferred' => array_values( $report ),
				'readiness'       => array_values( $readiness ),
			)
		), null );
		if ( null !== $secrets ) {
			$files['secrets.enc.json'] = array( self::json( $secrets ), null );
		}

		$checksums = array();
		foreach ( $files as $name => $file ) {
			$checksums[ $name ] = array(
				'sha256' => hash( 'sha256', $file[0] ),
				'bytes'  => strlen( $file[0] ),
			);
			if ( null !== $file[1] ) {
				$checksums[ $name ]['records'] = $file[1];
			}
		}
		$manifest = array(
			'format'         => self::FORMAT,
			'schema_version' => self::SCHEMA_VERSION,
			'created_at'     => $created_at,
			'source'         => $source,
			'modules'        => $listing,
			'files'          => $checksums,
		);

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			throw new \RuntimeException( 'The output file cannot be created.' );
		}
		$zip->addFromString( 'manifest.json', self::json( $manifest ) );
		foreach ( $files as $name => $file ) {
			$zip->addFromString( $name, $file[0] );
		}
		if ( ! $zip->close() ) {
			throw new \RuntimeException( 'The bundle could not be written.' );
		}
		@chmod( $path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not supported on every file system.
		return $manifest;
	}

	/**
	 * One record as it is written to data.ndjson.
	 *
	 * @param array<string, mixed> $record Record.
	 */
	public static function line( array $record ): string {
		return self::json( $record ) . "\n";
	}

	/**
	 * Strict JSON: invalid UTF-8 in a stored value is replaced, never silently dropping a record.
	 *
	 * @param mixed $value Value.
	 * @throws \RuntimeException When the value cannot be encoded.
	 */
	private static function json( $value ): string {
		$json = json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === $json ) {
			throw new \RuntimeException( 'A value cannot be encoded as JSON.' );
		}
		return $json;
	}
}
