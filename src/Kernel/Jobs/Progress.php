<?php
/**
 * Progress returned by each request.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * What one request did and where the job stands.
 */
final class Progress {

	/**
	 * Job ID.
	 *
	 * @var int
	 */
	private $job_id;

	/**
	 * Job status.
	 *
	 * @var string
	 */
	private $status;

	/**
	 * Items processed in this request.
	 *
	 * @var int
	 */
	private $processed;

	/**
	 * Items per status.
	 *
	 * @var array<string, int>
	 */
	private $counts;

	/**
	 * Another request holds the job lease.
	 *
	 * @var bool
	 */
	private $busy;

	/**
	 * Whether this response ends a switch request.
	 *
	 * @var bool
	 */
	private $switched;

	/**
	 * Constructor.
	 *
	 * @param int                $job_id    Job ID.
	 * @param string             $status    Job status.
	 * @param int                $processed Items processed in this request.
	 * @param array<string, int> $counts    Items per status.
	 * @param bool               $busy      Another request holds the job lease.
	 * @param bool               $switched  Return immediately after switching packages.
	 */
	public function __construct( int $job_id, string $status, int $processed, array $counts, bool $busy = false, bool $switched = false ) {
		ksort( $counts );
		$this->job_id    = $job_id;
		$this->status    = $status;
		$this->processed = $processed;
		$this->counts    = $counts;
		$this->busy      = $busy;
		$this->switched  = $switched;
	}

	/**
	 * The caller must return without cache clearing or other deployment work.
	 */
	public function switched(): bool {
		return $this->switched;
	}

	/**
	 * Job ID.
	 */
	public function job_id(): int {
		return $this->job_id;
	}

	/**
	 * Job status.
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Items processed in this request.
	 */
	public function processed(): int {
		return $this->processed;
	}

	/**
	 * Items per status, sorted by status.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		return $this->counts;
	}

	/**
	 * Another request holds the job lease.
	 */
	public function is_busy(): bool {
		return $this->busy;
	}

	/**
	 * Whether the job has nothing left to do.
	 */
	public function is_finished(): bool {
		return JobStatus::COMPLETED === $this->status || JobStatus::PARTIAL === $this->status || JobStatus::CANCELLED === $this->status;
	}
}
