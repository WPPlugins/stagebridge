<?php
/**
 * Recovery copies of files.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a verified copy of a destination file in protected storage before
 * the file is overwritten or deleted.
 *
 * The bytes become a file entry of the bound checkpoint's packs on this
 * site, verified against the reviewed content hash, and the returned locator
 * names the owner and entry, never a file name. Without a bound checkpoint
 * nothing is kept, so the change is refused.
 */
final class RecoveryVault {

	/**
	 * Site the copies are made on.
	 *
	 * @var FileSite
	 */
	private $site;

	/**
	 * Checkpoint of the job this request runs.
	 *
	 * @var VaultEntries|null
	 */
	private $entries;

	/**
	 * Constructor.
	 *
	 * @param FileSite $site Site the copies are made on.
	 */
	public function __construct( FileSite $site ) {
		$this->site = $site;
	}

	/**
	 * Keep a file in the bound checkpoint, or return the entry this operation already kept.
	 *
	 * @param string $path         Portable path.
	 * @param int    $size         Expected size.
	 * @param string $hash         Expected content hash, the version that was reviewed.
	 * @param string $operation_id Operation ID.
	 * @param bool   $bounded Always honor the chunk budget for package preparation.
	 * @param int    $chunk_bytes File engine chunk size of the content hash.
	 * @return array<string, mixed> Versioned locator of the checkpoint file entry.
	 * @throws \RuntimeException When no checkpoint is bound or the copy cannot be made. IncompleteWork when a large copy needs another request.
	 */
	public function preserve( string $path, int $size, string $hash, string $operation_id, bool $bounded = false, int $chunk_bytes = TransferPolicy::DEFAULT_CHUNK ): array {
		unset( $bounded );
		if ( null === $this->entries ) {
			// No loose vault files are written any more: bytes are kept only in the running job's checkpoint.
			throw new \RuntimeException( 'Recovery file copies are kept only in the checkpoint of the job that runs.' );
		}
		return $this->entries->preserve( $this->site, $path, $size, $hash, $operation_id, $chunk_bytes );
	}

	/**
	 * Bind the checkpoint of the job this request runs, or unbind it.
	 *
	 * @param VaultEntries|null $entries Owner bound vault entries.
	 */
	public function bind( ?VaultEntries $entries ): void {
		$this->entries = $entries;
	}

	/**
	 * Whether material is a versioned checkpoint locator.
	 *
	 * @param mixed $material Material.
	 */
	public function packed( $material ): bool {
		return is_array( $material ) && 2 === ( $material['format'] ?? null );
	}

	/**
	 * Exact range of a packed entry through the bound checkpoint.
	 *
	 * @param array<string, mixed> $material Locator.
	 * @param int                  $offset   Offset.
	 * @param int                  $length   Bytes.
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When no checkpoint is bound or the entry is unavailable.
	 */
	public function read( array $material, int $offset, int $length ): string {
		if ( null === $this->entries ) {
			throw new \StageBridge\Kernel\Recovery\CorruptRecoveryCopy( 'The kept file can only be read by the job it belongs to.' );
		}
		return $this->entries->read( $material, $offset, $length );
	}
}
