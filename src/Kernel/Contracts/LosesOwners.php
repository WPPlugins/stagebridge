<?php
/**
 * Resources that belong to something only a record names.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an adapter: it reads and writes a resource only while something says who owns it (a plugin's
 * settings). Without an owner a resource reads as missing, which would look to an Undo like one somebody changed or
 * one already put back. Undo asks this first, leaves such a resource as it is and says so.
 */
interface LosesOwners extends ResourceAdapter {

	/**
	 * Whether there is something to undo that this adapter can no longer read or write, not even while a rollback works.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $was_here  Whether it existed before the push or pull. One that did not and is gone by now needs nothing.
	 */
	public function lost_owner( string $local_key, bool $was_here ): bool;
}
