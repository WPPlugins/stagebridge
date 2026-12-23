<?php
/**
 * Rules staging's .htaccess has and live's does not.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Configure\StagingWriter;

defined( 'ABSPATH' ) || exit;

/**
 * StageBridge never copies .htaccess: it belongs to the server and the address of one site, and a wrong one takes
 * live down. So a rule somebody, or a plugin, added on staging is only named in the review of a pull.
 *
 * Staging starts with its own fresh .htaccess (StagingConfigurator::render_htaccess()), so live's extra rules are
 * always missing there and say nothing. Only what staging has more of is looked for, and WordPress's own block,
 * StageBridge's block and the difference of the two addresses never count. It reads the files and writes nothing.
 */
final class HtaccessRules {

	/**
	 * Most block names kept.
	 */
	private const MOST_NAMES = 5;

	/**
	 * Blocks every staging site has: WordPress's own and StageBridge's.
	 */
	private const EXPECTED = array( 'wordpress', 'stagebridge staging' );

	/**
	 * What a staging site's .htaccess has that live's lacks, or null when nothing or when a file cannot be read.
	 *
	 * @param StagingTarget   $target     Staging site.
	 * @param LiveEnvironment $live       Live site.
	 * @param Filesystem      $staging_fs Filesystem for the staging folder.
	 * @param Filesystem      $live_fs    Filesystem for live's folder.
	 * @return array{blocks: list<string>, other: bool}|null
	 */
	public static function of( StagingTarget $target, LiveEnvironment $live, Filesystem $staging_fs, Filesystem $live_fs ): ?array {
		try {
			$staging = ( new StagingWriter( $target->root(), $staging_fs ) )->read( rtrim( $target->root(), '/' ) . '/.htaccess' );
			if ( null === $staging || '' === trim( $staging ) ) {
				return null;
			}
			$roots = array( rtrim( $live->root(), '/' ) );
			$own   = self::own_folder( $live->home(), $live->siteurl() );
			if ( '' !== $own && substr( $roots[0], -strlen( $own ) ) === $own ) {
				// WordPress in a folder of its own: the rules of the address visitors use are above it.
				$roots[] = substr( $roots[0], 0, -strlen( $own ) );
			}
			$rules = '';
			foreach ( $roots as $root ) {
				$rules .= "\n" . ( new StagingWriter( $root, $live_fs ) )->read( $root . '/.htaccess' );
			}
		} catch ( UnsafePath | \RuntimeException $e ) {
			unset( $e );
			// A link, a file that is not a plain one or one PHP may not read: nothing is said rather than guessed.
			return null;
		}
		return self::missing( $staging, $rules, $target->url(), $live->home() );
	}

	/**
	 * The folder WordPress has below the address visitors use, such as "/wp", or empty when it has none.
	 * Only the paths count: http and https, or with and without www, are the same folder.
	 *
	 * @param string $home    Address visitors use.
	 * @param string $siteurl Address of WordPress.
	 */
	public static function own_folder( string $home, string $siteurl ): string {
		$home    = rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		$siteurl = rtrim( (string) wp_parse_url( $siteurl, PHP_URL_PATH ), '/' );
		return $siteurl !== $home && 0 === strpos( $siteurl, $home . '/' ) ? substr( $siteurl, strlen( $home ) ) : '';
	}

	/**
	 * Compare the two files.
	 *
	 * @param string $staging     Staging's rules.
	 * @param string $live        Live's rules.
	 * @param string $staging_url Address of staging.
	 * @param string $live_url    Address of live.
	 * @return array{blocks: list<string>, other: bool}|null
	 */
	public static function missing( string $staging, string $live, string $staging_url, string $live_url ): ?array {
		$known = "\n" . implode( "\n", self::lines( $live, array() ) ) . "\n";
		$names = array();
		$other = false;
		foreach ( self::blocks( $staging, self::addresses( $staging_url, $live_url ) ) as $block ) {
			if ( in_array( strtolower( $block['name'] ), self::EXPECTED, true ) || false !== strpos( $known, "\n" . implode( "\n", $block['rules'] ) . "\n" ) ) {
				continue;
			}
			if ( '' === $block['name'] ) {
				$other = true;
			} else {
				$names[] = $block['name'];
			}
		}
		if ( array() === $names && ! $other ) {
			return null;
		}
		$names = array_values( array_unique( $names ) );
		return array(
			'blocks' => array_slice( $names, 0, self::MOST_NAMES ),
			'other'  => $other || count( $names ) > self::MOST_NAMES,
		);
	}

