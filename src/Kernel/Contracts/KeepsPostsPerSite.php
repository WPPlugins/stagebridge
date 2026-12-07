<?php
/**
 * Posts each site keeps for itself.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter of posts, when a plugin manages some of them by itself on a site
 * (ManagedPosts). Such a post is no longer discovered, so a job planned before that, or a resource whose
 * identity names the post on one site only, may still hold an item for it. The executor asks both sites,
 * each about its own local key, and skips the item cleanly instead of reading, writing or removing anything.
 */
interface KeepsPostsPerSite {

	/**
	 * The local keys of the posts this site keeps for itself, without repeats. Empty on a site with none.
	 *
	 * @return list<string>
	 */
	public function kept_posts(): array;
}
