<?php
/**
 * Translation between local IDs and StageBridge UUIDs.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Database\Answered;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\RemovedInJob;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/**
 * Turns numeric post and term IDs into the UUIDs both sites share, and back.
 *
 * Exports reference other resources by UUID. A referenced resource that has
 * no UUID yet gets one here, the same way the planner gives one to a newly
 * discovered resource, so a reference never depends on discovery order.
 * Only resources an adapter manages get a UUID. A reference to anything else
 * (a revision, a trashed post, an unknown post type) exports as null.
 */
final class References {

	public const TYPE_TERM       = 'term';
	public const TYPE_ATTACHMENT = 'attachment';
	public const TYPE_POST       = 'post';
	public const TYPE_MENU       = 'menu';
	public const TYPE_MENU_ITEM  = 'menu_item';

	/**
	 * Statuses of attachment records that count as present.
	 */
	public const ATTACHMENT_STATUSES = array( 'inherit', 'private' );

	/**
	 * Statuses of menu items that count as present. Drafts are unsaved admin screen leftovers.
	 */
	public const MENU_ITEM_STATUSES = array( 'publish' );

	/**
	 * Identity map of this site.
	 *
	 * @var IdentityMap
	 */
	private $identities;

	/**
	 * Content policy.
	 *
	 * @var ContentPolicy
	 */
	private $policy;

	/**
	 * Post resource types other adapters claim, checked in order.
	 *
	 * @var list<callable(\WP_Post): ?string>
	 */
	private $claims = array();

	/**
	 * Terms other adapters answer for in menu links, by resource type.
	 *
	 * @var array<string, callable(int, string): ?\WP_Term>
	 */
	private $linked_terms = array();

	/**
	 * Resource types the pair recorded when staging was made (record_types()).
	 *
	 * @var list<string>
	 */
	private $recorded = array();

	/** Discovery must not create identity rows.
	 *
	 * @var bool */
	private $read_only = false;

	/** Identities of the last primed page, misses included, used only while read-only.
	 *
	 * @var array<string,string|null> */
	private $primed = array();

	/** Whether a primed identity that exists is also served outside read-only mode (see prime()).
	 *
	 * @var bool */
	private $serve_primed = false;

	/** Lookups that found no identity for a managed resource.
	 *
	 * @var int */
	private $misses = 0;

	/** How many lookups so far found a managed resource without an identity. */
	public function misses(): int {
		return $this->misses;
	}

	/** Drop the primed page once its discovery ends. */
	public function forget_primed(): void {
		$this->primed       = array();
		$this->serve_primed = false;
	}

	/** Set read-only identity lookup and return the previous mode.
	 *
	 * @param bool $read_only Read-only mode.
	 */
	public function read_only( bool $read_only ): bool {
		$previous        = $this->read_only;
		$this->read_only = $read_only;
		return $previous;
	}

	/**
	 * Exclusive post type ownership.
	 *
	 * @var array<string,string>
	 */
	private $post_types = array();

	/**
	 * Reserve a complete post type for one adapter; generic posts cannot own it.
	 *
	 * @param string $post_type WordPress post type.
	 * @param string $type Resource type.
	 * @throws \LogicException When ownership overlaps.
	 */
	public function claim_post_type( string $post_type, string $type ): void {
		if ( isset( $this->post_types[ $post_type ] ) || in_array( $post_type, array( 'attachment', 'nav_menu_item' ), true ) ) {
			throw new \LogicException( 'Post type ownership must be exclusive.' );
		}
		$this->post_types[ $post_type ] = $type;
	}

	/**
	 * Constructor.
	 *
	 * @param IdentityMap   $identities Identity map of this site.
	 * @param ContentPolicy $policy     Content policy.
	 */
	public function __construct( IdentityMap $identities, ContentPolicy $policy ) {
		$this->identities = $identities;
		$this->policy     = $policy;
	}

	/**
	 * Let another adapter claim posts it manages, such as Elementor's template library.
	 *
	 * The claim returns the adapter's resource type for a post it manages in
	 * its current state, or null. References to claimed posts then travel as
	 * UUIDs like any other post reference.
	 *
	 * @param callable(\WP_Post): ?string $claim Claim.
	 */
	public function claim( callable $claim ): void {
		$this->claims[] = $claim;
	}

	/**
	 * Say which resource types the pair matched when staging was made. Terms of another type have no common identity, so
	 * a link to one would read differently on both sites: claim_linked_terms() holds for these types only.
	 *
	 * @param string[] $types Resource types.
	 */
	public function record_types( array $types ): void {
		$this->recorded = array_values( array_map( 'strval', $types ) );
	}

