<?php
/**
 * Baseline stores that read a page of entries at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a BaselineStore. A page of a paged type then loads only its
 * own baseline entries (Planner::plan_page()), never the whole type.
 */
interface PagesBaseline {

	/**
	 * Baseline entries of one type for some UUIDs. UUIDs without one are left out.
	 *
	 * @param string   $type  Resource type.
	 * @param string[] $uuids UUIDs, at most a few hundred.
	 * @return array<string, BaselineEntry> By UUID.
	 */
	public function entries_of( string $type, array $uuids ): array;

	/**
	 * A page of one type's baseline entries in a stable order (by row ID).
	 *
	 * @param string $type     Resource type.
	 * @param int    $after_id Only rows after this one, 0 for the first page.
	 * @param int    $limit    Most entries.
	 * @return array{entries: array<string, BaselineEntry>, last: int} Entries by UUID, and the last row ID read.
	 */
	public function type_page( string $type, int $after_id, int $limit ): array;
}
