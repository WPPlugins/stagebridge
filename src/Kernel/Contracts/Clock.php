<?php
/**
 * Clock contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Current time, so leases and budgets can be tested.
 */
interface Clock {

	/**
	 * Unix time in seconds, with fractions.
	 */
	public function now(): float;
}
