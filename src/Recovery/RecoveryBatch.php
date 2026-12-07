<?php
/**
 * Bounded recovery cursor checkpoints.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

defined( 'ABSPATH' ) || exit;

/** Checkpoint small, replayable units without a database write per file. */
final class RecoveryBatch {

	private const UNITS   = 250;
	private const SECONDS = 2.0;

	/**
	 * Completed units since the last checkpoint.
	 *
	 * @var int
	 */
	private $units = 0;

	/**
	 * Start of this batch.
	 *
	 * @var float
	 */
	private $started;

	/**
	 * Start a checkpoint interval.
	 *
	 * @param float $now Current clock time.
	 */
	public function __construct( float $now ) {
		$this->started = $now;
	}

	/**
	 * Record a completed unit and decide whether to persist its cursor.
	 *
	 * @param float $now Current clock time.
	 */
	public function due( float $now ): bool {
		++$this->units;
		return $this->units >= self::UNITS || $now - $this->started >= self::SECONDS;
	}
}
