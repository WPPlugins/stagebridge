<?php
/**
 * Resources that need something their record does not hold.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter, such as media, whose record names a file. When a resource was deleted for good
 * after a pull or push removed it, Undo makes its record again from the kept copy. This says what is still
 * missing once everything else is undone, so Undo never says it is done over a record without its file.
 */
interface MissesAfterUndo {

	/**
	 * Why a resource Undo made again is not whole, translated, or null when nothing is missing.
	 *
	 * @param string $local_key Local key.
	 */
	public function missing_after_undo( string $local_key ): ?string;
}
