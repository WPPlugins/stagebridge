<?php
/**
 * Contract of a bucketed adapter that can leave resources out of a plan.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A bucketed adapter whose last buckets() scan left out resources it could
 * not read consistently, such as a file that changed every time it was read.
 *
 * A left out resource is unknown, not absent: discover_bucket() does not
 * list it, and the planner leaves it out on both sites and in the baseline,
 * so it is never created, updated, deleted, tombstoned or recorded for this
 * plan. The summary of a bucket holding one never equals any other summary,
 * so that bucket is never recorded as settled. The next scan tries again.
 *
 * A group the destination replaces as a whole (a plugin or theme folder)
 * that holds a resource the scan found unsettled is held: the planner leaves
 * all of its changes out (held_groups()), so nothing copies or replaces that
 * resource, and the caller leaves out what belongs to the group in other
 * types too (its settings and switch).
 */
interface LeavesOutUnsettled extends BucketedAdapter {

	/**
	 * Resources the last buckets() scan left out: local key => label.
	 *
	 * The label names the resource in the review. It is portable, for example
	 * "uploads/2026/11/feed.csv", and never an absolute server path.
	 *
	 * @return array<string, string>
	 */
	public function left_out(): array;

	/**
	 * Groups replaced as a whole that hold a resource the last buckets() scan
	 * found unsettled, whether it was left out or read only at the last
	 * moment: group => label of that resource.
	 *
	 * @return array<string, string>
	 */
	public function held_groups(): array;
}
