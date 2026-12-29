<?php
/**
 * Advanced Custom Fields values of a post.
 *
 * @package StageBridge
 */

namespace StageBridge\Acf;

use StageBridge\Contracts\CreatesScopedAdapter;
use StageBridge\Kernel\Contracts\AdoptsExistingResources;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\InvalidatesCaches;
use StageBridge\Kernel\Contracts\KeepsPostsPerSite;
use StageBridge\Kernel\Contracts\KeyedByRowId;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\ReadsAsStored;
use StageBridge\Kernel\Contracts\ReadsCreateTarget;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Contracts\UnsupportedFields;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\IdSpaces;
use StageBridge\Kernel\RecoveryMaterial;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\Adapters\DiscoveryUnreadable;
use StageBridge\WordPress\Adapters\IdReferences;
use StageBridge\WordPress\Adapters\MissingRuleTarget;
use StageBridge\WordPress\BlockReferences;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\KeepsManagedPosts;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\ManagedPosts;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\StagingValues;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * The custom fields a person fills in on a post, page, custom post or product: an overlay of its owner.
 *
 * ACF keeps a value as two post meta entries, the value under the field's name and the field's key under the
 * same name with an underscore in front. Only such pairs are read and written, so every other post meta stays
 * as it is. A repeater, a flexible content field or a group is one field here with all that is in it.
 *
 * What a value means comes from its field's definition (Definitions). Images, files, posts and terms travel as
 * references. A field stays as it is on both sites, and the review says why, when nothing on a site defines it,
 * when it holds a password or the name of a secret, when it names a user, or when it names an item StageBridge
 * does not copy (UnsupportedFields). A field deleted from a post by code is not deleted on the other site: ACF's
 * own editor empties a field and never deletes it.
 *
 * Values are plain post meta, so staging's are written in its database scope like any post's.
 *
 * Read in ACF 6.8.13: includes/acf-value-functions.php and includes/acf-meta-functions.php.
 */
final class ValuesAdapter implements \StageBridge\Kernel\Contracts\KnowsUnregistered, KeyedByRowId, SelectedFields, OverlayAdapter, UnsupportedFields, AdoptsExistingResources, PagesDiscovery, InvalidatesCaches, CreatesScopedAdapter, CreationData, ReviewLabels, KeepsPostsPerSite, ReadsAsStored, ReadsCreateTarget, RestoresSelectedFields {

	use KeepsManagedPosts;

	public const TYPE = 'acf_values';

	/** Payload field with the owner. No ACF field name holds an "@". */
	private const OWNER = '@post';

	private const NAMESPACE_UUID = '5b2f3c1e-6d0a-4c7e-9a53-1c8f0f6f2e47';

	/** Resource types of the posts whose fields travel. */
	private const OWNERS = array( 'post', 'woocommerce_product' );

	private const PAGE = 100;

	/**
	 * Site services.
	 *
	 * @var LocalSite
	 */
	private $site;

	/**
	 * Field definitions.
	 *
	 * @var Definitions
	 */
	private $definitions;

	/**
	 * IDs in values.
	 *
	 * @var IdReferences
	 */
	private $ids;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site Site services.
	 */
	public function __construct( LocalSite $site ) {
		$this->site        = $site;
		$this->definitions = new Definitions();
		$this->ids         = new IdReferences( $site );
	}

	/**
	 * Every read and write of staging's values runs in its database scope.
	 *
	 * @param StagingScope         $scope   Scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime, unused.
	 */
	public function for_scope( StagingScope $scope, AdapterRuntimeClient $runtime ): ResourceAdapter {
		unset( $runtime );
		return new ScopedValuesAdapter( $this, $scope );
	}

	/**
	 * Overlay identity.
	 *
	 * @param string $owner Owner UUID.
	 */
	public static function uuid( string $owner ): string {
		return Uuid::derive( self::NAMESPACE_UUID, $owner );
	}

	/** Resource type. */
	public function get_type(): string {
		return self::TYPE;
	}

	/** The local key is the ID of the post the values belong to. */
	public function id_space(): string {
		return IdSpaces::POSTS;
	}

