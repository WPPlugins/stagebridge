<?php
/**
 * Staging updates contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * Backs up a plugin or theme folder of a same host staging site before staging's own
 * WordPress updater replaces it, and records the update in live's History with Undo.
 *
 * Served by the `deployments` service (contract 1.2). Pro calls it from its signed
 * staging bridge routes. Both methods only add StageBridge records on live and write
 * recovery copies of staging's folder. They never change live's content or files.
 * The caller proves that the request came from the pair's staging site.
 */
interface StagingUpdates {

	/**
	 * Keep staging's current folder in a checkpoint and record a staging_update job.
	 *
	 * Idempotent: the same pair, kind, slug, new version and request nonce return the same job.
	 *
	 * @param int    $pair_id     Live pair ID of a same host staging site.
	 * @param string $kind        plugin or theme.
	 * @param string $slug        Folder name on staging.
	 * @param string $old_version Version installed on staging.
	 * @param string $new_version Version being installed, empty when not known.
	 * @param string $name        Display name.
	 * @param string $nonce       Request nonce chosen by staging.
	 * @return Job The running staging_update job. Its operation_id is the handle for finish.
	 * @throws \StageBridge\Deploy\Refusal When the update cannot be backed up.
	 */
	public function start_staging_update( int $pair_id, string $kind, string $slug, string $old_version, string $new_version, string $name, string $nonce ): Job;

	/**
	 * Say how the update ended. Staging's real state is compared with the backup, so the outcome only labels it.
	 *
	 * Idempotent: a job that is already settled is returned as it is.
	 *
	 * @param int    $pair_id      Live pair ID.
	 * @param string $operation_id Operation ID start_staging_update returned.
	 * @param bool   $success      Whether WordPress reported the update as installed.
	 * @param string $message      Why it failed, when it did.
	 * @param bool   $mismatch     Whether WordPress wrote another folder than the one backed up.
	 * @throws \StageBridge\Deploy\Refusal When there is no such update for this pair.
	 */
	public function finish_staging_update( int $pair_id, string $operation_id, bool $success, string $message = '', bool $mismatch = false ): Job;
}
