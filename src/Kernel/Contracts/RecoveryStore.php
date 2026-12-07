<?php
/**
 * Recovery store contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the previous destination version before the kernel overwrites or removes it.
 *
 * The copies one deployment made form its checkpoint (section 19.1), and
 * rollback reads them back with load().
 */
interface RecoveryStore {

	/**
	 * Store a recovery copy and return its reference.
	 *
	 * Must be idempotent per operation ID and must throw when the copy cannot
	 * be stored safely, so the kernel never removes data it could not keep.
	 *
	 * @param string               $operation_id Item operation ID.
	 * @param string               $type         Resource type.
	 * @param string               $uuid         Resource UUID.
	 * @param array<string, mixed> $payload      Destination payload before the change.
	 */
	public function capture( string $operation_id, string $type, string $uuid, array $payload ): string;

	/**
	 * Read a recovery copy back, verified.
	 *
	 * @param string $reference Reference returned by capture().
	 * @return array{operation_id: string, type: string, uuid: string, payload: array<string, mixed>}
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When the copy is missing, expired or does not match what was stored.
	 */
	public function load( string $reference ): array;
}