	/** They belong to a post, which is a resource of another type. */
	public function owns_rows(): bool {
		return false;
	}

	/** Fields merge independently. */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/** Field with the owner's UUID. */
	public function owner_field(): string {
		return self::OWNER;
	}

	/**
	 * Owner's identity here.
	 *
	 * @param string $local_key Post ID.
	 */
	public function owner_uuid( string $local_key ): ?string {
		return ctype_digit( $local_key ) ? $this->site->references()->post_uuid( (int) $local_key, false ) : null;
	}

	/** Whether ACF is on. */
	public function source_active(): bool {
		return FieldGroupAdapter::active();
	}

	/**
	 * ACF must be on here too.
	 *
	 * @param array<string, string> $source Platform of the source.
	 */
	public function requirement( array $source ): ?string {
		unset( $source );
		return $this->runtime_requirement();
	}

	/** Values are plain post meta: no more than ACF being on is needed. */
	public function runtime_requirement(): ?string {
		return FieldGroupAdapter::active() ? null : __( 'ACF field values are not copied, because Advanced Custom Fields is not switched on on the receiving site. Switch it on there, then check again.', 'stagebridge' );
	}

	/**
	 * ACF on this site.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array {
		return array(
			'plugin'        => 'advanced-custom-fields',
			'name'          => 'Advanced Custom Fields',
			'resource_name' => __( 'ACF field values', 'stagebridge' ),
			'resource_noun' => __( 'ACF field values', 'stagebridge' ),
			'version'       => '',
			'active'        => FieldGroupAdapter::active() ? 'yes' : 'no',
		);
	}

	/** Fields and what they name are understood. */
	public function compatibility_tier(): string {
		return self::TIER_STRUCTURAL;
	}

	/**
	 * What stays on each site.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		return array( __( 'ACF fields of posts, pages and products are copied. Fields of categories, users, comments, media and options pages stay as they are on each site.', 'stagebridge' ) );
	}

	/**
	 * Notes about one post are given field by field (unsupported_fields()).
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return array();
	}

	/**
	 * Name of the row.
	 *
	 * @param string $local_key Post ID.
	 */
	public function label( string $local_key ): string {
		$post = get_post( (int) $local_key );
		/* translators: %s: page or post title. */
		return sprintf( __( 'Custom fields: %s', 'stagebridge' ), $post instanceof \WP_Post && '' !== $post->post_title ? $post->post_title : $local_key );
	}

	/** Kind of the rows. */
	public function type_label(): string {
		return __( 'ACF field values', 'stagebridge' );
	}

	/**
	 * A field is shown by the name its group gives it.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array( self::OWNER => __( 'Page or post', 'stagebridge' ) );
	}

	/** Heading of the field checkboxes. */
	public function legend(): string {
		return __( 'Custom fields to copy', 'stagebridge' );
	}

	/** Whether any post holds an ACF value. */
	public function has_creation_data(): bool {
		return array() !== $this->owners( 0, 1 );
	}

	/**
	 * Drop cached metadata another request filled.
	 *
	 * @param string $local_key Post ID.
	 */
	public function invalidate( string $local_key ): void {
		clean_post_cache( (int) $local_key );
	}

	/**
	 * IDs of posts that hold a field key in their meta, ascending.
	 *
	 * @param int $after Only IDs above.
	 * @param int $limit Most to return.
	 * @return list<int>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	private function owners( int $after, int $limit ): array {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Discovery reads current state.
			$wpdb->prepare(
				'SELECT DISTINCT post_id FROM %i WHERE post_id > %d AND meta_key LIKE %s AND meta_value LIKE %s ORDER BY post_id LIMIT %d',
				$wpdb->postmeta,
				$after,
				$wpdb->esc_like( '_' ) . '%',
				$wpdb->esc_like( 'field_' ) . '%',
				$limit
			)
		);
		if ( '' !== $wpdb->last_error ) {
			throw new DiscoveryUnreadable( self::TYPE, (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		return array_map( 'intval', $ids );
	}

	/** Large sites page their discovery. */
	public function pages_discovery(): bool {
		return true;
	}

