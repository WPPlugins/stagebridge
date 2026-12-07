<?php
/**
 * File metadata.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * What lstat() reports about a path. Symlinks are reported as links, never followed.
 */
final class FileStat {

	public const FILE  = 'file';
	public const DIR   = 'dir';
	public const LINK  = 'link';
	public const OTHER = 'other';

	/**
	 * One of the type constants.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * Size in bytes.
	 *
	 * @var int
	 */
	private $size;

	/**
	 * Modification time.
	 *
	 * @var int
	 */
	private $mtime;

	/**
	 * Inode change time.
	 *
	 * @var int
	 */
	private $ctime;

	/**
	 * Inode number, 0 when the platform has none.
	 *
	 * @var int
	 */
	private $inode;

	/**
	 * Constructor.
	 *
	 * @param string $type  Type.
	 * @param int    $size  Size.
	 * @param int    $mtime Modification time.
	 * @param int    $ctime Change time.
	 * @param int    $inode Inode.
	 */
	public function __construct( string $type, int $size, int $mtime, int $ctime, int $inode ) {
		$this->type  = $type;
		$this->size  = $size;
		$this->mtime = $mtime;
		$this->ctime = $ctime;
		$this->inode = $inode;
	}

	/**
	 * Type.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Whether it is a regular file.
	 */
	public function is_file(): bool {
		return self::FILE === $this->type;
	}

	/**
	 * Whether it is a directory.
	 */
	public function is_dir(): bool {
		return self::DIR === $this->type;
	}

	/**
	 * Whether it is a symlink.
	 */
	public function is_link(): bool {
		return self::LINK === $this->type;
	}

	/**
	 * Size in bytes.
	 */
	public function size(): int {
		return $this->size;
	}

	/**
	 * Modification time.
	 */
	public function modified_at(): int {
		return $this->mtime;
	}

	/**
	 * Latest of the modification and change times.
	 */
	public function changed_at(): int {
		return max( $this->mtime, $this->ctime );
	}

	/**
	 * Values that change whenever the content may have changed.
	 *
	 * @return array{int, int, int, int}
	 */
	public function signature(): array {
		return array( $this->size, $this->mtime, $this->ctime, $this->inode );
	}
}
