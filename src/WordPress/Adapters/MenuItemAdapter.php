<?php
/**
 * Classic navigation menu items.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\HoldsLinks;
use StageBridge\Kernel\Contracts\MissesAfterUndo;
use StageBridge\Kernel\Contracts\NamesOtherResources;
use StageBridge\Database\Answered;
use StageBridge\Kernel\SettingTargets;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\References;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Published nav_menu_item posts and the meta WordPress stores for them.
 *
 * The menu, the parent item and the linked post or term travel as UUIDs.
 * Custom links keep their URL, with the site URL replaced by a token.
 */
final class MenuItemAdapter extends PostRecords implements \StageBridge\Kernel\Contracts\NeedsParent, \StageBridge\Kernel\Contracts\FollowsNewKey, NamesOtherResources, HoldsLinks, MissesAfterUndo, \StageBridge\Kernel\Contracts\ResumesRemoval, \StageBridge\Kernel\Contracts\NamesUncopiedFields {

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

		// Items in a menu with their parent item, one row per menu they are in. The + 0 changes no order. Without it a
		// database whose statistics are old walks the whole table of fields by meta_id for each item.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Discovery reads past query hooks on purpose.
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statuses fill the placeholders added for them.
				"SELECT p.ID AS id, tt.term_id AS menu, ( SELECT pm.meta_value FROM %i pm WHERE pm.post_id = p.ID AND pm.meta_key = %s ORDER BY pm.meta_id + 0 LIMIT 1 ) AS parent FROM %i p INNER JOIN %i tr ON tr.object_id = p.ID INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s WHERE p.post_type = %s AND p.post_status IN ({$in}) ORDER BY tt.term_id, p.ID", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only placeholders are added; arguments match them.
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
	 * Fields write() saves with the row, in one query.
	 *
	 * @return list<string>
	 */
	protected function row_fields(): array {
		return array( 'position', 'status', 'title', 'attr_title', 'description' );
	}

	/**
	 * Which object the item links to is read by its type, written before the object: in between, the old object's
	 * number reads as another kind of thing. So the stored number itself is compared.
	 *
	 * @param string               $field  Payload field.
	 * @param \WP_Post             $post   Menu item.
	 * @param array<string, mixed> $now    Payload now.
	 * @param array<string, mixed> $before Payload before the write.
	 * @param array<string, mixed> $target Payload written.
	 */
	protected function between( string $field, \WP_Post $post, array $now, array $before, array $target ): bool {
		if ( parent::between( $field, $post, $now, $before, $target ) ) {
			return true;
		}
		$stored = (int) get_post_meta( $post->ID, '_menu_item_object_id', true );
		return 'object_ref' === $field && ( $this->object_of( $post->ID, $before ) === $stored || $this->object_of( $post->ID, $target ) === $stored );
	}

	/**
	 * Number of the object a payload links to on this site, null when it is not here.
	 *
	 * @param int                  $id      Menu item ID.
	 * @param array<string, mixed> $payload Payload.
	 */
	private function object_of( int $id, array $payload ): ?int {
		$uuid = is_string( $payload['object_ref'] ?? null ) ? $payload['object_ref'] : '';
		switch ( (string) ( $payload['item_type'] ?? '' ) ) {
			case 'post_type':
				return '' === $uuid ? null : $this->site->references()->local_post( $uuid );
			case 'taxonomy':
				return '' === $uuid ? null : $this->site->references()->local_linked_term( $uuid, (string) ( $payload['object'] ?? '' ) );
			case 'custom':
				return $id;
			default:
				return null;
		}
	}

	/**
	 * Load what the payloads of a page of links read besides their own rows and meta: what they open, the links above
	 * them and their menus.
	 *
	 * @param int[] $ids Menu item IDs, their rows and meta already loaded.
	 */
	protected function prime_page( array $ids ): void {
		$this->load_linked( $ids );
	}