	/**
	 * Posts with values, their identities recorded before a page compares the sites.
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		$keys = array();
		$last = 0;
		if ( ! $this->source_active() ) {
			return $keys;
		}
		do {
			$ids   = $this->owners( $last, 500 );
			$count = count( $ids );
			_prime_post_caches( $ids, false, false );
			$derived = array();
			foreach ( $ids as $id ) {
				$last  = $id;
				$owner = $this->eligible( (string) $id ) ? $this->site->references()->post_uuid( $id ) : null;
				if ( null !== $owner ) {
					$derived[ $id ] = self::uuid( $owner );
				}
			}
			$this->site->references()->map_derived( self::TYPE, $derived );
			PostCaches::forget( $ids );
			$keys = array_merge( $keys, array_map( 'strval', array_keys( $derived ) ) );
		} while ( 500 === $count );
		return $keys;
	}

	/**
	 * Every post with values.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->discover_keys( $this->discovery_keys() );
	}

	/**
	 * Fingerprints of these posts' values.
	 *
	 * @param string[] $keys Post IDs.
	 * @return iterable<DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		if ( ! $this->source_active() ) {
			return;
		}
		foreach ( array_chunk( array_map( 'intval', $keys ), self::PAGE ) as $chunk ) {
			PostCaches::load_posts( $chunk, false );
			foreach ( $chunk as $id ) {
				$hash = $this->fingerprint( (string) $id );
				if ( null !== $hash ) {
					yield new DiscoveredResource( (string) $id, $hash );
				}
			}
			PostCaches::forget( $chunk );
		}
	}

	/**
	 * Which of these posts discover() yields.
	 *
	 * @param string[] $keys Post IDs.
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		$found = array();
		foreach ( $this->discover_keys( $keys ) as $resource ) {
			$found[] = $resource->local_key();
		}
		return $found;
	}

	/**
	 * Match key of each post's values: the owner's own identity, which both sites share already.
	 *
	 * @return array<int|string, string>
	 */
	public function adoption_keys(): array {
		$keys = array();
		foreach ( $this->discovery_keys() as $id ) {
			$keys[ $id ] = 'owner|' . (string) $this->owner_uuid( $id );
		}
		return $keys;
	}

	/**
	 * Values are never what a reference names.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function identity_in_use( string $uuid ): bool {
		return false;
	}

	/**
	 * Whether a post is one whose values travel.
	 *
	 * @param string $key Post ID.
	 */
	private function eligible( string $key ): bool {
		$post = ctype_digit( $key ) ? get_post( (int) $key ) : null;
		return $post instanceof \WP_Post && ! ManagedPosts::covers( $post ) && in_array( $this->site->references()->post_resource_type( $post ), self::OWNERS, true );
	}

	/**
	 * Meta entries that make up ACF values of a post, grouped by the field a person sees.
	 *
	 * @param int $id Post ID.
	 * @return array<string, array<string, array{value: mixed, key: string, field: array{key: string, type: string, name: string, parent: string}|null}>> Entries by meta key, by field.
	 */
	private function stored( int $id ): array {
		$meta  = StagingValues::raw( $id );
		$pairs = array();
		foreach ( $meta as $name => $values ) {
			$name = (string) $name;
			$key  = $meta[ '_' . $name ][0] ?? null;
			// A key that names itself ("_x" with "__x") is found under its own name.
			if ( ! is_string( $key ) || 1 !== preg_match( '/^field_[A-Za-z0-9_\-]+$/D', $key ) || ! is_array( $values ) || ! array_key_exists( 0, $values ) || 0 === strpos( $name, '_stagebridge' ) ) {
				continue;
			}
			$pairs[ $name ] = array(
				'value' => StagingValues::read( $values[0] ),
				'key'   => $key,
				'field' => $this->definitions->get( $key ),
			);
		}
		ksort( $pairs, SORT_STRING );
		$groups = array();
		foreach ( $pairs as $name => $pair ) {
			$name  = (string) $name;
			$field = $name;
			if ( null !== $pair['field'] ) {
				$top = $this->definitions->top( $pair['field'] )['key'];
				if ( $top !== $pair['field']['key'] ) {
					// The longest entry of the field that holds it whose name this one starts with.
					$field = '';
					foreach ( $pairs as $other => $holder ) {
						$other = (string) $other;
						if ( null !== $holder['field'] && $top === $holder['field']['key'] && 0 === strpos( $name, $other . '_' ) && strlen( $other ) > strlen( $field ) ) {
							$field = $other;
						}
					}
					$field = '' === $field ? $name : $field;
				}
			}
			$groups[ $field ][ $name ] = $pair;
		}
		return $groups;
	}

