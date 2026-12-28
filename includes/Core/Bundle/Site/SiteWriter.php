<?php
/**
 * Writes a ux1-site export: a directory of JSON and NDJSON files with a manifest.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Records are written one by one, so that a large site does not have to fit into memory.
 */
final class SiteWriter {

	public const FORMAT         = 'ux1-site';
	public const SCHEMA_VERSION = 1;

	private string $dir;

	/** @var array<string, resource> */
	private array $handles = array();

	/** @var array<string, int> */
	private array $counts = array();

	/** @var array<string, array{item:string,reason:string,count?:int}> */
	private array $report = array();

	public function __construct( string $dir ) {
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) ) {
			throw new \RuntimeException( 'The output directory cannot be created.' );
		}
		if ( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) ) {
			throw new \RuntimeException( 'The output directory is not empty.' );
		}
		$this->dir = rtrim( $dir, '/\\' );
	}

	/** @param mixed $value */
	public static function encode( $value ): string {
		$json = json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( false === $json ) {
			throw new \RuntimeException( 'A value cannot be encoded as JSON: ' . json_last_error_msg() );
		}
		return $json;
	}

	/** @param array<string, mixed> $record One line of `<name>.ndjson`. */
	public function record( string $name, array $record ): void {
		$file = $name . '.ndjson';
		if ( ! isset( $this->handles[ $file ] ) ) {
			$this->handles[ $file ] = fopen( $this->dir . '/' . $file, 'xb' );
			$this->counts[ $file ]  = 0;
		}
		fwrite( $this->handles[ $file ], self::encode( $record ) . "\n" );
		++$this->counts[ $file ];
	}

	/** @param mixed $value Content of `<name>.json`. */
	public function json( string $name, $value ): void {
		file_put_contents( $this->dir . '/' . $name . '.json', self::encode( $value ) );
		$this->counts[ $name . '.json' ] = is_array( $value ) ? count( $value ) : 1;
	}

	/** Something of the source that is not in the export, or needs work by hand. The same item adds up. */
	public function note( string $item, string $reason, ?int $count = null ): void {
		$key = $item . '|' . $reason;
		if ( ! isset( $this->report[ $key ] ) ) {
			$this->report[ $key ] = array(
				'item'   => $item,
				'reason' => $reason,
			);
		}
		if ( null !== $count ) {
			$this->report[ $key ]['count'] = ( $this->report[ $key ]['count'] ?? 0 ) + $count;
		}
	}

	/**
	 * Close the files and write report.json and manifest.json.
	 *
	 * @param array<string, mixed> $source Description of the source site.
	 * @return array{counts:array<string,int>,report:array<int,array<string,mixed>>}
	 */
	public function finish( array $source ): array {
		foreach ( $this->handles as $handle ) {
			fclose( $handle );
		}
		$this->handles = array();
		$report        = array_values( $this->report );
		$this->json( 'report', $report );
		$files = array();
		foreach ( $this->counts as $file => $records ) {
			$files[ $file ] = array(
				'records' => $records,
				'sha256'  => hash_file( 'sha256', $this->dir . '/' . $file ),
			);
		}
		file_put_contents(
			$this->dir . '/manifest.json',
			self::encode(
				array(
					'format'         => self::FORMAT,
					'schema_version' => self::SCHEMA_VERSION,
					'created_at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'source'         => $source,
					'files'          => $files,
				)
			)
		);
		return array(
			'counts' => $this->counts,
			'report' => $report,
		);
	}
}
