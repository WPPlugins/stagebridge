<?php
/**
 * One time reset of the unreleased loose restore point format.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reset state, never cached.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Native directory streams avoid list_dir's unbounded array.

use StageBridge\Database\Answer;
use StageBridge\Database\Schema;
use StageBridge\Database\SureOption;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\RequestBudget;
use StageBridge\Files\UnsafePath;
use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\Packed\WorkRows;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\RequestGuard;
use StageBridge\Storage\Packs\RowChanged;
use StageBridge\Storage\Packs\WpdbAttemptStore;
use StageBridge\Storage\Packs\WriterBusy;
use StageBridge\Storage\ProtectedStorage;

/**
 * Removes restore point material of the old loose format once, without reading it as a backup.
 *
 * The format gate is one nonautoloaded option holding only the family version and reset
 * progress. Nothing here runs from boot, WP-Cron or visitor requests: an administrator's
 * recovery request registers the reset job, and the browser coordinator steps it under
 * catalogue admission, its own guard and lease, and the guards of the legacy jobs it stops.
 *
 * Steps, each budgeted and idempotent:
 *
 * 1. drain: record every open restore point build and full restore without an explicit
 *    storage format, with its observed status and disposition;
 * 2. stop: after the job's last save is older than the drain window, take its guard and
 *    lease and terminalize it with conditional saves, dropping only its own shadow tables
 *    when the swap provably never began. Anything uncertain blocks the reset for repair;
 * 3. mark: mark legacy restore_point rows unavailable in bounded updates;
 * 4. inventory: stream the snapshots area, saving names, eligibility and preservation
 *    reasons in batches before any unlink;
 * 5. delete: recheck each eligible name, save a receipt, unlink, verify absence;
 * 6. rows: delete the unavailable legacy rows only after all authorized unlinks succeeded;
 * 7. finish: report, drain the reset's own work rows and switch the gate.
 *
 * Deployments and rollbacks keep the checkpoint family and are never stopped here.
 */
final class StorageReset {

	/** Nonautoloaded format gate, removed on uninstall. */
	public const OPTION = 'stagebridge_recovery_storage_format';

	/** Job type of the registered reset. */
	public const JOB_TYPE = 'storage_reset';

	/** Restore family storage format written by this version. */
	public const FORMAT = 2;


	/** Namespace of reset operation IDs. */
	private const NAMESPACE_UUID = 'c3f7a1e2-5b84-4d0f-9e6a-2b71d8c4f095';

	/** Rows or names handled before a durable receipt. */
	private const BATCH = 250;

	/** Marker for a loose name whose bytes cannot be read: never preserved silently. */
	private const UNREADABLE = "\0unreadable";

	/** Requests in a row that may end without finishing a unit before an attempt stops. */
	private const ERRORS = 5;

	/** Legacy jobs found changed in a row before an attempt stops. */
	private const ROW_CHANGES = 10;

	/** Database outages in a row before an attempt stops; brief ones are retried freely. */
	private const OUTAGES = 20;

	/** Preserved names listed in the report. */
	private const REPORTED = 50;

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
	 * Restore points on the registered live storage.
	 *
	 * @var RestorePoints
	 */
	private $points;

	/**
	 * Local tables, for owned shadow inventory and removal.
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
	 * Jobs.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * Reset job of this request.
	 *
	 * @var Job|null
	 */
	private $job;

	/**
	 * Guard of the reset job in this request.
	 *
	 * @var RequestGuard|null
	 */
	private $guard;

	/**
	 * Work rows of the reset job.
	 *
	 * @var WorkRows|null
	 */
	private $work;

	/**
	 * Why this request stopped without finishing, or empty.
	 *
	 * @var string
	 */
	private $waiting = '';

	/**
	 * Last save time of the guarded legacy job that only this attempt explains.
	 *
	 * @var int
	 */
	private $expected = 0;

	/**
	 * Legacy job being stopped in this unit.
	 *
	 * @var Job|null
	 */
	private $legacy;

	/**
	 * Whether this unit found a legacy job changed since it was loaded.
	 *
	 * @var bool
	 */
	private $row_changed = false;

	/**
	 * Whether this request yields to the next one without waiting.
	 *
	 * @var bool
	 */
	private $yielded = false;

	/**
	 * Constructor.
	 *
	 * @param \wpdb         $wpdb     Coordinator database.
	 * @param Schema        $schema   Tables.
	 * @param RestorePoints $points   Restore points.
	 * @param LocalDatabase $database Local tables.
	 * @param Clock         $clock    Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, RestorePoints $points, LocalDatabase $database, Clock $clock ) {
		$this->wpdb     = $wpdb;
		$this->schema   = $schema;
		$this->points   = $points;
		$this->database = $database;
		$this->clock    = $clock;
		$this->jobs     = WpdbJobStore::for_schema( $wpdb, $schema, $clock );
	}

	/**
	 * Seconds a legacy job must stay unsaved before workers of the old code count as drained.
	 *
	 * Twice the longest request the host allows, and never under ten minutes.
	 */
	public static function drain_seconds(): int {
		return max( (int) ini_get( 'max_execution_time' ), 300 ) * 2;
	}

	/**
	 * What both families saved in the gate, asked from the database itself. WordPress reads a refused question as
	 * "no gate", which would start a finished reset again.
	 *
	 * @return array<string, mixed>|null Null when the database did not answer.
	 */
	public static function sure_gate(): ?array {
		try {
			$gate = Answer::option( self::OPTION );
		} catch ( DatabaseFailure $e ) {
			return null;
		}
		if ( null !== $gate && false === get_option( self::OPTION ) ) {
			// An earlier read of this request was refused and WordPress remembers "none".
			SureOption::forget( self::OPTION );
		}
		return is_array( $gate ) ? $gate : array();
	}

	/**
	 * Restore family state from the gate: version, reset progress, job and attempt.
	 *
	 * @return array<string, mixed>
	 */
	public static function restore_state(): array {
		$gate    = get_option( self::OPTION, array() );
		$restore = is_array( $gate ) ? ( $gate['restore'] ?? array() ) : array();
		return is_array( $restore ) ? $restore : array();
	}

	/**
	 * Whether the restore family runs on packs with its reset finished.
	 *
	 * Reads the gate option each time; ensure() and the reset change it.
	 *
	 * @phpstan-impure
	 */
	public static function restore_ready(): bool {
		if ( false === get_option( self::OPTION ) && false === get_option( \StageBridge\Database\Installer::VERSION_OPTION ) ) {
			// Without a recorded schema version this site has no 2.0 install to upgrade: either it was
			// never installed, or uninstall removed the version, the tables and protected storage
			// together. No loose material can exist then, and install() writes the gate.
			return true;
		}
		$state = self::restore_state();
		return self::FORMAT === ( $state['version'] ?? null ) && 'complete' === ( $state['reset'] ?? null );
	}

	/**
	 * A fresh install holds no loose material, so its restore family starts switched.
	 */
	public static function install_fresh(): void {
		$fresh = array(
			'version' => self::FORMAT,
			'reset'   => 'complete',
		);
		// The checkpoint family shares this option: keep its key and never replace a restore state.
		$gate = self::sure_gate();
		if ( null !== $gate && ! isset( $gate['restore'] ) ) {
			$gate['restore'] = $fresh;
			update_option( self::OPTION, $gate, false );
		}
	}

	/**
	 * Whether a restore family job saved its storage format before any output.
	 *
	 * @param Job $job Job.
	 */
	public static function is_current( Job $job ): bool {
		return self::FORMAT === ( $job->scope['storage_format'] ?? null );
	}

	/**
	 * The known loose names of the old snapshots writers and of ProtectedStorage temporary writes.
	 *
	 * @param string $name Directory entry.
	 */
	public static function loose_name( string $name ): bool {
		return 1 === preg_match( '/^(?:[0-9a-f]{32}\.(?:json|bin|part)|[0-9a-f]{16}\.part)$/D', $name );
	}

