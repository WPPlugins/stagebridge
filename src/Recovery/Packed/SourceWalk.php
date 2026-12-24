<?php
/** Streaming, receipt based source enumeration.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Files\FileSite;
use StageBridge\Files\SourceChanged;
use StageBridge\Files\WorkBudget;
use StageBridge\Storage\Packs\Format;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Native directory streams avoid list_dir's unbounded array.

/** Durable parent links replace cursor stacks and complete directory arrays. */
final class SourceWalk {
	/** Files.
	 *
	 * @var FileSite
	 */
	private $files;
	/** Rows.
	 *
	 * @var WorkRows
	 */
	private $rows;
	/** Stream.
	 *
	 * @var resource|null
	 */
	private $stream;
	/** Hash.
	 *
	 * @var \HashContext|null
	 */
	private $hash;
	/** Opened.
	 *
	 * @var int
	 */
	private $opened = 0;
	/** The directory row once it is inventoried and classified, so each file of it does not read it again.
	 *
	 * @var array<string,mixed>|null
	 */
	private $settled;
	/** Independent inventory purpose within the owning job.
	 *
	 * @var string
	 */
	private $purpose;
	/**
	 * Bind the registered dependencies.
	 *
	 * @param FileSite $files Registered source.
	 * @param WorkRows $rows Owning job's work rows.
	 * @param string   $purpose Independent inventory domain.
	 */
	public function __construct( FileSite $files, WorkRows $rows, string $purpose = '' ) {
		$this->purpose = $purpose;
		$this->files   = $files;
		$this->rows    = $rows;
	}
	/**
	 * Return one still-unconsumed file. Null means bounded work or completion.
	 * The caller marks its row done only after the packed descriptor is durable.
	 *
	 * @param string              $location Selected location.
	 * @param array<string,mixed> $cursor Bounded position.
	 * @param WorkBudget          $budget Request budget.
	 * @param bool                $descend Whether to descend or return top-level directory entries.
	 * @return array<string,mixed>|null
	 */
	public function next( string $location, array &$cursor, WorkBudget $budget, bool $descend = true ): ?array {
		$fresh = $budget->fresh();
		if ( ! isset( $cursor['directory'] ) ) {
			$row    = $this->rows->put( 'directory', $this->purpose . $location, array( 'path' => $location ) );
			$cursor = array(
				'directory' => $row['id'],
				'done'      => false,
			);
		}
		if ( $cursor['done'] ) {
			return null;
		}
		// A directory that is listed and classified only gives out its files and children: nothing changes its row until
		// it is done, so it is read once, not once per file.
		$directory = null !== $this->settled && $this->settled['id'] === $cursor['directory'] ? $this->settled : $this->rows->get( $cursor['directory'] );
		$data      = $directory['data'];
		$path      = $data['path'];
		$absolute  = $this->absolute( $path );
		if ( empty( $data['inventory'] ) ) {
			$this->inventory( $directory, $absolute, $budget, $fresh );
			return null;
		}
		if ( empty( $data['classified'] ) ) {
			$children = $this->rows->children( $directory['id'], 'pending', WorkRows::BATCH_ROWS );
			if ( array() === $children ) {
				$data['classified'] = true;
				$this->rows->save( $directory['id'], $data, $directory['status'] );
				return null;
			}
			// Classified in one bounded batch, saved with one statement. Each row is
			// classified on its own, so a batch that dies is classified again the same way.
			$updates = array();
			foreach ( $children as $child ) {
				if ( array() !== $updates && $budget->exhausted() ) {
					break;
				}
				$entry = $child['data'];
				$stat  = null;
				try {
					$stat = $this->files->fs()->stat( $this->absolute( $entry['path'] ) );
				} catch ( \StageBridge\Files\UnsafePath $error ) {
					// Symlinks are excluded; containment errors are never followed.
					unset( $error );
				}
				$status = null === $stat || $stat->is_link() || null !== $this->files->exclusions()->reason( $entry['path'], $stat->is_dir() ) ? 'ignored' : ( $stat->is_dir() ? 'directory' : ( $stat->is_file() ? 'file' : 'ignored' ) );
				if ( null !== $stat ) {
					$entry['signature'] = $stat->signature();
				}
				$entry['kind'] = $status;
				$updates[]     = array( $child['id'], $entry, $status );
				$budget->charge( 1 );
			}
			$this->rows->save_many( $updates );
			return null;
		}
		$this->settled = $directory;
		$file          = $this->rows->child( $directory['id'], 'file' );
		if ( null !== $file ) {
			return $file;
		}
		$child = $this->rows->child( $directory['id'], 'directory' );
		if ( null !== $child ) {
			if ( ! $descend ) {
				return $child;
			}
			$cursor['directory'] = $child['id'];
			return null;
		}
		$this->settled = null;
		$this->rows->save( $directory['id'], $data, 'done' );
		if ( 0 === $directory['parent'] ) {
			$cursor['done'] = true;
		} else {
			$cursor['directory'] = $directory['parent'];
		}
		return null;
	}
	/**
	 * Admit at most one bounded name batch, validating replay before new work.
	 *
	 * One walker keeps its directory stream open for the whole request, so a
	 * directory replays its saved prefix at most once per request. Replay reads
	 * names only and charges no bytes; it stops on time or memory. Expiry in a
	 * request that already did other work is an ordinary yield. Only a fresh
	 * request that still cannot reach new names reports the host limit.
	 *
	 * @param array<string,mixed> $directory Durable directory.
	 * @param string              $absolute Registered contained path.
	 * @param WorkBudget          $budget Shared request allowance.
	 * @param bool                $fresh Whether this walk step began with the request's whole allowance.
	 * @throws SourceChanged When the bounded operation cannot continue safely.
	 * @throws UnreadableSource When the directory cannot be opened or a name cannot be saved.
	 */
	private function inventory( array $directory, string $absolute, WorkBudget $budget, bool $fresh ): void {
		$data = $directory['data'];
		$stat = $this->files->fs()->stat( $absolute );
		if ( null === $stat || ! $stat->is_dir() ) {
			throw new SourceChanged( 'A source directory disappeared during the restore point walk.' );
		}
		$signature = $stat->signature();
		if ( ! isset( $data['ordinal'] ) ) {
			$data += array(
				'ordinal'    => 0,
				'digest'     => hash( 'sha256', '' ),
				'signature'  => $signature,
				'generation' => 1,
			);
			$this->rows->save( $directory['id'], $data, $directory['status'] );
		}
		if ( $signature !== $data['signature'] ) {
			throw new SourceChanged( 'A source directory changed during the restore point walk.' );
		}
		if ( $this->opened !== $directory['id'] ) {
			if ( $data['ordinal'] > 0 && ! $fresh && $budget->exhausted() ) {
				return;
			}
			$this->close();
			$this->stream = opendir( $absolute );
			if ( ! is_resource( $this->stream ) ) {
				throw UnreadableSource::unreadable( $data['path'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$this->hash = hash_init( 'sha256' );
			for ( $i = 0; $i < $data['ordinal']; ++$i ) {
				if ( $budget->exhausted() ) {
					$this->close();
					$this->stalled( $fresh );
					return;
				}
				$name = readdir( $this->stream );
				if ( false === $name ) {
					throw new SourceChanged( 'The source directory enumeration became shorter.' );
				}
				hash_update( $this->hash, pack( 'N', strlen( $name ) ) . $name );
			}
			if ( hash_final( hash_copy( $this->hash ) ) !== $data['digest'] ) {
				throw new SourceChanged( 'The source directory enumeration order changed.' );
			}
			$this->opened = $directory['id'];
		}
		$bytes    = 0;
		$before   = $data['ordinal'];
		$children = array();
		$names    = array();
		for ( $i = 0; $i < Format::PACK_INDEX_BATCH; ++$i ) {
			if ( $budget->exhausted() ) {
				break;
			}
			$name = readdir( $this->stream );
			if ( false === $name ) {
				$end = $this->files->fs()->stat( $absolute );
				if ( null === $end || $end->signature() !== $signature ) {
					throw new SourceChanged( 'A source directory changed during enumeration.' );
				}
				$data['inventory'] = true;
				$this->close();
				break;
			}
			hash_update( $this->hash, pack( 'N', strlen( $name ) ) . $name );
			$data['ordinal'] = Format::add( $data['ordinal'], 1 );
			$data['digest']  = hash_final( hash_copy( $this->hash ) );
			$budget->charge( 1 );
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( 1 !== preg_match( '//u', $name ) ) {
				throw UnreadableSource::name( $data['path'] . '/' . $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$entry  = array( 'path' => $data['path'] . '/' . $name );
			$bytes += strlen( Catalogue::encode( $entry ) );
			Format::check( $bytes <= Format::PACK_METADATA_PAGE_BYTES );
			$key              = $directory['id'] . ':' . $data['generation'] . ':' . $name;
			$children[ $key ] = $entry;
			$names[ $key ]    = $name;
		}
		// One bounded name batch, inserted with few statements and identities read back as put() does.
		$this->rows->put_many( 'child', $directory['id'], $children, $names, true );
		if ( $before === $data['ordinal'] && empty( $data['inventory'] ) ) {
			$this->stalled( $fresh );
			return;
		}
		// Child inserts precede this receipt. A partial batch replays idempotently.
		$this->rows->save( $directory['id'], $data, $directory['status'] );
	}
	/**
	 * No new name was reached in this request.
	 *
	 * @param bool $fresh Whether the request started this directory with its whole allowance.
	 * @throws DirectoryLimit When even a fresh request cannot reach new work.
	 */
	private function stalled( bool $fresh ): void {
		if ( $fresh ) {
			throw new DirectoryLimit( function_exists( '__' ) ? __( 'This directory cannot be resumed within the host request budget.', 'stagebridge' ) : 'This directory cannot be resumed within the host request budget.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
		}
	}
	/**
	 * Absolute.
	 *
	 * @param string $path Portable source path.
	 */
	private function absolute( string $path ): string {
		if ( false === strpos( $path, '/' ) ) {
			$location = $this->files->locations()->get( $path );
			Format::check( null !== $location );
			$root = $location->root();
			// absolute() validates components below the registered root.
			$this->files->locations()->absolute( $path . '/.stagebridge-containment-probe', $this->files->fs() );
			return $root;
		}
		return $this->files->locations()->absolute( $path, $this->files->fs() );
	}
	/** Close iterators at every request boundary. */
	private function close(): void {
		if ( is_resource( $this->stream ) ) {
			closedir( $this->stream );
		}
		$this->stream = null;
		$this->opened = 0;
		$this->hash   = null;
	}
	/** Close on yield, error or process teardown. */
	public function __destruct() {
		$this->close();
	}
}
