<?php
/**
 * PHP stream filesystem.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem has no byte range reads or writes, no lstat and no atomic rename over an existing file, which the file engine needs for constant memory transfers and safe replacement. WpFilesystem routes everything WP_Filesystem can do through it.

/**
 * Plain PHP file operations with warnings turned into exceptions.
 *
 * Used directly where WordPress itself writes directly (uploads) and by
 * WpFilesystem for byte ranges, metadata and atomic replacement.
 */
final class NativeFilesystem implements Filesystem {

	/**
	 * Default permissions for new directories, before the umask.
	 */
	private const DIR_MODE = 0755;

	/**
	 * Metadata without following symlinks.
	 *
	 * @param string $path Absolute path.
	 * @phpstan-impure
	 */
	public function stat( string $path ): ?FileStat {
		clearstatcache( true, $path );
		$stat = self::attempt(
			static function () use ( $path ) {
				return lstat( $path );
			}
		);
		if ( ! is_array( $stat ) ) {
			return null;
		}

		$mode = (int) $stat['mode'] & 0170000;
		$type = FileStat::OTHER;
		if ( 0120000 === $mode ) {
			$type = FileStat::LINK;
		} elseif ( 0040000 === $mode ) {
			$type = FileStat::DIR;
		} elseif ( 0100000 === $mode ) {
			$type = FileStat::FILE;
		}

		return new FileStat( $type, (int) $stat['size'], (int) $stat['mtime'], (int) $stat['ctime'], (int) $stat['ino'] );
	}

