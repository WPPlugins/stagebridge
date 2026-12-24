<?php
/**
 * Deployment checkpoints.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Recovery state, never cached.

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\CheckpointPacks\CheckpointBinding;
use StageBridge\Storage\CheckpointPacks\CheckpointIndex;
use StageBridge\Storage\CheckpointPacks\CheckpointOwner;
use StageBridge\Storage\CheckpointPacks\CheckpointReader;
use StageBridge\Storage\CheckpointPacks\WriterAttempts;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\RequestGuard;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\Storage\RecoveryCopies;

/**
 * One row of the snapshots table per approved push or pull (section 19.1).
 *
 * The checkpoint itself is the deployment's committed job items with the
 * recovery copies they captured: only the resources the deployment
 * modified, deleted or created, never a full copy. The row records that the
 * checkpoint exists and its maximum expiry when the deployment is
 * approved. Lowering retention can shorten that expiry. An expired checkpoint
 * can no longer be rolled back, and garbage collection removes its row and
 * its copies.
 */
final class Checkpoints {

	public const SNAPSHOT_TYPE = 'checkpoint';

	/** Minimum time to review a rollback, even when retention is shorter. */
	public const MIN_REVIEW_GRACE = 7 * 86400;

	/**
	 * Namespace of checkpoint UUIDs, derived from deployment operation IDs.
	 */
	private const UUID_NAMESPACE = 'f2b8c4e1-5a3d-4f69-a0c7-3e1d9b6f8a24';

	/**
	 * Live database.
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
	 * Jobs table, for rollback reviews that still hold material.
	 *
	 * @var string
	 */
	private $jobs_table;

	/**
	 * Live site's protected storage, which holds the catalog admission lock.
	 *
	 * @var ProtectedStorage|null
	 */
	private $catalog;

	/**
	 * Live schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Job items table, for proving an approved job is untouched.
	 *
	 * @var string
	 */
	private $items_table;

	/**
	 * Job rows for closing expired reviews.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param \wpdb                 $wpdb    Live database.
	 * @param Schema                $schema  Live schema.
	 * @param Clock                 $clock   Clock.
	 * @param ProtectedStorage|null $catalog Live protected storage for catalog admission, the live site's when null.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, Clock $clock, ?ProtectedStorage $catalog = null ) {
		$this->catalog     = $catalog;
		$this->wpdb        = $wpdb;
		$this->table       = $schema->table( 'snapshots' );
		$this->clock       = $clock;
		$this->jobs_table  = $schema->table( 'jobs' );
		$this->items_table = $schema->table( 'job_items' );
		$this->jobs        = WpdbJobStore::for_schema( $wpdb, $schema );
		$this->schema      = $schema;
	}

	/**
	 * Job scope key of the opening receipt.
	 */
	public const RECEIPT = 'checkpoint';

	/**
	 * Value of the storage_ref column that marks a format 2 owner row, which
	 * owns its packs. Older loose format rows leave it empty.
	 */
	public const FORMAT_MARK = 'checkpoint-packs-v2';

	/**
	 * Catalog admission lock name for checkpoint opening, admission and cleanup.
	 */
	public const CATALOG = 'checkpoint-catalogue-v2';

	/**
	 * Durable retention lowering receipts, the evidence for shortened checkpoints.
	 */
	public const POLICY_TYPE = 'checkpoint_policy';

	/**
	 * The immutable opening receipt of a job's checkpoint, saved before the row.
	 *
	 * @param Job                                          $job         Owning job in review.
	 * @param string                                       $purpose     Undo for a deployment, failure_recovery for a rollback.
	 * @param array{pair: int, role: string, site: string} $destination Site whose storage keeps the packs.
	 * @param int                                          $seconds     Current retention.
	 * @return array<string, mixed>
	 */
	public function receipt( Job $job, string $purpose, array $destination, int $seconds ): array {
		$now = (int) $this->clock->now();
		return array(
			'format'          => 2,
			'uuid'            => self::uuid( $job ),
			'operation_id'    => $job->operation_id,
			'job_id'          => $job->id,
			'pair_id'         => $job->pair_id,
			'purpose'         => $purpose,
			'direction'       => $job->direction,
			'destination'     => CheckpointOwner::destination( $destination ),
			'created_at'      => $now,
			'expires_ceiling' => $now + max( 1, $seconds ),
		);
	}

