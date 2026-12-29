<?php
/** Streaming, receipt based source enumeration.
 *
 * @package StageBridge
 */

namespace StageBridge\Recovery\Packed;

use StageBridge\Files\FileSite;
use StageBridge\Files\PortableName;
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
	/** Where a backup's walk names what it cannot take. A restore's own walks name nothing.
	 *
	 * @var LeftOutFiles|null
	 */
	private $left_out;
	/**
	 * Bind the registered dependencies.
	 *
	 * @param FileSite          $files Registered source.
	 * @param WorkRows          $rows Owning job's work rows.
	 * @param string            $purpose Independent inventory domain.
	 * @param LeftOutFiles|null $left_out Names what is skipped, for a backup.
	 */
	public function __construct( FileSite $files, WorkRows $rows, string $purpose = '', ?LeftOutFiles $left_out = null ) {
		$this->purpose  = $purpose;
		$this->files    = $files;
		$this->rows     = $rows;
		$this->left_out = $left_out;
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
			$left    = array();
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
				if ( 'ignored' === $status && null !== $this->left_out ) {
					$left += $this->skipped( $entry['path'], $path, $absolute, $stat );
				}
				$budget->charge( 1 );
			}
			// Named before the rows that skip them are saved: a request that dies in between names them again.
			if ( null !== $this->left_out ) {
				$this->left_out->add( $left );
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
	 * Why an ignored child is not in the backup, or nothing when Exclusions leaves it out by design.
	 *
	 * @param string                           $path Portable path of the child.
	 * @param string                           $parent_path Portable path of its folder.
	 * @param string                           $absolute Validated absolute path of its folder.
	 * @param \StageBridge\Files\FileStat|null $stat Its metadata, null when it could not be read.
	 * @return array<string,array{0:string,1:string}> Kind and reason by path.
	 */
	private function skipped( string $path, string $parent_path, string $absolute, ?\StageBridge\Files\FileStat $stat ): array {
		$fs         = $this->files->fs();
		$exclusions = $this->files->exclusions();
		// The folder is validated, so its own entry may be looked at, never followed.
		$native = $absolute . PortableName::decode( substr( $path, strlen( $parent_path ) ) );
		$safe   = null !== $stat;
		$stat   = $stat ?? $fs->stat( $native );
		if ( null === $stat ) {
			if ( null === $fs->stat( $absolute . '/.' ) && null !== $fs->stat( $absolute ) ) {
				// The names can be listed and nothing in the folder can be opened: the folder is named once.
				return array( $parent_path => array( 'dir', LeftOutFiles::UNREADABLE ) );
			}
			return null === $exclusions->reason( $path, false ) && null === $exclusions->reason( $path, true ) ? array( $path => array( 'unknown', LeftOutFiles::GONE ) ) : array();
		}
		if ( $stat->is_link() ) {
			return null === $exclusions->reason( $path, is_dir( $native ) ) ? array( $path => array( 'link', LeftOutFiles::LINK ) ) : array();
		}
		if ( null !== $exclusions->reason( $path, $stat->is_dir() ) ) {
			return array();
		}
		if ( $safe && ! $stat->is_file() && ! $stat->is_dir() ) {
			return array( $path => array( 'unknown', LeftOutFiles::SPECIAL ) );
		}
		// It was there when its folder was listed and could not be taken: its name, or it came back just now.
		$named = true;
		try {
			\StageBridge\Files\PathGuard::normalize( $path );
		} catch ( \StageBridge\Files\UnsafePath $error ) {
			$named = false;
		}
		return array( $path => array( $stat->is_dir() ? 'dir' : 'file', $named ? LeftOutFiles::GONE : LeftOutFiles::NAME ) );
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
	 * @throws UnreadableSource When the directory cannot be opened.
	 */
	private function inventory( array $directory, string $absolute, WorkBudget $budget, bool $fresh ): void {
		$data = $directory['data'];
		$stat = $this->files->fs()->stat( $absolute );
		if ( null === $stat || ! $stat->is_dir() ) {
			throw new SourceChanged( self::changed( $data['path'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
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
			throw new SourceChanged( self::changed( $data['path'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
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
					throw new SourceChanged( self::changed( $data['path'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
				}
				hash_update( $this->hash, pack( 'N', strlen( $name ) ) . $name );
			}
			if ( hash_final( hash_copy( $this->hash ) ) !== $data['digest'] ) {
				throw new SourceChanged( self::changed( $data['path'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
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
					throw new SourceChanged( self::changed( $data['path'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Authenticated report detail, escaped by its consumer.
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
			$name   = PortableName::encode( $name );
			$entry  = array( 'path' => $data['path'] . '/' . $name );
			$bytes += strlen( Catalogue::encode( $entry ) );
			Format::check( $bytes <= Format::PACK_METADATA_PAGE_BYTES );
			$key              = $directory['id'] . ':' . $data['generation'] . ':' . $name;
			$children[ $key ] = $entry;
			// Only the order of the children. The column holds 255 bytes, and a name that is not UTF-8 can take more.
			$names[ $key ] = strlen( $name ) > 255 ? 'long:' . hash( 'sha256', $name ) : $name;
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
	 * What to say of a file or folder that changed while it was read.
	 *
	 * @param string $path Portable path.
	 */
	public static function changed( string $path ): string {
		$path = (string) preg_replace( '/\p{C}/u', '?', PortableName::shown( $path ) );
		/* translators: %s: path of a file or folder. */
		return sprintf( function_exists( '__' ) ? __( '%s changed while StageBridge was reading it, so this stopped. Try again. If it stops at the same place, a plugin or program keeps changing it: pause that first.', 'stagebridge' ) : '%s changed while StageBridge was reading it, so this stopped. Try again. If it stops at the same place, a plugin or program keeps changing it: pause that first.', $path );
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
