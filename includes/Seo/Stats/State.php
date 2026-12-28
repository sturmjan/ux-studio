<?php
/**
 * Small state of the statistics (never autoloaded).
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

defined( 'ABSPATH' ) || exit;

final class State {

	public const OPTION = 'uxstudio_seo_stats_state';

	/**
	 * @param mixed $default Fallback.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = (array) get_option( self::OPTION, array() );
		return $all[ $key ] ?? $default;
	}

	/** @param mixed $value Value, null removes. */
	public static function set( string $key, $value ): void {
		$all = (array) get_option( self::OPTION, array() );
		if ( null === $value ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $value;
		}
		update_option( self::OPTION, $all, false );
	}

	public static function error( string $where, string $message ): void {
		self::set(
			'error',
			array(
				'where'   => $where,
				'message' => substr( $message, 0, 300 ),
				'time'    => time(),
			)
		);
	}
}
