<?php
/**
 * One side of a sync.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\ChecksLinkedFiles;
use StageBridge\Kernel\Contracts\ChecksPackageHealth;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\Contracts\RebuildsOnSave;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Resources\AdapterRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * A site's identity map and adapters.
 */
final class Site {

	/**
	 * Label for logs and errors.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Identity map.
	 *
	 * @var IdentityMap
	 */
	private $identities;

	/**
	 * Adapters.
	 *
	 * @var AdapterRegistry
	 */
	private $adapters;

	/**
	 * Destination finalizer.
	 *
	 * @var callable(\StageBridge\Kernel\Jobs\Job): void|null
	 */
	private $finish;

	/**
	 * Destination eligibility check.
	 *
	 * @var callable|null
	 */
	private $finish_active;

	/**
	 * Save events of this destination, for plugins that rebuild generated files on save.
	 *
	 * @var RebuildsOnSave|null
	 */
	private $rebuild;

	/**
	 * Pages of this destination, to check they load their local files.
	 *
	 * @var ChecksLinkedFiles|null
	 */
	private $linked_files;

	/**
	 * Health check of an installed package on this destination.
	 *
	 * @var ChecksPackageHealth|null
	 */
	private $package_health;

	/** Whether this destination needs derived cache work. */
	public function finish_active(): bool {
		return null === $this->finish_active || ( $this->finish_active )();
	}

	/**
	 * Constructor.
	 *
	 * @param string                   $name       Label.
	 * @param IdentityMap              $identities Identity map.
	 * @param AdapterRegistry          $adapters   Adapters.
	 * @param callable|null            $finish     Destination finalizer.
	 * @param callable|null            $finish_active Destination eligibility.
	 * @param RebuildsOnSave|null      $rebuild Save events of this site as a destination.
	 * @param ChecksLinkedFiles|null   $linked_files Pages of this site as a destination.
	 * @param ChecksPackageHealth|null $package_health Health check of an installed package, for package installs only.
	 */
	public function __construct( string $name, IdentityMap $identities, AdapterRegistry $adapters, ?callable $finish = null, ?callable $finish_active = null, ?RebuildsOnSave $rebuild = null, ?ChecksLinkedFiles $linked_files = null, ?ChecksPackageHealth $package_health = null ) {
		$this->package_health = $package_health;
		$this->linked_files   = $linked_files;
		$this->rebuild        = $rebuild;
		$this->finish_active  = $finish_active;
		$this->finish         = $finish;
		$this->name           = $name;
		$this->identities     = $identities;
		$this->adapters       = $adapters;
	}

	/**
	 * Finish destination derived data.
	 *
	 * @param \StageBridge\Kernel\Jobs\Job $job Job.
	 */
	public function finish( \StageBridge\Kernel\Jobs\Job $job ): void {
		if ( null !== $this->finish ) {
			( $this->finish )( $job );
		}
	}

	/**
	 * Save events of this site as a destination, or null when it has none.
	 */
	public function rebuild(): ?RebuildsOnSave {
		return $this->rebuild;
	}

	/**
	 * Health check of an installed package, or null when this site has none.
	 */
	public function package_health(): ?ChecksPackageHealth {
		return $this->package_health;
	}

	/**
	 * Pages of this site as a destination, or null when they are not checked.
	 */
	public function linked_files(): ?ChecksLinkedFiles {
		return $this->linked_files;
	}

	/**
	 * Label.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Identity map.
	 */
	public function identities(): IdentityMap {
		return $this->identities;
	}

	/**
	 * Adapters.
	 */
	public function adapters(): AdapterRegistry {
		return $this->adapters;
	}

	/**
	 * Adapter for a type.
	 *
	 * @param string $type Resource type.
	 * @throws \LogicException When the site has no adapter for the type.
	 */
	public function adapter( string $type ): ResourceAdapter {
		$adapter = $this->adapters->get( $type );
		if ( null === $adapter ) {
			throw new \LogicException( sprintf( 'Site "%1$s" has no adapter for "%2$s".', $this->name, $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $adapter;
	}
}
