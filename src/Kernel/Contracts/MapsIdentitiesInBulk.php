<?php
/**
 * Identity maps that read and write a page of identities in a few queries.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap. Seeding gives a whole page of resources their
 * identities at once instead of checking and writing each one with its own
 * queries. The rules stay those of map(): a UUID names one resource, and a
 * local resource never gets a second UUID, also when another request maps
 * the same resource at the same time.
 */
interface MapsIdentitiesInBulk {

	/**
	 * UUID of each local key, giving a new UUID to each key that has none.
	 *
	 * When another request gives the same key a UUID at the same time, the
	 * identity written first is kept by both, and the other is unmapped.
	 *
	 * @param string   $type Resource type.
	 * @param string[] $keys Local keys, empty keys are ignored.
	 * @return array<int|string, string> UUID by local key (PHP keeps numeric keys as integers).
	 */
	public function claim_many( string $type, array $keys ): array;

	/**
	 * Record many mappings, as map() would one after the other.
	 *
	 * @param list<array{0: string, 1: string, 2: string}> $mappings UUID, resource type and local key of each.
	 * @throws \RuntimeException When a local resource already has, or was just given, another identity.
	 */
	public function map_many( array $mappings ): void;

	/**
	 * Every local key of a type that has an identity here, read a page at a time.
	 *
	 * @param string $type Resource type.
	 * @return iterable<string, string> Local key by UUID.
	 */
	public function mapped( string $type ): iterable;
}
