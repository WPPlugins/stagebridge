<?php
/**
 * Compatibility with previously fingerprinted payloads.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Reconstructs a historical payload without changing current exports.
 */
interface LegacyPayload {

	/**
	 * Payload including locally retained legacy fields.
	 *
	 * @param string                    $local_key Local key.
	 * @param array<string, mixed>|null $payload Portable payload, or the current export.
	 * @return array<string, mixed>
	 */
	public function legacy_payload( string $local_key, ?array $payload = null ): array;

	/**
	 * Remove historical fields from a payload.
	 *
	 * @param array<string, mixed> $payload Historical payload.
	 * @return array<string, mixed>
	 */
	public function portable_payload( array $payload ): array;
	/**
	 * Restore historical fields from another payload.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @param array<string, mixed> $legacy Historical payload.
	 * @return array<string, mixed>
	 */
	public function restore_legacy_fields( array $payload, array $legacy ): array;
}
