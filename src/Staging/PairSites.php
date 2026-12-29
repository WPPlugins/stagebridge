<?php
/**
 * Both sites of a same host pair, ready for the kernel.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Contracts\CreatesScopedAdapter;
use StageBridge\Files\Exclusions;
use StageBridge\Files\FileAdapter;
use StageBridge\Files\FileSite;
use StageBridge\Files\Location;
use StageBridge\Files\Locations;
use StageBridge\Files\TransferPolicy;
use StageBridge\Files\WorkBudget;
use StageBridge\Files\WpFilesystem;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\Kernel\Site;
use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\Kernel\SyncContext;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Staging\Database\StagingDb;
use StageBridge\WordPress\EventPosts;
use StageBridge\WordPress\PluginOwnership;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\Storage\StorageKey;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\ResourceAdapters;
use StageBridge\WordPress\StagingValues;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the kernel sites of a live site and its same host staging site.
 *
 * Live runs in the current request. Staging is reached through its own
 * database connection and folder: its WordPress adapters run inside a
 * StagingScope, its file adapter works on its own folders, and its identity
 * map lives in its own StageBridge tables. The baseline is kept on live.
 *
 * Phase 6 builds one of these per request and calls context() for the
 * direction it runs, with that request's work budget.
 */
final class PairSites {

	/**
	 * Live pair row.
	 *
	 * @var Pair
	 */
	private $pair;

	/**
	 * Staging site.
	 *
	 * @var StagingTarget
	 */
	private $target;

	/**
	 * Staging database.
	 *
	 * @var StagingDb
	 */
	private $staging_db;

	/**
	 * Plugin ownership, read once per request.
	 *
	 * @var PluginOwnership|null
	 */
	private $ownership;

	/**
	 * Whether staging's settings table does not exist.
	 *
	 * @var bool
	 */
	private $tables_gone = false;

	/**
	 * Live identities and the pair baseline.
	 *
	 * @var WpdbResourceTable
	 */
	private $live_identities;

	/**
	 * Staging identities.
	 *
	 * @var WpdbResourceTable
	 */
	private $staging_identities;

	/**
	 * Staging scope.
	 *
	 * @var StagingScope
	 */
	private $scope;

	/** Destination pair ID.
	 *
	 * @var int
	 */
	private $staging_pair_id;

	/**
	 * Live file site, built on first use.
	 *
	 * @var FileSite|null
	 */
	private $live_files = null;

	/**
	 * Staging file site, built on first use.
	 *
	 * @var FileSite|null
	 */
	private $staging_files = null;

