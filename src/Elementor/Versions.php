<?php
/**
 * Elementor version compatibility.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Whether Elementor data may move between two Elementor versions.
 *
 * Elementor changes its data format between major versions and migrates
 * stored data when it upgrades. Data written by one major version is never
 * written to a site running another, so both sites must run the same major
 * version. Minor and patch releases may differ.
 */
final class Versions {

	public const MISSING_SOURCE      = 'missing_source';
	public const MISSING_DESTINATION = 'missing_destination';
	public const MAJOR_MISMATCH      = 'major_mismatch';

	/**
	 * Major version, or null when the version is missing or malformed.
	 *
	 * @param string $version Version such as 3.25.4.
	 */
	public static function major( string $version ): ?int {
		return 1 === preg_match( '/^(\d+)\.\d+/', trim( $version ), $found ) ? (int) $found[1] : null;
	}

	/**
	 * Why data from the source may not be written to the destination, or null when it may.
	 *
	 * @param string $source      Elementor version of the source site.
	 * @param string $destination Elementor version of the destination site.
	 * @return string|null One of the constants, or null.
	 */
	public static function compare( string $source, string $destination ): ?string {
		$from = self::major( $source );
		$to   = self::major( $destination );
		if ( null === $from ) {
			return self::MISSING_SOURCE;
		}
		if ( null === $to ) {
			return self::MISSING_DESTINATION;
		}
		return $from === $to ? null : self::MAJOR_MISMATCH;
	}

	/**
	 * Constants and static methods only.
	 */
	private function __construct() {
	}
}
