<?php
/**
 * Readiness report: what a source says about the site before the run.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Findings are shown in the wizard before anything is written.
 */
final class Readiness {

	public const MOVED   = 'moved';
	public const DIFFERS = 'differs';
	public const CANNOT  = 'cannot';

	private const MAX_EXAMPLES = 5;

	/**
	 * Cleaned findings of a source (empty when it reports none).
	 *
	 * @param Source $source Source.
	 * @return array<int, array{id:string,status:string,label:string,detail:string,count:int,examples:string[]}>
	 */
	public static function of( Source $source ): array {
		if ( ! $source instanceof ReportsReadiness ) {
			return array();
		}
		$out = array();
		foreach ( $source->readiness() as $i => $row ) {
			$label = (string) ( $row['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$status = (string) ( $row['status'] ?? '' );
			$out[]  = array(
				'id'       => (string) ( $row['id'] ?? $i ),
				// An unknown status is shown as the most serious one, nothing goes by silently.
				'status'   => in_array( $status, array( self::MOVED, self::DIFFERS, self::CANNOT ), true ) ? $status : self::CANNOT,
				'label'    => $label,
				'detail'   => (string) ( $row['detail'] ?? '' ),
				'count'    => max( 0, (int) ( $row['count'] ?? 0 ) ),
				'examples' => array_slice( array_values( array_map( 'strval', (array) ( $row['examples'] ?? array() ) ) ), 0, self::MAX_EXAMPLES ),
			);
		}
		return $out;
	}
}
