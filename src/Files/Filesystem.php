<?php
/**
 * Filesystem contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * The file operations the file engine needs, on absolute paths.
 *
 * Callers validate every path for containment before calling. Reads and
 * writes work on byte ranges so large files never have to fit in memory.
 * Every failure throws.
 */
interface Filesystem {

	/**
	 * Metadata of a path without following symlinks, or null when it does not exist.
	 *
	 * @param string $path Absolute path.
	 * @phpstan-impure
	 */
	public function stat( string $path ): ?FileStat;

	/**
	 * Names in a directory, without "." and "..".
	 *
	 * @param string $dir Absolute directory.
	 * @return list<string>
	 * @throws \RuntimeException When the directory cannot be read.
	 */
	public function list_dir( string $dir ): array;

	/**
	 * Read a byte range. Shorter than $length only at the end of the file.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public function read( string $file, int $offset, int $length ): string;

	/**
	 * Write bytes at an offset, creating the file when needed.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param string $bytes  Bytes.
	 * @throws \RuntimeException When not every byte was written.
	 */
	public function write_at( string $file, int $offset, string $bytes ): void;

	/**
	 * Cut a file to a size.
	 *
	 * @param string $file Absolute file.
	 * @param int    $size Size.
	 * @throws \RuntimeException On failure.
	 */
	public function truncate( string $file, int $size ): void;

	/**
	 * Atomically move a file over another in the same directory.
	 *
	 * Readers see either the old file or the new one, never a missing or partial file.
	 *
	 * @param string $from Absolute source file.
	 * @param string $to   Absolute target file.
	 * @throws \RuntimeException On failure.
	 */
	public function replace( string $from, string $to ): void;

	/**
	 * Delete a file. Deleting a missing file succeeds.
	 *
	 * @param string $file Absolute file.
	 * @throws \RuntimeException On failure.
	 */
	public function delete( string $file ): void;

	/**
	 * Create a directory and its missing parents.
	 *
	 * @param string $dir Absolute directory.
	 * @throws \RuntimeException On failure.
	 */
	public function mkdir_p( string $dir ): void;

	/**
	 * Remove a directory if it is empty.
	 *
	 * @param string $dir Absolute directory.
	 * @return bool True when it was removed.
	 */
	public function remove_empty_dir( string $dir ): bool;

	/**
	 * Free bytes on the disk holding a path, or null when unknown.
	 *
	 * @param string $path Absolute path.
	 */
	public function free_space( string $path ): ?int;

	/**
	 * Finish a file that was just written or removed: permissions and opcode cache.
	 *
	 * @param string $file Absolute file.
	 */
	public function settle( string $file ): void;

	/**
	 * Canonical path with symlinks resolved, or null when it does not exist.
	 *
	 * @param string $path Absolute path.
	 */
	public function real_path( string $path ): ?string;
}
