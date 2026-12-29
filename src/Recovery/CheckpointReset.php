<?php
/**
 * One time reset of the unreleased loose checkpoint format.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reset state, never cached.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Native directory streams avoid an unbounded name array.

use StageBridge\Database\Schema;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\RequestBudget;
use StageBridge\Files\UnsafePath;
use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\CheckpointPacks\CheckpointIndex;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\Storage\RecoveryCopies;

/**
 * Removes undo material of the old loose checkpoint format once, without
 * reading it as an undo source. Never a migration.
 *
 * The gate is the checkpoint key of the shared nonautoloaded format option,
 * holding only the family version and reset progress. Nothing here runs from
 * boot, WP-Cron or visitor requests: the first administrator recovery request
 * registers the reset job, and the browser steps it. Each phase is bounded and
 * idempotent and saves its progress before the next request:
 *
 * 1. drain: approved deployments and rollbacks without an opening receipt were
 *    approved by old code. Once their last save is older than the drain window
 *    (twice the longer of the PHP time limit and five minutes), a switching or
 *    rollback package journal is finished under its own lock, and each job is
 *    ended under its lease with a conditional save, rechecking its last save
 *    first: FAILED when items prove nothing began, otherwise PARTIAL, with its
 *    remaining items failed and never replayed. A failed save keeps the cursor
 *    and retries. Planning and review jobs created before the reset are
 *    cancelled through their own cancellation paths. Finish drains again if
 *    any such job appeared later;
 * 2. cleanup: only after an ended job's final save, which also flagged it,
 *    its leftover package preparation goes through the ordinary cleanup, so
 *    that cleanup never saves a job the reset has not ended. This pass picks
 *    up a flagged job whose request died before its cleanup;
 * 3. mark: legacy checkpoint and copy rows become unavailable in bounded updates;
 * 4. inventory: each registered destination's undo area, read again from the
 *    registered pairs every pass, is streamed by ordinal, saving eligible names
 *    and preservation reasons as work items. A changed folder restarts its
 *    pass; an unreachable destination is retried from that destination;
 * 5. delete: each eligible name is rechecked, given a receipt, unlinked and
 *    verified absent. A death after the unlink replays its receipt safely;
 * 6. rows: unavailable legacy rows are deleted after every unlink, except a
 *    copy row whose file was preserved, which stays as its ownership receipt;
 * 7. finish: the work items go, the gate switches and a notice stays.
 *
 * New packs are protected by their registered names and by a valid pack
 * header. Unknown files, symlinks and unreadable names are reported and kept.
 */
final class CheckpointReset {

	/** Nonautoloaded format gate shared with the restore family, removed on uninstall. */
	public const OPTION = 'stagebridge_recovery_storage_format';

	/** Gate key of this family. */
	public const KEY = 'checkpoint';

	/** Job type of the registered reset. */
	public const JOB_TYPE = 'checkpoint_reset';

	/** Checkpoint family format written by this version. */
	public const FORMAT = 2;

	/** Persistent notice so older History jobs explain why their Undo is unavailable. */
	public const NOTICE = 'stagebridge_checkpoint_reset_notice';

	/** Per copy retention caps of the old format, deleted when the reset begins. */
	public const LEGACY_CAPS = 'stagebridge_checkpoint_retention_caps';


	/** Work item types. */
	public const ITEM_DELETE = 'cp_reset_delete';
	public const ITEM_KEPT   = 'cp_reset_kept';

	/** Rows or names handled before a durable save. */
	private const BATCH = 250;

	/** Failed tries of one unit before the reset stops with a report. */
	private const ATTEMPTS = 3;

	/** Names listed in the finished notice. */
	private const NAMED = 10;

	/** Largest old sidecar read. */
	private const SIDECAR_BYTES = 65536;

	/** Restarts of one destination's pass before the reset waits. */
	private const RESTARTS = 20;

	/** Names that may be added before the cursor and still be recognized as additions. */
	private const SHIFT = 8;

	/** Namespace of reset operation and item IDs. */
	private const NAMESPACE_UUID = '6d2e8b71-4c39-4f0a-b5d1-9a7e3c2f8b04';

	/**
	 * Coordinator database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Tables.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Deployments, for registered destinations.
	 *
	 * @var DeploymentService
	 */
	private $deployments;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Jobs.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Pack names registered in the current inventory batch.
	 *
	 * @var array<string, bool>
	 */
	private $packs = array();

	/**
	 * Legacy copy names referenced in the current inventory batch.
	 *
	 * @var array<string, bool>
	 */
	private $copies = array();

	/**
	 * Constructor.
	 *
	 * @param \wpdb             $wpdb        Coordinator.
	 * @param Schema            $schema      Tables.
	 * @param DeploymentService $deployments Deployments.
	 * @param Clock             $clock       Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, DeploymentService $deployments, Clock $clock ) {
		$this->wpdb        = $wpdb;
		$this->schema      = $schema;
		$this->deployments = $deployments;
		$this->clock       = $clock;
		$this->jobs        = WpdbJobStore::for_schema( $wpdb, $schema, $clock );
		$this->leases      = new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, $schema ), $clock );
	}

	/**
	 * Gate state of this family.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$gate  = get_option( self::OPTION, array() );
		$state = is_array( $gate ) ? ( $gate[ self::KEY ] ?? array() ) : array();
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether this family's loose format is gone.
	 *
	 * @phpstan-impure It reads the gate each time.
	 */
	public static function ready(): bool {
		$state = self::state();
		return self::FORMAT === ( $state['format'] ?? null ) && 'done' === ( $state['status'] ?? null );
	}

	/** A fresh install has no loose checkpoints. An upgrade keeps the gate pending for its reset. */
	public static function install_fresh(): void {
		self::save_state( array( 'status' => 'done' ) );
	}

	/**
	 * Record when the schema upgrade ran on a site whose checkpoint family is
	 * still pending. Only jobs created before it were planned by the old code.
	 *
	 * @param int $now Upgrade time.
	 */
	public static function mark_upgrade( int $now ): void {
		if ( null === StorageReset::sure_gate() ) {
			return;
		}
		$state = self::state();
		if ( ! self::ready() && ! isset( $state['upgraded_at'] ) ) {
			self::save_state( array( 'upgraded_at' => $now ) + ( isset( $state['status'] ) ? array() : array( 'status' => 'pending' ) ) );
		}
	}

	/**
	 * Register the reset job when the gate is pending. Only an administrator's
	 * recovery request calls this.
	 */
	public function ensure(): ?Job {
		if ( self::ready() || null === StorageReset::sure_gate() || self::ready() ) {
			return null;
		}
		$operation = Uuid::derive( self::NAMESPACE_UUID, 'checkpoint-reset-v2' );
		$job       = $this->jobs->find_by_operation( $operation );
		if ( null !== $job && JobStatus::COMPLETED === $job->status ) {
			// A finished reset is never shown or run again. The gate can say otherwise only through a
			// lost update of the option shared with the restore family, so switch it back here.
			self::save_state(
				array(
					'status' => 'done',
					'job'    => $job->id,
				)
			);
			return null;
		}
		if ( null === $job ) {
			$job             = new Job( $operation, 0, '', (int) $this->clock->now() );
			$job->job_type   = self::JOB_TYPE;
			$job->status     = JobStatus::RUNNING;
			$job->phase      = 'drain';
			$job->started_at = (int) $this->clock->now();
			$job->cursor     = array( 'drain' => 0 );
			try {
				$job = $this->jobs->create( $job );
			} catch ( \RuntimeException $e ) {
				// Two first requests raced: the unique operation ID lets exactly one create it.
				$job = $this->jobs->find_by_operation( $operation );
				self::check( null !== $job );
				return $job;
			}
			// The old format's per copy caps are never read again.
			delete_option( self::LEGACY_CAPS );
			self::save_state(
				array(
					'status' => 'running',
					'job'    => $job->id,
				)
			);
		}
		return $job;
	}

