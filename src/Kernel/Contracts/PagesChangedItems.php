<?php
/**
 * Job stores that hand out a job's applied changes a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. Regeneration reads the committed creates and
 * updates of some resource types in item order with one query per page,
 * instead of every committed item on every request.
 */
interface PagesChangedItems {

	/**
	 * Committed create, update and merge items of some types after an item ID, in ID order.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $types  Resource types. None returns nothing.
	 * @param int      $after  Item ID to start after.
	 * @param int      $limit  Most items.
	 * @return list<JobItem>
	 */
	public function changed_after( int $job_id, array $types, int $after, int $limit ): array;
}
