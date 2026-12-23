<?php
/**
 * Safety requirements of single resources, cheap enough for ordinary content.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Like ResourceGuard, for adapters whose resources are many and seldom held back: the resource is not read
 * first, so the adapter answers null at once for a resource it has no rule for or does not have.
 */
interface ItemGuard {

	/**
	 * Why a resource stays as it is on each site, translated, or null. Asked for both sites, while a write or a
	 * removal is planned and again before it is done.
	 *
	 * @param string $local_key Local key on this site.
	 */
	public function item_requirement( string $local_key ): ?string;
}
