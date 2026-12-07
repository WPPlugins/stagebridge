<?php
/**
 * Small dependency container.
 *
 * @package StageBridge
 */

namespace StageBridge;

use StageBridge\Exceptions\ServiceNotFoundException;

defined( 'ABSPATH' ) || exit;

/**
 * Holds lazily built, shared services.
 *
 * Factories run on first use only. A service ID can be registered once, so an
 * extension can add services but never replace a Community one.
 */
final class Container {

	/**
	 * Service factories keyed by ID.
	 *
	 * @var array<string, callable(Container): mixed>
	 */
	private $factories = array();

	/**
	 * Built services keyed by ID.
	 *
	 * @var array<string, mixed>
	 */
	private $services = array();

	/**
	 * Register a service factory.
	 *
	 * @param string                     $id      Service ID.
	 * @param callable(Container): mixed $factory Builds the service, receives the container.
	 * @throws \LogicException When the ID is already registered.
	 */
	public function set( string $id, callable $factory ): void {
		if ( $this->has( $id ) ) {
			throw new \LogicException( sprintf( 'StageBridge service "%s" is already registered and cannot be replaced.', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$this->factories[ $id ] = $factory;
	}

	/**
	 * Whether a service is registered.
	 *
	 * @param string $id Service ID.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Get a service, building it on first use.
	 *
	 * @param string $id Service ID.
	 * @return mixed
	 * @throws ServiceNotFoundException When the ID is unknown.
	 */
	public function get( string $id ) {
		if ( ! $this->has( $id ) ) {
			throw new ServiceNotFoundException( sprintf( 'StageBridge service "%s" is not registered.', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		if ( ! array_key_exists( $id, $this->services ) ) {
			$this->services[ $id ] = ( $this->factories[ $id ] )( $this );
		}

		return $this->services[ $id ];
	}
}
