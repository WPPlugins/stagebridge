<?php
/**
 * Resources that visitors only see once the fields that may hide them are there.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a KeepsUnknownFields adapter. A field of another plugin can keep a page or a menu link from visitors.
 * An Undo that makes such a resource again hands over the fields of its copy first, and the adapter writes them before
 * any visitor can see the resource, so a request that dies at any point leaves it closed.
 */
interface OpensWithFields {

	/**
	 * Fields the resource that the next apply() writes had, as unknown_fields() gave them. apply() uses them once.
	 * Those that another item of the same Undo reads as its own may be left for restore_unknown_fields().
	 *
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $first_try Whether no earlier attempt of this item wrote anything.
	 */
	public function opens_with( array $rows, bool $first_try ): void;
}
