<?php
/**
 * A baseline that holds nothing and keeps nothing.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\BaselineStore;
use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * Used by a job that must not move the pair's baseline (SyncContext::without_baseline()).
 *
 * Nothing is read from the pair's baseline, so nothing is judged against it, and
 * everything the job would commit is dropped, so the pair keeps the baseline it had.
 */
final class NoBaseline implements BaselineStore {

	/**
	 * Never has an entry.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function get( string $uuid ): ?BaselineEntry {
		unset( $uuid );
		return null;
	}

	/**
	 * Never has entries.
	 *
	 * @param string $type Resource type.
	 * @return list<BaselineEntry>
	 */
	public function for_type( string $type ): iterable {
		unset( $type );
		return array();
	}

	/**
	 * Drops the entry.
	 *
	 * @param BaselineEntry $entry Entry.
	 */
	public function commit( BaselineEntry $entry ): void {
		unset( $entry );
	}
}
