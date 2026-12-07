<?php
/**
 * Writer handed to the code that fills an incoming package.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Contracts\IncomingWriter;

defined( 'ABSPATH' ) || exit;

/**
 * Passes each chunk to the store that holds the package's lease for this request.
 */
final class IncomingChunkWriter implements IncomingWriter {

	/**
	 * Accepts one chunk.
	 *
	 * @var callable(string, int, string, bool): void
	 */
	private $put;

	/**
	 * Constructor.
	 *
	 * @param callable(string, int, string, bool): void $put Accepts one chunk.
	 */
	public function __construct( callable $put ) {
		$this->put = $put;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $relative Path starting with "<slug>/".
	 * @param int    $offset   Offset.
	 * @param string $bytes    Chunk.
	 * @param bool   $last     Whether this chunk ends the file.
	 */
	public function put( string $relative, int $offset, string $bytes, bool $last ): void {
		( $this->put )( $relative, $offset, $bytes, $last );
	}
}
