<?php
/**
 * Terms of global product attributes.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\ChangedWhileStopped;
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
use StageBridge\WordPress\Adapters\TermRecords;
use StageBridge\WordPress\CharacterForms;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * A term such as "Blue" of pa_colour. Its definition travels as a UUID, so
 * different definition IDs or slugs on the two sites never matter, and a term
 * whose definition has not arrived is refused before anything is written.
 * A term is never adopted by its name or slug: one that collides with an
 * unrelated term of the same attribute fails with a note. Reads work without
 * the taxonomy being registered in the running request. The generic term
 * adapter never manages pa_ taxonomies (Module). Removal is not supported in
 * this version.
 *
 * Fields: attribute (definition UUID), name, slug, description and order
 * (WooCommerce's custom term order). Counts and other term meta stay local.
 */
final class AttributeTermAdapter implements \StageBridge\Kernel\Contracts\KnowsUnregistered, \StageBridge\Kernel\Contracts\KeyedByRowId, SelectedFields, ResourceGuard, SaysWhyItStays, CreationData, \StageBridge\Kernel\Contracts\FindsOwnCreation, ReviewLabels, InvalidatesCaches, \StageBridge\Contracts\CreatesScopedAdapter {
	public const TYPE = 'woocommerce_attribute_term';

	/** Portable fields of a term. */
	public const FIELDS = array( 'attribute', 'name', 'slug', 'description', 'order' );

