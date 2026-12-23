<?php
/**
 * Reads and writes StageBridge's own files inside a staging folder.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;

defined( 'ABSPATH' ) || exit;

/**
 * Contained, symlink refusing file access for wp-config.php, .htaccess and
 * the safety plugin of a staging site.
 *
 * Every path must lie inside the staging folder, every folder on the way
 * must be a plain folder and the file itself must not be a symlink. Writes
 * go to a temporary file in the same folder first and then replace the
 * file in one step.
 */
final class StagingWriter {

	/**
	 * Most bytes read from one file.
	 */
	public const MAX_READ = 1048576;

	/**
	 * Staging folder.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Filesystem for the staging folder.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Constructor.
	 *
	 * @param string     $root Staging folder.
	 * @param Filesystem $fs   Filesystem for the staging folder.
	 */
	public function __construct( string $root, Filesystem $fs ) {
		$this->root = rtrim( $root, '/' );
		$this->fs   = $fs;
	}

	/**
	 * Contents of a file, or null when it does not exist.
	 *
	 * @param string $file Absolute file.
	 * @throws UnsafePath When the file is outside the staging folder, reached through a symlink, not a plain file or too large.
	 */
	public function read( string $file ): ?string {
		$this->contain( $file );
		$current = $this->root;
		foreach ( $this->segments( dirname( $file ) ) as $segment ) {
			$current .= '/' . $segment;
			$stat     = $this->fs->stat( $current );
			if ( null === $stat ) {
				return null;
			}
			if ( $stat->is_link() || ! $stat->is_dir() ) {
				throw new UnsafePath( 'A folder in the staging site is not a plain folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}

		$stat = $this->fs->stat( $file );
		if ( null === $stat ) {
			return null;
		}
		if ( $stat->is_link() || ! $stat->is_file() || $stat->size() > self::MAX_READ ) {
			throw new UnsafePath( 'A staging file is a symlink, not a plain file or too large.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $this->fs->read( $file, 0, max( 1, $stat->size() ) );
	}

	/**
	 * Write a file atomically.
	 *
	 * @param string   $file     Absolute file.
	 * @param string   $contents Contents.
	 * @param int|null $mode     Rights the file gets before anything is written to it, WordPress's own when null.
	 * @throws UnsafePath When the file is outside the staging folder or reached through a symlink.
	 * @throws \RuntimeException When the rights cannot be set.
	 */
	public function write( string $file, string $contents, ?int $mode = null ): void {
		$this->contain( $file );

		$dir     = dirname( $file );
		$current = $this->root;
		foreach ( $this->segments( $dir ) as $segment ) {
			$current .= '/' . $segment;
			$stat     = $this->fs->stat( $current );
			if ( null === $stat ) {
				$this->fs->mkdir_p( $current );
				$stat = $this->fs->stat( $current );
			}
			if ( null === $stat || $stat->is_link() || ! $stat->is_dir() ) {
				throw new UnsafePath( 'A folder in the staging site is not a plain folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
		$existing = $this->fs->stat( $file );
		if ( null !== $existing && $existing->is_link() ) {
			throw new UnsafePath( 'A staging file is a symlink.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		// A random name nobody can guess: the part file of wp-config.php holds database credentials,
		// and a web server that serves files by name (nginx) would hand it out.
		$part = $dir . '/.sb-' . bin2hex( random_bytes( 16 ) ) . '.part';
		try {
			if ( null !== $mode ) {
				$this->fs->write_at( $part, 0, '' );
				if ( ! chmod( $part, $mode ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keeps the rights of the file it replaces.
					throw new \RuntimeException( 'The rights of a staging file could not be kept.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
			}
			$this->fs->write_at( $part, 0, $contents );
			$this->fs->replace( $part, $file );
		} catch ( \Throwable $e ) {
			try {
				$this->fs->delete( $part );
			} catch ( \Throwable $ignored ) {
				unset( $ignored );
			}
			throw $e;
		}
		if ( null === $mode ) {
			$this->fs->settle( $file );
		} elseif ( function_exists( 'wp_opcache_invalidate' ) && 1 === preg_match( '/\.php$/i', $file ) ) {
			wp_opcache_invalidate( $file, true );
		}
	}

	/**
	 * Delete a file, and the folders it leaves empty up to a stopping folder.
	 *
	 * @param string $file Absolute file.
	 * @param string $stop Absolute folder inside the staging folder that is kept even when empty.
	 * @throws UnsafePath When the file is outside the staging folder, reached through a symlink or not a plain file.
	 */
	public function delete( string $file, string $stop ): void {
		$this->contain( $file );
		$current = $this->root;
		foreach ( $this->segments( dirname( $file ) ) as $segment ) {
			$current .= '/' . $segment;
			$stat     = $this->fs->stat( $current );
			if ( null === $stat ) {
				return;
			}
			if ( $stat->is_link() || ! $stat->is_dir() ) {
				throw new UnsafePath( 'A folder in the staging site is not a plain folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}
		$stat = $this->fs->stat( $file );
		if ( null === $stat ) {
			return;
		}
		if ( $stat->is_link() || ! $stat->is_file() ) {
			throw new UnsafePath( 'A staging file is a symlink or not a plain file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->fs->delete( $file );

		$stop = rtrim( $stop, '/' );
		$dir  = dirname( $file );
		while ( 0 === strpos( $dir, $stop . '/' ) && array() === $this->fs->list_dir( $dir ) && $this->fs->remove_empty_dir( $dir ) ) {
			$dir = dirname( $dir );
		}
	}

	/**
	 * Refuse a path outside the staging folder.
	 *
	 * @param string $file Absolute file.
	 * @throws UnsafePath When it is outside.
	 */
	private function contain( string $file ): void {
		if ( 0 !== strpos( $file, $this->root . '/' ) || false !== strpos( $file, '/../' ) || false !== strpos( $file, '/./' ) ) {
			throw new UnsafePath( 'Staging files must stay inside the staging folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
	}

	/**
	 * Folders between the staging folder and a folder inside it.
	 *
	 * @param string $dir Absolute folder.
	 * @return list<string>
	 */
	private function segments( string $dir ): array {
		$relative = (string) substr( $dir, strlen( $this->root ) + 1 );
		return '' === $relative || $dir === $this->root ? array() : explode( '/', $relative );
	}
}
