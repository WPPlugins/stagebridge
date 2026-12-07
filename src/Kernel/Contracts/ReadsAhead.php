<?php
/**
 * Stores that read the identities and baselines of many resources in one query.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap or a BaselineStore. A read only screen that asks about every
 * entry of a checkpoint reads them all ahead, then local_key_for() and get() answer from
 * that until forget_read_ahead(). It is never left on across a write.
 */
interface ReadsAhead {

	/**
	 * Read the local keys and baselines of resources, a few queries for all of them.
	 *
	 * @param string[] $uuids Resource UUIDs.
	 */
	public function read_ahead( array $uuids ): void;

	/**
	 * Answer from the database again.
	 */
	public function forget_read_ahead(): void;
}
