<?php
/**
 * Job store contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Persists jobs and their planned items.
 */
interface JobStore {

	/**
	 * Store a new job, or return the existing job with the same operation ID.
	 *
	 * @param Job $job Job without an ID.
	 */
	public function create( Job $job ): Job;

	/**
	 * Job by ID.
	 *
	 * @param int $job_id Job ID.
	 */
	public function find( int $job_id ): ?Job;

	/**
	 * Job by operation ID.
	 *
	 * @param string $operation_id Operation ID.
	 */
	public function find_by_operation( string $operation_id ): ?Job;

	/**
	 * Save a job's mutable fields.
	 *
	 * @param Job $job Job.
	 * @throws \RuntimeException When the job could not be stored. A caller must not change anything that relies on the saved state after this.
	 */
	public function save( Job $job ): void;

	/**
	 * Save only if the persisted status still matches, atomically.
	 *
	 * @param Job    $job Job with the new fields.
	 * @param string $status Required persisted status.
	 * @return bool Whether the job was saved.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function save_if_status( Job $job, string $status ): bool;

	/**
	 * Store a new item, or return the existing item with the same operation ID.
	 *
	 * @param JobItem $item Item without an ID.
	 */
	public function add_item( JobItem $item ): JobItem;

	/**
	 * Save an item's mutable fields.
	 *
	 * @param JobItem $item Item.
	 */
	public function save_item( JobItem $item ): void;

	/**
	 * Items of a job ordered by sequence.
	 *
	 * @param int      $job_id   Job ID.
	 * @param string[] $statuses Only these statuses, all when empty.
	 * @param int      $limit    Maximum number, 0 for all.
	 * @param string[] $types    Resource types, all when empty.
	 * @return list<JobItem>
	 */
	public function items( int $job_id, array $statuses = array(), int $limit = 0, array $types = array() ): array;

	/**
	 * Results for only the requested resources of one job and type.
	 *
	 * @param int      $job_id Job ID.
	 * @param string   $type Resource type.
	 * @param string[] $uuids Resource UUIDs.
	 * @return array<string,array<string,mixed>>
	 */
	public function results_for_resources( int $job_id, string $type, array $uuids ): array;

	/**
	 * Exact checkpoint-entry count and a bounded sample, in sequence order.
	 *
	 * @param int $job_id Job ID.
	 * @param int $limit Maximum items to return.
	 * @return array{count: int, items: list<JobItem>}
	 */
	public function real_changes( int $job_id, int $limit ): array;

	/**
	 * The counts of real_changes() for many jobs together.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int, int> Count by job ID, 0 for a job without one. Without the jobs whose read was refused.
	 */
	public function real_change_counts( array $job_ids ): array;

	/**
	 * The samples of real_changes() for many jobs in one read. The caller keeps the number of jobs times the
	 * limit small, as all of them are held together.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @param int   $limit   Maximum items to return for each job.
	 * @return array<int, list<JobItem>> Items by job ID, in sequence order. Empty when the read was refused.
	 */
	public function real_change_samples( array $job_ids, int $limit ): array;

	/**
	 * Exact checkpoint-entry count of the items whose path lies under a folder, such as one plugin.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $folder Folder below the content folder, such as plugins/my-plugin.
	 * @return int
	 */
	public function real_changes_in( int $job_id, string $folder ): int;

	/**
	 * Item of a job by resource UUID.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $uuid   Resource UUID.
	 */
	public function find_item( int $job_id, string $uuid ): ?JobItem;

	/**
	 * Whether any committed item wrote destination data.
	 *
	 * @param int $job_id Job ID.
	 */
	public function has_applied( int $job_id ): bool;

	/**
	 * Number of items per status.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, int>
	 */
	public function count_items( int $job_id ): array;

	/**
	 * Failed items and conflicts found while the job ran (their conflict data marks them late). A conflict
	 * the review listed and nobody decided ("Decide later") is not counted: it waits for the next check.
	 *
	 * @param int $job_id Job ID.
	 */
	public function count_unapplied( int $job_id ): int;
}