	/**
	 * Load links that are read next, with all their payloads read.
	 *
	 * @param string[] $keys Menu item IDs.
	 */
	public function warm( array $keys ): void {
		parent::warm( $keys );
		$ids = self::row_ids( $keys );
		if ( count( $ids ) > 1 ) {
			$this->load_linked( $ids );
		}
	}

	/**
	 * Load what links name, with the identities. What the database does not answer is asked again when it is read.
	 *
	 * @param int[] $ids Menu item IDs.
	 */
	private function load_linked( array $ids ): void {
		$this->keep_terms_of( $ids );
		$posts = array();
		$terms = array();
		foreach ( $ids as $id ) {
			$type   = get_post_meta( $id, '_menu_item_type', true );
			$opens  = (int) get_post_meta( $id, '_menu_item_object_id', true );
			$above  = (int) get_post_meta( $id, '_menu_item_menu_item_parent', true );
			$menus  = PostCaches::kept_terms( $id )['nav_menu'] ?? array();
			$terms += array_fill_keys( $menus, true );
			if ( $opens > 0 && 'post_type' === $type ) {
				$posts[ $opens ] = true;
			} elseif ( $opens > 0 && 'taxonomy' === $type ) {
				$terms[ $opens ] = true;
			}
			if ( $above > 0 ) {
				$posts[ $above ] = true;
			}
		}
		// Pages with very long texts are left to be read one by one.
		$posts = array() === $posts ? array() : PostCaches::within( PostCaches::text_bytes( array_keys( $posts ) ), self::WARM_BYTES );
		_prime_post_caches( $posts, false, false );
		_prime_term_caches( array_keys( $terms ), false );
		$this->site->references()->warm( $posts, array_keys( $terms ) );
	}

