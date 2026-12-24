<?php
/**
 * Job stores that can say for sure that a job has nothing left to run.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. WordPress answers a read the database refused with no rows, which looks like a job
 * without items left. The runner asks here before it ends a job, so one that still has items never ends.
 */
interface CountsAtEnd {

	/**
	 * The items of a job by status and how many changes it did not apply, for a job with nothing left to run.
	 *
	 * @param int $job_id Job ID.
	 * @return array{items: array<string, int>, unapplied: int}|null Null when an item still waits to run, or the
	 *                                                               database did not answer.
	 */
	public function counts_at_end( int $job_id ): ?array;
}
