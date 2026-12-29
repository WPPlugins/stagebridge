<?php
/**
 * Adapters that record the marks of many undone resources again in one go.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a KeepsRemoved adapter. The end of an undo records the mark of everything it put in the trash again
 * (KeepsRemoved::refresh_undone()), thousands one after another on a large site. This does the same for a group of
 * them, whose records are read together first.
 */
interface RefreshesUndoneTogether {

	/**
	 * Record the marks of these resources again, in the order given, as refresh_undone() does for each.
	 *
	 * A record the read of the group did not bring, because the database refused it or it is too long to read with
	 * others, is read on its own.
	 *
	 * @param string[]         $keys  Local keys.
	 * @param callable(): bool $go_on Asked before each one. False ends the work there.
	 * @return int How many are done, counted from the first.
	 * @throws \Exception When the records of one cannot be read. Its mark is as it was.
	 */
	public function refresh_undone_together( array $keys, callable $go_on ): int;
}
