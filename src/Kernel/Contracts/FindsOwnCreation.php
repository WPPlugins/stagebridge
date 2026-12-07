<?php
/**
 * An adapter that can find a resource one of its own create operations inserted.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * When a create throws after the resource was already inserted (a later step such as its
 * metadata or terms failed), the executor asks the adapter for that resource, so it is
 * recorded as StageBridge's own instead of being left unknown on the destination.
 */
interface FindsOwnCreation {

	/**
	 * Local key of the resource this create operation inserted and that is still here, or null.
	 *
	 * Only a resource the adapter can prove this operation created is returned, from the
	 * marker it wrote together with the resource (never by name, slug or SKU).
	 *
	 * @param string $uuid         Resource UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string;
}
