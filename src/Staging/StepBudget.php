<?php
/**
 * Work budget of one provisioning request.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Time, units of work and memory one request may spend.
 *
 * A unit is one finished piece of work: a copied file or chunk, a batch
 * of rows, a seeded resource type. At least one unit always runs, so a
 * tight budget can slow a job down but never stall it.
 */
final class StepBudget {

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Seconds, 0 for no limit.
	 *
	 * @var float
	 */
	private $seconds;

	/**
	 * Units, 0 for no limit.
	 *
	 * @var int
	 */
	private $max_units;

	/**
	 * Memory ceiling in bytes, 0 for no limit.
	 *
	 * @var int
	 */
	private $memory_bytes;

	/**
	 * Start of the request.
	 *
	 * @var float
	 */
	private $started;

	/**
	 * Units done.
	 *
	 * @var int
	 */
	private $units = 0;

	/**
	 * Whether the request must stop now.
	 *
	 * @var bool
	 */
	private $stopped = false;

	/**
	 * Seconds between two looks at the job's lease. Well under the lease's own time, so a request
	 * that was never away longer than this still holds it.
	 */
	private const HOLD_SECONDS = 20.0;

	/**
	 * Renews the job's lease and tells whether this request still holds it, null when nobody else can work on the job.
	 *
	 * @var (callable(): bool)|null
	 */
	private $renew;

	/**
	 * When the lease was last known to be held.
	 *
	 * @var float
	 */
	private $held_at = 0.0;

	/**
	 * Whether another request took the job over.
	 *
	 * @var bool
	 */
	private $lost = false;

	/**
	 * Whether a write is allowed although the job is lost.
	 *
	 * @var bool
	 */
	private $undoing = false;

	/**
	 * Constructor. The request starts now.
	 *
	 * @param Clock $clock        Clock.
	 * @param float $seconds      Seconds, 0 for no limit.
	 * @param int   $max_units    Units, 0 for no limit.
	 * @param int   $memory_bytes Memory ceiling, 0 for no limit.
	 */
	public function __construct( Clock $clock, float $seconds, int $max_units = 0, int $memory_bytes = 0 ) {
		$this->clock        = $clock;
		$this->seconds      = $seconds;
		$this->max_units    = $max_units;
		$this->memory_bytes = $memory_bytes;
		$this->started      = $clock->now();
	}

	/**
	 * Budget of a kernel request budget.
	 *
	 * @param Budget $budget Kernel budget.
	 * @param Clock  $clock  Clock.
	 */
	public static function from( Budget $budget, Clock $clock ): self {
		return new self( $clock, $budget->seconds(), $budget->max_items(), $budget->memory_bytes() );
	}

	/**
	 * Stop this request once it no longer holds the job's lease.
	 *
	 * @param callable $renew Renews the lease and tells whether this request still holds it.
	 * @param float    $since When the lease was taken, or just before.
	 * @phpstan-param callable(): bool $renew
	 */
	public function hold( callable $renew, float $since ): void {
		$this->renew   = $renew;
		$this->held_at = $since;
	}

	/**
	 * Whether this request still holds the job. A request that hung for longer than its lease may find that
	 * another one went on with the job, and that another site is in the same place now.
	 *
	 * @phpstan-impure
	 */
	public function held(): bool {
		if ( $this->lost || null === $this->renew ) {
			return ! $this->lost;
		}
		$now = $this->clock->now();
		if ( abs( $now - $this->held_at ) < self::HOLD_SECONDS ) {
			return true;
		}
		$this->held_at = $now;
		$this->lost    = ! ( $this->renew )();
		return ! $this->lost;
	}

	/**
	 * Go on only while this request holds the job.
	 *
	 * @throws LostJob When another request took the job over.
	 */
	public function require_held(): void {
		if ( ! $this->held() ) {
			throw new LostJob( 'Another request went on with this job.' );
		}
	}

	/**
	 * Look at the lease right before each statement that changes a database, on live or on staging.
	 *
	 * A WordPress "query" filter, added for the length of one step, so that no write is left out.
	 *
	 * @param mixed $query SQL.
	 * @return mixed The same SQL.
	 * @throws LostJob When another request took the job over.
	 */
	public function guard_query( $query ) {
		if ( ! $this->undoing && is_string( $query ) && 1 === preg_match( '/^\s*(?:INSERT|REPLACE|UPDATE|DELETE|CREATE|DROP|ALTER|RENAME|TRUNCATE)\b/i', $query ) ) {
			$this->require_held();
		}
		return $query;
	}

	/**
	 * Take back what this request did to another site, although it lost the job.
	 *
	 * @param callable $work Work.
	 * @phpstan-param callable(): void $work
	 */
	public function undo( callable $work ): void {
		$this->undoing = true;
		try {
			$work();
		} finally {
			$this->undoing = false;
		}
	}

	/**
	 * Record finished units.
	 *
	 * @param int $units Units.
	 */
	public function done( int $units = 1 ): void {
		$this->units += $units;
	}

	/**
	 * End the request now, for example when the file engine asked for another request.
	 */
	public function stop(): void {
		$this->stopped = true;
	}

	/**
	 * Units done in this request.
	 */
	public function units(): int {
		return $this->units;
	}

	/**
	 * Whether the request should stop before the next unit. Never before the first, unless it lost the job.
	 */
	public function exhausted(): bool {
		// The look at the lease comes last, right before the next unit.
		return $this->spent() || ! $this->held();
	}

	/**
	 * Whether the time, units or memory of this request are used up.
	 */
	private function spent(): bool {
		if ( $this->stopped ) {
			return true;
		}
		if ( 0 === $this->units ) {
			return false;
		}
		if ( $this->max_units > 0 && $this->units >= $this->max_units ) {
			return true;
		}
		if ( $this->seconds > 0 && $this->clock->now() - $this->started >= $this->seconds ) {
			return true;
		}
		return $this->memory_bytes > 0 && memory_get_usage() >= $this->memory_bytes;
	}

	/**
	 * Seconds left in this request, or null when time is not limited.
	 */
	public function seconds_left(): ?float {
		return $this->seconds > 0 ? max( 0.0, $this->seconds - ( $this->clock->now() - $this->started ) ) : null;
	}

	/**
	 * Budget for the file engine for the rest of this request.
	 */
	public function work_budget(): WorkBudget {
		$left = $this->seconds > 0 ? max( 1.0, $this->seconds - ( $this->clock->now() - $this->started ) ) : 0.0;
		return new WorkBudget( $this->clock, $left );
	}
}
