<?php
/**
 * Short storage admission lease shared by every pack writer.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/**
 * Serializes quota admission on one registered storage across restore point
 * and checkpoint writers, under the lease key pack-space:<storage hash>.
 *
 * Outside a batch each allocation claims the lease, does its bounded work and
 * releases it. Inside a batch the lease is kept between allocations while it
 * still has more than HELD_MARGIN seconds left, and released as soon as an
 * allocation returns past that point, so an aged lease is never held through
 * work that allocates nothing. A lease kept through such work still ends with
 * its short life, and a waiting writer waits longer than one whole life plus
 * one clock second, so it always gets in. A waiting writer records a marker
 * row; a batch that gave up its lease steps aside for YIELD microseconds before
 * claiming again only while such a marker is there. A writer that cannot get in
 * within WAIT_POLLS polls reports WriterBusy, never a framing error, so its
 * caller retries the work later.
 */
final class SpaceLease {

	/** Seconds of one short storage lease. */
	public const TTL = 5;

	/** Seconds before its expiry when a batch no longer keeps the lease. */
	public const HELD_MARGIN = 2;

	/**
	 * Polls of a waiting writer before it reports busy: 6.5 seconds, longer than one
	 * whole lease life plus one clock second, the longest a held lease can last.
	 */
	public const WAIT_POLLS = 130;

	/** Key prefix of the marker a waiting writer records while it waits. */
	public const WAITING = 'pack-space-wait:';

	/** Seconds a waiting marker lasts if its writer dies while it waits. */
	private const WAITING_TTL = 10;

	/** Microseconds between two polls of a waiting writer. */
	public const POLL = 50000;

	/** Microseconds a batch steps aside, three polls of a waiting writer. */
	public const YIELD = 150000;

	/**
	 * Lease store.
	 *
	 * @var WpdbLeaseStore
	 */
	private $leases;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Job recorded on the lease rows.
	 *
	 * @var int
	 */
	private $job;

	/**
	 * Pause between polls and while stepping aside, in microseconds.
	 *
	 * @var callable(int):void
	 */
	private $pause;

	/**
	 * Depth of bounded writer batches sharing one storage lease.
	 *
	 * @var int
	 */
	private $batching = 0;

	/**
	 * Whether keep() is on: allocations share a lease until let_go(), also outside batch().
	 *
	 * @var bool
	 */
	private $kept = false;

	/**
	 * Storage leases held for the current batch: storage => owner and expiry.
	 *
	 * @var array<string,array{owner:string,until:int}>
	 */
	private $space = array();

	/**
	 * Storages whose aged batch lease this batch released: the next claim steps aside for a waiter.
	 *
	 * @var array<string,bool>
	 */
	private $aged = array();

	/**
	 * Constructor.
	 *
	 * @param WpdbLeaseStore            $leases Lease store.
	 * @param Clock                     $clock  Clock.
	 * @param int                       $job    Job recorded on the lease rows.
	 * @param (callable(int):void)|null $pause Pause in microseconds, usleep unless a test replaces it.
	 */
	public function __construct( WpdbLeaseStore $leases, Clock $clock, int $job, ?callable $pause = null ) {
		$this->leases = $leases;
		$this->clock  = $clock;
		$this->job    = $job;
		$this->pause  = $pause ?? static function ( int $microseconds ): void {
			usleep( $microseconds );
		};
	}

	/**
	 * Share one short storage lease across a bounded writer call.
	 *
	 * @template T
	 * @param callable():T $work Bounded writer call.
	 * @return T
	 */
	public function batch( callable $work ) {
		++$this->batching;
		try {
			return $work();
		} finally {
			--$this->batching;
			if ( 0 === $this->batching ) {
				$this->release_all();
			}
		}
	}

	/**
	 * Share one short storage lease across writer calls until let_go(), under the same rules as in batch():
	 * it is released as soon as an allocation leaves it near its expiry. Calling it again changes nothing.
	 */
	public function keep(): void {
		if ( ! $this->kept ) {
			$this->kept = true;
			++$this->batching;
		}
	}

	/** End keep() and release the lease it kept, unless a batch still uses it. */
	public function let_go(): void {
		if ( $this->kept ) {
			$this->kept = false;
			--$this->batching;
			if ( 0 === $this->batching ) {
				$this->release_all();
			}
		}
	}

