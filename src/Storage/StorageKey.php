<?php
/**
 * The key that names a site's private files.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage;

use StageBridge\Database\SureOption;
use StageBridge\Recovery\DatabaseFailure;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the key from a site's options table, and makes one when the site has none.
 *
 * Every name in protected storage comes from this key. With another key StageBridge finds none of the files it
 * kept: every Undo is refused and every full backup reads as damaged. So a key that is there is never replaced.
 * A read that failed stops the request before anything is written (SureOption).
 */
final class StorageKey {

	/**
	 * Shortest text that is a key.
	 */
	public const LENGTH = 32;

	/**
	 * Whether a value is a key.
	 *
	 * @param mixed $value Stored value.
	 * @phpstan-assert-if-true =string $value
	 */
	public static function valid( $value ): bool {
		return is_string( $value ) && strlen( $value ) >= self::LENGTH;
	}

	/**
	 * What the options table holds for the key, or null when the database answered that there is nothing.
	 *
	 * @param \wpdb  $db    Connection.
	 * @param string $table Options table.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	public static function stored( \wpdb $db, string $table ): ?string {
		return SureOption::read( $db, $table, ProtectedStorage::SECRET_OPTION );
	}

	/**
	 * The site's key. Made when the database answered that there is none.
	 *
	 * Two requests that make one at the same moment end with the same key: the row is only added where none is, and
	 * the key used is always the one read back.
	 *
	 * @param \wpdb  $db    Connection.
	 * @param string $table Options table.
	 * @throws DatabaseFailure When the database did not answer or did not store the first key.
	 */
	public static function of( \wpdb $db, string $table ): string {
		$stored = self::stored( $db, $table );
		if ( self::valid( $stored ) ) {
			return $stored;
		}
		$key = bin2hex( random_bytes( 32 ) );
		if ( null === $stored ) {
			$done = $db->query( $db->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $table, ProtectedStorage::SECRET_OPTION, $key, 'no' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Adds it only where none is, which no option function promises.
		} else {
			// Too short to be a key: no file was ever named with it. Replaced only while it is still that value.
			$done = $db->query( $db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, $key, ProtectedStorage::SECRET_OPTION, $stored ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
		}
		if ( false === $done ) {
			$failure = SureOption::failure( $db );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$stored = self::stored( $db, $table );
		if ( ! self::valid( $stored ) ) {
			$failure = SureOption::failure( $db );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $stored;
	}
}
