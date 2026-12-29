<?php
/**
 * The supported locations of one site.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Maps portable paths such as "plugins/akismet/akismet.php" to absolute
 * paths, and guarantees they stay inside an allowed root.
 *
 * Roots are resolved once. A root may itself be a symlink (hosts often link
 * the uploads directory to other storage), but below a root no symlink is
 * ever followed. Roots that are, contain, or sit inside WordPress core
 * (the core directory, wp-admin, wp-includes) are refused, as are roots that
 * overlap each other. Code locations exist only on same host pairs.
 */
final class Locations {

	/**
	 * Locations keyed by key.
	 *
	 * @var array<string, Location>
	 */
	private $locations = array();

	/**
	 * Whether this site is paired with a site on the same host.
	 *
	 * @var bool
	 */
	private $same_host;

	/**
	 * Constructor.
	 *
	 * A root that does not exist yet is accepted when its parent exists, so
	 * a missing mu-plugins directory can be created on first write.
	 *
	 * @param array<string, string> $roots     Absolute roots keyed by location key.
	 * @param string                $core_root WordPress core directory (ABSPATH).
	 * @param bool                  $same_host Whether the pair shares a host.
	 * @throws UnsafePath When a root is unknown, missing, overlapping or exposes core.
	 */
	public function __construct( array $roots, string $core_root, bool $same_host ) {
		$this->same_host = $same_host;

		$core = realpath( $core_root );
		if ( false === $core ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The WordPress core directory does not exist.', 'stagebridge' ) : 'The WordPress core directory does not exist.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		foreach ( $roots as $key => $path ) {
			$key = (string) $key;
			if ( ! in_array( $key, Location::ALL, true ) ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Unknown location.', 'stagebridge' ) : 'Unknown location.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( ! $same_host && in_array( $key, Location::CODE, true ) ) {
				continue;
			}
			$root = self::resolve( $path );
			self::refuse_core( $root, $core );
			$this->locations[ $key ] = new Location( $key, $root );
		}

		foreach ( $this->locations as $a ) {
			foreach ( $this->locations as $b ) {
				if ( $a !== $b && self::within( $a->root(), $b->root() ) ) {
					throw new UnsafePath( function_exists( '__' ) ? __( 'Locations must not overlap.', 'stagebridge' ) : 'Locations must not overlap.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
				}
			}
		}
	}

	/**
	 * Locations of the WordPress site that is loaded.
	 *
	 * @param bool $same_host Whether the pair shares a host.
	 */
	public static function for_current_site( bool $same_host ): self {
		$candidates = array(
			Location::UPLOADS    => wp_get_upload_dir()['basedir'],
			Location::PLUGINS    => WP_PLUGIN_DIR,
			Location::THEMES     => get_theme_root(),
			Location::MU_PLUGINS => WPMU_PLUGIN_DIR,
		);

		$roots = array();
		foreach ( $candidates as $key => $path ) {
			if ( '' !== $path && false !== realpath( dirname( $path ) ) ) {
				$roots[ $key ] = $path;
			}
		}

		return new self( $roots, ABSPATH, $same_host );
	}

	/**
	 * Whether the pair shares a host.
	 */
	public function same_host(): bool {
		return $this->same_host;
	}

	/**
	 * A location by key, or null when it is not available on this pair.
	 *
	 * @param string $key Location key.
	 */
	public function get( string $key ): ?Location {
		return $this->locations[ $key ] ?? null;
	}

	/**
	 * Available locations.
	 *
	 * @return list<Location>
	 */
	public function all(): array {
		return array_values( $this->locations );
	}

	/**
	 * Roots of the code locations.
	 *
	 * @return list<string>
	 */
	public function code_roots(): array {
		$roots = array();
		foreach ( $this->locations as $location ) {
			if ( $location->is_code() ) {
				$roots[] = $location->root();
			}
		}
		return $roots;
	}

	/**
	 * Split a path into its location and the path relative to the location root.
	 *
	 * @param string $path Portable path.
	 * @return array{Location, string}
	 * @throws UnsafePath When the path is unsafe or its location is not available.
	 */
	public function split( string $path ): array {
		$path  = PathGuard::normalize( $path );
		$slash = strpos( $path, '/' );
		if ( false === $slash ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'Paths name a file inside a location.', 'stagebridge' ) : 'Paths name a file inside a location.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		$location = $this->locations[ substr( $path, 0, $slash ) ] ?? null;
		if ( null === $location ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The location is not available on this pair.', 'stagebridge' ) : 'The location is not available on this pair.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		return array( $location, substr( $path, $slash + 1 ) );
	}

	/**
	 * Absolute path of a portable path, refusing any symlink below the root.
	 *
	 * Every existing component is checked with lstat. Components that do not
	 * exist yet are fine; they are created as plain directories. A name that
	 * is not UTF-8 gets its real bytes back here (see PortableName).
	 *
	 * @param string     $path Portable path.
	 * @param Filesystem $fs   Filesystem.
	 * @throws UnsafePath When the path is unsafe or reached through a symlink.
	 */
	public function absolute( string $path, Filesystem $fs ): string {
		list( $location, $relative ) = $this->split( $path );

		$current  = $location->root();
		$segments = explode( '/', $relative );
		$last     = count( $segments ) - 1;

		$stat = $fs->stat( $current );
		if ( null !== $stat && ! $stat->is_dir() ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'The location root is not a directory.', 'stagebridge' ) : 'The location root is not a directory.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}

		foreach ( $segments as $index => $segment ) {
			$current .= '/' . PortableName::decode( $segment );
			if ( null === $stat ) {
				continue;
			}
			$stat = $fs->stat( $current );
			if ( null === $stat ) {
				continue;
			}
			if ( $stat->is_link() ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'Symlinks are never followed.', 'stagebridge' ) : 'Symlinks are never followed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			if ( $index < $last && ! $stat->is_dir() ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'A parent of the path is not a directory.', 'stagebridge' ) : 'A parent of the path is not a directory.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
		}

		return $current;
	}

	/**
	 * Resolve a root, allowing one that does not exist yet below an existing parent.
	 *
	 * @param string $path Root.
	 * @throws UnsafePath When neither the root nor its parent exists.
	 */
	private static function resolve( string $path ): string {
		$real = realpath( $path );
		if ( false !== $real ) {
			if ( ! is_dir( $real ) ) {
				throw new UnsafePath( function_exists( '__' ) ? __( 'A location root is not a directory.', 'stagebridge' ) : 'A location root is not a directory.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
			}
			return $real;
		}

		$parent = realpath( dirname( $path ) );
		if ( false === $parent || ! is_dir( $parent ) || is_link( $path ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'A location root does not exist.', 'stagebridge' ) : 'A location root does not exist.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
		return rtrim( $parent, '/' ) . '/' . basename( $path );
	}

	/**
	 * Refuse a root that would expose WordPress core.
	 *
	 * @param string $root Resolved root.
	 * @param string $core Resolved core directory.
	 * @throws UnsafePath When it would.
	 */
	private static function refuse_core( string $root, string $core ): void {
		if ( self::within( $core, $root ) || self::within( $root, $core . '/wp-admin' ) || self::within( $root, $core . '/wp-includes' ) ) {
			throw new UnsafePath( function_exists( '__' ) ? __( 'WordPress core is never a file location.', 'stagebridge' ) : 'WordPress core is never a file location.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as data and escaped where shown.
		}
	}

	/**
	 * Whether a path is the same as, or inside, a directory.
	 *
	 * @param string $path Path.
	 * @param string $dir  Directory.
	 */
	private static function within( string $path, string $dir ): bool {
		$dir = rtrim( $dir, '/' );
		return $path === $dir || '' === $dir || 0 === strpos( $path, $dir . '/' );
	}
}
