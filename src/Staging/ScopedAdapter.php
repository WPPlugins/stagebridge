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
use StageBridge\WordPress\StoredPost;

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
class ScopedAdapter implements ResourceAdapter, ExportsWithFingerprint, PagesDiscovery, WeighsDiscoveryKeys, KeepsPostsPerSite, LinksGroupMembers, \StageBridge\Kernel\Contracts\FillsUnsaidFields, KeepsRemoved, \StageBridge\Kernel\Contracts\ComparesRemoved, \StageBridge\Kernel\Contracts\ReadsCreateTarget, \StageBridge\Kernel\Contracts\ItemGuard, \StageBridge\Kernel\Contracts\MatchesNewResources, NamesOtherResources, HoldsLinks, \StageBridge\Kernel\Contracts\KnowsPictureUse, \StageBridge\Kernel\Contracts\NamesBelow, \StageBridge\Kernel\Contracts\MissesAfterUndo, \StageBridge\Kernel\Contracts\FollowsNewKey, \StageBridge\Kernel\Contracts\HoldsPlaces, \StageBridge\Kernel\Contracts\ChecksAddress, \StageBridge\Kernel\Contracts\FinishesOwnWrite, \StageBridge\Kernel\Contracts\KnowsFirstAttempt, \StageBridge\Kernel\Contracts\MendsStoppedWrite, \StageBridge\Kernel\Contracts\ReadsTogether, \StageBridge\Kernel\Contracts\ResumesRemoval, \StageBridge\Kernel\Contracts\KnowsHalfRemoved, \StageBridge\Kernel\Contracts\RefreshesUndoneTogether, \StageBridge\Kernel\Contracts\KeepsUnused, \StageBridge\Kernel\Contracts\KnowsLibraryFiles, \StageBridge\Kernel\Contracts\KnowsUnregistered, \StageBridge\Kernel\Contracts\LooksOnce, \StageBridge\Kernel\Contracts\WaitedFor, \StageBridge\Kernel\Contracts\FindsOwnCreation, \StageBridge\Kernel\Contracts\ProvesCreation, \StageBridge\Kernel\Contracts\KeepsUnknownFields, \StageBridge\Kernel\Contracts\OpensWithFields, \StageBridge\Kernel\Contracts\ClosesToVisitors, \StageBridge\Kernel\Contracts\NamesUncopiedFields, \StageBridge\Kernel\Contracts\RestoresOwnState {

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
	 * Fingerprint of the data a row keeps without using it, read inside the scope, null when there is none.
	 *
	 * @param string $local_key Local key.
	 */
	public function kept_unused( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KeepsUnused ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->kept_unused( $local_key );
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
	 * Whether a resource is its recovery copy less some fields, read inside the scope.
	 *
	 * @param string                                      $local_key Local key.
	 * @param array<string, mixed>                        $payload   Payload of the copy.
	 * @param list<array{0: string, 1: string|null}>|null $fields    Its fields of other plugins, null when the copy names none.
	 */
	public function half_removed( string $local_key, array $payload, ?array $fields ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsHalfRemoved ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $payload, $fields ): bool {
				return $inner->half_removed( $local_key, $payload, $fields );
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
	 * Attached file of a record of staging's media library, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function main_file( string $local_key ): string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsLibraryFiles ) {
			return '';
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): string {
				return $inner->main_file( $local_key );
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
	 * The field that holds the places, '' for a type without them (HoldsPlaces).
	 */
	public function places_field(): string {
		return $this->inner instanceof \StageBridge\Kernel\Contracts\HoldsPlaces ? $this->inner->places_field() : '';
	}

	/**
	 * Places a payload asks for, read inside the scope. None for a type without them.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return list<string>
	 */
	public function places_in( array $payload ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\HoldsPlaces ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): array {
				return $inner->places_in( $payload );
			}
		);
	}

