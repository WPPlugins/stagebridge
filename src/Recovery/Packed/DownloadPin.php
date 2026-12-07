<?php
/** A streaming download is an ordinary job with a short guarded lease.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Database\Schema;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Uuid;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\RequestGuard;
use StageBridge\Storage\Packs\WpdbAttemptStore;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;
/** The pin and its guards are released on completion or request teardown. */
final class DownloadPin {
	/** Guard.
	 *
	 * @var RequestGuard
	 */
	private $guard;
	/** Job.
	 *
	 * @var Job
	 */
	private $job;
	/** Clock.
	 *
	 * @var Clock
	 */
	private $clock;
	/** Whether the guarded attempt has closed.
	 *
	 * @var bool
	 */
	private $closed = false;
	/**
	 * Bind the registered dependencies.
	 *
	 * @param \wpdb            $db Coordinator.
	 * @param Schema           $schema Coordinator tables.
	 * @param ProtectedStorage $storage Registered storage.
	 * @param Clock            $clock Clock.
	 * @param int              $point Selected point.
	 */
	public function __construct( \wpdb $db, Schema $schema, ProtectedStorage $storage, Clock $clock, int $point ) {
		$job           = new Job( Uuid::v4(), 0, '', (int) $clock->now() );
		$job->job_type = 'restore_download';
		$job->status   = JobStatus::RUNNING;
		$job->phase    = 'stream';
		$job->scope    = array( 'restore_point' => $point );
		$this->job     = WpdbJobStore::for_schema( $db, $schema )->create( $job );
		$store         = new WpdbAttemptStore( $db, $schema, $job->id, $clock );
		$store->bind( $job );
		$this->guard = new RequestGuard( new PackIO( $storage ), $store, $job->operation_id );
		$this->clock = $clock;
		$this->guard->start();
	}
	/** An expired attempt cannot be revived, even while a client stalls. */
	public function renew(): void {
		$this->guard->renew();
	}
	/**
	 * Close publication before releasing the lease.
	 *
	 * @param bool $success Whether the complete archive was emitted.
	 */
	public function close( bool $success = false ): void {
		if ( $this->closed ) {
			return;
		}
		$this->closed = true;
		try {
			$this->guard->check();
			$this->job->status      = $success ? JobStatus::COMPLETED : JobStatus::FAILED;
			$this->job->phase       = 'done';
			$this->job->finished_at = (int) $this->clock->now();
			$this->guard->save( $this->guard->cursor() );
		} finally {
			$this->guard->close();
		}
	}
	/** Release unsent responses and interrupted streams at request teardown. */
	public function __destruct() {
		try {
			$this->close();
		} catch ( \RuntimeException $error ) {
			// An expired attempt cannot terminalize itself; its expired lease releases the pin.
			unset( $error );
		}
	}
}
