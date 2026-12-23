<?php
/**
 * Posts a plugin creates and rewrites by itself, kept by each site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The posts the service connection registry names through an option (ServiceConnections::managed_post_options()).
 *
 * WildApricot Press, for one, rewrites its own login page on every page load, so the two sites never hold the
 * same copy and a pull or push would copy one site's error text onto the other (docs/internal-changes.md,
 * "Pages a plugin manages itself"). Such a post is kept per site: References::post_resource_type() gives it no
 * resource type, so it is never discovered, compared, listed, copied, deleted or referenced by UUID, and it
 * has no identity, so it is never a destination only or a deleted resource either. Its revisions and
 * autosaves go with it, and its meta travels only with a post, so none of it is synchronized.
 *
 * Post IDs are local, so each site reads the ID from its own option. An option that is missing or holds
 * anything but a whole number above zero names no post.
 */
final class ManagedPosts {

	/**
	 * Resource types whose local key is a post ID: the post itself and the overlays of a post (Yoast, Rank Math,
	 * Astra layout, Elementor design data and ACF values). A managed post's items of these types are kept per site.
	 *
	 * @param string $type Resource type.
	 */
	public static function keyed_by_post( string $type ): bool {
		return in_array( $type, array( References::TYPE_POST, 'yoast_post_seo', 'rankmath_post_seo', 'astra_post_settings', 'elementor_document', 'acf_values' ), true );
	}

	/**
	 * The ID an option value names, or zero when it names none.
	 *
	 * @param mixed $value Option value as stored.
	 */
	public static function parse( $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $value ) ) {
			return (int) $value;
		}
		return 0;
	}

	/**
	 * The IDs each site manages, by table prefix, for the rest of the request.
	 *
	 * Every post of every page asks, and staging reads inside a scope whose object cache starts empty, so without
	 * this each page of staging read the options again. Post IDs are local, so the prefix keys the answer. It is
	 * forgotten when WordPress writes one of the options (watch()), and a request that ends takes it along.
	 *
	 * @var array<string, list<int>>
	 */
	private static $known = array();

	/**
	 * How many times the answers were forgotten, for callers that hold what they derived from them.
	 *
	 * @var int
	 */
	private static $generation = 0;

	/**
	 * Forget what each site manages, so the next ids() reads the options. Public for the option hooks only.
	 *
	 * @param mixed $name Option name the hook passes, or null to forget at once.
	 */
	public static function forget( $name = null ): void {
		if ( null === $name || ( is_string( $name ) && ServiceConnections::is_managed_post_option( $name ) ) ) {
			self::$known = array();
			++self::$generation;
		}
	}

	/**
	 * Changes with every write of an option that names a managed post: what was derived from ids() before is stale.
	 */
	public static function generation(): int {
		return self::$generation;
	}

	/**
	 * Forget the answers when one of the options changes, on either site (also inside a scope).
	 */
	public static function watch(): void {
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ), 10, 1 );
		}
	}

	/**
	 * The IDs of the posts the current site manages, from its own options.
	 *
	 * @return list<int>
	 */
	public static function ids(): array {
		global $wpdb;
		$site = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		if ( ! isset( self::$known[ $site ] ) ) {
			$ids = array();
			foreach ( ServiceConnections::managed_post_options() as $name ) {
				$id = self::parse( get_option( $name, '' ) );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
			self::$known[ $site ] = array_values( $ids );
		}
		return self::$known[ $site ];
	}

	/**
	 * Whether the current site manages this post itself.
	 *
	 * @param int $id Post ID.
	 */
	public static function is_managed_id( int $id ): bool {
		return $id > 0 && in_array( $id, self::ids(), true );
	}

	/**
	 * Whether a post is one the current site manages itself, or a revision or autosave of one.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function covers( \WP_Post $post ): bool {
		$id = 'revision' === $post->post_type ? (int) $post->post_parent : (int) $post->ID;
		return self::is_managed_id( $id );
	}
}
