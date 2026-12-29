<?php
/**
 * Data files a plugin or theme keeps writing while its folder is prepared.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\Kernel\Recovery\Rollback;

defined( 'ABSPATH' ) || exit;

/**
 * Some plugins write a counter, a list or a cached answer in their own folder at every visit. On a busy site such a
 * file never stays as it was between the moment a folder is copied and the moment it is switched. It belongs to the
 * site and no review holds it, so its newest state goes into the new folder at the last moment, again once the old
 * folder is moved aside (PackageChanges). Every other file that changes still stops the switch: code, files the job
 * itself changes or removes, and databases, whose copy could be cut in the middle of a write.
 *
 * A plugin that writes such a file on both sites is asked about in the review as every conflict is. The answer of the
 * person holds for what the plugin writes until the switch, or no answer could ever be carried out.
 */
final class BusyFiles {

	/** Most files carried in one go: they are copied while the folder is away. */
	public const MAX_FILES = 200;

	/** Most bytes carried in one go. */
	public const MAX_BYTES = 8388608;

	/** Kinds of files that hold data, never code. A name without an ending counts as data too. */
	private const DATA = '/^(?:[^.]+|.+\.(?:txt|json|jsonl|ndjson|csv|tsv|dat|data|ser|xml|log|cache|tmp|lock|html?|gz|jpe?g|png|gif|webp|avif))$/i';

	/** How often a file is read again when it changes while it is read. */
	private const TRIES = 5;

	/** Microseconds without a write after which a file whose folder is moved aside counts as finished. */
	public const REST = 250000;

	/** Rounds of REST before the old folders come back: a second, as another try follows. */
	public const ROUNDS = 4;

	/** Microseconds between two looks at a file on the site that may be half written. */
	public const LOOK_AGAIN = 500000;

	/** Seconds after which a file that became smaller, or lost more than half, counts as meant so: few requests live longer. */
	private const SMALLER = 2;
	private const CUT     = 60;

	/** Seconds a job waits for smaller files in all, so files that take turns at it do not hold it for ever. */
	public const LONGEST_WAIT = 180;

	/** Looks at a file of the other site after it was copied, and the microseconds before each. */
	public const LOOKS = 3;
	public const BLINK = 20000;

	/**
	 * Seconds a file of the other site must stay as it is before a copy of it counts, and the seconds a job waits for that
	 * in all. A plugin may write a long file in parts with pauses in between, and nothing on this site waits for it.
	 */
	public const SETTLED   = 2;
	public const LONG_LOOK = 15;

	/** Mark on the result of an item whose file the switch of its folder put in place (is_placed()). */
	public const PLACED = 'placed_by_switch';

	/** Excluded files that are data all the same, when their name says so. A log always is. */
	private const EXCLUDED_DATA = array( Exclusions::CACHE, Exclusions::GENERATED, Exclusions::TEMPORARY, Exclusions::SESSION );

	/**
	 * What pause() does instead of sleeping, for tests.
	 *
	 * @var (callable(int):void)|null
	 */
	private static $sleeper = null;

	/**
	 * Replace the sleep of pause(), or put it back.
	 *
	 * @param callable|null $sleeper Gets the microseconds.
	 */
	public static function sleep_with( ?callable $sleeper ): void {
		self::$sleeper = $sleeper;
	}

	/**
	 * Give other requests time to finish what they write.
	 *
	 * @param int $microseconds How long.
	 */
	public static function pause( int $microseconds ): void {
		if ( null !== self::$sleeper ) {
			( self::$sleeper )( $microseconds );
			return;
		}
		usleep( $microseconds );
	}

	/**
	 * Seconds a file of the site may stay smaller than it was before that counts as meant.
	 *
	 * @param int $size  Size now.
	 * @param int $whole Size when it last counted as whole.
	 */
	public static function patience( int $size, int $whole ): int {
		if ( $size >= $whole ) {
			return 0;
		}
		return 2 * $size < $whole ? self::CUT : self::SMALLER;
	}

	/**
	 * Whether a file may change until the switch.
	 *
	 * @param string              $path     Portable path on the site.
	 * @param array<string,mixed> $state    Preparation: renames, files and deleted.
	 * @param array<string,bool>  $reviewed Paths of the files the job looks after itself, as keys.
	 */
	public static function may_change( string $path, array $state, array $reviewed = array() ): bool {
		if ( isset( $reviewed[ $path ] ) || ( isset( $state['files'][ $path ] ) && ! $state['files'][ $path ]['local'] ) || in_array( $path, $state['deleted'], true ) ) {
			return false;
		}
		$package = Packages::of( $path );
		foreach ( $state['renames'] as $rename ) {
			if ( $rename['target'] !== $package ) {
				continue;
			}
			if ( ! $rename['install'] || $path === $package ) {
				return false; // Nothing takes its place, or it is a plugin of one file.
			}
			$reason = Exclusions::defaults()->reason( $path, false );
			if ( Exclusions::LOG === $reason ) {
				return true;
			}
			return ( null === $reason || in_array( $reason, self::EXCLUDED_DATA, true ) ) && 1 === preg_match( self::DATA, basename( $path ) );
		}
		return false;
	}

