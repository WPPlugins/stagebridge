<?php
/** A file or folder of the site that stops a full backup or a restore, named for the person.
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
		return new self( sprintf( function_exists( '__' ) ? __( 'The server does not let StageBridge read %s, so this stopped. Ask your host to correct its permissions, then try again.', 'stagebridge' ) : 'The server does not let StageBridge read %s, so this stopped. Ask your host to correct its permissions, then try again.', self::shown( $path ) ), 0, $cause );
	}

	/**
	 * The path as text that can be stored and printed.
	 *
	 * @param string $path Portable path.
	 */
	private static function shown( string $path ): string {
		return (string) preg_replace( '/\p{C}/u', '?', \StageBridge\Files\PortableName::shown( $path ) );
	}
}
