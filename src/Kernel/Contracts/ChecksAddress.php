<?php
/**
 * An adapter whose resources have an address (slug) only one of them can hold.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress saves a second page, product or category with a taken address as "address-2". Such a copy never
 * reads back as reviewed. Asked before anything is written, so the write is refused, or kept under another address
 * until the item that gives the address up in the same job has run (TakenAddress).
 */
interface ChecksAddress {

	/**
	 * What already holds the address a write needs here, or null when WordPress would save it as it is.
	 *
	 * Null as well when WordPress would change the address for another reason than another item having it, when
	 * only something in the trash has it (WordPress moves that aside), and when what has it was made by this
	 * very operation. Reads only, and gives no identity to anything.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Local key the write goes to, null for a new one.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID of the write.
	 * @return array<string, mixed>|null
	 * @phpstan-return array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool}|null
	 *         The identities here of everything that has it (null for one without), the payload fields that make up
	 *         the address, the name of one holder, the address as stored and as people read it, whether the parent it goes under is not here, and the
	 *         payload with a free address in place of this one. With "beside" the write itself finds another address
	 *         where this one stays taken, and the resource still reads as written.
	 */
	public function taken_address( string $uuid, ?string $local_key, array $payload, string $operation_id ): ?array;
}
