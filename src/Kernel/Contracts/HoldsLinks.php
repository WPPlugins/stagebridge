<?php
/**
 * Resources with links to other resources among their fields.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose payload has fields that name other resources, such as a page's parent or a
 * post's featured picture.
 *
 * A write never empties such a field where the destination has a good link only because what the new link names is
 * not there (Kernel\AbsentLinks). Every method reads the adapter's own site only.
 */
interface HoldsLinks {

	/**
	 * UUIDs the link fields of a payload name that this site does not have.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacking_links( array $payload ): array;

	/**
	 * Link fields of a resource here that hold a link which cannot be read, such as one to a page in the trash.
	 * They read as empty in the payload, but nobody cleared them.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function lost_links( string $local_key ): array;

	/**
	 * What lost_links() finds with the local ID each holds, to keep beside a recovery copy, which cannot name it.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, int>
	 */
	public function unread_links( string $local_key ): array;

	/**
	 * Undo: put such links back where the resource has none now. One whose target can be read again, or is gone, stays out.
	 *
	 * @param string             $local_key Local key.
	 * @param array<string, int> $links     What unread_links() returned.
	 */
	public function restore_unread_links( string $local_key, array $links ): void;

	/**
	 * A payload about to be written over a resource here, with the links it would lose for no reason as they are here.
	 *
	 * @param string               $local_key Local key of the resource it is written over.
	 * @param array<string, mixed> $payload   Payload to write.
	 * @param string[]             $absent    UUIDs that are not here and do not come.
	 * @param string[]             $lost      Fields the source lost without a person clearing them (lost_links()).
	 * @return array<string, mixed>
	 */
	public function keep_links( string $local_key, array $payload, array $absent, array $lost ): array;
}
