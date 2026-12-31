<?php
/**
 * The tables of the local site.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery;

use StageBridge\Database\CheckRules;
use StageBridge\Database\ColumnKinds;
use StageBridge\Database\LeftOutTables;
use StageBridge\Database\SiteTables;
use StageBridge\Deploy\BackgroundJobs;
use StageBridge\Files\SwitchRecovery;
use StageBridge\Staging\Configure\SafetyProfile;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Staging\Database\DbError;
use StageBridge\Staging\StagingLogin;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\WordPress\AdapterRuntimeController;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Restore points read and replace whole tables, never cached.

/**
 * Reads and replaces the local site's own tables for restore points.
 *
 * A table belongs to the site when its name starts with the site prefix,
 * except StageBridge's own tables and the tables of any other site sharing
 * the database under a longer prefix (a staging site using "wp_stg_" next to
 * a live site using "wp_", for example), recognized by their options table.
 *
 * Every identifier comes from SHOW TABLES or from a restore point manifest
 * and is checked against the prefix, then passed through %i placeholders.
 * Values are always sent as hexadecimal, so binary data and any character
 * set survive unchanged.
 *
 * Foreign keys (see create_from() and restore_constraints()). Known limits:
 * a key pointing at a table in another database is copied unchanged; a
 * table elsewhere pointing at a restored table stops the restore before the
 * swap (outside_references()); named CHECK constraints, whose names MySQL 8
 * also keeps unique per database, are copied under their stored names and
 * can collide with the live table's.
 */
final class LocalDatabase {

	/**
	 * Resource rows settled by one statement after a full restore.
	 */
	private const SETTLE_ROWS = 5000;

	/**
	 * Numbers of a key read as one range, a whole number of times Packed\Builder::CHUNK_ROWS.
	 */
	private const RANGE = 2000;

	/**
	 * Name of a replacement working table after the site prefix, followed by 12 hex digits.
	 */
	public const REPLACEMENT = 'stagebridge_rs_';

	/**
	 * Name of a retired working table after the site prefix, followed by 12 hex digits.
	 */
	public const RETIRED = 'stagebridge_ro_';

	/**
	 * Filter through which another plugin, such as StageBridge Pro, names options of the site's own options
	 * table that hold its keys (a list of exact option names). They are left out of every full backup and its
	 * download, the backup records their names, and a full restore keeps the site's current values of them
	 * (FullRestore::kept_options()). A backup that holds them already, made before they were named, is not
	 * damaged: its download leaves them out and its restore keeps the site's own.
	 */
	public const KEPT_OPTIONS_FILTER = 'stagebridge_backup_kept_options';

	/**
	 * Parts of an option name that holds a plugin's keys (is_key_name()), lower case: the options table is
	 * searched for names that contain one, and only those are checked against the full rule.
	 */
	private const KEY_NAME_PARTS = array( 'key', 'secret', 'token', 'passw', 'pwd', 'credential', 'salt', 'licen', 'purchase', 'activation' );

	/**
	 * Words that make the word key (or keys) in an option name a credential when they come right before it
	 * (Daniel, 2026-12-16: narrower than the word key alone), for example api_key, private_key or
	 * LicenseKey. A key after any other word (sort_key, cache_key, meta_key, site_key) is a plain setting.
	 */
	private const KEY_QUALIFIERS = array( 'api', 'license', 'licence', 'secret', 'private', 'access', 'auth', 'client', 'consumer', 'app', 'application', 'encryption', 'signing', 'webhook', 'product', 'activation', 'serial', 'registration', 'purchase', 'subscription', 'master', 'merchant', 'account', 'developer', 'smtp', 'ssh', 'live', 'test' );

	/**
	 * Option names known to hold a plugin's licence key behind the word key alone, lower case.
	 */
	private const KNOWN_KEY_OPTIONS = array( 'rg_gforms_key' );

	/**
	 * Longest option name WordPress stores.
	 */
	private const OPTION_NAME_BYTES = 191;

	/**
	 * Most bytes of one slice of a big value read in one SELECT: one content block.
	 * A server with a smaller max_allowed_packet gets half of it (see slice_bytes()).
	 */
	public const LARGE_SLICE_MAX = 1048576;

	/**
	 * Most bytes of a big value appended in one UPDATE. Sent as hexadecimal, so the statement is
	 * at most about 1 MiB, and never more than max_allowed_packet allows (see append_bytes()).
	 * Larger appends would save few rewrites of the value but hold several more MiB in PHP.
	 */
	public const LARGE_APPEND_MAX = 524288;

	/**
	 * Longest key value, in stored bytes, that keyset paging reads by HEX in every batch row.
	 */
	public const KEY_BYTES = 3072;

	/**
	 * Conservative JSON bytes of a value reference ({"l": entry, size, checksums}) before escaping.
	 */
	public const REFERENCE_BYTES = 640;

	/**
	 * A foreign key in a SHOW CREATE TABLE statement: name, columns, referenced table in this database, then referenced columns and options.
	 *
	 * SHOW CREATE TABLE puts each on a line of its own, and writes a line break inside a comment or a default as "\n".
	 * So text in one of those is never taken for a key.
	 */
	private const FOREIGN_KEY = '/^  \KCONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY (\([^)]*\)) REFERENCES ((?:`(?:[^`]|``)+`\.)?)`((?:[^`]|``)+)` (\([^)]*\)[^,\n]*)/m';

	/**
	 * StageBridge secrets and environment options never exported. True means a name prefix.
	 *
	 * One rule for stored chunks and their downloadable package, before paging,
	 * encoding or hashing. Other options, including StageBridge preferences, stay.
	 */
	private const EXCLUDED_OPTIONS = array(
		ProtectedStorage::SECRET_OPTION             => false, // Storage naming key.
		ProtectedStorage::CLOSED_OPTION             => false, // Which local storages are closed.
		SafetyProfile::OPTION                       => false, // Hosts, URLs, email and HTTP authentication hash.
		SwitchRecovery::OPTION                      => false, // Pending switch journal and local paths.
		SwitchRecovery::ATTENTION                   => false, // Copy of the pending switch notice.
		SwitchRecovery::RETIREMENT                  => false, // Retired local package paths.
		SwitchRecovery::ORPHANS                     => false, // Orphaned local package paths.
		SwitchRecovery::ORPHANS_DISMISSED           => false, // Digest of those paths.
		SafetyRefresher::BUILD_OPTION               => false, // Installed safety build and file metadata.
		SafetyRefresher::OPTION                     => false, // Refresh results for local staging pairs.
		SafetyRefresher::PLUGIN_OPTION              => false, // Installed plugin builds per local pair.
		\StageBridge\Staging\Configure\StagingCompanions::OPTION => false, // Pro build last brought to each local staging pair.
		StagingLogin::OPTION_PREFIX                 => true,  // Sign-in token hashes and user/pair bindings.
		AdapterRuntimeController::PREFIX            => true,  // Authorization tickets and approved payloads.
		PersonChanges::OPTION                       => false, // Fingerprints of what people saved on this site.
		PersonChanges::UNCERTAIN_OPTION             => false, // Fingerprints of changes not yet attributed.
		'stagebridge_wc_create_'                    => true,  // Interrupted WooCommerce creations: target and draft fingerprints.
		\StageBridge\WooCommerce\AttributeAdapter::INTENT_PREFIX => true, // Interrupted WooCommerce attribute creations.
		\StageBridge\WooCommerce\AttributeTermAdapter::INTENT_PREFIX => true, // Interrupted WooCommerce attribute term creations.
		'stagebridge_staging_slug'                  => false, // StageBridge 1.x staging location, kept after an update.
		'stagebridge_staging_exists'                => false, // StageBridge 1.x staging state, kept after an update.
		\StageBridge\Recovery\StorageReset::OPTION  => false, // Format gate and reset progress of both recovery families (CheckpointReset::OPTION too).
		RestoreMarker::OPTION                       => false, // The last full restore of this site, kept through every later restore.
		\StageBridge\Staging\PairLinkSecret::OPTION => false, // The secret shared by a staging site and its live site.
		BackgroundJobs::GRANT_PREFIX                => true,  // Background permissions as stored before schema version 10.
		BackgroundJobs::ANY_OPTION                  => false, // Whether a background permission is open.
	);

	/**
	 * Whether an option of the site's own options table is never exported.
	 *
	 * @param string $name Option name.
	 */
	public static function excluded_option( string $name ): bool {
		return self::own_secret( $name ) || in_array( strtolower( $name ), self::kept_options(), true );
	}

	/**
	 * Whether an option is one of StageBridge's own secrets and environment options, which no backup
	 * of the current format ever stored.
	 *
	 * @param string $name Option name.
	 */
	private static function own_secret( string $name ): bool {
		foreach ( self::EXCLUDED_OPTIONS as $excluded => $partial ) {
			if ( $partial ? 0 === strpos( $name, $excluded ) : $name === $excluded ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an option's name says it holds a plugin's licence or keys (standing list item 34), for example
	 * elementor_pro_license_key, _elementor_pro_license_v2_data, acf_pro_license, rg_gforms_key,
	 * wordpress_api_key or some_plugin_access_token. The word key counts only after a word in KEY_QUALIFIERS,
	 * so a plain setting such as sort_key or cache_key stays in backups and is restored. Such options are left out of every full backup and its
	 * download, and a restore keeps the site's own, as for the names other plugins give through
	 * KEPT_OPTIONS_FILTER. The rule is the narrow one for keys inside a setting's value
	 * (ContentPolicy::is_secret_field()): settings that only describe a licence (license_status,
	 * license_expires) or an address (api_url) stay in backups. StageBridge's own options follow their own rules.
	 *
	 * @param string $name Option name.
	 */
	public static function is_key_name( string $name ): bool {
		if ( '' === $name || 0 === strpos( strtolower( $name ), 'stagebridge' ) ) {
			return false;
		}
		if ( in_array( strtolower( $name ), self::KNOWN_KEY_OPTIONS, true ) ) {
			return true;
		}
		// The word key counts only after a word in KEY_QUALIFIERS: any other key is read as a plain word.
		$words = (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name );
		$words = (string) preg_replace( '/([A-Z]+)([A-Z][a-z])/', '$1_$2', $words );
		$words = explode( '_', strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '_', $words ) ) );
		foreach ( $words as $i => $word ) {
			if ( ( 'key' === $word || 'keys' === $word ) && ! ( $i > 0 && in_array( $words[ $i - 1 ], self::KEY_QUALIFIERS, true ) ) ) {
				$words[ $i ] = 'word';
			}
		}
		return \StageBridge\WordPress\ContentPolicy::is_secret_field( implode( '_', $words ) );
	}

	/**
	 * Options of an options table whose names hold a plugin's keys (is_key_name()), lower case.
	 *
	 * One query that reads names only, and only names that contain a part of the rule. Run when a full backup
	 * starts and when a restore keeps the site's own rows, never otherwise.
	 *
	 * @param string $table Options table, the site's own when empty.
	 * @return list<string>
	 * @throws \RuntimeException When the names cannot be read.
	 */
	public function key_options( string $table = '' ): array {
		$db    = $this->db;
		$where = array();
		$args  = array( '' === $table ? $this->source( $this->prefix . 'options' ) : $table );
		foreach ( self::KEY_NAME_PARTS as $part ) {
			$where[] = 'LOWER(option_name) LIKE %s';
			$args[]  = '%' . $db->esc_like( $part ) . '%';
		}
		$names = $db->get_col( $db->prepare( 'SELECT option_name FROM %i WHERE ' . implode( ' OR ', $where ), ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only fixed SQL and placeholders are joined. Reads the table a backup or restore works on.
		if ( '' !== (string) $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The names of the site\'s options could not be read.', 'stagebridge' ) : 'The names of the site\'s options could not be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$keys = array();
		foreach ( (array) $names as $name ) {
			if ( is_string( $name ) && self::is_key_name( $name ) ) {
				$keys[] = $name;
			}
		}
		return self::option_names( $keys );
	}

	/**
	 * Options other plugins keep out of backups, named now through the KEPT_OPTIONS_FILTER filter.
	 *
	 * Exact option names in lower case, as the database compares them. StageBridge's own excluded
	 * options and anything that is not an option name are ignored. Cheap: reads no setting.
	 *
	 * @return list<string>
	 */
	public static function kept_options(): array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return array();
		}
		return self::option_names( apply_filters( 'stagebridge_backup_kept_options', array() ) );
	}

	/**
	 * Valid, distinct option names in lower case, without StageBridge's own excluded options.
	 *
	 * @param mixed $names Names as given by a filter or recorded in a backup.
	 * @return list<string>
	 */
	public static function option_names( $names ): array {
		$kept = array();
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( ! is_string( $name ) || '' === trim( $name ) || strlen( $name ) > self::OPTION_NAME_BYTES || self::own_secret( $name ) ) {
				continue;
			}
			$kept[ strtolower( $name ) ] = true;
		}
		return array_map( 'strval', array_keys( $kept ) );
	}

	/**
	 * Leave out exactly these options other plugins keep out of backups when rows are read, such as the
	 * names a backup recorded when it started, instead of those named now.
	 *
	 * @param string[] $names Option names.
	 */
	public function leave_out( array $names ): void {
		$this->left_out = self::option_names( $names );
	}

