<?php
/**
 * Community adapter module registration.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/** Register cheap shells on each site, even when the destination plugin is missing. */
interface AdapterModule extends Module {
	/**
	 * Add adapters in dependency order; claim owned post types through References.
	 * Never load plugin classes or discover data here. SourceActivity gates work.
	 *
	 * @param AdapterRegistry $registry Community registry.
	 * @param LocalSite       $site Site-local storage and identities.
	 * @param bool            $running_site Whether this is the actual running site.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void;

	/**
	 * Tables excluded from generic provisioning, without site prefix.
	 * Derived, transactional and definitions tables require plugin-owned APIs.
	 * Classification must remain available while the plugin is inactive.
	 *
	 * @return array<string, string> Table to derived, transactional or definitions.
	 */
	public function table_classifications(): array;
}
