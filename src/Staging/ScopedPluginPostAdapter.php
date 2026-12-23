<?php
/**
 * An adapter of a plugin's own posts on a staging site, run inside its scope.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\AdoptsExistingResources;
use StageBridge\Kernel\Contracts\CreationData;
use StageBridge\Kernel\Contracts\HasNaturalKey;
use StageBridge\Kernel\Contracts\LooksForSecrets;
use StageBridge\Kernel\Contracts\PairsWhileOff;
use StageBridge\Kernel\Contracts\ResourceGuard;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\WordPress\Adapters\PluginPostRecords;

defined( 'ABSPATH' ) || exit;

/**
 * ScopedPluginAdapter with the other contracts of PluginPostRecords, each read inside the staging scope.
 */
class ScopedPluginPostAdapter extends ScopedPluginAdapter implements SourceActivity, CreationData, ReviewLabels, AdoptsExistingResources, HasNaturalKey, ResourceGuard, LooksForSecrets, PairsWhileOff {

	/**
	 * Staging adapter.
	 *
	 * @var PluginPostRecords
	 */
	private $records;

	/**
	 * Constructor.
	 *
	 * @param PluginPostRecords $inner Adapter built for the staging site.
	 * @param StagingScope      $scope Scope.
	 */
	public function __construct( PluginPostRecords $inner, StagingScope $scope ) {
		parent::__construct( $inner, $scope );
		$this->records = $inner;
	}

	/**
	 * Whether the plugin is on in staging's plugin list.
	 */
	public function source_active(): bool {
		return (bool) $this->scope->run( array( $this->records, 'source_active' ) );
	}

	/**
	 * Whether staging holds any record.
	 */
	public function has_creation_data(): bool {
		return (bool) $this->scope->run( array( $this->records, 'has_creation_data' ) );
	}

	/**
	 * Match keys of staging's records.
	 *
	 * @return array<int|string, string>
	 */
	public function adoption_keys(): array {
		return (array) $this->scope->run( array( $this->records, 'adoption_keys' ) );
	}

	/**
	 * Whether content on staging waits for a record under a UUID.
	 *
	 * @param string $uuid Resource UUID.
	 */
	public function identity_in_use( string $uuid ): bool {
		return (bool) $this->scope->run(
			function () use ( $uuid ): bool {
				return $this->records->identity_in_use( $uuid );
			}
		);
	}

	/**
	 * Why a staging record stays as it is, or null.
	 *
	 * @param string $local_key Post ID on staging.
	 * @param bool   $deleting  Whether it would be removed.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		return $this->scope->run(
			function () use ( $local_key, $deleting ): ?string {
				return $this->records->resource_requirement( $local_key, $deleting );
			}
		);
	}

	/**
	 * Whether a staging record holds what looks like a key or password.
	 *
	 * @param string $local_key Post ID on staging.
	 */
	public function looks_secret( string $local_key ): bool {
		return (bool) $this->scope->run(
			function () use ( $local_key ): bool {
				return $this->records->looks_secret( $local_key );
			}
		);
	}

	/**
	 * Whether records are matched while the plugin is off. Reads nothing.
	 */
	public function pairs_while_off(): bool {
		return $this->records->pairs_while_off();
	}

	/**
	 * Fields that tell one record from another. Reads nothing.
	 *
	 * @return list<string>
	 */
	public function natural_key_fields(): array {
		return $this->records->natural_key_fields();
	}

	/**
	 * Kind of the rows. Reads nothing.
	 */
	public function type_label(): string {
		return $this->records->type_label();
	}

	/**
	 * Field labels. Reads nothing.
	 *
	 * @return array<string, string>
	 */
	public function field_labels(): array {
		return $this->records->field_labels();
	}

	/**
	 * Heading of the field checkboxes. Reads nothing.
	 */
	public function legend(): string {
		return $this->records->legend();
	}
}
