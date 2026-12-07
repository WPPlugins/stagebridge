<?php
/**
 * Disconnects the listed plugins from their outside services on a staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingTarget;
use StageBridge\WordPress\ServiceConnections;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes the connection options and user meta of ServiceConnections from the
 * staging database, so a staging copy cannot act as the live site towards
 * Google, WildApricot or any other listed service.
 *
 * Only the exact names of the registry of mode "clear" are deleted (ServiceConnections::clear_options()). MySQL
 * matches names without regard to case, so rows are looked up that way but only a row whose stored spelling equals
 * a listed name exactly is deleted, and it is deleted with BINARY: HubSpot's leadin_portalId is deleted, a row
 * spelled LEADIN_PORTALID is not. Names of mode "keep" are
 * never read or written here: the row stays on staging with the plugin's ordinary settings, and a pull or push
 * still never copies it. Only in the options and
 * user meta tables of the staging site, and only after both tables are shown
 * to carry the staging prefix and not live's. The plugins are never
 * deactivated or changed in any other way. Running it again finds nothing and
 * writes nothing. What was cleared is kept, as names only, in the staging
 * safety profile under "service_connections", so the staging site can say so. Only plugins whose folder is on
 * staging, or that are active there, are recorded, so the notice never names a plugin staging does not have
 * (the Jetpack names are shared by Jetpack and WooPayments).
 *
 * Live is never read or written here: the connection is first shown not to lead to live's database.
 *
 * A persistent object cache on staging (Redis, Memcached) can keep cached copies of the deleted options
 * until it is flushed or they expire. They are cached by the staging site's own requests, under keys this
 * request cannot know, and live's cache must never be touched, so StageBridge does not flush anything: the
 * plugin reads the cached value until the staging site's cache is flushed (the host's cache panel, or
 * "wp cache flush" run in the staging folder).
 */
final class StagingDisconnector {

	/**
	 * Key in the staging safety profile.
	 */
	public const RECORD = 'service_connections';

	/**
	 * Why the work was refused or its record could not be kept, empty when nothing needs saying.
	 *
	 * @var string
	 */
	private $warning = '';

	/**
	 * Staging site.
	 *
	 * @var StagingTarget
	 */
	private $target;

	/**
	 * Staging connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Live database, compared with the staging connection before anything is written.
	 *
	 * @var \wpdb
	 */
	private $live_db;

	/**
	 * Live table prefix.
	 *
	 * @var string
	 */
	private $live_prefix;

	/**
	 * Constructor.
	 *
	 * @param StagingTarget $target      Staging site.
	 * @param \wpdb         $db          Connection to the staging database.
	 * @param \wpdb         $live_db     Live database connection.
	 * @param string        $live_prefix Live table prefix.
	 */
	public function __construct( StagingTarget $target, \wpdb $db, \wpdb $live_db, string $live_prefix ) {
		$this->target      = $target;
		$this->db          = $db;
		$this->live_db     = $live_db;
		$this->live_prefix = $live_prefix;
	}

	/**
	 * What went wrong without anything being lost, empty when nothing did (see run()).
	 */
	public function warning(): string {
		return $this->warning;
	}

	/**
	 * Clear the connections and update the record.
	 *
	 * Two things are warnings, not failures, so a refresh is not retried on every page when they last:
	 * a refusal before anything was written (the connection may lead to live's database, a table is not
	 * staging's own), and a safety profile that cannot be read while there were rows to delete. In the
	 * second case the rows are still deleted and only the record is skipped. Only a read or a delete
	 * that failed throws.
	 *
	 * @return bool Whether anything changed.
	 * @throws StagingFailure When a read or write failed.
	 */
	public function run(): bool {
		$this->warning = '';
		try {
			SchemaGuard::check_connection( $this->target, $this->db, $this->live_db );
			$options  = $this->owned( 'options' );
			$usermeta = $this->owned( 'usermeta' );
		} catch ( StagingFailure $e ) {
			$this->warning = $e->getMessage();
			return false;
		}

		$found_options = $this->present( $options, 'option_name', ServiceConnections::clear_options() );
		$found_meta    = $this->present( $usermeta, 'meta_key', ServiceConnections::user_meta_names( array( $this->target->prefix(), $this->live_prefix ) ) );

		$changed    = false;
		$unreadable = false;
		try {
			$profile = $this->profile( $options );
		} catch ( StagingFailure $e ) {
			$profile    = array();
			$unreadable = true;
		}
		if ( array() !== $profile ) {
			$record = $this->merged_record( $profile[ self::RECORD ] ?? array(), $found_options, $found_meta );
			if ( array() !== $record && (array) ( $profile[ self::RECORD ] ?? array() ) !== $record ) {
				$profile[ self::RECORD ] = $record;
				$this->write_profile( $options, $profile );
				$changed = true;
			}
		}

		$changed = $this->delete( $options, 'option_name', $found_options ) || $changed;
		$changed = $this->delete( $usermeta, 'meta_key', $found_meta ) || $changed;

		if ( $unreadable && $changed ) {
			$this->warning = __( 'The plugins were disconnected on the staging site, but the note about it could not be saved because the staging safety settings could not be read.', 'stagebridge' );
		}
		return $changed;
	}

