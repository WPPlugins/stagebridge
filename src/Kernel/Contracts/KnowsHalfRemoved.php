<?php
/**
 * An adapter that knows what a removal that was cut off left of a resource.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an adapter whose resources have no trash and carry fields of other plugins: categories, tags and menus.
 * WordPress takes the fields away one by one before the resource itself, so a request can die with some of them gone.
 * The first recovery copy is whole then, what is left is not.
 */
interface KnowsHalfRemoved {

	/**
	 * Whether the resource is what its recovery copy holds, less some of its fields. Anything else that differs, such
	 * as another name, is a person's change. False when nothing is missing: it is compared like any other then.
	 *
	 * @param string                                      $local_key Local key.
	 * @param array<string, mixed>                        $payload   Payload of the copy.
	 * @param list<array{0: string, 1: string|null}>|null $fields    Its fields of other plugins, null when the copy names none.
	 * @throws \RuntimeException When the database does not answer.
	 */
	public function half_removed( string $local_key, array $payload, ?array $fields ): bool;
}
