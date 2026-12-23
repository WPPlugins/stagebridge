<?php
/**
 * Which tables of a database belong to a site.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Tables of the site with a given prefix, without the tables of another
 * install that shares the database under a longer prefix.
 *
 * A database can hold an old or second WordPress install whose prefix starts
 * with this site's prefix, such as wp_sb_1a2b3c_ next to wp_. Its tables start
 * with wp_ too. A longer prefix with its own options table and its own posts
 * table belongs to such an install, so every table under it is left out.
 * Tables of this site whose names only start like that prefix are kept, and so
 * are tables under a longer prefix without both of those (plugin tables such
 * as wp_woocommerce_sessions, wp_e_submissions or a plugin table literally
 * named wp_xyz_options).
 *
 * Restore points and creating staging use this one rule.
 */
final class SiteTables {

	/**
	 * Tables of the site, in the order given.
	 *
	 * @param string[] $tables Every table name in the database.
	 * @param string   $prefix Table prefix of the site.
	 * @return list<string>
	 */
	public static function of( array $tables, string $prefix ): array {
		$tables = array_map( 'strval', $tables );
		$others = self::other_prefixes( $tables, $prefix );
		$kept   = array();
		foreach ( $tables as $table ) {
			if ( ! self::starts_with( $table, $prefix ) ) {
				continue;
			}
			foreach ( $others as $other ) {
				if ( 0 === strpos( $table, $other ) ) {
					continue 2;
				}
			}
			$kept[] = $table;
		}
		return $kept;
	}

	/**
	 * Longer prefixes that start with the prefix and have their own options and posts tables.
	 *
	 * @param string[] $tables Every table name in the database.
	 * @param string   $prefix Table prefix of the site.
	 * @return list<string>
	 */
	public static function other_prefixes( array $tables, string $prefix ): array {
		$tables = array_map( 'strval', $tables );
		$others = array();
		foreach ( $tables as $table ) {
			if ( self::starts_with( $table, $prefix ) && 'options' === substr( $table, -7 ) && $table !== $prefix . 'options' ) {
				$candidate = substr( $table, 0, -7 );
				if ( in_array( $candidate . 'posts', $tables, true ) ) {
					$others[] = $candidate;
				}
			}
		}
		return $others;
	}

	/**
	 * Whether a table name starts with a prefix. Every name starts with an empty prefix, as on PHP 8:
	 * PHP 7.4 warns about strpos() with nothing to look for.
	 *
	 * @param string $table  Table name.
	 * @param string $prefix Prefix, may be empty.
	 */
	private static function starts_with( string $table, string $prefix ): bool {
		return 0 === strncmp( $table, $prefix, strlen( $prefix ) );
	}
}
