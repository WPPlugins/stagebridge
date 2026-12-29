<?php
/**
 * Keeps a staging folder from running any WordPress PHP while StageBridge creates or removes it.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Files\Filesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\StagingFailure;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * The guard of a staging folder that is not ready.
 *
 * While staging is copied, its folder already holds wp-load.php, wp-admin
 * and the plugins, but no working wp-config.php. Without a guard a visitor
 * could open wp-admin/setup-config.php there, enter a database of their own
 * and install WordPress as an administrator, and on hosts that keep
 * wp-config.php above the web root wp-load.php would load live's own
 * wp-config.php for a subdomain staging folder.
 *
 * Every WordPress request passes through one of two root files:
 * wp-load.php loads wp-config.php from its own folder first, and only
 * looks in the parent folder when that file is missing, and
 * setup-config.php loads wp-settings.php directly (wp-config.php ends by
 * loading it too). So the guard is a placeholder wp-config.php and a
 * placeholder wp-settings.php at the staging root. Each answers 503 with a
 * short neutral text and stops, and defines nothing. This needs no server
 * rules, so it works on Apache, LiteSpeed, nginx and IIS alike. Deny rules
 * (.htaccess and web.config, the ones protected storage uses) are added as
 * an extra layer where the server reads them.
 *
 * The copy never writes these four names at the root (CopyPlan). Configure
 * replaces each placeholder but wp-settings.php in one rename, never
 * deleting first. The real wp-settings.php goes in last, once the first
 * baseline is complete (Provisioner), so staging runs nothing until its
 * wp-config.php, settings and safety profile are in place, and nobody
 * works there while StageBridge writes down what both sites have in common.
 * Removal puts the guard back first and deletes it last.
 */
final class StagingGuard {

	/**
	 * Second line of a placeholder, which tells it apart from any other file.
	 */
	public const SIGNATURE = '/* StageBridge staging guard. Nothing runs here until StageBridge has finished with this staging site. */';

	/**
	 * Root files that stop every request while the guard is in place.
	 */
	public const PHP_FILES = array( 'wp-config.php', 'wp-settings.php' );

	/**
	 * Every root file of the guard: the two placeholders, then the deny rules Apache, LiteSpeed and IIS read.
	 */
	public const FILES = array( 'wp-config.php', 'wp-settings.php', '.htaccess', 'web.config' );

	/**
	 * The guard's web.config as earlier releases wrote it, by release. A staging folder
	 * left part way by one of them is still held by it: configure removes it and the
	 * next install replaces it with the current rules.
	 */
	public const EARLIER_WEB_CONFIGS = array(
		'2.0.0-rc.13' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
		'2.0.0-rc.14' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" applyToWebDAV=\"false\">\n\t\t\t\t\t<clear />\n\t\t\t\t</fileExtensions>\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
	);

	/**
	 * Staging folder.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Filesystem for the staging folder.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Constructor.
	 *
	 * @param string     $root Staging folder.
	 * @param Filesystem $fs   Filesystem for the staging folder.
	 */
	public function __construct( string $root, Filesystem $fs ) {
		$this->root = rtrim( $root, '/' );
		$this->fs   = $fs;
	}

	/**
	 * The placeholder PHP file: a 503 with a short text, and nothing else.
	 */
	public static function php(): string {
		$text = function_exists( '__' ) ? __( 'Staging is being prepared. Please try again in a few minutes.', 'stagebridge' ) : 'Staging is being prepared. Please try again in a few minutes.';
		$html = function_exists( 'esc_html' ) ? esc_html( $text ) : htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
		return implode(
			"\n",
			array(
				'<?php',
				self::SIGNATURE,
				'if ( ! headers_sent() ) {',
				"\thttp_response_code( 503 );",
				"\theader( 'Content-Type: text/html; charset=utf-8' );",
				"\theader( 'Retry-After: 300' );",
				"\theader( 'Cache-Control: no-store, max-age=0' );",
				"\theader( 'X-Robots-Tag: noindex, nofollow' );",
				'}',
				'echo ' . var_export( $html, true ) . ';', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP literal of escaped text.
				'exit;',
				'',
			)
		);
	}

	/**
	 * Contents of a guard file.
	 *
	 * @param string $name Root file name, one of FILES.
	 */
	public static function contents( string $name ): string {
		switch ( $name ) {
			case '.htaccess':
				return "# StageBridge staging guard.\n" . ProtectedStorage::DENY_HTACCESS;
			case 'web.config':
				return ProtectedStorage::DENY_WEB_CONFIG;
		}
		return self::php();
	}

