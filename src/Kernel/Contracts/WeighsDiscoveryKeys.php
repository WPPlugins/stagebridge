<?php
/**
 * Adapters that can say how much a page of their discovery costs to read.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an adapter that pages its discovery (PagesDiscovery). Some
 * resources are far larger than others (an Elementor page can hold megabytes),
 * so a page of a fixed number of keys can need more time and memory than one
 * request has. The planner asks for the weight of a page's keys and ends the
 * page early, always keeping at least one key, once the weights add up to its
 * byte budget (Planner::PAGE_BYTES).
 */
interface WeighsDiscoveryKeys {

	/**
	 * Bytes discover_keys() reads for each of these keys, without reading the
	 * payloads themselves. Keys that cost nothing worth counting may be left
	 * out or given 0.
	 *
	 * @param string[] $keys Local keys from discovery_keys().
	 * @return array<int|string, int> Key to bytes.
	 */
	public function discovery_weights( array $keys ): array;
}
