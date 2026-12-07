<?php
/**
 * Shared adapter contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Semantic top-level fields with independent authorship and approval.
 * Generated fields must never appear in exports or authored_fields().
 * Absent fields in an approved mask mean removal, distinct from null/empty.
 */
interface SelectedFields extends PluginAdapter, SourceActivity, DestinationRuntime {
	/**
	 * Fields whose current final state a person authored since the baseline.
	 * Use conservative old/uncertain history; never infer from modified dates.
	 *
	 * @param string $local_key Local resource key.
	 * @param int    $since Baseline time, or review time for late checks.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array;

	/**
	 * Patch only approved fields into freshly read destination storage.
	 * Preserve every unselected value, unknown sibling and destination author.
	 * Retries must finish verification, not skip incomplete work on a marker.
	 *
	 * @param string               $uuid Resource UUID, never matched by ID or SKU.
	 * @param string|null          $local_key Destination key, null creates.
	 * @param array<string, mixed> $payload Selected portable values only.
	 * @param string[]             $fields Approved fields, including absent values.
	 * @param string               $operation_id Immutable operation ID.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string;
	/**
	 * Verify selected properties and essential derived storage with fresh reads.
	 * A matching portable fingerprint alone cannot prove a plugin lookup is valid.
	 *
	 * @param string              $local_key Destination key.
	 * @param array<string,mixed> $payload Approved values.
	 * @param string[]            $fields Approved mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool;
}
