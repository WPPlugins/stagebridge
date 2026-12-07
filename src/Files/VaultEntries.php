<?php
/**
 * Owner bound storage of recovery file bytes.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * The checkpoint a job captures into, bound by orchestration for one job and
 * one request. The file engine never guesses an owner.
 */
interface VaultEntries {

	/**
	 * Keep the reviewed destination bytes of a file before it changes.
	 *
	 * The same operation and path always return the first capture.
	 *
	 * @param FileSite $site         Destination file site.
	 * @param string   $path         Portable path.
	 * @param int      $size         Reviewed size.
	 * @param string   $hash         Reviewed file engine content hash.
	 * @param string   $operation_id Item or job operation ID.
	 * @param int      $chunk_bytes  File engine chunk size of that hash.
	 * @return array<string, mixed> Versioned locator, without any absolute path.
	 * @throws \StageBridge\Kernel\IncompleteWork When the capture continues in the next request.
	 * @throws SourceChanged When the destination file is not the reviewed version.
	 * @throws \RuntimeException When the bytes cannot be kept safely.
	 */
	public function preserve( FileSite $site, string $path, int $size, string $hash, string $operation_id, int $chunk_bytes ): array;

	/**
	 * An exact range of an authenticated entry.
	 *
	 * @param array<string, mixed> $material Locator returned by preserve().
	 * @param int                  $offset   Offset in the file.
	 * @param int                  $length   Bytes.
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When the entry is unavailable or damaged.
	 */
	public function read( array $material, int $offset, int $length ): string;

	/**
	 * Whether a locator is one this binding can read.
	 *
	 * @param mixed $material Material from a recovery payload.
	 */
	public function recognizes( $material ): bool;
}
