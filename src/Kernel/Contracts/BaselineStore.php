<?php
/**
 * Baseline store contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * The latest successful baseline of one pair, one entry per resource.
 *
 * Committing replaces the previous entry, so only the latest baseline exists.
 */
interface BaselineStore {

	/**
	 * Baseline entry of a resource, or null when it was never synchronized.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function get( string $uuid ): ?BaselineEntry;

	/**
	 * Every entry of one type, including tombstones.
	 *
	 * @param string $type Resource type.
	 * @return iterable<BaselineEntry>
	 */
	public function for_type( string $type ): iterable;

	/**
	 * Store an entry, replacing any previous one for the same UUID.
	 *
	 * @param BaselineEntry $entry Entry.
	 */
	public function commit( BaselineEntry $entry ): void;
}
