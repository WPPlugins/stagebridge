<?php
/**
 * Resources that visitors open by an address of their own, and that can be kept private.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a KeepsUnknownFields adapter. A plugin can keep who may see a page in a table of its own, under the
 * number of the page. Undo cannot see such a rule. Made again, the page has a new number and the rule no longer hides
 * it, so Undo keeps it private until a person looked at it.
 */
interface ClosesToVisitors {

	/**
	 * The payload of a resource that visitors cannot see, or null when they cannot open this one anyway.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return array<string, mixed>|null
	 */
	public function closed_form( array $payload ): ?array;

	/**
	 * Whether visitors can open a resource of this site, without reading all of it.
	 *
	 * @param string $local_key Local key.
	 */
	public function opens( string $local_key ): bool;
}
