<?php
/**
 * Grouped resource adapter contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose resources only work together, such as the files of one plugin.
 *
 * When any resource of a group is a conflict, the planner holds every other
 * change in that group as a conflict too, so a group is never left half
 * updated (for example a plugin with files from two versions).
 */
interface GroupedAdapter extends ResourceAdapter {

	/**
	 * Group of a local key, or an empty string when it belongs to none.
	 *
	 * @param string $local_key Local key.
	 */
	public function group_of( string $local_key ): string;
}
