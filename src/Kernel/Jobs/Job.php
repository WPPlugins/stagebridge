<?php
/**
 * A sync job.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * One row of the jobs table. Times are Unix seconds.
 */
final class Job {

	/**
	 * Row ID, 0 until stored.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Immutable operation ID. Planning twice with it returns this job.
	 *
	 * @var string
	 */
	public $operation_id;

	/**
	 * Pair ID.
	 *
	 * @var int
	 */
	public $pair_id;

	/**
	 * Job type.
	 *
	 * @var string
	 */
	public $job_type = 'sync';

	/**
	 * Push or pull.
	 *
	 * @var string
	 */
	public $direction;

	/**
	 * One of the JobStatus constants.
	 *
	 * @var string
	 */
	public $status = JobStatus::PLANNING;

	/**
	 * Plan, review, apply or done.
	 *
	 * @var string
	 */
	public $phase = 'plan';

	/**
	 * Selected scope.
	 *
	 * @var array<string, mixed>
	 */
	public $scope = array();

	/**
	 * The scope the job's row held when this job was read from it, null when that is not known.
	 *
	 * Kept by the job stores alone: a save leaves the scope out while it still equals this. The scope of
	 * an undo lists everything it touches, and it was sent again with every page the undo finished.
	 *
	 * @var array<string, mixed>|null
	 */
	public $stored_scope = null;

	/**
	 * Persistent cursor.
	 *
	 * @var array<string, mixed>
	 */
	public $cursor = array();

	/**
	 * Metrics.
	 *
	 * @var array<string, mixed>
	 */
	public $metrics = array();

	/**
	 * Last error.
	 *
	 * @var string
	 */
	public $error = '';

	/**
	 * Creation time.
	 *
	 * @var int
	 */
	public $created_at;

	/**
	 * When the first item ran.
	 *
	 * @var int|null
	 */
	public $started_at = null;

	/**
	 * When the job finished.
	 *
	 * @var int|null
	 */
	public $finished_at = null;

	/**
	 * Constructor.
	 *
	 * @param string $operation_id Operation ID.
	 * @param int    $pair_id      Pair ID.
	 * @param string $direction    Push or pull.
	 * @param int    $created_at   Creation time.
	 */
	public function __construct( string $operation_id, int $pair_id, string $direction, int $created_at ) {
		$this->operation_id = $operation_id;
		$this->pair_id      = $pair_id;
		$this->direction    = $direction;
		$this->created_at   = $created_at;
	}

	/**
	 * Whether no more work will run.
	 */
	public function is_finished(): bool {
		return JobStatus::COMPLETED === $this->status || JobStatus::PARTIAL === $this->status || JobStatus::CANCELLED === $this->status;
	}
}
