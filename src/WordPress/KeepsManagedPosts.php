<?php
/**
 * Overlay adapters whose local key is a post ID leave out the posts a plugin manages itself.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * For an adapter that implements Kernel\Contracts\KeepsPostsPerSite and keys its resources by the owner's post
 * ID (Yoast, Rank Math, Astra and Elementor designs). Their data for a post ManagedPosts keeps on one site is
 * never discovered there, so the other site would plan to delete it. The executor, the review and the planner's
 * summary skip such an item the same way as the post's own.
 */
trait KeepsManagedPosts {

	/**
	 * The posts this site's plugins manage by themselves, as local keys.
	 *
	 * @return list<string>
	 */
	public function kept_posts(): array {
		return array_map( 'strval', ManagedPosts::ids() );
	}
}
