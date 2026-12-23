<?php
/**
 * Job stores that hand out every item of a job a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. A caller that looks at every item of a large job
 * reads them in pages in run order, so the job's items are never all held in
 * memory at once.
 */
interface IteratesItems {

	/**
	 * Every item of a job in run order (seq, then id), read a page at a time.
	 *
	 * Saving an item that keeps its seq while the loop runs is safe. Renumbering is not.
	 *
	 * @param int      $job_id         Job ID.
	 * @param string[] $plan_keys      Only items whose plan holds one of these keys (a cheap pre-filter; the caller still checks its value).
	 * @param bool     $conflicts_only Only items with a conflict type.
	 * @param int      $page           Rows per statement.
	 * @return \Generator<int, JobItem>
	 */
	public function each_item( int $job_id, array $plan_keys = array(), bool $conflicts_only = false, int $page = 500 ): \Generator;

	/**
	 * Items of a job with these statuses and types in run order, read a page at a time: what items() returns
	 * with no limit, without holding every item at once.
	 *
	 * Saving an item while the loop runs is safe, also when its status leaves the filter. Renumbering is not.
	 *
	 * @param int      $job_id   Job ID.
	 * @param string[] $statuses Only these statuses, all when empty.
	 * @param string[] $types    Only these resource types, all when empty.
	 * @param int      $page     Rows per statement.
	 * @param bool     $strict   Whether a read that fails throws instead of ending the items there.
	 * @return \Generator<int, JobItem>
	 * @throws \StageBridge\Recovery\Packed\DatabaseUnavailable When strict and a read failed.
	 */
	public function each_of( int $job_id, array $statuses = array(), array $types = array(), int $page = 500, bool $strict = false ): \Generator;

	/**
	 * Items of a job from a position in run order: after (seq, id) going forward, or going backward by seq
	 * (items of one seq still by id) from before seq, or from seq with a higher id. A caller keeps the last
	 * item's seq and id as its cursor and starts the next request from there.
	 *
	 * @param int      $job_id   Job ID.
	 * @param int      $seq      Seq of the last item already handled (-1 forward, or PHP_INT_MAX backward, from the start).
	 * @param int      $id       ID of the last item already handled (0 from the start).
	 * @param bool     $backward Whether later items come first.
	 * @param int      $page     Rows per statement.
	 * @param string[] $uuids    Only items of these resources, all when empty. A caller keeps the list short.
	 * @return \Generator<int, JobItem>
	 */
	public function each_from( int $job_id, int $seq, int $id, bool $backward = false, int $page = 500, array $uuids = array() ): \Generator;

	/**
	 * Status of the items of a job for some resources, without reading the items.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $uuids  Resource UUIDs.
	 * @return array<string, string> Status by resource UUID; a resource the job has no item for is missing.
	 */
	public function statuses_of( int $job_id, array $uuids ): array;
}
