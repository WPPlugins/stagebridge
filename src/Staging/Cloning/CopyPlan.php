<?php
/**
 * What provisioning copies from live.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Cloning;

use StageBridge\Files\Exclusions;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\LiveEnvironment;
use StageBridge\Staging\StagingFolder;

defined( 'ABSPATH' ) || exit;

/**
 * The folders copied into a new staging site and the rules for what is left out.
 *
 * Copied: the files directly in the WordPress root, wp-admin, wp-includes,
 * the content folder and the uploads folder, which always lands in the
 * staging site's own wp-content/uploads. Other folders in the root belong
 * to other applications or other staging sites and are never entered.
 *
 * Left out: everything file sync excludes (section 16.2, including the
 * patterns of the stagebridge_file_exclusions filter, so a new staging
 * site holds exactly the files the first sync compares), the live
 * wp-config.php with every copy of it, database dumps in the root and the
 * content folder, server configuration, object and page cache drop ins
 * that could share a cache with live, and symlinks, which are never
 * followed. wp-settings.php is held back and put in place last, once the
 * first baseline is complete, so the staging guard (StagingGuard) stops
 * every request until staging is ready. The StageBridge plugin folder is copied, and so are
 * .htaccess and web.config files in uploads, which usually protect them. The folders of extensions such as Pro are not copied here:
 * StagingCompanions copies the ones an extension lists, while they are active on live.
 *
 * Generated asset folders in uploads (Exclusions::GENERATED, such as
 * elementor/css or uag-plugin) are copied although file sync excludes them,
 * because the database is copied as is and its meta says those files
 * exist. Every other rule still applies inside them, so executable files,
 * logs and backups there stay out.
 */
final class CopyPlan {

	public const KIND_ROOT    = 'root';
	public const KIND_CORE    = 'core';
	public const KIND_CONTENT = 'content';
	public const KIND_UPLOADS = 'uploads';

	public const SKIP_NOT_WORDPRESS = 'not_wordpress';
	public const SKIP_SYMLINK       = 'symlink';
	public const SKIP_SPECIAL       = 'special';
	public const SKIP_STAGING       = 'staging_site';

	/**
	 * Root files that are environment specific.
	 */
	private const ROOT_ENVIRONMENT = '#^(\.htaccess|web\.config|\.user\.ini|php\.ini|\.maintenance|wordfence-waf\.php)$#i';

	/**
	 * The root file the copy leaves to configure: setup-config.php loads it without
	 * wp-config.php, so a placeholder holds its name until staging is ready.
	 */
	public const HELD_ROOT_FILE = 'wp-settings.php';

	/**
	 * Root files that are backups or exports.
	 */
	private const ROOT_BACKUP = '#\.(sql|sql\.gz|sql\.bz2|sql\.zip|zip|tar|tar\.gz|tgz|gz|bz2|7z|rar|wpress|daf|bak|jpa)$#i';

	/**
	 * Copies of wp-config.php people and editors leave behind, such as wp-config.php.bak or wp-config-old.php.
	 * They hold live's database password, and most open as plain text on the web.
	 */
	private const CONFIG_COPY = '#wp[-_ ]?config(?!ur)#i';

	/**
	 * Database dumps, also with something added to the name, such as dump.sql.gz or dump.sql.1.
	 */
	private const DUMP = '#\.(sql|mysql|dump|wpress|daf|sqlite3?)([.~_-].*)?(?<!\.php)$#iD';

	/**
	 * Text files in generated folders whose live URLs are rewritten, by extension.
	 */
	private const REWRITE_TEXT = '#\.(css|js|json|map|svg|html?|txt)$#i';

	/**
	 * Content folder entries that hold caches, upgrades, backups or security data.
	 */
	private const CONTENT_SKIP = array(
		'#^(cache|et-cache|litespeed|w3tc-config|wp-rocket-config|wflogs|wp-cloudflare-super-page-cache)$#i' => Exclusions::CACHE,
		'#^(upgrade|upgrade-temp-backup|uploads-tmp)$#i' => Exclusions::TEMPORARY,
		'#^(backup[^/]*|backups-dup-[^/]+|ai1wm-backups|updraft|wpvividbackups|managewp|infinitewp|wp-snapshots)$#i' => Exclusions::BACKUP,
		'#^(object-cache\.php|advanced-cache\.php|db\.php|sunrise\.php)$#i' => Exclusions::DROPIN,
	);

	/**
	 * Units in copy order.
	 *
	 * @var list<array{kind: string, source: string, target: string}>
	 */
	private $units;

	/**
	 * Staging root.
	 *
	 * @var string
	 */
	private $target_root;

	/**
	 * Exclusions shared with file sync.
	 *
	 * @var Exclusions
	 */
	private $exclusions;

	/**
	 * Real paths of folders never entered.
	 *
	 * @var array<string, true>
	 */
	private $skip_dirs = array();

	/**
	 * Real path of the uploads folder, which has its own unit.
	 *
	 * @var string
	 */
	private $uploads;

