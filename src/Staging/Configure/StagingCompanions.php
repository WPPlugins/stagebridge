<?php
/**
 * Extension plugins on a same host staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Database\Answer;
use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Database\StagingDb;
use StageBridge\Staging\LiveEnvironment;
use StageBridge\Staging\Pair;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the extension plugins on staging in step with live.
 *
 * Normal sync leaves StageBridge and its extensions out, so this is a separate,
 * explicit same host copy of the plugins an extension lists through the
 * stagebridge_staging_companions filter on live. A companion is copied and
 * switched on staging only while it is active on live: its folder is mirrored,
 * its plugin file is added to the active plugins of staging and the staging
 * safety profile learns which live routes extensions may call. When it is
 * switched off or removed on live, it is switched off on staging and the
 * folder stays. No other plugin on staging is ever activated, deactivated or
 * removed, and nothing is read or written when the recorded state already
 * matches live.
 *
 * The hosts the safety profile lets staging POST to follow live's
 * stagebridge_staging_allowed_hosts filter the same way, so a staging site made
 * earlier picks up a host live allows now, such as a licence server, and loses
 * one live no longer allows.
 */
final class StagingCompanions {

	/**
	 * Option on live holding, per pair ID, the companions last brought to that staging site: plugin file => key,
	 * and the hosts last written to its safety profile under HOSTS.
	 */
	public const OPTION = 'stagebridge_staging_companions';

	/**
	 * Entry of a pair's state in OPTION holding the hosts last written to that staging site's
	 * safety profile. Not a plugin file, so the plugin steps never read it.
	 */
	private const HOSTS = '#allowed_hosts';

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live Live site.
	 */
	public function __construct( LiveEnvironment $live ) {
		$this->live = $live;
	}

