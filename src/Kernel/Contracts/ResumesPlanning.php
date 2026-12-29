<?php
/**
 * Job stores that let planning continue across requests.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. Planning stores each page of a resource type's
 * items as soon as the page is planned, so a request that stops at its
 * budget, or dies, continues with the next page in a later request
 * (SyncKernel::plan()).
 */
interface ResumesPlanning {

	/**
	 * Remove the items of one resource type that a job in planning stored
	 * before its run order was set (seq 0), so the page of a type that a
	 * request did not finish is planned again. Items of earlier pages, with an
	 * ID up to $after_id, stay.
	 *
	 * @param int    $job_id   Job ID, in planning.
	 * @param string $type     Resource type.
	 * @param int    $after_id Only items with a larger ID, 0 for the whole type.
	 */
	public function discard_planned( int $job_id, string $type, int $after_id = 0 ): void;

	/**
	 * Set the run order of stored items.
	 *
	 * @param int               $job_id Job ID.
	 * @param array<string,int> $seq    Item operation ID to its seq.
	 */
	public function renumber( int $job_id, array $seq ): void;

	/**
	 * Remove every item of a job in planning, numbered or not, so planning
	 * starts again from nothing.
	 *
	 * @param int $job_id Job ID, in planning.
	 */
	public function discard_all( int $job_id ): void;

	/**
	 * How many of its reads and writes the database refused so far in this request. Planning goes on only when none
	 * was: a row that was not saved would be shown, and run, as it was before.
	 */
	public function refused(): int;

	/**
	 * A page of a job's items of some types in the order stored (by ID),
	 * with only what puts them in run order: ID, operation ID, UUID, type,
	 * action, status and conflict type. Plan and conflict data stay empty.
	 *
	 * @param int      $job_id   Job ID.
	 * @param string[] $types    Resource types.
	 * @param int      $after_id Only items with a larger ID.
	 * @param int      $limit    Most items.
	 * @return list<JobItem>
	 */
	public function planned_outline( int $job_id, array $types, int $after_id, int $limit ): array;

	/**
	 * Whole items of a job by ID.
	 *
	 * @param int   $job_id Job ID.
	 * @param int[] $ids    Item IDs.
	 * @return list<JobItem>
	 */
	public function planned_items( int $job_id, array $ids ): array;
}