	/**
	 * Staging's rules by the block they are in. A rule outside every block is one of its own, without a name.
	 *
	 * @param string                $rules File.
	 * @param array<string, string> $swap  Staging's address and path by live's.
	 * @return list<array{name: string, rules: non-empty-list<string>}>
	 */
	private static function blocks( string $rules, array $swap ): array {
		$blocks = array();
		$name   = null;
		$open   = false;
		foreach ( (array) preg_split( '/\R/', $rules ) as $line ) {
			$line = trim( (string) $line );
			if ( 1 === preg_match( '/^#\s*BEGIN\s+(.+)$/i', $line, $found ) ) {
				$name = self::name( $found[1] );
				$open = false;
				continue;
			}
			if ( 1 === preg_match( '/^#\s*END\s/i', $line . ' ' ) ) {
				$name = null;
				continue;
			}
			foreach ( self::lines( $line, $swap ) as $rule ) {
				if ( null !== $name && $open ) {
					$blocks[ count( $blocks ) - 1 ]['rules'][] = $rule;
					continue;
				}
				$blocks[] = array(
					'name'  => (string) $name,
					'rules' => array( $rule ),
				);
				$open     = null !== $name;
			}
		}
		return $blocks;
	}

	/**
	 * Rules of a file without comments, blank lines and spacing.
	 *
	 * @param string                $rules File or line.
	 * @param array<string, string> $swap  Staging's address and path by live's.
	 * @return list<string>
	 */
	private static function lines( string $rules, array $swap ): array {
		$lines = array();
		foreach ( (array) preg_split( '/\R/', $rules ) as $line ) {
			$line = trim( (string) preg_replace( '/\s+/', ' ', (string) $line ) );
			if ( '' !== $line && '#' !== $line[0] ) {
				$lines[] = array() === $swap ? $line : strtr( $line, $swap );
			}
		}
		return $lines;
	}

	/**
	 * What to read as live's in staging's rules: its host, and its path when it is in a folder.
	 *
	 * @param string $staging Address of staging.
	 * @param string $live    Address of live.
	 * @return array<string, string>
	 */
	private static function addresses( string $staging, string $live ): array {
		$swap = array();
		$path = self::path( $staging );
		if ( '/' !== $path && self::path( $live ) !== $path ) {
			$swap[ $path ] = self::path( $live );
		}
		$from = (string) wp_parse_url( $staging, PHP_URL_HOST );
		$to   = (string) wp_parse_url( $live, PHP_URL_HOST );
		if ( '' !== $from && '' !== $to && $from !== $to ) {
			$swap[ $from ] = $to;
			// As a pattern: the dots of a host are escaped in a condition.
			$swap[ str_replace( '.', '\\.', $from ) ] = str_replace( '.', '\\.', $to );
		}
		return $swap;
	}

	/**
	 * Path of an address with slashes on both ends.
	 *
	 * @param string $url Address.
	 */
	private static function path( string $url ): string {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		return '' === $path ? '/' : '/' . $path . '/';
	}

	/**
	 * Name of a block as shown to a person: plain and short.
	 *
	 * @param string $name Text after BEGIN.
	 */
	private static function name( string $name ): string {
		// A name that is not valid text gives an empty one, and its rules count as other rules.
		$name = trim( (string) preg_replace( '/[^\p{L}\p{N} ._()-]+/u', ' ', $name ) );
		return 1 === preg_match( '/^.{1,60}/us', $name, $short ) ? trim( $short[0] ) : '';
	}
}
