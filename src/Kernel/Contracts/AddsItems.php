<?php
/**
 * Job stores that store many planned items at once.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Jobs\JobItem;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a JobStore. Planning stores its items with a few multi row
 * statements instead of one read and one insert per item.
 */
interface AddsItems {

	/**
	 * Store new items. An item whose operation ID is already stored is left
	 * as it is, exactly as add_item() returns the existing one, so a retried
	 * plan stores each item once. The items get no IDs here.
	 *
	 * @param JobItem[] $items Items without IDs.
	 * @throws \RuntimeException When an item cannot be stored.
	 */
	public function add_items( array $items ): void;
}
