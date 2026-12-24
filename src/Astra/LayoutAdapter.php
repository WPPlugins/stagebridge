<?php
/**
 * Pinned Astra page and post layout.
 *
 * @package StageBridge
 */

namespace StageBridge\Astra;

use StageBridge\Contracts\CreatesScopedAdapter;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\InvalidatesCaches;
use StageBridge\Kernel\Contracts\LegacySelectedFields;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\RepairsDerivedData;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Contracts\UnsupportedFields;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\LocalSite;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * Independent layout fields of a page or post: an overlay of its owner.
 * Owner identities are the only cross-site link.
 */
final class LayoutAdapter implements \StageBridge\Kernel\Contracts\KeyedByRowId, \StageBridge\Kernel\Contracts\PagesDiscovery, \StageBridge\Kernel\Contracts\WeighsDiscoveryKeys, SelectedFields, OverlayAdapter, UnsupportedFields, InvalidatesCaches, CreatesScopedAdapter, CreationData, RepairsDerivedData, ReviewLabels, LegacySelectedFields, \StageBridge\Kernel\Contracts\KeepsPostsPerSite {

	use \StageBridge\WordPress\KeepsManagedPosts;

	public const TYPE = 'astra_post_settings';
	/**
	 * Receipt of an explicit reset (undo of a deployment that created the layout).
	 * Only then is a layout absent while its owner exists; any approved write clears it.
	 */
	private const REMOVED_META   = '_stagebridge_astra_removed';
	private const NAMESPACE_UUID = '2ab50a8e-40bc-47fe-bfb7-3023c9e5929a';
	/** Site services.
	 *
	 * @var LocalSite */
	private $site;
	/** Destination-owned runtime.
	 *
	 * @var bool */
	private $running_site;
	/** A reset is running: it is never held back by Elementor's "Hide title".
	 *
	 * @var bool */
	private $resetting = false;
	/** Construct a cheap shell.
	 *
	 * @param LocalSite $site Services.
	 * @param bool      $running_site Actual runtime.
	 */
	public function __construct( LocalSite $site, bool $running_site ) {
		$this->site         = $site;
		$this->running_site = $running_site;
	}
	/** Reads in the staging scope, writes through the shared adapter runtime.
	 *
	 * @param StagingScope         $scope Read scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime bound to this type.
	 */
	public function for_scope( StagingScope $scope, AdapterRuntimeClient $runtime ): ResourceAdapter {
		return new ScopedLayoutAdapter( $this, $scope, $runtime );
	}
	/** Drop this owner's cached metadata, filled by another request.
	 *
	 * @param string $local_key Owner key.
	 */
	public function invalidate( string $local_key ): void {
		if ( ctype_digit( $local_key ) ) {
			clean_post_cache( (int) $local_key );
		}
	}

