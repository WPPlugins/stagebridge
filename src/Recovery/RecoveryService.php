<?php
/**
 * Checkpoints, rollback, restore points and retention.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

use StageBridge\Admin\HistoryScreen;
use StageBridge\Database\Answer;
use StageBridge\Database\Answered;
use StageBridge\Database\Installer;
use StageBridge\Database\LeftOutTables;
use StageBridge\Database\Schema;
use StageBridge\Database\Unanswered;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\LiveCache;
use StageBridge\Deploy\Refusal;
use StageBridge\Deploy\RequestBudget;
use StageBridge\Files\FileAdapter;
use StageBridge\Files\FileRights;
use StageBridge\Files\FileSite;
use StageBridge\Files\FilesystemUnavailable;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\ReadsAhead;
use StageBridge\Kernel\Contracts\ReadsTogether;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\MemoryRelief;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Recovery\CheckpointEntry;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\Contracts\KnowsUnregistered;
use StageBridge\Kernel\Contracts\LegacySelectedFields;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Recovery\KeptByUndo;
use StageBridge\Kernel\SyncContext;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\StagingService;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\Storage\RecoveryCopies;
use StageBridge\Storage\CheckpointPacks\CheckpointOwner;
use StageBridge\Storage\StorageFull;
use StageBridge\WordPress\Adapters\PluginSettingAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;
use StageBridge\WordPress\PersonChanges;

/**
 * Everything the Recovery screen and its REST routes do (sections 19 and 26).
 *
 * - Checkpoints: what each push or pull changed, with the state of every
 *   resource now: restorable, changed since, recreated, already restored.
 * - Rollback: of chosen resources of one checkpoint, planned and reviewed
 *   like a deployment, then run by the job runner.
 * - Restore points: local copies of the database and files, made and
 *   restored one request at a time.
 * - Retention: settings, and garbage collection that never runs while a
 *   job that could need what it removes is open.
 *
 * Like the other services, this one checks no capabilities. Every entry
 * point must require manage_options and unfiltered_html and a valid nonce.
 */
final class RecoveryService {

	/** Wpdb.
	 *
	 * @var \wpdb
	 */
	private $wpdb;
	/** Schema.
	 *
	 * @var Schema
	 */
	private $schema;
	/** Guards.
	 *
	 * @var array<int,\StageBridge\Storage\Packs\RequestGuard>
	 */
	private $guards = array();
	/**
	 * Whether this request already registered its shutdown release.
	 *
	 * @var bool
	 */
	private $shutdown_registered = false;
	/** Pack budget.
	 *
	 * @var \StageBridge\Files\WorkBudget|null
	 */
	private $pack_budget;
	/** Pack yield.
	 *
	 * @var bool
	 */
	private $pack_yield = false;
	/**
	 * Request-local checkpoint cadence by job.
	 *
	 * @var array<int, RecoveryBatch>
	 */
	private $batches = array();

	/**
	 * Jobs with completed, uncheckpointed units.
	 *
	 * @var array<int, Job>
	 */
	private $pending_jobs = array();

	/**
	 * Request-local builders and previous-page caches.
	 *
	 * @var array<int, RestorePointBuilder>
	 */
	private $builders = array();

	/**
	 * Request-local restore worker.
	 *
	 * @var FullRestore|null
	 */
	private $restore_worker;

	/**
	 * Request-local safety backup, including its unsaved cursor.
	 *
	 * @var Job|null
	 */
	private $safety_job;

	/**
	 * Request-local backup of the tables a full restore replaced, including its unsaved cursor.
	 *
	 * @var Job|null
	 */
	private $changes_job;

	/**
	 * Lease key prefix of a person's request to cancel a backup that is being made.
	 */
	public const CANCEL_KEY = 'cancel-backup:job:';

	/**
	 * Units of a backup between two looks at a cancel request, besides once a second.
	 */
	private const CANCEL_CHECK_UNITS = 10;

	/**
	 * Seconds between renewals of the attempt lease (30 seconds) while one request works on a restore point or restore.
	 */
	private const RENEW_SECONDS = 10.0;

	/**
	 * Job types this service runs.
	 */
	public const JOB_TYPES = array( Rollback::JOB_TYPE, RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE, StorageReset::JOB_TYPE, CheckpointReset::JOB_TYPE );

	/**
	 * Refused fenced saves in a row before a job stops.
	 */
	private const ROW_CHANGES = 10;

	/**
	 * Cursor key counting refused fenced saves in a row.
	 */
	private const ROW_CHANGES_KEY = 'row_changes';

	/**
	 * Requests in a row that ran out of their attempt lease and saved nothing before a job stops.
	 *
	 * Three: each try already gets a whole held lease (about 28 seconds, renewed between
	 * units), and a host that briefly stalls rarely does so three times in a row at the same
	 * step, while a person waits about a minute and a half, not for ever, when it never fits.
	 */
	private const LEASE_EXPIRIES = 3;

	/**
	 * Cursor key of the count of expired requests in a row.
	 */
	private const LEASE_EXPIRED_KEY = 'lease_expiries';

	/**
	 * Seconds without a request after which a full restore that has not replaced the database yet never goes on.
	 *
	 * Longer than a server that hangs, a browser tab in the background or a page opened again needs. What people save
	 * on the site in the meantime is neither in the backup nor in the safety backup, so it would be lost.
	 */
	public const RESTORE_PAUSE = 900;

	/**
	 * Seconds without a request after which a full backup that is not complete yet never goes on.
	 *
	 * What it has read and what it would still read would be of two times: a page with the design of another day, or
	 * rows of a table that has other columns by now, which no restore can put back.
	 */
	public const BACKUP_PAUSE = 3600;

	/**
	 * Cursor key of the time of a job's last request that did work.
	 */
	private const WORKED_KEY = 'worked_at';

	/**
	 * Most checkpoints read for the Deleted items list.
	 */
	private const DELETED_CHECKPOINTS = 20;

	/**
	 * Copies History checks one by one before it checks a batch of them together.
	 */
	private const SINGLE_CHECKS = 2;

	/**
	 * Copies History checks together once the first ones are gone.
	 */
	private const CHECK_BATCH = 100;

	/**
	 * Newest full restores looked at for one that stopped part way.
	 */
	private const RESTORES_READ = 100;

	/**
	 * Seconds the backups made before tries that stopped stay after a restore has finished, for a person who regrets it.
	 */
	private const REGRET = 7 * 86400;

	/**
	 * The backups a full restore makes itself, each named like the phase that makes it.
	 */
	private const CHILDREN = array( 'safety', 'changes' );

	/**
	 * Committed items of a deployment read and compared at a time when its checkpoint is listed.
	 */
	private const ENTRY_PAGE = 200;

	/** Transient, followed by the deployment, with what its Undo leaves with new products (kept_by_undo()). */
	public const KEPT_TRANSIENT = 'stagebridge_kept_by_undo_';

	/**
	 * Entries a page of GET /recovery/checkpoints lists when the request does not say.
	 */
	public const CHECKPOINT_PAGE = 200;

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Deployment service.
	 *
	 * @var DeploymentService
	 */
	private $deployments;

	/**
	 * Recovery copies.
	 *
	 * @var RecoveryCopies
	 */
	private $copies;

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
	 * Kernel rollback.
	 *
	 * @var Rollback
	 */
	private $rollback;

	/**
	 * Checkpoints.
	 *
	 * @var Checkpoints
	 */
	private $checkpoints;

	/**
	 * Restore points.
	 *
	 * @var RestorePoints
	 */
	private $points;

	/**
	 * Local files.
	 *
	 * @var FileSite
	 */
	private $files;

	/**
	 * One time reset of the loose restore point format.
	 *
	 * @var StorageReset
	 */
	private $restore_reset;

	/**
	 * Local tables.
	 *
	 * @var LocalDatabase
	 */
	private $database;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * What state() found absent, by type and local key: UUIDs. Emptied for each group of entries.
	 *
	 * @var array<string, array<int|string, string>>
	 */
	private $absent = array();

	/**
	 * What Undo of the deployment being listed leaves with a product that stays (KeptByUndo), read once per request.
	 *
	 * @var array{job: int, uuids: array<string, true>}|null
	 */
	private $kept = null;

	/**
	 * Job metric: why an Undo on live went on without staging.
	 */
	public const UNREAD = 'staging_unread';

	/**
	 * Constructor.
	 *
	 * @param \wpdb             $wpdb        Live database, where StageBridge's tables are.
	 * @param Schema            $schema      Live schema.
	 * @param StagingService    $staging     Staging service.
	 * @param DeploymentService $deployments Deployment service.
	 * @param RecoveryCopies    $copies      Recovery copies.
	 * @param Clock             $clock       Clock.
	 * @param LocalDatabase     $database    Tables restore points copy.
	 * @param FileSite          $files       Files restore points copy, and the protected storage they live in.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, StagingService $staging, DeploymentService $deployments, RecoveryCopies $copies, Clock $clock, LocalDatabase $database, FileSite $files ) {
		$this->wpdb          = $wpdb;
		$this->schema        = $schema;
		$this->staging       = $staging;
		$this->deployments   = $deployments;
		$this->copies        = $copies;
		$this->clock         = $clock;
		$this->database      = $database;
		$this->files         = $files;
		$this->jobs          = WpdbJobStore::for_schema( $wpdb, $schema );
		$this->leases        = new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, $schema ), $clock );
		$this->rollback      = new Rollback( $this->jobs, $this->leases, $copies, $clock );
		$this->checkpoints   = new Checkpoints( $wpdb, $schema, $clock, $files->storage() );
		$this->points        = new RestorePoints( $wpdb, $schema, $files->storage(), $clock );
		$this->restore_reset = new StorageReset( $wpdb, $schema, $this->points, $database, $clock );
		$copies->route( $deployments->resolver() );
	}

	/**
	 * Service for the running site.
	 *
	 * @param DeploymentService $deployments Deployment service.
	 */
	public static function for_current_site( DeploymentService $deployments ): self {
		global $wpdb;
		$schema = Installer::for_wpdb( $wpdb )->schema();
		$clock  = new SystemClock();
		$files  = FileSite::for_current_site( true );
		// One store of recovery copies for both services: undo captures into the checkpoint the deployment service binds.
		$copies = $deployments->recovery_copies() ?? new RecoveryCopies( $wpdb, $schema, $files->storage(), $clock );
		return new self( $wpdb, $schema, $deployments->staging(), $deployments, $copies, $clock, LocalDatabase::for_current_site(), $files );
	}

	/**
	 * Parts a person can choose for a restore point, with translated labels.
	 *
	 * @return array<string, string>
	 */
	public static function parts(): array {
		return array(
			RestorePoints::DATABASE => __( 'Database: every table of this site', 'stagebridge' ),
			'uploads'               => __( 'Uploads', 'stagebridge' ),
			'plugins'               => __( 'Plugins', 'stagebridge' ),
			'themes'                => __( 'Themes', 'stagebridge' ),
			'mu-plugins'            => __( 'Must use plugins', 'stagebridge' ),
		);
	}

	/**
	 * A recovery job: rollback, restore point or full restore.
	 *
	 * @param int $job_id Job ID.
	 */
	public function job( int $job_id ): ?Job {
		$job = $this->jobs->find( $job_id );
		return null !== $job && in_array( $job->job_type, self::JOB_TYPES, true ) ? $job : null;
	}

	/**
	 * The pull, push or update a rollback undoes.
	 *
	 * @param Job $rollback A rollback job.
	 */
	public function undone_job( Job $rollback ): ?Job {
		return Rollback::JOB_TYPE === $rollback->job_type ? $this->deployments->job( (int) ( $rollback->scope['deployment'] ?? 0 ) ) : null;
	}

	/**
	 * Item counts of a job by status.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, int>
	 */
	public function counts( int $job_id ): array {
		return $this->jobs->count_items( $job_id );
	}

	/**
	 * Everything the Recovery screen lists: the History tab and the Full backups tab together.
	 *
	 * @return array<string, mixed>
	 */
	public function overview(): array {
		$history = $this->history_overview();
		unset( $history['deployments'] );
		return $history + $this->restore_point_overview();
	}

	/**
	 * What the History tab lists: pulls and pushes with undo, and removed items to bring back.
	 *
	 * Also holds the deployment jobs it read, keyed by ID, so the screen reads none again.
	 *
	 * @param int $removed_limit Most removed items to build, newest first, or 0 for every one. With a limit
	 *                           the overview also holds "deleted_total", the number of removed items there are.
	 * @param int $pair_id       Only the rows of this staging site, or 0 for every staging site.
	 * @return array<string, mixed>
	 */
	public function history_overview( int $removed_limit = 0, int $pair_id = 0 ): array {
		$this->fresh_reads();
		// An update staging never finished settles now, so its row and Undo are here. A settle may change a pair, so sites are read after it.
		$this->deployments->settle_staging_updates( 5 );
		$this->staging->reuse_sites( true );
		try {
			return $this->build_history_overview( $removed_limit, max( 0, $pair_id ) );
		} finally {
			$this->staging->reuse_sites( false );
			$this->fresh_reads();
		}
	}

