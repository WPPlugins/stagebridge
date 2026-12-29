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
	 * Start of every table prefix StageBridge chooses by itself for a new staging site.
	 * Staging sites made before 2.0.1 may carry "stg_", "stg2_" and so on, and keep them.
	 */
	public const PREFIX_START = 'sbs';

	/**
	 * How many random prefixes are tried before the general fallback decides.
	 */
	private const PREFIX_TRIES = 8;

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
	 * The first thing found using a prefix that was passed over, for the note.
	 *
	 * @var array{prefix: string, kind: string, name: string}|array{}
	 */
	private $found = array();

	/**
	 * Gives the four random characters of a prefix, replaced by tests only.
	 *
	 * @var (callable(): string)|null
	 */
	private $characters;

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment           $live       Live site.
	 * @param \wpdb                     $wpdb       Live database.
	 * @param (callable(): string)|null $characters Gives four characters from a to z and 0 to 9, for tests.
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, ?callable $characters = null ) {
		$this->live       = $live;
		$this->wpdb       = $wpdb;
		$this->characters = $characters;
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
				return new DatabaseChoice( Topology::DATABASE_SEPARATE, DatabaseChoice::EXISTING, $name, $prefix, $this->skipped, $this->found );
			} finally {
				$db->close();
			}
		}

		if ( $this->can_create( $name ) ) {
			$prefix = $this->live->table_prefix();
			if ( self::held( $busy, $name, $prefix ) ) {
				// An unfinished staging job still holds the prefix there, though its database is gone.
				$prefix = $this->distinctive_prefix( $this->wpdb, $busy, $this->live->db_host(), $name, false );
			}
			return new DatabaseChoice( Topology::DATABASE_SEPARATE, DatabaseChoice::CREATE, $name, $prefix );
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
		$this->found   = array();
		$live_prefix   = $this->live->table_prefix();
		if ( self::free( $db, $busy, $host, $name, $live_prefix ) ) {
			return $live_prefix;
		}
		return $this->distinctive_prefix( $db, $busy, $host, $name, false );
	}

	/**
	 * A distinctive random prefix, "sbs" plus four random lowercase letters or digits and an underscore.
	 *
	 * Tries a few random prefixes against the same checks as every other choice:
	 * no table in the target database starts with it, no other staging site or
	 * unfinished job there has an overlapping one, live names do not use it and,
	 * in the live database, it never overlaps the live prefix. When every try
	 * clashes the general random prefix is returned and the preflight decides.
	 *
	 * @param \wpdb    $db      Database the staging tables go into.
	 * @param string[] $busy    Folders and table keys of other staging sites.
	 * @param string   $host    Database host as staging sites store it.
	 * @param string   $name    Database name.
	 * @param bool     $in_live Whether that is the live database.
	 */
	private function distinctive_prefix( \wpdb $db, array $busy, string $host, string $name, bool $in_live ): string {
		$live_prefix = $this->live->table_prefix();
		for ( $try = 0; $try < self::PREFIX_TRIES; $try++ ) {
			$prefix = $this->new_prefix();
			// An empty live prefix is refused by the preflight. Never compare with it here.
			if ( $in_live && '' !== $live_prefix && ( 0 === stripos( $prefix, $live_prefix ) || 0 === stripos( $live_prefix, $prefix ) ) ) {
				continue;
			}
			$table = '';
			if ( ! self::free( $db, $busy, $host, $name, $prefix, $table ) ) {
				$this->note_found( $prefix, 'table', $table );
				continue;
			}
			$named = self::live_name_found( $this->wpdb, $live_prefix, $prefix );
			if ( array() !== $named ) {
				$this->skipped[] = $prefix;
				$this->note_found( $prefix, $named['kind'], $named['name'] );
				continue;
			}
			return $prefix;
		}
		return self::random_free( $db, $busy, $host, $name, $in_live ? $live_prefix : '' );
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
	 * The first thing found using a prefix that was passed over: a table, an option row or a user meta key.
	 *
	 * @return array{prefix: string, kind: string, name: string}|array{}
	 */
	public function found(): array {
		return $this->found;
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
		return array() !== self::live_name_found( $wpdb, $live_prefix, $prefix );
	}

	/**
	 * The first live row named with a staging prefix: the option row, else a user meta key.
	 *
	 * @param \wpdb  $wpdb        Live database.
	 * @param string $live_prefix Live table prefix.
	 * @param string $prefix      Staging table prefix.
	 * @return array{kind: string, name: string}|array{} Kind is "option" or "usermeta". Empty when nothing is named with the prefix.
	 */
	public static function live_name_found( \wpdb $wpdb, string $live_prefix, string $prefix ): array {
		if ( $prefix === $live_prefix ) {
			return array();
		}
		$option = $prefix . 'user_roles';
		$count  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $live_prefix . 'options', $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
		if ( $count > 0 ) {
			return array(
				'kind' => 'option',
				'name' => $option,
			);
		}
		$key = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_key FROM %i WHERE meta_key LIKE %s LIMIT 1', $live_prefix . 'usermeta', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Read every time, once per candidate prefix.
		if ( null === $key ) {
			return array();
		}
		return array(
			'kind' => 'usermeta',
			'name' => (string) $key,
		);
	}

	/**
	 * A free table prefix in the live database that cannot be confused with the live prefix.
	 *
	 * @param string[] $busy Folders and table keys of other staging sites.
	 */
	public function shared_prefix( array $busy ): string {
		$this->skipped = array();
		$this->found   = array();
		return $this->distinctive_prefix( $this->wpdb, $busy, $this->live->db_host(), $this->live->db_name(), true );
	}

	/**
	 * Table prefixes of other staging sites and unfinished staging jobs in a database that overlap a prefix.
	 *
	 * Two prefixes overlap when one starts with the other, so a table of one could be taken for a table
	 * of the other. The prefix itself is left out. Letters are compared without case, since some
	 * servers store table names in lower case.
	 *
	 * @param string[] $busy   Folders and table keys of staging sites and unfinished staging jobs.
	 * @param string   $host   Database host as staging sites store it, or empty for a database of that name on
	 *                         any host, as one server can be written in more than one way.
	 * @param string   $name   Database name.
	 * @param string   $prefix Table prefix.
	 * @return list<string>
	 */
	public static function overlapping_prefixes( array $busy, string $host, string $name, string $prefix ): array {
		$own   = strtolower( $prefix );
		$found = array();
		foreach ( self::prefixes( $busy, $host, $name ) as $other ) {
			$lower = strtolower( $other );
			if ( '' === $own || $lower === $own ) {
				continue;
			}
			if ( 0 === strpos( $lower, $own ) || 0 === strpos( $own, $lower ) ) {
				$found[] = $other;
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Table prefixes of staging sites and unfinished staging jobs in a database.
	 *
	 * @param string[] $busy Folders and table keys of staging sites and unfinished staging jobs.
	 * @param string   $host Database host as staging sites store it, or empty for any host.
	 * @param string   $name Database name.
	 * @return list<string>
	 */
	private static function prefixes( array $busy, string $host, string $name ): array {
		$found = array();
		foreach ( $busy as $entry ) {
			$entry = (string) $entry;
			$slash = strrpos( $entry, '/' );
			// A folder starts with a slash, a table key with its host. A socket in the host has slashes too.
			if ( false === $slash || 0 === strpos( $entry, '/' ) || strlen( $entry ) === $slash + 1 ) {
				continue;
			}
			$database = substr( $entry, 0, $slash );
			$end      = '/' . strtolower( $name );
			if ( '' === $host ? substr( $database, -strlen( $end ) ) === $end : strtolower( $host ) . $end === $database ) {
				$found[] = substr( $entry, $slash + 1 );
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
		return new DatabaseChoice( Topology::DATABASE_PREFIX, $reason, $db_name, $prefix, $this->skipped, $this->found );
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
	 * @param string   $table  Receives the first table found with the prefix, empty when a staging site holds it.
	 */
	private static function free( \wpdb $db, array $busy, string $host, string $name, string $prefix, string &$table = '' ): bool {
		if ( self::held( $busy, $name, $prefix ) ) {
			return false;
		}
		$tables = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read every time.
		if ( array() === $tables ) {
			return true;
		}
		$table = (string) reset( $tables );
		return false;
	}

	/**
	 * Whether a staging site or unfinished staging job has a prefix in a database of that name, or one that
	 * overlaps it. The host is left out, as one server can be written in more than one way: at worst another
	 * free prefix is chosen.
	 *
	 * @param string[] $busy   Folders and table keys of staging sites and unfinished staging jobs.
	 * @param string   $name   Database name.
	 * @param string   $prefix Table prefix.
	 */
	private static function held( array $busy, string $name, string $prefix ): bool {
		return in_array( strtolower( $prefix ), array_map( 'strtolower', self::prefixes( $busy, '', $name ) ), true ) || array() !== self::overlapping_prefixes( $busy, '', $name, $prefix );
	}

	/**
	 * Remember the first thing found, so the note can name it. A prefix taken only by a staging site has no name.
	 *
	 * @param string $prefix Prefix passed over.
	 * @param string $kind   "table", "option" or "usermeta".
	 * @param string $name   Table name, option name or user meta key. Empty when nothing is named.
	 */
	private function note_found( string $prefix, string $kind, string $name ): void {
		if ( array() === $this->found && '' !== $name ) {
			$this->found = array(
				'prefix' => $prefix,
				'kind'   => $kind,
				'name'   => $name,
			);
		}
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
			$overlaps_live = '' !== $live_prefix && ( 0 === stripos( $prefix, $live_prefix ) || 0 === stripos( $live_prefix, $prefix ) );
			if ( ! $overlaps_live && self::free( $db, $busy, $host, $name, $prefix ) ) {
				break;
			}
			$prefix = self::random_prefix();
		}
		return $prefix;
	}

	/**
	 * One new distinctive prefix: "sbs", four random characters from a to z and 0 to 9, and an underscore.
	 */
	private function new_prefix(): string {
		if ( null !== $this->characters ) {
			return self::PREFIX_START . ( $this->characters )() . '_';
		}
		$chars  = 'abcdefghijklmnopqrstuvwxyz0123456789';
		$prefix = self::PREFIX_START;
		for ( $i = 0; $i < 4; $i++ ) {
			$prefix .= $chars[ random_int( 0, 35 ) ];
		}
		return $prefix . '_';
	}

	/**
	 * A longer random table prefix for the rare case where every try clashed.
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
