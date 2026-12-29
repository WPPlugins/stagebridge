<?php
/**
 * Conditional job cursor and attempt lease contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

/** The job cursor remains the sole progress authority. */
interface AttemptStore {
	/**
	 * Fresh full job cursor.
	 *
	 * @return array<string,mixed>
	 */
	public function load(): array;
	/**
	 * Compare and swap the full cursor.
	 *
	 * @param array<string,mixed> $old Expected cursor.
	 * @param array<string,mixed> $next Replacement cursor.
	 */
	public function compare_save( array $old, array $next ): bool;
	/**
	 * A fresh attempt token, which marks the lease row as written by a pack guard.
	 */
	public function new_attempt(): string;
	/**
	 * Claim a fresh server attempt.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function acquire( string $attempt ): bool;
	/**
	 * Claim the attempt of a request that is gone, before its lease expires.
	 *
	 * Called only by the holder of the job's guard file lock, which the system frees when a request ends.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function reclaim( string $attempt ): bool;
	/**
	 * Check ownership and unexpired lease.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function owns( string $attempt ): bool;
	/**
	 * Renew only an owned, unexpired lease.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function renew( string $attempt ): bool;
	/**
	 * Release only this attempt's lease.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function release( string $attempt ): void;
	/**
	 * Serialize one physical allocation using a short storage lease.
	 *
	 * @param string          $storage Registered storage identity hash.
	 * @param callable():void $work Reservation and bounded write.
	 */
	public function allocate( string $storage, callable $work ): void;
	/**
	 * Query free proof that this store itself granted or renewed the attempt's
	 * lease and that, by the injected clock, the lease is still unexpired with a
	 * safety margin. Only a holder of the job guard may rely on it between the
	 * conditional saves, which recheck the lease and cursor in the database.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function held( string $attempt ): bool;
	/**
	 * Run a bounded batch of allocations that may share one short storage lease.
	 *
	 * The lease is released when the batch returns or fails, and renewed before it
	 * could expire, so it never spans more than one bounded writer call.
	 *
	 * @template T
	 * @param callable():T $work Bounded writer call.
	 * @return T
	 */
	public function batch( callable $work );
	/** Let the allocations of the writer calls that follow share one short storage lease, until let_space_go(). */
	public function keep_space(): void;
	/** End keep_space() and release the storage lease it kept. */
	public function let_space_go(): void;
}
