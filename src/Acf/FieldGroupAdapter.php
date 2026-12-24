<?php
/**
 * Advanced Custom Fields field groups.
 *
 * @package StageBridge
 */

namespace StageBridge\Acf;

use StageBridge\Kernel\Contracts\DescribesOthers;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Staging\ScopedDescribingAdapter;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\Adapters\DiscoveryUnreadable;
use StageBridge\WordPress\Adapters\IdReferences;
use StageBridge\WordPress\Adapters\PluginPostRecords;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\OrderedMap;
use StageBridge\WordPress\Portable;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * A field group with all its fields is one resource. ACF keeps the group and each field as posts of the
 * hidden types acf-field-group and acf-field, a field below its group or below the field that holds it. Each
 * is named by a key ("group_…", "field_…") that ACF makes once and every value refers to, so the keys
 * travel and tell a group and a field on one site from those on the other. Post numbers never do.
 *
 * Location rules that name one page, post or menu, and conditions on a field that holds IDs, travel as
 * references. One that names a user keeps the group on its site (ResourceGuard).
 *
 * Read in ACF 6.8.13: includes/class-acf-internal-post-type.php (update_post()),
 * includes/post-types/class-acf-field-group.php (trash_post()) and includes/acf-field-functions.php
 * (acf_update_field(), acf_trash_field()).
 */
final class FieldGroupAdapter extends PluginPostRecords implements DescribesOthers {

	public const TYPE = 'acf_field_group';

	public const POST_TYPE = 'acf-field-group';

	/** ACF's status of a group a person switched off. */
	private const OFF = 'acf-disabled';

	private const SLUG_META = '_wp_desired_post_slug';

	/** Location rules whose value is the ID of a post or page. */
	private const POST_RULES = array( 'post', 'page', 'page_parent' );

	/** Location rules whose value may be the ID of a menu. */
	private const MENU_RULES = array( 'nav_menu', 'nav_menu_item' );

