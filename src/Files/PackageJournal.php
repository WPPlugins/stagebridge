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
 * Rollback intent is durable before any reverse rename.
 *
 * @phpstan-type Rename array{target:string,build:string,old:string,existed:bool,install:bool}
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
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param array{phase:string,renames:list<Rename>,completed?:int,installing?:int} $state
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
				 * @var array{phase:string,renames:list<Rename>,completed?:int,installing?:int}|null $latest
				 */
				$latest = $this->site->storage()->read_json( $this->file );
				if ( null === $latest || ! self::valid_state( $latest ) ) {
					throw new \RuntimeException( 'The package switch journal is unreadable and needs attention.' );
				}
				$this->perform( $latest );
			}
		);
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
				 * @var array{phase:string,renames:list<Rename>,completed?:int,installing?:int}|null $state
				 */
				$state = $this->site->storage()->read_json( $this->file );
				if ( null === $state && null !== $this->site->fs()->stat( $this->file ) ) {
					throw new \RuntimeException( 'The package switch journal is unreadable and needs attention.' );
				}
				if ( null === $state ) {
					if ( null !== $recheck ) {
						$recheck();
					}
					$state = array(
						'phase'   => 'switching',
						'renames' => $renames,
					);
					$this->site->storage()->write_json( $this->file, $state );
				} else {
					// A switch an earlier request started: what that request's check read is gone with it.
					$moved = null;
				}
				if ( ! self::valid_state( $state ) ) {
					throw new \RuntimeException( 'The package switch journal is invalid and needs attention.' );
				}
				$this->site->announce_switch( $this->file );
				$this->perform( $state, $moved );
			}
		);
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
	 * @phpstan-param array{phase:string,renames:list<Rename>,completed?:int,installing?:int} $state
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
			$state['phase'] = 'rollback';
			$this->site->storage()->write_json( $this->file, $state );
			$this->rollback( $state );
			throw $e;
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
			$work();
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the lock descriptor.
		}
	}

	/**
	 * Reverse all completed renames, including earlier packages.
	 *
	 * @param array<string,mixed> $state Journal.
	 * @phpstan-param array{phase:string,renames:list<Rename>,completed?:int,installing?:int} $state
	 */
	private function rollback( array $state ): void {
		$fs = $this->site->fs();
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
			$target = $this->path( $rename['target'] );
			$old    = $this->path( $rename['old'] );
			if ( $rename['existed'] && null !== $fs->stat( $old ) ) {
				$this->put_in_place( $old, $target, $rename['target'], $state );
			}
		}
		$this->invalidate( $state['renames'] );
		$state['phase'] = 'rolled_back';
		$this->site->storage()->write_json( $this->file, $state );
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
	 * @throws \RuntimeException When it cannot be moved.
	 */
	private function put_in_place( string $from, string $to, string $package, array &$state ): void {
		$fs = $this->site->fs();
		for ( $try = 1; ; $try++ ) {
			try {
				if ( null !== $fs->stat( $to ) ) {
					$this->take_in( $to, $from, $package, $state );
				}
				$fs->replace( $from, $to );
				return;
			} catch ( \RuntimeException $e ) {
				if ( $try >= 5 || null === $fs->stat( $from ) || null === $fs->stat( $to ) ) {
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
	 */
	private function take_in( string $written, string $into, string $path, array &$state ): void {
		$fs    = $this->site->fs();
		$new   = $fs->stat( $written );
		$there = $fs->stat( $into );
		if ( null === $new ) {
			return;
		}
		if ( null !== $there && $new->is_dir() && $there->is_dir() ) {
			foreach ( $fs->list_dir( $written ) as $name ) {
				$this->take_in( $written . '/' . $name, $into . '/' . $name, $path . '/' . $name, $state );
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
	 * Set aside what was written where the folder has a file of its own, and note its name for the result.
	 *
	 * @param string              $written Absolute path of what was written.
	 * @param string              $into    Absolute path of the file that stays.
	 * @param string              $path    Portable path of both on the site.
	 * @param array<string,mixed> $state   Journal.
	 */
	private function set_aside( string $written, string $into, string $path, array &$state ): void {
		$fs   = $this->site->fs();
		$stat = $fs->stat( $written );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_dir() ) {
			foreach ( $fs->list_dir( $written ) as $name ) {
				$this->set_aside( $written . '/' . $name, $into . '/' . $name, $path . '/' . $name, $state );
			}
			$fs->remove_empty_dir( $written );
			return;
		}
		if ( $this->same_file( $written, $into ) ) {
			$fs->delete( $written );
			return;
		}
		$path = self::readable( $path );
		if ( ! in_array( $path, (array) ( $state[ self::SET_ASIDE ] ?? array() ), true ) ) {
			// Noted before the file goes, so a request that dies here still names it.
			$state[ self::SET_ASIDE ][] = $path;
			try {
				$this->site->storage()->write_json( $this->file, $state );
			} catch ( \RuntimeException $e ) {
				unset( $e ); // A full disk: the next note of the switch has it too.
			}
		}
		if ( $stat->is_file() ) {
			$this->keep( $written, $path );
		} else {
			// A link is taken away itself, never what it points to.
			$fs->delete( $written );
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
			if ( $fs->read( $one, $offset, $length ) !== $fs->read( $other, $offset, $length ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A path the journal can hold: a name that is not UTF-8 would stop every later note of the switch.
	 *
	 * @param string $path Path.
	 */
	public static function readable( string $path ): string {
		return 1 === preg_match( '//u', $path ) ? $path : (string) preg_replace( '/[^\x20-\x7E]/', '?', $path );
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
		$storage = $this->site->storage();
		try {
			// A random name: early request recovery has no storage key to make one with.
			$copy = $storage->path( ProtectedStorage::AREA_JOBS, bin2hex( random_bytes( 16 ) ) . '.bin' );
			$storage->expire_after(
				$copy,
				$this->site->retention(),
				array(
					'path'            => self::readable( $path ),
					'package_journal' => basename( $this->file ),
				)
			);
			$this->site->fs()->replace( $file, $copy );
			$storage->seal( $copy );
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
