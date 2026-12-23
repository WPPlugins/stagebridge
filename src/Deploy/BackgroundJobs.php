<?php
/**
 * A person's permission for one approved job to keep running with the tab closed.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Admin\Access;
use StageBridge\Contracts\BackgroundJobs as Contract;
use StageBridge\Database\Schema;
use StageBridge\Files\SwitchRecovery;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\MergesMetrics;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobEnds;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\WordPress\BackgroundRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Records, stops and reports grants. A grant is JSON in the background
 * column of its job's row in StageBridge's jobs table (schema version 10),
 * never in the options table, so wp-admin/options.php and the options API
 * cannot reach it, and it goes when its job's row goes. A grant is bound to
 * the job's operation and type and to the person who allowed it: their ID,
 * login and a keyed hash of their password hash and login, the job, the
 * operation and the grant's times, so a new password, a new login or new
 * salts all end it, and a grant copied to another job or given other times
 * never steps. It also records which site it was made on and when it
 * expires.
 *
 * Only this class writes the column, and every write is a compare and set
 * against the exact bytes just read, so no request ever replaces a change
 * another request made in between: the writer reads again and recomputes. A
 * job's own saves (the job store and the packed writer) name the columns
 * they write and never this one. Reads use direct SQL, and no object cache
 * holds the column. ANY_OPTION, autoloaded, is '1' while any grant is
 * allowed or paused and '0' otherwise, so sites with no background job pay
 * no query for it.
 *
 * Only a person with both capabilities allows or stops a grant. stop_all()
 * needs no user: it only takes permission away, and deactivation may run
 * from WP-CLI.
 *
 * continue_job() is the only way a background request steps a job. It runs
 * with no user, checks the grant, the job, the site and the approver again
 * on every call, and steps the job through the same JobStepper, job lease,
 * cursor and budgets as the browser, as the approver. It never plans,
 * approves, resolves, starts, cancels or changes the scope of a job: a
 * source fence test keeps those calls out of this file. Its own writes to a
 * grant never replace a person's stop or a new permission: they apply only
 * to the allowed grant they were worked out from.
 *
 * @phpstan-import-type State from Contract
 * @phpstan-import-type Outcome from Contract
 * @phpstan-type Grant array{v: int, job_id: int, operation_id: string, job_type: string, user_id: int, login: string, credential: string, site: string, allowed_at: int, expires_at: int, state: string, reason: string, steps: int, no_progress: int, cap: float, clean_runs: int, running_since: int, last_step_at: int, last_outcome: string, last_error: string, ended_by: string, signature: string}
 */
final class BackgroundJobs implements Contract {

	/**
	 * Option name a grant had before schema version 10, before the job ID. Nothing reads or writes such an option
	 * now: the upgrade to version 10 and uninstall remove any left, and GrantGuard keeps the options API from them.
	 */
	public const GRANT_PREFIX = GrantGuard::PREFIX;

	/**
	 * Filter of how many seconds a grant lasts.
	 */
	public const GRANT_FILTER = 'stagebridge_background_grant_seconds';

	/**
	 * Seconds a grant lasts: 72 hours.
	 */
	public const GRANT_SECONDS = 259200;

	/**
	 * Format of the stored grant.
	 */
	public const FORMAT = 1;

	/**
	 * Job metric noted when the job ends: how many steps ran in the background.
	 */
	public const METRIC_STEPS = 'background';

	/**
	 * Job metric noted when the job ends: whether its last step ran in the background or in the browser.
	 */
	public const METRIC_ENDED_BY = 'background_ended_by';

	/**
	 * Lease every background step holds: one background step at a time on this site.
	 */
	public const RUNNER_LEASE = 'cron:bgjobs';

	/**
	 * Lease an open tab renews on every step, before the job ID: the background yields while it runs.
	 */
	public const DRIVER_LEASE = 'driver:job:';

	/**
	 * Seconds a tab's driver lease lasts: longer than the browser's longest wait between steps.
	 */
	public const DRIVER_SECONDS = 45;

	/**
	 * Lease key prefix of the mark the handover route leaves for the step of that tab still running.
	 */
	private const HANDED_LEASE = 'handed:job:';

	/**
	 * Seconds the handover mark lasts, longer than any step.
	 */
	private const HANDED_SECONDS = 300;

	/**
	 * Fewest seconds a run's cap is halved to.
	 */
	public const MIN_CAP = 5.0;

	/**
	 * Seconds a run may outlive its cap before it counts as killed; the runner lease outlives it as long.
	 */
	public const GRACE_SECONDS = 30;

	/**
	 * Most seconds the runner lease lasts.
	 */
	public const MAX_LEASE_SECONDS = 120;

	/**
	 * Runs in a row with progress after which the cap grows.
	 */
	public const CLEAN_RUNS = 5;

	/**
	 * How much the cap grows after CLEAN_RUNS runs in a row with progress.
	 */
	public const GROWTH = 1.25;

	/**
	 * Runs in a row without progress after which the run pauses as stalled, as many as the browser's host retries.
	 */
	public const STALL_RUNS = 6;

	/**
	 * Share of the memory limit a run works within.
	 */
	public const MEMORY_SHARE = 0.6;

	/**
	 * Job types that may run in the background: pulls and pushes, premium updates, undo and a full backup made on its own.
	 *
	 * Full restore replaces the users and options tables and sets its own budget, the resets and staging jobs
	 * stay with the person, and a staging update has no step of its own.
	 */
	public const ELIGIBLE = array( DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, Rollback::JOB_TYPE, RestorePoints::JOB_CREATE );

	/**
	 * Job statuses after which no work runs.
	 */
	private const ENDED_STATUSES = JobEnds::STATUSES;

	/**
	 * Grant states.
	 */
	private const STATES = array( self::STATE_ALLOWED, self::STATE_PAUSED, self::STATE_STOPPED, self::STATE_ENDED );

	/**
	 * Compare and set attempts before a write gives up.
	 */
	private const ATTEMPTS = 10;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Jobs.
	 *
	 * @var JobStore
	 */
	private $jobs;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Steps a job, the same way as for the browser.
	 *
	 * @var JobStepper
	 */
	private $stepper;

	/**
	 * The jobs table of this site, whose background column holds the grants.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * ID of the job a background step in this request is stepping, or 0. Shared by every instance: the job
	 * stores tell the plugin's own instance of a job's end, and the run that stepped it settles it itself.
	 *
	 * @var int
	 */
	private static $stepping = 0;

	/**
	 * Constructor.
	 *
	 * @param \wpdb        $wpdb    Database of this site.
	 * @param JobStore     $jobs    Jobs.
	 * @param Clock        $clock   Clock.
	 * @param LeaseManager $leases  Leases.
	 * @param JobStepper   $stepper Steps a job.
	 */
	public function __construct( \wpdb $wpdb, JobStore $jobs, Clock $clock, LeaseManager $leases, JobStepper $stepper ) {
		$this->wpdb    = $wpdb;
		$this->jobs    = $jobs;
		$this->clock   = $clock;
		$this->leases  = $leases;
		$this->stepper = $stepper;
		$this->table   = ( new Schema( $wpdb->prefix, '' ) )->table( 'jobs' );
	}

