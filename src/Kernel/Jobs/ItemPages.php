<?php
/**
 * Items of a job a page at a time, where the store can.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

use StageBridge\Kernel\Contracts\IteratesItems;
use StageBridge\Kernel\Contracts\JobStore;

defined( 'ABSPATH' ) || exit;

/**
 * What JobStore::items() returns with no limit, read in pages from a store that can (IteratesItems), so a
 * loop over every item of a job with thousands of items holds one page at a time, not every item.
 */
final class ItemPages {

	/**
	 * Items of a job with these statuses and types, in run order.
	 *
	 * Saving an item while the loop runs is safe, also when its status leaves the filter. Renumbering is not.
	 *
	 * @param JobStore $jobs     Job store.
	 * @param int      $job_id   Job ID.
	 * @param string[] $statuses Only these statuses, all when empty.
	 * @param string[] $types    Only these resource types, all when empty.
	 * @return iterable<JobItem>
	 */
	public static function of( JobStore $jobs, int $job_id, array $statuses = array(), array $types = array() ): iterable {
		return $jobs instanceof IteratesItems ? $jobs->each_of( $job_id, $statuses, $types ) : $jobs->items( $job_id, $statuses, 0, $types );
	}
}
