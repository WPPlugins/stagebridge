<?php
/**
 * Content hashes the staging copy took while writing files.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\FileSite;
use StageBridge\Files\FileStat;
use StageBridge\Files\Location;
use StageBridge\Files\PathGuard;
use StageBridge\Files\SiteFiles;
use StageBridge\Files\UnsafePath;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * The staging copy reads every byte of every file it writes, so it hashes
 * them on the way (decided for Daniel on 2026-11-19, at his request). Each
 * request of the copy saves the hashes of the files it put in place, with
 * the staging file's size, times and inode right after it was put in place,
 * as one part in live's protected storage. Seeding hands them to the staging
 * file index before it scans, so it uses them instead of reading and hashing
 * the staging copy again.
 *
 * The lazy hashing rule stays as it is: an index entry is trusted only while
 * the file's size, modification time, change time and inode still match it.
 * Such an entry is trusted before it settled only when the file last changed
 * before staging's WordPress could run (SiteFiles::record_copied()).
 * A copy changed after it was written does not match and is hashed again.
 * The hashes are only a shortcut: a part that is missing or unreadable just
 * means seeding hashes those files itself.
 */
final class CopyHashes {

	/**
	 * Seconds a part is kept when seeding never reads it.
	 */
	private const TTL = 86400;

	/**
	 * Most hashes in one part, so no list grows too big for memory.
	 */
	public const PART_ENTRIES = 2000;

	/**
	 * Hashes handed to the index per unit of work.
	 */
	public const IMPORT_GROUP = 500;

	/**
	 * Protected storage of live.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;

	/**
	 * Provision job.
	 *
	 * @var int
	 */
	private $job_id;

	/**
	 * Second from which code on staging may run and rewrite files: when wp-config.php was first written. 0 when not known.
	 *
	 * @var int
	 */
	private $served_from;

	/**
	 * Constructor.
	 *
	 * @param ProtectedStorage $storage     Protected storage of live.
	 * @param int              $job_id      Provision job.
	 * @param int              $served_from Second from which code on staging may run, 0 when not known.
	 */
	public function __construct( ProtectedStorage $storage, int $job_id, int $served_from = 0 ) {
		$this->storage     = $storage;
		$this->job_id      = $job_id;
		$this->served_from = $served_from;
	}

	/**
	 * Save the hashes of one copy request.
	 *
	 * @param int                                                                                                                    $part   Part number, from 0.
	 * @param list<array{path: string, sig: list<int>, hash: string, at?: int, live?: array{file: string, sig: list<int>, at: int}}> $copied Files put in place.
	 * @throws \RuntimeException When the part cannot be written.
	 */
	public function save( int $part, array $copied ): void {
		$file = $this->file( $part );
		$this->storage->write_json( $file, array( 'files' => $copied ) );
		$this->storage->expire_after( $file, self::TTL );
	}

	/**
	 * Hand saved parts to the staging file index in groups of IMPORT_GROUP
	 * entries, one group per unit of work, removing each part once all its
	 * hashes are in the index. It resumes part way through a part, so a part
	 * never has to fit in one request.
	 *
	 * @param int                                  $part     First part not fully handed over.
	 * @param int                                  $entry    First entry of that part not handed over.
	 * @param int                                  $parts    Parts saved by the copy.
	 * @param FileSite                             $staging  Staging file site.
	 * @param SiteFiles                            $index    Staging file index.
	 * @param StepBudget                           $budget   Budget of this request.
	 * @param (callable(int, int, int): void)|null $progress Called after each group with the next part, the next entry and the entries read, once the index is saved.
	 * @param FileSite|null                        $live     Live file site, to hand live's own hashes to its index.
	 * @param SiteFiles|null                       $live_index Live file index.
	 * @return array{int, int, int} Next part ($parts when all are handed over), next entry in it and entries read.
	 */
	public function import( int $part, int $entry, int $parts, FileSite $staging, SiteFiles $index, StepBudget $budget, ?callable $progress = null, ?FileSite $live = null, ?SiteFiles $live_index = null ): array {
		$read = 0;
		while ( $part < $parts && ! $budget->exhausted() ) {
			$file    = $this->file( $part );
			$data    = $this->storage->read_json( $file );
			$entries = array_values( (array) ( $data['files'] ?? array() ) );
			$end     = min( count( $entries ), $entry + self::IMPORT_GROUP );
			for ( $i = $entry; $i < $end; $i++ ) {
				$item = is_array( $entries[ $i ] ) ? $entries[ $i ] : array();
				$this->adopt( $item, $staging, $index );
				if ( null !== $live && null !== $live_index ) {
					$this->adopt_live( $item, $live, $live_index );
				}
				++$read;
			}
			$index->flush();
			if ( null !== $live_index ) {
				$live_index->flush();
			}
			$entry = $end;
			if ( $entry >= count( $entries ) ) {
				$this->storage->delete( $file );
				++$part;
				$entry = 0;
			}
			if ( null !== $progress ) {
				$progress( $part, $entry, $read );
			}
			$budget->done();
		}
		return array( $part, $entry, $read );
	}

