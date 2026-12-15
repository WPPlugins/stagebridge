<?php
/**
 * Keeps background grants away from the options API.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * No write through the options API stores or changes a row under the names
 * grants had before schema version 10.
 *
 * Since version 10 a grant lives in its job's row in the jobs table
 * (BackgroundJobs), and no StageBridge code reads one from the options table.
 * This guard stays as defence in depth: WordPress's own options page
 * (wp-admin/options.php) lets anyone with manage_options save any option of a
 * single site through update_option(), also one the page does not list, and
 * StageBridge refuses everyone without unfiltered_html. Hooked to
 * pre_update_option at PHP_INT_MAX.
 *
 * WordPress runs the filter on every update_option() of every request, so
 * this class is small on purpose and never loads BackgroundJobs. A name in
 * printable ASCII costs one regular expression. Only a name with another
 * character costs one indexed read, and a second only when the row it
 * matches holds a grant under another spelling.
 *
 * A name is judged as the column stores it. Option_name holds 191
 * characters, and update_option() looks a longer name up in full, finds no
 * row and calls add_option(), whose INSERT the database cuts short (WordPress
 * turns strict mode off), so ON DUPLICATE KEY UPDATE would replace whatever
 * row the shorter name matches and rename it.
 */
final class GrantGuard {

	/**
	 * Option name of a grant, before the job ID (BackgroundJobs::GRANT_PREFIX).
	 */
	public const PREFIX = 'stagebridge_bgjob_';

	/**
	 * Characters option_name holds: WordPress declares it varchar(191), which counts characters, not bytes.
	 */
	public const NAME_LENGTH = 191;

	/**
	 * A grant name in printable ASCII, in any case: the database compares names without regard to case.
	 */
	private const NAME = '/^' . self::PREFIX . '[0-9]+$/iD';

	/**
	 * Keep every row under an old grant name as it is. Public for the pre_update_option filter only.
	 *
	 * The database compares option names without regard to case, accents and some invisible characters. A name
	 * in printable ASCII matches a grant name only in another case, so the name decides. A name with any other
	 * character is decided by the row the database matches to it, read from the table: never by the old value
	 * update_option() read, which a persistent object cache can hold from before the row became a grant, or
	 * which a stale notoptions entry turns into false so that update_option() would call add_option(). Keeping
	 * the old value ends update_option() before add_option(). The value alone never decides, so a value that
	 * only looks like a grant freezes no other option.
	 *
	 * A name with another character that matches no row yet is saved: that row is no grant Community wrote,
	 * and nothing reads it.
	 *
	 * Every check looks at the name as the column would store it (as_stored()), so a name longer than the
	 * column, padded with spaces or invisible characters after a grant name, is a grant name too.
	 *
	 * @param mixed $value     Value update_option() is about to store.
	 * @param mixed $option    Option name.
	 * @param mixed $old_value Value update_option() read for that name, maybe from a cache.
	 * @return mixed The old value for a grant, so update_option() stores nothing, and the value otherwise.
	 */
	public static function keep( $value, $option, $old_value ) {
		if ( ! is_string( $option ) ) {
			return $value;
		}
		$name = self::as_stored( $option );
		if ( 1 === preg_match( self::NAME, $name ) || ( 1 === preg_match( '/[^\x20-\x7e]/', $name ) && self::grant_row( $name ) ) ) {
			return $old_value;
		}
		return $value;
	}

	/**
	 * An option name as the database would store and compare it: its first NAME_LENGTH characters, which is all
	 * an INSERT keeps with strict mode off, without trailing spaces, which the database's comparison pads away.
	 * Measured on MariaDB 10.11 with utf8mb4_unicode_520_ci: the INSERT keeps 191 characters, however many bytes
	 * they take. Where a collation does not pad, removing the spaces can only refuse a name the database would
	 * have kept apart from every grant, never let one through.
	 *
	 * @param string $option Option name.
	 */
	public static function as_stored( string $option ): string {
		return rtrim( mb_substr( $option, 0, self::NAME_LENGTH, 'UTF-8' ), ' ' );
	}

	/**
	 * Whether the database matches a name to a grant's row: one stored under a grant name, or one that holds a
	 * grant of a job whose grant name the database matches to the name too.
	 *
	 * @param string $option Option name with a character outside printable ASCII.
	 */
	private static function grant_row( string $option ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $option ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The row itself, never a cached copy.
		if ( ! is_array( $row ) ) {
			return false;
		}
		if ( 1 === preg_match( self::NAME, (string) $row['option_name'] ) ) {
			return true;
		}
		return null !== self::matched_job( (string) $row['option_name'], (string) $row['option_value'] );
	}

	/**
	 * The job whose grant a row stored under another spelling of a grant name holds: the job ID its value names
	 * when that value is a grant as Community writes it and the database matches the stored name to that job's
	 * grant name, or null. One indexed read, and only for a value that is a grant.
	 *
	 * Such a row was added through the options API, or renamed by add_option()'s INSERT ... ON DUPLICATE KEY
	 * UPDATE while nothing guarded the old names. Nothing reads it as a grant.
	 *
	 * @param string $name  Stored option name.
	 * @param string $value Stored value.
	 */
	public static function matched_job( string $name, string $value ): ?int {
		global $wpdb;
		$job_id = self::job_of( $value );
		if ( null === $job_id ) {
			return null;
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name = %s AND option_name = %s LIMIT 1', $wpdb->options, $name, self::PREFIX . $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Asks the database's own comparison.
		return null === $found ? null : $job_id;
	}

	/**
	 * The job ID of a stored value that is a grant as Community writes it, or null.
	 *
	 * @param string $value Stored value.
	 */
	private static function job_of( string $value ): ?int {
		if ( 0 !== strncmp( $value, '{"v":', 5 ) ) {
			return null;
		}
		$data = json_decode( $value, true );
		if ( ! is_array( $data ) || ! isset( $data['credential'], $data['job_id'] ) || ! is_int( $data['job_id'] ) || $data['job_id'] < 1 ) {
			return null;
		}
		return $data['job_id'];
	}
}
