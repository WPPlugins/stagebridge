<?php
/**
 * Resources a site keeps removed, compared with the same resource in use on the other site.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a KeepsRemoved adapter. A resource the destination keeps removed (a post in its
 * trash) that has no baseline can only be told from an edit on the source by its content: being
 * removed changes the status, the slug and the trash details, nothing a person saved. The planner
 * offers to bring it back only when the source holds what the destination held before removing it,
 * and otherwise plans the choice "deleted on the destination, edited on the source" (Daniel, 2026-12-06).
 * Without this, such a resource is always that choice.
 *
 * Implemented in Community only through PostRecords and ScopedAdapter. A class outside Community that
 * implements it directly must add removed_in_use(), new in 2.1.0.
 */
interface ComparesRemoved {

	/**
	 * Fingerprint the resource kept removed at this local key had in use, as fingerprint() reads a
	 * resource in use: its content with the status and slug it had before it was removed, without
	 * what keeps it removed. Null when it is not kept removed here.
	 *
	 * @param string $local_key Local key.
	 */
	public function removed_fingerprint( string $local_key ): ?string;

	/**
	 * What removed_fingerprint() is the fingerprint of: the resource kept removed at this local key as it
	 * read in use, as export() reads a resource in use. Null when it is not kept removed here.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>|null
	 */
	public function removed_in_use( string $local_key ): ?array;
}
