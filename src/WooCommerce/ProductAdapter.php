<?php
/**
 * Catalog content, attributes and pricing of products and variations. Inventory and sales remain destination data.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Contracts\ResourceGuard;
use StageBridge\Kernel\Contracts\SaysWhyItStays;
use StageBridge\Kernel\Contracts\PreservesRecoveryMaterial;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\RecoveryMaterial;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\StagingValues;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Raw reads work in database scopes; every mutation requires this site's WooCommerce runtime.
 *
 * One class serves two registered shells: simple and variable products
 * (woocommerce_product) and variations (woocommerce_variation). Each
 * variation is its own resource that applies, verifies and commits on its
 * own (Daniel: no all-or-nothing family in 2.0); after each write the parent
 * is synchronised by WooCommerce and its derived storage verified.
 */
final class ProductAdapter implements \StageBridge\Kernel\Contracts\KeepsUnknownFields, \StageBridge\Kernel\Contracts\RestoresOwnState, \StageBridge\Kernel\Contracts\KnowsUnregistered, \StageBridge\Kernel\Contracts\KeyedByRowId, \StageBridge\Kernel\Contracts\FindsOwnCreation, \StageBridge\Kernel\Contracts\PlanningSnapshot, \StageBridge\Kernel\Contracts\RequiresIdentityCoverage, \StageBridge\Kernel\Contracts\ReconcilesRelationships, \StageBridge\WordPress\RewritesPending, \StageBridge\Kernel\Contracts\CreationData, SelectedFields, ResourceGuard, SaysWhyItStays, PreservesRecoveryMaterial, \StageBridge\Kernel\Contracts\RestoresSelectedFields, \StageBridge\Kernel\Contracts\RepairsDerivedData, \StageBridge\Kernel\Contracts\InvalidatesCaches, \StageBridge\Kernel\Contracts\UnsupportedFields, \StageBridge\Contracts\CreatesScopedAdapter, \StageBridge\Kernel\Contracts\ReviewLabels, \StageBridge\Kernel\Contracts\RowIdentifiers, \StageBridge\Kernel\Contracts\StaysAfterUndo, \StageBridge\Kernel\Contracts\SeedsInPages, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\PagesPlanningSnapshot, \StageBridge\Kernel\Contracts\ChecksAddress {
	/** Fields that hold the stock, which belongs to the site and is in no payload. */
	private const INVENTORY = array( '_stock', '_stock_status', '_manage_stock', '_backorders' );
	/** What they hold on one this adapter just made. */
	private const NEW_INVENTORY = array(
		'_stock'        => '0',
		'_stock_status' => 'outofstock',
		'_manage_stock' => 'yes',
		'_backorders'   => 'no',
	);

	/**
	 * Option name prefix of a product creation record, followed by the SHA-256 of the product UUID.
	 */
	public const CREATION_PREFIX = 'stagebridge_wc_create_';

	public const TYPE = 'woocommerce_product';

	/** Resource type of the variation shell. */
	public const VARIATION_TYPE = 'woocommerce_variation';

	/** Coverage kind of attribute and variation identities, recorded at staging creation. */
	public const ATTRIBUTE_COVERAGE = 'woocommerce_attributes';

	/** Owned post type.
	 *
	 * @var string */
	private $post_type = 'product';

	/** Resource type of this shell.
	 *
	 * @var string */
	private $type = self::TYPE;

	/**
	 * Products whose removal the source refused in the plan being made, by
	 * UUID. A product is planned before its variations, so a variation of one
	 * of them follows its product and is kept too (resource_requirement()).
	 * The UUID is the pair's shared identity, so the source product shell
	 * names it and the destination variation shell reads it in this request.
	 *
	 * @var array<string,true> */
	private static $leaving = array();

	/**
	 * Product type each site's product shell discovered in the plan being
	 * made, by product UUID and shell. A product whose type differs between
	 * the sites is never converted: it and its variations are blocked with a
	 * note (resource_requirement()).
	 *
	 * @var array<string,array<int,string>> */
	private static $structures = array();

	/** Recheck pending state under the product retry lock.
	 *
	 * @var bool */
	private $pending_only = false;

	/** Whether identities may be assigned during export.
	 *
	 * @var bool */
	private $create_identities = true;

	/** Coverage kind of shipping class identities, recorded at staging creation. */
	public const SHIPPING_COVERAGE = 'woocommerce_shipping_class';

	/** Read-only planning view, null outside planning.
	 *
	 * @var array{payloads: array<string,array<string,mixed>>, unsupported?: array<string,array<string,string>>, states?: array<string,array<string,string>>, types: array<string,string|null>, provisional: array<string,bool>, tax_classes?: list<string>, storage?: string, platform?: array<string,string>, record?: array<string,mixed>, saving?: bool, deleted?: array<string,bool>}|null */
	private $planning = null;

	/** Keep discovered payloads for the rest of the plan. */
	public function begin_planning(): void {
		// Definitions another request wrote since are read afresh for this plan.
		AttributeTaxonomies::forget();
		if ( self::TYPE === $this->type ) {
			// Products are planned before variations: a new plan starts here (both sites' shells begin before discovery).
			self::$leaving    = array();
			self::$structures = array();
		}
		$this->planning = array(
			'payloads'    => array(),
			'types'       => array(),
			'provisional' => array(),
		);
	}

	/** Later reads are fresh again. */
	public function end_planning(): void {
		$this->planning = null;
	}

	/** A check plans products a page at a time, keeping one page's payloads (PagesPlanningSnapshot). */
	public function pages_planning(): bool {
		return true;
	}

	/**
	 * Keep the payloads of one page. The type's first page starts a new plan, as begin_planning() does;
	 * later pages keep what the plan noted about products so far (removals refused, product types).
	 *
	 * @param bool $first Whether this is the first page of the type.
	 */
	public function begin_page( bool $first ): void {
		if ( $first ) {
			$this->begin_planning();
			return;
		}
		$this->planning = array(
			'payloads'    => array(),
			'types'       => array(),
			'provisional' => array(),
		);
	}

	/** Forget the page's payloads, and the reads kept for them: a later page reads other products, and a
	 * read again is checked against its stamp anyway, so keeping every read would only grow with the shop. */
	public function end_page(): void {
		$this->end_planning();
		$this->exports = array();
	}

	/** Products are discovered in pages of IDs. */
	public function pages_discovery(): bool {
		return true;
	}

	/** Keys discover() yields, in its order: ascending IDs, without reading any product. The query keeps exactly
	 * what present() accepts (PagesPlanningSnapshot).
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		return $this->seeding_keys();
	}

	/** What discover() yields for these keys, in the order given, a hundred at a time.
	 *
	 * @param string[] $keys Local keys.
	 * @return iterable<DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		if ( ! Catalog::active() ) {
			return;
		}
		foreach ( array_chunk( array_map( 'strval', $keys ), 100 ) as $page ) {
			$primed = $this->prime_page( array_map( 'intval', $page ) );
			foreach ( $page as $key ) {
				$payload = $this->discovered( $key );
				if ( null !== $payload ) {
					yield new DiscoveredResource( $key, Fingerprint::of( $payload ) );
				}
			}
			// What the page primed is not kept for the rest of the request.
			\StageBridge\WordPress\PostCaches::forget( $primed );
		}
		$this->site->references()->forget_primed();
	}

	/** Which of these keys discover() yields: present products or variations of this shell.
	 *
	 * @param string[] $keys Local keys.
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		if ( ! Catalog::active() ) {
			return array();
		}
		$found = array();
		foreach ( array_chunk( array_map( 'strval', $keys ), 500 ) as $page ) {
			$ids = array_map( 'intval', $page );
			_prime_post_caches( $ids, false, false );
			if ( self::VARIATION_TYPE === $this->type ) {
				$parents = array_values( array_unique( array_filter( array_map( 'intval', array_map( 'wp_get_post_parent_id', $ids ) ) ) ) );
				_prime_post_caches( $parents, false, false );
				$ids = array_merge( $ids, $parents );
			}
			foreach ( $page as $key ) {
				if ( $this->present( get_post( (int) $key ) ) ) {
					$found[] = $key;
				}
			}
			\StageBridge\WordPress\PostCaches::forget( $ids );
		}
		return $found;
	}

	/** Reread, page by page, products whose payload named a not yet mapped resource.
	 *
	 * @return array<string,string|null>
	 */
	public function settle_discovery(): array {
		if ( null === $this->planning || array() === $this->planning['provisional'] ) {
			return array();
		}
		$keys                          = array_map( 'strval', array_keys( $this->planning['provisional'] ) );
		$this->planning['provisional'] = array();
		$hashes                        = array();
		foreach ( array_chunk( $keys, 100 ) as $page ) {
			$ids    = array_map( 'intval', $page );
			$primed = $this->prime_page( $ids );
			foreach ( $page as $key ) {
				$payload        = $this->discovered( $key );
				$hashes[ $key ] = null === $payload ? null : Fingerprint::of( $payload );
			}
			\StageBridge\WordPress\PostCaches::forget( $primed );
		}
		$this->site->references()->forget_primed();
		return $hashes;
	}

	/** Coverage this adapter needs from pairs created before it matched shipping classes.
	 *
	 * @return array<string,list<string>>
	 */
	public function coverage_types(): array {
		return array(
			self::SHIPPING_COVERAGE  => array( self::TYPE, \StageBridge\WordPress\References::TYPE_TERM ),
			self::ATTRIBUTE_COVERAGE => array( self::TYPE, self::VARIATION_TYPE, AttributeAdapter::TYPE, AttributeTermAdapter::TYPE ),
		);
	}

	/** A product's shipping class field, or a whole shipping class term.
	 *
	 * @param string              $type Resource type.
	 * @param array<string,mixed> $payload Portable values.
	 * @return array<string,string>
	 */
	public function identity_coverage( string $type, array $payload ): array {
		$needs = array();
		if ( self::TYPE === $type && 'variable' === ( $payload['product_type'] ?? null ) ) {
			// A pair created before step 5 never recorded the identities of its variations.
			return array( self::RESOURCE => self::ATTRIBUTE_COVERAGE );
		}
		if ( self::TYPE === $type ) {
			foreach ( array( 'attributes', 'default_attributes' ) as $field ) {
				if ( ! empty( $payload[ $field ] ) ) {
					$needs[ $field ] = self::ATTRIBUTE_COVERAGE;
				}
			}
		}
		if ( in_array( $type, array( self::VARIATION_TYPE, AttributeAdapter::TYPE, AttributeTermAdapter::TYPE ), true ) ) {
			return array( self::RESOURCE => self::ATTRIBUTE_COVERAGE );
		}
		if ( self::TYPE === $type && ! empty( $payload['shipping_class'] ) ) {
			$needs['shipping_class'] = self::SHIPPING_COVERAGE;
		}
		if ( array() !== $needs ) {
			return $needs;
		}
		if ( \StageBridge\WordPress\References::TYPE_TERM === $type && 'product_shipping_class' === ( $payload['taxonomy'] ?? null ) ) {
			return array( self::RESOURCE => self::SHIPPING_COVERAGE );
		}
		return array();
	}

	/** Why shipping classes cannot be matched on this pair.
	 *
	 * @param string $coverage Coverage kind.
	 */
	public function coverage_note( string $coverage ): string {
		if ( self::ATTRIBUTE_COVERAGE === $coverage ) {
			return __( 'This staging site was created before StageBridge could match product attributes and variations on both sites. Remove and recreate staging to sync variable products, variations and attributes.', 'stagebridge' );
		}
		return __( 'This staging site was created before StageBridge could match shipping classes on both sites. Remove and recreate staging to sync shipping classes.', 'stagebridge' );
	}

