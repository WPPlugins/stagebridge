<?php
/**
 * The mark of a full restore that has not finished.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * A full restore runs only while a tab drives it. When the tab is closed, the live site can stay partly restored, so
 * every admin page says so until it is done.
 *
 * The mark is an option WordPress loads with all others, so a site without an open restore pays no query for it. It is
 * a StageBridge option: a restore keeps it when it swaps the database, and no backup holds it. It only says that it is
 * worth looking: the job itself says whether the restore is open.
 */
final class OpenRestore {

	/**
	 * Option holding the job ID of the newest full restore.
	 */
	public const OPTION = 'stagebridge_open_restore';

	/**
	 * Remember that a full restore began.
	 *
	 * @param Job $job Full restore job.
	 */
	public static function mark( Job $job ): void {
		update_option( self::OPTION, (string) $job->id, true );
	}

	/**
	 * Whether a full restore began and nobody has seen its end yet. Reads no query: get_option() would ask the
	 * database for an option that is not there.
	 */
	public static function is_marked(): bool {
		return isset( wp_load_alloptions()[ self::OPTION ] );
	}

	/**
	 * Take the mark away: the restore ended.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
	}
}
