<?php
/**
 * Posts, pages, custom post types, patterns, navigation and templates.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Kernel\Contracts\ItemGuard;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\MatchesNewResources;
use StageBridge\Kernel\Fingerprint;
use StageBridge\WordPress\CarriesPostFields;
use StageBridge\WordPress\ContentLanguages;
use StageBridge\WordPress\EditorText;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\References;
use StageBridge\WordPress\Unfiltered;
use StageBridge\WordPress\Unresolved;
use StageBridge\WordPress\UsesOnSite;

defined( 'ABSPATH' ) || exit;

/**
 * Every portable post type in an active status, with its owned metadata,
 * featured image and term relationships.
 *
 * Payload fields: post_type, status, title, content, excerpt, slug, parent,
 * menu_order, comment_status, ping_status, password, date, date_gmt,
 * featured_media, terms and meta, and with a multilingual module (ContentLanguages) the
 * post's language and translations when it has them, and the fields a plugin's module adds to posts
 * of its type (CarriesPostFields). References are UUIDs. The author is left
 * out because users are not synchronized; updates keep the destination author.
 *
 * Discovery runs patterns first, then content, then navigation, template
 * parts and templates, each with parents before children, so most references
 * already resolve when they are written.
 */
final class PostAdapter extends PostRecords implements LinksGroupMembers, \StageBridge\Kernel\Contracts\ClosesToVisitors, \StageBridge\Kernel\Contracts\NamesUses, \StageBridge\Kernel\Contracts\NamesBelow, ItemGuard, MatchesNewResources {

	use LinksTranslations;

	/**
	 * Post types that come before (negative) or after (positive) ordinary content.
	 */
	private const RANK = array(
		'wp_block'         => -1,
		'wp_navigation'    => 1,
		'wp_template_part' => 2,
		'wp_template'      => 3,
	);

