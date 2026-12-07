<?php
/**
 * Resource types that hand out ids from one table.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * Posts, attachments and menu items are rows of one table, terms and menus rows of another, so one local id
 * can be mapped under two types after a full restore. Types of other kinds (options, files, plugin state) are
 * keyed by name and share nothing.
 */
final class IdSpaces {

	/**
	 * Types by the table whose ids they use.
	 */
	private const SPACES = array(
		array( 'post', 'attachment', 'menu_item' ),
		array( 'term', 'menu' ),
	);

	/**
	 * Other types that use the ids of a type's table.
	 *
	 * @param string $type Resource type.
	 * @return list<string>
	 */
	public static function siblings( string $type ): array {
		foreach ( self::SPACES as $space ) {
			if ( in_array( $type, $space, true ) ) {
				return array_values( array_diff( $space, array( $type ) ) );
			}
		}
		return array();
	}
}
