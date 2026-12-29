<?php
/**
 * What discovery reads of posts and their meta, without keeping it.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\IdSpaces;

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
	 * Load the rows of a page of posts with their terms and fields, as _prime_post_caches() does, and never keep the
	 * answer of a read the database refused.
	 *
	 * @param int[] $ids   Post IDs.
	 * @param bool  $terms Whether to load their terms.
	 */
	public static function load_posts( array $ids, bool $terms ): void {
		_prime_post_caches( $ids, false, false );
		self::load_meta( 'post', $ids );
		if ( $terms ) {
			self::load_terms( $ids, array_values( array_unique( array_filter( array_map( 'get_post_type', $ids ) ) ) ) );
		}
	}

	/**
	 * Load the fields of a page of posts or terms into WordPress's cache.
	 *
	 * WordPress keeps "no fields" for every ID of a page whose read the database refused. A lasting object cache
	 * would give that answer to later requests too, also to the check right before a write. So nothing of such a
	 * read is kept, and each post or term then reads its own fields.
	 *
	 * @param 'post'|'term' $type What the IDs are.
	 * @param int[]         $ids  Post or term IDs.
	 * @return bool Whether the database answered, or was not asked.
	 */
	public static function load_meta( string $type, array $ids ): bool {
		$group   = $type . '_meta';
		$missing = self::not_cached( $ids, $group );
		if ( array() === $missing ) {
			return true;
		}
		$failed = self::failed_queries();
		update_meta_cache( $type, $missing );
		if ( self::failed_queries() === $failed ) {
			return true;
		}
		wp_cache_delete_multiple( $missing, $group );
		return false;
	}

	/**
	 * Load what a page of objects is filed in into WordPress's cache, and keep nothing of a refused read (load_meta()).
	 *
	 * @param int[]           $ids   Object IDs.
	 * @param string|string[] $types Object types whose taxonomies are read.
	 */
	public static function load_terms( array $ids, $types ): void {
		$missing = array();
		foreach ( get_object_taxonomies( $types ) as $taxonomy ) {
			$missing[ $taxonomy . '_relationships' ] = self::not_cached( $ids, $taxonomy . '_relationships' );
		}
		if ( array() === array_filter( $missing ) ) {
			return;
		}
		// WordPress can make several queries here, so an answered one can follow a refused one.
		$failed = self::failed_queries();
		update_object_term_cache( $ids, $types );
		if ( self::failed_queries() === $failed ) {
			return;
		}
		foreach ( $missing as $group => $not_cached ) {
			wp_cache_delete_multiple( $not_cached, $group );
		}
		// The query itself keeps its answer too, until a term changes.
		wp_cache_set_terms_last_changed();
	}

	/**
	 * Read the row and fields of a post or term, and what it is filed in, from the database instead of WordPress's cache,
	 * and stop when the database does not give the row or the fields. Called right before a resource is compared for a write or a
	 * removal: what a cache holds can be wrong for a long time, whoever put it there, and is never a reason to
	 * replace a person's value.
	 *
	 * Also the settings an adapter names (ReadsStoredSettings). Otherwise only for adapters that read this site's own
	 * cache by a post or term ID. A staging site read through its scope
	 * has a cache of its own that lasts for one read.
	 *
	 * @param \StageBridge\Kernel\Contracts\ResourceAdapter $adapter Adapter about to be read.
	 * @param string|null                                   $key     Local key, null when it has none.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function read_again( \StageBridge\Kernel\Contracts\ResourceAdapter $adapter, ?string $key ): void {
		foreach ( $adapter instanceof ReadsStoredSettings ? $adapter->setting_names( $key ) : array() as $name ) {
			StoredOption::read_again( $name );
		}
		if ( null === $key || ! $adapter instanceof \StageBridge\Kernel\Contracts\KeyedByRowId ) {
			return;
		}
		$id    = (int) $key;
		$space = $adapter->id_space();
		if ( IdSpaces::TERMS === $space ) {
			self::load_row_again( 'term', $id );
			self::load_again( 'term', $id );
			$types = 'term';
		} elseif ( IdSpaces::POSTS === $space ) {
			self::load_row_again( 'post', $id );
			self::load_again( 'post', $id );
			$parent = (int) wp_get_post_parent_id( $id );
			if ( $parent > 0 ) {
				// A variation reads the attributes of its product.
				self::load_again( 'post', $parent );
			}
			$types = (string) get_post_type( $id );
		} else {
			if ( $adapter instanceof \StageBridge\Kernel\Contracts\InvalidatesCaches ) {
				// Rows of a plugin's own table, which its adapter keeps for the request.
				$adapter->invalidate( $key );
			}
			return;
		}
		if ( ! $adapter->owns_rows() || '' === $types ) {
			// The design or the SEO settings of a post are fields only.
			return;
		}
		self::forget_terms_of( $id );
		$taxonomies = get_object_taxonomies( $types );
		foreach ( $taxonomies as $taxonomy ) {
			wp_cache_delete( (string) $id, $taxonomy . '_relationships' );
		}
		wp_cache_set_terms_last_changed();
		// Refused, nothing of it is kept, and the read that needs it asks again.
		self::load_terms( array( $id ), $types );
		// Their rows too, but not of WordPress's own kinds: a multilingual plugin keeps the members of a translation
		// group in the text of a term.
		$terms = array();
		foreach ( $taxonomies as $taxonomy ) {
			if ( in_array( $taxonomy, array( 'category', 'post_tag', 'post_format', 'nav_menu', 'link_category' ), true ) ) {
				continue;
			}
			$kept  = wp_cache_get( (string) $id, $taxonomy . '_relationships' );
			$terms = array_merge( $terms, is_array( $kept ) ? array_map( 'intval', $kept ) : array() );
		}
		if ( array() !== $terms ) {
			wp_cache_delete_multiple( $terms, 'terms' );
			_prime_term_caches( $terms, false );
		}
	}

	/**
	 * Drop the fields of some posts, those of the posts they belong to and the terms kept for them, so that the
	 * reads after it come from the database. As read_again() does, for many posts with one small query and nothing
	 * loaded yet.
	 *
	 * @param int[] $ids Post IDs.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public static function forget_fields( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$parents = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_parent FROM %i WHERE post_parent > 0 AND ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $wpdb->posts, ...array_values( $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are added, one for each ID. A cached answer is what this avoids.
		if ( array() === $parents ) {
			\StageBridge\Database\Answered::check( $wpdb );
		}
		// A variation reads the attributes of its product.
		wp_cache_delete_multiple( array_values( array_unique( array_map( 'intval', array_merge( $ids, $parents ) ) ) ), 'post_meta' );
		self::forget_terms_of( $ids );
	}

	/**
	 * Load the row of one post or term from the database. A visitor who opens a page while a person saves it can leave
	 * the older row in a lasting cache until the next save.
	 *
	 * @param 'post'|'term' $type What it is.
	 * @param int           $id   Its ID.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function load_row_again( string $type, int $id ): void {
		wp_cache_delete( (string) $id, $type . 's' );
		$failed = self::failed_queries();
		'term' === $type ? get_term( $id ) : get_post( $id );
		if ( self::failed_queries() !== $failed ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
		}
	}

	/**
	 * Load the fields of one post or term from the database.
	 *
	 * @param 'post'|'term' $type What it is.
	 * @param int           $id   Its ID.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private static function load_again( string $type, int $id ): void {
		wp_cache_delete( (string) $id, $type . '_meta' );
		if ( ! self::load_meta( $type, array( $id ) ) ) {
			throw new \RuntimeException( 'The database did not answer a question about what is on this site.' );
		}
	}

	/**
	 * How many failed queries WordPress noted so far in this request, also while errors are hidden.
	 */
	private static function failed_queries(): int {
		global $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
		return is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WordPress's own list.
	}

	/**
	 * Which of these IDs a cache group has no entry for.
	 *
	 * @param int[]  $ids   IDs.
	 * @param string $group Cache group.
	 * @return list<int>
	 */
	private static function not_cached( array $ids, string $group ): array {
		$missing = array();
		foreach ( wp_cache_get_multiple( array_values( array_unique( array_map( 'intval', $ids ) ) ), $group ) as $id => $kept ) {
			if ( false === $kept ) {
				$missing[] = (int) $id;
			}
		}
		return $missing;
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
			if ( $used - self::$flushed_at >= 8 * 1048576 && \StageBridge\Kernel\Jobs\MemoryRelief::drop_persistent_copy() ) {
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
	 * Bytes of the texts of each post, read without loading them. A post that is not there is missing.
	 *
	 * @param int[] $ids Post IDs, at least one.
	 * @return array<int, int> Post ID to bytes.
	 */
	public static function text_bytes( array $ids ): array {
		global $wpdb;
		$ids   = array_map( 'intval', array_values( $ids ) );
		$found = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Sizes only, read once for a page.
			$wpdb->prepare(
				'SELECT ID, LENGTH(post_content) + LENGTH(post_content_filtered) + LENGTH(post_excerpt) FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->posts ), $ids )
			),
			ARRAY_N
		);
		$bytes = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$bytes[ (int) $row[0] ] = (int) $row[1];
		}
		return $bytes;
	}

	/**
	 * The posts that fit a number of bytes together. One that does not fit is left out, the others still go in.
	 *
	 * @param array<int, int> $bytes Post ID to bytes.
	 * @param int             $limit Most bytes.
	 * @return list<int> Post IDs.
	 */
	public static function within( array $bytes, int $limit ): array {
		$fit = array();
		foreach ( $bytes as $id => $size ) {
			if ( $size <= $limit ) {
				$fit[]  = $id;
				$limit -= $size;
			}
		}
		return $fit;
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
		return isset( $rows[ $key ][0] ) ? StagingValues::read( $rows[ $key ][0] ) : '';
	}
}
