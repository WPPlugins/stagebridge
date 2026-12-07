<?php
/**
 * Resources a site keeps unique by name.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A resource type WordPress keeps unique by some export fields, such as a menu by
 * its name and its slug. Creating one where another resource of the type has the
 * same value would fail or make a renamed copy, so the planner never offers to
 * create it there: it says which resource is in the way (Kernel\ParentFollowers).
 *
 * StageBridge never links two resources by these fields: identities only come from
 * StageBridge itself.
 *
 * A declaration, the same on every site, so the kernel may ask either site's adapter.
 */
interface HasNaturalKey extends ResourceAdapter {

	/**
	 * Export fields any one of which must be unique among the resources of this type on one site.
	 *
	 * @return list<string>
	 */
	public function natural_key_fields(): array;
}
