<?php
/**
 * Request exclusion and fencing for a pack writer.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/** Holds local exclusion across checks, I/O and conditional cursor saves. */
final class RequestGuard {
	public const CURSOR_KEY = '_pack_attempt';
	/**
	 * Io.
	 *
	 * @var PackIO
	 */
	private $io;
	/**
	 * Store.
	 *
	 * @var AttemptStore
	 */
	private $store;
	/**
	 * Operation.
	 *
	 * @var string
	 */
	private $operation;
	/**
	 * Attempt.
	 *
	 * @var string
	 */
	private $attempt = '';
	/**
	 * Handle.
	 *
	 * @var resource|null
	 */
	private $handle;
	/**
	 * Cursor.
	 *
	 * @var array<string,mixed>
	 */
	private $cursor = array();

	/**
	 * Construct without loading a cursor.
	 *
	 * @param PackIO       $io I/O.
	 * @param AttemptStore $store Job cursor and leases.
	 * @param string       $operation Immutable job UUID.
	 * @throws \RuntimeException When storage or ownership is unavailable.
	 */
	public function __construct( PackIO $io, AttemptStore $store, string $operation ) {
		Format::check( Uuid::is_valid( $operation ) );
		$this->io        = $io;
		$this->store     = $store;
		$this->operation = $operation;
	}

