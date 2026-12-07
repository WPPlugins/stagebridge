<?php
/**
 * Source of file bytes during a transfer.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the files of the other site of a pair by portable path.
 *
 * Community 2.0 has one implementation, LocalFileSource, for pairs on the
 * same host. A remote transport for non executable media arrives with
 * remote pairing.
 */
interface FileSource {

	/**
	 * Read a byte range of a file on the other site.
	 *
	 * @param string $path   Portable path.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 * @throws UnsafePath When the path is not allowed on that site.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public function read( string $path, int $offset, int $length ): string;
}
