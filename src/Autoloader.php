<?php
/**
 * PSR-4 autoloader shipped inside the plugin so no Composer vendor folder is needed.
 *
 * @package StageBridge
 */

namespace StageBridge;

defined( 'ABSPATH' ) || exit;

/**
 * Maps classes under one namespace prefix to files under one directory.
 */
final class Autoloader {

	/**
	 * Namespace prefix with a trailing backslash.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Base directory without a trailing slash.
	 *
	 * @var string
	 */
	private $base_dir;

	/**
	 * Constructor.
	 *
	 * @param string $prefix   Namespace prefix, for example "StageBridge\\".
	 * @param string $base_dir Directory holding the classes for that prefix.
	 */
	public function __construct( string $prefix, string $base_dir ) {
		$this->prefix   = trim( $prefix, '\\' ) . '\\';
		$this->base_dir = rtrim( $base_dir, '/\\' );
	}

	/**
	 * Add this loader to the SPL autoload stack.
	 */
	public function register(): void {
		spl_autoload_register( array( $this, 'load' ) );
	}

	/**
	 * Remove this loader from the SPL autoload stack.
	 */
	public function unregister(): void {
		spl_autoload_unregister( array( $this, 'load' ) );
	}

	/**
	 * Load a class file if it belongs to this prefix.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public function load( string $class_name ): void {
		$file = $this->resolve( $class_name );
		if ( null !== $file && is_file( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * Work out the file for a class without touching the filesystem.
	 *
	 * Only plain PHP identifiers are accepted, so a class name can never
	 * point outside the base directory.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return string|null File path, or null when the class is not ours.
	 */
	public function resolve( string $class_name ): ?string {
		if ( 0 !== strpos( $class_name, $this->prefix ) ) {
			return null;
		}

		$relative = substr( $class_name, strlen( $this->prefix ) );
		if ( '' === $relative ) {
			return null;
		}

		$parts = explode( '\\', $relative );
		foreach ( $parts as $part ) {
			if ( 1 !== preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $part ) ) {
				return null;
			}
		}

		return $this->base_dir . '/' . implode( '/', $parts ) . '.php';
	}
}
