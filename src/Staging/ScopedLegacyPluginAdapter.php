<?php
/**
 * Scoped legacy payload capability.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\LegacyPayload;

defined( 'ABSPATH' ) || exit;

/**
 * Retains the inner adapter's historical payload contract.
 */
final class ScopedLegacyPluginAdapter extends ScopedPluginAdapter implements LegacyPayload {

	/**
	 * Historical payload.
	 *
	 * @param string                    $local_key Local key.
	 * @param array<string, mixed>|null $payload Portable payload.
	 * @return array<string, mixed>
	 */
	public function legacy_payload( string $local_key, ?array $payload = null ): array {
		return $this->scope->run(
			function () use ( $local_key, $payload ): array {
				assert( $this->inner instanceof LegacyPayload );
				return $this->inner->legacy_payload( $local_key, $payload );
			}
		);
	}

	/**
	 * Portable payload.
	 *
	 * @param array<string, mixed> $payload Historical payload.
	 * @return array<string, mixed>
	 */
	public function portable_payload( array $payload ): array {
		return $this->scope->run(
			function () use ( $payload ): array {
				assert( $this->inner instanceof LegacyPayload );
				return $this->inner->portable_payload( $payload );
			}
		);
	}

	/**
	 * Restore legacy fields.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @param array<string, mixed> $legacy Historical payload.
	 * @return array<string, mixed>
	 */
	public function restore_legacy_fields( array $payload, array $legacy ): array {
		return $this->scope->run(
			function () use ( $payload, $legacy ): array {
				assert( $this->inner instanceof LegacyPayload );
				return $this->inner->restore_legacy_fields( $payload, $legacy );
			}
		);
	}
}
