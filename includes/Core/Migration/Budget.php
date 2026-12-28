<?php
/**
 * Time budget of one migration request.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Large work (stream sources, their verification, a chunked rollback) runs as many batches as fit
 * into the budget, then returns and lets the browser ask again. At least one batch always runs.
 */
final class Budget {

	/** Seconds of work per request when PHP allows that much. */
	private const SECONDS = 8.0;

	/** @var callable|null Test seam: current time in seconds. */
	private static $clock = null;

	/**
	 * Replace the clock (tests only).
	 *
	 * @param callable|null $clock Returns seconds as float.
	 */
	public static function set_clock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/** Current time in seconds. */
	public static function now(): float {
		return null === self::$clock ? microtime( true ) : (float) call_user_func( self::$clock );
	}

	/**
	 * Time until which this request may start another batch.
	 */
	public static function deadline(): float {
		$limit   = (int) ini_get( 'max_execution_time' );
		$seconds = $limit > 0 ? min( self::SECONDS, max( 1.0, $limit * 0.4 ) ) : self::SECONDS;
		return self::now() + $seconds;
	}
}
