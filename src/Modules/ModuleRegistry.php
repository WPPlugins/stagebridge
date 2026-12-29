<?php
/**
 * Module registry.
 *
 * @package StageBridge
 */

namespace StageBridge\Modules;

use StageBridge\Contracts\AdapterModule;
use StageBridge\WordPress\LocalSite;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\Contracts\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Collects modules during the registration window, then locks.
 *
 * The registry never throws on bad input so a broken extension cannot take
 * the site down. Rejections are recorded as error codes for the caller to report.
 */
final class ModuleRegistry {

	/**
	 * Version of the module contract offered by this Community release.
	 *
	 * 1.1 adds the incoming_packages service (Contracts\IncomingPackages).
	 * 1.2 adds the staging update backup of the deployments service (Contracts\StagingUpdates).
	 * 1.3 adds the stagebridge_elementor_handled filter (Elementor\Adapters\TemplateAdapter::unsupported()) and the
	 * stagebridge_scope_group_types filter (a module's resource types in a scope group, DeploymentService), and counts
	 * review notes as Elementor numeric ID warnings only for Community's Elementor types.
	 * 1.4 adds Kernel\Contracts\AdoptsExistingResources: a type a pair predates is adopted instead of blocked when
	 * both sites' adapters implement it (Daniel, 2026-12-07), and the "term_taxonomy" kind of the
	 * stagebridge_elementor_references filter (a term named by its term_taxonomy_id, ElementorTree). It also adds the
	 * stagebridge_staging_before_removal action, fired once on a staging site live is about to remove (Staging\Remover,
	 * through the adapter runtime's before_removal method), and the stagebridge_staging_removal_notes filter on live,
	 * which may add plain sentences to the removal's finish message from staging's options (Daniel, 2026-12-08).
	 * The planner adopts every such type before it plans the first type of a request, so a resource naming one
	 * reads the shared identity from the first check on.
	 * 1.4.1 (Community 2.0.1) adds Kernel\Contracts\KeyedByRowId, an optional declaration: an adapter declares that
	 * its local key is the ID of a row of one of the site's tables (Kernel\IdSpaces::POSTS, ::TERMS or
	 * "table.column"), and whether it owns those rows. A full restore clears the local key of a declared type's rows
	 * whose object it removed (Recovery\RestoredIdentities), and a write never lands on what a stale key of a type
	 * that owns its rows names (Kernel\Executor). Adapters built on WordPress\Adapters\PostRecords or TermRecords
	 * declare it without a change (2026-12-08). 1.5 is taken by Pro 1.1's contracts (Community 2.2.0).
	 * 1.5 adds Contracts\BackgroundJobs (service background_jobs): a job a person approved may keep running with the
	 * tab closed, through the stagebridge_background_runner filter and the stagebridge_job_approved and
	 * stagebridge_background_changed actions (Daniel, 2026-12-08).
	 * 1.6 adds Contracts\StagingSites (service staging_sites) and the Home, History, Settings, admin screen and
	 * background check pair hooks, for a live site with up to five staging sites (Daniel, 2026-12-15).
	 * 1.7 adds Contracts\PackageInstalls (service package_installs): a module installs a sealed package into same
	 * host staging and puts it back, each approved by the person's one press that started the run (Daniel, 2026-12-23).
	 * Modules written against 1.0, 1.1, 1.2, 1.3, 1.4, 1.5 or 1.6 are still accepted.
	 */
	public const CONTRACT_VERSION = '1.7.0';

	public const ERROR_INVALID_ID            = 'invalid_id';
	public const ERROR_DUPLICATE_ID          = 'duplicate_id';
	public const ERROR_INCOMPATIBLE_CONTRACT = 'incompatible_contract';
	public const ERROR_LOCKED                = 'registry_locked';

	/**
	 * Registered modules keyed by ID.
	 *
	 * @var array<string, Module>
	 */
	private $modules = array();

	/**
	 * Rejected registrations.
	 *
	 * @var list<array{module_id: string, code: string}>
	 */
	private $errors = array();

	/**
	 * Whether registration has closed.
	 *
	 * @var bool
	 */
	private $locked = false;

