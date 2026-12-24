<?php
/**
 * Installs and upgrades the Community tables.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

use StageBridge\Admin\ColorScheme;
use StageBridge\Deploy\SyncScope;
use StageBridge\Plugin;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Staging\ChangeSignal;
use StageBridge\Staging\Configure\SafetyProfile;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\WordPress\Adapters\OptionAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\PendingReferences;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\PluginOwnership;

defined( 'ABSPATH' ) || exit;

/**
 * Runs dbDelta for the six Community tables and tracks the schema version.
 */
final class Installer {

	/**
	 * Option holding the installed schema version.
	 */
	public const VERSION_OPTION = 'stagebridge_db_version';

	/**
	 * Schema version from which a background grant lives in its job's row instead of an option.
	 */
	private const GRANTS_IN_JOBS = 10;

	/**
	 * Every fixed option StageBridge 2.0 writes. Uninstall deletes exactly these and DYNAMIC_OPTIONS.
	 */
	public const OPTIONS = array(
		self::VERSION_OPTION,
		ProtectedStorage::SECRET_OPTION,
		ProtectedStorage::CLOSED_OPTION,
		// The background check's switch, last Home visit, last seen staging change and ticket signing key.
		\StageBridge\Deploy\BackgroundCheck::ENABLED_OPTION,
		\StageBridge\Deploy\BackgroundCheck::HOME_OPTION,
		\StageBridge\Deploy\BackgroundCheck::SEEN_OPTION,
		\StageBridge\Deploy\BackgroundCheck::MATCH_OPTION,
		\StageBridge\Deploy\BackgroundCheck::PERMIT_OPTION,
		\StageBridge\Deploy\BackgroundCheck::CHAIN_OPTION,
		\StageBridge\Deploy\BackgroundCheck::HOME_PAIRS_OPTION,
		\StageBridge\Deploy\BackgroundCheck::HOME_SHOWN_OPTION,
		\StageBridge\Deploy\BackgroundCheck::TURN_OPTION,
		\StageBridge\Files\SwitchRecovery::OPTION,
		\StageBridge\Files\SwitchRecovery::ATTENTION,
		\StageBridge\Files\SwitchRecovery::RETIREMENT,
		\StageBridge\Files\SwitchRecovery::ORPHANS,
		\StageBridge\Files\SwitchRecovery::ORPHANS_DISMISSED,
		RecoverySettings::OPTION,
		TableSpace::REBUILT_OPTION,
		// Left by the old format if its reset never ran; the reset deletes it first.
		\StageBridge\Recovery\CheckpointReset::LEGACY_CAPS,
		// The format gate shared by the checkpoint and restore families (CheckpointReset::OPTION).
		\StageBridge\Recovery\StorageReset::OPTION,
		\StageBridge\Recovery\CheckpointReset::NOTICE,
		'stagebridge_restore_point_cleanup',
		// The last full restore of this site, which sets older baselines aside.
		\StageBridge\Recovery\RestoreMarker::OPTION,
		\StageBridge\WordPress\AdapterRuntimeController::SWEEP_CLOCK,
		\StageBridge\Elementor\AfterChanges::PENDING,
		OptionAdapter::OPERATIONS_OPTION,
		PendingReferences::OPTION,
		SafetyProfile::OPTION,
		SyncScope::OPTION,
		\StageBridge\Deploy\IgnoredSelfChanges::OPTION,
		SafetyRefresher::BUILD_OPTION,
		\StageBridge\Staging\StagingService::GUARD_BUILD_OPTION,
		SafetyRefresher::OPTION,
		SafetyRefresher::PLUGIN_OPTION,
		\StageBridge\Staging\Configure\StagingCompanions::OPTION,
		ChangeSignal::OPTION,
		ChangeSignal::LIVE_OPTION,
		PluginOwnership::LEDGER_OPTION,
		PluginStateAdapter::ACTIVATING_OPTION,
		PersonChanges::OPTION,
		PersonChanges::UNCERTAIN_OPTION,
		// On a staging site: the secret shared with live.
		\StageBridge\Staging\PairLinkSecret::OPTION,
		// Where staging was, for the next Create staging: location only, never a secret.
		\StageBridge\Staging\StagingLocation::OPTION,
		// When staging was reconnected after a server move: dates and which details changed, never a secret or a folder.
		\StageBridge\Staging\Reconnect\ReconnectLog::OPTION,
		// Set while any job may run in the background with the tab closed.
		\StageBridge\Contracts\BackgroundJobs::ANY_OPTION,
		// The job whose cached pages are still being cleared.
		\StageBridge\Deploy\LiveCache::CLEARING_OPTION,
	);

