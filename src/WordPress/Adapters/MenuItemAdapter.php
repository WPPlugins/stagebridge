<?php
/**
 * Classic navigation menu items.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\WordPress\References;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Published nav_menu_item posts and the meta WordPress stores for them.
 *
 * The menu, the parent item and the linked post or term travel as UUIDs.
 * Custom links keep their URL, with the site URL replaced by a token.
 */
final class MenuItemAdapter extends PostRecords implements \StageBridge\Kernel\Contracts\NeedsParent, \StageBridge\Kernel\Contracts\ResumesRemoval {

	/**
	 * Meta keys and payload fields of scalar item settings.
	 */
	private const SCALAR_META = array(
		'item_type' => '_menu_item_type',
		'object'    => '_menu_item_object',
		'url'       => '_menu_item_url',
		'target'    => '_menu_item_target',
		'xfn'       => '_menu_item_xfn',
	);

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_MENU_ITEM;
	}

	/**
	 * An item without its menu is invisible: it is only written where its menu is.
	 */
	public function parent_type(): string {
		return References::TYPE_MENU;
	}

	/**
	 * Export field holding the menu's UUID.
	 */
	public function parent_field(): string {
		return 'menu';
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether the post is a published menu item.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return References::TYPE_MENU_ITEM === $this->site->references()->post_resource_type( $post );
	}

	/**
	 * Whether the post type is nav_menu_item.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return 'nav_menu_item' === $post_type;
	}

	/**
	 * Statuses of present menu items.
	 *
	 * @return string[]
	 */
	protected function writable_statuses(): array {
		return References::MENU_ITEM_STATUSES;
	}

	/**
	 * Menu item IDs, menu by menu (by term ID), parents before children, then items in no menu.
	 *
	 * Read from the tables, never through WP_Query or get_terms(): a theme or plugin hook on those
	 * (pre_get_posts, posts_pre_query, terms_clauses and the like) may hide items in some requests,
	 * and an item missing from discovery would read as deleted. A failed read throws, so it never
	 * looks like an empty site.
	 *
	 * @return list<int>
	 * @throws \RuntimeException When the database refuses a read.
	 */
	protected function discovery_ids(): array {
		global $wpdb;
		$statuses = References::MENU_ITEM_STATUSES;
		$in       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// Items in a menu with their parent item, one row per menu they are in.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Discovery reads past query hooks on purpose.
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statuses fill the placeholders added for them.
				"SELECT p.ID AS id, tt.term_id AS menu, ( SELECT pm.meta_value FROM %i pm WHERE pm.post_id = p.ID AND pm.meta_key = %s ORDER BY pm.meta_id LIMIT 1 ) AS parent FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s WHERE p.post_type = %s AND p.post_status IN ({$in}) ORDER BY tt.term_id, p.ID", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only placeholders are added; arguments match them.
				array_merge( array( $wpdb->postmeta, '_menu_item_menu_item_parent', $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, 'nav_menu', 'nav_menu_item' ), $statuses )
			),
			ARRAY_A
		);
		self::check_read( $wpdb );
		$menus = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$menus[ (int) $row['menu'] ][ (int) $row['id'] ] = (int) $row['parent'];
		}
		$ordered = array();
		foreach ( $menus as $parents ) {
			$ordered = array_merge( $ordered, self::parents_first( $parents ) );
		}

		// Items that lost their menu are still managed, so their removal can propagate.
		$all = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Discovery reads past query hooks on purpose.
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statuses fill the placeholders added for them.
				"SELECT ID FROM %i WHERE post_type = %s AND post_status IN ({$in}) ORDER BY ID", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only placeholders are added; arguments match them.
				array_merge( array( $wpdb->posts, 'nav_menu_item' ), $statuses )
			)
		);
		self::check_read( $wpdb );
		$listed  = array_fill_keys( $ordered, true );
		$orphans = array();
		foreach ( is_array( $all ) ? $all : array() as $id ) {
			if ( ! isset( $listed[ (int) $id ] ) ) {
				$orphans[] = (int) $id;
			}
		}

		return array_merge( $ordered, $orphans );
	}

	/**
	 * Throw when the last read failed.
	 *
	 * @param \wpdb $wpdb Database.
	 * @throws DiscoveryUnreadable When the database reported an error.
	 */
	private static function check_read( \wpdb $wpdb ): void {
		if ( '' !== (string) $wpdb->last_error ) {
			throw new DiscoveryUnreadable( 'menu items', (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Menu item.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$menus = wp_get_object_terms( $post->ID, 'nav_menu', array( 'fields' => 'ids' ) );
		$menu  = is_array( $menus ) && array() !== $menus ? (int) $menus[0] : 0;
		$type  = (string) get_post_meta( $post->ID, '_menu_item_type', true );

		$object_id  = (int) get_post_meta( $post->ID, '_menu_item_object_id', true );
		$object_ref = null;
		if ( 'post_type' === $type ) {
			$object_ref = $this->site->post_ref( $object_id, $pending, 'object_ref' );
		} elseif ( 'taxonomy' === $type ) {
			$object_ref = $this->site->term_ref( $object_id, $pending, 'object_ref' );
		}

		$classes = get_post_meta( $post->ID, '_menu_item_classes', true );
		$classes = array_values(
			array_filter(
				array_map( 'strval', is_array( $classes ) ? $classes : array() ),
				static function ( string $name ): bool {
					return '' !== $name;
				}
			)
		);

		$payload = array(
			'menu'        => $this->site->term_ref( $menu, $pending, 'menu' ),
			'parent'      => $this->site->post_ref( (int) get_post_meta( $post->ID, '_menu_item_menu_item_parent', true ), $pending, 'parent' ),
			'position'    => (int) $post->menu_order,
			'status'      => $post->post_status,
			'title'       => $post->post_title,
			'attr_title'  => $post->post_excerpt,
			'description' => $post->post_content,
			'object_ref'  => $object_ref,
			'classes'     => $classes,
		);
		foreach ( self::SCALAR_META as $field => $key ) {
			$payload[ $field ] = (string) get_post_meta( $post->ID, $key, true );
		}
		return $payload;
	}

	/**
	 * Write the item, its settings and its menu.
	 *
	 * @param \WP_Post|null        $existing     Item to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		$menu   = $this->site->import_term( $payload['menu'] ?? null, 'menu', $unresolved );
		$parent = $this->site->import_post( $payload['parent'] ?? null, 'parent', $unresolved );

		// Before the row is written: a link is never left without what it opens.
		$type = (string) ( $payload['item_type'] ?? '' );
		switch ( $type ) {
			case 'post_type':
				$object_id = $this->site->import_post( $payload['object_ref'] ?? null, 'object_ref', $unresolved );
				break;
			case 'taxonomy':
				$object_id = $this->site->import_term( $payload['object_ref'] ?? null, 'object_ref', $unresolved );
				break;
			case 'custom':
				$object_id = null;
				break;
			default:
				$object_id = 0;
		}

		$id = $this->save_post(
			array(
				'post_type'    => 'nav_menu_item',
				'post_status'  => (string) ( $payload['status'] ?? 'publish' ),
				'post_title'   => (string) ( $payload['title'] ?? '' ),
				'post_excerpt' => (string) ( $payload['attr_title'] ?? '' ),
				'post_content' => (string) ( $payload['description'] ?? '' ),
				'menu_order'   => (int) ( $payload['position'] ?? 0 ),
			),
			$existing,
			$operation_id
		);

		foreach ( self::SCALAR_META as $field => $key ) {
			update_post_meta( $id, $key, wp_slash( (string) ( $payload[ $field ] ?? '' ) ) );
		}
		update_post_meta( $id, '_menu_item_menu_item_parent', (string) $parent );
		update_post_meta( $id, '_menu_item_object_id', (string) ( $object_id ?? $id ) );
		$classes = isset( $payload['classes'] ) && is_array( $payload['classes'] ) ? array_values( array_map( 'strval', $payload['classes'] ) ) : array();
		update_post_meta( $id, '_menu_item_classes', wp_slash( array() === $classes ? array( '' ) : $classes ) );

		$result = wp_set_object_terms( $id, $menu > 0 ? array( $menu ) : array(), 'nav_menu' );
		if ( $result instanceof \WP_Error ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		return $id;
	}

	/**
	 * Menu items have no trash: a deleted one is gone.
	 */
	public function keeps_removed(): bool {
		return false;
	}

	/**
	 * Menu items have no trash: delete the item. The kernel kept a recovery copy.
	 *
	 * @param \WP_Post $post Menu item.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function deactivate( \WP_Post $post ): void {
		if ( ! wp_delete_post( $post->ID, true ) ) {
			throw new \RuntimeException( 'WordPress did not delete the menu item.' );
		}
	}

	/**
	 * Whether a link is there but in no menu: WordPress's delete takes it out of its menu before anything else.
	 *
	 * @param string $local_key Menu item ID.
	 * @throws DiscoveryUnreadable When the database reported an error.
	 */
	public function rest_of_removal( string $local_key ): bool {
		global $wpdb;
		wp_cache_delete( $local_key, 'posts' );
		$menus = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read right before the removal goes on, never cached.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i r INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = %d AND t.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, (int) $local_key, 'nav_menu' )
		);
		self::check_read( $wpdb );
		return '0' === (string) $menus;
	}
}
