<?php
/**
 * Per request work budget for the file engine.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Contracts\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Limits hashing and copying in one request by time and bytes, so shared
 * hosts never reach max_execution_time. Work is done in chunks and the budget
 * is checked between chunks; at least one chunk is always done so a job
 * cannot stall.
 *
 * In planning, that first chunk goes to the oldest unfinished hashing work:
 * the file indexes sharing this budget (both sites of a pair) enlist, and
 * when the first planning scan of a request starts, the one whose file has
 * waited longest for a chunk hashes exactly one chunk of it first. Otherwise work that recurs on every request, such as
 * hashing a file that keeps changing, could take that chunk every time and
 * starve everything after it.
 */
final class WorkBudget {

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Seconds per request, 0 for no limit.
	 *
	 * @var float
	 */
	private $seconds;

	/**
	 * Bytes per request, 0 for no limit.
	 *
	 * @var int
	 */
	private $max_bytes;

	/**
	 * Request memory ceiling, or zero for none.
	 *
	 * @var int
	 */
	private $memory_bytes;

	/**
	 * Start of the current request.
	 *
	 * @var float
	 */
	private $started = 0.0;

	/**
	 * Bytes charged in the current request.
	 *
	 * @var int
	 */
	private $bytes = 0;

	/**
	 * Number of the current request.
	 *
	 * @var int
	 */
	private $request = 0;

	/**
	 * Request in which the oldest waiting work was resumed.
	 *
	 * @var int
	 */
	private $resumed = 0;

	/**
	 * File indexes sharing this budget.
	 *
	 * @var list<\WeakReference<SiteFiles>>
	 */
	private $indexes = array();

	/**
	 * Constructor. The request starts now.
	 *
	 * @param Clock $clock     Clock.
	 * @param float $seconds   Seconds per request, 0 for no limit.
	 * @param int   $max_bytes Bytes per request, 0 for no limit.
	 * @param int   $memory_bytes Memory ceiling, 0 for none.
	 */
	public function __construct( Clock $clock, float $seconds = 0.0, int $max_bytes = 0, int $memory_bytes = 0 ) {
		$this->memory_bytes = $memory_bytes;
		$this->clock        = $clock;
		$this->seconds      = $seconds;
		$this->max_bytes    = $max_bytes;
		$this->restart();
	}

	/**
	 * Start a new request.
	 */
	public function restart(): void {
		$this->started = $this->clock->now();
		$this->bytes   = 0;
		++$this->request;
	}

	/** The time by the clock this budget is measured with. */
	public function now(): float {
		return $this->clock->now();
	}

	/**
	 * Number of the current request, which changes on every restart.
	 */
	public function request(): int {
		return $this->request;
	}

	/**
	 * Share this budget with a file index.
	 *
	 * @param SiteFiles $index File index.
	 */
	public function enlist( SiteFiles $index ): void {
		$this->indexes[] = \WeakReference::create( $index );
	}

	/**
	 * Once per request, when a planning scan starts: give the file that has waited longest one chunk first.
	 *
	 * Reads one small record per enlisted index and does nothing when no file is waiting.
	 */
	public function resume_oldest(): void {
		if ( $this->resumed === $this->request ) {
			return;
		}
		$this->resumed = $this->request;

		$oldest = null;
		$since  = PHP_INT_MAX;
		foreach ( $this->indexes as $reference ) {
			$index   = $reference->get();
			$waiting = null === $index ? null : $index->waiting_since();
			if ( null !== $waiting && $waiting < $since ) {
				$oldest = $index;
				$since  = $waiting;
			}
		}
		if ( null !== $oldest ) {
			$oldest->resume_waiting();
		}
	}

	/**
	 * Change the byte limit.
	 *
	 * @param int $max_bytes Bytes per request, 0 for no limit.
	 */
	public function limit_bytes( int $max_bytes ): void {
		$this->max_bytes = $max_bytes;
	}

	/**
	 * Record work done.
	 *
	 * @param int $bytes Bytes hashed or copied.
	 */
	public function charge( int $bytes ): void {
		$this->bytes += $bytes;
	}

	/**
	 * Bytes charged in the current request.
	 */
	public function charged(): int {
		return $this->bytes;
	}

	/**
	 * Whether this request has charged nothing and used under half its time.
	 *
	 * Work that cannot finish in a fresh request is a host limit. The same work
	 * starting late in a busy request is an ordinary yield.
	 */
	public function fresh(): bool {
		if ( 0 !== $this->bytes || ( $this->memory_bytes > 0 && memory_get_usage( true ) >= $this->memory_bytes ) ) {
			return false;
		}
		return $this->seconds <= 0 || $this->clock->now() - $this->started < $this->seconds / 2;
	}

	/**
	 * Whether the request should stop before the next chunk.
	 */
	public function exhausted(): bool {
		if ( $this->memory_bytes > 0 && memory_get_usage( true ) >= $this->memory_bytes ) {
			return true;
		}
		if ( $this->max_bytes > 0 && $this->bytes >= $this->max_bytes ) {
			return true;
		}
		return $this->seconds > 0 && $this->clock->now() - $this->started >= $this->seconds;
	}
}
