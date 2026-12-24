<?php
/**
 * Names of the CHECK rules of a table definition.
 *
 * @package StageBridge
 */

namespace StageBridge\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the CHECK rules in a SHOW CREATE TABLE statement.
 *
 * On MySQL (8.0.16 and later) the name of a rule is unique in its database, so
 * a second copy of a table in the same database needs other names. On MariaDB a
 * name only has to be unique in its table, so nothing is renamed there. MySQL
 * names a rule "{table}_chk_1" when nobody named it, and renames it with its table.
 */
final class CheckRules {

	/** One rule: SHOW CREATE TABLE puts each on a line of its own. Name, then the rule. */
	private const RULE = '/^  CONSTRAINT `((?:[^`]|``)+)` (CHECK \(.*?),?$/m';

	/**
	 * Whether the names of CHECK rules are unique in the whole database.
	 *
	 * @param \wpdb $db Connection.
	 * @throws \RuntimeException When the server did not say.
	 */
	public static function named_by_database( \wpdb $db ): bool {
		$version = (string) $db->get_var( 'SELECT VERSION()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Server version.
		if ( '' !== (string) $db->last_error ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'The table definition cannot be read.', 'stagebridge' ) : 'The table definition cannot be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return false === stripos( $version, 'mariadb' );
	}

	/**
	 * Rules of a definition, by name.
	 *
	 * @param string $definition CREATE TABLE statement.
	 * @return array<string, string>
	 */
	public static function of( string $definition ): array {
		$rules = array();
		preg_match_all( self::RULE, $definition, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$rules[ str_replace( '``', '`', $match[1] ) ] = $match[2];
		}
		return $rules;
	}

	/**
	 * A definition with other names for its rules.
	 *
	 * @param string   $definition CREATE TABLE statement.
	 * @param callable $name       Gives the new name for a name.
	 * @phpstan-param callable(string): string $name
	 */
	public static function rename( string $definition, callable $name ): string {
		return (string) preg_replace_callback(
			'/^  CONSTRAINT `((?:[^`]|``)+)` (?=CHECK \()/m',
			static function ( array $found ) use ( $name ): string {
				return '  CONSTRAINT `' . str_replace( '`', '``', $name( str_replace( '``', '`', $found[1] ) ) ) . '` ';
			},
			$definition
		);
	}

	/**
	 * The name a rule nobody named gets with another table, or null for a rule a person named.
	 *
	 * @param string $name  Rule.
	 * @param string $table Its table.
	 * @param string $other Other table.
	 */
	public static function with_table( string $name, string $table, string $other ): ?string {
		$renamed = $other . substr( $name, strlen( $table ) );
		return 0 === strpos( $name, $table . '_chk_' ) && strlen( $renamed ) <= 64 ? $renamed : null;
	}
}
