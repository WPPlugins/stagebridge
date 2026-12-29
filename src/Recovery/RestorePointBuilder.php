<?php
/**
 * Builds a restore point request by request.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Files\FileSite;
use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * One unit of work at a time, so a restore point of any size is made within
 * the time and memory budget of each request and resumes where it stopped.
 *
 * New restore points are written into guarded packs by Packed\Builder: the
 * database table by table in bounded chunks, then the chosen locations one
 * file at a time, then the catalogue, file list pages and root manifest.
 * Replayable progress is saved on the runner's cadence and at every phase
 * boundary; save() makes the working cursor durable at the end of a request.
 */
final class RestorePointBuilder {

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
	 * Local tables.
	 *
	 * @var LocalDatabase
	 */
	private $database;

	/**
	 * Runner memory ceiling in bytes, or 0 when unknown.
	 *
	 * @var int
	 */
	private $memory_ceiling = 0;

	/**
	 * Constructor.
	 *
	 * @param RestorePoints $points   Restore points.
	 * @param FileSite      $files    Local files.
	 * @param LocalDatabase $database Local tables.
	 * @param int           $memory_ceiling Runner memory ceiling.
	 */
	public function __construct( RestorePoints $points, FileSite $files, LocalDatabase $database, int $memory_ceiling = 0 ) {
		$this->memory_ceiling = $memory_ceiling;
		$this->points         = $points;
		$this->files          = $files;
		$this->database       = $database;
	}

	/** Pack-backed worker for new points.
	 *
	 * @var Packed\Builder|null
	 */
	private $packed;
	/**
	 * Bind the request-scoped writer without changing checkpoint storage.
	 *
	 * @param Job                                     $job Current builder job.
	 * @param \StageBridge\Storage\Packs\RequestGuard $guard Held attempt.
	 * @param \StageBridge\Files\WorkBudget           $budget Shared request budget.
	 */
	public function bind( Job $job, \StageBridge\Storage\Packs\RequestGuard $guard, \StageBridge\Files\WorkBudget $budget ): void {
		$this->packed = new Packed\Builder( $this->points, $this->files, $this->database, $job, $guard, $budget, $this->memory_ceiling );
	}
	/**
	 * Do one unit of work and move the job on. Throws on failure, leaving the job to the caller.
	 *
	 * @param Job $job Restore point job.
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function unit( Job $job ): void {
		if ( null === $this->packed ) {
			throw new \RuntimeException( 'New restore points require their guarded pack writer.' );
		}
		$this->packed->unit( $job );
	}

	/**
	 * Make the working cursor durable, for example at the end of a request.
	 *
	 * @param Job $job Restore point job.
	 * @throws \RuntimeException When the guarded save fails.
	 */
	public function save( Job $job ): void {
		if ( null === $this->packed ) {
			throw new \RuntimeException( 'New restore points require their guarded pack writer.' );
		}
		$this->packed->save( $job );
	}

	/**
	 * Drop what is not stored yet, because the job ends as failed or cancelled.
	 */
	public function give_up(): void {
		if ( null !== $this->packed ) {
			$this->packed->give_up();
		}
	}
}
