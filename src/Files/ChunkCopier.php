<?php
/**
 * Verified chunked copies.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\IncompleteWork;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Copies bytes into a partial file chunk by chunk, reading every chunk back
 * to verify what is on disk, and returns the content hash of the result.
 *
 * Whole copies run in one call. Resumable copies save the verified chunk
 * hashes in protected storage after every chunk, stop when the slice or the
 * work budget is spent, and continue from the last verified chunk on the
 * next call, so a verified chunk is never transferred twice.
 *
 * The caller moves the partial file into place only after checking the hash,
 * so the target is never seen half written.
 */
final class ChunkCopier {

	/**
	 * Filesystem written to.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Storage for resumable copy state.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Transfer policy.
	 *
	 * @var TransferPolicy
	 */
	private $policy;

	/**
	 * Work budget of the request.
	 *
	 * @var WorkBudget
	 */
	private $budget;

	/**
	 * Constructor.
	 *
	 * @param Filesystem       $fs      Filesystem written to.
	 * @param ProtectedStorage $storage Storage for resumable copy state.
	 * @param TransferPolicy   $policy  Transfer policy.
	 * @param WorkBudget       $budget  Work budget.
	 */
	public function __construct( Filesystem $fs, ProtectedStorage $storage, TransferPolicy $policy, WorkBudget $budget ) {
		$this->fs      = $fs;
		$this->storage = $storage;
		$this->policy  = $policy;
		$this->budget  = $budget;
	}

	/**
	 * Copy whole files in one call and larger ones resumably.
	 *
	 * @param callable(int, int): string $read    Reads a byte range of the source.
	 * @param int                        $size    Bytes to copy.
	 * @param string                     $part    Absolute partial file.
	 * @param string                     $purpose Stable name of this copy, for its resumable state.
	 * @return string Content hash of the copy.
	 * @throws IncompleteWork When a resumable copy needs another request.
	 */
	public function copy( callable $read, int $size, string $part, string $purpose ): string {
		return $this->policy->is_whole( $size )
			? $this->copy_whole( $read, $size, $part )
			: $this->copy_resumable( $read, $size, $part, $purpose );
	}

	/**
	 * Package work always observes the slice and request budget, even for files
	 * below the normal whole-file threshold.
	 *
	 * @param callable(int,int):string $read Byte reader.
	 * @param int                      $size Expected bytes.
	 * @param string                   $part Contained build file.
	 * @param string                   $purpose Immutable copy purpose.
	 * @throws IncompleteWork When another request is needed.
	 */
	public function copy_bounded( callable $read, int $size, string $part, string $purpose ): string {
		return $this->copy_resumable( $read, $size, $part, $purpose );
	}

	/**
	 * A file of one chunk or less in one call, with no saved state: nothing is
	 * worth resuming, and a retry starts the file again from empty. The chunk is
	 * still read back and compared before its hash is returned.
	 *
	 * @param callable(int,int):string $read Byte reader.
	 * @param int                      $size Expected bytes, at most one chunk.
	 * @param string                   $part Contained build file.
	 * @throws \InvalidArgumentException When the file is larger than one chunk.
	 */
	public function copy_single_chunk( callable $read, int $size, string $part ): string {
		if ( $size > $this->policy->chunk_bytes() ) {
			throw new \InvalidArgumentException( 'Only files of one chunk or less are copied without saved state.' );
		}
		return $this->copy_whole( $read, $size, $part );
	}

	/**
	 * A small file in one call whatever its number of chunks, with no saved state: one its plugin keeps writing would never
	 * be the same in two requests. The caller limits the size.
	 *
	 * @param callable(int,int):string $read Byte reader.
	 * @param int                      $size Expected bytes.
	 * @param string                   $part Contained build file.
	 */
	public function copy_at_once( callable $read, int $size, string $part ): string {
		return $this->copy_whole( $read, $size, $part );
	}

	/**
	 * Remove a partial file and any saved state.
	 *
	 * @param string $part    Absolute partial file.
	 * @param string $purpose Stable name of the copy.
	 */
	public function discard( string $part, string $purpose ): void {
		$this->fs->delete( $part );
		$this->storage->delete( $this->state_file( $purpose ) );
	}

	/**
	 * Copy in one call, starting from an empty partial file.
	 *
	 * @param callable(int, int): string $read Reads a byte range of the source.
	 * @param int                        $size Bytes to copy.
	 * @param string                     $part Absolute partial file.
	 */
	private function copy_whole( callable $read, int $size, string $part ): string {
		$this->fs->delete( $part );
		$this->start_private( $part );

		$hashes = array();
		$total  = ContentHash::chunk_count( $size, $this->policy->chunk_bytes() );
		for ( $index = 0; $index < $total; $index++ ) {
			$hashes[] = $this->copy_chunk( $read, $size, $part, $index );
		}
		return ContentHash::of_chunks( $hashes );
	}

