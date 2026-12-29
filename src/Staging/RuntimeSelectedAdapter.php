<?php
/**
 * Scoped reads with writes in the staging site's own WordPress.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\InvalidatesCaches;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Fingerprint;
use StageBridge\WordPress\AdapterRuntimeClient;

defined( 'ABSPATH' ) || exit;

/**
 * Shared base of the wrappers CreatesScopedAdapter returns.
 *
 * Reads (discovery, fingerprints, exports, authorship, before-images) run
 * inside the staging database scope. Writes are AdapterRuntimeClient calls,
 * always made outside the scope, each carrying the expected fingerprint of
 * what the coordinator just read. After a write the wrapper invalidates the
 * inner adapter's caches inside the scope, so the kernel's verification
 * reads fresh storage. Staging also checks each write itself, at the very end
 * of the same request, so the kernel's question needs a second call only when
 * that answer is missing.
 *
 * This class implements the method bodies of every runtime method. A
 * subclass declares the contracts its inner adapter supports, for example
 * `implements RestoresSelectedFields, OverlayAdapter`; the kernel only uses
 * the contracts a wrapper declares, and the destination checks them again.
 */
class RuntimeSelectedAdapter extends ScopedSelectedAdapter {

	/**
	 * Staging runtime for this type.
	 *
	 * @var AdapterRuntimeClient
	 */
	protected $runtime;

	/**
	 * Inner adapter, for typed reads.
	 *
	 * @var PluginAdapter&SelectedFields
	 */
	protected $adapter;

	/**
	 * Key, values and fields of the last write, when staging checked it in the same request.
	 *
	 * @var array{string, array<string,mixed>, list<string>}|null
	 */
	private $checked = null;

