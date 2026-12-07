<?php
/**
 * File transfer sizes.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Chunk size and the whole file limit from section 16.4.
 *
 * Both sites of a pair must use the same chunk size, because content hashes
 * are built from chunk hashes.
 */
final class TransferPolicy {

	public const DEFAULT_CHUNK      = 8388608;
	public const DEFAULT_WHOLE_FILE = 134217728;
	public const DEFAULT_SLICE      = 67108864;

	/**
	 * Chunk size in bytes.
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Largest file copied in one request.
	 *
	 * @var int
	 */
	private $whole_file_limit;

	/**
	 * Bytes copied per request for larger files, before the work budget is checked.
	 *
	 * @var int
	 */
	private $slice_bytes;

	/**
	 * Constructor.
	 *
	 * @param int $chunk_bytes      Chunk size.
	 * @param int $whole_file_limit Files up to this size are copied whole in one request.
	 * @param int $slice_bytes      Bytes of a larger file copied per request.
	 * @throws \InvalidArgumentException When the sizes are inconsistent.
	 */
	public function __construct( int $chunk_bytes = self::DEFAULT_CHUNK, int $whole_file_limit = self::DEFAULT_WHOLE_FILE, int $slice_bytes = self::DEFAULT_SLICE ) {
		if ( $chunk_bytes < 1 || $whole_file_limit < $chunk_bytes || $slice_bytes < $chunk_bytes ) {
			throw new \InvalidArgumentException( 'Chunks must be positive and no larger than the whole file limit or the slice.' );
		}
		$this->chunk_bytes      = $chunk_bytes;
		$this->whole_file_limit = $whole_file_limit;
		$this->slice_bytes      = $slice_bytes;
	}

	/**
	 * 8MB chunks, whole files up to 128MB, 64MB slices above that.
	 */
	public static function defaults(): self {
		return new self();
	}

	/**
	 * Chunk size.
	 */
	public function chunk_bytes(): int {
		return $this->chunk_bytes;
	}

	/**
	 * Bytes per request for resumable transfers.
	 */
	public function slice_bytes(): int {
		return $this->slice_bytes;
	}

	/**
	 * Whether a file is copied whole in one request.
	 *
	 * @param int $size File size.
	 */
	public function is_whole( int $size ): bool {
		return $size <= $this->whole_file_limit;
	}
}
