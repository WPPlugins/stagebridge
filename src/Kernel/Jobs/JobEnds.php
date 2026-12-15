<?php
/**
 * The one place the job stores report a job they write in an ended status.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

/**
 * A job ends wherever its last write happens: a step in an open tab or in the background, a cancel or a
 * failure. Every one of those writes goes through a job store (WpdbJobStore, or WpdbAttemptStore for a
 * packed job), so the stores tell this class, and its one listener hears of every end without each caller
 * knowing about it. The listener hears ENDING before the store writes the job, so what it adds to the job is
 * part of that same write, and ENDED once the write changed the row. A later write of a job that has
 * already ended is reported again: the listener must keep its own record of what it settled.
 *
 * Nothing the listener does, throws included, ever fails the job's own write.
 */
final class JobEnds {

	/**
	 * Before the store writes the job.
	 */
	public const ENDING = 'ending';

	/**
	 * After the store wrote the job.
	 */
	public const ENDED = 'ended';

	/**
	 * Statuses after which no work runs.
	 */
	public const STATUSES = array( JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED, JobStatus::CANCELLED );

	/**
	 * The listener, called with ENDING or ENDED and the job.
	 *
	 * @var callable|null
	 */
	private static $listener = null;

	/**
	 * Set the listener, or none.
	 *
	 * @param callable|null $listener Called with ENDING or ENDED and the Job, or null for none.
	 * @return callable|null The listener it replaces.
	 */
	public static function listen( ?callable $listener ): ?callable {
		$previous       = self::$listener;
		self::$listener = $listener;
		return $previous;
	}

	/**
	 * A store is about to write this job. When it has ended, the listener may add to what the write carries.
	 *
	 * @param Job $job Job as it will be written.
	 */
	public static function ending( Job $job ): void {
		self::tell( self::ENDING, $job );
	}

	/**
	 * A store wrote this job and the row changed.
	 *
	 * @param Job $job Job as written.
	 */
	public static function ended( Job $job ): void {
		self::tell( self::ENDED, $job );
	}

	/**
	 * Call the listener for a job in an ended status.
	 *
	 * @param string $phase ENDING or ENDED.
	 * @param Job    $job   Job.
	 */
	private static function tell( string $phase, Job $job ): void {
		if ( null === self::$listener || ! in_array( $job->status, self::STATUSES, true ) ) {
			return;
		}
		try {
			( self::$listener )( $phase, $job );
		} catch ( \Throwable $e ) {
			// The job's own write never fails over a listener: what it left undone is settled later.
			return;
		}
	}
}
