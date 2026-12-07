<?php
/**
 * Relationship cleanup after a prerequisite is deleted on the source.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/** Target deletion is independent of edits to the owning resource. */
interface ReconcilesRelationships {
	/** Fields containing references whose source target was deleted.
	 *
	 * @param array<string,mixed> $destination Destination portable values.
	 * @return list<string>
	 */
	public function deleted_relationship_fields( array $destination ): array;
}
