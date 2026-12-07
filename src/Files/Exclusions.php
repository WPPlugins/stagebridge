<?php
/**
 * Default file exclusions.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Files and directories the file engine never syncs (section 16.2).
 *
 * Paths are portable paths such as "uploads/cache". A rule that matches a
 * directory excludes everything below it. Excluded files are neither read,
 * written nor deleted on either site. Extra patterns can only add
 * exclusions; the defaults cannot be switched off.
 *
 * Generated asset folders (GENERATED) are excluded from pulls, pushes,
 * manifests and restore points like caches. Only staging creation copies
 * them (see CopyPlan). They are matched after every other rule and after
 * the extra patterns, so a log, a backup, an executable file or a
 * filtered pattern inside or on them keeps its own reason.
 */
final class Exclusions {

	public const SECRET       = 'secret';
	public const CACHE        = 'cache';
	public const GENERATED    = 'generated';
	public const LOG          = 'log';
	public const BACKUP       = 'backup';
	public const EXPORT       = 'export';
	public const SESSION      = 'session';
	public const QUARANTINE   = 'quarantine';
	public const OPTIMIZATION = 'optimization';
	public const STAGEBRIDGE  = 'stagebridge';
	public const SYMLINK      = 'symlink';
	public const DROPIN       = 'environment';
	public const EXECUTABLE   = 'executable';
	public const VCS          = 'version_control';
	public const TEMPORARY    = 'temporary';
	public const UNSAFE_NAME  = 'unsafe_name';
	public const CUSTOM       = 'custom';

	private const ANY  = 'any';
	private const FILE = 'file';

	/**
	 * Default rules in evaluation order: reason, pattern on the portable path, and what it applies to.
	 */
	private const DEFAULTS = array(
		// Secrets and environment values.
		array( self::SECRET, '#(^|/)(wp-config\.php|\.htpasswd|\.env(\.[^/]*)?)$#i', self::ANY ),
		// StageBridge itself: protected storage, the Community and Pro plugin folders and the staging safety must use plugin.
		// Only these exact plugin folders, so a third party plugin such as stagebridge-forms still syncs.
		array( self::STAGEBRIDGE, '#^uploads/stagebridge-private$#', self::ANY ),
		array( self::STAGEBRIDGE, '#^plugins/stagebridge(-pro)?$#', self::ANY ),
		array( self::STAGEBRIDGE, '#^mu-plugins/stagebridge[^/]*$#', self::ANY ),
		array( self::TEMPORARY, '#^(plugins|themes)/\.sb-(build|old)-[0-9a-f]{32}$#', self::ANY ),
		// Partial transfers, version control and operating system clutter.
		array( self::TEMPORARY, '#(^|/)\.sb-[0-9a-f]{16,64}\.(part|tmp)$#', self::ANY ),
		array( self::TEMPORARY, '#(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini)$#i', self::ANY ),
		array( self::TEMPORARY, '#^uploads/(tmp|temp)$#i', self::ANY ),
		array( self::VCS, '#(^|/)\.(git|svn|hg|bzr)$#', self::ANY ),
		// Environment specific drop ins: server configuration and host must use plugins.
		array( self::DROPIN, '#(^|/)(\.user\.ini|php\.ini)$#i', self::ANY ),
		array( self::DROPIN, '#^uploads/(.+/)?(\.htaccess|web\.config)$#i', self::ANY ),
		array( self::DROPIN, '#^mu-plugins/(wpengine-common|mu-plugin\.php|wpe-[^/]+|slt-force-strong-passwords\.php|force-strong-passwords|kinsta-mu-plugins(\.php)?|gd-system-plugin(\.php)?|pantheon(\.php|-mu-plugin)|wpcomsh(-loader\.php)?|endurance-[^/]+\.php|sso\.php|0-worker\.php|wp-stack-cache\.php)$#i', self::ANY ),
		// Page caches that hold saved HTML pages for visitors, optimizer output that is rebuilt on demand, and downloaded import data.
		array( self::CACHE, '#^uploads/(cache|et-cache|wp-rocket|wpo-cache|w3tc|w3tc-config|litespeed|breeze|siteground-optimizer-assets|hummingbird-assets|wphb-cache|surerank/sitemap|wpforms/cache|ast-block-templates-json|astra-sites|st-importer|webp-express|smush-webp|perfmatters)$#i', self::ANY ),
		// Logs.
		array( self::LOG, '#\.log(\.\d+)?$#i', self::FILE ),
		array( self::LOG, '#^uploads/(wc-logs|logs?|wp-logs|cartflows-logs|pul-logs(-[a-z0-9]{6,})?)$#i', self::ANY ),
		// Existing backups and database dumps.
		array( self::BACKUP, '#^uploads/(backups?|backup-guard|backupbuddy_backups|pb_backupbuddy|backwpup-[^/]+|updraft|ai1wm-backups|wpvivid[^/]*|wp-clone|duplicator|jetbackup|wp-staging|wpstg-tmp)$#i', self::ANY ),
		array( self::BACKUP, '#^uploads/(.+/)?[^/]+\.(wpress|sql|sql\.gz|sql\.bz2|sql\.zip|daf)$#i', self::FILE ),
		// Temporary exports.
		array( self::EXPORT, '#^uploads/(wp-personal-data-exports|wp-migrate-db|wpallexport|wc-exports|exports?)$#i', self::ANY ),
		// Sessions.
		array( self::SESSION, '#^uploads/sessions?$#i', self::ANY ),
		array( self::SESSION, '#^uploads/(.+/)?sess_[A-Za-z0-9,-]+$#', self::FILE ),
		// Security quarantine and security plugin data.
		array( self::QUARANTINE, '#^uploads/(wflogs|wordfence|sucuri|quarantine|ithemes-security|aios|malcare)$#i', self::ANY ),
		// Image optimisation backups.
		array( self::OPTIMIZATION, '#^uploads/(ShortpixelBackups|imagify-backup)$#i', self::ANY ),
	);

