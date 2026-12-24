<?php
/**
 * The cache WPCode runs its active snippets from.
 *
 * @package StageBridge
 */

namespace StageBridge\WPCode;

defined( 'ABSPATH' ) || exit;

/**
 * WPCode copies the code of every active snippet into the option wpcode_snippets each time one is
 * saved in its own editor, by place on the page, and runs the snippets from there. StageBridge
 * writes the posts, so it rebuilds the option from this site's own snippets after a job or an Undo.
 *
 * Built with WPCode's own snippet class, the way WPCode_Snippet_Cache::cache_all_loaded_snippets()
 * builds it (WPCode 2.4.3), but never through its loaded objects: in the staging scope those hold
 * live's snippets, and would keep staging's afterwards.
 *
 * Where WPCode is not loaded in this request nothing can be added, so what is there is only
 * thinned out: the code of a snippet that is no longer active here never stays behind.
 */
final class SnippetCache {

	public const OPTION = 'wpcode_snippets';

	/**
	 * Rebuild the cache of the site in scope.
	 */
	public static function rebuild(): void {
		$ids = self::active_ids();
		if ( null === $ids ) {
			return;
		}
		$class = '\WPCode_Snippet';
		if ( ! class_exists( $class ) || ! in_array( 'get_data_for_caching', get_class_methods( $class ), true ) ) {
			self::thin_out( $ids );
			return;
		}
		if ( ! apply_filters( 'wpcode_cache_active_snippets', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPCode's own filter, asked as WPCode asks it.
			return;
		}
		$cache = array();
		// WPCode runs what is kept here, so never from an older row or older fields.
		wp_cache_delete_multiple( $ids, 'posts' );
		wp_cache_delete_multiple( $ids, 'post_meta' );
		_prime_post_caches( $ids, false, true );
		foreach ( $ids as $id ) {
			$post  = get_post( $id );
			$slugs = wp_get_post_terms( $id, SnippetAdapter::LOCATION, array( 'fields' => 'slugs' ) );
			if ( ! $post instanceof \WP_Post || ! is_array( $slugs ) || ! isset( $slugs[0] ) ) {
				continue;
			}
			$cache[ (string) $slugs[0] ][] = ( new $class( $post ) )->get_data_for_caching();
		}
		update_option( self::OPTION, $cache );
	}

	/**
	 * Drop the snippets that are not active here from the cache.
	 *
	 * @param int[] $ids Active snippets.
	 */
	private static function thin_out( array $ids ): void {
		\StageBridge\WordPress\StoredOption::read_again( self::OPTION );
		$cache = get_option( self::OPTION, array() );
		if ( ! is_array( $cache ) ) {
			return;
		}
		foreach ( $cache as $location => $snippets ) {
			$cache[ $location ] = array_values(
				array_filter(
					is_array( $snippets ) ? $snippets : array(),
					static function ( $snippet ) use ( $ids ): bool {
						return is_array( $snippet ) && in_array( (int) ( $snippet['id'] ?? 0 ), $ids, true );
					}
				)
			);
		}
		update_option( self::OPTION, array_filter( $cache ) );
	}

	/**
	 * Active snippets, newest first as WPCode lists them, or null when the database does not say.
	 *
	 * @return list<int>|null
	 */
	private static function active_ids(): ?array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_status = %s ORDER BY post_date DESC, ID DESC', $wpdb->posts, SnippetAdapter::POST_TYPE, 'publish' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read once after a job, past every query filter.
		return '' !== $wpdb->last_error ? null : array_map( 'intval', $ids );
	}
}