	/**
	 * Wrap for staging's scope, still as what describes the values.
	 *
	 * @param StagingScope         $scope   Staging database scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime, unused.
	 */
	public function for_scope( StagingScope $scope, AdapterRuntimeClient $runtime ): ResourceAdapter {
		unset( $runtime );
		return new ScopedDescribingAdapter( $this, $scope );
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * ACF's post type.
	 */
	protected function post_type(): string {
		return self::POST_TYPE;
	}

	/**
	 * Main files of ACF, ACF PRO and Secure Custom Fields, which share one storage.
	 *
	 * @return non-empty-list<string>
	 */
	protected static function plugin_files(): array {
		return array( 'advanced-custom-fields/acf.php', 'advanced-custom-fields-pro/acf.php', 'secure-custom-fields/secure-custom-fields.php' );
	}

	/**
	 * Name.
	 */
	protected function plugin_name(): string {
		return 'Advanced Custom Fields';
	}

	/**
	 * Records.
	 */
	protected function records_name(): string {
		return __( 'ACF field groups', 'stagebridge' );
	}

	/**
	 * Statuses of a group in use, switched on or off.
	 *
	 * @return string[]
	 */
	protected function writable_statuses(): array {
		return array( 'publish', self::OFF );
	}

	/**
	 * A group in use.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return self::POST_TYPE === $post->post_type && in_array( $post->post_status, $this->writable_statuses(), true );
	}

	/**
	 * Every group in use.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		return $this->ids_parents_first( array( self::POST_TYPE ), $this->writable_statuses() );
	}

	/**
	 * Its key tells a group from another. Two groups may share a title.
	 *
	 * @return list<string>
	 */
	public function natural_key_fields(): array {
		return array( 'key' );
	}

	/**
	 * Match key of each group, in use or in the trash: ACF's own key.
	 *
	 * @return array<int|string, string>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	public function adoption_keys(): array {
		$keys = array();
		foreach ( $this->ids_parents_first( array( self::POST_TYPE ), array( 'publish', self::OFF, 'trash' ) ) as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post ) {
				$keys[ $id ] = 'key|' . self::key( $post );
			}
		}
		return $keys;
	}

	/**
	 * ACF's key of a group or field, also while WordPress marks its slug as trashed.
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function key( \WP_Post $post ): string {
		$wanted = 'trash' === $post->post_status ? (string) get_post_meta( $post->ID, self::SLUG_META, true ) : '';
		return '' !== $wanted ? $wanted : (string) preg_replace( '/__trashed$/', '', $post->post_name );
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Post.
	 * @param array<string, list<string>> $pending Waiting references, none for groups.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		unset( $pending );
		$fields   = $this->fields( $post, 0 );
		$settings = Definitions::settings( $post->post_content );
		if ( isset( $settings['location'] ) ) {
			$settings['location'] = $this->location( $settings['location'], true );
		}
		return array(
			'description' => $post->post_excerpt,
			'fields'      => $this->conditions( $fields, self::types( $fields ), true ),
			'key'         => self::key( $post ),
			'menu_order'  => (int) $post->menu_order,
			'settings'    => Portable::is_portable( $settings ) ? $settings : array(),
			'status'      => 'trash' === $post->post_status ? (string) get_post_meta( $post->ID, '_wp_trash_meta_status', true ) : $post->post_status,
			'title'       => $post->post_title,
		);
	}

	/**
	 * Fields below a group or field, in their order, each with those below it.
	 *
	 * @param \WP_Post $above Group or field.
	 * @param int      $depth  Nesting.
	 * @return list<array<string, mixed>>
	 */
	private function fields( \WP_Post $above, int $depth ): array {
		$fields = array();
		foreach ( $depth > 20 ? array() : self::children( $above ) as $post ) {
			$settings = Definitions::settings( $post->post_content );
			$fields[] = array(
				'fields'     => $this->fields( $post, $depth + 1 ),
				'key'        => self::key( $post ),
				'label'      => $post->post_title,
				'menu_order' => (int) $post->menu_order,
				'name'       => $post->post_excerpt,
				'settings'   => Portable::is_portable( $settings ) ? self::ordered( $settings, true ) : array(),
			);
		}
		// Fields made by code can share a place: their keys then order them, which both sites hold alike.
		usort(
			$fields,
			static function ( array $a, array $b ): int {
				return array( $a['menu_order'], $a['key'] ) <=> array( $b['menu_order'], $b['key'] );
			}
		);
		return $fields;
	}

	/**
	 * Settings of a field with what ACF shows in its order, choices and layouts, as ordered maps, or back.
	 *
	 * @param array<mixed> $settings Settings.
	 * @param bool         $export   Direction.
	 * @return array<mixed>
	 */
	private static function ordered( array $settings, bool $export ): array {
		if ( is_array( $settings['choices'] ?? null ) ) {
			$settings['choices'] = OrderedMap::nested( $settings['choices'], $export );
		}
		if ( is_array( $settings['layouts'] ?? null ) ) {
			$settings['layouts'] = $export ? OrderedMap::export( $settings['layouts'] ) : OrderedMap::import( $settings['layouts'] );
		}
		return $settings;
	}

	/**
	 * Field posts below a post: those in use, and below one in the trash those that went with it.
	 *
	 * @param \WP_Post $above Group or field.
	 * @return list<\WP_Post>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	private static function children( \WP_Post $above ): array {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read as stored, past every filter of post queries.
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type = %s AND post_parent = %d AND post_status IN (%s, %s, %s) ORDER BY menu_order, ID',
				$wpdb->posts,
				Definitions::FIELD,
				$above->ID,
				'publish',
				self::OFF,
				'trash' === $above->post_status ? 'trash' : 'publish'
			)
		);
		if ( '' !== $wpdb->last_error ) {
			// Never no fields in their place: a write from that payload would delete every field of the other site's group.
			throw new DiscoveryUnreadable( self::TYPE, (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		$ids = array_map( 'intval', $ids );
		// A group is compared and written with all its fields, so an older field kept by WordPress would hide what a person changed in it.
		foreach ( $ids as $id ) {
			wp_cache_delete( (string) $id, 'posts' );
		}
		_prime_post_caches( $ids, false, false );
		return array_values(
			array_filter(
				array_map( 'get_post', $ids ),
				static function ( $post ): bool {
					return $post instanceof \WP_Post;
				}
			)
		);
	}

	/**
	 * Write a group and its fields. What its rules name is matched first, so nothing is saved when it is not here.
	 *
	 * @param \WP_Post|null        $existing     Group to replace.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Unused: a rule never waits for a reference.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When the group cannot be read back, or a rule names something this site does not have.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		unset( $unresolved );
		$settings = (array) ( $payload['settings'] ?? array() );
		if ( isset( $settings['location'] ) ) {
			$settings['location'] = $this->location( $settings['location'], false );
		}
		$fields = array_values( array_filter( (array) ( $payload['fields'] ?? array() ), 'is_array' ) );
		$fields = $this->conditions( $fields, self::types( $fields ), false );
		$id     = $this->save_record(
			array(
				'post_status'  => (string) ( $payload['status'] ?? 'publish' ),
				'post_title'   => (string) ( $payload['title'] ?? '' ),
				'post_name'    => (string) ( $payload['key'] ?? '' ),
				'post_excerpt' => (string) ( $payload['description'] ?? '' ),
				'post_content' => maybe_serialize( $settings ),
				'menu_order'   => (int) ( $payload['menu_order'] ?? 0 ),
			),
			$existing,
			$operation_id
		);
		$group  = get_post( $id );
		if ( ! $group instanceof \WP_Post ) {
			throw new \RuntimeException( 'The field group could not be read back.' );
		}
		$here = array();
		self::collect( $group, $here );
		$kept = array();
		$this->write_fields( $id, $fields, $here, $kept );
		foreach ( $here as $field ) {
			if ( ! isset( $kept[ $field->ID ] ) && 'trash' !== $field->post_status ) {
				// As ACF deletes a field taken out of a group. The group's recovery copy holds it for Undo.
				wp_delete_post( $field->ID, true );
			}
		}
		$this->flush( $group );
		return $id;
	}

	/**
	 * Every field post below a post, in the trash or not, the first of each key by that key.
	 *
	 * @param \WP_Post                    $above Group or field.
	 * @param array<int|string, \WP_Post> $here   Found so far.
	 */
	private static function collect( \WP_Post $above, array &$here ): void {
		$both = array();
		foreach ( array( $above->post_status, 'trash' ) as $status ) {
			$as              = clone $above;
			$as->post_status = $status;
			foreach ( self::children( $as ) as $post ) {
				$both[ $post->ID ] = $post;
			}
		}
		foreach ( $both as $post ) {
			$key = self::key( $post );
			$here[ isset( $here[ $key ] ) ? $key . '|' . $post->ID : $key ] = $post;
			self::collect( $post, $here );
		}
	}

	/**
	 * Write fields below a group or field.
	 *
	 * @param int                         $above Post ID they belong to.
	 * @param array<mixed>                $fields Fields.
	 * @param array<int|string, \WP_Post> $here   Field posts of the group, by key.
	 * @param array<int, bool>            $kept   Written so far, by post ID.
	 * @throws \RuntimeException When WordPress refuses.
	 */
	private function write_fields( int $above, array $fields, array $here, array &$kept ): void {
		foreach ( $fields as $field ) {
			$key = is_array( $field ) ? (string) ( $field['key'] ?? '' ) : '';
			if ( ! is_array( $field ) || '' === $key ) {
				continue;
			}
			$post = $here[ $key ] ?? null;
			$save = array(
				'post_type'    => Definitions::FIELD,
				'post_status'  => 'publish',
				'post_parent'  => $above,
				'post_name'    => $key,
				'post_title'   => (string) ( $field['label'] ?? '' ),
				'post_excerpt' => (string) ( $field['name'] ?? '' ),
				'post_content' => maybe_serialize( self::ordered( (array) ( $field['settings'] ?? array() ), false ) ),
				'menu_order'   => (int) ( $field['menu_order'] ?? 0 ),
			);
			if ( null !== $post ) {
				foreach ( array( self::SLUG_META, '_wp_trash_meta_status', '_wp_trash_meta_time' ) as $meta ) {
					delete_post_meta( $post->ID, $meta );
				}
			}
			$id          = $this->save_post( $save, $post, '' );
			$kept[ $id ] = true;
			$saved       = get_post( $id );
			if ( $saved instanceof \WP_Post && $key !== $saved->post_name ) { // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Both sides are variables.
				throw new \RuntimeException( 'WordPress changed the key of an ACF field.' );
			}
			$this->write_fields( $id, (array) ( $field['fields'] ?? array() ), $here, $kept );
			if ( $saved instanceof \WP_Post ) {
				$this->flush( $saved );
			}
		}
	}

	/**
	 * Move the group to the trash, its fields with it, as ACF does.
	 *
	 * @param \WP_Post $post Group.
	 */
	protected function deactivate( \WP_Post $post ): void {
		$here = array();
		self::collect( $post, $here );
		parent::deactivate( $post );
		foreach ( $here as $field ) {
			if ( 'trash' !== get_post_status( $field->ID ) ) {
				parent::deactivate( $field );
			}
			$this->flush( $field );
		}
		$this->flush( $post );
	}

	/**
	 * Location rules with the posts and menus they name as references, or back.
	 *
	 * @param mixed $location Rules: groups of rules.
	 * @param bool  $export   Direction.
	 * @return mixed
	 */
	private function location( $location, bool $export ) {
		foreach ( is_array( $location ) ? $location : array() as $i => $group ) {
			foreach ( is_array( $group ) ? $group : array() as $j => $rule ) {
				if ( ! is_array( $rule ) || ! isset( $rule['value'] ) ) {
					continue;
				}
				$param = (string) ( is_scalar( $rule['param'] ?? '' ) ? $rule['param'] ?? '' : '' );
				$kind  = in_array( $param, self::POST_RULES, true ) ? 'post' : ( in_array( $param, self::MENU_RULES, true ) ? 'term' : ( 'user' === $param ? 'user' : '' ) );

				$location[ $i ][ $j ]['value'] = $this->item( $rule['value'], $kind, $export );
			}
		}
		return $location;
	}

	/**
	 * Fields whose conditions name what a field that holds IDs may contain, as references, or back.
	 *
	 * @param array<mixed>          $fields Fields.
	 * @param array<string, string> $types  Field types by key.
	 * @param bool                  $export Direction.
	 * @return list<mixed>
	 */
	private function conditions( array $fields, array $types, bool $export ): array {
		foreach ( $fields as $f => $field ) {
			$logic = $field['settings']['conditional_logic'] ?? null;
			foreach ( is_array( $logic ) ? $logic : array() as $i => $group ) {
				foreach ( is_array( $group ) ? $group : array() as $j => $rule ) {
					if ( ! is_array( $rule ) || ! isset( $rule['value'] ) ) {
						continue;
					}
					$type = $types[ (string) ( $rule['field'] ?? '' ) ] ?? '';
					$kind = in_array( $type, Definitions::POSTS, true ) ? 'post' : ( in_array( $type, Definitions::TERMS, true ) ? 'term' : ( 'user' === $type ? 'user' : '' ) );

					$fields[ $f ]['settings']['conditional_logic'][ $i ][ $j ]['value'] = $this->item( $rule['value'], $kind, $export );
				}
			}
			$fields[ $f ]['fields'] = $this->conditions( (array) ( $field['fields'] ?? array() ), $types, $export );
		}
		return array_values( $fields );
	}

	/**
	 * Type of every field, by key.
	 *
	 * @param array<mixed> $fields Fields.
	 * @return array<string, string>
	 */
	private static function types( array $fields ): array {
		$types = array();
		foreach ( $fields as $field ) {
			if ( is_array( $field ) ) {
				$types[ (string) ( $field['key'] ?? '' ) ] = (string) ( $field['settings']['type'] ?? '' );
				$types                                    += self::types( (array) ( $field['fields'] ?? array() ) );
			}
		}
		return $types;
	}

	/**
	 * One ID in a rule as a list of references, or back. Anything that is no ID stays.
	 *
	 * @param mixed  $value  Stored value or references.
	 * @param string $kind   post, term, user, or '' for a value that is no ID.
	 * @param bool   $export Direction.
	 * @return mixed
	 */
	private function item( $value, string $kind, bool $export ) {
		if ( '' === $kind ) {
			return $value;
		}
		if ( $export ) {
			if ( ! IdReferences::is_id( $value ) ) {
				return $value;
			}
			$refs = 'user' === $kind ? IdReferences::not_copied( $value, 'user' ) : $this->ids->export( $value, 'term' === $kind );
			// One whose item is gone reads as what is written for it: nothing.
			return array() === $refs ? '' : $refs;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$ids = $this->ids->import( $value );
		return array() === $ids ? '' : (string) $ids[0];
	}

	/**
	 * Whether the group holds what looks like a key or password, such as a default value.
	 *
	 * @param string $local_key Post ID.
	 */
	public function looks_secret( string $local_key ): bool {
		$post = $this->load( $local_key );
		if ( null === $post ) {
			return false;
		}
		$payload = $this->read( $post, array() );
		return ContentPolicy::carries_credential( $payload ) || self::secret_default( $payload['fields'] );
	}

	/**
	 * Whether a field whose name names a secret comes filled in.
	 *
	 * @param array<mixed> $fields Fields.
	 */
	private static function secret_default( array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$default = $field['settings']['default_value'] ?? '';
			if ( is_string( $default ) && '' !== trim( $default ) && ( 'password' === ( $field['settings']['type'] ?? '' ) || ContentPolicy::is_secret_field( (string) ( $field['name'] ?? '' ) ) ) ) {
				return true;
			}
			if ( self::secret_default( (array) ( $field['fields'] ?? array() ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Nothing to add.
	 *
	 * @param string $local_key Post ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return array();
	}

	/**
	 * ACF's copy of the list of groups.
	 *
	 * @param string[] $local_keys Post IDs written or removed.
	 */
	public function regenerate( array $local_keys ): void {
		foreach ( $local_keys as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof \WP_Post && self::POST_TYPE === $post->post_type ) {
				$this->flush( $post );
			}
		}
	}

	/**
	 * Drop what ACF keeps of a group or field in this request and in the object cache.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function flush( \WP_Post $post ): void {
		$item = array(
			'ID'     => $post->ID,
			'key'    => self::key( $post ),
			'name'   => $post->post_excerpt,
			'parent' => $post->post_parent,
		);
		if ( self::POST_TYPE === $post->post_type && function_exists( 'acf_flush_field_group_cache' ) ) {
			acf_flush_field_group_cache( $item );
		} elseif ( Definitions::FIELD === $post->post_type && function_exists( 'acf_flush_field_cache' ) ) {
			acf_flush_field_cache( $item );
		}
	}

	/**
	 * Kind of the rows.
	 */
	public function type_label(): string {
		return __( 'ACF field group', 'stagebridge' );
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return array(
			'title'       => __( 'Title', 'stagebridge' ),
			'status'      => __( 'Status', 'stagebridge' ),
			'fields'      => __( 'Fields', 'stagebridge' ),
			'settings'    => __( 'Location and settings', 'stagebridge' ),
			'description' => __( 'Short name', 'stagebridge' ),
			'menu_order'  => __( 'Order', 'stagebridge' ),
			'key'         => __( 'Key', 'stagebridge' ),
		);
	}
}
