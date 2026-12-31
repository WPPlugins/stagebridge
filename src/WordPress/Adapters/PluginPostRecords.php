<?php
/**
 * Base for records a plugin keeps in a hidden post type of its own.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress\Adapters;

use StageBridge\Contracts\CreatesScopedAdapter;
use StageBridge\Kernel\Contracts\AdoptsExistingResources;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\HasNaturalKey;
use StageBridge\Kernel\Contracts\LooksForSecrets;
use StageBridge\Kernel\Contracts\PairsWhileOff;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\ResourceGuard;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\Staging\ScopedPluginPostAdapter;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\Unfiltered;

defined( 'ABSPATH' ) || exit;

/**
 * Each post is one resource with its settings and terms, such as a WPCode snippet or a Content
 * Control rule, and moves through the kernel like any other post: created, changed, trashed, kept,
 * conflicted and restored by the same rules.
 *
 * The plugin must be switched on on both sites: it registers the post type. With it off on one
 * site nothing of the type is written there.
 *
 * A pair made before StageBridge knew the type adopts what both sites hold (AdoptsExistingResources):
 * records are matched by their post slug, which the copy staging was made from keeps and WordPress
 * makes from the title. So a record a person made by hand on both sites under one title is one record
 * too, whatever its number on each site: alike, nothing is copied, different, a person chooses.
 * This matters more here than an equal number does: two copies of one PHP snippet stop a site.
 * A record without a slug (a draft) is matched by its number.
 *
 * Later, one made by hand on both sites under the same title is a question that names the other
 * one, never a second copy (HasNaturalKey).
 *
 * A record whose rules name an item StageBridge does not copy stays as it is on each site
 * (ResourceGuard), and the review says so.
 */
abstract class PluginPostRecords extends PostRecords implements PluginAdapter, \StageBridge\Kernel\Contracts\ClosesToVisitors, SourceActivity, CreationData, ReviewLabels, CreatesScopedAdapter, AdoptsExistingResources, HasNaturalKey, ResourceGuard, LooksForSecrets, PairsWhileOff {

	/**
	 * IDs inside the plugin's rules.
	 *
	 * @var IdReferences
	 */
	protected $ids;

	/**
	 * Constructor.
	 *
	 * @param LocalSite $site The site.
	 */
	public function __construct( LocalSite $site ) {
		parent::__construct( $site );
		$this->ids = new IdReferences( $site );
	}

	/**
	 * Post type the plugin keeps these records in.
	 */
	abstract protected function post_type(): string;

	/**
	 * Main files the plugin may have in the active plugins list, the free one first.
	 *
	 * @return non-empty-list<string>
	 */
	abstract protected static function plugin_files(): array;

	/**
	 * Name of the plugin.
	 */
	abstract protected function plugin_name(): string;

	/**
	 * What the plugin calls these records, for notes.
	 */
	abstract protected function records_name(): string;

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * Wrap for staging's scope: every read and write runs in it.
	 *
	 * @param StagingScope         $scope   Staging database scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime, unused.
	 */
	public function for_scope( StagingScope $scope, AdapterRuntimeClient $runtime ): ResourceAdapter {
		unset( $runtime );
		return new ScopedPluginPostAdapter( $this, $scope );
	}

	/**
	 * Active records of the post type.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return $this->post_type() === $post->post_type && in_array( $post->post_status, $this->site->policy()->post_statuses(), true );
	}

	/**
	 * Records in any state.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return $this->post_type() === $post_type;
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
	 * As a private record (ClosesToVisitors).
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array<string, mixed>|null
	 */
	public function closed_form( array $payload ): ?array {
		return $this->as_private( $payload, $this->post_type() );
	}

	/**
	 * Every active record.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		return $this->ids_parents_first( array( $this->post_type() ), $this->site->policy()->post_statuses() );
	}

	/**
	 * Save the post row of a record. The dates of an existing one stay.
	 *
	 * @param array<string, mixed>       $fields       Post fields of the payload.
	 * @param \WP_Post|null              $existing     Post to update.
	 * @param string                     $operation_id Operation ID.
	 * @param array<string, string>|null $editor_meta  Meta of a Markdown editor, null to leave it.
	 */
	protected function save_record( array $fields, ?\WP_Post $existing, string $operation_id, ?array $editor_meta = null ): int {
		$fields['post_type'] = $this->post_type();
		if ( null !== $existing ) {
			$fields['post_date']     = $existing->post_date;
			$fields['post_date_gmt'] = $existing->post_date_gmt;
			if ( 'trash' !== $existing->post_status ) {
				// WordPress would make a new slug of the title otherwise.
				$fields += array( 'post_name' => $existing->post_name );
			}
		}
		return $this->save_post( $fields, $existing, $operation_id, $editor_meta );
	}

