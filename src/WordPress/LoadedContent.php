<?php
/**
 * The posts and terms one step of a request loads into the object cache.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Kernel\Jobs\MemoryRelief;

defined( 'ABSPATH' ) || exit;

/**
 * A step that reads every post of a site fills WordPress's object cache with them, and they stay until the
 * request ends. This lets go of what was loaded since it was made, and of nothing else: posts and terms the
 * request had before stay, and so does every other group (settings, other plugins).
 *
 * Only posts, terms, their meta and their links are dropped, which WordPress reads again when asked.
 *
 * A persistent object cache is shared with the site's visitors, so nothing is ever deleted from it. Only the
 * request's own copy is dropped, where the drop in can do that (MemoryRelief), once for every few megabytes.
 */
final class LoadedContent {

	/**
	 * Cache groups of posts and terms. Each taxonomy's links have a group of their own (LINKS).
	 */
	private const GROUPS = array( 'posts', 'post_meta', 'terms', 'term_meta', 'term-queries', PostCaches::TERMS_GROUP );

	/**
	 * End of the names of the groups that hold the terms of posts, one for each taxonomy.
	 */
	private const LINKS = '_relationships';

	/**
	 * Keys that were cached before, by group.
	 *
	 * @var array<string, array<int|string, true>>
	 */
	private $before = array();

	/**
	 * Remember what is cached now.
	 */
	public function __construct() {
		foreach ( self::cached() as $group => $entries ) {
			$this->before[ $group ] = array_fill_keys( array_keys( $entries ), true );
		}
	}

	/**
	 * Let go of the posts and terms loaded since this was made.
	 */
	public function release(): void {
		if ( ! self::is_private() ) {
			MemoryRelief::trim();
			return;
		}
		foreach ( self::cached() as $group => $entries ) {
			$loaded = array_keys( array_diff_key( $entries, $this->before[ $group ] ?? array() ) );
			if ( array() !== $loaded ) {
				wp_cache_delete_multiple( array_map( array( self::class, 'key' ), $loaded ), $group );
			}
		}
	}

	/**
	 * Whether the cache is WordPress's own, which lives only in this request.
	 */
	private static function is_private(): bool {
		return ! wp_using_ext_object_cache() && isset( $GLOBALS['wp_object_cache'] ) && $GLOBALS['wp_object_cache'] instanceof \WP_Object_Cache;
	}

	/**
	 * Entries of the groups of posts and terms, by group. Empty when the cache does not show them.
	 *
	 * @return array<string, array<int|string, mixed>>
	 */
	private static function cached(): array {
		if ( ! self::is_private() ) {
			return array();
		}
		$groups = $GLOBALS['wp_object_cache']->cache; // WordPress keeps it readable for older plugins (WP_Object_Cache::__get()).
		$found  = array();
		foreach ( is_array( $groups ) ? $groups : array() as $group => $entries ) {
			$group = (string) $group;
			if ( is_array( $entries ) && ( in_array( $group, self::GROUPS, true ) || self::LINKS === substr( $group, -strlen( self::LINKS ) ) ) ) {
				$found[ $group ] = $entries;
			}
		}
		return $found;
	}

	/**
	 * Key to delete a stored entry by. On a network WordPress puts the site's ID in front of it.
	 *
	 * @param int|string $stored Key as stored.
	 */
	private static function key( $stored ): string {
		$stored = (string) $stored;
		$prefix = is_multisite() ? get_current_blog_id() . ':' : '';
		return '' !== $prefix && 0 === strpos( $stored, $prefix ) ? substr( $stored, strlen( $prefix ) ) : $stored;
	}
}
