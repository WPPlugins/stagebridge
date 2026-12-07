<?php
/** Persistent destination checking, copy, readback and replacement receipts.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Files\FileSite;
use StageBridge\Files\WorkBudget;
use StageBridge\Files\SourceChanged;
use StageBridge\Storage\Packs\BlockDigest;
use StageBridge\Storage\Packs\Format;
use StageBridge\Storage\Packs\RequestGuard;

defined( 'ABSPATH' ) || exit;
/** A budget yield never certifies a target or discards a committed prefix. */
final class FileCopy {
	/** Files.
	 *
	 * @var FileSite
	 */
	private $files;
	/** Guard.
	 *
	 * @var RequestGuard
	 */
	private $guard;
	/** Operation.
	 *
	 * @var string
	 */
	private $operation;
	/**
	 * Bind the registered dependencies.
	 *
	 * @param FileSite     $files Registered destination.
	 * @param RequestGuard $guard Current guarded attempt.
	 * @param string       $operation Owning operation UUID.
	 */
	public function __construct( FileSite $files, RequestGuard $guard, string $operation ) {
		$this->files     = $files;
		$this->guard     = $guard;
		$this->operation = $operation;
	}
	/**
	 * Null is an ordinary yield, false an unchanged file, true a verified replacement.
	 *
	 * @param array<string,mixed>      $entry Authenticated logical entry.
	 * @param array<string,mixed>      $state Saved bounded copy progress.
	 * @param WorkBudget               $budget Request allowance.
	 * @param callable(int,int):string $read Exact source ranges.
	 * @param callable():void          $checkpoint Save current job cursor under the guard.
	 * @throws SourceChanged When the bounded operation cannot continue safely.
	 * @throws \StageBridge\Kernel\Recovery\CorruptRecoveryCopy When source ranges fail their authenticated checksum.
	 */
	public function unit( array $entry, array &$state, WorkBudget $budget, callable $read, callable $checkpoint ): ?bool {
		$fs     = $this->files->fs();
		$path   = $entry['path'];
		$target = $this->files->locations()->absolute( $path, $fs );
		if ( null !== $this->files->exclusions()->reason( $path, false ) ) {
			return false;
		}
		$stat = $fs->stat( $target );
		Format::check( null === $stat || $stat->is_file() );
		$signature = null === $stat ? null : $stat->signature();
		$identity  = hash( 'sha256', Catalogue::encode( array( $this->operation, $entry ) ) );
		$temp_path = dirname( $path ) . '/.sb-' . substr( hash( 'sha256', $this->operation . ':' . $path ), 0, 32 ) . '.part';
		$temp      = $this->files->locations()->absolute( $temp_path, $fs );
		if ( array() === $state ) {
			$state = array(
				'identity' => $identity,
				'target'   => $signature,
				'phase'    => null !== $stat && $stat->size() === $entry['size'] ? 'check' : 'copy',
				'offset'   => 0,
				'hash'     => ( new BlockDigest( $entry['size'] ) )->state(),
			);
			// A file that may be unchanged is only read and hashed: that is idempotent, so it needs no checkpoint of its
			// own. The state is saved when the check yields, and before anything is written (below).
			if ( 'check' !== $state['phase'] ) {
				$checkpoint();
			}
		}
		Format::check( $identity === $state['identity'] );
		if ( 'replace' !== $state['phase'] && $signature !== $state['target'] ) {
			throw new SourceChanged( 'The restore destination changed during a resumable copy.' );
		}
		if ( 'replace' === $state['phase'] && null === $fs->stat( $temp ) ) {
			// Rename may have happened before its completion save. Authenticate the target.
			Format::check( null !== $stat && $stat->size() === $entry['size'] );
			$state['phase']  = 'settle_check';
			$state['target'] = $signature;
			$state['offset'] = 0;
			$state['hash']   = ( new BlockDigest( $entry['size'] ) )->state();
			$checkpoint();
		}
		if ( 'copy' === $state['phase'] ) {
			$temp_stat = $fs->stat( $temp );
			Format::check( null === $temp_stat ? 0 === $state['offset'] : $temp_stat->is_file() && $temp_stat->size() >= $state['offset'] );
			if ( null !== $temp_stat && $temp_stat->size() > $state['offset'] ) {
				$this->guard->check();
				$fs->truncate( $temp, $state['offset'] );
			}
		}
		$worked = false;
		while ( true ) {
			if ( $worked && $budget->exhausted() ) {
				$checkpoint();
				return null;
			}
			if ( 'replace' === $state['phase'] ) {
				$this->guard->check();
				$current = $fs->stat( $target );
				if ( ( null === $current ? null : $current->signature() ) !== $state['target'] ) {
					throw new SourceChanged( 'The restore destination changed before replacement.' );
				}
				$this->files->locations()->absolute( $temp_path, $fs );
				$fs->replace( $temp, $target );
				$fs->settle( $target );
				return true;
			}
			// Whole native blocks: one source hash while copying, one readback hash before replacement.
			$hash = new BlockDigest( $entry['size'], $state['hash'] );
			Format::check( $hash->offset() === $state['offset'] );
			if ( ! $hash->done() ) {
				$take = $hash->take();
				$this->files->locations()->absolute( $path, $fs );
				$bytes = 'copy' === $state['phase'] ? $read( $state['offset'], $take ) : $fs->read( in_array( $state['phase'], array( 'check', 'settle_check' ), true ) ? $target : $temp, $state['offset'], $take );
				Format::check( strlen( $bytes ) === $take );
				if ( 'copy' === $state['phase'] ) {
					$this->guard->check();
					$this->files->locations()->absolute( $temp_path, $fs );
					$fs->mkdir_p( dirname( $temp ) );
					$fs->write_at( $temp, $state['offset'], $bytes );
				}
				$hash->update( $bytes );
				$state['offset'] += $take;
				$state['hash']    = $hash->state();
				$budget->charge( $take );
				$worked = true;
				continue;
			}
			$matches = hash_equals( $entry['sha256'], $hash->digest() );
			if ( in_array( $state['phase'], array( 'check', 'settle_check' ), true ) ) {
				if ( $matches ) {
					$fs->settle( $target );
					return 'settle_check' === $state['phase'];
				}
				Format::check( 'check' === $state['phase'] );
				$state['phase'] = 'copy';
			} else {
				if ( 'copy' === $state['phase'] && ! $matches ) {
					throw new \StageBridge\Kernel\Recovery\CorruptRecoveryCopy( 'A restore source entry failed its checksum.' );
				}
				Format::check( $matches );
				$state['phase'] = 'copy' === $state['phase'] ? 'verify' : 'replace';
			}
			$state['offset'] = 0;
			$state['hash']   = ( new BlockDigest( $entry['size'] ) )->state();
			$checkpoint();
			if ( 'copy' === $state['phase'] ) {
				$this->guard->check();
				$fs->mkdir_p( dirname( $temp ) );
				$fs->truncate( $temp, 0 );
			}
			if ( 0 === $entry['size'] && 'verify' === $state['phase'] && null === $fs->stat( $temp ) ) {
				$this->guard->check();
				$fs->mkdir_p( dirname( $temp ) );
				$fs->truncate( $temp, 0 );
			}
		}
	}
}
