<?php
/**
 * Incoming package writer contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the files of one incoming package, one file at a time, in order of offsets.
 */
interface IncomingWriter {

	/**
	 * Write a chunk of one file.
	 *
	 * Chunks of a file arrive in order of offsets, and a file is finished
	 * (last true) before the next file starts. Repeating a chunk already
	 * written with the same bytes does nothing, so retries are safe. A gap,
	 * an overlap or different bytes are refused.
	 *
	 * @param string $relative Path starting with "<slug>/", for example "shop-pro/inc/cart.php".
	 * @param int    $offset   Offset of the chunk in the file.
	 * @param string $bytes    Chunk.
	 * @param bool   $last     Whether this chunk ends the file.
	 * @throws \StageBridge\Files\IncomingRefused When the chunk is refused.
	 * @throws \StageBridge\Files\UnsafePath When the path is unsafe.
	 */
	public function put( string $relative, int $offset, string $bytes, bool $last ): void;
}
