<?php
/**
 * Resources that Undo never removes, and what they use.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resources stay when Undo takes back the pull or push that created
 * them, such as products (ResourceGuard refuses their removal). What such a resource shows, its pictures
 * for example, stays with it, or the resource left on the site would lose it.
 */
interface StaysAfterUndo {

	/**
	 * Those of these resources that stay, and what they use on this site. Reads only, in bounded queries. A
	 * resource that is gone or in the trash does not stay, and one Undo may remove is left out.
	 *
	 * @param string[] $local_keys Local keys of resources the pull or push created.
	 * @return array<string, list<string>> Local keys by resource type. Files are named by portable path.
	 */
	public function used_by( array $local_keys ): array;
}