	/**
	 * Register a module.
	 *
	 * @param Module $module Module to add.
	 * @return bool True when the module was accepted.
	 */
	public function register( Module $module ): bool {
		$id               = $module->get_id();
		self::$kept_local = null;

		if ( $this->locked ) {
			return $this->reject( $id, self::ERROR_LOCKED );
		}

		if ( ! self::is_valid_id( $id ) ) {
			return $this->reject( $id, self::ERROR_INVALID_ID );
		}

		if ( isset( $this->modules[ $id ] ) ) {
			return $this->reject( $id, self::ERROR_DUPLICATE_ID );
		}

		if ( ! self::is_compatible_contract( $module->get_contract_version() ) ) {
			return $this->reject( $id, self::ERROR_INCOMPATIBLE_CONTRACT );
		}

		if ( $module instanceof AdapterModule ) {
			$claimed = $this->table_classifications( array() );
			foreach ( $module->table_classifications() as $table => $kind ) {
				if ( isset( $claimed[ $table ] ) || ! in_array( $kind, array( 'derived', 'transactional', 'definitions' ), true ) ) {
					return $this->reject( $id, 'invalid_table_claim' );
				}
			}
		}
		$this->modules[ $id ] = $module;
		return true;
	}

	/**
	 * Whether a module is registered.
	 *
	 * @param string $id Module ID.
	 */
	public function has( string $id ): bool {
		return isset( $this->modules[ $id ] );
	}

	/**
	 * Get a module by ID.
	 *
	 * @param string $id Module ID.
	 */
	public function get( string $id ): ?Module {
		return $this->modules[ $id ] ?? null;
	}

	/**
	 * All registered modules in registration order.
	 *
	 * @return array<string, Module>
	 */
	public function all(): array {
		return $this->modules;
	}

	/**
	 * Rejected registrations.
	 *
	 * @return list<array{module_id: string, code: string}>
	 */
	public function get_errors(): array {
		return $this->errors;
	}

	/**
	 * Close registration.
	 */
	public function lock(): void {
		$this->locked = true;
	}

	/**
	 * Whether registration has closed.
	 */
	public function is_locked(): bool {
		return $this->locked;
	}