	/**
	 * Register the reset on an administrator's recovery request. Never traverses anything.
	 *
	 * @return Job|null The open reset job, or null when none is needed or this is no administrator request.
	 * @throws \Exception When the reset job cannot be recorded.
	 */
	public function ensure(): ?Job {
		if ( self::restore_ready() || null === self::sure_gate() || self::restore_ready() ) {
			return null;
		}
		$state = self::restore_state();
		$job   = $this->newest();
		if ( 'complete' === ( $state['reset'] ?? null ) || ( null !== $job && JobStatus::COMPLETED === $job->status ) ) {
			// A finished reset is never registered again; a lost or older gate is repaired.
			self::save_state( 'complete', null === $job ? (int) ( $state['job'] ?? 0 ) : $job->id, null === $job ? (int) ( $state['attempt'] ?? 0 ) : self::attempt_of( $job, $state ) );
			return null;
		}
		if ( null !== $job && in_array( $job->status, DeploymentService::OPEN, true ) ) {
			self::save_state( 'running', $job->id, self::attempt_of( $job, $state ) );
			return $job;
		}
		if ( null !== $job ) {
			// A stopped attempt stays stopped, with its report on screen, until an administrator asks for a retry.
			return null;
		}
		if ( wp_doing_cron() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			return null;
		}
		return $this->register( 0 );
	}

	/**
	 * Start the next attempt after a stopped one, on an administrator's explicit request.
	 *
	 * @return Job|null The open attempt, or null when the reset is finished.
	 */
	public function retry(): ?Job {
		if ( self::restore_ready() || null === self::sure_gate() ) {
			return null;
		}
		$job = $this->ensure();
		if ( null !== $job || self::restore_ready() ) {
			return $job;
		}
		$newest = $this->newest();
		return $this->register( null === $newest ? 0 : self::attempt_of( $newest, self::restore_state() ) + 1 );
	}

	/**
	 * The most recent attempt, found with one indexed query instead of probing attempt numbers.
	 */
	private function newest(): ?Job {
		$wpdb = $this->wpdb;
		$id   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_type = %s ORDER BY id DESC LIMIT 1', $this->schema->table( 'jobs' ), self::JOB_TYPE ) );
		self::read_ok( $wpdb );
		return null === $id ? null : $this->jobs->find( (int) $id );
	}

	/**
	 * Whether an attempt stopped without finishing.
	 *
	 * @param Job $job Reset job.
	 */
	private static function stopped_job( Job $job ): bool {
		return in_array( $job->status, array( JobStatus::FAILED, JobStatus::CANCELLED ), true );
	}

	/**
	 * Number of reset jobs that exist.
	 */
	private function attempts(): int {
		$wpdb  = $this->wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE job_type = %s', $this->schema->table( 'jobs' ), self::JOB_TYPE ) );
		self::read_ok( $wpdb );
		return (int) $count;
	}

	/**
	 * A failed read is a brief outage, never a reason to stop the attempt or to delete anything.
	 *
	 * @param \wpdb $wpdb Coordinator database.
	 * @throws Packed\DatabaseUnavailable When the last read failed.
	 */
	private static function read_ok( \wpdb $wpdb ): void {
		if ( '' !== $wpdb->last_error ) {
			throw new Packed\DatabaseUnavailable( 'The storage reset could not read its records.' );
		}
	}

	/**
	 * Attempt number of a reset job.
	 *
	 * @param Job                  $job   Reset job.
	 * @param array<string, mixed> $state Gate state, for attempts saved before the number was in the scope.
	 */
	private static function attempt_of( Job $job, array $state ): int {
		return (int) ( $job->scope['attempt'] ?? $state['attempt'] ?? 0 );
	}

	/**
	 * Register one attempt. Its operation ID is derived from the attempt number.
	 *
	 * @param int $attempt Attempt number.
	 * @throws \Exception When the reset job cannot be recorded.
	 */
	private function register( int $attempt ): Job {
		$operation = Uuid::derive( self::NAMESPACE_UUID, 'restore:' . $attempt );
		$job       = $this->jobs->find_by_operation( $operation );
		// A lost gate can point at an attempt number that already stopped: skip past every one.
		// Each step is one indexed lookup, bounded by the number of reset jobs that exist.
		$limit   = $this->attempts();
		$skipped = 0;
		while ( null !== $job && self::stopped_job( $job ) ) {
			Format::check( $skipped <= $limit );
			++$skipped;
			++$attempt;
			$operation = Uuid::derive( self::NAMESPACE_UUID, 'restore:' . $attempt );
			$job       = $this->jobs->find_by_operation( $operation );
		}
		if ( null !== $job && JobStatus::COMPLETED === $job->status ) {
			self::save_state( 'complete', $job->id, $attempt );
			return $job;
		}
		if ( null === $job ) {
			$new           = new Job( $operation, 0, '', (int) $this->clock->now() );
			$new->job_type = self::JOB_TYPE;
			$new->status   = JobStatus::READY;
			$new->phase    = 'drain';
			$new->scope    = array(
				'family'         => 'restore',
				'storage_format' => self::FORMAT,
				'attempt'        => $attempt,
			);
			try {
				$job = $this->jobs->create( $new );
			} catch ( \Exception $error ) {
				// Another administrator request registered the same attempt first.
				$job = $this->jobs->find_by_operation( $operation );
				if ( null === $job ) {
					throw $error;
				}
			}
		}
		Format::check( self::JOB_TYPE === $job->job_type );
		self::save_state( in_array( $job->status, DeploymentService::OPEN, true ) ? 'running' : 'pending', $job->id, $attempt );
		return $job;
	}

	/**
	 * Why restore point work is refused while the reset is registered or pending.
	 */
	public static function busy_message(): string {
		return __( 'StageBridge is removing full backups saved in an older storage format. Wait until this has finished, then try again.', 'stagebridge' );
	}

	/**
	 * What the Full backups tab says about the reset, or an empty string.
	 */
	public function notice(): string {
		if ( self::restore_ready() ) {
			return isset( self::restore_state()['job'] ) ? __( 'Full backups saved in an older storage format by a test version of StageBridge 2.0 were removed. Make a new backup if you need one.', 'stagebridge' ) : '';
		}
		$text   = __( 'Full backups saved in an older storage format are no longer available. StageBridge removes them first. Make a new backup once this has finished.', 'stagebridge' );
		$failed = $this->stopped();
		if ( null === $failed ) {
			return $text;
		}
		/* translators: %s: why the last attempt stopped. */
		$text  .= ' ' . sprintf( __( 'The last attempt to remove them stopped: %s', 'stagebridge' ), $failed->error );
		$report = (array) ( $failed->metrics['report'] ?? array() );
		if ( isset( $report['deleted'], $report['failed'] ) ) {
			/* translators: 1: number of files removed, 2: number of files that stayed. */
			$text .= ' ' . sprintf( __( '%1$d old files were removed and %2$d could not be removed.', 'stagebridge' ), (int) $report['deleted'], (int) $report['failed'] );
			$names = array();
			foreach ( (array) ( $report['failed_files'] ?? array() ) as $file ) {
				$names[] = (string) ( $file['name'] ?? '' ) . ' (' . (string) ( $file['reason'] ?? '' ) . ')';
			}
			if ( array() !== $names ) {
				/* translators: %s: comma separated file names with reasons. */
				$text .= ' ' . sprintf( __( 'Files that stayed: %s', 'stagebridge' ), implode( ', ', $names ) );
			}
		}
		return $text . ' ' . __( 'Fix the cause, then retry.', 'stagebridge' );
	}

	/**
	 * The newest attempt when it stopped without finishing, or null.
	 */
	public function stopped(): ?Job {
		if ( self::restore_ready() ) {
			return null;
		}
		$job = $this->newest();
		return null !== $job && self::stopped_job( $job ) ? $job : null;
	}