	/**
	 * Let a job run in the background for the current user.
	 *
	 * @param int $job_id Job ID.
	 * @return State
	 * @throws Refusal When the person, the runner or the job cannot have a grant.
	 */
	public function allow( int $job_id ): array {
		self::require_person();
		if ( true !== (bool) apply_filters( 'stagebridge_background_runner', false ) ) {
			throw new Refusal( __( 'This site cannot run jobs in the background, so this job runs only while its StageBridge page is open.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$job = $this->jobs->find( $job_id );
		if ( null === $job ) {
			throw new Refusal( __( 'This job does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! in_array( $job->job_type, self::ELIGIBLE, true ) ) {
			throw new Refusal( __( 'This kind of job runs only while its StageBridge page is open.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( RestorePoints::JOB_CREATE === $job->job_type && ! empty( $job->scope['parent'] ) ) {
			throw new Refusal( __( 'This full backup is part of a restore and runs only inside it.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( JobStatus::READY !== $job->status && JobStatus::RUNNING !== $job->status ) {
			throw new Refusal( __( 'Only a job that was approved and has not finished can run in the background.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! empty( get_option( SwitchRecovery::ATTENTION ) ) ) {
			throw new Refusal( __( 'Package recovery needs administrator attention.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$user  = wp_get_current_user();
		$now   = (int) $this->clock->now();
		$fresh = array(
			'v'             => self::FORMAT,
			'job_id'        => $job->id,
			'operation_id'  => $job->operation_id,
			'job_type'      => $job->job_type,
			'user_id'       => (int) $user->ID,
			'login'         => (string) $user->user_login,
			'credential'    => '',
			'site'          => self::site(),
			'allowed_at'    => $now,
			'expires_at'    => $now + self::grant_seconds(),
			'state'         => self::STATE_ALLOWED,
			'reason'        => '',
			'steps'         => 0,
			'no_progress'   => 0,
			'cap'           => (float) BackgroundCheck::WALL_SECONDS,
			'clean_runs'    => 0,
			'running_since' => 0,
			'last_step_at'  => 0,
			'last_outcome'  => '',
			'last_error'    => '',
			'ended_by'      => '',
			'signature'     => '',
		);
		// Bound to this job, its operation and these times: a grant copied to another job or given other times fails it.
		$fresh['credential'] = self::credential( $user, $fresh );
		list( $grant )       = $this->write(
			$job->id,
			static function ( ?array $old ) use ( $fresh ): array {
				if ( null !== $old && $old['operation_id'] === $fresh['operation_id'] ) {
					// Allowed again: what already ran in the background still counts, a step running now is still
					// seen, and the cap this host earned is kept. Runs without progress are counted afresh.
					foreach ( array( 'steps', 'last_step_at', 'last_outcome', 'running_since', 'cap', 'clean_runs' ) as $kept ) {
						$fresh[ $kept ] = $old[ $kept ];
					}
				}
				return $fresh;
			}
		);
		if ( null === $grant ) {
			// The job's row went away after it was read, and a grant only lives in that row.
			throw new Refusal( __( 'This job does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		update_option( self::ANY_OPTION, '1', true );
		$state = self::view( $grant, $job );
		do_action( 'stagebridge_background_changed', $job->id, $state, 'allowed' );
		return $state;
	}

	/**
	 * Stop running a job in the background. The job keeps its status.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $reason Short key saying why.
	 * @return State
	 * @throws Refusal When the current user lacks either capability, or the job has no grant.
	 */
	public function stop( int $job_id, string $reason ): array {
		self::require_person();
		list( $grant, $written ) = $this->write( $job_id, self::stopping( self::reason( $reason ) ) );
		if ( null === $grant ) {
			throw new Refusal( __( 'This job is not running in the background.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( $written ) {
			$this->refresh_any();
		}
		$state = self::view( $grant, $this->jobs->find( $job_id ) );
		if ( $written ) {
			do_action( 'stagebridge_background_changed', $job_id, $state, 'stopped' );
		}
		return $state;
	}

	/**
	 * Stop every grant that is allowed or paused. Needs no user: it only takes permission away.
	 *
	 * The grant of a job that has ended is removed instead. A stopped or ended grant of a job that is still
	 * open stays until the job ends. A grant that keeps changing under it is left as it is, so the others are
	 * still stopped and a deactivation never fails here.
	 *
	 * @param string $reason Short key saying why.
	 * @return int Grants stopped.
	 */
	public function stop_all( string $reason ): int {
		$stopping = self::stopping( self::reason( $reason ) );
		$stopped  = array();
		foreach ( $this->grants() as $job_id => $grant ) {
			$job = $this->jobs->find( $job_id );
			if ( null === $job || in_array( $job->status, self::ENDED_STATUSES, true ) ) {
				$this->remove( $job_id );
				continue;
			}
			if ( self::STATE_ALLOWED !== $grant['state'] && self::STATE_PAUSED !== $grant['state'] ) {
				continue;
			}
			try {
				list( $after, $written ) = $this->write( $job_id, $stopping );
			} catch ( \LogicException $e ) {
				continue;
			}
			if ( $written && null !== $after ) {
				$stopped[ $job_id ] = $after;
			}
		}
		$this->refresh_any();
		foreach ( $stopped as $job_id => $grant ) {
			do_action( 'stagebridge_background_changed', $job_id, self::view( $grant, $this->jobs->find( $job_id ) ), 'stopped' );
		}
		return count( $stopped );
	}

	/**
	 * Where a job's background running stands, or null when it has no grant.
	 *
	 * @param int $job_id Job ID.
	 * @return State|null
	 */
	public function state( int $job_id ): ?array {
		$row   = $this->row( $job_id );
		$grant = null === $row ? null : self::decode( $row['value'], $job_id );
		return null === $grant ? null : self::view( $grant, $this->jobs->find( $job_id ) );
	}

	/**
	 * Grants that are allowed, paused or stopped, of jobs that have not finished, newest first.
	 *
	 * @return list<State>
	 */
	public function open(): array {
		$open = array();
		foreach ( $this->grants() as $job_id => $grant ) {
			if ( self::STATE_ENDED === $grant['state'] ) {
				continue;
			}
			$job = $this->jobs->find( $job_id );
			if ( null === $job || self::finished( $job ) ) {
				continue;
			}
			$open[] = self::view( $grant, $job );
		}
		usort(
			$open,
			static function ( array $a, array $b ): int {
				return array( $b['allowed_at'], $b['job_id'] ) <=> array( $a['allowed_at'], $a['job_id'] );
			}
		);
		return $open;
	}

	/**
	 * The open StageBridge tab with this coordinator token is closing: free its driver lease. Only the tab's own
	 * token frees it, and listeners hear of it only while the job is allowed.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $driver The tab's coordinator token.
	 * @return State
	 * @throws Refusal When the current user lacks either capability, or the job has no grant.
	 */
	public function handover( int $job_id, string $driver ): array {
		self::require_person();
		$this->leases->release( self::DRIVER_LEASE . $job_id, $driver );
		try {
			// A step still holds the job: mark that this tab handed over, so that step reports it again when it
			// ends (stepped()). With no step running the background takes over now and no mark is left.
			if ( $this->leases->seconds_left( 'job:' . $job_id ) > 0 ) {
				$this->leases->acquire( self::handed( $job_id, $driver ), $driver, self::HANDED_SECONDS, $job_id );
			}
		} catch ( \InvalidArgumentException $e ) {
			// The handover goes on without the mark: the background then waits for its retry.
			unset( $e );
		}
		$state = $this->state( $job_id );
		if ( null === $state ) {
			throw new Refusal( __( 'This job is not running in the background.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( self::STATE_ALLOWED === $state['state'] ) {
			do_action( 'stagebridge_background_changed', $job_id, $state, 'handover' );
		}
		return $state;
	}

	/**
	 * An open tab steps the job: while the job is allowed to run in the background, hold driver:job:{id} for
	 * DRIVER_SECONDS under the tab's coordinator token, so the background yields to it. Called by the step route,
	 * which checked the person and the nonce. A lease another tab holds is left to it. With no grant allowed or
	 * paused on the site this reads nothing beyond an autoloaded option.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $driver The tab's coordinator token.
	 * @return bool Whether this tab now holds the driver lease.
	 */
	public function drive( int $job_id, string $driver ): bool {
		if ( '1' !== get_option( self::ANY_OPTION ) || ! Access::can_manage() ) {
			return false;
		}
		$row   = $this->row( $job_id );
		$grant = null === $row ? null : self::decode( $row['value'], $job_id );
		if ( null === $grant || self::STATE_ALLOWED !== $grant['state'] ) {
			return false;
		}
		try {
			// A tab that steps again is back: a handover it reported before no longer stands.
			$this->leases->release( self::handed( $job_id, $driver ), $driver );
			return $this->leases->acquire( self::DRIVER_LEASE . $job_id, $driver, self::DRIVER_SECONDS, $job_id );
		} catch ( \InvalidArgumentException $e ) {
			// An advisory lease: the step goes on without it.
			return false;
		}
	}

	/**
	 * An open tab's step that held the driver lease when it began has ended, and the job is still open. When the
	 * tab's beacon handed the job over while this step still held it, the handover's own try found the job busy
	 * and waits for WP-Cron. Report the handover again now that the step let go, so the background takes over at
	 * once (design section 2.2). Only the handover route's mark for this tab counts, never a driver lease that ran
	 * out during a long step of a tab that stays. Called by the step route, never after a package switch, whose
	 * request ends at its first rename.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $driver The tab's coordinator token.
	 */
	public function stepped( int $job_id, string $driver ): void {
		try {
			$mark = self::handed( $job_id, $driver );
		} catch ( \InvalidArgumentException $e ) {
			return;
		}
		if ( $this->leases->seconds_left( $mark ) <= 0 || $this->leases->seconds_left( self::DRIVER_LEASE . $job_id ) > 0 ) {
			return;
		}
		$this->leases->release( $mark, $driver );
		$state = $this->state( $job_id );
		if ( null !== $state && self::STATE_ALLOWED === $state['state'] ) {
			do_action( 'stagebridge_background_changed', $job_id, $state, 'handover' );
		}
	}

	/**
	 * Key of the mark the handover route leaves for one tab of one job.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $driver The tab's coordinator token.
	 * @throws \InvalidArgumentException When the token would make the key too long.
	 */
	private static function handed( int $job_id, string $driver ): string {
		$key = self::HANDED_LEASE . $job_id . ':' . $driver;
		if ( strlen( $key ) > 191 ) {
			throw new \InvalidArgumentException( 'Coordinator tokens are short.' );
		}
		return $key;
	}

	/**
	 * What the progress of a job says about its background running: null, or the state of a grant that is
	 * allowed or paused, its reason and when the background last stepped it. Reads nothing beyond an autoloaded
	 * option while no grant on the site is allowed or paused.
	 *
	 * @param Job $job Job.
	 * @return array{state: string, reason: string, last_step_at: int}|null
	 */
	public function brief( Job $job ): ?array {
		if ( ! in_array( $job->job_type, self::ELIGIBLE, true ) || '1' !== get_option( self::ANY_OPTION ) ) {
			return null;
		}
		$row   = $this->row( $job->id );
		$grant = null === $row ? null : self::decode( $row['value'], $job->id );
		if ( null === $grant || ( self::STATE_ALLOWED !== $grant['state'] && self::STATE_PAUSED !== $grant['state'] ) ) {
			return null;
		}
		return array(
			'state'        => $grant['state'],
			'reason'       => $grant['reason'],
			'last_step_at' => $grant['last_step_at'],
		);
	}

	/**
	 * Whether a job the job store reports as ended may have a grant to settle here: one of the ELIGIBLE types,
	 * not the job a background step in this request is stepping, and some grant on the site allowed or paused.
	 * Reads nothing beyond an autoloaded option, so a site with no grant pays nothing for a job's end.
	 *
	 * @param Job $job Job the store writes.
	 */
	public static function may_settle( Job $job ): bool {
		return in_array( $job->status, self::ENDED_STATUSES, true )
			&& in_array( $job->job_type, self::ELIGIBLE, true )
			&& self::$stepping !== $job->id
			&& '1' === get_option( self::ANY_OPTION );
	}

	/**
	 * Before the job store writes a job that ended outside a background step (an open tab's step, a cancel or
	 * a failure): if its grant counted background steps, note them on the job, so its own write carries them
	 * and History says it ran partly in the background. A job that never ran in the background gets nothing.
	 *
	 * @param Job $job Job the store is about to write.
	 */
	public function note_steps( Job $job ): void {
		if ( ! self::may_settle( $job ) ) {
			return;
		}
		$row   = $this->row( $job->id );
		$grant = null === $row ? null : self::decode( $row['value'], $job->id );
		if ( null === $grant || $grant['steps'] < 1 || $grant['operation_id'] !== $job->operation_id ) {
			return;
		}
		$job->metrics[ self::METRIC_STEPS ]    = $grant['steps'];
		$job->metrics[ self::METRIC_ENDED_BY ] = 'browser';
	}

	/**
	 * After the job store wrote a job that ended outside a background step: remove its grant, keep ANY_OPTION
	 * right, and tell listeners 'ended' while the grant was allowed or paused. A stopped grant was already let
	 * go, so it is removed without telling anyone again, as continue_job() does. Nothing waits for a background
	 * request that may never come, and the next one finds no grant.
	 *
	 * @param Job $job Job as the store wrote it.
	 */
	public function settle( Job $job ): void {
		if ( ! self::may_settle( $job ) ) {
			return;
		}
		$row = $this->row( $job->id );
		if ( null === $row ) {
			return;
		}
		$grant   = self::decode( $row['value'], $job->id );
		$removed = $this->remove( $job->id );
		$this->refresh_any();
		if ( ! $removed || null === $grant || ( self::STATE_ALLOWED !== $grant['state'] && self::STATE_PAUSED !== $grant['state'] ) ) {
			// Another request removed it first and told listeners, or nobody needs telling.
			return;
		}
		do_action( 'stagebridge_background_changed', $job->id, self::view( self::ended( $grant, 'browser' ), $job ), 'ended' );
	}

	/**
	 * Run one step of an allowed job, in a request with no user, as the person who allowed it.
	 *
	 * The checks run in the order of design section 1.4, each before anything is changed: a signed in user,
	 * the grant, the job's status and identity, the runner, expiry, the site, a pending staging safety
	 * refresh, a package switch that needs attention, another background request, an open tab, a run the
	 * host killed, and the approver. Only then does the step run, through JobStepper, as the approver and
	 * within the run's cap. A check that needs a person pauses the grant; only allow() clears a pause.
	 *
	 * @param int           $job_id        Job ID.
	 * @param float|null    $seconds       Most seconds of work, or null for the run's cap.
	 * @param callable|null $before_switch Called once a package switch is about to make its first rename.
	 * @return Outcome
	 */
	public function continue_job( int $job_id, ?float $seconds = null, ?callable $before_switch = null ): array {
		if ( is_user_logged_in() ) {
			return self::outcome( self::OUTCOME_NOT_SYSTEM, $job_id, null );
		}
		// From here on the whole request is background work, also once the approver is the current user.
		BackgroundRequest::runner();

		$row   = $this->row( $job_id );
		$grant = null === $row ? null : self::decode( $row['value'], $job_id );
		$job   = $this->jobs->find( $job_id );
		$ended = null === $job || self::finished( $job );
		if ( null === $grant || self::STATE_ALLOWED !== $grant['state'] ) {
			// A grant that may not run is removed once its job ended, also with cached pages left: a tab clears them.
			if ( null !== $row && ( null === $job || in_array( $job->status, self::ENDED_STATUSES, true ) ) ) {
				$this->remove( $job_id );
				$this->refresh_any();
			}
			return self::outcome( self::OUTCOME_NOT_ALLOWED, $job_id, $job );
		}
		if ( null === $job || $ended ) {
			// The job ended in the browser, or was removed.
			return $this->end( $grant, $job, 'browser', 0 );
		}

		$reason = $this->refusal( $grant, $job );
		if ( '' !== $reason ) {
			return $this->pause( $grant, $job, $reason );
		}
		if ( SafetyRefresher::running_build() !== get_option( SafetyRefresher::BUILD_OPTION ) ) {
			// Plugin::refresh_staging_safety() runs on the next admin page a person opens: wait for it.
			return self::outcome( self::OUTCOME_WAITING, $job_id, $job, self::REASON_UPDATE_PENDING, true );
		}
		if ( ! empty( get_option( SwitchRecovery::ATTENTION ) ) ) {
			return $this->pause( $grant, $job, self::REASON_ATTENTION );
		}

		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( self::RUNNER_LEASE, $owner, self::lease_ttl( $grant['cap'] ) ) ) {
			return self::outcome( self::OUTCOME_LOCKED, $job_id, $job, '', true, max( 1, $this->leases->retry_after( self::RUNNER_LEASE ) ) );
		}
		try {
			return $this->run( $grant, $job, $seconds, $before_switch );
		} finally {
			wp_set_current_user( 0 );
			$this->leases->release( self::RUNNER_LEASE, $owner );
		}
	}

	/**
	 * Whether a job has ended and has nothing left to do: a pull or Undo into live that ended still clears the
	 * cached copies of its pages over further steps (LiveCache), and no tab steps it on once it ended.
	 *
	 * @param Job $job Job.
	 */
	private static function finished( Job $job ): bool {
		return in_array( $job->status, self::ENDED_STATUSES, true ) && ! LiveCache::pending( $job );
	}

	/**
	 * Whether a job has ended and only clears the cached copies of its pages: the steps that are left plan,
	 * approve, resolve and write nothing on the site but those cache entries.
	 *
	 * @param Job $job Job.
	 */
	private static function clearing( Job $job ): bool {
		return ( JobStatus::COMPLETED === $job->status || JobStatus::PARTIAL === $job->status ) && LiveCache::pending( $job );
	}

	/**
	 * The hard reason an allowed grant may not step its job before anything else is checked, or ''.
	 *
	 * @param array<string, mixed> $grant Allowed grant.
	 * @param Job                  $job   Its job, not ended.
	 * @phpstan-param Grant $grant
	 */
	private function refusal( array $grant, Job $job ): string {
		if ( JobStatus::READY !== $job->status && JobStatus::RUNNING !== $job->status && ! self::clearing( $job ) ) {
			// Planning, review or any later state that waits for a person: never stepped in the background.
			return self::REASON_REVIEW;
		}
		if ( $grant['operation_id'] !== $job->operation_id || $grant['job_type'] !== $job->job_type || ! in_array( $job->job_type, self::ELIGIBLE, true ) ) {
			return self::REASON_REFUSED;
		}
		if ( RestorePoints::JOB_CREATE === $job->job_type && ! empty( $job->scope['parent'] ) ) {
			return self::REASON_REFUSED;
		}
		if ( true !== (bool) apply_filters( 'stagebridge_background_runner', false ) ) {
			return self::REASON_NO_RUNNER;
		}
		if ( self::expired( $grant, (int) $this->clock->now() ) ) {
			return self::REASON_EXPIRED;
		}
		if ( ! hash_equals( self::site(), $grant['site'] ) ) {
			// The jobs table was copied with the grant, to a clone or a new host.
			return self::REASON_SITE_CHANGED;
		}
		return '';
	}

	/**
	 * Under the runner lease: yield to an open tab, count a run the host killed, check the approver, and step.
	 *
	 * @param array<string, mixed> $grant         Allowed grant.
	 * @param Job                  $job           Its job, ready or running.
	 * @param float|null           $seconds       Most seconds of work, or null for the cap.
	 * @param callable|null        $before_switch Called before a package switch's first rename.
	 * @phpstan-param Grant $grant
	 * @return Outcome
	 */
	private function run( array $grant, Job $job, ?float $seconds, ?callable $before_switch ): array {
		$driver = $this->leases->seconds_left( self::DRIVER_LEASE . $job->id );
		if ( $driver > 0 ) {
			// A tab drives this job: it always goes first. A tab that closed without a word frees it within 45 s.
			return self::outcome( self::OUTCOME_BROWSER, $job->id, $job, '', true, $driver );
		}

		$now = (int) $this->clock->now();
		if ( self::killed( $grant, $now ) ) {
			// The last run started, held the runner lease until it ran out and never finished: the host stopped it.
			$killed = $this->update(
				$grant,
				static function ( array $old ): array {
					return self::after_kill( $old );
				}
			);
			if ( null === $killed ) {
				return $this->changed( $job );
			}
			$grant = $killed;
			if ( self::STATE_PAUSED === $grant['state'] ) {
				return $this->paused( $grant, $job );
			}
		}

		$reason = self::approver( $grant );
		if ( '' !== $reason ) {
			wp_set_current_user( 0 );
			return $this->pause( $grant, $job, $reason );
		}

		$running = $this->update(
			$grant,
			static function ( array $old ) use ( $now ): array {
				$old['running_since'] = $now;
				return $old;
			}
		);
		if ( null === $running ) {
			wp_set_current_user( 0 );
			return $this->changed( $job );
		}
		return $this->step( $running, $job, $seconds, $before_switch );
	}

	/**
	 * Make the approver the current user if they still exist under the same login, have the same password,
	 * login and salts, the grant is still the one they allowed (for this job and operation, with the same
	 * times) and they have both capabilities. Returns the reason to pause otherwise, or ''.
	 *
	 * The credential is checked on the user record before they become the current user, so a grant copied or
	 * changed past allow() pauses before any set_current_user listener or capability filter runs as them.
	 *
	 * @param array<string, mixed> $grant Allowed grant.
	 * @phpstan-param Grant $grant
	 */
	private static function approver( array $grant ): string {
		// Read fresh: another request may have renamed, demoted or removed them, or changed their password.
		clean_user_cache( $grant['user_id'] );
		$user = get_userdata( $grant['user_id'] );
		if ( ! $user instanceof \WP_User || (string) $user->user_login !== $grant['login'] ) {
			return self::REASON_ACCESS_LOST;
		}
		if ( ! hash_equals( self::credential( $user, $grant ), $grant['credential'] ) ) {
			// A new password, login or salts, a grant changed or copied past allow(), or one made before the credential named its job.
			return self::REASON_CREDENTIALS_CHANGED;
		}
		// Both capabilities on the user record first, so no set_current_user listener or capability filter ever
		// runs as someone who lost either. user_can() is current_user_can() for that user, multisite included.
		if ( ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
			return self::REASON_ACCESS_LOST;
		}
		wp_set_current_user( $user->ID );
		// Again as the current user, for a filter that reads the current user rather than the one it is given.
		if ( ! Access::can_manage() ) {
			return self::REASON_ACCESS_LOST;
		}
		return '';
	}

	/**
	 * Step the job once, as the approver, within the run's cap, watched for a fatal error.
	 *
	 * @param array<string, mixed> $running       Grant as written with running_since.
	 * @param Job                  $job           Job.
	 * @param float|null           $seconds       Most seconds of work, or null for the cap.
	 * @param callable|null        $before_switch Called before a package switch's first rename.
	 * @phpstan-param Grant $running
	 * @return Outcome
	 */
	private function step( array $running, Job $job, ?float $seconds, ?callable $before_switch ): array {
		$now = (int) $this->clock->now();
		BackgroundFatal::watch( $this->wpdb, $this->table, $job->id, (string) wp_json_encode( $running ), self::after_error( $running, '', $now ) );
		$budget = self::budget( self::run_seconds( $seconds, $running['cap'] ), microtime( true ), (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) );
		add_filter( 'stagebridge_request_budget', $budget, PHP_INT_MAX );
		$before = '';
		$step   = null;
		$thrown = null;
		try {
			$before = $this->stepper->signature( $job );
			// This run settles the job if the step ends it, below: the end the job store reports is not for settle().
			self::$stepping = $job->id;
			// A new token for every step: a tab or another request holding the job lease makes this one wait.
			$step = $this->stepper->step_job( $job, Uuid::v4(), $this->switching( $running, $before_switch ) );
		} catch ( \Throwable $e ) {
			$thrown = $e;
		} finally {
			self::$stepping = 0;
			remove_filter( 'stagebridge_request_budget', $budget, PHP_INT_MAX );
			BackgroundFatal::clear();
			wp_set_current_user( 0 );
		}

		if ( null === $step ) {
			return $this->failed( $running, $job, $thrown );
		}
		$after = $step['job'];
		if ( $step['busy'] ) {
			// Another request holds the job: no run of this one, and no failure.
			$busy = $this->update(
				$running,
				static function ( array $old ): array {
					$old['running_since'] = 0;
					$old['last_outcome']  = self::OUTCOME_BUSY;
					return $old;
				}
			);
			return null === $busy ? $this->changed( $after ) : self::outcome( self::OUTCOME_BUSY, $job->id, $after, '', true, max( 1, (int) $step['retry_after'] ) );
		}
		if ( $step['switched'] ) {
			// The grant noted this step before the first rename. The request ends now, with nothing more written.
			return self::outcome( self::OUTCOME_SWITCHED, $job->id, $after, '', true, 0, $step['processed'] );
		}

		try {
			$signature = $this->stepper->signature( $after );
		} catch ( \Throwable $e ) {
			// The job could not be read back: no proof of progress, so this counts like an error.
			return $this->failed( $running, $after, $e );
		}
		$now      = (int) $this->clock->now();
		$progress = $signature !== $before;
		if ( self::finished( $after ) ) {
			return $this->end( self::after_run( $running, $progress, $now ), $after, 'background', $step['processed'] );
		}
		// Ended with cached pages still to clear: the next runs step it on until they are cleared, then end it.
		$waits   = JobStatus::READY !== $after->status && JobStatus::RUNNING !== $after->status && ! self::clearing( $after );
		$written = $this->update(
			$running,
			static function ( array $old ) use ( $progress, $now, $waits, $signature ): array {
				$old              = self::after_run( $old, $progress, $now );
				$old['signature'] = $signature;
				// A job that now waits for a person, such as a review in a later version, is never stepped on.
				return $waits ? self::pausing( $old, self::REASON_REVIEW, '' ) : $old;
			}
		);
		if ( null === $written ) {
			return $this->changed( $after );
		}
		if ( self::STATE_PAUSED === $written['state'] ) {
			return $this->paused( $written, $after, $step['processed'] );
		}
		return self::outcome( self::OUTCOME_STEPPED, $job->id, $after, '', true, 0, $step['processed'] );
	}

	/**
	 * The before_switch JobStepper calls before a package switch's first rename: note the step on the grant,
	 * so it is counted even though the request ends after the switch, then call the runner's.
	 *
	 * @param array<string, mixed> $running       Grant as written with running_since.
	 * @param callable|null        $before_switch The runner's before_switch.
	 * @phpstan-param Grant $running
	 */
	private function switching( array $running, ?callable $before_switch ): callable {
		return function () use ( $running, $before_switch ): void {
			$now      = (int) $this->clock->now();
			$switched = $this->update(
				$running,
				static function ( array $old ) use ( $now ): array {
					$old                 = self::after_run( $old, true, $now );
					$old['last_outcome'] = self::OUTCOME_SWITCHED;
					return $old;
				}
			);
			if ( null !== $switched ) {
				BackgroundFatal::rebase( (string) wp_json_encode( $switched ), self::after_error( $switched, '', $now ) );
			}
			if ( null !== $before_switch ) {
				$before_switch();
			}
		};
	}

	/**
	 * Note a step that threw. A refusal pauses the run and keeps the message; anything else, a brief database
	 * problem included, is an error the runner tries again, and the sixth run in a row without progress pauses.
	 *
	 * @param array<string, mixed> $running Grant as written with running_since.
	 * @param Job                  $job     Job as read before the step.
	 * @param \Throwable|null      $thrown  What the step threw.
	 * @phpstan-param Grant $running
	 * @return Outcome
	 */
	private function failed( array $running, Job $job, ?\Throwable $thrown ): array {
		$message = null === $thrown ? 'The step returned nothing.' : $thrown->getMessage();
		// Only a Refusal is a refusal. Anything else, a LogicException included, is a failure the runner retries.
		$refused = $thrown instanceof Refusal && Refusal::RETRY !== $thrown->status();
		if ( $refused ) {
			return $this->pause( $running, $job, self::REASON_REFUSED, $message );
		}
		$now     = (int) $this->clock->now();
		$written = $this->update(
			$running,
			static function ( array $old ) use ( $message, $now ): array {
				return self::after_error( $old, $message, $now );
			}
		);
		if ( null === $written ) {
			return $this->changed( $job );
		}
		if ( self::STATE_PAUSED === $written['state'] ) {
			return $this->paused( $written, $job );
		}
		return self::outcome( self::OUTCOME_ERROR, $job->id, $job, '', true );
	}

	/**
	 * Pause an allowed grant for a reason only a person can clear, unless a person changed it first.
	 *
	 * @param array<string, mixed> $grant  Allowed grant as read.
	 * @param Job                  $job    Its job.
	 * @param string               $reason Hard reason.
	 * @param string               $error  Message to keep, or ''.
	 * @phpstan-param Grant $grant
	 * @return Outcome
	 */
	private function pause( array $grant, Job $job, string $reason, string $error = '' ): array {
		$paused = $this->update(
			$grant,
			static function ( array $old ) use ( $reason, $error ): array {
				return self::pausing( $old, $reason, $error );
			},
			true
		);
		return null === $paused ? $this->changed( $job ) : $this->paused( $paused, $job );
	}

	/**
	 * Tell listeners a grant was paused, and say so.
	 *
	 * @param array<string, mixed> $paused    Grant as written, paused.
	 * @param Job                  $job       Its job.
	 * @param int                  $processed Items the run processed.
	 * @phpstan-param Grant $paused
	 * @return Outcome
	 */
	private function paused( array $paused, Job $job, int $processed = 0 ): array {
		do_action( 'stagebridge_background_changed', $job->id, self::view( $paused, $job ), 'paused' );
		return self::outcome( self::OUTCOME_PAUSED, $job->id, $job, $paused['reason'], false, 0, $processed );
	}

	/**
	 * End the background run of a job that ended or no longer exists: remove the grant, note on the job how
	 * many steps ran in the background, and tell listeners.
	 *
	 * @param array<string, mixed> $grant     Grant, with this run's step counted.
	 * @param Job|null             $job       The ended job, or null when it no longer exists.
	 * @param string               $by        background or browser: where its last step ran.
	 * @param int                  $processed Items the run processed.
	 * @phpstan-param Grant $grant
	 * @return Outcome
	 */
	private function end( array $grant, ?Job $job, string $by, int $processed ): array {
		$grant   = self::ended( $grant, $by );
		$removed = $this->remove( $grant['job_id'] );
		$this->refresh_any();
		if ( null !== $job && $grant['steps'] > 0 && $this->jobs instanceof MergesMetrics ) {
			$this->jobs->merge_metrics(
				$job->id,
				array(
					self::METRIC_STEPS    => $grant['steps'],
					self::METRIC_ENDED_BY => $by,
				),
				$job->status
			);
		}
		if ( $removed ) {
			// A request that removed the grant first, such as the tab's write of the job's end, told listeners.
			do_action( 'stagebridge_background_changed', $grant['job_id'], self::view( $grant, $job ), 'ended' );
		}
		return self::outcome( self::OUTCOME_ENDED, $grant['job_id'], $job, '', false, 0, $processed );
	}

	/**
	 * A grant as it reads once its job ended.
	 *
	 * @param array<string, mixed> $grant Grant.
	 * @param string               $by    background or browser: where the job's last step ran.
	 * @phpstan-param Grant $grant
	 * @return Grant
	 */
	private static function ended( array $grant, string $by ): array {
		$grant['state']         = self::STATE_ENDED;
		$grant['reason']        = '';
		$grant['ended_by']      = $by;
		$grant['running_since'] = 0;
		$grant['last_outcome']  = self::OUTCOME_ENDED;
		return $grant;
	}

	/**
	 * What to say when a person or another request changed the grant before this request could write it.
	 *
	 * @param Job $job Job.
	 * @return Outcome
	 */
	private function changed( Job $job ): array {
		$row   = $this->row( $job->id );
		$grant = null === $row ? null : self::decode( $row['value'], $job->id );
		if ( null !== $grant && self::STATE_PAUSED === $grant['state'] ) {
			return self::outcome( self::OUTCOME_PAUSED, $job->id, $job, $grant['reason'] );
		}
		return self::outcome( self::OUTCOME_NOT_ALLOWED, $job->id, $job );
	}

	/**
	 * A background write: change the grant only while it is still allowed for the same operation, so a
	 * person's stop or pause is never replaced. A pause also needs the very permission it was worked out
	 * from: a person who allowed the job again meanwhile is checked afresh by the next run.
	 *
	 * @param array<string, mixed>   $read   Allowed grant this request read.
	 * @param callable(Grant): Grant $change New grant from the current one.
	 * @param bool                   $same   Whether it applies only to the same permission: approver and time.
	 * @phpstan-param Grant $read
	 * @return Grant|null The grant as written, or null when it changed under this request.
	 */
	private function update( array $read, callable $change, bool $same = false ): ?array {
		$applied = false;
		try {
			list( $written ) = $this->write(
				$read['job_id'],
				static function ( ?array $old ) use ( $read, $change, $same, &$applied ): ?array {
					$applied = null !== $old && self::STATE_ALLOWED === $old['state'] && $old['operation_id'] === $read['operation_id']
						&& ( ! $same || ( $old['user_id'] === $read['user_id'] && $old['allowed_at'] === $read['allowed_at'] ) );
					return $applied ? $change( $old ) : null;
				}
			);
		} catch ( \LogicException $e ) {
			return null;
		}
		return $applied ? $written : null;
	}

	/**
	 * What continue_job() says.
	 *
	 * @param string   $outcome     Outcome.
	 * @param int      $job_id      Job ID.
	 * @param Job|null $job         Job, when there is one.
	 * @param string   $reason      Reason of a pause or wait.
	 * @param bool     $more        Whether the runner should come back for this job.
	 * @param int      $retry_after Seconds to wait first.
	 * @param int      $processed   Items processed.
	 * @return Outcome
	 */
	private static function outcome( string $outcome, int $job_id, ?Job $job, string $reason = '', bool $more = false, int $retry_after = 0, int $processed = 0 ): array {
		return array(
			'outcome'     => $outcome,
			'job_id'      => $job_id,
			'status'      => null === $job ? '' : $job->status,
			'processed'   => $processed,
			'retry_after' => $retry_after,
			'reason'      => $reason,
			'more'        => $more,
		);
	}

	/**
	 * Keyed hash of a person's password hash and login, bound to one grant: its job, operation and times.
	 *
	 * A new password, login or salts change it, and so does a grant copied to another job or operation, or
	 * given another allowed or expiry time, however it was written. Nobody without the password hash and the
	 * salts can make one. The login goes last, as the only part that may hold the separator.
	 *
	 * @param \WP_User                                                                   $user  User.
	 * @param array{job_id: int, operation_id: string, allowed_at: int, expires_at: int} $grant Grant it is for.
	 */
	public static function credential( \WP_User $user, array $grant ): string {
		$bound = array( (string) $user->user_pass, (string) $grant['job_id'], $grant['operation_id'], (string) $grant['allowed_at'], (string) $grant['expires_at'], (string) $user->user_login );
		return hash_hmac( 'sha256', implode( '|', $bound ), wp_salt( 'auth' ) );
	}

	/**
	 * Fingerprint of this site: a copy, a clone or a move changes it.
	 *
	 * The home address counts without its scheme: home_url() follows is_ssl() when the home option starts with
	 * http://, so an HTTPS admin request (FORCE_SSL_ADMIN) and WP-Cron over HTTP see the same site.
	 */
	public static function site(): string {
		global $wpdb;
		$home = (string) preg_replace( '#^https?://#i', '', home_url() );
		return hash( 'sha256', implode( "\n", array( $home, ABSPATH, DB_NAME, DB_HOST, $wpdb->prefix ) ) );
	}

	/**
	 * A grant after a run the host killed: one more run without progress, and half the cap, down to MIN_CAP.
	 *
	 * @param array<string, mixed> $grant Grant.
	 * @phpstan-param Grant $grant
	 * @return Grant
	 */
	public static function after_kill( array $grant ): array {
		$grant['cap']           = max( self::MIN_CAP, $grant['cap'] / 2 );
		$grant['clean_runs']    = 0;
		$grant['running_since'] = 0;
		$grant['last_outcome']  = self::OUTCOME_ERROR;
		return self::without_progress( $grant );
	}

	/**
	 * A grant after a step ran: counted, and with or without progress. Five runs with progress in a row grow
	 * the cap by a quarter, up to BackgroundCheck::WALL_SECONDS.
	 *
	 * @param array<string, mixed> $grant    Grant.
	 * @param bool                 $progress Whether the step made progress.
	 * @param int                  $now      Time.
	 * @phpstan-param Grant $grant
	 * @return Grant
	 */
	public static function after_run( array $grant, bool $progress, int $now ): array {
		++$grant['steps'];
		$grant['last_step_at']  = $now;
		$grant['running_since'] = 0;
		$grant['last_outcome']  = self::OUTCOME_STEPPED;
		if ( ! $progress ) {
			$grant['clean_runs'] = 0;
			return self::without_progress( $grant );
		}
		$grant['no_progress'] = 0;
		$grant['last_error']  = '';
		++$grant['clean_runs'];
		if ( $grant['clean_runs'] >= self::CLEAN_RUNS ) {
			$grant['cap']        = min( BackgroundCheck::WALL_SECONDS, $grant['cap'] * self::GROWTH );
			$grant['clean_runs'] = 0;
		}
		return $grant;
	}

	/**
	 * A grant after a step threw or died: one more run without progress, and the message, cut to 500 bytes.
	 *
	 * @param array<string, mixed> $grant   Grant.
	 * @param string               $message What went wrong.
	 * @param int                  $now     Time.
	 * @phpstan-param Grant $grant
	 * @return Grant
	 */
	public static function after_error( array $grant, string $message, int $now ): array {
		$grant['last_error']    = BackgroundFatal::cut( $message, BackgroundFatal::ERROR_BYTES );
		$grant['last_outcome']  = self::OUTCOME_ERROR;
		$grant['last_step_at']  = $now;
		$grant['running_since'] = 0;
		$grant['clean_runs']    = 0;
		return self::without_progress( $grant );
	}

	/**
	 * Seconds one run may work: no more than asked, its cap or BackgroundCheck::WALL_SECONDS, and at least one.
	 *
	 * @param float|null $seconds Seconds the runner asked for, or null.
	 * @param float      $cap     The grant's cap.
	 */
	public static function run_seconds( ?float $seconds, float $cap ): float {
		$limit = min( $cap, BackgroundCheck::WALL_SECONDS );
		if ( null !== $seconds ) {
			$limit = min( $limit, $seconds );
		}
		return max( 1.0, $limit );
	}

	/**
	 * The stagebridge_request_budget filter of a run: what is left of its seconds, never more than a host
	 * filter allows, and MEMORY_SHARE of the memory limit, never more than a host filter allows.
	 *
	 * @param float $seconds Seconds of the run.
	 * @param float $started When the run started, from microtime( true ).
	 * @param int   $memory  The memory limit in bytes, 0 or less for none.
	 * @return callable(mixed): array<mixed>
	 */
	public static function budget( float $seconds, float $started, int $memory ): callable {
		return static function ( $values ) use ( $seconds, $started, $memory ): array {
			$values            = is_array( $values ) ? $values : array();
			$left              = max( 1.0, $seconds - ( microtime( true ) - $started ) );
			$values['seconds'] = isset( $values['seconds'] ) && is_numeric( $values['seconds'] ) ? min( $left, (float) $values['seconds'] ) : $left;
			if ( $memory > 0 ) {
				$share                  = (int) ( $memory * self::MEMORY_SHARE );
				$given                  = isset( $values['memory_bytes'] ) && is_numeric( $values['memory_bytes'] ) ? (int) $values['memory_bytes'] : 0;
				$values['memory_bytes'] = $given > 0 ? min( $share, $given ) : $share;
			}
			return $values;
		};
	}

	/**
	 * Seconds the runner lease lasts: the cap and GRACE_SECONDS, at most MAX_LEASE_SECONDS.
	 *
	 * @param float $cap The grant's cap.
	 */
	public static function lease_ttl( float $cap ): int {
		return (int) min( self::MAX_LEASE_SECONDS, max( 1.0, ceil( $cap ) ) + self::GRACE_SECONDS );
	}

	/**
	 * Whether the last run started and has outlived its cap by GRACE_SECONDS without finishing.
	 *
	 * @param array<string, mixed> $grant Grant.
	 * @param int                  $now   Time.
	 * @phpstan-param Grant $grant
	 */
	public static function killed( array $grant, int $now ): bool {
		return $grant['running_since'] > 0 && $now - $grant['running_since'] > $grant['cap'] + self::GRACE_SECONDS;
	}

	/**
	 * Whether a grant ran out of time.
	 *
	 * @param array<string, mixed> $grant Grant.
	 * @param int                  $now   Time.
	 * @phpstan-param Grant $grant
	 */
	public static function expired( array $grant, int $now ): bool {
		return $now > $grant['expires_at'];
	}

	/**
	 * Whether a reason pauses a run until a person allows the job again.
	 *
	 * @param string $reason Reason.
	 */
	public static function is_hard( string $reason ): bool {
		return in_array( $reason, self::HARD_REASONS, true );
	}

	/**
	 * One more run without progress; the STALL_RUNS-th in a row pauses an allowed grant as stalled.
	 *
	 * @param array<string, mixed> $grant Grant.
	 * @phpstan-param Grant $grant
	 * @return Grant
	 */
	private static function without_progress( array $grant ): array {
		++$grant['no_progress'];
		return $grant['no_progress'] >= self::STALL_RUNS ? self::pausing( $grant, self::REASON_STALLED, '' ) : $grant;
	}

	/**
	 * An allowed grant paused for a reason. Any other state is left as it is: a pause never replaces a stop.
	 *
	 * @param array<string, mixed> $grant  Grant.
	 * @param string               $reason Hard reason.
	 * @param string               $error  Message to keep, or '' to keep the last one.
	 * @phpstan-param Grant $grant
	 * @return Grant
	 */
	private static function pausing( array $grant, string $reason, string $error ): array {
		if ( self::STATE_ALLOWED !== $grant['state'] ) {
			return $grant;
		}
		$grant['state']         = self::STATE_PAUSED;
		$grant['reason']        = $reason;
		$grant['last_outcome']  = self::OUTCOME_PAUSED;
		$grant['running_since'] = 0;
		if ( '' !== $error ) {
			$grant['last_error'] = BackgroundFatal::cut( $error, BackgroundFatal::ERROR_BYTES );
		}
		return $grant;
	}

	/**
	 * Refuse anyone but a person with both capabilities.
	 *
	 * @throws Refusal When the current user lacks either capability or there is none.
	 */
	private static function require_person(): void {
		if ( ! Access::can_manage() ) {
			throw new Refusal( __( 'Only administrators who may publish unfiltered HTML can use StageBridge.', 'stagebridge' ), Refusal::FORBIDDEN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Seconds a new grant lasts, never less than a minute.
	 */
	private static function grant_seconds(): int {
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'stagebridge_background_grant_seconds', self::GRANT_SECONDS ) );
	}

	/**
	 * A short key for why a grant stopped.
	 *
	 * @param string $reason Reason given.
	 */
	private static function reason( string $reason ): string {
		$key = substr( sanitize_key( $reason ), 0, 40 );
		return '' === $key ? 'stopped' : $key;
	}

	/**
	 * The change that stops an allowed or paused grant and leaves any other as it is.
	 *
	 * @param string $reason Reason key.
	 * @return callable(Grant|null): (Grant|null)
	 */
	private static function stopping( string $reason ): callable {
		return static function ( ?array $old ) use ( $reason ): ?array {
			if ( null === $old || ( self::STATE_ALLOWED !== $old['state'] && self::STATE_PAUSED !== $old['state'] ) ) {
				return null;
			}
			$old['state']  = self::STATE_STOPPED;
			$old['reason'] = $reason;
			return $old;
		};
	}

	/**
	 * Compare and set one grant: read it, compute the new one, and write it only if nobody changed it meanwhile.
	 *
	 * The guard is the database's own MD5 of the exact bytes just read. Comparing the column with the value read
	 * would go by the column's collation, which ignores case and accents, so a change in letter case alone made by
	 * another request would pass as no change and be lost. A job that has no grant gets one only while it still
	 * has none, so a grant another request wrote meanwhile is read and built on, never replaced. Only this method
	 * and remove() write the column.
	 *
	 * @param int                                $job_id Job ID.
	 * @param callable(Grant|null): (Grant|null) $change New grant from the current one, or null to leave it.
	 * @return array{0: Grant|null, 1: bool} The grant now, and whether this call wrote it. A job whose row is gone
	 *                                       has no grant and gets none.
	 * @throws \LogicException When other requests changed it on every attempt.
	 */
	private function write( int $job_id, callable $change ): array {
		$wpdb = $this->wpdb;
		for ( $attempt = 0; $attempt < self::ATTEMPTS; $attempt++ ) {
			$row = $this->row( $job_id );
			$old = null === $row ? null : self::decode( $row['value'], $job_id );
			$new = $change( $old );
			if ( null === $new ) {
				return array( $old, false );
			}
			$json = (string) wp_json_encode( $new );
			if ( null !== $row && $json === $row['value'] ) {
				return array( $new, false );
			}
			if ( null === $row ) {
				$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET background = %s WHERE id = %d AND background IS NULL', $this->table, $json, $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and set of one grant: only while the job has none.
			} else {
				$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET background = %s WHERE id = %d AND MD5(background) = %s', $this->table, $json, $job_id, $row['guard'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and set of one grant on the exact bytes read.
			}
			if ( 1 === $done ) {
				return array( $new, true );
			}
			if ( null === $row && ! $this->exists( $job_id ) ) {
				return array( null, false );
			}
		}
		throw new \LogicException( 'Other requests kept changing this background permission.' );
	}

	/**
	 * Remove a job's grant, whatever it holds: only ever for a job that has ended.
	 *
	 * @param int $job_id Job ID.
	 * @return bool Whether this request removed it, rather than finding it gone.
	 */
	private function remove( int $job_id ): bool {
		$wpdb    = $this->wpdb;
		$removed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET background = NULL WHERE id = %d AND background IS NOT NULL', $this->table, $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One grant.
		return is_int( $removed ) && $removed > 0;
	}

	/**
	 * A job's stored grant, read past any cache: its JSON and the database's MD5 of it, or null when the job has no
	 * grant or no longer exists.
	 *
	 * @param int $job_id Job ID.
	 * @return array{value: string, guard: string}|null
	 */
	private function row( int $job_id ): ?array {
		$wpdb = $this->wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT background, MD5(background) AS guard FROM %i WHERE id = %d AND background IS NOT NULL', $this->table, $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh, never from a cache.
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'value' => (string) $row['background'],
			'guard' => (string) $row['guard'],
		);
	}

	/**
	 * Whether a job's row exists.
	 *
	 * @param int $job_id Job ID.
	 */
	private function exists( int $job_id ): bool {
		$wpdb = $this->wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $this->table, $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh, after a compare and set that changed nothing.
	}

	/**
	 * Every readable grant by job ID: one read of the jobs that hold one, through the background index, past any
	 * cache. A grant is removed when its job ends, so few jobs hold one.
	 *
	 * @return array<int, Grant>
	 */
	private function grants(): array {
		$wpdb   = $this->wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, background FROM %i WHERE background IS NOT NULL ORDER BY id', $this->table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh, never from a cache.
		$grants = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$job_id = (int) $row['id'];
			$grant  = self::decode( (string) $row['background'], $job_id );
			if ( null !== $grant ) {
				$grants[ $job_id ] = $grant;
			}
		}
		return $grants;
	}

	/**
	 * Keep ANY_OPTION '1' exactly while some grant is allowed or paused, and an autoloaded '0' otherwise, so an
	 * admin page reads it from the autoloaded options with no query of its own. Readers take only '1' as live.
	 */
	private function refresh_any(): void {
		if ( $this->any_live() ) {
			update_option( self::ANY_OPTION, '1', true );
			return;
		}
		update_option( self::ANY_OPTION, '0', true );
		if ( $this->any_live() ) {
			// A person allowed a job between the read and the write.
			update_option( self::ANY_OPTION, '1', true );
		}
	}

	/**
	 * Whether any grant is allowed or paused, read fresh on every call.
	 *
	 * @phpstan-impure
	 */
	private function any_live(): bool {
		foreach ( $this->grants() as $grant ) {
			if ( self::STATE_ALLOWED === $grant['state'] || self::STATE_PAUSED === $grant['state'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A stored grant, or null when it is unreadable, of another format or of another job.
	 *
	 * @param string $value  Stored JSON.
	 * @param int    $job_id ID of the job whose row holds it.
	 * @return Grant|null
	 */
	private static function decode( string $value, int $job_id ): ?array {
		$data = json_decode( $value, true );
		if ( ! is_array( $data ) || ! isset( $data['v'], $data['job_id'], $data['state'] ) ) {
			return null;
		}
		if ( self::FORMAT !== $data['v'] || $data['job_id'] !== $job_id || ! in_array( $data['state'], self::STATES, true ) ) {
			return null;
		}
		return array(
			'v'             => self::FORMAT,
			'job_id'        => $job_id,
			'operation_id'  => (string) ( $data['operation_id'] ?? '' ),
			'job_type'      => (string) ( $data['job_type'] ?? '' ),
			'user_id'       => (int) ( $data['user_id'] ?? 0 ),
			'login'         => (string) ( $data['login'] ?? '' ),
			'credential'    => (string) ( $data['credential'] ?? '' ),
			'site'          => (string) ( $data['site'] ?? '' ),
			'allowed_at'    => (int) ( $data['allowed_at'] ?? 0 ),
			'expires_at'    => (int) ( $data['expires_at'] ?? 0 ),
			'state'         => (string) $data['state'],
			'reason'        => (string) ( $data['reason'] ?? '' ),
			'steps'         => (int) ( $data['steps'] ?? 0 ),
			'no_progress'   => (int) ( $data['no_progress'] ?? 0 ),
			'cap'           => max( self::MIN_CAP, min( BackgroundCheck::WALL_SECONDS, (float) ( $data['cap'] ?? BackgroundCheck::WALL_SECONDS ) ) ),
			'clean_runs'    => (int) ( $data['clean_runs'] ?? 0 ),
			'running_since' => (int) ( $data['running_since'] ?? 0 ),
			'last_step_at'  => (int) ( $data['last_step_at'] ?? 0 ),
			'last_outcome'  => (string) ( $data['last_outcome'] ?? '' ),
			'last_error'    => (string) ( $data['last_error'] ?? '' ),
			'ended_by'      => (string) ( $data['ended_by'] ?? '' ),
			'signature'     => (string) ( $data['signature'] ?? '' ),
		);
	}

	/**
	 * What callers see of a grant: never the credential, the site fingerprint or the login.
	 *
	 * @param array<string, mixed> $grant Grant.
	 * @param Job|null             $job   Its job, when it still exists.
	 * @phpstan-param Grant $grant
	 * @return State
	 */
	private static function view( array $grant, ?Job $job ): array {
		return array(
			'job_id'       => $grant['job_id'],
			'job_type'     => $grant['job_type'],
			'operation_id' => $grant['operation_id'],
			'state'        => $grant['state'],
			'reason'       => $grant['reason'],
			'user_id'      => $grant['user_id'],
			'allowed_at'   => $grant['allowed_at'],
			'expires_at'   => $grant['expires_at'],
			'steps'        => $grant['steps'],
			'last_step_at' => $grant['last_step_at'],
			'last_outcome' => $grant['last_outcome'],
			'last_error'   => $grant['last_error'],
			'no_progress'  => $grant['no_progress'],
			'ended_by'     => $grant['ended_by'],
			'status'       => null === $job ? '' : $job->status,
		);
	}
}
