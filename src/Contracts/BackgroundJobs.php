<?php
/**
 * Background jobs contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a job a person approved keep running with the tab closed.
 *
 * Served from the container as `background_jobs` (contract 1.5). A grant is
 * a person's permission for one job to run in the background: it is bound
 * to the job, its operation and type, and to the person who gave it, and it
 * expires. Only a person with manage_options and unfiltered_html can allow
 * or stop one, and only for an approved pull, push, premium update, undo or
 * full backup made on its own, while a runner exists
 * (the stagebridge_background_runner filter). Stopping only ever takes
 * permission away: the job itself is never cancelled, and it continues the
 * next time someone opens StageBridge.
 *
 * Pro owns the runner, its triggers and its screens. Community owns the
 * grants and every check made before a background request runs a step.
 *
 * A runner continues an allowed job with continue_job(), one step per call,
 * in a request with no user. Each call checks the grant, the job and the
 * person again, runs the step as that person, and says what happened.
 *
 * @phpstan-type State array{job_id: int, job_type: string, operation_id: string, state: string, reason: string, user_id: int, allowed_at: int, expires_at: int, steps: int, last_step_at: int, last_outcome: string, last_error: string, no_progress: int, ended_by: string, status: string}
 * @phpstan-type Outcome array{outcome: string, job_id: int, status: string, processed: int, retry_after: int, reason: string, more: bool}
 */
interface BackgroundJobs {

	/**
	 * Option that is an autoloaded '1' while any grant is allowed or paused, and an autoloaded '0' when none is.
	 * Only '1' is live. It lives on this interface so an admin page can read it without loading Community's
	 * background class.
	 */
	public const ANY_OPTION = 'stagebridge_background_any';

	/**
	 * Background requests may step the job.
	 */
	public const STATE_ALLOWED = 'allowed';

	/**
	 * Background running paused for a reason only a person can clear, by allowing the job again.
	 */
	public const STATE_PAUSED = 'paused';

	/**
	 * A person or a deactivation stopped background running.
	 */
	public const STATE_STOPPED = 'stopped';

	/**
	 * The job reached completed, partial, failed or cancelled.
	 */
	public const STATE_ENDED = 'ended';

	/**
	 * Filter: true when a runner is installed and can reach this site. False by default.
	 */
	public const RUNNER_FILTER = 'stagebridge_background_runner';

	/**
	 * Action fired with the job ID, its state() and the event: allowed, handover, paused, stopped or ended.
	 * ended fires once, in the request that wrote the job's end, which may be a person's request (ended_by browser).
	 */
	public const CHANGED_ACTION = 'stagebridge_background_changed';

	/**
	 * Outcome: work was done. more is true while the job still runs.
	 */
	public const OUTCOME_STEPPED = 'stepped';

	/**
	 * Outcome: the step replaced packages and the request must end now. before_switch has already run.
	 */
	public const OUTCOME_SWITCHED = 'switched';

	/**
	 * Outcome: the job reached completed, partial, failed or cancelled, or no longer exists. The grant is removed.
	 */
	public const OUTCOME_ENDED = 'ended';

	/**
	 * Outcome: another request holds the job. retry_after gives the wait.
	 */
	public const OUTCOME_BUSY = 'busy';

	/**
	 * Outcome: an open StageBridge tab drives the job. retry_after gives the time left on its lease.
	 */
	public const OUTCOME_BROWSER = 'browser';

	/**
	 * Outcome: another background request is running a step. retry_after gives the wait.
	 */
	public const OUTCOME_LOCKED = 'locked';

	/**
	 * Outcome: a wait that needs no person (reason update_pending). The run continues later.
	 */
	public const OUTCOME_WAITING = 'waiting';

	/**
	 * Outcome: the run paused for a reason only a person can clear, by allowing the job again.
	 */
	public const OUTCOME_PAUSED = 'paused';

	/**
	 * Outcome: the job has no grant, or its grant is not allowed.
	 */
	public const OUTCOME_NOT_ALLOWED = 'not_allowed';

	/**
	 * Outcome: a user is signed in to this request, so it is no background request.
	 */
	public const OUTCOME_NOT_SYSTEM = 'not_system';

	/**
	 * Outcome: the step threw an error. It counts as a run without progress; the runner tries again later.
	 */
	public const OUTCOME_ERROR = 'error';

	/**
	 * Pause: the approver is gone, was renamed, or lost manage_options or unfiltered_html.
	 */
	public const REASON_ACCESS_LOST = 'access_lost';

