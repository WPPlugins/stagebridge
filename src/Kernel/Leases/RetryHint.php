<?php
/**
 * How long a browser waits before asking again about a busy job.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Leases;

defined( 'ABSPATH' ) || exit;

/**
 * The wait follows the time the holder's lease has left, never longer than MAX, so a request that ends early is noticed soon.
 */
final class RetryHint {

	/**
	 * Most seconds to wait before asking again.
	 */
	public const MAX = 3;

	/**
	 * Seconds to wait.
	 *
	 * @param int|null $expires_at When the holder's lease ends, or null when nobody holds it.
	 * @param int      $now        Current time.
	 */
	public static function seconds( ?int $expires_at, int $now ): int {
		if ( null === $expires_at ) {
			return 1;
		}
		return max( 1, min( self::MAX, $expires_at - $now ) );
	}

	/**
	 * Seconds until a backoff the job saved ends.
	 *
	 * @param float $at  When the backoff ends.
	 * @param int   $now Current time.
	 */
	public static function until( float $at, int $now ): int {
		return max( 1, min( self::MAX, (int) ceil( $at - $now ) ) );
	}
}