	/** Shipping classes can be matched while WooCommerce is active, or when none are stored.
	 *
	 * @param string $coverage Coverage kind.
	 */
	public function records_coverage( string $coverage ): bool {
		if ( ! in_array( $coverage, array( self::SHIPPING_COVERAGE, self::ATTRIBUTE_COVERAGE ), true ) ) {
			return false;
		}
		if ( Catalog::active() ) {
			return true;
		}
		global $wpdb;
		if ( self::ATTRIBUTE_COVERAGE === $coverage ) {
			// Inactive WooCommerce: only a site with no definitions and no variations is covered.
			$variations = $wpdb->get_var( $wpdb->prepare( 'SELECT EXISTS(SELECT 1 FROM %i WHERE post_type = %s LIMIT 1)', $wpdb->posts, 'product_variation' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Raw creation-time presence, including inactive WooCommerce.
			if ( '' !== $wpdb->last_error || '0' !== (string) $variations ) {
				return false;
			}
			try {
				return array() === AttributeTaxonomies::all();
			} catch ( CatalogFailure $error ) {
				return false;
			}
		}
		$present = $wpdb->get_var( $wpdb->prepare( 'SELECT EXISTS(SELECT 1 FROM %i WHERE taxonomy = %s LIMIT 1)', $wpdb->term_taxonomy, 'product_shipping_class' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Raw creation-time taxonomy presence, including inactive WooCommerce.
		return '' === $wpdb->last_error && null !== $present && false !== $present && '0' === (string) $present;
	}

	/** Latest exports per product and scope.
	 *
	 * @var array<string,array{stamp:string,read:array{payload:array<string,mixed>,unsupported:array<string,string>}}> */
	private $exports = array();

	/** Relationship mapping and pending state.
	 *
	 * @var ProductRelations */
	private $relations;

	/** Local adapter state.
	 *
	 * @var LocalSite */
	private $site;
	/** Local adapter state.
	 *
	 * @var bool */
	private $running_site;

	/** Constructor.
	 *
	 * @param LocalSite $site Local services.
	 * @param bool      $running_site Actual plugin runtime, never a database scope.
	 * @param bool      $variation Whether this shell owns variations.
	 */
	public function __construct( LocalSite $site, bool $running_site, bool $variation = false ) {
		if ( $variation ) {
			$this->post_type = 'product_variation';
			$this->type      = self::VARIATION_TYPE;
		}
		$this->site         = $site;
		$this->running_site = $running_site;
		$this->relations    = new ProductRelations( $site );
		$this->register_pending( $this );
	}
	/** Staging scopes read storage; writes go to staging's own WooCommerce.
	 *
	 * @param \StageBridge\Staging\StagingScope           $scope Staging database scope.
	 * @param \StageBridge\WordPress\AdapterRuntimeClient $runtime Staging runtime for this type.
	 */
	public function for_scope( \StageBridge\Staging\StagingScope $scope, \StageBridge\WordPress\AdapterRuntimeClient $runtime ): \StageBridge\Kernel\Contracts\ResourceAdapter {
		return new ScopedProductAdapter( $this, $scope, $runtime );
	}
	/** Product caches another request may have filled.
	 *
	 * @param string $local_key Product ID.
	 */
	public function invalidate( string $local_key ): void {
		clean_post_cache( (int) $local_key );
		AttributeTaxonomies::forget();
		$parent = (int) wp_get_post_parent_id( (int) $local_key );
		if ( $parent > 0 ) {
			clean_post_cache( $parent );
		}
	}
	/** Selected writes verify and repair all essential derived storage. */
	public function repairs_derived_data(): bool {
		return true;
	}
	/** Resource identity. */
	public function get_type(): string {
		return $this->type;
	}
	/** The local key is a post ID. */
	public function id_space(): string {
		return \StageBridge\Kernel\IdSpaces::POSTS;
	}
	/** A product or variation is a resource of this type only. */
	public function owns_rows(): bool {
		return true;
	}
	/** Kind shown on review rows. */
	public function type_label(): string {
		return self::VARIATION_TYPE === $this->type ? __( 'Product variation', 'stagebridge' ) : __( 'Product', 'stagebridge' );
	}
	/** Review labels of the product or variation fields.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array {
		return self::VARIATION_TYPE === $this->type ? Catalog::variation_labels() : Catalog::labels();
	}
	/** Heading of the field checkboxes. */
	public function legend(): string {
		return self::VARIATION_TYPE === $this->type ? __( 'Variation fields to copy', 'stagebridge' ) : __( 'Product fields to copy', 'stagebridge' );
	}
	/** Independent semantic fields. */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}
	/** Inactivity or an unknown storage format is never deletion evidence. */
	public function source_active(): bool {
		return Catalog::active() && 'recognised' === $this->storage();
	}
	/** This site's storage structure, read once per plan. */
	private function storage(): string {
		if ( null === $this->planning ) {
			return Catalog::storage();
		}
		if ( ! isset( $this->planning['storage'] ) ) {
			$this->planning['storage'] = Catalog::storage();
		}
		return $this->planning['storage'];
	}
	/** Raw presence includes every status even when WooCommerce is inactive. */
	public function has_creation_data(): bool {
		global $wpdb;
		$present = $wpdb->get_var( $wpdb->prepare( 'SELECT EXISTS(SELECT 1 FROM %i WHERE post_type IN (%s, %s) LIMIT 1)', $wpdb->posts, 'product', 'product_variation' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Creation-time presence only; no plugin runtime needed.
		return '' !== $wpdb->last_error || null === $present || false === $present || '0' !== (string) $present;
	}

	/** Site-local version and price units.
	 *
	 * @return array<string,string>
	 */
	public function platform(): array {
		if ( null === $this->planning ) {
			return $this->named( Catalog::platform() );
		}
		// One consistent configuration for the whole plan.
		if ( ! isset( $this->planning['platform'] ) ) {
			$this->planning['platform'] = $this->named( Catalog::platform( Catalog::active() ? $this->storage() : '' ) );
		}
		return $this->planning['platform'];
	}
	/** Names of this shell's resources for notes.
	 *
	 * @param array<string,string> $platform Catalog platform.
	 * @return array<string,string>
	 */
	private function named( array $platform ): array {
		if ( self::VARIATION_TYPE === $this->type ) {
			$platform['resource_name'] = __( 'WooCommerce product variations', 'stagebridge' );
			$platform['resource_noun'] = __( 'product variations', 'stagebridge' );
		}
		return $platform;
	}
	/** Admit recognised storage on both sites and matching monetary units; versions are information only.
	 *
	 * @param array<string,string> $source Source platform.
	 */
	public function requirement( array $source ): ?string {
		$to = $this->platform();
		if ( 'yes' !== ( $source['active'] ?? '' ) || 'yes' !== $to['active'] ) {
			/* translators: 1: source WooCommerce version, 2: destination WooCommerce version. */
			return sprintf( __( 'Products are not copied: WooCommerce must be active on both sites. Source: %1$s; destination: %2$s. Complete activation separately and plan again.', 'stagebridge' ), '' === ( $source['version'] ?? '' ) ? __( 'not active', 'stagebridge' ) : $source['version'], 'yes' === $to['active'] ? $to['version'] : __( 'not active', 'stagebridge' ) );
		}
		foreach ( array( $source, $to ) as $side ) {
			$note = Catalog::storage_note( (string) ( $side['storage'] ?? '' ) );
			if ( null !== $note ) {
				/* translators: 1: storage note, 2: source WooCommerce version, 3: destination WooCommerce version. */
				return sprintf( __( '%1$s Source WooCommerce: %2$s; destination: %3$s.', 'stagebridge' ), $note, $source['version'] ?? '', $to['version'] );
			}
		}
		if ( '[]' === $to['tax_classes'] || '[]' === ( $source['tax_classes'] ?? '' ) ) {
			return __( 'WooCommerce must install its tax class configuration before products can be copied.', 'stagebridge' );
		}
		foreach ( array( 'currency', 'decimals', 'weight_unit', 'dimension_unit', 'tax_classes' ) as $key ) {
			if ( '' === ( $source[ $key ] ?? '' ) || $source[ $key ] !== $to[ $key ] ) {
				return __( 'Products are not copied: set the same currency, price decimal precision, weight and dimension units and tax classes on both sites, then plan again.', 'stagebridge' );
			}
		}
		return null;
	}
	/** Require destination-owned WordPress, the CPT product data store and a recognised lookup structure. */
	public function runtime_requirement(): ?string {
		if ( ! $this->running_site || ! Catalog::active() || ! defined( 'WC_VERSION' ) || ! class_exists( 'WC_Product_Simple' ) || ! class_exists( 'WC_Product_Variation' ) || ! class_exists( 'WC_Data_Store' ) ) {
			return __( 'Products require a destination-owned WordPress request with WooCommerce active. No product storage was written.', 'stagebridge' );
		}
		if ( 'WC_Product_Data_Store_CPT' !== \WC_Data_Store::load( 'product' )->get_current_class_name() ) {
			return __( 'This WooCommerce product data store is not supported. Products are left untouched.', 'stagebridge' );
		}
		return Catalog::storage_note( Catalog::storage() );
	}
	/** Semantic support for this narrow catalog slice. */
	public function compatibility_tier(): string {
		return self::TIER_SEMANTIC;
	}
	/** Readable limits, including unsupported existing products.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		if ( self::VARIATION_TYPE === $this->type ) {
			// The product shell lists what WooCommerce data stays behind; once is enough.
			return array();
		}
		$notes = array( __( 'WooCommerce: inventory and stock replacement, orders and sales, grouped and external products, product type conversion, removing products, attributes or attribute terms, downloads and product brand assignments are not copied (brand terms travel) in this version.', 'stagebridge' ) );
		if ( ! Catalog::active() ) {
			$notes[] = __( 'WooCommerce products are not offered: the plugin is inactive. Existing products and baselines stay untouched.', 'stagebridge' );
		} elseif ( ! $this->source_active() ) {
			$notes[] = __( 'WooCommerce products are not offered: its product storage structure is not recognised on this site. Existing products and baselines stay untouched.', 'stagebridge' );
		}
		return $notes;
	}
	/** Stock is never transferable, even when it is the only difference.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		if ( self::VARIATION_TYPE === $this->type ) {
			return array( __( 'A variation waits for its product, its attributes and their terms to arrive: include them in the deployment. Each variation is copied, verified and saved on its own; if one fails, the others that succeeded stay, and its product shows the prices of the variations it has. Stock quantity, stock status and sales are not copied; a new variation starts with zero stock and cannot be sold until inventory is set there.', 'stagebridge' ) );
		}
		return array( __( 'Product relationships wait for matching categories, tags, shipping classes, media and products to arrive. Include those resources in the deployment; skipped references remain pending and keep the current destination field until they arrive.', 'stagebridge' ), __( 'Stock quantity, stock status, inventory configuration and sales are not copied in this version. Existing products keep destination inventory; new products start with zero stock and cannot be sold until inventory is configured there.', 'stagebridge' ) );
	}
	/** SKUs of these products or variations, from one query, for review rows that share a name.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return array<string,string> SKU by local key, only for products that have one.
	 */
	public function row_identifiers( array $local_keys ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $local_keys ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND post_id IN (' . $placeholders . ')', array_merge( array( $wpdb->postmeta, '_sku' ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only generated placeholders are concatenated; read once per review and kept on the items.
		$skus         = array();
		foreach ( (array) $rows as $row ) {
			$sku = (string) $row['meta_value'];
			if ( '' !== $sku ) {
				$skus[ (string) $row['post_id'] ] = $sku;
			}
		}
		return $skus;
	}
	/** Product label for review and recovery.
	 *
	 * @param string $local_key Local key.
	 */
	public function label( string $local_key ): string {
		$post = get_post( (int) $local_key );
		if ( self::VARIATION_TYPE === $this->type ) {
			/* translators: %s: variation title, which names its product and attribute choices. */
			return sprintf( __( 'Variation: %s', 'stagebridge' ), $post instanceof \WP_Post ? $post->post_title : $local_key );
		}
		/* translators: %s: product title. */
		return sprintf( __( 'Product: %s', 'stagebridge' ), $post instanceof \WP_Post ? $post->post_title : $local_key );
	}
	/** Keyset-paged discovery, including unsupported types so they cannot look deleted.
	 *
	 * Discovery is a read: it never creates identities. While planning, each
	 * payload is kept, and one that named a resource without an identity yet is
	 * reread by settle_discovery() after the kernel mapped the discovered ones.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		// The kernel checks source_active(), including the storage structure, before
		// discovering; reading products needs only an active WooCommerce.
		if ( ! Catalog::active() ) {
			return;
		}
		$last = 0;
		do {
			$ids    = $this->ids_after( $last, 100 );
			$primed = $this->prime_page( $ids );
			foreach ( $ids as $id ) {
				$last    = $id;
				$payload = $this->discovered( (string) $id );
				if ( null !== $payload ) {
					yield new DiscoveredResource( (string) $id, Fingerprint::of( $payload ) );
				}
			}
			// What the page primed is not kept for the rest of the request.
			\StageBridge\WordPress\PostCaches::forget( $primed );
			$count = count( $ids );
		} while ( 100 === $count );
		$this->site->references()->forget_primed();
	}

	/** IDs of the present products or variations of this shell above an ID, in ascending order.
	 *
	 * @param int $last  ID the page before ended at.
	 * @param int $limit Page size.
	 * @return list<int>
	 */
	private function ids_after( int $last, int $limit ): array {
		global $wpdb;
		// A variation belongs to the catalog only under a product; one without (WooCommerce ignores it too) is no resource.
		$ids = self::VARIATION_TYPE === $this->type
			? $wpdb->get_col( $wpdb->prepare( 'SELECT v.ID FROM %i v INNER JOIN %i p ON p.ID = v.post_parent AND p.post_type = %s WHERE v.post_type = %s AND v.post_status NOT IN (%s, %s) AND v.ID > %d ORDER BY v.ID LIMIT %d', $wpdb->posts, $wpdb->posts, 'product', $this->post_type, 'trash', 'auto-draft', $last, $limit ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded catalog discovery.
			: $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN (%s, %s) AND ID > %d ORDER BY ID LIMIT %d', $wpdb->posts, $this->post_type, 'trash', 'auto-draft', $last, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded catalog discovery.
		return array_map( 'intval', $ids );
	}

	/** Load what reading a page of products or variations needs, in a few queries.
	 *
	 * @param int[] $ids Page IDs.
	 * @return list<int> Every post whose meta was loaded for the page, to forget after it.
	 */
	private function prime_page( array $ids ): array {
		\StageBridge\WordPress\PostCaches::load_posts( $ids, true );
		if ( self::VARIATION_TYPE === $this->type && array() !== $ids ) {
			// Each variation is read with its product, and asked for the terms of a product, which WordPress does not
			// load for a variation.
			$parents = array_values( array_unique( array_filter( array_map( 'intval', array_map( 'wp_get_post_parent_id', $ids ) ) ) ) );
			\StageBridge\WordPress\PostCaches::load_posts( $parents, true );
			\StageBridge\WordPress\PostCaches::load_terms( $ids, 'product' );
			$ids = array_merge( $ids, $parents );
		}
		$this->relations->prime( $ids );
		return array_values( $ids );
	}

	/** Keys of the catalog without reading any product.
	 *
	 * @return list<string>
	 */
	public function seeding_keys(): array {
		if ( ! Catalog::active() ) {
			return array();
		}
		$keys = array();
		$last = 0;
		do {
			$ids = $this->ids_after( $last, 5000 );
			foreach ( $ids as $id ) {
				$keys[] = (string) $id;
				$last   = $id;
			}
			$count = count( $ids );
		} while ( 5000 === $count );
		return $keys;
	}

	/** Fingerprints of a page of the catalog, keeping none of the values it read.
	 *
	 * @param string[] $keys Local keys.
	 * @return array<string,array{fingerprint:string,fields:array<string,string>}>
	 */
	public function seeding_page( array $keys ): array {
		$planning = $this->planning;
		$exports  = $this->exports;
		$found    = array();
		// The tax classes are read once for the page, as a plan reads them once.
		$this->planning = array(
			'payloads'    => array(),
			'types'       => array(),
			'provisional' => array(),
			'tax_classes' => Catalog::tax_classes(),
		);
		$primed         = $this->prime_page( array_map( 'intval', $keys ) );
		try {
			foreach ( $keys as $key ) {
				if ( $this->present( get_post( (int) $key ) ) ) {
					$payload       = $this->read_without_identities( $key )['payload'];
					$found[ $key ] = array(
						'fingerprint' => Fingerprint::of( $payload ),
						'fields'      => Fingerprint::fields( $payload ),
					);
				}
			}
		} finally {
			$this->planning = $planning;
			$this->exports  = $exports;
			\StageBridge\WordPress\PostCaches::forget( $primed );
			$this->site->references()->forget_primed();
		}
		return $found;
	}

	/** One read that creates no identities.
	 *
	 * @param string $local_key Local key.
	 * @return array{payload: array<string,mixed>, unsupported: array<string,string>}
	 */
	private function read_without_identities( string $local_key ): array {
		$references              = $this->site->references();
		$this->create_identities = false;
		$read_only               = $references->read_only( true );
		try {
			return $this->read( $local_key );
		} finally {
			$this->create_identities = true;
			$references->read_only( $read_only );
		}
	}

	/** Read one product without creating identities, keeping it while planning.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,mixed>|null Null when it is not a present product.
	 */
	private function discovered( string $local_key ): ?array {
		$post = get_post( (int) $local_key );
		if ( null !== $this->planning ) {
			unset( $this->planning['payloads'][ $local_key ], $this->planning['unsupported'][ $local_key ], $this->planning['states'][ $local_key ], $this->planning['provisional'][ $local_key ] );
		}
		if ( ! $this->present( $post ) ) {
			return null;
		}
		$references = $this->site->references();
		$misses     = $references->misses();
		$read       = $this->read_without_identities( $local_key );
		$payload    = $read['payload'];
		if ( null !== $this->planning ) {
			$this->planning['payloads'][ $local_key ]    = $payload;
			$this->planning['unsupported'][ $local_key ] = $read['unsupported'];
			$this->planning['types'][ $local_key ]       = $references->post_resource_type( $post );
			// Stored field states for authorship, read now from the page's primed caches.
			$states = array();
			foreach ( array_keys( $payload ) as $field ) {
				$states[ (string) $field ] = StoredState::of( (int) $local_key, (string) $field );
			}
			$this->planning['states'][ $local_key ] = $states;
			if ( self::TYPE === $this->type ) {
				$uuid = $references->known( self::TYPE, $local_key );
				if ( null !== $uuid ) {
					self::$structures[ $uuid ][ spl_object_id( $this ) ] = (string) ( $payload['product_type'] ?? $payload['unsupported_type'] ?? '' );
				}
			}
			if ( ! isset( $this->planning['tax_classes'] ) ) {
				$this->planning['tax_classes'] = Catalog::tax_classes();
			}
			if ( $references->misses() !== $misses ) {
				$this->planning['provisional'][ $local_key ] = true;
			}
		}
		return $payload;
	}

	/** Portable fingerprint using primed caches; trash is absent.
	 *
	 * @param string $local_key Local key.
	 * @phpstan-impure
	 */
	public function fingerprint( string $local_key ): ?string {
		if ( ! OlderForm::is_on() && isset( $this->planning['payloads'][ $local_key ] ) ) {
			return Fingerprint::of( $this->planning['payloads'][ $local_key ] );
		}
		return $this->present( get_post( (int) $local_key ) ) ? Fingerprint::of( $this->export( $local_key ) ) : null;
	}
	/** A present product or variation of this shell; trash is absent, and a variation needs a product.
	 *
	 * @param mixed $post Post or null.
	 * @phpstan-assert-if-true \WP_Post $post
	 */
	private function present( $post ): bool {
		if ( ! $post instanceof \WP_Post || $this->post_type !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		return self::VARIATION_TYPE !== $this->type || 'product' === get_post_type( (int) $post->post_parent );
	}
	/** Fresh semantic field hashes.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}
	/** Portable editor values only; effective price and bookkeeping are excluded.
	 *
	 * A field whose stored value this site does not recognise is left out
	 * and reported by unsupported_fields() instead.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,mixed>
	 */
	public function export( string $local_key ): array {
		return $this->read( $local_key )['payload'];
	}
	/** Fields whose stored value this site does not recognise, or whose target it cannot copy; the rest of the product still syncs.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string>
	 */
	public function unsupported_fields( string $local_key ): array {
		return $this->read( $local_key )['unsupported'];
	}
	/** One read of a product or variation: its portable values and the fields left out of them.
	 *
	 * @param string $local_key Local key.
	 * @return array{payload: array<string,mixed>, unsupported: array<string,string>}
	 */
	private function read( string $local_key ): array {
		if ( ! OlderForm::is_on() && isset( $this->planning['payloads'][ $local_key ] ) ) {
			return array(
				'payload'     => $this->planning['payloads'][ $local_key ],
				'unsupported' => $this->planning['unsupported'][ $local_key ] ?? array(),
			);
		}
		$none = array(
			'payload'     => array(),
			'unsupported' => array(),
		);
		$id   = (int) $local_key;
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || $this->post_type !== $post->post_type ) {
			return $none;
		}
		$variation = self::VARIATION_TYPE === $this->type;
		$parent    = $variation ? (int) $post->post_parent : 0;
		global $wpdb;
		$cache_key = Catalog::site_key() . ':' . $id . ':' . (int) $this->create_identities . ':' . (int) OlderForm::is_on();
		$global    = $parent > 0 || '' !== get_post_meta( $id, '_product_attributes', true ) || '' !== get_post_meta( $id, '_default_attributes', true );
		$stamp     = hash( 'sha256', (string) wp_json_encode( array( $post, StagingValues::raw( $id ), $parent > 0 ? StagingValues::raw( $parent ) : null, $parent > 0 ? get_the_terms( $parent, 'product_type' ) : null, $global ? AttributeTaxonomies::all() : null, get_the_terms( $id, 'product_type' ), get_the_terms( $id, 'product_cat' ), get_the_terms( $id, 'product_tag' ), get_the_terms( $id, 'product_shipping_class' ), wp_cache_get_last_changed( 'terms' ), wp_cache_get_last_changed( 'posts' ) ) ) );
		if ( isset( $this->exports[ $cache_key ] ) && $this->exports[ $cache_key ]['stamp'] === $stamp ) {
			return $this->exports[ $cache_key ]['read'];
		}
		$type = Catalog::product_type( $id );
		if ( ! $variation && ! in_array( $type, array( 'simple', 'variable' ), true ) ) {
			$none['payload'] = array(
				'unsupported_type' => $type,
				'title'            => $post->post_title,
			);
			return $none;
		}
		if ( $variation && ( 'product' !== get_post_type( $parent ) || 'variable' !== Catalog::product_type( $parent ) ) ) {
			$none['payload'] = array(
				'unsupported_reason' => __( 'This variation does not belong to a variable product. It is left untouched.', 'stagebridge' ),
				'title'              => $post->post_title,
			);
			return $none;
		}
		$misses = $this->site->references()->misses();
		try {
			$relations = $this->relations->read( $id, $this->create_identities );
		} catch ( \RuntimeException $error ) {
			$none['payload'] = array(
				'unsupported_reason' => \StageBridge\Kernel\Jobs\FailureDetails::message( $error, __( 'Product relationships require the WooCommerce product taxonomies on this site.', 'stagebridge' ) ),
				'title'              => $post->post_title,
			);
			return $none;
		}
		// An unrecognised stored value makes only its own field unsupported (UnsupportedFields).
		$attributes  = ( new ProductAttributes( $this->site ) )->read( $id, $this->create_identities );
		$unsupported = array_merge( $relations['unsupported'], $attributes['unsupported'] );
		$values      = array_merge( $relations['values'], $attributes['values'] );
		if ( 'variable' !== $type ) {
			// A variable product's prices are its variations'; WooCommerce derives the rest.
			$recognised = true;
			try {
				$pricing = array(
					'regular' => Catalog::decimal( (string) get_post_meta( $id, '_regular_price', true ) ),
					'sale'    => Catalog::decimal( (string) get_post_meta( $id, '_sale_price', true ) ),
					'from'    => $this->sale_date( $id, '_sale_price_dates_from' ),
					'to'      => $this->sale_date( $id, '_sale_price_dates_to' ),
				);
			} catch ( \RuntimeException $error ) {
				$recognised = false;
			}
			foreach ( array( '_sale_price_dates_from', '_sale_price_dates_to' ) as $key ) {
				$date       = (string) get_post_meta( $id, $key, true );
				$recognised = $recognised && ( '' === $date || 1 === preg_match( '/^\d+$/D', $date ) );
			}
			if ( $recognised && isset( $pricing ) ) {
				$values['pricing'] = $pricing;
			} else {
				/* translators: %s: product or variation title. */
				$unsupported['pricing'] = sprintf( __( '%s: the price is stored in a format StageBridge does not recognise, so prices are not copied for this product. Its other fields still are.', 'stagebridge' ), $post->post_title );
			}
		}
		foreach ( array( 'weight', 'length', 'width', 'height' ) as $field ) {
			try {
				$values[ $field ] = Catalog::decimal( (string) get_post_meta( $id, '_' . $field, true ) );
			} catch ( \RuntimeException $error ) {
				$unsupported[ $field ] = __( 'This field has an unsupported measurement format.', 'stagebridge' );
			}
		}
		$tax_status = (string) ( metadata_exists( 'post', $id, '_tax_status' ) ? get_post_meta( $id, '_tax_status', true ) : 'taxable' );
		// WooCommerce reads a variation without a stored tax class as "same as its product".
		$tax_class = (string) ( $variation && ! metadata_exists( 'post', $id, '_tax_class' ) ? 'parent' : get_post_meta( $id, '_tax_class', true ) );
		$classes   = $this->planning['tax_classes'] ?? Catalog::tax_classes();
		if ( $variation ) {
			$classes[] = 'parent';
		} elseif ( in_array( $tax_status, array( 'taxable', 'shipping', 'none' ), true ) ) {
			$values['tax_status'] = $tax_status;
		} else {
			$unsupported['tax_status'] = __( 'This product uses an unsupported tax status.', 'stagebridge' );
		}
		if ( in_array( $tax_class, $classes, true ) ) {
			$values['tax_class'] = $tax_class;
		} else {
			$unsupported['tax_class'] = __( 'This product uses a tax class that is not configured on this site.', 'stagebridge' );
		}
		if ( $variation ) {
			$owner = $this->site->references()->post_uuid( $parent, $this->create_identities );
			if ( null === $owner ) {
				$unsupported['parent'] = __( 'The product this variation belongs to has not arrived on this site yet.', 'stagebridge' );
			} else {
				$values['parent'] = $owner;
			}
			$own = array(
				'description' => $this->site->blocks()->export( (string) get_post_meta( $id, '_variation_description', true ) ),
				'status'      => $post->post_status,
				'menu_order'  => (int) $post->menu_order,
				'sku'         => (string) get_post_meta( $id, '_sku', true ),
			);
		} else {
			$own = array(
				'title'             => $post->post_title,
				'description'       => $this->site->blocks()->export( $post->post_content ),
				'short_description' => $this->site->blocks()->export( $post->post_excerpt ),
				'status'            => $post->post_status,
				'slug'              => $post->post_name,
				'date_created'      => '0000-00-00 00:00:00' === $post->post_date_gmt ? null : strtotime( $post->post_date_gmt . ' UTC' ),
				'menu_order'        => (int) $post->menu_order,
				'product_type'      => $type,
				'sku'               => (string) get_post_meta( $id, '_sku', true ),
			);
		}
		$fields = array_flip( $this->fields() );
		$read   = array(
			'payload'     => array_intersect_key( (array) $this->site->tokens()->tokenize( array_merge( $values, $own ) ), $fields ),
			'unsupported' => array_intersect_key( $unsupported, $fields ),
		);
		ksort( $read['payload'], SORT_STRING );
		ksort( $read['unsupported'], SORT_STRING );
		// A payload that named a resource without an identity changes once it gets one.
		if ( $this->site->references()->misses() === $misses ) {
			$this->exports[ $cache_key ] = array(
				'stamp' => $stamp,
				'read'  => $read,
			);
		}
		return $read;
	}
	/** Destination-local inventory for a display-only not-copied comparison.
	 * This never enters portable payloads, fingerprints or approval masks.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string>
	 */
	public function inventory( string $local_key ): array {
		$values = array();
		foreach ( array(
			'quantity'          => '_stock',
			'status'            => '_stock_status',
			'managed'           => '_manage_stock',
			'backorders'        => '_backorders',
			'sold_individually' => '_sold_individually',
		) as $field => $key ) {
			$values[ $field ] = (string) get_post_meta( (int) $local_key, $key, true );
		}
		return $values;
	}

	/** Recorded final field states; uncertain history uses the shared conservative fallback.
	 *
	 * Compared on the field's stored state (StoredState), exactly as the
	 * editor-save recorder (CatalogChanges) records it, never on the portable
	 * export, so identities assigned after the person saved never hide the save.
	 *
	 * @param string $local_key Local key.
	 * @param int    $since Baseline time.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array {
		if ( null !== $this->planning && array_key_exists( $local_key, $this->planning['types'] ) ) {
			// Planning reads one consistent view: no identity is created and the record is read once.
			$type = $this->planning['types'][ $local_key ];
			$uuid = null === $type ? null : $this->site->references()->known( $type, $local_key );
			if ( ! isset( $this->planning['record'] ) ) {
				$this->planning['record'] = PersonChanges::load();
				$this->planning['saving'] = PersonChanges::saving_now();
			}
			$record = $this->planning['record'];
			$saving = (bool) ( $this->planning['saving'] ?? false );
		} else {
			$uuid   = $this->site->references()->known( $this->type, $local_key );
			$record = PersonChanges::load();
			$saving = PersonChanges::saving_now();
		}
		$fields = array();
		foreach ( array_keys( $this->field_fingerprints( $local_key ) ) as $field ) {
			$state = $this->planning['states'][ $local_key ][ $field ] ?? StoredState::of( (int) $local_key, (string) $field );
			if ( $saving || null === $uuid || PersonChanges::is_person_change( $record, $uuid . ':' . $field, $state, $since ) ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}
	/** Products stay after Undo, with their variations and what they use. A variation of another product may be removed here.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return array<string,list<string>>
	 */
	public function used_by( array $local_keys ): array {
		return self::TYPE === $this->type ? ProductUses::of( $local_keys ) : array();
	}

	/**
	 * Why a new product stays after an Undo. A variation says what the guard says.
	 */
	public function stays_note(): ?string {
		return self::TYPE === $this->type ? __( 'Stays: StageBridge does not remove products. You can delete it yourself.', 'stagebridge' ) : null;
	}

	/** Product-level admission and removal policy.
	 *
	 * Removing a product is not supported. A variation removed on the source
	 * is removed like any resource (confirmed deletion, or a delete versus
	 * modify conflict) unless its product's removal was refused in the same
	 * plan: a variation removed with its product follows its product and is
	 * kept with it.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $deleting Whether deleting.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		if ( $deleting && self::TYPE === $this->type ) {
			// Asked on the source with the removed product's key: its variations follow it.
			$uuid = '' === $local_key ? null : $this->site->references()->known( self::TYPE, $local_key );
			if ( null !== $uuid ) {
				self::$leaving[ $uuid ] = true;
			}
			return __( 'Removing products is not supported in this version yet', 'stagebridge' );
		}
		if ( self::VARIATION_TYPE === $this->type ) {
			$parent = get_post( (int) $local_key ) instanceof \WP_Post ? (int) wp_get_post_parent_id( (int) $local_key ) : 0;
			$owner  = $parent > 0 ? $this->site->references()->known( self::TYPE, (string) $parent ) : null;
			// Also asked for a delete versus modify conflict (not a deletion yet): it is kept the same way.
			if ( null !== $owner && isset( self::$leaving[ $owner ] ) ) {
				return __( 'Kept: this variation was removed together with its product, and removing products is not supported in this version yet. The variation stays with its product.', 'stagebridge' );
			}
			if ( self::converted( $owner ) ) {
				return $deleting
					? __( 'Kept: this variation\'s product is a different product type on the two sites, and product type conversion is not supported in this version. The variation stays with its product.', 'stagebridge' )
					: __( 'Left out: this variation\'s product is a different product type on the two sites, and product type conversion is not supported in this version.', 'stagebridge' );
			}
			if ( $deleting ) {
				return null;
			}
		}
		$planned = $this->planning['payloads'][ $local_key ] ?? null;
		if ( null === $planned ) {
			if ( get_post_type( (int) $local_key ) !== $this->post_type ) {
				return __( 'This product is left untouched: it is not a product StageBridge can copy.', 'stagebridge' );
			}
			$payload = $this->read( $local_key )['payload'];
		} else {
			$payload = $planned;
		}
		// The discovered payload already records an unsupported type.
		if ( isset( $payload['unsupported_type'] ) ) {
			/* translators: %s: WooCommerce product type slug. */
			return sprintf( __( 'Product type %s is not supported. The whole product is left untouched.', 'stagebridge' ), (string) $payload['unsupported_type'] );
		}
		// Relationships this site cannot read leave the whole product untouched.
		if ( isset( $payload['unsupported_reason'] ) ) {
			return (string) $payload['unsupported_reason'];
		}
		if ( self::TYPE === $this->type && self::converted( $this->site->references()->known( self::TYPE, $local_key ) ) ) {
			return __( 'This product is a different product type on the two sites. Product type conversion is not supported in this version: the product and its variations are left untouched. Change the type by hand on both sites to sync it again.', 'stagebridge' );
		}
		return null;
	}

	/** Whether the two sites' product shells discovered different types for a product in this plan.
	 *
	 * @param string|null $uuid Product UUID.
	 */
	private static function converted( ?string $uuid ): bool {
		return null !== $uuid && count( array_unique( self::$structures[ $uuid ] ?? array() ) ) > 1;
	}
	/** Apply a complete approved mask through the same selected writer.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Local key.
	 * @param array<string,mixed> $payload Values.
	 * @param string              $operation_id Operation ID.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		return $this->apply_fields( $uuid, $local_key, $payload, array_keys( $payload ), $operation_id );
	}
	/** Patch fresh CRUD, with no stock setters and no metadata replacement.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Local key.
	 * @param array<string,mixed> $payload Values.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Immutable operation ID.
	 * @throws \RuntimeException If runtime, SKU, references or product structure is unsafe.
	 * @throws \Throwable Whatever the write threw, after an unstarted creation intent was dropped.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		if ( array() === $fields ) {
			return $local_key ?? '';
		}
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		global $wpdb;
		// This only serializes StageBridge retries. It is deliberately not a stock guard.
		$lock     = 'stagebridge_wc_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $uuid ), 0, 40 );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connection-owned lock prevents duplicate CRUD creates after a coordinator timeout.
		if ( '1' !== (string) $acquired ) {
			throw new \RuntimeException( esc_html__( 'This product is still being saved by another StageBridge request. Retry after it finishes.', 'stagebridge' ) );
		}
		try {
			return $this->write_fields( $uuid, $local_key, $payload, $fields, $operation_id );
		} catch ( \Throwable $error ) {
			$this->forget_unstarted_creation( $uuid );
			throw $error;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Always release this connection's catalog retry lock.
		}
	}

	/**
	 * What already has the address a product needs, or null. A variation has none of its own.
	 *
	 * @param string              $uuid         UUID.
	 * @param string|null         $local_key    Key, null for a new one.
	 * @param array<string,mixed> $payload      Values.
	 * @param string              $operation_id Operation.
	 * @return array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool}|null
	 */
	public function taken_address( string $uuid, ?string $local_key, array $payload, string $operation_id ): ?array {
		if ( self::TYPE !== $this->type || ! is_string( $payload['slug'] ?? null ) || ! is_string( $payload['status'] ?? null ) ) {
			return null;
		}
		$own   = $local_key ?? $this->created_by_operation( $uuid, $operation_id );
		$found = \StageBridge\WordPress\AddressHolder::posts( $payload['slug'], $payload['status'], $this->post_type, 0, (int) $own );
		$uuids = array();
		foreach ( $found as $holder ) {
			$uuids[] = $this->site->references()->post_uuid( $holder->ID, false );
		}
		return array() === $found ? null : array(
			'uuids'        => $uuids,
			'fields'       => array( 'slug', 'status' ),
			'label'        => $found[0]->post_title,
			'slug'         => $payload['slug'],
			'address'      => urldecode( $payload['slug'] ),
			'needs_parent' => false,
			'meanwhile'    => array_merge( $payload, array( 'slug' => \StageBridge\WordPress\AddressHolder::free( $payload['slug'], $operation_id ) ) ),
		);
	}

	/** Write under the connection-owned retry lock.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Operation.
	 * @return string Destination key.
	 * @throws \RuntimeException If requirements, identity intent or SKU cannot be verified.
	 * @throws \InvalidArgumentException If a field or value is unsupported.
	 * @throws \StageBridge\Kernel\DestinationChanged If an interrupted draft was edited.
	 * @throws CatalogFailure If a person must act first (SKU collision, unreadable field).
	 */
	private function write_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		if ( ! Uuid::is_valid( $uuid ) || array_diff( $fields, $this->fields() ) || array_diff( array_keys( $payload ), $this->fields() ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Only the supported product fields can be copied. Inventory replacement is blocked.', 'stagebridge' ) );
		}
		if ( self::gone( $local_key, $this->post_type ) ) {
			$this->recreates( $payload, $fields );
			$local_key = null;
		}
		if ( ! $this->pending_only ) {
			$this->preflight( $local_key, $payload, $fields );
		}
		$waiting = $this->site->pending()->before_arrival( $uuid );
		global $wpdb;
		// The GUID is inserted atomically with the product row by WooCommerce CRUD.
		// A crash before identity/meta persistence is found by UUID, never ID or SKU.
		$guid        = 'urn:stagebridge:woocommerce:' . $uuid;
		$intent_name = self::CREATION_PREFIX . hash( 'sha256', $uuid );
		// A trashed product or variation being untrashed (undo of its removal) is no creation: no intent is recorded.
		$creating = null === $local_key || ( 'trash' !== get_post_status( (int) $local_key ) && null === $this->fingerprint( $local_key ) );
		$target   = Fingerprint::of( FieldSelection::values( $payload, $fields ) );
		$resuming = false;
		if ( $creating ) {
			$creation = array(
				'operation' => $operation_id,
				'target'    => $target,
			);
			$recorded = get_option( $intent_name );
			$resuming = is_array( $recorded ) && ( $recorded['operation'] ?? null ) === $operation_id && ( $recorded['target'] ?? null ) === $target;
			add_option( $intent_name, $creation, '', false );
			if ( ! $resuming && get_option( $intent_name ) !== $creation ) {
				$pending = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE guid = %s AND post_type = %s LIMIT 1', $wpdb->posts, $guid, $this->post_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A failed SKU preflight with no inserted product may safely be replanned.
				if ( null !== $pending || '' !== $wpdb->last_error || ( is_array( $recorded ) && is_int( $recorded['id'] ?? null ) && get_post_type( $recorded['id'] ) === $this->post_type ) ) {
					throw new \RuntimeException( esc_html__( 'An interrupted product creation needs review before it can be retried with different values.', 'stagebridge' ) );
				}
				update_option( $intent_name, $creation, false );
				if ( get_option( $intent_name ) !== $creation ) {
					throw new \RuntimeException( esc_html__( 'An interrupted product creation needs review before it can be retried with different values.', 'stagebridge' ) );
				}
			}
		}
		if ( null === $local_key ) {
			$intent = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE guid = %s AND post_type = %s LIMIT 1', $wpdb->posts, $guid, $this->post_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable UUID create intent.
			// WooCommerce replaces a new variation's GUID right after inserting it; the intent then holds its ID.
			if ( null === $intent && $resuming && is_int( $recorded['id'] ?? null ) && get_post_type( $recorded['id'] ) === $this->post_type ) {
				$intent = $recorded['id'];
			}
			$local_key = null === $intent ? null : (string) $intent;

			if ( null !== $local_key && ! $resuming && Fingerprint::of( FieldSelection::values( $this->export( $local_key ), $fields ) ) !== $target ) {
				throw new \RuntimeException( esc_html__( 'An interrupted product creation needs review before it can be retried with different values.', 'stagebridge' ) );
			}
		}
		if ( null !== $local_key && $resuming ) {
			clean_post_cache( (int) $local_key );
			if ( ! is_string( $recorded['fingerprint'] ?? null ) || $this->fingerprint( $local_key ) !== $recorded['fingerprint'] ) {
				throw new \StageBridge\Kernel\DestinationChanged( esc_html__( 'An interrupted product creation needs review because the draft changed after its creation intent was recorded.', 'stagebridge' ) );
			}
		}
		if ( null !== $local_key ) {
			$problem = $this->resource_requirement( $local_key, false );
			if ( null !== $problem ) {
				throw new \RuntimeException( esc_html( $problem ) );
			}
			clean_post_cache( (int) $local_key );
			// Exports only ignore waiting references whose target was deleted; drop them here.
			$this->relations->prune( (int) $local_key );
		}
		// Half made by an earlier job that failed before its stock was stored. It gets what every new product gets.
		$no_stock = ! $creating && ! self::stock_stored( (int) $local_key ) && self::is_unfinished( (int) $local_key, $guid, get_option( $intent_name ) );
		if ( ! $creating && ! $no_stock ) {
			// The kernel already checked this linked product against the approved review.
			delete_option( $intent_name );
		}
		// Undo of a removal brings a trashed variation back where it was (its ID, stock and order
		// links stay), but only right before saving, once every refusal below has passed.
		$untrash = null !== $local_key && 'trash' === get_post_status( (int) $local_key );
		$product = $this->product( null === $local_key ? 0 : (int) $local_key, null === $local_key ? $this->target_type( $payload ) : Catalog::product_type( (int) $local_key ) );
		if ( $this->pending_only ) {
			$fields = array_keys( $this->relations->pending( $product->get_id() ) );
			if ( ! $fields ) {
				$this->relations->save( $product->get_id(), array() );
				return (string) $product->get_id();
			}
			$payload = FieldSelection::values( $this->export( (string) $product->get_id() ), $fields );
		}
		// A field this site cannot take part in (UnsupportedFields) is never written.
		if ( null !== $local_key && array() !== array_intersect( $fields, array_keys( $this->unsupported_fields( $local_key ) ) ) ) {
			throw new CatalogFailure( esc_html__( 'A selected product field is stored in a format StageBridge does not recognise here. It was not changed.', 'stagebridge' ) );
		}
		$values = (array) $this->site->tokens()->detokenize( FieldSelection::values( $payload, $fields ) );
		if ( array_key_exists( 'sku', $values ) ) {
			$collision        = '' === (string) $values['sku'] ? 0 : wc_get_product_id_by_sku( (string) $values['sku'] );
			$stored_collision = '' === $values['sku'] ? null : $wpdb->get_var( $wpdb->prepare( 'SELECT m.post_id FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND m.post_id <> %d AND p.post_type IN (%s, %s) AND p.post_status <> %s LIMIT 1', $wpdb->postmeta, $wpdb->posts, '_sku', (string) $values['sku'], $product->get_id(), 'product', 'product_variation', 'trash' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A stale lookup must never conceal a conflicting SKU; trash does not count, as in WooCommerce's own SKU checks.
			if ( ( $collision && $collision !== $product->get_id() ) || null !== $stored_collision ) {
				throw new CatalogFailure( esc_html__( 'SKU collision: a different destination product already uses this SKU. No product was adopted or changed.', 'stagebridge' ) );
			}
		}
		foreach ( array_intersect( $fields, ProductRelations::FIELDS ) as $field ) {
			if ( ! array_key_exists( $field, $values ) ) {
				$values[ $field ] = null;
			}
		}
		( new ProductAttributes( $this->site ) )->patch( $product, $values );
		if ( $product instanceof \WC_Product_Variation && 0 === $product->get_id() ) {
			$product->set_parent_id( (int) $this->site->references()->local_post( (string) ( $values['parent'] ?? '' ) ) );
		}
		$pending    = $this->relations->patch( $product, $values );
		$unresolved = new Unresolved();
		foreach ( $fields as $field ) {
			$value = array_key_exists( $field, $values ) ? $values[ $field ] : ( 'pricing' === $field ? array() : '' );
			switch ( $field ) {
				case 'weight':
				case 'length':
				case 'width':
				case 'height':
					$setter = 'set_' . $field;
					$product->$setter( Catalog::decimal( (string) $value ) );
					break;
				case 'tax_status':
					if ( ! in_array( $value, array( 'taxable', 'shipping', 'none' ), true ) ) {
						throw new \InvalidArgumentException( esc_html__( 'This tax status is not supported.', 'stagebridge' ) );
					}
					$product->set_tax_status( (string) $value );
					break;
				case 'tax_class':
					if ( ! in_array( $value, $this->tax_classes(), true ) ) {
						throw new \InvalidArgumentException( esc_html__( 'Configure this tax class on the destination before copying products.', 'stagebridge' ) );
					}
					$product->set_tax_class( (string) $value );
					break;
				case 'title':
					$product->set_name( (string) $value );
					break;
				case 'description':
				case 'short_description':
					$content = $this->site->blocks()->import( (string) $value, $unresolved, 'description' === $field ? $product->get_description( 'edit' ) : $product->get_short_description( 'edit' ) );
					if ( 'description' === $field ) {
						$product->set_description( $content );
					} else {
						$product->set_short_description( $content );
					}
					break;
				case 'status':
					if ( ! in_array( $value, $this->statuses(), true ) ) {
						throw new \InvalidArgumentException( esc_html__( 'This product status is not supported.', 'stagebridge' ) );
					}
					$product->set_status( (string) $value );
					break;
				case 'slug':
					$product->set_slug( (string) $value );
					break;
				case 'menu_order':
					$product->set_menu_order( (int) $value );
					break;
				case 'date_created':
					$product->set_date_created( null === $value ? null : (int) $value );
					break;
				case 'sku':
					$product->set_sku( (string) $value );
					break;
				case 'pricing':
					$price = (array) $value;
					$product->set_regular_price( Catalog::decimal( (string) ( $price['regular'] ?? '' ) ) );
					$product->set_sale_price( Catalog::decimal( (string) ( $price['sale'] ?? '' ) ) );
					$product->set_date_on_sale_from( isset( $price['from'] ) ? (int) $price['from'] : null );
					$product->set_date_on_sale_to( isset( $price['to'] ) ? (int) $price['to'] : null );
					$product->set_price( $product->is_on_sale( 'edit' ) ? $product->get_sale_price( 'edit' ) : $product->get_regular_price( 'edit' ) );
					break;
			}
		}
		if ( $unresolved->all() ) {
			throw new \RuntimeException( esc_html__( 'Product content references resources that have not arrived. Copy those dependencies first and plan again.', 'stagebridge' ) );
		}
		if ( null === $local_key || $no_stock ) {
			// No initial saleable inventory without an explicit safe stock choice.
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 0 );
			$product->set_stock_status( 'outofstock' );
		}
		$tagged         = false;
		$new_product    = 0 === $product->get_id();
		$publish_status = null;
		if ( $new_product || $no_stock ) {
			// Stock metadata is initialized after the post row. Keep it unpublished
			// until zero stock and essential lookup storage have been saved.
			$hidden         = $product instanceof \WC_Product_Variation ? 'private' : 'draft';
			$publish_status = $no_stock || in_array( 'status', $fields, true ) ? $product->get_status( 'edit' ) : $hidden;
			$product->set_status( $hidden );
		}
		// A draft saved in the editor has no GMT date yet. WooCommerce dates every
		// product it creates, so keep the date floating as it is on the source.
		$floating      = in_array( 'date_created', $fields, true ) && array_key_exists( 'date_created', $payload ) && null === $payload['date_created'];
		$intent        = static function ( array $data ) use ( $guid, &$tagged, $floating ): array {
			if ( ! $tagged ) {
				$data['guid'] = $guid;
				$tagged       = true;
				if ( $floating ) {
					$data['post_date_gmt'] = '0000-00-00 00:00:00';
				}
			}
			return $data;
		};
		$record_intent = function ( int $id ) use ( $guid, $intent_name ): void {
			$record = get_option( $intent_name );
			if ( is_array( $record ) && ( get_post_field( 'guid', $id ) === $guid || ( $record['id'] ?? null ) === $id ) ) {
				$record['id']          = $id;
				$record['fingerprint'] = $this->fingerprint( (string) $id );
				update_option( $intent_name, $record, false );
			}
		};
		$record_saved  = static function ( $saved ) use ( $record_intent ): void {
			if ( $saved instanceof \WC_Product ) {
				$record_intent( $saved->get_id() );
			}
		};
		$filtered      = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		PersonChanges::pause();
		$new_data = $product instanceof \WC_Product_Variation ? 'woocommerce_new_product_variation_data' : 'woocommerce_new_product_data';
		if ( $new_product ) {
			add_filter( $new_data, $intent, PHP_INT_MAX );
		}
		if ( $creating ) {
			add_action( 'wp_insert_post', $record_intent, PHP_INT_MIN );
			add_action( 'woocommerce_new_product', $record_intent, PHP_INT_MIN );
			add_action( 'woocommerce_after_product_object_save', $record_saved, PHP_INT_MIN );
		}
		try {
			if ( $filtered ) {
				kses_remove_filters();
			}
			if ( $untrash ) {
				if ( ! wp_untrash_post( (int) $local_key ) instanceof \WP_Post ) {
					throw new CatalogFailure( esc_html__( 'WordPress could not take this variation out of the trash, so it was not restored. Nothing was written.', 'stagebridge' ) );
				}
				clean_post_cache( (int) $local_key );
				if ( ! in_array( 'status', $fields, true ) ) {
					// The loaded object still says trash; keep the status WordPress restored.
					$product->set_status( (string) get_post_status( (int) $local_key ) );
				}
			}
			$id = $product->save();
			if ( ! $id ) {
				throw new \RuntimeException( esc_html__( 'WooCommerce could not save this product.', 'stagebridge' ) );
			}
			if ( ( $new_product || $no_stock ) && ! self::stock_stored( $id ) ) {
				// Stopped before anything saves it once more: WooCommerce would then store its own defaults, a product
				// whose stock nobody counts, and the next job could not tell them from a person's choice.
				throw new \RuntimeException( esc_html__( 'WooCommerce could not save this product.', 'stagebridge' ) );
			}
			$this->relations->save( $id, $pending );
			if ( $creating ) {
				$record_intent( $id );
			}
			$this->site->references()->map( $uuid, $this->type, (string) $id );
			$this->repair( $id, in_array( 'pricing', $fields, true ) );
			if ( $new_product || $no_stock ) {
				$initialized    = $this->product( $id, Catalog::product_type( $id ) );
				$initial_fields = array_values( array_diff( $fields, array( 'status' ) ) );
				if ( ! $initialized->get_manage_stock( 'edit' ) || 0 !== $initialized->get_stock_quantity( 'edit' ) || 'outofstock' !== $initialized->get_stock_status( 'edit' ) || ! $this->verify_fields( (string) $id, $payload, $initial_fields ) ) {
					throw new \RuntimeException( esc_html__( 'WooCommerce could not save this product.', 'stagebridge' ) );
				}
			}
			if ( null !== $publish_status && 'draft' !== $publish_status ) {
				$ready = $this->product( $id, Catalog::product_type( $id ) );
				$ready->set_status( $publish_status );
				$ready->save();
				$this->repair( $id, in_array( 'pricing', $fields, true ) );
			}
			if ( $creating || $no_stock ) {
				delete_option( $intent_name );
			}
		} finally {
			if ( $new_product ) {
				remove_filter( $new_data, $intent, PHP_INT_MAX );
			}
			if ( $creating ) {
				remove_action( 'wp_insert_post', $record_intent, PHP_INT_MIN );
				remove_action( 'woocommerce_new_product', $record_intent, PHP_INT_MIN );
				remove_action( 'woocommerce_after_product_object_save', $record_saved, PHP_INT_MIN );
			}
			if ( $filtered ) {
				kses_init_filters();
			}
			PersonChanges::resume();
		}
		$this->site->pending()->resolve( $uuid, $waiting, \StageBridge\WordPress\PendingReferences::KIND_POST, (string) $id );
		return (string) $id;
	}

	/**
	 * Whether a product is one StageBridge began to make and never finished.
	 *
	 * @param int    $id     Product or variation.
	 * @param string $guid   GUID StageBridge gives a product it makes for this resource.
	 * @param mixed  $record Creation intent of this resource, false when there is none.
	 */
	private static function is_unfinished( int $id, string $guid, $record ): bool {
		return is_array( $record ) && ( ( $record['id'] ?? null ) === $id || get_post_field( 'guid', $id, 'raw' ) === $guid );
	}

	/**
	 * Whether a product holds everything about its stock. Any later save, as a person's, stores what is missing, and
	 * then their choice stays.
	 *
	 * @param int $id Product or variation.
	 */
	private static function stock_stored( int $id ): bool {
		return metadata_exists( 'post', $id, '_manage_stock' ) && metadata_exists( 'post', $id, '_stock' ) && metadata_exists( 'post', $id, '_stock_status' );
	}

	/**
	 * The product this create operation inserted: its row carries the UUID GUID and the
	 * recorded creation intent names this operation.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string {
		$record = get_option( self::CREATION_PREFIX . hash( 'sha256', $uuid ) );
		if ( ! is_array( $record ) || ( $record['operation'] ?? null ) !== $operation_id ) {
			return null;
		}
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE guid = %s AND post_type = %s LIMIT 1', $wpdb->posts, 'urn:stagebridge:woocommerce:' . $uuid, $this->post_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable UUID create intent.
		if ( null === $id && is_int( $record['id'] ?? null ) && get_post_type( $record['id'] ) === $this->post_type ) {
			// WooCommerce replaces a new variation's GUID right after inserting it; the intent then holds its ID.
			$id = $record['id'];
		}
		return null === $id ? null : (string) $id;
	}

	/** Register the scoped handoff as a pending handler.
	 *
	 * @param \StageBridge\WordPress\RewritesPending $handler Handler.
	 */
	public function register_pending( \StageBridge\WordPress\RewritesPending $handler ): void {
		$this->site->pending()->register( ProductRelations::KIND, $handler );
	}

	/** Rewrite only still-current waiting fields through destination CRUD.
	 *
	 * @param string $local_key Product key.
	 */
	public function rewrite_pending( string $local_key ): bool {
		if ( ! $this->manages( $local_key ) ) {
			return false;
		}
		$post = get_post( (int) $local_key );
		$uuid = $this->site->references()->post_uuid( (int) $local_key );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, $this->site->policy()->post_statuses(), true ) || null === $uuid || ! $this->running_site || null !== $this->resource_requirement( $local_key, false ) ) {
			return false;
		}
		$previous           = $this->pending_only;
		$this->pending_only = true;
		try {
			$this->apply_fields( $uuid, $local_key, array(), array_values( array_intersect( ProductRelations::FIELDS, $this->fields() ) ), Uuid::v4() );
		} finally {
			$this->pending_only = $previous;
		}
		return true;
	}
	/** Essential lookup and fresh CRUD verification, also on retries and recovery.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload Approved values.
	 * @param string[]            $fields Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		if ( $this->holds( $local_key, $payload, $fields, true ) ) {
			return true;
		}
		// An order can change stock and sales while the product is saved, after they were read for WooCommerce's lookup
		// row. Neither is ever part of what is copied: the row is made again from what the order stored, which stays.
		for ( $try = 0; $try < 3; $try++ ) {
			if ( ! $this->holds( $local_key, $payload, $fields, false ) ) {
				return false;
			}
			$this->refresh_lookup( (int) $local_key );
			$parent = 'product_variation' === $this->post_type ? (int) wp_get_post_parent_id( (int) $local_key ) : 0;
			if ( $parent > 0 ) {
				$this->refresh_lookup( $parent );
			}
			if ( $this->holds( $local_key, $payload, $fields, true ) ) {
				return true;
			}
		}
		// Orders come in all the time: the row may be behind them once more, and the next one renews it.
		return $this->holds( $local_key, $payload, $fields, false );
	}

	/** Whether the stored product and WooCommerce's lookup rows hold the selected fields.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload Approved values.
	 * @param string[]            $fields Mask.
	 * @param bool                $inventory Whether stock and sales in the rows must match the product too.
	 */
	private function holds( string $local_key, array $payload, array $fields, bool $inventory ): bool {
		clean_post_cache( (int) $local_key );
		if ( null !== $this->runtime_requirement() || Fingerprint::of( FieldSelection::values( $this->export( $local_key ), $fields ) ) !== Fingerprint::of( FieldSelection::values( $payload, $fields ) ) ) {
			return false;
		}
		$id      = (int) $local_key;
		$product = $this->product( $id, Catalog::product_type( $id ) );
		if ( ! $this->verify_attribute_lookup( $product instanceof \WC_Product_Variation ? $product->get_parent_id( 'edit' ) : $id ) ) {
			return false;
		}
		if ( $product instanceof \WC_Product_Variable ) {
			return $this->verify_parent( $id, $inventory ) && (string) ( $this->lookup( $id )['sku'] ?? '' ) === $product->get_sku( 'edit' );
		}
		if ( $product instanceof \WC_Product_Variation && ! $this->verify_parent( $product->get_parent_id( 'edit' ), $inventory ) ) {
			return false;
		}
		$price = $product->is_on_sale( 'edit' ) ? $product->get_sale_price( 'edit' ) : $product->get_regular_price( 'edit' );
		$row   = $this->lookup( $id );
		// Scheduled tasks can lag the clock. Compare a normalized in-memory sale
		// state only after checking that lookup and persisted effective price agree.
		$stored = Catalog::decimal( $product->get_price( 'edit' ) );
		$from   = $product->get_date_on_sale_from( 'edit' );
		$to     = $product->get_date_on_sale_to( 'edit' );
		$lagged = ( $from && $from->getTimestamp() <= time() && $product->is_on_sale( 'edit' ) && Catalog::decimal( $product->get_regular_price( 'edit' ) ) === $stored )
			|| ( $to && $to->getTimestamp() < time() && Catalog::decimal( $product->get_sale_price( 'edit' ) ) === $stored );
		if ( $lagged && null !== $row && (float) $row['min_price'] === (float) $stored && (float) $row['max_price'] === (float) $stored ) {
			$product->set_price( $price );
			$row['min_price'] = $price;
			$row['max_price'] = $price;
		}
		return null !== $row && (string) $row['sku'] === $product->get_sku( 'edit' ) && (float) $row['min_price'] === (float) $price && (float) $row['max_price'] === (float) $price && (float) $product->get_price( 'edit' ) === (float) $price && (string) $row['tax_status'] === $product->get_tax_status( 'edit' ) && (string) $row['tax_class'] === $product->get_tax_class( 'edit' )
			&& ( ! $inventory || ( (int) $row['total_sales'] === (int) $product->get_total_sales( 'edit' ) && (string) $row['stock_status'] === $product->get_stock_status( 'edit' ) && ( ! $product->get_manage_stock( 'edit' ) || (float) $row['stock_quantity'] === (float) $product->get_stock_quantity( 'edit' ) ) ) );
	}
	/** Product removal is unavailable in this version; a variation goes to the trash.
	 *
	 * The kernel already captured the recovery copy. WooCommerce trashes the
	 * variation through its own data store, so its ID, stock and the order
	 * lines that name it stay, and undo brings it back where it was; the
	 * product's price range, stock status and lookups are rebuilt at once.
	 *
	 * @param string $local_key Local key.
	 * @param string $operation_id Operation ID.
	 * @throws CatalogFailure When removal is unsupported.
	 * @throws \RuntimeException When the runtime is missing.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		if ( self::VARIATION_TYPE !== $this->type ) {
			throw new CatalogFailure( esc_html__( 'Removing products is not supported in this version yet', 'stagebridge' ) );
		}
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		$id = (int) $local_key;
		if ( null === $this->fingerprint( $local_key ) ) {
			return;
		}
		$parent   = (int) wp_get_post_parent_id( $id );
		$variable = $parent > 0 && 'variable' === Catalog::product_type( $parent );
		$status   = $variable ? self::derived_status( $parent ) : null;
		PersonChanges::pause();
		try {
			( new ContentVariation( $id ) )->delete( false );
			clean_post_cache( $id );
			if ( $variable ) {
				$this->follow_variations( $parent, $status );
				$this->repair( $parent );
			}
		} finally {
			PersonChanges::resume();
		}
	}

	/** Stock status WooCommerce works out for a variable product from its variations, null when the product counts its
	 * own stock or the database did not answer. Read as stored: WooCommerce's lookup rows can be behind an order.
	 *
	 * @param int $parent Variable product ID.
	 */
	private static function derived_status( int $parent ): ?string {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Current stock, never from a cache.
			$wpdb->prepare(
				"SELECT p.post_type AS type, m.meta_key AS name, m.meta_value AS value FROM %i p INNER JOIN %i m ON m.post_id = p.ID WHERE ( p.ID = %d AND m.meta_key = '_manage_stock' ) OR ( p.post_parent = %d AND p.post_type = 'product_variation' AND p.post_status IN ( 'publish', 'private' ) AND m.meta_key = '_stock_status' )",
				$wpdb->posts,
				$wpdb->postmeta,
				$parent,
				$parent
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}
		$found = array();
		foreach ( $rows as $row ) {
			if ( '_manage_stock' !== $row['name'] ) {
				$found[ (string) $row['value'] ] = true;
			} elseif ( 'yes' === $row['value'] ) {
				return null;
			}
		}
		foreach ( array( 'instock', 'onbackorder' ) as $status ) {
			if ( isset( $found[ $status ] ) ) {
				return $status;
			}
		}
		return 'outofstock';
	}

	/** Have a variable product follow the variations it has left, as when a person removes one. Only its stock status
	 * is saved, and only when it held what WooCommerce works out: another status was set by somebody and stays.
	 *
	 * @param int         $parent Variable product ID.
	 * @param string|null $before What derived_status() said before the removal.
	 */
	private function follow_variations( int $parent, ?string $before ): void {
		clean_post_cache( $parent );
		// An order can sell the last one of another variation meanwhile, so it is looked at again after each save.
		for ( $try = 0; null !== $before && $try < 3; $try++ ) {
			$now = self::derived_status( $parent );
			if ( null === $now || $now === $before || get_post_meta( $parent, '_stock_status', true ) !== $before ) {
				return;
			}
			$product = $this->product( $parent, 'variable' );
			$product->set_stock_status( $now );
			$product->save();
			clean_post_cache( $parent );
			$before = $now;
		}
	}

	/** Fields whose prerequisite was deleted on this source.
	 *
	 * @param array<string,mixed> $destination Destination portable values.
	 * @return list<string>
	 */
	public function deleted_relationship_fields( array $destination ): array {
		$fields = array();
		foreach ( array_intersect_key( $destination, array_fill_keys( ProductRelations::FIELDS, true ) ) as $field => $value ) {
			$refs = is_array( $value ) ? $value : array( $value );
			foreach ( $refs as $uuid ) {
				if ( is_string( $uuid ) && Uuid::is_valid( $uuid ) && $this->deleted_target( $uuid, in_array( $field, array( 'categories', 'tags', 'shipping_class' ), true ) ) ) {
					$fields[] = $field;
					break;
				}
			}
		}
		return $fields;
	}

	/** Whether a known target was deleted here, answered once per target while planning.
	 *
	 * @param string $uuid Target identity.
	 * @param bool   $term Whether the target is a term.
	 */
	private function deleted_target( string $uuid, bool $term ): bool {
		if ( null === $this->planning ) {
			return $this->site->references()->deleted_target( $uuid, $term );
		}
		if ( ! isset( $this->planning['deleted'][ $uuid ] ) ) {
			$this->planning['deleted'][ $uuid ] = $this->site->references()->deleted_target( $uuid, $term );
		}
		return $this->planning['deleted'][ $uuid ];
	}

	/** Destination-local before-image of each approved field, kept in protected recovery storage.
	 *
	 * Relationship fields keep their local assignments and waiting references;
	 * other fields keep their portable value.
	 *
	 * @param string   $local_key    Local key.
	 * @param string[] $fields       Approved mask.
	 * @param string   $operation_id Operation ID.
	 * @return array<string,int|string>
	 * @throws \RuntimeException If the relationships cannot be read.
	 */
	public function preserve_fields( string $local_key, array $fields, string $operation_id ): array {
		$relations = array_intersect( $fields, ProductRelations::FIELDS ) ? $this->relations->recovery( (int) $local_key ) : null;
		$export    = $this->export( $local_key );
		$values    = array();
		foreach ( $fields as $field ) {
			if ( null !== $relations && in_array( $field, ProductRelations::FIELDS, true ) ) {
				$values[ $field ] = array(
					'assignments' => $relations['assignments'][ $field ] ?? array(),
					'pending'     => $relations['pending'][ $field ] ?? null,
				);
			} else {
				$values[ $field ] = array( 'value' => $export[ $field ] ?? null );
			}
		}
		return RecoveryMaterial::encode( $values );
	}

	/** Restore selected fields; relationships come back from the protected destination assignments.
	 *
	 * @param string                   $uuid Identity.
	 * @param string|null              $local_key Destination key.
	 * @param array<string,mixed>      $payload Selected portable before-image.
	 * @param string[]                 $fields Mask.
	 * @param array<string,int|string> $material Checked recovery material.
	 * @param string                   $operation_id Operation.
	 * @throws \RuntimeException When protected relationship recovery material is missing.
	 */
	public function restore_fields( string $uuid, ?string $local_key, array $payload, array $fields, array $material, string $operation_id ): string {
		// Validate the material of every field before anything is written.
		$before = array();
		foreach ( $fields as $field ) {
			try {
				$entry = RecoveryMaterial::decode( $material, $field );
			} catch ( \UnexpectedValueException $error ) {
				throw new \RuntimeException( esc_html__( 'Product relationship recovery material is missing.', 'stagebridge' ) );
			}
			if ( in_array( $field, ProductRelations::FIELDS, true ) ) {
				if ( ! is_array( $entry ) || ! is_array( $entry['assignments'] ?? null ) || ! array_key_exists( 'pending', $entry ) ) {
					throw new \RuntimeException( esc_html__( 'Product relationship recovery material is missing.', 'stagebridge' ) );
				}
				$before[ $field ] = $entry;
			}
		}
		$payload = FieldSelection::values( $payload, $fields );
		if ( array() === $before ) {
			return $this->apply_fields( $uuid, $local_key, $payload, $fields, $operation_id );
		}
		foreach ( $before as $field => $entry ) {
			$refs = array();
			$gone = false;
			foreach ( $entry['assignments'] as $id ) {
				$ref = in_array( $field, array( 'categories', 'tags', 'shipping_class' ), true ) ? $this->site->references()->term_uuid( (int) $id ) : $this->site->references()->post_uuid( (int) $id );
				if ( null !== $ref ) {
					$refs[] = $ref;
				}
				$gone = $gone || null === $ref;
			}
			if ( $gone && ! is_array( $entry['pending'] ) ) {
				// A category that was deleted and made again since has another number: the copy itself names it.
				$refs = array_values( array_filter( (array) ( $payload[ $field ] ?? array() ), 'is_string' ) );
			}
			$payload[ $field ] = in_array( $field, array( 'shipping_class', 'featured_image' ), true ) ? ( $refs[0] ?? null ) : $refs;
		}
		$key     = $this->apply_fields( $uuid, $local_key, $payload, $fields, $operation_id );
		$pending = $this->relations->pending( (int) $key );
		foreach ( $before as $field => $entry ) {
			unset( $pending[ $field ] );
			if ( is_array( $entry['pending'] ) ) {
				$pending[ $field ] = array_values( array_map( 'strval', $entry['pending'] ) );
			}
		}
		$this->relations->save( (int) $key, $pending );
		return $key;
	}

	/** Before-image is stored inside the existing protected recovery payload, never job JSON.
	 *
	 * @param string $local_key Local key.
	 * @param string $operation_id Operation ID.
	 * @return array<string,int|string>
	 * @throws \RuntimeException If essential storage cannot be captured.
	 */
	public function preserve( string $local_key, string $operation_id ): array {
		$row = $this->lookup( (int) $local_key );
		if ( null === $row ) {
			throw new \RuntimeException( esc_html__( 'Product recovery could not capture the destination lookup row.', 'stagebridge' ) );
		}
		return array(
			'lookup_before'        => (string) wp_json_encode( $row ),
			'relationships_before' => (string) wp_json_encode( $this->relations->recovery( (int) $local_key ) ),
			'inventory_before'     => (string) wp_json_encode( array_values( self::inventory_of( (int) $local_key ) ) ),
		);
	}
	/** Per-product repair; never flush the site's cache or rewind an old lookup row.
	 *
	 * @param string[] $local_keys Changed keys.
	 */
	public function regenerate( array $local_keys ): void {
		if ( null !== $this->runtime_requirement() ) {
			return;
		}
		foreach ( $local_keys as $key ) {
			if ( null !== $this->fingerprint( $key ) ) {
				$this->repair( (int) $key );
			}
		}
	}
	/** Make WooCommerce's lookup row of a product again from what is stored now.
	 *
	 * @param int $id Product ID.
	 */
	private function refresh_lookup( int $id ): void {
		clean_post_cache( $id );
		wp_cache_delete( 'lookup_table', 'object_' . $id );
		\WC_Data_Store::load( 'product' )->refresh_product_lookup_table( $id );
	}

	/** Invalidate the affected row cache and refresh through the pinned public WooCommerce API.
	 *
	 * @param int  $id Product ID.
	 * @param bool $pricing Whether approved pricing needs sale-state repair.
	 */
	private function repair( int $id, bool $pricing = false ): void {
		clean_post_cache( $id );
		$product = $this->product( $id, Catalog::product_type( $id ) );
		// A half made one can hold its regular price without the price WooCommerce derives from it (_price).
		if ( ( $pricing || ! metadata_exists( 'post', $id, '_price' ) ) && ! $product instanceof \WC_Product_Variable ) {
			wc_apply_sale_state_for_product( $product, $product->is_on_sale( 'edit' ) ? 'start' : 'end' );
		}
		if ( $product instanceof \WC_Product_Variable ) {
			$this->sync_parent( $id );
		}
		$this->refresh_lookup( $id );
		$top = $id;
		if ( $product instanceof \WC_Product_Variation && $product->get_parent_id( 'edit' ) ) {
			// WooCommerce derives its product's prices and stock status from the variations.
			$top = $product->get_parent_id( 'edit' );
			$this->sync_parent( $top );
			$this->refresh_lookup( $top );
			wc_delete_product_transients( $top );
		}
		wc_delete_product_transients( $id );
		$this->refresh_attribute_lookup( $top );
	}

	/** Whether this site has the attribute filter lookup: WooCommerce maintains it whenever it exists, used for filtering or not. */
	private static function attribute_lookup_enabled(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_product_attributes_lookup';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Runtime schema check.
	}

	/** Rebuild the attribute filter rows of a product and its variations now, not in a scheduled action.
	 *
	 * @param int $id Simple or variable product ID.
	 * @throws \RuntimeException When WooCommerce reports a failed rebuild.
	 */
	private function refresh_attribute_lookup( int $id ): void {
		if ( ! self::attribute_lookup_enabled() || ! function_exists( 'wc_get_container' ) ) {
			return;
		}
		$lookup = wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore::class );
		$lookup->create_data_for_product( wc_get_product( $id ) );
		if ( $lookup->get_last_create_operation_failed() ) {
			throw new \RuntimeException( esc_html__( 'WooCommerce could not rebuild the attribute filter data of this product.', 'stagebridge' ) );
		}
	}

	/**
	 * Check a product's attribute filter rows against the saved product, the
	 * way WooCommerce builds them. Stock flags stay destination data.
	 * WooCommerce 11.3.0 and later keep no rows for a variation that is not published.
	 *
	 * @param int $id Simple or variable product ID.
	 */
	private function verify_attribute_lookup( int $id ): bool {
		if ( ! self::attribute_lookup_enabled() ) {
			return true;
		}
		global $wpdb;
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		$variations     = array();
		$published_only = defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '11.3.0-dev', '>=' );
		if ( $product instanceof \WC_Product_Variable ) {
			foreach ( $product->get_children() as $child ) {
				$variation = wc_get_product( $child );
				if ( $variation instanceof \WC_Product_Variation && ( ! $published_only || 'publish' === $variation->get_status( 'edit' ) ) ) {
					$variations[] = $variation;
				}
			}
		}
		$expected = array();
		foreach ( $product->get_attributes( 'edit' ) as $taxonomy => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_id() ) {
				continue;
			}
			$options = array_map( 'intval', $attribute->get_options() );
			if ( ! $product instanceof \WC_Product_Variable || ! $attribute->get_variation() ) {
				foreach ( $options as $term ) {
					$expected[] = implode( ':', array( $id, $id, $taxonomy, $term, 0 ) );
				}
				continue;
			}
			foreach ( $variations as $variation ) {
				$chosen = (string) ( $variation->get_attributes( 'edit' )[ $taxonomy ] ?? '' );
				$terms  = '' === $chosen ? $options : array( (int) AttributeTaxonomies::term_by_slug( (string) $taxonomy, $chosen ) );
				foreach ( $terms as $term ) {
					$expected[] = implode( ':', array( $variation->get_id(), $id, $taxonomy, $term, 1 ) );
				}
			}
		}
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, product_or_parent_id, taxonomy, term_id, is_variation_attribute FROM %i WHERE product_or_parent_id = %d', $wpdb->prefix . 'wc_product_attributes_lookup', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Essential derived storage must be read afresh.
		$actual = array();
		foreach ( (array) $rows as $row ) {
			$actual[] = implode( ':', array( (int) $row['product_id'], (int) $row['product_or_parent_id'], $row['taxonomy'], (int) $row['term_id'], (int) $row['is_variation_attribute'] ) );
		}
		sort( $expected, SORT_STRING );
		sort( $actual, SORT_STRING );
		return $expected === $actual;
	}

	/** Check a variable product's price range and lookup row against its variations.
	 *
	 * @param int  $id        Variable product ID.
	 * @param bool $inventory Whether stock and sales in the row must match the product too.
	 */
	private function verify_parent( int $id, bool $inventory ): bool {
		if ( 'variable' !== Catalog::product_type( $id ) ) {
			return false;
		}
		clean_post_cache( $id );
		$parent  = new ContentVariableProduct( $id );
		$row     = $this->lookup( $id );
		$prices  = $parent->get_variation_prices( false );
		$minimum = (float) ( $prices['price'] ? min( $prices['price'] ) : 0 );
		$maximum = (float) ( $prices['price'] ? max( $prices['price'] ) : 0 );
		return null !== $row && $minimum === (float) $row['min_price'] && $maximum === (float) $row['max_price'] && $minimum === (float) $parent->get_price( 'edit' )
			&& ( ! $inventory || ( (int) $row['total_sales'] === (int) $parent->get_total_sales( 'edit' ) && (string) $row['stock_status'] === $parent->get_stock_status( 'edit' ) ) );
	}

	/** Let WooCommerce derive a variable product's prices from its variations, never its stored inventory.
	 *
	 * @param int $id Variable product ID.
	 */
	private function sync_parent( int $id ): void {
		$parent = new ContentVariableProduct( $id );
		\WC_Product_Variable::sync( $parent, false );
		$parent->discard_inventory_changes();
		$parent->save();
	}

	/**
	 * Refusals a person can act on, read before anything is written: on the
	 * destination itself, and in a staging scope before the runtime call,
	 * so a pull shows the reason too.
	 *
	 * @param string|null         $local_key Destination key, null when creating.
	 * @param array<string,mixed> $payload   Selected values.
	 * @param string[]            $fields    Mask.
	 * @throws CatalogFailure When the write cannot be made.
	 */
	public function preflight( ?string $local_key, array $payload, array $fields ): void {
		if ( self::gone( $local_key, $this->post_type ) ) {
			$this->recreates( $payload, $fields );
			$local_key = null;
		}
		$values   = FieldSelection::values( $payload, $fields );
		$existing = null !== $local_key && get_post_type( (int) $local_key ) === $this->post_type ? (int) $local_key : 0;
		if ( self::VARIATION_TYPE === $this->type ) {
			$current = $existing > 0 ? (int) wp_get_post_parent_id( $existing ) : 0;
			$owner   = array_key_exists( 'parent', $values ) && is_string( $values['parent'] ) ? $this->site->references()->local_post( $values['parent'] ) : null;
			if ( 0 === $current && null === $owner ) {
				throw new CatalogFailure( esc_html__( 'This variation\'s product has not arrived on this site yet, or its "Product it belongs to" field was left out. Include the product, tick that field and plan again.', 'stagebridge' ) );
			}
			if ( null !== $owner && $current > 0 && $owner !== $current ) {
				throw new CatalogFailure( esc_html__( 'Moving a variation to another product is not supported. Nothing was written.', 'stagebridge' ) );
			}
			$parent = $current > 0 ? $current : (int) $owner;
			if ( 'variable' !== Catalog::product_type( $parent ) ) {
				throw new CatalogFailure( esc_html__( 'This variation\'s product is not a variable product on this site. Product type conversion is not supported in this version, so the variation is left out.', 'stagebridge' ) );
			}
		} elseif ( array_key_exists( 'product_type', $values ) || $existing > 0 ) {
			$target = (string) ( $values['product_type'] ?? Catalog::product_type( $existing ) );
			if ( ! in_array( $target, array( 'simple', 'variable' ), true ) || ( $existing > 0 && Catalog::product_type( $existing ) !== $target ) ) {
				throw new CatalogFailure( esc_html__( 'This product is a different product type on the two sites. Product type conversion is not supported in this version: the product and its variations are left untouched. Change the type by hand on both sites to sync it again.', 'stagebridge' ) );
			}
		}
		if ( ! ( new ProductAttributes( $this->site ) )->arrived( $values, self::VARIATION_TYPE === $this->type ) ) {
			ProductAttributes::missing();
		}
	}

	/** Whether a destination key names no post of this shell's type any more.
	 *
	 * @param string|null $local_key Destination key.
	 * @param string      $post_type Post type of the shell.
	 */
	private static function gone( ?string $local_key, string $post_type ): bool {
		return null !== $local_key && get_post_type( (int) $local_key ) !== $post_type;
	}

	/**
	 * The rule for a product or variation that is gone from this site.
	 *
	 * A missing variation is created again under the same identity only when
	 * the write carries every variation field and its product: undo of its
	 * removal after the trash was emptied, "Restore anyway" of a whole field
	 * checkpoint, or keeping the source on a modify versus delete conflict.
	 * Anything else, and any write to a product that is gone, is refused.
	 *
	 * @param array<string,mixed> $payload Selected values.
	 * @param string[]            $fields  Mask.
	 * @throws CatalogFailure When it may not be recreated.
	 */
	private function recreates( array $payload, array $fields ): void {
		if ( self::VARIATION_TYPE !== $this->type || array() !== array_diff( Catalog::VARIATION_FIELDS, $fields ) || ! is_string( $payload['parent'] ?? null ) ) {
			throw new CatalogFailure( esc_html__( 'This product or variation is no longer on this site, so it was not written. Nothing was changed.', 'stagebridge' ) );
		}
	}

	/**
	 * Drop a creation intent no product was inserted for, after a refusal.
	 *
	 * An intent is kept only while a post may exist for it (found by its
	 * GUID or the ID it recorded), so a crash after the insert still resumes
	 * safely and a refusal before it leaves nothing behind.
	 *
	 * @param string $uuid Identity.
	 */
	private function forget_unstarted_creation( string $uuid ): void {
		global $wpdb;
		$name     = self::CREATION_PREFIX . hash( 'sha256', $uuid );
		$recorded = get_option( $name );
		if ( ! is_array( $recorded ) || ( is_int( $recorded['id'] ?? null ) && false !== get_post_status( $recorded['id'] ) ) ) {
			return;
		}
		$inserted = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE guid = %s LIMIT 1', $wpdb->posts, 'urn:stagebridge:woocommerce:' . $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Durable UUID create intent.
		if ( null === $inserted && '' === $wpdb->last_error ) {
			delete_option( $name );
		}
	}

	/** Product type a new product is created as.
	 *
	 * @param array<string,mixed> $payload Selected values.
	 */
	private function target_type( array $payload ): string {
		if ( self::VARIATION_TYPE === $this->type ) {
			return 'variation';
		}
		return 'variable' === ( $payload['product_type'] ?? null ) ? 'variable' : 'simple';
	}

	/** Build the admitted CRUD class without inventory normalization on existing items.
	 *
	 * @param int    $id   Local ID, 0 for a new one.
	 * @param string $type Admitted type.
	 * @return \WC_Product
	 */
	private function product( int $id, string $type ) {
		if ( 'variable' === $type ) {
			return new ContentVariableProduct( $id );
		}
		if ( 'variation' === $type ) {
			return new ContentVariation( $id );
		}
		return new ContentProduct( $id );
	}

	/** Supported fields of this shell.
	 *
	 * @return list<string>
	 */
	private function fields(): array {
		return self::VARIATION_TYPE === $this->type ? Catalog::VARIATION_FIELDS : Catalog::FIELDS;
	}

	/** Tax classes; a variation may also follow its product ("parent").
	 *
	 * @return list<string>
	 */
	private function tax_classes(): array {
		return self::VARIATION_TYPE === $this->type ? array_merge( Catalog::tax_classes(), array( 'parent' ) ) : Catalog::tax_classes();
	}

	/** Statuses this shell writes: a variation is enabled (publish) or disabled (private).
	 *
	 * @return list<string>
	 */
	private function statuses(): array {
		return self::VARIATION_TYPE === $this->type ? array( 'publish', 'private' ) : $this->site->policy()->post_statuses();
	}

	/** Whether a key is a product or variation of this shell's post type.
	 *
	 * @param string $local_key Local key.
	 */
	public function manages( string $local_key ): bool {
		return ctype_digit( $local_key ) && get_post_type( (int) $local_key ) === $this->post_type;
	}
	/** Fresh derived row for verification and protected recovery.
	 *
	 * @param int $id Product ID.
	 * @return array<string,mixed>|null
	 */
	private function lookup( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d', $wpdb->prefix . 'wc_product_meta_lookup', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Essential derived storage must be read afresh.
		return is_array( $row ) ? $row : null;
	}
	/** UTC instant or an unset boundary.
	 *
	 * @param int    $id Product ID.
	 * @param string $key Date meta key.
	 */
	private function sale_date( int $id, string $key ): ?int {
		$value = get_post_meta( $id, $key, true );
		return '' === $value ? null : (int) $value;
	}

	/** Products and variations that are there while WooCommerce is off on live. They only read as absent and are left alone.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		return Catalog::active() || Catalog::runs() ? array() : \StageBridge\WordPress\UnregisteredTypes::posts( $local_keys, array( 'product', 'product_variation' ) );
	}

	/** Only a variation is ever removed. */
	public function keeps_unknown_fields(): bool {
		return self::VARIATION_TYPE === $this->type;
	}

	/** Whether Undo brings the variation back out of the trash.
	 *
	 * @param string $local_key Local key.
	 */
	public function keeps_row( string $local_key ): bool {
		return 'trash' === get_post_status( (int) $local_key ) && get_post_type( (int) $local_key ) === $this->post_type;
	}

	/** The stored fields StageBridge does not know, for the recovery copy of a removal.
	 *
	 * @param string $local_key Local key.
	 * @return list<array{0: string, 1: string|null}>
	 */
	public function unknown_fields( string $local_key ): array {
		return \StageBridge\WordPress\UnknownFields::read( 'post', (int) $local_key, array( '_thumbnail_id' ) );
	}

	/** WooCommerce fills its own fields of a new variation, and they can't be told from another plugin's: all of them stay.
	 *
	 * @param string                                 $local_key Local key.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $just_made Whether this very request made it.
	 */
	public function clear_unknown_fields( string $local_key, array $rows, bool $just_made ): bool {
		return true;
	}

	/** Put those the variation does not have back.
	 *
	 * @param string                                 $local_key Local key.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 */
	public function restore_unknown_fields( string $local_key, array $rows ): void {
		\StageBridge\WordPress\UnknownFields::write( 'post', (int) $local_key, $rows );
	}

	/** Stored stock values, in the order preserve() keeps them.
	 *
	 * @param int $id Product or variation ID.
	 * @return array<string, mixed>
	 */
	private static function inventory_of( int $id ): array {
		$values = array();
		foreach ( self::INVENTORY as $key ) {
			$values[ $key ] = get_post_meta( $id, $key, true );
		}
		return $values;
	}

	/** Give a variation Undo made again the stock it had when it was removed: nobody can have sold it since.
	 *
	 * Only over what making it wrote (none, out of stock). Any other value is a person's or a plugin's and stays. Once
	 * an attempt may have put the stock back, nothing is written over: a customer can have bought the last one since, or
	 * a person set it out of stock, which looks like what making it wrote.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $material  Recovery material of the removal.
	 * @param bool                 $again     Whether an earlier attempt may have stored it.
	 * @throws \RuntimeException When WooCommerce did not store it.
	 * @throws \Exception When a plugin stopped it after some of it was stored.
	 */
	public function restore_own_state( string $local_key, array $material, bool $again ): ?string {
		$check = __( 'It is back, but its stock could not be put back. Check its stock.', 'stagebridge' );
		$kept  = json_decode( (string) ( $material['inventory_before'] ?? '' ), true );
		if ( ! is_array( $kept ) || count( self::INVENTORY ) !== count( $kept ) || array_filter( $kept, 'is_array' ) || ! in_array( $kept[2], array( 'yes', 'no' ), true ) ) {
			return $check;
		}
		$id   = (int) $local_key;
		$kept = array_map( 'strval', array_combine( self::INVENTORY, $kept ) );
		clean_post_cache( $id );
		$found = array_map( 'strval', self::inventory_of( $id ) );
		if ( $again && $found !== $kept ) {
			return $check;
		}
		foreach ( $found as $key => $value ) {
			if ( $value !== $kept[ $key ] && self::NEW_INVENTORY[ $key ] !== $value ) {
				return __( 'It is back, but its stock was changed while the Undo ran, so it was left as it is. Check its stock.', 'stagebridge' );
			}
		}
		$stored = $found === $kept;
		$notes  = static function ( $meta, $post, $key ) use ( $id, &$stored ): void {
			$stored = $stored || ( (int) $post === $id && in_array( $key, self::INVENTORY, true ) );
		};
		add_action( 'updated_post_meta', $notes, PHP_INT_MIN, 3 );
		add_action( 'added_post_meta', $notes, PHP_INT_MIN, 3 );
		PersonChanges::pause();
		try {
			if ( $found !== $kept ) {
				$product = $this->product( $id, Catalog::product_type( $id ) );
				$product->set_manage_stock( 'yes' === $kept['_manage_stock'] );
				$product->set_stock_quantity( $kept['_stock'] );
				$product->set_backorders( $kept['_backorders'] );
				$product->set_stock_status( $kept['_stock_status'] );
				$product->save();
				clean_post_cache( $id );
				if ( array_map( 'strval', self::inventory_of( $id ) ) !== $kept ) {
					throw new \RuntimeException( 'WooCommerce did not store the stock.' );
				}
			}
			// Also after a stopped attempt. repair() keeps the stock status of the product the variation belongs to,
			// but here it has to follow, as it does when a person saves a variation.
			$this->repair( $id );
			$parent = (int) wp_get_post_parent_id( $id );
			if ( self::VARIATION_TYPE === $this->type && $parent > 0 ) {
				\WC_Product_Variable::sync( $parent );
				$this->refresh_lookup( $parent );
				wc_delete_product_transients( $parent );
			}
		} catch ( \Exception $e ) {
			if ( $stored || $again ) {
				throw $e;
			}
			return null;
		} finally {
			PersonChanges::resume();
			remove_action( 'updated_post_meta', $notes, PHP_INT_MIN );
			remove_action( 'added_post_meta', $notes, PHP_INT_MIN );
		}
		return '';
	}
}
