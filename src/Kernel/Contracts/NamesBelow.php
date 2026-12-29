<?php
/**
 * Resources that have others below them, as a page has.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resources stand below one another and stay when the one above them is
 * removed. The review of a pull or push names those only the receiving site has.
 */
interface NamesBelow {

	/**
	 * What stands right below these resources on this site, by local key: names by local key. One with nothing below
	 * it is not in it.
	 *
	 * @param string[] $local_keys Local keys, best many at once.
	 * @return array<int|string, array<int|string, string>>
	 * @throws \RuntimeException When the site cannot be read: never taken for nothing below it.
	 */
	public function names_below( array $local_keys ): array;
}
