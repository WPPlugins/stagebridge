<?php
/**
 * A resource that only exists inside its parent.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A resource that is invisible without its parent, such as a menu item without its menu.
 *
 * Kernel rule: such a resource is never written on a site where its parent is not.
 * The planner holds it with its parent (Kernel\ParentFollowers): it is written only
 * when its parent is there or this job creates it. A parent the destination deleted
 * while the source changed what is in it is a conflict, decided for the parent and
 * its children together. The executor checks again before each write and skips a
 * child whose parent did not arrive.
 *
 * Both methods are declarations, the same on every site, so the kernel may ask
 * either site's adapter.
 */
interface NeedsParent extends ResourceAdapter {

	/**
	 * Resource type of the parent.
	 */
	public function parent_type(): string;

	/**
	 * Export field that holds the parent's UUID.
	 */
	public function parent_field(): string;
}
