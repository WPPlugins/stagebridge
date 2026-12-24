<?php
/**
 * Database diagnostics without quoted row values.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The error code and message of the last failed query, without the values a
 * server quotes in its messages.
 *
 * MySQL and MariaDB messages can quote row values ("Duplicate entry 'x'",
 * "Incorrect string value: 'x'"), a fragment of the statement ("near 'x'")
 * or the database user ("for user 'x'@'host'"). Those parts are replaced,
 * long quoted text is replaced, and the result is one line of at most 300
 * characters, so it can be kept as an administrator diagnostic. It may still
 * name server internals and must never be shown in normal progress or Home.
 */
final class DbError {

	/**
	 * Longest text kept.
	 */
	public const MAX_LENGTH = 300;

	/**
	 * The last error of a connection, or an empty string when there is none.
	 *
	 * @phpstan-impure Every statement changes it.
	 *
	 * @param \wpdb $db Connection.
	 */
	public static function of( \wpdb $db ): string {
		return self::format( self::code( $db ), (string) $db->last_error );
	}

	/**
	 * The error number of the last statement of a connection, 0 when unknown.
	 *
	 * @param \wpdb $db Connection.
	 */
	public static function code( \wpdb $db ): int {
		$dbh = \Closure::bind(
			static function ( \wpdb $db ) {
				return $db->dbh;
			},
			null,
			\wpdb::class
		)( $db );
		return $dbh instanceof \mysqli ? (int) $dbh->errno : 0;
	}

	/**
	 * Format an error code and message.
	 *
	 * @param int    $code    Server error code, 0 when unknown.
	 * @param string $message Server message.
	 */
	public static function format( int $code, string $message ): string {
		$message = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $message ) );
		if ( '' === $message ) {
			return '';
		}
		$quoted  = "'(?:[^'\\\\]|\\\\.|'')*'";
		$message = (string) preg_replace( "/\\bnear '.*' at line (\\d+)/s", 'near [value] at line $1', $message );
		$message = (string) preg_replace( "/\\bnear '.*'\$/s", 'near [value]', $message );
		$message = (string) preg_replace( "/\\b(entry|value:?|string:?) " . $quoted . '/i', '$1 [value]', $message );
		// Connection errors (2002, 2003, 2005) name the host or the socket path.
		$message = (string) preg_replace( "/\\b(on|socket|host) " . $quoted . '/i', '$1 [value]', $message );
		$message = (string) preg_replace( "/\\buser " . $quoted . '@' . $quoted . '/i', 'user [value]', $message );
		$message = (string) preg_replace( "/'[^']{65,}'/", '[value]', $message );

		$text = ( $code > 0 ? 'MySQL ' . $code . ': ' : 'MySQL error: ' ) . $message;
		if ( strlen( $text ) > self::MAX_LENGTH ) {
			$text = substr( $text, 0, self::MAX_LENGTH );
			// Never end inside a multibyte character.
			$text = (string) preg_replace( '/[\x80-\xFF]+$/', '', $text );
		}
		return $text;
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