	/**
	 * Rows of an exported chunk without the options that are never exported.
	 *
	 * Older restore points stored those rows, so the download filters them too.
	 *
	 * Options other plugins keep out of backups are left out too: those named now, those in $also,
	 * such as the names a backup recorded, and those whose name holds a plugin's keys (is_key_name()), which
	 * a backup made before that rule still holds. Pass null for StageBridge's own options alone.
	 *
	 * @param string            $table  Table of the chunk.
	 * @param string            $prefix Site prefix of the restore point.
	 * @param array<int, mixed> $rows   Rows as stored.
	 * @param list<string>|null $also   More option names to leave out, or null for StageBridge's own options only.
	 * @return list<mixed>
	 */
	public static function exportable_rows( string $table, string $prefix, array $rows, ?array $also = array() ): array {
		if ( '' === $prefix || $prefix . 'options' !== $table ) {
			return array_values( $rows );
		}
		$others = null === $also ? array() : array_fill_keys( array_merge( self::kept_options(), self::option_names( $also ) ), true );
		$kept   = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['option_name'] ) && ( self::own_secret( (string) $row['option_name'] ) || ( null !== $also && ( isset( $others[ strtolower( (string) $row['option_name'] ) ] ) || self::is_key_name( (string) $row['option_name'] ) ) ) ) ) {
				continue;
			}
			$kept[] = $row;
		}
		return $kept;
	}

	/**
	 * Database connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Options other plugins keep out of backups that this capture leaves out, or null for those named now.
	 *
	 * @var list<string>|null
	 */
	private $left_out = null;

	/**
	 * Whether the server ignores the case of table names, once read.
	 *
	 * @var bool|null
	 */
	private $ignores_case = null;

	/**
	 * The server's max_allowed_packet, once read.
	 *
	 * @var int|null
	 */
	private $packet = null;

	/**
	 * Tables read in place of the site's, by the site's names, in the view replaced() gives. Null for the site itself.
	 *
	 * @var array<string, string>|null
	 */
	private $aside = null;

	/**
	 * Bytes kept free in a packet for the statement text around the values.
	 */
	private const INSERT_MARGIN = 65536;

	/**
	 * Site table prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $db     Database connection of the site.
	 * @param string $prefix Table prefix of the site.
	 * @throws \InvalidArgumentException When the prefix is not a plain table prefix.
	 */
	public function __construct( \wpdb $db, string $prefix ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,32}$/', $prefix ) ) {
			throw new \InvalidArgumentException( function_exists( '__' ) ? __( 'Invalid table prefix.', 'stagebridge' ) : 'Invalid table prefix.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$this->db     = $db;
		$this->prefix = $prefix;
	}

	/**
	 * The site that is loaded.
	 */
	public static function for_current_site(): self {
		global $wpdb;
		return new self( $wpdb, $wpdb->prefix );
	}

	/**
	 * The tables a full restore has just replaced, for reading only, under the names they had.
	 *
	 * Nothing writes to them any more, so they are the site as it was at the moment of the exchange.
	 *
	 * @param string[] $tables Tables the restore replaced.
	 */
	public function replaced( array $tables ): self {
		$db    = $this->db;
		$found = (array) $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $this->prefix . self::RETIRED ) . '%' ) );
		$this->answered();
		$there = array();
		foreach ( $found as $old ) {
			$there[ $this->name_key( (string) $old ) ] = true;
		}
		$view        = clone $this;
		$view->aside = array();
		foreach ( $tables as $table ) {
			$old = $this->working_names( $table )[1];
			if ( isset( $there[ $this->name_key( $old ) ] ) ) {
				$view->aside[ $table ] = $old;
			}
		}
		ksort( $view->aside, SORT_STRING );
		return $view;
	}

	/**
	 * The table a question about a site table is asked of.
	 *
	 * @param string $table Table name.
	 */
	private function source( string $table ): string {
		return $this->aside[ $table ] ?? $table;
	}

	/**
	 * Table prefix.
	 */
	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * Tables of the site, sorted.
	 *
	 * @return list<string>
	 * @throws \RuntimeException When the server did not say.
	 */
	public function tables(): array {
		if ( null !== $this->aside ) {
			return array_map( 'strval', array_keys( $this->aside ) );
		}
		$db  = $this->db;
		$all = (array) $db->get_col( $db->prepare( 'SHOW FULL TABLES WHERE Table_type = %s', 'BASE TABLE' ) );
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The site tables cannot be discovered.', 'stagebridge' ) : 'The site tables cannot be discovered.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		$tables = array_values( array_filter( SiteTables::of( $all, $this->prefix ), array( $this, 'owns' ) ) );
		sort( $tables, SORT_STRING );
		return $tables;
	}

	/**
	 * What of this database a full backup does not hold (see LeftOutTables).
	 *
	 * @return array<string, mixed>
	 */
	public function left_out(): array {
		return LeftOutTables::find( LeftOutTables::read( $this->db ), $this->prefix, array( $this, 'owns' ) );
	}

	/**
	 * Tables of the site that are not in a list, with StageBridge's own left out.
	 *
	 * @param string[] $tables Table names.
	 * @return list<string>
	 */
	public function others_than( array $tables ): array {
		$known = array();
		foreach ( $tables as $table ) {
			$known[ $this->name_key( (string) $table ) ] = true;
		}
		$out = array();
		foreach ( LeftOutTables::site_tables( LeftOutTables::read( $this->db ), $this->prefix ) as $table ) {
			if ( ! isset( $known[ $this->name_key( $table ) ] ) ) {
				$out[] = $table;
			}
		}
		return $out;
	}

	/**
	 * Tables of other databases a stored definition points at through foreign keys, as database.table.
	 *
	 * @param string $definition CREATE TABLE statement.
	 * @return list<string>
	 */
	public static function other_databases( string $definition ): array {
		$out = array();
		preg_match_all( self::FOREIGN_KEY, $definition, $matches, PREG_SET_ORDER );
		foreach ( $matches as $m ) {
			if ( '' !== $m[3] ) {
				$out[] = str_replace( '``', '`', substr( $m[3], 1, -2 ) . '.' . $m[4] );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Data and index bytes of some tables, as the server reports them.
	 *
	 * @param string[] $tables Table names.
	 */
	public function size( array $tables ): int {
		if ( array() === $tables ) {
			return 0;
		}
		$db = $this->db;
		return (int) $db->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table sizes, read once per restore point.
			$db->prepare(
				'SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $tables ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per table.
				...array_values( array_map( 'strval', $tables ) )
			)
		);
	}

	/**
	 * Whether a name is a table of the site StageBridge may restore: the prefix and not StageBridge's own.
	 *
	 * English letters, digits, _, $ and - only. WordPress checks every query that holds another letter against
	 * the character set of the table it finds in the text, and refuses the query when it does not find it, so a
	 * table with such a name cannot be read and written safely. A backup names it instead (see left_out()).
	 *
	 * @param string $table Table name.
	 */
	public function owns( string $table ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_$-]{1,64}$/D', $table )
			&& 0 === strpos( $table, $this->prefix )
			&& 0 !== strpos( $table, $this->prefix . 'stagebridge_' );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	public function exists( string $table ): bool {
		$db   = $this->db;
		$name = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
		$this->answered();
		return $table === $name;
	}

	/**
	 * Stop when the last question went unanswered. No answer never means that there is nothing.
	 *
	 * @throws Packed\DatabaseUnavailable When it did.
	 */
	private function answered(): void {
		if ( '' !== (string) $this->db->last_error ) {
			throw new Packed\DatabaseUnavailable( function_exists( '__' ) ? __( 'The site tables cannot be discovered.', 'stagebridge' ) : 'The site tables cannot be discovered.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * CREATE TABLE statement of a table.
	 *
	 * @param string $table Table name.
	 * @throws \RuntimeException When it cannot be read.
	 */
	public function create_statement( string $table ): string {
		$db  = $this->db;
		$row = $db->get_row( $db->prepare( 'SHOW CREATE TABLE %i', $this->source( $table ) ), ARRAY_N );
		if ( ! is_array( $row ) || ! isset( $row[1] ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table definition cannot be read.', 'stagebridge' ) : 'The table definition cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$create = (string) $row[1];
		foreach ( (array) $this->aside as $name => $old ) {
			// Its own name, and those of the tables its foreign keys point at: the server renamed them with the tables.
			$create = str_replace( '`' . $old . '`', '`' . $name . '`', $create );
		}
		return $create;
	}

	/**
	 * Columns of the primary key, in order. Empty when there is none.
	 *
	 * @param string $table Table name.
	 * @return list<string>
	 * @throws \RuntimeException When the server did not say.
	 */
	public function primary_key( string $table ): array {
		return array_map( 'strval', array_keys( $this->key_lengths( $table ) ) );
	}

	/**
	 * Columns of the primary key, in order, with how many of their first characters or bytes count, such as 20 in
	 * PRIMARY KEY (address(20)), or null when the whole value does. Empty when there is no primary key.
	 *
	 * A question the server did not answer is never taken for "no key" or "the whole value": a table half read
	 * would be read on in another order, and rows passed over without a word.
	 *
	 * @param string $table Exact table.
	 * @return array<string,int|null>
	 * @throws \RuntimeException When the server did not say.
	 */
	private function key_lengths( string $table ): array {
		$db   = $this->db;
		$rows = $db->get_results( $db->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $this->source( $table ), 'PRIMARY' ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table definition cannot be read.', 'stagebridge' ) : 'The table definition cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$keys = array();
		foreach ( $rows as $row ) {
			$keys[ (int) $row['Seq_in_index'] ] = $row;
		}
		ksort( $keys );
		$lengths = array();
		foreach ( $keys as $row ) {
			$lengths[ (string) $row['Column_name'] ] = isset( $row['Sub_part'] ) ? (int) $row['Sub_part'] : null;
		}
		return $lengths;
	}

	/**
	 * Single integer primary key, or empty for offset chunking.
	 *
	 * @param string $table Table name.
	 */
	public function integer_key( string $table ): string {
		$keys = $this->primary_key( $table );
		if ( 1 !== count( $keys ) ) {
			return '';
		}
		$db     = $this->db;
		$column = $db->get_row( $db->prepare( 'SHOW COLUMNS FROM %i WHERE Field = %s', $this->source( $table ), $keys[0] ), ARRAY_A );
		return is_array( $column ) && 1 === preg_match( '/^(tinyint|smallint|mediumint|int|bigint)(\\(| |$)/i', (string) $column['Type'] ) ? $keys[0] : '';
	}

	/**
	 * Next occupied range of RANGE values. Decimal SQL arithmetic also handles unsigned bigint keys.
	 *
	 * @param string      $table Table name.
	 * @param string      $key   Integer primary key.
	 * @param string|null $after Previous range end, or null for the first range.
	 * @return array{start: string, end: string}|null
	 * @throws \RuntimeException When the range cannot be read.
	 */
	public function next_range( string $table, string $key, ?string $after ): ?array {
		$db    = $this->db;
		$where = null === $after ? '' : ' WHERE %i > CAST(%s AS DECIMAL(21,0))';
		$args  = null === $after ? array( $key, $this->source( $table ) ) : array( $key, $this->source( $table ), $key, $after );
		// DIV would truncate negative keys towards zero; FLOOR keeps their ranges stable too.
		$sql = 'SELECT CAST(bounds.start AS CHAR) AS start, CAST(bounds.start + ' . ( self::RANGE - 1 ) . ' AS CHAR) AS end FROM (SELECT FLOOR((CAST(MIN(%i) AS DECIMAL(21,0)) - 1) / ' . self::RANGE . ') * ' . self::RANGE . ' + 1 AS start FROM %i' . $where . ') AS bounds';
		$row = $db->get_row( $db->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only a fixed predicate is added.
		if ( ! is_array( $row ) || '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table rows cannot be read.', 'stagebridge' ) : 'The table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( null === $row['start'] ) {
			return null;
		}

		return array(
			'start' => (string) $row['start'],
			'end'   => (string) $row['end'],
		);
	}

	/**
	 * Number of rows.
	 *
	 * @param string $table Table name.
	 */
	public function count( string $table ): int {
		$db = $this->db;
		return (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i', $this->source( $table ) ) );
	}

	/**
	 * A page of rows, in primary key order when there is one, with values encoded for JSON.
	 *
	 * Text that is valid UTF-8 stays a string. Anything else becomes
	 * {"x": hex}, so binary columns survive a JSON round trip.
	 *
	 * @param string                                 $table  Table name.
	 * @param int                                    $offset Rows to skip.
	 * @param int                                    $limit  Most rows.
	 * @param string                                 $key    Integer range key, or empty.
	 * @param array{start: string, end: string}|null $range Key bounds.
	 * @return list<array<string, string|array{x: string}|null>>
	 * @throws \RuntimeException When the rows cannot be read.
	 */
	public function rows( string $table, int $offset, int $limit, string $key = '', ?array $range = null ): array {
		$db      = $this->db;
		$keys    = $this->primary_key( $table );
		$keyless = array() === $keys;
		if ( $keyless ) {
			$keys = array_map( 'strval', (array) $db->get_col( $db->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
		}
		$order = ' ORDER BY ' . implode( ', ', array_fill( 0, count( $keys ), '%i' ) );
		if ( $keyless ) {
			// Sort a fixed length digest of the whole row, including long TEXT/BLOB values.
			// HEX keeps separators unambiguous and NULL distinct from empty values.
			// Only identical rows can tie; they are interchangeable, so no column tie breaker is needed.
			$order = " ORDER BY SHA2(CONCAT_WS(',', " . implode( ', ', array_fill( 0, count( $keys ), "COALESCE(HEX(%i), 'N')" ) ) . '), 256)';
		}
		$where = null === $range ? '' : ' WHERE %i BETWEEN CAST(%s AS DECIMAL(21,0)) AND CAST(%s AS DECIMAL(21,0))';
		$args  = null === $range ? array( $table ) : array( $table, $key, $range['start'], $range['end'] );
		if ( $table === $this->prefix . 'options' ) {
			foreach ( self::EXCLUDED_OPTIONS as $name => $partial ) {
				$where .= ( '' === $where ? ' WHERE ' : ' AND ' ) . ( $partial ? 'option_name NOT LIKE %s' : 'option_name <> %s' );
				$args[] = $partial ? $db->esc_like( $name ) . '%' : $name;
			}
			foreach ( $this->left_out ?? self::kept_options() as $name ) {
				$where .= ' AND option_name <> %s';
				$args[] = $name;
			}
		}
		$sql  = 'SELECT * FROM %i' . $where . $order . ' LIMIT %d OFFSET %d';
		$rows = $db->get_results( $db->prepare( $sql, ...array_merge( $args, $keys, array( $limit, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only fixed SQL and %i placeholders are added.

		if ( ! is_array( $rows ) || '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table rows cannot be read.', 'stagebridge' ) : 'The table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$encoded = array();
		foreach ( $rows as $row ) {
			$out = array();
			foreach ( $row as $column => $value ) {
				if ( null === $value ) {
					$out[ (string) $column ] = null;
				} elseif ( 1 === preg_match( '//u', (string) $value ) ) {
					$out[ (string) $column ] = (string) $value;
				} else {
					$out[ (string) $column ] = array( 'x' => bin2hex( (string) $value ) );
				}
			}
			$encoded[] = $out;
		}
		return $encoded;
	}

	/**
	 * Columns, column types and primary key of one table, read with two queries.
	 *
	 * Keyset pagination is used only when every key column compares in SQL
	 * exactly as it sorts: integers, character strings in their own collation
	 * and binary strings. Other key types keep offset batches.
	 *
	 * The column collation of each character key is kept, so a key value that
	 * comes back as bytes that are not UTF-8 can still be compared exactly.
	 *
	 * @param string $table Exact source table.
	 * @return array{columns:list<string>,keys:list<string>,types:array<string,string>,collations:array<string,string>,integer_key:string,keyset:bool,lengths:array<string,int>,kinds:ColumnKinds,short:array<string,int>,years:array<string,true>}
	 * @throws \RuntimeException When the table cannot be described.
	 */
	public function definition( string $table ): array {
		$db         = $this->db;
		$rows       = $db->get_results( $db->prepare( 'SHOW FULL COLUMNS FROM %i', $this->source( $table ) ), ARRAY_A );
		$columns    = array();
		$types      = array();
		$collations = array();
		$short      = array();
		$years      = array();
		$kinds      = new ColumnKinds();
		foreach ( (array) $rows as $row ) {
			$kinds->add( (string) $row['Field'], (string) $row['Type'], (string) ( $row['Extra'] ?? '' ) );
			$columns[]                       = (string) $row['Field'];
			$types[ (string) $row['Field'] ] = self::key_type( (string) $row['Type'] );
			$most                            = self::most_bytes( (string) $row['Type'] );
			if ( null !== $most ) {
				$short[ (string) $row['Field'] ] = $most;
			}
			if ( 0 === stripos( (string) $row['Type'], 'year' ) ) {
				$years[ (string) $row['Field'] ] = true;
			}
			if ( 'string' === $types[ (string) $row['Field'] ] ) {
				$collations[ (string) $row['Field'] ] = (string) ( $row['Collation'] ?? '' );
			}
		}
		if ( array() === $columns || '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table columns cannot be admitted.', 'stagebridge' ) : 'The table columns cannot be admitted.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		$lengths = $this->key_lengths( $table );
		$keys    = array_map( 'strval', array_keys( $lengths ) );
		$keyset  = array() !== $keys;
		foreach ( $keys as $key ) {
			$keyset = $keyset && '' !== ( $types[ $key ] ?? '' );
		}
		return array(
			'columns'     => $columns,
			'keys'        => $keys,
			'types'       => $types,
			'collations'  => $collations,
			'integer_key' => 1 === count( $keys ) && 'integer' === ( $types[ $keys[0] ] ?? '' ) ? $keys[0] : '',
			'keyset'      => $keyset,
			'lengths'     => array_filter( $lengths ),
			'kinds'       => $kinds,
			'short'       => $short,
			'years'       => $years,
		);
	}

	/**
	 * Most bytes a value of a column type can be read as, or null when that can be many or is not known.
	 *
	 * @param string $type SHOW COLUMNS type.
	 */
	private static function most_bytes( string $type ): ?int {
		if ( 1 === preg_match( '/^(?:tinyint|smallint|mediumint|int|integer|bigint)(?:\([0-9]+\))?(?: unsigned)?$/i', $type ) ) {
			// With zerofill it is as long as its width says.
			return 20;
		}
		if ( 1 === preg_match( '/^(?:decimal|numeric)\([0-9]+(?:,[0-9]+)?\)(?: unsigned)?$/i', $type ) ) {
			// 65 digits, a sign, a point and a zero before it.
			return 68;
		}
		if ( 1 === preg_match( '/^(?:date|datetime|timestamp|time|year)(?:\([0-9]+\))?$/i', $type ) ) {
			// A TIMESTAMP comes with its seconds (value_sql()).
			return 50;
		}
		if ( 1 === preg_match( '/^(?:var)?(char|binary)\(([0-9]+)\)$/i', $type, $match ) && (int) $match[2] <= 255 ) {
			return ( 'char' === strtolower( $match[1] ) ? 4 : 1 ) * (int) $match[2];
		}
		return null;
	}

	/**
	 * Comparison class of a key column type, or empty when keyset order is not exact.
	 *
	 * @param string $type SHOW COLUMNS type.
	 */
	private static function key_type( string $type ): string {
		if ( 1 === preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint)(\\(| |$)/i', $type ) ) {
			return 'integer';
		}
		if ( 1 === preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext)(\\(| |$)/i', $type ) ) {
			return 'string';
		}
		if ( 1 === preg_match( '/^(binary|varbinary|tinyblob|blob|mediumblob|longblob)(\\(| |$)/i', $type ) ) {
			return 'binary';
		}
		return '';
	}

	/**
	 * Fetch a single keyed row or one sixteen-row keyless ordering batch.
	 * Every value expression is guarded by its bound in this same statement.
	 *
	 * This low level reader pages by offset without the column types, so it
	 * never streams a large row: a row over the inline bound is refused before
	 * its values reach PHP. The builder uses admitted_batch().
	 *
	 * @param string                              $table Exact source table.
	 * @param int                                 $offset Filtered stable position.
	 * @param int                                 $limit One keyed row or at most sixteen keyless rows.
	 * @param int                                 $bytes Chunk ceiling, including its envelope.
	 * @param string                              $key Integer range key.
	 * @param array{start:string,end:string}|null $range Stable integer bounds.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function admitted_rows( string $table, int $offset, int $limit, int $bytes = \StageBridge\Storage\Packs\Format::PACK_DATABASE_CHUNK_BYTES, string $key = '', ?array $range = null ): array {
		$db         = $this->db;
		$keys       = $this->primary_key( $table );
		$definition = array(
			'columns'     => array_map( 'strval', (array) $db->get_col( $db->prepare( 'SHOW COLUMNS FROM %i', $table ) ) ),
			'keys'        => $keys,
			'types'       => array(),
			'collations'  => array(),
			'integer_key' => $key,
			'keyset'      => false,
		);
		$limit      = array() === $keys ? min( 16, max( 1, $limit ) ) : 1;
		return $this->admitted_batch( $table, $definition, array( 'offset' => $offset ), $limit, $bytes, $bytes, $range )['rows'];
	}

	/**
	 * Fetch one bounded batch in the stable order, with value admission in the same SELECT.
	 *
	 * Keyed tables page by key (keyset) when their key types allow it, keyless
	 * tables by offset in the order of the digest of the whole row. Each row's
	 * long values are returned only when its conservative encoded bound is within
	 * the per-row guard, and its short ones are never more than the guard
	 * together, so limit times guard bounds the bytes PHP receives. A row
	 * over the guard ends the batch before it; a first row over the guard is
	 * reported so the caller can retry with a larger guard and fewer rows.
	 *
	 * Character columns are read as their stored bytes (CONVERT ... USING
	 * binary), so the connection character set never changes a value or its
	 * length. Each key is also read as its stored bytes (HEX), independently of
	 * the row bound, so the next keyset position is exact and a first row over
	 * the inline bound (see inline_ceiling()) is reported as "large" with its
	 * key: the caller saves its big values in parts (large_plan()). Its values
	 * never reach PHP here. A table that cannot page by key refuses such a row.
	 *
	 * @param string                              $table Exact source table.
	 * @param array<string,mixed>                 $definition Request-cached definition().
	 * @param array<string,mixed>                 $position Keyset values after which to start (key "after"), or a filtered offset.
	 * @param int                                 $limit Row ceiling.
	 * @param int                                 $guard Per-row encoded bound for returned values.
	 * @param int                                 $bytes Chunk ceiling, including its envelope.
	 * @param array{start:string,end:string}|null $range Stable integer bounds.
	 * @param array<int,mixed>|null               $until Keyset values of the last row to read, or null for no end.
	 * @param string                              $proof SQL of row_proof() to read with each row, or empty.
	 * @return array{rows:list<array<string,mixed>>,last:bool,over:int,max:int,after:list<mixed>|null,large:list<mixed>|null,proofs:list<string|null>}
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function admitted_batch( string $table, array $definition, array $position, int $limit, int $guard, int $bytes, ?array $range, ?array $until = null, string $proof = '' ): array {
		$db      = $this->db;
		$columns = $definition['columns'];
		if ( array() === $columns || in_array( '__stagebridge_encoded_bound', $columns, true ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table columns cannot be admitted.', 'stagebridge' ) : 'The table columns cannot be admitted.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		$keys     = $definition['keys'];
		$keyless  = array() === $keys;
		$keyset   = ! $keyless && $definition['keyset'] && array_key_exists( 'after', $position );
		$limit    = max( 1, $keyless ? min( \StageBridge\Storage\Packs\Format::PACK_DATABASE_BATCH_ROWS, $limit ) : $limit );
		$bound    = $this->bound( $columns );
		$ceiling  = self::inline_ceiling( $table, $bytes );
		$admitted = min( $guard, $ceiling );
		$select   = array( $bound . ' AS __stagebridge_encoded_bound' );
		// Short columns are read as they are, as long as all of them of a row together stay under what a row may take. Working
		// out the size of the whole row again for each of them costs the server more than reading them.
		$short = array();
		$most  = 0;
		foreach ( $definition['short'] ?? array() as $column => $length ) {
			$most += $length;
			if ( $most > $admitted ) {
				break;
			}
			$short[ $column ] = true;
		}
		foreach ( $columns as $column ) {
			if ( isset( $short[ $column ] ) ) {
				$select[] = $this->value_sql( $definition, $column ) . $db->prepare( ' AS %i', $column );
				continue;
			}
			$select[] = $db->prepare( 'CASE WHEN ' . $bound . ' <= %d THEN ', $admitted ) . $this->value_sql( $definition, $column ) . $db->prepare( ' ELSE NULL END AS %i', $column ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound consists only of prepared expressions.
		}
		if ( '' !== $proof ) {
			// From the same statement as the values, so it is the proof of this very version of the row.
			\StageBridge\Storage\Packs\Format::check( ! in_array( '__stagebridge_proof', $columns, true ) );
			$select[] = $db->prepare( 'CASE WHEN ' . $bound . ' <= %d THEN ', $admitted ) . $proof . ' ELSE NULL END AS __stagebridge_proof'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound consists only of prepared expressions.
		}
		// The exact stored bytes of each key, independent of the connection character set and
		// of the row bound, so the next keyset position is exact even when the connection cannot
		// represent a key, and a row too big to read inline can still be addressed by its key.
		$aliases = array();
		if ( $keyset ) {
			foreach ( $keys as $index => $key ) {
				$aliases[ $index ] = '__stagebridge_key_' . $index;
				if ( in_array( $aliases[ $index ], $columns, true ) ) {
					throw new \RuntimeException( function_exists( '__' ) ? __( 'The table columns cannot be admitted.', 'stagebridge' ) : 'The table columns cannot be admitted.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
				}
				$select[] = 'integer' === ( $definition['types'][ $key ] ?? '' )
					? $db->prepare( 'CAST(%i AS CHAR) AS %i', $key, $aliases[ $index ] )
					: 'CASE WHEN OCTET_LENGTH(' . self::counted( $definition, $key, $db->prepare( '%i', $key ) ) . $db->prepare( ') <= %d THEN HEX(', self::KEY_BYTES ) . self::counted( $definition, $key, $db->prepare( '%i', $key ) ) . $db->prepare( ') ELSE NULL END AS %i', $aliases[ $index ] );
			}
		}
		$where = array();
		if ( null !== $range ) {
			$where[] = $db->prepare( '%i BETWEEN CAST(%s AS DECIMAL(21,0)) AND CAST(%s AS DECIMAL(21,0))', $definition['integer_key'], $range['start'], $range['end'] );
		}
		if ( $keyset && null !== $position['after'] ) {
			$where[] = $this->after( $definition, (array) $position['after'] );
		}
		if ( $keyset && null !== $until ) {
			$where[] = $this->up_to( $definition, $until );
		}
		$where = array_merge( $where, $this->held_options( $table ) );
		// Every ORDER BY column is qualified with the table. The select list returns character
		// columns as CONVERT(col USING binary) under the column's own name, and an unqualified
		// name in ORDER BY resolves to that alias first. The order was then by raw bytes while
		// the keyset predicate compares in the column collation, so on a case-insensitive key
		// (Wordfence's wp_wfconfig) rows were staged twice and others were skipped, with no
		// concurrent writes needed.
		$order = array();
		foreach ( $keyless ? $columns : $keys as $name ) {
			$column  = $db->prepare( '%i.%i', $this->source( $table ), $name );
			$order[] = $keyless ? 'COALESCE(HEX(' . $column . "), 'N')" : self::ordered( $definition, $name, self::counted( $definition, $name, $column ) );
		}
		$order = implode( ', ', $order );
		$sql   = 'SELECT ' . implode( ', ', $select ) . $db->prepare( ' FROM %i', $this->source( $table ) ) . ( array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where ) )
			. ' ORDER BY ' . ( $keyless ? "SHA2(CONCAT_WS(',', " . $order . '), 256)' : $order );
		$sql  .= $db->prepare( ' LIMIT %d', $limit );
		if ( ! $keyset ) {
			// OFFSET paging is only for keyless tables and keys that cannot be compared exactly in SQL.
			// Rows inserted or deleted between two requests shift the offsets, so such a table can
			// have a row staged twice or skipped when it is written to during the capture. The
			// builder refuses a chunk with a repeated key, but a keyless table has no key to check.
			// A request-long snapshot cannot cover it, because one table takes many requests.
			$sql .= $db->prepare( ' OFFSET %d', (int) ( $position['offset'] ?? 0 ) );
		}
		$rows = $db->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only prepared expressions.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		$out    = array();
		$proofs = array();
		$over   = 0;
		$max    = 0;
		$after  = null;
		$large  = null;
		foreach ( $rows as $row ) {
			$size   = isset( $row['__stagebridge_encoded_bound'] ) ? (float) $row['__stagebridge_encoded_bound'] : INF;
			$stored = array();
			foreach ( $aliases as $index => $alias ) {
				$stored[] = self::stored_key( $definition, $keys[ $index ], $row[ $alias ] );
				unset( $row[ $alias ] );
			}
			if ( $size > $ceiling && array() === $out ) {
				if ( $keyset && is_finite( $size ) && ! in_array( null, $stored, true ) ) {
					// Too big to read inline: its values were withheld in SQL, and the caller saves them in parts.
					$large = $stored;
					break;
				}
				/* translators: 1: table name, 2: filtered row position, 3: byte limit. */
				throw new \RuntimeException( sprintf( function_exists( '__' ) ? __( 'A conservative encoded size bound prevented export of table %1$s at row %2$d (row limit %3$d bytes).', 'stagebridge' ) : 'A conservative encoded size bound prevented export of table %1$s at row %2$d (row limit %3$d bytes).', $table, (int) ( $position['offset'] ?? 0 ), $ceiling ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
			}
			if ( $size > $admitted ) {
				// Values were withheld in SQL. The next batch starts at this row.
				$over = array() === $out ? (int) $size : 0;
				break;
			}
			$max = max( $max, (int) $size );
			if ( '' !== $proof ) {
				$proofs[] = isset( $row['__stagebridge_proof'] ) ? (string) $row['__stagebridge_proof'] : null;
				unset( $row['__stagebridge_proof'] );
			}
			unset( $row['__stagebridge_encoded_bound'] );
			$out[] = self::encode_row( $definition, $row );
			if ( $keyset ) {
				// Keyset paging continues after the exact stored bytes of this row's key.
				\StageBridge\Storage\Packs\Format::check( ! in_array( null, $stored, true ) );
				$after = $stored;
			}
		}
		return array(
			'rows'   => $out,
			'last'   => null === $large && count( $rows ) < $limit && count( $out ) === count( $rows ),
			'over'   => $over,
			'max'    => $max,
			'after'  => $after,
			'large'  => $large,
			'proofs' => $proofs,
		);
	}

	/**
	 * Conditions that keep the options a backup never holds out of what is read.
	 *
	 * @param string $table Exact source table.
	 * @return list<string> Prepared conditions, none for any other table.
	 */
	private function held_options( string $table ): array {
		$db    = $this->db;
		$where = array();
		if ( $table === $this->prefix . 'options' ) {
			foreach ( self::EXCLUDED_OPTIONS as $name => $partial ) {
				$where[] = $partial ? $db->prepare( 'option_name NOT LIKE %s', $db->esc_like( $name ) . '%' ) : $db->prepare( 'option_name <> %s', $name );
			}
			foreach ( $this->left_out ?? self::kept_options() as $name ) {
				$where[] = $db->prepare( 'option_name <> %s', $name );
			}
		}
		return $where;
	}

	/**
	 * How the server proves that a row is byte for byte what an earlier backup read, or null when it cannot for this table.
	 *
	 * The proof is a SHA-256 over every value of the row, each exactly as admitted_batch() reads it, and each told apart
	 * from its neighbours and from no value. It says nothing about time: a change made in any way, by anyone, in any
	 * storage engine, before or after a restart, gives another proof, and a value that is put back gives the old one.
	 * Only column types whose text is known to hold the whole value are taken.
	 *
	 * The context names everything else that decides what is read or in which order: this version of StageBridge, the
	 * server, the settings of the connection and the columns. A proof counts only within the same context.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @return array{sql:string,context:string}|null
	 * @throws \RuntimeException When the server did not say.
	 */
	public function row_proof( string $table, array $definition ): ?array {
		if ( array() === $definition['keys'] || ! $definition['keyset'] || array() !== $definition['lengths'] ) {
			// Read in an order that has no exact place to go on from, or not in the order of an index.
			return null;
		}
		$db   = $this->db;
		$rows = $db->get_results( $db->prepare( 'SHOW FULL COLUMNS FROM %i', $this->source( $table ) ), ARRAY_A );
		$held = $db->get_row( 'SELECT VERSION() AS v, @@SESSION.character_set_results AS r, @@SESSION.character_set_connection AS c, @@SESSION.collation_connection AS o, @@SESSION.time_zone AS z, @@GLOBAL.system_time_zone AS s, @@SESSION.sql_mode AS m', ARRAY_A );
		if ( ! is_array( $rows ) || ! is_array( $held ) || '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table definition cannot be read.', 'stagebridge' ) : 'The table definition cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( array_map( 'strval', array_column( $rows, 'Field' ) ) !== $definition['columns'] ) {
			return null;
		}
		$parts   = array();
		$columns = array();
		foreach ( $rows as $row ) {
			$column    = (string) $row['Field'];
			$type      = (string) $row['Type'];
			$value     = $this->value_sql( $definition, $column );
			$columns[] = array( $column, $type, (string) ( $row['Collation'] ?? '' ), (string) ( $row['Extra'] ?? '' ) );
			if ( 1 === preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|bit|date|datetime|timestamp|time|year)\b/i', $type ) ) {
				// Digits and signs only, so the comma between two values is never part of one.
				$known = $value;
			} elseif ( 1 === preg_match( '/^(char|varchar|binary|varbinary|enum|set)\b/i', $type ) ) {
				$known = 'HEX(' . $value . ')';
			} elseif ( 1 === preg_match( '/^(tinytext|text|mediumtext|longtext|tinyblob|blob|mediumblob|longblob|json)\b/i', $type ) ) {
				$known = 'SHA2(' . $value . ', 256)';
			} else {
				return null;
			}
			$parts[] = $db->prepare( 'CASE WHEN %i IS NULL THEN ', $column ) . "'N' ELSE " . $known . ' END'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		}
		// CONCAT, not CONCAT_WS: a part the server could not work out makes the whole proof NULL instead of being passed over.
		$sql = 'SHA2(CONCAT(' . implode( ", ',', ", $parts ) . ", ','), 256)";
		return array(
			'sql'     => $sql,
			'context' => hash( 'sha256', Packed\Catalogue::encode( array( 1, \StageBridge\Plugin::VERSION, $held, $columns, $definition['keys'], $definition['collations'], $sql ) ) ),
		);
	}

	/**
	 * The proofs of the rows that follow a position, in the order admitted_batch() reads them. No value leaves the server.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $proof      SQL of row_proof().
	 * @param array<string,mixed> $position   Keyset position.
	 * @param int                 $limit      Most rows.
	 * @return list<string|null>
	 * @throws \RuntimeException When the rows cannot be read.
	 */
	public function row_proofs( string $table, array $definition, string $proof, array $position, int $limit ): array {
		$db    = $this->db;
		$where = $this->held_options( $table );
		if ( null !== $position['after'] ) {
			$where[] = $this->after( $definition, (array) $position['after'] );
		}
		$order = array();
		foreach ( $definition['keys'] as $name ) {
			$order[] = $db->prepare( '%i.%i', $this->source( $table ), $name );
		}
		$rows = $db->get_results( 'SELECT ' . $proof . $db->prepare( ' AS proof FROM %i', $this->source( $table ) ) . ( array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where ) ) . ' ORDER BY ' . implode( ', ', $order ) . $db->prepare( ' LIMIT %d', $limit ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only prepared expressions.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table rows cannot be read.', 'stagebridge' ) : 'The table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return array_map(
			static function ( array $row ): ?string {
				return isset( $row[0] ) ? (string) $row[0] : null;
			},
			(array) $rows
		);
	}

	/**
	 * Encoded bound of the inline row form, in bytes, that a row may take.
	 *
	 * A row must fit its chunk and, staged in job_items, a single INSERT below
	 * 1 MiB (Packed\WorkRows::ROW_BYTES). About 144 KB of control bytes reach
	 * it; a row over it keeps its small columns inline and has its big values
	 * saved in parts.
	 *
	 * @param string $table Exact source table.
	 * @param int    $bytes Chunk ceiling, including its envelope.
	 */
	public static function inline_ceiling( string $table, int $bytes = \StageBridge\Storage\Packs\Format::PACK_DATABASE_CHUNK_BYTES ): int {
		$envelope = strlen(
			(string) wp_json_encode(
				array(
					'table' => $table,
					'rows'  => array(),
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);
		return min( $bytes - $envelope, Packed\WorkRows::ROW_BYTES );
	}

	/**
	 * Conservative SQL bound of the staged inline form of some columns of a row.
	 *
	 * Seven bytes per input byte covers the staged form: a control byte is \u0001 in JSON
	 * and \\u0001 once escaped for SQL, a % is staged as \u0025, and a binary hex wrapper
	 * takes two. The column name is counted JSON encoded and SQL escaped, with its colon
	 * and separator.
	 *
	 * @param string[] $columns Columns of the inline form.
	 * @param string[] $references Columns held as a value reference instead.
	 */
	private function bound( array $columns, array $references = array() ): string {
		$db    = $this->db;
		$terms = array();
		foreach ( $columns as $column ) {
			// No value takes four, and a length is at most 4 GB, far from the end of a BIGINT.
			$terms[] = $db->prepare( 'COALESCE(12 + 7 * OCTET_LENGTH(%i), 4) + %d', $column, self::name_bytes( $column ) );
		}
		foreach ( $references as $column ) {
			$terms[] = $db->prepare( '%d', self::reference_bytes( $column ) );
		}
		return '(2 + ' . ( array() === $terms ? '0' : self::sum( $terms ) ) . ')';
	}

	/**
	 * A sum of many values as the sum of two halves, each in brackets, and so on.
	 *
	 * The server nests a plain a + b + c one level deeper for each value and works through it with one call inside the other.
	 * From about 220 columns on, MariaDB 10.11 with its normal thread_stack ran out of stack in this question and the whole
	 * server crashed. Halves of 1,000 values nest ten levels deep.
	 *
	 * @param string[] $terms Values, prepared or with their placeholders in this order, at least one.
	 */
	public static function sum( array $terms ): string {
		if ( count( $terms ) <= 8 ) {
			return implode( ' + ', $terms );
		}
		$half = intdiv( count( $terms ), 2 );
		return '(' . self::sum( array_slice( $terms, 0, $half ) ) . ') + (' . self::sum( array_slice( $terms, $half ) ) . ')';
	}

	/**
	 * Staged bytes of a column name, with its colon and separator.
	 *
	 * @param string $column Column.
	 */
	private static function name_bytes( string $column ): int {
		return strlen( addcslashes( Packed\WorkRows::without_percent( (string) wp_json_encode( $column ) ), "\\'\"\0\n\r\x1a" ) ) + 2;
	}

	/**
	 * Conservative staged bytes of a value reference cell, with its name.
	 *
	 * @param string $column Column.
	 */
	private static function reference_bytes( string $column ): int {
		return 12 + 7 * self::REFERENCE_BYTES + self::name_bytes( $column );
	}


	/**
	 * SQL of the part of a key column, or of a value for it, that the key counts.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $key        Key column.
	 * @param string              $sql        Prepared column or value.
	 */
	private static function counted( array $definition, string $key, string $sql ): string {
		return isset( $definition['lengths'][ $key ] ) ? 'LEFT(' . $sql . ', ' . (int) $definition['lengths'][ $key ] . ')' : $sql;
	}

	/**
	 * What the counted part of a key is ordered and compared by while a table is read.
	 *
	 * MySQL 5.6 and 5.7 cut the sort form of LEFT() too short when a letter such as the sharp s
	 * takes two places in it, so ORDER BY and the comparison disagreed and rows were passed over.
	 * A digest always has the same length. Both sides are in the column's character set.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $key        Key column.
	 * @param string              $sql        Prepared counted part of the column or value.
	 */
	private static function ordered( array $definition, string $key, string $sql ): string {
		return isset( $definition['lengths'][ $key ] ) ? 'SHA2(' . $sql . ', 256)' : $sql;
	}


	/**
	 * One column as it is read: character columns as their stored bytes, BIT as hexadecimal, FLOAT with all its digits.
	 *
	 * CONVERT ... USING binary reinterprets the bytes without a copy limit
	 * (unlike CAST ... AS BINARY, which a server refuses over max_allowed_packet),
	 * so a value never passes through the connection character set.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $column     Column.
	 */
	private function value_sql( array $definition, string $column ): string {
		$kind = self::kind( $definition, $column );
		if ( ColumnKinds::BIT === $kind ) {
			// A BIT inside CASE does not reach PHP as its number (see OldBits).
			return $this->db->prepare( 'HEX(%i + 0)', $column );
		}
		if ( ColumnKinds::FLOAT === $kind ) {
			return $this->db->prepare( '(%i + 0e0)', $column );
		}
		if ( ColumnKinds::TIME === $kind ) {
			// The exact time comes before the text, for a restore where the server has another time zone. The zero date has none.
			return $this->db->prepare( "CASE WHEN UNIX_TIMESTAMP(%i) <> 0 THEN CONCAT('@', UNIX_TIMESTAMP(%i), ' ', %i) ELSE %i END", $column, $column, $column, $column );
		}
		if ( isset( $definition['years'][ $column ] ) ) {
			// The year 0000 inside CASE reads as 0, and written as that text it becomes 2000.
			return $this->db->prepare( 'CAST(%i AS CHAR)', $column );
		}
		return 'string' === ( $definition['types'][ $column ] ?? '' ) ? $this->db->prepare( 'CONVERT(%i USING binary)', $column ) : $this->db->prepare( '%i', $column );
	}

	/**
	 * Kind of a column that needs care, or empty (see ColumnKinds).
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $column     Column.
	 */
	private static function kind( array $definition, string $column ): string {
		return isset( $definition['kinds'] ) ? $definition['kinds']->kind( $column ) : '';
	}

	/**
	 * A fetched row with its values encoded for JSON.
	 *
	 * Text that is valid UTF-8 stays a string. Anything else becomes
	 * {"x": hex}, so any byte survives a JSON round trip. A BIT value is always
	 * held as its bytes, which every version restores right. In backups made
	 * before 2.3.1 it is a string (see OldBits). A TIMESTAMP has the seconds
	 * since 1970 beside its bytes, as "t", so it comes back as the same moment
	 * in any time zone. Versions since 2.3.1 write it from there too, though
	 * they only kept it for the hour that the clock repeats in autumn. Dates
	 * without it, from their backups, are written as the server's own time.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<string,mixed> $row        Fetched values.
	 * @return array<string,mixed>
	 */
	private static function encode_row( array $definition, array $row ): array {
		foreach ( $row as $column => $value ) {
			if ( null !== $value && ColumnKinds::BIT === self::kind( $definition, (string) $column ) ) {
				$row[ $column ] = array( 'x' => strtolower( ( strlen( (string) $value ) % 2 ? '0' : '' ) . $value ) );
				continue;
			}
			if ( null !== $value && ColumnKinds::TIME === self::kind( $definition, (string) $column ) && 1 === preg_match( '/^@([0-9.]+) (.+)$/D', (string) $value, $match ) ) {
				$row[ $column ] = array(
					'x' => bin2hex( $match[2] ),
					't' => $match[1],
				);
				continue;
			}
			$row[ $column ] = null === $value ? null : ( 1 === preg_match( '//u', (string) $value ) ? (string) $value : array( 'x' => bin2hex( (string) $value ) ) );
		}
		return $row;
	}

	/**
	 * A key value in its position form: integers as decimal text, other keys as {"x": stored bytes in hex}.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $key        Key column.
	 * @param mixed               $value      Fetched CAST or HEX value, or null when it is too long.
	 * @return string|array{x:string}|null
	 */
	private static function stored_key( array $definition, string $key, $value ) {
		if ( null === $value ) {
			return null;
		}
		if ( 'integer' === ( $definition['types'][ $key ] ?? '' ) ) {
			return (string) $value;
		}
		\StageBridge\Storage\Packs\Format::check( 1 === preg_match( '/^(?:[0-9A-Fa-f]{2})*$/D', (string) $value ) );
		return array( 'x' => strtolower( (string) $value ) );
	}

	/**
	 * A key value of a stored row record in its position form.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<string,mixed> $row        Encoded row.
	 * @return list<string|array{x:string}>
	 * @throws \RuntimeException When a key is missing.
	 */
	public static function row_key( array $definition, array $row ): array {
		$key = array();
		foreach ( $definition['keys'] as $column ) {
			\StageBridge\Storage\Packs\Format::check( array_key_exists( $column, $row ) && null !== $row[ $column ] && ( is_string( $row[ $column ] ) || is_string( $row[ $column ]['x'] ?? null ) ) );
			$raw   = is_array( $row[ $column ] ) ? (string) hex2bin( (string) $row[ $column ]['x'] ) : (string) $row[ $column ];
			$key[] = 'integer' === ( $definition['types'][ $column ] ?? '' ) ? $raw : array( 'x' => bin2hex( $raw ) );
		}
		return $key;
	}

	/**
	 * Strictly-after keyset predicate, expanded for servers without row value comparison indexes.
	 *
	 * Every comparison agrees with the ORDER BY: integers as DECIMAL, binary
	 * keys as UNHEX bytes and character keys in their own column collation.
	 * A character key is always passed as its exact stored bytes, converted to
	 * the column character set with the column collation, never as text in the
	 * connection character set, which may not be able to represent it. Both
	 * names come from the table definition and must match a strict pattern,
	 * otherwise the table stops (fails closed) and never pages by offset.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $after Encoded key values of the last staged row.
	 * @throws \RuntimeException When a key value cannot be compared exactly.
	 */
	private function after( array $definition, array $after ): string {
		$db     = $this->db;
		$keys   = $definition['keys'];
		$values = $this->key_values( $definition, $after );
		$terms  = array();
		foreach ( $keys as $index => $key ) {
			$parts = array();
			for ( $i = 0; $i < $index; ++$i ) {
				$parts[] = self::ordered( $definition, $keys[ $i ], self::counted( $definition, $keys[ $i ], $db->prepare( '%i', $keys[ $i ] ) ) ) . ' = ' . self::ordered( $definition, $keys[ $i ], $values[ $i ] );
			}
			$parts[] = self::ordered( $definition, $key, self::counted( $definition, $key, $db->prepare( '%i', $key ) ) ) . ' > ' . self::ordered( $definition, $key, $values[ $index ] );
			$terms[] = '(' . implode( ' AND ', $parts ) . ')';
		}
		return '(' . implode( ' OR ', $terms ) . ')';
	}

	/**
	 * At or before a key, in the order of after().
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $until      Key values in their position form.
	 * @throws \RuntimeException When a key value cannot be compared exactly.
	 */
	private function up_to( array $definition, array $until ): string {
		$db     = $this->db;
		$keys   = $definition['keys'];
		$values = $this->key_values( $definition, $until );
		$last   = count( $keys ) - 1;
		$terms  = array();
		foreach ( $keys as $index => $key ) {
			$parts = array();
			for ( $i = 0; $i < $index; ++$i ) {
				$parts[] = $db->prepare( '%i', $keys[ $i ] ) . ' = ' . $values[ $i ];
			}
			$parts[] = $db->prepare( '%i', $key ) . ( $index === $last ? ' <= ' : ' < ' ) . $values[ $index ];
			$terms[] = '(' . implode( ' AND ', $parts ) . ')';
		}
		return '(' . implode( ' OR ', $terms ) . ')';
	}

	/**
	 * Exactly the row with this key, compared like keyset paging.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key Key values in their position form.
	 * @throws \RuntimeException When a key value cannot be compared exactly.
	 */
	private function match( array $definition, array $key ): string {
		$db    = $this->db;
		$parts = array();
		foreach ( $this->key_values( $definition, $key ) as $index => $value ) {
			$name    = $definition['keys'][ $index ];
			$parts[] = self::counted( $definition, $name, $db->prepare( '%i', $name ) ) . ' = ' . $value;
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * Prepared SQL values of a key, each compared exactly as its column sorts.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $after Key values in their position form.
	 * @return list<string>
	 * @throws \RuntimeException When a key value cannot be compared exactly.
	 */
	private function key_values( array $definition, array $after ): array {
		$db   = $this->db;
		$keys = $definition['keys'];
		\StageBridge\Storage\Packs\Format::check( count( $keys ) === count( $after ) && array() !== $keys );
		$values = array();
		foreach ( $keys as $index => $key ) {
			$value = $after[ $index ];
			$type  = $definition['types'][ $key ] ?? '';
			$raw   = is_array( $value ) ? hex2bin( (string) ( $value['x'] ?? '' ) ) : $value;
			\StageBridge\Storage\Packs\Format::check( is_string( $raw ) );
			if ( 'integer' === $type ) {
				\StageBridge\Storage\Packs\Format::check( 1 === preg_match( '/^-?[0-9]{1,20}$/D', $raw ) );
				$values[] = $db->prepare( 'CAST(%s AS DECIMAL(21,0))', $raw );
			} elseif ( 'binary' === $type ) {
				$values[] = $db->prepare( 'UNHEX(%s)', bin2hex( $raw ) );
			} else {
				// Exact stored bytes of a character key, compared in the column collation like the
				// ORDER BY. The plain text form is never used: the connection character set may turn
				// a character it cannot hold into "?". The names are checked before they reach SQL.
				\StageBridge\Storage\Packs\Format::check( 'string' === $type && is_array( $value ) );
				$collation = (string) ( $definition['collations'][ $key ] ?? '' );
				\StageBridge\Storage\Packs\Format::check( 1 === preg_match( '/^([a-z0-9]{1,32})_[a-z0-9_]{1,64}$/D', $collation, $match ) );
				$values[] = $db->prepare( 'CONVERT(UNHEX(%s) USING ' . $match[1] . ') COLLATE ' . $collation, bin2hex( $raw ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Character set and collation names match a strict pattern.
			}
		}
		foreach ( $keys as $index => $key ) {
			$values[ $index ] = self::counted( $definition, $key, $values[ $index ] );
		}
		return $values;
	}

	/**
	 * Choose which values of a row too big to read inline are saved in parts.
	 *
	 * Reads only lengths and CRC32 checksums, never a value. The biggest
	 * character and binary values that are not part of the key or of another
	 * unique key are taken out of
	 * the inline form, one at a time, until the rest and their references fit
	 * the inline bound. Each chosen value keeps its length and checksum as the
	 * signature that every later slice must match.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @return list<array{column:string,length:int,crc:string,cut:string}>|null Null when the row is gone.
	 * @throws \RuntimeException When the rest of the row cannot fit, the server cannot read it, or a value uses a character set that cannot be restored in parts (a DatabaseFailure).
	 */
	public function large_plan( string $table, array $definition, array $key ): ?array {
		$db     = $this->db;
		$select = array();
		foreach ( $definition['columns'] as $column ) {
			$select[] = $db->prepare( 'OCTET_LENGTH(%i), CRC32(%i)', $column, $column );
		}
		$row = $db->get_row( 'SELECT ' . implode( ', ', $select ) . $db->prepare( ' FROM %i WHERE ', $this->source( $table ) ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$sizes = array();
		$bound = 2;
		foreach ( $definition['columns'] as $index => $column ) {
			$length           = $row[ 2 * $index ];
			$sizes[ $column ] = null === $length ? null : (int) $length;
			$bound           += ( null === $length ? 4 : 12 + 7 * (int) $length ) + self::name_bytes( $column );
		}
		// A column of another unique key stays inline: restoring two big rows with the value empty would collide.
		$unique = array();
		$found  = $db->get_results( $db->prepare( 'SHOW KEYS FROM %i WHERE Non_unique = 0', $this->source( $table ) ), ARRAY_A );
		$this->answered();
		if ( ! is_array( $found ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table columns cannot be admitted.', 'stagebridge' ) : 'The table columns cannot be admitted.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		foreach ( $found as $index ) {
			$unique[ (string) $index['Column_name'] ] = true;
		}
		$candidates = array();
		foreach ( $sizes as $column => $length ) {
			if ( null !== $length && $length > 0 && in_array( $definition['types'][ $column ] ?? '', array( 'string', 'binary' ), true ) && ! in_array( $column, $definition['keys'], true ) && ! isset( $unique[ $column ] ) ) {
				$candidates[ $column ] = $length;
			}
		}
		arsort( $candidates );
		$ceiling = self::inline_ceiling( $table );
		$plan    = array();
		foreach ( $candidates as $column => $length ) {
			if ( $bound <= $ceiling ) {
				break;
			}
			$bound += self::reference_bytes( $column ) - ( 12 + 7 * $length + self::name_bytes( $column ) );
			$index  = (int) array_search( $column, $definition['columns'], true );
			$plan[] = array(
				'column' => (string) $column,
				'length' => $length,
				'crc'    => (string) $row[ 2 * $index + 1 ],
				'cut'    => $this->cut( $table, $definition, (string) $column ),
			);
		}
		if ( $bound > $ceiling ) {
			/* translators: 1: table name, 2: byte limit. */
			throw new \RuntimeException( sprintf( function_exists( '__' ) ? __( 'A conservative encoded size bound prevented export of table %1$s: the columns that cannot be saved in parts exceed the row limit of %2$d bytes.', 'stagebridge' ) : 'A conservative encoded size bound prevented export of table %1$s: the columns that cannot be saved in parts exceed the row limit of %2$d bytes.', $table, $ceiling ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		return $plan;
	}

	/**
	 * How a value of a column may be cut when it is appended in parts.
	 *
	 * "bytes" anywhere for binary columns and single byte character sets,
	 * "utf8" before a byte that does not continue a UTF-8 character, so every
	 * appended part is valid text. Other multibyte character sets cannot be cut
	 * safely and are refused.
	 *
	 * @param string              $table      Table, for the message.
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $column     Column.
	 * @throws DatabaseFailure When the character set cannot be cut safely.
	 */
	public function cut( string $table, array $definition, string $column ): string {
		$type = $definition['types'][ $column ] ?? '';
		if ( 'binary' === $type ) {
			return 'bytes';
		}
		\StageBridge\Storage\Packs\Format::check( 'string' === $type );
		$charset = explode( '_', (string) ( $definition['collations'][ $column ] ?? '' ) )[0];
		if ( in_array( $charset, array( 'utf8', 'utf8mb3', 'utf8mb4' ), true ) ) {
			return 'utf8';
		}
		$db     = $this->db;
		$maxlen = $db->get_var( $db->prepare( 'SELECT MAXLEN FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = %s', $charset ) );
		if ( '1' === (string) $maxlen ) {
			return 'bytes';
		}
		/* translators: 1: table name, 2: column name, 3: character set such as "sjis". */
		throw new DatabaseFailure( sprintf( function_exists( '__' ) ? __( 'A value in the column %2$s of the table %1$s is too large to save in one piece, and its character set %3$s cannot be saved in parts, so the backup stopped. Nothing was skipped.', 'stagebridge' ) : 'A value in the column %2$s of the table %1$s is too large to save in one piece, and its character set %3$s cannot be saved in parts, so the backup stopped. Nothing was skipped.', $table, $column, $charset ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
	}

	/**
	 * Bytes of one slice of a big value: half of max_allowed_packet, at most one content block.
	 */
	public function slice_bytes(): int {
		return max( 1024, min( self::LARGE_SLICE_MAX, intdiv( $this->packet(), 2 ) ) );
	}

	/**
	 * Bytes of a big value appended in one statement, whose hexadecimal form stays below max_allowed_packet.
	 */
	public function append_bytes(): int {
		return max( 1024, min( self::LARGE_APPEND_MAX, intdiv( \StageBridge\Staging\Cloning\DatabaseCloner::statement_limit( $this->packet() ) - 8192, 2 ) ) );
	}

	/**
	 * One byte range of a stored value with the value's length, read in one statement.
	 *
	 * The range is cut from the stored bytes (CONVERT ... USING binary), so a
	 * multibyte character may be split here and the bytes round trip exactly
	 * whatever the connection character set is. The length comes from the same
	 * statement, a cheap early sign of a change; the captured bytes themselves
	 * are proven against the stored value by large_fold().
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param string              $column     Column.
	 * @param int                 $offset     Byte offset, from zero.
	 * @param int                 $length     Bytes, at most slice_bytes().
	 * @return array{bytes:string,length:int|null}|null Null when the row is gone.
	 * @throws \RuntimeException When the range cannot be read.
	 */
	public function large_slice( string $table, array $definition, array $key, string $column, int $offset, int $length ): ?array {
		\StageBridge\Storage\Packs\Format::check( $offset >= 0 && $length > 0 && $length <= $this->slice_bytes() );
		$db  = $this->db;
		$row = $db->get_row( $db->prepare( 'SELECT SUBSTRING(CONVERT(%i USING binary), %d, %d) AS b, OCTET_LENGTH(%i) AS l FROM %i WHERE ', $column, $offset + 1, $length, $column, $this->source( $table ) ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'bytes'  => (string) $row['b'],
			'length' => null === $row['l'] ? null : (int) $row['l'],
		);
	}

	/**
	 * Length and CRC32 of a big value: the cheap signature the pack writer rechecks around its copy.
	 *
	 * CRC32 is linear, so a change can be made to keep it on purpose. It only
	 * stops a capture early; large_fold() is what proves the captured bytes.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param string              $column     Column.
	 * @return array{length:int|null,crc:string|null}|null Null when the row is gone.
	 * @throws \RuntimeException When it cannot be read.
	 */
	public function large_signature( string $table, array $definition, array $key, string $column ): ?array {
		$db  = $this->db;
		$row = $db->get_row( $db->prepare( 'SELECT OCTET_LENGTH(%i) AS l, CRC32(%i) AS c FROM %i WHERE ', $column, $column, $this->source( $table ) ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'length' => null === $row['l'] ? null : (int) $row['l'],
			'crc'    => null === $row['c'] ? null : (string) $row['c'],
		);
	}

	/**
	 * SQL of the block fold of a value: MD5 over the raw MD5 digests of its content blocks.
	 *
	 * The caller computes the same fold over the bytes it captured, one
	 * native md5() per block (fold()). Computed by the server in one
	 * statement, it proves those bytes are the value as stored at that moment.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $column     Column.
	 * @param int                 $length     Captured length, which sets the number of blocks.
	 */
	private function fold_sql( array $definition, string $column, int $length ): string {
		$db     = $this->db;
		$value  = 'binary' === ( $definition['types'][ $column ] ?? '' ) ? $db->prepare( '%i', $column ) : $db->prepare( 'CONVERT(%i USING binary)', $column );
		$blocks = array();
		for ( $offset = 0; $offset < $length; $offset += \StageBridge\Storage\Packs\Format::PACK_CONTENT_BLOCK_BYTES ) {
			$blocks[] = 'UNHEX(MD5(SUBSTRING(' . $value . $db->prepare( ', %d, %d', $offset + 1, \StageBridge\Storage\Packs\Format::PACK_CONTENT_BLOCK_BYTES ) . ')))';
		}
		return 'MD5(CONCAT(' . ( array() === $blocks ? "''" : implode( ', ', $blocks ) ) . '))';
	}

	/**
	 * SQL of the content identity of a value, as BlockDigest works it out over the same bytes.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 * @param string              $column     Column.
	 * @param int                 $length     Length, which sets the number of blocks.
	 */
	private function digest_sql( array $definition, string $column, int $length ): string {
		$db    = $this->db;
		$value = 'binary' === ( $definition['types'][ $column ] ?? '' ) ? $db->prepare( '%i', $column ) : $db->prepare( 'CONVERT(%i USING binary)', $column );
		if ( \StageBridge\Storage\Packs\Format::HASH_SCHEME_BLOCKS !== \StageBridge\Storage\Packs\Format::hash_scheme( $length ) ) {
			return 'SHA2(' . $value . ', 256)';
		}
		$blocks = array();
		for ( $offset = 0; $offset < $length; $offset += \StageBridge\Storage\Packs\Format::PACK_CONTENT_BLOCK_BYTES ) {
			$blocks[] = 'UNHEX(SHA2(SUBSTRING(' . $value . $db->prepare( ', %d, %d', $offset + 1, \StageBridge\Storage\Packs\Format::PACK_CONTENT_BLOCK_BYTES ) . '), 256))';
		}
		return 'SHA2(CONCAT(' . implode( ', ', $blocks ) . '), 256)';
	}

	/**
	 * The block fold of captured bytes, from the hex MD5 of each content block in order.
	 *
	 * @param string $md5s Concatenated lowercase hex MD5 digests of the blocks.
	 */
	public static function fold( string $md5s ): string {
		return md5( (string) hex2bin( $md5s ) );
	}

	/**
	 * Length and block fold of a big value as stored now, in one statement.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param string              $column     Column.
	 * @param int                 $length     Captured length.
	 * @return array{length:int|null,fold:string|null}|null Null when the row is gone.
	 * @throws \RuntimeException When it cannot be read.
	 */
	public function large_fold( string $table, array $definition, array $key, string $column, int $length ): ?array {
		$db  = $this->db;
		$row = $db->get_row( 'SELECT ' . $this->fold_sql( $definition, $column, $length ) . $db->prepare( ' AS f, OCTET_LENGTH(%i) AS l FROM %i WHERE ', $column, $this->source( $table ) ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'length' => null === $row['l'] ? null : (int) $row['l'],
			'fold'   => null === $row['f'] ? null : strtolower( (string) $row['f'] ),
		);
	}

	/**
	 * The inline columns of a big row and the signature of its big values, read in one statement.
	 *
	 * The inline values are guarded by the bound of the inline form with its
	 * references in this same SELECT, as for any row. The length, block fold
	 * and MD5 of every big value come from the same statement, so the caller
	 * can prove the bytes it captured are this very row version.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param array<string,int>   $large      Captured length of each column saved in parts.
	 * @return array{row:array<string,mixed>|null,values:array<string,array{length:int|null,fold:string|null,md5:string|null}>}|null Null when the row is gone; row is null when the inline form no longer fits.
	 * @throws \RuntimeException When the row cannot be read.
	 */
	public function large_seal( string $table, array $definition, array $key, array $large ): ?array {
		$db      = $this->db;
		$lengths = $large;
		$large   = array_keys( $lengths );
		$inline  = array_values( array_diff( $definition['columns'], $large ) );
		$bound   = $this->bound( $inline, $large );
		$ceiling = self::inline_ceiling( $table );
		$select  = array( $bound . ' AS __stagebridge_encoded_bound' );
		foreach ( $inline as $column ) {
			$select[] = $db->prepare( 'CASE WHEN ' . $bound . ' <= %d THEN ', $ceiling ) . $this->value_sql( $definition, $column ) . $db->prepare( ' ELSE NULL END AS %i', $column ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Bound consists only of prepared expressions.
		}
		foreach ( $large as $index => $column ) {
			$select[] = $db->prepare( 'OCTET_LENGTH(%i) AS %i, ', $column, '__stagebridge_l' . $index ) . $this->fold_sql( $definition, $column, $lengths[ $column ] ) . $db->prepare( ' AS %i, MD5(%i) AS %i', '__stagebridge_c' . $index, $column, '__stagebridge_m' . $index );
		}
		$row = $db->get_row( 'SELECT ' . implode( ', ', $select ) . $db->prepare( ' FROM %i WHERE ', $this->source( $table ) ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$values = array();
		foreach ( $large as $index => $column ) {
			$values[ $column ] = array(
				'length' => null === $row[ '__stagebridge_l' . $index ] ? null : (int) $row[ '__stagebridge_l' . $index ],
				'fold'   => null === $row[ '__stagebridge_c' . $index ] ? null : strtolower( (string) $row[ '__stagebridge_c' . $index ] ),
				'md5'    => null === $row[ '__stagebridge_m' . $index ] ? null : strtolower( (string) $row[ '__stagebridge_m' . $index ] ),
			);
			unset( $row[ '__stagebridge_l' . $index ], $row[ '__stagebridge_c' . $index ], $row[ '__stagebridge_m' . $index ] );
		}
		$fits = (float) $row['__stagebridge_encoded_bound'] <= $ceiling;
		unset( $row['__stagebridge_encoded_bound'] );
		return array(
			'row'    => $fits ? self::encode_row( $definition, $row ) : null,
			'values' => $values,
		);
	}

	/**
	 * Content identity (BlockDigest) of big values of the row with this key, as the server works it out.
	 *
	 * @param string              $table      Exact source table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param array<string,int>   $large      Length of each column asked for.
	 * @return array<string,string>
	 * @throws \RuntimeException When the server gave no checksum for one of them, or its length is another one.
	 */
	public function large_hashes( string $table, array $definition, array $key, array $large ): array {
		$db      = $this->db;
		$select  = array();
		$columns = array_map( 'strval', array_keys( $large ) );
		foreach ( $columns as $column ) {
			$select[] = $db->prepare( 'OCTET_LENGTH(%i), ', $column ) . $this->digest_sql( $definition, $column, (int) $large[ $column ] );
		}
		$row = array() === $select ? array() : $db->get_row( 'SELECT ' . implode( ', ', $select ) . $db->prepare( ' FROM %i WHERE ', $this->source( $table ) ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		$out = array();
		foreach ( $columns as $index => $column ) {
			$hash = is_array( $row ) && '' === $db->last_error && (string) $large[ $column ] === (string) $row[ 2 * $index ] ? strtolower( (string) $row[ 2 * $index + 1 ] ) : '';
			if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $hash ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'The admitted table rows cannot be read.', 'stagebridge' ) : 'The admitted table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
			}
			$out[ $column ] = $hash;
		}
		return $out;
	}

	/**
	 * Length and MD5 of one value of the row with this key, or null when the row is gone.
	 *
	 * @param string              $table      Exact table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param string              $column     Column.
	 * @return array{length:int|null,md5:string|null}|null
	 * @throws DatabaseFailure When the value cannot be read.
	 */
	public function value_state( string $table, array $definition, array $key, string $column ): ?array {
		$db  = $this->db;
		$row = $db->get_row( $db->prepare( 'SELECT OCTET_LENGTH(%i) AS l, MD5(%i) AS m FROM %i WHERE ', $column, $column, $table ) . $this->match( $definition, $key ) . ' LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new DatabaseFailure( function_exists( '__' ) ? __( 'A restored value could not be read back.', 'stagebridge' ) : 'A restored value could not be read back.', DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'length' => null === $row['l'] ? null : (int) $row['l'],
			'md5'    => null === $row['m'] ? null : strtolower( (string) $row['m'] ),
		);
	}

	/**
	 * Length of one value of the row with this key, or null when the row or value is missing.
	 *
	 * @param string              $table      Exact table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param string              $column     Column.
	 * @throws DatabaseFailure When the length cannot be read.
	 */
	public function value_length( string $table, array $definition, array $key, string $column ): ?int {
		$db     = $this->db;
		$length = $db->get_var( $db->prepare( 'SELECT OCTET_LENGTH(%i) FROM %i WHERE ', $column, $table ) . $this->match( $definition, $key ) . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		if ( '' !== $db->last_error ) {
			throw new DatabaseFailure( function_exists( '__' ) ? __( 'A restored value could not be read back.', 'stagebridge' ) : 'A restored value could not be read back.', DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return null === $length ? null : (int) $length;
	}

	/**
	 * Append bytes to one value of the row with this key, in one statement.
	 *
	 * The bytes are sent as hexadecimal, so the statement holds no text the
	 * connection character set could change. A character column only ever
	 * receives whole characters (see cut()), so every step stores valid text.
	 *
	 * @param string              $table      Exact replacement table.
	 * @param array<string,mixed> $definition Table definition.
	 * @param array<int,mixed>    $key        Row key in its position form.
	 * @param string              $column     Column.
	 * @param string              $bytes      At most append_bytes().
	 * @throws DatabaseFailure When the server refuses the statement.
	 */
	public function append_value( string $table, array $definition, array $key, string $column, string $bytes ): void {
		// Only a replacement working table being filled, never a retired copy or a live table.
		\StageBridge\Storage\Packs\Format::check( '' !== $bytes && strlen( $bytes ) <= $this->append_bytes() && 1 === preg_match( '/^' . preg_quote( $this->prefix . self::REPLACEMENT, '/' ) . '[0-9a-f]{12}$/D', $table ) );
		$db = $this->db;
		// The statement holds part of a value, so a failure never goes to the server's error log, as in insert().
		$previous = $db->suppress_errors( true );
		try {
			$changed = $db->query( $db->prepare( 'UPDATE %i SET %i = CONCAT(%i, UNHEX(%s)) WHERE ', $table, $column, $column, bin2hex( $bytes ) ) . $this->match( $definition, $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared expressions only.
		} finally {
			$db->suppress_errors( $previous );
		}
		if ( 1 !== $changed ) {
			throw new DatabaseFailure( function_exists( '__' ) ? __( 'A large value could not be written back.', 'stagebridge' ) : 'A large value could not be written back.', DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * The server's max_allowed_packet, read once per request: the largest value CONCAT can build.
	 */
	public function packet(): int {
		if ( null === $this->packet ) {
			$packet       = (int) $this->db->get_var( 'SELECT @@max_allowed_packet' );
			$this->packet = $packet > 0 ? $packet : 1048576;
		}
		return $this->packet;
	}

	/**
	 * The next table of the site after a name, in byte order; ownership is checked before describing it.
	 *
	 * Read with SHOW FULL TABLES, which lists only this database. A query on
	 * information_schema.TABLES that compares two of its rows makes MySQL and
	 * MariaDB scan every database on the server for each table, which takes
	 * minutes on a shared database server (browser test 2026-11-17).
	 *
	 * @param string $after Last discovered name.
	 * @throws \RuntimeException When the bounded operation cannot continue safely.
	 */
	public function next_table( string $after ): ?string {
		$tables = $this->tables();
		foreach ( $tables as $table ) {
			if ( strcmp( $table, $after ) > 0 ) {
				return $table;
			}
		}
		return null;
	}

	/**
	 * Create an empty table from a stored definition under another name.
	 *
	 * Foreign key constraint names are unique per database, and the live
	 * table still holds the stored ones, so each constraint gets a name of
	 * its own here (see working_constraint()). A key pointing at another
	 * table being restored points at that table's replacement, which the
	 * swap renames to the final name, carrying the key along. Foreign key
	 * checks are off while the table is made, so a table can be made before
	 * the table it points at.
	 *
	 * @param string   $definition CREATE TABLE statement of the original table.
	 * @param string   $original   Original table name in the statement.
	 * @param string   $table      Name to create.
	 * @param string[] $restored   Site tables restored together, whose replacements keys must point at.
	 * @param string   $operation Operation ID of the restore, so working constraint names never repeat across restores.
	 * @throws \RuntimeException When the definition does not belong to the table or cannot be run.
	 */
	public function create_from( string $definition, string $original, string $table, array $restored = array(), string $operation = '' ): void {
		$head = 'CREATE TABLE `' . $original . '`';
		if ( 0 !== strpos( $definition, $head ) || ! $this->owns( $original ) || ! $this->owns_shadow( $table ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The stored table definition does not match its table.', 'stagebridge' ) : 'The stored table definition does not match its table.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$db   = $this->db;
		$body = (string) preg_replace_callback(
			self::FOREIGN_KEY,
			function ( array $m ) use ( $original, $restored, $operation ): string {
				$head = 'CONSTRAINT ' . self::quote( self::working_constraint( $original, str_replace( '``', '`', $m[1] ), $operation ) ) . ' FOREIGN KEY ' . $m[2] . ' REFERENCES ';
				if ( '' !== $m[3] ) {
					// A table of another database is never restored: the key points at it as before.
					return $head . $m[3] . '`' . $m[4] . '` ' . $m[5];
				}
				$referenced = str_replace( '``', '`', $m[4] );
				// The restored entry's own spelling names its working table, as it was made from it.
				foreach ( $restored as $entry ) {
					if ( $this->name_key( (string) $entry ) === $this->name_key( $referenced ) && $this->owns( (string) $entry ) ) {
						list( $referenced ) = $this->working_names( (string) $entry );
						break;
					}
				}
				return $head . self::quote( $referenced ) . ' ' . $m[5];
			},
			substr( $definition, strlen( $head ) )
		);
		if ( array() !== CheckRules::of( $body ) && CheckRules::named_by_database( $db ) ) {
			// Live still holds these names too, as for foreign keys.
			$body = CheckRules::rename(
				$body,
				static function ( string $name ) use ( $original, $operation ): string {
					return self::working_constraint( $original, $name, $operation );
				}
			);
		}
		$this->without_foreign_key_checks(
			function () use ( $db, $table, $body ): void {
				$db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
				$sql = $db->prepare( 'CREATE TABLE %i', $table ) . $body;
				if ( false === $db->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The definition was read by SHOW CREATE TABLE and checked to start with this table; constraint and table names are quoted.
					throw new DatabaseFailure( function_exists( '__' ) ? __( 'The table could not be created.', 'stagebridge' ) : 'The table could not be created.', DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
			}
		);
	}

	/**
	 * Give a restored table back the foreign key constraint names of its
	 * stored definition, once the swap is done and the retired tables that
	 * held those names are dropped. A key that already carries its stored
	 * name is left alone, so this can run again. A key found under neither
	 * name is a failure: it is never left silently under another name.
	 *
	 * @param string $definition CREATE TABLE statement of the original table.
	 * @param string $table      Restored table, named as in the statement.
	 * @param string $operation  Operation ID of the restore, as given to create_from().
	 * @throws DatabaseFailure When a key is missing or cannot be renamed.
	 * @throws \RuntimeException When the definition does not belong to the table.
	 */
	public function restore_constraints( string $definition, string $table, string $operation = '' ): void {
		$head = 'CREATE TABLE `' . $table . '`';
		if ( 0 !== strpos( $definition, $head ) || ! $this->owns( $table ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The stored table definition does not match its table.', 'stagebridge' ) : 'The stored table definition does not match its table.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$this->restore_checks( $definition, $table, $operation );
		if ( 0 === preg_match_all( self::FOREIGN_KEY, $definition, $matches, PREG_SET_ORDER ) ) {
			return;
		}
		$db      = $this->db;
		$current = $this->constraint_names( $table, 'FOREIGN KEY' );
		foreach ( $matches as $m ) {
			$name    = str_replace( '``', '`', $m[1] );
			$working = self::working_constraint( $table, $name, $operation );
			if ( $this->has_name( $current, $name ) ) {
				continue;
			}
			if ( ! $this->has_name( $current, $working ) ) {
				throw new DatabaseFailure( function_exists( '__' ) ? __( 'A foreign key of a restored table is missing.', 'stagebridge' ) : 'A foreign key of a restored table is missing.', $table . ': ' . $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$sql = $db->prepare( 'ALTER TABLE %i DROP FOREIGN KEY %i, ADD CONSTRAINT %i FOREIGN KEY ', $table, $working, $name ) . $m[2] . ' REFERENCES ' . $m[3] . $db->prepare( '%i ', str_replace( '``', '`', $m[4] ) ) . $m[5];
			$this->without_foreign_key_checks(
				static function () use ( $db, $sql ): void {
					if ( false === $db->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Names are placeholders; column lists and options come from the stored SHOW CREATE TABLE statement checked above.
						throw new DatabaseFailure( function_exists( '__' ) ? __( 'A foreign key could not be given back its name.', 'stagebridge' ) : 'A foreign key could not be given back its name.', DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
					}
				}
			);
		}
	}

	/**
	 * Tables outside a set that point at a table of the set through a
	 * foreign key, sorted. A swap renames the tables of the set, and the
	 * server moves such a key along with the renamed table, so after the
	 * retired copy is dropped the key would point at nothing. StageBridge's
	 * own working tables are left out (see drop_leftover_copies()). A table
	 * of another database is named with its database.
	 *
	 * @param string[] $tables Site tables to be replaced.
	 * @return list<string>
	 */
	public function outside_references( array $tables ): array {
		$out = array();
		foreach ( $this->referencing( $tables ) as $child => $here ) {
			if ( ! $here || ! $this->owns_working( $child ) ) {
				$out[] = $child;
			}
		}
		return $out;
	}

	/**
	 * Drop StageBridge's own working tables of this site that point at a
	 * table of a set: a plugin table copy (stagebridge_tmp_) or a restore
	 * working table left by a job that stopped. A swap of the set would
	 * leave their keys pointing at nothing. No job that could use them runs
	 * while a restore is open: a restore does not start while a push or pull
	 * runs, and a push or pull does not start while a restore is open; a
	 * push or pull that resumes later copies a missing table again.
	 *
	 * @param string[] $tables Site tables to be replaced.
	 * @return list<string> Dropped tables.
	 */
	public function drop_leftover_copies( array $tables ): array {
		$db      = $this->db;
		$dropped = array();
		$own     = array();
		foreach ( $tables as $table ) {
			foreach ( $this->working_names( (string) $table ) as $name ) {
				$own[ $this->name_key( $name ) ] = true;
			}
		}
		foreach ( $this->referencing( $tables ) as $child => $here ) {
			// The restore's own working tables are never dropped here.
			if ( ! $here || ! $this->owns_working( $child ) || isset( $own[ $this->name_key( $child ) ] ) ) {
				continue;
			}
			$this->without_foreign_key_checks(
				static function () use ( $db, $child ): void {
					$db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $child ) );
				}
			);
			$dropped[] = $child;
		}
		return $dropped;
	}

	/**
	 * Tables outside a set that point at a table of the set, sorted, each
	 * with whether it is in this database. One of another database is
	 * named with its database.
	 *
	 * @param string[] $tables Site tables.
	 * @return array<string, bool>
	 */
	private function referencing( array $tables ): array {
		$db  = $this->db;
		$set = array();
		foreach ( $tables as $table ) {
			$set[ $this->name_key( (string) $table ) ] = true;
		}
		$rows = $db->get_results( 'SELECT CONSTRAINT_SCHEMA = DATABASE() AS here, CONSTRAINT_SCHEMA, TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA = DATABASE()', ARRAY_A );
		$this->answered();
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $set[ $this->name_key( (string) $row['REFERENCED_TABLE_NAME'] ) ] ) ) {
				continue;
			}
			$child = (string) $row['TABLE_NAME'];
			if ( '1' === (string) $row['here'] ) {
				if ( ! isset( $set[ $this->name_key( $child ) ] ) ) {
					$out[ $child ] = true;
				}
				continue;
			}
			$out[ (string) $row['CONSTRAINT_SCHEMA'] . '.' . $child ] = false;
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Whether a name is one of StageBridge's working tables for this site:
	 * a restore working table or a plugin table copy.
	 *
	 * @param string $table Table name.
	 */
	private function owns_working( string $table ): bool {
		return $this->owns_shadow( $table )
			|| 1 === preg_match( '/^' . preg_quote( $this->prefix . \StageBridge\Deploy\PluginTables::TEMPORARY, '/' ) . '[0-9a-f]{12}$/', $table );
	}

	/**
	 * Give a restored table back the names of its CHECK rules, as restore_constraints() does for keys.
	 *
	 * @param string $definition CREATE TABLE statement of the original table.
	 * @param string $table      Restored table.
	 * @param string $operation  Operation ID of the restore.
	 * @throws DatabaseFailure When a rule cannot be renamed.
	 */
	private function restore_checks( string $definition, string $table, string $operation ): void {
		$rules = CheckRules::of( $definition );
		$db    = $this->db;
		if ( array() === $rules || ! CheckRules::named_by_database( $db ) ) {
			return;
		}
		$current = $this->constraint_names( $table, 'CHECK' );
		foreach ( $rules as $name => $rule ) {
			$working = self::working_constraint( $table, (string) $name, $operation );
			if ( ! $this->has_name( $current, $working ) ) {
				continue;
			}
			$sql = $db->prepare( 'ALTER TABLE %i DROP CHECK %i, ADD CONSTRAINT %i ', $table, $working, (string) $name ) . $rule;
			if ( false === $db->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Names are placeholders; the rule comes from the stored SHOW CREATE TABLE statement checked by the caller.
				throw new DatabaseFailure( function_exists( '__' ) ? __( 'A CHECK rule of a restored table could not be given back its name.', 'stagebridge' ) : 'A CHECK rule of a restored table could not be given back its name.', DbError::of( $db ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
	}

	/**
	 * Constraint names of a table.
	 *
	 * @param string $table Table name.
	 * @param string $type  FOREIGN KEY or CHECK.
	 * @return list<string>
	 */
	private function constraint_names( string $table, string $type ): array {
		$db    = $this->db;
		$where = $this->ignores_case() ? 'LOWER(TABLE_NAME) = LOWER(%s)' : 'TABLE_NAME = %s';
		$names = $db->get_col( $db->prepare( 'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND ' . $where . ' AND CONSTRAINT_TYPE = %s', $table, $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- One of two fixed conditions.
		$this->answered();
		return array_map( 'strval', (array) $names );
	}

	/**
	 * Whether a name is in a list, ignoring case where the server does.
	 *
	 * @param string[] $names Names.
	 * @param string   $name  Name.
	 */
	private function has_name( array $names, string $name ): bool {
		foreach ( $names as $candidate ) {
			if ( $candidate === $name || ( $this->ignores_case() && 0 === strcasecmp( $candidate, $name ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A table name as the server compares it.
	 *
	 * @param string $name Table name.
	 */
	public function name_key( string $name ): string {
		return $this->ignores_case() ? strtolower( $name ) : $name;
	}

	/**
	 * Whether the server stores and compares table names without case (lower_case_table_names is not 0).
	 */
	private function ignores_case(): bool {
		if ( null === $this->ignores_case ) {
			$setting = (string) $this->db->get_var( 'SELECT @@lower_case_table_names' );
			$this->answered();
			$this->ignores_case = '0' !== $setting;
		}
		return $this->ignores_case;
	}

	/**
	 * Name a foreign key constraint of a site table carries while its table is a replacement.
	 *
	 * Unique per restore, table and constraint, so a name a failed restore
	 * left behind never blocks a later one, and never starting with a table
	 * name, so the server never renames it along with its table.
	 *
	 * @param string $table     Site table.
	 * @param string $name      Stored constraint name.
	 * @param string $operation Operation ID of the restore.
	 */
	public static function working_constraint( string $table, string $name, string $operation = '' ): string {
		return substr( 'sbr' . substr( hash( 'sha256', $operation . "\n" . $table . "\n" . $name ), 0, 12 ) . '_' . $name, 0, 64 );
	}

	/**
	 * Run some work with foreign key checks off on this connection only, then put the setting back.
	 *
	 * Replacement tables are filled table by table, so a row can arrive
	 * before the row it points at, and retired tables are dropped in any
	 * order. The tables are whole once the swap is done.
	 *
	 * @param callable $work Work.
	 * @phpstan-param callable(): void $work
	 */
	public function without_foreign_key_checks( callable $work ): void {
		$db       = $this->db;
		$previous = (string) $db->get_var( 'SELECT @@SESSION.foreign_key_checks' );
		if ( '0' !== $previous ) {
			$db->query( 'SET SESSION foreign_key_checks = 0' );
		}
		try {
			$work();
		} finally {
			if ( '0' !== $previous ) {
				$db->query( 'SET SESSION foreign_key_checks = 1' );
			}
		}
	}

	/**
	 * A name as a quoted identifier.
	 *
	 * @param string $name Name.
	 */
	private static function quote( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Insert encoded rows.
	 *
	 * @param string                                                        $table Table name.
	 * @param list<array<string, string|array{x: string, t?: string}|null>> $rows  Rows from rows().
	 * @param bool                                                          $later_wins Whether a repeated unique key takes the values of this row (ON DUPLICATE KEY UPDATE).
	 * @param ColumnKinds|null                                              $kinds The table's columns that need care, read when not given.
	 * @throws \RuntimeException When the rows do not have the same columns.
	 * @throws DatabaseFailure When the server refuses the rows.
	 */
	public function insert( string $table, array $rows, bool $later_wins = false, ?ColumnKinds $kinds = null ): void {
		if ( array() === $rows ) {
			return;
		}
		$db      = $this->db;
		$kinds   = $kinds ?? $this->definition( $table )['kinds'];
		$stored  = array_keys( $rows[0] );
		$columns = array();
		foreach ( $stored as $column ) {
			if ( ! $kinds->is_computed( (string) $column ) ) {
				$columns[] = $column;
			}
		}
		$values = array();
		$args   = array( $table );
		foreach ( $columns as $column ) {
			$args[] = $column;
		}
		foreach ( $rows as $row ) {
			if ( array_keys( $row ) !== $stored ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'The stored rows do not have the same columns.', 'stagebridge' ) : 'The stored rows do not have the same columns.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$cells = array();
			foreach ( $columns as $column ) {
				$value = $row[ $column ];
				if ( null === $value ) {
					$cells[] = 'NULL';
					continue;
				}
				if ( is_array( $value ) ) {
					$cell = isset( $value['t'] ) ? $kinds->cell( (string) $column, '@' . (string) $value['t'], $args ) : null;
				} else {
					$cell = $kinds->cell( (string) $column, (string) $value, $args );
				}
				if ( null !== $cell ) {
					$cells[] = $cell;
					continue;
				}
				$args[] = bin2hex( is_array( $value ) ? (string) hex2bin( (string) $value['x'] ) : (string) $value );
				// Text of a type that is not a character column: bytes that are not UTF-8 came in the character set of the connection.
				$charset = is_array( $value ) ? (string) $db->charset : 'utf8mb4';
				if ( ColumnKinds::TEXT === $kinds->kind( (string) $column ) && 1 === preg_match( '/^[a-z0-9]+$/D', $charset ) ) {
					$args[]  = $charset;
					$cells[] = 'CONVERT(UNHEX(%s) USING %i)';
				} else {
					$cells[] = 'UNHEX(%s)';
				}
			}
			$values[] = '(' . implode( ', ', $cells ) . ')';
		}

		$sql = 'INSERT INTO %i (' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . implode( ', ', $values );
		if ( $later_wins ) {
			// A repeated key (primary or any other unique key) takes the values of the later row.
			foreach ( $columns as $column ) {
				$args[] = $column;
				$args[] = $column;
			}
			$sql .= ' ON DUPLICATE KEY UPDATE ' . implode( ', ', array_fill( 0, count( $columns ), '%i = VALUES(%i)' ) );
		}
		// The statement is full of row data: wpdb must not print or log it when the server refuses it.
		$previous = $db->suppress_errors( true );
		$result   = false;
		$error    = '';
		$code     = 0;
		$text     = '';
		try {
			$kinds->write(
				$db,
				$rows,
				static function () use ( $db, $sql, $args, &$result, &$error, &$code, &$text ): void {
					$result = $db->query( $db->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only.
					$error  = false === $result ? DbError::of( $db ) : '';
					$code   = false === $result ? DbError::code( $db ) : 0;
					$text   = false === $result ? (string) $db->last_error : '';
				}
			);
		} finally {
			$db->suppress_errors( $previous );
		}
		if ( false === $result ) {
			throw new DatabaseFailure( function_exists( '__' ) ? __( 'The rows could not be written.', 'stagebridge' ) : 'The rows could not be written.', 'Table ' . $table . ' (' . count( $rows ) . ' rows). ' . $error, $code, self::is_size_error( $code, $text ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown; the error is cleaned of values.
		}
	}

	/**
	 * Whether a server refusal is about the size of the statement, so a smaller one may pass.
	 *
	 * Only too large a packet (1153), a connection closed by a packet over the limit (2006) and
	 * a result over the limit (1301). A lock wait, a deadlock, a full disk or a dropped
	 * connection of another kind are not cured by fewer rows.
	 *
	 * @param int    $code Server error number, 0 when unknown.
	 * @param string $text Server message.
	 */
	public static function is_size_error( int $code, string $text ): bool {
		return in_array( $code, array( 1153, 2006, 1301 ), true ) || 1 === preg_match( '/max_allowed_packet|packet bigger|server has gone away/i', $text );
	}

	/**
	 * Bytes one INSERT may use: the server's max_allowed_packet less a safe margin and the column list.
	 *
	 * A filter lets a host or a test lower it, never raise it.
	 *
	 * @param int $reserve Bytes of the column list, repeated in every statement.
	 */
	public function insert_budget( int $reserve = 0 ): int {
		$ceiling = max( 1024, $this->packet() - self::INSERT_MARGIN - $reserve );
		$budget  = $ceiling;
		if ( function_exists( 'apply_filters' ) ) {
			$budget = (int) apply_filters( 'stagebridge_insert_budget', $ceiling );
		}
		return max( 1024, min( $ceiling, $budget ) );
	}

	/**
	 * Whether two keys of this table can be equal without being the same bytes: a character key in a collation that is not binary.
	 *
	 * @param array<string,mixed> $definition Table definition.
	 */
	public static function folds_keys( array $definition ): bool {
		foreach ( (array) ( $definition['keys'] ?? array() ) as $key ) {
			if ( 'string' === ( $definition['types'][ $key ] ?? '' ) && 1 !== preg_match( '/_bin$/D', (string) ( $definition['collations'][ $key ] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The rows without an earlier row of an equal key, compared as the server compares: in the column collation.
	 *
	 * Bytes decide first. Where the collation can call different bytes equal ('A' and 'a', or keys
	 * that differ only by trailing spaces under PAD SPACE), the server groups the keys of the
	 * rows itself, so no fold is guessed in PHP. The last row of each key is kept, in order.
	 *
	 * @param array<string,mixed>       $definition Table definition.
	 * @param list<array<string,mixed>> $rows       Rows of one chunk.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the server cannot group the keys.
	 */
	public function distinct_rows( array $definition, array $rows ): array {
		$keys = (array) $definition['keys'];
		$rows = self::without_repeated_keys( $rows, $keys );
		if ( count( $rows ) < 2 || ! self::folds_keys( $definition ) ) {
			return $rows;
		}
		// A key of any other type, such as a date, has one form: its bytes decide.
		foreach ( $keys as $key ) {
			$definition['types'][ $key ] = '' === ( $definition['types'][ $key ] ?? '' ) ? 'binary' : $definition['types'][ $key ];
		}
		$db      = $this->db;
		$selects = array();
		foreach ( $rows as $index => $row ) {
			$cells = array();
			foreach ( $keys as $key ) {
				if ( is_array( $row[ $key ] ?? null ) && isset( $row[ $key ]['t'] ) ) {
					// Two dates that read the same are two keys: the exact time tells them apart.
					$row[ $key ] = array( 'x' => bin2hex( '@' . (string) $row[ $key ]['t'] ) );
				}
			}
			foreach ( $this->key_values( $definition, self::row_key( $definition, $row ) ) as $position => $value ) {
				$cells[] = $value . ' AS k' . $position;
			}
			$selects[] = 'SELECT ' . (int) $index . ' AS i, ' . implode( ', ', $cells );
		}
		$groups = implode(
			', ',
			array_map(
				static function ( int $position ): string {
					return 'k' . $position;
				},
				array_keys( $keys )
			)
		);
		$last   = $db->get_col( 'SELECT MAX(i) FROM (' . implode( ' UNION ALL ', $selects ) . ') AS t GROUP BY ' . $groups ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared key values and integers only.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table rows cannot be read.', 'stagebridge' ) : 'The table rows cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		$keep = array_map( 'intval', $last );
		sort( $keep );
		return array_values( array_intersect_key( $rows, array_flip( $keep ) ) );
	}

	/**
	 * Rows without an earlier row of the same primary key: the last one of a key is kept, in order.
	 *
	 * @param list<array<string,mixed>> $rows Rows of one chunk.
	 * @param string[]                  $keys Primary key columns.
	 * @return list<array<string,mixed>>
	 */
	public static function without_repeated_keys( array $rows, array $keys ): array {
		if ( array() === $keys || count( $rows ) < 2 ) {
			return $rows;
		}
		$last = array();
		foreach ( $rows as $index => $row ) {
			$id = '';
			foreach ( $keys as $key ) {
				$value = $row[ $key ] ?? null;
				$id   .= ( null === $value ? 'N' : bin2hex( is_array( $value ) ? (string) hex2bin( (string) ( $value['x'] ?? '' ) ) : (string) $value ) ) . ( is_array( $value ) && isset( $value['t'] ) ? '@' . $value['t'] : '' ) . ',';
			}
			$last[ $id ] = $index;
		}
		return count( $last ) === count( $rows ) ? $rows : array_values( array_intersect_key( $rows, array_flip( $last ) ) );
	}


	/**
	 * Insert rows in statements bounded by bytes as well as rows, then verify nothing was half written.
	 *
	 * A statement refused for its size is retried in halves down to one row. Any other refusal
	 * fails at once. The caller moves its cursor only after this returns, so a retry of the
	 * whole call stays idempotent: the table must hold exactly the rows counted before, plus
	 * those written here.
	 *
	 * @param string                    $table    Table.
	 * @param list<array<string,mixed>> $rows     Rows with the same columns.
	 * @param int                       $max_rows Most rows of one statement.
	 * @param int                       $loaded   Rows the table held before this call.
	 * @param callable|null             $between  Called before every statement, to respect the request budget.
	 * @param ColumnKinds|null          $kinds    The table's columns that need care, read when not given.
	 * @return int Rows that merged into a row with the same unique key (the later one wins), so the table gained that many fewer.
	 * @phpstan-param (callable(): void)|null $between
	 * @throws DatabaseFailure When a statement is refused for another reason, a single row cannot be written, or a refused statement left rows behind.
	 */
	public function insert_batches( string $table, array $rows, int $max_rows, int $loaded, ?callable $between = null, ?ColumnKinds $kinds = null ): int {
		if ( array() === $rows ) {
			return 0;
		}
		$resolved = 0;
		$reserve  = 0;
		foreach ( array_keys( $rows[0] ) as $column ) {
			$reserve += strlen( (string) $column ) + 4;
		}
		$budget  = $this->insert_budget( $reserve + strlen( $table ) );
		$kinds   = $kinds ?? $this->definition( $table )['kinds'];
		$batch   = array();
		$size    = 0;
		$written = 0;
		$exact   = null;
		foreach ( $rows as $row ) {
			$cost  = self::row_cost( $row ) + $kinds->extra_bytes();
			$time  = $kinds->is_exact( $row );
			$apart = null !== $exact && null !== $time && $exact !== $time;
			if ( array() !== $batch && ( $apart || count( $batch ) >= $max_rows || $size + $cost > $budget ) ) {
				$resolved += $this->insert_halving( $table, $batch, $loaded + $written - $resolved, $between, $kinds );
				$written  += count( $batch );
				$batch     = array();
				$size      = 0;
				$exact     = null;
			}
			$exact   = $time ?? $exact;
			$batch[] = $row;
			$size   += $cost;
		}
		return $resolved + $this->insert_halving( $table, $batch, $loaded + $written - $resolved, $between, $kinds );
	}

	/**
	 * Write one batch, retrying one refused for its size in two halves.
	 *
	 * @param string                    $table   Table.
	 * @param list<array<string,mixed>> $batch   Rows.
	 * @param int                       $before  Rows the table must hold now.
	 * @param callable|null             $between Called before every statement.
	 * @param ColumnKinds               $kinds   The table's columns that need care.
	 * @param bool                      $later_wins Whether a repeated unique key takes the later row.
	 * @return int Rows that merged into an earlier row.
	 * @phpstan-param (callable(): void)|null $between
	 * @throws DatabaseFailure When the batch is refused and cannot be split safely.
	 */
	private function insert_halving( string $table, array $batch, int $before, ?callable $between, ColumnKinds $kinds, bool $later_wins = false ): int {
		if ( null !== $between ) {
			$between();
		}
		try {
			$this->insert( $table, $batch, $later_wins, $kinds );
			// Rows that merged into an earlier one: the rows sent minus the rows the table gained.
			return $later_wins ? count( $batch ) - ( $this->count( $table ) - $before ) : 0;
		} catch ( DatabaseFailure $failure ) {
			if ( ! $later_wins && $failure->duplicate() ) {
				// An old backup can hold one key twice (see FullRestore::database_unit). The later copy
				// was read later, so it wins, for the primary key and for any other unique key. The
				// statement is repeated as an upsert, inside the same size halving: its extra bytes can
				// need smaller statements. Rows a non-transactional engine kept are only rewritten.
				return $this->insert_halving( $table, $batch, $before, $between, $kinds, true );
			}
			if ( ! $failure->size_error() || count( $batch ) < 2 ) {
				throw $failure;
			}
			if ( $this->count( $table ) !== $before ) {
				// A storage engine without transactions kept part of the statement: do not write the rest twice.
				throw $failure;
			}
			$half  = intdiv( count( $batch ), 2 );
			$first = $this->insert_halving( $table, array_slice( $batch, 0, $half ), $before, $between, $kinds, $later_wins );
			return $first + $this->insert_halving( $table, array_slice( $batch, $half ), $before + $half - $first, $between, $kinds, $later_wins );
		}
	}

	/**
	 * Estimated bytes of one row in an INSERT: every byte is sent as two hexadecimal digits inside UNHEX().
	 *
	 * @param array<string,mixed> $row Row: strings, null, or array{x: hexadecimal string}.
	 */
	public static function row_cost( array $row ): int {
		$cost = 8;
		foreach ( $row as $value ) {
			if ( null === $value ) {
				$cost += 6;
				continue;
			}
			$bytes = is_array( $value ) ? intdiv( strlen( (string) $value['x'] ), 2 ) : strlen( (string) $value );
			$cost += 2 * $bytes + 12;
		}
		return $cost;
	}


	/**
	 * Keep some rows of the live table in its replacement: rows matching a
	 * column condition are removed from the replacement and copied over from
	 * the live table. Only the given columns are copied, so leaving out an
	 * auto increment ID gives the copies new IDs.
	 *
	 * @param string   $live    Live table.
	 * @param string   $shadow  Replacement table.
	 * @param string   $column  Column to match.
	 * @param string[] $exact   Values to match exactly.
	 * @param string   $like    Prefix to match, or an empty string for none.
	 * @param string[] $columns Columns to copy.
	 * @throws \RuntimeException When the rows cannot be copied.
	 */
	public function keep_rows( string $live, string $shadow, string $column, array $exact, string $like, array $columns ): void {
		$db    = $this->db;
		$where = array();
		$args  = array();
		foreach ( $exact as $value ) {
			$where[] = '%i = %s';
			$args[]  = $column;
			$args[]  = $value;
		}
		if ( '' !== $like ) {
			$where[] = '%i LIKE %s';
			$args[]  = $column;
			$args[]  = $db->esc_like( $like ) . '%';
		}
		$condition = '(' . implode( ' OR ', $where ) . ')';
		$list      = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );

		$delete = $db->query( $db->prepare( 'DELETE FROM %i WHERE ' . $condition, ...array_merge( array( $shadow ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only.
		$copy   = $db->query( $db->prepare( 'INSERT INTO %i (' . $list . ') SELECT ' . $list . ' FROM %i WHERE ' . $condition, ...array_merge( array( $shadow ), $columns, $columns, array( $live ), $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only.
		if ( false === $delete || false === $copy ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Rows could not be kept.', 'stagebridge' ) : 'Rows could not be kept.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Clear the local key of resource rows of some types whose object is no longer in an objects table.
	 *
	 * Only the local key and the updated time of those rows change. The row, its baseline and its tombstone
	 * stay, so nothing is forgotten and nothing is deleted from the site. One statement, no row is read into PHP.
	 *
	 * @param string   $resources Resources table.
	 * @param string[] $types     Resource types whose local key is an integer ID of the objects table.
	 * @param string   $objects   Objects table, for example the posts table.
	 * @param string   $column    ID column of the objects table.
	 * @param string   $now       UTC datetime to record as the update time.
	 * @return int Rows cleared.
	 * @throws \RuntimeException When the rows cannot be settled.
	 */
	public function clear_missing_keys( string $resources, array $types, string $objects, string $column, string $now ): int {
		if ( array() === $types ) {
			return 0;
		}
		$db = $this->db;
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// The rows are worked through by id range, so a site with very many resources never holds one long lock.
		$bounds = $db->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only generated placeholders are concatenated.
			$db->prepare( "SELECT MIN(id) AS low, MAX(id) AS high FROM %i WHERE resource_type IN ($in) AND local_key <> ''", ...array_merge( array( $resources ), $types ) ),
			ARRAY_A
		);
		$this->answered();
		if ( ! is_array( $bounds ) || null === $bounds['low'] ) {
			return 0;
		}
		$cleared = 0;
		for ( $from = (int) $bounds['low']; $from <= (int) $bounds['high']; $from += self::SETTLE_ROWS ) {
			// Local keys of these types are the digits of an object ID, so the cast reads them whole.
			$n = $db->query( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only generated placeholders are concatenated.
				$db->prepare( "UPDATE %i AS r LEFT JOIN %i AS o ON o.%i = CAST(r.local_key AS UNSIGNED) SET r.local_key = '', r.updated_at = %s WHERE r.id BETWEEN %d AND %d AND r.resource_type IN ($in) AND r.local_key <> '' AND o.%i IS NULL", ...array_merge( array( $resources, $objects, $column, $now, $from, $from + self::SETTLE_ROWS - 1 ), $types, array( $column ) ) )
			);
			if ( false === $n ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Resource rows could not be settled.', 'stagebridge' ) : 'Resource rows could not be settled.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$cleared += (int) $n;
		}
		return $cleared;
	}

	/**
	 * Types of resource rows that hold a local key of digits alone and are none of the given types.
	 *
	 * Asked only when a restore could not learn every type's table (RestoredIdentities), to name the types whose rows
	 * it left as they were. One statement on the resources table, no row is read but the type names.
	 *
	 * @param string   $resources Resources table.
	 * @param string[] $known     Types whose rows were settled.
	 * @param int      $limit     Most types to name.
	 * @return list<string>
	 */
	public function numeric_key_types( string $resources, array $known, int $limit ): array {
		$db    = $this->db;
		$known = array() === $known ? array( '' ) : array_values( $known );
		$in    = implode( ', ', array_fill( 0, count( $known ), '%s' ) );
		$types = $db->get_col( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only generated placeholders are concatenated.
			$db->prepare( "SELECT DISTINCT resource_type FROM %i WHERE local_key REGEXP %s AND resource_type NOT IN ($in) ORDER BY resource_type LIMIT %d", ...array_merge( array( $resources, '^[0-9]+$' ), $known, array( max( 1, $limit ) ) ) )
		);
		return array_map( 'strval', (array) $types );
	}

	/**
	 * Column names of a table.
	 *
	 * @param string $table Table name.
	 * @return list<string>
	 */
	public function columns( string $table ): array {
		$db    = $this->db;
		$names = $db->get_col( $db->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$this->answered();
		return array_map( 'strval', (array) $names );
	}

	/**
	 * One value of the first row matching a column, or null when no row matches.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column to read.
	 * @param string $key    Column to match.
	 * @param string $value  Value to match.
	 */
	public function cell( string $table, string $column, string $key, string $value ): ?string {
		$db   = $this->db;
		$cell = $db->get_var( $db->prepare( 'SELECT %i FROM %i WHERE %i = %s LIMIT 1', $column, $table, $key, $value ) );
		$this->answered();
		return null === $cell ? null : (string) $cell;
	}

	/**
	 * Swap tables in one atomic RENAME TABLE statement.
	 *
	 * @param array<string, string> $renames New name keyed by current name, in order.
	 * @throws \RuntimeException When the rename fails. Nothing was renamed then.
	 */
	public function rename( array $renames ): void {
		if ( array() === $renames ) {
			return;
		}
		$db    = $this->db;
		$parts = array();
		$args  = array();
		foreach ( $renames as $from => $to ) {
			if ( ( ! $this->owns( (string) $from ) && ! $this->owns_shadow( (string) $from ) ) || ( ! $this->owns( $to ) && ! $this->owns_shadow( $to ) ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Only the site tables can be renamed.', 'stagebridge' ) : 'Only the site tables can be renamed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$parts[] = '%i TO %i';
			$args[]  = (string) $from;
			$args[]  = $to;
		}
		if ( false === $db->query( $db->prepare( 'RENAME TABLE ' . implode( ', ', $parts ), ...$args ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders only.
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The tables could not be swapped.', 'stagebridge' ) : 'The tables could not be swapped.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Drop a replacement or retired table StageBridge created.
	 *
	 * @param string $table Table name.
	 * @throws \RuntimeException When the table is not one of StageBridge's working tables.
	 */
	public function drop_working( string $table ): void {
		if ( ! $this->owns_shadow( $table ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Only StageBridge working tables are dropped.', 'stagebridge' ) : 'Only StageBridge working tables are dropped.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		$db = $this->db;
		$this->without_foreign_key_checks(
			static function () use ( $db, $table ): void {
				$db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		);
	}

	/**
	 * Working table names of a site table: its replacement and its retired copy.
	 *
	 * @param string $table Site table.
	 * @return array{string, string} Replacement, then retired.
	 */
	public function working_names( string $table ): array {
		$hash = substr( hash( 'sha256', $table ), 0, 12 );
		return array( $this->prefix . self::REPLACEMENT . $hash, $this->prefix . self::RETIRED . $hash );
	}

	/**
	 * The triggers of the site's tables, for a full restore. See RestorePoints::triggers().
	 *
	 * @param \wpdb  $own       Connection of StageBridge's own tables.
	 * @param string $snapshots StageBridge's snapshots table.
	 */
	public function triggers( \wpdb $own, string $snapshots ): TableTriggers {
		return new TableTriggers( $this->db, $this, $own, $snapshots );
	}

	/**
	 * An option value read straight from the options table, or null.
	 *
	 * @param string $name Option name.
	 */
	public function option( string $name ): ?string {
		$db    = $this->db;
		$value = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->source( $this->prefix . 'options' ), $name ) );
		$this->answered();
		return null === $value ? null : (string) $value;
	}

	/**
	 * Whether a name is one of StageBridge's working tables for this site.
	 *
	 * @param string $table Table name.
	 */
	private function owns_shadow( string $table ): bool {
		return 1 === preg_match( '/^' . preg_quote( $this->prefix, '/' ) . 'stagebridge_r[so]_[0-9a-f]{12}$/', $table );
	}
}
