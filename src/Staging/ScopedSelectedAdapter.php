<?php
/**
 * Selected plugin fields inside a staging database scope.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\Kernel\Contracts\DestinationRuntime;
use StageBridge\Kernel\Contracts\PluginAdapter;

defined( 'ABSPATH' ) || exit;

/** A scope can read catalog data, but is never a destination-owned plugin runtime. */
class ScopedSelectedAdapter extends ScopedPluginAdapter implements SelectedFields, SourceActivity, DestinationRuntime, \StageBridge\Kernel\Contracts\ResourceGuard {
	/**
	 * Selected semantic adapter.
	 *
	 * @var SelectedFields
	 */
	private $selected;

	/**
	 * Constructor.
	 *
	 * @param PluginAdapter $inner Adapter.
	 * @phpstan-param PluginAdapter&SelectedFields $inner
	 * @param StagingScope  $scope Scope.
	 */
	public function __construct( PluginAdapter $inner, StagingScope $scope ) {
		parent::__construct( $inner, $scope );
		$this->selected = $inner;
	}

	/** Read activity from staging storage without loading plugin code. */
	public function source_active(): bool {
		return $this->scope->run(
			function (): bool {
				return $this->selected->source_active();
			}
		);
	}

	/** A separate activation job and fresh destination request are required. */
	public function runtime_requirement(): ?string {
		return __( 'This adapter requires a fresh destination-owned plugin runtime. Complete activation separately and plan again.', 'stagebridge' );
	}

	/**
	 * Field authorship from this site's storage.
	 *
	 * @param string $local_key Key.
	 * @param int    $since Baseline time.
	 * @return list<string>
	 */
	public function authored_fields( string $local_key, int $since ): array {
		return $this->scope->run(
			function () use ( $local_key, $since ): array {
				return $this->selected->authored_fields( $local_key, $since );
			}
		);
	}

	/** Resource-local safety reads stay inside the scope.
	 *
	 * @param string $local_key Local key.
	 * @param bool   $deleting Whether deleting.
	 */
	public function resource_requirement( string $local_key, bool $deleting ): ?string {
		return $this->scope->run(
			function () use ( $local_key, $deleting ): ?string {
				return $this->selected instanceof \StageBridge\Kernel\Contracts\ResourceGuard ? $this->selected->resource_requirement( $local_key, $deleting ) : null;
			}
		);
	}

	/**
	 * A database scope cannot run destination plugin CRUD.
	 *
	 * @param string              $uuid UUID.
	 * @param string|null         $local_key Key.
	 * @param array<string,mixed> $payload Payload.
	 * @param string[]            $fields Mask.
	 * @param string              $operation_id Operation.
	 * @throws \LogicException Always; no raw-storage fallback.
	 */
	public function apply_fields( string $uuid, ?string $local_key, array $payload, array $fields, string $operation_id ): string {
		throw new \LogicException( 'A staging database scope cannot write plugin-owned catalog fields.' );
	}

	/**
	 * This scope cannot verify plugin runtime side effects.
	 *
	 * @param string              $local_key Key.
	 * @param array<string,mixed> $payload Values.
	 * @param string[]            $fields Mask.
	 */
	public function verify_fields( string $local_key, array $payload, array $fields ): bool {
		return false;
	}
}
