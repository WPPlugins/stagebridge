<?php
/**
 * A job store that can say whether its last item save was stored.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * JobStore::save_item() returns nothing. A store with this contract also tells whether the database
 * took the last save, so the executor can rely on an item being stored as started before it writes.
 */
interface ConfirmsSaves {

	/**
	 * Whether the last save_item() call was stored. False when the database refused it.
	 */
	public function last_save_stored(): bool;

	/**
	 * Save the item as started only while the stored row is still as it was read: never started (0 attempts)
	 * and in the status read. True only when this call changed that row. Another runner that read the same
	 * item and started it first makes this false, so a stale copy is never taken for a first attempt.
	 *
	 * @param JobItem $item        Item, already marked as started.
	 * @param string  $read_status Status the item had when it was read.
	 */
	public function start_unstarted( JobItem $item, string $read_status ): bool;
}
