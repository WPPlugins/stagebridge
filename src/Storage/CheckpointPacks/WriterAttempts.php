<?php
/**
 * Conditional checkpoint writer cursor and attempt lease.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\CheckpointPacks;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Portable cursor encoding, compared byte for byte.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uncached conditional coordinator state in the six Community tables.

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\Packs\AttemptStore;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\RequestGuard;
use StageBridge\Storage\Packs\SpaceLease;

/**
 * The writer cursor of one checkpoint lives in its own snapshots row, owned
 * by the checkpoint row, so kernel and rollback job saves, which replace the
 * job cursor with their item position, can never overwrite pack offsets.
 * Saves compare the exact stored bytes and require the unexpired attempt
 * lease in the same statement.
 */
final class WriterAttempts implements AttemptStore {

	public const SNAPSHOT_TYPE = 'checkpoint_writer';

	/**
	 * Attempt lease seconds, the same as the job lease. The binding renews it once half has passed.
	 */
	public const TTL = 60;

	/**
	 * Coordinator database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Snapshots table.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Leases table.
	 *
	 * @var string
	 */
	private $leases;

	/**
	 * Owner.
	 *
	 * @var CheckpointOwner
	 */
	private $owner;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Attempt lease seconds.
	 *
	 * @var int
	 */
	private $ttl;

	/**
	 * Lease store.
	 *
	 * @var WpdbLeaseStore
	 */
	private $lease_store;

	/**
	 * Exact stored bytes of the last load.
	 *
	 * @var string
	 */
	private $raw = '';

	/**
	 * Decoded cursor whose exact stored bytes are $raw, or null when unknown.
	 *
	 * @var array<string,mixed>|null
	 */
	private $loaded;

	/**
	 * Row ID of the writer cursor.
	 *
	 * @var int
	 */
	private $row = 0;

	/** Seconds before its expiry when a lease granted here no longer counts as held without a query. */
	private const HELD_MARGIN = 2;

	/**
	 * Expiry of each attempt lease this store granted or renewed itself.
	 *
	 * @var array<string,int>
	 */
	private $granted = array();

	/**
	 * Storage admission shared with restore point writers.
	 *
	 * @var SpaceLease
	 */
	private $space;

