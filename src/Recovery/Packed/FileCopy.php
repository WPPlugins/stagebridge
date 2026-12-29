<?php
/** Persistent destination checking, copy, readback and replacement receipts.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Files\FileRights;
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
		$temp_path = $this->temporary( $path );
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
				$this->give_rights( $temp, $target, $entry );
				$fs->replace( $temp, $target );
				FileRights::forget_code( $target );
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
					FileRights::make_folders( $fs, dirname( $temp ), FileRights::known_folders( $entry['folders'] ?? null ) );
					if ( 0 === $state['offset'] ) {
						// Private before it holds anything: it may be the copy of a file nobody else may read.
						$fs->truncate( $temp, 0 );
						FileRights::give( $temp, 0600 );
					}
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
					// The rights are not touched: the file kept its own, or got them before it was put in place.
					FileRights::forget_code( $target );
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
				FileRights::make_folders( $fs, dirname( $temp ), FileRights::known_folders( $entry['folders'] ?? null ) );
				$fs->truncate( $temp, 0 );
			}
			if ( 0 === $entry['size'] && 'verify' === $state['phase'] && null === $fs->stat( $temp ) ) {
				$this->guard->check();
				FileRights::make_folders( $fs, dirname( $temp ), FileRights::known_folders( $entry['folders'] ?? null ) );
				$fs->truncate( $temp, 0 );
			}
		}
	}
	/**
	 * Take away the unfinished copy of a restore that stopped.
	 *
	 * Only the one name this operation gives this file, never a pattern: other jobs keep theirs in the same folder.
	 * Anything but a plain file at that name is left alone.
	 *
	 * @param string $path Logical path of the file that was being restored.
	 */
	public function discard( string $path ): void {
		$this->guard->check();
		$fs = $this->files->fs();
		// Refuses a link at the name or in one of its folders.
		$temp = $this->files->locations()->absolute( $this->temporary( $path ), $fs );
		$stat = $fs->stat( $temp );
		if ( null !== $stat && $stat->is_file() ) {
			$fs->delete( $temp );
		}
	}
	/**
	 * Logical path of the unfinished copy beside its file, the same in every request of this operation and in no other.
	 *
	 * @param string $path Logical path of the file.
	 */
	private function temporary( string $path ): string {
		return dirname( $path ) . '/.sb-' . substr( hash( 'sha256', $this->operation . ':' . $path ), 0, 32 ) . '.part';
	}
	/**
	 * Give the finished copy its rights before it is put in place, so a restore never opens a file up.
	 *
	 * A file that exists keeps its rights. One that is gone gets the rights the backup recorded, or for a backup made
	 * before they were recorded the ones WordPress gives a new file.
	 *
	 * @param string              $temp   Absolute finished copy.
	 * @param string              $target Absolute destination.
	 * @param array<string,mixed> $entry  Logical entry.
	 * @throws \RuntimeException When the copy would be open to more people than the file it replaces.
	 */
	private function give_rights( string $temp, string $target, array $entry ): void {
		if ( null === $this->files->fs()->stat( $target ) && is_int( $entry['mode'] ?? null ) ) {
			FileRights::place( $temp, basename( $target ), $entry['mode'] & 0777, null );
			return;
		}
		FileRights::settle_copy( $temp, $target, null );
	}
}
