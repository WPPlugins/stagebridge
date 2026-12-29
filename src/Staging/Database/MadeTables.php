<?php
/**
 * Tells the tables a provision made from tables someone else made under the same names.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

use StageBridge\Database\Answer;

defined( 'ABSPATH' ) || exit;

/**
 * A provision records each staging table just before it makes it: its name, and the time by the database
 * server's own clock. A table with that name is only the provision's when the server says it was made at
 * that time. A person may have emptied the database and installed another site there while the creation
 * waited, and that site's tables carry the same names.
 *
 * A creation that 2.3.0 or earlier began has no times. Its tables were made between its start and its last
 * saved step, or its end.
 *
 * A table that was rebuilt, or brought in from a backup, counts as made later, so it is not the provision's.
 */
final class MadeTables {

	/**
	 * Seconds the server may take from the record to the table.
	 */
	private const SECONDS = 60;

	/**
	 * Seconds a table's time may lie before the record. In a cluster the server that told the time can be
	 * a few seconds ahead of the one that made the table. The name was free just before the record.
	 */
	private const SECONDS_BEFORE = 5;

	/**
	 * What the server calls a table: MariaDB has a name of its own for one WITH SYSTEM VERSIONING. Not a view.
	 */
	private const KINDS = array( 'BASE TABLE', 'SYSTEM VERSIONED' );

	/**
	 * The time by the database server's clock.
	 *
	 * @param \wpdb $db Staging database.
	 */
	public static function now( \wpdb $db ): int {
		return (int) $db->get_var( 'SELECT UNIX_TIMESTAMP()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The server's clock.
	}

	/**
	 * Every table and view under a prefix, and whether the provision made it.
	 *
	 * @param \wpdb                   $db     Staging database.
	 * @param string                  $prefix Staging table prefix.
	 * @param array<string, int>|null $made   Recorded names and times, 0 for a time that is not known. Null when no name was recorded.
	 * @param int                     $from   When the provision started, on this server's clock, for tables without a time.
	 * @param int                     $until  When it last worked, on this server's clock, for tables without a time.
	 * @return array<string, bool|null> Keyed by name in lower case. Null when the name fits and the server does not tell when the table was made.
	 */
	public static function check( \wpdb $db, string $prefix, ?array $made, int $from, int $until ): array {
		$times = null === $made ? null : array_change_key_case( $made, CASE_LOWER );
		// Times are read in UTC, so a change to or from summer time never moves them.
		$zone = (string) $db->get_var( 'SELECT @@SESSION.time_zone' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		try {
			$db->query( "SET SESSION time_zone = '+00:00'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting, put back below.
			// How far the database server's clock is ahead of this server's.
			$ahead = (float) $db->get_var( 'SELECT UNIX_TIMESTAMP(NOW(6))' ) - microtime( true ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The server's clock.
			Answer::sure( $db );
			$rows = $db->get_results( $db->prepare( 'SELECT TABLE_NAME AS name, TABLE_TYPE AS kind, UNIX_TIMESTAMP(CREATE_TIME) AS made FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $db->esc_like( $prefix ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- When each staging table was made.
			Answer::sure( $db );
		} finally {
			$db->query( $db->prepare( 'SET SESSION time_zone = %s', '' === $zone ? 'SYSTEM' : $zone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the staging session setting back.
		}

		$tables = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$name = strtolower( (string) $row['name'] );
			if ( ! in_array( $row['kind'], self::KINDS, true ) || ( null !== $times && ! isset( $times[ $name ] ) ) ) {
				$tables[ $name ] = false;
				continue;
			}
			if ( ! is_numeric( $row['made'] ) ) {
				$tables[ $name ] = null;
				continue;
			}
			$at   = (int) $row['made'];
			$time = null === $times ? 0 : (int) $times[ $name ];
			// Stored times are whole seconds, cut off, so without a record either end may be up to one second away.
			$tables[ $name ] = $time > 0
				? $at >= $time - self::SECONDS_BEFORE && $at <= $time + self::SECONDS
				: $at - $ahead > $from - 1 && $at - $ahead < $until + 1;
		}
		return $tables;
	}
}