	/**
	 * One budgeted request of the reset under catalogue admission and the reset job's guard.
	 *
	 * @param Job $job Reset job.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws Packed\DatabaseUnavailable When a brief database outage stopped a unit; it is not counted.
	 * @throws \Throwable When a unit failed; it counts toward stopping the attempt.
	 */
	public function step( Job $job ): array {
		$io = new PackIO( $this->points->storage() );
		try {
			$catalogue = $io->lock( RestorePoints::CATALOGUE_LOCK );
		} catch ( WriterBusy $busy ) {
			return self::progress( $job, 0, true );
		}
		$guard = null;
		try {
			$store = new WpdbAttemptStore( $this->wpdb, $this->schema, $job->id, $this->clock, 30, 'job:' . $job->id );
			$store->bind( $job );
			$guard = new RequestGuard( $io, $store, $job->operation_id );
			try {
				$guard->start();
			} catch ( WriterBusy | RowChanged $busy ) {
				$guard = null;
				return self::progress( $job, 0, true );
			}
			if ( ! in_array( $job->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
				return self::progress( $job, 0, false );
			}
			$this->job     = $job;
			$this->guard   = $guard;
			$this->waiting = '';
			$this->yielded = false;
			$this->work    = new WorkRows( $this->wpdb, $this->schema, $job->id, $job->operation_id );
			$this->work->bind( $guard );
			if ( JobStatus::READY === $job->status ) {
				$job->status     = JobStatus::RUNNING;
				$job->started_at = (int) $this->clock->now();
				$this->save();
			}
			$budget    = RequestBudget::files( $this->clock );
			$processed = 0;
			if ( self::running( $job ) && $this->begin_request() ) {
				// Too many requests in a row never finished a unit, even ones a fatal error or timeout ended.
				return self::progress( $job, $processed, false );
			}
			while ( self::running( $job ) && '' === $this->waiting && ! $this->yielded && $processed < self::BATCH && ( 0 === $processed || ! $budget->exhausted() ) ) {
				try {
					$this->unit( $budget, 0 === $processed );
				} catch ( Packed\DatabaseUnavailable $outage ) {
					// A brief database outage is not a failed try; a long one stops the attempt later.
					$this->outage();
					throw $outage;
				} catch ( \Throwable $error ) {
					$this->failure_class( $error );
					throw $error;
				}
				$budget->charge( 1 );
				++$processed;
			}
			if ( '' !== $this->waiting ) {
				$job->metrics['waiting'] = $this->waiting;
			} else {
				unset( $job->metrics['waiting'] );
			}
			$this->save();
			return self::progress( $job, $processed, '' !== $this->waiting );
		} finally {
			if ( null !== $guard ) {
				$guard->close();
			}
			$io->unlock( $catalogue );
			$this->job   = null;
			$this->guard = null;
			$this->work  = null;
		}
	}

	/**
	 * Count this request's first unit as tried, durably, before it runs.
	 *
	 * A fatal error, timeout or out of memory ends the request without any catch, so the count is
	 * saved first and cleared when a unit succeeds. After ERRORS requests in a row that never finished
	 * a unit, or OUTAGES database outages in a row, the attempt goes to abandon; when abandoning itself
	 * keeps failing, it ends at once.
	 *
	 * @return bool True when this request must end because the attempt stopped.
	 */
	private function begin_request(): bool {
		$job     = $this->job();
		$tries   = (int) ( $job->cursor['unit_tries'] ?? 0 );
		$outages = (int) ( $job->cursor['outages'] ?? 0 );
		if ( $tries >= self::ERRORS || $outages >= self::OUTAGES ) {
			unset( $job->metrics['waiting'], $job->cursor['unit_tries'], $job->cursor['outages'] );
			$job->metrics['error_user_facing'] = true;
			if ( 'abandon' === $job->phase ) {
				// Cleanup itself keeps failing: stop now and keep the work rows for a later attempt.
				$job->status      = JobStatus::FAILED;
				$job->phase       = 'done';
				$job->finished_at = (int) $this->clock->now();
				$this->save();
				self::save_state( 'pending', $job->id, self::attempt_of( $job, self::restore_state() ) );
				return true;
			}
			$job->phase = 'abandon';
			$job->error = $outages >= self::OUTAGES
				? __( 'The database kept failing while older full backups were being removed, so StageBridge stopped trying. Check the database, then retry.', 'stagebridge' )
				: __( 'Removing the older full backups kept failing, so StageBridge stopped trying. Check the database and the protected storage folder, then retry.', 'stagebridge' );
			$this->save();
			return true;
		}
		$job->cursor['unit_tries'] = $tries + 1;
		$this->save();
		return false;
	}

	/**
	 * Record a database outage instead of a failed try, best effort: the database may still be down.
	 */
	private function outage(): void {
		try {
			$job                       = $this->job();
			$fresh                     = $this->guard()->cursor();
			$job->cursor               = $fresh;
			$job->cursor['unit_tries'] = max( 0, (int) ( $fresh['unit_tries'] ?? 0 ) - 1 );
			$job->cursor['outages']    = (int) ( $fresh['outages'] ?? 0 ) + 1;
			$this->save();
		} catch ( \Throwable $ignored ) {
			// The original outage is rethrown by the caller; an unsaved count only delays the limit.
			unset( $ignored );
		}
	}

	/**
	 * Keep the class of a failure for administrators, best effort.
	 *
	 * @param \Throwable $error What the unit threw.
	 */
	private function failure_class( \Throwable $error ): void {
		try {
			$job                         = $this->job();
			$job->cursor                 = $this->guard()->cursor();
			$job->metrics['error_class'] = get_class( $error );
			$this->save();
		} catch ( \Throwable $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Whether the reset job still runs; units change its status.
	 *
	 * @param Job $job Reset job.
	 */
	private static function running( Job $job ): bool {
		return JobStatus::RUNNING === $job->status;
	}

	/**
	 * Progress of a request.
	 *
	 * @param Job  $job       Job.
	 * @param int  $processed Units done.
	 * @param bool $busy      Whether it waits.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private static function progress( Job $job, int $processed, bool $busy ): array {
		return array(
			'job'       => $job,
			'processed' => $processed,
			'busy'      => $busy,
		);
	}

	/**
	 * One unit of the current phase.
	 *
	 * @param WorkBudget $budget Request allowance.
	 * @param bool       $fresh  Whether this is the request's first unit.
	 */
	private function unit( WorkBudget $budget, bool $fresh ): void {
		switch ( $this->job()->phase ) {
			case 'drain':
				$this->enumerate();
				break;
			case 'stop':
				$this->stop_unit();
				break;
			case 'mark':
				$this->mark_unit();
				break;
			case 'inventory':
				$this->inventory_unit( $budget, $fresh );
				break;
			case 'delete':
				$this->delete_unit( $budget );
				break;
			case 'rows':
				$this->rows_unit();
				break;
			case 'abandon':
				$this->abandon_unit();
				break;
			default:
				$this->finish_unit();
		}
		unset( $this->job()->cursor['unit_tries'], $this->job()->cursor['outages'] );
		if ( ! $this->row_changed ) {
			unset( $this->job()->cursor['row_changes'] );
		}
		$this->row_changed = false;
		$this->save();
	}

	/**
	 * Record one bounded batch of open legacy restore point builds and full restores.
	 *
	 * Passes repeat after each stop until one finds nothing new and no legacy restore family job
	 * was created within the drain window, so an old worker cannot slip a job in after enumeration.
	 */
	private function enumerate(): void {
		$job   = $this->job();
		$wpdb  = $this->wpdb;
		$after = (int) ( $job->cursor['drain_after'] ?? 0 );
		$open  = DeploymentService::OPEN;
		$rows  = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE job_type IN (%s, %s) AND status IN (%s, %s, %s, %s) AND id > %d ORDER BY id LIMIT %d', $this->schema->table( 'jobs' ), RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE, $open[0], $open[1], $open[2], $open[3], $after, self::BATCH ) );
		self::read_ok( $wpdb );
		$found = array();
		foreach ( $rows as $id ) {
			$after  = (int) $id;
			$legacy = $this->jobs->find( $after );
			if ( null === $legacy || self::is_current( $legacy ) || null !== $this->work()->lookup( 'reset_job', 'job:' . $after ) ) {
				continue;
			}
			$found[ 'job:' . $after ] = array(
				'job'         => $after,
				'type'        => $legacy->job_type,
				'status'      => $legacy->status,
				'phase'       => $legacy->phase,
				'disposition' => self::disposition( $legacy ),
			);
		}
		if ( array() !== $found ) {
			$this->work()->put_many( 'reset_job', 0, $found );
		}
		$cursor                = $job->cursor;
		$cursor['drain_new']   = (int) ( $cursor['drain_new'] ?? 0 ) + count( $found );
		$cursor['drain_after'] = $after;
		$job->cursor           = $cursor;
		if ( count( $rows ) === self::BATCH ) {
			return;
		}
		// The pass is complete: stop what it found, then look again.
		$job->cursor['drain_after'] = 0;
		$job->cursor['drain_new']   = 0;
		if ( $cursor['drain_new'] > 0 ) {
			$job->phase = 'stop';
			return;
		}
		if ( $this->recent_legacy_job() ) {
			$this->wait( __( 'Waiting for earlier StageBridge requests to finish before older full backups are removed. This takes a few minutes.', 'stagebridge' ) );
			return;
		}
		$job->phase                 = 'mark';
		$job->cursor['reset_after'] = 0;
	}

	/**
	 * Whether a restore family job without an explicit format was created within the drain window.
	 */
	private function recent_legacy_job(): bool {
		$wpdb  = $this->wpdb;
		$after = 0;
		$since = UtcDatetime::format( (int) $this->clock->now() - self::drain_seconds() );
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, scope FROM %i WHERE job_type IN (%s, %s) AND created_at > %s AND id > %d ORDER BY id LIMIT %d', $this->schema->table( 'jobs' ), RestorePoints::JOB_CREATE, RestorePoints::JOB_RESTORE, $since, $after, self::BATCH ), ARRAY_A );
			self::read_ok( $wpdb );
			Format::check( is_array( $rows ) );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$scope = json_decode( (string) $row['scope'], true );
				if ( self::FORMAT !== ( is_array( $scope ) ? ( $scope['storage_format'] ?? null ) : null ) ) {
					return true;
				}
			}
			$fetched = count( $rows );
		} while ( self::BATCH === $fetched );
		return false;
	}

	/**
	 * The reset disposition recorded for a legacy job.
	 *
	 * @param Job $job Legacy job.
	 */
	private static function disposition( Job $job ): string {
		if ( RestorePoints::JOB_CREATE === $job->job_type ) {
			return 'fail_build';
		}
		if ( empty( $job->cursor['safety_job'] ) ) {
			return 'fail_unchanged';
		}
		return empty( $job->cursor['swapped'] ) ? 'repair_before_swap' : 'repair';
	}

	/**
	 * Advance the stop of one recorded legacy job, then return to enumeration.
	 */
	private function stop_unit(): void {
		$job  = $this->job();
		$rows = $this->work()->batch( 'reset_job', (int) ( $job->cursor['stop_after'] ?? 0 ), 1 );
		if ( array() === $rows ) {
			$job->phase = 'drain';
			return;
		}
		$row = $rows[0];
		if ( $this->terminalize( $row ) ) {
			$data = $this->work()->get( $row['id'] )['data'];
			$this->work()->save( $row['id'], $data, 'done' );
			$job->cursor['stop_after'] = $row['id'];
			unset( $job->metrics['repair'] );
		}
	}

	/**
	 * Terminalize one legacy job under its own guard, lease and conditional saves.
	 *
	 * Old workers know no guard, so their exit is proved by a quiet drain window, the observed
	 * last save and guard generation, and a fresh comparison of both right before every
	 * destructive step. An unexplained save restarts the wait.
	 *
	 * @param array<string, mixed> $row Recorded disposition.
	 * @return bool Whether this job needs nothing more.
	 */
	private function terminalize( array $row ): bool {
		$legacy = $this->jobs->find( (int) $row['data']['job'] );
		if ( null === $legacy || ! in_array( $legacy->status, DeploymentService::OPEN, true ) ) {
			return true;
		}
		$waiting  = __( 'Waiting for earlier StageBridge requests to finish before older full backups are removed. This takes a few minutes.', 'stagebridge' );
		$data     = $row['data'];
		$state    = $this->observe( $legacy->id );
		$observed = $data['observed'] ?? null;
		if ( $observed !== $state ) {
			// A first look starts the proof only after a quiet window; a save nobody can explain restarts
			// it and also voids any repair receipt, which was given for the state seen before.
			unset( $data['observed'] );
			if ( null !== $observed ) {
				unset( $data['acknowledged'] );
			}
			if ( null === $observed && $state['updated_at'] <= (int) $this->clock->now() - self::drain_seconds() ) {
				$data['observed'] = $state;
			}
			$this->work()->save( $row['id'], $data );
			if ( ! isset( $data['observed'] ) ) {
				$this->wait( $waiting );
				return false;
			}
		}
		$store = new WpdbAttemptStore( $this->wpdb, $this->schema, $legacy->id, $this->clock, 30, 'job:' . $legacy->id );
		$store->bind( $legacy );
		$guard = new RequestGuard( new PackIO( $this->points->storage() ), $store, $legacy->operation_id );
		try {
			$guard->start();
		} catch ( WriterBusy $busy ) {
			$this->wait( $waiting );
			return false;
		} catch ( RowChanged $changed ) {
			// Its first conditional save found the row changed since it was reloaded: observe again,
			// but a job that keeps changing stops the attempt instead of keeping it waiting forever.
			unset( $data['observed'], $data['acknowledged'] );
			$this->work()->save( $row['id'], $data );
			$this->row_changed = true;
			$count             = (int) ( $this->job()->cursor['row_changes'] ?? 0 ) + 1;
			if ( $count >= self::ROW_CHANGES ) {
				unset( $this->job()->cursor['row_changes'] );
				$this->job()->phase                        = 'abandon';
				$this->job()->error                        = __( 'An earlier StageBridge job kept changing while older full backups were being removed, so StageBridge stopped trying. Retry once no other StageBridge request is running.', 'stagebridge' );
				$this->job()->metrics['error_user_facing'] = true;
				return false;
			}
			$this->job()->cursor['row_changes'] = $count;
			$this->wait( $waiting );
			return false;
		}
		// Any other failure to take the guard is permanent and counts toward stopping the attempt.
		try {
			$generation = (int) $guard->cursor()[ RequestGuard::CURSOR_KEY ]['generation'];
			$reloaded   = $this->jobs->find( $legacy->id );
			$now        = $this->observe( $legacy->id );
			if ( null === $reloaded || $reloaded->status !== $legacy->status || $reloaded->phase !== $legacy->phase || $now['status'] !== $legacy->status || $now['phase'] !== $legacy->phase ) {
				// What start() reloaded no longer matches the row.
				unset( $data['observed'], $data['acknowledged'] );
				$this->work()->save( $row['id'], $data );
				$this->wait( $waiting );
				return false;
			}
			// start() reloaded the job under its guard: it must still be what the observation saw.
			if ( $generation !== $data['observed']['generation'] + 1 || $legacy->status !== $data['observed']['status'] || $legacy->phase !== $data['observed']['phase'] ) {
				// Another attempt or an old worker changed it since the observation.
				unset( $data['observed'], $data['acknowledged'] );
				$this->work()->save( $row['id'], $data );
				$this->wait( $waiting );
				return false;
			}
			$this->expected = $this->observe( $legacy->id )['updated_at'];
			$this->legacy   = $legacy;
			$done           = $this->stop_legacy( $row['id'], $data, $legacy, $guard );
			if ( ! $done ) {
				// Only this attempt's own saves explain the next observation.
				$data             = $this->work()->get( $row['id'] )['data'];
				$data['observed'] = array(
					'updated_at' => $this->expected,
					'generation' => $generation,
					'status'     => $legacy->status,
					'phase'      => $legacy->phase,
				);
				$this->work()->save( $row['id'], $data );
			}
			return $done;
		} finally {
			$this->legacy = null;
			$guard->close();
		}
	}

	/**
	 * Last save time, guard generation, status and phase of a job, read fresh.
	 *
	 * @param int $id Job.
	 * @return array{updated_at: int, generation: int, status: string, phase: string}
	 */
	private function observe( int $id ): array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT updated_at, job_cursor, status, phase FROM %i WHERE id = %d', $this->schema->table( 'jobs' ), $id ), ARRAY_A );
		self::read_ok( $wpdb );
		Format::check( is_array( $row ) );
		$cursor = json_decode( (string) ( $row['job_cursor'] ?? '' ), true );
		return array(
			'updated_at' => (int) UtcDatetime::parse( (string) $row['updated_at'] ),
			'generation' => (int) ( is_array( $cursor ) ? ( $cursor[ RequestGuard::CURSOR_KEY ]['generation'] ?? 0 ) : 0 ),
			'status'     => (string) $row['status'],
			'phase'      => (string) $row['phase'],
		);
	}

