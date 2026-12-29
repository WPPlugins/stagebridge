<?php
/**
 * Posts and terms whose type or taxonomy nothing registers now.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answer;

defined( 'ABSPATH' ) || exit;

/**
 * Entries of a plugin that is off. Read from the tables of the running site, because WordPress's own functions do not
 * find them. See KnowsUnregistered.
 */
final class UnregisteredTypes {

	/**
	 * Most rows asked for in one query.
	 */
	private const CHUNK = 500;

	/**
	 * Post IDs that are there with a type nothing registers.
	 *
	 * @param string[] $keys Post IDs.
	 * @param string[] $off  Types of a plugin known to be off, whatever else registers a type of that name.
	 * @return list<string>
	 */
	public static function posts( array $keys, array $off = array() ): array {
		global $wpdb;
		$found = array();
		foreach ( self::ids( $keys ) as $ids ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
				$wpdb->prepare( 'SELECT ID, post_type FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each ID.
				ARRAY_N
			);
			Answer::sure( $wpdb );
			foreach ( $rows as $row ) {
				if ( ! post_type_exists( (string) $row[1] ) || in_array( (string) $row[1], $off, true ) ) {
					$found[] = (string) $row[0];
				}
			}
		}
		return $found;
	}

	/**
	 * Term IDs that are there, in no taxonomy anything registers.
	 *
	 * @param string[] $keys Term IDs.
	 * @return list<string>
	 */
	public static function terms( array $keys ): array {
		global $wpdb;
		$known = array();
		foreach ( self::ids( $keys ) as $ids ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sync state, never cached.
				$wpdb->prepare( 'SELECT term_id, taxonomy FROM %i WHERE term_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->term_taxonomy ), $ids ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each ID.
				ARRAY_N
			);
			Answer::sure( $wpdb );
			foreach ( $rows as $row ) {
				$known[ (string) $row[0] ] = ( $known[ (string) $row[0] ] ?? false ) || taxonomy_exists( (string) $row[1] );
			}
		}
		return array_map( 'strval', array_keys( $known, false, true ) );
	}

	/**
	 * Keys as IDs, a query's worth at a time.
	 *
	 * @param string[] $keys Keys.
	 * @return list<list<int>>
	 */
	private static function ids( array $keys ): array {
		$ids = array();
		foreach ( $keys as $key ) {
			if ( ctype_digit( (string) $key ) && (int) $key > 0 ) {
				$ids[ (int) $key ] = (int) $key;
			}
		}
		return array_chunk( array_values( $ids ), self::CHUNK );
	}
}