	/** Stable overlay identity.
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
		return __( 'Page layout', 'stagebridge' );
	}
	/** Review labels of every layout field.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array {
		return Manifest::labels();
	}
	/** Heading of the layout setting checkboxes. */
	public function legend(): string {
		return __( 'Page layout settings to copy', 'stagebridge' );
	}
	/** Merge fields independently. */
	public function get_merge_strategy(): string {
		return self::MERGE_FIELDS;
	}
	/** Astra or an Astra child theme is the active theme. Versions are information only. */
	public function source_active(): bool {
		return Manifest::active();
	}
	/** Export field holding the owner's UUID. */
	public function owner_field(): string {
		return 'post';
	}
	/** Owner's existing identity on this site; never assigns one.
	 *
	 * @param string $local_key Key (the owner's post ID).
	 */
	public function owner_uuid( string $local_key ): ?string {
		return ctype_digit( $local_key ) ? $this->site->references()->post_uuid( (int) $local_key, false ) : null;
	}
	/** Essential repair happens before selected writes succeed. */
	public function repairs_derived_data(): bool {
		return true;
	}
	/** Site-local runtime facts.
	 *
	 * @return array<string,string>
	 */
	public function platform(): array {
		return Manifest::platform();
	}
	/** Astra (or a child theme) active on both sites, each with a recorded version that passes
	 * the version format check (Daniel: "Any version that passes the format check"). The stored
	 * values are then validated one by one.
	 *
	 * @param array<string,string> $source Source facts.
	 * @phpstan-impure Reads this site's options.
	 */
	public function requirement( array $source ): ?string {
		$theirs = (string) ( $source['version'] ?? '' );
		$ours   = Manifest::version();
		$shown  = static function ( string $version ): string {
			return '' !== $version ? $version : __( 'not recorded', 'stagebridge' );
		};
		if ( 'yes' !== ( $source['active'] ?? '' ) || ! $this->source_active() ) {
			/* translators: 1: source Astra version, 2: destination Astra version. */
			return sprintf( __( 'Layouts need Astra or an Astra child theme as the active theme on both sites. Astra version on the source: %1$s; on the destination: %2$s. Switch the theme separately and plan again.', 'stagebridge' ), $shown( $theirs ), $shown( $ours ) );
		}
		if ( '' === Manifest::checked_version( $theirs ) || '' === $ours ) {
			/* translators: 1: source Astra version, 2: destination Astra version. */
			return sprintf( __( 'Layouts need a recorded Astra version on both sites, and one site has none StageBridge can read. Recorded Astra version on the source: %1$s; on the destination: %2$s. Open the WordPress dashboard on that site once so Astra records its version, then plan again.', 'stagebridge' ), $shown( $theirs ), $shown( $ours ) );
		}
		return null;
	}
	/** Never run coordinator-loaded theme APIs in a database scope. */
	public function runtime_requirement(): ?string {
		return $this->running_site && $this->source_active() && defined( 'ASTRA_THEME_VERSION' ) ? null : __( 'Layouts need a fresh destination request with Astra or an Astra child theme active. No settings were written.', 'stagebridge' );
	}
	/** Semantic selections. */
	public function compatibility_tier(): string {
		return self::TIER_SEMANTIC;
	}
	/** Limits visible without reading dormant metadata.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		return array( __( 'Astra layouts: only page and post layout controls with values Astra itself offers travel. A setting with another value stays as it is on both sites. Unknown settings, backgrounds, legacy layouts and Astra Pro data stay local. A site without Astra active keeps its data and baselines.', 'stagebridge' ) );
	}
	/** Inherited layouts depend on destination global settings.
	 *
	 * @param string $local_key Key.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return array( __( 'Inherited and default layouts use the destination Astra global settings. Unknown Astra settings are preserved and are not copied.', 'stagebridge' ) );
	}
	/** Owner label.
	 *
	 * @param string $local_key Key.
	 */
	public function label( string $local_key ): string {
		/* translators: %s: page or post title. */
		return sprintf( __( 'Astra layout: %s', 'stagebridge' ), get_the_title( (int) $local_key ) );
	}
	/** Dormant layout storage (an owned setting on any page or post, any status) needs creation-time coverage.
	 *
	 * Pages and posts alone are not Astra data: a pair made without Astra and without
	 * owned settings records layouts as covered. A failed read counts as data.
	 */
	public function has_creation_data(): bool {
		global $wpdb;
		$args = array_merge( array( $wpdb->postmeta, $wpdb->posts ), Manifest::keys(), array( 'post', 'page' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded creation coverage, including dormant layouts.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT EXISTS(SELECT 1 FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key IN (' . implode( ', ', array_fill( 0, count( Manifest::keys() ), '%s' ) ) . ') AND p.post_type IN (%s, %s) LIMIT 1)', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per fixed manifest key.
				$args
			)
		);
		return '' !== $wpdb->last_error || null === $found || '0' !== (string) $found;
	}
	/** Every eligible owner, including empty layouts for field-level deletion attribution.
	 *
	 * @return iterable<DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->discover_keys( $this->discovery_keys() );
	}
	/** Layouts page their discovery. The filter lets a host go back to reading every owner in one request. */
	public function pages_discovery(): bool {
		/** This filter is documented in Yoast/PostAdapter.php. */
		return (bool) apply_filters( 'stagebridge_page_discovery', true, self::TYPE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- StageBridge's own hook.
	}
	/** IDs of the eligible owners, ascending, read without meta. Their derived identities are mapped here, before a page compares the sites.
	 *
	 * @return list<string>
	 */
	public function discovery_keys(): array {
		if ( ! $this->source_active() ) {
			return array();
		}
		global $wpdb;
		$last = 0;
		$keys = array();
		do {
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type IN (%s, %s) AND post_status NOT IN (%s, %s) AND ID > %d ORDER BY ID LIMIT %d', $wpdb->posts, 'post', 'page', 'trash', 'auto-draft', $last, 500 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded owner discovery only during planning.
			_prime_post_caches( $ids, false, false );
			$this->site->references()->prime( $ids, array() );
			$derived = array();
			foreach ( $ids as $id ) {
				$last  = $id;
				$owner = $this->site->references()->post_uuid( $id );
				if ( null !== $owner ) {
					$derived[ (string) $id ] = self::uuid( $owner );
				}
			}
			// Written only once; later plans only read it. An existing other identity is kept.
			$this->site->references()->map_derived( self::TYPE, $derived );
			$this->site->references()->forget_primed();
			\StageBridge\WordPress\PostCaches::forget( $ids );
			array_push( $keys, ...array_map( 'strval', array_keys( $derived ) ) );
			$count = count( $ids );
		} while ( 500 === $count );
		return $keys;
	}
	/** What discover() yields for these owner IDs, a page at a time: the meta of the page is loaded together and dropped after it.
	 *
	 * @param string[] $keys Owner IDs from discovery_keys().
	 * @return iterable<DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		if ( ! $this->source_active() ) {
			return;
		}
		foreach ( array_chunk( array_map( 'intval', $keys ), 100 ) as $chunk ) {
			\StageBridge\WordPress\PostCaches::load_posts( $chunk, false );
			try {
				foreach ( $chunk as $id ) {
					$owner = $this->eligible( (string) $id ) ? $this->site->references()->post_uuid( $id ) : null;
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
				\StageBridge\WordPress\PostCaches::forget( $chunk );
			}
		}
	}
	/** Which of these IDs discover() yields, without reading any meta.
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
				if ( $this->eligible( (string) $id ) && null !== $this->site->references()->post_uuid( $id, false ) ) {
					$found[] = (string) $id;
				}
			}
			\StageBridge\WordPress\PostCaches::forget( $chunk );
		}
		return $found;
	}
	/** Bytes of meta loading each owner takes: a page loads it whole.
	 *
	 * @param string[] $keys Owner IDs.
	 * @return array<int|string, int>
	 */
	public function discovery_weights( array $keys ): array {
		$weights = array();
		foreach ( \StageBridge\WordPress\PostCaches::weights( array_map( 'intval', $keys ) ) as $id => $bytes ) {
			$weights[ (string) $id ] = $bytes;
		}
		return $weights;
	}
	/** Owner exists and is eligible.
	 *
	 * @param string $key Key.
	 */
	private function eligible( string $key ): bool {
		$post = ctype_digit( $key ) ? get_post( (int) $key ) : null;
		return $post instanceof \WP_Post && ! \StageBridge\WordPress\ManagedPosts::covers( $post ) && in_array( $post->post_type, array( 'post', 'page' ), true ) && ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true );
	}
	/** Portable state; no synthetic registered-meta defaults, and Astra's empty or default values
	 * count as no setting (Manifest::is_unset()), so a block editor save of untouched controls is no change.
	 *
	 * @param string $local_key Key.
	 * @return array<string,mixed>
	 */
	public function export( string $local_key ): array {
		if ( ! $this->eligible( $local_key ) ) {
			return array();
		}
		$payload = array( 'post' => $this->site->references()->post_uuid( (int) $local_key ) );
		foreach ( Manifest::keys() as $key ) {
			$value = self::stored( (int) $local_key, $key );
			if ( null !== $value ) {
				$payload[ $key ] = $value;
			}
		}
		return $payload;
	}
	/** The layout as releases before 2026-11-02 exported it, keeping Astra's empty and default
	 * values, so undo can recognise the fingerprints their deployments recorded.
	 *
	 * @param string $local_key Key.
	 * @return array<string,mixed>
	 */
	public function legacy_export( string $local_key ): array {
		if ( ! $this->eligible( $local_key ) ) {
			return array();
		}
		$payload = array( 'post' => $this->site->references()->post_uuid( (int) $local_key ) );
		foreach ( Manifest::keys() as $key ) {
			if ( metadata_exists( 'post', (int) $local_key, $key ) ) {
				$values          = get_post_meta( (int) $local_key, $key, false );
				$payload[ $key ] = 1 === count( $values ) && Manifest::valid( $key, $values[0] ) ? $values[0] : array( 'unsupported' => Fingerprint::value( $values ) );
			}
		}
		return $payload;
	}
	/** An older payload in today's form: Astra's empty and default values are no setting.
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return array<string,mixed>
	 */
	public function current_form( array $payload ): array {
		return self::without_unset( $payload );
	}
	/** A field's portable value on a page, or null when it has none: no metadata, or Astra's empty
	 * or default value, which Astra reads the same way (Manifest::is_unset()). Comparison, the
	 * review's field list and authorship (LayoutChanges) all read fields through this.
	 *
	 * @param int    $id Owner.
	 * @param string $key Field.
	 * @return mixed
	 */
	public static function stored( int $id, string $key ) {
		if ( ! metadata_exists( 'post', $id, $key ) ) {
			return null;
		}
		$values = get_post_meta( $id, $key, false );
		if ( 1 === count( $values ) && Manifest::is_unset( $key, $values[0] ) ) {
			return null;
		}
		// An unrecognised value becomes an opaque marker; never serialize arbitrary extension data.
		return 1 === count( $values ) && Manifest::valid( $key, $values[0] ) ? $values[0] : array( 'unsupported' => Fingerprint::value( $values ) );
	}
	/** A payload without fields whose value Astra reads as unset, as export() gives it.
	 *
	 * @param array<string,mixed> $payload Values.
	 * @return array<string,mixed>
	 */
	private static function without_unset( array $payload ): array {
		foreach ( $payload as $field => $value ) {
			if ( Manifest::is_unset( (string) $field, $value ) ) {
				unset( $payload[ $field ] );
			}
		}
		return $payload;
	}
	/** Fresh fingerprint.
	 *
	 * @param string $local_key Key.
	 */
	public function fingerprint( string $local_key ): ?string {
		$payload = $this->export( $local_key );
		if ( array() === $payload || ( 1 === count( $payload ) && metadata_exists( 'post', (int) $local_key, self::REMOVED_META ) ) ) {
			return null;
		}
		return Fingerprint::of( $payload );
	}
	/** Field hashes.
	 *
	 * @param string $local_key Key.
	 * @return array<string,string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return Fingerprint::fields( $this->export( $local_key ) );
	}
	/** Authored final states, including explicit deletion markers.
	 *
	 * @param string $local_key Key.
	 * @param int    $since Baseline time.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array {
		// The identity LayoutChanges records under: the one this layout has on this site.
		$identity = $this->site->references()->known( self::TYPE, $local_key );
		$all      = PersonChanges::saving_now() || null === $identity;
		$record   = $all ? array() : PersonChanges::load();
		$hashes   = $this->field_fingerprints( $local_key );
		$fields   = array();
		// Records from before 2026-11-02 kept Astra's empty and default values as their hash.
		$empty = array( Fingerprint::value( '' ), Fingerprint::value( 'default' ) );
		foreach ( Manifest::keys() as $field ) {
			if ( $all || PersonChanges::is_person_change( $record, $identity . ':' . $field, $hashes[ $field ] ?? PersonChanges::DELETED, $since, $empty ) ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}
	/** Fields this site cannot take part in now: an unrecognised stored value, container
	 * settings Astra ignores until it migrates the page's legacy storage, or container
	 * settings this site's Astra (older than 4.2) does not have.
	 *
	 * @param string $local_key Key.
	 * @return array<string,string>
	 */
	public function unsupported_fields( string $local_key ): array {
		return $this->site_unsupported( $local_key, true );
	}
	/** Unsupported fields, optionally without the Elementor "Hide title" disagreement.
	 *
	 * @param string $local_key Key.
	 * @param bool   $elementor Include a title setting that disagrees with Elementor's "Hide title".
	 * @return array<string,string>
	 */
	private function site_unsupported( string $local_key, bool $elementor ): array {
		if ( ! $this->eligible( $local_key ) ) {
			return array();
		}
		$id      = (int) $local_key;
		$fields  = array();
		$payload = $this->export( $local_key );
		$invalid = array();
		foreach ( Manifest::keys() as $field ) {
			if ( array_key_exists( $field, $payload ) && ! Manifest::valid( $field, $payload[ $field ] ) ) {
				$invalid[] = $field;
			}
		}
		$version = Manifest::version();
		$older   = Manifest::before_containers( $version );
		// Astra's own test: a non-empty legacy value and no migration flag (astra_toggle_layout()).
		$legacy        = ! $older && ! empty( get_post_meta( $id, Manifest::LEGACY_LAYOUT, true ) ) && 'set' !== get_post_meta( $id, Manifest::MIGRATED_FLAG, true );
		$title_differs = $elementor && ! in_array( 'site-post-title', $invalid, true ) && self::title_disagrees( $id, $payload );
		if ( array() === $invalid && ! $older && ! $legacy && ! $title_differs ) {
			return array();
		}
		// Notes only now: labels are translated just for a field that needs one.
		$labels = Manifest::labels();
		$title  = get_the_title( $id );
		foreach ( $invalid as $field ) {
			/* translators: 1: page or post title, 2: setting name. */
			$fields[ $field ] = sprintf( __( 'Astra layout of “%1$s”: %2$s has a value StageBridge does not recognise on one of the sites, so it stays as it is on both sites. Choose it again in the editor to sync it.', 'stagebridge' ), $title, $labels[ $field ] );
		}
		if ( $title_differs ) {
			$fields['site-post-title'] = self::title_note( $title );
		}
		foreach ( ( $older || $legacy ) ? Manifest::CONTAINER_FIELDS : array() as $field ) {
			$fields[ $field ] = $fields[ $field ] ?? ( $older
				/* translators: 1: page or post title, 2: setting name, 3: Astra version on that site. */
				? sprintf( __( 'Astra layout of “%1$s”: %2$s stays as it is on both sites, because it was added in Astra 4.2 and one of the sites has Astra %3$s. Update Astra there, then plan again.', 'stagebridge' ), $title, $labels[ $field ], $version )
				/* translators: 1: page or post title, 2: setting name. */
				: sprintf( __( 'Astra layout of “%1$s”: %2$s stays as it is on both sites, because Astra still reads this page’s container from its storage from before Astra 4.2 on one of the sites. Open the page there in the WordPress editor and update it so Astra moves it, then plan again.', 'stagebridge' ), $title, $labels[ $field ] ) );
		}
		return $fields;
	}
	/** Complete restore uses the manifest mask, including absent settings, except unsupported ones.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		// Settings this site cannot support are kept as they are, never reset. A reset also takes
		// along a title setting that disagrees with Elementor's "Hide title".
		$keep = null === $local_key ? array() : $this->site_unsupported( $local_key, ! $this->resetting );
		return $this->apply_fields( $uuid, $local_key, $payload, array_values( array_diff( Manifest::keys(), array_keys( $keep ) ) ), $operation_id );
	}
	/** Patch approved fields, then complete theme repair on every retry.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Operation.
	 * @throws \RuntimeException If runtime, owner or storage is unsupported.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		// Older payloads and recovery copies may still hold Astra's empty or default values: no setting.
		$payload = self::without_unset( $payload );
		$owner   = $payload['post'] ?? null;
		if ( ! is_string( $owner ) ) {
			$owner = null === $local_key ? null : $this->site->references()->post_uuid( (int) $local_key );
		}
		$id = is_string( $owner ) && Uuid::is_valid( $owner ) && self::uuid( $owner ) === $uuid ? $this->site->references()->local_post( $owner ) : null;
		if ( null === $id || ! $this->eligible( (string) $id ) || ( null !== $local_key && (string) $id !== $local_key ) ) {
			throw new \RuntimeException( esc_html__( 'The Astra layout owner must arrive by StageBridge identity before its settings can be copied.', 'stagebridge' ) );
		}
		// The planning-time "Hide title" check is replaced here by one on the state this write
		// leaves: a deployment's own Elementor document item runs first and may have brought the
		// destination's "Hide title" along.
		$unsupported = $this->site_unsupported( (string) $id, false );
		if ( ! $this->resetting && in_array( 'site-post-title', $fields, true ) ) {
			$now   = $this->export( (string) $id );
			$after = $now;
			unset( $after['site-post-title'] );
			if ( array_key_exists( 'site-post-title', $payload ) ) {
				$after['site-post-title'] = $payload['site-post-title'];
			}
			// Only a write that changes the stored title setting, into a state that disagrees.
			$changes = array_key_exists( 'site-post-title', $now ) !== array_key_exists( 'site-post-title', $after )
				|| ( $now['site-post-title'] ?? null ) !== ( $after['site-post-title'] ?? null );
			if ( $changes && self::title_disagrees( $id, $after ) ) {
				// Elementor's next save would make Astra undo it, so write nothing at all.
				throw new \RuntimeException( esc_html( self::title_note( get_the_title( $id ) ) ) );
			}
		}
		foreach ( $fields as $field ) {
			if ( 'post' === $field ) {
				continue;
			}
			if ( isset( $unsupported[ $field ] ) ) {
				throw new \RuntimeException( esc_html( $unsupported[ $field ] ) );
			}
			if ( ! Manifest::owns( $field ) || ( array_key_exists( $field, $payload ) && ! Manifest::valid( $field, $payload[ $field ] ) ) ) {
				throw new \RuntimeException( esc_html__( 'Unsupported Astra layout selection. No settings were written.', 'stagebridge' ) );
			}
		}
		foreach ( $fields as $field ) {
			if ( 'post' === $field ) {
				continue;
			}
			if ( array_key_exists( $field, $payload ) ) {
				update_post_meta( $id, $field, wp_slash( $payload[ $field ] ) );
			} else {
				delete_post_meta( $id, $field );
			}
		}
		self::end_reset( $id );
		if ( $fields ) {
			$this->regenerate( array( (string) $id ) );
		}
		$this->site->references()->map( $uuid, self::TYPE, (string) $id );
		return (string) $id;
	}
	/** Fresh selected verification after essential cache repair.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string[]            $fields Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		clean_post_cache( (int) $local_key );
		return null === $this->runtime_requirement() && Fingerprint::of( FieldSelection::values( $this->export( $local_key ), $fields ) ) === Fingerprint::of( FieldSelection::values( self::without_unset( $payload ), $fields ) );
	}
	/** Reset this layout to the theme defaults; never touches the owner or unknown settings.
	 *
	 * Only used to undo a deployment that created the layout. The receipt is the
	 * absence evidence the undo verifies; the next approved write removes it.
	 *
	 * @param string $local_key Key.
	 * @param string $operation_id Operation.
	 * @throws \RuntimeException When a setting this site cannot support would stay.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		// A stored setting this site cannot support would stay, so the layout could never be absent: write nothing.
		$keep = array_intersect_key( $this->site_unsupported( $local_key, false ), $this->export( $local_key ) );
		if ( array() !== $keep ) {
			throw new \RuntimeException( esc_html( implode( ' ', $keep ) ) );
		}
		$owner = $this->owner_uuid( $local_key );
		if ( null !== $owner ) {
			// An undo removing a created layout runs before its page's own Elementor document is
			// undone, so "Hide title" may still be on; the reset takes the title setting along anyway.
			$this->resetting = true;
			try {
				$this->apply( self::uuid( $owner ), $local_key, array( 'post' => $owner ), $operation_id );
			} finally {
				$this->resetting = false;
			}
			update_post_meta( (int) $local_key, self::REMOVED_META, $operation_id );
		}
	}
	/** Note for a title setting that disagrees with Elementor's "Hide title".
	 *
	 * @param string $title Page or post title.
	 */
	private static function title_note( string $title ): string {
		/* translators: %s: page or post title. */
		return sprintf( __( 'Astra layout of “%s”: Elementor’s “Hide title” setting and Astra’s page title setting differ on this page on one of the sites, so the page title setting stays as it is on both sites until they match. In Elementor, set “Hide title” on that page to the setting you want there, then plan again.', 'stagebridge' ), $title );
	}
	/** Whether an Elementor-built page's title setting is not what Astra's Elementor sync makes of
	 * "Hide title" (Astra_Elementor_Editor_Settings::sync_save_settings(): "yes" is "disabled",
	 * anything else removes the setting). Reads Elementor's page settings; never writes them.
	 *
	 * @param int                 $id      Page.
	 * @param array<string,mixed> $payload Exported layout.
	 */
	private static function title_disagrees( int $id, array $payload ): bool {
		if ( 'builder' !== get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			return false;
		}
		$settings = get_post_meta( $id, '_elementor_page_settings', true );
		if ( is_array( $settings ) && 'yes' === ( $settings['hide_title'] ?? null ) ) {
			return 'disabled' !== ( $payload['site-post-title'] ?? null );
		}
		return array_key_exists( 'site-post-title', $payload );
	}
	/** Drop the receipt of an earlier reset once the layout is written again.
	 *
	 * @param int $id Owner.
	 */
	public static function end_reset( int $id ): void {
		if ( metadata_exists( 'post', $id, self::REMOVED_META ) ) {
			delete_post_meta( $id, self::REMOVED_META );
		}
	}
	/** Astra free renders per-page CSS from metadata; its public API invalidates optional addon assets.
	 *
	 * @param string[] $local_keys Affected owners.
	 * @throws \RuntimeException When not in the destination runtime.
	 */
	public function regenerate( array $local_keys ): void {
		$problem = $this->runtime_requirement();
		if ( null !== $problem ) {
			throw new \RuntimeException( esc_html( $problem ) );
		}
		foreach ( $local_keys as $key ) {
			clean_post_cache( (int) $key );
		}
		if ( $local_keys && function_exists( 'astra_clear_all_assets_cache' ) ) {
			astra_clear_all_assets_cache();
		}
	}
}
