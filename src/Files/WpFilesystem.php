<?php
/**
 * Filesystem through WP_Filesystem.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the way WordPress does: only when WordPress would use the direct
 * filesystem method for that directory, with WP_Filesystem_Direct for
 * directories, deletion and permissions (FS_CHMOD_DIR and FS_CHMOD_FILE, or
 * the same defaults WP_Filesystem() would define).
 *
 * When WordPress needs FTP or SSH credentials for a directory, every write
 * there throws FilesystemUnavailable instead of asking for credentials, so
 * an unattended job never half writes a plugin.
 *
 * Byte range reads and writes, metadata and the atomic rename over an
 * existing file go through NativeFilesystem, because WP_Filesystem only
 * writes whole strings and its move() deletes the target before renaming.
 */
final class WpFilesystem implements Filesystem {

	/**
	 * Native operations.
	 *
	 * @var NativeFilesystem
	 */
	private $native;

	/**
	 * Directories where the WordPress method check applies. Empty for everywhere.
	 *
	 * @var list<string>
	 */
	private $checked_roots;

	/**
	 * Filesystem method per checked directory.
	 *
	 * @var array<string, string>
	 */
	private $methods = array();

	/**
	 * Direct filesystem, created on the first write.
	 *
	 * @var \WP_Filesystem_Direct|null
	 */
	private $direct = null;

	/**
	 * Constructor.
	 *
	 * @param string[] $checked_roots Directories where WordPress decides the method,
	 *                                for example the plugin and theme roots. Empty
	 *                                applies the check everywhere.
	 */
	public function __construct( array $checked_roots = array() ) {
		$this->native        = new NativeFilesystem();
		$this->checked_roots = array_values( $checked_roots );
	}

	/**
	 * Metadata.
	 *
	 * @param string $path Absolute path.
	 * @phpstan-impure
	 */
	public function stat( string $path ): ?FileStat {
		return $this->native->stat( $path );
	}

	/**
	 * Names in a directory.
	 *
	 * @param string $dir Absolute directory.
	 * @return list<string>
	 */
	public function list_dir( string $dir ): array {
		return $this->native->list_dir( $dir );
	}

	/**
	 * Read a byte range.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 */
	public function read( string $file, int $offset, int $length ): string {
		return $this->native->read( $file, $offset, $length );
	}

	/**
	 * Write bytes at an offset.
	 *
	 * @param string $file   Absolute file.
	 * @param int    $offset Offset.
	 * @param string $bytes  Bytes.
	 */
	public function write_at( string $file, int $offset, string $bytes ): void {
		$this->writable( $file );
		$this->native->write_at( $file, $offset, $bytes );
	}

	/**
	 * Cut a file to a size.
	 *
	 * @param string $file Absolute file.
	 * @param int    $size Size.
	 */
	public function truncate( string $file, int $size ): void {
		$this->writable( $file );
		$this->native->truncate( $file, $size );
	}

	/**
	 * Atomic rename over the target.
	 *
	 * @param string $from Absolute source.
	 * @param string $to   Absolute target.
	 */
	public function replace( string $from, string $to ): void {
		$this->writable( $to );
		$this->native->replace( $from, $to );
	}

