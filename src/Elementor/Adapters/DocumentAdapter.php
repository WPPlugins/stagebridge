<?php
/**
 * Elementor designs of posts and pages.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor\Adapters;

use StageBridge\Elementor\CssCache;
use StageBridge\Elementor\Documents;
use StageBridge\Elementor\Elementor;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Contracts\WeighsDiscoveryKeys;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\References;
use StageBridge\WordPress\RewritesPending;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * The Elementor design of every post, page or custom post the post adapter
 * synchronizes and that is built with Elementor.
 *
 * The post itself (title, content, status and the rest) stays a post
 * resource. Its Elementor design is a second, structurally understood
 * resource, so a design can be held back (for example by the version
 * requirement) while the post still moves, and the two merge separately.
 *
 * The UUID derives from the post's UUID, so both sites agree on it without
 * coordination. Local key: the post ID. Payload fields: post (the post's
 * UUID), data, page_settings, template_type and version (see Documents).
 *
 * A design is present while the post is active and its edit mode is the
 * builder. Removing it switches the post back to the WordPress editor the
 * way Elementor does, keeping Elementor's data on the post, so a page that
 * is trashed and restored afterwards still has its design.
 */
final class DocumentAdapter implements \StageBridge\Kernel\Contracts\KnowsUnregistered, \StageBridge\Kernel\Contracts\KeyedByRowId, PluginAdapter, RewritesPending, PagesDiscovery, WeighsDiscoveryKeys, \StageBridge\Kernel\Contracts\KeepsPostsPerSite, \StageBridge\Kernel\Contracts\ReadsCreateTarget, \StageBridge\Kernel\Contracts\KeepsUnused {

	use \StageBridge\WordPress\KeepsManagedPosts;


	public const TYPE = 'elementor_document';

	/**
	 * Kind of waiting references, kept apart from the post's own.
	 */
	public const PENDING_KIND = 'elementor';

	/**
	 * Post meta holding waiting references of the design.
	 */
	public const PENDING_META = '_stagebridge_pending_elementor';

	/**
	 * Last operation that wrote the design.
	 */
	public const APPLIED_META = '_stagebridge_elementor_op';

	/**
	 * Namespace of design UUIDs, derived from post UUIDs.
	 */
	private const UUID_NAMESPACE = '3b8f2d41-7c6e-4a59-8e1d-5f0a9b3c2e71';

	/**
	 * Designs read from the table at a time. A page the planner reads is
	 * already small in bytes (Planner::PAGE_BYTES), this only bounds the count.
	 */
	private const READ_CHUNK = 25;

	/**
	 * Posts the chunk being read primed besides its own, to drop afterwards.
	 *
	 * @var int[]
	 */
	private $referenced = array();

	/**
	 * The site.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * Elementor fields.
	 *
	 * @var Documents
	 */
	private $documents;

	/**
	 * Generated CSS.
	 *
	 * @var CssCache
	 */
	private $css;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site      The site.
	 * @param Documents $documents Elementor fields.
	 * @param CssCache  $css       Generated CSS of this site.
	 */
	public function __construct( LocalSite $site, Documents $documents, CssCache $css ) {
		$this->site      = $site;
		$this->documents = $documents;
		$this->css       = $css;
		$site->pending()->register_post_meta_kind( self::PENDING_KIND, self::PENDING_META );
		$site->pending()->register( self::PENDING_KIND, $this );
	}

