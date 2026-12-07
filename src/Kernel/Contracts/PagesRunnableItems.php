<?php
/**
 * Job stores that hand out runnable items a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. The runner reads the next page of runnable items
 * in run order with one indexed query, and rereads each item just before it
 * runs it, instead of sorting every runnable item for each one.
 */
interface PagesRunnableItems {

	/**
	 * Applying and pending items after a position in run order (seq, then id).
	 *
	 * @param int $job_id Job ID.
	 * @param int $seq    Run order position to start after.
	 * @param int $id     Item ID at that position to start after.
	 * @param int $limit  Most items.
	 * @return list<JobItem>
	 */
	public function runnable_after( int $job_id, int $seq, int $id, int $limit ): array;

	/**
	 * The item as it is stored now, or null when it is gone.
	 *
	 * @param JobItem $item Item read earlier.
	 */
	public function reload_item( JobItem $item ): ?JobItem;
}
