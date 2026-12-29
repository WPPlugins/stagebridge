<?php
/**
 * Telling "nothing there" from "no answer".
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

use StageBridge\Recovery\DatabaseFailure;
use StageBridge\Staging\Database\DbError;
use StageBridge\WordPress\StagingValues;
use StageBridge\WordPress\StoredOption;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress returns nothing both when a read found nothing and when the database refused it. Where "nothing there"
 * lets a step go on or be called done, ask here right after the read, before any other query.
 */
final class Answer {

	/**
	 * Whether the last read of a connection got no answer.
	 *
	 * @phpstan-impure It is about the last query.
	 * @param \wpdb $db Connection.
	 */
	public static function missing( \wpdb $db ): bool {
		return '' !== (string) $db->last_error || DbError::code( $db ) > 0;
	}

	/**
	 * What an option of this site holds, for a caller that saves the whole value again: a refused read must never
	 * pass for an empty list there. What WordPress remembers is dropped when it is something else: it saves nothing when
	 * the new list looks like the one it remembers.
	 *
	 * @param string $name Option.
	 * @return mixed The value, or null when the database answered that there is none.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	public static function option( string $name ) {
		$stored = StoredOption::read_again( $name );
		return null === $stored ? null : StagingValues::read( $stored );
	}

	/**
	 * Stop when the last read of a connection got no answer.
	 *
	 * @param \wpdb $db Connection.
	 * @throws DatabaseFailure When it did not.
	 */
	public static function sure( \wpdb $db ): void {
		if ( self::missing( $db ) ) {
			$failure = SureOption::failure( $db );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}
}
