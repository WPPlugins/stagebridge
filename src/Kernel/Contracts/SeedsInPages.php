<?php
/**
 * Adapters whose first baseline can be read a page at a time.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an adapter that keeps a planning snapshot (PlanningSnapshot) and so never pages its discovery.
 * A plan needs its whole discovery at once. Giving a new staging site its first identities and baseline does
 * not (PairSeeder): it needs the local keys, then the fingerprints of one page after the other.
 */
interface SeedsInPages {

	/**
	 * Local keys of the resources discover() yields, in its order, without reading any payload.
	 *
	 * @return list<string>
	 */
	public function seeding_keys(): array;

	/**
	 * Fingerprint and field fingerprints of these resources. Creates no identities and keeps nothing it read.
	 *
	 * Called once every resource of the type has its identity, so the values are what discovery settles on
	 * (PlanningSnapshot::settle_discovery()). A resource that is gone is left out.
	 *
	 * @param string[] $keys Local keys from seeding_keys().
	 * @return array<string, array{fingerprint: string, fields: array<string, string>}> By local key.
	 */
	public function seeding_page( array $keys ): array;
}
