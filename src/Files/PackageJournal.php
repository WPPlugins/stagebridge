<?php
/**
 * Durable, recoverable package renames.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * A journal is written before any rename. Recovery infers a rename completed
 * from the three paths, even if the process died before saving its receipt.
 * Rollback intent is durable before any reverse rename. Only when it cannot be
 * written at all, on a full disk, the old folders go back without it: moving a
 * folder needs no room, and a site without its plugin is worse than a journal
 * that is behind. Room for the notes is set aside before anything moves.
 *
 * @phpstan-type Rename array{target:string,build:string,old:string,existed:bool,install:bool}
 * @phpstan-type Journal array{phase:string,renames:list<Rename>,completed?:int,installing?:int,set_aside?:list<string>,again?:bool,stopped?:int}
 */
final class PackageJournal {

	/**
	 * Destination file configuration.
	 *
	 * @var FileSite
	 */
	private $site;

	/**
	 * Protected preparation state path.
	 *
	 * @var string
	 */
	private $file;

	/** Bytes set aside in the lock file during a switch, for the notes a rollback has to write. */
	private const ROOM = 65536;

	/** Mark of an ended switch that its job may start again, after it compared the folders again. */
	private const AGAIN = 'again';

	/** Code of a refusal of the moved aside folders that may be over at the next try. */
	public const TRY_AGAIN = 1;

	/** Journal key: how often this switch stopped or went back before anything new was in place. */
	private const STOPPED = 'stopped';

	/** After so many of those the job ends without the change, so a server that stops every try ends somewhere. */
	private const MOST_STOPS = 3;

	/**
	 * Lock file while locked() runs.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/** Journal key: files written while a folder was away and set aside, by portable path. */
	private const SET_ASIDE = 'set_aside';

	/**
	 * Constructor.
	 *
	 * @param FileSite $site Site.
	 * @param string   $file Contained journal path.
	 */
	public function __construct( FileSite $site, string $file ) {
		$this->site = $site;
		$this->file = $file;
	}

	/**
	 * Finish a switch or its rollback. No cleanup, activation or commit here.
	 *
	 * A switch that has every folder in place, because it never moved one or put all of them back without room to
	 * note it, never goes forward from here: nobody compared the folders since. Its job may start it again (AGAIN).
	 * Nor does one that stopped with old folders moved aside and nothing new in place yet: its last look at them
	 * (start()) may not have ended, so a file written at the last moment could be missing in the new folder.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param Journal $state
	 * @throws \RuntimeException When a rename fails, after attempting rollback.
	 */
	public function recover( array $state ): void {
		if ( ! self::valid_state( $state ) ) {
			throw new \RuntimeException( 'The supplied package switch journal is invalid.' );
		}
		$this->locked(
			function (): void {
				/**
				 * State read from protected storage.
				 *
				 * @var Journal|null $latest
				 */
				$latest = $this->site->storage()->read_json( $this->file );
				if ( null === $latest || ! self::valid_state( $latest ) ) {
					throw new \RuntimeException( 'The package switch journal is unreadable and needs attention.' );
				}
				$this->clear_links( $latest );
				if ( 'switching' === $latest['phase'] && $this->all_in_place( $latest['renames'] ) ) {
					$latest['phase']       = 'rolled_back';
					$latest[ self::AGAIN ] = true;
					unset( $latest['installing'], $latest['completed'] );
					$this->site->storage()->write_json( $this->file, $latest );
					return;
				}
				if ( 'switching' === $latest['phase'] && 0 === ( $latest['completed'] ?? 0 ) && ! isset( $latest['installing'] ) ) {
					$latest['phase'] = 'rollback';
					self::count_stop( $latest );
					$this->noted( $latest );
				}
				$this->perform( $latest );
			}
		);
	}

	/**
	 * Count a switch that ends before anything new was in place. Its job may start it again, a few times.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param Journal $state
	 */
	private static function count_stop( array &$state ): void {
		$state[ self::STOPPED ] = ( $state[ self::STOPPED ] ?? 0 ) + 1;
		$state[ self::AGAIN ]   = $state[ self::STOPPED ] < self::MOST_STOPS;
	}