	/**
	 * The valid companions that are active on live: plugin file => folder.
	 *
	 * An entry is array( 'plugin' => 'folder/file.php', 'folder' => 'folder' ).
	 * It counts when the folder name is safe and is not StageBridge's own, the
	 * plugin file lies in that folder, the plugin is active on live and its
	 * file exists in the live plugins folder.
	 *
	 * @param string $plugins_dir Plugins folder on live.
	 * @return array<string, string>
	 */
	public static function active( string $plugins_dir ): array {
		/**
		 * Filters the plugins live copies to its same host staging sites and switches on there while they are active on live.
		 *
		 * @param array<int, mixed> $companions Entries of array( "plugin" => file as listed in active_plugins, "folder" => its folder in the plugins folder ).
		 */
		$companions = (array) apply_filters( 'stagebridge_staging_companions', array() );
		if ( array() === $companions ) {
			return array();
		}
		$active = get_option( 'active_plugins' );
		$active = is_array( $active ) ? $active : array();
		$found  = array();
		foreach ( $companions as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['plugin'] ?? null ) || ! is_string( $entry['folder'] ?? null ) ) {
				continue;
			}
			$plugin = $entry['plugin'];
			$folder = $entry['folder'];
			if ( ! self::safe( $plugin, $folder ) || ! in_array( $plugin, $active, true ) || ! is_file( $plugins_dir . '/' . $plugin ) || is_link( $plugins_dir . '/' . $folder ) ) {
				continue;
			}
			$found[ $plugin ] = $folder;
		}
		return $found;
	}

	/**
	 * Whether a companion names a plain folder of the plugins folder, not StageBridge, and a plugin file inside it.
	 *
	 * @param string $plugin Plugin file.
	 * @param string $folder Folder.
	 */
	private static function safe( string $plugin, string $folder ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $folder )
			&& false === strpos( $folder, '..' )
			&& 'stagebridge' !== strtolower( $folder )
			&& 1 === preg_match( '#^' . preg_quote( $folder, '#' ) . '/[A-Za-z0-9][A-Za-z0-9._-]*\.php$#', $plugin )
			&& false === strpos( $plugin, '..' );
	}

	/**
	 * A key for the companions active on live, or an empty string when there are none.
	 *
	 * Reads one autoloaded option and the status of one file per companion.
	 *
	 * @param string $plugins_dir Plugins folder on live.
	 */
	public static function live_key( string $plugins_dir ): string {
		return implode( ',', array_values( self::keys( $plugins_dir ) ) );
	}

	/**
	 * Key per active companion: plugin file => file key.
	 *
	 * @param string $plugins_dir Plugins folder on live.
	 * @return array<string, string>
	 */
	private static function keys( string $plugins_dir ): array {
		$keys = array();
		foreach ( array_keys( self::active( $plugins_dir ) ) as $plugin ) {
			$file            = $plugins_dir . '/' . $plugin;
			$keys[ $plugin ] = $plugin . '|' . (string) @filemtime( $file ) . '|' . (string) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The file was just found, a failure only changes the key.
		}
		return $keys;
	}

	/**
	 * Bring the companions on one staging site in line with live.
	 *
	 * @param Pair          $pair   Live pair.
	 * @param StagingTarget $target Staging site.
	 * @param StagingWriter $writer Contained writer for the staging folder.
	 * @param Filesystem    $fs     Filesystem for the staging folder.
	 * @return bool Whether anything was done.
	 * @throws UnsafePath When a companion folder on staging, or a file in it, is a symlink.
	 * @throws StagingFailure When staging's options table is not staging's own or a write fails.
	 * @throws \StageBridge\Recovery\DatabaseFailure When the database did not answer.
	 */
	public function sync( Pair $pair, StagingTarget $target, StagingWriter $writer, Filesystem $fs ): bool {
		$dir    = $this->live->plugins_dir();
		$active = self::active( $dir );
		$keys   = self::keys( $dir );
		$hosts  = SafetyProfile::allowed_hosts();
		$wanted = $keys;
		if ( array() !== $hosts ) {
			$wanted[ self::HOSTS ] = $hosts;
		}
		$state = Answer::option( self::OPTION );
		$state = is_array( $state ) ? $state : array();
		$known = isset( $state[ $pair->id ] ) && is_array( $state[ $pair->id ] ) ? $state[ $pair->id ] : array();
		if ( $known === $wanted ) {
			return false;
		}

		foreach ( $keys as $plugin => $key ) {
			if ( ( $known[ $plugin ] ?? '' ) !== $key ) {
				PluginFolderCopy::mirror( $dir . '/' . $active[ $plugin ], $target->root() . '/wp-content/plugins/' . $active[ $plugin ], $writer, $fs );
			}
		}
		$off = array();
		foreach ( array_keys( $known ) as $plugin ) {
			if ( ! isset( $keys[ $plugin ] ) && 1 === preg_match( '#^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*\.php$#', (string) $plugin ) && false === strpos( (string) $plugin, '..' ) ) {
				$off[] = (string) $plugin;
			}
		}
		$this->write_options( $target, array_keys( $keys ), $off, array() !== $keys ? SafetyProfile::allowed_live_routes() : array(), $hosts );

		if ( array() === $wanted ) {
			unset( $state[ $pair->id ] );
		} else {
			$state[ $pair->id ] = $wanted;
		}
		update_option( self::OPTION, $state, false );
		return true;
	}

	/**
	 * Switch companions on and off in staging's active plugins and set the live routes and hosts in its safety profile.
	 *
	 * Only the listed plugin entries of active_plugins and the allowed_live_routes
	 * and allowed_hosts entries of the profile are changed, and only when they differ.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param string[]      $on     Plugin files to switch on.
	 * @param string[]      $off    Plugin files to switch off.
	 * @param string[]      $routes Live routes staging may POST to.
	 * @param string[]      $hosts  Hosts staging may POST to, as live's stagebridge_staging_allowed_hosts filter lists them now.
	 * @throws StagingFailure When the options table is not staging's own or a write fails.
	 */
	private function write_options( StagingTarget $target, array $on, array $off, array $routes, array $hosts ): void {
		$db    = $target->connect();
		$table = $target->prefix() . 'options';
		try {
			if ( ! $target->owns_table( $table, $this->live->table_prefix() ) ) {
				throw new StagingFailure( __( 'StageBridge refused to write a table without the staging prefix.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}

			$plugins = self::read_array( $db, $table, 'active_plugins' );
			$wanted  = array_values( array_diff( array_unique( array_merge( $plugins, $on ) ), $off ) );
			if ( $wanted !== $plugins ) {
				if ( array() !== array_diff( $on, $plugins ) ) {
					sort( $wanted );
				}
				self::write_array( $db, $table, 'active_plugins', $wanted, 'yes' );
			}

			$profile = self::read_array( $db, $table, SafetyProfile::OPTION );
			if ( array() !== $profile && ( (array) ( $profile['allowed_live_routes'] ?? array() ) !== $routes || (array) ( $profile['allowed_hosts'] ?? array() ) !== $hosts ) ) {
				$profile['allowed_live_routes'] = $routes;
				$profile['allowed_hosts']       = $hosts;
				self::write_array( $db, $table, SafetyProfile::OPTION, $profile, 'yes' );
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * Set one entry of staging's safety profile and leave the others.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param string        $name   Entry.
	 * @param bool          $value  Value.
	 * @throws StagingFailure When the options table is not staging's own, the profile is missing or the write fails.
	 */
	public function set_profile_flag( StagingTarget $target, string $name, bool $value ): void {
		$db    = $target->connect();
		$table = $target->prefix() . 'options';
		try {
			if ( ! $target->owns_table( $table, $this->live->table_prefix() ) ) {
				throw new StagingFailure( __( 'StageBridge refused to write a table without the staging prefix.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
			$profile = self::read_array( $db, $table, SafetyProfile::OPTION );
			if ( array() === $profile ) {
				throw new StagingFailure( __( 'A setting on the staging site could not be read, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
			if ( ( $profile[ $name ] ?? false ) !== $value ) {
				$profile[ $name ] = $value;
				self::write_array( $db, $table, SafetyProfile::OPTION, $profile, 'yes' );
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * An array option of staging, empty when missing or not an array.
	 *
	 * @param StagingDb $db     Staging connection.
	 * @param string    $table  Options table.
	 * @param string    $option Option name.
	 * @return array<mixed>
	 * @throws StagingFailure When the option exists but is not an array.
	 */
	private static function read_array( StagingDb $db, string $table, string $option ): array {
		$raw = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Options hold serialized arrays, no objects are allowed.
		if ( ! is_array( $value ) ) {
			// Never replace a value that cannot be read: staging's own settings could be lost.
			throw new StagingFailure( __( 'A setting on the staging site could not be read, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		return $value;
	}

	/**
	 * Store an array option of staging.
	 *
	 * @param StagingDb    $db       Staging connection.
	 * @param string       $table    Options table.
	 * @param string       $option   Option name.
	 * @param array<mixed> $value    Value.
	 * @param string       $autoload Autoload flag for a new row.
	 * @throws StagingFailure When the write fails.
	 */
	private static function write_array( StagingDb $db, string $table, string $option, array $value, string $autoload ): void {
		$saved = $db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			$db->prepare(
				'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
				$table,
				$option,
				serialize( $value ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stored the way update_option() stores arrays.
				$autoload
			)
		);
		if ( false === $saved ) {
			throw new StagingFailure( __( 'StageBridge could not switch a plugin on or off on the staging site.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}
}
