<?php
/**
 * The real host.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Preflight;

use StageBridge\Files\NativeFilesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Answers from PHP and WordPress.
 */
final class SystemHost implements Host {

	/**
	 * PHP version.
	 */
	public function php_version(): string {
		return PHP_VERSION;
	}

	/**
	 * Whether a PHP extension is loaded.
	 *
	 * @param string $name Extension.
	 */
	public function has_extension( string $name ): bool {
		return extension_loaded( $name );
	}

	/**
	 * A php.ini value.
	 *
	 * @param string $name Setting.
	 */
	public function ini( string $name ): string {
		$value = ini_get( $name );
		return false === $value ? '' : (string) $value;
	}

	/**
	 * Value of a constant.
	 *
	 * @param string $name Constant.
	 * @return mixed
	 */
	public function constant( string $name ) {
		return defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Web server software.
	 */
	public function server_software(): string {
		return isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
	}

	/**
	 * Free bytes on the disk holding a path.
	 *
	 * @param string $path Absolute path.
	 */
	public function free_space( string $path ): ?int {
		return ( new NativeFilesystem() )->free_space( $path );
	}

	/**
	 * Filesystem method WordPress would use for a folder, found without writing.
	 *
	 * WordPress's get_filesystem_method() creates a test file in the folder,
	 * and for a subfolder staging site that folder is the live root, which
	 * provisioning only reads. This makes the same decision from FS_METHOD, the owner of
	 * the folder and the user PHP runs as, and applies the same filter.
	 *
	 * @param string $dir Absolute folder.
	 */
	public function filesystem_method( string $dir ): string {
		$forced = $this->constant( 'FS_METHOD' );
		if ( is_string( $forced ) && '' !== $forced ) {
			$method = $forced;
		} else {
			$owner  = @fileowner( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing folder reads as not direct.
			$uid    = function_exists( 'posix_geteuid' ) ? posix_geteuid() : getmyuid();
			$method = false !== $owner && $owner === $uid && $this->is_writable( $dir ) ? 'direct' : 'ftpext';
		}
		/** This filter is documented in wp-admin/includes/file.php */
		return (string) apply_filters( 'filesystem_method', $method, array(), $dir, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied the way core does.
	}

	/**
	 * Whether a host name resolves.
	 *
	 * @param string $host Host name.
	 */
	public function resolves( string $host ): bool {
		return gethostbyname( $host ) !== $host;
	}

	/**
	 * Whether PHP may create files in a folder.
	 *
	 * Plain is_writable(), because wp_is_writable() writes a test file on Windows.
	 *
	 * @param string $dir Absolute folder.
	 */
	public function is_writable( string $dir ): bool {
		return is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Must not write a test file into the live folder.
	}
}
