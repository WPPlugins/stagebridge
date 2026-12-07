<?php
/**
 * One supported file location.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * A root directory the file engine may read and write, such as the uploads directory.
 */
final class Location {

	public const UPLOADS    = 'uploads';
	public const PLUGINS    = 'plugins';
	public const THEMES     = 'themes';
	public const MU_PLUGINS = 'mu-plugins';

	/**
	 * Every supported location (section 16.1).
	 */
	public const ALL = array( self::UPLOADS, self::PLUGINS, self::THEMES, self::MU_PLUGINS );

	/**
	 * Locations holding executable code, synced on same host pairs only.
	 */
	public const CODE = array( self::PLUGINS, self::THEMES, self::MU_PLUGINS );

	/**
	 * Key, also the first segment of every path in it.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Absolute root without a trailing slash, symlinks resolved.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Constructor.
	 *
	 * @param string $key  One of ALL.
	 * @param string $root Absolute root.
	 */
	public function __construct( string $key, string $root ) {
		$this->key  = $key;
		$this->root = $root;
	}

	/**
	 * Key.
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * Absolute root.
	 */
	public function root(): string {
		return $this->root;
	}

	/**
	 * Whether it holds executable code.
	 */
	public function is_code(): bool {
		return in_array( $this->key, self::CODE, true );
	}
}
