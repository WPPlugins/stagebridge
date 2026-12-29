<?php
/**
 * Stores that count what the database refused.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap or a BaselineStore. A read the database refused looks like "nothing there": planning
 * would then take a resource both sites had at the last sync for one that only one site ever had. A check compares
 * the count before and after a page, and does a page with a refused read again.
 */
interface CountsRefused {

	/**
	 * How many reads and writes the database refused so far in this request.
	 */
	public function refused(): int;
}
