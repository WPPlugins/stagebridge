<?php
/**
 * Package installs contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Installs one sealed package into a same host staging site, and puts the old folder back (contract 1.7).
 *
 * Served from the container as `package_installs`. A module that lets a person start several installs
 * with one press uses it: the person's press approves each install of the run and the Undo of any of
 * them, on staging only. It adds no engine. The jobs are the ordinary package_install and rollback jobs, with the same
 * planner, backup copy, switch, health check, journal and History, and the browser runs them through
 * POST /jobs/{id}/step like any job.
 *
 * It can never touch live or anyone else's job. It knows only package installs, which write to staging
 * alone, and the undos of those. For every other job state() answers null and the other calls refuse with NOT_FOUND.
 *
 * Every call checks manage_options and unfiltered_html of the current user itself. A module calls it from
 * a request that also checked a nonce, never from cron or a request without a person.
 *
 * approve() takes only a job nobody needs to look at (`ready`). An Undo that meets a change made after the
 * install, or an install someone changed the choices of, waits for the person on StageBridge's own review screen.
 *
 * @phpstan-type State array{job_id: int, pair_id: int, kind: string, status: string, ready: bool, undoable: bool, install_id: int, package: string, version: string, name: string, error: string, health: string, problem: string}
 */
interface PackageInstalls {

	/**
	 * State kind: a package being installed.
	 */
	public const KIND_INSTALL = 'install';

	/**
	 * State kind: the Undo of an install.
	 */
	public const KIND_UNDO = 'undo';

	/**
	 * Start installing a sealed package of Contracts\IncomingPackages. It plans in the following steps, then waits
	 * for approve(). The same operation ID returns the same job.
	 *
	 * @param string $handle       Handle of the sealed package.
	 * @param string $operation_id Operation ID, a UUID chosen by the caller.
	 * @return array<string, mixed> The State type above.
	 * @throws \StageBridge\Deploy\Refusal FORBIDDEN without both capabilities, INVALID for a package or ID that is not usable, CONFLICT while another job of the staging site is open.
	 */
	public function start( string $handle, string $operation_id ): array;

	/**
	 * Start putting back everything a finished install changed. It may plan in the following steps, then waits for
	 * approve(). The same operation ID returns the same job. Like every Undo nobody approved yet it makes way for another
	 * change of the staging site: its status is then cancelled, and a new operation ID starts it again.
	 *
	 * @param int    $install_id   Job ID of the install.
	 * @param string $operation_id Operation ID, a UUID chosen by the caller.
	 * @return array<string, mixed> The State type above.
	 * @throws \StageBridge\Deploy\Refusal FORBIDDEN without both capabilities, NOT_FOUND for a job that is no install or whose copy expired, CONFLICT while it runs, when it changed nothing or while another job is open.
	 */
	public function undo( int $install_id, string $operation_id ): array;

	/**
	 * Approve a ready install or undo, so POST /jobs/{id}/step runs it.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed> The State type above.
	 * @throws \StageBridge\Deploy\Refusal FORBIDDEN without both capabilities, NOT_FOUND for any other job, CONFLICT when it is not ready.
	 */
	public function approve( int $job_id ): array;

	/**
	 * Cancel an install or undo nobody approved yet. It changed nothing.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed> The State type above.
	 * @throws \StageBridge\Deploy\Refusal FORBIDDEN without both capabilities, NOT_FOUND for any other job, CONFLICT once it is approved.
	 */
	public function cancel( int $job_id ): array;

	/**
	 * Where an install or undo stands, or null for any other job. `ready` is true while it waits for approve() and
	 * nothing in it needs a person. `undoable` is true for an ended install that changed something
	 * and was not put back since, here or in History.
	 *
	 * `health` is what staging said about the installed plugin or theme when it was asked in a request of its own: ok, error
	 * or unknown, and '' while nothing was asked. `problem` says why it is not ok, as plain text.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>|null The State type above.
	 * @throws \StageBridge\Deploy\Refusal FORBIDDEN without both capabilities.
	 */
	public function state( int $job_id ): ?array;
}
