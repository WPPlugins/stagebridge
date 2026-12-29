<?php
/**
 * Installs one package on staging and puts it back, for a module that runs several.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Admin\Access;
use StageBridge\Database\Answer;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\CheckpointEntry;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Recovery\RecoveryService;

defined( 'ABSPATH' ) || exit;

/**
 * Community's answer to Contracts\PackageInstalls (contract 1.7).
 *
 * It only starts, approves and cancels the jobs the deployment and recovery services already have, and
 * only package installs and their undos.
 */
final class PackageInstalls implements \StageBridge\Contracts\PackageInstalls {

	/**
	 * Statuses of an install that ended and may have changed staging.
	 */
	private const ENDED = array( JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED );

	/**
	 * Job store.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * Builds the deployment service on first use.
	 *
	 * @var callable(): DeploymentService
	 */
	private $deployments;

	/**
	 * Builds the recovery service on first use.
	 *
	 * @var callable(): RecoveryService
	 */
	private $recovery;

	/**
	 * Constructor.
	 *
	 * @param WpdbJobStore                  $jobs        Job store.
	 * @param callable(): DeploymentService $deployments Deployment service, built on first use.
	 * @param callable(): RecoveryService   $recovery    Recovery service, built on first use.
	 */
	public function __construct( WpdbJobStore $jobs, callable $deployments, callable $recovery ) {
		$this->jobs        = $jobs;
		$this->deployments = $deployments;
		$this->recovery    = $recovery;
	}

	/**
	 * Start installing a sealed package.
	 *
	 * @param string $handle       Handle of the sealed package.
	 * @param string $operation_id Operation ID.
	 * @return array<string, mixed>
	 * @throws Refusal When it cannot start.
	 */
	public function start( string $handle, string $operation_id ): array {
		self::require_person();
		return $this->describe( ( $this->deployments )()->start_install( $handle, $operation_id ) );
	}