	/**
	 * UUID of the design of a post, the same on every site.
	 *
	 * @param string $post_uuid UUID of the post.
	 */
	public static function uuid( string $post_uuid ): string {
		return Uuid::derive( self::UUID_NAMESPACE, $post_uuid );
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * The local key is the ID of the post this belongs to.
	 */
	public function id_space(): string {
		return \StageBridge\Kernel\IdSpaces::POSTS;
	}

	/**
	 * It belongs to a post, which is a resource of another type.
	 */
	public function owns_rows(): bool {
		return false;
	}

	/**
	 * Fields merge independently: a page settings change and a content change on the other site both survive.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Every design, mapped to the UUID derived from its post.
	 *
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->discover_keys( $this->discovery_keys() );
	}

	/**
	 * Designs page their discovery: a few at a time, each a few megabytes at most.
	 * The filter lets a host go back to reading every design in one request.
	 */
	public function pages_discovery(): bool {
		/**
		 * Whether the check reads Elementor designs a page at a time (true) or all in one request.
		 *
		 * @param bool   $paged Paged by default.
		 * @param string $type  Resource type.
		 */
		return (bool) apply_filters( 'stagebridge_page_discovery', true, self::TYPE );
	}

	/**
	 * Post IDs of the designs discover() yields, ascending. Reads no meta
	 * values. A design's identity is derived from its post's, so it is mapped
	 * here, before any page compares one site's designs with the other's.
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		global $wpdb;

		// Elementor copies its meta to every revision. Only posts of the types and statuses
		// is_post() can accept are read; the rest are never loaded.
		$types    = $this->site->policy()->post_types();
		$statuses = $this->site->policy()->post_statuses();
		if ( array() === $types || array() === $statuses ) {
			return array();
		}
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Discovery reads current state; only placeholders are generated.
			$wpdb->prepare(
				'SELECT m.post_id FROM %i AS m INNER JOIN %i AS p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND p.post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY m.post_id',
				array_merge( array( $wpdb->postmeta, $wpdb->posts, Elementor::META_EDIT_MODE, Elementor::BUILDER ), $types, $statuses )
			)
		);

		$keys = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
			$this->site->references()->prime( $chunk, array() );
			$derived = array();
			foreach ( $chunk as $id ) {
				$post_uuid = $this->is_post( $id ) ? $this->site->references()->post_uuid( $id ) : null;
				if ( null !== $post_uuid ) {
					$derived[ (string) $id ] = self::uuid( $post_uuid );
				}
			}
			$this->site->references()->map_derived( self::TYPE, $derived );
			$this->site->references()->forget_primed();
			PostCaches::forget( $chunk );
			array_push( $keys, ...array_keys( $derived ) );
		}
		return array_map( 'strval', $keys );
	}

	/**
	 * What discover() yields for these post IDs, read a few designs at a time
	 * and without loading the rest of each post's meta.
	 *
	 * @param string[] $keys Post IDs from discovery_keys().
	 * @return \Generator<int, DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		foreach ( array_chunk( array_map( 'intval', $keys ), self::READ_CHUNK ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
			$rows = PostCaches::meta_rows( $chunk, Documents::META_KEYS );
			$this->prime_references( $chunk, $rows );
			foreach ( $chunk as $id ) {
				$post_uuid = $this->is_post( $id ) && Documents::rows_built( $rows[ $id ] ) ? $this->site->references()->post_uuid( $id ) : null;
				if ( null === $post_uuid ) {
					continue;
				}
				$this->site->references()->map_discovered( self::uuid( $post_uuid ), self::TYPE, (string) $id );
				$fingerprint = Fingerprint::of( $this->payload( $id, $post_uuid, $rows[ $id ] ) );
				// One design at a time stays in memory.
				unset( $rows[ $id ] );
				yield new DiscoveredResource( (string) $id, $fingerprint );
			}
			$this->site->references()->forget_primed();
			PostCaches::forget( array_merge( $chunk, $this->referenced ) );
			$this->referenced = array();
		}
	}

	/**
	 * Posts and terms the designs of a chunk name, loaded together with the identities
	 * of the chunk's posts, so exporting a design looks nothing up one by one.
	 *
	 * @param int[]                                   $chunk Post IDs.
	 * @param array<int, array<string, list<string>>> $rows  Raw meta values by post.
	 */
	private function prime_references( array $chunk, array $rows ): void {
		$posts = array();
		$terms = array();
		foreach ( $chunk as $id ) {
			if ( ! Documents::rows_built( $rows[ $id ] ) || ! $this->is_post( $id ) ) {
				continue;
			}
			$found = $this->documents->referenced( $rows[ $id ] );
			$posts = array_merge( $posts, $found['post'] );
			$terms = array_merge( $terms, $found['term'] );
		}
		$posts = array_values( array_diff( array_unique( $posts ), $chunk ) );
		$terms = array_values( array_unique( $terms ) );
		if ( array() !== $posts ) {
			_prime_post_caches( $posts, false, false );
		}
		if ( array() !== $terms ) {
			_prime_term_caches( $terms, false );
		}
		$this->referenced = $posts;
		$this->site->references()->prime( array_merge( $chunk, $posts ), $terms, true );
	}

	/**
	 * Which of these post IDs discover() yields, without reading a design.
	 *
	 * @param string[] $keys Post IDs.
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		$found = array();
		foreach ( array_chunk( array_map( 'intval', $keys ), 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
			$rows = PostCaches::meta_rows( $chunk, array( Elementor::META_EDIT_MODE ) );
			foreach ( $chunk as $id ) {
				if ( $this->is_post( $id ) && Documents::rows_built( $rows[ $id ] ) && null !== $this->site->references()->post_uuid( $id, false ) ) {
					$found[] = (string) $id;
				}
			}
			PostCaches::forget( $chunk );
		}
		return $found;
	}

	/**
	 * Bytes of Elementor data each design holds: what reading it loads and decodes.
	 *
	 * @param string[] $keys Post IDs.
	 * @return array<int|string, int>
	 */
	public function discovery_weights( array $keys ): array {
		$weights = array();
		foreach ( PostCaches::weights( array_map( 'intval', $keys ), array( Elementor::META_DATA, Elementor::META_PAGE_SETTINGS ) ) as $id => $bytes ) {
			$weights[ (string) $id ] = $bytes;
		}
		return $weights;
	}

	/**
	 * Current fingerprint, or null when the post has no design.
	 *
	 * @param string $local_key Post ID.
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->load( $local_key );
		return null === $payload ? null : Fingerprint::of( $payload );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		$payload = $this->load( $local_key );
		return null === $payload ? array() : Fingerprint::fields( $payload );
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the post has no design.
	 */
	public function export( string $local_key ): array {
		$payload = $this->load( $local_key );
		if ( null === $payload ) {
			throw new \RuntimeException( sprintf( 'No Elementor design on post %s.', $local_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $payload;
	}

	/**
	 * The design on the post this one belongs to here: a page built with Elementor on this site since the
	 * review would be written over by apply() (D2). Nothing there while the post is not built with Elementor.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		$post_uuid = isset( $payload['post'] ) && is_string( $payload['post'] ) ? $payload['post'] : '';
		$post_id   = Uuid::is_valid( $post_uuid ) ? $this->site->references()->local_post( $post_uuid ) : null;
		if ( null !== $post_id ) {
			// A create has no key yet, so nothing read this page again: a design saved while this request runs is not in its cache.
			PostCaches::read_again( $this, (string) $post_id );
		}
		$found = null === $post_id ? null : $this->fingerprint( (string) $post_id );
		return null === $found ? null : array(
			'key'         => (string) $post_id,
			'fingerprint' => $found,
		);
	}

	/**
	 * Write a design onto its post. Idempotent per operation ID.
	 *
	 * The post must already be here: the post adapter runs first.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Post ID, or null when the design is new here.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the payload does not belong to the UUID or local key.
	 * @throws \RuntimeException When the post is not on this site.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$post_uuid = isset( $payload['post'] ) && is_string( $payload['post'] ) ? $payload['post'] : '';
		if ( ! Uuid::is_valid( $post_uuid ) || self::uuid( $post_uuid ) !== $uuid ) {
			throw new \InvalidArgumentException( 'The Elementor design does not belong to this resource.' );
		}

		$post_id = $this->site->references()->local_post( $post_uuid );
		if ( null === $post_id || ! $this->is_post( $post_id ) ) {
			throw new \RuntimeException( 'The post this Elementor design belongs to is not on this site.' );
		}
		if ( null !== $local_key && (string) $post_id !== $local_key ) {
			throw new \InvalidArgumentException( 'The Elementor design belongs to another post here.' );
		}

		if ( get_post_meta( $post_id, self::APPLIED_META, true ) !== $operation_id ) {
			$this->write( $post_id, (array) $this->site->tokens()->detokenize( $payload ) );
			update_post_meta( $post_id, self::APPLIED_META, $operation_id );
		}

		$this->site->references()->map( $uuid, self::TYPE, (string) $post_id );
		return (string) $post_id;
	}

	/**
	 * Switch the post back to the WordPress editor. Elementor's data stays on the post.
	 *
	 * @param string $local_key    Post ID.
	 * @param string $operation_id Operation ID.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		if ( ! ctype_digit( $local_key ) ) {
			return;
		}
		delete_post_meta( (int) $local_key, Elementor::META_EDIT_MODE );
		$this->site->pending()->set( self::PENDING_KIND, $local_key, array() );
		clean_post_cache( (int) $local_key );
	}

	/**
	 * Write a waiting design again so references that arrived since are filled in.
	 *
	 * @param string $local_key Post ID.
	 */
	public function rewrite_pending( string $local_key ): bool {
		$payload = $this->load( $local_key );
		if ( null === $payload ) {
			return false;
		}
		$this->write( (int) $local_key, (array) $this->site->tokens()->detokenize( $payload ) );
		return true;
	}

	/**
	 * Elementor on this site.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array {
		return Elementor::platform();
	}

	/**
	 * Same major Elementor version on both sites.
	 *
	 * @param array<string, string> $source Source platform.
	 */
	public function requirement( array $source ): ?string {
		return Elementor::requirement( $source );
	}

	/**
	 * Fields and nodes are understood.
	 */
	public function compatibility_tier(): string {
		return self::TIER_STRUCTURAL;
	}

	/**
	 * The template adapter lists Elementor Pro data once.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		return array();
	}

	/**
	 * Elementor widgets of the design whose numeric IDs are copied as stored.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		$payload = $this->load( $local_key );
		return null === $payload ? array() : Documents::warnings( $payload );
	}

	/**
	 * Clear the generated CSS of the posts whose design changed.
	 *
	 * @param string[] $local_keys Post IDs.
	 */
	public function regenerate( array $local_keys ): void {
		$this->css->posts( array_map( 'intval', $local_keys ) );
	}

	/**
	 * The page's design, named after its title.
	 *
	 * @param string $local_key Post ID.
	 */
	public function label( string $local_key ): string {
		$post  = ctype_digit( $local_key ) ? get_post( (int) $local_key ) : null;
		$title = $post instanceof \WP_Post && '' !== $post->post_title ? $post->post_title : $local_key;
		// The page has its own row with the same title: name this one as the page's design.
		/* translators: %s: the page or post title. */
		return sprintf( __( 'Elementor design of %s', 'stagebridge' ), $title );
	}

	/**
	 * Write the Elementor fields and record what still waits.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $payload Payload with this site's URLs.
	 */
	private function write( int $post_id, array $payload ): void {
		$unresolved = new Unresolved();
		$this->documents->write( $post_id, $payload, $unresolved );
		$this->site->pending()->set( self::PENDING_KIND, (string) $post_id, $unresolved->all() );
		clean_post_cache( $post_id );
	}

	/**
	 * Payload of a post's design, or null when it has none.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, mixed>|null
	 */
	private function load( string $local_key ): ?array {
		if ( '' === $local_key || ! ctype_digit( $local_key ) ) {
			return null;
		}
		$post_uuid = $this->post_uuid( (int) $local_key );
		return null === $post_uuid ? null : $this->payload( (int) $local_key, $post_uuid );
	}

	/**
	 * Payload with URL tokens.
	 *
	 * @param int                              $post_id   Post ID.
	 * @param string                           $post_uuid UUID of the post.
	 * @param array<string, list<string>>|null $rows      Raw meta values already read, null to read them through WordPress.
	 * @return array<string, mixed>
	 */
	private function payload( int $post_id, string $post_uuid, ?array $rows = null ): array {
		$payload         = $this->documents->read( $post_id, $rows );
		$payload['post'] = $post_uuid;
		ksort( $payload, SORT_STRING );
		return (array) $this->site->tokens()->tokenize( $payload );
	}

	/**
	 * Fingerprint of a design set aside with "Back to WordPress Editor", or null.
	 *
	 * @param string $local_key Post ID.
	 */
	public function kept_unused( string $local_key ): ?string {
		$id = ctype_digit( $local_key ) ? (int) $local_key : 0;
		if ( 0 === $id || ! $this->is_post( $id ) || Documents::is_built( $id ) || in_array( get_post_meta( $id, Elementor::META_DATA, true ), array( '', '[]', array() ), true ) ) {
			return null;
		}
		$post_uuid = $this->site->references()->post_uuid( $id );
		return null === $post_uuid ? null : Fingerprint::of( $this->payload( $id, $post_uuid ) );
	}

	/**
	 * UUID of a post the post adapter manages and that is built with Elementor, or null.
	 *
	 * @param int $post_id Post ID.
	 */
	private function post_uuid( int $post_id ): ?string {
		if ( ! $this->is_post( $post_id ) || ! Documents::is_built( $post_id ) ) {
			return null;
		}
		return $this->site->references()->post_uuid( $post_id );
	}

	/**
	 * Whether the post adapter manages the post in its current state.
	 *
	 * @param int $post_id Post ID.
	 */
	private function is_post( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof \WP_Post && ! \StageBridge\WordPress\ManagedPosts::covers( $post ) && References::TYPE_POST === $this->site->references()->post_resource_type( $post );
	}

	/**
	 * Posts of a type nothing registers now, as while their plugin is off.
	 *
	 * @param string[] $local_keys Post IDs.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		return \StageBridge\WordPress\UnregisteredTypes::posts( $local_keys );
	}
}
