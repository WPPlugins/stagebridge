<?php
/**
 * Work budget of one browser request.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Files\WorkBudget;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a fresh budget for every request the browser coordinator makes.
 *
 * The time adapts to the host (Daniel, 2026-11-17): up to two thirds of
 * max_execution_time in whole seconds, at most 25 seconds and never below 10.
 * No limit (0), or one PHP does not report, means 25 seconds. Decided for
 * Daniel on 2026-11-19, at his request: never more than the larger of the
 * limit minus 3 seconds and two thirds of the limit (rounded down), and
 * never below 1 second, so PHP is not stopped mid step and a longer limit
 * never gives less time (1 and 2 give 1, 3 gives 2, 4 gives 2, 5 gives 3,
 * 6 gives 4, 10 gives 7, 12 gives 9, 15 gives 10, 30 gives 20). Memory is 80
 * percent of the memory limit. Sites can lower or raise them with the
 * stagebridge_request_budget filter.
 *
 * Every step holds the job lease under its own token for SyncKernel::JOB_LEASE_TTL
 * (60 seconds), well beyond the longest budget, so a retried request waits.
 */
final class RequestBudget {

	/**
	 * Seconds of work per request when PHP has no time limit, and the most on any host.
	 */
	public const DEFAULT_SECONDS = 25.0;

	/**
	 * The fewest seconds of work per request.
	 */
	public const MIN_SECONDS = 10.0;

	/**
	 * Seconds kept free below max_execution_time.
	 */
	public const HEADROOM_SECONDS = 3.0;

	/**
	 * Seconds a step of a full restore works at most, so a reopened page waits at most that long for a closed tab's request.
	 */
	public const RESTORE_SECONDS = 12.0;

	/**
	 * Seconds no request of the running kind works longer than, or null for none.
	 *
	 * @var float|null
	 */
	private static $ceiling = null;

	/**
	 * Limit the seconds of every budget made until it is lifted with null. A host filter still has the last word.
	 *
	 * @param float|null $seconds Ceiling, or null to lift it.
	 */
	public static function ceiling( ?float $seconds ): void {
		self::$ceiling = $seconds;
	}

	/**
	 * Seconds, items and memory for one request.
	 *
	 * @return array{seconds: float, max_items: int, memory_bytes: int}
	 */
	public static function values(): array {
		return self::for_limits( (string) ini_get( 'max_execution_time' ), (string) ini_get( 'memory_limit' ) );
	}

	/**
	 * Seconds, items and memory for one request on a host with these PHP limits.
	 *
	 * @param string $max_execution_time The max_execution_time setting, 0 for none.
	 * @param string $memory_limit       The memory_limit setting, such as 128M, or -1 for none.
	 * @return array{seconds: float, max_items: int, memory_bytes: int}
	 */
	public static function for_limits( string $max_execution_time, string $memory_limit ): array {
		$seconds = self::DEFAULT_SECONDS;
		$limit   = (int) $max_execution_time;
		if ( $limit > 0 ) {
			$seconds = min( self::DEFAULT_SECONDS, max( self::MIN_SECONDS, (float) intdiv( $limit * 2, 3 ) ) );
			// Room for PHP to finish the step and answer, growing with the limit.
			$seconds = min( $seconds, (float) max( 1, max( $limit - (int) self::HEADROOM_SECONDS, intdiv( $limit * 2, 3 ) ) ) );
		}

		if ( null !== self::$ceiling ) {
			$seconds = min( $seconds, self::$ceiling );
		}

		$memory = (int) wp_convert_hr_to_bytes( $memory_limit );

		/**
		 * Filter the work budget of one StageBridge request.
		 *
		 * @param array<string, mixed> $budget Seconds of work, items per request (0 for no limit) and memory ceiling in bytes (0 for none).
		 */
		$values = (array) apply_filters(
			'stagebridge_request_budget',
			array(
				'seconds'      => $seconds,
				'max_items'    => 0,
				'memory_bytes' => $memory > 0 ? (int) ( $memory * 0.8 ) : 0,
			)
		);

		return array(
			'seconds'      => max( 1.0, self::number( $values, 'seconds', $seconds ) ),
			'max_items'    => max( 0, (int) self::number( $values, 'max_items', 0 ) ),
			'memory_bytes' => max( 0, (int) self::number( $values, 'memory_bytes', 0 ) ),
		);
	}

	/**
	 * A number from filtered values, which another plugin may have changed to anything.
	 *
	 * @param array<mixed> $values   Filtered values.
	 * @param string       $key      Key.
	 * @param float        $fallback Value when the key is missing or not numeric.
	 */
	private static function number( array $values, string $key, float $fallback ): float {
		return isset( $values[ $key ] ) && is_numeric( $values[ $key ] ) ? (float) $values[ $key ] : $fallback;
	}

	/**
	 * A fresh kernel budget for this request.
	 */
	public static function kernel(): Budget {
		$values = self::values();
		return new Budget( $values['seconds'], $values['max_items'], $values['memory_bytes'] );
	}

	/**
	 * A fresh file engine budget for this request, starting now.
	 *
	 * @param Clock $clock Clock.
	 */
	public static function files( Clock $clock ): WorkBudget {
		$values = self::values();
		/**
		 * Limit bytes copied or verified by the file engine per request (0 for no byte limit).
		 *
		 * @param int $bytes Maximum file work bytes.
		 */
		$bytes = max( 0, (int) apply_filters( 'stagebridge_file_request_bytes', 0 ) );
		return new WorkBudget( $clock, $values['seconds'], $bytes, $values['memory_bytes'] );
	}
}
