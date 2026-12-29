<?php
/**
 * Scoped catalog reads with destination-owned mutations.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Kernel\Contracts\PreservesRecoveryMaterial;
use StageBridge\Staging\RuntimeSelectedAdapter;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog writes go through the shared adapter runtime, outside the database
 * scope; reads, planning snapshots and before-images run in the scope. Wraps
 * both the product and the variation shell.
 *
 * Removing a variation from staging is refused here: the shared runtime only
 * removes overlays (docs/adapter-runtime.md), so staging's own WooCommerce
 * cannot be asked to remove a variation. A variation removed on live, and
 * undoing a pull that created one, are blocked with a note on staging.
 */
final class ScopedProductAdapter extends RuntimeSelectedAdapter implements \StageBridge\Kernel\Contracts\PlanningSnapshot, \StageBridge\Kernel\Contracts\RequiresIdentityCoverage, \StageBridge\Kernel\Contracts\ReconcilesRelationships, \StageBridge\WordPress\RewritesPending, \StageBridge\Kernel\Contracts\CreationData, PreservesRecoveryMaterial, \StageBridge\Kernel\Contracts\RestoresSelectedFields, \StageBridge\Kernel\Contracts\RepairsDerivedData, \StageBridge\Kernel\Contracts\UnsupportedFields, \StageBridge\Kernel\Contracts\ReviewLabels, \StageBridge\Kernel\Contracts\RowIdentifiers, \StageBridge\Kernel\Contracts\StaysAfterUndo, \StageBridge\Kernel\Contracts\SeedsInPages, \StageBridge\Kernel\Contracts\PagesPlanningSnapshot {

	/** Typed catalog reader, also used for protected local before-images.
	 *
	 * @var ProductAdapter
	 */
	private $product;

	/** Constructor.
	 *
	 * @param ProductAdapter       $inner Read adapter.
	 * @param StagingScope         $scope Database read scope.
	 * @param AdapterRuntimeClient $runtime Destination runtime.
	 */
	public function __construct( ProductAdapter $inner, StagingScope $scope, AdapterRuntimeClient $runtime ) {
		parent::__construct( $inner, $scope, $runtime );
		$this->product = $inner;
		$inner->register_pending( $this );
	}

	/**
	 * SKUs of staging products, read inside the scope.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return array<string,string>
	 */
	public function row_identifiers( array $local_keys ): array {
		return $this->scope->run(
			function () use ( $local_keys ): array {
				return $this->product->row_identifiers( $local_keys );
			}
		);
	}

	/** Keep the staging catalog read by discovery for the rest of the plan. */
	public function begin_planning(): void {
		$this->product->begin_planning();
	}

	/** Reread provisional products in one staging scope run.
	 *
	 * @return array<string,string|null>
	 */
	public function settle_discovery(): array {
		return $this->scope->run(
			function (): array {
				return $this->product->settle_discovery();
			}
		);
	}

	/** Keys of the staging catalog, read inside the scope.
	 *
	 * @return list<string>
	 */
	public function seeding_keys(): array {
		return $this->scope->run(
			function (): array {
				return $this->product->seeding_keys();
			}
		);
	}

	/** One page of the staging catalog, read inside the scope.
	 *
	 * @param string[] $keys Local keys.
	 * @return array<string,array{fingerprint:string,fields:array<string,string>}>
	 */
	public function seeding_page( array $keys ): array {
		return $this->scope->run(
			function () use ( $keys ): array {
				return $this->product->seeding_page( $keys );
			}
		);
	}

	/** Later staging reads are fresh again. */
	public function end_planning(): void {
		$this->product->end_planning();
	}

	/** Paged like the staging adapter it wraps. */
	public function pages_planning(): bool {
		return $this->product->pages_planning();
	}

	/**
	 * Keep one page's payloads in the staging adapter.
	 *
	 * @param bool $first Whether this is the first page of the type.
	 */
	public function begin_page( bool $first ): void {
		$this->product->begin_page( $first );
	}

	/** Forget the page's payloads. */
	public function end_page(): void {
		$this->product->end_page();
	}

	/** Coverage is a declaration; it reads no storage.
	 *
	 * @return array<string,list<string>>
	 */
	public function coverage_types(): array {
		return $this->product->coverage_types();
	}

	/** Coverage a payload needs; it reads no storage.
	 *
	 * @param string              $type Resource type.
	 * @param array<string,mixed> $payload Portable values.
	 * @return array<string,string>
	 */
	public function identity_coverage( string $type, array $payload ): array {
		return $this->product->identity_coverage( $type, $payload );
	}

