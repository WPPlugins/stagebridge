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

		$name_header = self::THEME === $kind ? 'Theme Name' : 'Plugin Name';
		foreach ( $candidates as $path ) {
			if ( ! isset( $files[ $path ] ) ) {
				continue;
			}
			$data = substr( $read( $path ), 0, self::HEADER_BYTES );
			$name = self::header( $data, $name_header );
			if ( '' !== $name ) {
				return array(
					'name'    => $name,
					'version' => self::header( $data, 'Version' ),
				);
			}
		}

		return array(
			'name'    => '',
			'version' => '',
		);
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
