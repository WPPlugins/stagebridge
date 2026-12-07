<?php
/**
 * Creation-time data presence independent of plugin activation.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/** Absence permits empty identity coverage when an adapter is inactive. */
interface CreationData {
	/** Whether any data of this type exists, including dormant records. */
	public function has_creation_data(): bool;
}
