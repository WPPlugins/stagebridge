<?php
/**
 * Finds a database a staging site can use without asking for credentials.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

use StageBridge\Staging\LiveEnvironment;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingTarget;
use StageBridge\Staging\Topology;

defined( 'ABSPATH' ) || exit;

/**
 * Separate database preferred, table prefix fallback, decided with the live
 * site's own DB_HOST, DB_USER and DB_PASSWORD only.
 *
 * 1. A database named after the live one with a "_staging" suffix exists,
 *    the live credentials reach it, it is not the live database, and it is
 *    empty or holds only tables of StageBridge staging sites: use it.
 * 2. Otherwise, when the live user may run CREATE DATABASE for that name:
 *    use it, created only when staging is actually created.
 * 3. Otherwise: the live database with a free table prefix.
 *
 * Detection only reads. The live password never leaves the server: nothing
 * here returns it, and the choice it returns holds no credentials.
 */
final class DatabaseDetector {

	/**
	 * Suffix of the separate database name.
	 */
	public const SUFFIX = '_staging';

	/**
	 * Table prefixes tried, in order, for staging in the live database.
	 */
	private const SHARED_PREFIXES = array( 'stg_', 'stg2_', 'stg3_', 'stg4_', 'stg5_', 'stg6_', 'stg7_', 'stg8_', 'stg9_' );

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Prefixes the last prefix choice passed over because live names already use them.
	 *
	 * @var list<string>
	 */
	private $skipped = array();

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live Live site.
	 * @param \wpdb           $wpdb Live database.
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb ) {
		$this->live = $live;
		$this->wpdb = $wpdb;
	}

	/**
	 * Name of the separate staging database: the live name plus "_staging".
	 */
	public function staging_name(): string {
		/**
		 * Filters the name StageBridge looks for, and may create, as the separate staging database.
		 *
		 * @param string $name      Database name, the live name plus "_staging" by default.
		 * @param string $live_name Live database name.
		 */
		return (string) apply_filters( 'stagebridge_staging_database_name', $this->live->db_name() . self::SUFFIX, $this->live->db_name() );
	}

	/**
	 * Decide which database a staging site uses.
	 *
	 * @param string[] $busy Folders and table keys of other staging sites and unfinished provisions.
	 */
	public function detect( array $busy ): DatabaseChoice {
		$name = $this->staging_name();
		if ( ! self::usable_name( $name ) || strtolower( $name ) === strtolower( $this->live->db_name() ) ) {
			return $this->shared( DatabaseChoice::NO_ACCESS, '', $busy );
		}

		$db = StagingDb::connect( $this->live->db_host(), $name, $this->live->db_user(), $this->live->db_password() );
		if ( null !== $db ) {
			try {
				$staging_identity = StagingDb::identity_of( $db );
				$live_identity    = StagingDb::identity_of( $this->wpdb );
				if ( '' === $staging_identity || '' === $live_identity || $staging_identity === $live_identity ) {
					return $this->shared( DatabaseChoice::NO_ACCESS, '', $busy );
				}
				if ( array() !== self::foreign_tables( $db, $busy, $this->live->db_host(), $name ) ) {
					return $this->shared( DatabaseChoice::NOT_EMPTY, $name, $busy );
				}
				$prefix = $this->separate_prefix( $db, $busy, $this->live->db_host(), $name );
				return new DatabaseChoice( Topology::DATABASE_SEPARATE, DatabaseChoice::EXISTING, $name, $prefix, $this->skipped );
			} finally {
				$db->close();
			}
		}

		if ( $this->can_create( $name ) ) {
			return new DatabaseChoice( Topology::DATABASE_SEPARATE, DatabaseChoice::CREATE, $name, $this->live->table_prefix() );
		}
		return $this->shared( DatabaseChoice::NO_ACCESS, '', $busy );
	}

	/**
	 * A free table prefix in a separate database: the live prefix when it is free.
	 *
	 * @param \wpdb    $db   Connection to the separate database.
	 * @param string[] $busy Folders and table keys of other staging sites.
	 * @param string   $host Database host as the staging site stores it.
	 * @param string   $name Database name.
	 */
	public function separate_prefix( \wpdb $db, array $busy, string $host, string $name ): string {
		$this->skipped = array();
		$live_prefix   = $this->live->table_prefix();
		foreach ( array_merge( array( $live_prefix ), self::SHARED_PREFIXES ) as $prefix ) {
			if ( ! self::free( $db, $busy, $host, $name, $prefix ) ) {
				continue;
			}
			if ( $prefix !== $live_prefix && self::live_names_use( $this->wpdb, $live_prefix, $prefix ) ) {
				$this->skipped[] = $prefix;
				continue;
			}
			return $prefix;
		}
		return self::random_free( $db, $busy, $host, $name );
	}

	/**
	 * Prefixes the last prefix choice passed over because live names already use them.
	 *
	 * @return list<string>
	 */
	public function skipped_prefixes(): array {
		return $this->skipped;
	}

	/**
	 * Whether live rows are already named with a staging prefix.
	 *
	 * Copying renames the live "<live prefix>user_roles" option and user meta
	 * keys starting with the live prefix to the staging prefix. A live option
	 * named "<prefix>user_roles", or user meta keys starting with the prefix,
	 * left for example by an earlier staging tool, would collide with those
	 * renamed rows or give staging users other roles.
	 *
	 * @param \wpdb  $wpdb        Live database.
	 * @param string $live_prefix Live table prefix.
	 * @param string $prefix      Staging table prefix.
	 */
	public static function live_names_use( \wpdb $wpdb, string $live_prefix, string $prefix ): bool {
		if ( $prefix === $live_prefix ) {
			return false;
		}
		$options = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $live_prefix . 'options', $prefix . 'user_roles' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
		if ( $options > 0 ) {
			return true;
		}
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT umeta_id FROM %i WHERE meta_key LIKE %s LIMIT 1', $live_prefix . 'usermeta', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Read every time, once per candidate prefix.
	}

	/**
	 * A free table prefix in the live database that cannot be confused with the live prefix.
	 *
	 * @param string[] $busy Folders and table keys of other staging sites.
	 */
	public function shared_prefix( array $busy ): string {
		$this->skipped = array();
		$live_prefix   = $this->live->table_prefix();
		foreach ( self::SHARED_PREFIXES as $prefix ) {
			// An empty live prefix is refused by the preflight. Never compare with it here.
			if ( '' !== $live_prefix && ( 0 === strpos( $prefix, $live_prefix ) || 0 === strpos( $live_prefix, $prefix ) ) ) {
				continue;
			}
			if ( ! self::free( $this->wpdb, $busy, $this->live->db_host(), $this->live->db_name(), $prefix ) ) {
				continue;
			}
			if ( self::live_names_use( $this->wpdb, $live_prefix, $prefix ) ) {
				$this->skipped[] = $prefix;
				continue;
			}
			return $prefix;
		}
		return self::random_free( $this->wpdb, $busy, $this->live->db_host(), $this->live->db_name(), $live_prefix );
	}

	/**
	 * Table prefixes of other staging sites and unfinished staging jobs in a database that overlap a prefix.
	 *
	 * Two prefixes overlap when one starts with the other, so a table of one could be taken for a table
	 * of the other. The prefix itself is left out. Letters are compared without case, since some
	 * servers store table names in lower case.
	 *
	 * @param string[] $busy   Folders and table keys of staging sites and unfinished staging jobs.
	 * @param string   $host   Database host as staging sites store it.
	 * @param string   $name   Database name.
	 * @param string   $prefix Table prefix.
	 * @return list<string>
	 */
	public static function overlapping_prefixes( array $busy, string $host, string $name, string $prefix ): array {
		$key   = strtolower( $host . '/' . $name . '/' );
		$own   = strtolower( $prefix );
		$found = array();
		foreach ( $busy as $entry ) {
			$entry = (string) $entry;
			if ( 0 !== strpos( $entry, $key ) ) {
				continue;
			}
			$other = substr( $entry, strlen( $key ) );
			$lower = strtolower( $other );
			if ( '' === $other || '' === $own || $lower === $own || false !== strpos( $other, '/' ) ) {
				continue;
			}
			if ( 0 === strpos( $lower, $own ) || 0 === strpos( $own, $lower ) ) {
				$found[] = $other;
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Tables in a separate database that no StageBridge staging site owns.
	 *
	 * A table is StageBridge's own when it carries the table prefix of a
	 * staging site or unfinished provision recorded for that database.
	 *
	 * @param \wpdb    $db   Connection to the separate database.
	 * @param string[] $busy Folders and table keys of staging sites.
	 * @param string   $host Database host as the staging site stores it.
	 * @param string   $name Database name.
	 * @return list<string>
	 */
	public static function foreign_tables( \wpdb $db, array $busy, string $host, string $name ): array {
		$key   = strtolower( $host . '/' . $name . '/' );
		$owned = array();
		foreach ( $busy as $entry ) {
			if ( 0 === strpos( $entry, $key ) && strlen( $entry ) > strlen( $key ) ) {
				$owned[] = substr( $entry, strlen( $key ) );
			}
		}

		$foreign = array();
		foreach ( (array) $db->get_col( 'SHOW TABLES' ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lists the staging database, read every time.
			$table = (string) $table;
			foreach ( $owned as $prefix ) {
				if ( 0 === strpos( $table, $prefix ) ) {
					continue 2;
				}
			}
			$foreign[] = $table;
		}
		return $foreign;
	}

	/**
	 * Whether the live database user may create a database with this name.
	 *
	 * Reads the user's global and database level CREATE grants. Database
	 * grants match names the way MySQL does, as LIKE patterns where "_" and
	 * "%" are wildcards unless escaped. Nothing is created.
	 *
	 * @param string $name Database name.
	 */
	public function can_create( string $name ): bool {
		$db = $this->live_connection();
		if ( null === $db ) {
			return false;
		}
		try {
			$current = (string) $db->get_var( 'SELECT CURRENT_USER()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
			$at      = strrpos( $current, '@' );
			if ( false === $at ) {
				return false;
			}
			$grantee = "'" . substr( $current, 0, $at ) . "'@'" . substr( $current, $at + 1 ) . "'";

			$global = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = %s AND PRIVILEGE_TYPE = %s', $grantee, 'CREATE' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
			if ( $global > 0 ) {
				return true;
			}
			$schema = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = %s AND PRIVILEGE_TYPE = %s AND %s LIKE TABLE_SCHEMA', $grantee, 'CREATE', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
			return $schema > 0;
		} finally {
			$db->close();
		}
	}

	/**
	 * Create the separate database of a staging site, with the live credentials. Run only when staging is created.
	 *
	 * Uses IF NOT EXISTS, so a database that appeared since the preflight is
	 * kept and the job's preflight then checks it is empty or StageBridge's own.
	 *
	 * @param StagingTarget   $target Staging site whose database the preflight decided to create.
	 * @param LiveEnvironment $live   Live site.
	 * @throws StagingFailure When the name is unsafe or the host refuses.
	 */
	public static function create( StagingTarget $target, LiveEnvironment $live ): void {
		$name = $target->db_name();
		if ( ! self::usable_name( $name ) || strtolower( $name ) === strtolower( $live->db_name() ) || $target->shares_live_database() ) {
			throw new StagingFailure( __( 'StageBridge refused to create a staging database with this name.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}

		$db = StagingDb::connect( $target->db_host(), $live->db_name(), $target->db_user(), $target->db_password() );
		$ok = false;
		if ( null !== $db ) {
			try {
				$charset = 1 === preg_match( '/^[A-Za-z0-9_]{1,32}$/D', $live->db_charset() ) ? $live->db_charset() : 'utf8mb4';
				$ok      = false !== $db->query( $db->prepare( 'CREATE DATABASE IF NOT EXISTS %i CHARACTER SET %s', $name, $charset ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Creates the staging database.
			} finally {
				$db->close();
			}
		}
		if ( ! $ok ) {
			throw new StagingFailure( __( 'Your hosting refused to create the staging database. Open “Change where and how staging is made”, then “Choose the database yourself”, and pick “This database with its own tables”. Or create the database in your hosting panel and enter it there.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * The live database with a free table prefix.
	 *
	 * @param string   $reason  Reason constant.
	 * @param string   $db_name Separate database that was considered, for the note.
	 * @param string[] $busy    Folders and table keys of other staging sites.
	 */
	private function shared( string $reason, string $db_name, array $busy ): DatabaseChoice {
		$prefix = $this->shared_prefix( $busy );
		return new DatabaseChoice( Topology::DATABASE_PREFIX, $reason, $db_name, $prefix, $this->skipped );
	}

	/**
	 * A separate connection to the live database with the live credentials, for reading grants.
	 */
	private function live_connection(): ?StagingDb {
		return StagingDb::connect( $this->live->db_host(), $this->live->db_name(), $this->live->db_user(), $this->live->db_password() );
	}

	/**
	 * Whether no table and no staging site uses a prefix in a database, and no staging site uses a
	 * prefix that starts with it or that it starts with.
	 *
	 * @param \wpdb    $db     Connection to the database.
	 * @param string[] $busy   Folders and table keys of other staging sites.
	 * @param string   $host   Database host as staging sites store it.
	 * @param string   $name   Database name.
	 * @param string   $prefix Table prefix.
	 */
	private static function free( \wpdb $db, array $busy, string $host, string $name, string $prefix ): bool {
		if ( in_array( strtolower( $host . '/' . $name . '/' ) . $prefix, $busy, true ) ) {
			return false;
		}
		if ( array() !== self::overlapping_prefixes( $busy, $host, $name, $prefix ) ) {
			return false;
		}
		return array() === $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
	}

	/**
	 * A random prefix that is free in a database, tried a few times, else one more random prefix.
	 * Preflight then refuses a prefix that is still taken.
	 *
	 * @param \wpdb    $db          Connection to the database.
	 * @param string[] $busy        Folders and table keys of other staging sites.
	 * @param string   $host        Database host as staging sites store it.
	 * @param string   $name        Database name.
	 * @param string   $live_prefix Live table prefix when the database is live's, so the two never overlap.
	 */
	private static function random_free( \wpdb $db, array $busy, string $host, string $name, string $live_prefix = '' ): string {
		$prefix = self::random_prefix();
		for ( $try = 1; $try < 5; $try++ ) {
			$overlaps_live = '' !== $live_prefix && ( 0 === strpos( $prefix, $live_prefix ) || 0 === strpos( $live_prefix, $prefix ) );
			if ( ! $overlaps_live && self::free( $db, $busy, $host, $name, $prefix ) ) {
				break;
			}
			$prefix = self::random_prefix();
		}
		return $prefix;
	}

	/**
	 * A random table prefix for the rare case where every usual one is taken.
	 */
	private static function random_prefix(): string {
		return 'stg' . bin2hex( random_bytes( 3 ) ) . '_';
	}

	/**
	 * Whether a database name is plain enough to use: at most 64 characters, no control characters.
	 *
	 * @param string $name Database name.
	 */
	private static function usable_name( string $name ): bool {
		return '' !== $name && strlen( $name ) <= 64 && 1 !== preg_match( '/[\x00-\x1F\x7F`\/\\\\.]/', $name );
	}
}