	/**
	 * Let another adapter answer for terms only menu links name, such as the values of a product attribute. Every
	 * other place that names a term (posts, blocks, settings) goes on as before.
	 *
	 * @param callable(int, string): ?\WP_Term $read Term by ID when it is one of the adapter's and of this taxonomy.
	 * @param string                           $type Resource type of the terms.
	 */
	public function claim_linked_terms( callable $read, string $type ): void {
		$this->linked_terms[ $type ] = $read;
	}

	/**
	 * A term a menu link names that another adapter answers for, null when none does.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy the link names.
	 */
	public function linked_term( int $id, string $taxonomy ): ?\WP_Term {
		$found = $this->claimed_term( $id, $taxonomy );
		return null === $found ? null : $found[1];
	}

	/**
	 * UUID of a term a menu link names.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy the link names.
	 */
	public function linked_term_uuid( int $id, string $taxonomy ): ?string {
		$found = $this->claimed_term( $id, $taxonomy );
		return null === $found ? $this->term_uuid( $id ) : $this->uuid( $found[0], (string) $id );
	}

	/**
	 * Local ID of a term a menu link names, or null when it is not here in that taxonomy: WordPress opens a link only
	 * when both fit, and an attribute can have another address name on each site.
	 *
	 * @param string $uuid     Resource UUID.
	 * @param string $taxonomy Taxonomy the link names.
	 */
	public function local_linked_term( string $uuid, string $taxonomy ): ?int {
		$key   = array() !== $this->recorded && Uuid::is_valid( $uuid ) ? $this->identities->local_key_for( $uuid ) : null;
		$found = null === $key ? null : $this->claimed_term( (int) $key, $taxonomy );
		if ( null !== $found && $this->identities->uuid_for( $found[0], (string) $key ) === $uuid ) {
			return (int) $key;
		}
		return $this->local_term( $uuid );
	}

	/**
	 * A term an adapter claimed for menu links, with its resource type.
	 *
	 * @param int    $id       Term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array{0: string, 1: \WP_Term}|null
	 */
	private function claimed_term( int $id, string $taxonomy ): ?array {
		foreach ( $id > 0 ? $this->linked_terms : array() as $type => $read ) {
			$term = in_array( $type, $this->recorded, true ) ? $read( $id, $taxonomy ) : null;
			if ( null !== $term ) {
				return array( $type, $term );
			}
		}
		return null;
	}

	/**
	 * Resource type of a post, or null when no adapter manages it in its current state.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function post_resource_type( \WP_Post $post ): ?string {
		if ( 'attachment' === $post->post_type ) {
			return in_array( $post->post_status, self::ATTACHMENT_STATUSES, true ) ? self::TYPE_ATTACHMENT : null;
		}
		if ( 'nav_menu_item' === $post->post_type ) {
			return in_array( $post->post_status, self::MENU_ITEM_STATUSES, true ) ? self::TYPE_MENU_ITEM : null;
		}
		if ( isset( $this->post_types[ $post->post_type ] ) ) {
			return in_array( $post->post_status, $this->policy->post_statuses(), true ) ? $this->post_types[ $post->post_type ] : null;
		}
		foreach ( $this->claims as $claim ) {
			$type = $claim( $post );
			if ( null !== $type ) {
				return $type;
			}
		}
		if ( $this->policy->is_portable_post_type( $post->post_type ) && in_array( $post->post_status, $this->policy->post_statuses(), true ) ) {
			return self::TYPE_POST;
		}
		return null;
	}

	/**
	 * Resource type of a term, or null when no adapter manages it.
	 *
	 * @param \WP_Term $term Term.
	 */
	public function term_resource_type( \WP_Term $term ): ?string {
		if ( 'nav_menu' === $term->taxonomy ) {
			return self::TYPE_MENU;
		}
		return $this->policy->is_portable_taxonomy( $term->taxonomy ) ? self::TYPE_TERM : null;
	}

	/** Prime existing identities for a discovery page.
	 *
	 * @param int[] $posts Post IDs, already cache primed.
	 * @param int[] $terms Term IDs.
	 * @param bool  $serve Also answer identities that exist from the primed page when not read-only (misses still look up and may create), until forget_primed().
	 */
	public function prime( array $posts, array $terms, bool $serve = false ): void {
		if ( ! $this->identities instanceof \StageBridge\Kernel\Storage\WpdbResourceTable ) {
			return;
		}
		$keys = array();
		foreach ( $posts as $id ) {
			$post = get_post( $id );
			$type = $post instanceof \WP_Post ? $this->post_resource_type( $post ) : null;
			if ( null !== $type ) {
				$keys[ $type ][] = (string) $id;
			}
		}
		foreach ( $terms as $id ) {
			$term = get_term( $id );
			$type = $term instanceof \WP_Term ? $this->term_resource_type( $term ) : null;
			if ( null !== $type ) {
				$keys[ $type ][] = (string) $id;
			}
		}
		$this->primed       = $this->identities->prime_identities( $keys );
		$this->serve_primed = $serve;
	}