	/**
	 * Use for_live().
	 *
	 * @param list<array{kind: string, source: string, target: string}> $units       Units.
	 * @param string                                                    $target_root Staging root.
	 * @param Exclusions                                                $exclusions  Exclusions.
	 * @param string[]                                                  $skip_dirs   Folders never entered.
	 * @param string                                                    $uploads     Uploads folder.
	 */
	private function __construct( array $units, string $target_root, Exclusions $exclusions, array $skip_dirs, string $uploads ) {
		$this->units       = $units;
		$this->target_root = $target_root;
		$this->exclusions  = $exclusions;
		$this->uploads     = $uploads;
		foreach ( $skip_dirs as $dir ) {
			$this->skip_dirs[ $dir ] = true;
		}
	}

	/**
	 * Plan for copying a live site into a staging root.
	 *
	 * @param LiveEnvironment $live        Live site.
	 * @param string          $target_root Staging root, which may not exist yet.
	 * @param Exclusions      $exclusions  Exclusions shared with file sync.
	 * @param string[]        $skip_dirs   Folders never entered, such as other staging sites.
	 * @throws UnsafePath When the staging root would be inside a copied folder or contain live.
	 */
	public static function for_live( LiveEnvironment $live, string $target_root, Exclusions $exclusions, array $skip_dirs = array() ): self {
		$target = StagingFolder::normalize( $target_root );
		$root   = $live->root();

		$units = array(
			array(
				'kind'   => self::KIND_ROOT,
				'source' => $root,
				'target' => '',
			),
		);
		foreach ( array( 'wp-admin', 'wp-includes' ) as $core ) {
			if ( is_dir( $root . '/' . $core ) ) {
				$units[] = array(
					'kind'   => self::KIND_CORE,
					'source' => $root . '/' . $core,
					'target' => $core,
				);
			}
		}
		$units[] = array(
			'kind'   => self::KIND_CONTENT,
			'source' => $live->content_dir(),
			'target' => 'wp-content',
		);
		$units[] = array(
			'kind'   => self::KIND_UPLOADS,
			'source' => $live->uploads_dir(),
			'target' => 'wp-content/uploads',
		);

		foreach ( $units as $unit ) {
			if ( self::KIND_ROOT === $unit['kind'] ) {
				if ( self::within( $unit['source'], $target ) ) {
					throw new UnsafePath( 'The staging folder must not contain the live site.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
				continue;
			}
			if ( self::within( $target, $unit['source'] ) || self::within( $unit['source'], $target ) ) {
				throw new UnsafePath( 'The staging folder must not be inside or around a folder that is copied.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
			}
		}

		$skip   = array_map( array( StagingFolder::class, 'normalize' ), $skip_dirs );
		$skip[] = $target;

		return new self( $units, $target, $exclusions, $skip, StagingFolder::normalize( $live->uploads_dir() ) );
	}

	/**
	 * Units in copy order.
	 *
	 * @return list<array{kind: string, source: string, target: string}>
	 */
	public function units(): array {
		return $this->units;
	}

	/**
	 * Staging root.
	 */
	public function target_root(): string {
		return $this->target_root;
	}

	/**
	 * Why a folder found while copying is never entered: SKIP_STAGING for a
	 * staging site, an empty string for the uploads folder (it has its own
	 * unit), or null when it is entered.
	 *
	 * @param string $path Absolute folder.
	 */
	public function folder_reason( string $path ): ?string {
		$real = realpath( $path );
		$real = false === $real ? $path : $real;
		if ( $real === $this->uploads ) {
			return '';
		}
		return isset( $this->skip_dirs[ $path ] ) || isset( $this->skip_dirs[ $real ] ) ? self::SKIP_STAGING : null;
	}

	/**
	 * Why an entry is left out, or null when it is copied.
	 *
	 * Parents were checked before, so only the entry itself is matched.
	 *
	 * @param string $kind     Unit kind.
	 * @param string $relative Path relative to the unit source.
	 * @param bool   $is_dir   Whether it is a folder.
	 */
	public function reason( string $kind, string $relative, bool $is_dir ): ?string {
		switch ( $kind ) {
			case self::KIND_ROOT:
				return $this->root_reason( $relative, $is_dir );

			case self::KIND_CORE:
				return $this->exclusions->match( 'core/' . $relative, $is_dir );

			case self::KIND_CONTENT:
				return $this->content_reason( $relative, $is_dir );

			case self::KIND_UPLOADS:
				$reason = $this->exclusions->match( 'uploads/' . $relative, $is_dir );
				if ( Exclusions::GENERATED === $reason ) {
					return null;
				}
				if ( Exclusions::DROPIN === $reason && 1 === preg_match( '#(^|/)(\.htaccess|web\.config)$#i', $relative ) ) {
					return null;
				}
				return $reason;
		}
		return self::SKIP_NOT_WORDPRESS;
	}

	/**
	 * Whether a file left out is one to tell the person about: a copy of wp-config.php, another file
	 * with passwords, a database dump or a backup, in the root or the content folder of live.
	 *
	 * Live's own wp-config.php is always left out, so it is not named.
	 *
	 * @param string $kind     Unit kind.
	 * @param string $relative Path relative to the unit source.
	 * @param string $reason   Why it is left out.
	 */
	public static function is_worth_naming( string $kind, string $relative, string $reason ): bool {
		if ( ! in_array( $reason, array( Exclusions::SECRET, Exclusions::BACKUP ), true ) ) {
			return false;
		}
		if ( self::KIND_ROOT === $kind ) {
			return 'wp-config.php' !== $relative;
		}
		return self::KIND_CONTENT === $kind && ! self::is_code( $relative );
	}

	/**
	 * Whether a file to copy is inside a generated asset folder of uploads.
	 *
	 * @param string $kind     Unit kind.
	 * @param string $relative Path relative to the unit source.
	 */
	public function is_generated( string $kind, string $relative ): bool {
		return self::KIND_UPLOADS === $kind && Exclusions::is_generated( 'uploads/' . $relative );
	}

	/**
	 * Whether a file's name says it holds text whose live URLs are rewritten when it is in a generated folder.
	 *
	 * @param string $relative Path relative to the unit source.
	 */
	public static function is_rewritable_text( string $relative ): bool {
		return 1 === preg_match( self::REWRITE_TEXT, basename( $relative ) );
	}

	/**
	 * Rules for entries directly in the WordPress root.
	 *
	 * @param string $name   Name.
	 * @param bool   $is_dir Whether it is a folder.
	 */
	private function root_reason( string $name, bool $is_dir ): ?string {
		if ( $is_dir ) {
			return self::SKIP_NOT_WORDPRESS;
		}
		if ( StagingFolder::MARKER === $name ) {
			return Exclusions::STAGEBRIDGE;
		}
		if ( self::HELD_ROOT_FILE === $name ) {
			// It is put in place last, when staging opens (StagingConfigurator::open()). Until then the staging guard holds this name (StagingGuard).
			return '';
		}
		if ( 1 === preg_match( self::ROOT_ENVIRONMENT, $name ) ) {
			return Exclusions::DROPIN;
		}
		$reason = self::private_copy( $name );
		if ( null !== $reason ) {
			return $reason;
		}
		if ( 1 === preg_match( self::ROOT_BACKUP, $name ) ) {
			return Exclusions::BACKUP;
		}
		if ( 1 === preg_match( '#^error_log$#i', $name ) ) {
			return Exclusions::LOG;
		}
		return $this->exclusions->match( 'root/' . $name, false );
	}

	/**
	 * Rules for the content folder.
	 *
	 * @param string $relative Path relative to the content folder.
	 * @param bool   $is_dir   Whether it is a folder.
	 */
	private function content_reason( string $relative, bool $is_dir ): ?string {
		if ( self::is_code( $relative ) ) {
			$reason = $this->exclusions->match( $relative, $is_dir );
			if ( Exclusions::STAGEBRIDGE === $reason && 1 === preg_match( '#^plugins/stagebridge$#', $relative ) ) {
				return null;
			}
			return $reason;
		}

		if ( ! $is_dir ) {
			$reason = self::private_copy( basename( $relative ) );
			if ( null !== $reason ) {
				return $reason;
			}
		}

		if ( false === strpos( $relative, '/' ) ) {
			if ( ! $is_dir && 1 === preg_match( self::ROOT_BACKUP, $relative ) ) {
				return Exclusions::BACKUP;
			}
			foreach ( self::CONTENT_SKIP as $pattern => $reason ) {
				if ( 1 === preg_match( $pattern, $relative ) ) {
					return $reason;
				}
			}
		}

		return $this->exclusions->match( 'content/' . $relative, $is_dir );
	}

	/**
	 * Why a file is a copy of live's secrets or database, or null when its name does not say so.
	 *
	 * Files of plugins and themes never get here: a plugin may well hold an install.sql.
	 *
	 * @param string $name File name.
	 */
	private static function private_copy( string $name ): ?string {
		if ( 'wp-config-sample.php' === strtolower( $name ) ) {
			return null;
		}
		if ( 1 === preg_match( self::CONFIG_COPY, $name ) ) {
			return Exclusions::SECRET;
		}
		return 1 === preg_match( self::DUMP, $name ) ? Exclusions::BACKUP : null;
	}

	/**
	 * Whether a path in the content folder belongs to the plugins, themes or must use plugins.
	 *
	 * @param string $relative Path relative to the content folder.
	 */
	private static function is_code( string $relative ): bool {
		return in_array( explode( '/', $relative )[0], array( 'plugins', 'themes', 'mu-plugins' ), true );
	}

	/**
	 * Whether a path is the same as, or inside, a folder.
	 *
	 * @param string $path Path.
	 * @param string $dir  Folder.
	 */
	private static function within( string $path, string $dir ): bool {
		$dir = rtrim( $dir, '/' );
		return $path === $dir || 0 === strpos( $path, $dir . '/' );
	}
}
