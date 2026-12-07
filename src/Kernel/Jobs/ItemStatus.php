<?php
/**
 * Job item statuses.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in job_items.status.
 */
final class ItemStatus {

	/**
	 * Waiting to run.
	 */
	public const PENDING = 'pending';

	/**
	 * Started. A retry finds out how far the last attempt got before acting.
	 */
	public const APPLYING = 'applying';

	/**
	 * Applied, verified and committed to the baseline.
	 */
	public const COMMITTED = 'committed';

	/**
	 * Needs a decision. Left alone when the job runs.
	 */
	public const CONFLICT = 'conflict';

	/**
	 * Deliberately left alone.
	 */
	public const SKIPPED = 'skipped';

	/**
	 * Could not be applied safely. Nothing was committed.
	 */
	public const FAILED = 'failed';

	/**
	 * Statuses the runner still has to process.
	 */
	public const RUNNABLE = array( self::APPLYING, self::PENDING );

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
