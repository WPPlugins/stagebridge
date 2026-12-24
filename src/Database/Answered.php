<?php
/**
 * Reading through WordPress for certain.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress answers a read the database refused exactly as it answers for something that does not exist. Where
 * "it does not exist" empties a link or makes a second copy, the item stops instead, and says that it did.
 */
final class Answered {

	/**
	 * What a read of this site gives, when the database answered every query it needed.
	 *
	 * An answer from the cache made no query, so an older error, such as one of another plugin, never counts.
	 *
	 * @template T
	 * @param callable(): T $read Read that gives null, or something empty, for what is not there.
	 * @return T
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function by( callable $read ) {
		global $wpdb;
		$queries = $wpdb->num_queries;
		$found   = $read();
		if ( empty( $found ) && $wpdb->num_queries > $queries ) {
			self::check( $wpdb );
		}
		return $found;
	}

	/**
	 * Stop when the last query was not answered.
	 *
	 * @param \wpdb $db Connection that made the query.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function check( \wpdb $db ): void {
		if ( '' !== (string) $db->last_error ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
		}
	}
}
