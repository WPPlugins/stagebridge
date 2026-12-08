<?php
/**
 * What one provisioning or removal request achieved.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Returned by StagingService::step() for the browser coordinator.
 */
final class StagingProgress {

	/**
	 * Weight of each provision phase out of 100, in order.
	 */
	private const PROVISION_WEIGHTS = array(
		'preflight' => 5,
		'files'     => 45,
		'database'  => 35,
		'configure' => 2,
		'pair'      => 1,
		'seed'      => 10,
		'verify'    => 2,
	);

	/**
	 * Weight of each removal phase out of 100, in order.
	 */
	private const REMOVE_WEIGHTS = array(
		'prepare'  => 5,
		'files'    => 55,
		'database' => 35,
		'pair'     => 5,
	);

	/**
	 * Job.
	 *
	 * @var Job
	 */
	private $job;

	/**
	 * Units done in this request.
	 *
	 * @var int
	 */
	private $processed;

	/**
	 * Whether another request holds the job.
	 *
	 * @var bool
	 */
	private $busy;

	/**
	 * Constructor.
	 *
	 * @param Job  $job       Job after this request.
	 * @param int  $processed Units done.
	 * @param bool $busy      Whether another request holds the job.
	 */
	public function __construct( Job $job, int $processed, bool $busy = false ) {
		$this->job       = $job;
		$this->processed = $processed;
		$this->busy      = $busy;
	}

	/**
	 * Job ID.
	 */
	public function job_id(): int {
		return $this->job->id;
	}

	/**
	 * Job status.
	 */
	public function status(): string {
		return $this->job->status;
	}

	/**
	 * Current phase, for example "files" or "seed".
	 */
	public function phase(): string {
		return $this->job->phase;
	}

	/**
	 * Units done in this request.
	 */
	public function processed(): int {
		return $this->processed;
	}

	/**
	 * Whether another request holds the job. Try again shortly.
	 */
	public function is_busy(): bool {
		return $this->busy;
	}

	/**
	 * Whether the job completed.
	 */
	public function is_finished(): bool {
		return JobStatus::COMPLETED === $this->job->status;
	}

	/**
	 * Whether the job stopped for good.
	 */
	public function is_failed(): bool {
		return JobStatus::FAILED === $this->job->status;
	}

	/**
	 * Why the job failed, translated plain text.
	 */
	public function error(): string {
		return $this->job->error;
	}

	/**
	 * Share of the whole job done, 0 to 100, for the progress bar.
	 */
	public function percent_done(): int {
		return self::percent( $this->job );
	}

	/**
	 * Share of a staging job done, 0 to 100, from its phase and the items done in it.
	 *
	 * Each phase has a weight close to its usual share of the time. Copying
	 * files moves with the bytes copied out of the bytes measured, copying
	 * the database with the tables copied. A completed job is at 100, any
	 * other at most 99.
	 *
	 * @param Job $job Provision or removal job.
	 */
	public static function percent( Job $job ): int {
		if ( JobStatus::COMPLETED === $job->status ) {
			return 100;
		}

		$weights = StagingService::JOB_REMOVE === $job->job_type ? self::REMOVE_WEIGHTS : self::PROVISION_WEIGHTS;
		$before  = 0.0;
		foreach ( $weights as $phase => $weight ) {
			if ( $phase === $job->phase ) {
				$share = $before + $weight * self::phase_share( $job );
				return (int) max( 0, min( 99, floor( $share ) ) );
			}
			$before += $weight;
		}
		return 0;
	}

	/**
	 * Items done in the current phase, when the phase counts them.
	 *
	 * @param Job $job Provision or removal job.
	 * @return array{done: int, total: int, unit: string}|null
	 */
	public static function items( Job $job ): ?array {
		if ( StagingService::JOB_PROVISION !== $job->job_type ) {
			return null;
		}
		if ( 'files' === $job->phase ) {
			$total = (int) ( $job->metrics['measured']['files'] ?? 0 );
			if ( $total > 0 ) {
				return array(
					'done'  => min( $total, (int) ( $job->cursor['copy']['files'] ?? 0 ) ),
					'total' => $total,
					'unit'  => 'files',
				);
			}
		}
		if ( 'database' === $job->phase ) {
			$tables = $job->cursor['clone']['tables'] ?? null;
			if ( is_array( $tables ) && array() !== $tables ) {
				return array(
					'done'  => min( count( $tables ), (int) ( $job->cursor['clone']['index'] ?? 0 ) ),
					'total' => count( $tables ),
					'unit'  => 'tables',
				);
			}
		}
		return null;
	}

	/**
	 * Share of the current phase done, 0 to 1.
	 *
	 * @param Job $job Job.
	 */
	private static function phase_share( Job $job ): float {
		if ( StagingService::JOB_PROVISION !== $job->job_type ) {
			return 0.0;
		}
		switch ( $job->phase ) {
			case 'preflight':
				if ( empty( $job->cursor['checked'] ) ) {
					return 0.0;
				}
				return empty( $job->cursor['measure']['finished'] ) ? 0.5 : 0.9;
			case 'files':
				$total = (int) ( $job->metrics['measured']['bytes'] ?? 0 );
				$done  = (int) ( $job->cursor['copy']['bytes'] ?? 0 );
				if ( $total <= 0 ) {
					$items = self::items( $job );
					return null === $items ? 0.0 : self::ratio( $items['done'], $items['total'] );
				}
				return self::ratio( $done, $total );
			case 'database':
				$items = self::items( $job );
				return null === $items ? 0.0 : self::ratio( $items['done'], $items['total'] );
			case 'seed':
				return 'baseline' === ( $job->cursor['pass'] ?? '' ) ? 0.5 : 0.0;
		}
		return 0.0;
	}

	/**
	 * A share between 0 and 1.
	 *
	 * @param int $done  Done.
	 * @param int $total Total.
	 */
	private static function ratio( int $done, int $total ): float {
		return $total > 0 ? max( 0.0, min( 1.0, $done / $total ) ) : 0.0;
	}

	/**
	 * Job metrics: preflight report, measured and copied sizes, seeded counts.
	 *
	 * @return array<string, mixed>
	 */
	public function metrics(): array {
		return $this->job->metrics;
	}
}
