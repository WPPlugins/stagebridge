<?php
/**
 * Recovery stores that finish their storage at job commit.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a RecoveryStore. In memory stores need not implement it.
 *
 * The kernel calls it once every runnable item is terminal and before it
 * reports the job finished, so a job is never reported done while its
 * recovery material is still unfinished. Sealing is a resumable
 * finalization phase: false means more work is needed in a later request,
 * and committed resources are never applied again.
 */
interface SealsRecovery {

	/**
	 * Finish the job's recovery storage.
	 *
	 * @param Job $job Job whose items are all terminal.
	 * @return bool True when the material is sealed or there was none.
	 */
	public function seal_recovery( Job $job ): bool;
}
