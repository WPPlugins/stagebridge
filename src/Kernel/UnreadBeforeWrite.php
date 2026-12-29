<?php
/**
 * Reads WordPress makes right before it writes.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress looks for the row of a field, or of a category, right before it writes it. It takes a read the database
 * refused for "there is none": the field is then stored a second time, and a category becomes a second category.
 *
 * While an item runs, such a refused read is asked once more before the query after it is sent. Unless the answer is
 * that there really is none, the item stops there, before the wrong write, and FailedReads runs it again.
 */
final class UnreadBeforeWrite {

	/**
	 * Whether the query now sent is the question asked once more.
	 *
	 * @var bool
	 */
	private static $again = false;

	/**
	 * Run the work of one item.
	 *
	 * @param callable(): void $work Work.
	 * @throws \Exception What the work throws, also when WordPress was about to write without an answer.
	 */
	public static function during( callable $work ): void {
		if ( ! function_exists( 'add_filter' ) ) {
			// The kernel also runs without WordPress. Then nothing here is written by it.
			$work();
			return;
		}
		$asked = '';
		$watch = static function ( $query ) use ( &$asked ) {
			global $wpdb;
			if ( self::$again ) {
				return $query;
			}
			// WordPress clears the error of the query before only after this filter.
			$unread = '' !== $asked && '' !== (string) $wpdb->last_error ? $asked : '';
			// Taken as WordPress asks it, before a plugin changes it.
			$asked = is_string( $query ) && self::decides_a_write( $query, $wpdb ) ? $query : '';
			if ( '' !== $unread ) {
				self::$again = true;
				try {
					$there = $wpdb->get_var( $unread ); // phpcs:ignore WordPress.DB,PluginCheck.Security.DirectDB.UnescapedDBParameter -- WordPress's own query, prepared by WordPress, sent once more as it was.
				} finally {
					self::$again = false;
				}
				if ( ! empty( $there ) || '' !== (string) $wpdb->last_error ) {
					throw new \RuntimeException( 'The database did not answer what WordPress asked right before it writes.' );
				}
			}
			return $query;
		};
		add_filter( 'query', $watch, PHP_INT_MIN );
		try {
			$work();
		} finally {
			remove_filter( 'query', $watch, PHP_INT_MIN );
		}
	}

	/**
	 * Whether a query is one WordPress decides by whether a row is added: update_metadata(), and wp_update_term()
	 * with the splitting of a category that shares its row.
	 *
	 * @param string $query Query.
	 * @param \wpdb  $db    Connection.
	 */
	private static function decides_a_write( string $query, \wpdb $db ): bool {
		$starts = array(
			"SELECT meta_id FROM {$db->postmeta} WHERE meta_key = ",
			"SELECT meta_id FROM {$db->termmeta} WHERE meta_key = ",
			"SELECT tt.term_taxonomy_id FROM {$db->term_taxonomy} AS tt INNER JOIN {$db->terms} AS t ON ",
			"SELECT COUNT(*) FROM {$db->term_taxonomy} tt WHERE tt.term_id = ",
			"SELECT term_id FROM {$db->term_taxonomy} WHERE term_taxonomy_id = ",
			"SELECT t.* FROM {$db->terms} t WHERE t.term_id = ",
		);
		foreach ( $starts as $start ) {
			if ( 0 === strncmp( $query, $start, strlen( $start ) ) ) {
				return true;
			}
		}
		return false;
	}
}
