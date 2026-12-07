<?php
/**
 * Run time check before any schema change on staging.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Repeats the preflight's database separation check immediately before
 * every CREATE, ALTER or DROP on a staging connection.
 *
 * Provisioning and removal run over many requests and can resume much
 * later, after the stored credentials or the server changed. So each
 * schema change first compares the server and database of the staging
 * connection with the live connection:
 *
 * 1. Either identity cannot be read: refused, because the two cannot be told apart.
 * 2. They are the same and the staging site does not share the live
 *    database by design: refused.
 * 3. The table does not carry the staging prefix, or in a shared database
 *    the staging and live prefixes overlap: refused.
 *
 * A refusal throws before the statement runs, so nothing changes.
 */
final class SchemaGuard {

	/**
	 * Refuse unless the staging connection is kept apart from live.
	 *
	 * @param StagingTarget $target  Staging site.
	 * @param \wpdb         $staging Staging connection.
	 * @param \wpdb         $live    Live connection.
	 * @throws StagingFailure When the staging connection may be the live database.
	 */
	public static function check_connection( StagingTarget $target, \wpdb $staging, \wpdb $live ): void {
		$staging_identity = StagingDb::identity_of( $staging );
		$live_identity    = StagingDb::identity_of( $live );

		if ( '' === $staging_identity || '' === $live_identity ) {
			throw new StagingFailure( __( 'StageBridge cannot tell whether the staging database is the live database, so it changed nothing.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		if ( $staging_identity === $live_identity && ! $target->shares_live_database() ) {
			throw new StagingFailure( __( 'The staging database settings now lead to the live database, so StageBridge changed nothing.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Refuse a schema change on one staging table unless it is safe.
	 *
	 * @param StagingTarget $target      Staging site.
	 * @param \wpdb         $staging     Staging connection.
	 * @param \wpdb         $live        Live connection.
	 * @param string        $live_prefix Live table prefix.
	 * @param string        $table       Table about to be created, altered or dropped.
	 * @throws StagingFailure When the change could touch live.
	 */
	public static function check( StagingTarget $target, \wpdb $staging, \wpdb $live, string $live_prefix, string $table ): void {
		self::check_connection( $target, $staging, $live );
		if ( ! $target->owns_table( $table, $live_prefix ) ) {
			throw new StagingFailure( __( 'StageBridge refused to change a table without the staging prefix, or whose prefix overlaps the live prefix.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
