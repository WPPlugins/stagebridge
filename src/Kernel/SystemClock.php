<?php
/**
 * System clock.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Real time.
 */
final class SystemClock implements Clock {

	/**
	 * Unix time in seconds, with fractions.
	 */
	public function now(): float {
		return microtime( true );
	}
}
