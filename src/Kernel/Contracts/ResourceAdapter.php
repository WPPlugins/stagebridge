<?php
/**
 * Resource adapter contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

use StageBridge\Kernel\Resources\DiscoveredResource;

defined( 'ABSPATH' ) || exit;

/**
 * Connects one resource type on one site to the kernel.
 *
 * The kernel never reads WordPress storage directly. Each resource type has an
 * adapter per site that discovers, fingerprints, exports, applies and removes
 * resources by their local key (for example a post ID or a relative path).
 * The kernel owns identities, comparison, planning, leases and commits.
 *
 * Rules every adapter must follow:
 *
 * - Fingerprints are Fingerprint::of() of the payload export() returns.
 * - Payloads are portable: scalars, null and arrays, with references to
 *   other resources as UUIDs, never local IDs, secrets or environment values.
 * - apply() is idempotent per operation ID. A repeated call with an operation
 *   ID it has already applied returns the same local key without writing again.
 * - After remove(), fingerprint() returns null for that local key.
 * - discover() is cheap: it returns fingerprints, not payloads.
 */
interface ResourceAdapter {

	/**
	 * Compare whole resources. Any change on both sites is a conflict.
	 */
	public const MERGE_WHOLE = 'whole';

	/**
	 * Compare top level fields. Changes to different fields on each site merge.
	 */
	public const MERGE_FIELDS = 'fields';

	/**
	 * Resource type, for example "post" or "file". Lowercase letters, digits, hyphens and underscores.
	 */
	public function get_type(): string;

	/**
	 * One of the MERGE_* constants.
	 */
	public function get_merge_strategy(): string;

	/**
	 * Every resource of this type on this site.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable;

	/**
	 * Current fingerprint, or null when the resource is absent or inactive.
	 *
	 * Used for late conflict detection and verification, so it must read live state.
	 *
	 * @param string $local_key Local key.
	 */
	public function fingerprint( string $local_key ): ?string;

	/**
	 * Current Fingerprint::fields() of the resource. Only called when both sites changed it.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array;

	/**
	 * Portable payload of the resource.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>
	 */
	public function export( string $local_key ): array;

	/**
	 * Create or replace a resource and return its local key.
	 *
	 * @param string               $uuid         StageBridge UUID of the resource.
	 * @param string|null          $local_key    Existing local key, or null to create.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Immutable operation ID for idempotent retries.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string;

	/**
	 * Remove the resource from active use.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Immutable operation ID.
	 */
	public function remove( string $local_key, string $operation_id ): void;
}