	/**
	 * Constructor.
	 *
	 * @param Pair          $pair        Live pair row.
	 * @param StagingTarget $target      Staging site.
	 * @param \wpdb         $live_db     Live database.
	 * @param Schema        $live_schema Live schema.
	 * @param StagingDb     $staging_db  Staging database with the staging prefix set.
	 * @param Clock         $clock       Clock.
	 * @throws \InvalidArgumentException When the pair is not a same host pair stored on live.
	 */
	public function __construct( Pair $pair, StagingTarget $target, \wpdb $live_db, Schema $live_schema, StagingDb $staging_db, Clock $clock ) {
		if ( ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role ) {
			throw new \InvalidArgumentException( 'Only the live row of a same host pair has local sites.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$staging_pair_id = (int) ( $pair->security_meta['staging_pair_id'] ?? 0 );
		if ( $staging_pair_id < 1 ) {
			throw new \InvalidArgumentException( 'The pair has no staging row yet.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$this->live_db            = $live_db;
		$this->staging_pair_id    = $staging_pair_id;
		$this->pair               = $pair;
		$this->target             = $target;
		$this->staging_db         = $staging_db;
		$this->live_identities    = WpdbResourceTable::for_schema( $live_db, $live_schema, $pair->id, $clock );
		$this->staging_identities = WpdbResourceTable::for_schema( $staging_db, new Schema( $target->prefix(), '' ), $staging_pair_id, $clock );
		$this->scope              = new StagingScope( $staging_db, $target->root(), $target->url() );
	}

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $live_db;

	/**
	 * Whether staging is asked nothing (for_undo_on_live()).
	 *
	 * @var bool
	 */
	private $closed = false;

	/**
	 * Whether staging's folder is gone while its database is still read (without_folder()).
	 *
	 * @var bool
	 */
	private $folder_gone = false;

	/**
	 * Sites for an Undo on live while staging cannot be read: staging holds nothing here and is asked nothing.
	 *
	 * Undo puts live's own kept copies back and reads nothing from the other site. The one thing staging knows that
	 * matters on live is which setting belongs to which plugin, and the pull wrote that down on live for each setting it
	 * brought.
	 *
	 * @param Pair          $pair        Live pair row.
	 * @param StagingTarget $target      Staging site.
	 * @param \wpdb         $live_db     Live database.
	 * @param Schema        $live_schema Live schema.
	 * @param Clock         $clock       Clock.
	 * @param callable      $settings    Reads the settings of the pull (owned_then()).
	 */
	public static function for_undo_on_live( Pair $pair, StagingTarget $target, \wpdb $live_db, Schema $live_schema, Clock $clock, callable $settings ): self {
		$sites            = new self( $pair, $target, $live_db, $live_schema, StagingDb::closed_to( $target->prefix() ), $clock );
		$sites->closed    = true;
		$sites->ownership = $sites->owned_by( array() )->with( $settings );
		return $sites;
	}

	/**
	 * The same sites for a pull that began and whose staging folder is gone since.
	 *
	 * Every file of staging reads as gone, so none is copied, and what live already got is noted for Undo. Staging's
	 * database is as before.
	 */
	public function without_folder(): self {
		$sites                = clone $this;
		$sites->folder_gone   = true;
		$sites->staging_files = null;
		return $sites;
	}

	/**
	 * The same sites for the Undo of one push or pull, knowing which plugin or theme each of its settings belonged to
	 * when it ran.
	 *
	 * Staging's record may be gone or older by now (a table deleted, an older copy of the database put back). Without
	 * an owner a setting is never read or written, so Undo would leave it behind. Where staging's record names an
	 * owner, that one counts. A copy, so that nothing else in the request goes by what one Undo knows.
	 *
	 * @param callable $settings Reads the settings by plugin or theme, in the form of PluginOwnership's ledger. Asked
	 *                           only for a setting nothing else gives an owner.
	 */
	public function owned_then( callable $settings ): self {
		// Every context builds these, so rows of History that share these sites (StagingService::reuse_sites()) share them too.
		$this->live_files();
		$this->staging_files();
		$sites              = clone $this;
		$sites->ownership   = $this->ownership()->with( $settings );
		$sites->tables_gone = $this->tables_gone;
		return $sites;
	}

	/**
	 * The restore markers of both sites, each read with one query on that site's options table.
	 *
	 * A full restore records its marker (RestoreMarker::OPTION) on the restored site before it
	 * changes anything there, and keeps it through the swap, so a restore that fails part way
	 * still counts. Only planning reads them (Daniel, 2026-11-17).
	 *
	 * @return array{live: array<string,mixed>|null, staging: array<string,mixed>|null}
	 * @throws \StageBridge\Deploy\Refusal When staging's marker cannot be read: nothing is planned then.
	 */
	public function restore_markers(): array {
		$markers = array();
		foreach ( array(
			'live'    => array( $this->live_db, $this->live_db->options ),
			'staging' => array( $this->staging_db, $this->target->prefix() . 'options' ),
		) as $site => list( $db, $table ) ) {
			$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $table, \StageBridge\Recovery\RestoreMarker::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One indexed read of the restore marker, only while planning.
			if ( '' !== $db->last_error ) {
				throw new \StageBridge\Deploy\Refusal( __( 'StageBridge could not check whether this site was restored from a backup, so it planned nothing. Try again in a moment.', 'stagebridge' ), \StageBridge\Deploy\Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$marker           = null === $value ? null : StagingValues::plain( (string) $value );
			$markers[ $site ] = is_array( $marker ) && isset( $marker['id'] ) ? $marker : null;
		}
		return array(
			'live'    => $markers['live'],
			'staging' => $markers['staging'],
		);
	}

	/**
	 * Live pair row.
	 */
	public function pair(): Pair {
		return $this->pair;
	}

	/**
	 * Staging database.
	 */
	public function staging_db(): StagingDb {
		return $this->staging_db;
	}

	/**
	 * Scope for running WordPress code against staging.
	 */
	public function scope(): StagingScope {
		return $this->scope;
	}

	/**
	 * Live identities, which also hold the pair baseline.
	 */
	public function live_identities(): WpdbResourceTable {
		return $this->live_identities;
	}

	/**
	 * Staging identities.
	 */
	public function staging_identities(): WpdbResourceTable {
		return $this->staging_identities;
	}

	/**
	 * Live and staging kernel sites for one request.
	 *
	 * @param WorkBudget $budget Work budget of the request, used by the file engine.
	 * @return array{Site, Site} Live, then staging.
	 * @throws \LogicException When a scoped adapter changes its resource type.
	 */
	public function sites( WorkBudget $budget ): array {
		list( $live_files, $staging_files ) = FileAdapter::for_same_host_pair( $this->live_files(), $this->staging_files(), TransferPolicy::defaults(), $budget );

		$recorded  = (array) ( $this->pair->security_meta['identity_types'] ?? array() );
		$ownership = $this->ownership();
		// Asked only when a site's post types are read: screens that list jobs build these sites without needing it.
		$live_table     = $this->live_db->options;
		$live_has_em    = function () use ( $live_table ): bool {
			return EventPosts::events_manager_active_in( $this->live_db, $live_table );
		};
		$staging_has_em = function (): bool {
			// Whatever the pull brought was carried then, so Undo may put it back.
			return ! $this->closed && EventPosts::events_manager_active_in( $this->staging_db, $this->target->prefix() . 'options' );
		};
		$live_urls      = array(
			'home'    => (string) get_option( 'home' ),
			'siteurl' => (string) get_option( 'siteurl' ),
		);
		$staging_urls   = array(
			'home'    => $this->target->url(),
			'siteurl' => $this->target->url(),
		);
		$live           = new Site(
			'live',
			$this->live_identities,
			( new ResourceAdapters() )->for_site( $this->live_identities, $live_files, true, $ownership, wp_normalize_path( WP_CONTENT_DIR ), $staging_urls, $live_urls, $staging_has_em, $recorded ),
			static function ( \StageBridge\Kernel\Jobs\Job $job ): void {
				// Live's page caches are cleared once, after the job: Deploy\LiveCache.
				\StageBridge\Elementor\AfterChanges::run( $job, false, \StageBridge\Elementor\AfterChanges::scope( $job ), false );
			},
			array( \StageBridge\Elementor\AfterChanges::class, 'active' ),
			new \StageBridge\WordPress\SaveEvents(),
			new \StageBridge\WordPress\LinkedFiles()
		);

		if ( $this->closed ) {
			$registry = new AdapterRegistry();
			$registry->register( $staging_files );
			return array( $live, new Site( 'staging', new \StageBridge\Files\IncomingIdentities(), $registry ) );
		}

		// Staging runs inside a scope in live's request: plugin code loaded for live must not act on it.
		$registry = new AdapterRegistry();
		$registry->register( $staging_files );
		$inner = ( new ResourceAdapters() )->for_site( $this->staging_identities, null, false, $ownership, $this->target->root() . '/wp-content', $live_urls, $staging_urls, $live_has_em, $recorded );
		foreach ( $inner->types() as $type ) {
			$adapter = $inner->get( $type );
			if ( null === $adapter ) {
				continue;
			}
			if ( $adapter instanceof CreatesScopedAdapter ) {
				// The adapter wraps itself: reads in the scope, writes in staging's own WordPress.
				$wrapped = $adapter->for_scope( $this->scope, new AdapterRuntimeClient( $this->staging_db, $this->target, $this->staging_pair_id, $type, $live_urls ) );
				if ( $wrapped->get_type() !== $type ) {
					throw new \LogicException( 'A scoped adapter must keep its resource type.' );
				}
				$registry->register( $wrapped );
			} else {
				$registry->register( ScopedAdapter::wrap( $adapter, $this->scope ) );
			}
		}

		return array(
			$live,
			new Site(
				'staging',
				$this->staging_identities,
				$registry,
				function ( \StageBridge\Kernel\Jobs\Job $job ): void {
					// The job's items are in live's database: decide before entering staging's scope.
					$css = \StageBridge\Elementor\AfterChanges::scope( $job );
					$this->scope->run(
						static function () use ( $job, $css ): void {
							\StageBridge\Elementor\AfterChanges::stage( $job, $css );
						}
					);
				},
				function (): bool {
					return $this->scope->run( array( \StageBridge\Elementor\AfterChanges::class, 'active' ) );
				},
				$this->staging_save_events(),
				$this->staging_pages()
			),
		);
	}

	/**
	 * Whether Events Manager is active on live or on staging, so its posts are left out of both directions (EventPosts).
	 */
	public function events_manager_active(): bool {
		return EventPosts::events_manager_active_in( $this->live_db, $this->live_db->options ) || EventPosts::events_manager_active_in( $this->staging_db, $this->target->prefix() . 'options' );
	}

	/**
	 * Save events of the staging site, fired in staging's own WordPress through the adapter runtime.
	 */
	public function staging_save_events(): RuntimeSaveEvents {
		$live_urls = array(
			'home'    => (string) get_option( 'home' ),
			'siteurl' => (string) get_option( 'siteurl' ),
		);
		return new RuntimeSaveEvents( new AdapterRuntimeClient( $this->staging_db, $this->target, $this->staging_pair_id, \StageBridge\WordPress\References::TYPE_POST, $live_urls ) );
	}

	/**
	 * Pages of the staging site, opened at its own address with StageBridge's HTTP authentication for it.
	 */
	public function staging_pages(): ScopedLinkedFiles {
		return new ScopedLinkedFiles( new \StageBridge\WordPress\LinkedFiles( $this->target->url(), $this->target->http_auth_user(), $this->target->http_auth_password() ), $this->scope );
	}

	/**
	 * Sync context for one direction: push copies staging to live, pull copies live to staging.
	 *
	 * @param string     $direction Push or pull.
	 * @param WorkBudget $budget    Work budget of the request.
	 * @throws \InvalidArgumentException When the direction is unknown.
	 */
	public function context( string $direction, WorkBudget $budget ): SyncContext {
		list( $live, $staging ) = $this->sites( $budget );
		$unrecorded             = array_values( array_diff( $live->adapters()->module_types(), (array) ( $this->pair->security_meta['identity_types'] ?? array() ) ) );
		// Identity kinds adapters need beyond their own type, such as related taxonomies.
		foreach ( $live->adapters()->types() as $type ) {
			$adapter = $live->adapters()->get( $type );
			if ( $adapter instanceof \StageBridge\Kernel\Contracts\RequiresIdentityCoverage ) {
				foreach ( array_keys( $adapter->coverage_types() ) as $kind ) {
					if ( ! in_array( (string) $kind, (array) ( $this->pair->security_meta['identity_types'] ?? array() ), true ) ) {
						$unrecorded[] = (string) $kind;
					}
				}
			}
		}
		$unrecorded = array_values( array_unique( $unrecorded ) );
		// with_adoptable_types(): types the planner adopts instead of blocking, when both sites' adapters opt in (Daniel, 2026-12-07).
		if ( SyncKernel::DIRECTION_PUSH === $direction ) {
			return ( new SyncContext( $this->pair->id, $staging, $live, $this->live_identities ) )->with_unrecorded_types( $unrecorded )->with_adoptable_types( $unrecorded );
		}
		if ( SyncKernel::DIRECTION_PULL === $direction ) {
			return ( new SyncContext( $this->pair->id, $live, $staging, $this->live_identities ) )->with_unrecorded_types( $unrecorded )->with_adoptable_types( $unrecorded );
		}
		throw new \InvalidArgumentException( 'Direction must be push or pull.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
	}

	/**
	 * Sync context of a package install: an incoming package into staging's folder of that package.
	 *
	 * The source holds only the package. Staging shows only that folder, so nothing else of staging is
	 * scanned, compared or removed. The context replaces the folder as a whole and moves no baseline.
	 *
	 * @param \StageBridge\Files\IncomingSite $incoming Sealed package.
	 * @param WorkBudget                      $budget   Work budget of the request.
	 * @throws \LogicException When the staging site is not the one this pair describes.
	 */
	public function install_context( \StageBridge\Files\IncomingSite $incoming, WorkBudget $budget ): SyncContext {
		$policy  = TransferPolicy::defaults();
		$staging = $this->staging_files();
		$files   = new FileAdapter( $staging, $incoming, $policy, $budget );
		$files->limit_to_package( $incoming->package() );
		$registry = new AdapterRegistry();
		$registry->register( $files );
		$live_urls = array(
			'home'    => (string) get_option( 'home' ),
			'siteurl' => (string) get_option( 'siteurl' ),
		);
		$health    = new RuntimePackageHealth(
			function ( string $kind ) use ( $live_urls ): AdapterRuntimeClient {
				return new AdapterRuntimeClient( $this->staging_db, $this->target, $this->staging_pair_id, $kind, $live_urls );
			}
		);
		$site      = new Site( 'staging', $this->staging_identities, $registry, null, null, null, null, $health );
		return ( new SyncContext( $this->pair->id, $incoming->site( $policy, $budget, $staging->exclusions() ), $site, $this->live_identities ) )->replacing_folders()->without_baseline();
	}

	/**
	 * WordPress version staging runs, read from its version.php as plain text. Empty when unknown.
	 */
	public function staging_wordpress_version(): string {
		return WordPressVersion::read( $this->target->root() );
	}

	/**
	 * Live file site.
	 */
	public function live_files(): FileSite {
		if ( null === $this->live_files ) {
			$this->live_files = FileSite::for_current_site( true );
		}
		return $this->live_files;
	}

	/**
	 * Staging file site: its own folders, protected storage and secret.
	 */
	public function staging_files(): FileSite {
		if ( null === $this->staging_files ) {
			$content = $this->target->root() . '/wp-content';
			$roots   = array(
				Location::UPLOADS    => $content . '/uploads',
				Location::PLUGINS    => $content . '/plugins',
				Location::THEMES     => $content . '/themes',
				Location::MU_PLUGINS => $content . '/mu-plugins',
			);
			// Without staging no folder of its is open to anyone: it may be gone, or another site's by now.
			$locations = $this->closed || $this->folder_gone ? new Locations( array(), ABSPATH, true ) : new Locations( $roots, $this->target->root(), true );
			$fs        = new WpFilesystem( $locations->code_roots() );
			$clock     = new SystemClock();
			$storage   = new ProtectedStorage( $roots[ Location::UPLOADS ] . '/' . ProtectedStorage::FOLDER, $this->storage_secret(), $fs, $clock );
			$storage->set_quota( RecoverySettings::quota() );

			$this->staging_files = new FileSite( $locations, $fs, $storage, $clock, Exclusions::filtered() );
			$this->staging_files->set_retention( RecoverySettings::retention() );
			$db    = $this->staging_db;
			$table = $this->target->prefix() . 'options';
			$this->staging_files->set_switch_clear(
				static function ( string $journal ) use ( $db, $table ): void {
					\StageBridge\Files\SwitchRecovery::clear_notice( $db, $table, $journal );
				}
			);
			$this->staging_files->set_switch_notice(
				static function ( array $notice ) use ( $db, $table ): void {
					\StageBridge\Files\SwitchRecovery::store_notice( $db, $table, $notice );
				}
			);
		}
		return $this->staging_files;
	}

	/**
	 * Which settings and tables belong to which plugin: the ledger staging
	 * kept, and the plugins and themes installed on either site.
	 *
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function ownership(): PluginOwnership {
		if ( null === $this->ownership ) {
			$db     = $this->staging_db;
			$stored = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->target->prefix() . 'options', PluginOwnership::LEDGER_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			// Without the record a setting only it knows looks gone on both sites, and a check would forget it.
			// A staging site whose tables are gone (1146) has no record: Undo on live goes on without it.
			if ( null === $stored && 1146 !== \StageBridge\Staging\Database\DbError::code( $db ) ) {
				\StageBridge\Database\Answered::check( $db );
			}
			$this->tables_gone = null === $stored && 1146 === \StageBridge\Staging\Database\DbError::code( $db );
			$ledger            = is_string( $stored ) ? StagingValues::plain( $stored ) : array();
			$this->ownership   = $this->owned_by( is_object( $ledger ) ? array() : $ledger );
		}
		return $this->ownership;
	}

	/**
	 * Whether ownership() found that staging has no settings table any more.
	 */
	public function tables_gone(): bool {
		return $this->tables_gone;
	}

	/**
	 * Ownership by a ledger and by the plugins and themes installed on either site.
	 *
	 * @param mixed $ledger Ledger.
	 */
	private function owned_by( $ledger ): PluginOwnership {
		$staging = $this->closed ? array() : PluginOwnership::packages_in( $this->target->root() . '/wp-content' );
		return new PluginOwnership( $ledger, array_merge( PluginOwnership::packages_in( wp_normalize_path( WP_CONTENT_DIR ) ), $staging ) );
	}

	/**
	 * The IDs of the posts staging's plugins manage by themselves (ManagedPosts), read from staging's own options.
	 *
	 * @return list<int>
	 */
	public function managed_posts(): array {
		$db  = $this->staging_db;
		$ids = array();
		foreach ( \StageBridge\WordPress\ServiceConnections::managed_post_options() as $name ) {
			$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->target->prefix() . 'options', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			$id    = \StageBridge\WordPress\ManagedPosts::parse( $value );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Staging's protected storage secret, created when missing.
	 *
	 * Null when staging's settings table does not exist (1146): someone deleted staging's tables by hand. Undo on live
	 * needs nothing from staging's storage and goes on. Whatever does need it stops there. No secret is made up.
	 *
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	private function storage_secret(): ?string {
		if ( $this->closed ) {
			return null;
		}
		try {
			return StorageKey::of( $this->staging_db, $this->target->prefix() . 'options' );
		} catch ( \StageBridge\Recovery\DatabaseFailure $e ) {
			if ( 1146 !== \StageBridge\Staging\Database\DbError::code( $this->staging_db ) ) {
				throw $e;
			}
			return null;
		}
	}
}
