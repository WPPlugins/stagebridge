<?php
/**
 * Resumable copy of the live files into a staging folder.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Cloning;

use StageBridge\Files\ContentHash;
use StageBridge\Files\FileRights;
use StageBridge\Files\FileStat;
use StageBridge\Files\Filesystem;
use StageBridge\Files\PathGuard;
use StageBridge\Files\PortableName;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\StepBudget;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the copy plan folder by folder and copies files in chunks, keeping
 * its position in a cursor array the caller stores between requests.
 *
 * Live is only read. Every write goes to a path built from the staging
 * root and names read from live folders, and every folder on the way is
 * checked with lstat, so a symlink planted in the staging folder can never
 * redirect a write. Files are written to a partial file beside the target
 * and renamed into place when complete, so a file only appears whole.
 *
 * A request that dies before its cursor is stored repeats its work: the
 * partial file is cut back to the stored offset and rewritten, and a file
 * that was already renamed into place is copied again over itself.
 *
 * Files in generated asset folders (CopyPlan::is_generated()) take no
 * copy time hash, because file sync excludes them and never reads one. With
 * replacements given, a text file there up to REWRITE_MAX_BYTES is read
 * whole and written with live URLs rewritten exactly as the database copy
 * rewrites them, so the copied meta and the copied files agree. Larger
 * text files and binary files are copied byte for byte.
 *
 * Cursor keys: unit, queue, dir, after, file, files, bytes, skipped, generated, finished.
 */
final class TreeCopier {

	/**
	 * Default chunk size.
	 */
	public const CHUNK_BYTES = 8388608;

	/**
	 * Plan.
	 *
	 * @var CopyPlan
	 */
	private $plan;

	/**
	 * Filesystem live is read through.
	 *
	 * @var Filesystem
	 */
	private $reader;

	/**
	 * Filesystem staging is written through.
	 *
	 * @var Filesystem
	 */
	private $writer;

	/**
	 * Chunk size.
	 *
	 * @var int
	 */
	private $chunk_bytes;

	/**
	 * Names of the folder being worked on, cached for this request.
	 *
	 * @var array{key: string, names: list<string>}|null
	 */
	private $listing = null;

	/**
	 * Staging folders already checked in this request.
	 *
	 * @var array<string, true>
	 */
	private $checked = array();

	/**
	 * Chunk size of the file engine's content hash, 0 to take no hashes.
	 *
	 * @var int
	 */
	private $hash_chunk;

	/**
	 * Files put in place by this request, with the hash of the bytes written.
	 *
	 * @var list<array{path: string, sig: list<int>, hash: string, at?: int, live?: array{file: string, sig: list<int>, at: int}}>
	 */
	private $copied = array();

	/**
	 * Receives full lists of copied files, so this request never holds more than one.
	 *
	 * @var (callable(list<array{path: string, sig: list<int>, hash: string, at?: int, live?: array{file: string, sig: list<int>, at: int}}>): void)|null
	 */
	private $sink = null;

	/**
	 * Files per list handed to the sink.
	 *
	 * @var int
	 */
	private $sink_size = 0;

	/**
	 * Most chunk hashes kept in the cursor for one file. A larger file is hashed by seeding instead.
	 */
	public const MAX_HASH_CHUNKS = 1024;

	/**
	 * Most names of private files left out that the cursor keeps for the person. The rest is counted.
	 */
	public const MAX_LEFT_OUT = 20;

	/**
	 * Largest generated text file whose live URLs are rewritten. It is read whole, so this bounds memory.
	 */
	public const REWRITE_MAX_BYTES = 2097152;

	/**
	 * Live to staging rewriting for generated text files, null to copy them as is.
	 *
	 * @var Replacements|null
	 */
	private $rewrite;

	/**
	 * Constructor.
	 *
	 * @param CopyPlan          $plan        Plan.
	 * @param Filesystem        $reader      Filesystem for reading live.
	 * @param Filesystem        $writer      Filesystem for writing staging.
	 * @param int               $chunk_bytes Chunk size.
	 * @param int               $hash_chunk  Chunk size of the file engine's content hash, 0 to take no hashes.
	 * @param Replacements|null $rewrite     Live to staging rewriting for generated text files, null to copy them as is.
	 */
	public function __construct( CopyPlan $plan, Filesystem $reader, Filesystem $writer, int $chunk_bytes = self::CHUNK_BYTES, int $hash_chunk = 0, ?Replacements $rewrite = null ) {
		$this->rewrite     = $rewrite;
		$this->plan        = $plan;
		$this->reader      = $reader;
		$this->writer      = $writer;
		$this->chunk_bytes = max( 1, $chunk_bytes );
		$this->hash_chunk  = max( 0, $hash_chunk );
	}