	/**
	 * Whether a file is one a plugin or theme may write by itself in its own folder: data by its name, never code, never
	 * excluded, and not a plugin of one file.
	 *
	 * @param string $path Portable path.
	 */
	public static function is_data( string $path ): bool {
		$package = Packages::of( $path );
		return $path !== $package && in_array( Packages::kind( $package ), array( Packages::PLUGIN, Packages::THEME ), true )
			&& null === Exclusions::defaults()->reason( $path, false ) && 1 === preg_match( self::DATA, basename( $path ) );
	}

	/**
	 * Whether the switch of its folder already put a data file in place. Its plugin may have written in it since, which is
	 * a change after the job: the job has nothing left to write or compare.
	 *
	 * @param JobItem $item Item of a file.
	 */
	public static function is_placed( JobItem $item ): bool {
		return FileAdapter::TYPE === $item->type && ! empty( $item->result[ self::PLACED ] );
	}

	/**
	 * Whether a person kept the receiving site's version of a data file in the review. Both sites may go on writing theirs.
	 *
	 * @param JobItem     $item Item of a file.
	 * @param string|null $path Its portable path.
	 */
	public static function is_kept( JobItem $item, ?string $path ): bool {
		return null !== $path && Action::ADOPT === $item->action && self::is_data( $path )
			&& in_array( $item->plan_string( 'resolution' ), array( Resolution::KEEP_DESTINATION, Resolution::PRESERVE_DESTINATION ), true );
	}

	/**
	 * Whether a person chose, in the review, to write over a data file that both sites changed. What the plugin writes in it
	 * after that is written over too, with a copy.
	 *
	 * @param JobItem $item Item of a file.
	 * @param string  $path Its portable path.
	 * @param bool    $undo Whether an Undo asked.
	 */
	public static function is_given_up( JobItem $item, string $path, bool $undo ): bool {
		return Action::UPDATE === $item->action && ( $undo ? Rollback::RESTORE_ANYWAY : Resolution::KEEP_SOURCE ) === $item->plan_string( 'resolution' ) && self::is_data( $path );
	}

	/**
	 * The preparation with what was carried since its inventory, which is written only once.
	 *
	 * @param array<string,mixed> $state Preparation. A null in "carried" stands for a file that is not in the new folder, one
	 *                                   in "given_up" for a file no copy was made of yet.
	 * @return array<string,mixed>
	 */
	public static function over( array $state ): array {
		foreach ( array_filter( (array) ( $state['given_up'] ?? array() ) ) as $path => $payload ) {
			$state['before'][ $path ] = $payload;
		}
		foreach ( (array) ( $state['read_again'] ?? array() ) as $path => $payload ) {
			$state['files'][ $path ]['payload'] = $payload;
		}
		foreach ( (array) ( $state['carried'] ?? array() ) as $path => $payload ) {
			if ( null === $payload ) {
				unset( $state['files'][ $path ], $state['before'][ $path ] );
				continue;
			}
			$state['before'][ $path ] = $payload;
			$state['files'][ $path ]  = array(
				'payload' => $payload,
				'local'   => true,
			);
		}
		return $state;
	}

	/**
	 * Copy a file as it is now. Only a copy nothing wrote into meanwhile counts.
	 *
	 * @param FileSite $site  Site.
	 * @param string   $from  Absolute file.
	 * @param string   $copy  Absolute new file.
	 * @param int      $room  Most bytes it may have.
	 * @param int      $chunk Size of a part.
	 * @return array{size:int,hash:string}|false|null Null when the file is gone, false when it does not hold still or is
	 *                                                too large.
	 */
	public static function copy( FileSite $site, string $from, string $copy, int $room, int $chunk ) {
		$fs = $site->fs();
		for ( $try = 0; $try < self::TRIES; $try++ ) {
			$stat = $fs->stat( $from );
			if ( null === $stat ) {
				return null;
			}
			if ( ! $stat->is_file() || $stat->size() > $room ) {
				return false;
			}
			$fs->delete( $copy );
			$fs->write_at( $copy, 0, '' );
			$rights = FileRights::of( $copy );
			if ( null !== $rights ) {
				FileRights::give( $copy, FileRights::private_file( $rights ) );
			}
			$hashes = array();
			$limit  = max( 1, $stat->size() );
			for ( $offset = 0; $offset < $limit; $offset += $chunk ) {
				$length = min( $chunk, $stat->size() - $offset );
				try {
					$bytes = $fs->read( $from, $offset, $length );
				} catch ( \RuntimeException $gone ) {
					continue 2; // Removed or cut short since: looked at again.
				}
				if ( strlen( $bytes ) !== $length ) {
					continue 2;
				}
				$fs->write_at( $copy, $offset, $bytes );
				$hashes[] = ContentHash::chunk( $bytes );
			}
			$after = $fs->stat( $from );
			if ( null !== $after && $after->signature() === $stat->signature() ) {
				return array(
					'size' => $stat->size(),
					'hash' => ContentHash::of_chunks( $hashes ),
				);
			}
		}
		return null === $fs->stat( $from ) ? null : false;
	}
}