	/**
	 * Delete a file through WP_Filesystem.
	 *
	 * @param string $file Absolute file.
	 * @throws \RuntimeException On failure.
	 */
	public function delete( string $file ): void {
		if ( null === $this->native->stat( $file ) ) {
			return;
		}
		if ( ! $this->writable( $file )->delete( $file, false, 'f' ) && null !== $this->native->stat( $file ) ) {
			throw new \RuntimeException( 'Cannot delete ' . $file ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never rendered as HTML.
		}
	}

	/**
	 * Create a directory and its parents through WP_Filesystem.
	 *
	 * @param string $dir Absolute directory.
	 * @throws \RuntimeException On failure.
	 */
	public function mkdir_p( string $dir ): void {
		$missing = array();
		$current = $dir;
		while ( null === $this->native->stat( $current ) && dirname( $current ) !== $current ) {
			$missing[] = $current;
			$current   = dirname( $current );
		}

		$direct = $this->writable( $dir );
		foreach ( array_reverse( $missing ) as $path ) {
			$direct->mkdir( $path, self::dir_mode() );
		}

		$stat = $this->native->stat( $dir );
		if ( null === $stat || ! $stat->is_dir() ) {
			throw new \RuntimeException( 'Cannot create the directory ' . $dir ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never rendered as HTML.
		}
	}

	/**
	 * Remove an empty directory through WP_Filesystem.
	 *
	 * @param string $dir Absolute directory.
	 */
	public function remove_empty_dir( string $dir ): bool {
		return $this->writable( $dir )->rmdir( $dir, false );
	}

	/**
	 * Free bytes.
	 *
	 * @param string $path Absolute path.
	 */
	public function free_space( string $path ): ?int {
		return $this->native->free_space( $path );
	}

	/**
	 * Set FS_CHMOD_FILE and drop the file from the opcode cache.
	 *
	 * @param string $file Absolute file.
	 */
	public function settle( string $file ): void {
		$stat = $this->native->stat( $file );
		if ( null !== $stat && $stat->is_file() ) {
			$this->writable( $file )->chmod( $file, self::file_mode() );
		}
		if ( function_exists( 'wp_opcache_invalidate' ) && 1 === preg_match( '/\.php$/i', $file ) ) {
			wp_opcache_invalidate( $file, true );
		}
	}

	/**
	 * Canonical path.
	 *
	 * @param string $path Absolute path.
	 */
	public function real_path( string $path ): ?string {
		return $this->native->real_path( $path );
	}

	/**
	 * The direct filesystem, after checking WordPress would write to this path directly.
	 *
	 * @param string $path Absolute path about to be written.
	 * @throws FilesystemUnavailable When WordPress needs credentials for it.
	 */
	private function writable( string $path ): \WP_Filesystem_Direct {
		$context = $this->context( $path );
		if ( null !== $context ) {
			if ( ! isset( $this->methods[ $context ] ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				$this->methods[ $context ] = (string) get_filesystem_method( array(), $context );
			}
			if ( 'direct' !== $this->methods[ $context ] ) {
				throw new FilesystemUnavailable( 'WordPress needs filesystem credentials to write in ' . $context ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never rendered as HTML.
			}
		}

		if ( null === $this->direct ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$this->direct = new \WP_Filesystem_Direct( null );
		}

		return $this->direct;
	}

	/**
	 * Permissions for new directories, as WP_Filesystem() defines FS_CHMOD_DIR.
	 */
	private static function dir_mode(): int {
		return defined( 'FS_CHMOD_DIR' ) ? (int) FS_CHMOD_DIR : ( ( (int) fileperms( ABSPATH ) & 0777 ) | 0755 );
	}

	/**
	 * Permissions for written files, as WP_Filesystem() defines FS_CHMOD_FILE.
	 */
	private static function file_mode(): int {
		return defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : ( ( (int) fileperms( ABSPATH . 'index.php' ) & 0777 ) | 0644 );
	}

	/**
	 * Directory whose WordPress filesystem method decides whether a path is writable.
	 *
	 * @param string $path Absolute path.
	 * @return string|null Null when no check applies.
	 */
	private function context( string $path ): ?string {
		if ( array() === $this->checked_roots ) {
			$dir = $path;
			while ( null === $this->native->stat( $dir ) && dirname( $dir ) !== $dir ) {
				$dir = dirname( $dir );
			}
			$stat = $this->native->stat( $dir );
			return null !== $stat && $stat->is_dir() ? $dir : dirname( $dir );
		}

		foreach ( $this->checked_roots as $root ) {
			if ( $path === $root || 0 === strpos( $path, rtrim( $root, '/' ) . '/' ) ) {
				return $root;
			}
		}
		return null;
	}
}
