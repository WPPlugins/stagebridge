<?php
/**
 * Whether two database host settings lead to the same server.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Database;

use StageBridge\Staging\LiveEnvironment;

defined( 'ABSPATH' ) || exit;

/**
 * Compares database hosts the way WordPress and PHP read them.
 *
 * The live database password belongs to live's own database server, so it is
 * used there only. The same server can be written in several ways: with or
 * without the standard port, as localhost or 127.0.0.1, with the socket PHP
 * uses anyway. Nothing is looked up and nothing is connected to: two hosts
 * that cannot be told to be the same count as different.
 */
final class DatabaseHost {

	/**
	 * Names of the machine PHP runs on.
	 */
	private const LOCAL = array( '', 'localhost', '127.0.0.1', '::1' );

	/**
	 * Whether two settings lead to the same server.
	 *
	 * @param string $one   Database host, optionally with a port or socket.
	 * @param string $other Database host, optionally with a port or socket.
	 */
	public static function same( string $one, string $other ): bool {
		if ( $one === $other ) {
			return true;
		}
		$key = self::key( $one );
		return null !== $key && self::key( $other ) === $key;
	}

	/**
	 * One spelling of a server for every way to write it, or the setting itself when it cannot be read.
	 *
	 * @param string $host Database host, optionally with a port or socket.
	 */
	public static function name( string $host ): string {
		return self::key( $host ) ?? $host;
	}

	/**
	 * What a person reads when the live password was asked for on another server.
	 *
	 * @param LiveEnvironment $live Live site.
	 */
	public static function refusal( LiveEnvironment $live ): string {
		/* translators: %s: database host of the live site, such as localhost. */
		return sprintf( __( 'The live database password is only used on the live site\'s own database server (%s). For a database on another server, untick “Use the live database password” and enter the password of that server.', 'stagebridge' ), $live->db_host() );
	}

	/**
	 * One spelling for every way to write a server, or null when the setting cannot be read.
	 *
	 * @param string $host Database host, optionally with a port or socket.
	 */
	private static function key( string $host ): ?string {
		// The socket comes last, as WordPress reads it.
		$at     = strpos( $host, ':/' );
		$socket = false === $at ? '' : substr( $host, $at + 1 );
		$server = false === $at ? $host : substr( $host, 0, $at );

		// The whole setting must be understood. WordPress itself ignores what follows the part it knows.
		if ( false !== filter_var( $server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$name = $server;
			$port = 0;
		} elseif ( 1 === preg_match( '/^(\[[0-9a-f:.]+\]|[a-z0-9._-]*)(?::([0-9]{1,5}))?$/iD', $server, $parts ) ) {
			$name = trim( $parts[1], '[]' );
			$port = (int) ( $parts[2] ?? 0 );
			if ( $name !== $parts[1] && false === filter_var( $name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
		} else {
			return null;
		}
		$packed = false === strpos( $name, ':' ) ? false : inet_pton( $name );
		$name   = false === $packed ? strtolower( $name ) : (string) inet_ntop( $packed );
		$name   = '.' === substr( $name, -1 ) ? substr( $name, 0, -1 ) : $name;

		$local = in_array( $name, self::LOCAL, true );
		if ( '' === $name || 'localhost' === $name ) {
			// PHP goes through a socket here, whatever the port says.
			$port = 0;
			if ( '' !== $socket && self::path( $socket ) !== self::path( (string) ini_get( 'mysqli.default_socket' ) ) ) {
				return 'socket ' . self::path( $socket );
			}
		}
		$standard = (int) ini_get( 'mysqli.default_port' );
		if ( 0 === $port || ( $standard > 0 ? $standard : 3306 ) === $port ) {
			$port = 0;
		}
		return ( $local ? 'local' : 'host ' . $name ) . ' ' . $port;
	}

	/**
	 * A socket path with links resolved where the socket can be seen, since /var/run is often a link to /run.
	 *
	 * @param string $path Path.
	 */
	private static function path( string $path ): string {
		$real = '' === $path ? false : @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A socket outside open_basedir is compared as written.
		return false === $real ? $path : $real;
	}
}
