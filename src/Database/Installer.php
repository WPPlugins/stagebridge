<?php
/**
 * Installs and upgrades the Community tables.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

use StageBridge\Admin\ColorScheme;
use StageBridge\Plugin;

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

		foreach ( StoredNames::OPTIONS as $option ) {
			delete_option( $option );
		}
		// Markers, nonces, creation and login records left by interrupted work. Never 1.x or other plugins' options.
		foreach ( StoredNames::DYNAMIC_OPTIONS as $prefix => $rest ) {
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
		foreach ( StoredNames::WORKING_TABLES as $name => $rest ) {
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