	/**
	 * Seconds since a legacy job's last save before its old workers count as
	 * drained: twice the longer of the PHP time limit and five minutes.
	 */
	public static function drain_seconds(): int {
		$limit = (int) ini_get( 'max_execution_time' );
		return 2 * max( $limit, 300 );
	}

	/**
	 * The finished reset's report, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function notice(): ?array {
		$notice = get_option( self::NOTICE, null );
		return is_array( $notice ) && isset( $notice['hash'] ) ? $notice : null;
	}

	/**
	 * Hide the finished report, only for the job and exact report shown.
	 *
	 * @param int    $job_id Reset job.
	 * @param string $hash   Hash of the shown report.
	 */
	public static function dismiss( int $job_id, string $hash ): bool {
		$notice = self::notice();
		if ( null === $notice || (int) $notice['job'] !== $job_id || ! hash_equals( (string) $notice['hash'], $hash ) ) {
			return false;
		}
		$notice['dismissed'] = true;
		update_option( self::NOTICE, $notice, false );
		return true;
	}

	/**
	 * Whether an approved job was approved by the old format and must wait for the reset.
	 *
	 * An Undo of a folder snapshot keeps no checkpoint, so it never carries a receipt and is never legacy.
	 *
	 * @param Job $job Sync or rollback job.
	 */
	public static function legacy( Job $job ): bool {
		return in_array( $job->job_type, array( DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, Rollback::JOB_TYPE ), true )
			&& in_array( $job->status, array( JobStatus::READY, JobStatus::RUNNING ), true )
			&& empty( $job->scope['folder'] )
			&& ! is_array( $job->scope[ Checkpoints::RECEIPT ] ?? null );
	}

	/** Message for a refused legacy request. */
	public static function waiting_message(): string {
		return __( 'This push, pull or undo was approved before the undo storage changed. It waits for the one time storage reset in History, which ends it safely. It is never replayed.', 'stagebridge' );
	}

	/**
	 * One request of the reset.
	 *
	 * @param Job $job Reset job.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	public function step( Job $job ): array {
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		$processed = 0;
		try {
			$job = $this->jobs->find( $job->id ) ?? $job;
			if ( JobStatus::RUNNING !== $job->status ) {
				return array(
					'job'       => $job,
					'processed' => 0,
					'busy'      => false,
				);
			}
			$budget = RequestBudget::files( $this->clock );
			$waits  = false;
			while ( JobStatus::RUNNING === $job->status && ! $waits && ( 0 === $processed || ! $budget->exhausted() ) ) {
				$before = wp_json_encode( array( $job->phase, $job->cursor ) );
				try {
					$waits = $this->unit( $job, $budget );
					$this->unit_worked( $job );
				} catch ( \Throwable $error ) {
					// Counted where the unit started, not where it stopped, so retries add up.
					$this->failed_unit( $job, $error, hash( 'sha256', (string) $before ) );
					$waits = true;
				}
				$this->save( $job );
				++$processed;
				if ( wp_json_encode( array( $job->phase, $job->cursor ) ) === $before && JobStatus::RUNNING === $job->status && ! $waits ) {
					break;
				}
			}
			return array(
				'job'       => $job,
				'processed' => $processed,
				'busy'      => $waits,
			);
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Record a failed unit with an attempt count for its phase and cursor. After
	 * a few tries the reset stops with a visible report; it is started again only
	 * when an administrator asks for a retry.
	 *
	 * @param Job        $job   Reset job.
	 * @param \Throwable $error Failure.
	 * @param string     $where Hash of the phase and cursor the unit started from.
	 */
	private function failed_unit( Job $job, \Throwable $error, string $where ): void {
		$tries = ( $job->metrics['attempt_at'] ?? '' ) === $where ? (int) ( $job->metrics['attempts'] ?? 0 ) + 1 : 1;
		// Shown to administrators: server paths and database values are removed.
		$shown = \StageBridge\Kernel\Jobs\FailureDetails::clean( $error->getMessage() );

		$job->metrics['attempt_at'] = $where;
		$job->metrics['attempts']   = $tries;
		$job->metrics['error']      = '' === $shown ? __( 'The error details could not be shown safely.', 'stagebridge' ) : $shown;
		$job->metrics['waiting']    = self::retrying();
		if ( $tries >= self::ATTEMPTS ) {
			$job->status      = JobStatus::FAILED;
			$job->finished_at = (int) $this->clock->now();
			$job->error       = __( 'The one time undo storage reset stopped after repeated errors. Fix the cause, then retry it in History.', 'stagebridge' );
			unset( $job->metrics['waiting'] );
			self::save_state(
				array(
					'status' => 'failed',
					'job'    => $job->id,
				)
			);
		}
	}

	/**
	 * The message shown while a failed unit waits for its next try.
	 */
	private static function retrying(): string {
		return __( 'The undo storage reset hit an error and will try again.', 'stagebridge' );
	}

	/**
	 * A unit worked: its earlier error and try count no longer apply.
	 *
	 * @param Job $job Reset job.
	 */
	private function unit_worked( Job $job ): void {
		if ( self::retrying() === ( $job->metrics['waiting'] ?? '' ) ) {
			unset( $job->metrics['waiting'] );
		}
		unset( $job->metrics['error'], $job->metrics['attempts'], $job->metrics['attempt_at'] );
	}

