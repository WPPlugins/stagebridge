<?php
/**
 * Path validation.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the portable, location relative paths the file engine moves
 * between sites, for example "uploads/2026/08/photo.jpg".
 */
final class PathGuard {

	/**
	 * Longest accepted path in bytes.
	 */
	public const MAX_PATH = 4096;

	/**
	 * Longest accepted file or directory name in bytes.
	 */
	public const MAX_NAME = 255;

	/**
	 * Extensions a web server may execute.
	 */
	private const EXECUTABLE = '/\.(php\d*|phtml|phar|pht|phps|shtml|cgi|fcgi|pl|py|rb|sh|asp|aspx|jsp|jspx)(\.|$)/i';

	/**
	 * Return the path when it is a safe relative path, or throw.
	 *
	 * Refuses empty, absolute and drive letter paths, ".", ".." and empty
	 * segments, backslashes, control characters, invalid UTF-8 (it could not
	 * be fingerprinted or shown, see PortableName), a second form of a name
	 * that has another one, and paths or names that are too long.
	 *
	 * @param string $path Relative path.
	 * @throws UnsafePath When the path is not safe.
	 */
	public static function normalize( string $path ): string {
		if ( '' === $path || strlen( $path ) > self::MAX_PATH ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Paths must be 1 to 4096 bytes.', 'stagebridge' ) : 'Paths must be 1 to 4096 bytes.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( 1 !== preg_match( '//u', $path ) || ! PortableName::is_portable( $path ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Paths must be valid UTF-8.', 'stagebridge' ) : 'Paths must be valid UTF-8.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F\\\\]/', $path ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Paths must not contain control characters or backslashes.', 'stagebridge' ) : 'Paths must not contain control characters or backslashes.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		if ( '/' === $path[0] || 1 === preg_match( '/^[A-Za-z]:/', $path ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Paths must be relative.', 'stagebridge' ) : 'Paths must be relative.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		foreach ( explode( '/', $path ) as $segment ) {
			// The file system counts the bytes of the real name.
			if ( '' === $segment || '.' === $segment || '..' === $segment || strlen( PortableName::decode( $segment ) ) > self::MAX_NAME ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Paths must not contain empty, "." or ".." segments.', 'stagebridge' ) : 'Paths must not contain empty, "." or ".." segments.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}
		return $path;
	}

	/**
	 * Whether a file name has an extension a web server may execute, anywhere in the name.
	 *
	 * "photo.php.jpg" counts, because some servers run any file with ".php" in its name.
	 *
	 * @param string $name File name.
	 */
	public static function is_executable_name( string $name ): bool {
		return 1 === preg_match( self::EXECUTABLE, $name );
	}

	/**
	 * Constants and static helpers only.
	 */
	private function __construct() {
	}
}
