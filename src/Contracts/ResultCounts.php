<?php
/**
 * Result counts contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Counts what a pull or push did the way its review and its result list count it: a plugin, a theme, an image
 * with its size files or a folder of generated files is one change, however many files it has.
 *
 * Served by the `deployments` service. It reads the job only. A Community release without this contract has no
 * such count, so callers check for it.
 */
interface ResultCounts {

	/**
	 * The rows of a pull or push that were copied, that were left because something changed after the review,
	 * and that failed.
	 *
	 * @param int $job_id Pull or push.
	 * @return array{copied: int, left: int, failed: int}
	 * @throws \StageBridge\Deploy\Refusal When the job is not a pull or push.
	 */
	public function result_counts( int $job_id ): array;
}
