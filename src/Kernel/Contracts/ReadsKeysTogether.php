<?php
/**
 * Identity maps that read many identities in a few queries.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap. Read from the database, never from what the request remembers, and a refused read is
 * an error (Answered), never a missing identity.
 */
interface ReadsKeysTogether {

	/**
	 * UUIDs that local keys have under the given types, as ReadsSiblingIdentities::uuids_for_key() answers for one.
	 *
	 * @param string[] $types      Resource types.
	 * @param string[] $local_keys Local keys.
	 * @return array<int|string, array<string, string>> UUID by type, by local key. A key without one is left out.
	 */
	public function uuids_for_keys( array $types, array $local_keys ): array;

	/**
	 * Local keys of UUIDs, as IdentityMap::local_key_for() answers for one.
	 *
	 * @param string[] $uuids Resource UUIDs.
	 * @return array<string, string> Local key by UUID. One that is not on this site is left out.
	 */
	public function local_keys_for( array $uuids ): array;
}