	/**
	 * Whether every old folder is where it was and every new one still waits beside it.
	 *
	 * @param array<string,mixed>[] $renames Rename plan.
	 * @phpstan-param list<Rename> $renames
	 */
	private function all_in_place( array $renames ): bool {
		$fs = $this->site->fs();
		foreach ( $renames as $rename ) {
			$this->validate( $rename );
			if ( null !== $fs->stat( $this->path( $rename['old'] ) ) || ( $rename['install'] && null === $fs->stat( $this->path( $rename['build'] ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Start exactly once under the same lock used by early request recovery.
	 *
	 * @param array<string,mixed>[] $renames Planned renames.
	 * @phpstan-param list<Rename> $renames
	 * @param callable|null         $recheck Final validation under the journal lock.
	 * @param callable|null         $moved   Validation of the old folders once all are moved aside, before anything new is
	 *                                       put in place. Run only after $recheck ran in this call: a throw rolls back.
	 */
	public function start( array $renames, ?callable $recheck = null, ?callable $moved = null ): void {
		$this->locked(
			function () use ( $renames, $recheck, $moved ): void {
				/**
				 * State read from protected storage.
				 *
				 * @var Journal|null $state
				 */
				$state = $this->site->storage()->read_json( $this->file );
				if ( null === $state && null !== $this->site->fs()->stat( $this->file ) ) {
					throw new \RuntimeException( 'The package switch journal is unreadable and needs attention.' );
				}
				if ( null === $state || ( null !== $recheck && self::may_start_again( $state ) ) ) {
					if ( null !== $recheck ) {
						$recheck();
					}
					// A switch that starts again still names what its first try set aside.
					$aside   = self::files_set_aside( $state ?? array() );
					$stopped = (int) ( $state[ self::STOPPED ] ?? 0 );
					$state   = array(
						'phase'   => 'switching',
						'renames' => $renames,
					) + ( array() === $aside ? array() : array( self::SET_ASIDE => $aside ) ) + ( 0 === $stopped ? array() : array( self::STOPPED => $stopped ) );
					$this->site->storage()->write_json( $this->file, $state );
				} else {
					// A switch an earlier request started: what that request's check read is gone with it.
					$moved = null;
				}
				if ( ! self::valid_state( $state ) ) {
					throw new \RuntimeException( 'The package switch journal is invalid and needs attention.' );
				}
				$this->site->announce_switch( $this->file );
				$this->clear_links( $state );
				$this->perform( $state, $moved );
			}
		);
	}

	/**
	 * Whether a switch ended with every folder in place and only waits for its job to compare them again.
	 *
	 * @param array<string,mixed> $state Journal.
	 */
	public static function may_start_again( array $state ): bool {
		return 'rolled_back' === ( $state['phase'] ?? null ) && ! empty( $state[ self::AGAIN ] );
	}

	/**
	 * Reject empty, truncated or unrecognized journals before inferring paths.
	 *
	 * @param array<string,mixed> $state Untrusted decoded journal.
	 */
	public static function valid_state( array $state ): bool {
		return is_array( $state['renames'] ?? null ) && in_array( $state['phase'] ?? null, array( 'switching', 'rollback', 'switched', 'rolled_back' ), true );
	}

	/**
	 * Run rename work with the journal lock held.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param Journal $state
	 * @param callable|null       $moved Validation once every old folder is moved aside (start()).
	 * @throws \Exception When switching fails, after rollback was attempted.
	 * @throws \RuntimeException When a required build is missing.
	 */
	private function perform( array $state, ?callable $moved = null ): void {
		if ( ! in_array( $state['phase'], array( 'switching', 'rollback' ), true ) ) {
			return;
		}
		$fs = $this->site->fs();
		foreach ( $state['renames'] as $rename ) {
			$this->validate( $rename );
		}
		try {
			if ( 'rollback' === $state['phase'] ) {
				$this->rollback( $state );
				return;
			}
			$this->set_room_aside();
			// Phase one removes every old package before any new code becomes visible.
			foreach ( $state['renames'] as $index => $rename ) {
				$target = $this->path( $rename['target'] );
				$build  = $this->path( $rename['build'] );
				$old    = $this->path( $rename['old'] );
				if ( $rename['install'] && null === $fs->stat( $build ) && null === $fs->stat( $old ) && $index >= ( $state['completed'] ?? 0 ) && ! ( ( $state['installing'] ?? -1 ) === $index && null !== $fs->stat( $target ) ) ) {
					throw new \RuntimeException( 'A package build is missing; the switch needs attention.' );
				}
				if ( $rename['existed'] && null === $fs->stat( $old ) && null !== $fs->stat( $target ) ) {
					$fs->replace( $target, $old );
				}
			}
			if ( null !== $moved && 0 === ( $state['completed'] ?? 0 ) && ! isset( $state['installing'] ) ) {
				// A save made on a file between the check and the move went into the folder now moved aside: read once
				// more while nothing new is in place, so a throw puts the old folders back with that save (rollback).
				$moved();
			}
			// Phase two installs builds. Path evidence covers a crash before a receipt.
			foreach ( $state['renames'] as $index => $rename ) {
				$this->clear_links( $state );
				$target = $this->path( $rename['target'] );
				$build  = $this->path( $rename['build'] );
				if ( $rename['install'] && null !== $fs->stat( $build ) ) {
					$state['installing'] = $index;
					$this->site->storage()->write_json( $this->file, $state );
					$this->put_in_place( $build, $target, $rename['target'], $state );
				} elseif ( $rename['install'] && null === $fs->stat( $target ) ) {
					throw new \RuntimeException( 'A package build is missing; the switch needs attention.' );
				}
				$state['completed'] = $index + 1;
				unset( $state['installing'] );
				$this->site->storage()->write_json( $this->file, $state );
			}
			$this->invalidate( $state['renames'] );
			$state['phase'] = 'switched';
			$this->site->storage()->write_json( $this->file, $state );
		} catch ( \Exception $e ) {
			$this->free_room();
			$state['phase'] = 'rollback';
			if ( $e instanceof SourceChanged && self::TRY_AGAIN === $e->getCode() ) {
				self::count_stop( $state );
			}
			$noted = $this->noted( $state );
			$this->reverse( $state );
			$state['phase'] = 'rolled_back';
			if ( $noted ) {
				$this->site->storage()->write_json( $this->file, $state );
			} else {
				// Still "switching" on the disk. A later request with room finds every folder in place (recover()).
				$this->noted( $state );
			}
			throw $e;
		} finally {
			$this->free_room();
		}
	}

	/**
	 * Take room on the disk before anything moves, so a full disk stops the switch while every folder is in place.
	 *
	 * @throws \RuntimeException When there is none.
	 */
	private function set_room_aside(): void {
		if ( null === $this->lock ) {
			return;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged -- The lock's own descriptor; a full disk is the answer asked for, not a warning.
		$written = @fwrite( $this->lock, str_repeat( ' ', self::ROOM ) );
		if ( self::ROOM !== $written || ! @fflush( $this->lock ) || ( function_exists( 'fsync' ) && ! @fsync( $this->lock ) ) ) {
			throw new \RuntimeException( 'The disk has no room left, so the packages were not switched.' );
		}
		// phpcs:enable
	}

	/**
	 * Give the room back.
	 */
	private function free_room(): void {
		if ( null !== $this->lock ) {
			ftruncate( $this->lock, 0 );
			rewind( $this->lock );
		}
	}

	/**
	 * Save the journal, or say that it could not be saved.
	 *
	 * @param array<string,mixed> $state Journal.
	 */
	private function noted( array $state ): bool {
		try {
			$this->site->storage()->write_json( $this->file, $state );
			return true;
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Serialize recovery and the coordinator across PHP workers.
	 *
	 * @param callable():void $work Work under the lock.
	 * @throws \RuntimeException When the lock cannot be acquired.
	 */
	public function locked( callable $work ): void {
		$storage = $this->site->storage();
		$path    = $storage->path( ProtectedStorage::AREA_JOBS, substr( basename( $this->file ), 0, -5 ) . '.bin' );
		$storage->size( $path ); // Validates the storage folders before opening a native descriptor.
		$stat = $this->site->fs()->stat( $path );
		if ( null !== $stat && ! $stat->is_file() ) {
			throw new \RuntimeException( 'The package switch lock is not a regular file.' );
		}
		$storage->ensure();
		$lock = fopen( $path, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock needs a local file descriptor; byte I/O remains behind Filesystem.
		if ( false === $lock ) {
			throw new \RuntimeException( 'Cannot open the package switch lock.' );
		}
		if ( null === $stat ) {
			$storage->seal( $path );
		}
		try {
			if ( ! flock( $lock, LOCK_EX ) ) {
				throw new \RuntimeException( 'Cannot acquire the package switch lock.' );
			}
			$this->lock = $lock;
			$work();
		} finally {
			$this->lock = null;
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the lock descriptor.
		}
	}

	/**
	 * Reverse all completed renames, including earlier packages.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param Journal $state
	 */
	private function rollback( array $state ): void {
		$this->reverse( $state );
		$state['phase'] = 'rolled_back';
		$this->site->storage()->write_json( $this->file, $state );
	}

	/**
	 * The renames of a rollback.
	 *
	 * @param array<string,mixed> $state Journal, which names what was set aside.
	 * @phpstan-param Journal $state
	 */
	private function reverse( array &$state ): void {
		$fs = $this->site->fs();
		$this->clear_links( $state );
		foreach ( array_reverse( $state['renames'], true ) as $index => $rename ) {
			$target = $this->path( $rename['target'] );
			$build  = $this->path( $rename['build'] );
			$old    = $this->path( $rename['old'] );
			if ( $rename['install'] && ( null !== $fs->stat( $old ) || $index < ( $state['completed'] ?? 0 ) || ( $state['installing'] ?? -1 ) === $index ) && null === $fs->stat( $build ) && null !== $fs->stat( $target ) ) {
				$fs->replace( $target, $build );
			}
		}
		// Remove all new code before restoring any old code, also during rollback.
		foreach ( array_reverse( $state['renames'] ) as $rename ) {
			$this->clear_links( $state );
			$target = $this->path( $rename['target'] );
			$old    = $this->path( $rename['old'] );
			if ( $rename['existed'] && null !== $fs->stat( $old ) ) {
				$this->put_in_place( $old, $target, $rename['target'], $state );
			}
		}
		$this->invalidate( $state['renames'] );
	}

	/**
	 * Move a folder, or the file of a one file plugin, to its place on the site.
	 *
	 * While the place is empty, a plugin that writes a log or a cache, or a person, can make it again. What is there
	 * then is not the package: taken for it, the site would be left without the plugin or theme. It goes into the
	 * folder that is put in place, unless that has a file of the same name (take_in()).
	 *
	 * @param string              $from    Absolute folder or file.
	 * @param string              $to      Absolute place.
	 * @param string              $package Portable path of the place.
	 * @param array<string,mixed> $state   Journal, which names what was set aside.
	 * @phpstan-param Journal $state
	 * @throws \RuntimeException When it cannot be moved.
	 */
	private function put_in_place( string $from, string $to, string $package, array &$state ): void {
		$fs = $this->site->fs();
		for ( $try = 1; ; $try++ ) {
			try {
				$there = $fs->stat( $to );
				if ( 5 === $try && null !== $there && $there->is_dir() ) {
					// PHP cannot empty it, such as a folder another account of the server made. It can still be renamed.
					// Beside the plugins it is named on Home until a person takes it away (PackageCleanup::collect()).
					$this->name( $package, $state );
					$fs->replace( $to, dirname( $to ) . '/.sb-old-' . bin2hex( random_bytes( 16 ) ) );
				} elseif ( null !== $there ) {
					$this->take_in( $to, $from, $package, $state );
				}
				$fs->replace( $from, $to );
				return;
			} catch ( \RuntimeException $e ) {
				if ( $try >= 8 || null === $fs->stat( $from ) || null === $fs->stat( $to ) ) {
					throw $e;
				}
				// Made once more in between.
			}
		}
	}

	/**
	 * Move what was written at an empty place into the folder that belongs there.
	 *
	 * A file the folder already has stays, live's own as well as a pulled one: a request that found it missing for a
	 * moment starts it again empty, and that must never replace what a plugin collected in it. The one written in that
	 * moment is set aside and named in the result, because nobody can tell it from a person's save. Only the file of a
	 * one file plugin gives way to a newer one: no plugin makes itself again, and the job then says it changed.
	 *
	 * @param string              $written Absolute path of what was written.
	 * @param string              $into    Absolute path in the folder that belongs there.
	 * @param string              $path    Portable path of both on the site.
	 * @param array<string,mixed> $state   Journal.
	 * @phpstan-param Journal $state
	 */
	private function take_in( string $written, string $into, string $path, array &$state ): void {
		$fs    = $this->site->fs();
		$new   = $fs->stat( $written );
		$there = $fs->stat( $into );
		if ( null === $new ) {
			return;
		}
		if ( null !== $there && $new->is_dir() && $there->is_dir() ) {
			// Last names first: what belongs to a file that is set aside, such as the log of a small database beside it,
			// goes with it, also when the request dies in between.
			$names = array_reverse( $fs->list_dir( $written ) );
			foreach ( $names as $name ) {
				if ( $this->goes_with_another( $written, $into, $name, $names ) ) {
					$this->set_aside( $written . '/' . $name, $into . '/' . $name, $path . '/' . PortableName::encode( $name ), $state );
					continue;
				}
				$this->take_in( $written . '/' . $name, $into . '/' . $name, $path . '/' . PortableName::encode( $name ), $state );
			}
			$fs->remove_empty_dir( $written );
			return;
		}
		if ( null !== $there && ( ! $new->is_file() || ! $there->is_file() || 2 !== count( explode( '/', $path ) ) ) ) {
			$this->set_aside( $written, $into, $path, $state );
			return;
		}
		if ( null !== $there ) {
			$this->keep( $into, $path );
		}
		$fs->replace( $written, $into );
	}

	/**
	 * Whether a new file belongs to one that will be set aside: its name is that name and more, as in data.db-wal. Put
	 * beside the data.db that stays, it would change it.
	 *
	 * @param string   $written Absolute folder of what was written.
	 * @param string   $into    Absolute folder that belongs there.
	 * @param string   $name    File name.
	 * @param string[] $names   All names in the written folder.
	 */
	private function goes_with_another( string $written, string $into, string $name, array $names ): bool {
		$fs = $this->site->fs();
		if ( null !== $fs->stat( $into . '/' . $name ) ) {
			return false;
		}
		foreach ( $names as $other ) {
			if ( strlen( $other ) >= strlen( $name ) || 0 !== strpos( $name, $other ) || ctype_alnum( $name[ strlen( $other ) ] ) ) {
				continue;
			}
			$there = $fs->stat( $into . '/' . $other );
			if ( null !== $there && $there->is_file() && ! $this->same_file( $written . '/' . $other, $into . '/' . $other ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Set aside what was written where the folder has a file of its own, and note its name for the result.
	 *
	 * @param string              $written Absolute path of what was written.
	 * @param string              $into    Absolute path of the file that stays.
	 * @param string              $path    Portable path of both on the site.
	 * @param array<string,mixed> $state   Journal.
	 * @phpstan-param Journal $state
	 */
	private function set_aside( string $written, string $into, string $path, array &$state ): void {
		$fs   = $this->site->fs();
		$stat = $fs->stat( $written );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $written ) as $name ) {
				$this->set_aside( $written . '/' . $name, $into . '/' . $name, $path . '/' . PortableName::encode( $name ), $state );
			}
			$fs->remove_empty_dir( $written );
			return;
		}
		if ( $this->same_file( $written, $into ) ) {
			$fs->delete( $written );
			return;
		}
		$this->name( $path, $state );
		if ( $stat->is_file() ) {
			$this->keep( $written, $path );
		} else {
			// A link is taken away itself, never what it points to.
			$fs->delete( $written );
		}
	}

	/**
	 * Note the name of something set aside before it goes, so a request that dies there still names it. On a full disk
	 * the next note of the switch has it too.
	 *
	 * @param string              $path  Portable path.
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param Journal $state
	 */
	private function name( string $path, array &$state ): void {
		if ( ! in_array( $path, self::files_set_aside( $state ), true ) ) {
			$state[ self::SET_ASIDE ][] = $path;
			$this->noted( $state );
		}
	}

	/**
	 * Take away a link that stands where a folder was moved aside. It would stop every path of the switch, the way
	 * back too. Only the link itself goes, never what it points to, and only while the old folder waits beside it. At
	 * the place of a package that is new to the site it goes only while another old folder waits for the switch.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param Journal $state
	 */
	private function clear_links( array &$state ): void {
		$fs   = $this->site->fs();
		$away = false;
		foreach ( $state['renames'] as $rename ) {
			$away = $away || ( $rename['existed'] && null !== $fs->stat( $this->path( $rename['old'] ) ) );
		}
		foreach ( $state['renames'] as $rename ) {
			$target = explode( '/', PathGuard::normalize( $rename['target'] ) );
			$root   = $this->site->locations()->get( $target[0] );
			if ( ! $away || 2 !== count( $target ) || null === $root ) {
				continue;
			}
			$link = $root->root() . '/' . PortableName::decode( $target[1] );
			$stat = $fs->stat( $link );
			if ( null !== $stat && $stat->is_link() && null !== $fs->stat( $this->path( $rename['existed'] ? $rename['old'] : $rename['build'] ) ) ) {
				$this->name( $rename['target'], $state );
				$fs->delete( $link );
			}
		}
	}

	/**
	 * Whether two files hold the same.
	 *
	 * @param string $one   Absolute path.
	 * @param string $other Absolute path.
	 */
	private function same_file( string $one, string $other ): bool {
		$fs = $this->site->fs();
		$a  = $fs->stat( $one );
		$b  = $fs->stat( $other );
		if ( null === $a || null === $b || ! $a->is_file() || ! $b->is_file() || $a->size() !== $b->size() ) {
			return false;
		}
		$size = $a->size();
		for ( $offset = 0; $offset < $size; $offset += TransferPolicy::DEFAULT_CHUNK ) {
			$length = min( TransferPolicy::DEFAULT_CHUNK, $size - $offset );
			try {
				if ( $fs->read( $one, $offset, $length ) !== $fs->read( $other, $offset, $length ) ) {
					return false;
				}
			} catch ( \RuntimeException $e ) {
				return false; // Not readable, such as a file of another account: it is set aside and never stops the switch.
			}
		}
		return true;
	}

	/**
	 * Names of the files a switch set aside.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @return list<string> Portable paths.
	 */
	public static function files_set_aside( array $state ): array {
		return array_values( array_filter( (array) ( $state[ self::SET_ASIDE ] ?? array() ), 'is_string' ) );
	}

	/**
	 * Keep a file that gave way in protected storage until its time is over. Without room for it, it is dropped: the
	 * plugin or theme is needed on the site first.
	 *
	 * @param string $file Absolute file.
	 * @param string $path Portable path on the site.
	 */
	private function keep( string $file, string $path ): void {
		try {
			PackageCleanup::store( $this->site, $file, $path, $this->file );
		} catch ( \RuntimeException $e ) {
			$this->site->fs()->delete( $file );
		}
	}

	/**
	 * Invalidate actual target paths, including files removed by replacement.
	 *
	 * @param array<string,mixed>[] $renames Rename plan.
	 * @phpstan-param list<Rename> $renames
	 */
	private function invalidate( array $renames ): void {
		foreach ( $renames as $rename ) {
			$this->invalidate_tree( $this->path( $rename['build'] ), $this->path( $rename['target'] ) );
			$this->invalidate_tree( $this->path( $rename['old'] ), $this->path( $rename['target'] ) );
			$this->invalidate_tree( $this->path( $rename['target'] ), $this->path( $rename['target'] ) );
		}
	}

	/**
	 * Walk regular code paths without following links.
	 *
	 * @param string $from Inventory root.
	 * @param string $target Opcode path.
	 */
	private function invalidate_tree( string $from, string $target ): void {
		$fs   = $this->site->fs();
		$stat = $fs->stat( $from );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $from ) as $name ) {
				$this->invalidate_tree( $from . '/' . $name, $target . '/' . $name );
			}
		} elseif ( $stat->is_file() ) {
			// Only the opcode cache: a switch never changes the rights of a file.
			FileRights::forget_code( $target );
		}
	}

	/**
	 * Validate the entire rename plan before changing any package.
	 *
	 * @param array<string,mixed> $rename Rename.
	 * @phpstan-param Rename $rename
	 * @throws UnsafePath When journal paths do not describe sibling package names.
	 */
	public function validate( array $rename ): void {
		$target = PathGuard::normalize( $rename['target'] );
		if ( 2 !== count( explode( '/', $target ) ) || '.' === basename( $target )[0] || null !== $this->site->exclusions()->reason( $target, true ) ) {
			throw new UnsafePath( 'Invalid or excluded package switch target.' );
		}
		$prefix = dirname( $target ) . '/';
		if ( 1 !== preg_match( '#^' . preg_quote( $prefix, '#' ) . '\.sb-build-([0-9a-f]{32})$#', $rename['build'], $match ) || $rename['old'] !== $prefix . '.sb-old-' . $match[1] ) {
			throw new UnsafePath( 'Package switch paths must be generated siblings.' );
		}
		$this->path( $target );
		$this->path( $rename['build'] );
		$this->path( $rename['old'] );
	}

	/**
	 * Resolve every journal path through the same containment checks as sync.
	 *
	 * @param string $path Portable path.
	 * @throws UnsafePath When a journal path is outside code locations.
	 */
	private function path( string $path ): string {
		PathGuard::normalize( $path );
		if ( ! in_array( explode( '/', $path )[0], array( 'plugins', 'themes' ), true ) ) {
			throw new UnsafePath( 'A package switch must stay in plugins or themes.' );
		}
		return $this->site->locations()->absolute( $path, $this->site->fs() );
	}
}