	/**
	 * Pause: the approver's password or login, or the site's salts, changed.
	 */
	public const REASON_CREDENTIALS_CHANGED = 'credentials_changed';

	/**
	 * Pause: the grant was made on another site and came along in a copy, a clone or a move.
	 */
	public const REASON_SITE_CHANGED = 'site_changed';

	/**
	 * Pause: the grant ran out of time.
	 */
	public const REASON_EXPIRED = 'expired';

	/**
	 * Pause: six runs in a row made no progress, threw, died or were killed by the host.
	 */
	public const REASON_STALLED = 'stalled';

	/**
	 * Pause: the job is not the one allowed, may not run in the background, or its step was refused.
	 */
	public const REASON_REFUSED = 'refused';

	/**
	 * Pause: a package switch needs administrator attention.
	 */
	public const REASON_ATTENTION = 'attention';

	/**
	 * Pause: the job waits for a person, such as a review.
	 */
	public const REASON_REVIEW = 'review';

	/**
	 * Pause: no runner can reach this site any more.
	 */
	public const REASON_NO_RUNNER = 'no_runner';

	/**
	 * Wait: StageBridge was updated and the staging safety refresh runs on the next admin page a person opens.
	 */
	public const REASON_UPDATE_PENDING = 'update_pending';

	/**
	 * Reasons that pause a run until a person allows the job again.
	 */
	public const HARD_REASONS = array( self::REASON_ACCESS_LOST, self::REASON_CREDENTIALS_CHANGED, self::REASON_SITE_CHANGED, self::REASON_EXPIRED, self::REASON_STALLED, self::REASON_REFUSED, self::REASON_ATTENTION, self::REASON_REVIEW, self::REASON_NO_RUNNER );

	/**
	 * Reasons a run waits for without a person.
	 */
	public const SOFT_REASONS = array( self::REASON_UPDATE_PENDING );

	/**
	 * Let a job run in the background for the current user.
	 *
	 * Allowing a job again, after a pause or a stop, makes the current user its approver and starts a new period.
	 *
	 * @param int $job_id Job ID.
	 * @return State
	 * @throws \StageBridge\Deploy\Refusal When the current user lacks either capability (403), no runner exists, the job does not exist (404), is not approved and unfinished, is of a type that runs only in the browser, is part of a full restore, or a package switch needs attention (409).
	 */
	public function allow( int $job_id ): array;

	/**
	 * Stop running a job in the background. The job keeps its status.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $reason Short key saying why, such as person.
	 * @return State
	 * @throws \StageBridge\Deploy\Refusal When the current user lacks either capability (403) or the job never had a grant (404).
	 */
	public function stop( int $job_id, string $reason ): array;

	/**
	 * Stop every grant that is allowed or paused, for example on deactivation. Needs no user.
	 *
	 * @param string $reason Short key saying why, such as deactivated.
	 * @return int Grants stopped.
	 */
	public function stop_all( string $reason ): int;

	/**
	 * The open StageBridge tab with this coordinator token is closing: free its driver lease, so the background
	 * takes over at once instead of waiting for the lease to run out. Tells listeners when the job is allowed.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $driver The tab's coordinator token.
	 * @return State
	 * @throws \StageBridge\Deploy\Refusal When the current user lacks either capability (403) or the job has no grant (404).
	 */
	public function handover( int $job_id, string $driver ): array;

	/**
	 * Run one step of an allowed job, in a request with no user, as the person who allowed it.
	 *
	 * Never plans, approves, resolves, starts, cancels or changes the scope of a job: it only continues an
	 * approved one, and pauses for a person whenever a check fails or the job needs one. Before the step it
	 * checks again that the person still exists under the same login, still has manage_options and
	 * unfiltered_html, and has not changed their password. An open StageBridge tab always drives first.
	 *
	 * @param int           $job_id        Job ID.
	 * @param float|null    $seconds       Most seconds of work, below the run's own cap, or null for the cap.
	 * @param callable|null $before_switch Called once a package switch is about to make its first rename, after
	 *                                     the grant noted the step. The request must end once this call returns.
	 * @return Outcome
	 */
	public function continue_job( int $job_id, ?float $seconds = null, ?callable $before_switch = null ): array;

	/**
	 * Where a job's background running stands, or null when it has no grant.
	 *
	 * @param int $job_id Job ID.
	 * @return State|null
	 */
	public function state( int $job_id ): ?array;

	/**
	 * Grants that are allowed, paused or stopped, of jobs that have not finished, newest first.
	 *
	 * @return list<State>
	 */
	public function open(): array;
}
