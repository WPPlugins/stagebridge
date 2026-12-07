<?php
/**
 * Baseline stores that write many entries with one statement.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a BaselineStore. Seeding a new pair commits one entry per
 * resource, tens of thousands for the files of a real site, so a store may
 * take them in bounded groups instead of one statement each.
 */
interface CommitsBaselines {

	/**
	 * Store entries with the same result as commit() on each in order.
	 *
	 * @param BaselineEntry[] $entries Entries.
	 * @phpstan-param list<BaselineEntry> $entries
	 */
	public function commit_many( array $entries ): void;
}
