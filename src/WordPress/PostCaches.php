<?php
/**
 * What discovery reads of posts and their meta, without keeping it.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Discovery reads every post of a site in one request, a page at a time. The
 * post and post meta caches WordPress fills for a page would otherwise stay
 * for the rest of the request: the whole meta of every post, Elementor's
 * design JSON included, adds up until PHP runs out of memory.
 *
 * Three helpers: forget() drops what a page primed, meta_rows() reads only
 * the meta keys a page needs, straight from the table and without touching
 * the cache, and weights() tells how many bytes of meta a page would load.
 */
final class PostCaches {

	/**
	 * Meta a page may leave cached: below this many bytes of meta values the
	 * cache is cheaper kept than read again, because the posts that turn out
	 * to be changes read their meta once more when they are exported.
	 */
	public const KEEP_BYTES = 131072;

	/**
	 * Cache group of the term IDs of posts as stored (PostRecords), by post ID and taxonomy. They are kept
	 * for the request like the post rows, which are small too, in the object cache of the site that read
	 * them (a staging scope has its own, new for each run), never in a persistent cache. A change of a
	 * post's terms drops its entry (forget_terms_of()).
	 */
	public const TERMS_GROUP = 'stagebridge_post_terms';

	/**
	 * Actions WordPress runs when a post's term relationships change or its term cache is cleaned.
	 */
	private const TERM_CHANGES = array( 'set_object_terms', 'deleted_term_relationships', 'clean_object_term_cache' );

	/**
	 * Memory used when a persistent cache's runtime copy was last flushed.
	 *
	 * @var int
	 */
	private static $flushed_at = 0;

	/**
	 * Drop the request's copies of the post meta a page of posts loaded.
	 *
	 * The post rows and their terms as stored (TERMS_GROUP) stay: they are
	 * small, and what the planner reads next (labels, exports of changed
	 * items) finds them without a query. A page whose meta is small stays
	 * cached too (KEEP_BYTES).
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function forget( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		self::drop( $ids, array( 'post_meta' ), self::cached_bytes( $ids, 'post_meta' ) );
	}

	/**
	 * Drop a post's kept term IDs whenever its terms change (forget_terms_of()), in every request. Added when
	 * StageBridge loads, not when a request keeps terms: an object cache drop-in that ignores non-persistent
	 * groups keeps them from an earlier request. The actions run on every term change and clean_post_cache
	 * of any request, so the group is declared non-persistent here too: with a persistent cache that honours
	 * it, their deletes stay in the request's memory instead of each costing a call to the cache backend. A
	 * drop-in that ignores it still makes the call, which keeps its copy right.
	 */
	public static function watch(): void {
		wp_cache_add_non_persistent_groups( self::TERMS_GROUP );
		foreach ( self::TERM_CHANGES as $action ) {
			if ( false === has_action( $action, array( self::class, 'forget_terms_of' ) ) ) {
				add_action( $action, array( self::class, 'forget_terms_of' ) );
			}
		}
	}

	/**
	 * Keep the term IDs of some posts as stored for the rest of the request (TERMS_GROUP). A change of their
	 * terms drops them (watch()).
	 *
	 * @param array<int, array<string, list<int>>> $terms Term IDs by post ID and taxonomy, of every post read.
	 */
	public static function keep_terms( array $terms ): void {
		wp_cache_add_non_persistent_groups( self::TERMS_GROUP );
		wp_cache_set_multiple( $terms, self::TERMS_GROUP );
	}

	/**
	 * Term IDs of a post by taxonomy that keep_terms() kept, or null when none are kept.
	 *
	 * @param int $id Post ID.
	 * @return array<string, list<int>>|null
	 */
	public static function kept_terms( int $id ): ?array {
		$kept = wp_cache_get( (string) $id, self::TERMS_GROUP );
		return is_array( $kept ) ? $kept : null;
	}

	/**
	 * Which of these posts have no term IDs kept.
	 *
	 * @param int[] $ids Post IDs.
	 * @return list<int>
	 */
	public static function terms_missing( array $ids ): array {
		$missing = array();
		foreach ( wp_cache_get_multiple( array_map( 'intval', $ids ), self::TERMS_GROUP ) as $id => $kept ) {
			if ( ! is_array( $kept ) ) {
				$missing[] = (int) $id;
			}
		}
		return $missing;
	}

	/**
	 * Drop the kept term IDs of objects whose terms changed, in the cache of the site that changed them.
	 * Public for the actions only.
	 *
	 * @param int|int[] $object_ids Object IDs. A user or link with a post's ID only costs that post a query.
	 */
	public static function forget_terms_of( $object_ids ): void {
		wp_cache_delete_multiple( array_map( 'intval', (array) $object_ids ), self::TERMS_GROUP );
	}

	/**
	 * Drop the request's copies of the terms and term meta a page loaded, as forget() does for posts.
	 *
	 * @param int[] $ids Term IDs.
	 */
	public static function forget_terms( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		// A term costs about a kilobyte with its meta.
		self::drop( $ids, array( 'term_meta', 'terms' ), count( $ids ) * 1024 );
	}