	/**
	 * Option names 2.0 writes with a variable part: prefix => regular expression of the rest.
	 *
	 * Uninstall deletes a row only when its whole name has this shape, so StageBridge 1.x
	 * options (stagebridge_staging_slug and the like) and other plugins' options stay. The one
	 * exception is the old grant prefix: every name the database takes to start with it goes
	 * (remove_old_grants()). A grant was an option only before schema version 10, so the options
	 * API added any such name since: a spelling the database matches to a grant name, or a name
	 * longer than option_name that the database cut short, maybe ending in spaces.
	 */
	public const DYNAMIC_OPTIONS = array(
		PersonChanges::SAVING_PREFIX                       => '[0-9a-f]{12}',
		\StageBridge\Deploy\BackgroundCheck::REPLACED_PREFIX => '[0-9]+',
		\StageBridge\Deploy\BackgroundCheck::HOME_PREFIX   => '[0-9]+',
		\StageBridge\Deploy\BackgroundCheck::PERMIT_PREFIX => '[0-9]+',
		\StageBridge\WordPress\AdapterRuntimeController::PREFIX => '[0-9a-f]{64}',
		\StageBridge\WooCommerce\ProductAdapter::CREATION_PREFIX => '[0-9a-f]{64}',
		\StageBridge\WooCommerce\AttributeAdapter::INTENT_PREFIX => '[0-9a-f]{64}',
		\StageBridge\WooCommerce\AttributeTermAdapter::INTENT_PREFIX => '[0-9a-f]{64}',
		\StageBridge\Staging\StagingLogin::OPTION_PREFIX   => '[0-9a-f]{32}',
		'_transient_' . \StageBridge\Staging\StagingLogin::RATE_TRANSIENT => '[0-9]+',
		'_transient_timeout_' . \StageBridge\Staging\StagingLogin::RATE_TRANSIENT => '[0-9]+',
		'_transient_' . \StageBridge\Staging\StagingService::PROBE_PREFIX => '[0-9]+_[0-9a-f]{16}',
		'_transient_timeout_' . \StageBridge\Staging\StagingService::PROBE_PREFIX => '[0-9]+_[0-9a-f]{16}',
		'_transient_' . \StageBridge\Recovery\RecoveryService::KEPT_TRANSIENT => '[0-9]+',
		'_transient_timeout_' . \StageBridge\Recovery\RecoveryService::KEPT_TRANSIENT => '[0-9]+',
		'_transient_' . \StageBridge\Admin\LiveVersionNotice::RATE_TRANSIENT => '[0-9]+',
		'_transient_timeout_' . \StageBridge\Admin\LiveVersionNotice::RATE_TRANSIENT => '[0-9]+',
		// A person's permission for one job to run in the background, by job ID, before schema version 10.
		\StageBridge\Deploy\GrantGuard::PREFIX             => '[0-9]+',
	);

	/**
	 * Working tables 2.0 creates and drops itself, left only by crashed work: name after the
	 * site prefix => regular expression of the rest. They never hold the only copy of site data.
	 */
	public const WORKING_TABLES = array(
		\StageBridge\Deploy\PluginTables::TEMPORARY      => '[0-9a-f]{12}',
		\StageBridge\Recovery\LocalDatabase::REPLACEMENT => '[0-9a-f]{12}',
		\StageBridge\Recovery\LocalDatabase::RETIRED     => '[0-9a-f]{12}',
	);

	/**
	 * Table definitions.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Constructor.
	 *
	 * @param Schema $schema Table definitions.
	 */
	public function __construct( Schema $schema ) {
		$this->schema = $schema;
	}

	/**
	 * Build an installer for the current site.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public static function for_wpdb( \wpdb $wpdb ): self {
		return new self( new Schema( $wpdb->prefix, $wpdb->get_charset_collate() ) );
	}

	/**
	 * Table definitions used by this installer.
	 */
	public function schema(): Schema {
		return $this->schema;
	}

	/**
	 * Create or update every table, then record the schema version.
	 *
	 * @param bool $upgrade Whether this runs because an older schema version is installed.
	 */
	public function install( bool $upgrade = false ): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( array_values( $this->schema->create_statements() ) );
		global $wpdb;
		Schema::drop_legacy_unique( $wpdb, $this->schema->table( 'resources' ) );