	/**
	 * Hand the copied files over in lists of at most $size, as soon as a list
	 * is full, instead of keeping them all for copied().
	 *
	 * @param callable $sink Receives each full list.
	 * @param int      $size Files per list.
	 * @phpstan-param callable(list<array{path: string, sig: list<int>, hash: string, at?: int, live?: array{file: string, sig: list<int>, at: int}}>): void $sink
	 */
	public function hand_over( callable $sink, int $size ): void {
		$this->sink      = $sink;
		$this->sink_size = max( 1, $size );
	}

	/**
	 * Files this request put in place and not handed over yet, each with the content hash of the bytes
	 * written (decided for Daniel on 2026-11-19, at his request) and the
	 * staging file's size, times and inode right after it was put in place.
	 * The path is relative to the staging root.
	 *
	 * @return list<array{path: string, sig: list<int>, hash: string, at?: int, live?: array{file: string, sig: list<int>, at: int}}>
	 */
	public function copied(): array {
		return $this->copied;
	}

	/**
	 * Count the files and bytes copy() would write, without writing. One folder is one unit.
	 *
	 * @param array<string, mixed> $cursor Cursor from the last request, empty to start.
	 * @param StepBudget           $budget Budget of this request.
	 * @return array<string, mixed> Cursor to store.
	 */
	public function measure( array $cursor, StepBudget $budget ): array {
		$c = self::start( $cursor );

		while ( ! $c['finished'] && ! $budget->exhausted() ) {
			if ( null === $c['dir'] && ! $this->next_dir( $c ) ) {
				continue;
			}
			foreach ( $this->entries( $c ) as $entry ) {
				if ( null !== $entry['reason'] ) {
					continue;
				}
				if ( $entry['stat']->is_dir() ) {
					$c['queue'][] = $entry['relative'];
				} else {
					++$c['files'];
					$c['bytes'] += $entry['stat']->size();
				}
			}
			$c['dir'] = null;
			$budget->done();
		}

		return $c;
	}

	/**
	 * Copy until the budget is spent. A finished file or chunk is one unit.
	 *
	 * @param array<string, mixed> $cursor Cursor from the last request, empty to start.
	 * @param StepBudget           $budget Budget of this request.
	 * @return array<string, mixed> Cursor to store.
	 * @throws UnsafePath When a staging folder is reached through a symlink.
	 */
	public function copy( array $cursor, StepBudget $budget ): array {
		$c = self::start( $cursor );

		while ( ! $c['finished'] && ! $budget->exhausted() ) {
			if ( null !== $c['file'] ) {
				$this->copy_chunk( $c );
				$budget->done();
				continue;
			}
			if ( null === $c['dir'] ) {
				if ( $this->next_dir( $c ) ) {
					$this->ensure_dir( $this->target_dir( $c ), $this->source_dir( $c ), $this->plan->units()[ $c['unit'] ]['source'] );
				}
				continue;
			}

			$entry = $this->next_entry( $c );
			if ( null === $entry ) {
				$c['dir'] = null;
				continue;
			}
			$c['after'] = $entry['name'];

			if ( null !== $entry['reason'] ) {
				if ( '' !== $entry['reason'] ) {
					$c['skipped'][ $entry['reason'] ] = ( $c['skipped'][ $entry['reason'] ] ?? 0 ) + 1;
					$this->name_left_out( $c, $entry );
				}
				continue;
			}
			if ( $entry['stat']->is_dir() ) {
				$c['queue'][] = $entry['relative'];
				continue;
			}

			$unit      = $this->plan->units()[ $c['unit'] ];
			$generated = $this->plan->is_generated( $unit['kind'], $entry['relative'] );
			$c['file'] = array(
				'source'    => $entry['relative'],
				'path'      => '' === $unit['target'] ? $entry['relative'] : $unit['target'] . '/' . $entry['relative'],
				'size'      => $entry['stat']->size(),
				'offset'    => 0,
				'hashes'    => $this->hash_chunk > 0 && ! $generated ? array() : false,
				'generated' => $generated,
				'src'       => $entry['stat']->signature(),
			);
		}

		return $c;
	}

