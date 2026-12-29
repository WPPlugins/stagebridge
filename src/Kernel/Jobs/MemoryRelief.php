<?php
/**
 * Drops WordPress's runtime cache when a long request has grown.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * A job request reads and writes thousands of posts, terms and settings. WordPress keeps each one it reads
 * in its object cache for the rest of the request, so memory grew with every item: at 20,000 posts one
 * request held more than 100 MB of cached posts. A cache only saves queries, so once the request has grown
 * by STEP since the last drop, its runtime copy is dropped and WordPress reads again what it needs.
 *
 * Only the request's own copy is dropped: the whole cache of WordPress's default (non persistent) cache or a
 * staging scope's private cache, or the runtime copy of a persistent cache through the drop in's own runtime
 * flush. A persistent cache that cannot drop its runtime copy alone is left as it is, since it is shared with
 * the site's visitors.
 *
 * Budget::is_exhausted() calls trim() on every check, so every loop that runs within a request budget has it.
 */
final class MemoryRelief {

	/**
	 * Growth since the last drop that drops the cache again.
	 */
	public const STEP = 8388608;

	/**
	 * Lowest memory use seen since the last drop, 0 before the first check.
	 *
	 * @var int
	 */
	private static $mark = 0;

	/**
	 * Drop the runtime cache when memory grew by STEP since the last drop or the lowest use seen since.
	 *
	 * @return bool Whether it was dropped.
	 */
	public static function trim(): bool {
		$used = memory_get_usage();
		if ( 0 === self::$mark || $used < self::$mark ) {
			self::$mark = $used;
			return false;
		}
		if ( $used - self::$mark < self::STEP ) {
			return false;
		}
		$dropped = self::drop();
		if ( $dropped && function_exists( 'wp_load_alloptions' ) ) {
			// WordPress reads every autoloaded setting again at its next get_option(), at once. Read now, so they
			// are in the mark: 8 MB or more of them would otherwise count as new growth and drop the cache on
			// almost every check.
			wp_load_alloptions();
		}
		// Growth that is not the cache moves the mark too, so it costs one drop for each STEP, not one per check.
		self::$mark = memory_get_usage();
		return $dropped;
	}

	/**
	 * Start again from the current use. For tests, and for a process that runs several requests.
	 */
	public static function reset(): void {
		self::$mark = 0;
	}

	/**
	 * Drop the request's copy of the object cache, where that is only this request's.
	 */
	public static function drop(): bool {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( $cache instanceof \StageBridge\Staging\IsolatedObjectCache ) {
			return $cache->flush_runtime();
		}
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return self::drop_persistent_copy();
		}
		// WordPress's default cache lives only in this request: emptying it is dropping the request's copy.
		if ( ! function_exists( 'wp_cache_supports' ) || ! function_exists( 'wp_cache_flush_runtime' ) || ! wp_cache_supports( 'flush_runtime' ) ) {
			return false;
		}
		return (bool) wp_cache_flush_runtime();
	}

	/**
	 * Drop the request's copy of a persistent object cache, where its drop in can do only that.
	 *
	 * @return bool Whether it was dropped.
	 */
	public static function drop_persistent_copy(): bool {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		// A persistent cache is shared with the site's visitors. Only its own runtime flush is called, never one
		// of WordPress's: for a drop in that has none, WordPress adds one that empties the whole cache through
		// wp_cache_flush(), also when the drop in claims to support it.
		if ( self::drop_in_function( 'wp_cache_flush_runtime' ) && self::drop_in_function( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			return (bool) wp_cache_flush_runtime();
		}
		if ( is_object( $cache ) && method_exists( $cache, 'flush_runtime' ) ) {
			return (bool) $cache->flush_runtime();
		}
		return false;
	}

	/**
	 * Whether a cache function is defined, and not by WordPress itself, so by the object cache drop in.
	 *
	 * @param string $name Function name.
	 */
	private static function drop_in_function( string $name ): bool {
		if ( ! function_exists( $name ) ) {
			return false;
		}
		try {
			$file = ( new \ReflectionFunction( $name ) )->getFileName();
		} catch ( \ReflectionException $e ) {
			return false;
		}
		if ( ! is_string( $file ) ) {
			return false;
		}
		$core = realpath( ABSPATH . 'wp-includes' );
		$real = realpath( $file );
		if ( false === $core || false === $real ) {
			return false;
		}
		return 0 !== strpos( $real, $core . DIRECTORY_SEPARATOR );
	}
}