	/** Option name prefix of a creation intent, followed by the SHA-256 of the UUID. */
	public const INTENT_PREFIX = 'stagebridge_wc_term_create_';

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
	/** The local key is a term ID. */
	public function id_space(): string {
		return \StageBridge\Kernel\IdSpaces::TERMS;
	}
	/** A attribute term is a resource of this type only. */
	public function owns_rows(): bool {
		return true;
	}
	/** Kind shown on review rows. */
	public function type_label(): string {
		return __( 'Product attribute term', 'stagebridge' );
	}
	/** Review labels of the term fields.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array {
		return array(
			'attribute'   => __( 'Attribute it belongs to', 'stagebridge' ),
			'name'        => __( 'Name', 'stagebridge' ),
			'slug'        => __( 'Slug', 'stagebridge' ),
			'description' => __( 'Description', 'stagebridge' ),
			'order'       => __( 'Custom order', 'stagebridge' ),
		);
	}
	/** Heading of the field checkboxes. */
	public function legend(): string {
		return __( 'Product attribute term fields to copy', 'stagebridge' );
	}
	/** Fields merge independently. */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}
	/** Inactivity is never deletion evidence. */
	public function source_active(): bool {
		return AttributeAdapter::admitted();
	}
	/** Raw terms exist, even when WooCommerce is inactive. */
	public function has_creation_data(): bool {
		try {
			return array() !== AttributeTaxonomies::term_ids();
		} catch ( CatalogFailure $error ) {
			return true;
		}
	}
	/** Site-local WooCommerce facts.
	 *
	 * @return array<string,string>
	 */
	public function platform(): array {
		return AttributeAdapter::platform_of( __( 'WooCommerce product attribute terms', 'stagebridge' ), __( 'product attribute terms', 'stagebridge' ) );
	}
	/** Same admission as definitions.
	 *
	 * @param array<string,string> $source Source platform.
	 */
	public function requirement( array $source ): ?string {
		return AttributeAdapter::requirement_of( $source, $this->platform() );
	}
	/** Writes need the destination's own WooCommerce. */
	public function runtime_requirement(): ?string {
		return AttributeAdapter::runtime_of( $this->running_site );
	}
	/** Terms are understood field by field. */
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
	/** Term caches are cleared when writing.
	 *
	 * @param string[] $local_keys Written keys.
	 */
	public function regenerate( array $local_keys ): void {
	}
	/** Another request may have written this term or a definition.
	 *
	 * @param string $local_key Term ID.
	 */
	public function invalidate( string $local_key ): void {
		AttributeTaxonomies::forget();
		if ( ctype_digit( $local_key ) ) {
			clean_term_cache( (int) $local_key, '', false );
			wp_cache_delete( $local_key, 'term_meta' );
		}
	}
	/** Readable name.
	 *
	 * @param string $local_key Local key.
	 */
	public function label( string $local_key ): string {
		$term       = $this->load( $local_key );
		$definition = null === $term ? null : AttributeTaxonomies::by_taxonomy( $term->taxonomy );
		/* translators: 1: attribute name, such as Colour, 2: term name, such as Blue. */
		return null === $term ? $local_key : sprintf( __( 'Attribute term: %1$s: %2$s', 'stagebridge' ), null === $definition ? $term->taxonomy : $definition['label'], $term->name );
	}
	/** Removal is not supported.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $deleting Whether removing.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		return $deleting ? __( 'Removing product attribute terms is not supported in this version yet', 'stagebridge' ) : null;
	}
	/** Why it stays after an Undo. */
	public function stays_note(): string {
		return __( 'Stays: StageBridge does not remove product attribute terms. You can delete it yourself.', 'stagebridge' );
	}
	/** Every term of every definition, read without registered taxonomies.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		// Each discovery reads this site's definitions afresh.
		AttributeTaxonomies::forget();
		if ( ! AttributeAdapter::admitted() ) {
			return;
		}
		$ids = AttributeTaxonomies::term_ids();
		\StageBridge\WordPress\PostCaches::load_meta( 'term', $ids );
		foreach ( $ids as $id ) {
			$payload = $this->export( (string) $id );
			if ( array() !== $payload ) {
				yield new DiscoveredResource( (string) $id, Fingerprint::of( $payload ) );
			}
		}
	}
	/** Current fingerprint.
	 *
	 * @param string $local_key Local key.
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->export( $local_key );
		return array() === $payload ? null : Fingerprint::of( $payload );
	}
	/** Field fingerprints.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}
	/** Portable term, empty when absent.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,mixed>
	 */
	public function export( string $local_key ): array {
		$term       = $this->load( $local_key );
		$definition = null === $term ? null : AttributeTaxonomies::by_taxonomy( $term->taxonomy );
		if ( null === $term || null === $definition ) {
			return array();
		}
		$references = $this->site->references();
		$attribute  = $references->known( AttributeAdapter::TYPE, (string) $definition['id'] );
		if ( null === $attribute ) {
			$attribute = Uuid::v4();
			$references->map( $attribute, AttributeAdapter::TYPE, (string) $definition['id'] );
		}
		$order = get_term_meta( $term->term_id, 'order', true );
		return array(
			'attribute'   => $attribute,
			'description' => $term->description,
			'name'        => $term->name,
			'order'       => '' === $order || false === $order ? null : (int) $order,
			'slug'        => $term->slug,
		);
	}
	/** Every differing field is a person's: WooCommerce never edits terms by itself.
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
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Payload.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		return $this->apply_fields( $uuid, $local_key, $payload, array_keys( $payload ), $operation_id );
	}
	/**
	 * Create or patch the term in its definition's taxonomy, only in the destination's runtime.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Selected values.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Operation.
	 * @throws \RuntimeException When the runtime is missing.
	 * @throws \InvalidArgumentException When a field is not a term field.
	 * @throws CatalogFailure When the definition is missing or the term collides.
	 * @throws ChangedWhileStopped When a person changed the term an attempt that died had made.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		if ( ! Uuid::is_valid( $uuid ) || array_diff( $fields, self::FIELDS ) || array_diff( array_keys( $payload ), self::FIELDS ) ) {
			throw new \InvalidArgumentException( 'Only product attribute term fields can be copied.' );
		}
		// Writes read the definitions afresh.
		AttributeTaxonomies::forget();
		$intent = self::INTENT_PREFIX . hash( 'sha256', $uuid );
		$began  = false;
		if ( null === $local_key || null === $this->load( $local_key ) ) {
			$local_key = $this->created( $intent, $operation_id );
			$began     = null !== $local_key;
		}
		if ( null === $local_key && array() !== array_diff( self::FIELDS, $fields ) ) {
			throw new CatalogFailure( esc_html__( 'A new product attribute term needs all of its fields. Tick every field of this term and plan again.', 'stagebridge' ) );
		}
		$values     = array_merge( null === $local_key ? array() : $this->export( $local_key ), FieldSelection::values( $payload, $fields ) );
		$definition = AttributeAdapter::local( $this->site, (string) ( $values['attribute'] ?? '' ) );
		if ( null === $definition ) {
			throw new CatalogFailure( esc_html__( 'The product attribute this term belongs to has not arrived on this site yet. Include the attribute in the deployment and plan again.', 'stagebridge' ) );
		}
		$taxonomy = AttributeTaxonomies::taxonomy( $definition['slug'] );
		$existing = null === $local_key ? null : $this->load( $local_key );
		if ( null !== $existing && $existing->taxonomy !== $taxonomy ) {
			throw new CatalogFailure( esc_html__( 'A product attribute term cannot move to another attribute. Nothing was written.', 'stagebridge' ) );
		}
		if ( $began && null !== $existing && ! self::as_made( $this->export( (string) $local_key ), $values ) ) {
			throw ChangedWhileStopped::now();
		}
		AttributeTaxonomies::register( $taxonomy );
		$name  = (string) ( $values['name'] ?? '' );
		$args  = array(
			'slug'        => (string) ( $values['slug'] ?? '' ),
			'description' => (string) ( $values['description'] ?? '' ),
		);
		$texts = array(
			'name'        => $name,
			'description' => $args['description'],
		);
		// Our own check: WordPress would accept a second term with the same name in this taxonomy.
		foreach ( array( AttributeTaxonomies::term_by_slug( $taxonomy, $args['slug'] ), AttributeTaxonomies::term_by_name( $taxonomy, $name ) ) as $other ) {
			if ( null !== $other && ( null === $existing || $other !== $existing->term_id ) ) {
				throw new CatalogFailure( esc_html__( 'A different term with the same name or slug already exists in this product attribute here. StageBridge never merges terms by name or slug: rename one of them and plan again. Nothing was written.', 'stagebridge' ) );
			}
		}
		PersonChanges::pause();
		try {
			if ( null === $existing ) {
				add_option( $intent, array( 'operation' => $operation_id ), '', false );
				$result = TermRecords::while_named(
					$operation_id,
					$taxonomy,
					static function () use ( $name, $taxonomy, $args, $texts ) {
						return CharacterForms::kept(
							$texts,
							static function () use ( $name, $taxonomy, $args ) {
								return wp_insert_term( wp_slash( $name ), $taxonomy, wp_slash( $args ) );
							}
						);
					},
					static function ( int $id ) use ( $intent, $operation_id ): void {
						self::note_made( $intent, $operation_id, $id );
					}
				);
			} else {
				$result = CharacterForms::kept(
					$texts,
					static function () use ( $existing, $taxonomy, $args, $texts ) {
						return wp_update_term( $existing->term_id, $taxonomy, wp_slash( array_merge( $args, $texts ) ) );
					}
				);
			}
			if ( ! is_array( $result ) ) {
				throw new CatalogFailure( esc_html__( 'WordPress refused this product attribute term, for example because another term of the attribute has the same name. Nothing was written.', 'stagebridge' ) );
			}
			$id = (int) $result['term_id'];
			if ( isset( $values['order'] ) ) {
				update_term_meta( $id, 'order', (int) $values['order'] );
			} else {
				delete_term_meta( $id, 'order' );
			}
			$this->site->references()->map( $uuid, self::TYPE, (string) $id );
			delete_option( $intent );
		} finally {
			PersonChanges::resume();
		}
		clean_term_cache( $id, $taxonomy );
		return (string) $id;
	}
	/** Fresh read of the selected fields.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload Approved values.
	 * @param string[]            $fields Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		$this->invalidate( $local_key );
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
		throw new CatalogFailure( esc_html__( 'Removing product attribute terms is not supported in this version yet', 'stagebridge' ) );
	}

	/** Local term of an identity, never by name or slug.
	 *
	 * @param LocalSite $site Local services.
	 * @param string    $uuid Term UUID.
	 */
	public static function local( LocalSite $site, string $uuid ): ?\WP_Term {
		if ( ! Uuid::is_valid( $uuid ) ) {
			return null;
		}
		$id = AttributeIdentities::local( $site->references(), self::TYPE, $uuid );
		return null === $id ? null : AttributeTaxonomies::term( $id );
	}

	/** A term of a definition here, even when its taxonomy is not registered in this request.
	 *
	 * @param string $local_key Term ID.
	 */
	private function load( string $local_key ): ?\WP_Term {
		if ( '' === $local_key || ! ctype_digit( $local_key ) ) {
			return null;
		}
		return AttributeTaxonomies::term( (int) $local_key );
	}

	/**
	 * Whether a half made term still is as the attempt that died left it. Its rows were written in full as it was made.
	 * Its order came later, WooCommerce starts a term at 0.
	 *
	 * @param array<string,mixed> $now    Payload now.
	 * @param array<string,mixed> $target Payload written.
	 */
	private static function as_made( array $now, array $target ): bool {
		return (string) ( $target['name'] ?? '' ) === $now['name']
			&& sanitize_title( (string) ( $target['slug'] ?? '' ) ) === $now['slug']
			&& (string) ( $target['description'] ?? '' ) === $now['description']
			&& in_array( $now['order'], array( null, 0, $target['order'] ?? null ), true );
	}

	/**
	 * The term a create of this operation made that did not finish, or null.
	 *
	 * @param string $uuid         Term UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string {
		return $this->created( self::INTENT_PREFIX . hash( 'sha256', $uuid ), $operation_id );
	}

	/** Term an interrupted attempt of this operation created, if any.
	 *
	 * The intent is stored before the term and gets its ID right after. When the request died between the two, the
	 * row of the term still names the operation. A term anyone else made never does.
	 *
	 * @param string $intent Intent option.
	 * @param string $operation_id Operation.
	 * @throws \RuntimeException When the database does not answer.
	 */
	private function created( string $intent, string $operation_id ): ?string {
		global $wpdb;
		$recorded = get_option( $intent );
		if ( ! is_array( $recorded ) || ( $recorded['operation'] ?? null ) !== $operation_id ) {
			return null;
		}
		$id = (int) ( $recorded['id'] ?? 0 );
		if ( 0 === $id ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE t.term_group = %d ORDER BY t.term_id DESC LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, TermRecords::group_of( $operation_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read as stored, past every term query filter.
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( sprintf( 'Could not look for the attribute term of operation %1$s: %2$s', $operation_id, $wpdb->last_error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
		$term = 0 === $id ? null : $this->load( (string) $id );
		if ( null === $term ) {
			return null;
		}
		if ( TermRecords::group_of( $operation_id ) === (int) $term->term_group ) {
			self::note_made( $intent, $operation_id, $id );
		}
		return (string) $id;
	}

	/**
	 * Note the term an operation made, and give its row the 0 WordPress writes in the column that named the operation.
	 *
	 * @param string $intent       Intent option.
	 * @param string $operation_id Operation.
	 * @param int    $id           Term ID.
	 */
	private static function note_made( string $intent, string $operation_id, int $id ): void {
		global $wpdb;
		update_option(
			$intent,
			array(
				'operation' => $operation_id,
				'id'        => $id,
			),
			false
		);
		$wpdb->update( $wpdb->terms, array( 'term_group' => 0 ), array( 'term_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The column as WordPress fills it.
		// Also while a plugin has cache invalidation suspended: wp_update_term() writes the cached value back.
		wp_cache_delete( (string) $id, 'terms' );
		clean_term_cache( $id );
	}

	/** Attribute terms that are there while WooCommerce is off on live. They only read as absent and are left alone.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		return Catalog::active() || Catalog::runs() ? array() : AttributeTaxonomies::present( $local_keys, true );
	}
}