	/**
	 * Run one reservation and bounded write under the storage lease.
	 *
	 * @param string          $storage Storage identity hash.
	 * @param callable():void $work    Reservation and one bounded I/O block.
	 * @throws WriterBusy When another writer kept the storage for the whole wait.
	 */
	public function allocate( string $storage, callable $work ): void {
		Format::hex( $storage );
		$key = 'pack-space:' . $storage;
		if ( isset( $this->space[ $storage ] ) ) {
			if ( $this->space[ $storage ]['until'] > (int) $this->clock->now() + self::HELD_MARGIN ) {
				// Still well inside the short lease taken earlier in this bounded batch.
				$work();
				$this->release_aged( $storage );
				return;
			}
			// The lease aged during work that allocated nothing: never run on it.
			$this->leases->delete( $key, $this->space[ $storage ]['owner'] );
			unset( $this->space[ $storage ] );
			$this->aged[ $storage ] = true;
		}
		if ( isset( $this->aged[ $storage ] ) ) {
			// Never claim again at once after giving the lease up: a waiting writer goes first.
			unset( $this->aged[ $storage ] );
			$this->step_aside( $storage );
		}
		$owner = Uuid::v4();
		$until = $this->claim( $storage, $owner );
		if ( $this->batching > 0 ) {
			$this->space[ $storage ] = array(
				'owner' => $owner,
				'until' => $until,
			);
			$work();
			$this->release_aged( $storage );
			return;
		}
		try {
			$work();
		} finally {
			$this->leases->delete( $key, $owner );
		}
	}

	/**
	 * Release a batch lease that an allocation left near its expiry, before any other work.
	 *
	 * @param string $storage Storage identity hash.
	 */
	private function release_aged( string $storage ): void {
		if ( isset( $this->space[ $storage ] ) && $this->space[ $storage ]['until'] <= (int) $this->clock->now() + self::HELD_MARGIN ) {
			$this->leases->delete( 'pack-space:' . $storage, $this->space[ $storage ]['owner'] );
			unset( $this->space[ $storage ] );
			$this->aged[ $storage ] = true;
		}
	}

	/**
	 * Pause briefly when a writer waits on this storage. One read, only after giving a lease up.
	 *
	 * @param string $storage Storage identity hash.
	 */
	private function step_aside( string $storage ): void {
		$marker = $this->leases->holder( self::WAITING . $storage );
		if ( null !== $marker && $marker['expires_at'] > (int) $this->clock->now() ) {
			( $this->pause )( self::YIELD );
		}
	}

	/**
	 * Claim the lease, waiting for another writer's short lease, marked as waiting meanwhile.
	 *
	 * @param string $storage Storage identity hash.
	 * @param string $owner   Fresh owner token.
	 * @return int Expiry of the claimed lease.
	 * @throws WriterBusy When the wait ends first.
	 */
	private function claim( string $storage, string $owner ): int {
		$key    = 'pack-space:' . $storage;
		$marker = self::WAITING . $storage;
		$marked = false;
		try {
			for ( $poll = 0; ; ++$poll ) {
				$now   = (int) $this->clock->now();
				$until = Format::add( $now, self::TTL );
				if ( $this->leases->insert( $key, $owner, $this->job, $until ) || $this->leases->take_over_expired( $key, $owner, $this->job, $until, $now ) ) {
					return $until;
				}
				if ( $poll >= self::WAIT_POLLS ) {
					throw new WriterBusy( 'Another writer is using this storage.' );
				}
				if ( ! $marked ) {
					// Another waiter's marker serves as well; this writer tries again on its next poll.
					$expires = Format::add( $now, self::WAITING_TTL );
					$marked  = $this->leases->insert( $marker, $owner, $this->job, $expires ) || $this->leases->take_over_expired( $marker, $owner, $this->job, $expires, $now );
				}
				( $this->pause )( self::POLL );
			}
		} finally {
			if ( $marked ) {
				$this->leases->delete( $marker, $owner );
			}
		}
	}

	/** Release every storage lease held for the finished batch. */
	private function release_all(): void {
		$held        = $this->space;
		$this->space = array();
		$this->aged  = array();
		foreach ( $held as $storage => $lease ) {
			$this->leases->delete( 'pack-space:' . $storage, $lease['owner'] );
		}
	}
}