		$installed = get_option( self::VERSION_OPTION );
		if ( false === $installed ) {
			// A fresh install has no loose restore points or checkpoints; an upgrade keeps both
			// gates pending for their resets. Each family saves only its own key of the shared option.
			\StageBridge\Recovery\StorageReset::install_fresh();
			\StageBridge\Recovery\CheckpointReset::install_fresh();
		} elseif ( $upgrade ) {
			// Jobs created from now on were planned by this code, even before anyone opens History.
			\StageBridge\Recovery\CheckpointReset::mark_upgrade( time() );
		}
		if ( false === $installed || (int) $installed < self::GRANTS_IN_JOBS ) {
			// Grants from before this version are not carried over: their jobs wait until a person allows them again.
			self::remove_old_grants( $wpdb );
			// A site that went back to schema 9 and forward again keeps the column, since dbDelta never drops one.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET background = NULL WHERE background IS NOT NULL', $this->schema->table( 'jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Grants a downgrade left in the jobs table.
			$this->settle_any( $wpdb );
		}
		update_option( self::VERSION_OPTION, Schema::VERSION, true );
	}

	/**
	 * Remove every row the database takes to start with the old grant prefix, each by its stored name: where
	 * background grants were kept before schema version 10. delete_option() trims a name, and one the database
	 * cut short to the column can end in white space, so each row goes by the name it is stored under.
	 *
	 * @param \wpdb $wpdb Database of this site.
	 */
	private static function remove_old_grants( \wpdb $wpdb ): void {
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( \StageBridge\Deploy\GrantGuard::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Rows under the old grant prefix.
		foreach ( $names as $name ) {
			$name = (string) $name;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One row under the old grant prefix, by its stored name.
			wp_cache_delete( $name, 'options' );
		}
		if ( array() !== $names ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * The option that says a grant is open, set from the jobs table once the old grants are gone.
	 *
	 * @param \wpdb $wpdb Database of this site.
	 */
	private function settle_any( \wpdb $wpdb ): void {
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE background IS NOT NULL LIMIT 1', $this->schema->table( 'jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether any job holds a grant, through its index.
		if ( null === $held ) {
			update_option( \StageBridge\Contracts\BackgroundJobs::ANY_OPTION, '0', true );
		}
	}

	/**
	 * Drop the six Community tables and 2.0's leftover working tables, delete 2.0's options,
	 * its color scheme user meta and the recovery clean up schedule.
	 *
	 * Only called from uninstall.php when WordPress deletes the plugin. Table
	 * names come from the schema, never from input.
	 */
	public function uninstall(): void {
		global $wpdb;

		foreach ( $this->schema->table_names() as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		// Markers, nonces, creation and login records left by interrupted work. Never 1.x or other plugins' options.
		foreach ( self::DYNAMIC_OPTIONS as $prefix => $rest ) {
			if ( \StageBridge\Deploy\GrantGuard::PREFIX === $prefix ) {
				// Grants were options only before schema version 10: every row left under the prefix goes.
				self::remove_old_grants( $wpdb );
				continue;
			}
			$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Find 2.0's own dynamic option names.
			foreach ( $names as $name ) {
				$name = (string) $name;
				if ( 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . $rest . '$/D', $name ) ) {
					// The API removes cached values along with the row.
					delete_option( $name );
				}
			}
		}
		// Working tables of crashed copies and restores, matched by their whole name.
		foreach ( self::WORKING_TABLES as $name => $rest ) {
			$start  = $this->schema->prefix() . $name;
			$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $start ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Find 2.0's own working tables.
			foreach ( $tables as $table ) {
				if ( 1 === preg_match( '/^' . preg_quote( $start, '/' ) . $rest . '$/D', (string) $table ) ) {
					$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', (string) $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only 2.0's own working table.
				}
			}
		}
		// User meta is shared by every site of a network, so a multisite uninstall keeps it.
		if ( ! is_multisite() ) {
			delete_metadata( 'user', 0, ColorScheme::META, '', true );
		}
		wp_clear_scheduled_hook( Plugin::CLEANUP_HOOK );
		wp_clear_scheduled_hook( \StageBridge\Deploy\BackgroundCheck::HOOK );
		// Every run Home asked for, whichever staging site it names.
		wp_unschedule_hook( \StageBridge\Deploy\BackgroundCheck::NOW_HOOK );
	}

	/**
	 * Install only when the stored schema version differs from the code.
	 *
	 * Reads one autoloaded option, so it is cheap enough to run on every load.
	 *
	 * @return bool True when the install ran.
	 */
	public function maybe_install(): bool {
		if ( Schema::VERSION === (int) get_option( self::VERSION_OPTION, 0 ) ) {
			return false;
		}

		$this->install( $this->upgrading() );
		return true;
	}

	/**
	 * Whether an older schema version is installed: a real upgrade, not a
	 * fresh install and not a reactivation at the current version.
	 */
	public function upgrading(): bool {
		$version = get_option( self::VERSION_OPTION );
		return false !== $version && Schema::VERSION !== (int) $version;
	}
}
