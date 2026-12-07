<?php
/**
 * Manifest buckets.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Groups files into buckets that are summarised and compared as one
 * (section 16.3): one per uploads month (or year, or top level folder), one
 * per plugin and theme, one for the files directly in a location root, and
 * one for all must use plugins.
 */
final class Buckets {

	/**
	 * Bucket of a portable path.
	 *
	 * @param string $path Portable path.
	 */
	public static function of( string $path ): string {
		$segments = explode( '/', $path );
		$location = $segments[0];
		$count    = count( $segments );

		if ( Location::MU_PLUGINS === $location || $count <= 2 ) {
			return $location;
		}

		if ( Location::UPLOADS === $location && self::is_year( $segments[1] ) ) {
			if ( $count >= 4 && self::is_month( $segments[2] ) ) {
				return $location . '/' . $segments[1] . '/' . $segments[2];
			}
			return $location . '/' . $segments[1];
		}

		return $location . '/' . $segments[1];
	}

	/**
	 * Whether a folder name is an uploads year.
	 *
	 * @param string $name Folder name.
	 */
	public static function is_year( string $name ): bool {
		return 1 === preg_match( '/^\d{4}$/', $name );
	}

	/**
	 * Whether a folder name is an uploads month.
	 *
	 * @param string $name Folder name.
	 */
	public static function is_month( string $name ): bool {
		return 1 === preg_match( '/^\d{2}$/', $name );
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
