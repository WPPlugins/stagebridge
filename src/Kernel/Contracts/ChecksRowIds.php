<?php
/**
 * Identity maps that can tell whether a row ID is still in one of their site's tables.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Optional for an IdentityMap kept in its site's own database (Kernel\Storage\WpdbResourceTable). Before the
 * executor writes to a mapped key whose adapter reads nothing there, it asks whether a row with that ID is still in
 * the table the type declares (KeyedByRowId): when it is, the resource is still on that site in a state its adapter
 * does not read, and nothing is written (Kernel\Executor::unread_row()). Not a module contract: modules never
 * implement it.
 */
interface ChecksRowIds {

	/**
	 * Whether the table of a space holds a row with an ID.
	 *
	 * @param string $space     Space, as KeyedByRowId::id_space() gives it.
	 * @param string $local_key Local key: the row's ID.
	 * @return bool|null Null when it cannot tell: the space or the key is not one, or the table is not on this site.
	 * @throws \RuntimeException When the table cannot be read.
	 */
	public function row_exists( string $space, string $local_key ): ?bool;
}