	/**
	 * Portable path of a path relative to the staging root, or null outside
	 * the synced locations (staging keeps them in wp-content).
	 *
	 * @param string $relative Path relative to the staging root.
	 */
	public static function portable( string $relative ): ?string {
		foreach ( Location::ALL as $location ) {
			$prefix = 'wp-content/' . $location . '/';
			if ( 0 === strpos( $relative, $prefix ) && strlen( $relative ) > strlen( $prefix ) ) {
				return $location . '/' . substr( $relative, strlen( $prefix ) );
			}
		}
		return null;
	}

	/**
	 * Put one saved hash in the index, with the metadata the file had when it
	 * was written. Returns whether it was recorded.
	 *
	 * @param array<mixed> $entry   Saved entry.
	 * @param FileSite     $staging Staging file site.
	 * @param SiteFiles    $index   Staging file index.
	 */
	private function adopt( array $entry, FileSite $staging, SiteFiles $index ): bool {
		$sig  = $entry['sig'] ?? null;
		$hash = $entry['hash'] ?? null;
		if ( ! is_string( $entry['path'] ?? null ) || ! is_string( $hash ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $hash ) || ! is_array( $sig ) || 4 !== count( $sig ) ) {
			return false;
		}
		try {
			// Normalized first, so "wp-content/../x" or "wp-content//uploads" never reads as a location.
			$path = self::portable( PathGuard::normalize( $entry['path'] ) );
			if ( null === $path ) {
				return false;
			}
			$path = PathGuard::normalize( $path );
			$staging->locations()->split( $path );
		} catch ( UnsafePath $e ) {
			return false;
		}
		if ( null !== $staging->exclusions()->reason( $path, false ) ) {
			return false;
		}
		$sig = array_values( array_map( 'intval', $sig ) );
		// Trusted while the file keeps exactly this metadata, from a time when nothing on staging could have
		// rewritten it (SiteFiles::record_copied): the copy hashed the bytes it wrote, and took the metadata
		// right after putting the file in place, before staging's WordPress could run.
		$index->record_copied( $path, new FileStat( FileStat::FILE, $sig[0], $sig[1], $sig[2], $sig[3] ), $hash, is_int( $entry['at'] ?? null ) ? $entry['at'] : 0, $this->served_from );
		return true;
	}

	/**
	 * Put the hash the copy took of live's own file in live's index, when live's file
	 * kept its size, times and inode from before the copy read it to after, and is
	 * the file at that portable path. A file that changed since is hashed by seeding.
	 *
	 * @param array<mixed> $entry Saved entry.
	 * @param FileSite     $live  Live file site.
	 * @param SiteFiles    $index Live file index.
	 */
	private function adopt_live( array $entry, FileSite $live, SiteFiles $index ): void {
		$seen = $entry['live'] ?? null;
		$hash = $entry['hash'] ?? null;
		if ( ! is_array( $seen ) || ! is_string( $entry['path'] ?? null ) || ! is_string( $hash ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $hash ) ) {
			return;
		}
		$sig = $seen['sig'] ?? null;
		if ( ! is_array( $sig ) || 4 !== count( $sig ) || ! is_string( $seen['file'] ?? null ) || ! is_int( $seen['at'] ?? null ) ) {
			return;
		}
		try {
			$path = self::portable( PathGuard::normalize( $entry['path'] ) );
			if ( null === $path ) {
				return;
			}
			$path                        = PathGuard::normalize( $path );
			list( $location, $relative ) = $live->locations()->split( $path );
		} catch ( UnsafePath $e ) {
			return;
		}
		// Only the file at that portable path on live, never one found by another route.
		if ( $location->root() . '/' . $relative !== $seen['file'] || null !== $live->exclusions()->reason( $path, false ) ) {
			return;
		}
		$sig = array_values( array_map( 'intval', $sig ) );
		$index->record_observed( $path, new FileStat( FileStat::FILE, $sig[0], $sig[1], $sig[2], $sig[3] ), $hash, $seen['at'] );
	}

	/**
	 * Path of one part.
	 *
	 * @param int $part Part number.
	 */
	private function file( int $part ): string {
		return $this->storage->path( ProtectedStorage::AREA_TEMPORARY, $this->storage->name( ProtectedStorage::AREA_TEMPORARY, 'copy-hashes:' . $this->job_id . ':' . $part, 'json' ) );
	}
}
