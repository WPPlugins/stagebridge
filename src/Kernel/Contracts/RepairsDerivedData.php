<?php
/**
 * Derived storage completed during selected writes.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/** Allows the kernel to avoid repeating verified derived-data work. */
interface RepairsDerivedData {
	/** Whether successful selected writes include essential derived-data repair. */
	public function repairs_derived_data(): bool;
}