	/**
	 * The menu a link is in, 0 for none. Of several, the first by name, as WordPress lists them.
	 *
	 * @param int $id Menu item ID.
	 */
	private function menu_of( int $id ): int {
		$menus = $this->terms_of( $id )['nav_menu'] ?? array();
		if ( count( $menus ) > 1 ) {
			$menus = Answered::by(
				static function () use ( $id ): array {
					$named = wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'ids' ) );
					return is_array( $named ) ? $named : array();
				}
			);
		}
		return (int) ( $menus[0] ?? 0 );
	}

	/**
	 * Whether a link opens a page, a category or an address, as WordPress names it.
	 *
	 * @param int $id Menu item ID.
	 */
	private static function type_of( int $id ): string {
		return (string) Answered::by(
			static function () use ( $id ) {
				return get_post_meta( $id, '_menu_item_type', true );
			}
		);
	}

	/**
	 * UUID of a post a link names. Null is what the database said, never what it did not answer.
	 *
	 * @param int                         $id      Post ID.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @param string                      $field   Payload field.
	 */
	private function post_ref( int $id, array $pending, string $field ): ?string {
		return Answered::by(
			function () use ( $id, $pending, $field ): ?string {
				return $this->site->post_ref( $id, $pending, $field );
			}
		);
	}

	/**
	 * The same for a term or menu.
	 *
	 * @param int                         $id      Term ID.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @param string                      $field   Payload field.
	 */
	private function term_ref( int $id, array $pending, string $field ): ?string {
		return Answered::by(
			function () use ( $id, $pending, $field ): ?string {
				return $this->site->term_ref( $id, $pending, $field );
			}
		);
	}

	/**
	 * The same for the category or other term a link opens.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy the link names.
	 */
	private function linked_term_ref( int $id, string $taxonomy ): ?string {
		return Answered::by(
			function () use ( $id, $taxonomy ): ?string {
				return $this->site->references()->linked_term_uuid( $id, $taxonomy );
			}
		);
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Menu item.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$menu = $this->menu_of( $post->ID );
		$type = self::type_of( $post->ID );

		$object_id  = (int) get_post_meta( $post->ID, '_menu_item_object_id', true );
		$object_ref = null;
		if ( 'post_type' === $type ) {
			$object_ref = $this->post_ref( $object_id, $pending, 'object_ref' );
		} elseif ( 'taxonomy' === $type ) {
			$taxonomy = (string) get_post_meta( $post->ID, '_menu_item_object', true );
			// Up to 2.3 the value of a product attribute was not named, and records of then are compared in that form.
			$object_ref = $object_id > 0 && ! OlderForm::is_on() ? $this->linked_term_ref( $object_id, $taxonomy ) : $this->term_ref( $object_id, $pending, 'object_ref' );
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
			'menu'        => $this->term_ref( $menu, $pending, 'menu' ),
			'parent'      => $this->post_ref( (int) get_post_meta( $post->ID, '_menu_item_menu_item_parent', true ), $pending, 'parent' ),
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
		// What the link opens here now, when it is to open the same kind of thing.
		$stored = null !== $existing && get_post_meta( $existing->ID, '_menu_item_type', true ) === $type && get_post_meta( $existing->ID, '_menu_item_object', true ) === ( $payload['object'] ?? '' ) ? (int) get_post_meta( $existing->ID, '_menu_item_object_id', true ) : 0;
		switch ( $type ) {
			case 'post_type':
				$object_id = $this->site->import_post_over( $stored, $payload['object_ref'] ?? null, 'object_ref', $unresolved );
				break;
			case 'taxonomy':
				$object_id = $this->site->import_linked_term_over( $stored, $payload['object_ref'] ?? null, (string) ( $payload['object'] ?? '' ), 'object_ref', $unresolved );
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
	 * A link is only written where what it opens and the link above it are.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 */
	public function target_problem( array $payload ): string {
		return array() === $this->lacks( $payload ) ? '' : SettingTargets::MISSING;
	}

	/**
	 * Of what a link opens and the link above it, what is not here.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacks( array $payload ): array {
		$lacks = array();
		foreach ( self::named( $payload ) as $uuid => $taxonomy ) {
			if ( null === $this->local( (string) $uuid, $taxonomy ) ) {
				$lacks[] = (string) $uuid;
			}
		}
		return $lacks;
	}

	/**
	 * Names of what a link here opens and of the link above it, by UUID.
	 *
	 * @param string $local_key Item ID.
	 * @return array<string, string>
	 */
	public function targets( string $local_key ): array {
		$post  = $this->load( $local_key );
		$names = array();
		foreach ( null === $post ? array() : self::named( $this->payload( $post ) ) as $uuid => $taxonomy ) {
			$id = $this->local( (string) $uuid, $taxonomy );
			if ( null === $id ) {
				$names[ $uuid ] = '';
			} elseif ( null === $taxonomy ) {
				$names[ $uuid ] = (string) get_post_field( 'post_title', $id, 'raw' );
			} else {
				$term           = $this->site->references()->linked_term( $id, $taxonomy );
				$names[ $uuid ] = null === $term ? (string) get_term_field( 'name', $id, '', 'raw' ) : $term->name;
			}
		}
		return $names;
	}

	/**
	 * Whether a link here opens something that cannot be read, such as a page in the trash.
	 *
	 * @param string $local_key Item ID.
	 */
	public function points_nowhere( string $local_key ): bool {
		$post = $this->points( $local_key ) ? $this->load( $local_key ) : null;
		return null !== $post && null === ( $this->payload( $post )['object_ref'] ?? null );
	}

	/**
	 * The kind and address name of what a link here opens, when StageBridge does not carry that kind and it is there.
	 *
	 * @param string $local_key Item ID.
	 */
	public function opens_uncarried( string $local_key ): string {
		if ( ! $this->points_nowhere( $local_key ) ) {
			return '';
		}
		$id = (int) get_post_meta( (int) $local_key, '_menu_item_object_id', true );
		if ( 'taxonomy' === get_post_meta( (int) $local_key, '_menu_item_type', true ) ) {
			$term = get_term( $id );
			return $term instanceof \WP_Term && '' !== $term->slug ? 'term ' . $term->taxonomy . ' ' . $term->slug : '';
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || '' === $post->post_name || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || $this->site->policy()->is_portable_post_type( $post->post_type ) ) {
			return '';
		}
		return 'post ' . $post->post_type . ' ' . $post->post_name;
	}

	/**
	 * Whether what a link here opens is there, though its payload cannot name it.
	 *
	 * @param string $local_key Item ID.
	 */
	public function target_is_there( string $local_key ): bool {
		$id = (int) $local_key;
		return $this->points_nowhere( $local_key ) && Answered::by(
			function () use ( $id ): bool {
				return $this->opens_something( $id );
			}
		) && ( 'taxonomy' === self::type_of( $id ) || ! in_array( get_post_status( (int) get_post_meta( $id, '_menu_item_object_id', true ) ), array( 'trash', 'auto-draft' ), true ) );
	}

	/**
	 * Whether a link here opens a page or a category.
	 *
	 * @param string $local_key Item ID.
	 */
	public function points( string $local_key ): bool {
		return null !== $this->load( $local_key ) && in_array( self::type_of( (int) $local_key ), array( 'post_type', 'taxonomy' ), true ) && (int) get_post_meta( (int) $local_key, '_menu_item_object_id', true ) > 0;
	}

	/**
	 * Menu links may name the same page.
	 *
	 * @param string $local_key Item ID.
	 */
	public function counterpart( string $local_key ): string {
		unset( $local_key );
		return '';
	}

	/**
	 * A menu link needs no setting.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function relies_on( array $payload ): array {
		unset( $payload );
		return array();
	}

	/**
	 * Menu links may name the same page.
	 *
	 * @param array<string, mixed>      $payload     Payload.
	 * @param array<string, mixed>|null $counterpart Payload of its counterpart.
	 */
	public function names_same( array $payload, ?array $counterpart ): bool {
		unset( $payload, $counterpart );
		return false;
	}

	/**
	 * A page a menu links to can go to the trash: WordPress then leaves the link out of the menu.
	 *
	 * @return array<string, list<string>>
	 */
	public function named_pages(): array {
		return array();
	}

	/**
	 * What a payload names beside its menu, which NeedsParent covers: UUIDs, and the taxonomy of each term.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return array<string, string|null> Null for a post.
	 */
	private static function named( array $payload ): array {
		$named = array();
		$type  = $payload['item_type'] ?? '';
		if ( in_array( $type, array( 'post_type', 'taxonomy' ), true ) && is_string( $payload['object_ref'] ?? null ) && '' !== $payload['object_ref'] ) {
			$named[ $payload['object_ref'] ] = 'taxonomy' === $type ? (string) ( $payload['object'] ?? '' ) : null;
		}
		if ( is_string( $payload['parent'] ?? null ) && '' !== $payload['parent'] ) {
			$named[ $payload['parent'] ] = null;
		}
		return $named;
	}

	/**
	 * Local ID of something a link names, null when it is not here.
	 *
	 * @param string      $uuid     UUID.
	 * @param string|null $taxonomy Taxonomy of a term, null for a post.
	 */
	private function local( string $uuid, ?string $taxonomy ): ?int {
		return Answered::by(
			function () use ( $uuid, $taxonomy ): ?int {
				return null !== $taxonomy ? $this->site->references()->local_linked_term( $uuid, $taxonomy ) : $this->site->references()->local_post( $uuid );
			}
		);
	}

	/**
	 * A link that cannot be written whole is left alone whole (target_problem()), so no field of it is kept.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacking_links( array $payload ): array {
		unset( $payload );
		return array();
	}

	/**
	 * The same (lacking_links()).
	 *
	 * @param string $local_key Item ID.
	 * @return list<string>
	 */
	public function lost_links( string $local_key ): array {
		unset( $local_key );
		return array();
	}

	/**
	 * The same (lacking_links()).
	 *
	 * @param string               $local_key Item ID.
	 * @param array<string, mixed> $payload   Payload to write.
	 * @param string[]             $absent    UUIDs that are not here and do not come.
	 * @param string[]             $lost      Fields the source lost without a person clearing them.
	 * @return array<string, mixed>
	 */
	public function keep_links( string $local_key, array $payload, array $absent, array $lost ): array {
		unset( $local_key, $absent, $lost );
		return $payload;
	}

	/**
	 * What a link here opens when its payload cannot name it, such as a page of a kind StageBridge does not carry.
	 *
	 * @param string $local_key Item ID.
	 * @return array<string, int>
	 */
	public function unread_links( string $local_key ): array {
		return $this->points_nowhere( $local_key ) && $this->opens_something( (int) $local_key ) ? array( 'object_ref' => (int) get_post_meta( (int) $local_key, '_menu_item_object_id', true ) ) : array();
	}

	/**
	 * Undo: let a link open that again, when it opens nothing now and that is still there and still unnamed.
	 *
	 * @param string             $local_key Item ID.
	 * @param array<string, int> $links     What unread_links() returned.
	 */
	public function restore_unread_links( string $local_key, array $links ): void {
		$id     = (int) $local_key;
		$target = (int) ( $links['object_ref'] ?? 0 );
		if ( $target < 1 || null === $this->load( $local_key ) || (int) get_post_meta( $id, '_menu_item_object_id', true ) > 0 ) {
			return;
		}
		update_post_meta( $id, '_menu_item_object_id', (string) $target );
		// The copy may be of an earlier version, which could not name what this one can (OlderForm).
		$unnamed = $this->points_nowhere( $local_key ) || OlderForm::run(
			function () use ( $local_key ): bool {
				return $this->points_nowhere( $local_key );
			}
		);
		if ( ! $unnamed || ! $this->opens_something( $id ) ) {
			// Gone, another kind of thing by now, or one the copy would have named: the link stays without it.
			update_post_meta( $id, '_menu_item_object_id', '0' );
		}
	}

	/**
	 * Whether a link Undo put back opens something that is not on this site any more.
	 *
	 * @param string $local_key Item ID.
	 */
	public function missing_after_undo( string $local_key ): ?string {
		$type = (string) get_post_meta( (int) $local_key, '_menu_item_type', true );
		if ( null === $this->load( $local_key ) || ! in_array( $type, array( 'post_type', 'taxonomy' ), true ) || $this->opens_something( (int) $local_key ) ) {
			return null;
		}
		if ( ! $this->points_nowhere( $local_key ) && (int) get_post_meta( (int) $local_key, '_menu_item_object_id', true ) > 0 ) {
			// A page a plugin made a post since: the link names the old kind and works.
			return null;
		}
		return __( 'The menu link is back, but StageBridge could not find what it opened. Choose a new page for it under Menus, or remove it.', 'stagebridge' );
	}

	/**
	 * Whether what a link to a page or category opens is on this site, of the kind the link names.
	 *
	 * @param int $id Item ID.
	 */
	private function opens_something( int $id ): bool {
		$target = (int) get_post_meta( $id, '_menu_item_object_id', true );
		$object = (string) get_post_meta( $id, '_menu_item_object', true );
		if ( $target < 1 ) {
			return false;
		}
		if ( 'taxonomy' === get_post_meta( $id, '_menu_item_type', true ) ) {
			// Read from the table: the plugin that has this kind may still be off while the Undo runs.
			global $wpdb;
			return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $target, $object ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One row, only while a removed link is kept or put back.
		}
		return get_post_type( $target ) === $object;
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
	 * Links below it that are removed too went first (Planner::order()). One that is still there was added on this
	 * site, or was left out: it would lose its place, so the link above it stays and the result says why, as
	 * for menus and categories.
	 *
	 * @param \WP_Post $post Menu item.
	 * @throws MenuLinksLeft     When links of the same menu are still below it.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	protected function deactivate( \WP_Post $post ): void {
		$below = self::links_below( $post->ID );
		if ( array() !== $below ) {
			throw MenuLinksLeft::below( $below ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where it is shown.
		}
		if ( ! wp_delete_post( $post->ID, true ) ) {
			throw new \RuntimeException( 'WordPress did not delete the menu item.' );
		}
	}

	/**
	 * Published links right below a link, in a menu both are in.
	 *
	 * @param int $id Menu item ID.
	 * @return list<int>
	 * @throws DiscoveryUnreadable When the database refuses the read.
	 */
	private static function links_below( int $id ): array {
		global $wpdb;
		$found = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read right before the delete, never cached.
			$wpdb->prepare(
				'SELECT DISTINCT p.ID FROM %i m INNER JOIN %i p ON p.ID = m.post_id INNER JOIN %i r ON r.object_id = p.ID INNER JOIN %i a ON a.object_id = %d AND a.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = %s AND p.post_status = %s AND t.taxonomy = %s ORDER BY p.menu_order, p.ID',
				$wpdb->postmeta,
				$wpdb->posts,
				$wpdb->term_relationships,
				$wpdb->term_relationships,
				$id,
				$wpdb->term_taxonomy,
				'_menu_item_menu_item_parent',
				(string) $id,
				'nav_menu_item',
				'publish',
				'nav_menu'
			)
		);
		self::check_read( $wpdb );
		return array_values( array_diff( array_map( 'intval', $found ), array( $id ) ) );
	}

	/**
	 * Put the links of the same menu that were under a link back under it, once an Undo made it again.
	 *
	 * @param string $old_key ID the link had.
	 * @param string $new_key Its ID now.
	 */
	public function follow_new_key( string $old_key, string $new_key ): void {
		$old = (int) $old_key;
		$new = (int) $new_key;
		if ( $old < 1 || $new < 1 || $old === $new || null !== get_post( $old ) ) {
			return;
		}
		$below = get_posts(
			array(
				'post_type'   => 'nav_menu_item',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'tax_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One menu, only after a link was made again.
					array(
						'taxonomy' => 'nav_menu',
						'field'    => 'term_id',
						'terms'    => wp_get_object_terms( $new, 'nav_menu', array( 'fields' => 'ids' ) ),
					),
				),
				'meta_key'    => '_menu_item_menu_item_parent', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Same.
				'meta_value'  => (string) $old, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Same.
			)
		);
		foreach ( $below as $id ) {
			update_post_meta( (int) $id, '_menu_item_menu_item_parent', (string) $new );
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

	/**
	 * It writes only WordPress's own fields of a menu link, which are never among the unknown ones (written_fields()).
	 *
	 * @param int $id Post ID.
	 * @return string[]
	 */
	protected function own_fields( int $id ): array {
		return array();
	}

	/**
	 * Links that hold a field of another plugin, such as an icon or who may see them.
	 *
	 * @param string[] $local_keys Menu item IDs.
	 * @return list<string>
	 */
	public function with_uncopied_fields( array $local_keys ): array {
		return \StageBridge\WordPress\UnknownFields::holders( array_map( 'intval', $local_keys ), $this->written_fields() );
	}

	/**
	 * Every field WordPress itself keeps on a menu link, and no other one that begins the same way. The last is its mark on a
	 * link that is in no menu, which it removes by itself.
	 *
	 * @return string[]
	 */
	protected function written_fields(): array {
		return array_merge( array_values( self::SCALAR_META ), array( '_menu_item_menu_item_parent', '_menu_item_object_id', '_menu_item_classes', '_menu_item_orphaned' ) );
	}
}