	/**
	 * Start an empty partial file that others cannot read: it may become the copy of a private file. Who asked for
	 * the copy gives it its rights once it is complete.
	 *
	 * @param string $part Absolute partial file.
	 */
	public function start_private( string $part ): void {
		$this->fs->write_at( $part, 0, '' );
		$now = FileRights::of( $part );
		if ( null !== $now ) {
			FileRights::give( $part, FileRights::private_file( $now ) );
		}
	}

	/**
	 * Copy one slice, continuing from saved state.
	 *
	 * @param callable(int, int): string $read    Reads a byte range of the source.
	 * @param int                        $size    Bytes to copy.
	 * @param string                     $part    Absolute partial file.
	 * @param string                     $purpose Stable name of the copy.
	 * @throws IncompleteWork When the slice or budget is spent first.
	 */
	private function copy_resumable( callable $read, int $size, string $part, string $purpose ): string {
		$chunk  = $this->policy->chunk_bytes();
		$file   = $this->state_file( $purpose );
		$state  = $this->storage->read_json( $file );
		$hashes = array();
		if ( is_array( $state ) && ( $state['size'] ?? null ) === $size && ( $state['part'] ?? null ) === $part && ( $state['chunk'] ?? null ) === $chunk && is_array( $state['hashes'] ?? null ) ) {
			$hashes = array_values( array_map( 'strval', $state['hashes'] ) );
		}

		// Trust only verified chunks that are still on disk, and drop any half written chunk after them.
		$stat     = $this->fs->stat( $part );
		$on_disk  = null !== $stat && $stat->is_file() ? $stat->size() : -1;
		$verified = $on_disk < 0 ? 0 : min( count( $hashes ), intdiv( $on_disk, $chunk ) );
		$hashes   = array_slice( $hashes, 0, $verified );
		if ( $on_disk < 0 ) {
			if ( null !== $stat ) {
				// Something else has the name, such as a link: it goes, and is never written through.
				$this->fs->delete( $part );
			}
			$this->start_private( $part );
		} elseif ( $on_disk !== $verified * $chunk ) {
			$this->fs->truncate( $part, $verified * $chunk );
		}

		$total  = ContentHash::chunk_count( $size, $chunk );
		$index  = count( $hashes );
		$copied = 0;
		while ( $index < $total ) {
			if ( $copied > 0 && ( $copied >= $this->policy->slice_bytes() || $this->budget->exhausted() ) ) {
				$progress = array(
					'bytes' => min( $size, $index * $chunk ),
					'total' => $size,
				);
				throw new IncompleteWork( 'transfer', $progress ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Progress data, never rendered as HTML.
			}

			$hashes[] = $this->copy_chunk( $read, $size, $part, $index );
			$copied  += min( $chunk, $size - $index * $chunk );
			++$index;

			$this->storage->write_json(
				$file,
				array(
					'size'   => $size,
					'part'   => $part,
					'chunk'  => $chunk,
					'hashes' => $hashes,
				)
			);
		}

		$this->storage->delete( $file );
		return ContentHash::of_chunks( $hashes );
	}

	/**
	 * Copy and verify one chunk.
	 *
	 * @param callable(int, int): string $read  Reads a byte range of the source.
	 * @param int                        $size  Bytes in the whole copy.
	 * @param string                     $part  Absolute partial file.
	 * @param int                        $index Chunk index.
	 * @return string Hash of the chunk as read back from disk.
	 * @throws \RuntimeException When the source is short or the write does not read back.
	 */
	private function copy_chunk( callable $read, int $size, string $part, int $index ): string {
		$chunk  = $this->policy->chunk_bytes();
		$offset = $index * $chunk;
		$length = max( 0, min( $chunk, $size - $offset ) );
		if ( 0 === $length ) {
			return ContentHash::chunk( '' );
		}

		$bytes = $read( $offset, $length );
		if ( strlen( $bytes ) !== $length ) {
			throw new \RuntimeException( 'The source file is shorter than expected. It changed after review.' );
		}

		$this->fs->write_at( $part, $offset, $bytes );
		// Compare the bytes themselves, then hash once: equal bytes have equal hashes.
		if ( $this->fs->read( $part, $offset, $length ) !== $bytes ) {
			throw new \RuntimeException( 'A written chunk did not read back correctly.' );
		}
		$back = ContentHash::chunk( $bytes );

		$this->budget->charge( $length );
		return $back;
	}

	/**
	 * State file of a resumable copy.
	 *
	 * @param string $purpose Stable name of the copy.
	 */
	private function state_file( string $purpose ): string {
		return $this->storage->path( ProtectedStorage::AREA_TEMPORARY, $this->storage->name( ProtectedStorage::AREA_TEMPORARY, 'copy:' . $purpose, 'json' ) );
	}
}
