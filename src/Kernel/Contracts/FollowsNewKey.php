<?php
/**
 * Resources this site's own rows point to by local key.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resources are deleted for good and made again under a new local key by an
 * Undo, while rows only this site has still name the old key: a menu link a person placed under one the pull
 * removed. StageBridge's own references are by UUID and need nothing.
 */
interface FollowsNewKey extends ResourceAdapter {

	/**
	 * Point the site's own rows from the old key of a resource to its new one. Repeating it changes nothing.
	 *
	 * @param string $old_key Key the resource had, which nothing has any more.
	 * @param string $new_key Its key now.
	 */
	public function follow_new_key( string $old_key, string $new_key ): void;
}
