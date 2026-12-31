<?php
/**
 * Job stores that read and save many items with a few statements.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. The last request of a check cannot pause, and a question and a save for every item of
 * a large review took it past the time a host allows.
 */
interface SavesTogether {

	/**
	 * Do some work on items of a job that are read before it and saved after it.
	 *
	 * During the work find_item() answers what it answers otherwise, saves of the work included, and save_item() only
	 * notes the item. Afterwards every item is written once, with all that the work changed on it in one statement: a
	 * request that ends in between leaves an item as it was or complete. A refused save is counted (CountsRefused).
	 * Nothing is written when the work throws. Only for work nobody else can do on the job at the same time.
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $uuids  Resource UUIDs the work is about. Others are read when they are asked for.
	 * @param callable $work   The work.
	 * @phpstan-param callable(): void $work
	 */
	public function together( int $job_id, array $uuids, callable $work ): void;

	/**
	 * Read more items during together(), those the first ones name.
	 *
	 * @param string[] $uuids Resource UUIDs.
	 */
	public function read_more( array $uuids ): void;
}