	/**
	 * Constructor.
	 *
	 * @param PluginAdapter        $inner   Adapter built for the staging scope.
	 * @phpstan-param PluginAdapter&SelectedFields $inner
	 * @param StagingScope         $scope   Staging database scope.
	 * @param AdapterRuntimeClient $runtime Staging runtime bound to this type.
	 * @throws \InvalidArgumentException When the runtime belongs to another type.
	 */
	public function __construct( PluginAdapter $inner, StagingScope $scope, AdapterRuntimeClient $runtime ) {
		if ( $runtime->type() !== $inner->get_type() ) {
			throw new \InvalidArgumentException( 'The runtime client belongs to another adapter type.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		parent::__construct( $inner, $scope );
		$this->adapter = $inner;
		$this->runtime = $runtime;
	}

	/**
	 * Preflight the real destination, never coordinator-loaded plugin code.
	 */
	public function runtime_requirement(): ?string {
		try {
			$result = $this->runtime->call( 'runtime' );
			return null === $result ? null : (string) $result;
		} catch ( \RuntimeException $error ) {
			return \StageBridge\Kernel\Jobs\FailureDetails::message( $error, __( 'The staging site could not check the plugin requirements. Check that StageBridge and the plugin are active there, then try again.', 'stagebridge' ) );
		}
	}

	/**
	 * Staging makes these in a request of its own, which finds what an earlier one left. StageBridge never removes one
	 * from staging, so Undo has nothing to offer for a half made one, and it is not claimed here.
	 *
	 * @param string $uuid         Resource UUID.
	 * @param string $operation_id Operation ID of the create.
	 */
	public function created_by_operation( string $uuid, string $operation_id ): ?string {
		unset( $uuid, $operation_id );
		return null;
	}

	/**
	 * A complete approved write uses the same mask-aware runtime writer.
	 *
	 * @param string              $uuid         UUID.
	 * @param string|null         $local_key    Key.
	 * @param array<string,mixed> $payload      Values.
	 * @param string              $operation_id Operation.
	 */
	public function apply( string $uuid, ?string $local_key, array $payload, string $operation_id ): string {
		return $this->apply_fields( $uuid, $local_key, $payload, array_keys( $payload ), $operation_id );
	}

	/**
	 * Send approved values, mask and expected state to the destination.
	 *
	 * @param string              $uuid         UUID.
	 * @param string|null         $local_key    Key.
	 * @param array<string,mixed> $payload      Values.
	 * @param string[]            $fields       Mask.
	 * @param string              $operation_id Operation.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		$key = (string) $this->runtime->call(
			'apply',
			array(
				'uuid'      => $uuid,
				'key'       => $local_key,
				'payload'   => $payload,
				'fields'    => $fields,
				'operation' => $operation_id,
				'expected'  => $this->selected_fingerprint( $local_key, $fields ),
				'check'     => true,
			)
		);
		$this->forget( $key );
		$this->remember_checked( $key, $payload, $fields );
		return $key;
	}

	/**
	 * Fresh plugin verification on the destination.
	 *
	 * Answered without a call when the write just before it was for exactly these values and staging already
	 * checked it at the end of that request. Good for one question only.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload   Values.
	 * @param string[]            $fields    Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		$checked       = $this->checked;
		$this->checked = null;
		if ( null !== $checked && array( $local_key, $payload, array_values( $fields ) ) === $checked ) {
			return true;
		}
		return true === $this->runtime->call(
			'verify',
			array(
				'key'     => $local_key,
				'payload' => $payload,
				'fields'  => $fields,
			)
		);
	}

	/**
	 * Derived storage is rebuilt by the destination's own code only. Repeatable.
	 *
	 * @param string[] $local_keys Written keys.
	 */
	public function regenerate( array $local_keys ): void {
		$this->checked = null;
		if ( $local_keys ) {
			$this->runtime->call( 'regenerate', array( 'keys' => array_values( $local_keys ) ) );
		}
	}

	/**
	 * Reset an overlay through the destination; refused there for anything else.
	 *
	 * @param string $local_key    Key.
	 * @param string $operation_id Operation.
	 */
	public function remove( string $local_key, string $operation_id ): void {
		$this->runtime->call(
			'remove',
			array(
				'key'       => $local_key,
				'operation' => $operation_id,
				'expected'  => $this->fingerprint( $local_key ),
			)
		);
		$this->forget( $local_key );
	}

	/**
	 * Owner of an overlay, read in the scope.
	 *
	 * @param string $local_key Key.
	 * @throws \LogicException When the inner adapter is not an overlay.
	 */
	public function owner_uuid( string $local_key ): ?string {
		$inner = $this->adapter;
		if ( ! $inner instanceof OverlayAdapter ) {
			throw new \LogicException( 'Only overlay adapters have owners.' );
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): ?string {
				return $inner->owner_uuid( $local_key );
			}
		);
	}

	/**
	 * Export field holding an overlay's owner UUID.
	 *
	 * @throws \LogicException When the inner adapter is not an overlay.
	 */
	public function owner_field(): string {
		$inner = $this->adapter;
		if ( ! $inner instanceof OverlayAdapter ) {
			throw new \LogicException( 'Only overlay adapters have owners.' );
		}
		return $inner->owner_field();
	}

	/**
	 * Translated kind of the inner adapter's rows (ReviewLabels), '' without one. Reads nothing.
	 */
	public function type_label(): string {
		$inner = $this->adapter;
		return $inner instanceof \StageBridge\Kernel\Contracts\ReviewLabels ? $inner->type_label() : '';
	}

	/**
	 * Translated heading of the inner adapter's field checkboxes (ReviewLabels), '' without one.
	 */
	public function legend(): string {
		$inner = $this->adapter;
		return $inner instanceof \StageBridge\Kernel\Contracts\ReviewLabels ? $inner->legend() : '';
	}

	/**
	 * Translated field labels of the inner adapter (ReviewLabels). Reads nothing.
	 *
	 * @return array<string,string>
	 */
	public function field_labels(): array {
		$inner = $this->adapter;
		return $inner instanceof \StageBridge\Kernel\Contracts\ReviewLabels ? $inner->field_labels() : array();
	}

	/**
	 * Fields this site cannot take part in, read in the scope (UnsupportedFields).
	 *
	 * @param string $local_key Key.
	 * @return array<string,string>
	 */
	public function unsupported_fields( string $local_key ): array {
		$inner = $this->adapter;
		if ( ! $inner instanceof \StageBridge\Kernel\Contracts\UnsupportedFields ) {
			return array();
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key ): array {
				return $inner->unsupported_fields( $local_key );
			}
		);
	}