	/** Why a coverage kind is missing.
	 *
	 * @param string $coverage Coverage kind.
	 */
	public function coverage_note( string $coverage ): string {
		return $this->product->coverage_note( $coverage );
	}

	/** Whether staging's own data lets creation record a coverage kind.
	 *
	 * @param string $coverage Coverage kind.
	 */
	public function records_coverage( string $coverage ): bool {
		return $this->scope->run(
			function () use ( $coverage ): bool {
				return $this->product->records_coverage( $coverage );
			}
		);
	}

	/** Check dormant data in the staging posts table. */
	public function has_creation_data(): bool {
		return $this->scope->run(
			function (): bool {
				return $this->product->has_creation_data();
			}
		);
	}

	/** Finish waiting fields through the destination runtime (method pending).
	 *
	 * Inside a staging scope the runtime call is deferred until the outermost
	 * scope has restored the coordinator, so this returns true when the rewrite
	 * is queued: this adapter manages the product. A deferred runtime failure
	 * is thrown when that scope exits. Outside a scope the call runs now and
	 * its own result is returned.
	 *
	 * @param string $local_key Product key.
	 */
	public function rewrite_pending( string $local_key ): bool {
		$inner = $this->product;
		if ( ! $this->scope->run(
			static function () use ( $inner, $local_key ): bool {
				return $inner->manages( $local_key );
			}
		) ) {
			// Another shell's product or variation.
			return false;
		}
		$result = null;
		$this->scope->after(
			function () use ( $local_key, &$result ): void {
				$result = parent::rewrite_pending( $local_key );
			}
		);
		return $result ?? true;
	}

	/** Destination selected writes repair essential derived storage. */
	public function repairs_derived_data(): bool {
		return $this->product->repairs_derived_data();
	}

	/** Neither a product nor a variation is removed from staging, so both stay with what they use.
	 *
	 * @param string[] $local_keys Local keys.
	 * @return array<string,list<string>>
	 */
	public function used_by( array $local_keys ): array {
		return $this->scope->run(
			static function () use ( $local_keys ): array {
				return ProductUses::of( $local_keys );
			}
		);
	}

	/** Removal is never sent to staging (see the class comment).
	 *
	 * @param string $local_key Key.
	 * @param string $operation_id Operation.
	 * @throws CatalogFailure Always.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		throw new CatalogFailure( esc_html( (string) $this->resource_requirement( $local_key, true ) ) );
	}

	/** Staging never removes a product or a variation it still has; anything else is read in the scope.
	 *
	 * @param string $local_key Key.
	 * @param bool   $deleting  Whether removing.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		$requirement = parent::resource_requirement( $local_key, $deleting );
		// Asked with staging's key as the source of a push too, where the removed variation is gone already.
		if ( $deleting && null === $requirement && null !== $this->fingerprint( $local_key ) ) {
			return __( 'Kept on staging: StageBridge cannot remove a variation from staging in this version. Remove it on staging by hand if it should go.', 'stagebridge' );
		}
		return $requirement;
	}

	/** Refusals a person can act on are read in the scope first, so a pull shows them too.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Operation.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		if ( array() !== $fields ) {
			$inner = $this->product;
			$this->scope->run(
				static function () use ( $inner, $local_key, $payload, $fields ): void {
					$inner->preflight( $local_key, $payload, $fields );
				}
			);
		}
		return parent::apply_fields( $uuid, $local_key, $payload, $fields, $operation_id );
	}

	/** Fields whose prerequisite was deleted on this source.
	 *
	 * @param array<string,mixed> $destination Destination portable values.
	 * @return list<string>
	 */
	public function deleted_relationship_fields( array $destination ): array {
		return $this->scope->run(
			function () use ( $destination ): array {
				return $this->product->deleted_relationship_fields( $destination );
			}
		);
	}

	/** The protected before-image is a read; it needs no WooCommerce runtime.
	 *
	 * @param string $local_key Key.
	 * @param string $operation_id Operation.
	 * @return array<string,int|string>
	 */
	public function preserve( string $local_key, string $operation_id ): array {
		return $this->scope->run(
			function () use ( $local_key, $operation_id ): array {
				return $this->product->preserve( $local_key, $operation_id );
			}
		);
	}

	/** Read inventory only to explain what stays local.
	 *
	 * @param string $local_key Local key.
	 * @return array<string,string>
	 */
	public function inventory( string $local_key ): array {
		return $this->scope->run(
			function () use ( $local_key ): array {
				return $this->product->inventory( $local_key );
			}
		);
	}
}
