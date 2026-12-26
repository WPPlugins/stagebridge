<?php
/**
 * A WordPress adapter running against the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\HoldsLinks;
use StageBridge\Kernel\Contracts\KeepsPostsPerSite;
use StageBridge\Kernel\Contracts\KeepsRemoved;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\NamesOtherResources;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Contracts\ExportsWithFingerprint;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\WeighsDiscoveryKeys;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\RestoredLast;
use StageBridge\Kernel\Contracts\TellsPersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * Runs every call of a staging adapter inside the staging scope, so one
 * kernel in the live request can drive the adapters of both sites.
 *
 * Discovery is collected inside the scope, because a generator would
 * otherwise run after the scope has closed.
 *
 * Use wrap() so adapters keep the contracts the kernel looks for: the
 * plugin contract, telling person changes apart and being restored last.
 */
class ScopedAdapter implements ResourceAdapter, ExportsWithFingerprint, PagesDiscovery, WeighsDiscoveryKeys, KeepsPostsPerSite, LinksGroupMembers, \StageBridge\Kernel\Contracts\FillsUnsaidFields, KeepsRemoved, \StageBridge\Kernel\Contracts\ComparesRemoved, \StageBridge\Kernel\Contracts\ReadsCreateTarget, \StageBridge\Kernel\Contracts\ItemGuard, NamesOtherResources, HoldsLinks, \StageBridge\Kernel\Contracts\MissesAfterUndo, \StageBridge\Kernel\Contracts\ResumesRemoval, \StageBridge\Kernel\Contracts\KnowsLibraryFiles {

	/**
	 * Staging adapter.
	 *
	 * @var ResourceAdapter
	 */
	protected $inner;

	/**
	 * Scope.
	 *
	 * @var StagingScope
	 */
	protected $scope;

	/**
	 * Constructor.
	 *
	 * @param ResourceAdapter $inner Adapter built for the staging site.
	 * @param StagingScope    $scope Scope.
	 */
	public function __construct( ResourceAdapter $inner, StagingScope $scope ) {
		$this->inner = $inner;
		$this->scope = $scope;
	}

	/**
	 * Scoped adapter keeping the contracts the kernel looks for.
	 *
	 * @param ResourceAdapter $inner Adapter built for the staging site.
	 * @param StagingScope    $scope Scope.
	 * @throws \LogicException When selected and legacy capabilities cannot both be preserved.
	 */
	public static function wrap( ResourceAdapter $inner, StagingScope $scope ): ResourceAdapter {
		if ( $inner instanceof PluginAdapter ) {
			if ( $inner instanceof SelectedFields && $inner instanceof \StageBridge\Kernel\Contracts\LegacyPayload ) {
				throw new \LogicException( 'A scoped adapter cannot combine SelectedFields and LegacyPayload.' );
			}
			if ( $inner instanceof SelectedFields ) {
				return new ScopedSelectedAdapter( $inner, $scope );
			}
			return $inner instanceof \StageBridge\Kernel\Contracts\LegacyPayload
				? new ScopedLegacyPluginAdapter( $inner, $scope )
				: new ScopedPluginAdapter( $inner, $scope );
		}
		if ( $inner instanceof TellsPersonChanges ) {
			return new ScopedPersonChangesAdapter( $inner, $scope );
		}
		if ( $inner instanceof RestoredLast ) {
			return new ScopedRestoredLastAdapter( $inner, $scope );
		}
		return $inner instanceof \StageBridge\Kernel\Contracts\LegacyPayload
			? new ScopedLegacyAdapter( $inner, $scope )
			: new self( $inner, $scope );
	}

	/**
	 * Resource type.
	 */
	public function get_type(): string {
		return $this->inner->get_type();
	}

	/**
	 * Merge strategy.
	 */
	public function get_merge_strategy(): string {
		return $this->inner->get_merge_strategy();
	}

	/**
	 * Every resource, read inside the scope.
	 *
	 * @return list<\StageBridge\Kernel\Resources\DiscoveredResource>
	 */
	public function discover(): iterable {
		return $this->scope->run(
			function (): array {
				$found = array();
				foreach ( $this->inner->discover() as $resource ) {
					$found[] = $resource;
				}
				return $found;
			}
		);
	}

