<?php
/**
 * Shared adapter contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/** Source inactivity is unsupported data, never evidence of deletion. */
interface SourceActivity {
	/** Read activation from this site's storage without loading plugin code or data. */
	public function source_active(): bool;
}
