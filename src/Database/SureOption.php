<?php
/**
 * Reading an option for certain.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

use StageBridge\Recovery\DatabaseFailure;
use StageBridge\Staging\Database\DbError;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress answers a read the database refused exactly as it answers for an option that does not exist, and keeps
 * that answer, on some sites also for later requests. Where "it does not exist" leads to a new value or to deleting
 * something, this asks the database itself and tells the two apart.
 */
final class SureOption {

	/**
	 * The stored text of an option, or null when the database answered that there is none.
	 *
	 * @param \wpdb  $db    Connection.
	 * @param string $table Options table.
	 * @param string $name  Option.
	 * @throws DatabaseFailure When the database did not answer.
	 */
	public static function read( \wpdb $db, string $table, string $name ): ?string {
		$rows = $db->query( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached answer can be one a failed read left behind.
		if ( ! is_int( $rows ) || '' !== (string) $db->last_error ) {
			throw self::failure( $db ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$row = $db->last_result[0] ?? null;
		return is_object( $row ) && isset( $row->option_value ) ? (string) $row->option_value : null;
	}

	/**
	 * Drop what WordPress remembers of an option of this site, so its next read asks the database.
	 *
	 * @param string $name Option.
	 */
	public static function forget( string $name ): void {
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * After an option of this site was written or removed: drop what WordPress remembers when it can't be right.
	 *
	 * When WordPress is refused the options that load on every request, it remembers all options as such ones. A
	 * later write or removal of any other option leaves its old value there, and that is what every read then gives.
	 *
	 * @param string $name    Option.
	 * @param bool   $removed Whether it was removed.
	 */
	public static function written( string $name, bool $removed ): void {
		$all = wp_cache_get( 'alloptions', 'options' );
		$one = wp_cache_get( $name, 'options' );
		if ( is_array( $all ) && isset( $all[ $name ] ) && ( $removed || ( false !== $one && $one !== $all[ $name ] ) ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
		if ( $removed ) {
			wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * The failure to throw, with words for the person and the server's error for diagnosis.
	 *
	 * @param \wpdb $db Connection.
	 */
	public static function failure( \wpdb $db ): DatabaseFailure {
		return new DatabaseFailure( __( 'The database did not answer for a moment, so StageBridge stopped before changing anything. Try again in a minute.', 'stagebridge' ), DbError::of( $db ) );
	}
}
