<?php
/**
 * Pictures StageBridge moved to the trash, while StageBridge is switched off.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Files\LibraryFiles;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps WordPress's daily clean up from deleting the file of a picture on the site when nobody watches.
 *
 * A pull or push can move a picture to the trash whose file another entry of the media library uses (SharedFiles).
 * WordPress deletes that file with the old entry 30 days later. While StageBridge is active it stays. Before StageBridge
 * is switched off, or deleted, the entry is taken out of the clean up: the record with the time it went to the trash
 * gets another name, which is all the clean up looks for. The entry, its files and its place in the trash stay as they
 * are, so a person can take it out of the trash as before, and nothing has to be done when StageBridge never comes back.
 *
 * First every picture StageBridge trashed is held, then those that share no file are let go. A request cut off in between
 * leaves one too many in the trash, never one too few: WordPress switches a plugin off after this.
 */
final class HeldTrash {

	/**
	 * Post meta: the time a held entry went to the trash, under StageBridge's own name.
	 */
	public const META = '_stagebridge_trash_time';

	private const TIME = '_wp_trash_meta_time';

	/**
	 * Entries looked at together.
	 */
	private const ENTRIES = 200;

	/**
	 * Seconds to look for entries that can be let go. On a site where that is not enough the others stay held.
	 */
	private const SECONDS = 5;

	/**
	 * StageBridge is about to be off.
	 */
	public static function hold(): void {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT STRAIGHT_JOIN DISTINCT r.post_id FROM %i r INNER JOIN %i p ON p.ID = r.post_id AND p.post_type = 'attachment' AND p.post_status = 'trash' WHERE r.meta_key = %s", $wpdb->postmeta, $wpdb->posts, RemovedPosts::META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rare, and the cache may not know.
		foreach ( array_chunk( $ids, self::ENTRIES ) as $some ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE post_id IN ( ' . implode( ', ', $some ) . ' ) AND meta_key = %s', $wpdb->postmeta, self::META, self::TIME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Whole numbers only.
		}
		$until = microtime( true ) + self::SECONDS;
		$base  = (string) wp_get_upload_dir()['basedir'];
		self::forget_cached( $ids );
		foreach ( array_chunk( $ids, self::ENTRIES ) as $some ) {
			try {
				self::let_go( self::unused( $some, $base, $until ) );
			} catch ( \RuntimeException $e ) {
				return;
			}
			if ( microtime( true ) > $until ) {
				return;
			}
		}
	}

	/**
	 * Those of some entries whose files nobody else uses. Two entries StageBridge trashed need a file no more than one.
	 *
	 * @param int[]  $ids   Attachment IDs.
	 * @param string $base  Uploads folder.
	 * @param float  $until Time to give up at.
	 * @return int[]
	 * @throws \RuntimeException When the media library cannot be read, or not in time.
	 */
	private static function unused( array $ids, string $base, float $until ): array {
		global $wpdb;
		update_meta_cache( 'post', $ids );
		$files = array();
		$all   = array();
		foreach ( $ids as $id ) {
			$files[ $id ] = array_flip( LibraryFiles::named_by( $id, $base ) );
			$all         += $files[ $id ];
		}
		$used = LibraryFiles::owners( $wpdb, array_map( 'strval', array_keys( $all ) ), $base, true, false, $until, true );
		return array_keys(
			array_filter(
				$files,
				static function ( array $names ) use ( $used ): bool {
					// An entry whose files are not known is not let go.
					return array() !== $names && array() === array_intersect_key( $names, $used );
				}
			)
		);
	}

	/**
	 * StageBridge is on again: the entries take part in the clean up as before, and Undo still finds them in the trash.
	 */
	public static function give_back(): void {
		self::let_go( self::held() );
	}

	/**
	 * Entries that are held.
	 *
	 * @return int[]
	 */
	private static function held(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s ORDER BY post_id', $wpdb->postmeta, self::META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rare, and the cache may not know.
	}

	/**
	 * Give the record of some entries its name back.
	 *
	 * One a person took out of the trash meanwhile needs no such time, and one a person trashed again has a newer one:
	 * StageBridge's old record goes then, so that WordPress does not clean up too early.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	private static function let_go( array $ids ): void {
		global $wpdb;
		foreach ( array_chunk( $ids, 200 ) as $some ) {
			$in = 'IN ( ' . implode( ', ', array_map( 'intval', $some ) ) . ' )';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Whole numbers only.
			$rows = $wpdb->query( $wpdb->prepare( "SELECT p.ID FROM %i p LEFT JOIN %i t ON t.post_id = p.ID AND t.meta_key = %s WHERE p.ID $in AND ( p.post_status <> 'trash' OR t.meta_id IS NOT NULL )", $wpdb->posts, $wpdb->postmeta, self::TIME ) );
			if ( ! is_int( $rows ) || '' !== (string) $wpdb->last_error ) {
				return;
			}
			$old = array_map( 'intval', wp_list_pluck( (array) $wpdb->last_result, 'ID' ) );
			foreach ( array_intersect( $some, $old ) as $id ) {
				$wpdb->delete(
					$wpdb->postmeta,
					array(
						'post_id'  => $id,
						'meta_key' => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery -- With the post ID.
					)
				);
			}
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET meta_key = %s WHERE post_id $in AND meta_key = %s", $wpdb->postmeta, self::TIME, self::META ) );
			// phpcs:enable
			self::forget_cached( $some );
		}
	}

	/**
	 * Drop what WordPress remembers of their records.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	private static function forget_cached( array $ids ): void {
		foreach ( $ids as $id ) {
			wp_cache_delete( (string) $id, 'post_meta' );
		}
	}
}
