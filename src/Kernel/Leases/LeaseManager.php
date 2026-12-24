<?php
/**
 * Short lived job and resource leases.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Leases;

use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\LeaseStore;

defined( 'ABSPATH' ) || exit;

/**
 * Acquires, renews and releases leases with an expiry, so a dead request can never block a job for long.
 */
final class LeaseManager {

	/**
	 * Lease rows.
	 *
	 * @var LeaseStore
	 */
	private $store;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param LeaseStore $store Lease rows.
	 * @param Clock      $clock Clock.
	 */
	public function __construct( LeaseStore $store, Clock $clock ) {
		$this->store = $store;
		$this->clock = $clock;
	}

	/**
	 * Acquire or renew a lease.
	 *
	 * Succeeds when the lease is free, already held by the owner, or expired.
	 *
	 * @param string $key    Lease key, at most 191 bytes.
	 * @param string $owner  Owner token.
	 * @param int    $ttl    Seconds until expiry.
	 * @param int    $job_id Related job.
	 * @throws \InvalidArgumentException When the key or TTL is invalid.
	 */
	public function acquire( string $key, string $owner, int $ttl, int $job_id = 0 ): bool {
		if ( '' === $key || strlen( $key ) > 191 ) {
			throw new \InvalidArgumentException( 'Lease keys must be 1 to 191 bytes.' );
		}
		if ( $ttl < 1 ) {
			throw new \InvalidArgumentException( 'Lease TTL must be at least one second.' );
		}

		$now     = (int) floor( $this->clock->now() );
		$expires = $now + $ttl;

		return $this->store->insert( $key, $owner, $job_id, $expires )
			|| $this->store->extend( $key, $owner, $expires )
			|| $this->store->take_over_expired( $key, $owner, $job_id, $expires, $now );
	}

	/**
	 * Renew a lease the owner still holds. Unlike acquire() it never takes a lease that is free or someone else's.
	 *
	 * @param string $key   Lease key.
	 * @param string $owner Owner token.
	 * @param int    $ttl   Seconds until expiry.
	 */
	public function renew( string $key, string $owner, int $ttl ): bool {
		return $this->store->extend( $key, $owner, (int) floor( $this->clock->now() ) + $ttl );
	}

	/**
	 * Release a lease. Does nothing when another owner holds it.
	 *
	 * @param string $key   Lease key.
	 * @param string $owner Owner token.
	 */
	public function release( string $key, string $owner ): void {
		$this->store->delete( $key, $owner );
	}

	/**
	 * Whole seconds a lease still has to run, 0 when nobody holds it or it ran out.
	 *
	 * Unlike retry_after() this is not capped: it says how long a request that died without
	 * releasing the lease can keep the job from another one.
	 *
	 * @param string $key Lease key.
	 */
	public function seconds_left( string $key ): int {
		$holder = $this->store->holder( $key );
		return null === $holder ? 0 : max( 0, $holder['expires_at'] - (int) floor( $this->clock->now() ) );
	}

	/**
	 * Seconds a caller should wait before asking again for a lease someone holds.
	 *
	 * @param string $key Lease key.
	 */
	public function retry_after( string $key ): int {
		$holder = $this->store->holder( $key );
		return RetryHint::seconds( null === $holder ? null : $holder['expires_at'], (int) floor( $this->clock->now() ) );
	}
}
