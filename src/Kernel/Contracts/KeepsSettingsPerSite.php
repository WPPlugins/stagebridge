<?php
/**
 * Resources each site keeps for itself.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose resources can become ones each site
 * keeps as it is (such as the settings that bind a site to an outside
 * account). Such a resource is no longer discovered, compared or written. A
 * job planned before that, still holding an item for it, skips the item
 * cleanly instead of failing, and an undo of an earlier deployment that wrote
 * it can still put back the destination's own earlier value from its recovery
 * copy.
 */
interface KeepsSettingsPerSite {

	/**
	 * Whether each site keeps this resource as it is.
	 *
	 * @param string $local_key Local key.
	 */
	public function kept_per_site( string $local_key ): bool;

	/**
	 * Switch rollback mode on or off. While on, a resource each site keeps can be
	 * read, restored from its recovery copy and removed, which only ever puts back
	 * the destination's own earlier state. Off by default and switched off again
	 * as soon as the rollback step ends.
	 *
	 * @param bool $on Whether a rollback is working.
	 */
	public function rollback_mode( bool $on ): void;
}
