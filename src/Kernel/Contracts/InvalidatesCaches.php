<?php
/**
 * Adapter-owned cache invalidation.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose reads may come from a cache another request filled.
 *
 * The adapter runtime calls invalidate() on the destination before it reads
 * a resource to check the expected fingerprint, and scoped wrappers call it
 * inside their database scope after the destination wrote. Only the adapter
 * knows which caches hold its data; never flush a whole site's cache.
 */
interface InvalidatesCaches {

	/**
	 * Drop cached copies of one resource on this site.
	 *
	 * @param string $local_key Local key.
	 */
	public function invalidate( string $local_key ): void;
}
