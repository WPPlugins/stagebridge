<?php
/**
 * Facts about the host the preflight reads.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Preflight;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the preflight asks the server, in one place so tests can change the answers.
 */
interface Host {

	/**
	 * PHP version.
	 */
	public function php_version(): string;

	/**
	 * Whether a PHP extension is loaded.
	 *
	 * @param string $name Extension.
	 */
	public function has_extension( string $name ): bool;

	/**
	 * A php.ini value, empty when unset.
	 *
	 * @param string $name Setting.
	 */
	public function ini( string $name ): string;

	/**
	 * Value of a constant, null when it is not defined.
	 *
	 * @param string $name Constant.
	 * @return mixed
	 */
	public function constant( string $name );

	/**
	 * Web server software, for example "Apache" or "nginx/1.25".
	 */
	public function server_software(): string;

	/**
	 * Free bytes on the disk holding a path, null when unknown.
	 *
	 * @param string $path Absolute path.
	 */
	public function free_space( string $path ): ?int;

	/**
	 * Filesystem method WordPress would use for a folder, for example "direct".
	 *
	 * @param string $dir Absolute folder.
	 */
	public function filesystem_method( string $dir ): string;

	/**
	 * Whether a host name resolves.
	 *
	 * @param string $host Host name.
	 */
	public function resolves( string $host ): bool;

	/**
	 * Whether PHP may create files in a folder.
	 *
	 * @param string $dir Absolute folder.
	 */
	public function is_writable( string $dir ): bool;
}
