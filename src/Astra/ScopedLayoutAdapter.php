<?php
/**
 * Scoped layout reads with writes in the staging site's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\Astra;

use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\LegacySelectedFields;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\RepairsDerivedData;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\UnsupportedFields;
use StageBridge\Staging\RuntimeSelectedAdapter;
use StageBridge\Staging\StagingScope;
use StageBridge\WordPress\AdapterRuntimeClient;

defined( 'ABSPATH' ) || exit;

/**
 * Reads run in the staging scope; apply, verify, regenerate and remove go
 * through the shared adapter runtime (RuntimeSelectedAdapter).
 */
final class ScopedLayoutAdapter extends RuntimeSelectedAdapter implements OverlayAdapter, UnsupportedFields, CreationData, RepairsDerivedData, ReviewLabels, LegacySelectedFields {

	/** Typed layout reader.
	 *
	 * @var LayoutAdapter
	 */
	private $layout;

	/** Constructor.
	 *
	 * @param LayoutAdapter        $inner Read adapter.
	 * @param StagingScope         $scope Database read scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime bound to this type.
	 */
	public function __construct( LayoutAdapter $inner, StagingScope $scope, AdapterRuntimeClient $runtime ) {
		parent::__construct( $inner, $scope, $runtime );
		$this->layout = $inner;
	}

	/** Check dormant data in the staging posts table. */
	public function has_creation_data(): bool {
		return $this->scope->run(
			function (): bool {
				return $this->layout->has_creation_data();
			}
		);
	}

	/** The staging layout as older releases exported it.
	 *
	 * @param string $local_key Key.
	 * @return array<string,mixed>
	 */
	public function legacy_export( string $local_key ): array {
		return $this->scope->run(
			function () use ( $local_key ): array {
				return $this->layout->legacy_export( $local_key );
			}
		);
	}

	/** An older payload in today's form.
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return array<string,mixed>
	 */
	public function current_form( array $payload ): array {
		return $this->layout->current_form( $payload );
	}

	/** Destination selected writes repair essential derived storage. */
	public function repairs_derived_data(): bool {
		return $this->layout->repairs_derived_data();
	}

	/** A complete write (undo) uses the whole manifest mask, so absent settings are removed,
	 * except settings this site cannot support, which are kept as they are.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		$keep = null === $local_key ? array() : $this->unsupported_fields( $local_key );
		return $this->apply_fields( $uuid, $local_key, $payload, array_values( array_diff( Manifest::keys(), array_keys( $keep ) ) ), $operation_id );
	}
}
