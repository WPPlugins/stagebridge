<?php
/**
 * The WordPress version of a site, read from its version.php as plain text.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Reads $wp_version out of wp-includes/version.php without including or running it.
 *
 * The file must sit inside the site's root once links are resolved, must be a regular file and is read
 * only up to a small limit. Anything unexpected reads as an empty string, which callers treat as unknown.
 */
final class WordPressVersion {

	/**
	 * Most bytes read: the real file is well under 1 KB.
	 */
	private const MAX_BYTES = 8192;

	/**
	 * Version of the site at a root folder, or an empty string when it cannot be read safely.
	 *
	 * @param string $root WordPress root folder of the site.
	 */
	public static function read( string $root ): string {
		$base = '' === $root ? false : realpath( $root );
		if ( false === $base ) {
			return '';
		}
		$file = realpath( $base . '/wp-includes/version.php' );
		// Containment: a link that leaves the root is never followed.
		if ( false === $file || 0 !== strpos( $file, rtrim( $base, '/\\' ) . DIRECTORY_SEPARATOR ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		$text = file_get_contents( $file, false, null, 0, self::MAX_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file read as text, never included.
		return is_string( $text ) ? self::parse( $text ) : '';
	}

	/**
	 * The version a version.php text sets.
	 *
	 * @param string $text File contents.
	 */
	public static function parse( string $text ): string {
		if ( 1 !== preg_match( '/\$wp_version\s*=\s*([\'"])(\d+(?:\.\d+){0,3}(?:-[0-9A-Za-z.]+)?)\1\s*;/', $text, $found ) ) {
			return '';
		}
		return $found[2];
	}
}
