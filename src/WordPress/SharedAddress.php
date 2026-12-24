<?php
/**
 * An Undo gives a page its address back while the page that took it is still there.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress gives a post another address ("page-2") when a second one has the same. An Undo removes what a pull
 * brought last, because settings and menus that name it go back first. So a page it restores before that keeps its
 * own address, as long as every other holder of it leaves the site later in the same Undo.
 */
final class SharedAddress {

	/**
	 * Run a write.
	 *
	 * @param callable $leaves Whether a post leaves later, given its ID and whether it is a media file.
	 * @param callable $write  Write, which returns the local key.
	 * @phpstan-param callable(string, bool): bool $leaves
	 * @phpstan-param callable(): string $write
	 */
	public static function during( callable $leaves, callable $write ): string {
		if ( ! function_exists( 'add_filter' ) ) {
			// The kernel also runs without WordPress in its tests.
			return $write();
		}
		$keep = static function ( $slug, $id, $status, $type, $post_parent, $wanted = '' ) use ( $leaves ) {
			return $slug !== $wanted && '' !== (string) $wanted && self::free( (string) $wanted, (int) $id, (string) $type, $leaves ) ? $wanted : $slug;
		};
		add_filter( 'wp_unique_post_slug', $keep, 10, 6 );
		try {
			return $write();
		} finally {
			remove_filter( 'wp_unique_post_slug', $keep, 10 );
		}
	}

	/**
	 * Whether every other post with an address leaves. Never true when nobody has it: then WordPress refused it for
	 * another reason, such as a word it keeps for feeds.
	 *
	 * @param string   $slug   Address.
	 * @param int      $id     Post that gets it.
	 * @param string   $type   Its post type.
	 * @param callable $leaves See during().
	 * @phpstan-param callable(string, bool): bool $leaves
	 */
	private static function free( string $slug, int $id, string $type, callable $leaves ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As WordPress itself asks who has an address.
		$holders = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_type FROM %i WHERE post_name = %s AND ID <> %d AND ( post_type = %s OR post_type = \'attachment\' OR %s = \'attachment\' ) LIMIT 20', $wpdb->posts, $slug, $id, $type, $type ) );
		foreach ( (array) $holders as $holder ) {
			if ( ! $leaves( (string) $holder->ID, 'attachment' === $holder->post_type ) ) {
				return false;
			}
		}
		return is_array( $holders ) && array() !== $holders && count( $holders ) < 20;
	}
}