	/**
	 * Keep the name of a file left out because it holds secrets or a copy of the database.
	 *
	 * @param array<string, mixed>                                                       $c     Cursor.
	 * @param array{name: string, relative: string, stat: FileStat, reason: string|null} $entry Entry.
	 */
	private function name_left_out( array &$c, array $entry ): void {
		$unit = $this->plan->units()[ $c['unit'] ];
		if ( ! $entry['stat']->is_file() || ! CopyPlan::is_worth_naming( $unit['kind'], $entry['relative'], (string) $entry['reason'] ) ) {
			return;
		}
		++$c['left_out_count'];
		if ( count( $c['left_out'] ) < self::MAX_LEFT_OUT ) {
			$c['left_out'][] = PortableName::shown( '' === $unit['target'] ? $entry['relative'] : $unit['target'] . '/' . $entry['relative'] );
		}
	}

	/**
	 * Fill in a missing or empty cursor.
	 *
	 * @param array<string, mixed> $cursor Stored cursor.
	 * @return array<string, mixed>
	 */
	private static function start( array $cursor ): array {
		return array_merge(
			array(
				'unit'           => -1,
				'queue'          => array(),
				'dir'            => null,
				'after'          => '',
				'file'           => null,
				'files'          => 0,
				'bytes'          => 0,
				'skipped'        => array(),
				'left_out'       => array(),
				'left_out_count' => 0,
				'generated'      => array(
					'files'     => 0,
					'rewritten' => 0,
					'too_large' => 0,
				),
				'finished'       => false,
			),
			$cursor
		);
	}

	/**
	 * Move to the next queued folder, or the next unit. Returns whether a folder is current.
	 *
	 * @param array<string, mixed> $c Cursor.
	 */
	private function next_dir( array &$c ): bool {
		if ( array() !== $c['queue'] ) {
			$c['dir']   = (string) array_shift( $c['queue'] );
			$c['after'] = '';
			return true;
		}

		$units = $this->plan->units();
		++$c['unit'];
		if ( $c['unit'] >= count( $units ) ) {
			$c['finished'] = true;
			$c['unit']     = count( $units );
			return false;
		}
		$c['queue'] = array( '' );
		return false;
	}

