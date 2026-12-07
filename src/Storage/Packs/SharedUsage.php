<?php
/**
 * Shared physical byte accounting for serialized pack allocations.
 *
 * @package StageBridge
 */

namespace StageBridge\Storage\Packs;

use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Fixed-size accounting on a locked stream, with checked flush and sync.

/** One storage counter, never one sidecar per pack or entry. */
final class SharedUsage {

	/**
	 * Registered storage.
	 *
	 * @var ProtectedStorage
	 */
	private $storage;
	/**
	 * Contained locking and checked native I/O.
	 *
	 * @var PackIO
	 */
	private $io;
	/**
	 * Whether this request has reconciled its initial physical usage.
	 *
	 * @var bool
	 */
	private $initialized = false;
	/**
	 * Bind to one registered storage root.
	 *
	 * @param ProtectedStorage $storage Storage.
	 * @param PackIO           $io I/O.
	 */
	public function __construct( ProtectedStorage $storage, PackIO $io ) {
		$this->storage = $storage;
		$this->io      = $io;
	}

	/**
	 * Update accounting while the caller holds the storage allocation lease.
	 *
	 * The local lock also excludes a paused allocation after its short lease
	 * expires. A dirty receipt forces one physical recount after interruption.
	 * Each new request recounts once to include non-pack storage users; subsequent
	 * blocks read the shared count instead of scanning files again.
	 *
	 * @param callable():void $work     One bounded mutation using reserve/release_reservation.
	 * @param bool            $reducing Whether the mutation can only remove physical bytes.
	 * @throws \Throwable When admission, I/O or accounting fails.
	 */
	public function run( callable $work, bool $reducing = false ): void {
		if ( 0 === $this->storage->quota() ) {
			$work();
			return;
		}
		$handle = $this->io->lock( 'shared-pack-usage-v2' );
		try {
			Format::check( 0 === fseek( $handle, 0 ) );
			$receipt = fread( $handle, 21 );
			$clean   = is_string( $receipt ) && 1 === preg_match( '/^[0-9]{20}\n$/D', $receipt );
			$count   = $clean ? ltrim( substr( $receipt, 0, 20 ), '0' ) : '';
			$limit   = (string) PHP_INT_MAX;
			$clean   = $clean && ( strlen( $count ) < strlen( $limit ) || ( strlen( $count ) === strlen( $limit ) && strcmp( $count, $limit ) <= 0 ) );
			if ( ! $this->initialized || ! $clean ) {
				// Include the counter itself. Create its fixed footprint before counting.
				$size = fstat( $handle );
				Format::check( is_array( $size ) && $size['size'] <= 21 );
				$this->storage->synchronize_usage();
				if ( $size['size'] < 21 ) {
					$growth = 21 - $size['size'];
					if ( $reducing ) {
						// Cleanup must be able to create its receipt even above a newly lowered quota.
						$this->storage->synchronize_usage( Format::add( $this->storage->used(), $growth ) );
					} else {
						$this->storage->reserve( ProtectedStorage::AREA_JOBS, $growth );
					}
				}
			} else {
				// Include reservations made by other storage users in this request too.
				$local = $this->storage->unsynchronized_usage();
				$this->storage->synchronize_usage( Format::add( (int) $count, $local ) );
			}
			$this->initialized = true;
			$this->receipt( $handle, str_repeat( ' ', 20 ) . "\n" );
			$work();
			$used = $this->storage->used();
			$this->receipt( $handle, sprintf( "%020d\n", $used ) );
			$this->storage->synchronize_usage( $used );
		} catch ( \Throwable $error ) {
			$this->initialized = false;
			throw $error;
		} finally {
			$this->io->unlock( $handle );
		}
	}

	/**
	 * Flush a fixed-size receipt before I/O or before releasing admission.
	 *
	 * @param resource $handle Locked accounting stream.
	 * @param string   $bytes Fixed receipt.
	 */
	private function receipt( $handle, string $bytes ): void {
		Format::check( 21 === strlen( $bytes ) && 0 === fseek( $handle, 0 ) && 21 === fwrite( $handle, $bytes ) && fflush( $handle ) );
		if ( function_exists( 'fsync' ) ) {
			Format::check( fsync( $handle ) );
		}
	}
}
