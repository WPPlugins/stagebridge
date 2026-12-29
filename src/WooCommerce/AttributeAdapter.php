<?php
/**
 * Global product attribute definitions.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\InvalidatesCaches;
use StageBridge\Kernel\Contracts\ResourceGuard;
use StageBridge\Kernel\Contracts\SaysWhyItStays;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * A definition (for example "Colour", taxonomy pa_colour, a row of the
 * woocommerce_attribute_taxonomies table) is one resource identified by its
 * UUID, never by its name or slug. Definitions both sites had when staging
 * was created get their identities then. One a person adds later is created
 * on the other site through wc_create_attribute(); when that site already
 * has an unrelated definition with the same slug, nothing is written and the
 * item fails with a note: it is never adopted. Writes run through
 * WooCommerce's own definition functions in the destination's runtime.
 * Removal is not supported in this version.
 *
 * Definitions and their terms change only when a person edits them
 * (WooCommerce never edits them by itself), so every field that differs
 * from the baseline counts as authored, as for WordPress terms.
 */
final class AttributeAdapter implements \StageBridge\Kernel\Contracts\KnowsUnregistered, \StageBridge\Kernel\Contracts\KeyedByRowId, SelectedFields, ResourceGuard, SaysWhyItStays, CreationData, ReviewLabels, InvalidatesCaches, \StageBridge\Contracts\CreatesScopedAdapter {
	public const TYPE = 'woocommerce_attribute';

	/** Portable fields of a definition. */
	public const FIELDS = array( 'label', 'slug', 'type', 'order_by', 'public' );

	/** Option name prefix of a creation intent, followed by the SHA-256 of the UUID. */
	public const INTENT_PREFIX = 'stagebridge_wc_attr_create_';

	/** Local services.
	 *
	 * @var LocalSite */
	private $site;
	/** Actual destination runtime, never a database scope.
	 *
	 * @var bool */
	private $running_site;

	/** Constructor.
	 *
	 * @param LocalSite $site Local services.
	 * @param bool      $running_site Actual plugin runtime, never a database scope.
	 */
	public function __construct( LocalSite $site, bool $running_site ) {
		$this->site         = $site;
		$this->running_site = $running_site;
	}