	/**
	 * Classified entries of the current folder.
	 *
	 * @param array<string, mixed> $c Cursor.
	 * @return list<array{name: string, relative: string, stat: FileStat, reason: string|null}>
	 */
	private function entries( array $c ): array {
		$entries = array();
		foreach ( $this->names( $c ) as $name ) {
			$entry = $this->entry( $c, $name );
			if ( null !== $entry ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * The first entry after the cursor position, or null at the end of the folder.
	 *
	 * @param array<string, mixed> $c Cursor.
	 * @return array{name: string, relative: string, stat: FileStat, reason: string|null}|null
	 */
	private function next_entry( array $c ): ?array {
		$names = $this->names( $c );
		$count = count( $names );
		for ( $i = '' === $c['after'] ? 0 : self::first_after( $names, (string) $c['after'] ); $i < $count; $i++ ) {
			$entry = $this->entry( $c, $names[ $i ] );
			if ( null !== $entry ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Position of the first name sorting after a name, found by halving the
	 * sorted listing instead of reading it from the start for every entry.
	 *
	 * @param string[] $names Names sorted with SORT_STRING.
	 * @param string   $after Name.
	 * @param int|null $steps Receives the comparisons made.
	 * @param-out int      $steps
	 */
	public static function first_after( array $names, string $after, ?int &$steps = null ): int {
		$low   = 0;
		$high  = count( $names );
		$steps = 0;
		while ( $low < $high ) {
			$middle = intdiv( $low + $high, 2 );
			++$steps;
			if ( strcmp( $names[ $middle ], $after ) <= 0 ) {
				$low = $middle + 1;
			} else {
				$high = $middle;
			}
		}
		return $low;
	}

	/**
	 * Sorted names in the current folder, listed once per request.
	 *
	 * @param array<string, mixed> $c Cursor.
	 * @return list<string>
	 */
	private function names( array $c ): array {
		$key = $c['unit'] . ':' . $c['dir'];
		if ( null === $this->listing || $this->listing['key'] !== $key ) {
			$dir  = $this->source_dir( $c );
			$stat = $this->reader->stat( $dir );
			// The cursor is saved as JSON, so it holds portable names (see PortableName).
			$names = null !== $stat && $stat->is_dir() ? array_map( array( PortableName::class, 'encode' ), $this->reader->list_dir( $dir ) ) : array();
			sort( $names, SORT_STRING );
			$this->listing = array(
				'key'   => $key,
				'names' => $names,
			);
		}
		return $this->listing['names'];
	}

	/**
	 * Classify one entry. Null for names that are not entries at all.
	 *
	 * @param array<string, mixed> $c    Cursor.
	 * @param string               $name Name.
	 * @return array{name: string, relative: string, stat: FileStat, reason: string|null}|null
	 */
	private function entry( array $c, string $name ): ?array {
		$unit     = $this->plan->units()[ $c['unit'] ];
		$relative = '' === $c['dir'] ? $name : $c['dir'] . '/' . $name;
		$source   = $unit['source'] . '/' . PortableName::decode( $relative );
		$stat     = $this->reader->stat( $source );
		if ( null === $stat ) {
			return null;
		}

		$reason = null;
		try {
			PathGuard::normalize( $relative );
		} catch ( UnsafePath $e ) {
			$reason = 'unsafe_name';
		}

		if ( null === $reason && CopyPlan::KIND_ROOT === $unit['kind'] && $stat->is_dir() && in_array( $name, array( 'wp-admin', 'wp-includes', 'wp-content' ), true ) ) {
			$reason = '';
		} elseif ( null === $reason && CopyPlan::KIND_CONTENT === $unit['kind'] && 'uploads' === $relative ) {
			$reason = '';
		} elseif ( null === $reason && $stat->is_link() ) {
			$reason = CopyPlan::SKIP_SYMLINK;
		} elseif ( null === $reason && ! $stat->is_dir() && ! $stat->is_file() ) {
			$reason = CopyPlan::SKIP_SPECIAL;
		} elseif ( null === $reason && $stat->is_dir() && CopyPlan::KIND_ROOT !== $unit['kind'] ) {
			$reason = $this->plan->folder_reason( $source );
		}
		if ( null === $reason ) {
			$reason = $this->plan->reason( $unit['kind'], $relative, $stat->is_dir() );
		}

		return array(
			'name'     => $name,
			'relative' => $relative,
			'stat'     => $stat,
			'reason'   => $reason,
		);
	}

	/**
	 * Copy the next chunk of the current file, and put the file in place when it is complete.
	 *
	 * @param array<string, mixed> $c Cursor.
	 * @throws UnsafePath When the target folder is reached through a symlink.
	 */
	private function copy_chunk( array &$c ): void {
		$file   = $c['file'];
		$unit   = $this->plan->units()[ $c['unit'] ];
		$source = $unit['source'] . '/' . PortableName::decode( $file['source'] );
		$target = $this->plan->target_root() . '/' . PortableName::decode( $file['path'] );
		$dir    = dirname( $target );
		$this->ensure_dir( $dir, dirname( $source ), $unit['source'] );

		$part   = $dir . '/.sb-' . sha1( $file['path'] ) . '.part';
		$size   = (int) $file['size'];
		$offset = (int) $file['offset'];

		$generated = ! empty( $file['generated'] );
		$text      = $generated && CopyPlan::is_rewritable_text( (string) $file['source'] );
		if ( $text && null !== $this->rewrite && $size <= self::REWRITE_MAX_BYTES ) {
			$this->copy_rewritten( $c, $source, $part, $target );
			return;
		}

		// Cut a partial file back to what was recorded, so a repeated request writes the same bytes again.
		$existing = $this->writer->stat( $part );
		if ( null !== $existing && $existing->is_link() ) {
			throw new UnsafePath( 'A partial file in the staging folder is a symlink.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( null === $existing || $existing->size() < $offset ) {
			$offset = 0;
		}
		if ( null !== $existing && $existing->size() !== $offset ) {
			$this->writer->truncate( $part, $offset );
		}

		$hashes = $file['hashes'] ?? false;
		if ( 0 === $offset && false !== $hashes ) {
			$hashes = array();
		}

		$length = min( $this->chunk_bytes, $size - $offset );
		$bytes  = $length > 0 ? $this->reader->read( $source, $offset, $length ) : '';
		if ( 0 === $offset ) {
			$this->start_private( $part );
		}
		$this->writer->write_at( $part, $offset, $bytes );
		$start   = $offset;
		$offset += strlen( $bytes );
		$more    = $offset < $size && strlen( $bytes ) === $length;
		$hashes  = $this->hash_chunks( $hashes, $start, $bytes, ! $more );

		if ( $more ) {
			$c['file']['offset'] = $offset;
			$c['file']['hashes'] = $hashes;
			return;
		}

		// Complete, or the live file shrank while it was copied: keep what was read.
		FileRights::settle_copy( $part, $target, FileRights::with_group( $source ) );
		$this->writer->replace( $part, $target );
		FileRights::forget_code( $target );
		$placed = is_array( $hashes ) ? $this->writer->stat( $target ) : null;
		if ( is_array( $hashes ) && null !== $placed && $placed->is_file() && $placed->size() === $offset ) {
			$taken = array(
				'path' => (string) $file['path'],
				'sig'  => $placed->signature(),
				'hash' => ContentHash::of_chunks( array() === $hashes ? array( ContentHash::chunk( '' ) ) : $hashes ),
				// When the metadata was taken, so the staging index counts the file settled from then on.
				'at'   => time(),
			);
			// The same bytes are live's hash, when live's file kept its size, times and inode from the
			// start of the copy to its end. Otherwise only the staging hash is kept.
			$after = $this->reader->stat( $source );
			$was   = $file['src'] ?? null;
			if ( null !== $after && $after->is_file() && is_array( $was ) && $after->signature() === array_values( $was ) && $after->size() === $offset ) {
				$taken['live'] = array(
					'file' => $unit['source'] . '/' . $file['source'],
					'sig'  => $after->signature(),
					'at'   => time(),
				);
			}
			$this->copied[] = $taken;
			if ( null !== $this->sink && count( $this->copied ) >= $this->sink_size ) {
				( $this->sink )( $this->copied );
				$this->copied = array();
			}
		}
		if ( $generated ) {
			++$c['generated']['files'];
			if ( $text && null !== $this->rewrite ) {
				++$c['generated']['too_large'];
			}
		}
		++$c['files'];
		$c['bytes'] += $offset;
		$c['file']   = null;
	}

	/**
	 * Copy a small generated text file in one step with live URLs rewritten to staging URLs.
	 *
	 * The whole file is read and written again on a repeated request, so a
	 * retry writes the same bytes. No hash is recorded: file sync excludes
	 * generated folders.
	 *
	 * @param array<string, mixed> $c      Cursor.
	 * @param string               $source Live file.
	 * @param string               $part   Partial file beside the target.
	 * @param string               $target Staging file.
	 * @throws UnsafePath When the partial file is a symlink.
	 */
	private function copy_rewritten( array &$c, string $source, string $part, string $target ): void {
		$existing = $this->writer->stat( $part );
		if ( null !== $existing && $existing->is_link() ) {
			throw new UnsafePath( 'A partial file in the staging folder is a symlink.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( null !== $existing && 0 !== $existing->size() ) {
			$this->writer->truncate( $part, 0 );
		}

		$size  = (int) $c['file']['size'];
		$bytes = $size > 0 ? $this->reader->read( $source, 0, $size ) : '';
		$text  = null !== $this->rewrite ? $this->rewrite->apply_text( $bytes ) : $bytes;
		if ( $text !== $bytes ) {
			++$c['generated']['rewritten'];
		}
		unset( $bytes );
		$this->start_private( $part );
		$this->writer->write_at( $part, 0, $text );
		FileRights::settle_copy( $part, $target, FileRights::with_group( $source ) );
		$this->writer->replace( $part, $target );
		FileRights::forget_code( $target );

		++$c['generated']['files'];
		++$c['files'];
		$c['bytes'] += strlen( $text );
		$c['file']   = null;
	}

	/**
	 * Start an empty partial file others cannot read: it may become the copy of a private file.
	 *
	 * @param string $part Partial file.
	 */
	private function start_private( string $part ): void {
		$this->writer->write_at( $part, 0, '' );
		$now = FileRights::of( $part );
		if ( null !== $now ) {
			FileRights::give( $part, FileRights::private_file( $now ) );
		}
	}

	/**
	 * Add the content hash chunks of bytes just written at an offset, or
	 * false once the file can no longer be hashed this way: the chunks went
	 * out of step with the hash chunk size, or the file has too many chunks.
	 *
	 * @param list<string>|false|mixed $hashes Chunk hashes of the bytes before the offset.
	 * @param int                      $offset Where the bytes were written.
	 * @param string                   $bytes  Bytes written.
	 * @param bool                     $last   Whether these are the file's last bytes.
	 * @return list<string>|false
	 */
	private function hash_chunks( $hashes, int $offset, string $bytes, bool $last ) {
		if ( ! is_array( $hashes ) || $this->hash_chunk < 1 || count( $hashes ) * $this->hash_chunk !== $offset ) {
			return false;
		}
		$length = strlen( $bytes );
		if ( ! $last && 0 !== $length % $this->hash_chunk ) {
			return false;
		}
		$hashes = array_values( array_map( 'strval', $hashes ) );
		for ( $at = 0; $at < $length; $at += $this->hash_chunk ) {
			$hashes[] = ContentHash::chunk( (string) substr( $bytes, $at, $this->hash_chunk ) );
		}
		return count( $hashes ) > self::MAX_HASH_CHUNKS ? false : $hashes;
	}

	/**
	 * Create a staging folder, refusing any symlink on the way from the staging root.
	 *
	 * @param string $dir  Absolute folder inside the staging root.
	 * @param string $live Live folder it is the copy of.
	 * @param string $from Live folder the unit starts in.
	 * @throws UnsafePath When it is outside the root or reached through a symlink.
	 */
	private function ensure_dir( string $dir, string $live, string $from ): void {
		if ( isset( $this->checked[ $dir ] ) ) {
			return;
		}

		$root = $this->plan->target_root();
		if ( $dir !== $root && 0 !== strpos( $dir, $root . '/' ) ) {
			throw new UnsafePath( 'Writes must stay inside the staging folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$parent = $this->writer->stat( dirname( $root ) );
		if ( null === $parent || ! $parent->is_dir() ) {
			throw new UnsafePath( 'The folder that holds the staging folder must exist.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		// The live folder each staging folder is the copy of, up to the folder the unit starts in.
		$copy_of = array();
		$folder  = $dir;
		while ( $folder !== $root && ( $live === $from || 0 === strpos( $live, $from . '/' ) ) ) {
			$copy_of[ $folder ] = $live;
			$folder             = dirname( $folder );
			$live               = dirname( $live );
		}

		$current  = $root;
		$segments = $dir === $root ? array() : explode( '/', substr( $dir, strlen( $root ) + 1 ) );
		$this->check_dir( $current );
		foreach ( $segments as $segment ) {
			$current .= '/' . $segment;
			$this->check_dir( $current, $copy_of[ $current ] ?? null );
		}

		$this->checked[ $dir ] = true;
	}

	/**
	 * Create one folder if missing and refuse anything that is not a plain folder.
	 *
	 * @param string      $dir  Absolute folder.
	 * @param string|null $live Live folder it is the copy of. A new folder is as private as that one.
	 * @throws UnsafePath When it is a symlink or a file.
	 */
	private function check_dir( string $dir, ?string $live = null ): void {
		$stat = $this->writer->stat( $dir );
		if ( null === $stat ) {
			$rights = null === $live ? null : FileRights::with_group( $live );
			if ( null === $live || null === $rights ) {
				$this->writer->mkdir_p( $dir );
			} else {
				FileRights::make_folder( $this->writer, $dir, FileRights::for_folder( $rights ), $rights[1], FileRights::hands_on( $live ) );
			}
			$stat = $this->writer->stat( $dir );
		}
		if ( null === $stat || $stat->is_link() || ! $stat->is_dir() ) {
			throw new UnsafePath( 'A folder in the staging site is not a plain folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}

	/**
	 * Absolute live folder of the cursor.
	 *
	 * @param array<string, mixed> $c Cursor.
	 */
	private function source_dir( array $c ): string {
		$unit = $this->plan->units()[ $c['unit'] ];
		return '' === $c['dir'] ? $unit['source'] : $unit['source'] . '/' . PortableName::decode( $c['dir'] );
	}

	/**
	 * Absolute staging folder of the cursor.
	 *
	 * @param array<string, mixed> $c Cursor.
	 */
	private function target_dir( array $c ): string {
		$base = $this->target_root_of( $this->plan->units()[ $c['unit'] ] );
		return '' === $c['dir'] ? $base : $base . '/' . PortableName::decode( $c['dir'] );
	}

	/**
	 * Absolute staging folder of a unit.
	 *
	 * @param array{kind: string, source: string, target: string} $unit Unit.
	 */
	private function target_root_of( array $unit ): string {
		return '' === $unit['target'] ? $this->plan->target_root() : $this->plan->target_root() . '/' . $unit['target'];
	}
}
