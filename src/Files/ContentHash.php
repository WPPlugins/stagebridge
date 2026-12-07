<?php
/**
 * Chunked content hashes.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * The content hash of a file: SHA-256 of the newline joined SHA-256 hashes
 * of its fixed size chunks.
 *
 * Hashing chunk by chunk lets a large file be hashed, copied and verified
 * across several requests without keeping hash state in memory, and lets
 * each transferred chunk be verified on its own.
 */
final class ContentHash {

	/**
	 * Hash of one chunk.
	 *
	 * @param string $bytes Chunk bytes.
	 */
	public static function chunk( string $bytes ): string {
		return hash( 'sha256', $bytes );
	}

	/**
	 * Content hash from chunk hashes in order.
	 *
	 * @param string[] $chunk_hashes Chunk hashes.
	 */
	public static function of_chunks( array $chunk_hashes ): string {
		return hash( 'sha256', implode( "\n", $chunk_hashes ) );
	}

	/**
	 * Content hash of bytes in memory.
	 *
	 * @param string $bytes      Bytes.
	 * @param int    $chunk_size Chunk size.
	 */
	public static function of_string( string $bytes, int $chunk_size ): string {
		$hashes = array();
		$count  = self::chunk_count( strlen( $bytes ), $chunk_size );
		for ( $i = 0; $i < $count; $i++ ) {
			$hashes[] = self::chunk( (string) substr( $bytes, $i * $chunk_size, $chunk_size ) );
		}
		return self::of_chunks( $hashes );
	}

	/**
	 * Number of chunks in a file. An empty file has one empty chunk.
	 *
	 * @param int $size       File size.
	 * @param int $chunk_size Chunk size.
	 */
	public static function chunk_count( int $size, int $chunk_size ): int {
		return max( 1, (int) ceil( $size / $chunk_size ) );
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
