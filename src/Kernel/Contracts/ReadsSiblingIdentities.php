<?php
/**
 * Identity maps that read one local key under several types in one query.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap. A resource written as new is checked against every other type that owns rows
 * of the same table (IdSpaces::siblings()). Asking for each type alone cost a query per type for every new
 * post, and the modules for forms, fields and events added more such types.
 */
interface ReadsSiblingIdentities {

	/**
	 * UUIDs that a local key has under the given types, by type. A type the key has no identity under is left out.
	 *
	 * Answers exactly what uuid_for() answers for each type, with the same exact comparison of keys.
	 *
	 * @param string[] $types     Resource types.
	 * @param string   $local_key Local key.
	 * @return array<string, string>
	 */
	public function uuids_for_key( array $types, string $local_key ): array;
}
