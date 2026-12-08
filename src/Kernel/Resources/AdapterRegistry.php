<?php
/**
 * Adapters available on one site.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Resources;

use StageBridge\Kernel\Contracts\ResourceAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * One adapter per resource type, in registration order.
 *
 * Registration order is dependency order: register terms before posts, media
 * before the posts that use it. The kernel writes in this order and deletes in
 * reverse, so dependents go first.
 */
final class AdapterRegistry {

	/**
	 * Adapters keyed by type.
	 *
	 * @var array<string, ResourceAdapter>
	 */
	private $adapters = array();

	/** Module-owned resource types.
	 *
	 * @var list<string>
	 */
	private $module_types = array();

	/** Record types registered by adapter modules.
	 *
	 * @param string[] $types Module types.
	 */
	public function mark_module_types( array $types ): void {
		$this->module_types = array_values( array_unique( array_merge( $this->module_types, $types ) ) );
	}

	/** Module types requiring creation-time identity coverage.
	 *
	 * @return list<string>
	 */
	public function module_types(): array {
		return $this->module_types;
	}

	/**
	 * Add an adapter.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @throws \InvalidArgumentException When the type or strategy is invalid.
	 * @throws \LogicException When the type is already registered.
	 */
	public function register( ResourceAdapter $adapter ): void {
		$type = $adapter->get_type();

		if ( 1 !== preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $type ) || strlen( $type ) > 64 ) {
			throw new \InvalidArgumentException( 'Resource types are 1 to 64 lowercase letters, digits, hyphens or underscores.' );
		}

		if ( ! in_array( $adapter->get_merge_strategy(), array( ResourceAdapter::MERGE_WHOLE, ResourceAdapter::MERGE_FIELDS ), true ) ) {
			throw new \InvalidArgumentException( 'Unknown merge strategy.' );
		}

		if ( isset( $this->adapters[ $type ] ) ) {
			throw new \LogicException( sprintf( 'An adapter for "%s" is already registered.', $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$this->adapters[ $type ] = $adapter;
		// Which table's ids the type uses is a fact about the type, kept for the request (IdSpaces).
		\StageBridge\Kernel\IdSpaces::note( $adapter );
	}

	/**
	 * Adapter for a type.
	 *
	 * @param string $type Resource type.
	 */
	public function get( string $type ): ?ResourceAdapter {
		return $this->adapters[ $type ] ?? null;
	}

	/**
	 * Registered types in dependency order.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return array_keys( $this->adapters );
	}
}
