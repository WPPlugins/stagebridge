<?php
/**
 * An adapter of another site whose resources others can wait for.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A resource that arrives fills in the links of what was written before it, such as the featured picture of a post
 * or the menu of a menu link. A request that died in between leaves a resource that reads as finished while those
 * links are still empty, so an Undo that goes on writes it again. An adapter that finds what an operation created
 * (FindsOwnCreation) is known to do this. One that wraps the adapter of another site says it here.
 */
interface WaitedFor {

	/**
	 * Whether writing a resource again also links what waited for it.
	 */
	public function links_what_waited(): bool;
}
