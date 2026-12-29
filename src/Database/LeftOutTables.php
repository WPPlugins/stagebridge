<?php
/**
 * What of a database a backup or a staging site does not hold, in words.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Finds what a full backup or a new staging site leaves out of the database and says so.
 *
 * A backup that silently misses a table looks whole until the day it is needed. Three things are left out:
 *
 * - names: tables whose name StageBridge cannot read and write safely (LocalDatabase::owns() for a backup,
 *   DatabaseCloner::can_copy() for staging, which only reads them).
 * - sites: tables under a longer prefix with its own options and posts tables (SiteTables). They are taken for
 *   another WordPress site, which can be wrong for a plugin that has two such tables.
 * - views: views and sequences, which are not tables.
 *
 * A longer prefix that also has StageBridge's own table is a staging site of this site, or another site for
 * certain, so it is not named.
 */
final class LeftOutTables {

	/**
	 * Most names kept with a backup, of each kind.
	 */
	private const KEPT = 50;

	/**
	 * Most names in one sentence.
	 */
	private const NAMED = 10;

	/**
	 * Every table, view and sequence of the database: type by name.
	 *
	 * @param \wpdb $db Database.
	 * @return array<string, string>
	 * @throws \RuntimeException When the list cannot be read.
	 */
	public static function read( \wpdb $db ): array {
		$rows = $db->get_results( 'SHOW FULL TABLES', ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The schema as it is now.
		if ( '' !== $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The site tables cannot be discovered.', 'stagebridge' ) : 'The site tables cannot be discovered.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the report consumer.
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row[0] ] = (string) $row[1];
		}
		return $out;
	}

