<?php
/**
 * Per request work budget.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Limits on time, items and memory for one request, so shared hosts never hit their limits.
 */
final class Budget {

	/**
	 * Seconds of work.
	 *
	 * @var float
	 */
	private $seconds;

	/**
	 * Items per request, 0 for no limit.
	 *
	 * @var int
	 */
	private $max_items;

	/**
	 * Memory ceiling in bytes, 0 for no limit.
	 *
	 * @var int
	 */
	private $memory_bytes;

	/**
	 * Constructor.
	 *
	 * @param float $seconds      Seconds of work.
	 * @param int   $max_items    Items per request, 0 for no limit.
	 * @param int   $memory_bytes Memory ceiling in bytes, 0 for no limit.
	 */
	public function __construct( float $seconds, int $max_items = 0, int $memory_bytes = 0 ) {
		$this->seconds      = $seconds;
		$this->max_items    = $max_items;
		$this->memory_bytes = $memory_bytes;
	}

	/**
	 * Seconds of work.
	 */
	public function seconds(): float {
		return $this->seconds;
	}

	/**
	 * Items per request, 0 for no limit.
	 */
	public function max_items(): int {
		return $this->max_items;
	}

	/**
	 * Memory ceiling in bytes, 0 for no limit.
	 */
	public function memory_bytes(): int {
		return $this->memory_bytes;
	}

	/**
	 * Whether the request should stop before the next item.
	 *
	 * Every check first drops WordPress's runtime cache when the request grew by a few megabytes
	 * (MemoryRelief), so what a loop read for earlier items is not counted against the memory left.
	 *
	 * @param float $elapsed   Seconds spent.
	 * @param int   $processed Items processed.
	 */
	public function is_exhausted( float $elapsed, int $processed ): bool {
		MemoryRelief::trim();
		if ( $elapsed >= $this->seconds ) {
			return true;
		}
		if ( $this->max_items > 0 && $processed >= $this->max_items ) {
			return true;
		}
		return $this->memory_bytes > 0 && memory_get_usage() >= $this->memory_bytes;
	}
}
