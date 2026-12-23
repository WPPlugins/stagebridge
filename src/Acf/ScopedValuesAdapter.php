<?php
/**
 * Advanced Custom Fields values of staging's posts.
 *
 * @package StageBridge
 */

namespace StageBridge\Acf;

use StageBridge\Kernel\Contracts\AdoptsExistingResources;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\ReadsAsStored;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\UnsupportedFields;
use StageBridge\Staging\ScopedSelectedAdapter;
use StageBridge\Staging\StagingScope;

defined( 'ABSPATH' ) || exit;

/**
 * ScopedSelectedAdapter for values that are plain post meta: writes run in the staging scope too, as those of
 * posts do, because no code of ACF takes part in them.
 */
final class ScopedValuesAdapter extends ScopedSelectedAdapter implements OverlayAdapter, UnsupportedFields, AdoptsExistingResources, CreationData, ReviewLabels, ReadsAsStored, RestoresSelectedFields {

	/**
	 * Staging adapter.
	 *
	 * @var ValuesAdapter
	 */
	private $values;

	/**
	 * Constructor.
	 *
	 * @param ValuesAdapter $inner Adapter built for the staging site.
	 * @param StagingScope  $scope Scope.
	 */
	public function __construct( ValuesAdapter $inner, StagingScope $scope ) {
		parent::__construct( $inner, $scope );
		$this->values = $inner;
	}

	/**
	 * Run a method of the staging adapter in the scope.
	 *
	 * @param string $method  Method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function scoped( string $method, ...$args ) {
		return $this->scope->run(
			function () use ( $method, $args ) {
				return $this->values->$method( ...$args );
			}
		);
	}

	/** Whether ACF is on on staging. */
	public function runtime_requirement(): ?string {
		return $this->scoped( 'runtime_requirement' );
	}

	/**
	 * Write staging's fields.
	 *
	 * @param string               $uuid         UUID.
	 * @param string|null          $local_key    Post ID.
	 * @param array<string, mixed> $payload      Values.
	 * @param string[]             $fields       Fields.
	 * @param string               $operation_id Operation ID.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		return (string) $this->scoped( 'apply_fields', $uuid, $local_key, $payload, $fields, $operation_id );
	}

	/**
	 * Staging's values the portable form cannot give back.
	 *
	 * @param string   $local_key    Post ID.
	 * @param string[] $fields       Fields.
	 * @param string   $operation_id Operation ID.
	 * @return array<string, int|string>
	 */
	public function preserve_fields( string $local_key, array $fields, string $operation_id ): array {
		return (array) $this->scoped( 'preserve_fields', $local_key, $fields, $operation_id );
	}

	/**
	 * Put staging's fields back.
	 *
	 * @param string                    $uuid         UUID.
	 * @param string|null               $local_key    Post ID.
	 * @param array<string, mixed>      $payload      Values.
	 * @param string[]                  $fields       Fields.
	 * @param array<string, int|string> $material     Material.
	 * @param string                    $operation_id Operation ID.
	 */
	public function restore_fields( string $uuid, ?string $local_key, array $payload, array $fields, array $material, string $operation_id ): string {
		return (string) $this->scoped( 'restore_fields', $uuid, $local_key, $payload, $fields, $material, $operation_id );
	}

	/**
	 * Read back staging's fields.
	 *
	 * @param string               $local_key Post ID.
	 * @param array<string, mixed> $payload   Values.
	 * @param string[]             $fields    Fields.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		return (bool) $this->scoped( 'verify_fields', $local_key, $payload, $fields );
	}

	/**
	 * Owner's identity on staging.
	 *
	 * @param string $local_key Post ID.
	 */
	public function owner_uuid( string $local_key ): ?string {
		return $this->scoped( 'owner_uuid', $local_key );
	}

	/** Field with the owner's UUID. */
	public function owner_field(): string {
		return $this->values->owner_field();
	}

	/**
	 * Fields that stay as they are on staging.
	 *
	 * @param string $local_key Post ID.
	 * @return array<string, string>
	 */
	public function unsupported_fields( string $local_key ): array {
		return (array) $this->scoped( 'unsupported_fields', $local_key );
	}

	/**
	 * Hash of what staging stores for a post's values.
	 *
	 * @param string $local_key Post ID.
	 */
	public function stored_state( string $local_key ): ?string {
		return $this->scoped( 'stored_state', $local_key );
	}

	/**
	 * Match keys of staging's values.
	 *
	 * @return array<int|string, string>
	 */
	public function adoption_keys(): array {
		return (array) $this->scoped( 'adoption_keys' );
	}

	/**
	 * Values are never what a reference names.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function identity_in_use( string $uuid ): bool {
		return $this->values->identity_in_use( $uuid );
	}

	/** Whether any post on staging holds a value. */
	public function has_creation_data(): bool {
		return (bool) $this->scoped( 'has_creation_data' );
	}

	/** Kind of the rows. */
	public function type_label(): string {
		return $this->values->type_label();
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return $this->values->field_labels();
	}

	/** Heading of the field checkboxes. */
	public function legend(): string {
		return $this->values->legend();
	}
}
