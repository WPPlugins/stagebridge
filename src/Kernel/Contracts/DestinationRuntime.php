<?php
/**
 * Shared adapter contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/** Requires an actual destination-owned runtime, including during recovery. */
interface DestinationRuntime {
	/**
	 * Translated blocking requirement, or null in a fresh compatible runtime.
	 * Package activation in another scope never satisfies this check. Use a
	 * separate activation job and a fresh data plan; never load source PHP.
	 */
	public function runtime_requirement(): ?string;
}
