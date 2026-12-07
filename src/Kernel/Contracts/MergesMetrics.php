<?php
/**
 * Job stores that can set a few metrics without writing the whole job.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. A request that is dying (a fatal error at
 * shutdown) must note something on the job with one small statement, and must
 * never overwrite the cursor or metrics a newer request saved.
 */
interface MergesMetrics {

	/**
	 * Set some metrics of a job, leaving every other field and metric as it
	 * is, but only while the job has the given status.
	 *
	 * @param int                       $job_id Job ID.
	 * @param array<string, int|string> $values Metric names (lower case letters and underscores) to scalar values.
	 * @param string                    $status Status the job must have.
	 * @return bool Whether the job was changed.
	 */
	public function merge_metrics( int $job_id, array $values, string $status ): bool;
}
