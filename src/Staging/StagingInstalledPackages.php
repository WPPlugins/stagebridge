<?php
/**
 * Plugins and themes installed on a same host staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\InstalledPackages;
use StageBridge\Files\Location;
use StageBridge\Files\Packages;

defined( 'ABSPATH' ) || exit;

/**
 * Reads staging's plugin and theme folders from disk, the way WordPress
 * finds a plugin's main file and a theme's style.css, without loading staging.
 * Symlinked folders and files are treated as not installed.
 */
final class StagingInstalledPackages implements InstalledPackages {

	/**
	 * Bytes read from a file for its header, as WordPress reads them.
	 */
	private const HEADER_BYTES = 8192;

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Constructor.
	 *
	 * @param StagingService $staging Staging service.
	 */
	public function __construct( StagingService $staging ) {
		$this->staging = $staging;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function same_host( int $pair_id ): bool {
		$pair = $this->staging->pair( $pair_id );
		return null !== $pair && $pair->same_host && Pair::ROLE_LIVE === $pair->role && Pair::STATUS_ACTIVE === $pair->status && isset( $pair->security_meta['target'] );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $kind    plugin or theme.
	 * @param string $slug    Folder name.
	 * @return array{main_file: string, version: string}|null
	 */
	public function installed( int $pair_id, string $kind, string $slug ): ?array {
		if ( ! $this->same_host( $pair_id ) || '' === $slug || false !== strpos( $slug, '/' ) || '.' === $slug[0] ) {
			return null;
		}
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair ) {
			return null;
		}
		try {
			$content = rtrim( $this->staging->target_of( $pair )->root(), '/' ) . '/wp-content';
		} catch ( \RuntimeException $e ) {
			// Out of reach, or another live site's: nothing is known to be installed there.
			return null;
		}

		if ( Packages::THEME === $kind ) {
			$dir = $content . '/themes/' . $slug;
			return $this->real_dir( $dir ) ? $this->header( Location::THEMES, $slug, $slug . '/style.css', $dir . '/style.css' ) : null;
		}
		if ( Packages::PLUGIN !== $kind ) {
			return null;
		}

		$dir = $content . '/plugins/' . $slug;
		if ( ! $this->real_dir( $dir ) ) {
			$single = $dir . '.php';
			// A single file plugin is reported as such, so the caller can say why it is refused.
			return is_file( $single ) && ! is_link( $single ) ? $this->header( Location::PLUGINS, $slug . '.php', $slug . '.php', $single ) : null;
		}
		$names = scandir( $dir );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( '.' === $name[0] || 1 !== preg_match( '/\.php$/i', $name ) ) {
				continue;
			}
			$found = $this->header( Location::PLUGINS, $slug, $slug . '/' . $name, $dir . '/' . $name );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Main file and version when a file has the name header of its kind.
	 *
	 * @param string $location Location.
	 * @param string $package  Package below the location.
	 * @param string $main     Main file below the location.
	 * @param string $file     Absolute path.
	 * @return array{main_file: string, version: string}|null
	 */
	private function header( string $location, string $package, string $main, string $file ): ?array {
		if ( ! is_file( $file ) || is_link( $file ) ) {
			return null;
		}
		$start = file_get_contents( $file, false, null, 0, self::HEADER_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the header of a local staging file.
		if ( false === $start ) {
			return null;
		}
		$headers = Packages::headers(
			$location . '/' . $package,
			array( $location . '/' . $main => '' ),
			static function () use ( $start ): string {
				return $start;
			}
		);
		return '' === $headers['name'] ? null : array(
			'main_file' => $main,
			'version'   => $headers['version'],
		);
	}

	/**
	 * Whether a path is a real folder, not a symlink.
	 *
	 * @param string $dir Path.
	 */
	private function real_dir( string $dir ): bool {
		return is_dir( $dir ) && ! is_link( $dir );
	}
}