	/**
	 * What holds each place, read inside the scope.
	 *
	 * @param string[] $places       Places.
	 * @param string   $operation_id Operation about to write, '' for none.
	 * @return array<string, string>
	 */
	public function place_holders( array $places, string $operation_id = '' ): array {
		$inner = $this->inner;
		if ( array() === $places || ! $inner instanceof \StageBridge\Kernel\Contracts\HoldsPlaces ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $places, $operation_id ): array {
				return $inner->place_holders( $places, $operation_id );
			}
		);
	}

	/**
	 * A payload with these places as well.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param string[]             $places  Places.
	 * @return array<string, mixed>
	 */
	public function with_places( array $payload, array $places ): array {
		return $this->inner instanceof \StageBridge\Kernel\Contracts\HoldsPlaces ? $this->inner->with_places( $payload, $places ) : $payload;
	}

	/**
	 * A payload without these places.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @param string[]             $places  Places.
	 * @return array<string, mixed>
	 */
	public function without_places( array $payload, array $places ): array {
		return $this->inner instanceof \StageBridge\Kernel\Contracts\HoldsPlaces ? $this->inner->without_places( $payload, $places ) : $payload;
	}

	/**
	 * Give places that are free, inside the scope.
	 *
	 * @param array<string, string> $places Places to local keys.
	 */
	public function give_places( array $places ): void {
		$inner = $this->inner;
		if ( array() !== $places && $inner instanceof \StageBridge\Kernel\Contracts\HoldsPlaces ) {
			$this->scope->run(
				static function () use ( $inner, $places ): void {
					$inner->give_places( $places );
				}
			);
		}
	}

	/**
	 * Point staging's own rows from the old key of a resource to its new one (FollowsNewKey).
	 *
	 * @param string $old_key Key the resource had.
	 * @param string $new_key Its key now.
	 */
	public function follow_new_key( string $old_key, string $new_key ): void {
		$inner = $this->inner;
		if ( $inner instanceof \StageBridge\Kernel\Contracts\FollowsNewKey ) {
			$this->scope->run(
				static function () use ( $inner, $old_key, $new_key ): void {
					$inner->follow_new_key( $old_key, $new_key );
				}
			);
		}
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
	 * Begin or continue the search for what uses pictures on staging, inside the scope.
	 *
	 * @param string[]                $keys  Keys or paths.
	 * @param bool                    $files Whether they are paths.
	 * @param array<string, mixed>    $state State.
	 * @param (callable(): bool)|null $spent Whether to stop.
	 * @return array<string, mixed>
	 */
	public function search_picture_use( array $keys, bool $files, array $state, ?callable $spent ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsPictureUse ) {
			return array(
				'keys'  => $keys,
				'done'  => true,
				'steps' => 0,
			);
		}
		return $this->scope->run(
			static function () use ( $inner, $keys, $files, $state, $spent ): array {
				return $inner->search_picture_use( $keys, $files, $state, $spent );
			}
		);
	}

	/**
	 * Bring it up to date, inside the scope.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>|null
	 */
	public function refresh_picture_use( array $state ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsPictureUse ) {
			return $state;
		}
		return $this->scope->run(
			static function () use ( $inner, $state ): ?array {
				return $inner->refresh_picture_use( $state );
			}
		);
	}

	/**
	 * Whether staging uses a picture, inside the scope.
	 *
	 * @param array<string, mixed> $state State.
	 * @param string               $key   Key or path.
	 */
	public function picture_in_use( array $state, string $key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsPictureUse ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $state, $key ): bool {
				return $inner->picture_in_use( $state, $key );
			}
		);
	}

	/**
	 * Drop what this request has read of a staging picture, inside the scope.
	 *
	 * @param string $local_key Attachment ID.
	 */
	public function forget_picture( string $local_key ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsPictureUse ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $local_key ): void {
				$inner->forget_picture( $local_key );
			}
		);
	}

	/**
	 * What stands right below staging's resources, read inside the scope.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return array<int|string, array<int|string, string>>
	 */
	public function names_below( array $local_keys ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\NamesBelow ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_keys ): array {
				return $inner->names_below( $local_keys );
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
	 * Record the marks of many resources on staging again, in one run of the scope.
	 *
	 * @param string[]         $keys  Local keys.
	 * @param callable(): bool $go_on Asked before each one.
	 * @return int How many are done.
	 */
	public function refresh_undone_together( array $keys, callable $go_on ): int {
		$inner = $this->inner;
		if ( ! $inner instanceof KeepsRemoved ) {
			return count( $keys );
		}
		return (int) $this->scope->run(
			static function () use ( $inner, $keys, $go_on ): int {
				if ( $inner instanceof \StageBridge\Kernel\Contracts\RefreshesUndoneTogether ) {
					return $inner->refresh_undone_together( $keys, $go_on );
				}
				$done = 0;
				foreach ( $keys as $key ) {
					if ( ! $go_on() ) {
						break;
					}
					$inner->refresh_undone( (string) $key );
					++$done;
				}
				return $done;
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
	 * What the staging adapter needs to know its own write again, read inside the scope, empty when it cannot tell.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Operation ID.
	 * @return array<string, string>
	 */
	public function write_mark( string $local_key, string $operation_id ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $operation_id ): array {
				return $inner->write_mark( $local_key, $operation_id );
			}
		);
	}

	/**
	 * The staging adapter's next apply() is the write of this mark.
	 *
	 * @param array<string, string> $mark Mark.
	 */
	public function writes_as( array $mark ): void {
		if ( $this->inner instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
			$this->inner->writes_as( $mark );
		}
	}

	/**
	 * Whether the staging resource holds only what an unfinished write of this mark left, read inside the scope.
	 *
	 * @param string                $local_key Local key.
	 * @param array<string, mixed>  $before    Payload before the write.
	 * @param array<string, mixed>  $target    Payload written.
	 * @param array<string, string> $mark      Mark.
	 */
	public function left_by_own_write( string $local_key, array $before, array $target, array $mark ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
			return false;
		}
		return (bool) $this->scope->run(
			static function () use ( $inner, $local_key, $before, $target, $mark ): bool {
				return $inner->left_by_own_write( $local_key, $before, $target, $mark );
			}
		);
	}

	/**
	 * Put right what an unfinished removal left on a staging resource, inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function mend_removal( string $local_key ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $local_key ): void {
				$inner->mend_removal( $local_key );
			}
		);
	}

	/**
	 * Put right what a stopped write left beside a staging resource, inside the scope.
	 *
	 * @param string                $local_key Local key.
	 * @param array<string, string> $mark      Mark.
	 */
	public function mend_write( string $local_key, array $mark ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MendsStoppedWrite ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $local_key, $mark ): void {
				$inner->mend_write( $local_key, $mark );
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
	 * Whether the staging adapter loads anything for a page.
	 */
	public function reads_together(): bool {
		return $this->inner instanceof \StageBridge\Kernel\Contracts\ReadsTogether && $this->inner->reads_together();
	}

	/**
	 * Nothing outside a run: the scope's cache starts empty with every run. read_together() keeps one run.
	 *
	 * @param string[] $keys Local keys.
	 */
	public function warm( array $keys ): void {
	}

	/**
	 * Read staging resources a page at a time, in one run of the scope.
	 *
	 * @template T
	 * @param string[]                             $keys Local keys.
	 * @param callable(ResourceAdapter, string): T $read Reads one resource.
	 * @return array<string, T>
	 */
	public function read_together( array $keys, callable $read ): array {
		$inner = $this->inner;
		return $this->scope->run(
			static function () use ( $inner, $keys, $read ): array {
				if ( $inner instanceof \StageBridge\Kernel\Contracts\ReadsTogether ) {
					return $inner->read_together( $keys, $read );
				}
				$out = array();
				foreach ( $keys as $key ) {
					$out[ (string) $key ] = $read( $inner, (string) $key );
				}
				return $out;
			}
		);
	}

	/**
	 * Look at what is kept on one post of staging in one run of the scope: its cache is new for each run and shared by all
	 * reads in it.
	 *
	 * @param string           $key  Local key of the post.
	 * @param callable(): bool $look Tells whether something changed.
	 */
	public function look_once( string $key, callable $look ): ?bool {
		return $this->scope->run(
			static function () use ( $key, $look ): ?bool {
				$before = StoredPost::marks( (int) $key );
				if ( $look() ) {
					return true;
				}
				return StoredPost::marks( (int) $key ) === $before ? false : null;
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
	 * What already has the address a write needs on staging, or null.
	 *
	 * @param string               $uuid         Resource UUID.
	 * @param string|null          $local_key    Local key the write goes to, null for a new one.
	 * @param array<string, mixed> $payload      Payload.
	 * @param string               $operation_id Operation ID.
	 * @return array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool}|null
	 */
	public function taken_address( string $uuid, ?string $local_key, array $payload, string $operation_id ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ChecksAddress ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $uuid, $local_key, $payload, $operation_id ): ?array {
				return $inner->taken_address( $uuid, $local_key, $payload, $operation_id );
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
	 * Match keys of the staging resources, read inside the scope, or null when the staging adapter matches none.
	 *
	 * @return array<int|string, string>|null
	 */
	public function new_match_keys(): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MatchesNewResources ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner ): ?array {
				return $inner->new_match_keys();
			}
		);
	}

	/**
	 * What else must be equal for a staging resource to match, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function new_match_context( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MatchesNewResources ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->new_match_context( $local_key );
			}
		);
	}

	/**
	 * Fingerprint of a staging resource without what always differs, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 */
	public function new_match_state( string $local_key ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MatchesNewResources ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->new_match_state( $local_key );
			}
		);
	}

	/**
	 * Whether something on staging waits for a UUID, read inside the scope.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function waits_for_identity( string $uuid ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MatchesNewResources ) {
			return false;
		}
		return (bool) $this->scope->run(
			static function () use ( $inner, $uuid ): bool {
				return $inner->waits_for_identity( $uuid );
			}
		);
	}

	/**
	 * Every UUID something on staging waits for, read inside the scope.
	 *
	 * @return array<string, true>
	 */
	public function waited_identities(): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MatchesNewResources ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner ): array {
				return $inner->waited_identities();
			}
		);
	}

	/**
	 * Fill in what waits on staging for a resource that is there, inside the scope.
	 *
	 * @param string $uuid      Resource UUID.
	 * @param string $local_key Local key.
	 */
	public function fill_waiting( string $uuid, string $local_key ): void {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\MatchesNewResources ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $uuid, $local_key ): void {
				$inner->fill_waiting( $uuid, $local_key );
			}
		);
	}

	/**
	 * Whether writing a staging resource again also links what waited for it there.
	 */
	public function links_what_waited(): bool {
		return $this->inner instanceof \StageBridge\Kernel\Contracts\FindsOwnCreation;
	}

	/**
	 * What a create operation inserted on staging, found inside the scope by the mark it wrote with it.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\FindsOwnCreation ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $uuid, $operation_id ): ?string {
				return $inner->created_by_operation( $uuid, $operation_id );
			}
		);
	}

	/**
	 * Whether what staging holds at a local key was made by an operation, read inside the scope.
	 *
	 * @param string $local_key    Local key.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_in_operation( string $local_key, string $operation_id ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ProvesCreation ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $operation_id ): bool {
				return $inner->created_in_operation( $local_key, $operation_id );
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
	 * What such a link opens on staging, of a kind StageBridge does not carry, '' in every other case.
	 *
	 * @param string $local_key Local key.
	 */
	public function opens_uncarried( string $local_key ): string {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return '';
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): string {
				return $inner->opens_uncarried( $local_key );
			}
		);
	}

	/**
	 * Whether what such a link opens is on staging all the same.
	 *
	 * @param string $local_key Local key.
	 */
	public function target_is_there( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->target_is_there( $local_key );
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
	 * The same fields with what each holds.
	 *
	 * @param string $local_key Local key.
	 * @return array<string, int>
	 */
	public function unread_links( string $local_key ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof HoldsLinks ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->unread_links( $local_key );
			}
		);
	}

	/**
	 * Put such links back on staging.
	 *
	 * @param string             $local_key Local key.
	 * @param array<string, int> $links     Links.
	 */
	public function restore_unread_links( string $local_key, array $links ): void {
		$inner = $this->inner;
		if ( $inner instanceof HoldsLinks ) {
			$this->scope->run(
				static function () use ( $inner, $local_key, $links ): void {
					$inner->restore_unread_links( $local_key, $links );
				}
			);
		}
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
	 * The settings a payload relies on, as staging is now.
	 *
	 * @param array<string, mixed> $payload Portable payload.
	 * @return list<string>
	 */
	public function relies_on( array $payload ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof NamesOtherResources ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): array {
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
	 * The next apply() of this operation is its first attempt (KnowsFirstAttempt). An adapter that does not
	 * ask for it is not told.
	 *
	 * @param string $operation_id Operation ID, '' to take the word back.
	 */
	public function first_attempt( string $operation_id ): void {
		if ( $this->inner instanceof \StageBridge\Kernel\Contracts\KnowsFirstAttempt ) {
			$this->inner->first_attempt( $operation_id );
		}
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

	/**
	 * Resources on staging of a type nothing registers now, read inside the scope.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 */
	public function unregistered( array $local_keys ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KnowsUnregistered || array() === $local_keys ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_keys ): array {
				return $inner->unregistered( $local_keys );
			}
		);
	}

	/**
	 * Which of some resources on staging hold fields that are not copied, read inside the scope.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return list<string>
	 */
	public function with_uncopied_fields( array $local_keys ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\NamesUncopiedFields || array() === $local_keys ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_keys ): array {
				return $inner->with_uncopied_fields( $local_keys );
			}
		);
	}

	/**
	 * Whether the staging adapter's resources can hold fields of other plugins.
	 */
	public function keeps_unknown_fields(): bool {
		return $this->inner instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields && $this->inner->keeps_unknown_fields();
	}

	/**
	 * Whether a removed resource still has its row on staging.
	 *
	 * @param string $local_key Local key.
	 */
	public function keeps_row( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields ) {
			return true;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->keeps_row( $local_key );
			}
		);
	}

	/**
	 * Those fields, read inside the scope.
	 *
	 * @param string $local_key Local key.
	 * @return list<array{0: string, 1: string|null}>
	 */
	public function unknown_fields( string $local_key ): array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->unknown_fields( $local_key );
			}
		);
	}

	/**
	 * Hand those over before the resource is made again.
	 *
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $first_try Whether no earlier attempt wrote anything.
	 */
	public function opens_with( array $rows, bool $first_try ): void {
		if ( $this->inner instanceof \StageBridge\Kernel\Contracts\OpensWithFields ) {
			$this->inner->opens_with( $rows, $first_try );
		}
	}

	/**
	 * As staging's visitors could not see it.
	 *
	 * @param array<string, mixed> $payload Payload.
	 * @return array<string, mixed>|null
	 */
	public function closed_form( array $payload ): ?array {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors ) {
			return null;
		}
		return $this->scope->run(
			static function () use ( $inner, $payload ): ?array {
				return $inner->closed_form( $payload );
			}
		);
	}

	/**
	 * Whether visitors can open a resource of staging.
	 *
	 * @param string $local_key Local key.
	 */
	public function opens( string $local_key ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors ) {
			return false;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->opens( $local_key );
			}
		);
	}

	/**
	 * Remove what plugins put in them on staging while an Undo made the resource again.
	 *
	 * @param string                                 $local_key Local key.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 * @param bool                                   $just_made Whether this very request made it.
	 */
	public function clear_unknown_fields( string $local_key, array $rows, bool $just_made ): bool {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields ) {
			return true;
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $rows, $just_made ): bool {
				return $inner->clear_unknown_fields( $local_key, $rows, $just_made );
			}
		);
	}

	/**
	 * Put them back on staging.
	 *
	 * @param string                                 $local_key Local key.
	 * @param list<array{0: string, 1: string|null}> $rows      Fields of the copy.
	 */
	public function restore_unknown_fields( string $local_key, array $rows ): void {
		$inner = $this->inner;
		if ( $inner instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields ) {
			$this->scope->run(
				static function () use ( $inner, $local_key, $rows ): void {
					$inner->restore_unknown_fields( $local_key, $rows );
				}
			);
		}
	}

	/**
	 * Put values of the site itself back on staging.
	 *
	 * @param string               $local_key Local key.
	 * @param array<string, mixed> $material  Recovery material of the removal.
	 * @param bool                 $again     Whether an earlier attempt may have stored them.
	 */
	public function restore_own_state( string $local_key, array $material, bool $again ): ?string {
		$inner = $this->inner;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\RestoresOwnState ) {
			return '';
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $material, $again ): ?string {
				return $inner->restore_own_state( $local_key, $material, $again );
			}
		);
	}
}
