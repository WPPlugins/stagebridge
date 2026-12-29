<?php
/**
 * One request of work on one job, whoever drives it.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Database\Installer;
use StageBridge\Files\PackageChanges;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Recovery\RecoveryService;
use StageBridge\Storage\CheckpointPacks\WriterAttempts;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Staging\StagingService;

defined( 'ABSPATH' ) || exit;

/**
 * Steps one job by one request: a sync or package job through the
 * deployment service, a recovery job through the recovery service, and a
 * staging job through the staging service. Each service claims the job lease
 * under the owner token it is given and works within a fresh budget, so two
 * callers can never run the same job at once: the second gets busy, and for
 * deployment and recovery jobs the seconds until it can ask again.
 *
 * A package switch prepares the caller's answer before its first rename
 * through PackageChanges' response factory. The factory is set for the step
 * only and always cleared after it, also when the step throws, so no caller
 * is ever asked for a job that is not its own. After a switch the caller
 * must end its request at once.
 *
 * Rest\Controller::step() calls this for the browser. Planning only steps,
 * the owner token and the answer to the browser stay in the controller.
 * BackgroundJobs::continue_job() calls it for a job running with the tab
 * closed, and compares signature() before and after to see progress.
 */
final class JobStepper {

	/**
	 * Most items read for their own resume points.
	 */
	private const RESUMING_ITEMS = 50;

	/**
	 * Job metrics that show progress. Diagnostics and notes are left out, so a retry that only notes why it
	 * failed is not progress.
	 */
	private const PROGRESS_METRICS = array( 'planned', 'items', 'measured', 'copied', 'tables', 'skipped_rows', 'seeded', 'waiting', 'restore_point', 'size', 'files', 'files_hashed', 'files_reused', 'rebuild_on_save', 'regeneration_done', 'package_health', 'linked_files', 'cache_cursor', 'cache_cleared' );

	/**
	 * Phases in which a job only seals its checkpoint.
	 */
	private const SEAL_PHASES = array( \StageBridge\Kernel\SyncKernel::PHASE_SEAL, DeploymentService::PHASE_SEAL_THEN_FAIL );

	/**
	 * Builds the staging service.
	 *
	 * @var callable(): StagingService
	 */
	private $staging;

	/**
	 * Builds the deployment service.
	 *
	 * @var callable(): DeploymentService
	 */
	private $deployments;

	/**
	 * Builds the recovery service.
	 *
	 * @var callable(): RecoveryService
	 */
	private $recovery;

	/**
	 * Job store signature() reads, built on first use when none was given.
	 *
	 * @var JobStore|null
	 */
	private $jobs;

	/**
	 * Constructor. Services are built on first use.
	 *
	 * @param callable(): StagingService    $staging     Builds the staging service.
	 * @param callable(): DeploymentService $deployments Builds the deployment service.
	 * @param callable(): RecoveryService   $recovery    Builds the recovery service.
	 * @param JobStore|null                 $jobs        Job store of this site, for signature().
	 */
	public function __construct( callable $staging, callable $deployments, callable $recovery, ?JobStore $jobs = null ) {
		$this->staging     = $staging;
		$this->deployments = $deployments;
		$this->recovery    = $recovery;
		$this->jobs        = $jobs;
	}