	/**
	 * Bind to one authenticated owner.
	 *
	 * @param \wpdb                     $wpdb   Coordinator.
	 * @param Schema                    $schema Tables.
	 * @param CheckpointOwner           $owner  Owner.
	 * @param Clock                     $clock  Clock.
	 * @param int                       $ttl    Attempt seconds.
	 * @param (callable(int):void)|null $pause Storage lease pause in microseconds, for tests.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, CheckpointOwner $owner, Clock $clock, int $ttl = self::TTL, ?callable $pause = null ) {
		Format::check( $ttl > 0 && $owner->job_id > 0 );
		$this->wpdb        = $wpdb;
		$this->table       = $schema->table( 'snapshots' );
		$this->leases      = $schema->table( 'leases' );
		$this->owner       = $owner;
		$this->clock       = $clock;
		$this->ttl         = $ttl;
		$this->lease_store = WpdbLeaseStore::for_schema( $wpdb, $schema );
		$this->space       = new SpaceLease( $this->lease_store, $clock, $owner->job_id, $pause );
	}

	/**
	 * Fresh writer cursor. Errors never mean an empty cursor.
	 *
	 * @return array<string,mixed>
	 */
	public function load(): array {
		$wpdb = $this->wpdb;
		$uuid = self::row_uuid( $this->owner->uuid );
		$row  = $this->select( $uuid );
		if ( null === $row ) {
			Format::check( false !== $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (snapshot_uuid, snapshot_type, pair_id, job_id, owner_id, status, manifest, created_at) VALUES (%s, %s, %d, %d, %d, %s, %s, %s)', $this->table, $uuid, self::SNAPSHOT_TYPE, $this->owner->pair_id, $this->owner->job_id, $this->owner->id, 'open', '', UtcDatetime::format( (int) $this->clock->now() ) ) ) );
			$row = $this->select( $uuid );
		}
		Format::check( null !== $row && (int) $row['owner_id'] === $this->owner->id && (int) $row['job_id'] === $this->owner->job_id );
		$this->row    = (int) $row['id'];
		$this->raw    = (string) $row['manifest'];
		$this->loaded = null;
		$cursor       = '' === $this->raw ? array() : json_decode( $this->raw, true );
		Format::check( is_array( $cursor ) );
		$this->loaded = $cursor;
		return $cursor;
	}

	/**
	 * Atomic save conditional on the exact stored bytes and the unexpired attempt.
	 *
	 * @param array<string,mixed> $old  Expected cursor.
	 * @param array<string,mixed> $next Replacement cursor.
	 */
	public function compare_save( array $old, array $next ): bool {
		// The UPDATE below compares the exact stored bytes and the unexpired lease itself.
		// After a load or a save by this store those bytes are known, so they are not read again:
		// a row another writer changed meanwhile fails the comparison and nothing is written.
		if ( ( 0 === $this->row || $this->loaded !== $old ) && $this->load() !== $old ) {
			return false;
		}
		$attempt = $next[ RequestGuard::CURSOR_KEY ]['attempt'] ?? '';
		Format::check( is_string( $attempt ) && '' !== $attempt );
		$encoded = json_encode( $next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Format::check( is_string( $encoded ) );
		$wpdb  = $this->wpdb;
		$saved = 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET manifest = %s WHERE id = %d AND snapshot_type = %s AND owner_id = %d AND BINARY COALESCE(manifest, \'\') = BINARY %s AND EXISTS (SELECT 1 FROM %i WHERE lease_key = %s AND owner_token = %s AND expires_at > %s)', $this->table, $encoded, $this->row, self::SNAPSHOT_TYPE, $this->owner->id, $this->raw, $this->leases, $this->key(), $attempt, UtcDatetime::format( (int) $this->clock->now() ) ) );
		if ( $saved ) {
			$this->raw    = $encoded;
			$this->loaded = json_decode( $encoded, true );
		} else {
			// Unknown now: the next save reads the row again first.
			$this->loaded = null;
		}
		return $saved;
	}

	/**
	 * Claim a fresh attempt, never extending an expired one.
	 *
	 * @param string $attempt Fresh UUID.
	 */
	public function acquire( string $attempt ): bool {
		$now      = (int) $this->clock->now();
		$acquired = $this->lease_store->insert( $this->key(), $attempt, $this->owner->job_id, Format::add( $now, $this->ttl ) ) || $this->lease_store->take_over_expired( $this->key(), $attempt, $this->owner->job_id, Format::add( $now, $this->ttl ), $now );
		if ( $acquired ) {
			$this->granted[ $attempt ] = Format::add( $now, $this->ttl );
		}
		return $acquired;
	}

	/**
	 * A fresh attempt token.
	 */
	public function new_attempt(): string {
		return \StageBridge\Kernel\Uuid::v4();
	}

	/**
	 * Checkpoint writers keep their leases until they expire.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function reclaim( string $attempt ): bool {
		return false;
	}

	/**
	 * Owned and unexpired.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function owns( string $attempt ): bool {
		$holder = $this->lease_store->holder( $this->key() );
		return '' === $this->wpdb->last_error && null !== $holder && $holder['owner'] === $attempt && $holder['expires_at'] > (int) $this->clock->now();
	}

	/**
	 * Renewal excludes expired attempts in the statement itself.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function renew( string $attempt ): bool {
		$wpdb    = $this->wpdb;
		$now     = (int) $this->clock->now();
		$result  = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE lease_key = %s AND owner_token = %s AND expires_at > %s', $this->leases, UtcDatetime::format( Format::add( $now, $this->ttl ) ), $this->key(), $attempt, UtcDatetime::format( $now ) ) );
		$renewed = false !== $result && $this->owns( $attempt );
		if ( $renewed ) {
			$this->granted[ $attempt ] = Format::add( $now, $this->ttl );
		} else {
			unset( $this->granted[ $attempt ] );
		}
		return $renewed;
	}

	/**
	 * Lease granted or renewed here, unexpired by the clock with a margin. No query.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function held( string $attempt ): bool {
		return isset( $this->granted[ $attempt ] ) && $this->granted[ $attempt ] > (int) $this->clock->now() + self::HELD_MARGIN;
	}

	/**
	 * Release this attempt only.
	 *
	 * @param string $attempt Attempt UUID.
	 */
	public function release( string $attempt ): void {
		unset( $this->granted[ $attempt ] );
		$this->lease_store->delete( $this->key(), $attempt );
	}

	/**
	 * Share one short storage lease across a bounded writer call.
	 *
	 * @template T
	 * @param callable():T $work Bounded writer call.
	 * @return T
	 */
	public function batch( callable $work ) {
		return $this->space->batch( $work );
	}
	/** Let the allocations of the writer calls that follow share one short storage lease, until let_space_go(). */
	public function keep_space(): void {
		$this->space->keep();
	}
	/** End keep_space() and release the storage lease it kept. */
	public function let_space_go(): void {
		$this->space->let_go();
	}

	/**
	 * Serialize quota admission on the destination storage, under the same
	 * lease as restore point writers, so both families take turns on one storage.
	 *
	 * @param string          $storage Storage identity hash.
	 * @param callable():void $work    Reservation and one bounded I/O block.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer kept the storage for the whole wait.
	 */
	public function allocate( string $storage, callable $work ): void {
		$this->space->allocate( $storage, $work );
	}

	/**
	 * Attempt lease of the checkpoint writer, separate from the browser's job lease.
	 */
	private function key(): string {
		return 'checkpoint-writer:' . $this->owner->job_id;
	}

	/**
	 * Where the writer of one checkpoint stands, for a progress signature: its cursor without the request
	 * attempt token, which every request renews whether or not it moved anything, and the lowest pending index
	 * row still kept. Sealing publishes the index a batch per request and saves that position in the cursor;
	 * its cleanup then removes the pending rows a batch per request, lowest first, and saves the cursor only
	 * after the last batch, so the lowest remaining row is what moves. Three reads on unique or leading
	 * indexes: the checkpoint row and the writer row by their UUIDs, and the pending rows by type and owner.
	 *
	 * @param \wpdb  $wpdb       Coordinator.
	 * @param Schema $schema     Tables.
	 * @param string $checkpoint Checkpoint UUID (Recovery\Checkpoints::uuid() of its job).
	 * @return array<string, mixed> Empty while the checkpoint has no row.
	 */
	public static function progress( \wpdb $wpdb, Schema $schema, string $checkpoint ): array {
		$table = $schema->table( 'snapshots' );
		$owner = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_uuid = %s AND snapshot_type = %s', $table, $checkpoint, 'checkpoint' ) );
		if ( null === $owner ) {
			return array();
		}
		$raw    = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT manifest FROM %i WHERE snapshot_uuid = %s AND snapshot_type = %s', $table, self::row_uuid( $checkpoint ), self::SNAPSHOT_TYPE ) );
		$cursor = '' === $raw ? array() : json_decode( $raw, true );
		if ( is_array( $cursor ) ) {
			unset( $cursor[ RequestGuard::CURSOR_KEY ] );
		}
		$pending = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM %i WHERE snapshot_type = %s AND owner_id = %d', $table, CheckpointIndex::PENDING_TYPE, (int) $owner ) );
		return array(
			'writer'  => $cursor,
			'pending' => null === $pending ? null : (int) $pending,
		);
	}

	/**
	 * UUID of the writer row of a checkpoint.
	 *
	 * @param string $checkpoint Checkpoint UUID.
	 */
	private static function row_uuid( string $checkpoint ): string {
		return Uuid::derive( $checkpoint, 'checkpoint-writer-v2' );
	}

	/**
	 * Writer row, always filtered by type.
	 *
	 * @param string $uuid Row UUID.
	 * @return array<string,mixed>|null
	 */
	private function select( string $uuid ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, owner_id, job_id, manifest FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, self::SNAPSHOT_TYPE, $uuid ), ARRAY_A );
		Format::check( '' === $wpdb->last_error );
		return is_array( $row ) ? $row : null;
	}
}
