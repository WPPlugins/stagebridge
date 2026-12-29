<?php
/**
 * Independent editorial Rank Math post SEO fields; generated storage stays local.
 *
 * @package StageBridge
 */

namespace StageBridge\RankMath;

use StageBridge\Contracts\CreatesScopedAdapter;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\InvalidatesCaches;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\RepairsDerivedData;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\UnsupportedFields;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\RecoveryMaterial;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PairUrls;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\RewritesPending;

defined( 'ABSPATH' ) || exit;

/**
 * Rank Math post SEO of a post, page, portable custom post or WooCommerce product:
 * an overlay of its owner. Reads scoped storage, writes only in a
 * destination-owned Rank Math runtime.
 */
final class PostAdapter implements \StageBridge\Kernel\Contracts\KnowsUnregistered, \StageBridge\Kernel\Contracts\KeyedByRowId, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\WeighsDiscoveryKeys, RestoresSelectedFields, OverlayAdapter, UnsupportedFields, InvalidatesCaches, CreatesScopedAdapter, ReviewLabels, CreationData, RepairsDerivedData, RewritesPending, \StageBridge\Kernel\Contracts\KeepsPostsPerSite {

	use \StageBridge\WordPress\KeepsManagedPosts;

	public const TYPE         = 'rankmath_post_seo';
	public const PENDING_META = '_stagebridge_pending_rankmath_post';
	/**
	 * Receipt of an explicit reset (undo of a deployment that created the SEO
	 * overlay). Only then is an overlay absent while its owner exists; any later
	 * write of a Rank Math field ends it.
	 */
	public const REMOVED_META = '_stagebridge_rankmath_removed';
	/** Social image cache Rank Math builds lazily from the post (includes/opengraph/class-image.php). */
	public const IMAGE_CACHE     = 'rank_math_og_content_image';
	private const UUID_NAMESPACE = '66eea6da-15ca-47ab-91a5-af0493300319';
	/** Owner resource types. */
	private const OWNER_TYPES = array( 'post', 'woocommerce_product' );
	/** Fields whose stored value is a single URL (PairUrls). */
	private const URL_FIELDS = array( 'canonical' );
	/** Fields that hold a URL and attachment ID pair. */
	private const IMAGE_FIELDS = array( 'facebook_image', 'twitter_image' );
	/** Depth of StageBridge's own writes of Rank Math fields in this request.
	 *
	 * @var int
	 */
	private static $writing = 0;
	/** Post types Rank Math shows its editor for on this site, by post type, for this request.
	 *
	 * @var array<string,bool>
	 */
	private $handled = array();
	/** Public, viewable post types after rank_math/excluded_post_types, for this request.
	 *
	 * @var array<string,true>|null
	 */
	private $accessible = null;
	/** Site services.
	 *
	 * @var LocalSite
	 */
	private $site;
	/** Actual destination runtime.
	 *
	 * @var bool
	 */
	private $running_site;

