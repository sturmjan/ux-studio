<?php
/**
 * A source that reports what will and will not work after the move.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Optional interface of a Source.
 */
interface ReportsReadiness {

	/**
	 * Findings. Counts come from COUNT queries: this runs inside the plan request.
	 *
	 * @return array<int, array{id?:string,status:string,label:string,detail?:string,count?:int,examples?:string[]}>
	 *         status: `moved`, `differs` (works differently) or `cannot` (cannot be moved).
	 */
	public function readiness(): array;
}
