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
	 * Server error for a column the table does not have.
	 */
	public const NO_COLUMN = 1054;

	/**
	 * Server errors that pass by themselves: too many connections, out of memory or disk space, a server that
	 * stops, a statement that was ended or waited too long, and a lost connection.
	 */
	private const PASSING = array( 1021, 1037, 1038, 1040, 1041, 1043, 1053, 1077, 1078, 1079, 1080, 1135, 1152, 1158, 1159, 1160, 1161, 1184, 1203, 1205, 1206, 1213, 1226, 1290, 1317, 1637, 1927, 1969, 2002, 2003, 2006, 2013, 2055, 3024 );

	/**
	 * Server errors that say the database, a table or its column is gone or damaged, so that only a person can bring
	 * it back: unknown database, no such column, no such table, a table that is broken, marked as crashed or whose
	 * data file is missing. The numbers below 1000 are the storage engine's own, for a crashed table.
	 */
	private const DAMAGE = array( 126, 127, 130, 144, 145, 1017, 1033, 1034, 1035, 1049, 1054, 1146, 1194, 1195, 1707, 1712, 1812, 1814, 1877, 1932 );

	/**
	 * Whether an error says that what was asked for is gone or damaged. Any other refused question may get an answer later.
	 *
	 * @param int $code Server error code, 0 when unknown, which is no such error.
	 */
	public static function damaged( int $code ): bool {
		return in_array( $code, self::DAMAGE, true );
	}

	/**
	 * Whether an error passes by itself, so that asking again later may get an answer.
	 *
	 * @param int $code Server error code, 0 when unknown, which counts as passing.
	 */
	public static function passes( int $code ): bool {
		return $code < 1 || in_array( $code, self::PASSING, true );
	}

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