	/**
	 * Destination-local before-image of the approved fields: a read, kept in protected recovery storage.
	 *
	 * @param string   $local_key    Key.
	 * @param string[] $fields       Mask.
	 * @param string   $operation_id Operation.
	 * @return array<string,int|string>
	 * @throws \LogicException When the inner adapter cannot restore selected fields.
	 */
	public function preserve_fields( string $local_key, array $fields, string $operation_id ): array {
		$inner = $this->adapter;
		if ( ! $inner instanceof RestoresSelectedFields ) {
			throw new \LogicException( 'This adapter keeps no field recovery material.' );
		}
		return $this->scope->run(
			static function () use ( $inner, $local_key, $fields, $operation_id ): array {
				return $inner->preserve_fields( $local_key, $fields, $operation_id );
			}
		);
	}

	/**
	 * Restore approved fields from checked material through the destination.
	 *
	 * @param string                   $uuid         UUID.
	 * @param string|null              $local_key    Key.
	 * @param array<string,mixed>      $payload      Before-image.
	 * @param string[]                 $fields       Mask.
	 * @param array<string,int|string> $material     Checked material.
	 * @param string                   $operation_id Operation.
	 */
	public function restore_fields( string $uuid, ?string $local_key, array $payload, array $fields, array $material, string $operation_id ): string {
		$key = (string) $this->runtime->call(
			'restore',
			array(
				'uuid'          => $uuid,
				'key'           => $local_key,
				'payload'       => $payload,
				'fields'        => $fields,
				'material'      => $material,
				'material_hash' => \StageBridge\Kernel\RecoveryMaterial::hash( $material ),
				'operation'     => $operation_id,
				'expected'      => $this->selected_fingerprint( $local_key, $fields ),
				'check'         => true,
			)
		);
		$this->forget( $key );
		$this->remember_checked( $key, $payload, $fields );
		return $key;
	}

	/**
	 * Finish waiting references through the destination.
	 *
	 * @param string $local_key Key.
	 */
	public function rewrite_pending( string $local_key ): bool {
		$expected = $this->fingerprint( $local_key );
		if ( null === $expected ) {
			return false;
		}
		$done = true === $this->runtime->call(
			'pending',
			array(
				'key'      => $local_key,
				'expected' => $expected,
			)
		);
		$this->forget( $local_key );
		return $done;
	}

	/**
	 * Fingerprint of the selected fields as the coordinator reads them now.
	 *
	 * @param string|null $local_key Key, null when creating.
	 * @param string[]    $fields    Mask.
	 */
	protected function selected_fingerprint( ?string $local_key, array $fields ): ?string {
		return null === $local_key ? null : Fingerprint::of( FieldSelection::values( $this->export( $local_key ), $fields ) );
	}

	/**
	 * Keep that staging checked the write it just answered.
	 *
	 * @param string              $local_key Key it returned.
	 * @param array<string,mixed> $payload   Values.
	 * @param string[]            $fields    Mask.
	 */
	private function remember_checked( string $local_key, array $payload, array $fields ): void {
		$this->checked = $this->runtime->last_checked() ? array( $local_key, $payload, array_values( $fields ) ) : null;
	}

	/**
	 * Drop the inner adapter's caches inside the scope after another request wrote.
	 *
	 * @param string $local_key Key.
	 */
	protected function forget( string $local_key ): void {
		$this->checked = null;
		$inner         = $this->adapter;
		if ( '' === $local_key || ! $inner instanceof InvalidatesCaches ) {
			return;
		}
		$this->scope->run(
			static function () use ( $inner, $local_key ): void {
				$inner->invalidate( $local_key );
			}
		);
	}
}
