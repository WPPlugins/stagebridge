<?php
/**
 * Resources whose reading depends on others of the same job.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A write of another resource, such as the field group that describes a value, changes how this one reads though
 * nobody changed what is stored. What is stored itself, as noted at the check, tells the two apart.
 */
interface ReadsAsStored {

	/**
	 * Hash of what this site stores for a resource, whatever it means. Null when there is nothing.
	 *
	 * @param string $local_key Local key on this site.
	 */
	public function stored_state( string $local_key ): ?string;
}