	/**
	 * A staging table, checked to be staging's own.
	 *
	 * @param string $suffix Table name without prefix.
	 * @throws StagingFailure When it is not.
	 */
	private function owned( string $suffix ): string {
		$table = $this->target->prefix() . $suffix;
		if ( ! $this->target->owns_table( $table, $this->live_prefix ) ) {
			throw new StagingFailure( __( 'StageBridge refused to write a table without the staging prefix.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		return $table;
	}

	/**
	 * The names of a list that exist in a column with exactly the listed spelling.
	 *
	 * @param string   $table  Staging table.
	 * @param string   $column Column, option_name or meta_key.
	 * @param string[] $names  Exact names.
	 * @return string[]
	 * @throws StagingFailure When the read fails.
	 */
	private function present( string $table, string $column, array $names ): array {
		if ( array() === $names ) {
			return array();
		}
		$marks = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$db    = $this->db;
		$rows  = $db->get_col( $db->prepare( 'SELECT DISTINCT %i FROM %i WHERE %i IN (' . $marks . ')', array_merge( array( $column, $table, $column ), $names ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared -- One placeholder per exact name, staging tables checked above.
		if ( '' !== $db->last_error ) {
			throw new StagingFailure( __( 'A setting on the staging site could not be read, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		// Looked up without regard to case, kept only where the stored spelling is a listed name exactly.
		return array_values( array_intersect( array_map( 'strval', $rows ), $names ) );
	}

	/**
	 * Delete rows by exact name, compared as bytes, so a row differing only in case is left alone.
	 *
	 * @param string   $table  Staging table.
	 * @param string   $column Column, option_name or meta_key.
	 * @param string[] $names  Names found by present().
	 * @return bool Whether rows were deleted.
	 * @throws StagingFailure When the delete fails.
	 */
	private function delete( string $table, string $column, array $names ): bool {
		if ( array() === $names ) {
			return false;
		}
		$marks = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$db    = $this->db;
		$done  = $db->query( $db->prepare( 'DELETE FROM %i WHERE BINARY %i IN (' . $marks . ')', array_merge( array( $table, $column ), $names ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.NotPrepared -- One placeholder per exact name, staging tables checked above.
		if ( false === $done ) {
			throw new StagingFailure( __( 'StageBridge could not disconnect a plugin on the staging site.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		return $done > 0;
	}

	/**
	 * The record with what was cleared now added to what it held.
	 *
	 * @param mixed    $known         Record in the profile.
	 * @param string[] $found_options Option names cleared now.
	 * @param string[] $found_meta    Meta keys cleared now, with prefix.
	 * @return array<string, array{options: string[], user_meta: string[]}> Empty when nothing was ever cleared.
	 */
	private function merged_record( $known, array $found_options, array $found_meta ): array {
		$known    = is_array( $known ) ? $known : array();
		$prefixes = array( $this->target->prefix(), $this->live_prefix );
		$lower    = array_map( 'strtolower', $found_options );
		$meta     = array();
		foreach ( $found_meta as $key ) {
			$base = ServiceConnections::base_user_meta( strtolower( $key ), array_map( 'strtolower', $prefixes ) );
			if ( null !== $base ) {
				$meta[] = strtolower( $base );
			}
		}

		$record = array();
		$active = $this->active_plugins();
		foreach ( ServiceConnections::slugs() as $slug ) {
			$entry = ServiceConnections::entry( $slug );
			if ( ! $this->is_on_staging( $entry['folder'], $active ) ) {
				continue;
			}
			$old   = isset( $known[ $slug ] ) && is_array( $known[ $slug ] ) ? $known[ $slug ] : array();
			$opts  = array();
			$users = array();
			foreach ( $entry['options'] as $name ) {
				if ( in_array( strtolower( $name ), $lower, true ) || in_array( $name, (array) ( $old['options'] ?? array() ), true ) ) {
					$opts[] = $name;
				}
			}
			foreach ( array_merge( $entry['user_meta'], $entry['user_meta_exact'] ) as $name ) {
				if ( in_array( strtolower( $name ), $meta, true ) || in_array( $name, (array) ( $old['user_meta'] ?? array() ), true ) ) {
					$users[] = $name;
				}
			}
			if ( array() !== $opts || array() !== $users ) {
				$record[ $slug ] = array(
					'options'   => $opts,
					'user_meta' => $users,
				);
			}
		}
		return $record;
	}

	/**
	 * Basenames of the plugins active on staging.
	 *
	 * @return string[]
	 */
	private function active_plugins(): array {
		$db   = $this->db;
		$raw  = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->target->prefix() . 'options', 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
		$list = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Options hold serialized arrays, no objects are allowed.
		return is_array( $list ) ? array_map( 'strval', array_values( $list ) ) : array();
	}

	/**
	 * Whether a plugin folder is on the staging site or the plugin is active there.
	 *
	 * @param string   $folder Plugin folder from the registry.
	 * @param string[] $active Basenames active on staging.
	 */
	private function is_on_staging( string $folder, array $active ): bool {
		if ( is_dir( $this->target->root() . '/wp-content/plugins/' . $folder ) ) {
			return true;
		}
		foreach ( $active as $basename ) {
			if ( 0 === strpos( $basename, $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The staging safety profile, empty when there is none.
	 *
	 * @param string $table Staging options table.
	 * @return array<string, mixed>
	 * @throws StagingFailure When it exists but cannot be read.
	 */
	private function profile( string $table ): array {
		$db  = $this->db;
		$raw = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, SafetyProfile::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Options hold serialized arrays, no objects are allowed.
		if ( ! is_array( $value ) ) {
			throw new StagingFailure( __( 'A setting on the staging site could not be read, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		return $value;
	}

	/**
	 * Store the staging safety profile.
	 *
	 * @param string               $table   Staging options table.
	 * @param array<string, mixed> $profile Profile.
	 * @throws StagingFailure When the write fails.
	 */
	private function write_profile( string $table, array $profile ): void {
		$db   = $this->db;
		$done = $db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			$db->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s',
				$table,
				serialize( $profile ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stored the way update_option() stores arrays.
				SafetyProfile::OPTION
			)
		);
		if ( false === $done ) {
			throw new StagingFailure( __( 'StageBridge could not disconnect a plugin on the staging site.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}
}
