<?php
/**
 * Resources whose row can hold fields StageBridge does not know.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter. A category, a menu link or a post can hold fields of other plugins that no payload
 * names, such as a category's picture. Nothing copies them between the sites, but deleting the resource deletes them,
 * so the recovery copy of a removal keeps them and an Undo that makes the resource again puts them back.
 *
 * They can hold secrets and stored objects. So they are kept only inside the protected recovery copy, read and
 * written as the text the database holds, never unserialized, never compared and never named to anyone.
 */
interface KeepsUnknownFields {

	/**
	 * Whether resources of this adapter have such fields. A wrapper answers for what it wraps.
	 */
	public function keeps_unknown_fields(): bool;

	/**
	 * Whether a resource that is not there now still has its row, in the trash, so that Undo brings it back with everything on it.
	 *
	 * @param string $local_key Local key.
	 */
	public function keeps_row( string $local_key ): bool;

	/**
	 * The fields of a resource, in the order they were stored, each as its name and value in base64 (null for no value).
	 *
	 * @param string $local_key Local key.
	 * @return list<array{0: string, 1: string|null}>
	 * @throws \RuntimeException When they cannot be read or kept.
	 */
	public function unknown_fields( string $local_key ): array;

	/**
	 * Right after an Undo made the resource again, and before anything else is written to it: whether these fields
	 * can go back. What other plugins put in them while it was made goes. After a request that died it cannot be
	 * told from what a person wrote since, so then it stays and this says no.
	 *
	 * @param string                                 $local_key Local key.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $just_made Whether this very request made it.
	 */
	public function clear_unknown_fields( string $local_key, array $rows, bool $just_made ): bool;

	/**
	 * Put the fields back that the resource does not have, once everything else is undone. Run again it adds nothing.
	 *
	 * @param string                                 $local_key Local key.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @throws \RuntimeException When the database did not take them.
	 */
	public function restore_unknown_fields( string $local_key, array $rows ): void;
}
