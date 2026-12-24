<?php
/**
 * The active Elementor kit.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor\Adapters;

use StageBridge\Elementor\CssCache;
use StageBridge\Elementor\Documents;
use StageBridge\Elementor\Elementor;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\Adapters\PostRecords;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\ReadsStoredSettings;
use StageBridge\WordPress\Unresolved;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor's global kit: global colors, fonts and site settings.
 *
 * The kit is the elementor_library post named in the elementor_active_kit
 * option. Its settings live in its page settings. Each site has one active
 * kit with its own post ID, so the kit is one resource whose UUID is the
 * same on every site, and a sync updates the destination's active kit in
 * place. When the destination has none, a kit is created and activated.
 *
 * Payload fields: title, status and the Elementor fields data,
 * page_settings, template_type and version (see Documents). Media in the
 * settings, such as the site logo, travel as UUIDs.
 *
 * A kit change affects the CSS of every page, so regeneration clears all of
 * Elementor's generated CSS.
 */
final class KitAdapter extends PostRecords implements PluginAdapter, \StageBridge\Kernel\Contracts\LegacyPayload, ReadsStoredSettings {

	public const TYPE = 'elementor_kit';

	/**
	 * Namespace of the kit UUID.
	 */
	private const UUID_NAMESPACE = '8d2c6e1f-4b7a-4c3d-9a5e-2f1b0c7d6e84';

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
		parent::__construct( $site );
		$this->documents = $documents;
		$this->css       = $css;
	}

	/**
	 * UUID of the active kit on every site.
	 */
	public static function uuid(): string {
		return Uuid::derive( self::UUID_NAMESPACE, 'active-kit' );
	}

	/**
	 * Whether a post is the active kit.
	 *
	 * @param \WP_Post  $post Post.
	 * @param LocalSite $site The site.
	 */
	public static function is_kit( \WP_Post $post, LocalSite $site ): bool {
		return Elementor::LIBRARY === $post->post_type
			&& Elementor::active_kit() === $post->ID
			&& in_array( $post->post_status, $site->policy()->post_statuses(), true );
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return self::TYPE;
	}

	/**
	 * Which kit is in use decides whether a post is the kit at all.
	 *
	 * @param string|null $local_key Kit ID.
	 * @return list<string>
	 */
	public function setting_names( ?string $local_key ): array {
		unset( $local_key );
		return array( Elementor::KIT_OPTION );
	}

	/**
	 * Fields merge independently.
	 */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}

	/**
	 * The active kit, mapped to the shared UUID.
	 *
	 * @return \Generator<int, \StageBridge\Kernel\Resources\DiscoveredResource>
	 */
	public function discover(): iterable {
		foreach ( parent::discover() as $resource ) {
			$this->site->references()->map_discovered( self::uuid(), self::TYPE, $resource->local_key() );
			yield $resource;
		}
	}

	/**
	 * The kit maps its shared UUID while discovering, so it is planned whole.
	 */
	public function pages_discovery(): bool {
		return false;
	}

	/**
	 * Reconstruct the old payload using the locally retained identity mirrors.
	 *
	 * @param string                    $local_key Kit ID.
	 * @param array<string, mixed>|null $payload Portable payload.
	 * @return array<string, mixed>
	 */
	public function legacy_payload( string $local_key, ?array $payload = null ): array {
		$payload  = $payload ?? $this->export( $local_key );
		$settings = get_post_meta( (int) $local_key, '_elementor_page_settings', true );
		return $this->restore_legacy_fields( $payload, array( 'page_settings' => is_array( $settings ) ? $settings : array() ) );
	}

	/**
	 * Remove historical identity mirrors.
	 *
	 * @param array<string, mixed> $payload Historical payload.
	 * @return array<string, mixed>
	 */
	public function portable_payload( array $payload ): array {
		unset( $payload['page_settings']['site_name'], $payload['page_settings']['site_description'] );
		return $payload;
	}

	/**
	 * Restore historical identity mirrors.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @param array<string, mixed> $legacy Historical payload.
	 * @return array<string, mixed>
	 */
	public function restore_legacy_fields( array $payload, array $legacy ): array {
		$payload['page_settings'] += array_intersect_key(
			$legacy['page_settings'],
			array(
				'site_name'        => true,
				'site_description' => true,
			)
		);
		return $payload;
	}

	/**
	 * Write the kit. Idempotent per operation ID.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Active kit ID, or null when this site has none.
	 * @param array<string, mixed> $payload      Portable payload.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the UUID is not the kit's.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		if ( self::uuid() !== $uuid ) {
			throw new \InvalidArgumentException( 'Only the active Elementor kit is synchronized.' );
		}
		return parent::apply( $uuid, $local_key, $payload, $operation_id );
	}

	/**
	 * Move the kit to the trash and stop using it. Elementor creates a default kit when none is active.
	 *
	 * @param string $local_key    Kit ID.
	 * @param string $operation_id Operation ID.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$active = (string) Elementor::active_kit() === $local_key;
		parent::remove( $local_key, $operation_id );
		if ( $active ) {
			delete_option( Elementor::KIT_OPTION );
		}
	}

	/**
	 * Whether the post is the active kit.
	 *
	 * @param \WP_Post $post Post.
	 */
	protected function owns( \WP_Post $post ): bool {
		return self::is_kit( $post, $this->site );
	}

	/**
	 * Library posts in any state belong here or to the template adapter.
	 *
	 * @param string $post_type Post type.
	 */
	protected function handles_post_type( string $post_type ): bool {
		return Elementor::LIBRARY === $post_type;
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
	 * The active kit, if any.
	 *
	 * @return list<int>
	 */
	protected function discovery_ids(): array {
		$kit = Elementor::active_kit();
		return $kit > 0 ? array( $kit ) : array();
	}

	/**
	 * Portable payload.
	 *
	 * @param \WP_Post                    $post    Kit.
	 * @param array<string, list<string>> $pending Waiting references.
	 * @return array<string, mixed>
	 */
	protected function read( \WP_Post $post, array $pending ): array {
		$payload = array(
			'title'  => $post->post_title,
			'status' => $post->post_status,
		) + $this->documents->read( $post->ID );
		ksort( $payload, SORT_STRING );
		return $payload;
	}

	/**
	 * Write the kit and make it the active one.
	 *
	 * @param \WP_Post|null        $existing     Kit to update.
	 * @param array<string, mixed> $payload      Payload.
	 * @param Unresolved           $unresolved   Collects references not here yet.
	 * @param string               $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the payload is not a kit.
	 */
	protected function write( ?\WP_Post $existing, array $payload, Unresolved $unresolved, string $operation_id ): int {
		if ( Elementor::KIT_TYPE !== ( $payload['template_type'] ?? '' ) ) {
			throw new \InvalidArgumentException( 'The payload is not an Elementor kit.' );
		}

		$id = $this->save_post(
			array(
				'post_type'   => Elementor::LIBRARY,
				'post_status' => (string) ( $payload['status'] ?? 'publish' ),
				'post_title'  => (string) ( $payload['title'] ?? '' ),
			),
			$existing,
			$operation_id
		);

		$this->documents->write( $id, $payload, $unresolved );
		if ( taxonomy_exists( Elementor::TYPE_TAXONOMY ) ) {
			wp_set_object_terms( $id, Elementor::KIT_TYPE, Elementor::TYPE_TAXONOMY );
		}
		if ( Elementor::active_kit() !== $id ) {
			update_option( Elementor::KIT_OPTION, $id );
		}

		return $id;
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
	 * A kit holds settings, not widgets.
	 *
	 * @param string $local_key Kit ID.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return array();
	}

	/**
	 * Clear the kit document; the job finalizer clears site-wide styles.
	 *
	 * @param string[] $local_keys Kit IDs.
	 */
	public function regenerate( array $local_keys ): void {
		$this->css->posts( array_map( 'intval', $local_keys ) );
	}

	/**
	 * The kit's title.
	 *
	 * @param string $local_key Kit ID.
	 */
	public function label( string $local_key ): string {
		$post = $this->post( $local_key );
		return null !== $post && '' !== $post->post_title ? $post->post_title : $local_key;
	}
}
