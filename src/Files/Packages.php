<?php
/**
 * Package ownership.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Which plugin, theme or must use plugin set owns a code file.
 *
 * Ownership is recorded in every file payload, so the baseline remembers it
 * and a deletion only happens to a file the package owned at the last sync.
 * The files of one package are held together when any of them conflicts.
 */
final class Packages {

	public const PLUGIN     = 'plugin';
	public const THEME      = 'theme';
	public const MU_PLUGINS = 'mu-plugins';

	/**
	 * Bytes read from a file when looking for its header.
	 */
	private const HEADER_BYTES = 8192;

	/**
	 * Package of a portable path, or an empty string for files no package owns.
	 *
	 * @param string $path Portable path.
	 */
	public static function of( string $path ): string {
		$segments = explode( '/', $path );
		switch ( $segments[0] ) {
			case Location::MU_PLUGINS:
				return Location::MU_PLUGINS;
			case Location::PLUGINS:
			case Location::THEMES:
				return count( $segments ) <= 2 ? $path : $segments[0] . '/' . $segments[1];
			default:
				return '';
		}
	}

	/**
	 * Kind of a package.
	 *
	 * @param string $package Package.
	 */
	public static function kind( string $package ): string {
		$location = explode( '/', $package )[0];
		if ( Location::PLUGINS === $location ) {
			return self::PLUGIN;
		}
		if ( Location::THEMES === $location ) {
			return self::THEME;
		}
		return Location::MU_PLUGINS === $location ? self::MU_PLUGINS : '';
	}

	/**
	 * Name and version of a package from its file headers, the way WordPress reads them.
	 *
	 * @param string                   $package Package.
	 * @param array<string, string>    $files   Content hashes of its files keyed by portable path.
	 * @param callable(string): string $read Reads the start of a file by portable path.
	 * @return array{name: string, version: string}
	 */
	public static function headers( string $package, array $files, callable $read ): array {
		$data = self::main_header( $package, $files, $read );
		if ( '' === $data ) {
			return array(
				'name'    => '',
				'version' => '',
			);
		}
		return array(
			'name'    => self::header( $data, self::name_header( $package ) ),
			'version' => self::header( $data, 'Version' ),
		);
	}

	/**
	 * Plugins or themes a package needs on the same site, from its header the way WordPress reads it.
	 *
	 * A child theme needs the parent theme its Template header names. A plugin
	 * needs every plugin its Requires Plugins header names by slug; a slug
	 * names a plugin folder or a single file plugin, so both are listed.
	 *
	 * @param string                   $package Package.
	 * @param array<string, string>    $files   Its files, keyed by portable path.
	 * @param callable(string): string $read    Reads the start of a file by portable path.
	 * @return list<string> Packages, for example "themes/parent" or "plugins/woocommerce".
	 */
	public static function requires( string $package, array $files, callable $read ): array {
		$data = self::main_header( $package, $files, $read );
		if ( '' === $data ) {
			return array();
		}
		if ( self::THEME === self::kind( $package ) ) {
			$template = self::header( $data, 'Template' );
			$parent   = Location::THEMES . '/' . $template;
			return 1 === preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $template ) && $parent !== $package ? array( $parent ) : array();
		}
		$required = array();
		// As WP_Plugin_Dependencies::sanitize_dependency_slugs() reads them.
		foreach ( explode( ',', self::header( $data, 'Requires Plugins' ) ) as $slug ) {
			$slug = trim( $slug );
			if ( 1 !== preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug ) ) {
				continue;
			}
			foreach ( array( Location::PLUGINS . '/' . $slug, Location::PLUGINS . '/' . $slug . '.php' ) as $needed ) {
				if ( $needed !== $package ) {
					$required[] = $needed;
				}
			}
		}
		return array_values( array_unique( $required ) );
	}

	/**
	 * Start of the file WordPress reads a package's header from, or an empty string when none.
	 *
	 * @param string                   $package Package.
	 * @param array<string, string>    $files   Its files, keyed by portable path.
	 * @param callable(string): string $read    Reads the start of a file by portable path.
	 */
	private static function main_header( string $package, array $files, callable $read ): string {
		$kind = self::kind( $package );

		$candidates = array();
		if ( self::THEME === $kind ) {
			$candidates = array( $package . '/style.css' );
		} elseif ( self::PLUGIN === $kind ) {
			foreach ( array_keys( $files ) as $path ) {
				if ( $path === $package || ( dirname( $path ) === $package && 1 === preg_match( '/\.php$/i', $path ) ) ) {
					$candidates[] = $path;
				}
			}
		}

		foreach ( $candidates as $path ) {
			if ( ! isset( $files[ $path ] ) ) {
				continue;
			}
			$data = substr( $read( $path ), 0, self::HEADER_BYTES );
			if ( '' !== self::header( $data, self::name_header( $package ) ) ) {
				return $data;
			}
		}
		return '';
	}

	/**
	 * Header that names a package: Theme Name for a theme, Plugin Name otherwise.
	 *
	 * @param string $package Package.
	 */
	private static function name_header( string $package ): string {
		return self::THEME === self::kind( $package ) ? 'Theme Name' : 'Plugin Name';
	}

	/**
	 * One header value, as get_file_data() finds it.
	 *
	 * @param string $data   Start of the file.
	 * @param string $header Header name.
	 */
	private static function header( string $data, string $header ): string {
		$data = str_replace( "\r", "\n", $data );
		if ( 1 !== preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi', $data, $match ) ) {
			return '';
		}
		return trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] ) );
	}

	/**
	 * Static helpers only.
	 */
	private function __construct() {
	}
}