	/**
	 * Names in a directory.
	 *
	 * @param string $dir Absolute directory.
	 * @return list<string>
	 * @throws \RuntimeException When the directory cannot be read.
	 */
	public function list_dir( string $dir ): array {
		$handle = self::attempt(
			static function () use ( $dir ) {
				return opendir( $dir );
			}
		);
		if ( ! is_resource( $handle ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot read the directory.', 'stagebridge' ) : 'Cannot read the directory.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$names = array();
		while ( false !== ( $name = readdir( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Standard readdir loop.
			if ( '.' !== $name && '..' !== $name ) {
				$names[] = (string) $name;
			}
		}
		closedir( $handle );
		sort( $names, SORT_STRING );

		return $names;
	}

	/**
	 * Read a byte range.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public function read( string $file, int $offset, int $length ): string {
		$handle = $this->open( $file, 'rb' );
		try {
			if ( 0 !== fseek( $handle, $offset ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot seek in the file.', 'stagebridge' ) : 'Cannot seek in the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$bytes = '';
			$have  = 0;
			while ( $have < $length && ! feof( $handle ) ) {
				$part = fread( $handle, $length - $have );
				if ( false === $part ) {
					throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot read the file.', 'stagebridge' ) : 'Cannot read the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
				if ( '' === $part ) {
					break;
				}
				$bytes .= $part;
				$have  += strlen( $part );
			}
			return $bytes;
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Write bytes at an offset.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param string $bytes  Bytes.
	 * @throws \RuntimeException When not every byte was written.
	 */
	public function write_at( string $file, int $offset, string $bytes ): void {
		$handle = $this->open_to_write( $file );
		try {
			if ( 0 !== fseek( $handle, $offset ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot seek in the file.', 'stagebridge' ) : 'Cannot seek in the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			$written = 0;
			$length  = strlen( $bytes );
			while ( $written < $length ) {
				$count = fwrite( $handle, 0 === $written ? $bytes : substr( $bytes, $written ) );
				if ( false === $count || 0 === $count ) {
					throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot write the file. The disk may be full.', 'stagebridge' ) : 'Cannot write the file. The disk may be full.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
				$written += $count;
			}
			if ( ! fflush( $handle ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot flush the file.', 'stagebridge' ) : 'Cannot flush the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Cut a file to a size.
	 *
	 * @param string $file Absolute file.
	 * @param int    $size Size.
	 * @throws \RuntimeException On failure.
	 */
	public function truncate( string $file, int $size ): void {
		$handle = $this->open_to_write( $file );
		try {
			if ( ! ftruncate( $handle, $size ) ) {
				throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot truncate the file.', 'stagebridge' ) : 'Cannot truncate the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Atomic rename over the target.
	 *
	 * @param string $from Absolute source.
	 * @param string $to   Absolute target.
	 * @throws \RuntimeException On failure.
	 */
	public function replace( string $from, string $to ): void {
		$done = self::attempt(
			static function () use ( $from, $to ) {
				return rename( $from, $to );
			}
		);
		if ( true !== $done ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot move the file.', 'stagebridge' ) : 'Cannot move the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Delete a file.
	 *
	 * @param string $file Absolute file.
	 * @throws \RuntimeException On failure.
	 */
	public function delete( string $file ): void {
		if ( null === $this->stat( $file ) ) {
			return;
		}
		$done = self::attempt(
			static function () use ( $file ) {
				return unlink( $file );
			}
		);
		if ( true !== $done && null !== $this->stat( $file ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot delete the file.', 'stagebridge' ) : 'Cannot delete the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Create a directory and its parents.
	 *
	 * @param string $dir Absolute directory.
	 * @throws \RuntimeException On failure.
	 */
	public function mkdir_p( string $dir ): void {
		$stat = $this->stat( $dir );
		if ( null !== $stat && $stat->is_dir() ) {
			return;
		}
		self::attempt(
			static function () use ( $dir ) {
				return mkdir( $dir, self::DIR_MODE, true );
			}
		);
		$stat = $this->stat( $dir );
		if ( null === $stat || ! $stat->is_dir() ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot create the directory.', 'stagebridge' ) : 'Cannot create the directory.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Remove an empty directory.
	 *
	 * @param string $dir Absolute directory.
	 */
	public function remove_empty_dir( string $dir ): bool {
		return true === self::attempt(
			static function () use ( $dir ) {
				return rmdir( $dir );
			}
		);
	}

	/**
	 * Free bytes on the disk holding a path.
	 *
	 * @param string $path Absolute path.
	 */
	public function free_space( string $path ): ?int {
		while ( null === $this->stat( $path ) && dirname( $path ) !== $path ) {
			$path = dirname( $path );
		}
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = self::attempt(
			static function () use ( $path ) {
				return disk_free_space( $path );
			}
		);
		return is_float( $free ) || is_int( $free ) ? (int) $free : null;
	}

	/**
	 * Drop a changed PHP file from the opcode cache.
	 *
	 * @param string $file Absolute file.
	 */
	public function settle( string $file ): void {
		if ( function_exists( 'opcache_invalidate' ) && 1 === preg_match( '/\.php$/i', $file ) ) {
			self::attempt(
				static function () use ( $file ) {
					return opcache_invalidate( $file, true );
				}
			);
		}
	}

	/**
	 * Discard cached opcodes after a directory switch, including removed paths.
	 *
	 * Reset once rather than doing unbounded per-file work in the switch request.
	 * PHP applies the reset at request shutdown; code already running retains its
	 * opcodes, while subsequent requests compile from the switched package tree.
	 */
	public static function reset_opcode_cache(): void {
		if ( function_exists( 'opcache_reset' ) ) {
			self::attempt(
				static function () {
					return opcache_reset();
				}
			);
		}
	}

	/**
	 * Canonical path.
	 *
	 * @param string $path Absolute path.
	 */
	public function real_path( string $path ): ?string {
		clearstatcache( true, $path );
		$real = realpath( $path );
		return false === $real ? null : $real;
	}

	/**
	 * Open a file handle.
	 *
	 * @param string $file Absolute file.
	 * @param string $mode fopen mode.
	 * @return resource
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	private function open( string $file, string $mode ) {
		$handle = self::attempt(
			static function () use ( $file, $mode ) {
				return fopen( $file, $mode );
			}
		);
		if ( ! is_resource( $handle ) ) {
			throw new \RuntimeException( function_exists( '__' ) ? __( 'Cannot open the file.', 'stagebridge' ) : 'Cannot open the file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return $handle;
	}

	/**
	 * Open a file to write in it, never through a link, so nobody can lead a write to another file.
	 *
	 * Looked at again after opening: then the name must still hold the very file that is open. A platform that
	 * numbers no files has only the first part of that check. The device number is left out on purpose, as some
	 * layered file systems give two of them for one file.
	 *
	 * @param string $file Absolute file.
	 * @return resource
	 * @throws \RuntimeException When the file cannot be opened, or a link or something else has the name.
	 */
	private function open_to_write( string $file ) {
		clearstatcache( true, $file );
		$handle = is_link( $file ) ? null : $this->open( $file, 'cb' );
		if ( null !== $handle ) {
			clearstatcache( true, $file );
			$named = self::attempt(
				static function () use ( $file ) {
					return lstat( $file );
				}
			);
			$open  = fstat( $handle );
			if ( is_array( $named ) && is_array( $open ) && 0100000 === ( $named['mode'] & 0170000 ) && ( $named['ino'] <= 0 || $open['ino'] <= 0 || $named['ino'] === $open['ino'] ) ) {
				return $handle;
			}
			fclose( $handle );
		}
		throw new \RuntimeException( function_exists( '__' ) ? __( 'Symlinks are never followed.', 'stagebridge' ) : 'Symlinks are never followed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
	}

	/**
	 * Run a filesystem call with PHP warnings suppressed. Callers check the result.
	 *
	 * @param callable(): mixed $operation Operation.
	 * @return mixed
	 */
	private static function attempt( callable $operation ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Turns filesystem warnings into checked results for one call.
			static function (): bool {
				return true;
			}
		);
		try {
			return $operation();
		} finally {
			restore_error_handler();
		}
	}
}
