<?php
/**
 * Identity maps that read a page of identities in one query.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap. Discovery primes a page of local keys at
 * once instead of asking for each resource's UUID with its own query.
 */
interface PrimesIdentities {

	/**
	 * Read the existing identities of a page of local resources, creating none.
	 *
	 * Found identities stay cached for the request. Misses are returned but
	 * not cached, because another request may map them at any time.
	 *
	 * @param array<string,list<string>> $keys Local keys grouped by resource type.
	 * @return array<string,string|null> UUIDs by "type:key", misses included as null.
	 */
	public function prime_identities( array $keys ): array;

	/**
	 * Read the local keys of a page of resources, creating none. Found ones stay cached for the request.
	 *
	 * @param string[] $uuids Resource UUIDs.
	 */
	public function prime_keys( array $uuids ): void;
}
