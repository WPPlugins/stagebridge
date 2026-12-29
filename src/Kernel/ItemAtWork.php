<?php
/**
 * The item a request works on, for a request that PHP ends in the middle.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * PHP can end a request with an error that nothing can catch. Its job and item
 * then stay locked until the leases run out, and the next request starts the
 * same item, which ends the same way.
 *
 * Whoever sees such an end while the request shuts down, and knows that the
 * item itself caused it, calls stopped(). The item then fails like one that
 * threw, its leases are given back, and the next request goes on with the next.
 */
final class ItemAtWork {

	/**
	 * What records that the item at work failed, null when none is.
	 *
	 * @var (callable( \Exception ): void)|null
	 */
	private static $settle = null;

	/**
	 * Run one item.
	 *
	 * @template T
	 * @param callable( \Exception ): void $settle Records that the item failed and gives its leases back.
	 * @param callable(): T                $work   Work.
	 * @return T
	 */
	public static function during( callable $settle, callable $work ) {
		self::$settle = $settle;
		try {
			return $work();
		} finally {
			self::$settle = null;
		}
	}

	/**
	 * PHP ended the request because of the item at work. For shutdown functions only.
	 *
	 * @param \Exception $why What the item fails with.
	 */
	public static function stopped( \Exception $why ): void {
		$settle       = self::$settle;
		self::$settle = null;
		if ( null === $settle ) {
			return;
		}
		try {
			$settle( $why );
		} catch ( \Throwable $ignored ) {
			// The leases run out by themselves, as for every request that died.
			return;
		}
	}
}