	/**
	 * What a job has done so far, as one hash: its status, phase and cursor (with how far an item that paused part
	 * way got, also one still pending whose late change check hashes a large file), the metrics that count work, its
	 * item counts by status, the resume point of each item that is part way, such as a big file sent in
	 * chunks, which moves while the counts and the cursor stay, and, while the job seals its checkpoint, where
	 * the checkpoint writer stands. Two equal signatures around a step mean the
	 * step made no progress. Another try of the same chunk (an item's attempts), a new request's attempt
	 * token in the cursor, or a full backup's own time and unit counters (build_ms, build_units) is not progress.
	 *
	 * Costs two small reads, five while sealing, so only a caller that needs it asks: never the browser's step.
	 *
	 * @param Job $job Job as just read.
	 */
	public function signature( Job $job ): string {
		$jobs     = $this->jobs();
		$resuming = array();
		foreach ( $jobs->items( $job->id, array( ItemStatus::APPLYING ), self::RESUMING_ITEMS ) as $item ) {
			$resuming[ $item->id ] = $item->result['progress'] ?? null;
		}
		$counts = $jobs->count_items( $job->id );
		ksort( $counts );
		// Each request of a packed backup fences its writes with a new attempt token: a new token is not progress.
		$cursor = $job->cursor;
		unset( $cursor[ \StageBridge\Storage\Packs\RequestGuard::CURSOR_KEY ] );
		if ( \StageBridge\Recovery\RestorePoints::JOB_CREATE === $job->job_type ) {
			// A full backup's builder adds its time and unit count per phase on every request, also when a unit
			// moves nothing on: they are a report, not progress, or a stuck backup would never pause as stalled.
			unset( $cursor['build_ms'], $cursor['build_units'] );
		}
		// Sealing a checkpoint publishes its index and then removes its pending rows, a batch per request, and keeps
		// its position outside the job: a large undo or pull seals over many requests while the job does not move.
		$sealing = array();
		if ( in_array( $job->phase, self::SEAL_PHASES, true ) ) {
			global $wpdb;
			$sealing = WriterAttempts::progress( $wpdb, Installer::for_wpdb( $wpdb )->schema(), \StageBridge\Recovery\Checkpoints::uuid( $job ) );
		}
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					$job->status,
					$job->phase,
					$cursor,
					array_intersect_key( $job->metrics, array_flip( self::PROGRESS_METRICS ) ),
					$counts,
					$resuming,
					$sealing,
				)
			)
		);
	}

	/**
	 * A staging, sync or recovery job.
	 *
	 * @param int $job_id Job ID.
	 * @throws Refusal When there is no such job.
	 */
	public function job( int $job_id ): Job {
		$job = $this->staging()->job( $job_id ) ?? $this->deployments()->job( $job_id ) ?? $this->recovery()->job( $job_id );
		if ( null === $job ) {
			throw new Refusal( __( 'This job does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $job;
	}

	/**
	 * One request of work on a job, with a fresh budget.
	 *
	 * @param int           $job_id        Job ID.
	 * @param string        $owner         Lease token of this request, never shared with another request.
	 * @param callable|null $before_switch Called once a package switch is about to make its first rename.
	 * @return array{job: Job, processed: int, busy: bool, retry_after: int|null, switched: bool}
	 * @throws Refusal When there is no such job, or its service refuses the step.
	 */
	public function step( int $job_id, string $owner, ?callable $before_switch = null ): array {
		return $this->step_job( $this->job( $job_id ), $owner, $before_switch );
	}

	/**
	 * One request of work on a job the caller has just read, with a fresh budget.
	 *
	 * Only the job's ID and type are used: its service reads it again under the job lease.
	 *
	 * @param Job           $job           Job.
	 * @param string        $owner         Lease token of this request, never shared with another request.
	 * @param callable|null $before_switch Called once a package switch is about to make its first rename.
	 * @return array{job: Job, processed: int, busy: bool, retry_after: int|null, switched: bool}
	 * @throws Refusal When root would write the files of another account's site. The job waits.
	 */
	public function step_job( Job $job, string $owner, ?callable $before_switch = null ): array {
		// A check only reads the site. Everything else writes files, and the site could not read root's private ones.
		// Not a final refusal, so a background job a server cron runs as root goes on by the site's own requests.
		if ( JobStatus::PLANNING !== $job->status && ! $job->is_finished() && ( new SafetyRefresher( $this->staging() ) )->is_root_for_another_account() ) {
			throw new Refusal( __( 'Nothing was done, because this command runs as root and the files of this site belong to another user. The site could not read private files that root writes. To go on, run the command as the site\'s own user, or press the button in your browser.', 'stagebridge' ), Refusal::RETRY, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$switched = false;
		PackageChanges::response_factory(
			static function () use ( &$switched, $before_switch ): array {
				$switched = true;
				if ( null !== $before_switch ) {
					$before_switch();
				}
				return array();
			}
		);
		try {
			$step = $this->dispatch( $job, $owner );
		} finally {
			PackageChanges::response_factory( null );
		}
		$step['switched'] = $switched;
		return $step;
	}

	/**
	 * Step the job through the service of its type.
	 *
	 * @param Job    $job   Job.
	 * @param string $owner Lease token.
	 * @return array{job: Job, processed: int, busy: bool, retry_after: int|null}
	 */
	private function dispatch( Job $job, string $owner ): array {
		$job_id = $job->id;
		if ( in_array( $job->job_type, DeploymentService::JOB_TYPES, true ) ) {
			$step = $this->deployments()->step( $job_id, $owner );
			return array(
				'job'         => $step['job'],
				'processed'   => $step['processed'],
				'busy'        => $step['busy'],
				// Never taken over: another request holds the job until it releases it or its lease runs out.
				'retry_after' => $step['busy'] ? $this->deployments()->retry_after( $job_id ) : null,
			);
		}
		if ( in_array( $job->job_type, RecoveryService::JOB_TYPES, true ) ) {
			$step = $this->recovery()->step( $job_id, $owner );
			return array(
				'job'         => $step['job'],
				'processed'   => $step['processed'],
				'busy'        => $step['busy'],
				// The caller asks again when the holder's lease runs out, not on a fixed long wait.
				'retry_after' => $step['busy'] ? $this->recovery()->retry_after( $job_id ) : null,
			);
		}

		$step = $this->staging()->step( $job_id, $owner, RequestBudget::kernel() );
		return array(
			'job'         => $this->job( $job_id ),
			'processed'   => $step->processed(),
			'busy'        => $step->is_busy(),
			'retry_after' => null,
		);
	}

	/**
	 * Job store of this site.
	 */
	private function jobs(): JobStore {
		if ( null === $this->jobs ) {
			global $wpdb;
			$this->jobs = WpdbJobStore::for_schema( $wpdb, Installer::for_wpdb( $wpdb )->schema() );
		}
		return $this->jobs;
	}

	/**
	 * Staging service.
	 */
	private function staging(): StagingService {
		return ( $this->staging )();
	}

	/**
	 * Deployment service.
	 */
	private function deployments(): DeploymentService {
		return ( $this->deployments )();
	}

	/**
	 * Recovery service.
	 */
	private function recovery(): RecoveryService {
		return ( $this->recovery )();
	}
}
