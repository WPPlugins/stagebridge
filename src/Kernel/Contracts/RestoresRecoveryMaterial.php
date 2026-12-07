<?php
/**
 * Restore from recovery material.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose recovery copies hold a reference to data kept elsewhere,
 * such as file bytes in the recovery vault (see PreservesRecoveryMaterial).
 *
 * Rollback calls restore() instead of apply() for such adapters, so the data
 * comes back from the kept copy rather than from the other site.
 */
interface RestoresRecoveryMaterial extends PreservesRecoveryMaterial {

	/**
	 * Write a recovered payload back and return its local key.
	 *
	 * Must be idempotent per operation ID, verify the data against the
	 * payload and throw when the kept copy is missing or does not match.
	 * May throw IncompleteWork for large resources.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Existing local key, or null to create.
	 * @param array<string, mixed> $payload      Recovered payload with its recovery material.
	 * @param string               $operation_id Operation ID.
	 */
	public function restore( string $uuid, ?string $local_key, array $payload, string $operation_id ): string;
}