	/**
	 * Load the existing identities of posts and terms read next, outside a discovery page,
	 * in one query per type, without creating any and without changing the primed page.
	 *
	 * @param int[] $posts Post IDs, already cache primed.
	 * @param int[] $terms Term IDs, already cache primed.
	 */
	public function warm( array $posts, array $terms ): void {
		if ( ! $this->identities instanceof \StageBridge\Kernel\Contracts\PrimesIdentities ) {
			return;
		}
		$keys = array();
		foreach ( $posts as $id ) {
			$post = get_post( $id );
			$type = $post instanceof \WP_Post ? $this->post_resource_type( $post ) : null;
			if ( null !== $type ) {
				$keys[ $type ][] = (string) $id;
			}
		}
		foreach ( $terms as $id ) {
			$term = get_term( $id );
			$type = $term instanceof \WP_Term ? $this->term_resource_type( $term ) : null;
			if ( null !== $type ) {
				$keys[ $type ][] = (string) $id;
			}
		}
		if ( array() !== $keys ) {
			$this->identities->prime_identities( $keys );
		}
	}

	/**
	 * UUID of a post, attachment or menu item.
	 *
	 * @param int  $id Post ID.
	 * @param bool $create Assign missing identities outside discovery.
	 */
	public function post_uuid( int $id, bool $create = true ): ?string {
		$post = $id > 0 ? Answered::by(
			static function () use ( $id ) {
				return get_post( $id );
			}
		) : null;
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$type = $this->post_resource_type( $post );
		return null === $type ? $this->removed_in_job( $post ) : $this->uuid( $type, (string) $post->ID, $create );
	}

	/**
	 * UUID of a post in the trash that the job now removing others from this site put there (RemovedInJob), else null.
	 *
	 * @param \WP_Post $post Post no adapter manages in its current state.
	 */
	private function removed_in_job( \WP_Post $post ): ?string {
		if ( 'trash' !== $post->post_status || ! RemovedInJob::runs_on( $this->identities ) ) {
			return null;
		}
		// In the trash nothing says any more which adapter managed it, such as the one of Elementor's templates.
		$key   = (string) $post->ID;
		$uuids = \StageBridge\Kernel\IdSpaces::sibling_uuids( $this->identities, self::TYPE_POST, $key );
		$own   = $this->identities->uuid_for( self::TYPE_POST, $key );
		foreach ( null === $own ? $uuids : array_merge( array( $own ), $uuids ) as $uuid ) {
			if ( RemovedInJob::holds( $uuid, $key ) ) {
				return $uuid;
			}
		}
		return null;
	}

	/**
	 * UUID of a term or menu.
	 *
	 * @param int  $id Term ID.
	 * @param bool $create Assign missing identities outside discovery.
	 */
	public function term_uuid( int $id, bool $create = true ): ?string {
		$term = $id > 0 ? Answered::by(
			static function () use ( $id ) {
				return get_term( $id );
			}
		) : null;
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$type = $this->term_resource_type( $term );
		return null === $type ? null : $this->uuid( $type, (string) $term->term_id, $create );
	}

	/**
	 * Local ID of a managed post, attachment or menu item, or null when it is not here. "Not here" is never taken from
	 * a cache alone: a page written with no parent because an older row says its parent is in the trash stays without
	 * one, as nothing brings the parent again.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function local_post( string $uuid ): ?int {
		$key = Uuid::is_valid( $uuid ) ? $this->identities->local_key_for( $uuid ) : null;
		if ( null === $key ) {
			return null;
		}
		if ( ! $this->is_post( $uuid, (int) $key ) ) {
			wp_cache_delete( (string) (int) $key, 'posts' );
			if ( ! $this->is_post( $uuid, (int) $key ) ) {
				return null;
			}
		}
		return (int) $key;
	}

	/**
	 * Whether a post is here and has this UUID, as WordPress remembers it.
	 *
	 * @param string $uuid Resource UUID.
	 * @param int    $id   Post ID.
	 * @phpstan-impure
	 */
	private function is_post( string $uuid, int $id ): bool {
		$post = Answered::by(
			static function () use ( $id ) {
				return get_post( $id );
			}
		);
		$type = $post instanceof \WP_Post ? $this->post_resource_type( $post ) : null;
		return null !== $type && $this->identities->uuid_for( $type, (string) $post->ID ) === $uuid;
	}

