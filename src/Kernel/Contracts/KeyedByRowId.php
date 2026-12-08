<?php
/**
 * Resources whose local key is the ID of a row of one of the site's tables.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for a ResourceAdapter whose local key is the integer ID of a row of one of the site's tables: a post
 * ID, a term ID, or the ID of a row of a plugin's own table. A declaration, the same on every site, made without
 * reading anything, so the kernel may ask it of an adapter shell.
 *
 * Such IDs come from the table's AUTO_INCREMENT. A full restore rebuilds the table as it was at the backup, so the
 * IDs of rows made after the backup are handed out again, while StageBridge's own tables, which a restore never
 * touches, still map them. With this declaration:
 *
 * - The restore clears the local key of every row of the type whose object it removed, in the request that swaps
 *   the tables (Recovery\RestoredIdentities). The row, its baseline and its tombstone stay.
 * - A type that owns its rows shares the table's IDs with the other types that own rows of it (Kernel\IdSpaces): a
 *   resource StageBridge has just created retires their stale mappings of its ID.
 * - A write never lands on a row of the table that the adapter does not read at a mapped key, whether it is a
 *   stale mapping's object or the same resource in a state the adapter does not read (a custom status, a
 *   plugin type's trash): nothing is written, the item fails and its identity stays (Executor::unread_row()).
 *
 * WordPress\Adapters\PostRecords and TermRecords declare it for every adapter built on them. Module contract 1.4.1
 * (Community 2.0.1); implementing it is optional.
 */
interface KeyedByRowId extends ResourceAdapter {

	/**
	 * The table whose ID the local key is and its ID column, without the site prefix: Kernel\IdSpaces::POSTS,
	 * Kernel\IdSpaces::TERMS, or "table.column" for another table of the site, such as a plugin's own table of
	 * definitions ("plugin_definitions.definition_id"). Letters, digits and underscores only.
	 */
	public function id_space(): string;

	/**
	 * Whether a row of that table is a resource of this type and of no other type (a post, a term, a template),
	 * rather than data that belongs to a row another type owns, keyed by that row's ID (the Elementor design or
	 * the SEO settings of a post).
	 */
	public function owns_rows(): bool;
}