	/**
	 * Create or authenticate the deterministic format 2 checkpoint of a receipt
	 * and read it back. An ignored insert alone is never success: a database
	 * error, a missing row or any mismatch in identity, purpose, direction,
	 * destination or creation time throws, so approval leaves the job in review.
	 * The stored expiry may be shorter than the receipt's ceiling, never later.
	 *
	 * @param array<string, mixed> $receipt Opening receipt.
	 * @throws CheckpointMismatch When the row proves to be another checkpoint. A plain RuntimeException means it cannot be opened now.
	 */
	public function open( array $receipt ): CheckpointOwner {
		$wpdb = $this->wpdb;
		self::proven( 2 === ( $receipt['format'] ?? null ) && is_string( $receipt['uuid'] ?? null ) && is_int( $receipt['job_id'] ?? null ) && is_int( $receipt['pair_id'] ?? null ) && is_int( $receipt['created_at'] ?? null ) && is_int( $receipt['expires_ceiling'] ?? null ) && $receipt['expires_ceiling'] > $receipt['created_at'] );
		// A delayed first insert applies every lowering since the opening, even if retention rose again.
		list( $expected, $evidence ) = $this->lowering( $receipt['created_at'], $receipt['expires_ceiling'] );
		$result                      = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (snapshot_uuid, pair_id, job_id, pack_id, snapshot_type, status, storage_ref, manifest, size_bytes, expires_at, created_at) VALUES (%s, %d, %d, %d, %s, %s, %s, %s, 0, %s, %s)',
				$this->table,
				$receipt['uuid'],
				$receipt['pair_id'],
				$receipt['job_id'],
				$evidence,
				self::SNAPSHOT_TYPE,
				CheckpointOwner::STATUS_OPEN,
				self::FORMAT_MARK,
				(string) wp_json_encode( $receipt ),
				UtcDatetime::format( $expected ),
				UtcDatetime::format( $receipt['created_at'] )
			)
		);
		self::check( false !== $result && '' === $wpdb->last_error );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, self::SNAPSHOT_TYPE, $receipt['uuid'] ), ARRAY_A );
		self::check( '' === $wpdb->last_error && is_array( $row ) );
		// From here on a difference is proof that the row is not this receipt's checkpoint.
		$manifest = json_decode( (string) $row['manifest'], true );
		self::proven( is_array( $manifest ) && self::FORMAT_MARK === $row['storage_ref'] );
		foreach ( array( 'format', 'uuid', 'operation_id', 'job_id', 'pair_id', 'purpose', 'direction', 'destination', 'created_at', 'expires_ceiling' ) as $field ) {
			self::proven( ( $manifest[ $field ] ?? null ) === $receipt[ $field ] );
		}
		try {
			$owner = CheckpointOwner::from_row( $row );
		} catch ( \RuntimeException $e ) {
			throw new CheckpointMismatch( 'The checkpoint of this job does not match its opening receipt.' );
		}
		self::proven( CheckpointOwner::STATUS_DELETING !== $owner->status && $owner->created_at === $receipt['created_at'] && $owner->expires_at <= $receipt['expires_ceiling'] );
		// An earlier expiry is accepted only exactly as the lowering receipts explain it; a later or unexplained one is refused.
		// A shorter row must name a lowering receipt, whether it was shortened in place or inserted late.
		self::proven( $owner->expires_at === $expected && ( $expected === $receipt['expires_ceiling'] || (int) $row['pack_id'] > 0 ) );
		return $owner;
	}

	/**
	 * The checkpoint a job owns, authenticated against its receipt and purpose.
	 * At every execution entry: a missing owner is opened again from the saved
	 * receipt only while no item has been captured or applied. Anything else
	 * blocks execution, so no empty owner is ever invented around existing writes.
	 *
	 * @param Job    $job     Approved sync or rollback job.
	 * @param string $purpose Purpose its job type requires.
	 * @throws \RuntimeException When ownership is missing, mismatched or uncertain.
	 */
	public function reconcile( Job $job, string $purpose ): CheckpointOwner {
		$receipt = $job->scope[ self::RECEIPT ] ?? null;
		self::proven( is_array( $receipt ) && ( $receipt['uuid'] ?? null ) === self::uuid( $job ) && ( $receipt['job_id'] ?? null ) === $job->id && ( $receipt['operation_id'] ?? null ) === $job->operation_id && ( $receipt['pair_id'] ?? null ) === $job->pair_id && ( $receipt['purpose'] ?? null ) === $purpose );
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, self::SNAPSHOT_TYPE, $receipt['uuid'] ) );
		self::check( '' === $wpdb->last_error );
		if ( null === $found ) {
			// A failed query is not proof of absence; found writes are proof of lost ownership.
			$untouched = $this->untouched( $job->id );
			self::check( null !== $untouched );
			self::proven( true === $untouched );
		}
		return $this->open( $receipt );
	}

	/**
	 * Proof from durable items that nothing was captured or applied yet. A
	 * failed query is not proof of absence.
	 *
	 * @param int $job_id Job.
	 */
	private function untouched( int $job_id ): ?bool {
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_id = %d AND (status IN (%s, %s, %s) OR result LIKE %s) LIMIT 1', $this->items_table, $job_id, 'applying', 'committed', 'failed', '%' . $wpdb->esc_like( 'recovery_ref' ) . '%' ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		return null === $found;
	}

	/**
	 * Owner row by UUID.
	 *
	 * @param string $uuid Checkpoint UUID.
	 * @throws \RuntimeException When the row is not a valid format 2 owner.
	 */
	public function owner_by_uuid( string $uuid ): ?CheckpointOwner {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND snapshot_uuid = %s', $this->table, self::SNAPSHOT_TYPE, $uuid ), ARRAY_A );
		self::check( '' === $wpdb->last_error );
		return is_array( $row ) ? CheckpointOwner::from_row( $row ) : null;
	}

	/**
	 * Checkpoint UUID of a job, derived from its operation ID.
	 *
	 * @param Job $job Job.
	 */
	public static function uuid( Job $job ): string {
		return Uuid::derive( self::UUID_NAMESPACE, $job->operation_id );
	}

	/**
	 * Fail closed.
	 *
	 * @param bool $valid Condition.
	 * @throws \RuntimeException When it does not hold.
	 */
	private static function check( bool $valid ): void {
		if ( ! $valid ) {
			throw new \RuntimeException( 'The checkpoint of this job could not be opened or authenticated.' );
		}
	}

	/**
	 * Fail with proof of a mismatch.
	 *
	 * @param bool $valid Condition.
	 * @throws CheckpointMismatch When it does not hold.
	 */
	private static function proven( bool $valid ): void {
		if ( ! $valid ) {
			throw new CheckpointMismatch( 'The checkpoint of this job is missing or does not match it.' );
		}
	}

	/**
	 * The checkpoint of a deployment, normally only while it has not expired.
	 *
	 * @param int  $job_id Deployment job ID.
	 * @param bool $include_expired Only for a rollback already admitted before expiry.
	 * @return array{job_id: int, pair_id: int, created_at: int, expires_at: int}|null
	 */
	public function get( int $job_id, bool $include_expired = false ): ?array {
		$seconds = RecoverySettings::retention();
		$wpdb    = $this->wpdb;
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT id, job_id, pair_id, created_at, manifest, LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) AS expires_at FROM %i WHERE job_id = %d AND snapshot_type = %s AND status = %s AND (%d = 1 OR LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) > %s)', $seconds, $this->table, $job_id, self::SNAPSHOT_TYPE, CheckpointOwner::STATUS_SEALED, (int) $include_expired, $seconds, UtcDatetime::format( (int) $this->clock->now() ) ), ARRAY_A );
		return is_array( $row ) && self::public_undo( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * Planning and review hold the current effective checkpoint expiry and a
	 * window from planning. A saved planning expiry never extends the hold.
	 *
	 * @param array<string, mixed> $scope      Rollback scope.
	 * @param int                  $planned_at Planning time.
	 * @param int                  $seconds    Current checkpoint retention.
	 * @phpstan-impure
	 */
	public function review_holds( array $scope, int $planned_at, int $seconds ): bool {
		$checkpoint = $this->get( (int) ( $scope['deployment'] ?? 0 ), true );
		if ( '' !== $this->wpdb->last_error ) {
			return true;
		}
		$limit = max( $checkpoint['expires_at'] ?? 0, $planned_at + max( $seconds, self::MIN_REVIEW_GRACE ) );
		return (int) $this->clock->now() < $limit;
	}

	/**
	 * Close abandoned rollbacks when cleanup or a busy check needs their state.
	 * Only open planning/review rows need a checkpoint lookup.
	 *
	 * @param Rollback $rollback Shared cancellation path, protected by the job lease.
	 * @param int      $pair_id  Pair ID, or every pair when zero.
	 * @return bool False when an expired review could not safely be closed this run.
	 */
	public function cancel_expired_reviews( Rollback $rollback, int $pair_id = 0 ): bool {
		$closed  = true;
		$seconds = RecoverySettings::retention();
		foreach ( $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, PHP_INT_MAX ) as $job ) {
			if ( $this->review_holds( $job->scope, $job->created_at, $seconds ) ) {
				continue;
			}
			try {
				// Waits for a planning request, which may still be reading the copies clean up removes next.
				$cancelled = $rollback->cancel( $job->id, __( 'Cancelled because its undo expired', 'stagebridge' ), true );
				$closed    = JobStatus::CANCELLED === $cancelled->status && $closed;
			} catch ( \LogicException $e ) {
				// A planning request owns the lease, or approval won the race.
				$closed = false;
			}
		}
		return $closed;
	}

	/**
	 * Whether any rollback in planning or review still holds recovery material.
	 * Read in bounded batches so expired reviews cannot hide an older live one.
	 */
	public function has_held_review(): bool {
		$wpdb    = $this->wpdb;
		$cursor  = 0;
		$seconds = RecoverySettings::retention();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, scope, created_at FROM %i WHERE job_type = %s AND status IN (%s, %s) AND id > %d ORDER BY id LIMIT %d', $this->jobs_table, Rollback::JOB_TYPE, JobStatus::PLANNING, JobStatus::REVIEW, $cursor, 100 ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return true;
			}
			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$scope  = json_decode( (string) $row['scope'], true );
				if ( $this->review_holds( is_array( $scope ) ? $scope : array(), (int) UtcDatetime::parse( (string) $row['created_at'] ), $seconds ) ) {
					return true;
				}
			}
			$count = count( $rows );
		} while ( 100 === $count );
		return false;
	}

	/**
	 * Checkpoints that have not expired, newest first.
	 *
	 * @param int $limit   Most checkpoints.
	 * @param int $pair_id Only this staging site's checkpoints, or 0 for every staging site.
	 * @return list<array{job_id: int, pair_id: int, created_at: int, expires_at: int}>
	 */
	public function all( int $limit = 50, int $pair_id = 0 ): array {
		$seconds = RecoverySettings::retention();
		$wpdb    = $this->wpdb;
		$now     = UtcDatetime::format( (int) $this->clock->now() );
		if ( $pair_id > 0 ) {
			// One staging site's rows, so the limit counts only its own.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, job_id, pair_id, created_at, manifest, LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) AS expires_at FROM %i WHERE snapshot_type = %s AND status = %s AND pair_id = %d AND LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) > %s ORDER BY id DESC LIMIT %d', $seconds, $this->table, self::SNAPSHOT_TYPE, CheckpointOwner::STATUS_SEALED, $pair_id, $seconds, $now, $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, job_id, pair_id, created_at, manifest, LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) AS expires_at FROM %i WHERE snapshot_type = %s AND status = %s AND LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) > %s ORDER BY id DESC LIMIT %d', $seconds, $this->table, self::SNAPSHOT_TYPE, CheckpointOwner::STATUS_SEALED, $seconds, $now, $limit ), ARRAY_A );
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( self::public_undo( (array) $row ) ) {
				$out[] = self::decode( (array) $row );
			}
		}
		return $out;
	}

	/**
	 * Atomically shorten checkpoint and copy expiry caps without loading individual checkpoints.
	 *
	 * @param int $seconds New retention in seconds.
	 */
	public function shorten_retention( int $seconds ): bool {
		$wpdb = $this->wpdb;
		// The lowering receipt is saved first and kept: it is the evidence for every row it shortens.
		$saved   = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (snapshot_uuid, snapshot_type, status, size_bytes, created_at) VALUES (%s, %s, %s, %d, %s)', $this->table, Uuid::v4(), self::POLICY_TYPE, 'lowered', max( 1, $seconds ), UtcDatetime::format( (int) $this->clock->now() ) ) );
		$receipt = (int) $wpdb->insert_id;
		if ( 1 !== $saved || $receipt < 1 ) {
			return false;
		}
		// One statement: each checkpoint row it shortens records the receipt; pack_id is unused on owner rows.
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET pack_id = IF(snapshot_type = %s AND expires_at > DATE_ADD(created_at, INTERVAL %d SECOND), %d, pack_id), expires_at = LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) WHERE snapshot_type IN (%s, %s) AND expires_at IS NOT NULL', $this->table, self::SNAPSHOT_TYPE, $seconds, $receipt, $seconds, self::SNAPSHOT_TYPE, RecoveryCopies::SNAPSHOT_TYPE ) );
	}

	/**
	 * The only expiry a checkpoint opened at a time with an expiry ceiling may
	 * have: the ceiling, shortened by every lowering receipt saved since its
	 * opening. Raising retention never lengthens it.
	 *
	 * @param int $created Opening time.
	 * @param int $ceiling Expiry ceiling from the opening receipt.
	 * @throws \RuntimeException When the receipts cannot be read.
	 */
	public function expected_expiry( int $created, int $ceiling ): int {
		return $this->lowering( $created, $ceiling )[0];
	}

	/**
	 * Expected expiry and the lowering receipt that sets it, zero when the ceiling stands.
	 *
	 * @param int $created Opening time.
	 * @param int $ceiling Expiry ceiling.
	 * @return array{0: int, 1: int}
	 * @throws \RuntimeException When the receipts cannot be read.
	 */
	private function lowering( int $created, int $ceiling ): array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, size_bytes FROM %i WHERE snapshot_type = %s AND created_at >= %s ORDER BY size_bytes, id LIMIT 1', $this->table, self::POLICY_TYPE, UtcDatetime::format( $created ) ), ARRAY_A );
		self::check( '' === $wpdb->last_error );
		if ( ! is_array( $row ) || $created + (int) $row['size_bytes'] >= $ceiling ) {
			return array( $ceiling, 0 );
		}
		return array( $created + (int) $row['size_bytes'], (int) $row['id'] );
	}

	/**
	 * Owner cleanup of expired format 2 checkpoints, in bounded batches.
	 *
	 * An owner is marked deleting only when its own job is no longer open and
	 * no admitted rollback holds it. The deleting row is the durable receipt:
	 * under the owner's writer guard every pack is unlinked whole and its
	 * absence verified before that pack's rows go, and the owner row goes last.
	 * An unreachable destination, a busy guard or a failed unlink or query
	 * keeps the deleting row and the remaining records for a later run.
	 *
	 * @param CheckpointReader $reader Reader routed to registered destinations.
	 * @param int              $limit  Owners per run.
	 * @return array{removed: int, deferred: int}
	 */
	public function cleanup( CheckpointReader $reader, int $limit = 20 ): array {
		$wpdb   = $this->wpdb;
		$result = array(
			'removed'  => 0,
			'deferred' => 0,
		);
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE snapshot_type = %s AND storage_ref = %s AND (status = %s OR LEAST(expires_at, DATE_ADD(created_at, INTERVAL %d SECOND)) <= %s) ORDER BY id LIMIT %d', $this->table, self::SNAPSHOT_TYPE, self::FORMAT_MARK, CheckpointOwner::STATUS_DELETING, RecoverySettings::load()->checkpoint_seconds(), UtcDatetime::format( (int) $this->clock->now() ), $limit ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			++$result['deferred'];
			return $result;
		}
		foreach ( $rows as $row ) {
			try {
				$owner = CheckpointOwner::from_row( (array) $row );
				if ( CheckpointOwner::STATUS_DELETING !== $owner->status ) {
					// Serialized with approval and rollback admission: no reader can be admitted between the hold check and the deleting mark.
					$marked = $this->admitted(
						function () use ( $owner, $reader ): ?bool {
							$held = $this->held( $owner, $reader );
							if ( null === $held ) {
								// Its destination cannot be checked now: report deferred, mark nothing.
								return false;
							}
							if ( $held ) {
								return null;
							}
							$wpdb = $this->wpdb;
							return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND id = %d AND status = %s', $this->table, CheckpointOwner::STATUS_DELETING, self::SNAPSHOT_TYPE, $owner->id, $owner->status ) );
						}
					);
					if ( null === $marked ) {
						continue;
					}
					if ( true !== $marked ) {
						++$result['deferred'];
						continue;
					}
					$owner->status = CheckpointOwner::STATUS_DELETING;
				}
				$this->remove_owner( $owner, $reader );
				++$result['removed'];
			} catch ( \RuntimeException $e ) {
				++$result['deferred'];
			}
		}
		return $result;
	}

	/**
	 * Whether an owner is still needed: its own job is open (its writer holds
	 * every capture, with or without a live lease), or a rollback admitted from
	 * it is approved or still within its review hold. Any query failure holds.
	 *
	 * @param CheckpointOwner  $owner  Owner.
	 * @param CheckpointReader $reader Reader of its destination.
	 * @return bool|null Null when its destination cannot be checked now.
	 */
	private function held( CheckpointOwner $owner, CheckpointReader $reader ): ?bool {
		$job = $this->jobs->find( $owner->job_id );
		if ( '' !== $this->wpdb->last_error || ( null !== $job && in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW, JobStatus::READY, JobStatus::RUNNING ), true ) ) ) {
			return true;
		}
		$journal = $this->journal_pending( $owner, $reader );
		if ( false !== $journal ) {
			return $journal;
		}
		return $this->held_by_rollback( $owner );
	}

	/**
	 * Whether a rollback admitted from this deployment checkpoint holds the
	 * whole owner: approved and unfinished, or planning or review before its
	 * hold deadline. Holds apply to the owner row, never to selected copies.
	 * A query failure holds.
	 *
	 * @param CheckpointOwner $owner Owner.
	 * @phpstan-impure
	 */
	public function held_by_rollback( CheckpointOwner $owner ): bool {
		if ( CheckpointOwner::PURPOSE_UNDO !== $owner->purpose ) {
			return false;
		}
		$seconds = RecoverySettings::retention();
		foreach ( $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW, JobStatus::READY, JobStatus::RUNNING ), $owner->pair_id, PHP_INT_MAX ) as $rollback ) {
			if ( (int) ( $rollback->scope['deployment'] ?? 0 ) !== $owner->job_id ) {
				continue;
			}
			if ( in_array( $rollback->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) || $this->review_holds( $rollback->scope, $rollback->created_at, $seconds ) ) {
				return true;
			}
		}
		return '' !== $this->wpdb->last_error;
	}

	/**
	 * Whether the owning job's package journal on the destination is still
	 * unfinished. Its switch recovery may still need the captures. An
	 * unreadable journal holds; null when the destination cannot be reached.
	 *
	 * @param CheckpointOwner  $owner  Owner.
	 * @param CheckpointReader $reader Reader.
	 */
	private function journal_pending( CheckpointOwner $owner, CheckpointReader $reader ): ?bool {
		try {
			$storage = $reader->storage( $owner );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		try {
			$journal = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'switch:' . $owner->operation_id, 'json' ) );
			if ( null === $storage->size( $journal ) ) {
				return false;
			}
			$receipt = $storage->read_json( $journal );
			// Real journals hold switching, rollback, switched or rolled_back; only the first two are unfinished.
			return ! is_array( $receipt ) || ! \StageBridge\Files\PackageJournal::valid_state( $receipt ) || in_array( $receipt['phase'], array( 'switching', 'rollback' ), true );
		} catch ( \RuntimeException $e ) {
			return true;
		}
	}

	/**
	 * Run under checkpoint catalog admission on live storage, the lock approval takes.
	 *
	 * @template T
	 * @param callable():T $work Short admission interval.
	 * @return T|false False when another request holds admission.
	 */
	public function admitted( callable $work ) {
		if ( null === $this->catalog && ! function_exists( 'wp_get_upload_dir' ) ) {
			// Only kernel unit fixtures run without WordPress; there is no other request to exclude.
			return $work();
		}
		$catalog = new PackIO( $this->catalog ?? \StageBridge\Files\FileSite::for_current_site( true )->storage() );
		try {
			$handle = $catalog->lock( self::CATALOG );
		} catch ( \StageBridge\Storage\Packs\WriterBusy $e ) {
			return false;
		}
		try {
			return $work();
		} finally {
			$catalog->unlock( $handle );
		}
	}

	/**
	 * Remove a deleting owner's packs whole, then its rows, then the owner.
	 *
	 * @param CheckpointOwner  $owner  Deleting owner.
	 * @param CheckpointReader $reader Reader.
	 * @throws \RuntimeException When any step cannot be completed now.
	 */
	private function remove_owner( CheckpointOwner $owner, CheckpointReader $reader ): void {
		$wpdb  = $this->wpdb;
		$io    = new PackIO( $reader->storage( $owner ) );
		$guard = new RequestGuard( $io, new WriterAttempts( $wpdb, $this->schema, $owner, $this->clock ), $owner->operation_id );
		$guard->start();
		try {
			do {
				$packs = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND owner_id = %d ORDER BY id LIMIT %d', $this->table, CheckpointIndex::PACK_TYPE, $owner->id, 50 ), ARRAY_A );
				self::check( is_array( $packs ) && '' === $wpdb->last_error );
				foreach ( $packs as $row ) {
					$pack = $reader->pack( $owner, (int) $row['id'] );
					foreach ( array( false, true ) as $sealed ) {
						$io->unlink( $pack, $sealed, $guard );
						self::check( null === $io->size( $pack, $sealed ) );
					}
					self::check( false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE owner_id = %d AND pack_id = %d AND snapshot_type IN (%s, %s, %s)', $this->table, $owner->id, (int) $row['id'], RecoveryCopies::SNAPSHOT_TYPE, CheckpointBinding::FILE_TYPE, CheckpointIndex::PENDING_TYPE ) ) );
					self::check( false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND id = %d AND owner_id = %d', $this->table, CheckpointIndex::PACK_TYPE, (int) $row['id'], $owner->id ) ) );
				}
			} while ( array() !== $packs );
			$guard->check();
			self::check( false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE owner_id = %d AND snapshot_type IN (%s, %s, %s, %s)', $this->table, $owner->id, RecoveryCopies::SNAPSHOT_TYPE, CheckpointBinding::FILE_TYPE, CheckpointIndex::PENDING_TYPE, WriterAttempts::SNAPSHOT_TYPE ) ) );
			self::check( false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND id = %d AND status = %s', $this->table, self::SNAPSHOT_TYPE, $owner->id, CheckpointOwner::STATUS_DELETING ) ) );
		} finally {
			$guard->close();
		}
	}

	/**
	 * Only sealed format 2 deployment checkpoints with purpose undo are public.
	 * A private rollback checkpoint and the older loose format never are.
	 *
	 * @param array<string, mixed> $row Row with its manifest.
	 */
	private static function public_undo( array $row ): bool {
		$manifest = json_decode( (string) ( $row['manifest'] ?? '' ), true );
		return is_array( $manifest ) && 2 === ( $manifest['format'] ?? null ) && CheckpointOwner::PURPOSE_UNDO === ( $manifest['purpose'] ?? null ) && ( $manifest['job_id'] ?? null ) === (int) $row['job_id'];
	}

	/**
	 * A row as values.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array{job_id: int, pair_id: int, created_at: int, expires_at: int}
	 */
	private static function decode( array $row ): array {
		return array(
			'job_id'     => (int) $row['job_id'],
			'pair_id'    => (int) $row['pair_id'],
			'created_at' => (int) UtcDatetime::parse( (string) $row['created_at'] ),
			'expires_at' => (int) UtcDatetime::parse( (string) $row['expires_at'] ),
		);
	}
}
