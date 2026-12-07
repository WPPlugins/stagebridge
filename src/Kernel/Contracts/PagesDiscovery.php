<?php
/**
 * Adapters whose discovery can be read a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Resources\DiscoveredResource;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter. Planning can then break off inside the type
 * and continue in a later request from the next page (Planner::plan_page()),
 * instead of discovering and comparing every resource in one request.
 */
interface PagesDiscovery {

	/**
	 * Whether this adapter pages its discovery. A wrapper answers for the
	 * adapter it wraps.
	 */
	public function pages_discovery(): bool;

	/**
	 * Local keys discover() may yield, in its order (the order items run,
	 * parents first), without reading any payload. Keys of resources
	 * discover() leaves out may be listed too. The planner pages them in
	 * ascending order, which no edit changes, and keeps this order for the
	 * run order (Planner::order()).
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array;

	/**
	 * What discover() yields for these keys, in the order given.
	 *
	 * @param string[] $keys Local keys from discovery_keys().
	 * @return iterable<DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable;

	/**
	 * Which of these keys discover() would yield, without reading payloads
	 * where the adapter can avoid it.
	 *
	 * @param string[] $keys Local keys.
	 * @return list<string>
	 */
	public function discovers( array $keys ): array;
}
