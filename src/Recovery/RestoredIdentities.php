<?php
/**
 * Settles StageBridge's resource rows after a full restore.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Kernel\IdSpaces;
use StageBridge\Kernel\Storage\UtcDatetime;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge's own tables are never part of a restore point, so a full restore puts an older copy of the
 * WordPress tables beside resource rows that still map posts and terms of the time before the restore.
 * Those posts are gone, and their ids are handed out again: the restore rebuilds each table with the
 * AUTO_INCREMENT it had at the backup. A later create met "another StageBridge identity" and left the page it
 * made unrecorded (wpchap.com, 2026-11-25), and a template made on such an id took the identity of the
 * template the restore removed, which the next copy wrote over the other site's template (2026-12-08).
 *
 * Right after the swap an id is either in the restored table or it is not, and an id that is in it holds
 * what was there at the backup, so the check cannot be fooled by a reused id yet. A row whose object is not in
 * the restored table loses its local key, as when a resource is confirmed gone. Its row, baseline and tombstone
 * stay. Nothing is deleted from the site and no object is read: one statement per table.
 *
 * Every type whose adapter declares that its local key is the id of a table's rows is settled against that table
 * (Kernel\Contracts\KeyedByRowId): posts, attachments, menu items, terms and menus, Elementor templates, the kit
 * and designs, and every module's types, a module of an extension included. A type no adapter of this request
 * declares (its module is off) keeps its rows. A write never lands on a row its adapter does not read, so such a
 * stale row is neither written over nor duplicated (Kernel\Executor::unread_row()). When a module's adapters could
 * not be built, the types left as they were are named in a technical note (unsettled()), kept in the restore report.
 */
final class RestoredIdentities {

	/**
	 * Most types a note names.
	 */
	private const NAMED = 20;

	/**
	 * Note of the last settle: why some types' rows were left as they were, and which. Empty when none was.
	 *
	 * @var string
	 */
	private static $unsettled = '';

	/**
	 * Technical note of the last settle in this request, empty when every module's adapters were built.
	 */
	public static function unsettled(): string {
		return self::$unsettled;
	}

	/**
	 * Clear the local key of rows whose object the restore removed.
	 *
	 * @param LocalDatabase $database Site the restore ran on.
	 * @param string[]      $tables   Tables the restore replaced.
	 * @return int Rows settled.
	 */
	public static function settle( LocalDatabase $database, array $tables ): int {
		self::$unsettled = '';
		$prefix          = $database->prefix();
		$resources       = $prefix . 'stagebridge_resources';
		if ( ! $database->exists( $resources ) ) {
			return 0;
		}
		$now     = UtcDatetime::format( time() );
		$settled = 0;
		foreach ( self::spaces( $database, $resources ) as $space => $types ) {
			$table = IdSpaces::table( $space );
			if ( null === $table ) {
				continue;
			}
			$objects = $prefix . $table[0];
			// A restore that did not replace the table says nothing about its ids.
			if ( in_array( $objects, $tables, true ) && $database->exists( $objects ) ) {
				$settled += $database->clear_missing_keys( $resources, $types, $objects, $table[1], $now );
			}
		}
		return $settled;
	}

	/**
	 * Declared types by the table whose ids they use.
	 *
	 * The running site's adapters are built for their declarations alone, as cheap shells that read nothing (every
	 * module registers its shells even when its plugin is missing), with an identity map that stores nothing.
	 * The core adapters register first, so a module whose registration fails leaves their declarations in place,
	 * and the note names what failed and the types whose rows are left as they are.
	 *
	 * @param LocalDatabase $database  Site the restore ran on.
	 * @param string        $resources Its resources table.
	 * @return array<string, list<string>>
	 */
	private static function spaces( LocalDatabase $database, string $resources ): array {
		try {
			( new \StageBridge\WordPress\ResourceAdapters() )->for_site( new \StageBridge\Files\IncomingIdentities() );
		} catch ( \Throwable $e ) {
			// Declarations noted before the failure stand.
			self::$unsettled = self::note( $database, $resources, $e );
		}
		return IdSpaces::types();
	}

	/**
	 * Technical note for a failed build: the error, and the types keyed by an ID that no declaration covers.
	 *
	 * @param LocalDatabase $database  Site the restore ran on.
	 * @param string        $resources Its resources table.
	 * @param \Throwable    $error     Why the adapters could not be built.
	 */
	private static function note( LocalDatabase $database, string $resources, \Throwable $error ): string {
		$known = array();
		foreach ( IdSpaces::types() as $types ) {
			$known = array_merge( $known, $types );
		}
		try {
			$types = implode( ', ', $database->numeric_key_types( $resources, $known, self::NAMED ) );
		} catch ( \Throwable $ignored ) {
			$types = '';
		}
		$what = \StageBridge\Kernel\Jobs\FailureDetails::clean( get_class( $error ) . ': ' . $error->getMessage() );
		return sprintf(
			'Resource adapters could not be built (%1$s). Rows of these types were not settled: %2$s.',
			'' === $what ? get_class( $error ) : $what,
			'' === $types ? 'none found' : $types
		);
	}
}