	/**
	 * Drop one cache group's entries of these IDs when they hold more than KEEP_BYTES.
	 *
	 * The staging scope's cache is private to the scope, so its entries are
	 * deleted one by one. A persistent object cache is shared with the site's
	 * visitors: nothing is deleted from it, and its runtime copy is flushed
	 * where the drop in supports that, once for every few megabytes of
	 * memory rather than for every chunk.
	 *
	 * @param int[]    $ids    IDs.
	 * @param string[] $groups Cache groups.
	 * @param int      $bytes  Bytes the entries hold.
	 */
	private static function drop( array $ids, array $groups, int $bytes ): void {
		if ( $bytes <= self::KEEP_BYTES ) {
			return;
		}
		$isolated = isset( $GLOBALS['wp_object_cache'] ) && $GLOBALS['wp_object_cache'] instanceof \StageBridge\Staging\IsolatedObjectCache;
		if ( ! $isolated && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			$used = memory_get_usage();
			if ( $used - self::$flushed_at >= 8 * 1048576 && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) && function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
				self::$flushed_at = memory_get_usage();
			}
			return;
		}
		foreach ( $ids as $id ) {
			foreach ( $groups as $group ) {
				wp_cache_delete( (string) (int) $id, $group );
			}
		}
	}

	/**
	 * Bytes of values the cache holds for these IDs in a group, without a query.
	 *
	 * @param int[]  $ids   IDs.
	 * @param string $group Cache group.
	 */
	private static function cached_bytes( array $ids, string $group ): int {
		$bytes = 0;
		foreach ( $ids as $id ) {
			$entry = wp_cache_get( (string) (int) $id, $group );
			if ( ! is_array( $entry ) ) {
				continue;
			}
			foreach ( $entry as $values ) {
				foreach ( (array) $values as $value ) {
					$bytes += is_string( $value ) ? strlen( $value ) : 16;
				}
			}
		}
		return $bytes;
	}

	/**
	 * Raw values of some meta keys of some posts, read with one query and not
	 * cached. Values are as stored (serialized strings stay strings), in
	 * meta_id order, like WordPress's own meta cache.
	 *
	 * @param int[]    $ids  Post IDs.
	 * @param string[] $keys Meta keys.
	 * @return array<int, array<string, list<string>>> Post ID to key to values. Every ID is present.
	 */
	public static function meta_rows( array $ids, array $keys ): array {
		global $wpdb;
		$rows = array();
		foreach ( $ids as $id ) {
			$rows[ (int) $id ] = array();
		}
		if ( array() === $ids || array() === $keys ) {
			return $rows;
		}
		$ids   = array_map( 'intval', array_values( $ids ) );
		$keys  = array_values( $keys );
		$found = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Planning reads current state, once.
			$wpdb->prepare(
				'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->postmeta ), $ids, $keys )
			),
			ARRAY_N
		);
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$rows[ (int) $row[0] ][ (string) $row[1] ][] = (string) $row[2];
		}
		return $rows;
	}

	/**
	 * Bytes of meta values of each post, read without loading the values.
	 *
	 * @param int[]         $ids  Post IDs.
	 * @param string[]|null $keys Only these meta keys, every key when null.
	 * @return array<int, int> Post ID to bytes. Every ID is present.
	 */
	public static function weights( array $ids, ?array $keys = null ): array {
		global $wpdb;
		$weights = array();
		foreach ( $ids as $id ) {
			$weights[ (int) $id ] = 0;
		}
		if ( array() === $ids ) {
			return $weights;
		}
		$ids  = array_map( 'intval', array_values( $ids ) );
		$args = array_merge( array( $wpdb->postmeta ), $ids );
		if ( null !== $keys && array() !== $keys ) {
			$args  = array_merge( $args, array_values( $keys ) );
			$query = $wpdb->prepare(
				'SELECT post_id, SUM(LENGTH(meta_value)) FROM %i WHERE post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') GROUP BY post_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				$args
			);
		} else {
			$query = $wpdb->prepare(
				'SELECT post_id, SUM(LENGTH(meta_value)) FROM %i WHERE post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY post_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				$args
			);
		}
		$found = $wpdb->get_results( $query, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Planning reads current state, once; prepared above.
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$weights[ (int) $row[0] ] = (int) $row[1];
		}
		return $weights;
	}

	/**
	 * Bytes of all meta values of each post and of some keys of it, read
	 * with one query and without loading the values.
	 *
	 * @param int[]    $ids  Post IDs.
	 * @param string[] $keys Meta keys, at least one.
	 * @return array<int, array{0: int, 1: int}> Post ID to bytes of all its meta and of the keys. Every ID is present.
	 */
	public static function split_weights( array $ids, array $keys ): array {
		global $wpdb;
		$weights = array();
		foreach ( $ids as $id ) {
			$weights[ (int) $id ] = array( 0, 0 );
		}
		if ( array() === $ids || array() === $keys ) {
			return $weights;
		}
		$ids   = array_map( 'intval', array_values( $ids ) );
		$keys  = array_values( $keys );
		$found = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Planning reads current state, once.
			$wpdb->prepare(
				'SELECT post_id, SUM(LENGTH(meta_value)), SUM(IF(meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . '), LENGTH(meta_value), 0)) FROM %i WHERE post_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY post_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( $keys, array( $wpdb->postmeta ), $ids )
			),
			ARRAY_N
		);
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$weights[ (int) $row[0] ] = array( (int) $row[1], (int) $row[2] );
		}
		return $weights;
	}

	/**
	 * The value get_post_meta( $id, $key, true ) returns for raw rows.
	 *
	 * @param array<string, list<string>> $rows Raw values of one post by key.
	 * @param string                      $key  Meta key.
	 * @return mixed '' when the key has no value.
	 */
	public static function single( array $rows, string $key ) {
		return isset( $rows[ $key ][0] ) ? maybe_unserialize( $rows[ $key ][0] ) : '';
	}
}