	/**
	 * Recheck, right before a destructive step, that nothing but this attempt touched the job.
	 *
	 * @param RequestGuard $guard Guard of the legacy job.
	 * @return bool False when the step must not run; the reset then waits a whole window again.
	 */
	private function unchanged( RequestGuard $guard ): bool {
		$guard->check();
		Format::check( null !== $this->legacy );
		if ( $this->observe( $this->legacy->id )['updated_at'] !== $this->expected ) {
			$this->wait( __( 'Waiting for earlier StageBridge requests to finish before older full backups are removed. This takes a few minutes.', 'stagebridge' ) );
			return false;
		}
		return true;
	}

	/**
	 * One bounded step of stopping a guarded legacy job.
	 *
	 * @param int                  $row_id Disposition row.
	 * @param array<string, mixed> $data   Disposition.
	 * @param Job                  $legacy Guarded legacy job.
	 * @param RequestGuard         $guard  Its guard.
	 * @return bool Whether this job needs nothing more.
	 */
	private function stop_legacy( int $row_id, array $data, Job $legacy, RequestGuard $guard ): bool {
		// start() reloaded the job under its guard; a job that finished meanwhile keeps its outcome.
		if ( ! in_array( $legacy->status, DeploymentService::OPEN, true ) ) {
			return true;
		}
		$work = $this->points->work( $legacy );
		$work->bind( $guard );
		if ( RestorePoints::JOB_CREATE === $legacy->job_type ) {
			if ( ! $this->unchanged( $guard ) || ! $work->cleanup() ) {
				return false;
			}
			$point = $this->points->for_job( $legacy->id );
			if ( null !== $point && RestorePoints::STATUS_COMPLETE !== $point['status'] ) {
				$this->points->fail( (int) $point['id'] );
			}
			return $this->end_legacy( $legacy, $guard, JobStatus::FAILED, __( 'This full backup was stopped because StageBridge changed its storage format. Make a new backup.', 'stagebridge' ) );
		}
		$cursor = $legacy->cursor;
		if ( empty( $cursor['safety_job'] ) ) {
			// Files and tables change only after a complete safety restore point.
			if ( ! $this->unchanged( $guard ) || ! $work->cleanup() ) {
				return false;
			}
			return $this->end_legacy( $legacy, $guard, JobStatus::FAILED, __( 'This restore was stopped because StageBridge changed its storage format. Nothing was changed.', 'stagebridge' ) );
		}
		if ( 'cleanup' === $legacy->phase && in_array( $cursor['completion_status'] ?? null, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
			if ( ! $this->unchanged( $guard ) || ! $work->cleanup() ) {
				return false;
			}
			return $this->end_legacy( $legacy, $guard, (string) $cursor['completion_status'], $legacy->error );
		}
		if ( isset( $data['acknowledged'] ) && ( $data['acknowledged']['disposition'] ?? null ) === self::disposition( $legacy ) && ( $data['acknowledged']['phase'] ?? null ) === $legacy->phase && ( $data['acknowledged']['status'] ?? null ) === $legacy->status ) {
			// The administrator verified the site or recovered it independently: record the receipt, never repair automatically.
			if ( ! $this->unchanged( $guard ) || ! $work->cleanup() ) {
				return false;
			}
			$legacy->metrics['repair_receipt'] = $data['acknowledged'] + array( 'tables' => $data['tables'] ?? array() );
			return $this->end_legacy( $legacy, $guard, JobStatus::PARTIAL, __( 'This restore was stopped part way because StageBridge changed its storage format. An administrator confirmed the site was checked or recovered from an independent backup. StageBridge working tables that restore left (their names start with the site prefix and stagebridge_rs_ or stagebridge_ro_) are kept; uninstalling StageBridge removes them, or a database tool can remove them once the site is confirmed.', 'stagebridge' ) );
		}
		if ( isset( $data['acknowledged'] ) ) {
			// The restore changed since the confirmation: ask again.
			unset( $data['acknowledged'] );
			$this->work()->save( $row_id, $data );
		}
		if ( empty( $cursor['swapped'] ) && in_array( $legacy->phase, array( 'files', RestorePoints::DATABASE, 'cleanup_failed' ), true ) ) {
			return $this->repair_before_swap( $row_id, $data, $legacy, $work, $guard );
		}
		$this->block( $row_id, $data, $legacy, __( 'A full restore started by an earlier StageBridge version stopped after it changed the database and needs repair before older full backups can be removed. Check that the site works, or recover it from an independent backup, then confirm it below. Do not resume that restore.', 'stagebridge' ) );
		return false;
	}

	/**
	 * Keep a legacy restore in its repair disposition until an administrator acknowledges it.
	 *
	 * @param int                  $row_id  Disposition row.
	 * @param array<string, mixed> $data    Disposition.
	 * @param Job                  $legacy  Legacy restore.
	 * @param string               $message Translated repair action.
	 */
	private function block( int $row_id, array $data, Job $legacy, string $message ): void {
		if ( empty( $data['blocked'] ) ) {
			$data['blocked'] = true;
			$this->work()->save( $row_id, $data );
		}
		$this->job()->metrics['repair'] = array(
			'job'    => $legacy->id,
			'tables' => array_column( (array) ( $data['tables'] ?? array() ), 'table' ),
		);
		$this->wait( $message );
	}

	/**
	 * Record the administrator's repair acknowledgement for a blocked legacy restore.
	 *
	 * Runs under catalogue admission and the reset job's guard, so it cannot interleave with a step.
	 * The next step stops that restore as PARTIAL with this receipt.
	 *
	 * @param int $legacy_id Blocked legacy restore.
	 * @param int $user      Acknowledging administrator.
	 * @throws \StageBridge\Deploy\Refusal When no reset waits for that restore, or the reset is busy.
	 */
	public function acknowledge( int $legacy_id, int $user ): void {
		$state = self::restore_state();
		$job   = isset( $state['job'] ) ? $this->jobs->find( (int) $state['job'] ) : null;
		if ( null === $job || self::JOB_TYPE !== $job->job_type || ! in_array( $job->status, DeploymentService::OPEN, true ) ) {
			throw new \StageBridge\Deploy\Refusal( __( 'No restore is waiting for this confirmation.', 'stagebridge' ), \StageBridge\Deploy\Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$io = new PackIO( $this->points->storage() );
		try {
			$catalogue = $io->lock( RestorePoints::CATALOGUE_LOCK );
		} catch ( WriterBusy $busy ) {
			throw new \StageBridge\Deploy\Refusal( __( 'StageBridge is busy removing older full backups. Try again in a minute.', 'stagebridge' ), \StageBridge\Deploy\Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$guard = null;
		try {
			$store = new WpdbAttemptStore( $this->wpdb, $this->schema, $job->id, $this->clock, 30, 'job:' . $job->id );
			$store->bind( $job );
			$guard = new RequestGuard( $io, $store, $job->operation_id );
			try {
				$guard->start();
			} catch ( WriterBusy $busy ) {
				$guard = null;
				throw new \StageBridge\Deploy\Refusal( __( 'StageBridge is busy removing older full backups. Try again in a minute.', 'stagebridge' ), \StageBridge\Deploy\Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$work = new WorkRows( $this->wpdb, $this->schema, $job->id, $job->operation_id );
			$work->bind( $guard );
			$row = $work->lookup( 'reset_job', 'job:' . $legacy_id );
			if ( null === $row || 'done' === $row['status'] || empty( $row['data']['blocked'] ) ) {
				throw new \StageBridge\Deploy\Refusal( __( 'No restore is waiting for this confirmation.', 'stagebridge' ), \StageBridge\Deploy\Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$data   = $row['data'];
			$legacy = $this->jobs->find( $legacy_id );
			Format::check( null !== $legacy );
			// The receipt is bound to the state the administrator was shown.
			$data['acknowledged'] = array(
				'user'        => $user,
				'at'          => (int) $this->clock->now(),
				'disposition' => self::disposition( $legacy ),
				'status'      => $legacy->status,
				'phase'       => $legacy->phase,
				'observed'    => $data['observed'] ?? null,
			);
			$work->save( $row['id'], $data );
		} finally {
			if ( null !== $guard ) {
				$guard->close();
			}
			$io->unlock( $catalogue );
		}
	}

	/**
	 * The legacy restore an administrator must confirm, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function repair(): ?array {
		$state = self::restore_state();
		if ( self::restore_ready() || ! isset( $state['job'] ) ) {
			return null;
		}
		$job = $this->jobs->find( (int) $state['job'] );
		return null === $job || empty( $job->metrics['repair'] ) ? null : (array) $job->metrics['repair'];
	}

	/**
	 * A stopped restore whose swap never began keeps the current tables and loses only its own shadows.
	 *
	 * The inventory of every shadow, retired and site table name is saved before any repair,
	 * and each name is checked again right before its shadow is dropped.
	 *
	 * @param int                  $row_id Disposition row.
	 * @param array<string, mixed> $data   Disposition.
	 * @param Job                  $legacy Guarded legacy restore.
	 * @param WorkRows             $work   Its work rows.
	 * @param RequestGuard         $guard  Its guard.
	 * @return bool Whether this job needs nothing more.
	 */
	private function repair_before_swap( int $row_id, array $data, Job $legacy, WorkRows $work, RequestGuard $guard ): bool {
		$blocked = __( 'A full restore started by an earlier StageBridge version stopped with site tables missing or replaced and needs repair before older full backups can be removed. Check that the site works, or recover it from an independent backup, then confirm it below. Do not resume that restore.', 'stagebridge' );
		if ( ! isset( $data['tables'] ) ) {
			$tables = array();
			$after  = 0;
			do {
				$shadows = $work->batch( 'shadow', $after, self::BATCH );
				$fetched = count( $shadows );
				foreach ( $shadows as $shadow ) {
					$after = $shadow['id'];
					$table = (string) ( $shadow['data']['table'] ?? '' );
					Format::check( $this->database->owns( $table ) );
					list( $working, $retired ) = $this->database->working_names( $table );
					$tables[]                  = array(
						'table'   => $table,
						'shadow'  => $working,
						'retired' => $retired,
						'present' => $this->database->exists( $table ),
						'old'     => $this->database->exists( $retired ),
						'dropped' => false,
					);
				}
			} while ( self::BATCH === $fetched );
			$data['tables'] = $tables;
			$this->work()->save( $row_id, $data );
			return false;
		}
		foreach ( $data['tables'] as $table ) {
			if ( ! $table['present'] || $table['old'] ) {
				$this->block( $row_id, $data, $legacy, $blocked );
				return false;
			}
		}
		foreach ( $data['tables'] as $index => $table ) {
			if ( $table['dropped'] ) {
				continue;
			}
			if ( ! $this->unchanged( $guard ) ) {
				return false;
			}
			// The inventory proved the swap never began; prove it again for this table right now.
			if ( ! $this->database->exists( (string) $table['table'] ) || $this->database->exists( (string) $table['retired'] ) ) {
				$data['tables'][ $index ]['present'] = $this->database->exists( (string) $table['table'] );
				$data['tables'][ $index ]['old']     = $this->database->exists( (string) $table['retired'] );
				$this->block( $row_id, $data, $legacy, $blocked );
				return false;
			}
			$shadow = (string) $table['shadow'];
			$this->database->without_foreign_key_checks(
				function () use ( $shadow ): void {
					$this->database->drop_working( $shadow );
				}
			);
			$data['tables'][ $index ]['dropped'] = true;
			$this->work()->save( $row_id, $data );
			return false;
		}
		if ( ! $this->unchanged( $guard ) || ! $work->cleanup() ) {
			return false;
		}
		// Files may already be restored, and a saved zero counter cannot prove they were not.
		return $this->end_legacy( $legacy, $guard, JobStatus::PARTIAL, __( 'This restore was stopped part way because StageBridge changed its storage format. Some files may already be restored, the database was not changed. Check the site. The backup made just before it used the old format and is no longer available.', 'stagebridge' ) );
	}

	/**
	 * Save a legacy job's terminal state through its guard.
	 *
	 * @param Job          $legacy  Guarded legacy job.
	 * @param RequestGuard $guard   Its guard.
	 * @param string       $status  Terminal status.
	 * @param string       $message Translated reason.
	 * @return bool Whether it was saved; false when the job changed and the reset waits again.
	 */
	private function end_legacy( Job $legacy, RequestGuard $guard, string $status, string $message ): bool {
		if ( ! $this->unchanged( $guard ) ) {
			return false;
		}
		$legacy->status                       = $status;
		$legacy->phase                        = 'done';
		$legacy->error                        = $message;
		$legacy->finished_at                  = (int) $this->clock->now();
		$legacy->metrics['error_user_facing'] = '' !== $message;
		$legacy->metrics['storage_reset']     = $this->job()->id;
		$guard->save( $guard->cursor() );
		return true;
	}

	/**
	 * Mark one bounded batch of legacy restore_point rows unavailable, keeping their reference fields.
	 */
	private function mark_unit(): void {
		$job   = $this->job();
		$wpdb  = $this->wpdb;
		$table = $this->schema->table( 'snapshots' );
		$after = (int) ( $job->cursor['reset_after'] ?? 0 );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, job_id, status, manifest FROM %i WHERE snapshot_type = %s AND status <> %s AND id > %d ORDER BY id LIMIT %d', $table, RestorePoints::SNAPSHOT_TYPE, RestorePoints::STATUS_UNAVAILABLE, $after, self::BATCH ), ARRAY_A );
		self::read_ok( $wpdb );
		Format::check( is_array( $rows ) );
		$ids = array();
		foreach ( $rows as $row ) {
			$after = (int) $row['id'];
			if ( $this->legacy_row( $row ) ) {
				$ids[] = $after;
			}
		}
		if ( array() !== $ids ) {
			$this->guard()->check();
			Format::check( false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE snapshot_type = %s AND id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $table, RestorePoints::STATUS_UNAVAILABLE, RestorePoints::SNAPSHOT_TYPE, ...$ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed clause with one %d placeholder per ID.
		}
		if ( count( $rows ) < self::BATCH ) {
			$job->phase = 'inventory';
			$after      = 0;
		}
		$job->cursor['reset_after'] = $after;
	}

	/**
	 * Whether a restore_point row is material of the old format.
	 *
	 * A row owning any new pack is packed material, kept for ordinary retention.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function legacy_row( array $row ): bool {
		$summary = json_decode( (string) $row['manifest'], true );
		if ( RestorePoints::STATUS_COMPLETE === $row['status'] && self::FORMAT === ( is_array( $summary ) ? ( $summary['format'] ?? null ) : null ) ) {
			return false;
		}
		$wpdb = $this->wpdb;
		$pack = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND owner_id = %d LIMIT 1', $this->schema->table( 'snapshots' ), 'restore_pack', (int) $row['id'] ) );
		self::read_ok( $wpdb );
		if ( null !== $pack ) {
			return false;
		}
		if ( RestorePoints::STATUS_COMPLETE === $row['status'] ) {
			return true;
		}
		$owner = (int) $row['job_id'] > 0 ? $this->jobs->find( (int) $row['job_id'] ) : null;
		if ( null === $owner ) {
			return true;
		}
		return ! self::is_current( $owner ) && ! in_array( $owner->status, DeploymentService::OPEN, true );
	}

	/**
	 * Inventory one bounded batch of names in the snapshots area before anything there is removed.
	 *
	 * @param WorkBudget $budget Request allowance.
	 * @param bool       $fresh  Whether this is the request's first unit.
	 */
	private function inventory_unit( WorkBudget $budget, bool $fresh ): void {
		$job     = $this->job();
		$storage = $this->points->storage();
		$probe   = $storage->path( ProtectedStorage::AREA_SNAPSHOTS, 'index.html' );
		$dir     = dirname( $probe );
		$state   = $job->cursor['reset_inventory'] ?? self::generation( 1, '' );
		Format::check( is_array( $state ) );
		$storage->assert_safe_path( $probe );
		$signature = self::signature( $dir );
		if ( '' === $signature ) {
			$this->inventoried( $state );
			return;
		}
		if ( '' === $state['signature'] ) {
			$state['signature'] = $signature;
		}
		if ( $signature !== $state['signature'] ) {
			$this->restart( $state, $signature );
			return;
		}
		$stream = opendir( $dir );
		Format::check( is_resource( $stream ) );
		try {
			$hash = hash_init( 'sha256' );
			for ( $i = 0; $i < $state['ordinal']; ++$i ) {
				if ( ! $fresh && $budget->exhausted() ) {
					// Replay reads names only; continue in the next request.
					$this->yielded = true;
					return;
				}
				$name = readdir( $stream );
				if ( false === $name ) {
					$this->restart( $state, $signature );
					return;
				}
				hash_update( $hash, pack( 'N', strlen( $name ) ) . $name );
			}
			if ( hash_final( hash_copy( $hash ) ) !== $state['digest'] ) {
				$this->restart( $state, $signature );
				return;
			}
			$batch = array();
			$done  = false;
			for ( $i = 0; $i < self::BATCH; ++$i ) {
				$name = readdir( $stream );
				if ( false === $name ) {
					$done = true;
					break;
				}
				hash_update( $hash, pack( 'N', strlen( $name ) ) . $name );
				$state['ordinal'] = Format::add( $state['ordinal'], 1 );
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$entry = $this->classify( $name );
				if ( ! $entry['eligible'] ) {
					$state['preserved'] = Format::add( $state['preserved'], 1 );
					if ( count( $state['reported'] ) < self::REPORTED ) {
						$state['reported'][] = array(
							'name'   => $entry['name'],
							'reason' => $entry['reason'],
						);
					}
				}
				$batch[ $state['generation'] . ':' . bin2hex( $name ) ] = $entry;
			}
			$state['digest'] = hash_final( hash_copy( $hash ) );
		} finally {
			closedir( $stream );
		}
		if ( $done && self::signature( $dir ) !== $state['signature'] ) {
			$this->restart( $state, self::signature( $dir ) );
			return;
		}
		// Names are durable before this receipt; a death in between replays the same rows.
		if ( array() !== $batch ) {
			$this->work()->put_many( 'reset_file', (int) $state['generation'], $batch );
		}
		if ( $done ) {
			$this->inventoried( $state );
			return;
		}
		$job->cursor['reset_inventory'] = $state;
	}

	/**
	 * Fresh inventory state.
	 *
	 * @param int    $generation Inventory generation.
	 * @param string $signature  Directory signature, or empty before the first look.
	 * @return array<string, mixed>
	 */
	private static function generation( int $generation, string $signature ): array {
		return array(
			'generation' => $generation,
			'ordinal'    => 0,
			'digest'     => hash( 'sha256', '' ),
			'signature'  => $signature,
			'preserved'  => 0,
			'reported'   => array(),
		);
	}

	/**
	 * A changed directory invalidates its inventory; the next generation starts over after removing the old rows.
	 *
	 * @param array<string, mixed> $state     Current state.
	 * @param string               $signature New signature.
	 */
	private function restart( array $state, string $signature ): void {
		if ( $this->work()->remove( 'reset_file', (int) $state['generation'] ) > 0 ) {
			// Old rows go in bounded batches before the next generation begins.
			$this->job()->cursor['reset_inventory'] = $state;
			return;
		}
		$this->job()->cursor['reset_inventory'] = self::generation( Format::add( (int) $state['generation'], 1 ), $signature );
	}

	/**
	 * The inventory is complete: delete through the stable list by row ID.
	 *
	 * @param array<string, mixed> $state Final state.
	 */
	private function inventoried( array $state ): void {
		$job                            = $this->job();
		$state['done']                  = true;
		$job->cursor['reset_inventory'] = $state;
		$job->cursor['reset_after']     = 0;
		$job->phase                     = 'delete';
	}

	/**
	 * Stat signature of a directory without following a link, or empty when absent.
	 *
	 * @param string $dir Directory.
	 */
	private static function signature( string $dir ): string {
		clearstatcache( true, $dir );
		$stat = @lstat( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing area is reported by the return value.
		if ( false === $stat ) {
			return '';
		}
		return $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['ctime'] . ':' . $stat['nlink'];
	}

	/**
	 * Eligibility of one name, with the reason it is preserved.
	 *
	 * A loose looking name that cannot be read stays eligible, so its removal fails visibly
	 * and the reset never completes while it remains.
	 *
	 * @param string $name Directory entry.
	 * @return array{name: string, hex: string, eligible: bool, reason: string}
	 */
	private function classify( string $name ): array {
		$entry = array(
			'name'     => self::readable( $name ),
			'hex'      => bin2hex( $name ),
			'eligible' => false,
			'reason'   => '',
		);
		if ( in_array( $name, array( 'index.html', '.htaccess', 'web.config' ), true ) ) {
			$entry['reason'] = __( 'Protection file', 'stagebridge' );
			return $entry;
		}
		if ( ! self::loose_name( $name ) && ! self::loose_sidecar( $name ) ) {
			$entry['reason'] = __( 'Not a name the old full backup storage used', 'stagebridge' );
			return $entry;
		}
		$reason            = $this->protection( $name );
		$entry['eligible'] = '' === $reason || self::UNREADABLE === $reason;
		$entry['reason']   = self::UNREADABLE === $reason ? '' : $reason;
		return $entry;
	}

	/**
	 * The expiry sidecar of a known loose name, named as ProtectedStorage named it.
	 *
	 * @param string $name Directory entry.
	 */
	public static function loose_sidecar( string $name ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}\.(?:json|bin|part)\.meta\.json$/D', $name );
	}

	/**
	 * Why a loose looking name must stay, or empty when it may be removed.
	 *
	 * @param string $name Loose looking name.
	 * @throws \RuntimeException When the pack index cannot be read; uncertainty never authorizes an unlink.
	 */
	private function protection( string $name ): string {
		$storage = $this->points->storage();
		try {
			$path = $storage->path( ProtectedStorage::AREA_SNAPSHOTS, $name );
			$storage->assert_safe_path( $path );
		} catch ( UnsafePath $unsafe ) {
			return __( 'Not a regular file', 'stagebridge' );
		}
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return __( 'Not a regular file', 'stagebridge' );
		}
		if ( self::loose_sidecar( $name ) ) {
			return $this->sidecar_protection( $path );
		}
		$wpdb = $this->wpdb;
		$pack = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snapshot_type = %s AND storage_ref = %s LIMIT 1', $this->schema->table( 'snapshots' ), 'restore_pack', substr( $name, 0, (int) strrpos( $name, '.' ) ) . '.bin' ) );
		self::read_ok( $wpdb );
		if ( null !== $pack ) {
			return __( 'Registered restore pack', 'stagebridge' );
		}
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable file is reported by the return value.
		if ( false === $handle ) {
			return self::UNREADABLE;
		}
		$magic = fread( $handle, 8 );
		fclose( $handle );
		if ( 'SBPACK02' === $magic ) {
			return __( 'Restore pack header', 'stagebridge' );
		}
		return '';
	}

	/**
	 * Why an expiry sidecar must stay, or empty when it is orphaned old StageBridge metadata.
	 *
	 * @param string $path Contained regular file.
	 */
	private function sidecar_protection( string $path ): string {
		$base = substr( $path, 0, -strlen( '.meta.json' ) );
		clearstatcache( true, $base );
		if ( file_exists( $base ) || is_link( $base ) ) {
			return __( 'Expiry data of a file that still exists', 'stagebridge' );
		}
		$size = filesize( $path );
		if ( false === $size || $size > 4096 ) {
			return __( 'Not the expiry data StageBridge wrote', 'stagebridge' );
		}
		$raw = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable file is reported by the return value.
		if ( false === $raw ) {
			return self::UNREADABLE;
		}
		$meta = json_decode( $raw, true );
		if ( ! is_array( $meta ) || ! is_int( $meta['expires_at'] ?? null ) || ( isset( $meta['written_at'] ) && ! is_int( $meta['written_at'] ) ) ) {
			return __( 'Not the expiry data StageBridge wrote', 'stagebridge' );
		}
		return '';
	}

	/**
	 * A name as text for the report.
	 *
	 * @param string $name Directory entry.
	 */
	private static function readable( string $name ): string {
		return 1 === preg_match( '//u', $name ) ? $name : '';
	}

	/**
	 * Remove authorized files from one inventory batch, within the request budget.
	 *
	 * @param WorkBudget $budget Request allowance.
	 */
	private function delete_unit( WorkBudget $budget ): void {
		$job        = $this->job();
		$generation = (int) $job->cursor['reset_inventory']['generation'];
		$after      = (int) ( $job->cursor['reset_after'] ?? 0 );
		$rows       = $this->work()->batch( 'reset_file', $after, self::BATCH, false, $generation );
		if ( array() === $rows ) {
			$job->phase                 = 'rows';
			$job->cursor['reset_after'] = 0;
			return;
		}
		foreach ( $rows as $row ) {
			if ( ! empty( $row['data']['eligible'] ) && in_array( $row['status'], array( 'pending', 'unlinking' ), true ) ) {
				if ( $budget->exhausted() ) {
					$this->yielded = true;
					return;
				}
				// Each file keeps its own receipt; the cursor only skips rows already settled.
				$this->remove_file( $row );
				$budget->charge( 1 );
			}
			$job->cursor['reset_after'] = $row['id'];
		}
	}

	/**
	 * Remove one inventoried file.
	 *
	 * @param array<string, mixed> $row Inventory row.
	 */
	private function remove_file( array $row ): void {
		$storage = $this->points->storage();
		$data    = $row['data'];
		$name    = (string) hex2bin( (string) $data['hex'] );
		Format::check( self::loose_name( $name ) || self::loose_sidecar( $name ) );
		$path = $storage->path( ProtectedStorage::AREA_SNAPSHOTS, $name );
		clearstatcache( true, $path );
		$present = file_exists( $path ) || is_link( $path );
		if ( ! $present ) {
			// Absence is accepted as removal only with the saved receipt.
			$this->work()->save( $row['id'], $data, 'unlinking' === $row['status'] ? 'deleted' : 'vanished' );
			return;
		}
		// Ownership and containment are rechecked immediately before each unlink.
		$reason = $this->protection( $name );
		if ( self::UNREADABLE === $reason ) {
			$data['reason'] = __( 'Could not be read, so it was not removed', 'stagebridge' );
			$this->work()->save( $row['id'], $data, 'failed' );
			return;
		}
		if ( '' !== $reason ) {
			$data['reason'] = $reason;
			$this->work()->save( $row['id'], $data, 'preserved' );
			return;
		}
		$this->work()->save( $row['id'], $data, 'unlinking' );
		$this->guard()->check();
		try {
			$storage->delete( $path );
		} catch ( \RuntimeException $error ) {
			unset( $error );
		}
		clearstatcache( true, $path );
		clearstatcache( true, $path . '.meta.json' );
		if ( file_exists( $path ) || is_link( $path ) || file_exists( $path . '.meta.json' ) || is_link( $path . '.meta.json' ) ) {
			// The file and its expiry sidecar go together, or the removal failed.
			$data['reason'] = __( 'Could not be removed', 'stagebridge' );
			$this->work()->save( $row['id'], $data, 'failed' );
			return;
		}
		$this->work()->save( $row['id'], $data, 'deleted' );
	}

	/**
	 * After every authorized unlink succeeded, delete one batch of unavailable legacy rows.
	 */
	private function rows_unit(): void {
		$job    = $this->job();
		$counts = $this->counts();
		if ( ! isset( $job->metrics['report'] ) ) {
			$inventory              = $job->cursor['reset_inventory'];
			$job->metrics['report'] = array(
				'deleted'         => $counts['deleted'],
				'failed'          => $counts['failed'],
				'preserved_count' => (int) $inventory['preserved'] + $counts['preserved'],
				'preserved'       => $inventory['reported'],
				'failed_files'    => $this->failed_files(),
			);
		}
		if ( $counts['failed'] > 0 ) {
			// Known owned files stayed: keep only the report, drain this attempt's rows, then stop.
			$job->phase = 'abandon';
			return;
		}
		$wpdb = $this->wpdb;
		$this->guard()->check();
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_type = %s AND status = %s ORDER BY id LIMIT %d', $this->schema->table( 'snapshots' ), RestorePoints::SNAPSHOT_TYPE, RestorePoints::STATUS_UNAVAILABLE, self::BATCH ) );
		Format::check( false !== $deleted );
		if ( (int) $deleted < self::BATCH ) {
			$job->phase = 'finish';
		}
	}

	/**
	 * Drain a stopped attempt's work rows, then end it FAILED with its report.
	 *
	 * The legacy rows stay unavailable and a later attempt tries again.
	 */
	private function abandon_unit(): void {
		if ( ! $this->work()->cleanup() ) {
			return;
		}
		$job                                   = $this->job();
		$job->status                           = JobStatus::FAILED;
			$job->phase                        = 'done';
			$job->finished_at                  = (int) $this->clock->now();
			$job->error                        = '' !== $job->error ? $job->error : __( 'Some full backup files of the older storage format could not be removed. Check the file permissions of the protected storage folder, then retry.', 'stagebridge' );
			$job->metrics['error_user_facing'] = true;
		self::save_state( 'pending', $job->id, (int) ( self::restore_state()['attempt'] ?? 0 ) );
	}

	/**
	 * Up to REPORTED names of files whose removal failed, with the reason.
	 *
	 * @return list<array{name: string, reason: string}>
	 */
	private function failed_files(): array {
		$wpdb = $this->wpdb;
		$job  = $this->job();
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT result FROM %i WHERE job_id = %d AND resource_type = %s AND work_parent = %d AND status = %s ORDER BY id LIMIT %d', $this->schema->table( 'job_items' ), $job->id, 'rp_reset_file', (int) $job->cursor['reset_inventory']['generation'], 'failed', self::REPORTED ) );
		self::read_ok( $wpdb );
		$files = array();
		foreach ( $rows as $raw ) {
			$data    = json_decode( (string) $raw, true );
			$files[] = array(
				'name'   => (string) ( is_array( $data ) ? ( $data['name'] ?? '' ) : '' ),
				'reason' => (string) ( is_array( $data ) ? ( $data['reason'] ?? '' ) : '' ),
			);
		}
		return $files;
	}

	/**
	 * Inventory outcomes of the final generation, counted once from their receipts.
	 *
	 * @return array{deleted: int, failed: int, preserved: int}
	 */
	private function counts(): array {
		$wpdb   = $this->wpdb;
		$job    = $this->job();
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE job_id = %d AND resource_type = %s AND work_parent = %d GROUP BY status', $this->schema->table( 'job_items' ), $job->id, 'rp_reset_file', (int) $job->cursor['reset_inventory']['generation'] ), ARRAY_A );
		$counts = array(
			'deleted'   => 0,
			'failed'    => 0,
			'preserved' => 0,
		);
		self::read_ok( $wpdb );
		Format::check( is_array( $rows ) );
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}
		return $counts;
	}

	/**
	 * Drain the reset's own work rows, then switch the gate and finish.
	 */
	private function finish_unit(): void {
		if ( ! $this->work()->cleanup() ) {
			return;
		}
		$job = $this->job();
		delete_option( 'stagebridge_restore_point_cleanup' );
		self::save_state( 'complete', $job->id, (int) ( self::restore_state()['attempt'] ?? 0 ) );
		$job->status      = JobStatus::COMPLETED;
		$job->phase       = 'done';
		$job->finished_at = (int) $this->clock->now();
	}

	/**
	 * Save the restore family gate.
	 *
	 * @param string $reset   Reset progress.
	 * @param int    $job     Reset job.
	 * @param int    $attempt Attempt number.
	 */
	private static function save_state( string $reset, int $job, int $attempt ): void {
		$gate = self::sure_gate();
		if ( null === $gate ) {
			// Nothing is written over what the other family saved. ensure() repairs a gate that is behind its job.
			return;
		}
		$gate['restore'] = array(
			'version' => self::FORMAT,
			'reset'   => $reset,
			'job'     => $job,
			'attempt' => $attempt,
		);
		update_option( self::OPTION, $gate, false );
	}

	/**
	 * Stop this request with a reason shown while it waits.
	 *
	 * @param string $message Translated reason.
	 */
	private function wait( string $message ): void {
		$this->waiting = $message;
	}

	/**
	 * Conditionally save the reset job through its guard.
	 */
	private function save(): void {
		$guard = $this->guard();
		$job   = $this->job();
		$guard->save( array( RequestGuard::CURSOR_KEY => $guard->cursor()[ RequestGuard::CURSOR_KEY ] ) + $job->cursor );
		$job->cursor = $guard->cursor();
	}

	/**
	 * Reset job of this request.
	 */
	private function job(): Job {
		Format::check( null !== $this->job );
		return $this->job;
	}

	/**
	 * Guard of this request.
	 */
	private function guard(): RequestGuard {
		Format::check( null !== $this->guard );
		return $this->guard;
	}

	/**
	 * Work rows of this request.
	 */
	private function work(): WorkRows {
		Format::check( null !== $this->work );
		return $this->work;
	}
}