	/**
	 * Post type of a block menu.
	 */
	private const BLOCK_MENU = 'wp_navigation';

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return References::TYPE_POST;
	}

	/**
	 * What uses these posts and pages on this site (NamesUses).
	 *
	 * @param string[] $local_keys IDs.
	 * @return array<int, list<array{as: string, of: string, keys: list<string>, name: string}>>
	 */
	public function uses_of( array $local_keys ): array {
		return UsesOnSite::of_pages( array_map( 'intval', $local_keys ) );
	}

	/**
	 * Pages, or posts of another kind that has parents, right below these (NamesBelow).
	 *
	 * @param string[] $local_keys IDs.
	 * @return array<int, array<int, string>>
	 */
	public function names_below( array $local_keys ): array {
		return UsesOnSite::below( array_map( 'intval', $local_keys ) );
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Whether the post is a portable type in an active status.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return References::TYPE_POST === $this->site->references()->post_resource_type( $post );
	}

	/**
	 * Whether the post type is portable.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return $this->site->policy()->is_portable_post_type( $post_type );
	}

	/**
	 * Active statuses.
	 *
	 * @return string[]
	 */
	protected function writable_statuses(): array {
		return $this->site->policy()->post_statuses();
	}

	/**
	 * As a private page or post (ClosesToVisitors).
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array<string, mixed>|null
	 */
	public function closed_form( array $payload ): ?array {
		return $this->as_private( $payload, (string) ( $payload['post_type'] ?? '' ) );
	}

	/**
	 * Post IDs in dependency order.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		$types = $this->site->policy()->post_types();
		usort(
			$types,
			static function ( string $a, string $b ): int {
				return array( self::RANK[ $a ] ?? 0, $a ) <=> array( self::RANK[ $b ] ?? 0, $b );
			}
		);
		return $this->ids_parents_first( $types, $this->site->policy()->post_statuses() );
	}

	/**
	 * Address of every published block menu, the only posts matched.
	 *
	 * WordPress itself makes one from the classic menu at the first visit of a block theme, on each site apart and
	 * under the same address, so the copy of the other site's never fits.
	 *
	 * @return array<int|string, string>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	public function new_match_keys(): array {
		global $wpdb;
		if ( ! $this->handles_post_type( self::BLOCK_MENU ) || ! in_array( 'publish', $this->writable_statuses(), true ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_name FROM %i WHERE post_type = %s AND post_status = %s ORDER BY ID', $wpdb->posts, self::BLOCK_MENU, 'publish' ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Planning reads current state, one query.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new DiscoveryUnreadable( $this->get_type(), (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		$keys = array();
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row[1] ) {
				$keys[ (int) $row[0] ] = self::BLOCK_MENU . '|' . $row[1];
			}
		}
		return $keys;
	}

	/**
	 * Its language: block menus of two languages are two menus.
	 *
	 * @param string $local_key Post ID.
	 */
	public function new_match_context( string $local_key ): ?string {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return null;
		}
		$languages = $this->site->languages();
		return null === $languages ? '' : (string) $languages->post_language( $post->ID );
	}

	/**
	 * A block menu without its date.
	 *
	 * @param string $local_key Post ID.
	 */
	public function new_match_state( string $local_key ): ?string {
		$post = $this->load( $local_key );
		if ( null === $post || self::BLOCK_MENU !== $post->post_type ) {
			return null;
		}
		return Fingerprint::of( array_diff_key( $this->export( $local_key ), array_flip( array( 'date', 'date_gmt' ) ) ) );
	}

	/**
	 * Whether a post, term or option on this site waits for a post under a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function waits_for_identity( string $uuid ): bool {
		return $this->site->pending()->waits_for( $uuid );
	}

	/**
	 * Every UUID something on this site waits for.
	 *
	 * @return array<string, true>
	 */
	public function waited_identities(): array {
		return $this->site->pending()->waited();
	}

	/**
	 * Fill in what waits on this site for a post that is here.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $local_key Post ID.
	 */
	public function fill_waiting( string $uuid, string $local_key ): void {
		$this->site->pending()->resolve( $uuid, null, \StageBridge\WordPress\PendingReferences::KIND_POST, $local_key );
	}

	/**
	 * Meta keys read() reads.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	protected function discovery_meta_keys( string $post_type ): array {
		return array_merge( array( '_thumbnail_id' ), EditorText::META_KEYS, $this->site->policy()->post_meta_keys( $post_type ), $this->added_meta_keys( $post_type ) );
	}

	/**
	 * Meta keys read() reads for any discovered type.
	 *
	 * @return string[]
	 */
	protected function discovery_weight_keys(): array {
		$keys = array_merge( array( '_thumbnail_id' ), EditorText::META_KEYS );
		foreach ( $this->site->policy()->post_types() as $post_type ) {
			$keys = array_merge( $keys, $this->site->policy()->post_meta_keys( $post_type ), $this->added_meta_keys( $post_type ) );
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Meta keys of the fields a module adds to posts of a type (CarriesPostFields).
	 *
	 * @param string $post_type Post type.
	 * @return list<string>
	 */
	private function added_meta_keys( string $post_type ): array {
		$fields = $this->site->post_fields( $post_type );
		return null === $fields ? array() : array_merge( array(), ...array_values( $fields->meta_fields() ), ...array( array_values( $fields->reference_fields() ) ) );
	}

	/**
	 * Fields write() saves with the row, in one query.
	 *
	 * @return list<string>
	 */
	protected function row_fields(): array {
		return array( 'post_type', 'status', 'title', 'content', 'excerpt', 'slug', 'parent', 'menu_order', 'comment_status', 'ping_status', 'password', 'date', 'date_gmt' );
	}

	/**
	 * A post's parent and its featured picture are links (HoldsLinks).
	 *
	 * @return array<string, string>
	 */
	protected function link_fields(): array {
		return array(
			'parent'         => '',
			'featured_media' => '_thumbnail_id',
		);
	}

	/**
	 * Also the posts a module's fields name, such as an event's venue (HoldsLinks).
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacking_links( array $payload ): array {
		$lacking = parent::lacking_links( $payload );
		$fields  = OlderForm::is_on() ? null : $this->site->post_fields( (string) ( $payload['post_type'] ?? '' ) );
		foreach ( null === $fields ? array() : array_keys( $fields->reference_fields() ) as $field ) {
			foreach ( is_array( $payload[ $field ] ?? null ) ? $payload[ $field ] : array() as $uuid ) {
				if ( is_string( $uuid ) && null === $this->named_post( $uuid ) ) {
					$lacking[] = $uuid;
				}
			}
		}
		return array_values( array_unique( $lacking ) );
	}

	/**
	 * Also the posts a module's fields name (HoldsLinks).
	 *
	 * @param string               $local_key Post ID.
	 * @param array<string, mixed> $payload   Payload to write.
	 * @param string[]             $absent    UUIDs that are not here and do not come.
	 * @param string[]             $lost      Fields the source lost without a person clearing them.
	 * @return array<string, mixed>
	 */
	public function keep_links( string $local_key, array $payload, array $absent, array $lost ): array {
		$payload = parent::keep_links( $local_key, $payload, $absent, $lost );
		$post    = array() === $absent ? null : $this->post( $local_key );
		$fields  = null === $post || OlderForm::is_on() ? null : $this->site->post_fields( $post->post_type );
		if ( null === $post || null === $fields ) {
			return $payload;
		}
		$here = $this->read_added( $post->ID, $fields, array() );
		foreach ( array_keys( $fields->reference_fields() ) as $field ) {
			$uuids = $payload[ $field ] ?? null;
			// Only when none of the new ones is there, as for categories.
			if ( is_array( $uuids ) && array() !== $uuids && array() === array_diff( $uuids, $absent ) && array() !== $here[ $field ] ) {
				$payload[ $field ] = $here[ $field ];
			}
		}
		return $payload;
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$payload   = array(
			'post_type'      => $post->post_type,
			'status'         => $post->post_status,
			'title'          => $post->post_title,
			'content'        => EditorText::read( $post, $this->site->blocks(), $pending ),
			'excerpt'        => $post->post_excerpt,
			'slug'           => $post->post_name,
			'parent'         => $this->site->post_ref( (int) $post->post_parent, $pending, 'parent' ),
			'menu_order'     => (int) $post->menu_order,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
			'password'       => $post->post_password,
			'date'           => $post->post_date,
			'date_gmt'       => $post->post_date_gmt,
			'featured_media' => $this->site->post_ref( (int) get_post_meta( $post->ID, '_thumbnail_id', true ), $pending, 'featured_media' ),
			'terms'          => $this->read_terms( $post, $pending ),
			'meta'           => $this->read_meta( $post->ID, $this->site->policy()->post_meta_keys( $post->post_type ) ),
		);
		$fields    = OlderForm::is_on() ? null : $this->site->post_fields( $post->post_type );
		$payload   = null === $fields ? $payload : array_merge( $payload, $this->read_added( $post->ID, $fields, $pending ) );
		$languages = $this->site->languages();
		return null === $languages ? $payload : array_merge( $payload, $languages->read_post( $post, $pending ) );
	}

	/**
	 * The fields a module adds to a post.
	 *
	 * @param int                         $id      Post ID.
	 * @param CarriesPostFields           $fields  Fields.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	private function read_added( int $id, CarriesPostFields $fields, array $pending ): array {
		$payload = array();
		foreach ( $fields->meta_fields() as $field => $keys ) {
			$payload[ $field ] = $this->read_meta( $id, $keys );
		}
		foreach ( $fields->reference_fields() as $field => $key ) {
			$uuids = array();
			foreach ( get_post_meta( $id, $key, false ) as $value ) {
				$uuid = is_numeric( $value ) && (int) $value > 0 ? $this->named_uuid( (int) $value ) : null;
				if ( null !== $uuid ) {
					$uuids[] = $uuid;
				}
			}
			// While one of them is not here yet, the whole list waits, in its order (write_added()).
			$payload[ $field ] = $pending[ $field ] ?? array_values( array_unique( $uuids ) );
		}
		return $payload;
	}

	/**
	 * UUID of a post a field names. One in the trash keeps its identity, so the field reads the same as before.
	 *
	 * @param int $id Post ID.
	 */
	private function named_uuid( int $id ): ?string {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		return $this->site->references()->post_uuid( $id ) ?? $this->site->references()->known_post( $post );
	}

	/**
	 * Write the fields a module adds to a post, those the payload has.
	 *
	 * @param int                  $id         Post ID.
	 * @param CarriesPostFields    $fields     Fields.
	 * @param array<string, mixed> $payload    Payload.
	 * @param Unresolved           $unresolved Collects references not here yet.
	 */
	private function write_added( int $id, CarriesPostFields $fields, array $payload, Unresolved $unresolved ): void {
		foreach ( $fields->meta_fields() as $field => $keys ) {
			if ( array_key_exists( $field, $payload ) ) {
				$this->write_meta( $id, $payload[ $field ], $keys );
			}
		}
		foreach ( $fields->reference_fields() as $field => $key ) {
			if ( ! array_key_exists( $field, $payload ) ) {
				continue;
			}
			$uuids = array_values( array_filter( is_array( $payload[ $field ] ) ? $payload[ $field ] : array(), 'is_string' ) );
			$ids   = array();
			foreach ( $uuids as $uuid ) {
				$local = $this->named_post( $uuid );
				if ( null !== $local ) {
					$ids[] = $local;
				}
			}
			if ( count( $ids ) < count( $uuids ) ) {
				foreach ( $uuids as $uuid ) {
					$unresolved->add( $field, $uuid );
				}
			}
			$stored = array_values( array_filter( array_map( 'intval', get_post_meta( $id, $key, false ) ) ) );
			if ( $stored !== $ids ) {
				delete_post_meta( $id, $key );
				foreach ( $ids as $local ) {
					add_post_meta( $id, $key, (string) $local );
				}
			}
		}
	}

	/**
	 * This site's ID of a post a field names, in use or in the trash.
	 *
	 * @param string $uuid UUID.
	 */
	private function named_post( string $uuid ): ?int {
		$id = $this->site->references()->local_post( $uuid );
		if ( null !== $id ) {
			return $id;
		}
		$key = $this->site->references()->key_of( $uuid );
		return null !== $key && get_post( (int) $key ) instanceof \WP_Post ? (int) $key : null;
	}

	/**
	 * Why a post stays as it is on each site, by the module that adds fields to its type.
	 *
	 * @param string $local_key Post ID.
	 */
	public function item_requirement( string $local_key ): ?string {
		$post   = $this->load( $local_key );
		$fields = null === $post ? null : $this->site->post_fields( $post->post_type );
		return null === $post || null === $fields ? null : $fields->requirement( $post );
	}

	/**
	 * Write the post, its featured image, terms and owned meta.
	 *
	 * @param \WP_Post|null        $existing     Post to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the post type is not portable on this site.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		$post_type = (string) ( $payload['post_type'] ?? '' );
		if ( ! $this->site->policy()->is_portable_post_type( $post_type ) ) {
			throw new \InvalidArgumentException( sprintf( 'Post type "%s" is not portable on this site.', $post_type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$languages = $this->site->languages();
		if ( null === $languages ) {
			return $this->write_post( $existing, $payload, $unresolved, $operation_id, $post_type, null );
		}
		$languages->check( $payload, false, null === $existing ? 0 : (int) $existing->ID );
		return (int) $languages->exactly(
			function () use ( $existing, $payload, $unresolved, $operation_id, $post_type, $languages ): int {
				return $this->write_post( $existing, $payload, $unresolved, $operation_id, $post_type, $languages );
			}
		);
	}

	/**
	 * Write a post, its language before its terms and its translation group last.
	 *
	 * @param \WP_Post|null         $existing     Post to replace.
	 * @param array<string, mixed>  $payload      Payload.
	 * @param Unresolved            $unresolved   Collects references not here yet.
	 * @param string                $operation_id Operation ID.
	 * @param string                $post_type    Post type.
	 * @param ContentLanguages|null $languages    Languages, null without a multilingual module.
	 */
	private function write_post( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id, string $post_type, ?ContentLanguages $languages ): int {
		if ( null !== $languages ) {
			// The language first, so a multilingual plugin reads the right one as WordPress saves the post.
			if ( null !== $existing && $languages->write_post_language( $existing->ID, $payload ) ) {
				// A new language: the terms move first too, so Polylang's tag check on update finds them already in it.
				$this->write_terms( $existing->ID, $post_type, $payload['terms'] ?? array(), new Unresolved() );
			}
		}

		$content = EditorText::columns( $payload['content'] ?? '', $this->site->blocks(), $unresolved, $existing );
		$this->note_held_tags( $existing, $unresolved, EditorText::parts( $content ) );
		$id = $this->save_post(
			array(
				'post_type'             => $post_type,
				'post_status'           => (string) ( $payload['status'] ?? 'draft' ),
				'post_title'            => (string) ( $payload['title'] ?? '' ),
				'post_content'          => $content['post_content'],
				'post_content_filtered' => $content['post_content_filtered'],
				'post_excerpt'          => (string) ( $payload['excerpt'] ?? '' ),
				'post_name'             => (string) ( $payload['slug'] ?? '' ),
				'post_parent'           => $this->site->import_post_over( null === $existing ? 0 : (int) $existing->post_parent, $payload['parent'] ?? null, 'parent', $unresolved ),
				'menu_order'            => (int) ( $payload['menu_order'] ?? 0 ),
				'comment_status'        => (string) ( $payload['comment_status'] ?? 'closed' ),
				'ping_status'           => (string) ( $payload['ping_status'] ?? 'closed' ),
				'post_password'         => (string) ( $payload['password'] ?? '' ),
				'post_date'             => (string) ( $payload['date'] ?? '' ),
				'post_date_gmt'         => (string) ( $payload['date_gmt'] ?? '' ),
			),
			$existing,
			$operation_id,
			$content['editor_meta']
		);

		if ( null !== $languages ) {
			// A new post has Polylang's default language now: its own comes before its terms.
			$languages->write_post_language( $id, $payload );
		}

		$thumbnail = $this->site->import_post_over( (int) get_post_meta( $id, '_thumbnail_id', true ), $payload['featured_media'] ?? null, 'featured_media', $unresolved );
		if ( $thumbnail > 0 ) {
			update_post_meta( $id, '_thumbnail_id', $thumbnail );
		} else {
			delete_post_meta( $id, '_thumbnail_id' );
		}

		$this->write_terms( $id, $post_type, $payload['terms'] ?? array(), $unresolved );
		$this->write_meta( $id, $payload['meta'] ?? array(), $this->site->policy()->post_meta_keys( $post_type ) );
		if ( null !== $languages ) {
			$languages->write_post_translations( $id, $payload, $unresolved );
		}
		$fields = OlderForm::is_on() ? null : $this->site->post_fields( $post_type );
		if ( null !== $fields ) {
			// The plugin's own filters would store another value than the one reviewed, such as 1 for "yes".
			Unfiltered::post_meta(
				$this->added_meta_keys( $post_type ),
				$post_type,
				function () use ( $id, $fields, $payload, $unresolved ): void {
					$this->write_added( $id, $fields, $payload, $unresolved );
				}
			);
			$fields->written( $id );
		}

		return $id;
	}

	/**
	 * Post type whose addresses these share.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	protected function address_type( array $payload ): ?string {
		return is_string( $payload['post_type'] ?? null ) ? $payload['post_type'] : null;
	}

	/**
	 * The featured picture is in the payload.
	 *
	 * @return string[]
	 */
	protected function written_fields(): array {
		return array( '_thumbnail_id' );
	}
}
