<?php
/**
 * Conditional pack attempts in the existing jobs and leases tables.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Portable cursor encoding also runs without WordPress.

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Uuid;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\Storage\UtcDatetime;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uncached conditional coordinator state in the six Community tables.

/** Full cursor CAS also protects executor and rollback fields from stale saves. */
final class WpdbAttemptStore implements AttemptStore {
	/**
	 * Wpdb.
	 *
	 * @var \wpdb
	 */
	private $wpdb;
	/**
	 * Jobs.
	 *
	 * @var string
	 */
	private $jobs;
	/**
	 * Leases.
	 *
	 * @var string
	 */
	private $leases;
	/**
	 * Job.
	 *
	 * @var int
	 */
	private $job;
	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;
	/**
	 * Ttl.
	 *
	 * @var int
	 */
	private $ttl;
	/** Selected server-owned job lease domain.
	 *
	 * @var string
	 */
	private $lease_key;
	/**
	 * Raw.
	 *
	 * @var string
	 */
	private $raw = '';
	/**
	 * Lease store.
	 *
	 * @var WpdbLeaseStore
	 */
	private $lease_store;
	/**
	 * Test seam for the server list.
	 *
	 * @var (callable(int):?bool)|null
	 */
	private $lookup;
	/**
	 * This request's connection id, once known.
	 *
	 * @var int|null
	 */
	private $connection;
	/** Seconds before its expiry when a lease granted here no longer counts as held without a query. */
	private const HELD_MARGIN = 2;
	/**
	 * Expiry of each attempt lease this store granted or renewed itself.
	 *
	 * @var array<string,int>
	 */
	private $granted = array();
	/**
	 * Decoded cursor whose exact stored bytes are $raw, or null when unknown.
	 *
	 * @var array<string,mixed>|null
	 */
	private $loaded;
	/**
	 * Storage admission shared with every other pack writer.
	 *
	 * @var SpaceLease
	 */
	private $space;
	/** Mutable orchestration state saved atomically with its cursor.
	 *
	 * @var \StageBridge\Kernel\Jobs\Job|null
	 */
	private $state_job;
	/**
	 * Columns a bound save writes, fenced against changes it did not see.
	 */
	private const FENCED = array( 'status', 'phase', 'scope', 'metrics', 'error_message', 'updated_at', 'started_at', 'finished_at' );

