<?php
/**
 * Job statuses.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in jobs.status.
 */
final class JobStatus {

	/**
	 * Discovery and comparison are running.
	 */
	public const PLANNING = 'planning';

	/**
	 * Planned and waiting for a person to review and approve.
	 */
	public const REVIEW = 'review';

	/**
	 * Approved, nothing applied yet.
	 */
	public const READY = 'ready';

	/**
	 * Applying items.
	 */
	public const RUNNING = 'running';

	/**
	 * Every item committed or was skipped.
	 */
	public const COMPLETED = 'completed';

	/**
	 * Finished, but some items failed or were left in conflict.
	 */
	public const PARTIAL = 'partial';

	/**
	 * Stopped for good, for example by a failed preflight. The error says why.
	 */
	public const FAILED = 'failed';

	/**
	 * Stopped by a person before anything was applied.
	 */
	public const CANCELLED = 'cancelled';

	/**
	 * Constants only.
	 */
	private function __construct() {
	}
}