	/**
	 * Local ID of a managed term or menu, or null when it is not here. Asked again as for a post (local_post()).
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function local_term( string $uuid ): ?int {
		$key = Uuid::is_valid( $uuid ) ? $this->identities->local_key_for( $uuid ) : null;
		if ( null === $key ) {
			return null;
		}
		if ( ! $this->is_term( $uuid, (int) $key ) ) {
			wp_cache_delete( (string) (int) $key, 'terms' );
			if ( ! $this->is_term( $uuid, (int) $key ) ) {
				return null;
			}
		}
		return (int) $key;
	}

	/**
	 * Whether a term is here and has this UUID, as WordPress remembers it.
	 *
	 * @param string $uuid Resource UUID.
	 * @param int    $id   Term ID.
	 * @phpstan-impure
	 */
	private function is_term( string $uuid, int $id ): bool {
		$term = Answered::by(
			static function () use ( $id ) {
				return get_term( $id );
			}
		);
		$type = $term instanceof \WP_Term ? $this->term_resource_type( $term ) : null;
		return null !== $type && $this->identities->uuid_for( $type, (string) $term->term_id ) === $uuid;
	}

	/** A known local relationship target was deleted or trashed.
	 *
	 * @param string $uuid Identity.
	 * @param bool   $term Whether this is a term relationship.
	 */
	public function deleted_target( string $uuid, bool $term ): bool {
		$key = $this->identities->local_key_for( $uuid );
		if ( null === $key ) {
			return false;
		}
		if ( $term ) {
			return $this->identities->uuid_for( self::TYPE_TERM, $key ) === $uuid && ! get_term( (int) $key ) instanceof \WP_Term;
		}
		$post = get_post( (int) $key );
		// Attachments and every post type an adapter claimed, never a generic post.
		$known = false;
		foreach ( array_unique( array_merge( array( self::TYPE_ATTACHMENT ), array_values( $this->post_types ) ) ) as $type ) {
			if ( $this->identities->uuid_for( $type, $key ) === $uuid ) {
				$known = true;
				break;
			}
		}
		return $known && ( ! $post instanceof \WP_Post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) );
	}

	/**
	 * Existing UUID of a local resource, without creating one.
	 *
	 * The one lookup path for existing identities: it answers a primed page
	 * while discovery is read-only and counts misses like every other lookup.
	 *
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 */
	public function known( string $type, string $local_key ): ?string {
		return $this->uuid( $type, $local_key, false );
	}

	/**
	 * Existing UUID of a post in any state, the trash included, without creating one.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function known_post( \WP_Post $post ): ?string {
		$types = array(
			'attachment'    => self::TYPE_ATTACHMENT,
			'nav_menu_item' => self::TYPE_MENU_ITEM,
		) + $this->post_types;
		return $this->known( $types[ $post->post_type ] ?? self::TYPE_POST, (string) $post->ID );
	}

	/**
	 * UUID of a plugin's record that is in the trash or gone, such as a form: a page that names it still does when
	 * it comes back, and the other site may still have it. Null for one that was never known.
	 *
	 * @param int    $id        Post ID.
	 * @param string $post_type Post type the content says it names, '' when it says none.
	 */
	public function removed_record_uuid( int $id, string $post_type ): ?string {
		if ( ! isset( $this->post_types[ $post_type ] ) ) {
			return null;
		}
		$post = get_post( $id );
		if ( null === $post ) {
			return $this->known( $this->post_types[ $post_type ], (string) $id );
		}
		return 'trash' === $post->post_status && $post_type === $post->post_type ? $this->known_post( $post ) : null; // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Both sides are variables.
	}

	/**
	 * This site's ID of a plugin's record in the trash, null when it is none.
	 *
	 * @param string $uuid      UUID.
	 * @param string $post_type Post type the content says it names, '' when it says none.
	 */
	public function trashed_record( string $uuid, string $post_type ): ?int {
		$key  = isset( $this->post_types[ $post_type ] ) ? $this->key_of( $uuid ) : null;
		$post = null === $key ? null : get_post( (int) $key );
		return $post instanceof \WP_Post && 'trash' === $post->post_status && $post_type === $post->post_type ? $post->ID : null; // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Both sides are variables.
	}

	/**
	 * Local key recorded for a UUID, whatever became of the resource, or null when none is.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function key_of( string $uuid ): ?string {
		return Uuid::is_valid( $uuid ) ? $this->identities->local_key_for( $uuid ) : null;
	}

	/**
	 * Record the local key of a UUID.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 */
	public function map( string $uuid, string $type, string $local_key ): void {
		$this->identities->map( $uuid, $type, $local_key );
	}

	/**
	 * Record the local key of a resource this very operation has just created.
	 *
	 * A resource that did not exist a moment ago cannot be what an older mapping of the same local key
	 * describes. That happens after a full restore: StageBridge's own tables are not part of a restore point,
	 * so they still map ids that the restored WordPress tables hand out again. Such a mapping is stale. It is
	 * retired (its row, baseline and tombstone stay, only its local key is cleared, and nothing on the site is
	 * touched or removed) and the new resource is recorded, so a create is never refused and never left
	 * unrecorded for the next review to offer again.
	 *
	 * Only for a local key the caller proved it created itself, never for an update.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $type      Resource type.
	 * @param string $local_key Local key of the object just created.
	 */
	public function map_created( string $uuid, string $type, string $local_key ): void {
		$existing = $this->identities->uuid_for( $type, $local_key );
		if ( null !== $existing && $existing !== $uuid ) {
			$this->identities->unmap( $existing );
		}
		// Other types that own rows of the same table (a post, an attachment, a menu item, a template, a product; a term, a menu) can hold a stale row too.
		foreach ( \StageBridge\Kernel\IdSpaces::sibling_uuids( $this->identities, $type, $local_key ) as $under ) {
			if ( $under !== $uuid ) {
				$this->identities->unmap( $under );
			}
		}
		$this->identities->map( $uuid, $type, $local_key );
	}

	/**
	 * Record a derived identity during discovery, without ever failing a plan.
	 *
	 * When the local resource already has another identity (a stale mapping,
	 * for example after its owner came back under a new UUID), that identity
	 * is kept and the planner compares the resource under it: one local
	 * resource never gets two identities, and discovery never throws.
	 *
	 * @param string $uuid      Derived UUID.
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 * @return bool Whether the resource now has this UUID.
	 */
	public function map_discovered( string $uuid, string $type, string $local_key ): bool {
		$existing = $this->identities->uuid_for( $type, $local_key );
		if ( $existing === $uuid ) {
			return true;
		}
		if ( null !== $existing ) {
			return false;
		}
		$this->identities->map( $uuid, $type, $local_key );
		return true;
	}

	/**
	 * Map many derived UUIDs at once, as map_discovered() does for one: a
	 * resource that already has an identity keeps it, the others get the
	 * derived one. Existing identities are read a page per query.
	 *
	 * @param string                   $type  Resource type.
	 * @param array<int|string,string> $uuids Derived UUID by local key.
	 */
	public function map_derived( string $type, array $uuids ): void {
		if ( array() === $uuids ) {
			return;
		}
		if ( ! $this->identities instanceof \StageBridge\Kernel\Contracts\PrimesIdentities ) {
			foreach ( $uuids as $key => $uuid ) {
				$this->map_discovered( $uuid, $type, (string) $key );
			}
			return;
		}
		foreach ( array_chunk( array_map( 'strval', array_keys( $uuids ) ), 200 ) as $chunk ) {
			$known = $this->identities->prime_identities( array( $type => $chunk ) );
			foreach ( $chunk as $key ) {
				if ( null === ( $known[ $type . ':' . $key ] ?? null ) ) {
					$this->identities->map( $uuids[ $key ], $type, $key );
				}
			}
		}
	}

	/**
	 * Existing UUID of a local resource, or a new one.
	 *
	 * @param string $type      Resource type.
	 * @param string $local_key Local key.
	 * @param bool   $create Assign missing identities.
	 */
	private function uuid( string $type, string $local_key, bool $create = true ): ?string {
		// Read-only discovery answers a primed page, misses included, without a query per miss.
		$primed = ( $this->read_only || $this->serve_primed ) && array_key_exists( $type . ':' . $local_key, $this->primed ) ? $this->primed[ $type . ':' . $local_key ] : null;
		// A primed miss is answered without a query only in read-only mode: elsewhere the identity may be created.
		$uuid = null !== $primed || ( $this->read_only && array_key_exists( $type . ':' . $local_key, $this->primed ) ) ? $primed : $this->identities->uuid_for( $type, $local_key );
		if ( null === $uuid && $create && ! $this->read_only ) {
			$uuid = Uuid::v4();
			$this->identities->map( $uuid, $type, $local_key );
		}
		if ( null === $uuid ) {
			++$this->misses;
		}
		return $uuid;
	}
}