	/**
	 * Every column a bound save writes, as the row held them when the job was last reloaded or saved here.
	 *
	 * A conditional save of a bound job requires all of them unchanged, so it never writes stale status,
	 * phase, scope, metrics or error over a change another writer made without touching the cursor,
	 * even within the same second.
	 *
	 * @var array<string, string|null>|null
	 */
	private $synced;
	/**
	 * Bind recovery orchestration to the same conditional save as its pack writer.
	 *
	 * @param \StageBridge\Kernel\Jobs\Job $job Current reloaded job.
	 */
	public function bind( \StageBridge\Kernel\Jobs\Job $job ): void {
		Format::check( $job->id === $this->job );
		$this->state_job = $job;
	}
	/**
	 * Bind to one persisted job.
	 *
	 * @param \wpdb                     $wpdb Coordinator.
	 * @param Schema                    $schema Six tables.
	 * @param int                       $job Job ID.
	 * @param Clock                     $clock Clock.
	 * @param int                       $ttl Attempt seconds.
	 * @param string                    $lease_key Canonical job lease when bound by recovery orchestration.
	 * @param (callable(int):void)|null $pause Storage lease pause in microseconds, for tests.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, int $job, Clock $clock, int $ttl = 30, string $lease_key = '', ?callable $pause = null ) {
		Format::check( '' === $lease_key || 'job:' . $job === $lease_key );
		$this->lease_key = '' === $lease_key ? 'pack-job:' . $job : $lease_key;
		Format::check( $job > 0 && $ttl > 0 );
		$this->wpdb        = $wpdb;
		$this->jobs        = $schema->table( 'jobs' );
		$this->leases      = $schema->table( 'leases' );
		$this->job         = $job;
		$this->clock       = $clock;
		$this->ttl         = $ttl;
		$this->lease_store = WpdbLeaseStore::for_schema( $wpdb, $schema );
		$this->space       = new SpaceLease( $this->lease_store, $clock, $job, $pause );
	}
	/**
	 * Fresh job cursor, errors never mean an empty job.
	 *
	 * @return array<string,mixed>
	 */
	public function load(): array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT job_cursor FROM %i WHERE id = %d', $this->jobs, $this->job ), ARRAY_A );
		Format::check( '' === $wpdb->last_error && is_array( $row ) );
		$this->raw    = (string) ( $row['job_cursor'] ?? '' );
		$cursor       = '' === $this->raw ? array() : json_decode( $this->raw, true );
		$this->loaded = null;
		Format::check( is_array( $cursor ) );
		$this->loaded = $cursor;
		return $cursor;
	}
	/**
	 * Atomic cursor update conditional on bytes and unexpired attempt, and for a bound job on
	 * every column it writes being as it was last reloaded or saved here.
	 *
	 * @param array<string,mixed> $old Expected cursor.
	 * @param array<string,mixed> $next New cursor.
	 * @throws RowChanged When only the fenced row changed: the cursor and lease still match.
	 * @throws \StageBridge\Recovery\Packed\DatabaseUnavailable When the connection was lost.
	 * @throws SaveRefused When the database refused the save.
	 */
	public function compare_save( array $old, array $next ): bool {
		// The UPDATE below compares the exact stored bytes and the unexpired lease itself.
		// After a save by this store those bytes are known, so they are not read again.
		if ( $this->loaded !== $old && $this->load() !== $old ) {
			return false;
		}
		$attempt = $next[ RequestGuard::CURSOR_KEY ]['attempt'] ?? '';
		Format::check( is_string( $attempt ) && '' !== $attempt );
		$encoded = json_encode( $next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Format::check( false !== $encoded );
		$wpdb    = $this->wpdb;
		$extra   = '';
		$args    = array( $this->jobs, $encoded );
		$written = UtcDatetime::format( (int) $this->clock->now() );
		$fields  = array();
		if ( null !== $this->state_job ) {
			$job = $this->state_job;
			// A job that ended: what the listener adds is part of this write.
			\StageBridge\Kernel\Jobs\JobEnds::ending( $job );
			// This write holds the scope, so what the job's row held when it was read counts no longer.
			$job->stored_scope = null;
			$fields            = array(
				'status'        => $job->status,
				'phase'         => $job->phase,
				'scope'         => (string) json_encode( $job->scope, JSON_INVALID_UTF8_SUBSTITUTE ),
				'metrics'       => (string) json_encode( $job->metrics, JSON_INVALID_UTF8_SUBSTITUTE ),
				'error_message' => \StageBridge\Kernel\Storage\WpdbJobStore::valid_utf8( $job->error ),
				'updated_at'    => $written,
				'started_at'    => null === $job->started_at ? null : UtcDatetime::format( $job->started_at ),
				'finished_at'   => null === $job->finished_at ? null : UtcDatetime::format( $job->finished_at ),
			);
			foreach ( $fields as $column => $value ) {
				$extra .= null === $value ? ', %i = NULL' : ', %i = %s';
				$args[] = $column;
				if ( null !== $value ) {
					$args[] = $value;
				}
			}
		}
		$args   = array_merge( $args, array( $this->job, $this->raw ) );
		$since  = '';
		$fenced = null !== $this->state_job && null !== $this->synced;
		if ( $fenced ) {
			// The bound fields are written only over the row as it was last reloaded or saved here.
			foreach ( $this->synced as $column => $value ) {
				$since .= null === $value ? ' AND %i IS NULL' : ' AND BINARY %i = BINARY %s';
				$args[] = $column;
				if ( null !== $value ) {
					$args[] = $value;
				}
			}
		}
		$args   = array_merge( $args, array( $this->leases, $this->key(), $attempt, UtcDatetime::format( (int) $this->clock->now() ) ) );
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET job_cursor = %s' . $extra . " WHERE id = %d AND BINARY COALESCE(job_cursor, '') = BINARY %s" . $since . ' AND EXISTS (SELECT 1 FROM %i WHERE lease_key = %s AND owner_token = %s AND expires_at > %s)', ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed fields and placeholders, with the unchanged cursor, row and lease predicates; the clauses vary with which job fields are bound and which are NULL, and every value is a prepare() argument.
		$error  = $wpdb->last_error;
		if ( false === $result || '' !== $error ) {
			// A query the database refused is an ordinary failure, never a changed row.
			if ( 1 === preg_match( "/gone away|lost connection|can't connect/i", $error ) ) {
				throw new \StageBridge\Recovery\Packed\DatabaseUnavailable( 'The database connection was lost while the job was saved.' );
			}
			throw new SaveRefused( 'The job could not be saved.' );
		}
		$saved = 1 === $result;
		if ( $saved ) {
			$this->raw    = $encoded;
			$this->loaded = json_decode( $encoded, true );
		} else {
			$this->loaded = null;
		}
		if ( $saved && null !== $this->state_job ) {
			$this->state_job->cursor = $next;
			$this->synced            = array_intersect_key( $fields, array_flip( self::FENCED ) );
			\StageBridge\Kernel\Jobs\JobEnds::ended( $this->state_job );
		}
		if ( ! $saved && $fenced && $this->load() === $old && $this->owns( $attempt ) && $this->fence_moved() ) {
			// The cursor and the lease still match and a fenced column really differs.
			throw new RowChanged( 'Another writer changed this job since it was loaded.' );
		}
		return $saved;
	}

	/**
	 * Whether a fenced column now differs from what this store last read or wrote.
	 *
	 * @throws \RuntimeException When the row cannot be read again.
	 */
	private function fence_moved(): bool {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->jobs, $this->job ), ARRAY_A );
		Format::check( '' === $wpdb->last_error && is_array( $row ) && null !== $this->synced );
		foreach ( $this->synced as $column => $value ) {
			$now = null === $row[ $column ] ? null : (string) $row[ $column ];
			if ( $now !== $value ) {
				return true;
			}
		}
		return false;
	}
	/**
	 * Acquire a new UUID, without extending any expired same-owner row.
	 *
	 * @param string $attempt Fresh UUID.
	 */
	public function acquire( string $attempt ): bool {
		$now      = (int) $this->clock->now();
		$acquired = $this->lease_store->insert( $this->key(), $attempt, $this->job, Format::add( $now, $this->ttl ) ) || $this->lease_store->take_over_expired( $this->key(), $attempt, $this->job, Format::add( $now, $this->ttl ), $now );
		return $acquired && $this->granted_now( $attempt, $now );
	}
	/**
	 * Take the lease of a request that is gone, before its expiry.
	 *
	 * Only the request that holds the job's guard file lock may call this: the operating system frees
	 * that lock when a request ends, however it ends, so a lock held here proves the request that
	 * owned the lease no longer runs. The takeover is one conditional statement, and every save the
	 * old attempt could still make requires its own lease row, so two requests never work at once.
	 *
	 * @param string $attempt Fresh attempt token.
	 * @throws OrphanStatement When the dead request's last statement still runs on the server.
	 */
	public function reclaim( string $attempt ): bool {
		$holder = $this->lease_store->holder( $this->key() );
		// Only a lease a pack guard wrote: other parts of StageBridge hold the same job key without any file lock.
		$theirs = null === $holder ? null : self::connection_of( $holder['owner'] );
		if ( null === $theirs ) {
			return false;
		}
		if ( $theirs !== $this->connection() ) {
			$exists = null === $this->lookup ? $this->connection_exists( $theirs ) : ( $this->lookup )( $theirs );
			if ( null === $exists ) {
				// The server list cannot be read: wait for the lease to expire.
				return false;
			}
			if ( $exists ) {
				// The request is gone but the server still runs its last statement. Never kill it: ask again soon.
				throw new OrphanStatement( function_exists( '__' ) ? __( 'Pack writer busy.', 'stagebridge' ) : 'Pack writer busy.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped by the caller.
			}
		}
		$now = (int) $this->clock->now();
		if ( ! $this->lease_store->take_over_orphan( $this->key(), $attempt, $this->job, Format::add( $now, $this->ttl ), $now, $holder['owner'] ) ) {
			return false;
		}
		return $this->granted_now( $attempt, $now );
	}
	/**
	 * Fresh token: a marker, the database connection of this request, and random characters, in the 36 characters of a lease owner.
	 */
	public function new_attempt(): string {
		$connection = $this->connection();
		if ( $connection <= 0 ) {
			// Without a known connection a later request could not tell whether this one still runs a
			// statement, so the token takes no part in takeovers: its lease is only ever taken once it expires.
			return Uuid::v4();
		}
		$head = 'pk' . $connection . 'x';
		return $head . substr( str_replace( '-', '', Uuid::v4() ), 0, 36 - strlen( $head ) );
	}
	/**
	 * Connection id inside a token a pack guard wrote.
	 *
	 * @param string $token Lease owner.
	 */
	public static function connection_of( string $token ): ?int {
		return 1 === preg_match( '/\Apk([1-9]\d{0,11})x[0-9a-f]{8,32}\z/', $token, $m ) ? (int) $m[1] : null;
	}
	/**
	 * Replace the server list lookup and this request's connection id, for tests.
	 *
	 * @param callable(int):?bool $exists Whether a connection is still on the server, or null when that cannot be read.
	 * @param int|null            $own    This request's connection id.
	 */
	public function use_process_lookup( callable $exists, ?int $own = null ): void {
		$this->lookup     = $exists;
		$this->connection = $own;
	}
	/** This request's database connection id. */
	private function connection(): int {
		if ( null === $this->connection ) {
			$this->connection = (int) $this->wpdb->get_var( 'SELECT CONNECTION_ID()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $this->connection;
	}
	/**
	 * Whether the server still lists a connection. Only this database user's connections are visible without the PROCESS privilege, and this site's requests all use that user.
	 *
	 * @param int $id Connection id.
	 * @return bool|null Null when the list cannot be read.
	 */
	private function connection_exists( int $id ): ?bool {
		$wpdb  = $this->wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== $wpdb->last_error || null === $count ) {
			return null;
		}
		return (int) $count > 0;
	}
	/**
	 * Record a lease just granted and, for a bound job, reload what the new owner works from.
	 *
	 * @param string $attempt Attempt UUID.
	 * @param int    $now     Current time.
	 */
	private function granted_now( string $attempt, int $now ): bool {
		$this->granted[ $attempt ] = Format::add( $now, $this->ttl );
		if ( null !== $this->state_job ) {
			// start() already holds flock. Reload mutable fields before the first CAS,
			// so a request that waited at admission cannot resurrect an older phase.
			// A change after this read makes the first CAS fail instead of being written over.
			// The job and the fence values come from the same row read.
			$read = ( new \StageBridge\Kernel\Storage\WpdbJobStore( $this->wpdb, $this->jobs, '' ) )->find_with_row( $this->job );
			Format::check( '' === $this->wpdb->last_error && null !== $read );
			$fresh        = $read['job'];
			$this->synced = array();
			foreach ( self::FENCED as $column ) {
				$this->synced[ $column ] = null === $read['row'][ $column ] ? null : (string) $read['row'][ $column ];
			}
			Format::check( $fresh->operation_id === $this->state_job->operation_id );
			foreach ( array( 'cursor', 'status', 'phase', 'scope', 'metrics', 'error', 'started_at', 'finished_at' ) as $field ) {
				$this->state_job->$field = $fresh->$field;
			}
		}
		return true;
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
	 * Lease granted here, unexpired by the clock with a margin. No query.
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
	 * Serialize quota admission on the affected registered storage.
	 *
	 * @param string          $storage Storage identity hash.
	 * @param callable():void $work Reservation and one bounded I/O block.
	 * @throws WriterBusy When another writer kept the storage for the whole wait.
	 */
	public function allocate( string $storage, callable $work ): void {
		$this->space->allocate( $storage, $work );
	}

	/** Dedicated job lease domain until orchestration switches to packs. */
	private function key(): string {
		return $this->lease_key;
	}
}
