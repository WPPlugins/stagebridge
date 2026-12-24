<?php
/** A file or folder of the site that stops a full backup, named for the person.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Kernel\Contracts\UserFacingFailure;

defined( 'ABSPATH' ) || exit;

/** Says which file or folder it is, below wp-content, with anything unprintable shown as a question mark. */
final class UnreadableSource extends \RuntimeException implements UserFacingFailure {
	/**
	 * A file or folder that cannot be read.
	 *
	 * @param string          $path  Portable path.
	 * @param \Throwable|null $cause The server's error.
	 */
	public static function unreadable( string $path, ?\Throwable $cause = null ): self {
		/* translators: %s: path of a file or folder. */
		return new self( sprintf( function_exists( '__' ) ? __( 'The full backup could not be made, because StageBridge cannot read %s. Check its rights on the server, then try again.', 'stagebridge' ) : 'The full backup could not be made, because StageBridge cannot read %s. Check its rights on the server, then try again.', self::shown( $path ) ), 0, $cause );
	}

	/**
	 * A file or folder whose name cannot be saved.
	 *
	 * @param string $path Portable path.
	 */
	public static function name( string $path ): self {
		/* translators: %s: path of a file or folder. */
		return new self( sprintf( function_exists( '__' ) ? __( 'The full backup could not be made, because the name of %s holds characters that are not valid UTF-8. Rename it, then try again.', 'stagebridge' ) : 'The full backup could not be made, because the name of %s holds characters that are not valid UTF-8. Rename it, then try again.', self::shown( $path ) ) );
	}

	/**
	 * The path as text that can be stored and printed.
	 *
	 * @param string $path Portable path.
	 */
	private static function shown( string $path ): string {
		return 1 === preg_match( '//u', $path ) ? (string) preg_replace( '/[[:cntrl:]]/u', '?', $path ) : (string) preg_replace( '/[^\x20-\x7e]/', '?', $path );
	}
}
