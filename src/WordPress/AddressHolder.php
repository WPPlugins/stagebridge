<?php
/**
 * What already has an address (slug) on this site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Kernel\FailedReads;

defined( 'ABSPATH' ) || exit;

/**
 * Follows WordPress's own rules (wp_unique_post_slug() and wp_unique_term_slug()): something is only reported
 * when WordPress would save the new item under another address because that something has this one.
 */
final class AddressHolder {

	/**
	 * Most holders looked at. Only a file's address can have more than one.
	 */
	private const LIMIT = 10;

	/**
	 * The posts that have the address, none when WordPress would keep it for the new one.
	 *
	 * @param string $slug   Address, as stored.
	 * @param string $status Status the post is saved with.
	 * @param string $type   Post type.
	 * @param int    $parent_id Parent post ID here, 0 for none.
	 * @param int    $own    ID of the post written, 0 for a new one.
	 * @return list<\WP_Post>
	 */
	public static function posts( string $slug, string $status, string $type, int $parent_id, int $own ): array {
		if ( '' === $slug || ! post_type_exists( $type ) ) {
			return array();
		}
		global $wpdb;
		if ( 'attachment' === $type ) {
			// A file's address is shared with every type.
			$query = $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND ID <> %d AND post_status <> %s ORDER BY ID LIMIT %d', $wpdb->posts, $slug, $own, 'trash', self::LIMIT );
		} elseif ( is_post_type_hierarchical( $type ) ) {
			$query = $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_type IN (%s, %s) AND post_parent = %d AND ID <> %d AND post_status <> %s ORDER BY ID LIMIT %d', $wpdb->posts, $slug, $type, 'attachment', $parent_id, $own, 'trash', self::LIMIT );
		} else {
			$query = $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_type = %s AND ID <> %d AND post_status <> %s ORDER BY ID LIMIT %d', $wpdb->posts, $slug, $type, $own, 'trash', self::LIMIT );
		}
		$ids = array_map( 'intval', $wpdb->get_col( $query ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above, read right before a write, by the index on the address.
		// "Nobody has it" would make a second one under another address: ask before anything is written.
		Answered::check( $wpdb );
		if ( array() === $ids ) {
			return array();
		}
		$given = wp_unique_post_slug( $slug, $own, $status, $type, $parent_id );
		if ( $given === $slug ) {
			self::sure();
			return array();
		}
		$posts = array_values(
			array_filter(
				array_map( 'get_post', $ids ),
				static function ( $post ): bool {
					return $post instanceof \WP_Post;
				}
			)
		);
		if ( count( $posts ) < count( $ids ) ) {
			self::sure();
		}
		return $posts;
	}

	/**
	 * An address nothing here has, for the time until the wanted one is free. A person sees it only when the job
	 * stops in between.
	 *
	 * @param string $slug         Wanted address, as stored.
	 * @param string $operation_id Operation ID of the write.
	 */
	public static function free( string $slug, string $operation_id ): string {
		return ( strlen( $slug ) > 180 ? 'item' : $slug ) . self::mark( $operation_id );
	}

	/**
	 * The post an earlier attempt of an operation left under its free address (free()), or null.
	 *
	 * @param string $slug         Address the post is saved with.
	 * @param string $type         Post type.
	 * @param string $operation_id Operation ID of the write.
	 */
	public static function made_by( string $slug, string $type, string $operation_id ): ?int {
		$mark = self::mark( $operation_id );
		if ( substr( $slug, -strlen( $mark ) ) !== $mark ) {
			return null;
		}
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_type = %s AND post_status <> %s ORDER BY ID LIMIT 1', $wpdb->posts, $slug, $type, 'trash' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read right before a write, by the index on the address.
		Answered::check( $wpdb );
		return null === $id ? null : (int) $id;
	}

	/**
	 * End of a free address: one no person gives, the same for every attempt of an operation.
	 *
	 * @param string $operation_id Operation ID.
	 */
	private static function mark( string $operation_id ): string {
		return '-' . substr( md5( $operation_id ), 0, 12 );
	}

	/**
	 * The term that has the address in its taxonomy, or null when WordPress would keep it.
	 *
	 * @param string $slug     Address, as stored.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent_id Parent term ID here, 0 for none.
	 * @param int    $own      ID of the term written, 0 for a new one.
	 */
	public static function term( string $slug, string $taxonomy, int $parent_id, int $own ): ?\WP_Term {
		if ( '' === $slug || ! taxonomy_exists( $taxonomy ) ) {
			return null;
		}
		global $wpdb;
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read right before a write, by the index on the address.
			$wpdb->prepare( 'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s AND t.term_id <> %d ORDER BY t.term_id LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, $slug, $taxonomy, $own )
		);
		Answered::check( $wpdb );
		if ( null === $id ) {
			return null;
		}
		$wanted = (object) array(
			'term_id'  => $own,
			'taxonomy' => $taxonomy,
			'parent'   => $parent_id,
		);
		$given  = wp_unique_term_slug( $slug, $wanted );
		if ( $given === $slug ) {
			self::sure();
			return null;
		}
		$term = Answered::by(
			static function () use ( $id, $taxonomy ) {
				return get_term( (int) $id, $taxonomy );
			}
		);
		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Stop when WordPress says that an address somebody has can be used, and a read failed in this request. It asks
	 * several times, and an answered question after the refused one hides the error.
	 *
	 * @throws \RuntimeException When a read failed.
	 */
	private static function sure(): void {
		if ( FailedReads::any() ) {
			throw new \RuntimeException( 'The database did not say whether an address is free.' );
		}
	}
}