	/**
	 * Hash of the values as this site stores them, whatever their field groups say they are.
	 *
	 * @param string $local_key Post ID.
	 */
	public function stored_state( string $local_key ): ?string {
		$entries = array();
		foreach ( $this->eligible( $local_key ) ? $this->stored( (int) $local_key ) : array() as $group ) {
			foreach ( $group as $name => $entry ) {
				$entries[] = array( (string) $name, $entry['key'], maybe_serialize( $entry['value'] ) );
			}
		}
		sort( $entries );
		return array() === $entries ? null : Fingerprint::value( wp_json_encode( $entries, JSON_PARTIAL_OUTPUT_ON_ERROR ) );
	}

	/**
	 * Portable values, and notes on the fields that stay.
	 *
	 * @param int $id Post ID.
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function read( int $id ): array {
		$payload = array();
		$notes   = array();
		foreach ( $this->stored( $id ) as $field => $entries ) {
			$field  = (string) $field;
			$values = array();
			$note   = null;
			foreach ( $entries as $name => $entry ) {
				$note = $note ?? $this->refusal( (string) $name, $entry );
				if ( null === $note ) {
					$values[ (string) $name ] = array(
						'field' => $entry['key'],
						'value' => $this->export_value( $entry['value'], (string) ( $entry['field']['type'] ?? '' ) ),
					);
				}
			}
			if ( null === $note && IdReferences::has_local( $values ) ) {
				$note = __( 'it names something StageBridge does not copy', 'stagebridge' );
			}
			if ( null !== $note ) {
				/* translators: 1: field name, 2: page or post title, 3: reason. */
				$notes[ $field ]   = sprintf( __( 'The custom field %1$s of “%2$s” stays as it is on each site, because %3$s.', 'stagebridge' ), $field, get_the_title( $id ), $note );
				$payload[ $field ] = array( 'unsupported' => Fingerprint::value( wp_json_encode( array_column( $entries, 'value' ) ) ) );
				continue;
			}
			$payload[ $field ] = $values;
		}
		return array( $payload, $notes );
	}

	/**
	 * Why a value stays on its site, or null.
	 *
	 * @param string                                                                                                       $name  Meta key.
	 * @param array{value: mixed, key: string, field: array{key: string, type: string, name: string, parent: string}|null} $entry Entry.
	 */
	private function refusal( string $name, array $entry ): ?string {
		if ( null === $entry['field'] ) {
			return __( 'no field group on one of the sites describes it', 'stagebridge' );
		}
		if ( 'password' === $entry['field']['type'] || ContentPolicy::is_secret_field( $name ) || ( is_string( $entry['value'] ) && ContentPolicy::is_credential_string( $entry['value'] ) ) ) {
			return __( 'it looks like a password or key', 'stagebridge' );
		}
		if ( 'user' === $entry['field']['type'] && ! empty( $entry['value'] ) ) {
			return __( 'it names a user, and users are not copied', 'stagebridge' );
		}
		return Portable::is_portable( $entry['value'] ) ? null : __( 'its value cannot be read safely', 'stagebridge' );
	}

	/**
	 * A stored value with its IDs as references.
	 *
	 * @param mixed  $value Value.
	 * @param string $type  Field type.
	 * @return mixed
	 */
	private function export_value( $value, string $type ) {
		if ( 'wysiwyg' === $type && is_string( $value ) ) {
			return $this->site->blocks()->export( $value );
		}
		if ( 'icon_picker' === $type && is_array( $value ) && 'media_library' === ( $value['type'] ?? '' ) && IdReferences::is_id( $value['value'] ?? null ) ) {
			$value['value'] = $this->portable( $value['value'], false );
			return $value;
		}
		$term = in_array( $type, Definitions::TERMS, true );
		if ( ! $term && ! in_array( $type, Definitions::POSTS, true ) ) {
			return $value;
		}
		if ( ! is_array( $value ) ) {
			return IdReferences::is_id( $value ) ? $this->portable( $value, $term ) : $value;
		}
		$list = array();
		foreach ( $value as $item ) {
			// A page link can hold the address of an archive among its pages.
			$item = IdReferences::is_id( $item ) ? $this->portable( $item, $term ) : $item;
			if ( '' !== $item ) {
				$list[] = $item;
			}
		}
		return array( 'list' => $list );
	}

	/**
	 * One ID as a reference. One whose item is gone reads as what is written for it: nothing.
	 *
	 * @param mixed $id   ID.
	 * @param bool  $term Whether it is a term.
	 * @return array{refs: list<string>}|string
	 */
	private function portable( $id, bool $term ) {
		$refs = $this->ids->export( $id, $term );
		return array() === $refs ? '' : array( 'refs' => $refs );
	}

	/**
	 * A portable value with this site's IDs, stored as ACF stores them: as text.
	 *
	 * @param mixed      $value      Payload value.
	 * @param string     $type       Field type.
	 * @param Unresolved $unresolved Collects references in text that are not here.
	 * @return mixed
	 * @throws \RuntimeException When an item the field names is not on this site, or the field is of another kind here.
	 */
	private function import_value( $value, string $type, Unresolved $unresolved ) {
		$names = in_array( $type, Definitions::POSTS, true ) || in_array( $type, Definitions::TERMS, true );
		$refs  = is_array( $value ) && ( is_array( $value['list'] ?? null ) || is_array( $value['refs'] ?? null ) );
		if ( $names ? IdReferences::is_id( $value ) || ( is_array( $value ) && ! $refs ) : $refs || ( 'icon_picker' !== $type && IdReferences::has_marker( $value ) )
			|| ( 'wysiwyg' !== $type && is_string( $value ) && false !== strpos( $value, BlockReferences::marker( '' ) ) ) ) {
			throw new \RuntimeException( esc_html__( 'A custom field was not copied, because it is of another type on this site. Copy its field group first, then check again.', 'stagebridge' ) );
		}
		if ( 'wysiwyg' === $type && is_string( $value ) ) {
			return $this->site->blocks()->import( $value, $unresolved );
		}
		if ( 'icon_picker' === $type && is_array( $value ) && is_array( $value['value'] ?? null ) ) {
			$value['value'] = $this->local( $value['value'] );
			return $value;
		}
		if ( ! is_array( $value ) || ( ! in_array( $type, Definitions::POSTS, true ) && ! in_array( $type, Definitions::TERMS, true ) ) ) {
			return $value;
		}
		if ( ! isset( $value['list'] ) || ! is_array( $value['list'] ) ) {
			return $this->local( $value );
		}
		$list = array();
		foreach ( $value['list'] as $item ) {
			$item = is_array( $item ) ? $this->local( $item ) : $item;
			if ( '' !== $item ) {
				$list[] = $item;
			}
		}
		return $list;
	}

	/**
	 * This site's ID of an exported one, empty when it named nothing any more.
	 *
	 * @param array<mixed> $value Value with references.
	 */
	private function local( array $value ): string {
		$ids = $this->ids->import( $value['refs'] ?? array() );
		return array() === $ids ? '' : (string) $ids[0];
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, mixed>
	 */
	public function export( string $local_key ): array {
		if ( ! $this->eligible( $local_key ) ) {
			return array();
		}
		$fields = $this->read( (int) $local_key )[0];
		if ( array() === $fields ) {
			return array();
		}
		return array( self::OWNER => $this->site->references()->post_uuid( (int) $local_key ) ) + (array) $this->site->tokens()->tokenize( $fields );
	}

	/**
	 * Fingerprint, null for a post without values.
	 *
	 * @param string $local_key Post ID.
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->export( $local_key );
		return array() === $payload ? null : Fingerprint::of( $payload );
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}

	/**
	 * Every value on a post is what a person entered there.
	 *
	 * @param string $local_key Post ID.
	 * @param int    $since     Baseline time.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array {
		return array_map( 'strval', array_keys( $this->field_fingerprints( $local_key ) ) );
	}

	/**
	 * Fields that stay as they are, with the reason.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, string>
	 */
	public function unsupported_fields( string $local_key ): array {
		return $this->eligible( $local_key ) ? $this->read( (int) $local_key )[1] : array();
	}

	/**
	 * The values on the post a create writes to. Only posts that hold values are listed at the check, so the first ones
	 * a person entered since would be written over, or taken off by Undo.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		$owner = $payload[ self::OWNER ] ?? null;
		$id    = is_string( $owner ) && Uuid::is_valid( $owner ) ? $this->site->references()->local_post( $owner ) : null;
		if ( null === $id ) {
			return null;
		}
		PostCaches::read_again( $this, (string) $id );
		$here = $this->export( (string) $id );
		return array() === $here ? null : array(
			'key'         => (string) $id,
			'fingerprint' => Fingerprint::of( $here ),
		);
	}

	/**
	 * Write every field of a payload, and take off the others, except those that stay.
	 *
	 * @param string               $uuid         UUID.
	 * @param string|null          $local_key    Post ID.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$here   = null === $local_key ? array() : array_keys( $this->field_fingerprints( $local_key ) );
		$fields = array_unique( array_map( 'strval', array_merge( array_keys( $payload ), $here ) ) );
		$keep   = null === $local_key ? array() : array_keys( $this->unsupported_fields( $local_key ) );
		foreach ( $payload as $field => $value ) {
			if ( self::is_unsupported( $value ) ) {
				$keep[] = (string) $field;
			}
		}
		return $this->apply_fields( $uuid, $local_key, $payload, array_values( array_diff( $fields, array_map( 'strval', $keep ) ) ), $operation_id );
	}

	/**
	 * Whether a payload field only marks a value that stays on its site.
	 *
	 * @param mixed $value Payload field.
	 */
	private static function is_unsupported( $value ): bool {
		return is_array( $value ) && array( 'unsupported' ) === array_keys( $value ) && is_string( $value['unsupported'] );
	}

	/**
	 * Write the approved fields, each whole. What they name is matched first, so nothing is written when it is not here.
	 *
	 * @param string               $uuid         UUID.
	 * @param string|null          $local_key    Post ID.
	 * @param array<string, mixed> $payload      Values.
	 * @param string[]             $fields       Fields to write, absent ones to take off.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When the post is not here, a field stays as it is, or it names something not here.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		$owner = $payload[ self::OWNER ] ?? null;
		if ( ! is_string( $owner ) ) {
			$owner = null === $local_key ? null : $this->owner_uuid( $local_key );
		}
		$id = is_string( $owner ) && self::uuid( $owner ) === $uuid ? $this->site->references()->local_post( $owner ) : null;
		if ( null === $id || ! $this->eligible( (string) $id ) || ( null !== $local_key && (string) $id !== $local_key ) ) {
			throw new \RuntimeException( esc_html__( 'The page or post these custom fields belong to is not on this site yet. Copy it first, then check again.', 'stagebridge' ) );
		}
		$stored = $this->stored( $id );
		$stay   = $this->read( $id )[1];
		$writes = array();
		foreach ( $fields as $field ) {
			$field = (string) $field;
			if ( self::OWNER === $field ) {
				continue;
			}
			$value = $payload[ $field ] ?? array();
			if ( isset( $stay[ $field ] ) || self::is_unsupported( $value ) ) {
				throw new \RuntimeException( esc_html( $stay[ $field ] ?? __( 'A custom field that stays on its site was selected. Nothing was changed.', 'stagebridge' ) ) );
			}
			$writes[ $field ] = $this->local_entries( (array) $this->site->tokens()->detokenize( $value ) );
		}
		$this->save( $id, $stored, $writes );
		$this->site->references()->map( $uuid, self::TYPE, (string) $id );
		return (string) $id;
	}

	/**
	 * Store the entries of some fields, each field whole.
	 *
	 * @param int                                                            $id     Post ID.
	 * @param array<string, array<string, mixed>>                            $stored What stored() gave, before the write.
	 * @param array<string, array<string, array{key: string, value: mixed}>> $writes Entries by field.
	 */
	private function save( int $id, array $stored, array $writes ): void {
		foreach ( $writes as $field => $entries ) {
			foreach ( array_diff_key( $stored[ $field ] ?? array(), $entries ) as $name => $entry ) {
				unset( $entry );
				delete_post_meta( $id, (string) $name );
				delete_post_meta( $id, '_' . $name );
			}
			foreach ( $entries as $name => $entry ) {
				update_post_meta( $id, (string) $name, wp_slash( $entry['value'] ) );
				update_post_meta( $id, '_' . $name, $entry['key'] );
			}
		}
		$this->regenerate( array( (string) $id ) );
	}

	/**
	 * Values the portable form cannot give back, exactly as stored: a number that is no item any more under a
	 * field that names items reads as empty, for example after its field group changed in the same job.
	 *
	 * @param string   $local_key    Post ID.
	 * @param string[] $fields       Fields.
	 * @param string   $operation_id Operation ID.
	 * @return array<string, int|string>
	 */
	public function preserve_fields( string $local_key, array $fields, string $operation_id ): array {
		unset( $operation_id );
		$stored = $this->eligible( $local_key ) ? $this->stored( (int) $local_key ) : array();
		$export = $this->export( $local_key );
		$keep   = array();
		foreach ( $fields as $field ) {
			$raw = array();
			foreach ( $stored[ $field ] ?? array() as $name => $entry ) {
				$raw[ (string) $name ] = array(
					'key'   => $entry['key'],
					'value' => $entry['value'],
				);
			}
			try {
				$back = $this->local_entries( (array) $this->site->tokens()->detokenize( $export[ $field ] ?? array() ) );
			} catch ( \RuntimeException $e ) {
				$back = null;
			}
			// Serialized, because a value may hold text that is no valid JSON.
			$keep[ $field ] = null !== $back && self::as_text( $back ) === self::as_text( $raw ) ? null : base64_encode( maybe_serialize( $raw ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Kept whole in the recovery copy.
		}
		return RecoveryMaterial::encode( $keep );
	}

	/**
	 * Entries with every number as text: ACF stores an ID either way.
	 *
	 * @param array<mixed> $entries Entries.
	 */
	private static function as_text( array $entries ): string {
		array_walk_recursive(
			$entries,
			static function ( &$value ): void {
				$value = is_int( $value ) ? (string) $value : $value;
			}
		);
		return maybe_serialize( $entries );
	}

	/**
	 * Put fields back, those with material exactly as they were stored.
	 *
	 * @param string                    $uuid         UUID.
	 * @param string|null               $local_key    Post ID.
	 * @param array<string, mixed>      $payload      Values.
	 * @param string[]                  $fields       Fields.
	 * @param array<string, int|string> $material     Material.
	 * @param string                    $operation_id Operation ID.
	 * @throws \UnexpectedValueException When the material holds no ACF values.
	 */
	public function restore_fields( string $uuid, ?string $local_key, array $payload, array $fields, array $material, string $operation_id ): string {
		$exact = array();
		foreach ( $fields as $field ) {
			$kept = RecoveryMaterial::decode( $material, (string) $field );
			if ( null === $kept ) {
				continue;
			}
			$entries = is_string( $kept ) ? Definitions::settings( (string) base64_decode( $kept, true ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See preserve_fields().
			// Nothing readable is never taken for "the field had no entries": that would remove what is there.
			foreach ( null === $entries || array() === $entries ? array( null ) : $entries as $name => $entry ) {
				if ( ! is_array( $entry ) || ! array_key_exists( 'value', $entry ) || ! self::is_entry( (string) $name, $entry['key'] ?? null ) ) {
					throw new \UnexpectedValueException( 'The recovery material holds no ACF value.' );
				}
			}
			$exact[ (string) $field ] = $entries;
		}
		$key = $this->apply_fields( $uuid, $local_key, $payload, array_values( array_diff( array_map( 'strval', $fields ), array_map( 'strval', array_keys( $exact ) ) ) ), $operation_id );
		if ( array() !== $exact ) {
			$this->save( (int) $key, $this->stored( (int) $key ), $exact );
		}
		return $key;
	}

	/**
	 * Whether a name and a field key are ones ACF makes, never one of StageBridge's own entries.
	 *
	 * @param string $name Meta key.
	 * @param mixed  $key  Field key.
	 */
	private static function is_entry( string $name, $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^field_[A-Za-z0-9_\-]+$/D', $key ) && '' !== $name && 0 !== strpos( $name, '_stagebridge' );
	}

	/**
	 * Entries of a payload field with this site's IDs.
	 *
	 * @param array<mixed> $values Payload field.
	 * @return array<string, array{key: string, value: mixed}>
	 * @throws \RuntimeException When a field is not defined on this site.
	 * @throws MissingRuleTarget When it names something not here.
	 */
	private function local_entries( array $values ): array {
		$entries    = array();
		$unresolved = new Unresolved();
		foreach ( $values as $name => $entry ) {
			$key = is_array( $entry ) && is_string( $entry['field'] ?? null ) ? $entry['field'] : '';
			if ( ! is_array( $entry ) || ! self::is_entry( (string) $name, $key ) ) {
				throw new \RuntimeException( 'Not an ACF value.' );
			}
			$field = $this->definitions->get( $key );
			if ( null === $field ) {
				/* translators: %s: field name. */
				throw new \RuntimeException( esc_html( sprintf( __( 'The custom field %s was not copied, because no field group on this site describes it. Copy its field group first, then check again.', 'stagebridge' ), (string) $name ) ) );
			}
			$entries[ (string) $name ] = array(
				'key'   => $key,
				'value' => $this->import_value( $entry['value'] ?? '', $field['type'], $unresolved ),
			);
		}
		if ( array() !== $unresolved->all() ) {
			throw new MissingRuleTarget();
		}
		return $entries;
	}

	/**
	 * Read back what was written.
	 *
	 * @param string               $local_key Post ID.
	 * @param array<string, mixed> $payload   Values.
	 * @param string[]             $fields    Fields.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		clean_post_cache( (int) $local_key );
		return Fingerprint::of( FieldSelection::values( $this->export( $local_key ), $fields ) ) === Fingerprint::of( FieldSelection::values( $payload, $fields ) );
	}

	/**
	 * Take off the values StageBridge added to a post, when that is undone. Never touches the post.
	 *
	 * @param string $local_key    Post ID.
	 * @param string $operation_id Operation ID.
	 * @throws \RuntimeException When a field that stays on its site is among them.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		if ( ! $this->eligible( $local_key ) ) {
			return;
		}
		$stay = $this->unsupported_fields( $local_key );
		if ( array() !== $stay ) {
			throw new \RuntimeException( esc_html( implode( ' ', $stay ) ) );
		}
		foreach ( $this->stored( (int) $local_key ) as $entries ) {
			foreach ( array_keys( $entries ) as $name ) {
				delete_post_meta( (int) $local_key, (string) $name );
				delete_post_meta( (int) $local_key, '_' . $name );
			}
		}
		$this->regenerate( array( $local_key ) );
	}

	/**
	 * Drop what ACF keeps of values in this request.
	 *
	 * @param string[] $local_keys Post IDs.
	 */
	public function regenerate( array $local_keys ): void {
		foreach ( $local_keys as $id ) {
			clean_post_cache( (int) $id );
		}
		if ( function_exists( 'acf_get_store' ) ) {
			$store = acf_get_store( 'values' );
			if ( is_object( $store ) && method_exists( $store, 'reset' ) ) {
				$store->reset();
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
