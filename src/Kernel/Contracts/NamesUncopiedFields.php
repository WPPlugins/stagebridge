<?php
/**
 * Resources that can hold fields StageBridge does not copy, which the review then says.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter. A field of another plugin on a menu link can hide it from some visitors. It stays
 * behind when the link is copied, so the review says that there are such fields. It never says which or what they hold.
 */
interface NamesUncopiedFields {

	/**
	 * Which of some resources hold a field that is not copied, and has a value.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 */
	public function with_uncopied_fields( array $local_keys ): array;
}