	/**
	 * The History tab, built while the sites of each pair are read once.
	 *
	 * @param int $removed_limit Most removed items to build, or 0 for every one.
	 * @param int $pair_id       Only the rows of this staging site, or 0 for every staging site.
	 * @return array<string, mixed>
	 */
	private function build_history_overview( int $removed_limit, int $pair_id ): array {
		$reset       = $this->ensure_resets();
		$checkpoints = array();
		$deleted     = array();
		$jobs        = array();
		$rollbacks   = array();
		$partials    = array();
		$removed_ids = array();
		// The jobs and their unapplied counts of every row are read together, not once for each row.
		$listed     = $pair_id > 0 ? $this->checkpoints->all( 50, $pair_id ) : $this->checkpoints->all();
		$found      = $this->deployments->jobs_by_id( array_column( $listed, 'job_id' ) );
		$ended      = array_keys( array_filter( $found, array( self::class, 'undoable' ) ) );
		$unapplieds = $this->jobs->unapplied_counts_many( $ended );
		// Only a committed deletion can come back (CheckpointEntry::of()): the items of the other jobs are not read for it.
		$newest = array();
		foreach ( array_column( $listed, 'job_id' ) as $id ) {
			if ( isset( $found[ (int) $id ] ) && ( $pair_id < 1 || $found[ (int) $id ]->pair_id === $pair_id ) ) {
				$newest[] = (int) $id;
			}
		}
		$removers = $this->jobs->jobs_with_removals( array_slice( $newest, 0, self::DELETED_CHECKPOINTS ) );
		// Each row looks for an item with an undo: where the items of these ended jobs lie is read once for all rows.
		$this->jobs->read_spans( array_intersect( $newest, $ended ) );
		// What each row changed is read for all rows together too. A row missing here is read on its own below.
		$changes = $this->deployments->real_changes_many( array_intersect_key( $found, array_flip( array_intersect( $newest, $ended ) ) ) );
		$index   = -1;
		foreach ( $listed as $row ) {
			$deployment = $found[ (int) $row['job_id'] ] ?? null;
			if ( $pair_id > 0 && ( null === $deployment || $deployment->pair_id !== $pair_id ) ) {
				// Another staging site's row: it does not count toward the rows whose removed items are built.
				continue;
			}
			++$index;
			if ( null === $deployment || ! self::undoable( $deployment ) ) {
				continue;
			}
			try {
				$listed_row = $this->listed_row( $deployment, $row, $unapplieds[ $deployment->id ] ?? array(), $rollbacks, $partials, $changes[ $deployment->id ] ?? null );
			} catch ( \Throwable $e ) {
				// One row that cannot be built never breaks the page.
				$listed_row = $this->unreadable_row( $deployment, $row, $e );
			}
			if ( null === $listed_row ) {
				continue;
			}
			$jobs[ $deployment->id ] = $deployment;
			$checkpoints[]           = $listed_row;

			if ( $index < self::DELETED_CHECKPOINTS ) {
				$removed_ids[] = $deployment->id;
				$room          = 0 === $removed_limit ? 0 : $removed_limit - count( $deleted );
				// Once the limit is reached the older jobs' removed items are not built at all.
				if ( ( 0 === $removed_limit || $room > 0 ) && empty( $listed_row['unreadable'] ) && empty( $listed_row['gone'] ) ) {
					$entries = in_array( $deployment->id, $removers, true ) ? $this->entries( $deployment, Rollback::RECREATE, $room ) : array();
					if ( $room > 0 ) {
						$entries = array_slice( HistoryScreen::bring_back_rows( $entries ), 0, $room );
					}
					foreach ( $entries as $entry ) {
						$deleted[] = $entry + array(
							'deployment_id' => $deployment->id,
							'direction'     => $deployment->direction,
							'deleted_at'    => $deployment->finished_at,
						);
					}
				}
			}
			// The copies read for this row are not needed by the next one.
			$this->fresh_reads();
		}

		$updates = $this->folder_rows( $jobs, $pair_id );
		if ( array() !== $updates ) {
			$checkpoints = array_merge( $checkpoints, $updates );
			usort(
				$checkpoints,
				static function ( array $a, array $b ): int {
					return (int) $b['finished_at'] <=> (int) $a['finished_at'];
				}
			);
		}

		$extra = array();
		if ( $removed_limit > 0 ) {
			// A count, not entries: the most there can be, as it does not compare each item with the site.
			$extra['deleted_total'] = count( $deleted ) < $removed_limit ? count( $deleted ) : max( count( $deleted ), $this->jobs->removed_item_count( $removed_ids ) );
		}

		return $extra + array(
			'checkpoints'       => $checkpoints,
			'deleted'           => $deleted,
			'deployments'       => $jobs,
			'settings'          => RecoverySettings::load()->to_array(),
			'open'              => $this->open_recovery_jobs(),
			'checkpoint_reset'  => self::reset_summary( $reset ),
			'checkpoint_notice' => CheckpointReset::notice(),
			'cancelled'         => $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::CANCELLED ) ),
		);
	}

	/**
	 * What History says about the one time undo storage reset.
	 *
	 * @param Job|null $reset The reset job, or null when none is pending.
	 * @return array<string, mixed>|null
	 */
	private static function reset_summary( ?Job $reset ): ?array {
		return null === $reset ? null : array(
			'job_id'  => $reset->id,
			'status'  => $reset->status,
			'waiting' => (string) ( $reset->metrics['waiting'] ?? '' ),
			'error'   => JobStatus::FAILED === $reset->status ? $reset->error . ' ' . (string) ( $reset->metrics['error'] ?? '' ) : '',
		);
	}

	/**
	 * Whether every entry of a pull or push is already as it was before it. An entry that could not be
	 * read, whose copy is gone or that was edited since is not: Undo stays offered for it. A new
	 * product that stays is not either, so History never calls a pull undone while its product is there.
	 *
	 * @param list<array<string, mixed>> $entries Checkpoint entries with their states.
	 */
	public static function all_restored( array $entries ): bool {
		if ( array() === $entries || count( $entries ) > 500 ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( 'restored' !== (string) ( $entry['state'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * After an undo ended, record on its pull or push that nothing is left to undo.
	 *
	 * @param Job $deployment Pull or push.
	 */
	private function mark_undone( Job $deployment ): void {
		try {
			// More than 500 entries are not compared with the site one by one: what the finished undos put back decides.
			$entries = $this->checkpoint( $deployment->id, '', 501 )['entries'];
			if ( count( $entries ) > 500 ? ! $this->deployments->undone_as_a_whole( $deployment ) : ! self::all_restored( $entries ) ) {
				return;
			}
		} catch ( \Exception $e ) {
			return;
		}
		$fresh = $this->jobs->find( $deployment->id );
		if ( null !== $fresh ) {
			$fresh->metrics['undone'] = true;
			$this->jobs->save( $fresh );
		}
	}

	/**
	 * The History row of one pull or push, or null when it changed nothing and has no choices to list.
	 *
	 * @param Job                                                    $deployment Finished deployment.
	 * @param array<string, mixed>                                   $row        Its checkpoint row.
	 * @param array<string, int>                                     $unapplied  Its unapplied counts.
	 * @param array<int, array<Job>>                                 $rollbacks  Finished undos by pair, read once for each pair and added to here.
	 * @param array<int, array<Job>>                                 $partials   Partly finished undos by pair, read once for each pair and added to here.
	 * @param array{count: int, names: list<string>, more: int}|null $changes What it changed, when the page read that for all rows.
	 * @return array<string, mixed>|null
	 * @throws Unanswered When the database did not answer what the row says.
	 */
	private function listed_row( Job $deployment, array $row, array $unapplied, array &$rollbacks, array &$partials, ?array $changes = null ): ?array {
		$changes = $changes ?? $this->changes_of( $deployment );
		// A pull or push of only Keep choices changed nothing, but the person made those choices: it is listed with them.
		$choices = isset( $deployment->metrics['shown'] ) && is_array( $deployment->metrics['shown'] ) ? (int) ( $deployment->metrics['shown']['choices'] ?? 0 ) : 0;
		if ( 0 === $changes['count'] && array() === $unapplied && $choices < 1 ) {
			return null;
		}
		if ( ! isset( $rollbacks[ $deployment->pair_id ] ) ) {
			// Read the finished undos of a pair once per page, not once per row.
			$rollbacks[ $deployment->pair_id ] = $this->deployments->finished_rollbacks( $deployment->pair_id );
		}
		$undone = $this->deployments->fully_undone( $deployment, $rollbacks[ $deployment->pair_id ] );
		// Written when an undo finishes and found nothing left to undo (mark_undone()), so History never works it out again.
		$undone = $undone || ! empty( $deployment->metrics['undone'] );
		if ( ! isset( $partials[ $deployment->pair_id ] ) ) {
			// Read once per pair. A row where everything is back may still say that some of it is not whole.
			$partials[ $deployment->pair_id ] = $this->deployments->partial_rollbacks( $deployment->pair_id );
		}
		$partial = $undone && ! $this->deployments->undone_incomplete( $deployment->id, $rollbacks[ $deployment->pair_id ], $partials[ $deployment->pair_id ] ) ? null : $this->deployments->partial_undo( $deployment->id, $deployment->pair_id, array_merge( $partials[ $deployment->pair_id ], $rollbacks[ $deployment->pair_id ] ) );
		$gone    = $this->site_gone( $deployment->pair_id );
		return self::checkpoint_row( $deployment, $row ) + ( null === $partial ? array() : array( 'partial_undo' => $partial ) ) + ( $gone ? array( 'gone' => true ) : array() ) + array(
			'undo_available' => ! $gone && $this->undo_available( $deployment ),
			'undone'         => $undone,
			'changed'        => $changes['count'],
			'choices'        => $choices,
			'changes'        => $changes,
			'unapplied'      => $unapplied,
			'failures'       => array() === $unapplied ? array() : $this->failures( $deployment ),
		);
	}

	/**
	 * What one pull or push changed. A question the database refuses is never taken for "it changed nothing",
	 * which would leave the row and its Undo out of History without a word.
	 *
	 * @param Job $deployment Finished deployment.
	 * @return array{count: int, names: list<string>, more: int}
	 * @throws Unanswered When the database did not answer.
	 */
	private function changes_of( Job $deployment ): array {
		$changes = Answered::by(
			function () use ( $deployment ): ?array {
				$read = $this->deployments->real_changes( $deployment );
				return $read['count'] > 0 ? $read : null;
			}
		);
		return $changes ?? array(
			'count' => 0,
			'names' => array(),
			'more'  => 0,
		);
	}

	/**
	 * Whether the staging site of a row was removed. A question the database refuses is never taken for a removal.
	 *
	 * @param int $pair_id Pair ID, or 0 for a row without one.
	 * @throws Unanswered When the database did not answer.
	 */
	private function site_gone( int $pair_id ): bool {
		return $pair_id > 0 && ! Answered::by(
			function () use ( $pair_id ): bool {
				return $this->deployments->pair_exists( $pair_id );
			}
		);
	}

	/**
	 * What the Undo page of one pull, push or update on staging needs: only that row, in the shape of history_overview().
	 *
	 * It reads no other checkpoint and builds no removed list. It settles an overdue update on staging and
	 * registers the one time storage reset as the full page does, and holds the same notices and open jobs.
	 *
	 * @param int $deployment_id Deployment job ID.
	 * @return array<string, mixed>
	 * @throws Refusal When it is not listed in History, or has expired.
	 */
	public function history_row_overview( int $deployment_id ): array {
		$this->fresh_reads();
		// An update staging never finished settles now, so a row opened by its address is there.
		$this->deployments->settle_staging_updates( 5 );
		$this->staging->reuse_sites( true );
		try {
			// Both are cheap: the reset notices and the open jobs are the same as on the full page.
			$reset      = $this->ensure_resets();
			$deployment = $this->deployments->job( $deployment_id );
			$rollbacks  = array();
			$listed     = null;
			if ( null !== $deployment && DeploymentService::STAGING_UPDATE === $deployment->job_type && in_array( $deployment->status, array( JobStatus::COMPLETED, JobStatus::FAILED ), true ) ) {
				try {
					$listed = $this->folder_row_of( $deployment, $rollbacks );
				} catch ( Unanswered $e ) {
					$listed = $this->unreadable_row( $deployment, self::folder_row( $deployment, 0 ), $e );
				}
			} elseif ( null !== $deployment && self::undoable( $deployment ) ) {
				$row = $this->checkpoints->get( $deployment_id );
				if ( null !== $row ) {
					$unapplied = $this->jobs->unapplied_counts_many( array( $deployment_id ) );
					$partials  = array();
					try {
						$listed = $this->listed_row( $deployment, $row, $unapplied[ $deployment_id ] ?? array(), $rollbacks, $partials );
					} catch ( Unanswered $e ) {
						// Never "expired" for a row the database did not answer about.
						$listed = $this->unreadable_row( $deployment, $row, $e );
					}
				}
			}
			if ( null === $listed ) {
				throw new Refusal( __( 'This safety copy does not exist or has expired.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return array(
				'checkpoints'       => array( $listed ),
				'deleted'           => array(),
				'deployments'       => array( $deployment_id => $deployment ),
				'settings'          => RecoverySettings::load()->to_array(),
				'open'              => $this->open_recovery_jobs(),
				'checkpoint_reset'  => self::reset_summary( $reset ),
				'checkpoint_notice' => CheckpointReset::notice(),
				'cancelled'         => array(),
			);
		} finally {
			$this->staging->reuse_sites( false );
			$this->fresh_reads();
		}
	}

	/**
	 * The updates staging made, which History lists with Undo from their snapshot. They have no checkpoint pack.
	 *
	 * @param array<int, Job> $jobs    Deployment jobs of the page, which this adds to.
	 * @param int             $pair_id Only the updates of this staging site, or 0 for every staging site.
	 * @return list<array<string, mixed>>
	 */
	private function folder_rows( array &$jobs, int $pair_id = 0 ): array {
		$rows      = array();
		$rollbacks = array();
		foreach ( $this->jobs->latest( array( DeploymentService::STAGING_UPDATE ), array( JobStatus::COMPLETED, JobStatus::FAILED ), $pair_id, 20 ) as $update ) {
			try {
				$row = $this->folder_row_of( $update, $rollbacks );
			} catch ( \Throwable $e ) {
				$row = $this->unreadable_row( $update, self::folder_row( $update, 0 ), $e );
			}
			if ( null !== $row ) {
				$jobs[ $update->id ] = $update;
				$rows[]              = $row;
			}
		}
		return $rows;
	}

	/**
	 * The name of a staging site, a removed one too: the name it had when it was removed.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function staging_site_name( int $pair_id ): string {
		$deployments = $this->deployments;
		$sites       = new \StageBridge\Staging\StagingSites(
			$this->staging,
			$this->jobs,
			static function () use ( $deployments ): DeploymentService {
				return $deployments;
			}
		);
		return $sites->name( $pair_id );
	}

	/**
	 * The finished same host staging sites of this live site, the ones Home shows. History names its rows by them.
	 *
	 * @return list<\StageBridge\Staging\Pair>
	 */
	public function staging_sites(): array {
		$pairs = array();
		foreach ( $this->staging->pairs() as $pair ) {
			if ( \StageBridge\Staging\Pair::ROLE_LIVE === $pair->role && $pair->same_host && \StageBridge\Staging\Pair::STATUS_ACTIVE === $pair->status ) {
				$pairs[] = $pair;
			}
		}
		return $pairs;
	}

	/**
	 * Why a staging site of this live site cannot be reached, or null when every one can.
	 *
	 * History shows a notice with the way to Reconnect instead of failing on rows that need staging.
	 */
	public function unreachable_staging(): ?string {
		$all = $this->unreachable_pairs();
		return array() === $all ? null : $all[0]['problem'];
	}

	/**
	 * Every staging site of this live site that cannot be reached, with why, and how many staging sites live has.
	 *
	 * History shows one notice for each, naming it when live has several.
	 *
	 * @return list<array{pair: \StageBridge\Staging\Pair, problem: string, of: int}>
	 */
	public function unreachable_pairs(): array {
		$pairs = $this->staging_sites();
		$found = array();
		foreach ( $pairs as $pair ) {
			$problem = $this->staging->problem_of( $pair );
			if ( null !== $problem ) {
				$found[] = array(
					'pair'    => $pair,
					'problem' => $problem,
					'of'      => count( $pairs ),
				);
			}
		}
		return $found;
	}

	/**
	 * A History row for an entry that could not be built: it says so, offers no Undo, and the error is logged for administrators.
	 *
	 * @param Job                  $job Deployment or staging update job.
	 * @param array<string, mixed> $row Its checkpoint row.
	 * @param \Throwable           $e   What went wrong.
	 * @return array<string, mixed>
	 */
	private function unreadable_row( Job $job, array $row, \Throwable $e ): array {
		\StageBridge\DebugLog::write( sprintf( 'StageBridge could not read History entry %d (%s).', $job->id, get_class( $e ) ) );
		return self::checkpoint_row( $job, $row + array( 'expires_at' => 0 ) ) + array(
			'unreadable'     => true,
			'undo_available' => false,
			'undone'         => false,
			'changed'        => 0,
			'choices'        => 0,
			'changes'        => array(
				'count' => 0,
				'names' => array(),
				'more'  => 0,
			),
			'unapplied'      => array(),
			'failures'       => array(),
		);
	}

	/**
	 * The History row of one update staging made, or null when it changed nothing or has no snapshot.
	 *
	 * @param Job                    $update    Finished staging update job.
	 * @param array<int, array<Job>> $rollbacks Finished undos by pair, read once for each pair and added to here.
	 * @return array<string, mixed>|null
	 */
	private function folder_row_of( Job $update, array &$rollbacks ): ?array {
		if ( empty( $update->scope['snapshot'] ) || (int) ( $update->metrics['staging_update']['changed'] ?? 0 ) < 1 ) {
			return null;
		}
		if ( ! isset( $rollbacks[ $update->pair_id ] ) ) {
			$rollbacks[ $update->pair_id ] = $this->deployments->finished_rollbacks( $update->pair_id );
		}
		// Asked first: it stops when the database does not answer, which the state below would take for a removed staging site.
		$this->site_gone( $update->pair_id );
		$state = $this->deployments->staging_undo_state( $update );
		return self::checkpoint_row( $update, self::folder_row( $update, $this->folder_expiry( $update ) ) ) + ( 'gone' === $state ? array( 'gone' => true ) : array() ) + array(
			'undo_available' => 'ok' === $state,
			'undone'         => $this->deployments->fully_undone( $update, $rollbacks[ $update->pair_id ] ),
			'changed'        => 1,
			'choices'        => 0,
			'changes'        => $this->deployments->real_changes( $update ),
			'unapplied'      => array(),
			'failures'       => array(),
		);
	}

	/**
	 * What the Full backups tab lists: restore points and their storage. It reads no checkpoints.
	 *
	 * @return array<string, mixed>
	 */
	public function backups_overview(): array {
		$this->fresh_reads();
		$this->ensure_resets();
		return $this->restore_point_overview() + array( 'open' => $this->open_recovery_jobs() );
	}

	/**
	 * Restore points, their storage and the restore storage reset.
	 *
	 * @return array<string, mixed>
	 */
	private function restore_point_overview(): array {
		$settings = RecoverySettings::load();
		$storage  = $this->files->storage();
		$points   = $this->points->all();
		try {
			// One grouped query: after a delete, the backup that keeps the shared data on disk now counts it.
			$held = array() === $points ? array() : $this->points->held_bytes();
		} catch ( Packed\DatabaseUnavailable $e ) {
			$held = null;
		}
		try {
			$tries = $this->stopped_restores();
			$back  = $this->ways_back( $tries );
			$tried = self::tried( $tries );
		} catch ( Packed\DatabaseUnavailable $e ) {
			$back  = array();
			$tried = array();
		}
		$described = array();
		foreach ( $points as $point ) {
			$row = $this->describe_point( $point );
			if ( null !== $held && 2 === ( $point['summary']['format'] ?? null ) && empty( $point['summary']['damage'] ) ) {
				$row['new_bytes'] = (int) ( $held[ (int) $point['id'] ] ?? 0 );
			}
			$id              = (int) $point['id'];
			$row['way_back'] = isset( $back[ $id ] ) ? ( $back[ $id ]['oldest'] ? 'oldest' : 'later' ) : '';
			$row['until']    = (int) ( $back[ $id ]['until'] ?? 0 );
			$row['tried']    = in_array( $id, $tried, true );
			$described[]     = $row;
		}
		return array(
			'restore_points' => $described,
			'settings'       => $settings->to_array(),
			'cleanup'        => (array) get_option( 'stagebridge_restore_point_cleanup', array() ),
			'storage_reset'  => $this->restore_reset->notice(),
			'storage_repair' => $this->restore_reset->repair(),
			'storage_retry'  => null !== $this->restore_reset->stopped(),
			'storage'        => array(
				'used'  => $storage->used(),
				'quota' => $settings->quota_bytes(),
			),
		);
	}

	/**
	 * The first administrator recovery read after an upgrade registers each one
	 * time reset; neither traverses anything here. Returns the undo storage reset job.
	 */
	private function ensure_resets(): ?Job {
		$this->restore_reset->ensure();
		return $this->checkpoint_reset()->ensure();
	}

	/**
	 * Open recovery jobs the screens offer to resume or review, a running storage reset first.
	 *
	 * @return list<Job>
	 */
	private function open_recovery_jobs(): array {
		$open = array();
		foreach ( $this->jobs->latest( self::JOB_TYPES, DeploymentService::OPEN, 0, 20 ) as $job ) {
			if ( Rollback::JOB_TYPE === $job->job_type && in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true )
				&& ! $this->checkpoints->review_holds( $job->scope, $job->created_at, RecoverySettings::retention() ) ) {
				continue;
			}
			if ( ! empty( $job->scope['parent'] ) ) {
				// Read with the others already, so a safety backup left behind ends here without a query of its own.
				$this->close_if_left( $job );
				continue;
			}
			if ( StorageReset::JOB_TYPE === $job->job_type ) {
				// The browser resumes the first open job: the reset goes first while it runs.
				array_unshift( $open, $job );
				continue;
			}
			if ( ! StorageReset::restore_ready() && in_array( $job->job_type, array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), true ) && ! StorageReset::is_current( $job ) ) {
				// Legacy restore work is never resumed; the reset stops it.
				continue;
			}
			$open[] = $job;
		}

		return $open;
	}

	/**
	 * One checkpoint with the state of every resource in it, or of one page of them.
	 *
	 * A page lists at most $limit entries from the position $after names (empty for the first page), and
	 * `next` names where the following page starts, null on the last page. Without a limit every entry is
	 * listed and `next` is null. Each page compares only its own entries with the site.
	 *
	 * @param int    $deployment_id Deployment job ID.
	 * @param string $after         Where the page starts: the `next` of the page before, or empty for the first page.
	 * @param int    $limit         Most entries, 0 for all.
	 * @return array{checkpoint: array<string, mixed>, entries: list<array<string, mixed>>, next: string|null}
	 * @throws Refusal When there is no checkpoint for the deployment, or it expired, or the position is not one a page gave.
	 */
	public function checkpoint( int $deployment_id, string $after = '', int $limit = 0 ): array {
		if ( '' !== $after && 1 !== preg_match( '/^[0-9]{1,10}\.[0-9]{1,19}$/D', $after ) ) {
			throw new Refusal( __( 'This page of the list does not exist.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->staging->reuse_sites( true );
		try {
			return $this->read_checkpoint( $deployment_id, $after, max( 0, $limit ) );
		} finally {
			$this->staging->reuse_sites( false );
			$this->fresh_reads();
		}
	}

	/**
	 * One checkpoint with its entries, read while the sites of each pair are read once.
	 *
	 * @param int    $deployment_id Deployment job ID.
	 * @param string $after         Where the page starts, empty for the first.
	 * @param int    $limit         Most entries, 0 for all.
	 * @return array{checkpoint: array<string, mixed>, entries: list<array<string, mixed>>, next: string|null}
	 * @throws Refusal When there is nothing to undo.
	 */
	private function read_checkpoint( int $deployment_id, string $after, int $limit ): array {
		$this->fresh_reads();
		$folder = $this->deployments->job( $deployment_id );
		if ( null !== $folder && DeploymentService::STAGING_UPDATE === $folder->job_type ) {
			return $this->folder_checkpoint( $folder ) + array( 'next' => null );
		}
		list( $deployment, $row ) = $this->checkpointed( $deployment_id );
		$position                 = '' === $after ? array( -1, 0 ) : array_map( 'intval', explode( '.', $after, 2 ) );
		$page                     = $this->entries_from( $deployment, '', 0, $position[0], $position[1] ?? 0, $limit );
		return array(
			'checkpoint' => self::checkpoint_row( $deployment, $row ),
			'entries'    => $page['entries'],
			'next'       => $page['next'],
		);
	}

	/**
	 * What Undo of an update on staging offers: one item, the whole old folder.
	 *
	 * @param Job $update Staging update job.
	 * @return array{checkpoint: array<string, mixed>, entries: list<array<string, mixed>>}
	 * @throws Refusal When there is nothing to undo.
	 */
	private function folder_checkpoint( Job $update ): array {
		$state = $this->deployments->staging_undo_state( $update );
		if ( 'none' === $state ) {
			throw new Refusal( __( 'This safety copy does not exist or has expired.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return array(
			'checkpoint' => self::checkpoint_row( $update, self::folder_row( $update, $this->folder_expiry( $update ) ) ),
			'entries'    => array(
				array(
					'uuid'   => self::folder_uuid( $update ),
					'type'   => FileAdapter::TYPE,
					'action' => Rollback::RESTORE,
					'label'  => self::folder_label( $update ),
					'key'    => (string) ( $update->scope['package'] ?? '' ),
					'state'  => 'ok' === $state ? 'restorable' : 'unavailable',
					'reason' => 'ok' === $state ? '' : $this->folder_refusal( $update, $state ),
				),
			),
		);
	}

	/**
	 * When the snapshot of an update is removed, or 0 when it cannot be read, such as after its staging site was removed.
	 *
	 * @param Job $update Staging update job.
	 */
	private function folder_expiry( Job $update ): int {
		if ( ! $this->deployments->pair_exists( $update->pair_id ) ) {
			return 0;
		}
		try {
			return $this->deployments->folder_snapshot( $update->pair_id )->expires_at( (array) ( $update->scope['snapshot'] ?? array() ) );
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * The checkpoint row of an update on staging, which has no checkpoint pack.
	 *
	 * @param Job $update     Staging update job.
	 * @param int $expires_at When its snapshot is removed.
	 * @return array{job_id: int, pair_id: int, created_at: int, expires_at: int}
	 */
	private static function folder_row( Job $update, int $expires_at ): array {
		return array(
			'job_id'     => $update->id,
			'pair_id'    => $update->pair_id,
			// 0: the snapshot's deadline is kept with the snapshot, not counted from a checkpoint, so History shows the finish time.
			'created_at' => 0,
			'expires_at' => $expires_at,
		);
	}

	/**
	 * UUID of the one item Undo of an update offers.
	 *
	 * @param Job $update Staging update job.
	 */
	private static function folder_uuid( Job $update ): string {
		return Uuid::derive( $update->operation_id, 'folder' );
	}

	/**
	 * "Astra Pro 4.2 (the whole folder)", what Undo of an update puts back.
	 *
	 * @param Job $update Staging update job.
	 */
	public static function folder_label( Job $update ): string {
		$name = trim( (string) ( $update->scope['name'] ?? '' ) );
		$name = '' === $name ? (string) ( $update->scope['slug'] ?? '' ) : $name;
		$old  = trim( (string) ( $update->scope['old'] ?? '' ) );
		/* translators: 1: plugin or theme name, 2: its old version, such as "Astra Pro 4.2". */
		return sprintf( __( '%1$s (the whole folder)', 'stagebridge' ), trim( $name . ' ' . $old ) );
	}

	/** What History says of a row whose staging site was removed. */
	public static function gone_text(): string {
		return __( 'Cannot be undone: the staging site is gone.', 'stagebridge' );
	}

	/**
	 * Why Undo of an update cannot run.
	 *
	 * @param Job    $update Staging update job.
	 * @param string $state  newer, expired, gone or none.
	 */
	private function folder_refusal( Job $update, string $state ): string {
		if ( 'newer' === $state ) {
			$name = trim( (string) ( $update->scope['name'] ?? '' ) );
			/* translators: %s: plugin or theme name. */
			return sprintf( __( 'Undo the newer update of %s first.', 'stagebridge' ), '' === $name ? (string) ( $update->scope['slug'] ?? '' ) : $name );
		}
		if ( 'gone' === $state ) {
			return self::gone_text();
		}
		if ( 'expired' === $state ) {
			return __( 'The backup of this update is no longer kept, so it cannot be undone.', 'stagebridge' );
		}
		return __( 'This safety copy does not exist or has expired.', 'stagebridge' );
	}

	/**
	 * Plan a rollback of chosen resources of a checkpoint. It waits for review.
	 *
	 * Idempotent: the same operation ID returns the same job.
	 *
	 * @param int      $deployment_id Deployment job ID.
	 * @param string[] $uuids         Resources.
	 * @param string   $operation_id  Operation ID chosen by the browser.
	 * @throws Refusal When the checkpoint is gone, a value is invalid, another job of the pair is open, or a brief database problem stopped the planning (it can be tried again).
	 */
	public function start_rollback( int $deployment_id, array $uuids, string $operation_id ): Job {
		$this->deployments->require_not_reconnecting();
		$this->fresh_reads();
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new Refusal( __( 'The operation ID must be a UUID.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$existing = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( Rollback::JOB_TYPE !== $existing->job_type || (int) ( $existing->scope['deployment'] ?? 0 ) !== $deployment_id ) {
				throw new Refusal( __( 'The operation ID belongs to another job.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return $existing;
		}

		if ( ! CheckpointReset::ready() || ! StorageReset::restore_ready() ) {
			throw new Refusal( __( 'The one time undo storage reset has not finished. Undo is available when it has.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$deployment = $this->deployments->job( $deployment_id );
		if ( null !== $deployment ) {
			$this->deployments->require_no_removal( $deployment->pair_id );
		}
		if ( null !== $deployment && DeploymentService::STAGING_UPDATE === $deployment->job_type ) {
			return $this->plan_folder_rollback( $deployment, array_values( array_map( 'strval', $uuids ) ), $operation_id );
		}
		list( $deployment ) = $this->checkpointed( $deployment_id );
		$this->refuse_when_busy( $deployment->pair_id );

		$context = $this->context( $deployment );
		$this->label( $deployment, $context );
		try {
			// A large undo compares its items over several requests: the browser steps it until its review.
			return $this->note_unread( $this->rollback->plan( $context, $deployment, array_values( array_map( 'strval', $uuids ) ), $operation_id, RequestBudget::kernel() ) );
		} catch ( Packed\DatabaseUnavailable $e ) {
			throw new Refusal( self::retry_message(), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( CorruptRecoveryCopy $e ) {
			throw new Refusal( __( 'This undo cannot be approved because its kept copy is missing or has expired.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \InvalidArgumentException $e ) {
			throw new Refusal( __( 'Choose items from this safety copy.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Plan the Undo of an update on staging: the whole old folder comes back from its snapshot. It waits for review.
	 *
	 * Only the newest update of a folder can be undone, because a new snapshot of a folder replaces the older one.
	 *
	 * @param Job      $update       Staging update job.
	 * @param string[] $uuids        Items chosen.
	 * @param string   $operation_id Operation ID chosen by the browser.
	 * @throws Refusal When it cannot be undone.
	 */
	private function plan_folder_rollback( Job $update, array $uuids, string $operation_id ): Job {
		$this->refuse_when_busy( $update->pair_id );
		$this->staging->require_folder( $update->pair_id );
		$state = $this->deployments->staging_undo_state( $update );
		if ( 'ok' !== $state ) {
			throw new Refusal( $this->folder_refusal( $update, $state ), 'none' === $state ? Refusal::NOT_FOUND : Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$uuid = self::folder_uuid( $update );
		if ( array( $uuid ) !== $uuids ) {
			throw new Refusal( __( 'Choose items from this safety copy.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$job           = new Job( $operation_id, $update->pair_id, $update->direction, (int) $this->clock->now() );
		$job->job_type = Rollback::JOB_TYPE;
		$job->phase    = 'review';
		$job->status   = JobStatus::REVIEW;
		$job->scope    = array(
			'deployment' => $update->id,
			'uuids'      => array( $uuid ),
			'folder'     => true,
			'kind'       => 'theme' === (string) ( $update->scope['kind'] ?? '' ) ? 'theme' : 'plugin',
		);
		$job           = $this->jobs->create( $job );
		$this->jobs->add_item(
			new JobItem(
				$job->id,
				Uuid::derive( $operation_id, 'folder' ),
				$uuid,
				FileAdapter::TYPE,
				Action::UPDATE,
				ItemStatus::PENDING,
				1,
				array(
					'rollback'        => Rollback::RESTORE,
					'label'           => self::folder_label( $update ),
					'destination_key' => (string) ( $update->scope['package'] ?? '' ),
				)
			)
		);
		return $job;
	}

	/**
	 * Whether a planned undo the person already confirmed may run without its review page.
	 *
	 * Only when the fresh plan waits for review and every item simply goes
	 * back: nothing changed since the push or pull, nothing is blocked, failed
	 * or skipped, nothing has to be made again (the review says what that can
	 * lack), and no item or the job carries a note. Approval still checks
	 * every item's current fingerprint again before it changes anything.
	 *
	 * @param Job $job Rollback job.
	 */
	public function auto_runnable( Job $job ): bool {
		if ( Rollback::JOB_TYPE !== $job->job_type || JobStatus::REVIEW !== $job->status || array() !== (array) ( $job->metrics['warnings'] ?? array() ) ) {
			return false;
		}
		$any = false;
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			$any = true;
			if ( ItemStatus::PENDING !== $item->status || '' !== $item->conflict_type || '' !== $item->error || '' !== (string) $item->plan_string( 'blocked' ) || array() !== (array) ( $item->plan['warnings'] ?? array() ) || ! empty( $item->plan['notes'] ) || ! empty( $item->plan[ CheckpointEntry::MAKES_AGAIN ] ) ) {
				return false;
			}
		}
		return $any;
	}

	/**
	 * Items of a rollback, for its review.
	 *
	 * @param int $job_id Rollback job ID.
	 * @return list<array<string, mixed>>
	 * @throws Refusal When there is no such rollback.
	 */
	public function rollback_items( int $job_id ): array {
		return $this->rollback_page( $job_id, '', 0 )['items'];
	}

	/**
	 * Items of a rollback in run order, all or one page of them, for its review.
	 *
	 * @param int    $job_id Rollback job ID.
	 * @param string $after  Where the page starts: the `next` of the page before, or empty for the first page.
	 * @param int    $limit  Most items, 0 for all.
	 * @return array{items: list<array<string, mixed>>, next: string|null} The items, and where the next page starts, null on the last.
	 * @throws Refusal When there is no such rollback, or the position is not one a page gave.
	 */
	public function rollback_page( int $job_id, string $after, int $limit ): array {
		if ( '' !== $after && 1 !== preg_match( '/^[0-9]{1,10}\.[0-9]{1,19}$/D', $after ) ) {
			throw new Refusal( __( 'This page of the list does not exist.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$job     = $this->typed( $job_id, Rollback::JOB_TYPE );
		$items   = array();
		$next    = null;
		$context = null;
		if ( empty( $job->scope['folder'] ) ) {
			try {
				$source  = $this->deployments->job( (int) ( $job->scope['deployment'] ?? 0 ) );
				$context = null === $source ? null : $this->context( $source );
			} catch ( \Throwable $e ) {
				$context = null;
			}
		}
		$paths    = self::path_reader( $context );
		$position = '' === $after ? array( -1, 0 ) : array_map( 'intval', explode( '.', $after, 2 ) );
		$last     = null;
		// Read a page at a time: only the rows described so far are held.
		foreach ( $this->jobs->each_from( $job->id, $position[0], $position[1] ?? 0, false, $limit > 0 ? min( $limit + 1, 500 ) : 500 ) as $item ) {
			if ( $limit > 0 && count( $items ) >= $limit ) {
				$next = $last->seq . '.' . $last->id;
				break;
			}
			$described         = self::describe_item( $item );
			$described['path'] = FileAdapter::TYPE === $item->type ? $paths( $described['key'] ) : '';
			if ( $described['stays_private'] && '' !== $described['new_key'] && null !== $context ) {
				$waits                      = self::waits_as( $context, $item->type, $described['new_key'] );
				$described['stays_private'] = '' !== $waits;
				$described['waits_as']      = $waits;
			}
			$items[] = $described;
			$last    = $item;
		}
		return array(
			'items' => self::private_places( $this->private_uses( $job, $items ), $items ),
			'next'  => $next,
		);
	}

	/**
	 * How what an Undo made again still waits for a person: "private", or "draft" for one with a password. An empty text
	 * when it was published since, or deleted, so that nobody has to look at it.
	 *
	 * @param SyncContext $context Context of the deployment.
	 * @param string      $type    Resource type.
	 * @param string      $key     Its new local key.
	 */
	private static function waits_as( SyncContext $context, string $type, string $key ): string {
		try {
			$adapter = $context->destination()->adapter( $type );
			if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors || null === $adapter->fingerprint( $key ) ) {
				return '';
			}
			$payload = $adapter->export( $key );
			if ( null !== $adapter->closed_form( $payload ) ) {
				return '';
			}
			return 'draft' === ( $payload['status'] ?? '' ) ? 'draft' : 'private';
		} catch ( \Exception $e ) {
			// Not known now, so what the Undo did is said.
			return 'private';
		}
	}

	/**
	 * Where visitors come upon what an Undo keeps private. Read only when a listed item is.
	 *
	 * @param Job                        $job   Undo.
	 * @param list<array<string, mixed>> $items Described items.
	 * @return array<string, list<array{as: string, name: string, key: string}>>
	 */
	private function private_uses( Job $job, array $items ): array {
		if ( array() === array_filter( array_column( $items, 'stays_private' ) ) ) {
			return array();
		}
		try {
			return $this->rollback->uses_of_private( $job );
		} catch ( \Exception $e ) {
			// Only a help: without it the review still says that visitors do not find it.
			return array();
		}
	}

	/**
	 * Say on each item that stays private where visitors come upon it.
	 *
	 * @param array<string, list<array{as: string, name: string, key: string}>> $uses  Uses by UUID.
	 * @param list<array<string, mixed>>                                        $items Described items.
	 * @return list<array<string, mixed>>
	 */
	private static function private_places( array $uses, array $items ): array {
		foreach ( $items as $index => $item ) {
			$own                            = $item['stays_private'] ? $uses[ (string) $item['uuid'] ] ?? array() : array();
			$items[ $index ]['private_use'] = \StageBridge\Kernel\Recovery\UsedByNow::in_words( $own, count( $own ) );
		}
		return $items;
	}

	/**
	 * Address of the screen where a person looks at a post an Undo made again, or an empty text.
	 *
	 * @param Job                  $rollback Undo.
	 * @param array<string, mixed> $item     Described item.
	 */
	public function edit_address( Job $rollback, array $item ): string {
		$source = $this->undone_job( $rollback );
		$id     = (int) ( $item['new_key'] ?? 0 );
		if ( null === $source || $id <= 0 ) {
			return '';
		}
		$screen = 'post.php?post=' . $id . '&action=edit';
		if ( SyncKernel::DIRECTION_PUSH === $source->direction ) {
			return admin_url( $screen );
		}
		foreach ( $this->staging_sites() as $pair ) {
			if ( $pair->id === $source->pair_id ) {
				return trailingslashit( $pair->peer_url ) . 'wp-admin/' . $screen;
			}
		}
		return '';
	}

	/**
	 * Turns the key of a file resource into its portable path, the way Undo does: a long path is kept under a hash.
	 *
	 * @param SyncContext|null $context Context of the deployment, when it can be read.
	 * @return \Closure(string): string The path, or an empty string when it cannot be known.
	 */
	private static function path_reader( ?SyncContext $context ): \Closure {
		$files = null === $context ? null : $context->destination()->adapters()->get( FileAdapter::TYPE );
		return static function ( string $key ) use ( $files ): string {
			if ( '' === $key ) {
				return '';
			}
			if ( $files instanceof FileAdapter ) {
				return (string) $files->path_of( $key );
			}
			return '#' === $key[0] ? '' : $key;
		};
	}

	/**
	 * Resolve a rollback conflict: restore anyway, or skip. Or publish what is made again at once, or keep it private.
	 *
	 * @param int    $job_id     Rollback job ID.
	 * @param string $uuid       Resource UUID.
	 * @param string $resolution Resolution.
	 * @return array<string, mixed> The resolved item.
	 * @throws Refusal When it cannot be resolved.
	 */
	public function resolve_rollback( int $job_id, string $uuid, string $resolution ): array {
		$job = $this->typed( $job_id, Rollback::JOB_TYPE );
		try {
			return self::describe_item( $this->rollback->resolve( $job->id, $uuid, $resolution ) );
		} catch ( \InvalidArgumentException $e ) {
			throw new Refusal( __( 'This conflict does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \LogicException $e ) {
			throw new Refusal( __( 'Conflicts can only be resolved while the undo waits for review.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Approve a reviewed rollback.
	 *
	 * @param int $job_id Rollback job ID.
	 * @throws Refusal When it is not waiting for review.
	 */
	public function approve_rollback( int $job_id ): Job {
		$this->fresh_reads();
		$job = $this->typed( $job_id, Rollback::JOB_TYPE );
		$this->deployments->require_no_removal( $job->pair_id );
		$this->deployments->require_no_full_restore();
		$update = ! empty( $job->scope['folder'] ) ? $this->deployments->job( (int) ( $job->scope['deployment'] ?? 0 ) ) : null;
		if ( null !== $update && DeploymentService::STAGING_UPDATE === $update->job_type ) {
			if ( JobStatus::REVIEW !== $job->status ) {
				throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$state = $this->deployments->staging_undo_state( $update );
			if ( 'ok' !== $state ) {
				throw new Refusal( $this->folder_refusal( $update, $state ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$rollback = $this->rollback;
			return $this->deployments->approve_alone(
				$job,
				static function ( Job $job ) use ( $rollback ): Job {
					return $rollback->approve( $job->id );
				}
			);
		}
		if ( in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true )
			&& ! $this->checkpoints->review_holds( $job->scope, $job->created_at, RecoverySettings::retention() ) ) {
			throw new Refusal( __( 'This safety copy does not exist or has expired.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		// A review holds its checkpoint only until its review deadline.
		list( $deployment ) = $this->checkpointed( (int) ( $job->scope['deployment'] ?? 0 ), true );
		$source             = $this->checkpoints->owner_by_uuid( Checkpoints::uuid( $deployment ) );
		if ( null !== $source ) {
			// The review hold admitted above keeps the whole source checkpoint, not selected copies.
			$this->copies->hold( $source->id );
		}
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			if ( ! in_array( $item->status, ItemStatus::RUNNABLE, true ) ) {
				continue;
			}
			$reference = $item->plan_string( 'checkpoint_ref' );
			if ( null !== $reference && ! $this->copy_available( $reference, $deployment ) ) {
				$this->copies->release_holds();
				throw new Refusal( __( 'This undo cannot be approved because its kept copy is missing or has expired.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		$this->copies->release_holds();
		// The rollback captures what it replaces into a private checkpoint on the same destination.
		$rollback    = $this->rollback;
		$checkpoints = $this->checkpoints;
		$job         = $this->deployments->approve_with_checkpoint(
			$job,
			CheckpointOwner::PURPOSE_RECOVERY,
			$this->deployments->destination_of( $deployment->pair_id, $deployment->direction ),
			static function ( Job $job ) use ( $rollback, $checkpoints, $deployment ): Job {
				// Rechecked under catalog admission, which cleanup takes before it marks an owner deleting.
				$source = $checkpoints->owner_by_uuid( Checkpoints::uuid( $deployment ) );
				if ( null === $source || ! $source->public_undo() || ! $checkpoints->review_holds( $job->scope, $job->created_at, RecoverySettings::retention() ) ) {
					throw new Refusal( __( 'This safety copy does not exist or has expired.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return $rollback->approve( $job->id );
			}
		);
		if ( JobStatus::READY !== $job->status ) {
			throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $job;
	}

	/**
	 * Cancel a rollback before approval. Nothing was changed.
	 *
	 * A person who cancels an undo that is still comparing does not wait for the request comparing it. Work
	 * StageBridge cancels by itself (another change starting, staging being removed) waits for it, as before.
	 *
	 * @param int    $job_id         Rollback job ID.
	 * @param string $reason         Why it was cancelled, shown in History.
	 * @param bool   $wait_for_lease Whether an undo that is still comparing waits for the request comparing it.
	 * @throws Refusal When it was approved or has finished already, or another request is working on it.
	 */
	public function cancel_rollback( int $job_id, string $reason = '', bool $wait_for_lease = true ): Job {
		$job = $this->typed( $job_id, Rollback::JOB_TYPE );
		try {
			$cancelled = $this->rollback->cancel( $job->id, $reason, $wait_for_lease );
		} catch ( \LogicException $e ) {
			if ( Rollback::CANCEL_BUSY === $e->getCode() ) {
				$message = __( 'Another request is working on this undo right now. Try again in a moment.', 'stagebridge' );
			} elseif ( Rollback::CANCEL_APPROVED === $e->getCode() ) {
				$message = __( 'This undo was approved already, so it can no longer be cancelled.', 'stagebridge' );
			} else {
				$message = __( 'This undo has finished, so it can no longer be cancelled.', 'stagebridge' );
			}
			throw new Refusal( $message, Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->deployments->clean_up_cancelled( $cancelled );
		return $cancelled;
	}

	/**
	 * Start a restore point. It is made in the following step() calls.
	 *
	 * @param string[] $parts        Parts.
	 * @param string   $label        Label.
	 * @param string   $operation_id Operation ID chosen by the browser.
	 * @throws Refusal When a value is invalid or a restore is in progress.
	 */
	public function start_restore_point( array $parts, string $label, string $operation_id ): Job {
		$this->deployments->require_not_reconnecting();
		$parts = self::valid_parts( $parts );
		if ( ! Uuid::is_valid( $operation_id ) || array() === $parts ) {
			throw new Refusal( __( 'Choose at least one part of the site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$existing = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( RestorePoints::JOB_CREATE !== $existing->job_type ) {
				throw new Refusal( __( 'The operation ID belongs to another job.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return $existing;
		}
		$this->refuse_on_multisite();
		$this->refuse_during_reset();
		$this->close_left_points();
		if ( array() !== $this->jobs->latest( array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 ) ) {
			throw new Refusal( __( 'Another full backup is being made or restored. Wait until it has finished.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		if ( '' === trim( $label ) ) {
			/* translators: %s: date and time. */
			$label = sprintf( __( 'Full backup of %s', 'stagebridge' ), wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) $this->clock->now() ) );
		}
		return $this->create_point_job( $parts, $label, $operation_id, 0 );
	}

	/**
	 * Cancel a backup that is being made (browser test 2026-11-17, issues 2 and 3).
	 *
	 * The request is recorded first, so a step that works on the backup right now stops it at
	 * its next request. When no request works on it, it is stopped here at once. Either way its
	 * restore point is marked failed, its staged work rows are removed by the bounded failure
	 * clean up in the following steps, and then the point and the pack files only it used are
	 * removed inside protected storage. Packs an earlier backup shares are kept.
	 *
	 * @param int $job_id Restore point job ID.
	 * @throws Refusal When there is no such backup, it is part of a full restore, it is no longer being made, or the
	 *                 request could not be recorded.
	 */
	public function cancel_restore_point( int $job_id ): Job {
		$this->fresh_reads();
		$job = $this->typed( $job_id, RestorePoints::JOB_CREATE );
		if ( ! empty( $job->scope['parent'] ) ) {
			throw new Refusal( __( 'This backup is part of a full restore and stops with it.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$row = $this->points->for_job( $job->id );
		if ( ! in_array( $job->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) || ( null !== $row && RestorePoints::STATUS_COMPLETE === $row['status'] ) ) {
			throw new Refusal( __( 'This backup is not being made any more, so there is nothing to cancel.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$leases = WpdbLeaseStore::for_schema( $this->wpdb, $this->schema );
		$key    = self::CANCEL_KEY . $job->id;
		if ( null === $leases->holder( $key ) && ! $leases->insert( $key, Uuid::v4(), $job->id, (int) $this->clock->now() + DAY_IN_SECONDS ) && ! $this->cancel_requested( $job ) ) {
			// Not recorded, so a request that works on the backup would never hear of it.
			throw new Refusal( self::retry_message(), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		// Nothing from an earlier request of this service is reused: the save goes through this request's guard.
		$this->builders     = array();
		$this->pending_jobs = array();
		try {
			$guard = $this->open_guard( $job );
		} catch ( \StageBridge\Storage\Packs\WriterBusy | \StageBridge\Storage\Packs\RowChanged $busy ) {
			// A request works on it now: it stops the backup at the start of its next request.
			return $job;
		}
		try {
			$job->cursor = $guard->cursor();
			$this->apply_cancel( $job );
		} catch ( \Exception $e ) {
			// Another request was faster, or a write failed. The recorded request still stops it at its next step.
			return $this->jobs->find( $job->id ) ?? $job;
		} finally {
			$guard->close();
			unset( $this->guards[ $job->id ] );
		}
		return $this->jobs->find( $job->id ) ?? $job;
	}

	/**
	 * Whether someone asked to cancel this backup. One lease row read, once per request.
	 *
	 * @param Job $job Restore point job.
	 */
	private function cancel_requested( Job $job ): bool {
		return RestorePoints::JOB_CREATE === $job->job_type && empty( $job->scope['parent'] )
			&& null !== WpdbLeaseStore::for_schema( $this->wpdb, $this->schema )->holder( self::CANCEL_KEY . $job->id );
	}

	/**
	 * Turn a guarded backup into its failure clean up, marked as cancelled by a person.
	 *
	 * @param Job $job Guarded restore point job.
	 */
	private function apply_cancel( Job $job ): void {
		if ( isset( $this->guards[ $job->id ] ) ) {
			$this->guards[ $job->id ]->let_space_go();
		}
		if ( 'cleanup_failed' === $job->phase ) {
			// Already stopping, cancelled or failed: its clean up runs anyway, and a failure keeps its own reason.
			$this->forget_cancel( $job );
			return;
		}
		$row = $this->points->for_job( $job->id );
		if ( null !== $row && RestorePoints::STATUS_COMPLETE === $row['status'] ) {
			// It finished while the request was on its way: keep the finished backup.
			$this->forget_cancel( $job );
			return;
		}
		if ( null !== $row ) {
			$this->points->fail( (int) $row['id'] );
		}
		if ( JobStatus::READY === $job->status ) {
			$job->status     = JobStatus::RUNNING;
			$job->started_at = (int) $this->clock->now();
		}
		$job->metrics['cancelled']         = true;
		$job->metrics['error_user_facing'] = true;
		$job->error                        = __( 'You cancelled this backup. Nothing on the site was changed.', 'stagebridge' );
		$job->phase                        = 'cleanup_failed';
		$this->give_up_builder( $job );
		$this->save_guarded( $job );
	}

	/**
	 * Remove the recorded cancel request of a backup.
	 *
	 * @param Job $job Restore point job.
	 */
	private function forget_cancel( Job $job ): void {
		$leases = WpdbLeaseStore::for_schema( $this->wpdb, $this->schema );
		$holder = $leases->holder( self::CANCEL_KEY . $job->id );
		if ( null !== $holder ) {
			$leases->delete( self::CANCEL_KEY . $job->id, $holder['owner'] );
		}
	}

	/**
	 * After a cancelled backup stopped: remove its failed restore point, then the pack files nothing uses any more.
	 *
	 * @param Job $job Cancelled restore point job.
	 */
	private function remove_cancelled_point( Job $job ): void {
		$this->forget_cancel( $job );
		try {
			$row = $this->points->for_job( $job->id );
			if ( null !== $row && RestorePoints::STATUS_FAILED === $row['status'] ) {
				$this->points->delete_unless_held( (int) $row['id'] );
			}
			if ( array() === $this->jobs->latest( array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 ) ) {
				$this->sweep_points();
			}
		} catch ( \RuntimeException $e ) {
			// The next clean up removes what is left; the cancel itself is done.
			return;
		}
	}

	/**
	 * Start restoring a restore point. Verification runs first, then a safety
	 * restore point of the current state, then the restore.
	 *
	 * @param int      $id           Restore point row ID.
	 * @param string[] $parts        Parts to restore.
	 * @param string   $operation_id Operation ID chosen by the browser.
	 * @param bool     $accept_missing_rows Whether the person was told that the backup may lack rows and wants it anyway.
	 * @throws Refusal When it cannot start.
	 */
	public function start_full_restore( int $id, array $parts, string $operation_id, bool $accept_missing_rows = false ): Job {
		$this->deployments->require_not_reconnecting();
		$parts = self::valid_parts( $parts );
		if ( ! Uuid::is_valid( $operation_id ) || array() === $parts ) {
			throw new Refusal( __( 'Choose at least one part of the site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$existing = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( RestorePoints::JOB_RESTORE !== $existing->job_type || (int) ( $existing->scope['restore_point'] ?? 0 ) !== $id ) {
				throw new Refusal( __( 'The operation ID belongs to another job.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return $existing;
		}
		$point = $this->points->get( $id );
		if ( null === $point || RestorePoints::STATUS_COMPLETE !== $point['status'] || StorageReset::FORMAT !== ( $point['summary']['format'] ?? null ) ) {
			throw new Refusal( __( 'This full backup does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->refuse_on_multisite();
		$this->refuse_during_reset();
		$this->close_left_points();
		// An update staging never finished settles now. Otherwise a restore would wait for it as for an open job.
		$this->deployments->settle_staging_updates( 5 );
		$this->checkpoints->cancel_expired_reviews( $this->rollback );
		if ( array() !== $this->open_job( array( Rollback::JOB_TYPE ), array( JobStatus::REVIEW ) ) ) {
			throw new Refusal( __( 'An undo is waiting for review in History. Finish or cancel it first.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		foreach ( $this->open_job( array( StagingService::JOB_PROVISION, StagingService::JOB_REMOVE ), DeploymentService::OPEN ) as $work ) {
			$message = StagingService::JOB_REMOVE === $work->job_type
				? __( 'A staging site is being removed. Let that finish, then start the restore.', 'stagebridge' )
				: __( 'A staging site is being made. Let that finish, or clean it up, then start the restore.', 'stagebridge' );
			throw new Refusal( $message, Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( $this->recovery_busy() ) {
			throw new Refusal( __( 'Another job is in progress. Finish or cancel every push, pull, undo and full backup first.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		foreach ( $this->jobs->latest( DeploymentService::JOB_TYPES, array( JobStatus::PLANNING, JobStatus::REVIEW ), 0, PHP_INT_MAX ) as $check ) {
			try {
				$this->deployments->cancel( $check->id );
			} catch ( Refusal $e ) {
				// Recheck below: a lease owner may have just finished planning or approved.
				continue;
			}
		}
		if ( $this->recovery_busy() || array() !== $this->open_job( DeploymentService::JOB_TYPES, array( JobStatus::PLANNING, JobStatus::REVIEW ) ) ) {
			throw new Refusal( __( 'Another job is in progress. Finish or cancel every push, pull, undo and full backup first.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$job           = new Job( $operation_id, 0, '', (int) $this->clock->now() );
		$job->job_type = RestorePoints::JOB_RESTORE;
		$job->status   = JobStatus::READY;
		$job->phase    = 'verify';
		$job->scope    = array(
			'restore_point'  => $id,
			'parts'          => $parts,
			'label'          => (string) ( $point['summary']['label'] ?? '' ),
			'base_label'     => $this->base_label_of( $point ),
			'user'           => get_current_user_id(),
			'storage_format' => StorageReset::FORMAT,
		);
		if ( $accept_missing_rows ) {
			$job->scope['accept_missing_rows'] = true;
		}
		$job->cursor = array( self::WORKED_KEY => (int) $this->clock->now() );
		$created     = $this->jobs->create( $job );
		OpenRestore::mark( $created );
		return $created;
	}

	/**
	 * Delete a restore point.
	 *
	 * @param int $id Restore point row ID.
	 * @throws Refusal When it does not exist, a restore uses it, or a brief database problem hides whether one does.
	 */
	public function delete_restore_point( int $id ): void {
		$point = $this->points->get( $id );
		// A complete point with a damaged summary that owns packs is a packed point and may be deleted.
		if ( null === $point || in_array( $point['status'], array( RestorePoints::STATUS_CREATING, RestorePoints::STATUS_UNAVAILABLE ), true ) || ( RestorePoints::STATUS_COMPLETE === $point['status'] && StorageReset::FORMAT !== ( $point['summary']['format'] ?? null ) && ! $this->points->owns_pack( $id ) ) ) {
			throw new Refusal( __( 'This full backup does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->refuse_during_reset();
		$shared = $this->shared_storage_note();
		if ( null !== $shared ) {
			throw new Refusal( $shared, Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$in_use = $this->restores_using();
		} catch ( Packed\DatabaseUnavailable $e ) {
			throw new Refusal( self::retry_message(), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( in_array( $id, $in_use, true ) ) {
			throw new Refusal( __( 'A restore is using this full backup. Wait until it has finished.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		// The download pin check is made again under catalogue admission, where pins are registered.
		$this->points->delete( $id );
		if ( array() === $this->jobs->latest( array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 ) ) {
			$this->sweep_points();
		}
	}

	/**
	 * Refuse, for good, a restore point build or full restore saved without its storage format.
	 *
	 * Such a job comes from an earlier version; it is stopped by the reset, never run, approved or retried.
	 *
	 * @param Job $job Job.
	 * @throws Refusal When it lacks the format.
	 */
	private function refuse_legacy( Job $job ): void {
		if ( in_array( $job->job_type, array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), true ) && ! StorageReset::is_current( $job ) ) {
			$this->restore_reset->ensure();
			throw new Refusal( __( 'This full backup job was started by an earlier version of StageBridge and cannot continue. Make a new backup or start the restore again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Record that an administrator checked the site, or recovered it from an independent backup,
	 * after a full restore of an earlier version stopped part way. The reset then continues.
	 *
	 * @param int $job_id Legacy full restore waiting for repair.
	 * @throws Refusal When no reset waits for that restore.
	 */
	public function acknowledge_reset_repair( int $job_id ): void {
		$this->restore_reset->acknowledge( $job_id, get_current_user_id() );
	}

	/**
	 * Start the next attempt of a stopped storage reset, on an administrator's request.
	 *
	 * @return int The open attempt's job ID, or 0 when the reset is finished.
	 */
	public function retry_restore_reset(): int {
		$job = $this->restore_reset->retry();
		return null === $job ? 0 : $job->id;
	}

	/**
	 * Refuse restore family writers and readers while the loose format reset is registered or pending.
	 *
	 * @throws Refusal While it is.
	 */
	private function refuse_during_reset(): void {
		$this->restore_reset->ensure();
		if ( ! StorageReset::restore_ready() ) {
			throw new Refusal( StorageReset::busy_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * A complete restore point as a downloadable package.
	 *
	 * @param int $id Restore point row ID.
	 * @throws Refusal When it does not exist or is damaged, or a brief database problem stopped it (it can be tried again).
	 */
	public function package( int $id ): BackupPackage {
		$point = $this->points->get( $id );
		if ( null !== $point && RestorePoints::STATUS_COMPLETE === $point['status'] && StorageReset::FORMAT === ( $point['summary']['format'] ?? null ) ) {
			$this->refuse_during_reset();
		}
		try {
			// Reading the root and pinning the point both read the restore index. The pin is
			// registered under catalogue admission before the package is returned.
			return new BackupPackage( $this->points, $id, $this->points->manifest( $id ) );
		} catch ( Packed\DatabaseUnavailable $e ) {
			// A failed read says nothing about the point: it is not damaged, and the download can be tried again.
			throw new Refusal( self::retry_message(), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \StageBridge\Storage\Packs\FilesUnavailable $e ) {
			throw new Refusal( self::unreadable_message(), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( Packed\FolderMoved $e ) {
			throw new Refusal( self::moved_message( $e ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( CorruptRecoveryCopy $e ) {
			// Includes a point deleted after its root was read but before its pin was admitted.
			throw new Refusal( __( 'This full backup does not exist or is damaged.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \StageBridge\Storage\Packs\WriterBusy $e ) {
			throw new Refusal( __( 'This full backup is busy, for example because it is being deleted. Try again in a minute.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Why a brief database problem stopped a request: nothing was changed or marked damaged, so the same request can be tried again.
	 */
	private static function retry_message(): string {
		return __( 'StageBridge could not read its records because of a temporary database problem. Nothing was changed. Try again in a moment.', 'stagebridge' );
	}

	/**
	 * Why a full backup whose files can't be read right now can't be used.
	 */
	private static function unreadable_message(): string {
		return __( 'StageBridge cannot read the files of this full backup right now. Check that its private folder in uploads is there and can be read, then try again.', 'stagebridge' );
	}

	/**
	 * Why a full backup made before the site's folder moved can't be used: its files are not here, or the folder is another site's.
	 *
	 * @param Packed\FolderMoved $e What stopped it.
	 */
	private static function moved_message( Packed\FolderMoved $e ): string {
		if ( Packed\FolderMoved::ANOTHER_SITE === $e->getCode() ) {
			return __( 'This full backup was made in another folder on the server, and the storage folder this site uses now belongs to another site. So StageBridge does not read it from there. It works again when this site uses its own uploads folder with the files in it.', 'stagebridge' );
		}
		return __( 'This full backup was made when the site was in another folder on the server, and its files are not in this site\'s storage folder. It works again when the files are back.', 'stagebridge' );
	}

	/**
	 * Files of a restore point by kind, for checks and tests.
	 *
	 * @param int $id Restore point row ID.
	 * @return array{manifests: list<string>, lists: list<string>, database: list<string>, blobs: list<string>}
	 */
	public function restore_point_files( int $id ): array {
		return $this->points->files( $id );
	}

	/**
	 * Save the retention settings.
	 *
	 * @param array<string, mixed> $values Values.
	 * @throws Refusal When existing expiry caps cannot be shortened.
	 */
	public function save_settings( array $values ): RecoverySettings {
		$settings = RecoverySettings::from_array( $values );
		if ( $settings->checkpoint_days() < RecoverySettings::load()->checkpoint_days() ) {
			// Serialized with checkpoint opening: a lowering and its shortened rows are saved before the setting.
			$shortened = $this->checkpoints->admitted(
				function () use ( $settings ): bool {
					return $this->checkpoints->shorten_retention( $settings->checkpoint_seconds() );
				}
			);
			if ( true !== $shortened ) {
				throw new Refusal( __( 'Undo and backups settings could not be saved. Please try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		$settings->save();
		return $settings;
	}

	/**
	 * How many full backups the saved settings no longer keep: the next clean-up removes them.
	 */
	public function expired_point_count(): int {
		if ( ! StorageReset::restore_ready() ) {
			return 0;
		}
		try {
			$keep = $this->saved_meanwhile();
		} catch ( Packed\DatabaseUnavailable $e ) {
			$keep = array(); // This is only a number on the screen. The clean up asks again, and removes nothing without an answer.
		}
		// Only the finished backups over the limit: not failed ones, and not those that are too old.
		return count( RestorePoints::over_limit( $this->points->all(), RecoverySettings::load()->restore_points(), $keep ) );
	}

	/**
	 * Seconds the browser should wait before it asks again about a job another request holds.
	 *
	 * @param int $job_id Job ID.
	 */
	public function retry_after( int $job_id ): int {
		$wait = $this->deployments->live_wait( $job_id );
		if ( $wait > 0 ) {
			return $wait;
		}
		$job = $this->jobs->find( $job_id );
		$at  = null === $job ? 0.0 : (float) ( $job->cursor['key_retry_at'] ?? 0 );
		if ( $at > $this->clock->now() ) {
			// Waiting before the next try at renaming keys: no lease is held, the job says when.
			return \StageBridge\Kernel\Leases\RetryHint::until( $at, (int) $this->clock->now() );
		}
		return $this->leases->retry_after( 'job:' . $job_id );
	}

	/**
	 * One request of work on a recovery job, with a fresh budget.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $owner  Coordinator token.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws Refusal When there is no such job.
	 */
	public function step( int $job_id, string $owner ): array {
		$this->fresh_reads();
		$job = $this->job( $job_id );
		if ( null === $job ) {
			throw new Refusal( __( 'This job does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( Rollback::JOB_TYPE === $job->job_type ) {
			return $this->rollback_step( $job, $owner );
		}
		if ( in_array( $job->job_type, array( CheckpointReset::JOB_TYPE, StorageReset::JOB_TYPE ), true ) && ! $this->storage_is_own() ) {
			// It removes every file of the old kind by its name, and those may be another site's.
			throw new Refusal( \StageBridge\Storage\StorageOwner::message( $this->files->storage()->base() ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( CheckpointReset::JOB_TYPE === $job->job_type ) {
			return $this->checkpoint_reset()->step( $job );
		}
		if ( StorageReset::JOB_TYPE === $job->job_type ) {
			return $this->restore_reset->step( $job );
		}
		$this->refuse_legacy( $job );
		if ( ! StorageReset::restore_ready() ) {
			// No restore family work runs while the reset is registered or pending.
			$this->restore_reset->ensure();
			throw new Refusal( StorageReset::busy_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! empty( $job->scope['parent'] ) ) {
			// A safety restore point only runs inside its full restore.
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}
		return $this->run( $job );
	}

	/**
	 * Whether live's private folder is known to be this site's. Nothing there is cleaned up or deleted otherwise.
	 *
	 * @param bool $search Whether to look for a copy of this site on the whole database server when the folder has no
	 *                     mark yet. That can take long on a crowded server, so a step of a job never does it.
	 */
	public function storage_is_own( bool $search = true ): bool {
		$base  = $this->files->storage()->base();
		$live  = \StageBridge\Staging\LiveEnvironment::for_current_site();
		$state = \StageBridge\Storage\StorageOwner::state(
			$base,
			$live,
			$this->staging->live_db(),
			$search ? function (): bool {
				return ! $this->staging->seems_a_copy();
			} : null
		);
		if ( \StageBridge\Storage\StorageOwner::OWN === $state ) {
			return true;
		}
		// Every backup and every daily clean up ends here, so the owner of the folder knows of this site's files.
		\StageBridge\Storage\StorageOwner::sign_guest( $base, $live );
		return false;
	}

	/**
	 * Where the private folder is and that StageBridge deletes nothing there, or null when it is this site's.
	 */
	public function shared_storage_note(): ?string {
		return $this->storage_is_own() ? null : \StageBridge\Storage\StorageOwner::message( $this->files->storage()->base() );
	}

	/**
	 * Remove what retention no longer keeps.
	 *
	 * Skipped while an approved sync, rollback or restore is open, or a rollback
	 * review is still within its retention and minimum grace window,
	 * since it could still need a checkpoint, a copy or a restore point.
	 * Sync review holds only plans: approve() opens the checkpoint, and Executor
	 * captures recovery copies only when approved items are executed.
	 *
	 * @return array{skipped: bool, checkpoints: int, copies: int, restore_points: int, files: int, unreadable_point: int, deferred: int, note?: string, shared?: string, blocking?: array{job_id: int, kind: string, name: string, status: string}|null}
	 */
	public function collect_garbage(): array {
		if ( ! $this->storage_is_own() ) {
			return array(
				'unreadable_point' => 0,
				'deferred'         => 0,
				'skipped'          => true,
				'checkpoints'      => 0,
				'copies'           => 0,
				'restore_points'   => 0,
				'files'            => 0,
				'shared'           => \StageBridge\Storage\StorageOwner::message( $this->files->storage()->base() ),
			);
		}
		$this->fresh_reads();
		$this->close_left_points();
		// The daily clean up also runs when nobody opens StageBridge, so an update staging never finished settles here too.
		$this->deployments->settle_staging_updates( 5 );
		$result = array(
			'unreadable_point' => 0,
			'deferred'         => 0,
			'skipped'          => false,
			'checkpoints'      => 0,
			'copies'           => 0,
			'restore_points'   => 0,
			'files'            => 0,
		);
		if ( ! $this->files->storage()->can_be_opened() ) {
			// Another account of the server, for example of a server cron, runs this. The site's own account cleans up.
			$result['skipped'] = true;
			$result['note']    = __( 'This request runs under a server account that may not open the StageBridge storage folder.', 'stagebridge' );
			return $result;
		}
		$storages = array( $this->files->storage() );
		\StageBridge\Files\PackageCleanup::collect( $this->files, $this->leases, $this->jobs );
		foreach ( $this->deployments->pairs() as $pair ) {
			try {
				$site = $this->staging->sites( $pair->id )->staging_files();
				\StageBridge\Files\PackageCleanup::collect( $site, $this->leases, $this->jobs );
				$storages[] = $site->storage();
			} catch ( \Exception $e ) {
				continue;
			}
		}
		$this->seal_storages( $storages );
		if ( ! $this->checkpoints->cancel_expired_reviews( $this->rollback ) ) {
			$result['skipped'] = true;
			return $result;
		}
		// Checkpoint owners carry their own holds: their job, an admitted or
		// reviewed rollback of them and their package journal, checked per owner
		// under catalog admission. A review of one deployment never holds another.
		$this->deployments->seal_terminal();
		$owners                = $this->checkpoints->cleanup( $this->copies->reader() );
		$result['checkpoints'] = $owners['removed'];
		$result['deferred']    = $owners['deferred'];
		if ( $this->recovery_busy( true ) ) {
			$result['skipped'] = true;
			// Name the job clean up waits for, so a person can finish or cancel it (browser test 2026-11-17, issue 20).
			$result['blocking'] = $this->blocking_job();
			return $result;
		}
		// Checkpoint packs go only with their owner above. The undo area has no
		// expiry sidecars any more; the one time reset removes the old ones.
		foreach ( $storages as $storage ) {
			foreach ( array( ProtectedStorage::AREA_TEMPORARY, ProtectedStorage::AREA_JOBS, ProtectedStorage::AREA_INCOMING ) as $area ) {
				$result['files'] += $storage->collect_garbage( $area );
			}
		}

		if ( ! StorageReset::restore_ready() ) {
			// Restore family material waits for the reset, which only an administrator's request starts.
			return $result;
		}
		$this->points->release_expired_pins();
		$settings = RecoverySettings::load();
		try {
			$in_use = $this->in_use();
		} catch ( Packed\DatabaseUnavailable $e ) {
			$result['skipped'] = true;
			return $result;
		}
		$open = function ( int $id ): bool {
			$job = $this->jobs->find( $id );
			// No answer from the database never means that the job is over.
			return null === $job ? '' !== (string) $this->wpdb->last_error : in_array( $job->status, DeploymentService::OPEN, true );
		};
		foreach ( array_merge( $this->points->abandoned( $open ), $this->points->expired( $settings, $in_use ) ) as $id ) {
			// A live download pin keeps its point; the decision is made under catalogue admission.
			if ( $this->points->delete_unless_held( $id ) && null === $this->points->get( $id ) ) {
				++$result['restore_points'];
			}
		}
		$sweep                      = $this->sweep_points();
		$result['files']           += $sweep['files'];
		$result['unreadable_point'] = $sweep['unreadable_point'];
		return $result;
	}

	/**
	 * Close the files earlier versions left readable for other accounts of the server, some in each clean up.
	 *
	 * @param ProtectedStorage[] $storages Storage of live and of each staging site.
	 */
	private function seal_storages( array $storages ): void {
		$done  = get_option( ProtectedStorage::CLOSED_OPTION );
		$done  = is_array( $done ) ? $done : array();
		$known = array();
		$more  = false;
		foreach ( $storages as $storage ) {
			$key = hash( 'sha256', $storage->base() );
			if ( isset( $done[ $key ] ) ) {
				$known[ $key ] = 1;
				continue;
			}
			if ( FileRights::root_in_other_hands( $storage->base() ) || ! $storage->close() || $more ) {
				// Root leaves it to the site's own account. Home says when the folder stays open. The next clean up tries again.
				continue;
			}
			if ( $storage->seal_older( 1000, 2.0 ) ) {
				$known[ $key ] = 1;
			} else {
				$more = true;
			}
		}
		if ( $known !== $done ) {
			update_option( ProtectedStorage::CLOSED_OPTION, $known, false );
		}
		if ( $more ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, \StageBridge\Plugin::CLEANUP_HOOK );
		}
	}

	/**
	 * What the screens show about a restore point.
	 *
	 * @param array<string, mixed> $point Row.
	 * @return array<string, mixed>
	 */
	public function describe_point( array $point ): array {
		$summary = (array) $point['summary'];
		$parts   = array();
		if ( isset( $summary['part_sizes'] ) && is_array( $summary['part_sizes'] ) ) {
			// What each part holds: the database as exported text, the folders as the size of their files.
			$parts[ RestorePoints::DATABASE ] = (int) ( $summary['database'] ?? 0 );
			foreach ( $summary['part_sizes'] as $part => $counted ) {
				$parts[ (string) $part ] = (int) ( is_array( $counted ) ? ( $counted['bytes'] ?? 0 ) : 0 );
			}
		}
		return ( isset( $summary['new_bytes'] ) ? array( 'new_bytes' => (int) $summary['new_bytes'] ) : array() ) + array(
			'part_bytes'         => $parts,
			'available'          => 2 === ( $summary['format'] ?? null ) && empty( $summary['damage'] ),
			'unavailable_reason' => 2 !== ( $summary['format'] ?? null ) ? __( 'This full backup uses the old storage format. Make a new backup.', 'stagebridge' ) : ( ! empty( $summary['damage'] ) ? ( ! empty( $point['unchecked'] ) ? __( 'An earlier version could not read this full backup and marked it damaged. The next clean up reads it again. Keep it until then.', 'stagebridge' ) : __( 'Restore data is missing or damaged. Make a new backup.', 'stagebridge' ) ) : '' ),
			'id'                 => (int) $point['id'],
			'job_id'             => (int) $point['job_id'],
			'label'              => SafetyName::display( (string) ( $summary['label'] ?? '' ) ),
			'status'             => (string) $point['status'],
			'parts'              => array_values( (array) ( $summary['parts'] ?? array() ) ),
			'size'               => (int) $point['size'],
			'files'              => (int) ( $summary['files'] ?? 0 ),
			'tables'             => (int) ( $summary['tables'] ?? 0 ),
			// Sentences: what of the database and the files this backup does not hold. Empty for a backup made before this was recorded.
			'left_out'           => array_merge( LeftOutTables::backup_notes( (array) ( $summary['left_out'] ?? array() ) ), Packed\LeftOutFiles::notes( (array) ( $summary['left_files'] ?? array() ) ) ),
			'versions'           => (array) ( $summary['versions'] ?? array() ),
			'activation'         => (array) ( $summary['activation'] ?? array() ),
			'created_at'         => (int) $point['created_at'],
			'file_name'          => BackupPackage::name_for( (int) $point['id'], (int) $point['created_at'] ),
		);
	}

	/**
	 * One request of a rollback.
	 *
	 * @param Job    $job   Rollback job.
	 * @param string $owner Coordinator token.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws Refusal When the rollback leaves planning before the request finishes, or a brief database problem stopped the planning (it can be tried again).
	 */
	private function rollback_step( Job $job, string $owner ): array {
		$started = microtime( true );
		if ( CheckpointReset::legacy( $job ) ) {
			throw new Refusal( CheckpointReset::waiting_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( LiveCache::pending( $job ) ) {
			// A finished Undo only clears cached pages: it never reads its pull again, which may be gone by now.
			return $this->deployments->clear_live_cache( $job, $owner, $started );
		}
		$execution = $this->deployments->begin_execution( $job );
		if ( null === $execution ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		$job = $execution;

		$deployment = $this->deployments->job( (int) ( $job->scope['deployment'] ?? 0 ) );
		if ( null === $deployment ) {
			return $this->stop( $job, __( 'The push or pull this undo belongs to no longer exists.', 'stagebridge' ) );
		}
		$problem = SyncKernel::DIRECTION_PUSH === $deployment->direction || JobStatus::PLANNING === $job->status ? null : $this->staging->folder_problem( $job->pair_id );
		if ( null !== $problem ) {
			// Only an Undo on live does without staging. An approved one cannot be cancelled, so it ends here.
			return $this->stop( $job, $problem );
		}
		if ( DeploymentService::STAGING_UPDATE === $deployment->job_type ) {
			return $this->folder_undo_step( $job, $deployment, $owner );
		}
		if ( JobStatus::PLANNING === $job->status ) {
			$lease = 'job:' . $job->id;
			if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
				return array(
					'job'       => $job,
					'processed' => 0,
					'busy'      => true,
				);
			}
			try {
				$job = $this->jobs->find( $job->id ) ?? $job;
				if ( JobStatus::PLANNING !== $job->status ) {
					throw new Refusal( __( 'This job is no longer ready to run.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				$job = $this->note_unread( $this->rollback->plan( $this->context( $deployment ), $deployment, array_map( 'strval', (array) $job->scope['uuids'] ), $job->operation_id, RequestBudget::kernel() ) );
				if ( JobStatus::PLANNING !== $job->status && JobStatus::REVIEW !== $job->status ) {
					throw new Refusal( __( 'This job is no longer ready to run.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return array(
					'job'       => $job,
					'processed' => 0,
					'busy'      => false,
				);
			} catch ( Packed\DatabaseUnavailable $e ) {
				throw new Refusal( self::retry_message(), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			} catch ( CorruptRecoveryCopy $e ) {
				throw new Refusal( __( 'This undo cannot be approved because its kept copy is missing or has expired.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			} finally {
				$this->leases->release( $lease, $owner );
			}
		}
		if ( JobStatus::READY !== $job->status && JobStatus::RUNNING !== $job->status ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}

		$budget  = RequestBudget::files( $this->clock );
		$context = $this->context( $deployment, $budget );
		$bound   = $this->deployments->bind_or_report( $job, CheckpointOwner::PURPOSE_RECOVERY, $context, $budget );
		if ( is_array( $bound ) || null === $bound ) {
			return is_array( $bound ) ? $bound : array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		$binding = $bound;
		try {
			$source = $this->checkpoints->owner_by_uuid( Checkpoints::uuid( $deployment ) );
		} catch ( \RuntimeException $e ) {
			DeploymentService::unbind_checkpoint( $binding, $context, $this->copies );
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		if ( DeploymentService::PHASE_SEAL_THEN_FAIL === $job->phase ) {
			try {
				return $this->stop( $job, (string) ( $job->metrics['stopped_message'] ?? $job->error ) );
			} finally {
				DeploymentService::unbind_checkpoint( $binding, $context, $this->copies );
			}
		}
		if ( null !== $source ) {
			// An approved rollback holds its source checkpoint until it finishes.
			$this->copies->hold( $source->id );
		}

		// StageBridge's own writes are never a person's change, whatever started this request.
		PersonChanges::pause();
		try {
			// This site's term counts are counted once when the step ends, not after every post it puts back or trashes.
			\StageBridge\WordPress\DeferredTermCounts::start();
			// The step's recovery copies share one storage lease while it is young, not one claim per copy.
			$progress = $binding->share_space(
				function () use ( $job, $context, $owner ) {
					return $this->rollback->step( $job->id, $context, $owner, RequestBudget::kernel() );
				}
			);
		} catch ( UnsafePath $e ) {
			return $this->stop( $job, __( 'StageBridge stopped because a path was unsafe, for example a symlink.', 'stagebridge' ) );
		} catch ( FilesystemUnavailable $e ) {
			return $this->stop( $job, __( 'WordPress needs FTP or SSH credentials to write these files, so StageBridge stopped.', 'stagebridge' ) );
		} finally {
			\StageBridge\WordPress\DeferredTermCounts::finish();
			PersonChanges::resume();
			DeploymentService::unbind_checkpoint( $binding, $context, $this->copies );
		}

		if ( $progress->switched() ) {
			$job->status = $progress->status();
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}

		$job = $this->note_unread( $this->jobs->find( $job->id ) ?? $job );
		if ( in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
			$this->mark_undone( $deployment );
		}
		if ( SyncKernel::DIRECTION_PUSH === $deployment->direction ) {
			// Undoing a pull into live clears the cached copies of the pages it put back.
			$job = LiveCache::after( $this->jobs, $job, RequestBudget::kernel(), $started );
		}

		return array(
			'job'       => $job,
			'processed' => $progress->processed(),
			'busy'      => $progress->is_busy(),
		);
	}

	/**
	 * One request of the Undo of an update on staging.
	 *
	 * Extracts the next entries of the snapshot into WordPress's upgrade folder on staging, within the request's
	 * budget, with the cursor kept on the job. Once everything is extracted and checked, the whole folder is
	 * swapped in. Nothing on staging changes before that last step, and a failed swap puts the folder back.
	 *
	 * @param Job    $job    Undo job, ready or running.
	 * @param Job    $update Staging update job it undoes.
	 * @param string $owner  Coordinator token.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws \RuntimeException When the backup is no longer kept.
	 */
	private function folder_undo_step( Job $job, Job $update, string $owner ): array {
		$lease = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		$processed = 0;
		PersonChanges::pause();
		try {
			$job = $this->jobs->find( $job->id ) ?? $job;
			if ( JobStatus::RUNNING !== $job->status ) {
				return array(
					'job'       => $job,
					'processed' => 0,
					'busy'      => false,
				);
			}
			$package  = (string) ( $update->scope['package'] ?? '' );
			$record   = (array) ( $update->scope['snapshot'] ?? array() );
			$snapshot = $this->deployments->folder_snapshot( $job->pair_id );
			try {
				if ( ! $snapshot->available( $record ) ) {
					return $this->fail_folder_undo( $job, $snapshot, $package, $this->folder_refusal( $update, 'expired' ) );
				}
				$total  = \StageBridge\Staging\FolderSnapshot::entries( $record );
				$cursor = (int) ( $job->cursor['extracted'] ?? 0 );
				if ( $cursor < $total ) {
					/**
					 * Most snapshot entries one request of an Undo puts back before it hands over to the next request.
					 *
					 * @param int $entries Entries.
					 */
					$cap                      = max( 1, (int) apply_filters( 'stagebridge_folder_undo_batch', \StageBridge\Staging\FolderSnapshot::BATCH ) );
					$next                     = $snapshot->extract_batch( $record, $package, $job->id, $cursor, RequestBudget::files( $this->clock ), $cap );
					$processed                = $next - $cursor;
					$job->cursor['extracted'] = $next;
					$this->jobs->save( $job );
				}
				if ( (int) ( $job->cursor['extracted'] ?? 0 ) >= $total ) {
					$kind = (string) ( $update->scope['kind'] ?? 'plugin' );
					$old  = (string) ( $update->scope['old'] ?? '' );
					if ( $snapshot->swapped( $package, $job->id, $kind, $old ) ) {
						// An earlier request swapped the folder in and stopped before it said so.
						$snapshot->clean( $package, $job->id );
					} else {
						$snapshot->verify_extracted( $record, $package, $job->id );
						$snapshot->swap( $package, $job->id, $kind, $old );
						$snapshot->clean( $package, $job->id );
					}
					foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $this->jobs, $job->id ) as $item ) {
						$item->status = ItemStatus::COMMITTED;
						$this->jobs->save_item( $item );
					}
					$job->status           = JobStatus::COMPLETED;
					$job->phase            = 'done';
					$job->finished_at      = (int) $this->clock->now();
					$job->metrics['items'] = $this->jobs->count_items( $job->id );
					$this->jobs->save( $job );
				}
			} catch ( UnsafePath $e ) {
				return $this->fail_folder_undo( $job, $snapshot, $package, __( 'StageBridge stopped because a path was unsafe, for example a symlink. The folder on staging was left as it was.', 'stagebridge' ) );
			} catch ( \RuntimeException $e ) {
				return $this->fail_folder_undo( $job, $snapshot, $package, __( 'StageBridge could not put the whole folder back, so it left the folder on staging as it was.', 'stagebridge' ) );
			}
		} finally {
			PersonChanges::resume();
			$this->leases->release( $lease, $owner );
		}
		return array(
			'job'       => $job,
			'processed' => $processed,
			'busy'      => false,
		);
	}

	/**
	 * End an Undo of an update that could not finish, and remove its work folder.
	 *
	 * @param Job                                 $job      Undo job.
	 * @param \StageBridge\Staging\FolderSnapshot $snapshot Snapshot store.
	 * @param string                              $package  Portable folder.
	 * @param string                              $message  Why, for a person.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private function fail_folder_undo( Job $job, \StageBridge\Staging\FolderSnapshot $snapshot, string $package, string $message ): array {
		$cleaned = false;
		try {
			$cleaned = $snapshot->clean( $package, $job->id );
		} catch ( \Exception $e ) {
			unset( $e );
		}
		if ( ! $cleaned ) {
			// A copy in the work folder may be the only one, so nothing was deleted.
			/* translators: %s: folder inside wp-content, such as upgrade/stagebridge-undo-12. */
			$message = sprintf( __( 'StageBridge kept the old and new copies in wp-content/%s. Put one back by hand.', 'stagebridge' ), 'upgrade/stagebridge-undo-' . $job->id );
		}
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $this->jobs, $job->id ) as $item ) {
			$item->status = ItemStatus::FAILED;
			$item->error  = $message;
			$this->jobs->save_item( $item );
		}
		$job->status                       = JobStatus::FAILED;
		$job->phase                        = 'done';
		$job->error                        = $message;
		$job->finished_at                  = (int) $this->clock->now();
		$job->metrics['error_user_facing'] = true;
		$job->metrics['items']             = $this->jobs->count_items( $job->id );
		$this->jobs->save( $job );
		return array(
			'job'       => $job,
			'processed' => 0,
			'busy'      => false,
		);
	}

	/**
	 * One request of a restore point or full restore: units of work until the budget is spent.
	 *
	 * @param Job $job   Job.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws Refusal When a request cannot safely continue.
	 */
	private function run( Job $job ): array {
		$this->refuse_legacy( $job );
		// Local exclusion precedes fresh server-attempt admission and all cursor reads.
		try {
			$job   = $this->jobs->find( $job->id ) ?? $job;
			$since = $this->worked_at( $job );
			$guard = $this->open_guard( $job );
		} catch ( \StageBridge\Storage\Packs\WriterBusy $error ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		} catch ( \StageBridge\Storage\Packs\RowChanged $error ) {
			// Another writer changed the job since it was loaded: counted, then retried from durable state.
			return $this->row_changed( $job, 0 );
		}
		$changed = false;
		$waiting = false;
		$expired = false;
		// What this request started from: an expired request that saved no progress leaves it as it was.
		$start_progress = $this->progress_signature( $job, $guard->cursor() );

		if ( RestorePoints::JOB_RESTORE === $job->job_type ) {
			// A closed tab's request keeps the job until its budget ends and the reopened page waits for it:
			// a restore's steps are short so that wait is short too. Lifted again before the request returns.
			\StageBridge\Deploy\RequestBudget::ceiling( \StageBridge\Deploy\RequestBudget::RESTORE_SECONDS );
		}
		$processed            = 0;
		$this->batches        = array();
		$this->pending_jobs   = array();
		$this->builders       = array();
		$this->restore_worker = null;
		$this->safety_job     = null;
		$this->changes_job    = null;
		try {
			$job->cursor = $guard->cursor();
			if ( JobStatus::READY === $job->status ) {
				$job->status     = JobStatus::RUNNING;
				$job->started_at = (int) $this->clock->now();
				$guard->save( $job->cursor );
				$job->cursor = $guard->cursor();
			}
			$this->files->storage()->set_quota( RecoverySettings::quota() );
			if ( JobStatus::RUNNING === $job->status && 'cleanup_failed' !== $job->phase && $this->cancel_requested( $job ) ) {
				$this->apply_cancel( $job );
			}
			$cancel_checked = microtime( true );

			$this->pack_budget = RequestBudget::files( $this->clock );
			$this->pack_yield  = false;
			$budget            = RequestBudget::kernel();
			// Opening the guard, the first save and the quota and cancel checks took some of the lease: renew it before the first unit.
			$guard->renew();
			$started      = $this->clock->now();
			$renewed      = $started;
			$phase_before = $job->phase;
			if ( 'cleanup_failed' === $job->phase ) {
				$since = null; // Cancelled just now.
			}
			if ( null !== $since && RestorePoints::JOB_CREATE === $job->job_type ) {
				if ( $started - $since <= self::BACKUP_PAUSE || $this->backup_is_complete( $job ) ) {
					$job->cursor[ self::WORKED_KEY ] = (int) $started;
				} else {
					$this->fail_point( $job, __( 'This backup was paused for more than an hour, so StageBridge stopped it. Going on would have mixed the site as it was then with the site as it is now. Nothing on the site was changed. Make the backup again.', 'stagebridge' ), new \RuntimeException( 'The full backup was paused too long before it was complete.' ) );
				}
			} elseif ( null !== $since ) {
				if ( $started - $since <= self::RESTORE_PAUSE || ! $this->would_lose_changes( $job ) ) {
					$job->cursor[ self::WORKED_KEY ] = (int) $started;
				} elseif ( ! $this->stop_paused( $job ) ) {
					$waiting = true;
				}
			}
			while ( ! $waiting && JobStatus::RUNNING === $job->status && ( 0 === $processed || ! $budget->is_exhausted( $this->clock->now() - $started, $processed ) ) ) {
				if ( RestorePoints::JOB_CREATE !== $job->job_type && $processed > 0 && ( 'finish' === $job->phase || ( 'keys' === $job->phase && ( 'keys' !== $phase_before || (float) ( $job->cursor['key_retry_at'] ?? 0 ) > $this->clock->now() ) ) ) ) {
					// Renaming keys back gets a request of its own, so one failed try ends it and the next waits.
					break;
				}
				$phase_before = $job->phase;
				if ( RestorePoints::JOB_CREATE === $job->job_type && $processed > 0 && 'cleanup_failed' !== $job->phase
					&& ( 0 === $processed % self::CANCEL_CHECK_UNITS || microtime( true ) - $cancel_checked >= 1.0 ) ) {
					// A person may cancel while this request builds: look again every few units or every second.
					$cancel_checked = microtime( true );
					if ( $this->cancel_requested( $job ) ) {
						$this->apply_cancel( $job );
						continue;
					}
				}
				if ( RestorePoints::JOB_CREATE === $job->job_type ) {
					$this->point_unit( $job );
				} else {
					$this->restore_unit( $job );
				}
				++$processed;
				if ( $this->pack_yield || $this->pack_budget->exhausted() ) {
					break;
				}
				if ( $this->clock->now() - $renewed >= self::RENEW_SECONDS ) {
					// Each unit starts with most of the attempt lease left, so a slow unit late in the
					// request still saves its work instead of losing it to an expired lease.
					foreach ( $this->guards as $held ) {
						$held->renew();
					}
					$renewed = $this->clock->now();
				}
			}
			if ( $processed > 0 && ( isset( $job->cursor[ self::ROW_CHANGES_KEY ] ) || isset( $job->cursor[ self::LEASE_EXPIRED_KEY ] ) ) ) {
				// A request that finished units clears the counts of refused saves and expired requests in a row.
				unset( $job->cursor[ self::ROW_CHANGES_KEY ], $job->cursor[ self::LEASE_EXPIRED_KEY ] );
				$this->save_pending( $job );
			}
			foreach ( $this->pending_jobs as $pending ) {
				$this->save_pending( $pending );
			}
		} catch ( Packed\DirectoryLimit $error ) {
			throw new Refusal( $this->directory_limit( $job ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail.
		} catch ( \StageBridge\Storage\Packs\RowChanged $error ) {
			// A fenced save was refused: nothing unsaved is published, and the next request reloads the job.
			$changed = true;
		} catch ( \StageBridge\Storage\Packs\LeaseExpired $error ) {
			// This request ran out of its attempt lease: counted below, so a step that never fits stops.
			$expired = true;
		} catch ( \StageBridge\Storage\Packs\WriterBusy $error ) {
			// Another writer keeps the storage. Packed\Builder::unit's finally already saved the stopped
			// unit's cursor (a full restore meets this only in its safety backup, the same builder).
			// Pack bytes after the saved durable offset are an unsaved tail the next request
			// truncates before it continues the unit.
			$waiting = true;
		} finally {
			\StageBridge\Deploy\RequestBudget::ceiling( null );
			$this->points->packed()->clear_reads();
			foreach ( $this->guards as $held ) {
				$held->close();
			}
			$this->guards = array();
		}
		if ( $changed ) {
			return $this->row_changed( $job, $processed );
		}
		if ( $expired ) {
			return $this->lease_expired( $job, $processed, $start_progress );
		}
		if ( JobStatus::CANCELLED === $job->status && RestorePoints::JOB_CREATE === $job->job_type ) {
			// Only once its guard is closed: removing the point checks its work rows under a guard of its own.
			$this->remove_cancelled_point( $job );
		}
		if ( JobStatus::FAILED === $job->status && RestorePoints::JOB_RESTORE === $job->job_type ) {
			$this->close_safety_point( $job );
		}
		if ( $waiting ) {
			return array(
				// The job as saved, including the stopped unit's saved cursor.
				'job'       => $this->jobs->find( $job->id ) ?? $job,
				'processed' => $processed,
				'busy'      => true,
			);
		}

		return array(
			'job'       => $job,
			'processed' => $processed,
			// Waiting before the next try at renaming keys: the browser pauses before asking again.
			'busy'      => RestorePoints::JOB_RESTORE === $job->job_type && JobStatus::RUNNING === $job->status && 'keys' === $job->phase && (float) ( $job->cursor['key_retry_at'] ?? 0 ) > $this->clock->now(),
		);
	}

	/**
	 * Count a request that ran out of its attempt lease, under a fresh guard (review of 2b9ba70).
	 *
	 * An expired request is retried from the last saved cursor. When the same step can never
	 * finish within one request (a very slow query on a shared database server, a large file on
	 * a throttled disk, a rename waiting on a lock), every request expires at that step and saves
	 * nothing. After LEASE_EXPIRIES such requests in a row the job stops through its failure clean
	 * up with a message about the host's time limit, and after twice as many it ends at once.
	 * A request that saved anything resets the count.
	 *
	 * @param Job    $job            Job of the request.
	 * @param int    $processed      Units done before the lease ended.
	 * @param string $start_progress Progress signature when the request started.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private function lease_expired( Job $job, int $processed, string $start_progress ): array {
		$busy  = array(
			'job'       => $job,
			'processed' => $processed,
			'busy'      => true,
		);
		$fresh = $this->jobs->find( $job->id );
		if ( null === $fresh || ! in_array( $fresh->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
			return null === $fresh ? $busy : array( 'job' => $fresh ) + $busy;
		}
		// Nothing from the expired request is reused: every save below goes through the fresh guard.
		$this->builders       = array();
		$this->pending_jobs   = array();
		$this->restore_worker = null;
		$this->safety_job     = null;
		$this->changes_job    = null;
		try {
			$guard = $this->open_guard( $fresh );
		} catch ( \StageBridge\Storage\Packs\WriterBusy | \StageBridge\Storage\Packs\RowChanged $error ) {
			return $busy;
		}
		$failed = false;
		try {
			$cursor = $guard->cursor();
			$count  = $this->progress_signature( $fresh, $cursor ) !== $start_progress ? 0 : (int) ( $cursor[ self::LEASE_EXPIRED_KEY ] ?? 0 ) + 1;
			if ( 0 === $count ) {
				unset( $cursor[ self::LEASE_EXPIRED_KEY ] );
			} else {
				$cursor[ self::LEASE_EXPIRED_KEY ] = $count;
			}
			$fresh->cursor = $cursor;
			$message       = RestorePoints::JOB_CREATE === $fresh->job_type
				? __( 'One step of this backup needed longer than your server allows for one request (its time limit), several times in a row, so StageBridge stopped the backup. Nothing on the site was changed. Ask your host for a longer PHP time limit, or leave out large folders, then try again.', 'stagebridge' )
				: __( 'One step of this restore needed longer than your server allows for one request (its time limit), several times in a row, so StageBridge stopped the restore. Ask your host for a longer PHP time limit, then try again.', 'stagebridge' );
			$cause         = new \StageBridge\Storage\Packs\LeaseExpired( 'The same step outlived the request lease in consecutive requests.' );
			if ( $count >= 2 * self::LEASE_EXPIRIES ) {
				// Even its failure clean up does not fit one request: it ends now, and clean up removes what is left later.
				unset( $fresh->cursor[ self::LEASE_EXPIRED_KEY ] );
				$row = RestorePoints::JOB_CREATE === $fresh->job_type ? $this->points->for_job( $fresh->id ) : null;
				if ( null !== $row && RestorePoints::STATUS_COMPLETE !== $row['status'] ) {
					$this->points->fail( (int) $row['id'] );
				}
				$fresh->status                       = JobStatus::FAILED;
				$fresh->phase                        = 'done';
				$fresh->finished_at                  = (int) $this->clock->now();
				$fresh->error                        = '' !== $fresh->error ? $fresh->error : $message;
				$fresh->metrics['error_user_facing'] = true;
				$this->save_guarded( $fresh );
				$failed = true;
			} elseif ( $count >= self::LEASE_EXPIRIES && 'changes' === $fresh->phase && empty( $fresh->cursor['changes']['looked'] ) && empty( $fresh->cursor['changes']['done'] ) ) {
				// Looking into the replaced tables does not fit a request here. They are backed up in smaller steps.
				$fresh->cursor['changes'] = array( 'looked' => true );
				unset( $fresh->cursor[ self::LEASE_EXPIRED_KEY ] );
				$this->save_guarded( $fresh );
			} elseif ( $count >= self::LEASE_EXPIRIES && 'changes' === $fresh->phase ) {
				// The site is restored. It goes on without looking for changes, and the result says so.
				$fresh->cursor['changes'] = array(
					'done'   => true,
					'failed' => true,
					'detail' => $cause->getMessage(),
				);
				unset( $fresh->cursor[ self::LEASE_EXPIRED_KEY ] );
				$this->save_guarded( $fresh );
			} elseif ( $count >= self::LEASE_EXPIRIES && 'cleanup_failed' !== $fresh->phase ) {
				if ( RestorePoints::JOB_CREATE === $fresh->job_type ) {
					$this->fail_point( $fresh, $message, $cause );
				} else {
					$this->fail_restore( $fresh, $message, $cause );
					$failed = true;
				}
			} else {
				$this->save_guarded( $fresh );
			}
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy $error ) {
			return $busy;
		} finally {
			$guard->close();
			unset( $this->guards[ $fresh->id ] );
		}
		if ( $failed && RestorePoints::JOB_RESTORE === $fresh->job_type ) {
			$this->close_safety_point( $fresh );
		}
		return array(
			'job'       => $fresh,
			'processed' => $processed,
			'busy'      => JobStatus::FAILED !== $fresh->status,
		);
	}

	/**
	 * What a job has saved, without the request markers and counters that every request rewrites.
	 *
	 * A full restore making its safety backup saves its own cursor on every request, so the
	 * safety backup's saved cursor is part of its progress too.
	 *
	 * @param Job                 $job    Job.
	 * @param array<string,mixed> $cursor Its saved cursor.
	 */
	private function progress_signature( Job $job, array $cursor ): string {
		$parts = array( self::without_markers( $cursor ), $job->phase, $job->status );
		if ( RestorePoints::JOB_RESTORE === $job->job_type && in_array( $job->phase, self::CHILDREN, true ) ) {
			$child   = $this->jobs->find_by_operation( Uuid::derive( $job->operation_id, $job->phase ) );
			$parts[] = null === $child ? array() : array( self::without_markers( $child->cursor ), $child->phase, $child->status );
		}
		return hash( 'sha256', (string) wp_json_encode( $parts ) );
	}

	/**
	 * A saved cursor without the attempt marker and the counters of refused or expired requests.
	 *
	 * @param array<string,mixed> $cursor Cursor.
	 * @return array<string,mixed>
	 */
	private static function without_markers( array $cursor ): array {
		unset( $cursor[ \StageBridge\Storage\Packs\RequestGuard::CURSOR_KEY ], $cursor[ self::LEASE_EXPIRED_KEY ], $cursor[ self::ROW_CHANGES_KEY ], $cursor[ self::WORKED_KEY ] );
		return $cursor;
	}

	/**
	 * When a running full restore or full backup last did work, or null for any other job, for one that is stopping and
	 * for the backup inside a full restore, which only runs and ends with its restore.
	 *
	 * Asked before the request opens its guard, which already counts as a change of the job's row.
	 *
	 * @param Job $job Job as saved.
	 * @throws Packed\DatabaseUnavailable When the database did not answer.
	 */
	private function worked_at( Job $job ): ?int {
		if ( ! in_array( $job->job_type, array( RestorePoints::JOB_RESTORE, RestorePoints::JOB_CREATE ), true )
			|| ( RestorePoints::JOB_CREATE === $job->job_type && ! empty( $job->scope['parent'] ) ) || 'cleanup_failed' === $job->phase
			|| ! in_array( $job->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
			return null;
		}
		if ( isset( $job->cursor[ self::WORKED_KEY ] ) ) {
			return (int) $job->cursor[ self::WORKED_KEY ];
		}
		// Started by an earlier version, which kept no time of its own.
		$wpdb  = $this->wpdb;
		$saved = $wpdb->get_var( $wpdb->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $this->schema->table( 'jobs' ), $job->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, never cached.
		$this->answered();
		return (int) UtcDatetime::parse( (string) $saved );
	}

	/**
	 * Whether the next request ends this full restore because it was paused too long (run()). For the screens, which only
	 * say so: they change nothing, and run() looks again. In the short step in which the tables change places this says no,
	 * as only the request itself can tell whether they did.
	 *
	 * @param Job $job Full restore as saved.
	 */
	public function paused_too_long( Job $job ): bool {
		if ( RestorePoints::JOB_RESTORE !== $job->job_type || 'swap' === $job->phase ) {
			return false;
		}
		try {
			$since = $this->worked_at( $job );
			return null !== $since && $this->clock->now() - $since > self::RESTORE_PAUSE && $this->would_lose_changes( $job );
		} catch ( Packed\DatabaseUnavailable $error ) {
			return false;
		}
	}

	/**
	 * Whether going on with a full restore would still replace what was saved on the site since it paused.
	 *
	 * After the database was swapped it must finish: the site already is the backup, only half tidied.
	 *
	 * @param Job $job Guarded full restore.
	 */
	private function would_lose_changes( Job $job ): bool {
		if ( in_array( $job->phase, array( 'verify', 'safety', 'files' ), true ) ) {
			return true;
		}
		if ( ! in_array( $job->phase, array( RestorePoints::DATABASE, 'swap' ), true ) || ! in_array( RestorePoints::DATABASE, (array) ( $job->cursor['parts'] ?? array() ), true ) ) {
			return false;
		}
		if ( RestorePoints::DATABASE === $job->phase ) {
			return true;
		}
		// The tables change places in one statement, and the request may have died right after it. A table still waiting says it has not run.
		$work = $this->points->work( $job );
		$work->bind( $this->guards[ $job->id ] );
		$after = 0;
		do {
			$rows = $work->batch( 'table', $after );
			foreach ( $rows as $row ) {
				if ( $this->database->exists( $this->database->working_names( (string) $row['data']['table'] )[0] ) ) {
					return true;
				}
				$after = $row['id'];
			}
		} while ( array() !== $rows );
		return false;
	}

	/**
	 * Stop a full restore that was paused too long, through its usual failure clean up. A new one makes a new safety backup first.
	 *
	 * @param Job $job Guarded full restore.
	 * @return bool False when another request still works on its safety backup, so this one tries again later.
	 */
	private function stop_paused( Job $job ): bool {
		$message = sprintf(
			/* translators: %d: number of minutes. */
			__( 'It was paused for more than %d minutes, so StageBridge stopped it. Going on would have replaced what was saved on this site since then.', 'stagebridge' ),
			(int) ( self::RESTORE_PAUSE / MINUTE_IN_SECONDS )
		) . ' ' . (
			in_array( $job->phase, array( 'verify', 'safety' ), true ) || array( RestorePoints::DATABASE ) === ( $job->cursor['parts'] ?? null )
				? __( 'Nothing was restored.', 'stagebridge' )
				: __( 'The database was not changed, but some files may already be from the backup.', 'stagebridge' )
		) . ' ' . __( 'To restore this backup, start the restore again. StageBridge then makes a new backup of the site first.', 'stagebridge' );
		// Its open safety backup goes first: left open by a restore that has ended, it would keep every later backup waiting.
		$ending        = clone $job;
		$ending->error = $message;
		$this->close_safety_point( $ending );
		$child = $this->jobs->find_by_operation( Uuid::derive( $job->operation_id, 'safety' ) );
		$this->answered();
		if ( null !== $child && in_array( $child->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
			return false;
		}
		$this->fail_restore( $job, $message, new \RuntimeException( 'The full restore was paused too long before the database was replaced.' ), true );
		return true;
	}

	/**
	 * Whether a backup job has published its backup and only its own work rows are left to remove.
	 *
	 * @param Job $job Guarded backup.
	 * @throws Packed\DatabaseUnavailable When the database did not answer. No answer never means that it is not complete.
	 */
	private function backup_is_complete( Job $job ): bool {
		$row = $this->points->for_job( $job->id );
		$this->answered();
		return null !== $row && RestorePoints::STATUS_COMPLETE === $row['status'];
	}

	/**
	 * End the safety backup a stopped full restore left open, so it never keeps clean up or a new restore waiting.
	 *
	 * It only ever runs inside its restore, so nothing else would end it. Its point is marked
	 * failed; clean up removes the point and its staged rows once the job is closed.
	 *
	 * @param Job $restore Stopped full restore.
	 */
	private function close_safety_point( Job $restore ): void {
		foreach ( self::CHILDREN as $name ) {
			$child = $this->jobs->find_by_operation( Uuid::derive( $restore->operation_id, $name ) );
			if ( null !== $child ) {
				$this->close_left_point( $child, $restore->error );
			}
		}
	}

	/**
	 * End safety backups whose restore has ended or is gone. A request that died at the wrong moment can leave one
	 * open: no screen shows it, nobody can cancel it, and it would keep every later backup, restore and clean up
	 * waiting. A safety backup whose restore is still open, and a backup a person asked for, are left alone.
	 */
	private function close_left_points(): void {
		foreach ( $this->jobs->latest( array( RestorePoints::JOB_CREATE ), DeploymentService::OPEN, 0, 20 ) as $job ) {
			$this->close_if_left( $job );
		}
	}

	/**
	 * End one open job if it is a safety backup whose restore has ended or is gone.
	 *
	 * @param Job $job Open job.
	 */
	private function close_if_left( Job $job ): void {
		$parent = (int) ( $job->scope['parent'] ?? 0 );
		if ( RestorePoints::JOB_CREATE !== $job->job_type || $parent < 1 || ! StorageReset::is_current( $job ) ) {
			return;
		}
		$restore = $this->jobs->find( $parent );
		if ( null === $restore && '' !== (string) $this->wpdb->last_error ) {
			// The read failed: that says nothing about the restore, which may be running.
			return;
		}
		if ( null === $restore || in_array( $restore->status, \StageBridge\Kernel\Jobs\JobEnds::STATUSES, true ) ) {
			// No screen shows this job, so without a reason of its restore it needs none of its own.
			$this->close_left_point( $job, null === $restore ? '' : $restore->error );
		}
	}

	/**
	 * End one safety backup that nothing runs any more. A request that still works on it holds its guard: then nothing is done.
	 *
	 * @param Job    $child Safety backup's job.
	 * @param string $error Why it ended.
	 */
	private function close_left_point( Job $child, string $error ): void {
		if ( ! in_array( $child->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
			return;
		}
		// A builder of this request still holds the guard it worked under, which is closed.
		unset( $this->builders[ $child->id ], $this->pending_jobs[ $child->id ] );
		try {
			$guard = $this->open_guard( $child );
		} catch ( \Exception $e ) {
			// Busy, or its storage or cursor cannot be used now: the next visit tries again. The screens open either way.
			return;
		}
		try {
			if ( ! in_array( $child->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
				// Opening the guard read the job again: it ended meanwhile, so it stays as it ended.
				return;
			}
			$row = $this->points->for_job( $child->id );
			if ( null !== $row && RestorePoints::STATUS_COMPLETE !== $row['status'] ) {
				$this->points->fail( (int) $row['id'] );
			}
			$child->cursor                       = $guard->cursor();
			$child->status                       = JobStatus::FAILED;
			$child->phase                        = 'done';
			$child->finished_at                  = (int) $this->clock->now();
			$child->error                        = $error;
			$child->metrics['error_user_facing'] = true;
			$this->save_guarded( $child );
		} catch ( \Exception $e ) {
			return;
		} finally {
			$guard->close();
			unset( $this->guards[ $child->id ] );
		}
	}

	/**
	 * Count a refused fenced save under a fresh guard. After ROW_CHANGES in a row the job stops
	 * through its failure cleanup, and after twice as many it ends at once, so a writer that keeps
	 * changing the job can never keep it busy forever.
	 *
	 * @param Job $job       Job of the request.
	 * @param int $processed Units done before the refusal.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private function row_changed( Job $job, int $processed ): array {
		$busy  = array(
			'job'       => $job,
			'processed' => $processed,
			'busy'      => true,
		);
		$fresh = $this->jobs->find( $job->id );
		if ( null === $fresh || ! in_array( $fresh->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
			return null === $fresh ? $busy : array( 'job' => $fresh ) + $busy;
		}
		try {
			$guard = $this->open_guard( $fresh );
		} catch ( \StageBridge\Storage\Packs\WriterBusy | \StageBridge\Storage\Packs\RowChanged $error ) {
			return $busy;
		}
		try {
			$cursor                          = $guard->cursor();
			$count                           = (int) ( $cursor[ self::ROW_CHANGES_KEY ] ?? 0 ) + 1;
			$cursor[ self::ROW_CHANGES_KEY ] = $count;
			$message                         = __( 'Another process kept changing this job while StageBridge worked on it, so StageBridge stopped it. Try again later.', 'stagebridge' );
			if ( $count >= 2 * self::ROW_CHANGES ) {
				$fresh->status                       = JobStatus::FAILED;
				$fresh->phase                        = 'done';
				$fresh->finished_at                  = (int) $this->clock->now();
				$fresh->error                        = $message;
				$fresh->metrics['error_user_facing'] = true;
				unset( $cursor[ self::ROW_CHANGES_KEY ] );
			} elseif ( $count >= self::ROW_CHANGES && 'cleanup_failed' !== $fresh->phase ) {
				$row = RestorePoints::JOB_CREATE === $fresh->job_type ? $this->points->for_job( $fresh->id ) : null;
				if ( null !== $row && RestorePoints::STATUS_COMPLETE !== $row['status'] ) {
					$this->points->fail( (int) $row['id'] );
				}
				$fresh->error                        = $message;
				$fresh->metrics['error_user_facing'] = true;
				$fresh->phase                        = 'cleanup_failed';
			}
			$guard->save( $cursor );
			$fresh->cursor = $guard->cursor();
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy $error ) {
			return $busy;
		} finally {
			$guard->close();
			unset( $this->guards[ $fresh->id ] );
		}
		if ( JobStatus::FAILED === $fresh->status && RestorePoints::JOB_RESTORE === $fresh->job_type ) {
			$this->close_safety_point( $fresh );
		}
		return array(
			'job'       => $fresh,
			'processed' => $processed,
			'busy'      => JobStatus::FAILED !== $fresh->status,
		);
	}

	/**
	 * Keep going without the browser, and give the job up when the request ends.
	 */
	private function release_on_shutdown(): void {
		if ( $this->shutdown_registered ) {
			return;
		}
		$this->shutdown_registered = true;
		// PHP only stops a request on a closed connection when it sends output, so the work already done is
		// committed. Give the job up when the request ends in any way PHP can report (a time limit or fatal error skips destructors, not this).
		register_shutdown_function(
			function (): void {
				foreach ( $this->guards as $held ) {
					try {
						$held->close();
					} catch ( \Throwable $e ) {
						continue;
					}
				}
			}
		);
	}

	/**
	 * Open an attempt after locking the immutable operation's protected guard.
	 *
	 * @param Job $job Current persisted recovery job.
	 */
	private function open_guard( Job $job ): \StageBridge\Storage\Packs\RequestGuard {
		$store = new \StageBridge\Storage\Packs\WpdbAttemptStore( $this->wpdb, $this->schema, $job->id, $this->clock, 30, 'job:' . $job->id );
		$store->bind( $job );
		$guard = new \StageBridge\Storage\Packs\RequestGuard( new \StageBridge\Storage\Packs\PackIO( $this->files->storage() ), $store, $job->operation_id );
		$guard->start();
		$job->cursor              = $guard->cursor();
		$this->guards[ $job->id ] = $guard;
		$this->release_on_shutdown();
		return $guard;
	}

	/**
	 * One unit of a backup. The units of a request share one storage lease while it is young, not one claim per file.
	 *
	 * It is given back before anything else goes on: finishing, failing and cleaning up touch the storage
	 * under guards of their own, which would wait for it.
	 *
	 * @param Job             $job  Running backup job.
	 * @param callable():void $unit The unit.
	 */
	private function sharing_space( Job $job, callable $unit ): void {
		$guard = $this->guards[ $job->id ] ?? null;
		$goes  = false;
		try {
			if ( null !== $guard ) {
				$guard->keep_space();
			}
			$unit();
			$goes = JobStatus::RUNNING === $job->status && 'cleanup' !== $job->phase;
		} finally {
			if ( ! $goes && null !== $guard ) {
				$guard->let_space_go();
			}
		}
	}

	/**
	 * Save replayable work periodically; transitions and terminal states are durable immediately.
	 *
	 * @param Job  $job   Completed work.
	 * @param bool $force Phase boundary or non-replayable database work.
	 */
	private function checkpoint_work( Job $job, bool $force ): void {
		if ( isset( $this->guards[ $job->id ] ) ) {
			if ( isset( $this->builders[ $job->id ] ) && ! $force && JobStatus::RUNNING === $job->status ) {
				// The builder saves replayable work on its own cadence; the rest is saved when the request ends.
				$this->pending_jobs[ $job->id ] = $job;
				return;
			}
			$this->save_guarded( $job );
			unset( $this->pending_jobs[ $job->id ] );
			return;
		}
		$now                            = $this->clock->now();
		$batch                          = $this->batches[ $job->id ] ?? new RecoveryBatch( $now );
		$this->batches[ $job->id ]      = $batch;
		$this->pending_jobs[ $job->id ] = $job;
		if ( $batch->due( $now ) || $force || JobStatus::RUNNING !== $job->status ) {
			$this->jobs->save( $job );
			$this->batches[ $job->id ] = new RecoveryBatch( $now );
			unset( $this->pending_jobs[ $job->id ] );
		}
	}

	/**
	 * Save a guarded job's working cursor, keeping the pack writer's newer fields.
	 *
	 * @param Job $job Guarded job.
	 */
	private function save_guarded( Job $job ): void {
		if ( isset( $this->builders[ $job->id ] ) ) {
			$this->builders[ $job->id ]->save( $job );
			return;
		}
		$guard   = $this->guards[ $job->id ];
		$current = $guard->cursor();
		$cursor  = $job->cursor;
		$cursor[ \StageBridge\Storage\Packs\RequestGuard::CURSOR_KEY ] = $current[ \StageBridge\Storage\Packs\RequestGuard::CURSOR_KEY ];
		if ( isset( $current[ \StageBridge\Storage\Packs\PackWriter::CURSOR_KEY ] ) ) {
			$cursor[ \StageBridge\Storage\Packs\PackWriter::CURSOR_KEY ] = $current[ \StageBridge\Storage\Packs\PackWriter::CURSOR_KEY ];
		}
		$guard->save( $cursor );
		$job->cursor = $guard->cursor();
	}

	/**
	 * What a host enumeration limit means for this job, without claiming nothing changed after it did.
	 *
	 * @param Job $job Job of the request.
	 */
	private function directory_limit( Job $job ): string {
		if ( RestorePoints::JOB_CREATE === $job->job_type ) {
			return __( 'This directory cannot be resumed within the host request budget. The full backup is still incomplete, so no restore has started.', 'stagebridge' );
		}
		if ( in_array( $job->phase, array( 'verify', 'safety' ), true ) ) {
			return __( 'This directory cannot be resumed within the host request budget. The backup made just before the restore is still incomplete, so nothing was restored.', 'stagebridge' );
		}
		return __( 'This directory cannot be resumed within the host request budget, so the restore stopped part way and some files may already be restored. Full backups names the backup to go back to.', 'stagebridge' );
	}

	/**
	 * One unit of a restore point, failing it cleanly when it cannot go on.
	 *
	 * @param Job                $job      Restore point job.
	 * @param LocalDatabase|null $database Tables it reads, or null for the site's own.
	 * @throws Packed\DirectoryLimit When a request cannot safely continue.
	 * @throws \StageBridge\Storage\Packs\RowChanged When another writer changed the job; the request ends busy.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer keeps the storage; the request ends busy.
	 */
	private function point_unit( Job $job, ?LocalDatabase $database = null ): void {
		if ( 'cleanup_failed' === $job->phase ) {
			$this->failed_cleanup_unit( $job );
			return;
		}
		$builder = $this->builders[ $job->id ] ?? new RestorePointBuilder( $this->points, $this->files->for_backups(), $database ?? $this->database, RequestBudget::kernel()->memory_bytes() );
		if ( ! isset( $this->builders[ $job->id ] ) ) {
			$guard = $this->guards[ $job->id ] ?? $this->open_guard( $job );
			if ( 'start' === $job->phase && null === $this->points->for_job( $job->id ) ) {
				// The request that made this job died before it stored the restore point (create_point_job()).
				$this->points->open( $job->id, $job->operation_id, (string) ( $job->scope['label'] ?? '' ), (array) ( $job->scope['parts'] ?? array() ), ! empty( $job->scope['beside'] ) );
			}
			$builder->bind( $job, $guard, $this->pack_budget ?? RequestBudget::files( $this->clock ) );
		}
		$this->builders[ $job->id ] = $builder;
		$phase                      = $job->phase;
		try {
			$this->sharing_space(
				$job,
				static function () use ( $builder, $job ): void {
					$builder->unit( $job );
				}
			);
		} catch ( Packed\DirectoryLimit $e ) {
			$this->checkpoint_work( $job, true );
			throw $e;
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy $e ) {
			// Never a failed restore point or restore: the request ends busy and is retried. A busy
			// writer is another job using the same storage, such as a pull keeping its undo copies.
			throw $e;
		} catch ( \StageBridge\Kernel\IncompleteWork $e ) {
			$this->checkpoint_work( $job, true );
			$this->pack_yield = true;
			return;
		} catch ( StorageFull $e ) {
			$this->fail_point( $job, __( 'There is not enough space for this full backup. Free some disk space or raise the storage limit under Undo and backups in Settings, then try again.', 'stagebridge' ), $e );
			return;
		} catch ( FilesystemUnavailable $e ) {
			$this->fail_point( $job, __( 'WordPress needs FTP or SSH credentials to read these files, so StageBridge stopped.', 'stagebridge' ), $e );
			return;
		} catch ( \RuntimeException $e ) {
			$this->fail_point( $job, __( 'The full backup could not be made.', 'stagebridge' ), $e );
			return;
		}

		if ( JobStatus::COMPLETED === $job->status ) {
			$job->finished_at = (int) $this->clock->now();
		}
		$this->checkpoint_work( $job, $phase !== $job->phase );

		if ( JobStatus::COMPLETED === $job->status ) {
			$this->retain();
		}
	}

	/**
	 * Remove unused restore packs and keep the last result for the Full backups tab.
	 *
	 * @return array{files: int, unreadable_point: int}
	 */
	private function sweep_points(): array {
		if ( ! $this->storage_is_own( false ) ) {
			return array(
				'files'            => 0,
				'unreadable_point' => 0,
			);
		}
		try {
			// reclaim() saves its result and inspection progress for the Full backups tab.
			return $this->points->reclaim();
		} catch ( \RuntimeException $e ) {
			// Cleanup never fails the request that asked for it, such as a deletion already done.
			return array(
				'files'            => 0,
				'unreadable_point' => 0,
			);
		}
	}

	/**
	 * Apply restore point retention after a new one is complete.
	 */
	private function retain(): void {
		// Without a mark the daily clean up does this: it may search for a copy of the site, a backup step may not.
		if ( ! $this->storage_is_own( false ) ) {
			return;
		}
		try {
			$in_use = $this->in_use();
			foreach ( $this->points->expired( RecoverySettings::load(), $in_use ) as $id ) {
				// A point pinned after in_use() was read is skipped under catalogue admission, never an error.
				$this->points->delete_unless_held( $id );
			}
		} catch ( Packed\DatabaseUnavailable | DatabaseFailure $e ) {
			return; // Nothing is removed before it is known what must stay. The daily clean up looks again.
		}
		if ( array() === $this->jobs->latest( array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 ) ) {
			$this->sweep_points();
		}
	}

	/**
	 * Mark a restore point failed; leave its parts to the grace protected sweep.
	 *
	 * @param Job        $job     Job.
	 * @param string     $message Translated message.
	 * @param \Exception $e       Cause.
	 */
	private function fail_point( Job $job, string $message, \Exception $e ): void {
		if ( JobStatus::COMPLETED === $job->status ) {
			// The backup's last save was refused: the job stops as a failed one, never "completed" with a backup nobody can see.
			$job->status = JobStatus::RUNNING;
		}
		if ( isset( $this->guards[ $job->id ] ) ) {
			$this->guards[ $job->id ]->check();
		}
		// The job first. When this save is refused too, the backup keeps its mark and the next request finishes it.
		FailureDetails::record( $job, $e, $message, $e instanceof DatabaseFailure ? $e->detail() : '' );
		$this->fail_after_cleanup( $job, FailureDetails::message( $e, $message ) );
		$row = $this->points->for_job( $job->id );
		if ( null !== $row ) {
			$this->points->fail( (int) $row['id'] );
		}
	}

	/**
	 * One unit of a full restore, failing it cleanly when it cannot go on.
	 *
	 * @param Job $job Full restore job.
	 * @throws Packed\DirectoryLimit When a request cannot safely continue.
	 * @throws \StageBridge\Storage\Packs\RowChanged When another writer changed the job; the request ends busy.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer keeps the storage; the request ends busy.
	 */
	private function restore_unit( Job $job ): void {
		if ( 'cleanup_failed' === $job->phase ) {
			$this->failed_cleanup_unit( $job );
			return;
		}
		$phase   = $job->phase;
		$restore = $this->restore_worker ?? new FullRestore(
			$this->points,
			$this->files->for_backups(),
			$this->database,
			function ( Job $restore ): bool {
				return $this->safety_unit( $restore );
			},
			function ( Job $restore, LocalDatabase $replaced ): int {
				return $this->replaced_unit( $restore, $replaced );
			},
			$this->clock
		);

		if ( null === $this->restore_worker ) {
			$restore->bind( $job, $this->guards[ $job->id ], $this->pack_budget ?? RequestBudget::files( $this->clock ) );
		}
		$this->restore_worker = $restore;

		// After a failed try at renaming keys, wait before the next one.
		if ( 'keys' === $phase && (float) ( $job->cursor['key_retry_at'] ?? 0 ) > $this->clock->now() ) {
			return;
		}

		$changed = ! in_array( $job->phase, array( 'verify', 'safety' ), true );
		try {
			$restore->unit( $job );
		} catch ( Packed\DirectoryLimit $e ) {
			$this->checkpoint_work( $job, true );
			throw $e;
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy $e ) {
			// Never a failed restore point or restore: the request ends busy and is retried. A busy
			// writer is another job using the same storage, such as a pull keeping its undo copies.
			throw $e;
		} catch ( \StageBridge\Kernel\IncompleteWork $e ) {
			$this->checkpoint_work( $job, true );
			$this->pack_yield = true;
			return;
		} catch ( \StageBridge\Storage\Packs\SaveRefused | Packed\DatabaseUnavailable $e ) {
			if ( 'cleanup' === $phase ) {
				// Everything is restored and saved as such, only the end is not. The next request ends it, so it never says it stopped part way.
				$this->pack_yield = true;
				return;
			}
			if ( $e instanceof \StageBridge\Storage\Packs\SaveRefused ) {
				$this->fail_restore( $job, $changed ? __( 'The restore stopped part way.', 'stagebridge' ) : __( 'The restore could not be completed. Nothing was changed.', 'stagebridge' ), $e );
				return;
			}
			// A brief database failure is not damage: the point stays unflagged and can be used again.
			$this->fail_restore(
				$job,
				$changed
					? __( 'The restore stopped part way because of a temporary database problem. Try the restore again.', 'stagebridge' )
					: __( 'The restore could not continue because of a temporary database problem. Nothing was changed. Try the restore again.', 'stagebridge' ),
				$e
			);
			return;
		} catch ( \StageBridge\Storage\Packs\FilesUnavailable $e ) {
			// The files may be whole: the point stays unflagged and can be used again.
			$this->fail_restore( $job, $changed ? __( 'The restore stopped part way because StageBridge could not read the files of the full backup right now. Try the restore again, or use the backup made just before the restore to go back.', 'stagebridge' ) : self::unreadable_message() . ' ' . __( 'Nothing was changed.', 'stagebridge' ), $e );
			return;
		} catch ( Packed\FolderMoved $e ) {
			$this->fail_restore( $job, $changed ? __( 'The restore stopped part way. Use the backup made just before the restore to go back.', 'stagebridge' ) : self::moved_message( $e ) . ' ' . __( 'Nothing was changed.', 'stagebridge' ), $e );
			return;
		} catch ( CorruptRecoveryCopy $e ) {
			$this->points->packed()->bind_point( (int) $job->scope['restore_point'] );
			$this->points->packed()->report_point();
			$this->fail_restore(
				$job,
				$changed
					? __( 'The full backup is damaged, so the restore stopped part way.', 'stagebridge' )
					: __( 'The full backup is damaged, so it was not restored. Nothing was changed.', 'stagebridge' ),
				$e
			);
			return;
		} catch ( StorageFull $e ) {
			$this->fail_restore( $job, $changed ? __( 'There is not enough space, so the restore stopped part way. Free some disk space or raise the storage limit.', 'stagebridge' ) : __( 'There is not enough space for the backup made just before the restore, so nothing was restored. Free some disk space or raise the storage limit.', 'stagebridge' ), $e );
			return;
		} catch ( UnsafePath $e ) {
			$this->fail_restore( $job, __( 'StageBridge stopped because a path was unsafe, for example a symlink.', 'stagebridge' ), $e );
			return;
		} catch ( FilesystemUnavailable $e ) {
			$this->fail_restore( $job, __( 'WordPress needs FTP or SSH credentials to write these files, so StageBridge stopped.', 'stagebridge' ), $e );
			return;
		} catch ( \RuntimeException $e ) {
			if ( ! $changed && isset( $job->metrics['missing_rows'] ) ) {
				// No failure but a question, which says itself that nothing was changed.
				$this->fail_restore( $job, $e->getMessage(), $e );
				return;
			}
			$this->fail_restore( $job, $changed ? __( 'The restore stopped part way.', 'stagebridge' ) : __( 'The restore could not be completed. Nothing was changed.', 'stagebridge' ), $e );
			return;
		}

		// The unit saved the job as it left it. Only what is added here is saved again.
		$added = false;
		if ( ! empty( $job->cursor['key_failed'] ) ) {
			$cursor                 = $job->cursor;
			$cursor['key_retry_at'] = (int) ceil( $this->clock->now() ) + FullRestore::KEY_RETRY_SECONDS;
			unset( $cursor['key_failed'] );
			$job->cursor = $cursor;
			$added       = true;
		}
		if ( in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
			$job->finished_at = (int) $this->clock->now();
			$added            = true;
		}
		if ( $added ) {
			$this->checkpoint_work( $job, true );
		}
	}

	/**
	 * Fail a full restore and drop any working tables it made.
	 *
	 * @param Job        $job     Job.
	 * @param string     $message Translated message.
	 * @param \Exception $e       Cause.
	 * @param bool       $paused  Whether the site was used on since, so that going back is about the files only.
	 */
	private function fail_restore( Job $job, string $message, \Exception $e, bool $paused = false ): void {
		if ( isset( $this->guards[ $job->id ] ) ) {
			$this->guards[ $job->id ]->check();
		}
		// The server's error stays in the job detail, for administrators only.
		FailureDetails::record( $job, $e, $message, $e instanceof DatabaseFailure ? $e->detail() : '' );
		$detail = FailureDetails::for_person( $job );
		if ( '' !== $detail && $detail !== $message ) {
			/* translators: 1: restore guidance, 2: specific failure reason. */
			$message = sprintf( __( '%1$s %2$s', 'stagebridge' ), $message, $detail );
		}
		if ( ! empty( $job->cursor['safety_job'] ) && ( ! $paused || array( RestorePoints::DATABASE ) !== ( $job->cursor['parts'] ?? null ) ) ) {
			try {
				$back = $this->ways_back( $this->stopped_restores( $job ) );
			} catch ( Packed\DatabaseUnavailable $unread ) {
				$back = array();
			}
			$named = array_filter( array_column( $back, 'oldest' ) );
			foreach ( $back as $row ) {
				if ( ! $row['oldest'] ) {
					continue;
				}
				$point = $this->describe_point( $row );
				if ( $paused ) {
					/* translators: 1: name of a full backup, 2: date and time it was made. */
					$message .= ' ' . sprintf( __( 'To put the files back as they were, restore the full backup "%1$s" made on %2$s without its database.', 'stagebridge' ), $point['label'], \StageBridge\Admin\Admin::date( $point['created_at'] ) );
					continue;
				}
				/* translators: 1: name of a full backup, 2: date and time it was made. */
				$message .= ' ' . sprintf( __( 'To go back, restore the full backup "%1$s" made on %2$s. It is the oldest one left from before a restore that stopped.', 'stagebridge' ), $point['label'], \StageBridge\Admin\Admin::date( $point['created_at'] ) );
			}
			if ( array() !== $named && count( $back ) > count( $named ) ) {
				$message .= ' ' . __( 'The backups made before later tries are kept too. They hold what was changed on the site since, and may hold a half restored site.', 'stagebridge' );
			}
		}
		$this->fail_after_cleanup( $job, $message );
	}

	/**
	 * Save a job when its request ends. A backup whose last files or rows are refused now ends as failed, as in the
	 * middle of the request: the next request would only be refused the same again.
	 *
	 * A refused save of the job itself is passed on. The next request goes on from the save before it.
	 *
	 * @param Job $job Guarded job with unsaved work.
	 * @throws \StageBridge\Storage\Packs\RowChanged When another writer changed the job.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When another writer has the job or the storage.
	 * @throws \StageBridge\Storage\Packs\SaveRefused When the database did not take the save of the job.
	 * @throws Packed\DatabaseUnavailable When the database is gone.
	 * @throws \StageBridge\Kernel\IncompleteWork When the work has to go on in the next request.
	 * @throws \RuntimeException When a job that is no backup cannot be saved.
	 */
	private function save_pending( Job $job ): void {
		unset( $this->pending_jobs[ $job->id ] );
		try {
			$this->save_guarded( $job );
		} catch ( \StageBridge\Storage\Packs\RowChanged | \StageBridge\Storage\Packs\WriterBusy | \StageBridge\Storage\Packs\SaveRefused | Packed\DatabaseUnavailable | \StageBridge\Kernel\IncompleteWork $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			if ( RestorePoints::JOB_CREATE !== $job->job_type ) {
				throw $e;
			}
			$this->fail_point( $job, $e instanceof StorageFull ? __( 'There is not enough space for this full backup. Free some disk space or raise the storage limit under Undo and backups in Settings, then try again.', 'stagebridge' ) : __( 'The full backup could not be made.', 'stagebridge' ), $e );
		}
	}

	/**
	 * The builder of a backup that ends without being finished stores nothing more.
	 *
	 * @param Job $job Backup, or another job, which has no builder.
	 */
	private function give_up_builder( Job $job ): void {
		if ( isset( $this->builders[ $job->id ] ) ) {
			$this->builders[ $job->id ]->give_up();
		}
	}

	/**
	 * Keep failure cleanup runnable under its existing guard.
	 *
	 * @param Job    $job Failed guarded work.
	 * @param string $message Authenticated failure report.
	 */
	private function fail_after_cleanup( Job $job, string $message ): void {
		if ( ! isset( $this->guards[ $job->id ] ) ) {
			$this->stop( $job, $message );
			return;
		}
		$this->give_up_builder( $job );
		$job->error                        = $message;
		$job->metrics['error_user_facing'] = true;
		$job->phase                        = 'cleanup_failed';
		$this->checkpoint_work( $job, true );
	}

	/**
	 * Remove one owned shadow or one bounded staging batch before terminal failure.
	 *
	 * @param Job $job Guarded failed owner.
	 * @throws \StageBridge\Storage\Packs\WriterBusy When this request no longer has the job.
	 */
	private function failed_cleanup_unit( Job $job ): void {
		$guard = $this->guards[ $job->id ];
		$work  = $this->points->work( $job );
		$work->bind( $guard );
		if ( RestorePoints::JOB_RESTORE === $job->job_type && empty( $job->cursor['swapped'] ) ) {
			$rows = $work->batch( 'shadow', $job->cursor['cleanup_after'] ?? 0, 1 );
			if ( array() !== $rows ) {
				$row = $rows[0];
				$guard->check();
				list( $shadow ) = $this->database->working_names( $row['data']['table'] );
				$this->database->without_foreign_key_checks(
					function () use ( $shadow ): void {
						$this->database->drop_working( $shadow );
					}
				);
				$job->cursor['cleanup_after'] = $row['id'];
				$this->checkpoint_work( $job, true );
				return;
			}
		}
		if ( RestorePoints::JOB_RESTORE === $job->job_type && isset( $job->cursor['pending_file']['path'] ) ) {
			$guard->check();
			try {
				( new Packed\FileCopy( $this->files->for_backups(), $guard, $job->operation_id ) )->discard( (string) $job->cursor['pending_file']['path'] );
			} catch ( \StageBridge\Storage\Packs\WriterBusy $e ) {
				throw $e;
			} catch ( \RuntimeException | UnsafePath $e ) {
				// A hidden file nothing reads. It never keeps the job from ending.
				unset( $e );
			}
		}
		if ( $work->cleanup() ) {
			if ( RestorePoints::JOB_RESTORE === $job->job_type ) {
				$this->keep_triggers( $guard );
			}
			$this->stop( $job, $job->error );
		}
	}

	/**
	 * Triggers of a restore that failed: back on the restored tables when it had swapped them. What
	 * cannot be put back stays noted for the next restore.
	 *
	 * @param \StageBridge\Storage\Packs\RequestGuard $guard Guard of the restore.
	 */
	private function keep_triggers( \StageBridge\Storage\Packs\RequestGuard $guard ): void {
		$triggers = $this->points->triggers( $this->database );
		try {
			$triggers->put_back( array( $guard, 'check' ) );
			if ( array() === $triggers->result()['lost'] ) {
				$triggers->forget();
			}
		} catch ( \RuntimeException $e ) {
			return; // The note stays.
		}
	}

	/**
	 * One unit of the safety restore point of a full restore.
	 *
	 * @param Job $restore Full restore job.
	 * @return bool Whether the safety restore point is complete.
	 * @throws StorageFull When there was no room for it.
	 * @throws DatabaseFailure When it could not be made otherwise.
	 */
	private function safety_unit( Job $restore ): bool {
		// The restore's lock was looked at right before this, at the start of its unit (FullRestore::unit()).
		$operation = Uuid::derive( $restore->operation_id, 'safety' );
		$child     = $this->safety_job ?? $this->jobs->find_by_operation( $operation );
		if ( null === $child ) {
			$restored = (string) ( $restore->scope['label'] ?? '' );
			$base     = isset( $restore->scope['base_label'] ) && is_string( $restore->scope['base_label'] ) ? $restore->scope['base_label'] : null;
			$label    = SafetyName::for_restore_of( $restored, $base, gmdate( 'Y-m-d', (int) $this->clock->now() ) );
			$child    = $this->create_point_job( array_map( 'strval', (array) ( $restore->cursor['parts'] ?? array() ) ), $label, $operation, $restore->id, SafetyName::base_of( $restored ) ?? $base );
		}
		if ( in_array( $child->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) && ! isset( $this->guards[ $child->id ] ) ) {
			$this->open_guard( $child );
		}
		$this->safety_job = $child;
		if ( JobStatus::READY === $child->status ) {
			$child->status     = JobStatus::RUNNING;
			$child->started_at = (int) $this->clock->now();
		}
		if ( JobStatus::RUNNING === $child->status ) {
			$this->point_unit( $child );
		}
		// The restore's own progress follows the safety backup's real work, so this stage moves like the others.
		// A whole number: the cursor is compared strictly after a round trip through JSON.
		$restore->cursor['safety_percent'] = (int) \StageBridge\Rest\JobProgress::of( $child )['percent'];
		if ( JobStatus::FAILED === $child->status ) {
			$detail = (string) ( $child->metrics['detail_admin'] ?? $child->metrics['detail'] ?? '' );
			if ( false !== stripos( $detail, 'space' ) || false !== stripos( $detail, 'quota' ) ) {
				throw new StorageFull( $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer detail, never rendered as HTML.
			}
			throw new DatabaseFailure( __( 'The backup made just before the restore could not be saved, so nothing was restored.', 'stagebridge' ), FailureDetails::clean( $child->error . ' ' . $detail ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( JobStatus::COMPLETED === $child->status ) {
			if ( ! $this->is_way_back( $child ) ) {
				throw new DatabaseFailure( __( 'The backup made just before the restore could not be saved, so nothing was restored.', 'stagebridge' ), 'The safety backup is not marked complete in the database.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$restore->cursor['safety_job'] = $child->id;
			return true;
		}
		return false;
	}

	/**
	 * One unit of the backup of the tables a full restore has just replaced.
	 *
	 * @param Job           $restore  Full restore job.
	 * @param LocalDatabase $replaced Those tables.
	 * @return int Its restore point once it is complete, else 0.
	 * @throws DatabaseFailure When it could not be made.
	 */
	private function replaced_unit( Job $restore, LocalDatabase $replaced ): int {
		$operation = Uuid::derive( $restore->operation_id, 'changes' );
		$child     = $this->changes_job ?? $this->jobs->find_by_operation( $operation );
		if ( null === $child ) {
			/* translators: %s: name of the full backup that was restored. */
			$label = sprintf( __( 'Database right before it was replaced by %s', 'stagebridge' ), SafetyName::display( (string) ( $restore->scope['label'] ?? '' ) ) );
			$child = $this->create_point_job( array( RestorePoints::DATABASE ), $label, $operation, $restore->id, null, true );
		}
		if ( in_array( $child->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) && ! isset( $this->guards[ $child->id ] ) ) {
			$this->open_guard( $child );
		}
		$this->changes_job = $child;
		if ( JobStatus::READY === $child->status ) {
			$child->status     = JobStatus::RUNNING;
			$child->started_at = (int) $this->clock->now();
		}
		if ( JobStatus::RUNNING === $child->status ) {
			$this->point_unit( $child, $replaced );
		}
		$restore->cursor['changes_percent'] = (int) \StageBridge\Rest\JobProgress::of( $child )['percent'];
		if ( JobStatus::FAILED === $child->status ) {
			throw new DatabaseFailure( __( 'The database as it was right before it was replaced could not be saved.', 'stagebridge' ), FailureDetails::clean( $child->error . ' ' . (string) ( $child->metrics['detail_admin'] ?? $child->metrics['detail'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( JobStatus::COMPLETED !== $child->status ) {
			return 0;
		}
		$row = $this->is_way_back( $child ) ? $this->points->for_job( $child->id ) : null;
		$this->answered();
		if ( null === $row ) {
			throw new DatabaseFailure( __( 'The database as it was right before it was replaced could not be saved.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return (int) $row['id'];
	}

	/**
	 * Whether a backup a restore made is in the database as a complete backup that the list offers, whatever its job says.
	 *
	 * A full restore changes nothing before this holds: after it, the safety backup is the only way back.
	 *
	 * @param Job $child Safety backup's job.
	 * @throws Packed\DatabaseUnavailable When the database did not answer. The restore then stops with nothing changed.
	 */
	private function is_way_back( Job $child ): bool {
		$row = $this->points->for_job( $child->id );
		$this->answered();
		// What RestorePoints::all() lists as whole, and manifest() opens.
		return null !== $row && RestorePoints::STATUS_COMPLETE === $row['status'] && 2 === ( $row['summary']['format'] ?? null ) && empty( $row['summary']['damage'] );
	}

	/**
	 * Create a restore point job and its row.
	 *
	 * @param string[]    $parts        Parts.
	 * @param string      $label        Label.
	 * @param string      $operation_id Operation ID.
	 * @param int         $restore      Full restore it runs inside, or 0.
	 * @param string|null $base      Original name of the point a safety point stands for.
	 * @param bool        $beside       Whether it takes no place in the limit of full backups, see RestorePoints::over_limit().
	 */
	private function create_point_job( array $parts, string $label, string $operation_id, int $restore, ?string $base = null, bool $beside = false ): Job {
		$job           = new Job( $operation_id, 0, '', (int) $this->clock->now() );
		$job->job_type = RestorePoints::JOB_CREATE;
		$job->status   = JobStatus::READY;
		$job->phase    = 'start';
		$job->scope    = array(
			'parts'          => array_values( $parts ),
			'label'          => sanitize_text_field( $label ),
			'parent'         => $restore,
			'storage_format' => StorageReset::FORMAT,
		);
		if ( 0 === $restore ) {
			$job->cursor = array( self::WORKED_KEY => (int) $this->clock->now() );
		}
		if ( null !== $base && '' !== $base ) {
			// The original point's name, so the next safety name never depends on this one's wording.
			$job->scope['base_label'] = sanitize_text_field( $base );
		}
		if ( $beside ) {
			$job->scope['beside'] = true;
		}
		$job = $this->jobs->create( $job );
		$this->points->open( $job->id, $operation_id, (string) $job->scope['label'], $parts, $beside );
		return $job;
	}

	/**
	 * Original name stored with a safety point, when it has one.
	 *
	 * @param array<string, mixed> $point Restore point row.
	 */
	private function base_label_of( array $point ): ?string {
		$made = $this->jobs->find( (int) ( $point['job_id'] ?? 0 ) );
		$base = null === $made ? null : ( $made->scope['base_label'] ?? null );
		return is_string( $base ) && '' !== $base ? $base : null;
	}

	/**
	 * Restore point IDs held by live download pins, by open full restores and by those that stopped part way.
	 *
	 * @return list<int>
	 */
	private function in_use(): array {
		$tries = $this->stopped_restores();
		return array_merge( $this->points->active_downloads(), $this->restores_using(), array_keys( $this->ways_back( $tries ) ), self::tried( $tries ), $this->saved_meanwhile() );
	}

	/**
	 * The backups that hold what was saved while a full restore ran. They stay some days, whatever the limit and the age of
	 * full backups say, so a person has time to read the result and get something back. A person may delete them.
	 * They take no place in that limit, so no other backup goes earlier for them (RestorePoints::over_limit()). One of
	 * a restore that failed later stays as long, also when nobody knows any more whether it holds something new.
	 *
	 * @return list<int> Restore point IDs.
	 * @throws Packed\DatabaseUnavailable When the database does not answer. No answer never means that nothing is kept.
	 */
	private function saved_meanwhile(): array {
		$ids  = array();
		$jobs = $this->jobs->latest( array( RestorePoints::JOB_RESTORE ), array( JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED ), 0, self::RESTORES_READ );
		$this->answered();
		foreach ( $jobs as $job ) {
			if ( (int) $job->finished_at + self::REGRET <= (int) $this->clock->now() ) {
				continue;
			}
			$point = (int) ( $job->metrics['report']['changes']['restore_point'] ?? 0 );
			if ( JobStatus::FAILED === $job->status ) {
				$child = $this->jobs->find_by_operation( Uuid::derive( $job->operation_id, 'changes' ) );
				$this->answered();
				$row = null === $child ? null : $this->points->for_job( $child->id );
				$this->answered();
				$point = (int) ( $row['id'] ?? 0 );
			}
			if ( $point > 0 ) {
				$ids[] = $point;
			}
		}
		return $ids;
	}

	/**
	 * The full restores that stopped after they changed the site, oldest first, with the parts still held for them.
	 *
	 * A part is held until a later restore has finished it, and for REGRET after that.
	 *
	 * An open restore has not stopped: restores_using() holds what it needs.
	 *
	 * @param Job|null $only Only for the parts of this restore that none has finished. It counts even while it is still open.
	 * @return list<array{job: Job, parts: array<string, int>}> Each part with the end of its hold, or 0 when no restore has finished it.
	 * @throws Packed\DatabaseUnavailable When the database does not answer. No answer never means that nothing is kept.
	 */
	private function stopped_restores( ?Job $only = null ): array {
		$now   = (int) $this->clock->now();
		$ends  = array();
		$tries = array();
		$jobs  = $this->jobs->latest( array( RestorePoints::JOB_RESTORE ), array(), 0, self::RESTORES_READ );
		$this->answered();
		foreach ( $jobs as $job ) {
			$parts = array_map( 'strval', (array) ( $job->cursor['parts'] ?? $job->scope['parts'] ?? array() ) );
			if ( in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
				// Newest first, so the first restore that finished after a try decides.
				$ends = array_fill_keys( $parts, (int) $job->finished_at + self::REGRET ) + $ends;
				continue;
			}
			if ( null !== $only ) {
				$parts = array_intersect( $parts, array_map( 'strval', (array) ( $only->cursor['parts'] ?? array() ) ) );
			}
			$held = array();
			foreach ( $parts as $part ) {
				$end = $ends[ $part ] ?? 0;
				if ( 0 === $end || ( null === $only && $end > $now ) ) {
					$held[ $part ] = $end;
				}
			}
			$open = in_array( $job->status, DeploymentService::OPEN, true ) && ( null === $only || $only->id !== $job->id );
			if ( array() !== $held && ! $open && ! empty( $job->cursor['safety_job'] ) ) {
				$tries[] = array(
					'job'   => $job,
					'parts' => $held,
				);
			}
		}
		return array_reverse( $tries );
	}

	/**
	 * The backups made just before the full restores that stopped part way.
	 *
	 * The oldest one holds the site as it was before the first try. A later one may hold a half restored
	 * site, or work a person did after an earlier try, and nothing tells the two apart. So all of them stay
	 * until a restore of those parts has finished, and some days more. The limit and the age of full backups never remove them.
	 * A person may.
	 *
	 * @param list<array{job: Job, parts: array<string, int>}> $tries stopped_restores().
	 * @return array<int, array<string, mixed>> Rows by ID, with oldest: whether it is the oldest whole one for a part, and until: the end of the hold, or 0 when no restore has finished.
	 * @throws Packed\DatabaseUnavailable When the database does not answer.
	 */
	private function ways_back( array $tries ): array {
		$rows  = array();
		$found = array();
		foreach ( $tries as $try ) {
			$row = $this->points->for_job( (int) $try['job']->cursor['safety_job'] );
			$this->answered();
			if ( null === $row || RestorePoints::STATUS_COMPLETE !== $row['status'] || $this->points->surely_damaged( $row ) ) {
				continue; // A damaged one can't be restored, so it is no way back.
			}
			$oldest = false;
			foreach ( $try['parts'] as $part => $end ) {
				// Tries before and after a restore that finished each have their own oldest one.
				$oldest                 = $oldest || ! isset( $found[ $part ][ $end ] );
				$found[ $part ][ $end ] = true;
			}
			$rows[ (int) $row['id'] ] = $row + array(
				'oldest' => $oldest,
				'until'  => in_array( 0, $try['parts'], true ) ? 0 : (int) max( $try['parts'] ),
			);
		}
		return $rows;
	}

	/**
	 * The backups that restores which stopped part way were restoring, so they can be tried again until one has finished.
	 *
	 * @param list<array{job: Job, parts: array<string, int>}> $tries stopped_restores().
	 * @return list<int> Restore point IDs.
	 */
	private static function tried( array $tries ): array {
		$ids = array();
		foreach ( $tries as $try ) {
			if ( in_array( 0, $try['parts'], true ) ) {
				$ids[] = (int) ( $try['job']->scope['restore_point'] ?? 0 );
			}
		}
		return $ids;
	}

	/**
	 * Stop when the last query failed.
	 *
	 * @throws Packed\DatabaseUnavailable When it did.
	 */
	private function answered(): void {
		if ( '' !== (string) $this->wpdb->last_error ) {
			throw new Packed\DatabaseUnavailable( 'The full restores of the site could not be read.' );
		}
	}

	/**
	 * Restore point IDs an open full restore uses: the one it restores and its safety restore point.
	 *
	 * @return list<int>
	 * @throws Packed\DatabaseUnavailable When the database does not answer. No answer never means that nothing is used.
	 */
	private function restores_using(): array {
		$ids  = array();
		$jobs = $this->jobs->latest( array( RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 20 );
		$this->answered();
		foreach ( $jobs as $job ) {
			$ids[] = (int) ( $job->scope['restore_point'] ?? 0 );
			foreach ( self::CHILDREN as $name ) {
				$child = $this->jobs->find_by_operation( Uuid::derive( $job->operation_id, $name ) );
				$this->answered();
				$row = null === $child ? null : $this->points->for_job( $child->id );
				$this->answered();
				if ( null !== $row ) {
					$ids[] = (int) $row['id'];
				}
			}
		}
		return $ids;
	}

	/**
	 * Entries of a deployment's checkpoint with labels and states.
	 *
	 * The committed items are read a page at a time, for the labels and the entries, so only the rows
	 * built so far are held, never every item. With an action, only entries with that action are listed,
	 * and only they are compared with the destination. A need limits only those comparisons.
	 *
	 * @param Job    $deployment Deployment.
	 * @param string $action     Only entries with this rollback action, or every entry when empty.
	 * @param int    $need       With a number, stop comparing entries with the site once that many entries that History offers to
	 *                           bring back are found. The entries then returned may hold more, or less when there are fewer.
	 * @return list<array<string, mixed>>
	 */
	private function entries( Job $deployment, string $action = '', int $need = 0 ): array {
		return $this->entries_from( $deployment, $action, $need, -1, 0, 0 )['entries'];
	}

	/**
	 * Entries of a deployment's checkpoint from a position in run order, a page at a time.
	 *
	 * @param Job    $deployment Deployment.
	 * @param string $action     Only entries with this rollback action, or every entry when empty.
	 * @param int    $need       Stop once that many entries History offers to bring back are found, 0 for no stop.
	 * @param int    $seq        Seq of the last deployment item already listed, -1 from the start.
	 * @param int    $id         ID of that item, 0 from the start.
	 * @param int    $limit      Most entries, 0 for all.
	 * @return array{entries: list<array<string, mixed>>, next: string|null} The entries, and where the next page starts when the limit was reached.
	 */
	private function entries_from( Job $deployment, string $action, int $need, int $seq, int $id, int $limit ): array {
		try {
			$context = $this->context( $deployment );
		} catch ( \Exception $e ) {
			$context = null;
		}
		$paths   = self::path_reader( $context );
		$entries = array();
		$next    = null;
		$page    = array();
		$count   = 0;
		$last    = null;
		foreach ( $this->jobs->each_from( $deployment->id, $seq, $id, false, self::ENTRY_PAGE ) as $item ) {
			if ( ! CheckpointEntry::changed( $item ) ) {
				continue;
			}
			$is_entry = null !== CheckpointEntry::of( $item );
			if ( $limit > 0 && $is_entry && $count >= $limit ) {
				// One more entry exists: the next page starts after the last item listed.
				$next = $last->seq . '.' . $last->id;
				break;
			}
			$page[] = $item;
			$last   = $item;
			if ( $is_entry ) {
				++$count;
			}
			if ( count( $page ) >= self::ENTRY_PAGE ) {
				if ( $this->entry_rows( $deployment, $context, $paths, $page, $action, $need, $entries ) ) {
					return array(
						'entries' => $entries,
						'next'    => null,
					);
				}
				$page = array();
			}
		}
		$this->entry_rows( $deployment, $context, $paths, $page, $action, $need, $entries );
		return array(
			'entries' => $entries,
			'next'    => $next,
		);
	}

	/**
	 * Rows of one page of committed items, added to the entries listed so far.
	 *
	 * @param Job                        $deployment Deployment.
	 * @param SyncContext|null           $context    Context, null when the sites cannot be read.
	 * @param \Closure                   $paths      Path reader (path_reader()).
	 * @param JobItem[]                  $items      Committed items of the page.
	 * @param string                     $action     Only entries with this rollback action, or every entry when empty.
	 * @param int                        $need       Stop once that many entries History offers to bring back are found, 0 for no stop.
	 * @param list<array<string, mixed>> $entries    Entries listed so far, added to.
	 * @return bool Whether the need is met, so no more pages are read.
	 *
	 * @phpstan-param \Closure(string): string $paths
	 * @phpstan-param list<JobItem> $items
	 */
	private function entry_rows( Job $deployment, ?SyncContext $context, \Closure $paths, array $items, string $action, int $need, array &$entries ): bool {
		if ( array() === $items ) {
			return false;
		}
		$this->label( $deployment, $context, $items );
		$committed = array();
		$wanted    = array();
		$owners    = array();
		foreach ( $items as $item ) {
			$committed[ $item->uuid ] = $committed[ $item->uuid ] ?? $item;
			$entry                    = CheckpointEntry::of( $item );
			if ( null !== $entry && ( '' === $action || $action === $entry->action() ) ) {
				$wanted[] = $entry;
				if ( null !== $entry->follows_owner() ) {
					$owners[] = $entry->follows_owner();
				}
			}
		}
		// An overlay's owner may be on another page: read the owners this page lacks in one query.
		$missing = array_values( array_diff( array_unique( $owners ), array_keys( $committed ) ) );
		if ( array() !== $missing ) {
			foreach ( $this->jobs->items_by_uuids( $deployment->id, $missing ) as $uuid => $owner ) {
				if ( ItemStatus::COMMITTED === $owner->status ) {
					$committed[ $uuid ] = $owner;
				}
			}
		}
		// With a need, the entries are read in groups and reading stops as soon as enough can be shown.
		$groups = $need > 0 ? array_chunk( $this->removable( $wanted ), max( $need, 10 ) ) : array( $wanted );
		foreach ( $groups as $group ) {
			$kept = array();
			try {
				$kept         = null === $context ? array() : $this->read_ahead( $group, $committed, $deployment, $context );
				$now          = null === $context ? array() : self::now_together( $group, $kept, $context );
				$this->absent = array();
				$first        = count( $entries );
				foreach ( $group as $entry ) {
					$row   = array(
						'uuid'   => $entry->uuid(),
						'type'   => $entry->type(),
						'action' => $entry->action(),
						'label'  => $entry->label(),
						'key'    => (string) $entry->destination_key(),
						'state'  => null === $context ? 'unavailable' : $this->state( $entry, $deployment, $context, $committed, $kept[ $entry->uuid() ] ?? null, $now[ $entry->uuid() ] ?? null ),
					);
					$stays = null === $context || ! in_array( $row['state'], array( 'restorable', 'changed', CheckpointEntry::PART_WRITTEN ), true ) ? null : $this->stays( $entry, $deployment, $context );
					if ( null !== $stays ) {
						$row['state']  = 'kept';
						$row['reason'] = $stays;
					}
					if ( null !== $context && PluginSettingAdapter::TYPE === $entry->type() && Rollback::REOPEN !== $entry->action() && 'unavailable' !== $row['state']
						&& Rollback::unowned( $context->destination()->adapter( $entry->type() ), Rollback::current_key( $context, $entry ), $entry->checkpoint_fingerprint() ) ) {
						$row['state']  = 'kept';
						$row['reason'] = Rollback::unowned_note();
					}
					if ( FileAdapter::TYPE === $entry->type() ) {
						// A long path is kept under a hash key: the panel groups files by their real path.
						$row['path'] = $paths( $row['key'] );
					}
					if ( null !== $context && 'restorable' === $row['state'] && Rollback::makes_again( $context, $entry ) ) {
						// Its Undo opens its review first (auto_runnable()), which asks. No question comes before that.
						$row['makes_again'] = true;
					}
					$entries[] = $row;
					// What WordPress cached to compare this entry is not kept for the rest of the request.
					MemoryRelief::trim();
				}
				foreach ( null === $context ? array() : $this->plugin_off( $context ) as $uuid => $off ) {
					for ( $at = $first, $end = count( $entries ); $at < $end; $at++ ) {
						if ( $uuid === $entries[ $at ]['uuid'] && 'unavailable' !== $entries[ $at ]['state'] ) {
							$entries[ $at ]['state']  = 'kept';
							$entries[ $at ]['reason'] = KeptByUndo::plugin_off_note();
						}
					}
				}
			} finally {
				if ( null !== $context ) {
					$this->forget_read_ahead( $context );
				}
			}
			if ( $need > 0 && count( HistoryScreen::bring_back_rows( $entries ) ) >= $need ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The entries History can offer to bring back, whatever their state: not a plugin or theme switched on or off.
	 *
	 * @param CheckpointEntry[] $entries Entries.
	 * @return list<CheckpointEntry>
	 */
	private function removable( array $entries ): array {
		return array_values(
			array_filter(
				$entries,
				static function ( CheckpointEntry $entry ): bool {
					return ! in_array( $entry->type(), array( PluginStateAdapter::TYPE, ThemeStateAdapter::TYPE ), true );
				}
			)
		);
	}

	/**
	 * Read what the states of many entries need in a few queries: their copies, local keys and baselines.
	 *
	 * Only entries whose copies are kept go on to be compared with the site, so only their keys and
	 * baselines are read. The answers are used until forget_read_ahead().
	 *
	 * @param CheckpointEntry[]      $wanted     Entries to show.
	 * @param array<string, JobItem> $committed  Committed items of the deployment by resource UUID.
	 * @param Job                    $deployment Deployment.
	 * @param SyncContext            $context    Context.
	 * @return array<string, bool> Whether each entry's copies are kept, by resource UUID. Entries that keep Keep choices have none.
	 */
	private function read_ahead( array $wanted, array $committed, Job $deployment, SyncContext $context ): array {
		$references = array();
		foreach ( $wanted as $entry ) {
			if ( Rollback::REOPEN === $entry->action() ) {
				continue;
			}
			$references[] = $entry->recovery_ref();
			$owner_entry  = null === $entry->follows_owner() || ! isset( $committed[ $entry->follows_owner() ] ) ? null : CheckpointEntry::of( $committed[ $entry->follows_owner() ] );
			$references[] = null === $owner_entry ? null : $owner_entry->recovery_ref();
		}
		$references = array_values( array_filter( $references, 'is_string' ) );
		$this->read_ahead_copies( $references );
		$kept  = array();
		$uuids = array();
		foreach ( $wanted as $entry ) {
			if ( Rollback::REOPEN !== $entry->action() ) {
				$kept[ $entry->uuid() ] = $this->copies_kept( $entry, $deployment, $committed );
				if ( ! $kept[ $entry->uuid() ] ) {
					continue;
				}
			}
			$uuids[] = $entry->uuid();
		}
		$stores = array( $context->destination()->identities(), $context->baseline() );
		foreach ( $stores as $index => $store ) {
			if ( $store instanceof ReadsAhead && array() !== $uuids && ( 0 === $index || $store !== $stores[0] ) ) {
				$store->read_ahead( $uuids );
			}
		}
		return $kept;
	}

	/**
	 * Answer from the database again after read_ahead().
	 *
	 * @param SyncContext $context Context.
	 */
	private function forget_read_ahead( SyncContext $context ): void {
		foreach ( array( $context->destination()->identities(), $context->baseline() ) as $store ) {
			if ( $store instanceof ReadsAhead ) {
				$store->forget_read_ahead();
			}
		}
	}

	/**
	 * Whether the copies an entry's undo needs are kept: its own, and its owner's when it follows one.
	 *
	 * @param CheckpointEntry             $entry      Entry.
	 * @param Job                         $deployment Deployment.
	 * @param array<string, JobItem>|null $committed  Committed items of the deployment by resource UUID, or null to read the owner's item.
	 */
	private function copies_kept( CheckpointEntry $entry, Job $deployment, ?array $committed ): bool {
		$reference = $entry->recovery_ref();
		if ( null !== $reference && ! $this->copy_available( $reference, $deployment ) ) {
			return false;
		}
		$owner = $entry->follows_owner();
		if ( null !== $owner ) {
			$item        = null === $committed ? $this->jobs->find_item( $deployment->id, $owner ) : ( $committed[ $owner ] ?? null );
			$owner_entry = null === $item ? null : CheckpointEntry::of( $item );
			if ( null === $owner_entry || ( null !== $owner_entry->recovery_ref() && ! $this->copy_available( $owner_entry->recovery_ref(), $deployment ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Of the entries state() just found absent, those that only read so because their plugin is off. Asked once for each type.
	 *
	 * @param SyncContext $context Context.
	 * @return array<string, true> By UUID.
	 */
	private function plugin_off( SyncContext $context ): array {
		$off = array();
		foreach ( $this->absent as $type => $uuids ) {
			$adapter = $context->destination()->adapter( (string) $type );
			try {
				foreach ( $adapter instanceof KnowsUnregistered ? $adapter->unregistered( array_map( 'strval', array_keys( $uuids ) ) ) : array() as $key ) {
					$off[ $uuids[ $key ] ] = true;
				}
			} catch ( \RuntimeException $e ) {
				// The list is shown without it. Undo itself asks again, and stops when it gets no answer.
				continue;
			}
		}
		$this->absent = array();
		return $off;
	}

	/**
	 * Why Undo leaves something the pull or push created on this site, as its plan will say (Rollback), or null
	 * when Undo removes it.
	 *
	 * @param CheckpointEntry $entry      Entry.
	 * @param Job             $deployment Deployment.
	 * @param SyncContext     $context    Context.
	 */
	private function stays( CheckpointEntry $entry, Job $deployment, SyncContext $context ): ?string {
		if ( ! KeptByUndo::brought( $entry ) ) {
			return null;
		}
		if ( isset( $this->kept_by_undo( $deployment, $context )[ $entry->uuid() ] ) ) {
			return KeptByUndo::note();
		}
		$adapter = $context->destination()->adapter( $entry->type() );
		$key     = $context->destination()->identities()->local_key_for( $entry->uuid() ) ?? $entry->destination_key();
		return Rollback::REMOVE === $entry->action() && null !== $key ? KeptByUndo::refusal( $adapter, $key ) : null;
	}

	/**
	 * What Undo leaves because a product that stays uses it. A long list is remembered for two minutes, because
	 * the browser asks for the pages of a large pull one after another. Only the panel reads it: Undo itself
	 * always works it out again.
	 *
	 * @param Job         $deployment Deployment.
	 * @param SyncContext $context    Context.
	 * @return array<string, true>
	 */
	private function kept_by_undo( Job $deployment, SyncContext $context ): array {
		if ( null !== $this->kept && $this->kept['job'] === $deployment->id ) {
			return $this->kept['uuids'];
		}
		$name  = self::KEPT_TRANSIENT . $deployment->id;
		$uuids = get_transient( $name );
		if ( ! is_array( $uuids ) ) {
			try {
				$uuids = KeptByUndo::of( $this->jobs, $context, $deployment );
			} catch ( \RuntimeException $e ) {
				// The list is shown without it. Undo works it out again before it plans anything, and stops when it cannot.
				$uuids = array();
			}
			if ( count( $uuids ) > self::ENTRY_PAGE ) {
				set_transient( $name, $uuids, 2 * MINUTE_IN_SECONDS );
			}
		}
		$this->kept = array(
			'job'   => $deployment->id,
			'uuids' => $uuids,
		);
		return $uuids;
	}

	/**
	 * Where a resource stands compared with its checkpoint.
	 *
	 * @param CheckpointEntry             $entry      Entry.
	 * @param Job                         $deployment Deployment.
	 * @param SyncContext                 $context    Context.
	 * @param array<string, JobItem>|null $committed Committed items of the deployment by resource UUID, or null to read the owner's item.
	 * @param bool|null                   $kept       Whether its copies are kept, when already known.
	 * @param string|null                 $now        Its fingerprint, when now_together() just read it.
	 */
	private function state( CheckpointEntry $entry, Job $deployment, SyncContext $context, ?array $committed = null, ?bool $kept = null, ?string $now = null ): string {
		if ( Rollback::REOPEN === $entry->action() ) {
			// A Keep choice compares no site content: only whose baseline it is now.
			try {
				$baseline = $context->baseline()->get( $entry->uuid() );
			} catch ( \Exception $e ) {
				return 'unavailable';
			}
			if ( null !== $baseline && $baseline->job_id() === $deployment->id ) {
				return 'restorable';
			}
			$previous = $entry->previous_baseline();
			$back     = null === $previous ? ( null === $baseline || $baseline->is_tombstoned() ) : ( null !== $baseline && $baseline->fingerprint() === $previous['fingerprint'] && $baseline->state() === $previous['state'] );
			return $back ? 'restored' : 'changed';
		}
		if ( ! ( $kept ?? $this->copies_kept( $entry, $deployment, $committed ) ) ) {
			return 'unavailable';
		}
		try {
			$key     = Rollback::current_key( $context, $entry );
			$adapter = null === $key ? null : $context->destination()->adapter( $entry->type() );
			$current = null === $key || null === $adapter ? null : ( $now ?? $adapter->fingerprint( $key ) );
			if ( null !== $key && null === $current && $adapter instanceof KnowsUnregistered ) {
				$this->absent[ $entry->type() ][ $key ] = $entry->uuid();
			}
			$fields = Rollback::REMOVE === $entry->action() ? null : $entry->selected_fields();
			if ( null !== $fields && null !== $adapter && null !== $current ) {
				// Only the fields the pull or push wrote are compared, as Rollback compares them. The marks it
				// recorded are of those fields, so the whole product never matches them.
				$current = Fingerprint::of( FieldSelection::values( $adapter->export( $key ), $fields ) );
				if ( $current !== $entry->checkpoint_fingerprint() && $current !== $entry->deployed_fingerprint() && $adapter instanceof LegacySelectedFields ) {
					// Recorded by an earlier version, in the form it kept these fields in.
					$legacy  = Fingerprint::of( FieldSelection::values( $adapter->legacy_export( $key ), $fields ) );
					$current = in_array( $legacy, array( $entry->checkpoint_fingerprint(), $entry->deployed_fingerprint() ), true ) ? $legacy : $current;
				}
			}
		} catch ( \Exception $e ) {
			return 'unavailable';
		}

		$baseline = $context->baseline()->get( $entry->uuid() );
		if ( $current === $entry->checkpoint_fingerprint() ) {
			return 'restored';
		}
		$ours = null !== $baseline && $baseline->job_id() === $deployment->id;
		if ( $current === $entry->deployed_fingerprint() ) {
			return $ours ? 'restorable' : 'changed';
		}
		if ( $ours && null !== $key && null !== $current && null === $entry->selected_fields()
			&& \StageBridge\Kernel\KeptLinks::as_deployed( $baseline, $context->destination()->name(), $context->destination()->adapter( $entry->type() ), $key, $entry->deployed_fingerprint() ) ) {
			// Relinked here only by StageBridge keeping a group together.
			return 'restorable';
		}
		if ( null !== $current && $entry->removed_it() ) {
			return 'resurrected';
		}
		return $entry->still_as_left( $current, $baseline ) ? CheckpointEntry::PART_WRITTEN : 'changed';
	}

	/**
	 * Fingerprints of the resources of some entries as they are now, a page read together where the adapter can.
	 *
	 * Only for the list, which asks nothing twice: an Undo compares each resource itself. One that is gone, that
	 * could not be read or whose adapter reads one at a time is missing, and state() reads it on its own.
	 *
	 * @param CheckpointEntry[]   $entries Entries, their identities read ahead.
	 * @param array<string, bool> $kept    Whether the copies of an entry are kept (read_ahead()).
	 * @param SyncContext         $context Context.
	 * @return array<string, string> Fingerprint by resource UUID.
	 */
	private static function now_together( array $entries, array $kept, SyncContext $context ): array {
		$groups = array();
		foreach ( $entries as $entry ) {
			if ( Rollback::REOPEN === $entry->action() || ! ( $kept[ $entry->uuid() ] ?? false ) ) {
				continue;
			}
			$key = $context->destination()->identities()->local_key_for( $entry->uuid() ) ?? $entry->destination_key();
			if ( null !== $key ) {
				$groups[ $entry->type() ][ $entry->uuid() ] = $key;
			}
		}
		$now = array();
		foreach ( $groups as $type => $keys ) {
			$adapter = $context->destination()->adapters()->get( (string) $type );
			if ( count( $keys ) < 2 || ! $adapter instanceof ReadsTogether || ! $adapter->reads_together() ) {
				continue;
			}
			$read = $adapter->read_together(
				array_values( $keys ),
				static function ( ResourceAdapter $reader, string $key ): ?string {
					try {
						return $reader->fingerprint( $key );
					} catch ( \Exception $e ) {
						return null;
					}
				}
			);
			foreach ( $keys as $uuid => $key ) {
				if ( isset( $read[ $key ] ) ) {
					$now[ $uuid ] = $read[ $key ];
				}
			}
		}
		return $now;
	}

	/**
	 * Whether History can offer any undo, without fingerprinting resources.
	 *
	 * @param Job $deployment Deployment.
	 */
	private function undo_available( Job $deployment ): bool {
		// The first copies are checked one by one: most pushes keep them. When those are gone too, the
		// rest of the batch is checked together, a few queries for up to a hundred copies.
		$pending = array();
		$single  = 0;
		foreach ( $this->jobs->undo_candidates( $deployment->id ) as $candidate ) {
			// An overlay cannot come back without its owner. The owner's own
			// candidate establishes availability only when its material is kept.
			if ( null !== $candidate['follows_owner'] ) {
				continue;
			}
			$reference = $candidate['reference'];
			if ( null === $reference ) {
				return true;
			}
			$pending[] = $reference;
			if ( $single < self::SINGLE_CHECKS || count( $pending ) >= self::CHECK_BATCH ) {
				if ( $single >= self::SINGLE_CHECKS ) {
					$this->read_ahead_copies( $pending );
				}
				++$single;
				if ( $this->any_copy_available( $pending, $deployment ) ) {
					return true;
				}
				$pending = array();
			}
		}
		$this->read_ahead_copies( $pending );
		return $this->any_copy_available( $pending, $deployment );
	}

	/**
	 * Read copies ahead. When that fails, each copy is checked on its own, as before.
	 *
	 * @param string[] $references Copy references.
	 */
	private function read_ahead_copies( array $references ): void {
		if ( null === $this->copies || array() === $references ) {
			return;
		}
		try {
			$this->copies->read_ahead( $references );
		} catch ( \Exception $e ) {
			$this->copies->forget();
		}
	}

	/**
	 * Whether any of these copies is kept.
	 *
	 * @param string[] $references Copy references.
	 * @param Job      $deployment Deployment.
	 */
	private function any_copy_available( array $references, Job $deployment ): bool {
		foreach ( $references as $reference ) {
			if ( $this->copy_available( $reference, $deployment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check material on the deployment's destination, including pull vaults.
	 *
	 * @param string $reference  Copy reference.
	 * @param Job    $deployment Deployment.
	 */
	private function copy_available( string $reference, Job $deployment ): bool {
		try {
			$vault = 'push' === $deployment->direction ? $this->files->storage() : $this->staging->sites( $deployment->pair_id )->staging_files()->storage();
			return $this->copies->available( $reference, $vault );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Why items of a deployment failed or were left as they were, at most five, as plain text. A message written for
	 * people (UserFacingFailure) is shown as it is; any other failure text stays in the database
	 * and the item gets a plain reason for its kind of failure instead (browser test 2026-11-17,
	 * issue 4: History said only "1 change failed").
	 *
	 * @param Job $job Deployment.
	 * @return list<array{label: string, message: string}>
	 */
	private function failures( Job $job ): array {
		$failures = array();
		$context  = null;
		foreach ( array_merge( $this->jobs->items( $job->id, array( ItemStatus::FAILED ), 20 ), $this->jobs->not_confirmed( $job->id, 5 ) ) as $item ) {
			$message = ItemStatus::CONFLICT === $item->status ? self::left_text( $item, $job ) : ( ! empty( $item->result['user_facing'] ) && isset( $item->result['error_message'] ) && is_string( $item->result['error_message'] ) ? $item->result['error_message'] : self::plain_failure( $item ) );
			if ( PluginSettingAdapter::TYPE !== $item->type && '' === (string) $item->plan_string( 'label' ) ) {
				// Name the item as the review did, once: read from the site only for a failed item without a saved name.
				try {
					$context             = $context ?? $this->context( $job );
					$item->plan['label'] = $this->label_of( $item, $context );
					$this->jobs->save_item( $item );
				} catch ( \Exception $e ) {
					$item->plan['label'] = '';
				}
			}
			$failures[] = array(
				'label'   => PluginSettingAdapter::TYPE === $item->type ? ( DeploymentService::saved_label( $item, $job ) ?? '' ) : ( '' !== (string) $item->plan_string( 'label' ) ? (string) $item->plan_string( 'label' ) : $item->uuid ),
				'message' => $message,
			);
			if ( 5 === count( $failures ) ) {
				break;
			}
		}
		return $failures;
	}

	/**
	 * Why a push or pull left an item as it was: somebody changed it after the check, or it has a conflict.
	 *
	 * @param JobItem $item Item with a conflict found while the job ran.
	 * @param Job     $job  Deployment.
	 */
	private static function left_text( JobItem $item, Job $job ): string {
		if ( ConflictType::SOURCE_CHANGED_AFTER_REVIEW !== $item->conflict_type && ConflictType::DESTINATION_CHANGED_AFTER_REVIEW !== $item->conflict_type ) {
			return __( 'It has a conflict, so it was left as it is. The next check shows it again.', 'stagebridge' );
		}
		$staging = ( 'push' === $job->direction ) === ( ConflictType::SOURCE_CHANGED_AFTER_REVIEW === $item->conflict_type );
		return $staging ? __( 'It changed on staging after the check, so it was left as it is. The next check shows it again.', 'stagebridge' ) : __( 'It changed on live after the check, so it was left as it is. The next check shows it again.', 'stagebridge' );
	}

	/**
	 * A plain reason for a failed item whose own failure text is not written for people.
	 *
	 * @param JobItem $item Failed item.
	 */
	private static function plain_failure( JobItem $item ): string {
		switch ( $item->error ) {
			case \StageBridge\Kernel\Executor::ERROR_VERIFICATION:
			case \StageBridge\Kernel\FailedReads::ERROR:
				if ( Action::DELETE === $item->action ) {
					$message = __( 'Something unexpected stopped it.', 'stagebridge' );
					break;
				}
				$message = __( 'It was saved here but did not read back the same as on the other site, for example because another plugin changed it while it was saved. Copy it again: the copy here is finished then, never made twice. If it fails again, open it here and check it.', 'stagebridge' );
				break;
			case \StageBridge\Kernel\Executor::ERROR_APPLY:
				$message = __( 'WordPress or another plugin refused to save it here.', 'stagebridge' );
				break;
			case \StageBridge\Kernel\Executor::ERROR_RECOVERY_CAPTURE:
				$message = __( 'StageBridge could not keep a copy of the version here first, so it changed nothing.', 'stagebridge' );
				break;
			case \StageBridge\Kernel\Executor::ERROR_REMOVE:
				$message = __( 'It could not be removed here.', 'stagebridge' );
				break;
			case \StageBridge\Kernel\Executor::ERROR_ABSENCE:
				$message = __( 'It was still here after it was removed.', 'stagebridge' );
				break;
			default:
				$message = __( 'Something unexpected stopped it.', 'stagebridge' );
		}
		if ( ! empty( $item->result['partial_create'] ) ) {
			$message .= ' ' . __( 'The copy it made here is kept and marked as StageBridge\'s own, so the next pull completes it.', 'stagebridge' );
		}
		return $message;
	}

	/**
	 * Give every committed item of a deployment a label, once, so checkpoints read like the review did.
	 *
	 * Files and options are named by their key. Other resources by the
	 * version the deployment wrote, or by their recovery copy when the
	 * deployment deleted them.
	 *
	 * @param Job              $deployment Deployment.
	 * @param SyncContext|null $context    Context, when the staging site is available.
	 * @param JobItem[]|null   $items      Its committed items, labelled in place, or null to read them.
	 */
	private function label( Job $deployment, ?SyncContext $context, ?array $items = null ): void {
		if ( '' !== $this->unread ) {
			// Staging is asked nothing now: a name only it knows is read another time.
			$context = null;
		}
		if ( null === $items ) {
			// The whole deployment, a page at a time: never every item in memory.
			$page = array();
			foreach ( $this->jobs->each_item( $deployment->id ) as $item ) {
				$page[] = $item;
				if ( count( $page ) >= self::ENTRY_PAGE ) {
					$this->label( $deployment, $context, $page );
					$page = array();
				}
			}
			$this->label( $deployment, $context, $page );
			return;
		}
		$unnamed = array();
		foreach ( $items as $item ) {
			if ( ! CheckpointEntry::changed( $item ) ) {
				continue;
			}
			$saved_label = DeploymentService::saved_label( $item, $deployment );
			if ( null === $saved_label && null === $context ) {
				continue;
			}
			if ( isset( $item->plan['label'] ) && is_string( $item->plan['label'] ) && '' !== $item->plan['label'] && ( null === $saved_label || $saved_label === $item->plan['label'] ) && ( PluginSettingAdapter::TYPE !== $item->type || ! empty( $item->plan['setting_label_plain'] ) ) ) {
				continue;
			}
			$unnamed[] = array( $item, $saved_label );
		}
		if ( array() === $unnamed ) {
			return;
		}
		$to_read = array();
		foreach ( $unnamed as $row ) {
			if ( null === $row[1] ) {
				$to_read[] = $row[0];
			}
		}
		// Read together, a page of posts costs a few queries instead of several for each post.
		$named = null === $context || array() === $to_read ? array() : DeploymentService::named_together( $to_read, $context );
		foreach ( $unnamed as list( $item, $saved_label ) ) {
			$item->plan['label'] = $saved_label ?? $this->label_of( $item, $context, $named[ $item->id ] ?? null );
			if ( PluginSettingAdapter::TYPE === $item->type ) {
				$item->plan['setting_label_plain'] = true;
			}
		}
		$this->jobs->save_plans( array_column( $unnamed, 0 ) );
	}

	/**
	 * Label of one deployment item.
	 *
	 * @param JobItem                   $item    Item.
	 * @param SyncContext               $context Context.
	 * @param array<string, mixed>|null $named   What DeploymentService::named_together() read of it, null to read it here.
	 */
	private function label_of( JobItem $item, SyncContext $context, ?array $named = null ): string {
		$key = (string) ( $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' ) ?? '' );
		if ( ( FileAdapter::TYPE === $item->type && '' !== $key && '#' !== $key[0] ) || 'option' === $item->type ) {
			return \StageBridge\Files\PortableName::shown( $key );
		}
		if ( Action::DELETE !== $item->action ) {
			return DeploymentService::label_of( $item, $context, $named );
		}

		$reference = $item->result['recovery_ref'] ?? null;
		if ( is_string( $reference ) ) {
			try {
				$payload = $this->copies->load( $reference )['payload'];
				foreach ( array( 'title', 'name', 'path' ) as $field ) {
					if ( isset( $payload[ $field ] ) && is_string( $payload[ $field ] ) && '' !== $payload[ $field ] ) {
						return 'path' === $field ? \StageBridge\Files\PortableName::shown( $payload[ $field ] ) : $payload[ $field ];
					}
				}
			} catch ( CorruptRecoveryCopy $e ) {
				return $key;
			}
		}
		return $key;
	}

	/**
	 * Deployment and checkpoint row, or throw.
	 *
	 * @param int  $deployment_id Deployment job ID.
	 * @param bool $reviewed Whether an existing rollback was admitted before expiry.
	 * @return array{Job, array{job_id: int, pair_id: int, created_at: int, expires_at: int}}
	 * @throws Refusal When there is no checkpoint, or it expired.
	 */
	private function checkpointed( int $deployment_id, bool $reviewed = false ): array {
		$deployment = $this->deployments->job( $deployment_id );
		if ( null === $deployment ) {
			Answer::sure( $this->wpdb );
		}
		$row = $this->checkpoints->get( $deployment_id, $reviewed );
		if ( null === $row ) {
			Answer::sure( $this->wpdb );
		}
		if ( null === $deployment || null === $row || ! self::undoable( $deployment ) ) {
			throw new Refusal( __( 'This safety copy does not exist or has expired.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return array( $deployment, $row );
	}

	/**
	 * Refuse while a push, pull or rollback of the pair, or any restore, is open.
	 *
	 * A check that is only waiting for review is cancelled instead: it changed nothing.
	 *
	 * @param int $pair_id Pair.
	 * @throws Refusal When one is.
	 */
	private function refuse_when_busy( int $pair_id ): void {
		$this->checkpoints->cancel_expired_reviews( $this->rollback, $pair_id );
		// An update being installed on staging is never dropped to make way: the person finishes or cancels it.
		foreach ( $this->jobs->latest( array( DeploymentService::PACKAGE_INSTALL ), DeploymentService::OPEN, $pair_id, 1 ) as $install ) {
			throw new Refusal( DeploymentService::busy_message( $install ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		// An Undo left waiting for review changed nothing and makes way too. An approved or running one still blocks below.
		$this->drop_waiting_undos( $pair_id );
		// A check nobody approved, such as the one Home prepares by itself, only looked. It makes way.
		foreach ( $this->jobs->latest( array( DeploymentService::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, 5 ) as $check ) {
			try {
				$this->deployments->cancel( $check->id );
			} catch ( Refusal $e ) {
				continue;
			}
		}
		if ( array() !== $this->jobs->latest( array_merge( DeploymentService::JOB_TYPES, array( Rollback::JOB_TYPE ) ), DeploymentService::OPEN, $pair_id, 1 )
			|| array() !== $this->jobs->latest( array( RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 ) ) {
			throw new Refusal( __( 'Another push, pull, undo or restore is in progress. Finish or cancel it first.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Cancel the Undos of a pair that wait for review. They changed nothing, and an approved or running one is left alone.
	 *
	 * @param int $pair_id Pair.
	 */
	private function drop_waiting_undos( int $pair_id ): void {
		foreach ( $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, 20 ) as $undo ) {
			try {
				$this->cancel_rollback( $undo->id, __( 'Cancelled because another change started. Nothing was changed.', 'stagebridge' ) );
			} catch ( Refusal $e ) {
				continue;
			}
		}
	}

	/**
	 * The open job clean up waits for: its ID, kind and a name a person recognises, or null.
	 *
	 * @return array{job_id: int, kind: string, name: string, status: string}|null
	 */
	private function blocking_job(): ?array {
		$open = array_merge(
			$this->jobs->latest( array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 ),
			$this->jobs->latest( DeploymentService::JOB_TYPES, array( JobStatus::READY, JobStatus::RUNNING ), 0, 1 ),
			$this->jobs->latest( array( Rollback::JOB_TYPE ), DeploymentService::OPEN, 0, 1 )
		);
		foreach ( $open as $job ) {
			return array(
				'job_id' => $job->id,
				'kind'   => $job->job_type,
				'name'   => self::job_name( $job ),
				'status' => $job->status,
			);
		}
		return null;
	}

	/**
	 * What a person calls a job, for notices that name the job something waits for.
	 *
	 * @param Job $job Job.
	 */
	public static function job_name( Job $job ): string {
		$label = trim( (string) ( $job->scope['label'] ?? '' ) );
		switch ( $job->job_type ) {
			case RestorePoints::JOB_CREATE:
				/* translators: %s: name of the backup. */
				return '' === $label ? __( 'A full backup', 'stagebridge' ) : sprintf( __( 'The full backup "%s"', 'stagebridge' ), $label );
			case RestorePoints::JOB_RESTORE:
				/* translators: %s: name of the backup. */
				return '' === $label ? __( 'A full restore', 'stagebridge' ) : sprintf( __( 'The full restore of "%s"', 'stagebridge' ), $label );
			case StorageReset::JOB_TYPE:
				return __( 'The one time clean up of older full backups', 'stagebridge' );
			case CheckpointReset::JOB_TYPE:
				return __( 'The one time clean up of older undo copies', 'stagebridge' );
			case Rollback::JOB_TYPE:
				return __( 'An undo', 'stagebridge' );
			case DeploymentService::PACKAGE_INSTALL:
				return __( 'An update installed on staging', 'stagebridge' );
			case DeploymentService::STAGING_UPDATE:
				return __( 'An update made on staging', 'stagebridge' );
			case DeploymentService::JOB_TYPE:
				// The kernel's push carries staging into live: the "Pull from staging" button on live (Admin::direction_name()).
				return SyncKernel::DIRECTION_PUSH === $job->direction ? __( 'A pull from staging', 'stagebridge' ) : __( 'A push to staging', 'stagebridge' );
		}
		return __( 'Another job', 'stagebridge' );
	}

	/**
	 * Approved syncs and all unfinished recovery work still need recovery data.
	 *
	 * Reads current job rows, which other requests may change between calls.
	 *
	 * @param bool $cleanup Ignore rollbacks in planning or review past their hold limit during cleanup.
	 * @phpstan-impure
	 */
	private function recovery_busy( bool $cleanup = false ): bool {
		if ( $cleanup ) {
			return array() !== $this->jobs->latest( DeploymentService::JOB_TYPES, array( JobStatus::READY, JobStatus::RUNNING ), 0, 1 )
				|| array() !== $this->jobs->latest( array( RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN, 0, 1 )
				|| array() !== $this->jobs->latest( array( Rollback::JOB_TYPE ), array_values( array_diff( DeploymentService::OPEN, array( JobStatus::PLANNING, JobStatus::REVIEW ) ) ), 0, 1 )
				|| $this->checkpoints->has_held_review();
		}
		return array() !== $this->open_job( DeploymentService::JOB_TYPES, array( JobStatus::READY, JobStatus::RUNNING ) )
			|| array() !== $this->open_job( array( Rollback::JOB_TYPE, RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE ), DeploymentService::OPEN );
	}

	/**
	 * The newest job of some types and statuses, for a full restore that must not start beside it: an unanswered
	 * question is no "none".
	 *
	 * @param string[] $types    Job types.
	 * @param string[] $statuses Statuses.
	 * @return Job[] One job, or none.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	private function open_job( array $types, array $statuses ): array {
		$found = $this->jobs->latest( $types, $statuses, 0, 1 );
		if ( array() === $found ) {
			Answer::sure( $this->wpdb );
		}
		return $found;
	}

	/**
	 * Start a stopped storage reset again, because an administrator asked.
	 *
	 * @return array{job_id: int, status: string}
	 * @throws Refusal When no reset is registered.
	 */
	public function retry_checkpoint_reset(): array {
		$job = $this->checkpoint_reset()->retry();
		if ( null === $job ) {
			throw new Refusal( __( 'There is no undo storage reset to retry.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return array(
			'job_id' => $job->id,
			'status' => $job->status,
		);
	}

	/**
	 * Hide the finished storage reset report shown to this administrator.
	 *
	 * @param int    $job_id Reset job.
	 * @param string $hash   Hash of the shown report.
	 * @return array{dismissed: bool}
	 */
	public function dismiss_checkpoint_reset( int $job_id, string $hash ): array {
		return array( 'dismissed' => CheckpointReset::dismiss( $job_id, $hash ) );
	}

	/**
	 * The one time reset of the loose checkpoint format.
	 */
	private function checkpoint_reset(): CheckpointReset {
		return new CheckpointReset( $this->wpdb, $this->schema, $this->deployments, $this->clock );
	}

	/**
	 * Each request starts with fresh checkpoint pack stats and structural checks.
	 */
	private function fresh_reads(): void {
		// A service built without its constructor, as unit tests do, has no store yet.
		if ( null === $this->copies ) {
			return;
		}
		$this->copies->forget();
	}

	/**
	 * A deployment that ended with its checkpoint sealed. A failed job's
	 * committed items keep their undo; the sealed checkpoint row is the proof
	 * that its terminal reconciliation finished.
	 *
	 * @param Job $deployment Deployment.
	 */
	private static function undoable( Job $deployment ): bool {
		return in_array( $deployment->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED ), true );
	}

	/**
	 * Refuse restore points on multisite, which 2.0 only checks for safety.
	 *
	 * @throws Refusal On multisite.
	 */
	private function refuse_on_multisite(): void {
		if ( is_multisite() ) {
			throw new Refusal( __( 'Full backups are not available on multisite networks.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Context of a deployment for this request.
	 *
	 * @param Job                                $deployment Deployment.
	 * @param \StageBridge\Files\WorkBudget|null $budget     Shared request budget.
	 * @throws Refusal When its sites cannot be reached.
	 */
	private function context( Job $deployment, ?\StageBridge\Files\WorkBudget $budget = null ): SyncContext {
		$this->unread = '';
		try {
			list( $context, $this->unread ) = $this->deployments->undo_context( $deployment, $budget );
			return $context;
		} catch ( \StageBridge\Files\IncomingRefused $e ) {
			throw new Refusal( __( 'The package of this update is no longer available.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \InvalidArgumentException $e ) {
			throw new Refusal( __( 'The staging site of this push or pull no longer exists.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Why the context context() built last leaves staging out: "away", "damaged", "folder", or an empty string when it does not.
	 *
	 * @var string
	 */
	private $unread = '';

	/**
	 * Remember on an Undo that it went on without staging, so its review and its result say so.
	 *
	 * @param Job $job Undo.
	 */
	private function note_unread( Job $job ): Job {
		if ( '' !== $this->unread && ! isset( $job->metrics[ self::UNREAD ] ) ) {
			$job->metrics[ self::UNREAD ] = $this->unread;
			$this->jobs->merge_metrics( $job->id, array( self::UNREAD => $this->unread ), $job->status );
		}
		return $job;
	}

	/**
	 * What a person reads about staging when an Undo on live went on without it, or an empty string.
	 *
	 * @param Job $job Undo.
	 */
	public static function unread_note( Job $job ): string {
		$why = (string) ( $job->metrics[ self::UNREAD ] ?? '' );
		if ( 'away' === $why ) {
			return __( 'The staging database could not be reached. This undo changes only this site and does not need it, so it can go on. Staging stays as it is. To use staging again, use Reconnect staging in the StageBridge settings. Removing the staging site also ends its earlier undos, so do that only when you need none of them.', 'stagebridge' );
		}
		if ( 'folder' === $why ) {
			return __( 'The folder of the staging site is gone, or another site may be in it by now. This undo changes only this site and does not need staging, so it can go on. Nothing in that folder is read or changed. To use staging again, put its folder back from a backup. Removing the staging site also ends its earlier undos, so do that only when you need none of them.', 'stagebridge' );
		}
		if ( 'damaged' === $why ) {
			return __( 'The settings table of the staging site is missing or damaged. This undo changes only this site and does not need it, so it can go on. Staging stays as it is. To use staging again, ask your host to repair or restore its database tables. Removing the staging site also ends its earlier undos, so do that only when you need none of them.', 'stagebridge' );
		}
		return '';
	}

	/**
	 * A job of one type, or throw.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $type   Job type.
	 * @throws Refusal When there is none.
	 */
	private function typed( int $job_id, string $type ): Job {
		$job = $this->job( $job_id );
		if ( null === $job ) {
			Answer::sure( $this->wpdb );
		}
		if ( null === $job || $type !== $job->job_type ) {
			throw new Refusal( __( 'This job does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $job;
	}

	/**
	 * Mark a job failed for good and return its progress.
	 *
	 * @param Job    $job     Job.
	 * @param string $message Translated message.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private function stop( Job $job, string $message ): array {
		if ( Rollback::JOB_TYPE === $job->job_type && ! DeploymentService::seal_before_failing( $this->copies->binding(), $job, $message ) ) {
			$this->jobs->save( $job );
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}
		// A backup a person cancelled ends cancelled, after the same clean up as a failed one.
		$job->status      = RestorePoints::JOB_CREATE === $job->job_type && ! empty( $job->metrics['cancelled'] ) ? JobStatus::CANCELLED : JobStatus::FAILED;
		$job->phase       = 'done';
		$job->error       = $message;
		$job->finished_at = (int) $this->clock->now();

		$job->metrics['error_user_facing'] = true;
		$this->checkpoint_work( $job, true );
		return array(
			'job'       => $job,
			'processed' => 0,
			'busy'      => false,
		);
	}

	/**
	 * Known parts only, in their usual order.
	 *
	 * @param string[] $parts Parts.
	 * @return list<string>
	 */
	private static function valid_parts( array $parts ): array {
		return array_values( array_intersect( RestorePoints::PARTS, array_map( 'strval', $parts ) ) );
	}

	/**
	 * What the screens show about a checkpoint.
	 *
	 * @param Job                                                                $deployment Deployment.
	 * @param array{job_id: int, pair_id: int, created_at: int, expires_at: int} $row        Checkpoint row.
	 * @return array<string, mixed>
	 */
	private static function checkpoint_row( Job $deployment, array $row ): array {
		return array(
			'job_id'      => $deployment->id,
			'pair_id'     => $deployment->pair_id,
			'direction'   => $deployment->direction,
			'status'      => $deployment->status,
			'scope'       => $deployment->scope,
			'finished_at' => $deployment->finished_at,
			'created_at'  => $row['created_at'],
			'expires_at'  => $row['expires_at'],
		);
	}

	/**
	 * What the screens show about a rollback item.
	 *
	 * @param JobItem $item Item.
	 * @return array<string, mixed>
	 */
	private static function describe_item( JobItem $item ): array {
		return array(
			'uuid'             => $item->uuid,
			'type'             => $item->type,
			'action'           => (string) $item->plan_string( 'rollback' ),
			'status'           => $item->status,
			'label'            => PluginSettingAdapter::TYPE === $item->type ? ( \StageBridge\Admin\RowLabels::safe_label( (string) $item->plan_string( 'label' ), ! empty( $item->plan['setting_label_plain'] ) ) ?? '' ) : (string) $item->plan_string( 'label' ),
			'key'              => (string) ( $item->plan_string( 'destination_key' ) ?? '' ),
			'reason'           => (string) $item->plan_string( 'reason' ),
			'blocked'          => (string) $item->plan_string( 'blocked' ),
			'conflict_type'    => $item->conflict_type,
			// Comments left on live on a resource Undo would remove, and whether they alone are why it asks.
			'visitor_comments' => (int) ( $item->plan['visitor_comments'] ?? 0 ),
			'comments_only'    => ! empty( $item->plan['comments_conflict'] ),
			// Its name on the site when Undo asked, when it is another one than in the review.
			'named_now'        => (string) $item->plan_string( 'named_now' ),
			// Whether Undo would delete it for good: WordPress has no trash for categories, tags and menus.
			'no_trash'         => Rollback::REMOVE === $item->plan_string( 'rollback' ) && \StageBridge\Kernel\IdSpaces::TERMS === \StageBridge\Kernel\IdSpaces::space( $item->type ),
			// Whether it is as an item that failed after its write left it, so it was not edited since.
			'part_written'     => ! empty( $item->plan[ CheckpointEntry::PART_WRITTEN ] ),
			// Whether it was cut off part way, so that a person may have changed it before the job went on.
			'cut_off'          => ! empty( $item->plan[ CheckpointEntry::CUT_OFF ] ),
			// Why it comes back without fields other plugins kept on it, or '' when it does not.
			'fields_unknown'   => (string) $item->plan_string( CheckpointEntry::FIELDS_UNKNOWN ),
			// Whether Undo makes it again, so that what other plugins keep about it elsewhere does not come back.
			'makes_again'      => ! empty( $item->plan[ CheckpointEntry::MAKES_AGAIN ] ),
			// Whether visitors could open it once it is made again, so that the review asks, and whether it stays private.
			'can_open'         => ! empty( $item->plan[ Rollback::CLOSES ] ),
			'stays_private'    => Rollback::stays_private( $item ),
			'new_key'          => (string) ( $item->result['local_key'] ?? ( ItemStatus::SKIPPED === $item->status ? $item->plan_string( 'destination_key' ) : '' ) ),
			// What on live uses a page or picture Undo would remove, in words, and whether that alone is why it asks.
			'used_by'          => \StageBridge\Kernel\Recovery\UsedByNow::text( $item ),
			'use_only'         => ! empty( $item->plan['use_conflict'] ),
			// The picture a file belongs to and stays with (UsedByNow::picture_of()).
			'picture'          => \StageBridge\Kernel\Recovery\UsedByNow::picture_of( $item ),
			'resolution'       => (string) $item->plan_string( 'resolution' ),
			'error'            => $item->error,
			// Only a sentence written for people, such as a picture that came back without its file.
			'message'          => ItemStatus::FAILED === $item->status && ! empty( $item->result['user_facing'] ) ? (string) ( $item->result['error_message'] ?? '' ) : '',
			'attempts'         => $item->attempts,
		);
	}
}
