<?php
/**
 * The live site a staging site is made from.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\WordPress\StoredOption;

defined( 'ABSPATH' ) || exit;

/**
 * Folders, URLs and database settings of the live site, read once.
 *
 * Provisioning only ever reads these places. Folders are stored without a
 * trailing slash and with symlinks resolved where they exist.
 */
final class LiveEnvironment {

	/**
	 * Values by name.
	 *
	 * @var array<string, mixed>
	 */
	private $values;

	/**
	 * Constructor. Missing folders default to the standard WordPress layout below the root.
	 *
	 * @param array<string, mixed> $values Values: root, content_dir, uploads_dir, plugins_dir,
	 *                                     mu_plugins_dir, themes_dir, home, stored_home, siteurl, db_host,
	 *                                     db_name, db_user, db_password, db_charset, db_collate,
	 *                                     table_prefix, multisite, is_staging, constants.
	 * @throws \InvalidArgumentException When the root is missing.
	 */
	public function __construct( array $values ) {
		$root = isset( $values['root'] ) && is_string( $values['root'] ) ? self::folder( $values['root'] ) : '';
		if ( '' === $root ) {
			throw new \InvalidArgumentException( 'The live site needs a root folder.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$content = isset( $values['content_dir'] ) && is_string( $values['content_dir'] ) ? self::folder( $values['content_dir'] ) : $root . '/wp-content';
		$home    = isset( $values['home'] ) && is_string( $values['home'] ) ? rtrim( $values['home'], '/' ) : 'https://example.org';

		$this->values = array_merge(
			array(
				'uploads_dir'    => $content . '/uploads',
				'plugins_dir'    => $content . '/plugins',
				'mu_plugins_dir' => $content . '/mu-plugins',
				'themes_dir'     => $content . '/themes',
				'siteurl'        => $home,
				'stored_home'    => $home,
				'db_host'        => 'localhost',
				'db_name'        => '',
				'db_user'        => '',
				'db_password'    => '',
				'db_charset'     => 'utf8mb4',
				'db_collate'     => '',
				'table_prefix'   => 'wp_',
				'multisite'      => false,
				'is_staging'     => false,
				'constants'      => array(),
			),
			$values,
			array(
				'root'        => $root,
				'content_dir' => $content,
				'home'        => $home,
			)
		);

		foreach ( array( 'uploads_dir', 'plugins_dir', 'mu_plugins_dir', 'themes_dir' ) as $key ) {
			$this->values[ $key ] = self::folder( (string) $this->values[ $key ] );
		}
		$this->values['siteurl'] = rtrim( (string) $this->values['siteurl'], '/' );
	}

	/**
	 * The WordPress site that is running.
	 */
	public static function for_current_site(): self {
		global $wpdb;

		$constants = array();
		foreach ( array( 'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT', 'WP_POST_REVISIONS', 'AUTOSAVE_INTERVAL', 'EMPTY_TRASH_DAYS', 'DISALLOW_FILE_EDIT', 'FORCE_SSL_ADMIN', 'WP_DEFAULT_THEME', 'CONCATENATE_SCRIPTS', 'IMAGE_EDIT_OVERWRITE', 'MEDIA_TRASH', 'WP_AUTO_UPDATE_CORE', 'AUTOMATIC_UPDATER_DISABLED', 'FS_METHOD', 'FS_CHMOD_DIR', 'FS_CHMOD_FILE' ) as $name ) {
			if ( defined( $name ) ) {
				$constants[ $name ] = constant( $name );
			}
		}

		return new self(
			array(
				'root'           => ABSPATH,
				'content_dir'    => WP_CONTENT_DIR,
				'uploads_dir'    => wp_get_upload_dir()['basedir'],
				'plugins_dir'    => WP_PLUGIN_DIR,
				'mu_plugins_dir' => WPMU_PLUGIN_DIR,
				'themes_dir'     => get_theme_root(),
				'home'           => (string) get_option( 'home' ),
				'stored_home'    => (string) StoredOption::get( 'home' ),
				'siteurl'        => (string) get_option( 'siteurl' ),
				'db_host'        => DB_HOST,
				'db_name'        => DB_NAME,
				'db_user'        => DB_USER,
				'db_password'    => DB_PASSWORD,
				'db_charset'     => defined( 'DB_CHARSET' ) ? DB_CHARSET : 'utf8mb4',
				'db_collate'     => defined( 'DB_COLLATE' ) ? DB_COLLATE : '',
				'table_prefix'   => $wpdb->prefix,
				'multisite'      => is_multisite(),
				'is_staging'     => defined( 'STAGEBRIDGE_STAGING' ),
				'constants'      => $constants,
			)
		);
	}

	/**
	 * A copy with some values replaced.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public function with( array $values ): self {
		return new self( array_merge( $this->values, $values ) );
	}

	/**
	 * A copy with another root. Every other folder stays.
	 *
	 * @param string $root Root.
	 */
	public function with_root( string $root ): self {
		return $this->with( array( 'root' => $root ) );
	}

	/**
	 * WordPress root (ABSPATH).
	 */
	public function root(): string {
		return (string) $this->values['root'];
	}

	/**
	 * Content folder.
	 */
	public function content_dir(): string {
		return (string) $this->values['content_dir'];
	}

	/**
	 * Uploads folder.
	 */
	public function uploads_dir(): string {
		return (string) $this->values['uploads_dir'];
	}

	/**
	 * Plugins folder.
	 */
	public function plugins_dir(): string {
		return (string) $this->values['plugins_dir'];
	}

	/**
	 * Must use plugins folder.
	 */
	public function mu_plugins_dir(): string {
		return (string) $this->values['mu_plugins_dir'];
	}

	/**
	 * Themes folder.
	 */
	public function themes_dir(): string {
		return (string) $this->values['themes_dir'];
	}

	/**
	 * Home URL without a trailing slash.
	 */
	public function home(): string {
		return (string) $this->values['home'];
	}

	/**
	 * Home URL as WordPress had it stored when these values were read, whatever wp-config.php or a plugin makes of it.
	 */
	public function stored_home(): string {
		return (string) $this->values['stored_home'];
	}

	/**
	 * WordPress address without a trailing slash.
	 */
	public function siteurl(): string {
		return (string) $this->values['siteurl'];
	}

	/**
	 * Database host.
	 */
	public function db_host(): string {
		return (string) $this->values['db_host'];
	}

	/**
	 * Database name.
	 */
	public function db_name(): string {
		return (string) $this->values['db_name'];
	}

	/**
	 * Database user.
	 */
	public function db_user(): string {
		return (string) $this->values['db_user'];
	}

	/**
	 * Database password.
	 */
	public function db_password(): string {
		return (string) $this->values['db_password'];
	}

	/**
	 * Database charset.
	 */
	public function db_charset(): string {
		return (string) $this->values['db_charset'];
	}

	/**
	 * Database collation.
	 */
	public function db_collate(): string {
		return (string) $this->values['db_collate'];
	}

	/**
	 * Table prefix.
	 */
	public function table_prefix(): string {
		return (string) $this->values['table_prefix'];
	}

	/**
	 * Whether the live site is a multisite network.
	 */
	public function is_multisite(): bool {
		return (bool) $this->values['multisite'];
	}

	/**
	 * Whether the running site is itself a StageBridge staging site.
	 */
	public function is_staging(): bool {
		return (bool) $this->values['is_staging'];
	}

	/**
	 * Plain configuration constants worth keeping on staging, such as WP_MEMORY_LIMIT.
	 *
	 * @return array<string, mixed>
	 */
	public function constants(): array {
		return (array) $this->values['constants'];
	}

	/**
	 * Absolute folder without a trailing slash, symlinks resolved when it exists.
	 *
	 * @param string $path Folder.
	 */
	private static function folder( string $path ): string {
		$path = rtrim( $path, '/' );
		if ( '' === $path ) {
			return '';
		}
		$real = realpath( $path );
		return false === $real ? $path : $real;
	}
}