	/**
	 * Register a cheap shell, including inactive destinations.
	 *
	 * Waiting references are completed by this adapter only in a request that
	 * owns the site and has Rank Math active; a staging scope registers its
	 * runtime wrapper instead (register_pending_handler()).
	 *
	 * @param LocalSite $site Site.
	 * @param bool      $running_site Runtime ownership.
	 */
	public function __construct( LocalSite $site, bool $running_site ) {
		$this->site         = $site;
		$this->running_site = $running_site;
		if ( $running_site && Manifest::active() ) {
			$this->register_pending_handler( $this );
		}
	}
	/**
	 * Complete waiting Rank Math fields through a handler when a term or attachment arrives.
	 *
	 * @param RewritesPending      $handler This adapter or its staging runtime wrapper.
	 * @param callable():bool|null $active  Whether Rank Math is active on that site, asked only when a resource arrives.
	 */
	public function register_pending_handler( RewritesPending $handler, ?callable $active = null ): void {
		$this->site->pending()->register_post_meta_kind( self::TYPE, self::PENDING_META, $active ?? array( Manifest::class, 'active' ) );
		$this->site->pending()->register( self::TYPE, $handler );
	}
	/**
	 * Reads in the staging scope, writes through the shared adapter runtime.
	 *
	 * @param StagingScope         $scope Read scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime bound to this type.
	 */
	public function for_scope( StagingScope $scope, AdapterRuntimeClient $runtime ): ResourceAdapter {
		return new ScopedPostAdapter( $this, $scope, $runtime );
	}
	/**
	 * Drop this owner's cached metadata, filled by another request.
	 *
	 * @param string $local_key Owner key.
	 */
	public function invalidate( string $local_key ): void {
		if ( ctype_digit( $local_key ) ) {
			clean_post_cache( (int) $local_key );
		}
	}
	/**
	 * Stable identity derived only from the owner's StageBridge identity.
	 *
	 * @param string $post_uuid Owner UUID.
	 */
	public static function uuid( string $post_uuid ): string {
		return Uuid::derive( self::UUID_NAMESPACE, $post_uuid );
	}
	/** Resource type. */
	public function get_type(): string {
		return self::TYPE;
	}
	/** The local key is the ID of the post this belongs to. */
	public function id_space(): string {
		return \StageBridge\Kernel\IdSpaces::POSTS;
	}
	/** It belongs to a post, which is a resource of another type. */
	public function owns_rows(): bool {
		return false;
	}
	/** Kind shown on review rows. */
	public function type_label(): string {
		return __( 'Rank Math post SEO', 'stagebridge' );
	}
	/**
	 * Review labels of every SEO field.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array {
		return Manifest::labels();
	}
	/** Heading of the SEO field checkboxes. */
	public function legend(): string {
		return __( 'Rank Math SEO fields to copy', 'stagebridge' );
	}
	/** Independent fields. */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}
	/** Export field holding the owner's UUID. */
	public function owner_field(): string {
		return 'post';
	}
	/**
	 * Owner's existing identity on this site; never assigns one.
	 *
	 * @param string $local_key Key (the owner's post ID).
	 */
	public function owner_uuid( string $local_key ): ?string {
		return ctype_digit( $local_key ) ? $this->site->references()->post_uuid( (int) $local_key, false ) : null;
	}
	/** Selected writes include the owner's cache repair. */
	public function repairs_derived_data(): bool {
		return true;
	}
	/** Inactive storage never supplies deletion evidence. */
	public function source_active(): bool {
		return Manifest::active();
	}
	/**
	 * Site-local compatibility metadata.
	 *
	 * @return array<string,string>
	 */
	public function platform(): array {
		return array(
			'plugin'        => 'rankmath',
			'name'          => 'Rank Math SEO',
			'resource_name' => __( 'Rank Math post SEO', 'stagebridge' ),
			'resource_noun' => __( 'post SEO', 'stagebridge' ),
			'active'        => Manifest::active() ? 'yes' : 'no',
			'version'       => Manifest::version(),
		);
	}
	/**
	 * Rank Math active on both sites, each with a recorded version that passes the
	 * version format check (Daniel: "Any version that passes the format check").
	 * The stored values are then validated one by one (unsupported_fields()).
	 *
	 * @param array<string,string> $source Source platform.
	 * @phpstan-impure Reads this site's options.
	 */
	public function requirement( array $source ): ?string {
		$theirs = Manifest::checked_version( (string) ( $source['version'] ?? '' ) );
		$ours   = Manifest::version();
		$shown  = static function ( string $version ): string {
			return '' !== $version ? $version : __( 'not recorded', 'stagebridge' );
		};
		if ( ! $this->source_active() || 'yes' !== ( $source['active'] ?? '' ) ) {
			return __( 'Rank Math post SEO is not copied: Rank Math SEO must be active on both sites. Complete activation separately and plan again.', 'stagebridge' );
		}
		if ( '' === $theirs || '' === $ours ) {
			/* translators: 1: Rank Math version recorded on the source site, 2: on the destination site. */
			return sprintf( __( 'Rank Math post SEO needs a recorded Rank Math version on both sites, and one site has none StageBridge can read. Recorded Rank Math version on the source: %1$s; on the destination: %2$s. Open the WordPress dashboard on that site once so Rank Math records its version, then plan again.', 'stagebridge' ), $shown( $theirs ), $shown( $ours ) );
		}
		return null;
	}
	/** No loaded coordinator API may write a scoped database. */
	public function runtime_requirement(): ?string {
		if ( ! $this->running_site || ! $this->source_active() || ! defined( 'RANK_MATH_VERSION' ) || ! class_exists( '\RankMath\Rest\Sanitize' ) ) {
			return __( 'Rank Math post SEO requires a destination-owned WordPress request with Rank Math active.', 'stagebridge' );
		}
		return null;
	}
	/** Semantic storage and reference support. */
	public function compatibility_tier(): string {
		return self::TIER_SEMANTIC;
	}
	/**
	 * Scope limits.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		$notes = array( __( 'Rank Math term SEO, schema, pillar content, primary terms of other taxonomies, breadcrumb titles, the lock modified date setting, SEO scores, analysis, link counts, analytics, redirections and Content AI data are not copied; each site keeps its own. Inactive Rank Math storage and its baselines remain untouched.', 'stagebridge' ) );
		if ( Manifest::active() ) {
			$version = '' === Manifest::version() ? __( '(version not recorded)', 'stagebridge' ) : Manifest::version();
			/* translators: 1: Rank Math version on the source site, 2: version the stored formats were first checked against. */
			$notes[] = sprintf( __( 'Rank Math %1$s on the source site. StageBridge checks the format of every stored SEO value (formats first checked against Rank Math %2$s); a value in a format it does not recognise stays as it is on both sites.', 'stagebridge' ), $version, Manifest::TESTED_VERSION );
		}
		if ( Manifest::active() && array_intersect( (array) get_option( 'active_plugins', array() ), array( 'wordpress-seo/wp-seo.php', 'surerank/surerank.php' ) ) ) {
			$notes[] = __( 'Multiple SEO plugins are active. Their output may overlap; each plugin keeps its own SEO data.', 'stagebridge' );
		}
		return $notes;
	}
	/**
	 * Pending references are visible without exposing local IDs.
	 *
	 * @param string $local_key Owner ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return ctype_digit( $local_key ) && array() !== $this->pending_get( (int) $local_key ) ? array( __( 'Rank Math category or social image references are waiting for their matching StageBridge identities.', 'stagebridge' ) ) : array();
	}
	/**
	 * Human readable owner.
	 *
	 * @param string $local_key Owner ID.
	 */
	public function label( string $local_key ): string {
		/* translators: %s: post title. */
		return sprintf( __( 'Rank Math SEO: %s', 'stagebridge' ), get_the_title( (int) $local_key ) );
	}
	/** Dormant claimed metadata blocks creation coverage, even with Rank Math inactive. A failed read counts as data. */
	public function has_creation_data(): bool {
		global $wpdb;
		$keys = Manifest::keys();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded creation-time presence, no plugin runtime.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT EXISTS(SELECT 1 FROM %i WHERE meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') LIMIT 1)', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One placeholder per fixed manifest key.
				array_merge( array( $wpdb->postmeta ), $keys )
			)
		);
		return '' !== $wpdb->last_error || null === $found || '0' !== (string) $found;
	}
	/**
	 * Every owner, including empty overlays, so clearing a field is an ordinary change.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->discover_keys( $this->discovery_keys() );
	}
	/**
	 * Owners page their discovery. The filter lets a host go back to reading
	 * every owner in one request.
	 */
	public function pages_discovery(): bool {
		/** This filter is documented in Yoast/PostAdapter.php. */
		return (bool) apply_filters( 'stagebridge_page_discovery', true, self::TYPE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- StageBridge's own hook.
	}
	/**
	 * IDs of the owners, ascending. Reads no meta. An overlay's identity is
	 * derived from its owner's, so it is mapped here, before any page compares
	 * one site's overlays with the other's.
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		if ( ! $this->source_active() ) {
			return array();
		}
		global $wpdb;
		$statuses = $this->site->policy()->post_statuses();
		$last     = 0;
		$keys     = array();
		do {
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID > %d AND post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts, $last ), $statuses, array( 500 ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholder syntax is assembled; bounded owner discovery during planning.
			_prime_post_caches( $ids, false, false );
			$this->site->references()->prime( $ids, array() );
			$derived = array();
			foreach ( $ids as $id ) {
				$last  = $id;
				$owner = $this->owner( $id ) ? $this->site->references()->post_uuid( $id ) : null;
				if ( null !== $owner ) {
					$derived[ (string) $id ] = self::uuid( $owner );
				}
			}
			// Written only once; later plans only read it. An existing other identity is kept.
			$this->site->references()->map_derived( self::TYPE, $derived );
			$this->site->references()->forget_primed();
			PostCaches::forget( $ids );
			array_push( $keys, ...array_map( 'strval', array_keys( $derived ) ) );
			$count = count( $ids );
		} while ( 500 === $count );
		return $keys;
	}
	/**
	 * What discover() yields for these owner IDs, a page at a time: the meta
	 * of the page is loaded together and dropped again after it.
	 *
	 * @param string[] $keys Owner IDs from discovery_keys().
	 * @return iterable<DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		if ( ! $this->source_active() ) {
			return;
		}
		foreach ( array_chunk( array_map( 'intval', $keys ), 100 ) as $chunk ) {
			PostCaches::load_posts( $chunk, false );
			try {
				foreach ( $chunk as $id ) {
					if ( ! $this->owner( $id ) ) {
						continue;
					}
					$owner = $this->site->references()->post_uuid( $id );
					if ( null === $owner ) {
						continue;
					}
					$this->site->references()->map_discovered( self::uuid( $owner ), self::TYPE, (string) $id );
					$hash = $this->fingerprint( (string) $id );
					if ( null !== $hash ) {
						yield new DiscoveredResource( (string) $id, $hash );
					}
				}
			} finally {
				PostCaches::forget( $chunk );
			}
		}
	}
	/**
	 * Which of these IDs discover() yields, without reading any meta.
	 *
	 * @param string[] $keys Owner IDs.
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		$found = array();
		if ( ! $this->source_active() ) {
			return $found;
		}
		foreach ( array_chunk( array_map( 'intval', $keys ), 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
			foreach ( $chunk as $id ) {
				if ( $this->owner( $id ) && null !== $this->site->references()->post_uuid( $id, false ) ) {
					$found[] = (string) $id;
				}
			}
			PostCaches::forget( $chunk );
		}
		return $found;
	}
	/**
	 * Bytes of meta loading each owner takes: a page loads it whole.
	 *
	 * @param string[] $keys Owner IDs.
	 * @return array<int|string, int>
	 */
	public function discovery_weights( array $keys ): array {
		$weights = array();
		foreach ( PostCaches::weights( array_map( 'intval', $keys ) ) as $id => $bytes ) {
			$weights[ (string) $id ] = $bytes;
		}
		return $weights;
	}
	/**
	 * Supported owner that exists and is not in the trash: a post, page or portable
	 * custom post, or a product claimed by the catalog module, of a post type Rank
	 * Math 1.0.280 shows its SEO editor for (Helper::get_allowed_post_types(): public
	 * and viewable, kept by rank_math/excluded_post_types, and this site's
	 * `pt_<type>_add_meta_box` setting not switched off, web stories off by default,
	 * as rank_math/metabox/add_seo_metabox leaves it). Cached per request.
	 *
	 * @param int $id Owner ID.
	 */
	private function owner( int $id ): bool {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || \StageBridge\WordPress\ManagedPosts::covers( $post ) || ! in_array( $this->site->references()->post_resource_type( $post ), self::OWNER_TYPES, true ) ) {
			return false;
		}
		if ( ! isset( $this->handled[ $post->post_type ] ) ) {
			$this->handled[ $post->post_type ] = isset( $this->accessible()[ $post->post_type ] ) && $this->editor_shown( $post->post_type );
		}
		return $this->handled[ $post->post_type ];
	}
	/**
	 * Public, viewable post types Rank Math keeps after its exclusion filter, once per request.
	 *
	 * @return array<string,true>
	 */
	private function accessible(): array {
		if ( null === $this->accessible ) {
			$types            = array_filter( get_post_types( array( 'public' => true ) ), 'is_post_type_viewable' );
			$types            = apply_filters( 'rank_math/excluded_post_types', $types ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- Rank Math's own list, read only.
			$this->accessible = array_fill_keys( array_map( 'strval', is_array( $types ) ? array_values( $types ) : array() ), true );
		}
		return $this->accessible;
	}
	/**
	 * Whether this site's Rank Math settings show the SEO editor for a post type.
	 *
	 * @param string $type Post type.
	 */
	private function editor_shown( string $type ): bool {
		$titles  = get_option( 'rank-math-options-titles', array() );
		$setting = is_array( $titles ) && array_key_exists( 'pt_' . $type . '_add_meta_box', $titles ) ? $titles[ 'pt_' . $type . '_add_meta_box' ] : null;
		// Rank Math reads 'on' and 'off' as true and false (Helper::normalize_data()).
		$shown = null === $setting ? 'web-story' !== $type : ! in_array( $setting, array( 'off', false, '', '0' ), true );
		return false !== apply_filters( 'rank_math/metabox/add_seo_metabox', $shown ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- Rank Math's own choice, read only.
	}
	/** Whether StageBridge itself is writing Rank Math fields now (PostChanges ignores these writes). */
	public static function writing(): bool {
		return self::$writing > 0;
	}
	/**
	 * Null for a missing or trashed owner, and for an overlay an explicit reset left empty.
	 *
	 * @param string $local_key Owner ID.
	 */
	public function fingerprint( string $local_key ): ?string {
		if ( ! ctype_digit( $local_key ) || ! $this->owner( (int) $local_key ) ) {
			return null;
		}
		$read = $this->read( (int) $local_key );
		if ( 1 === count( $read['payload'] ) && array() === $read['problems'] && metadata_exists( 'post', (int) $local_key, self::REMOVED_META ) ) {
			return null;
		}
		return Fingerprint::of( $read['payload'] );
	}
	/**
	 * Normalized top-level hashes.
	 *
	 * @param string $local_key Owner ID.
	 * @return array<string,string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}
	/**
	 * Read only the manifest; absent and explicit values remain distinct.
	 *
	 * @param string $local_key Owner ID.
	 * @return array<string,mixed>
	 */
	public function export( string $local_key ): array {
		if ( ! ctype_digit( $local_key ) || ! $this->owner( (int) $local_key ) ) {
			return array();
		}
		return $this->read( (int) $local_key )['payload'];
	}
	/**
	 * Portable payload and the fields this site cannot take part in. Translates nothing.
	 *
	 * Problems: 'format' (a stored value Rank Math's formats do not allow), 'secret' (a
	 * value that looks like a key, password, token or licence) and 'identity' (a
	 * category or image without a StageBridge identity). Such fields are left out.
	 * 'markup' (Manifest::hides_markup()) is one no pull or push copies, but the payload holds it.
	 *
	 * @param int $id Existing owner.
	 * @return array{payload:array<string,mixed>,problems:array<string,string>}
	 */
	private function read( int $id ): array {
		$result   = array( 'post' => $this->site->references()->post_uuid( $id ) );
		$problems = array();
		$pending  = $this->pending_get( $id );
		$urls     = $this->site->pair_urls();
		foreach ( Manifest::FIELDS as $field => $keys ) {
			$values = array();
			foreach ( $keys as $key ) {
				// An empty value is never stored by Rank Math: it reads as absent.
				$value = Manifest::stored( $id, $key );
				if ( null !== $value ) {
					if ( Manifest::repeated( $id, $key ) || ! Manifest::valid( $key, $value ) ) {
						$problems[ $field ] = Manifest::secret( $value ) ? 'secret' : 'format';
						continue 2;
					}
					if ( Manifest::hides_markup( $key, $value ) ) {
						$problems[ $field ] = 'markup';
					}
					$values[ $key ] = $value;
				}
			}
			if ( isset( $pending[ $field ] ) && array() === $values ) {
				$result[ $field ] = 'primary_category' === $field ? $pending[ $field ][0] : array( 'attachment' => $pending[ $field ][0] );
			} elseif ( array() !== $values ) {
				if ( 'primary_category' === $field ) {
					$term = get_term( (int) $values[ $keys[0] ] );
					if ( ! $term instanceof \WP_Term ) {
						// A deleted term is no choice at all, as Rank Math reads it: absent, never a field problem.
						continue;
					}
					$ref = 'category' === $term->taxonomy ? $this->site->references()->term_uuid( (int) $term->term_id ) : null;
					if ( null === $ref ) {
						$problems[ $field ] = 'identity';
						continue;
					}
					$result[ $field ] = $ref;
				} elseif ( in_array( $field, self::IMAGE_FIELDS, true ) ) {
					$image_id = (int) ( $values[ $keys[1] ] ?? 0 );
					if ( $image_id > 0 && ! get_post( $image_id ) instanceof \WP_Post ) {
						// A deleted attachment reads as absent; the address Rank Math still shows, if any, stays.
						$image_id = 0;
						if ( ! isset( $values[ $keys[0] ] ) ) {
							continue;
						}
					}
					if ( $image_id > 0 ) {
						$ref = 'attachment' === get_post_type( $image_id ) ? $this->site->references()->post_uuid( $image_id ) : null;
						if ( null === $ref ) {
							$problems[ $field ] = 'identity';
							continue;
						}
						$result[ $field ] = array( 'attachment' => $ref );
					} else {
						$result[ $field ] = array( 'url' => $urls->tokenize( (string) $values[ $keys[0] ] ) );
					}
				} else {
					$value            = reset( $values );
					$result[ $field ] = in_array( $field, self::URL_FIELDS, true ) ? $urls->tokenize( (string) $value ) : $value;
				}
			}
		}
		return array(
			'payload'  => $result,
			'problems' => $problems,
		);
	}
	/**
	 * Fields this site cannot take part in now, each with a note naming the post and field.
	 * Never the value itself.
	 *
	 * @param string $local_key Owner ID.
	 * @return array<string,string>
	 */
	public function unsupported_fields( string $local_key ): array {
		return $this->notes( $local_key, true );
	}
	/**
	 * Fields whose stored value this site cannot read or write at all, each with its note: those of
	 * unsupported_fields() but for hidden markup, which an Undo removes and puts back like any other value.
	 *
	 * @param string $local_key Owner ID.
	 * @return array<string,string>
	 */
	public function unreadable_fields( string $local_key ): array {
		return $this->notes( $local_key, false );
	}
	/**
	 * Notes about the fields of one owner that have a problem (read()).
	 *
	 * @param string $local_key Owner ID.
	 * @param bool   $markup    Whether hidden markup counts.
	 * @return array<string,string>
	 */
	private function notes( string $local_key, bool $markup ): array {
		if ( ! ctype_digit( $local_key ) || ! $this->owner( (int) $local_key ) ) {
			return array();
		}
		$problems = $this->read( (int) $local_key )['problems'];
		if ( ! $markup ) {
			$problems = array_diff( $problems, array( 'markup' ) );
		}
		if ( array() === $problems ) {
			return array();
		}
		// Notes only now: labels are translated just for a field that needs one.
		$labels = Manifest::labels();
		$title  = get_the_title( (int) $local_key );
		$notes  = array();
		foreach ( $problems as $field => $problem ) {
			if ( 'secret' === $problem ) {
				/* translators: 1: post title, 2: SEO field name. */
				$notes[ $field ] = sprintf( __( 'Rank Math SEO of “%1$s”: %2$s looks like a key, password, token or licence on one of the sites, so it is not copied and stays as it is on both sites.', 'stagebridge' ), $title, $labels[ $field ] );
			} elseif ( 'identity' === $problem ) {
				/* translators: 1: post title, 2: SEO field name. */
				$notes[ $field ] = sprintf( __( 'Rank Math SEO of “%1$s”: %2$s points at a category or image StageBridge cannot match between the sites, so it stays as it is on both sites. Choose it again in the editor to sync it.', 'stagebridge' ), $title, $labels[ $field ] );
			} else {
				/* translators: 1: post title, 2: SEO field name. */
				$notes[ $field ] = sprintf( __( 'Rank Math SEO of “%1$s”: %2$s is stored in a format StageBridge does not recognise on one of the sites, so it stays as it is on both sites. Save it again in the editor to sync it.', 'stagebridge' ), $title, $labels[ $field ] );
			}
		}
		return $notes;
	}
	/**
	 * Per-field authorship, including removals, under the identity this overlay has on this site.
	 *
	 * @param string $local_key Owner ID.
	 * @param int    $since Baseline timestamp.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array {
		$identity = $this->site->references()->known( self::TYPE, $local_key );
		$all      = PersonChanges::saving_now() || null === $identity;
		$record   = $all ? array() : PersonChanges::load();
		$fields   = array();
		foreach ( array_keys( Manifest::FIELDS ) as $field ) {
			// The same stored-key state the editor-save recorder records (PostChanges).
			if ( $all || PersonChanges::is_person_change( $record, $identity . ':' . $field, Manifest::stored_state( (int) $local_key, $field ), $since ) ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}
	/**
	 * Complete write (undo, creation): every field, so absent inputs are removed,
	 * except fields this site cannot take part in, which are kept as they are.
	 *
	 * @param string              $uuid Overlay UUID.
	 * @param string|null         $local_key Owner ID.
	 * @param array<string,mixed> $payload Inputs.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$keep = null === $local_key ? array() : $this->unreadable_fields( $local_key );
		return $this->apply_fields( $uuid, $local_key, $payload, array_values( array_diff( array_keys( Manifest::FIELDS ), array_keys( $keep ) ) ), $operation_id );
	}
	/**
	 * The owner this overlay identity belongs to on this site, checked before any write.
	 *
	 * @param string              $uuid Overlay UUID.
	 * @param string|null         $local_key Owner ID, null when creating.
	 * @param array<string,mixed> $payload Inputs.
	 * @throws \RuntimeException When the owner did not arrive by identity.
	 */
	private function target( string $uuid, ?string $local_key, array $payload ): int {
		$owner = $payload['post'] ?? null;
		if ( ! is_string( $owner ) ) {
			$owner = null === $local_key || ! ctype_digit( $local_key ) ? null : $this->site->references()->post_uuid( (int) $local_key );
		}
		$id = is_string( $owner ) && Uuid::is_valid( $owner ) && self::uuid( $owner ) === $uuid ? $this->site->references()->local_post( $owner ) : null;
		if ( null === $id || ! $this->owner( $id ) || ( null !== $local_key && (string) $id !== $local_key ) ) {
			throw new \RuntimeException( esc_html__( 'Rank Math post SEO requires its matching owner and supported editorial fields. Nothing was written.', 'stagebridge' ) );
		}
		return $id;
	}
	/**
	 * Validate all selected fields before the first mutation, then patch current storage.
	 *
	 * @param string              $uuid Overlay UUID.
	 * @param string|null         $local_key Owner ID.
	 * @param array<string,mixed> $payload Inputs.
	 * @param string[]            $fields Approved mask.
	 * @param string              $operation_id Operation.
	 * @throws \RuntimeException If runtime, owner or shape is unsupported.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		$id      = $this->target( $uuid, $local_key, $payload );
		$allowed = array_merge( array( 'post' ), array_keys( Manifest::FIELDS ) );
		if ( array_diff( $fields, $allowed ) || array_diff( array_keys( $payload ), $allowed ) ) {
			$this->invalid();
		}
		// A field this site cannot take part in is never written or removed.
		$unsupported = $this->unreadable_fields( (string) $id );
		foreach ( $fields as $field ) {
			if ( isset( $unsupported[ $field ] ) ) {
				throw new \RuntimeException( esc_html( $unsupported[ $field ] ) );
			}
		}
		$values = FieldSelection::values( $payload, $fields );
		// Waiting fields whose target has arrived meanwhile are finished with this write, from
		// their own portable value (unchanged), so a refused completion never stays stuck.
		$finish = array_values( array_diff( $this->resolvable_pending( $id ), $fields, array_keys( $unsupported ) ) );
		if ( array() !== $finish ) {
			$values += FieldSelection::values( $this->export( (string) $id ), $finish );
		}
		$urls    = $this->site->pair_urls();
		$writes  = array();
		$pending = $this->pending_get( $id );
		foreach ( $fields as $field ) {
			if ( 'post' !== $field ) {
				$writes += $this->field_writes( $field, $values, $pending, $urls );
			}
		}
		// Best effort: a waiting field that cannot be finished here keeps waiting and never aborts the approved write.
		foreach ( $finish as $field ) {
			$attempt = $pending;
			try {
				$writes += $this->field_writes( $field, $values, $attempt, $urls );
				$pending = $attempt;
			} catch ( \RuntimeException $error ) {
				unset( $error );
			}
		}
		++self::$writing;
		try {
			foreach ( $writes as $key => $value ) {
				if ( null === $value ) {
					delete_post_meta( $id, $key );
				} else {
					update_post_meta( $id, $key, wp_slash( $value ) );
				}
			}
		} finally {
			--self::$writing;
		}
		self::end_reset( $id );
		$this->site->references()->map( $uuid, self::TYPE, (string) $id );
		$this->regenerate( array( (string) $id ) );
		$this->pending_set( $id, $pending );
		return (string) $id;
	}
	/**
	 * Stored keys one field writes (null removes a key), validated before any write.
	 *
	 * @param string                     $field   Field.
	 * @param array<string,mixed>        $values  Portable values.
	 * @param array<string,list<string>> $pending Waiting references, updated for this field.
	 * @param PairUrls                   $urls    Pair URL tokens of this site.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the value is not supported here.
	 */
	private function field_writes( string $field, array $values, array &$pending, PairUrls $urls ): array {
		unset( $pending[ $field ] );
		$keys   = Manifest::FIELDS[ $field ];
		$value  = $values[ $field ] ?? null;
		$writes = array_fill_keys( $keys, null );
		if ( ! array_key_exists( $field, $values ) ) {
			return $writes;
		}
		if ( 'primary_category' === $field ) {
			if ( ! is_string( $value ) || ! Uuid::is_valid( $value ) ) {
				$this->invalid();
			}
			$term = $this->site->references()->local_term( $value );
			if ( null !== $term ) {
				$found = get_term( $term );
				if ( ! $found instanceof \WP_Term || 'category' !== $found->taxonomy || $this->site->references()->term_uuid( $term ) !== $value ) {
					$this->invalid();
				}
				$writes[ $keys[0] ] = (string) $term;
			} else {
				$pending[ $field ] = array( $value );
			}
		} elseif ( in_array( $field, self::IMAGE_FIELDS, true ) ) {
			if ( ! is_array( $value ) ) {
				$this->invalid();
			}
			if ( array( 'attachment' ) === array_keys( $value ) && is_string( $value['attachment'] ) && Uuid::is_valid( $value['attachment'] ) ) {
				$image = $this->site->references()->local_post( $value['attachment'] );
				if ( null !== $image && ( 'attachment' !== get_post_type( $image ) || $this->site->references()->post_uuid( $image ) !== $value['attachment'] ) ) {
					$this->invalid();
				}
				if ( null === $image ) {
					$pending[ $field ] = array( $value['attachment'] );
				} else {
					$url = wp_get_attachment_url( $image );
					if ( false === $url ) {
						$this->invalid();
					}
					$writes[ $keys[0] ] = $url;
					$writes[ $keys[1] ] = (string) $image;
				}
			} elseif ( array( 'url' ) === array_keys( $value ) && is_string( $value['url'] ) ) {
				$writes[ $keys[0] ] = (string) $urls->detokenize( $value['url'] );
			} else {
				$this->invalid();
			}
		} elseif ( in_array( $field, array( 'robots', 'advanced_robots' ), true ) ) {
			if ( ! is_array( $value ) ) {
				$this->invalid();
			}
			$writes[ $keys[0] ] = $value;
		} elseif ( is_string( $value ) ) {
			$writes[ $keys[0] ] = in_array( $field, self::URL_FIELDS, true ) ? (string) $urls->detokenize( $value ) : $value;
		} else {
			$this->invalid();
		}
		// Reject values Rank Math would store differently, or not at all, before touching any other field.
		// Titles, descriptions and keywords go by the format alone (Manifest::plain_text()): newer versions clean them
		// differently as they save, but both sites may hold what an older version stored.
		foreach ( $writes as $key => $stored ) {
			if ( null === $stored ) {
				continue;
			}
			if ( Manifest::absent( $key, $stored ) || ! Manifest::valid( $key, $stored ) || Manifest::hides_markup( $key, $stored ) || ( is_string( $stored ) && ! Manifest::plain_text( $key ) && wp_unslash( \RankMath\Rest\Sanitize::get()->sanitize( $key, $stored ) ) !== $stored ) ) {
				$this->invalid();
			}
		}
		return $writes;
	}
	/**
	 * Uniform admission failure, before mutation.
	 *
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private function invalid(): void {
		throw new \RuntimeException( esc_html__( 'Unsupported Rank Math post SEO value. The whole SEO row is left untouched.', 'stagebridge' ) );
	}
	/**
	 * Fresh selected storage verification.
	 *
	 * @param string              $local_key Owner ID.
	 * @param array<string,mixed> $payload Inputs.
	 * @param string[]            $fields Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		if ( null !== $this->runtime_requirement() || ! ctype_digit( $local_key ) ) {
			return false;
		}
		clean_post_cache( (int) $local_key );
		return Fingerprint::of( FieldSelection::values( $payload, $fields ) ) === Fingerprint::of( FieldSelection::values( $this->export( $local_key ), $fields ) );
	}
	/**
	 * Exact local presence, URL/ID pairs and pending state of every approved field,
	 * kept inside the protected recovery copy.
	 *
	 * @param string   $local_key Owner ID.
	 * @param string[] $fields Approved mask.
	 * @param string   $operation_id Operation.
	 * @return array<string,int|string>
	 */
	public function preserve_fields( string $local_key, array $fields, string $operation_id ): array {
		$owner = $this->owner_uuid( $local_key );
		if ( null === $owner || ! $this->owner( (int) $local_key ) ) {
			$this->invalid();
		}
		$pending = $this->pending_get( (int) $local_key );
		$before  = array();
		foreach ( $fields as $field ) {
			if ( 'post' === $field ) {
				$before[ $field ] = $owner;
				continue;
			}
			if ( ! isset( Manifest::FIELDS[ $field ] ) ) {
				$this->invalid();
			}
			$meta = array();
			foreach ( Manifest::FIELDS[ $field ] as $key ) {
				if ( metadata_exists( 'post', (int) $local_key, $key ) ) {
					$meta[ $key ] = get_post_meta( (int) $local_key, $key, true );
				}
			}
			$before[ $field ] = array(
				'meta'    => $meta,
				'pending' => $pending[ $field ] ?? null,
			);
		}
		return RecoveryMaterial::encode( $before ) + array( 'owner' => self::uuid( $owner ) );
	}
	/**
	 * Restore exactly the approved fields from checked material, preserving
	 * unselected fields and unknown or generated metadata.
	 *
	 * @param string                   $uuid Overlay identity.
	 * @param string|null              $local_key Owner ID.
	 * @param array<string,mixed>      $payload Portable before-image.
	 * @param string[]                 $fields Mask.
	 * @param array<string,int|string> $material Checked protected material.
	 * @param string                   $operation_id Operation.
	 * @throws \RuntimeException If runtime, owner or material is unsupported.
	 */
	public function restore_fields( string $uuid, ?string $local_key, array $payload, array $fields, array $material, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		$id = $this->target( $uuid, $local_key, $payload );
		if ( ( $material['owner'] ?? '' ) !== $uuid ) {
			$this->invalid();
		}
		$unsupported = $this->unreadable_fields( (string) $id );
		$before      = array();
		foreach ( $fields as $field ) {
			if ( 'post' === $field ) {
				continue;
			}
			if ( isset( $unsupported[ $field ] ) ) {
				throw new \RuntimeException( esc_html( $unsupported[ $field ] ) );
			}
			try {
				$entry = RecoveryMaterial::decode( $material, $field );
			} catch ( \UnexpectedValueException $error ) {
				$this->invalid();
			}
			if ( ! isset( Manifest::FIELDS[ $field ] ) || ! is_array( $entry ) || ! is_array( $entry['meta'] ?? null ) || array_diff( array_keys( $entry['meta'] ), Manifest::FIELDS[ $field ] ) ) {
				$this->invalid();
			}
			$waiting = $entry['pending'] ?? null;
			if ( null !== $waiting && ( ! is_array( $waiting ) || array() === $waiting || array_filter( $waiting, 'is_string' ) !== $waiting ) ) {
				$this->invalid();
			}
			$before[ $field ] = $entry;
		}
		$pending = $this->pending_get( $id );
		foreach ( $before as $field => $entry ) {
			++self::$writing;
			try {
				foreach ( Manifest::FIELDS[ $field ] as $key ) {
					if ( array_key_exists( $key, $entry['meta'] ) ) {
						update_post_meta( $id, $key, wp_slash( $entry['meta'][ $key ] ) );
					} else {
						delete_post_meta( $id, $key );
					}
				}
			} finally {
				--self::$writing;
			}
			unset( $pending[ $field ] );
			if ( null !== ( $entry['pending'] ?? null ) ) {
				$pending[ $field ] = array_values( $entry['pending'] );
			}
		}
		self::end_reset( $id );
		$this->pending_set( $id, $pending );
		$this->site->references()->map( $uuid, self::TYPE, (string) $id );
		$this->regenerate( array( (string) $id ) );
		return (string) $id;
	}
	/**
	 * Reset this overlay: remove its claimed editorial inputs and pending state.
	 * Never touches the owner or unknown and generated metadata.
	 *
	 * Only used to undo a deployment that created the overlay. The receipt is the
	 * absence evidence the undo verifies; the next write of a Rank Math field removes it.
	 *
	 * @param string $local_key Owner ID.
	 * @param string $operation_id Operation.
	 * @throws \RuntimeException When a value this site cannot take part in would stay.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		// A stored value this site cannot take part in would stay, so the overlay could never be absent: write nothing.
		$keep = $this->unreadable_fields( $local_key );
		if ( array() !== $keep ) {
			throw new \RuntimeException( esc_html( implode( ' ', $keep ) ) );
		}
		$owner = $this->owner_uuid( $local_key );
		if ( null !== $owner && $this->owner( (int) $local_key ) ) {
			$this->apply_fields( self::uuid( $owner ), $local_key, array( 'post' => $owner ), array_keys( Manifest::FIELDS ), $operation_id );
			update_post_meta( (int) $local_key, self::REMOVED_META, $operation_id );
		}
	}
	/**
	 * Drop the receipt of an earlier reset once a Rank Math field is written again.
	 *
	 * @param int $id Owner.
	 */
	public static function end_reset( int $id ): void {
		if ( metadata_exists( 'post', $id, self::REMOVED_META ) ) {
			delete_post_meta( $id, self::REMOVED_META );
		}
	}
	/**
	 * Rewrite only still-waiting fields using current storage, never a stale full payload.
	 *
	 * @param string $local_key Owner ID.
	 * @throws UnfinishedFields When the waiting fields could not be finished (the arrival fails).
	 */
	public function rewrite_pending( string $local_key ): bool {
		if ( null !== $this->runtime_requirement() || ! ctype_digit( $local_key ) || ! $this->owner( (int) $local_key ) ) {
			return false;
		}
		$fields = array_values( array_diff( array_keys( $this->pending_get( (int) $local_key ) ), array_keys( $this->unreadable_fields( $local_key ) ) ) );
		if ( array() === $fields ) {
			return true;
		}
		$payload = $this->export( $local_key );
		try {
			$this->apply_fields( self::uuid( (string) $payload['post'] ), $local_key, FieldSelection::values( $payload, $fields ), $fields, Uuid::v4() );
		} catch ( \RuntimeException $error ) {
			// The arriving term or attachment item fails with this note, the field stays
			// pending with its review warning, and repeating the arrival finishes it.
			throw self::unfinished( array( get_the_title( (int) $local_key ) ), $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text note, escaped where shown.
		}
		return true;
	}
	/**
	 * The failure an arriving term or attachment reports when waiting Rank Math fields could not be finished.
	 *
	 * @param string[]        $titles   Titles of the pages whose fields wait; at most three are named.
	 * @param \Throwable|null $previous Cause, chained and never shown.
	 */
	public static function unfinished( array $titles = array(), ?\Throwable $previous = null ): UnfinishedFields {
		return new UnfinishedFields( $titles, $previous );
	}
	/**
	 * Waiting fields whose target now has a local resource on this site.
	 *
	 * @param int $id Owner.
	 * @return list<string>
	 */
	private function resolvable_pending( int $id ): array {
		$fields = array();
		foreach ( $this->pending_get( $id ) as $field => $uuids ) {
			$uuid = $uuids[0];
			if ( ! Uuid::is_valid( $uuid ) ) {
				continue;
			}
			$local = 'primary_category' === $field ? $this->site->references()->local_term( $uuid ) : $this->site->references()->local_post( $uuid );
			if ( null !== $local ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}
	/**
	 * Waiting references of an owner, by field.
	 *
	 * @param int $id Owner.
	 * @return array<string,list<string>>
	 */
	private function pending_get( int $id ): array {
		$stored = get_post_meta( $id, self::PENDING_META, true );
		$clean  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $field => $uuids ) {
			if ( ( 'primary_category' === $field || in_array( $field, self::IMAGE_FIELDS, true ) ) && is_array( $uuids ) ) {
				$uuids = array_values( array_filter( $uuids, 'is_string' ) );
				if ( array() !== $uuids ) {
					$clean[ (string) $field ] = $uuids;
				}
			}
		}
		return $clean;
	}
	/**
	 * Replace the waiting references of an owner; an empty list removes the record.
	 *
	 * @param int                        $id Owner.
	 * @param array<string,list<string>> $pending Waiting references by field.
	 */
	private function pending_set( int $id, array $pending ): void {
		if ( array() === $pending ) {
			if ( metadata_exists( 'post', $id, self::PENDING_META ) ) {
				delete_post_meta( $id, self::PENDING_META );
			}
			return;
		}
		ksort( $pending, SORT_STRING );
		update_post_meta( $id, self::PENDING_META, $pending );
	}
	/**
	 * Drop the affected owners' caches: the post cache and the social image Rank Math
	 * derived from the old values, rebuilt lazily by its frontend. No site-wide work.
	 *
	 * @param string[] $local_keys Owners.
	 * @throws \RuntimeException On a missing runtime.
	 */
	public function regenerate( array $local_keys ): void {
		if ( array() === $local_keys ) {
			return;
		}
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		foreach ( array_unique( $local_keys ) as $key ) {
			if ( ctype_digit( (string) $key ) ) {
				delete_post_meta( (int) $key, self::IMAGE_CACHE );
				clean_post_cache( (int) $key );
			}
		}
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