	/**
	 * Start putting back everything a finished install changed.
	 *
	 * @param int    $install_id   Job ID of the install.
	 * @param string $operation_id Operation ID.
	 * @return array<string, mixed>
	 * @throws Refusal When the install has not finished or changed nothing.
	 * @throws \Throwable The refusal for a job this contract does not know, or the recovery service's own.
	 */
	public function undo( int $install_id, string $operation_id ): array {
		self::require_person();
		$install = $this->read( $install_id );
		if ( null === $install || DeploymentService::PACKAGE_INSTALL !== $install->job_type ) {
			throw self::unknown();
		}
		if ( ! in_array( $install->status, self::ENDED, true ) ) {
			throw new Refusal( __( 'Only an update that has finished can be put back.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$uuids = array();
		foreach ( $this->changed( $install ) as $uuid ) {
			$uuids[ $uuid ] = true;
		}
		if ( array() === $uuids ) {
			throw new Refusal( __( 'This update changed nothing, so there is nothing to put back.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $this->describe( ( $this->recovery )()->start_rollback( $install->id, array_map( 'strval', array_keys( $uuids ) ), $operation_id ) );
	}

	/**
	 * Approve a ready install or undo.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>
	 * @throws Refusal When it cannot be approved.
	 */
	public function approve( int $job_id ): array {
		self::require_person();
		$job = $this->known( $job_id );
		// Read before the look at its items: a choice changed after that makes the approval refuse.
		$selection = DeploymentService::selection( $job );
		if ( ! $this->ready( $job ) ) {
			throw new Refusal( __( 'This job is not ready to run by itself. Look at it in StageBridge first.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$job = Rollback::JOB_TYPE === $job->job_type ? ( $this->recovery )()->approve_rollback( $job->id ) : ( $this->deployments )()->approve( $job->id, $selection );
		if ( Rollback::JOB_TYPE !== $job->job_type ) {
			// As the Approve button does: a copy of this site can then not take the staging site for its own.
			( $this->deployments )()->note_use( $job );
		}
		try {
			/** This action is documented in community/src/Rest/Controller.php */
			do_action( 'stagebridge_job_approved', $job->id, $job->job_type );
		} catch ( \Throwable $e ) {
			// The approval stands whatever a listener does.
			unset( $e );
		}
		return $this->describe( $job );
	}

	/**
	 * Cancel an install or undo nobody approved yet.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>
	 * @throws Refusal When it cannot be cancelled.
	 */
	public function cancel( int $job_id ): array {
		self::require_person();
		$job = $this->known( $job_id );
		return $this->describe( Rollback::JOB_TYPE === $job->job_type ? ( $this->recovery )()->cancel_rollback( $job->id, '', false ) : ( $this->deployments )()->cancel( $job->id, true ) );
	}

	/**
	 * Where an install or undo stands, or null for any other job.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, mixed>|null
	 * @throws Refusal Without both capabilities.
	 */
	public function state( int $job_id ): ?array {
		self::require_person();
		$job = $this->find( $job_id );
		return null === $job ? null : $this->describe( $job );
	}

	/**
	 * A job, or null when the database answered that there is none. "No such job" makes a caller give an update up
	 * that is on staging, so a read without an answer stops instead.
	 *
	 * @param int $job_id Job ID.
	 */
	private function read( int $job_id ): ?Job {
		$job = $this->jobs->find( $job_id );
		if ( null === $job ) {
			global $wpdb;
			Answer::sure( $wpdb );
		}
		return $job;
	}

	/**
	 * An install, or the undo of one, or null.
	 *
	 * @param int $job_id Job ID.
	 */
	private function find( int $job_id ): ?Job {
		$job = $this->read( $job_id );
		if ( null === $job || DeploymentService::PACKAGE_INSTALL === $job->job_type ) {
			return $job;
		}
		return null === $this->install_of( $job ) ? null : $job;
	}

	/**
	 * An install, or the undo of one.
	 *
	 * @param int $job_id Job ID.
	 * @throws Refusal For any other job.
	 */
	private function known( int $job_id ): Job {
		$job = $this->find( $job_id );
		if ( null === $job ) {
			throw self::unknown();
		}
		return $job;
	}

	/**
	 * The install an undo puts back, or null when the job is no undo of an install.
	 *
	 * @param Job $job Job.
	 */
	private function install_of( Job $job ): ?Job {
		if ( Rollback::JOB_TYPE !== $job->job_type ) {
			return null;
		}
		$install = $this->read( (int) ( $job->scope['deployment'] ?? 0 ) );
		return null !== $install && DeploymentService::PACKAGE_INSTALL === $install->job_type ? $install : null;
	}

	/**
	 * Whether a job waits for approval and nothing in it needs a person.
	 *
	 * @param Job $job Install or undo.
	 */
	private function ready( Job $job ): bool {
		if ( JobStatus::REVIEW !== $job->status || DeploymentService::unsettled( $job ) ) {
			// A check whose last request was cut off is refused by every approval, so it never becomes ready.
			return false;
		}
		if ( Rollback::JOB_TYPE === $job->job_type ) {
			return ( $this->recovery )()->auto_runnable( $job );
		}
		$any = false;
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			$any = true;
			if ( ItemStatus::PENDING !== $item->status || '' !== $item->conflict_type || '' !== $item->error || '' !== (string) $item->plan_string( 'blocked' ) ) {
				return false;
			}
		}
		return $any;
	}

	/**
	 * Resources an ended install changed, which its Undo puts back.
	 *
	 * @param Job $install Install.
	 * @return \Generator<int, string>
	 */
	private function changed( Job $install ): \Generator {
		foreach ( $this->jobs->each_item( $install->id ) as $item ) {
			if ( null !== CheckpointEntry::of( $item ) ) {
				yield $item->uuid;
			}
		}
	}

	/**
	 * What the contract says about a job.
	 *
	 * @param Job $job Install or undo.
	 * @return array<string, mixed>
	 */
	private function describe( Job $job ): array {
		$undo    = Rollback::JOB_TYPE === $job->job_type;
		$install = $undo ? $this->install_of( $job ) : $job;
		$scope   = null === $install ? array() : $install->scope;
		$health  = $undo ? array() : (array) ( $job->metrics['package_health'] ?? array() );
		return array(
			'job_id'     => $job->id,
			'pair_id'    => $job->pair_id,
			'kind'       => $undo ? self::KIND_UNDO : self::KIND_INSTALL,
			'status'     => $job->status,
			'ready'      => $this->ready( $job ),
			'undoable'   => ! $undo && in_array( $job->status, self::ENDED, true ) && $this->changed( $job )->valid() && ! ( $this->deployments )()->fully_undone( $job ),
			'install_id' => null === $install ? 0 : $install->id,
			'package'    => (string) ( $scope['package'] ?? '' ),
			'version'    => (string) ( $scope['version'] ?? '' ),
			'name'       => (string) ( $scope['name'] ?? '' ),
			'error'      => $job->error,
			'health'     => (string) ( $health['state'] ?? '' ),
			'problem'    => (string) ( $health['reason'] ?? '' ),
		);
	}

	/**
	 * Refuse anyone but a person with both capabilities.
	 *
	 * @throws Refusal When the current user lacks either.
	 */
	private static function require_person(): void {
		if ( ! Access::can_manage() ) {
			throw new Refusal( __( 'Only administrators who may publish unfiltered HTML can use StageBridge.', 'stagebridge' ), Refusal::FORBIDDEN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * The refusal for a job this contract does not know.
	 */
	private static function unknown(): Refusal {
		return new Refusal( __( 'This update does not exist.', 'stagebridge' ), Refusal::NOT_FOUND );
	}
}