	/**
	 * Put the guard in place before anything is copied, and again on every
	 * later request until configure, which leaves the placeholder wp-settings.php.
	 *
	 * A missing file is written and a guard file is left as it is, except a
	 * web.config of an earlier release, which gets the current rules. Any
	 * other web.config (staging's own, or one somebody put there) is left as
	 * it is too, unless $replace is set. During
	 * creation the folder was empty and carries this pair's marker, so any
	 * other file there came from StageBridge's own copy, except a
	 * wp-config.php: the copy never writes one, so a foreign wp-config.php
	 * stops the job and stays untouched (the other guard files are written
	 * first, so whatever it set up cannot load WordPress), unless it is the staging site's own
	 * real wp-config.php that a configure request wrote before it died
	 * without saving its progress: that one is kept, the other guard files
	 * still hold every request, and configure writes it again. Removal
	 * passes $replace, because every file of a staging site being removed
	 * is going anyway.
	 *
	 * @param bool                          $replace    Whether a foreign wp-config.php is replaced as well.
	 * @param (callable(string): bool)|null $own_config Whether the contents of a wp-config.php are staging's own, written by configure.
	 * @throws StagingFailure When the staging folder holds a wp-config.php StageBridge did not write.
	 * @throws UnsafePath     When a folder on the way is a symlink.
	 */
	public function install( bool $replace = false, ?callable $own_config = null ): void {
		$writer  = new StagingWriter( $this->root, $this->fs );
		$foreign = false;
		foreach ( self::FILES as $name ) {
			$file = $this->root . '/' . $name;
			$stat = $this->fs->stat( $file );
			if ( null !== $stat && $this->is_guard( $name ) && ( 'web.config' !== $name || self::contents( $name ) === $this->fs->read( $file, 0, max( 1, $stat->size() ) ) ) ) {
				continue;
			}
			if ( null !== $stat && 'web.config' === $name && ! $replace && ! $this->is_guard( $name ) ) {
				// Staging's own rules (StagingConfigurator) or somebody else's: never overwritten while staging is
				// created. The placeholders still stop every request, and configure says when the rules are not its own.
				continue;
			}
			if ( null !== $stat && 'wp-config.php' === $name && ! $replace ) {
				$own = null !== $own_config && $stat->is_file() && ! $stat->is_link() && $stat->size() <= StagingWriter::MAX_READ && $own_config( $this->fs->read( $file, 0, max( 1, $stat->size() ) ) );
				// A foreign one is left in place, but the other guard files still go in before the job stops.
				$foreign = $foreign || ! $own;
				continue;
			}
			if ( null !== $stat && ( $stat->is_link() || ! $stat->is_file() ) ) {
				if ( ! $stat->is_link() ) {
					throw new UnsafePath( 'A staging guard file is not a plain file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
				// A link is removed as a link, never followed.
				$this->fs->delete( $file );
			}
			$writer->write( $file, self::contents( $name ) );
		}
		if ( $foreign ) {
			$message = 'Someone else may have set up this staging folder. Its wp-config.php was not written by StageBridge, so StageBridge stopped and left it in place. Code in this folder runs as the same server account as the live site, so the live site files may also be affected. Remove the staging site and check the live site.';
			throw new StagingFailure( function_exists( '__' ) ? __( 'Someone else may have set up this staging folder. Its wp-config.php was not written by StageBridge, so StageBridge stopped and left it in place. Code in this folder runs as the same server account as the live site, so the live site files may also be affected. Remove the staging site and check the live site.', 'stagebridge' ) : $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Whether a root file is the guard's own.
	 *
	 * @param string $name Root file name, one of FILES.
	 */
	public function is_guard( string $name ): bool {
		$file = $this->root . '/' . $name;
		$stat = $this->fs->stat( $file );
		if ( null === $stat || $stat->is_link() || ! $stat->is_file() || $stat->size() > 4096 ) {
			return false;
		}
		$contents = $this->fs->read( $file, 0, max( 1, $stat->size() ) );
		if ( in_array( $name, self::PHP_FILES, true ) ) {
			return 0 === strpos( $contents, "<?php\n" . self::SIGNATURE . "\n" );
		}
		return self::contents( $name ) === $contents || ( 'web.config' === $name && in_array( $contents, self::EARLIER_WEB_CONFIGS, true ) );
	}

	/**
	 * Whether any part of the guard is still in place.
	 */
	public function holds(): bool {
		foreach ( self::FILES as $name ) {
			if ( $this->is_guard( $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove the guard's web.config where staging keeps none (any server but
	 * IIS). On IIS configure replaces it with staging's own rules first
	 * (StagingConfigurator), so this finds nothing. The .htaccess is
	 * replaced by the staging rules instead, and the two placeholders by the
	 * real files. Only the guard's own web.config is ever deleted.
	 */
	public function release_deny(): void {
		if ( $this->is_guard( 'web.config' ) ) {
			$this->fs->delete( $this->root . '/web.config' );
		}
	}
}
