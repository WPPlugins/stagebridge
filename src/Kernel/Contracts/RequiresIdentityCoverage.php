<?php
/**
 * Identity coverage that pairs created before an adapter learned it may lack.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose fields, or whose related resources of other types, can
 * only be matched on both sites when staging recorded a kind of identity at
 * creation. The kernel names no plugin data: it asks the adapter which kinds
 * it needs and which values need them, and blocks only what an older pair
 * cannot match.
 */
interface RequiresIdentityCoverage {

	/** Requirement key meaning the whole resource rather than one field. */
	public const RESOURCE = '*';

	/**
	 * Coverage kinds this adapter may require, recorded at staging creation,
	 * with the resource types each applies to (its own or other adapters').
	 *
	 * @return array<string, list<string>>
	 */
	public function coverage_types(): array;

	/**
	 * Coverage a resource of a type needs, by field or RESOURCE.
	 *
	 * Called only when one of coverage_types() is missing for the pair.
	 *
	 * @param string              $type    Resource type of the payload.
	 * @param array<string,mixed> $payload Portable values.
	 * @return array<string,string> Coverage kind by field name or RESOURCE.
	 */
	public function identity_coverage( string $type, array $payload ): array;

	/**
	 * Translated explanation shown when a coverage kind is missing.
	 *
	 * @param string $coverage Coverage kind.
	 */
	public function coverage_note( string $coverage ): string;

	/**
	 * Whether this site's data lets staging creation record a coverage kind:
	 * the resources it covers can be mapped now, or there are none at all.
	 * Asked on both sites once every type of the kind has been seeded.
	 *
	 * @param string $coverage Coverage kind.
	 */
	public function records_coverage( string $coverage ): bool;
}