	/**
	 * Folders of CSS, JS, fonts and images a plugin or theme built, which
	 * saved settings or post meta point to. Excluded like caches, except that
	 * staging creation copies them, because it copies the database as is.
	 */
	private const GENERATED_FOLDERS = '#^uploads/(elementor/css|elementor/google-fonts|elementor/thumbs|uag-plugin|oxygen/css|bb-plugin/cache|fusion-styles|generateblocks|bricks/css|breakdance/css|astra-addon|generatepress|bb-theme|autoptimize|essential-addons-elementor|omgf)$#i';

	/**
	 * Extra patterns as regular expressions.
	 *
	 * @var list<string>
	 */
	private $custom = array();

	/**
	 * Whether these are the exclusions of a full backup and its restore.
	 *
	 * @var bool
	 */
	private $backup = false;

	/**
	 * The default exclusions.
	 */
	public static function defaults(): self {
		return new self();
	}

	/**
	 * The defaults plus the patterns added with the stagebridge_file_exclusions filter.
	 *
	 * Staging provisioning uses the same exclusions as file sync, so a fresh
	 * staging site holds exactly the files the first sync would compare.
	 */
	public static function filtered(): self {
		/**
		 * Filters extra file exclusion patterns, for example "uploads/private-*".
		 *
		 * Patterns can only add exclusions. The defaults always apply.
		 *
		 * @param mixed[] $patterns Glob patterns on portable paths. Values that are not strings are ignored.
		 */
		$filtered = apply_filters( 'stagebridge_file_exclusions', array() );
		$patterns = array();
		foreach ( (array) $filtered as $pattern ) {
			if ( is_string( $pattern ) ) {
				$patterns[] = $pattern;
			}
		}
		return self::defaults()->with( $patterns );
	}

	/**
	 * A copy for full backups and their restores, which also leave out what
	 * StageBridge 1.x kept in uploads/stagebridge (its own backup archives).
	 *
	 * Pulls and pushes still copy that folder like any other upload: 2.0 never
	 * reads or changes 1.x data, it only does not store it again in a backup.
	 */
	public function for_backups(): self {
		$copy         = clone $this;
		$copy->backup = true;
		return $copy;
	}

	/**
	 * A copy with extra glob patterns, for example "uploads/private-*".
	 *
	 * "*" matches within one path segment and "**" across segments. A pattern
	 * matching a directory excludes everything below it. Patterns only add
	 * exclusions; a leading "!" is not supported and such a pattern is ignored.
	 *
	 * @param string[] $patterns Patterns.
	 */
	public function with( array $patterns ): self {
		$copy = clone $this;
		foreach ( $patterns as $pattern ) {
			$pattern = trim( $pattern, " \t/" );
			if ( '' === $pattern || '!' === $pattern[0] ) {
				continue;
			}
			$regex          = preg_quote( $pattern, '#' );
			$regex          = str_replace( array( '\*\*', '\*', '\?' ), array( '.*', '[^/]*', '[^/]' ), $regex );
			$copy->custom[] = '#^' . $regex . '$#';
		}
		return $copy;
	}

	/**
	 * Why a path is excluded, checking it and every parent directory, or null when it is not.
	 *
	 * @param string $path   Portable path.
	 * @param bool   $is_dir Whether the path is a directory.
	 */
	public function reason( string $path, bool $is_dir ): ?string {
		$segments = explode( '/', $path );
		$prefix   = '';
		$last     = count( $segments ) - 1;
		foreach ( $segments as $index => $segment ) {
			$prefix = '' === $prefix ? $segment : $prefix . '/' . $segment;
			$reason = $this->match( $prefix, $index < $last || $is_dir );
			if ( null !== $reason ) {
				return $reason;
			}
		}
		return null;
	}

	/**
	 * Why one entry is excluded, without checking its parents. Used while scanning, where parents were already checked.
	 *
	 * @param string $path   Portable path.
	 * @param bool   $is_dir Whether the path is a directory.
	 */
	public function match( string $path, bool $is_dir ): ?string {
		foreach ( self::DEFAULTS as $rule ) {
			if ( ( self::ANY === $rule[2] || ! $is_dir ) && 1 === preg_match( $rule[1], $path ) ) {
				return $rule[0];
			}
		}
		if ( $this->backup && 1 === preg_match( '#^uploads/stagebridge$#', $path ) ) {
			return self::STAGEBRIDGE;
		}
		foreach ( $this->custom as $regex ) {
			if ( 1 === preg_match( $regex, $path ) ) {
				return self::CUSTOM;
			}
		}
		if ( 1 === preg_match( self::GENERATED_FOLDERS, $path ) ) {
			return self::GENERATED;
		}
		if ( ! $is_dir && 0 === strpos( $path, Location::UPLOADS . '/' ) && PathGuard::is_executable_name( basename( $path ) ) ) {
			return self::EXECUTABLE;
		}
		return null;
	}

	/**
	 * Whether a portable path is a generated asset folder or inside one.
	 *
	 * @param string $path Portable path.
	 */
	public static function is_generated( string $path ): bool {
		$segments = explode( '/', $path );
		$prefix   = '';
		foreach ( $segments as $segment ) {
			$prefix = '' === $prefix ? $segment : $prefix . '/' . $segment;
			if ( 1 === preg_match( self::GENERATED_FOLDERS, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