	/**
	 * The posts staging keeps for itself, when the staging adapter is one of posts, read inside the scope.
	 *
	 * @return list<string>
	 */
	public function kept_posts(): array {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsPostsPerSite ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner ): array {
				return $inner->kept_posts();
			}
		);
	}

	/**
	 * Whether the staging adapter keeps its deleted resources (in the trash).
	 */
	public function keeps_removed(): bool {
		return $this->inner instanceof KeepsRemoved && $this->inner->keeps_removed();
	}

	/**
	 * Whether staging keeps the resource at a local key deleted, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function kept_removed( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return false;
		}
		return (bool) $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->kept_removed( $local_key );
			}
		);
	}

	/**
	 * Whether what is left of a resource is the rest of a removal that was cut off, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function rest_of_removal( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ResumesRemoval ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->rest_of_removal( $local_key );
			}
		);
	}

	/**
	 * Which records of staging's media library name these files, read inside the scope.
	 *
	 * @param string[] $paths Portable paths under uploads/.
	 * @param bool     $trashed Whether a record a person put in the trash counts.
	 * @return array<string, list<string>>
	 */
	public function library_files( array $paths, bool $trashed = true ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsLibraryFiles ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $paths, $trashed ): array {
				return $inner->library_files( $paths, $trashed );
			}
		);
	}

	/**
	 * What a resource Undo made again on staging still misses, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function missing_after_undo( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MissesAfterUndo ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->missing_after_undo( $local_key );
			}
		);
	}

	/**
	 * Payload of a resource staging keeps removed, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>|null
	 */
	public function export_removed( string $local_key ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?array {
				return $inner->export_removed( $local_key );
			}
		);
	}

	/**
	 * What keeps a resource removed on staging, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function removed_state( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->removed_state( $local_key );
			}
		);
	}

	/**
	 * Fingerprint a resource staging keeps removed had in use, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function removed_fingerprint( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ComparesRemoved ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->removed_fingerprint( $local_key );
			}
		);
	}

	/**
	 * What a resource staging keeps removed held in use, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>|null
	 */
	public function removed_in_use( string $local_key ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ComparesRemoved ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?array {
				return $inner->removed_in_use( $local_key );
			}
		);
	}

	/**
	 * Put a resource staging keeps removed back as it was, inside the scope.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string               $local_key    Local key.
	 * @param array<string, mixed> $payload      What export_removed() read.
	 * @param string               $operation_id Operation ID.
	 * @throws \RuntimeException When the staging adapter does not keep removed resources.
	 */
	public function restore_removed( string $uuid, string $local_key, array $payload, string $operation_id ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			throw new \RuntimeException( 'This adapter does not keep removed resources.' );
		}
		$this->scope->run(
			static function () use ( $inner, $uuid, $local_key, $payload, $operation_id ): void {
				$inner->restore_removed( $uuid, $local_key, $payload, $operation_id );
			}
		);
	}

	/**
	 * Whether an earlier restore of a resource staging keeps removed stopped part way, read inside the scope.
	 *
	 * @param string               $local_key    Local key.
	 * @param array<string, mixed> $payload      What export_removed() read.
	 * @param string               $operation_id Operation ID.
	 */
	public function resumes_restore( string $local_key, array $payload, string $operation_id ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return false;
		}
		return (bool) $this->scope->run(
			static function () use ( $inner, $local_key, $payload, $operation_id ): bool {
				return $inner->resumes_restore( $local_key, $payload, $operation_id );
			}
		);
	}

	/**
	 * Record again on staging what a resource StageBridge removed to undo its own creation holds now.
	 *
	 * @param string $local_key Local key.
	 */
	public function refresh_undone( string $local_key ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $local_key ): void {
				$inner->refresh_undone( $local_key );
			}
		);
	}

	/**
	 * Record on staging that StageBridge removed a resource to undo its own creation.
	 *
	 * @param string $local_key Local key.
	 */
	public function mark_undone( string $local_key ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $local_key ): void {
				$inner->mark_undone( $local_key );
			}
		);
	}

	/**
	 * Whether staging keeps a resource removed only by StageBridge undoing its own creation, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function undone( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return false;
		}
		return (bool) $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->undone( $local_key );
			}
		);
	}

	/**
	 * Whether the staging adapter pages its discovery.
	 */
	public function pages_discovery(): bool {
		return $this->inner instanceof PagesDiscovery && $this->inner->pages_discovery();
	}

	/**
	 * Keys the staging adapter discovers, read inside the scope.
	 *
	 * @return list<string>
	 * @throws \LogicException When the staging adapter does not page its discovery.
	 */
	public function discovery_keys(): array {
		$inner = $this->paging();
		return $this->scope->run(
			static function () use ( $inner ): array {
				return $inner->discovery_keys();
			}
		);
	}

	/**
	 * A page of staging resources, read inside the scope.
	 *
	 * @param string[] $keys Local keys.
	 * @return list<\StageBridge\Kernel\Resources\DiscoveredResource>
	 */
	public function discover_keys( array $keys ): iterable {
		$inner = $this->paging();
		return $this->scope->run(
			static function () use ( $inner, $keys ): array {
				$found = array();
				foreach ( $inner->discover_keys( $keys ) as $resource ) {
					$found[] = $resource;
				}
				return $found;
			}
		);
	}

	/**
	 * Which keys the staging adapter discovers, read inside the scope.
	 *
	 * @param string[] $keys Local keys.
	 * @return list<string>
	 */
	public function discovers( array $keys ): array {
		$inner = $this->paging();
		return $this->scope->run(
			static function () use ( $inner, $keys ): array {
				return $inner->discovers( $keys );
			}
		);
	}

	/**
	 * Bytes the staging adapter reads for each key, read inside the scope.
	 * An adapter that does not weigh its keys has none worth counting.
	 *
	 * @param string[] $keys Local keys.
	 * @return array<int|string, int>
	 */
	public function discovery_weights( array $keys ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof WeighsDiscoveryKeys ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $keys ): array {
				return $inner->discovery_weights( $keys );
			}
		);
	}

	/**
	 * The staging adapter as one that pages its discovery.
	 *
	 * @throws \LogicException When it does not.
	 */
	private function paging(): PagesDiscovery {
		if ( ! $this->inner instanceof PagesDiscovery ) {
			throw new \LogicException( 'The staging adapter does not page its discovery.' );
		}
		return $this->inner;
	}

	/**
	 * What the staging adapter finds where a create would write (ReadsCreateTarget), null when it does not say.
	 *
	 * @param array<string, mixed> $payload Portable payload of the source.
	 * @return array{key: string, fingerprint: string|null}|null
	 */
	public function create_target( array $payload ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ReadsCreateTarget ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): ?array {
				return $inner->create_target( $payload );
			}
		);
	}

	/**
	 * Current fingerprint.
	 *
	 * @param string $local_key Local key.
	 */
	public function fingerprint( string $local_key ): ?string {
		return $this->scope->run(
			function () use ( $local_key ): ?string {
				return $this->inner->fingerprint( $local_key );
			}
		);
	}

	/**
	 * Field fingerprints.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, string>
	 */
	public function field_fingerprints( string $local_key ): array {
		return $this->scope->run(
			function () use ( $local_key ): array {
				return $this->inner->field_fingerprints( $local_key );
			}
		);
	}

	/**
	 * The staging adapter's group link field, empty when it links no groups.
	 */
	public function group_field(): string {
		$inner = $this->inner;
		return $inner instanceof LinksGroupMembers ? $inner->group_field() : '';
	}

	/**
	 * Other members of a resource's group on staging.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_members( string $local_key ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof LinksGroupMembers ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->group_members( $local_key );
			}
		);
	}

	/**
	 * Local keys of the other members of a resource's group on staging, those in the trash included.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function group_member_keys( string $local_key ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof LinksGroupMembers ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->group_member_keys( $local_key );
			}
		);
	}

	/**
	 * A payload linked as its group would be on staging without some members.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @param string[]             $without   UUIDs of the members left out.
	 * @return array<string, mixed>
	 */
	public function link_without( string $local_key, array $payload, array $without ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof LinksGroupMembers ) {
			return $payload;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $payload, $without ): array {
				return $inner->link_without( $local_key, $payload, $without );
			}
		);
	}

	/**
	 * The staging adapter's payload linked through the group staging keeps.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array{payload: array<string, mixed>, others: array<string, string>}|null
	 */
	public function link_kept( string $local_key, array $payload ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof LinksGroupMembers ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $payload ): ?array {
				return $inner->link_kept( $local_key, $payload );
			}
		);
	}

	/**
	 * A payload with the fields it says nothing about as the staging resource holds them.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload.
	 * @return array<string, mixed>
	 */
	public function fill_unsaid( string $local_key, array $payload ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\FillsUnsaidFields ) {
			return $payload;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $payload ): array {
				return $inner->fill_unsaid( $local_key, $payload );
			}
		);
	}

	/**
	 * Why staging would refuse a write, or null.
	 *
	 * @param string|null          $local_key Local key, null when new.
	 * @param array<string, mixed> $payload   Payload.
	 */
	public function write_refusal( ?string $local_key, array $payload ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof LinksGroupMembers ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $payload ): ?string {
				return $inner->write_refusal( $local_key, $payload );
			}
		);
	}

	/**
	 * Why a resource stays as it is on staging, or null.
	 *
	 * @param string $local_key Local key.
	 */
	public function item_requirement( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ItemGuard ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->item_requirement( $local_key );
			}
		);
	}

	/**
	 * Why staging cannot use what a payload names, '' when it can.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 */
	public function target_problem( array $payload ): string {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return '';
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): string {
				return $inner->target_problem( $payload );
			}
		);
	}

	/**
	 * UUIDs a payload names that staging does not have.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacks( array $payload ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): array {
				return $inner->lacks( $payload );
			}
		);
	}

	/**
	 * Names of what a staging resource names, by UUID.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, string>
	 */
	public function targets( string $local_key ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->targets( $local_key );
			}
		);
	}

	/**
	 * Whether a staging resource holds a link that cannot be read.
	 *
	 * @param string $local_key Local key.
	 */
	public function points_nowhere( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->points_nowhere( $local_key );
			}
		);
	}

	/**
	 * Whether a staging resource holds a link, readable or not.
	 *
	 * @param string $local_key Local key.
	 */
	public function points( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->points( $local_key );
			}
		);
	}

	/**
	 * UUIDs a payload's links name that staging does not have.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function lacking_links( array $payload ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof HoldsLinks ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): array {
				return $inner->lacking_links( $payload );
			}
		);
	}

	/**
	 * Link fields of a staging resource whose link cannot be read.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function lost_links( string $local_key ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof HoldsLinks ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->lost_links( $local_key );
			}
		);
	}

	/**
	 * A payload with the links it would empty for no reason as staging has them.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $payload   Payload to write.
	 * @param string[]             $absent    UUIDs that are not there and do not come.
	 * @param string[]             $lost      Fields the source lost without a person clearing them.
	 * @return array<string, mixed>
	 */
	public function keep_links( string $local_key, array $payload, array $absent, array $lost ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof HoldsLinks ) {
			return $payload;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $payload, $absent, $lost ): array {
				return $inner->keep_links( $local_key, $payload, $absent, $lost );
			}
		);
	}

	/**
	 * The staging adapter's counterpart of a resource, '' for none.
	 *
	 * @param string $local_key Local key.
	 */
	public function counterpart( string $local_key ): string {
		$inner = $this->inner;
		return $inner instanceof NamesOtherResources ? $inner->counterpart( $local_key ) : '';
	}

	/**
	 * The setting a payload relies on, as staging is now, '' for none.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 */
	public function relies_on( array $payload ): string {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return '';
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): string {
				return $inner->relies_on( $payload );
			}
		);
	}

	/**
	 * Whether two resources would name the same thing on staging.
	 *
	 * @param array<string, mixed>      $payload     Payload of the one that would be written.
	 * @param array<string, mixed>|null $counterpart Payload its counterpart will have, null when it stays as it is.
	 */
	public function names_same( array $payload, ?array $counterpart ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $payload, $counterpart ): bool {
				return $inner->names_same( $payload, $counterpart );
			}
		);
	}

	/**
	 * Pages staging's settings name.
	 *
	 * @return array<string, list<string>>
	 */
	public function named_pages(): array {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner ): array {
				return $inner->named_pages();
			}
		);
	}

	/**
	 * Whether the staging adapter reads payload and fingerprint together.
	 */
	public function exports_with_fingerprint(): bool {
		return $this->inner instanceof ExportsWithFingerprint && $this->inner->exports_with_fingerprint();
	}

	/**
	 * Payload and fingerprint of a staging resource from one read.
	 *
	 * @param string $local_key Local key.
	 * @return array{payload: array<string, mixed>, fingerprint: string}|null
	 * @throws \LogicException When the staging adapter cannot read both at once.
	 */
	public function export_with_fingerprint( string $local_key ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof ExportsWithFingerprint ) {
			throw new \LogicException( 'This adapter reads its payload and fingerprint separately.' );
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?array {
				return $inner->export_with_fingerprint( $local_key );
			}
		);
	}

	/**
	 * Portable payload.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, mixed>
	 */
	public function export( string $local_key ): array {
		return $this->scope->run(
			function () use ( $local_key ): array {
				return $this->inner->export( $local_key );
			}
		);
	}

	/**
	 * Create or replace a resource.
	 *
	 * @param string               $uuid         UUID.
	 * @param string|null          $local_key    Local key.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		return $this->scope->run(
			function () use ( $uuid, $local_key, $payload, $operation_id ): string {
				return $this->inner->apply( $uuid, $local_key, $payload, $operation_id );
			}
		);
	}

	/**
	 * Remove a resource.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Operation ID.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$this->scope->run(
			function () use ( $local_key, $operation_id ): void {
				$this->inner->remove( $local_key, $operation_id );
			}
		);
	}
}