	/**
	 * Module IDs: 1 to 64 characters, lowercase alphanumeric groups joined by single hyphens or underscores.
	 *
	 * @param string $id Module ID.
	 */
	public static function is_valid_id( string $id ): bool {
		return strlen( $id ) <= 64 && 1 === preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $id );
	}

	/**
	 * A module is compatible when it targets the same major version and no newer minor version.
	 *
	 * @param string $version Contract version declared by the module.
	 */
	public static function is_compatible_contract( string $version ): bool {
		if ( 1 !== preg_match( '/^(\d+)\.\d+(?:\.\d+)?$/', $version, $matches ) ) {
			return false;
		}

		$offered_major = (int) self::CONTRACT_VERSION;

		return (int) $matches[1] === $offered_major
			&& version_compare( $version, self::CONTRACT_VERSION, '<=' );
	}

	/**
	 * Record a rejection.
	 *
	 * @param string $id   Module ID.
	 * @param string $code Error code.
	 * @return false
	 */
	private function reject( string $id, string $code ): bool {
		$this->errors[] = array(
			'module_id' => $id,
			'code'      => $code,
		);
		return false;
	}

	/**
	 * Build registered adapter shells in the current site's storage scope.
	 *
	 * @param AdapterRegistry $registry Registry.
	 * @param LocalSite       $site Site.
	 * @param bool            $running_site Actual destination runtime, not a database scope.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		foreach ( $this->modules as $module ) {
			if ( $module instanceof AdapterModule ) {
				$before = $registry->types();
				$module->register_adapters( $registry, $site, $running_site );
				$registry->mark_module_types( array_values( array_diff( $registry->types(), $before ) ) );
			}
		}
	}

	/**
	 * The adapter of one module type, built for the running site's own runtime.
	 *
	 * Used by the destination adapter runtime. It never builds core, file,
	 * option or plugin state adapters. Adapter modules are asked in their
	 * registration order and the search stops at the module that registers
	 * the type, so earlier modules only add their cheap shells and post type
	 * claims, as in a full registry. Returns null for a type no module owns.
	 *
	 * @param string    $type Resource type.
	 * @param LocalSite $site Site-local services of the running site.
	 */
	public function runtime_adapter( string $type, LocalSite $site ): ?\StageBridge\Kernel\Contracts\ResourceAdapter {
		$registry = new AdapterRegistry();
		foreach ( $this->modules as $module ) {
			if ( ! $module instanceof AdapterModule ) {
				continue;
			}
			// One registry, as in a full build: earlier modules' shells and claims are in place.
			$module->register_adapters( $registry, $site, true );
			$adapter = $registry->get( $type );
			if ( null !== $adapter ) {
				return $adapter;
			}
		}
		return null;
	}

	/**
	 * Lowercased names of whole settings each site keeps, cached for the request.
	 *
	 * @var array<string,true>|null
	 */
	private static $kept_local = null;

	/**
	 * Whether a whole setting is one each site keeps (Contracts\KeepsLocalSettings).
	 *
	 * Cached once per request. Without a booted plugin no module can be asked, so
	 * the answer is $unknown: plugin setting sync passes true and keeps everything
	 * local (fail closed).
	 *
	 * @param string $name    Option name.
	 * @param bool   $unknown Answer when no module registry is available.
	 */
	public static function keeps_local_setting( string $name, bool $unknown = true ): bool {
		if ( null === self::$kept_local ) {
			$plugin = \StageBridge\Plugin::instance();
			if ( null === $plugin ) {
				return $unknown;
			}
			self::$kept_local = array_fill_keys( array_map( 'strtolower', $plugin->modules()->local_settings() ), true );
		}
		return isset( self::$kept_local[ strtolower( $name ) ] );
	}

	/**
	 * Whole plugin settings each site keeps, from every module that declares them.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		$names = array();
		foreach ( $this->modules as $module ) {
			if ( $module instanceof \StageBridge\Contracts\KeepsLocalSettings ) {
				$names = array_merge( $names, array_values( array_filter( $module->local_settings(), 'is_string' ) ) );
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Keys of a plugin setting that hold local IDs, from every module that declares them.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_keys( string $option ): array {
		$keys = array();
		foreach ( $this->modules as $module ) {
			if ( $module instanceof \StageBridge\Contracts\KeepsLocalIdSettingKeys ) {
				$keys = array_merge( $keys, array_values( array_filter( $module->local_id_setting_keys( $option ), 'is_string' ) ) );
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Patterns for keys of a plugin setting that hold local IDs, from every module that declares them.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_key_patterns( string $option ): array {
		$patterns = array();
		foreach ( $this->modules as $module ) {
			if ( $module instanceof \StageBridge\Contracts\KeepsLocalIdSettingKeyPatterns ) {
				$patterns = array_merge( $patterns, array_values( array_filter( $module->local_id_setting_key_patterns( $option ), 'is_string' ) ) );
			}
		}
		return array_values( array_unique( $patterns ) );
	}

	/**
	 * Keys of a plugin setting each site keeps, from every module that declares them.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_setting_keys( string $option ): array {
		$keys = array();
		foreach ( $this->modules as $module ) {
			if ( $module instanceof \StageBridge\Contracts\KeepsLocalSettingKeys ) {
				$keys = array_merge( $keys, array_values( array_filter( $module->local_setting_keys( $option ), 'is_string' ) ) );
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Classify claimed tables before generic provisioning, including new installs.
	 *
	 * @param array<string,string> $tables Existing classifications.
	 * @return array<string,string>
	 * @throws \LogicException When modules claim the same table or an unknown class.
	 */
	public function table_classifications( array $tables ): array {
		foreach ( $this->modules as $module ) {
			if ( ! $module instanceof AdapterModule ) {
				continue;
			}
			foreach ( $module->table_classifications() as $table => $kind ) {
				if ( isset( $tables[ $table ] ) || ! in_array( $kind, array( 'derived', 'transactional', 'definitions' ), true ) ) {
					throw new \LogicException( 'Adapter table ownership must be exclusive and classified.' );
				}
				$tables[ $table ] = $kind;
			}
		}
		return $tables;
	}
}