	/**
	 * Nonblocking admission; callers return busy on contention.
	 *
	 * @throws WriterBusy When another writer holds admission.
	 * @throws \Throwable When the conditional claim fails.
	 */
	public function start(): void {
		Format::check( null === $this->handle );
		// Never remove or loosen this lock. A job's database leases run out while a request stalls, this lock does not.
		// Besides the packs it keeps a second request from making a page twice, or leaving it under its temporary
		// address, beside one that stalled in the middle of a write (Executor::write(), TakenAddress).
		$this->handle  = $this->io->lock( $this->operation );
		$this->attempt = $this->store->new_attempt();
		try {
			// The guard file lock is held here, and the system frees it when a request ends, so a lease still in the table belongs to a request that is gone.
			if ( ! $this->store->acquire( $this->attempt ) && ! $this->store->reclaim( $this->attempt ) ) {
				throw new WriterBusy( function_exists( '__' ) ? __( 'Pack writer busy.', 'stagebridge' ) : 'Pack writer busy.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
			}
			$old      = $this->store->load();
			$previous = $old[ self::CURSOR_KEY ] ?? array(
				'generation' => 0,
				'revision'   => 0,
			);
			Format::check( is_array( $previous ) && is_int( $previous['generation'] ?? null ) && is_int( $previous['revision'] ?? null ) );
			// The marker is always the first key, so ordinary saves can recognize it with a plain prefix.
			$next = array(
				self::CURSOR_KEY => array(
					'attempt'    => $this->attempt,
					'generation' => Format::add( $previous['generation'], 1 ),
					'revision'   => Format::add( $previous['revision'], 1 ),
				),
			) + $old;
			Format::check( $this->store->owns( $this->attempt ) && $this->store->compare_save( $old, $next ) );
			$this->cursor = $next;
		} catch ( \Throwable $error ) {
			$this->close();
			throw $error;
		}
	}

	/**
	 * Require held guard, current generation/revision and live attempt lease.
	 *
	 * @throws LeaseExpired When the attempt lease ended, for example because one unit of work ran longer
	 *                    than the request may last: the request stops and the next one carries on from the
	 *                    saved cursor, never a failed job.
	 */
	public function check(): void {
		Format::check( is_resource( $this->handle ) && '' !== $this->attempt );
		if ( ! $this->store->owns( $this->attempt ) ) {
			throw self::expired();
		}
		Format::check( $this->store->load() === $this->cursor );
	}

	/**
	 * The attempt lease ended before the request did. Nothing after the last saved cursor is kept:
	 * unsaved pack bytes are a tail the next request truncates, so the job is retried, never failed.
	 */
	private static function expired(): LeaseExpired {
		return new LeaseExpired( function_exists( '__' ) ? __( 'This request ran out of time. StageBridge carries on from the last saved step.', 'stagebridge' ) : 'This request ran out of time.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
	}

	/**
	 * Query free fence for unpublished growth between conditional saves.
	 *
	 * Requires the held local guard, this attempt and its lease still unexpired
	 * by the clock as granted to this request. No other request can enter while
	 * the guard is held, and every durable save rechecks the lease and the exact
	 * saved cursor in the database, so bytes written under hold() stay an
	 * unsaved tail until such a save succeeds. Truncation, renaming, deletion and
	 * public index rows use check().
	 *
	 * @throws LeaseExpired When the attempt lease ended: the request stops and the next one carries on.
	 */
	public function hold(): void {
		Format::check( is_resource( $this->handle ) && '' !== $this->attempt );
		if ( ! $this->store->held( $this->attempt ) ) {
			throw self::expired();
		}
	}

	/**
	 * Run one bounded writer call whose allocations may share one short storage lease.
	 *
	 * @template T
	 * @param callable():T $work Bounded writer call.
	 * @return T
	 */
	public function batch( callable $work ) {
		$this->hold();
		return $this->store->batch( $work );
	}

	/**
	 * Run a stretch of work whose writer calls may share one short storage lease, held only while it
	 * is young (SpaceLease::batch()). Unlike batch() it needs no open pack yet: a job step wraps all of
	 * its items, so a step that keeps a copy of each item claims the lease once every few seconds
	 * instead of once per copy. Each writer call still checks its own attempt.
	 *
	 * @template T
	 * @param callable():T $work Work.
	 * @return T
	 */
	public function share_space( callable $work ) {
		return $this->store->batch( $work );
	}

	/**
	 * Let writer calls share one short storage lease until let_space_go(), held only while it is young
	 * (SpaceLease::keep()). A backup of many small files then claims it once every few seconds instead of
	 * once per file. Each writer call still checks its own attempt.
	 */
	public function keep_space(): void {
		$this->hold();
		$this->store->keep_space();
	}

	/** Release the storage lease keep_space() kept, before work that another guard of this request may do. */
	public function let_space_go(): void {
		$this->store->let_space_go();
	}

	/**
	 * Conditional save merging writer ownership, preserving the full caller cursor.
	 *
	 * @param array<string,mixed> $cursor New cursor.
	 * @throws SaveRefused When the database did not take it. The last save stands.
	 */
	public function save( array $cursor ): void {
		// The conditional save itself compares the exact stored cursor and the unexpired lease.
		$this->hold();
		// A stale executor/rollback object must reload instead of losing pack progress.
		Format::check( ( $cursor[ self::CURSOR_KEY ] ?? null ) === $this->cursor[ self::CURSOR_KEY ] );
		$marker             = $this->cursor[ self::CURSOR_KEY ];
		$marker['revision'] = Format::add( $marker['revision'], 1 );
		$cursor             = self::detached( array( self::CURSOR_KEY => $marker ) + $cursor );
		if ( ! $this->store->compare_save( $this->cursor, $cursor ) ) {
			throw new SaveRefused( function_exists( '__' ) ? __( 'Invalid or unsupported pack framing or identity.', 'stagebridge' ) : 'Invalid or unsupported pack framing or identity.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
		}
		$this->cursor = $cursor;
	}

	/**
	 * A copy that shares no PHP references with the caller, so later writes through a
	 * caller's reference cannot change what the guard believes was saved.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @return array<string,mixed>
	 */
	private static function detached( array $cursor ): array {
		$copy = unserialize( serialize( $cursor ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Local deep copy of plain cursor data, no classes allowed.
		Format::check( is_array( $copy ) );
		return $copy;
	}

	/**
	 * Renew without reviving expiry.
	 *
	 * @throws WriterBusy When the attempt lease already ended.
	 */
	public function renew(): void {
		$this->check();
		if ( ! $this->store->renew( $this->attempt ) ) {
			throw self::expired();
		}
	}
	/**
	 * Current full cursor.
	 *
	 * @return array<string,mixed>
	 */
	public function cursor(): array {
		$this->hold();
		return $this->cursor;
	}
	/** Server attempt identity, never a browser token. */
	public function attempt(): string {
		return $this->attempt;
	}
	/** Release request resources, leaving the stable guard inode. */
	public function close(): void {
		if ( is_resource( $this->handle ) ) {
			try {
				$this->store->let_space_go();
			} finally {
				try {
					$this->store->release( $this->attempt );
				} finally {
					$this->io->unlock( $this->handle );
					$this->handle = null;
				}
			}
		}
	}
	/**
	 * Hold allocation exclusion only for one bounded growth operation.
	 *
	 * @param string          $storage Registered storage identity hash.
	 * @param callable():void $work Reserve and write.
	 */
	public function allocate( string $storage, callable $work ): void {
		$this->hold();
		$this->store->allocate( $storage, $work );
	}

	/** Release on request exit. */
	public function __destruct() {
		$this->close();
	}
}
