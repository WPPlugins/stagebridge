<?php
/**
 * A plugin adapter running against the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\Contracts\PluginAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Runs every call of a staging plugin adapter, the plugin contract
 * included, inside the staging scope.
 */
class ScopedPluginAdapter extends ScopedAdapter implements PluginAdapter {

	/**
	 * Staging plugin adapter.
	 *
	 * @var PluginAdapter
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param PluginAdapter $inner Adapter built for the staging site.
	 * @param StagingScope  $scope Scope.
	 */
	public function __construct( PluginAdapter $inner, StagingScope $scope ) {
		parent::__construct( $inner, $scope );
		$this->plugin = $inner;
	}

	/**
	 * The plugin on staging.
	 *
	 * @return array<string, string>
	 */
	public function platform(): array {
		return $this->scope->run(
			function (): array {
				return $this->plugin->platform();
			}
		);
	}

	/**
	 * Requirement for writing data from a source to staging.
	 *
	 * @param array<string, string> $source Source platform.
	 */
	public function requirement( array $source ): ?string {
		return $this->scope->run(
			function () use ( $source ): ?string {
				return $this->plugin->requirement( $source );
			}
		);
	}

	/**
	 * Compatibility tier.
	 */
	public function compatibility_tier(): string {
		return $this->plugin->compatibility_tier();
	}

	/**
	 * Plugin data on staging left untouched.
	 *
	 * @return list<string>
	 */
	public function unsupported(): array {
		return $this->scope->run(
			function (): array {
				return $this->plugin->unsupported();
			}
		);
	}

	/**
	 * Review warnings about a staging resource.
	 *
	 * @param string $local_key Local key.
	 * @return list<string>
	 */
	public function warnings( string $local_key ): array {
		return $this->scope->run(
			function () use ( $local_key ): array {
				return $this->plugin->warnings( $local_key );
			}
		);
	}

	/**
	 * Regenerate derived data on staging.
	 *
	 * @param string[] $local_keys Local keys.
	 */
	public function regenerate( array $local_keys ): void {
		$this->scope->run(
			function () use ( $local_keys ): void {
				$this->plugin->regenerate( $local_keys );
			}
		);
	}

	/**
	 * Label of a staging resource.
	 *
	 * @param string $local_key Local key.
	 */
	public function label( string $local_key ): string {
		return $this->scope->run(
			function () use ( $local_key ): string {
				return $this->plugin->label( $local_key );
			}
		);
	}
}
