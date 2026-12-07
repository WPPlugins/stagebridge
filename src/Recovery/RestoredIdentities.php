<?php
/**
 * Settles StageBridge's resource rows after a full restore.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Kernel\Storage\UtcDatetime;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge's own tables are never part of a restore point, so a full restore puts an older copy of the
 * WordPress tables beside resource rows that still map posts and terms of the time before the restore.
 * Those posts are gone, and their ids are handed out again, so a later create met "another StageBridge
 * identity" and left the page it made unrecorded (wpchap.com, 2026-11-25).
 *
 * Right after the swap an id is either in the restored table or it is not, and an id that is in it holds
 * what was there at the backup, so the check cannot be fooled by a reused id yet. A row whose post or term
 * is not in the restored table loses its local key, as when a resource is confirmed gone. Its row, baseline
 * and tombstone stay. Nothing is deleted from the site and no object is read: one statement per table.
 */
final class RestoredIdentities {

	/**
	 * Resource types keyed by a post ID, and by a term ID, in core.
	 */
	private const TYPES = array(
		'posts' => array( 'post', 'attachment', 'menu_item' ),
		'terms' => array( 'term', 'menu' ),
	);

	/**
	 * ID column of each table.
	 */
	private const COLUMNS = array(
		'posts' => 'ID',
		'terms' => 'term_id',
	);

	/**
	 * Clear the local key of rows whose post or term the restore removed.
	 *
	 * @param LocalDatabase $database Site the restore ran on.
	 * @param string[]      $tables   Tables the restore replaced.
	 * @return int Rows settled.
	 */
	public static function settle( LocalDatabase $database, array $tables ): int {
		$prefix    = $database->prefix();
		$resources = $prefix . 'stagebridge_resources';
		if ( ! $database->exists( $resources ) ) {
			return 0;
		}
		$now     = UtcDatetime::format( time() );
		$settled = 0;
		foreach ( self::TYPES as $suffix => $types ) {
			$objects = $prefix . $suffix;
			// A restore that did not replace the table says nothing about its ids.
			if ( in_array( $objects, $tables, true ) && $database->exists( $objects ) ) {
				$settled += $database->clear_missing_keys( $resources, $types, $objects, self::COLUMNS[ $suffix ], $now );
			}
		}
		return $settled;
	}
}