	/**
	 * Start a stopped reset again, only because an administrator asked. Its saved
	 * phase and cursor are kept; only the attempt count starts again.
	 *
	 * @throws \LogicException When another request holds or changed the reset.
	 */
	public function retry(): ?Job {
		$job = $this->ensure();
		if ( null === $job || JobStatus::FAILED !== $job->status ) {
			return $job;
		}
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			throw new \LogicException( 'Another request holds the storage reset.' );
		}
		try {
			$job = $this->jobs->find( $job->id );
			if ( null === $job || JobStatus::FAILED !== $job->status ) {
				return $job;
			}
			$job->status      = JobStatus::RUNNING;
			$job->finished_at = null;
			$job->error       = '';
			unset( $job->cursor['retry_at'], $job->metrics['unlink_retry_at'], $job->metrics['attempts'], $job->metrics['attempt_at'], $job->metrics['error'], $job->metrics['waiting'] );
			if ( ! $this->jobs->save_if_status( $job, JobStatus::FAILED ) ) {
				throw new \LogicException( 'The storage reset changed while it was retried.' );
			}
			self::save_state(
				array(
					'status' => 'running',
					'job'    => $job->id,
				)
			);
			return $job;
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * One bounded unit of the current phase.
	 *
	 * @param Job        $job    Reset job.
	 * @param WorkBudget $budget Budget.
	 * @return bool Whether the reset waits for something outside it.
	 */
	private function unit( Job $job, WorkBudget $budget ): bool {
		switch ( $job->phase ) {
			case 'drain':
				return $this->drain( $job );
			case 'cleanup':
				$this->cleanups( $job );
				return false;
			case 'mark':
				$this->mark( $job );
				return false;
			case 'inventory':
				return $this->inventory( $job, $budget );
			case 'delete':
				return $this->delete( $job, $budget );
			case 'rows':
				$this->rows( $job );
				return false;
			case 'finish':
				return $this->finish( $job );
		}
		$job->phase = 'drain';
		return false;
	}

	/**
	 * Terminalize approved legacy jobs, in bounded batches by ID.
	 *
	 * @param Job $job Reset job.
	 */
	private function drain( Job $job ): bool {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE job_type IN (%s, %s, %s) AND status IN (%s, %s, %s, %s) AND id > %d ORDER BY id LIMIT %d', $this->schema->table( 'jobs' ), DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, Rollback::JOB_TYPE, JobStatus::PLANNING, JobStatus::REVIEW, JobStatus::READY, JobStatus::RUNNING, (int) ( $job->cursor['drain'] ?? 0 ), 50 ), ARRAY_A );
		self::check( is_array( $rows ) && '' === $wpdb->last_error );
		foreach ( $rows as $row ) {
			$legacy = $this->jobs->find( (int) $row['id'] );
			$wait   = '';
			if ( null !== $legacy && self::legacy( $legacy ) ) {
				$wait = $this->terminalize( $job, $legacy );
			} elseif ( null !== $legacy && $this->stale_check( $job, $legacy ) ) {
				$wait = $this->cancel( $legacy );
			}
			if ( '' !== $wait ) {
				// The cursor stays on this job: the next request retries it.
				$job->metrics['waiting'] = $wait;
				return true;
			}
			$job->cursor['drain'] = (int) $row['id'];
		}
		unset( $job->metrics['waiting'] );
		if ( count( $rows ) < 50 ) {
			$job->phase  = 'cleanup';
			$job->cursor = array();
		}
		return false;
	}

	/**
	 * A planning or review job created before the reset began, by the old code.
	 *
	 * @param Job $reset Reset job.
	 * @param Job $other Job.
	 */
	private function stale_check( Job $reset, Job $other ): bool {
		$state    = self::state();
		$boundary = is_int( $state['upgraded_at'] ?? null ) ? min( $state['upgraded_at'], $reset->created_at ) : $reset->created_at;
		return in_array( $other->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true ) && $other->created_at < $boundary;
	}

	/**
	 * Cancel an old planning or review job through its existing cancellation path.
	 *
	 * @param Job $other Job in planning or review.
	 * @return string Empty when cancelled or no longer open, otherwise why it waits.
	 */
	private function cancel( Job $other ): string {
		try {
			if ( Rollback::JOB_TYPE === $other->job_type ) {
				$copies = new RecoveryCopies( $this->wpdb, $this->schema, \StageBridge\Files\FileSite::for_current_site( true )->storage(), $this->clock );
				( new Rollback( $this->jobs, $this->leases, $copies, $this->clock ) )->cancel( $other->id, __( 'Cancelled by the one time undo storage reset.', 'stagebridge' ) );
			} else {
				$this->deployments->cancel( $other->id );
			}
			return '';
		} catch ( \StageBridge\Staging\StagingFailure $e ) {
			// The job is cancelled; only its package cleanup could not reach staging. Ordinary cleanup retries it.
			$fresh = $this->jobs->find( $other->id );
			return null !== $fresh && JobStatus::CANCELLED === $fresh->status ? '' : __( 'The staging site of an older push, pull or undo cannot be reached right now. The storage reset continues when it can.', 'stagebridge' );
		} catch ( \LogicException $e ) {
			// A planner holds the lease, or approval won: an approved job is ended on the next pass.
			return __( 'Waiting for requests of an older push, pull or undo to stop before the storage reset continues.', 'stagebridge' );
		} catch ( \StageBridge\Deploy\Refusal $e ) {
			$fresh = $this->jobs->find( $other->id );
			return null !== $fresh && in_array( $fresh->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true ) ? __( 'Waiting for requests of an older push, pull or undo to stop before the storage reset continues.', 'stagebridge' ) : '';
		}
	}

	/**
	 * End one legacy job with conditional saves, or say why it must wait.
	 *
	 * @param Job $reset  Reset job.
	 * @param Job $legacy Approved legacy job.
	 * @return string Empty when ended, otherwise the reason it waits.
	 */
	private function terminalize( Job $reset, Job $legacy ): string {
		$waiting = __( 'Waiting for requests of an older push, pull or undo to stop before the storage reset continues.', 'stagebridge' );
		$updated = $this->updated_at( $legacy->id );
		$decided = array_key_exists( 'reset_touched', $legacy->metrics );
		// A saved decision is the reset's own last save, not an old worker's.
		if ( ! $decided && null !== $updated && $updated > (int) $this->clock->now() - self::drain_seconds() ) {
			// Its old PHP workers may still be running; they know nothing of the new guard.
			return $waiting;
		}
		try {
			$journal = $this->finish_journal( $legacy );
		} catch ( \StageBridge\Staging\StagingFailure $e ) {
			return __( 'The staging site of an older push, pull or undo cannot be reached right now. The storage reset continues when it can.', 'stagebridge' );
		} catch ( \RuntimeException $e ) {
			return __( 'A plugin or theme switch of an older push, pull or undo needs attention before the storage reset can continue. Open History to see it.', 'stagebridge' );
		}
		if ( '' !== $journal ) {
			return $journal;
		}
		$lease = 'job:' . $legacy->id;
		$owner = Uuid::v4();
		$ended = 0;
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $legacy->id ) ) {
			return $waiting;
		}
		try {
			$legacy = $this->jobs->find( $legacy->id );
			if ( null === $legacy || ! self::legacy( $legacy ) ) {
				return '';
			}
			if ( $this->updated_at( $legacy->id ) !== $updated ) {
				// Something saved it since the drain check: wait another window.
				return $waiting;
			}
			$observed = $legacy->status;
			if ( ! array_key_exists( 'reset_touched', $legacy->metrics ) ) {
				// Decided once and saved before any item is failed, so a retry after a death keeps it.
				$legacy->metrics['reset_touched'] = $this->touched( $legacy->id );
				if ( ! $this->jobs->save_if_status( $legacy, $observed ) ) {
					return $waiting;
				}
			}
			$touched = (bool) $legacy->metrics['reset_touched'];
			$this->fail_runnable( $legacy->id );
			$legacy->status      = $touched ? JobStatus::PARTIAL : JobStatus::FAILED;
			$legacy->phase       = 'done';
			$legacy->finished_at = (int) $this->clock->now();
			$legacy->error       = __( 'Ended by the one time undo storage reset. Its undo is unavailable.', 'stagebridge' );

			$legacy->metrics['storage_reset'] = $observed;
			$legacy->metrics['reset_cleanup'] = true;
			if ( ! $this->jobs->save_if_status( $legacy, $observed ) ) {
				// Another request changed it: keep the cursor and look again.
				return $waiting;
			}
			$reset->metrics['ended'] = (int) ( $reset->metrics['ended'] ?? 0 ) + 1;
			$ended                   = $legacy->id;
		} finally {
			$this->leases->release( $lease, $owner );
		}
		// Only now, ended and saved, and with the job lease free for the ordinary cleanup's own lock.
		$this->clean_ended( $ended );
		return '';
	}

	/**
	 * Last save time of a job.
	 *
	 * @param int $id Job ID.
	 */
	private function updated_at( int $id ): ?int {
		$wpdb    = $this->wpdb;
		$updated = $wpdb->get_var( $wpdb->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $this->schema->table( 'jobs' ), $id ) );
		self::check( '' === $wpdb->last_error );
		return null === $updated ? null : (int) UtcDatetime::parse( (string) $updated );
	}

	/**
	 * Whether durable items show applied work. Items the reset itself failed are not applied.
	 *
	 * @param int $id Legacy job.
	 */
	private function touched( int $id ): bool {
		$wpdb = $this->wpdb;
		// Only an item the reset itself failed while pending is not applied work; an uncertain one, or one without a code, is.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_id = %d AND (status IN (%s, %s) OR (status = %s AND COALESCE(error_message, %s) <> %s) OR result LIKE %s) LIMIT 1', $this->schema->table( 'job_items' ), $id, ItemStatus::COMMITTED, ItemStatus::APPLYING, ItemStatus::FAILED, '', 'storage_reset', '%' . $wpdb->esc_like( 'recovery_ref' ) . '%' ) );
		self::check( '' === $wpdb->last_error );
		return null !== $found;
	}

	/**
	 * Fail every runnable item in batches of at most 250, never replaying them.
	 * An item that was applying has an uncertain outcome: its resource and baseline stay as they are.
	 *
	 * @param int $id Legacy job.
	 */
	private function fail_runnable( int $id ): void {
		$wpdb = $this->wpdb;
		do {
			$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET error_message = IF(status = %s, %s, %s), status = %s, updated_at = %s WHERE job_id = %d AND status IN (%s, %s) LIMIT %d', $this->schema->table( 'job_items' ), ItemStatus::APPLYING, 'storage_reset_uncertain', 'storage_reset', ItemStatus::FAILED, UtcDatetime::format( (int) $this->clock->now() ), $id, ItemStatus::PENDING, ItemStatus::APPLYING, self::BATCH ) );
			self::check( false !== $changed );
		} while ( self::BATCH === (int) $changed );
	}

	/**
	 * Finish a legacy job's package journal under its own lock. switched and
	 * rolled_back are finished; switching or rollback is recovered here.
	 *
	 * @param Job $legacy Legacy job.
	 * @return string Empty when no journal needs work, otherwise why it waits.
	 * @throws \RuntimeException When the journal cannot be recovered.
	 */
	private function finish_journal( Job $legacy ): string {
		$site = $this->site_of( $legacy );
		if ( null === $site ) {
			// The staging site is gone: no journal of it can be recovered here.
			return '';
		}
		$storage = $site->storage();
		$journal = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'switch:' . $legacy->operation_id, 'json' ) );
		if ( null === $storage->size( $journal ) ) {
			return '';
		}
		$state = $storage->read_json( $journal );
		if ( ! is_array( $state ) || ! \StageBridge\Files\PackageJournal::valid_state( $state ) ) {
			throw new \RuntimeException( 'The package switch journal is unreadable.' );
		}
		if ( in_array( $state['phase'], array( 'switching', 'rollback' ), true ) ) {
			$this->recover_journal( $site, $journal, $state );
		}
		return '';
	}

	/**
	 * The destination a legacy job changed, or null when its staging site is gone.
	 *
	 * @param Job $legacy Legacy job.
	 */
	private function site_of( Job $legacy ): ?\StageBridge\Files\FileSite {
		$direction = $legacy->direction;
		if ( Rollback::JOB_TYPE === $legacy->job_type ) {
			$deployment = $this->deployments->job( (int) ( $legacy->scope['deployment'] ?? 0 ) );
			$direction  = null === $deployment ? $direction : $deployment->direction;
		}
		try {
			return $this->deployments->file_site_of( $legacy->pair_id, SyncKernel::DIRECTION_PUSH === $direction ? 'live' : 'staging' );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Finish an unfinished switch journal by rolling it back (Daniel, 2026-11-10).
	 * A legacy job never finished, so live keeps the plugin and theme files it
	 * had before that job: a journal still switching is set to rollback under
	 * the journal lock, and a journal already rolling back keeps rolling back.
	 * Switched and rolled back journals are finished and never reach here.
	 * No legacy payload is read.
	 *
	 * @param \StageBridge\Files\FileSite $site    Destination.
	 * @param string                      $journal Journal file.
	 * @param array<string, mixed>        $state   Journal state.
	 */
	private function recover_journal( \StageBridge\Files\FileSite $site, string $journal, array $state ): void {
		$recovery = new \StageBridge\Files\PackageJournal( $site, $journal );
		$storage  = $site->storage();
		$phase    = '';
		$recovery->locked(
			static function () use ( $storage, $journal, &$phase ): void {
				$latest = $storage->read_json( $journal );
				if ( ! is_array( $latest ) || ! \StageBridge\Files\PackageJournal::valid_state( $latest ) ) {
					throw new \RuntimeException( 'The package switch journal is unreadable.' );
				}
				if ( 'switching' === $latest['phase'] ) {
					$latest['phase'] = 'rollback';
					$storage->write_json( $journal, $latest );
				}
				$phase = (string) $latest['phase'];
			}
		);
		unset( $state );
		if ( 'rollback' !== $phase ) {
			// Another request finished it after the first read: nothing to announce or recover.
			return;
		}
		// Announced before any rename, as package preparation does, so early request
		// recovery finishes the rollback if this request dies mid rename. It is
		// announced only after the lock saw the phase say rollback, so it never rolls forward.
		$site->announce_switch( $journal );
		$latest = $storage->read_json( $journal );
		if ( is_array( $latest ) && \StageBridge\Files\PackageJournal::valid_state( $latest ) ) {
			$recovery->recover( $latest );
			// Rolled back: the announcement is retired so early request recovery stops checking it.
			$site->finish_switch( $journal );
		}
	}

	/**
	 * Retire a legacy job's leftover package preparation, so old and build
	 * copies do not stay behind. Uses the ordinary cleanup with its lock checks.
	 *
	 * @param \StageBridge\Files\FileSite $site   Destination.
	 * @param Job                         $legacy Legacy job.
	 */
	private function clean_preparation( \StageBridge\Files\FileSite $site, Job $legacy ): bool {
		$storage = $site->storage();
		$file    = $storage->path( ProtectedStorage::AREA_JOBS, $storage->name( ProtectedStorage::AREA_JOBS, 'packages:' . $legacy->operation_id, 'json' ) );
		$state   = $storage->read_json( $file );
		if ( null === $state ) {
			return null === $storage->size( $file );
		}
		$state['expires_at'] = 1;
		$storage->write_json( $file, $state );
		\StageBridge\Files\PackageCleanup::collect( $site, $this->leases, $this->jobs );
		return null === $storage->size( $file );
	}

	/**
	 * Clean an ended legacy job's leftover package preparation. It runs only
	 * after the job's final save, which also saved the reset_cleanup flag, so
	 * the ordinary cleanup never saves a job the reset has not ended yet, and a
	 * request that dies in between leaves the flag for the cleanup pass. After
	 * a few tries the leftover is left to the ordinary expiry cleanup.
	 *
	 * @param int $id Ended legacy job.
	 */
	private function clean_ended( int $id ): void {
		$legacy = $this->jobs->find( $id );
		if ( null === $legacy || empty( $legacy->metrics['reset_cleanup'] ) ) {
			return;
		}
		$done = false;
		try {
			$site = $this->site_of( $legacy );
			$done = null === $site || $this->clean_preparation( $site, $legacy );
		} catch ( \RuntimeException $e ) {
			// An unreachable staging site or unreadable state: tried again on the next pass.
			$done = false;
		}
		$lease = 'job:' . $id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $id ) ) {
			return;
		}
		try {
			$legacy = $this->jobs->find( $id );
			if ( null === $legacy || empty( $legacy->metrics['reset_cleanup'] ) ) {
				return;
			}
			$tries = (int) ( $legacy->metrics['reset_cleanup_tries'] ?? 0 ) + 1;
			if ( $done || $tries >= self::ATTEMPTS ) {
				unset( $legacy->metrics['reset_cleanup'], $legacy->metrics['reset_cleanup_tries'] );
			} else {
				$legacy->metrics['reset_cleanup_tries'] = $tries;
			}
			$this->jobs->save_if_status( $legacy, $legacy->status );
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Clean the preparation of legacy jobs a reset ended, in batches by ID.
	 * Picks up a cleanup a dead request left behind.
	 *
	 * @param Job $job Reset job.
	 */
	private function cleanups( Job $job ): void {
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE job_type IN (%s, %s, %s) AND metrics LIKE %s AND id > %d ORDER BY id LIMIT %d', $this->schema->table( 'jobs' ), DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, Rollback::JOB_TYPE, '%' . $wpdb->esc_like( '"reset_cleanup":true' ) . '%', (int) ( $job->cursor['cleanup'] ?? 0 ), 50 ) );
		self::check( '' === $wpdb->last_error );
		foreach ( $rows as $id ) {
			$this->clean_ended( (int) $id );
			$job->cursor['cleanup'] = (int) $id;
		}
		if ( count( $rows ) < 50 ) {
			$job->phase  = 'mark';
			$job->cursor = array();
		}
	}



	/**
	 * Mark legacy rows unavailable, keeping their reference fields until removal.
	 *
	 * @param Job $job Reset job.
	 */
	private function mark( Job $job ): void {
		$wpdb   = $this->wpdb;
		$table  = $this->schema->table( 'snapshots' );
		$owners = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND storage_ref <> %s AND status NOT IN (%s, %s) LIMIT %d', $table, 'reset', Checkpoints::SNAPSHOT_TYPE, Checkpoints::FORMAT_MARK, 'reset', 'reset_preserved', self::BATCH ) );
		$copies = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND owner_id = 0 AND status NOT IN (%s, %s) LIMIT %d', $table, 'reset', RecoveryCopies::SNAPSHOT_TYPE, 'reset', 'reset_preserved', self::BATCH ) );
		self::check( false !== $owners && false !== $copies );
		if ( (int) $owners < self::BATCH && (int) $copies < self::BATCH ) {
			$job->phase  = 'inventory';
			$job->cursor = array(
				'done'    => array(),
				'skipped' => array(),
				'current' => '',
				'ordinal' => 0,
			);
		}
	}

	/**
	 * Live and every registered staging site, each checked through its own storage root.
	 *
	 * @return array<string, array{pair: int, role: string}> By destination key.
	 */
	private function destinations(): array {
		$out = array( 'live:0' => array( 'pair' => 0, 'role' => 'live' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Compact descriptor.
		foreach ( $this->deployments->pairs() as $pair ) {
			$out[ 'staging:' . $pair->id ] = array(
				'pair' => $pair->id,
				'role' => 'staging',
			);
		}
		return $out;
	}

	/**
	 * Stream one batch of names of the current destination into work items.
	 *
	 * @param Job        $job    Reset job.
	 * @param WorkBudget $budget Budget.
	 * @return bool Whether it waits for an unreachable destination.
	 */
	private function inventory( Job $job, WorkBudget $budget ): bool {
		// Registered pairs are read again every pass: a removed staging site is simply no longer a destination.
		$destinations = $this->destinations();
		$done         = (array) ( $job->cursor['done'] ?? array() );
		$skipped      = (array) ( $job->cursor['skipped'] ?? array() );
		$key          = (string) ( $job->cursor['current'] ?? '' );
		if ( '' === $key || ! isset( $destinations[ $key ] ) ) {
			$key = '';
			foreach ( array_keys( $destinations ) as $candidate ) {
				if ( ! in_array( $candidate, $done, true ) && ! in_array( $candidate, $skipped, true ) ) {
					$key = $candidate;
					break;
				}
			}
			$job->cursor['current']   = $key;
			$job->cursor['ordinal']   = 0;
			$job->cursor['signature'] = '';
		}
		if ( '' === $key ) {
			if ( array() !== array_intersect( $skipped, array_keys( $destinations ) ) ) {
				// The next pass resumes from the destinations it could not reach, never from live.
				$job->cursor['skipped']  = array();
				$job->metrics['waiting'] = __( 'A registered staging site cannot be reached, so its older undo files are not removed yet. The reset continues when it is reachable again.', 'stagebridge' );
				return true;
			}
			unset( $job->metrics['waiting'] );
			$job->phase  = 'delete';
			$job->cursor = array();
			return false;
		}
		$destination = $destinations[ $key ];
		try {
			$storage = $this->storage( $destination );
		} catch ( \RuntimeException $e ) {
			$this->skip( $job, $key );
			return false;
		}
		$dir = $storage->base() . '/' . ProtectedStorage::AREA_UNDO;
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			$this->complete( $job, $key );
			return false;
		}
		if ( (int) ( $job->cursor['retry_at'] ?? 0 ) > (int) $this->clock->now() ) {
			return true;
		}
		clearstatcache( true, $dir );
		$signature = self::signature( $dir );
		$changed   = '' !== (string) ( $job->cursor['signature'] ?? '' ) && $signature !== $job->cursor['signature'];
		$ordinal   = (int) ( $job->cursor['ordinal'] ?? 0 );
		try {
			$names = new \DirectoryIterator( $dir );
			if ( $ordinal > 0 && ( $changed || ! $this->still_at( $names, $ordinal, (string) ( $job->cursor['last'] ?? '' ) ) ) ) {
				// The folder signature has one second resolution, so the last name read is checked as well.
				$ordinal = $this->resume_at( $names, $ordinal, (string) ( $job->cursor['last'] ?? '' ) );
				if ( null === $ordinal ) {
					// A name before the cursor disappeared, so later names moved back: list again.
					return $this->restart( $job, $key );
				}
			}
			if ( $ordinal > 0 ) {
				$names->seek( $ordinal );
			}
		} catch ( \OutOfBoundsException $e ) {
			return $this->restart( $job, $key );
		} catch ( \UnexpectedValueException $e ) {
			$job->metrics['waiting'] = __( 'The protected undo folder cannot be read. Check its permissions, then open History again.', 'stagebridge' );
			return true;
		}
		$job->cursor['signature'] = $signature;
		$batch                    = array();
		$seen                     = 0;
		while ( $names->valid() && $seen < self::BATCH ) {
			$name = $names->getFilename();
			$names->next();
			++$seen;
			$job->cursor['last'] = $name;
			if ( '.' !== $name && '..' !== $name ) {
				$batch[] = $name;
			}
		}
		$this->preload( $batch );
		foreach ( $batch as $name ) {
			$reason = $this->classify( $storage, $name );
			if ( ! in_array( $reason, array( 'protection', 'pack', 'sidecar' ), true ) ) {
				$this->remember( $job, $destination, $name, $reason );
			}
			$budget->charge( 1 );
		}
		if ( ! $names->valid() ) {
			$this->complete( $job, $key );
		} else {
			$job->cursor['ordinal'] = $ordinal + $seen;
		}
		return false;
	}

	/**
	 * Whether the last name read is still just before the cursor.
	 *
	 * @param \DirectoryIterator $names   Listing.
	 * @param int                $ordinal Saved cursor.
	 * @param string             $last    Last name read.
	 */
	private function still_at( \DirectoryIterator $names, int $ordinal, string $last ): bool {
		$names->seek( $ordinal - 1 );
		return $names->valid() && $names->getFilename() === $last;
	}

	/**
	 * Where to continue in a changed folder: the last name read must still be
	 * just before the cursor, or a few places later when names were only added
	 * before it. Null when it moved back or is gone, which means names disappeared.
	 *
	 * @param \DirectoryIterator $names   Listing.
	 * @param int                $ordinal Saved cursor.
	 * @param string             $last    Last name read.
	 */
	private function resume_at( \DirectoryIterator $names, int $ordinal, string $last ): ?int {
		if ( '' === $last ) {
			return null;
		}
		for ( $at = $ordinal - 1; $at < $ordinal + self::SHIFT; $at++ ) {
			$names->seek( $at );
			if ( ! $names->valid() ) {
				return null;
			}
			if ( $names->getFilename() === $last ) {
				return $at + 1;
			}
		}
		return null;
	}

	/**
	 * Restart a destination's pass, counted per destination. At the cap the
	 * reset waits with a message rather than accept a pass that may have
	 * skipped names, then tries again a minute later.
	 *
	 * @param Job    $job Reset job.
	 * @param string $key Destination key.
	 */
	private function restart( Job $job, string $key ): bool {
		$restarts         = (array) ( $job->metrics['restarts'] ?? array() );
		$restarts[ $key ] = (int) ( $restarts[ $key ] ?? 0 ) + 1;

		$job->cursor['ordinal']   = 0;
		$job->cursor['last']      = '';
		$job->cursor['signature'] = '';
		if ( $restarts[ $key ] > self::RESTARTS ) {
			$restarts[ $key ]         = 0;
			$job->cursor['retry_at']  = (int) $this->clock->now() + 60;
			$job->metrics['waiting']  = __( 'The protected undo folder keeps changing while it is checked. The storage reset tries again in a minute.', 'stagebridge' );
			$job->metrics['restarts'] = $restarts;
			return true;
		}
		$job->metrics['restarts'] = $restarts;
		return false;
	}

	/**
	 * Destination inventoried completely.
	 *
	 * @param Job    $job Reset job.
	 * @param string $key Destination key.
	 */
	private function complete( Job $job, string $key ): void {
		$job->cursor['done'][]  = $key;
		$job->cursor['current'] = '';
		$job->cursor['ordinal'] = 0;
	}

	/**
	 * Destination unreachable in this pass.
	 *
	 * @param Job    $job Reset job.
	 * @param string $key Destination key.
	 */
	private function skip( Job $job, string $key ): void {
		$job->cursor['skipped'][] = $key;
		$job->cursor['current']   = '';
		$job->cursor['ordinal']   = 0;
	}

	/**
	 * Identity of a folder's listing, which changes when a name is added or removed.
	 *
	 * @param string $dir Folder.
	 */
	private static function signature( string $dir ): string {
		$stat = stat( $dir );
		return false === $stat ? '' : $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size'] . ':' . $stat['nlink'];
	}

	/**
	 * Look up the pack and legacy row names of one batch with two queries.
	 *
	 * @param string[] $names Names.
	 */
	private function preload( array $names ): void {
		$this->packs  = array();
		$this->copies = array();
		$stems        = array();
		foreach ( $names as $name ) {
			if ( 1 === preg_match( '/^([a-f0-9]{32})\./', $name, $match ) ) {
				$stems[ $match[1] . '.bin' ] = true;
				$stems[ $name ]              = true;
			}
		}
		if ( array() === $stems ) {
			return;
		}
		$wpdb  = $this->wpdb;
		$list  = array_keys( $stems );
		$marks = implode( ', ', array_fill( 0, count( $list ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT snapshot_type, storage_ref FROM %i WHERE snapshot_type IN (%s, %s) AND storage_ref IN ($marks)", array_merge( array( $this->schema->table( 'snapshots' ), CheckpointIndex::PACK_TYPE, RecoveryCopies::SNAPSHOT_TYPE ), $list ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s per name, passed as one array.
		self::check( is_array( $rows ) && '' === $wpdb->last_error );
		foreach ( $rows as $row ) {
			if ( CheckpointIndex::PACK_TYPE === $row['snapshot_type'] ) {
				$this->packs[ (string) $row['storage_ref'] ] = true;
			} else {
				$this->copies[ (string) $row['storage_ref'] ] = true;
			}
		}
	}



	/**
	 * Save one inventoried name once, keyed by destination and exact name.
	 *
	 * @param Job                  $job         Reset job.
	 * @param array<string, mixed> $destination Destination.
	 * @param string               $name        Exact name.
	 * @param string               $reason      Eligible, or why it is kept.
	 */
	private function remember( Job $job, array $destination, string $name, string $reason ): void {
		$uuid = Uuid::derive( self::NAMESPACE_UUID, $job->operation_id . "\n" . (int) $destination['pair'] . "\n" . $destination['role'] . "\n" . $name );
		if ( null !== $this->jobs->find_item( $job->id, $uuid ) ) {
			return;
		}
		$item = new JobItem(
			$job->id,
			Uuid::derive( $uuid, 'operation' ),
			$uuid,
			'eligible' === $reason ? self::ITEM_DELETE : self::ITEM_KEPT,
			'delete',
			'eligible' === $reason ? ItemStatus::PENDING : ItemStatus::SKIPPED,
			0,
			array(
				'pair'   => (int) $destination['pair'],
				'role'   => (string) $destination['role'],
				'name'   => $name,
				'reason' => $reason,
			)
		);
		$this->jobs->add_item( $item );
	}

	/**
	 * Delete one batch of eligible names, each rechecked and given a receipt first.
	 *
	 * @param Job        $job    Reset job.
	 * @param WorkBudget $budget Budget.
	 * @return bool Whether it waits for a back off.
	 */
	private function delete( Job $job, WorkBudget $budget ): bool {
		if ( (int) ( $job->metrics['unlink_retry_at'] ?? 0 ) > (int) $this->clock->now() ) {
			// Failed unlinks are retried with growing pauses, not on every request.
			return true;
		}
		$items = $this->jobs->items( $job->id, ItemStatus::RUNNABLE, self::BATCH, array( self::ITEM_DELETE ) );
		foreach ( $items as $item ) {
			if ( $budget->charged() > 0 && $budget->exhausted() ) {
				return false;
			}
			$this->remove( $job, $item );
			$budget->charge( 1 );
		}
		if ( count( $items ) < self::BATCH ) {
			$failed     = $this->jobs->items( $job->id, array( ItemStatus::FAILED ), 1, array( self::ITEM_DELETE ) );
			$job->phase = array() === $failed ? 'rows' : 'finish';
		}
		return false;
	}

	/**
	 * Remove one eligible name, accepting absence only from its saved receipt.
	 *
	 * @param Job     $job  Reset job.
	 * @param JobItem $item Work item.
	 * @throws \RuntimeException Caught here: a failed unlink is recorded on the item and retried.
	 */
	private function remove( Job $job, JobItem $item ): void {
		try {
			$storage = $this->storage( $item->plan );
			$name    = (string) $item->plan['name'];
			$file    = $storage->path( ProtectedStorage::AREA_UNDO, $name );
			if ( ItemStatus::APPLYING === $item->status && null === $storage->size( $file ) && ! is_link( $file ) ) {
				// The receipt was saved and the request died after the unlink, perhaps before its sidecar went.
				$sidecar = $file . '.meta.json';
				if ( is_file( $sidecar ) && ! is_link( $sidecar ) ) {
					$storage->delete( $sidecar );
				}
				$item->status = ItemStatus::COMMITTED;
				$this->jobs->save_item( $item );
				return;
			}
			if ( 'eligible' !== $this->classify( $storage, $name ) ) {
				// Something changed it since the inventory: keep it.
				$item->status = ItemStatus::SKIPPED;
				$this->jobs->save_item( $item );
				return;
			}
			$item->status = ItemStatus::APPLYING;
			$this->jobs->save_item( $item );
			$storage->assert_safe_path( $file );
			$storage->delete( $file );
			clearstatcache( true, $file );
			if ( null !== $storage->size( $file ) ) {
				throw new \RuntimeException( 'Still present.' );
			}
			$item->status = ItemStatus::COMMITTED;
			$this->jobs->save_item( $item );
			$job->metrics['deleted'] = (int) ( $job->metrics['deleted'] ?? 0 ) + 1;
		} catch ( \RuntimeException $e ) {
			$item->status = ItemStatus::FAILED;
			$item->error  = 'storage_reset_unlink';
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Delete the unavailable legacy rows after their files are gone.
	 *
	 * @param Job $job Reset job.
	 */
	private function rows( Job $job ): void {
		$wpdb  = $this->wpdb;
		$table = $this->schema->table( 'snapshots' );
		$live  = $this->storage(
			array(
				'pair' => 0,
				'role' => 'live',
			)
		);
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, snapshot_type, storage_ref FROM %i WHERE snapshot_type IN (%s, %s) AND status = %s ORDER BY id LIMIT %d', $table, Checkpoints::SNAPSHOT_TYPE, RecoveryCopies::SNAPSHOT_TYPE, 'reset', self::BATCH ), ARRAY_A );
		self::check( is_array( $rows ) && '' === $wpdb->last_error );
		foreach ( $rows as $row ) {
			$kept = false;
			if ( RecoveryCopies::SNAPSHOT_TYPE === $row['snapshot_type'] && '' !== (string) $row['storage_ref'] ) {
				try {
					$file = $live->path( ProtectedStorage::AREA_UNDO, (string) $row['storage_ref'] );
					$kept = is_link( $file ) || file_exists( $file );
				} catch ( UnsafePath $e ) {
					$kept = false;
				}
			}
			// A row whose file was preserved stays as its ownership receipt; nothing becomes an orphan.
			$done = $kept
				? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE id = %d AND status = %s', $table, 'reset_preserved', (int) $row['id'], 'reset' ) )
				: $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND status = %s', $table, (int) $row['id'], 'reset' ) );
			self::check( false !== $done );
			if ( $kept ) {
				$job->metrics['preserved_rows'] = (int) ( $job->metrics['preserved_rows'] ?? 0 ) + 1;
				if ( count( (array) ( $job->metrics['preserved_names'] ?? array() ) ) < self::NAMED ) {
					$job->metrics['preserved_names'][] = (string) $row['storage_ref'];
				}
			}
		}
		if ( count( $rows ) < self::BATCH ) {
			$job->phase = 'finish';
		}
	}

	/**
	 * Report, release the work items and switch the gate. A failed unlink keeps it pending.
	 *
	 * @param Job $job Reset job.
	 */
	private function finish( Job $job ): bool {
		$failed = $this->jobs->items( $job->id, array( ItemStatus::FAILED ), self::BATCH, array( self::ITEM_DELETE ) );
		if ( array() !== $failed ) {
			$job->metrics['waiting'] = __( 'Some older undo files could not be removed. Check the protected storage folder permissions, then open History again.', 'stagebridge' );
			$tries                   = (int) ( $job->metrics['unlink_retries'] ?? 0 ) + 1;

			$job->metrics['unlink_retries']  = $tries;
			$job->metrics['unlink_retry_at'] = (int) $this->clock->now() + min( 3600, 60 * ( 2 ** min( $tries, 6 ) ) );
			foreach ( $failed as $item ) {
				$item->status = ItemStatus::PENDING;
				$this->jobs->save_item( $item );
			}
			$job->phase = 'delete';
			return true;
		}
		if ( $this->legacy_open( $job ) ) {
			// A job turned ready or running after the drain passed it: drain again.
			$job->phase  = 'drain';
			$job->cursor = array( 'drain' => 0 );
			return false;
		}
		if ( ! isset( $job->metrics['kept_count'] ) ) {
			$kept = array();
			foreach ( $this->jobs->items( $job->id, array( ItemStatus::SKIPPED ), self::NAMED, array( self::ITEM_KEPT ) ) as $item ) {
				$kept[] = array(
					'name'   => (string) $item->plan['name'],
					'reason' => (string) $item->plan['reason'],
				);
			}
			$wpdb  = $this->wpdb;
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job_id = %d AND resource_type = %s', $this->schema->table( 'job_items' ), $job->id, self::ITEM_KEPT ) );
			self::check( '' === $wpdb->last_error );
			$job->metrics['kept']       = $kept;
			$job->metrics['kept_count'] = (int) $count;
		}
		$wpdb     = $this->wpdb;
		$released = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE job_id = %d AND resource_type IN (%s, %s) LIMIT %d', $this->schema->table( 'job_items' ), $job->id, self::ITEM_DELETE, self::ITEM_KEPT, self::BATCH ) );
		self::check( false !== $released );
		if ( self::BATCH === (int) $released ) {
			// Bounded: the rest goes in the next unit.
			return false;
		}
		$job->status      = JobStatus::COMPLETED;
		$job->phase       = 'done';
		$job->finished_at = (int) $this->clock->now();
		unset( $job->metrics['waiting'] );
		$report = array(
			'job'             => $job->id,
			'message'         => __( 'Undo of pushes, pulls and undos made before this version is no longer available, because its storage format changed. Those pulls and pushes are no longer listed in History.', 'stagebridge' ),
			'kept'            => (int) $job->metrics['kept_count'],
			'kept_names'      => (array) ( $job->metrics['kept'] ?? array() ),
			'preserved_rows'  => (int) ( $job->metrics['preserved_rows'] ?? 0 ),
			'preserved_names' => (array) ( $job->metrics['preserved_names'] ?? array() ),
		);
		// A dismissal names this job and exactly the report it was shown.
		$report['hash']      = hash( 'sha256', (string) wp_json_encode( $report ) );
		$report['dismissed'] = false;
		update_option( self::NOTICE, $report, false );
		self::save_state(
			array(
				'status' => 'done',
				'job'    => $job->id,
			)
		);
		return false;
	}

	/**
	 * Whether any job still needs the drain: approved by the old code, or an
	 * old planning or review job.
	 *
	 * @param Job $reset Reset job.
	 */
	private function legacy_open( Job $reset ): bool {
		$wpdb   = $this->wpdb;
		$cursor = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE job_type IN (%s, %s, %s) AND status IN (%s, %s, %s, %s) AND id > %d ORDER BY id LIMIT %d', $this->schema->table( 'jobs' ), DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, Rollback::JOB_TYPE, JobStatus::PLANNING, JobStatus::REVIEW, JobStatus::READY, JobStatus::RUNNING, $cursor, 100 ), ARRAY_A );
			self::check( is_array( $rows ) && '' === $wpdb->last_error );
			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$other  = $this->jobs->find( $cursor );
				if ( null !== $other && ( self::legacy( $other ) || $this->stale_check( $reset, $other ) ) ) {
					return true;
				}
			}
			$more = 100 === count( $rows );
		} while ( $more );
		return false;
	}

	/**
	 * Eligibility of one undo area name, or why it is kept.
	 *
	 * @param ProtectedStorage $storage Destination storage.
	 * @param string           $name    Exact name.
	 * @return string eligible, protection, pack, sidecar, link, unknown, unreadable or part.
	 */
	public function classify( ProtectedStorage $storage, string $name ): string {
		if ( in_array( $name, array( 'index.html', '.htaccess', 'web.config' ), true ) ) {
			return 'protection';
		}
		if ( 1 !== preg_match( '/^([a-f0-9]{32})\.(json|bin|part)(\.meta\.json)?$/D', $name, $match ) ) {
			return 'unknown';
		}
		try {
			$file = $storage->path( ProtectedStorage::AREA_UNDO, $name );
		} catch ( UnsafePath $e ) {
			return 'unknown';
		}
		if ( is_link( $file ) ) {
			return 'link';
		}
		$base = $match[1] . '.' . $match[2];
		// A name registered to a new pack, or any file with a valid pack header, is never removed.
		if ( $this->registered( $match[1] . '.bin' ) || $this->pack_header( $storage->base() . '/' . ProtectedStorage::AREA_UNDO . '/' . $base ) ) {
			return 'pack';
		}
		if ( 'part' === $match[2] ) {
			// An old unfinished vault copy has no reconstructible owner here: report and keep it.
			return 'part';
		}
		$sidecar = '' !== ( $match[3] ?? '' );
		if ( $sidecar && is_file( substr( $file, 0, -10 ) ) ) {
			// Metadata of a file that still exists goes with that file, never on its own.
			return 'sidecar';
		}
		// A legacy copy row naming the file is ownership evidence on its own.
		if ( 'json' === $match[2] && $this->legacy_reference( $base ) ) {
			return 'eligible';
		}
		$meta = $sidecar ? $file : $file . '.meta.json';
		if ( ! is_file( $meta ) ) {
			return 'unknown';
		}
		$size = filesize( $meta );
		if ( false === $size || $size > self::SIDECAR_BYTES ) {
			return 'unreadable';
		}
		$data = json_decode( (string) file_get_contents( $meta ), true );
		if ( ! is_array( $data ) || ! is_int( $data['expires_at'] ?? null ) ) {
			return 'unreadable';
		}
		if ( 'json' === $match[2] ) {
			// The old copy sidecar names its snapshot.
			return is_string( $data['snapshot'] ?? null ) && Uuid::is_valid( $data['snapshot'] ) ? 'eligible' : 'unreadable';
		}
		// The old vault name is an HMAC of its operation and path: metadata, path and name must agree.
		$vault = is_string( $data['path'] ?? null ) && is_string( $data['operation_id'] ?? null ) && Uuid::is_valid( $data['operation_id'] )
			&& hash_equals( $storage->name( ProtectedStorage::AREA_UNDO, 'file:' . $data['operation_id'] . "\n" . $data['path'], 'bin' ), $base );
		return $vault ? 'eligible' : 'unreadable';
	}

	/**
	 * Whether a legacy copy row names this file.
	 *
	 * @param string $name Exact name.
	 */
	private function legacy_reference( string $name ): bool {
		if ( isset( $this->copies[ $name ] ) ) {
			return true;
		}
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND owner_id = 0 AND storage_ref = %s LIMIT 1', $this->schema->table( 'snapshots' ), RecoveryCopies::SNAPSHOT_TYPE, $name ) );
		self::check( '' === $wpdb->last_error );
		return null !== $found;
	}

	/**
	 * Whether a pack row registers this final name.
	 *
	 * @param string $name Final pack name.
	 */
	private function registered( string $name ): bool {
		if ( isset( $this->packs[ $name ] ) ) {
			return true;
		}
		$wpdb  = $this->wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND storage_ref = %s LIMIT 1', $this->schema->table( 'snapshots' ), CheckpointIndex::PACK_TYPE, $name ) );
		self::check( '' === $wpdb->last_error );
		return null !== $found;
	}

	/**
	 * Whether a file starts with a valid version 2 pack header magic.
	 *
	 * @param string $file Contained file.
	 */
	private function pack_header( string $file ): bool {
		if ( ! is_file( $file ) || is_link( $file ) ) {
			return false;
		}
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			return true;
		}
		$magic = (string) fread( $handle, 8 );
		fclose( $handle );
		return 'SBPACK02' === $magic;
	}

	/**
	 * Storage of a destination through its own registered root.
	 *
	 * @param array<string, mixed> $destination Pair and role.
	 * @throws \RuntimeException When it is not reachable.
	 */
	private function storage( array $destination ): ProtectedStorage {
		try {
			return ( $this->deployments->resolver() )(
				array(
					'pair' => (int) $destination['pair'],
					'role' => (string) $destination['role'],
					'site' => '',
				)
			);
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( 'The destination is not registered.' );
		}
	}

	/**
	 * Save the reset job.
	 *
	 * @param Job $job Reset job.
	 */
	private function save( Job $job ): void {
		$this->jobs->save( $job );
	}

	/**
	 * Merge this family's state into the shared gate.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private static function save_state( array $state ): void {
		$gate = StorageReset::sure_gate();
		if ( null === $gate ) {
			// Nothing is written over what the other family saved. ensure() repairs a gate that is behind its job.
			return;
		}
		$old               = is_array( $gate[ self::KEY ] ?? null ) ? $gate[ self::KEY ] : array();
		$gate[ self::KEY ] = array( 'format' => self::FORMAT ) + $state + $old;
		update_option( self::OPTION, $gate, false );
	}

	/**
	 * Fail closed.
	 *
	 * @param bool $valid Condition.
	 * @throws \RuntimeException When it does not hold.
	 */
	private static function check( bool $valid ): void {
		if ( ! $valid ) {
			throw new \RuntimeException( 'The checkpoint storage reset could not read or save its state.' );
		}
	}
}