	/** Staging reads in the scope; writes go to staging's own WooCommerce.
	 *
	 * @param \StageBridge\Staging\StagingScope           $scope Staging database scope.
	 * @param \StageBridge\WordPress\AdapterRuntimeClient $runtime Staging runtime for this type.
	 */
	public function for_scope( \StageBridge\Staging\StagingScope $scope, \StageBridge\WordPress\AdapterRuntimeClient $runtime ): \StageBridge\Kernel\Contracts\ResourceAdapter {
		return new ScopedAttributeAdapter( $this, $scope, $runtime );
	}
	/** Resource type. */
	public function get_type(): string {
		return self::TYPE;
	}
	/** The local key is the ID of a row of WooCommerce's attribute definitions table. */
	public function id_space(): string {
		return 'woocommerce_attribute_taxonomies.attribute_id';
	}
	/** A definition is a resource of this type only. */
	public function owns_rows(): bool {
		return true;
	}
	/** Kind shown on review rows. */
	public function type_label(): string {
		return __( 'Product attribute', 'stagebridge' );
	}
	/** Review labels of the definition fields.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array {
		return array(
			'label'    => __( 'Name', 'stagebridge' ),
			'slug'     => __( 'Slug', 'stagebridge' ),
			'type'     => __( 'Type', 'stagebridge' ),
			'order_by' => __( 'Default sort order', 'stagebridge' ),
			'public'   => __( 'Archives enabled', 'stagebridge' ),
		);
	}
	/** Heading of the field checkboxes. */
	public function legend(): string {
		return __( 'Product attribute fields to copy', 'stagebridge' );
	}
	/** Fields merge independently. */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}
	/** WooCommerce active with its definition table; inactivity is never deletion evidence. */
	public function source_active(): bool {
		return self::admitted();
	}
	/** Raw definitions exist, even when WooCommerce is inactive. */
	public function has_creation_data(): bool {
		try {
			return array() !== AttributeTaxonomies::all();
		} catch ( CatalogFailure $error ) {
			return true;
		}
	}
	/** Site-local WooCommerce facts.
	 *
	 * @return array<string,string>
	 */
	public function platform(): array {
		return self::platform_of( __( 'WooCommerce product attributes', 'stagebridge' ), __( 'product attributes', 'stagebridge' ) );
	}
	/** Admit by stored format on both sites, never by version.
	 *
	 * @param array<string,string> $source Source platform.
	 */
	public function requirement( array $source ): ?string {
		return self::requirement_of( $source, $this->platform() );
	}
	/** Writes need the destination's own WooCommerce. */
	public function runtime_requirement(): ?string {
		return self::runtime_of( $this->running_site );
	}
	/** Definitions are understood field by field. */
	public function compatibility_tier(): string {
		return self::TIER_SEMANTIC;
	}
	/** Product notes cover attributes.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		return array();
	}
	/** No warnings.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return array();
	}
	/** WooCommerce clears its own definition caches when writing.
	 *
	 * @param string[] $local_keys Written keys.
	 */
	public function regenerate( array $local_keys ): void {
	}
	/** Another request may have written definitions.
	 *
	 * @param string $local_key Definition ID.
	 */
	public function invalidate( string $local_key ): void {
		AttributeTaxonomies::forget();
	}
	/** Readable name.
	 *
	 * @param string $local_key Local key.
	 */
	public function label( string $local_key ): string {
		$definition = ctype_digit( $local_key ) ? AttributeTaxonomies::by_id( (int) $local_key ) : null;
		/* translators: %s: attribute name, such as Colour. */
		return sprintf( __( 'Product attribute: %s', 'stagebridge' ), null === $definition ? $local_key : $definition['label'] );
	}
	/** Removal is not supported; anything else is.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $deleting Whether removing.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		return $deleting ? __( 'Removing product attributes is not supported in this version yet', 'stagebridge' ) : null;
	}
	/** Why it stays after an Undo. */
	public function stays_note(): string {
		return __( 'Stays: StageBridge does not remove product attributes. You can delete it yourself.', 'stagebridge' );
	}
	/** Every definition.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		// Each discovery reads this site's definitions afresh.
		AttributeTaxonomies::forget();
		if ( ! self::admitted() ) {
			return;
		}
		foreach ( AttributeTaxonomies::all() as $id => $definition ) {
			yield new DiscoveredResource( (string) $id, Fingerprint::of( self::payload( $definition ) ) );
		}
	}
	/** Current fingerprint.
	 *
	 * @param string $local_key Local key.
	 */
	public function fingerprint( string $local_key ): ?string {
		$definition = ctype_digit( $local_key ) ? AttributeTaxonomies::by_id( (int) $local_key ) : null;
		return null === $definition ? null : Fingerprint::of( self::payload( $definition ) );
	}
	/** Field fingerprints.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}
	/** Portable definition, empty when absent.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,mixed>
	 */
	public function export( string $local_key ): array {
		$definition = ctype_digit( $local_key ) ? AttributeTaxonomies::by_id( (int) $local_key ) : null;
		return null === $definition ? array() : self::payload( $definition );
	}
	/** Every differing field is a person's: WooCommerce never edits definitions by itself.
	 *
	 * @param string $local_key Local key.
	 * @param int    $since Baseline time.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array {
		return array_keys( $this->export( $local_key ) );
	}
	/** A complete write.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Existing key.
	 * @param array<string,mixed> $payload Definition.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		return $this->apply_fields( $uuid, $local_key, $payload, array_keys( $payload ), $operation_id );
	}

	/**
	 * Create or patch through WooCommerce. A slug already used by an
	 * unrelated definition is a collision, never an adoption.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Existing key.
	 * @param array<string,mixed> $payload Selected values.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Operation.
	 * @throws \RuntimeException When the runtime is missing.
	 * @throws \InvalidArgumentException When a field is not a definition field.
	 * @throws CatalogFailure When the slug collides or WooCommerce refuses.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		if ( ! Uuid::is_valid( $uuid ) || array_diff( $fields, self::FIELDS ) || array_diff( array_keys( $payload ), self::FIELDS ) ) {
			throw new \InvalidArgumentException( 'Only product attribute definition fields can be copied.' );
		}
		// Writes read the definitions afresh.
		AttributeTaxonomies::forget();
		$intent = self::INTENT_PREFIX . hash( 'sha256', $uuid );
		if ( null === $local_key || null === AttributeTaxonomies::by_id( (int) $local_key ) ) {
			$local_key = $this->created( $intent, $operation_id );
		}
		$current = null === $local_key ? array() : $this->export( $local_key );
		if ( null === $local_key && array() !== array_diff( self::FIELDS, $fields ) ) {
			throw new CatalogFailure( esc_html__( 'A new product attribute needs all of its fields. Tick every field of this attribute and plan again.', 'stagebridge' ) );
		}
		$values = array_merge( $current, FieldSelection::values( $payload, $fields ) );
		$slug   = (string) ( $values['slug'] ?? '' );
		if ( '' === $slug || 1 !== preg_match( '/^[a-z0-9_-]{1,28}$/D', $slug ) || '' === (string) ( $values['label'] ?? '' ) ) {
			throw new CatalogFailure( esc_html__( 'This product attribute has a name or slug WooCommerce cannot store. Nothing was written.', 'stagebridge' ) );
		}
		$existing = AttributeTaxonomies::by_taxonomy( AttributeTaxonomies::taxonomy( $slug ) );
		if ( null !== $existing && (string) $existing['id'] !== $local_key ) {
			throw new CatalogFailure( esc_html__( 'A different product attribute with the same slug already exists on this site. StageBridge never merges attributes by slug: rename one of them and plan again. Nothing was written.', 'stagebridge' ) );
		}
		$args = array(
			'name'         => (string) $values['label'],
			'slug'         => $slug,
			'type'         => (string) ( $values['type'] ?? 'select' ),
			'order_by'     => (string) ( $values['order_by'] ?? 'menu_order' ),
			'has_archives' => ! empty( $values['public'] ),
		);
		PersonChanges::pause();
		try {
			if ( null === $local_key ) {
				add_option( $intent, array( 'operation' => $operation_id ), '', false );
				$record = static function ( $id ) use ( $intent, $operation_id ): void {
					update_option(
						$intent,
						array(
							'operation' => $operation_id,
							'id'        => (int) $id,
						),
						false
					);
				};
				add_action( 'woocommerce_attribute_added', $record, PHP_INT_MIN );
				try {
					$result = wc_create_attribute( $args );
				} finally {
					remove_action( 'woocommerce_attribute_added', $record, PHP_INT_MIN );
				}
			} else {
				$result = wc_update_attribute( (int) $local_key, $args );
			}
			AttributeTaxonomies::invalidate();
			if ( $result instanceof \WP_Error ) {
				throw new CatalogFailure( esc_html__( 'WooCommerce refused this product attribute. Nothing was written.', 'stagebridge' ) );
			}
			$key = (string) $result;
			$this->site->references()->map( $uuid, self::TYPE, $key );
			delete_option( $intent );
			AttributeTaxonomies::register( AttributeTaxonomies::taxonomy( $slug ) );
		} finally {
			PersonChanges::resume();
		}
		return $key;
	}

	/** Fresh read of the selected fields.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload Approved values.
	 * @param string[]            $fields Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		AttributeTaxonomies::forget();
		$current = $this->export( $local_key );
		return array() !== $current && Fingerprint::of( FieldSelection::values( $current, $fields ) ) === Fingerprint::of( FieldSelection::values( $payload, $fields ) );
	}

	/** Removal is unavailable in this version.
	 *
	 * @param string $local_key Local key.
	 * @param string $operation_id Operation.
	 * @throws CatalogFailure Always.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		throw new CatalogFailure( esc_html__( 'Removing product attributes is not supported in this version yet', 'stagebridge' ) );
	}

	/** Definition an interrupted attempt of this operation created, if any.
	 *
	 * @param string $intent Intent option.
	 * @param string $operation_id Operation.
	 */
	private function created( string $intent, string $operation_id ): ?string {
		$recorded = get_option( $intent );
		if ( ! is_array( $recorded ) || ( $recorded['operation'] ?? null ) !== $operation_id || empty( $recorded['id'] ) ) {
			return null;
		}
		return null === AttributeTaxonomies::by_id( (int) $recorded['id'] ) ? null : (string) $recorded['id'];
	}

	/** Portable payload of a definition row.
	 *
	 * @param array{id:int,slug:string,label:string,type:string,order_by:string,public:int} $definition Row.
	 * @return array<string,mixed>
	 */
	private static function payload( array $definition ): array {
		return array(
			'label'    => $definition['label'],
			'order_by' => $definition['order_by'],
			'public'   => 1 === $definition['public'],
			'slug'     => $definition['slug'],
			'type'     => $definition['type'],
		);
	}

	/** Local definition of an identity, never by name.
	 *
	 * @param LocalSite $site Local services.
	 * @param string    $uuid Definition UUID.
	 * @return array{id:int,slug:string,label:string,type:string,order_by:string,public:int}|null
	 */
	public static function local( LocalSite $site, string $uuid ): ?array {
		if ( ! Uuid::is_valid( $uuid ) ) {
			return null;
		}
		$id = AttributeIdentities::local( $site->references(), self::TYPE, $uuid );
		return null === $id ? null : AttributeTaxonomies::by_id( $id );
	}

	/** WooCommerce is active here and its definition table exists. */
	public static function admitted(): bool {
		return Catalog::active() && AttributeTaxonomies::exists();
	}

	/**
	 * Platform facts shared by definitions and their terms.
	 *
	 * @param string $name Resource name for the recreate note.
	 * @param string $noun Resource noun for the recreate note.
	 * @return array<string,string>
	 */
	public static function platform_of( string $name, string $noun ): array {
		return array(
			'plugin'        => 'woocommerce',
			'name'          => 'WooCommerce',
			'resource_name' => $name,
			'resource_noun' => $noun,
			// Information only; never an admission gate.
			'version'       => (string) get_option( 'woocommerce_version', '' ),
			'active'        => Catalog::active() ? 'yes' : 'no',
			'attributes'    => Catalog::active() && AttributeTaxonomies::exists() ? 'recognised' : 'missing',
		);
	}

	/**
	 * Both sites active with the definition table; versions are information only.
	 *
	 * @param array<string,string> $source Source platform.
	 * @param array<string,string> $to     Destination platform.
	 */
	public static function requirement_of( array $source, array $to ): ?string {
		if ( 'yes' !== ( $source['active'] ?? '' ) || 'yes' !== ( $to['active'] ?? '' ) ) {
			return __( 'Product attributes are not copied: WooCommerce must be active on both sites. Complete activation separately and plan again.', 'stagebridge' );
		}
		if ( 'recognised' !== ( $source['attributes'] ?? '' ) || 'recognised' !== ( $to['attributes'] ?? '' ) ) {
			return __( 'WooCommerce must install its product attribute table on both sites before product attributes can be copied.', 'stagebridge' );
		}
		return null;
	}

	/**
	 * A destination-owned request with WooCommerce's definition functions loaded.
	 *
	 * @param bool $running_site Actual plugin runtime.
	 */
	public static function runtime_of( bool $running_site ): ?string {
		if ( ! $running_site || ! Catalog::active() || ! defined( 'WC_VERSION' ) || ! function_exists( 'wc_create_attribute' ) ) {
			return __( 'Product attributes require a destination-owned WordPress request with WooCommerce active. Nothing was written.', 'stagebridge' );
		}
		return AttributeTaxonomies::exists() ? null : __( 'WooCommerce must install its product attribute table on both sites before product attributes can be copied.', 'stagebridge' );
	}

	/** Attributes that are there while WooCommerce is off on live. They only read as absent and are left alone.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		return Catalog::active() || Catalog::runs() ? array() : AttributeTaxonomies::present( $local_keys, false );
	}
}