	/**
	 * Tables of the site, whatever their names, without StageBridge's own.
	 *
	 * @param array<string, string> $all    Type by name.
	 * @param string                $prefix Table prefix of the site.
	 * @return list<string>
	 */
	public static function site_tables( array $all, string $prefix ): array {
		$out = array();
		foreach ( SiteTables::of( array_keys( $all, 'BASE TABLE', true ), $prefix ) as $table ) {
			if ( 0 !== strpos( $table, $prefix . 'stagebridge_' ) ) {
				$out[] = $table;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * What is left out.
	 *
	 * @param array<string, string> $all    Type by name.
	 * @param string                $prefix Table prefix of the site.
	 * @param callable              $takes  Whether a table with this name can be copied.
	 * @phpstan-param callable(string): bool $takes
	 * @return array{names: list<string>, name_count: int, views: list<string>, view_count: int, sites: list<array{prefix: string, tables: int}>}
	 */
	public static function find( array $all, string $prefix, callable $takes ): array {
		$tables = array_map( 'strval', array_keys( $all, 'BASE TABLE', true ) );
		$names  = array();
		foreach ( self::site_tables( $all, $prefix ) as $table ) {
			if ( ! $takes( $table ) ) {
				$names[] = self::readable( $table );
			}
		}
		$others = SiteTables::other_prefixes( $tables, $prefix );
		$sites  = array();
		foreach ( $others as $other ) {
			if ( in_array( $other . 'stagebridge_pairs', $tables, true ) || self::under( $other, array_diff( $others, array( $other ) ) ) ) {
				continue;
			}
			$count = 0;
			foreach ( $tables as $table ) {
				$count += 0 === strpos( $table, $other ) ? 1 : 0;
			}
			$sites[] = array(
				'prefix' => self::readable( $other ),
				'tables' => $count,
			);
		}
		$views = array();
		foreach ( $all as $name => $type ) {
			$name = (string) $name;
			if ( 'BASE TABLE' !== $type && 0 === strncmp( $name, $prefix, strlen( $prefix ) ) && ! self::under( $name, $others ) ) {
				$views[] = self::readable( $name );
			}
		}
		sort( $views, SORT_STRING );
		return array(
			'names'      => array_slice( $names, 0, self::KEPT ),
			'name_count' => count( $names ),
			'views'      => array_slice( $views, 0, self::KEPT ),
			'view_count' => count( $views ),
			'sites'      => array_slice( $sites, 0, self::KEPT ),
		);
	}

	/**
	 * Sentences for a full backup, also for one made before this was recorded (none then).
	 *
	 * @param array<string, mixed> $left What find() returned.
	 * @return list<string>
	 */
	public static function backup_notes( array $left ): array {
		$notes = array();
		$count = (int) ( $left['name_count'] ?? 0 );
		if ( $count > 0 ) {
			/* translators: %s: one or more table names. */
			$notes[] = sprintf( _n( 'This table is not in the backup, because its name has letters or signs StageBridge cannot back up safely: %s. If you need it, save it with your host\'s database tool.', 'These tables are not in the backup, because their names have letters or signs StageBridge cannot back up safely: %s. If you need them, save them with your host\'s database tool.', $count, 'stagebridge' ), self::listed( (array) ( $left['names'] ?? array() ), $count ) );
		}
		foreach ( (array) ( $left['sites'] ?? array() ) as $site ) {
			$prefix = (string) ( $site['prefix'] ?? '' );
			$tables = (int) ( $site['tables'] ?? 0 );
			/* translators: 1: number of tables, 2: start of the table names, such as wp_shop_, 3 and 4: two table names. */
			$notes[] = sprintf( _n( '%1$s table whose name starts with %2$s is not in the backup. It looks like part of another WordPress site, because %3$s and %4$s both exist. If a plugin of this site made it, save it with your host\'s database tool.', '%1$s tables whose names start with %2$s are not in the backup. They look like another WordPress site, because %3$s and %4$s both exist. If a plugin of this site made them, save them with your host\'s database tool.', $tables, 'stagebridge' ), number_format_i18n( $tables ), $prefix, $prefix . 'options', $prefix . 'posts' );
		}
		$count = (int) ( $left['view_count'] ?? 0 );
		if ( $count > 0 ) {
			/* translators: %s: one or more names of database views. */
			$notes[] = sprintf( _n( 'This database view or sequence is not in the backup, because StageBridge backs up tables only: %s.', 'These database views or sequences are not in the backup, because StageBridge backs up tables only: %s.', $count, 'stagebridge' ), self::listed( (array) ( $left['views'] ?? array() ), $count ) );
		}
		return $notes;
	}

	/**
	 * Sentences for a new staging site.
	 *
	 * @param array<string, mixed> $left What find() returned.
	 * @return list<string>
	 */
	public static function staging_notes( array $left ): array {
		$notes = array();
		$count = (int) ( $left['name_count'] ?? 0 );
		if ( $count > 0 ) {
			/* translators: %s: one or more table names. */
			$notes[] = sprintf( _n( 'This table was not copied to staging, because its name has letters WordPress cannot use in a query: %s. A plugin that needs it starts without it on staging.', 'These tables were not copied to staging, because their names have letters WordPress cannot use in a query: %s. A plugin that needs them starts without them on staging.', $count, 'stagebridge' ), self::listed( (array) ( $left['names'] ?? array() ), $count ) );
		}
		foreach ( (array) ( $left['sites'] ?? array() ) as $site ) {
			$prefix = (string) ( $site['prefix'] ?? '' );
			$tables = (int) ( $site['tables'] ?? 0 );
			/* translators: 1: number of tables, 2: start of the table names, such as wp_shop_, 3 and 4: two table names. */
			$notes[] = sprintf( _n( '%1$s table whose name starts with %2$s was not copied to staging. It looks like part of another WordPress site, because %3$s and %4$s both exist. If a plugin of this site made it, that plugin starts without it on staging.', '%1$s tables whose names start with %2$s were not copied to staging. They look like another WordPress site, because %3$s and %4$s both exist. If a plugin of this site made them, that plugin starts without them on staging.', $tables, 'stagebridge' ), number_format_i18n( $tables ), $prefix, $prefix . 'options', $prefix . 'posts' );
		}
		$count = (int) ( $left['view_count'] ?? 0 );
		if ( $count > 0 ) {
			/* translators: %s: one or more names of database views. */
			$notes[] = sprintf( _n( 'This database view or sequence was not copied to staging, because StageBridge copies tables only: %s.', 'These database views or sequences were not copied to staging, because StageBridge copies tables only: %s.', $count, 'stagebridge' ), self::listed( (array) ( $left['views'] ?? array() ), $count ) );
		}
		return $notes;
	}

	/**
	 * Sentence for the tables a full restore left as they are, because the backup does not hold them.
	 *
	 * @param string[] $tables Table names, at least one.
	 */
	public static function kept_note( array $tables ): string {
		$count = count( $tables );
		/* translators: %s: one or more table names. */
		return sprintf( _n( 'This table is not in the backup, so the restore left it as it is now: %s. It was probably added after the backup was made.', 'These tables are not in the backup, so the restore left them as they are now: %s. They were probably added after the backup was made.', $count, 'stagebridge' ), self::listed( array_map( array( self::class, 'readable' ), $tables ), $count ) );
	}

	/**
	 * Names in one line, the first ones when there are many.
	 *
	 * @param array<mixed> $names Names.
	 * @param int          $count How many there are in all.
	 */
	private static function listed( array $names, int $count ): string {
		$names = array_slice( array_map( 'strval', $names ), 0, self::NAMED );
		$text  = implode( ', ', $names );
		$more  = $count - count( $names );
		if ( $more <= 0 ) {
			return $text;
		}
		/* translators: 1: comma separated names, 2: how many more there are. */
		return sprintf( _n( '%1$s and %2$s more', '%1$s and %2$s more', $more, 'stagebridge' ), $text, number_format_i18n( $more ) );
	}

	/**
	 * Whether a name starts with one of some prefixes.
	 *
	 * @param string   $name     Name.
	 * @param string[] $prefixes Prefixes.
	 */
	private static function under( string $name, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A name that can be stored as JSON and shown: a connection that is not UTF-8 can return other bytes.
	 *
	 * @param string $name Name.
	 */
	private static function readable( string $name ): string {
		$clean = 1 === preg_match( '//u', $name ) ? preg_replace( '/\p{C}/u', '?', $name ) : preg_replace( '/[^\x20-\x7E]/', '?', $name );
		return (string) $clean;
	}
}
