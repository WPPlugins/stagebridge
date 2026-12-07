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
	 * Whether the request should stop before the next unit. Never before the first.
	 */
	public function exhausted(): bool {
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
