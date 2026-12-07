<?php
/**
 * Resources an adapter never syncs.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter with exclusions (the file engine). A job planned
 * before a release added an exclusion may still hold an item for such a resource.
 * The item is skipped cleanly instead of failing or being reported, and nothing
 * is read, written or removed for it.
 */
interface ExcludesResources {

	/**
	 * Whether this resource is excluded.
	 *
	 * @param string $local_key Local key.
	 */
	public function is_excluded( string $local_key ): bool;
}
