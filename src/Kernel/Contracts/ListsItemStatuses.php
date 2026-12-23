<?php
/**
 * Job stores that list the status of every item of a job in one read.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. Planning that goes on over several requests reads
 * which resources it already planned, and their status, with one query of two
 * short columns, instead of reading each item on its own.
 */
interface ListsItemStatuses {

	/**
	 * Status of each item of a job.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, string> Status by resource UUID.
	 */
	public function item_statuses( int $job_id ): array;
}
