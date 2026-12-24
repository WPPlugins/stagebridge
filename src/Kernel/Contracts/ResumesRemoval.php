<?php
/**
 * Resources WordPress deletes for good, in many steps.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resources have no trash: menu links, menus, categories and tags. WordPress
 * deletes such a resource with many queries, so a request can die between two of them.
 */
interface ResumesRemoval {

	/**
	 * Look again at a resource whose removal by this same operation was cut off, before it is compared.
	 *
	 * Drops what a persistent object cache still holds of it, and says whether what is left can only be the
	 * rest of WordPress's own delete. Such a rest is no change by a person: the removal is finished, and the
	 * copy taken before it is what Undo brings back.
	 *
	 * @param string $local_key Local key.
	 * @throws \RuntimeException When the database does not answer.
	 */
	public function rest_of_removal( string $local_key ): bool;
}
