<?php
/**
 * Lease store contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic conditional writes on lease rows. Times are Unix seconds.
 *
 * LeaseManager decides policy. A store only has to make each method a single
 * atomic operation so two requests can never both win.
 */
interface LeaseStore {

	/**
	 * Create a lease when none exists.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      Owner token.
	 * @param int    $job_id     Related job, 0 for none.
	 * @param int    $expires_at Expiry time.
	 * @return bool True when this call created it.
	 */
	public function insert( string $key, string $owner, int $job_id, int $expires_at ): bool;

	/**
	 * Move the expiry of a lease the owner already holds.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      Owner token.
	 * @param int    $expires_at New expiry time.
	 * @return bool True when the owner holds the lease.
	 */
	public function extend( string $key, string $owner, int $expires_at ): bool;

	/**
	 * Take a lease whose expiry is at or before $now.
	 *
	 * @param string $key        Lease key.
	 * @param string $owner      New owner token.
	 * @param int    $job_id     Related job.
	 * @param int    $expires_at New expiry time.
	 * @param int    $now        Current time.
	 * @return bool True when this call took it.
	 */
	public function take_over_expired( string $key, string $owner, int $job_id, int $expires_at, int $now ): bool;

	/**
	 * Delete a lease held by the owner.
	 *
	 * @param string $key   Lease key.
	 * @param string $owner Owner token.
	 * @return bool True when a lease was deleted.
	 */
	public function delete( string $key, string $owner ): bool;

	/**
	 * Current holder of a lease, expired or not.
	 *
	 * @param string $key Lease key.
	 * @return array{owner: string, expires_at: int}|null
	 */
	public function holder( string $key ): ?array;
}