	/**
	 * Save a post row exactly as the other site stored it: plugins keep serialized settings, JSON or code in it.
	 *
	 * @param array<string, mixed>       $postarr      Post fields.
	 * @param \WP_Post|null              $existing     Post to update.
	 * @param string                     $operation_id Operation ID.
	 * @param array<string, string>|null $editor_meta  Meta of a Markdown editor, null to leave it.
	 */
	protected function save_post( array $postarr, ?\WP_Post $existing, string $operation_id, ?array $editor_meta = null ): int {
		return Unfiltered::run(
			array( 'content_save_pre', 'excerpt_save_pre', 'title_save_pre' ),
			function () use ( $postarr, $existing, $operation_id, $editor_meta ): int {
				return parent::save_post( $postarr, $existing, $operation_id, $editor_meta );
			}
		);
	}

	/**
	 * Whether a record holds what looks like a key or password. Its row then starts unticked.
	 *
	 * @param string $local_key Post ID.
	 */
	public function looks_secret( string $local_key ): bool {
		return false;
	}

	/**
	 * Whether the two sites' records are matched also while the plugin is off on one of them, because pages
	 * name a record by its number whether it is on or off.
	 */
	public function pairs_while_off(): bool {
		return false;
	}

	/**
	 * Whether the plugin is on in this site's own plugin list.
	 */
	public static function active(): bool {
		return array() !== array_intersect( static::plugin_files(), (array) get_option( 'active_plugins', array() ) );
	}

	/**
	 * Off, nothing is planned from this site.
	 */
	public function source_active(): bool {
		return static::active();
	}

	/**
	 * Whether this site holds any record, trashed or not.
	 */
	public function has_creation_data(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s LIMIT 1', $wpdb->posts, $this->post_type() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Asked once when staging is created or a pair predates this type.
	}

	/**
	 * The plugin on this site.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array {
		return array(
			'plugin'        => dirname( static::plugin_files()[0] ),
			'name'          => $this->plugin_name(),
			'resource_name' => $this->records_name(),
			'resource_noun' => $this->records_name(),
			'version'       => '',
			'active'        => static::active() ? 'yes' : 'no',
		);
	}

	/**
	 * The plugin must be on here too.
	 *
	 * @param array<string, string> $source Platform of the source site.
	 */
	public function requirement( array $source ): ?string {
		unset( $source );
		return static::active() ? null : sprintf(
			/* translators: 1: what is not copied, such as WPCode snippets, 2: plugin name. */
			__( '%1$s are not copied, because %2$s is not switched on on the receiving site. Switch it on there, then check again.', 'stagebridge' ),
			$this->records_name(),
			$this->plugin_name()
		);
	}

	/**
	 * Fields and rules are understood.
	 */
	public function compatibility_tier(): string {
		return self::TIER_STRUCTURAL;
	}

	/**
	 * Nothing to say in general.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		return array();
	}

	/**
	 * A record whose rules name something StageBridge does not copy stays as it is on each site.
	 *
	 * @param string $local_key Post ID.
	 * @param bool   $deleting  Whether it would be removed.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		$post = $deleting ? null : $this->load( $local_key );
		if ( null === $post || ! IdReferences::has_local( $this->read( $post, array() ) ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: title of the snippet or rule. */
			__( '%s stays as it is on each site, because its rules name something StageBridge does not copy. Change it by hand on the other site.', 'stagebridge' ),
			$this->label( $local_key )
		);
	}

	/**
	 * Its title tells a record from another.
	 *
	 * @return list<string>
	 */
	public function natural_key_fields(): array {
		return array( 'title' );
	}

	/**
	 * Match key of each record, in use or in the trash: its slug, or its number without one.
	 *
	 * @return array<int|string, string>
	 * @throws DiscoveryUnreadable When the database does not return the list.
	 */
	public function adoption_keys(): array {
		global $wpdb;
		$statuses = array_values( array_unique( array_merge( $this->site->policy()->post_statuses(), array( 'trash' ) ) ) );
		$rows     = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read while a pair that predates this type adopts it.
			$wpdb->prepare(
				'SELECT p.ID, p.post_name, p.post_status, m.meta_value AS wanted FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') ORDER BY p.ID', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are generated.
				array_merge( array( $wpdb->posts, $wpdb->postmeta, '_wp_desired_post_slug', $this->post_type() ), $statuses )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new DiscoveryUnreadable( $this->get_type(), (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
		$keys = array();
		foreach ( $rows as $row ) {
			$slug                     = 'trash' === $row['post_status'] && null !== $row['wanted'] ? (string) $row['wanted'] : (string) $row['post_name'];
			$keys[ (int) $row['ID'] ] = '' === $slug ? 'id|' . (int) $row['ID'] : 'slug|' . $slug;
		}
		return $keys;
	}

	/**
	 * Whether content on this site waits for a record under a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function identity_in_use( string $uuid ): bool {
		return $this->site->pending()->waits_for( $uuid );
	}

	/**
	 * The record's title.
	 *
	 * @param string $local_key Post ID.
	 */
	public function label( string $local_key ): string {
		$post = $this->post( $local_key );
		return null === $post || '' === $post->post_title ? $local_key : $post->post_title;
	}

	/**
	 * Default heading.
	 */
	public function legend(): string {
		return '';
	}
}
