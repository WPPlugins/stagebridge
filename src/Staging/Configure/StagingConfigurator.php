<?php
/**
 * Turns the copied files and tables into a working staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Configure;

use StageBridge\Database\Schema;
use StageBridge\Deploy\BackgroundJobs;
use StageBridge\Staging\Cloning\CopyPlan;
use StageBridge\Files\FileRights;
use StageBridge\Files\Filesystem;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Recovery\DatabaseFailure;
use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Staging\LiveEnvironment;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\StagingFolder;
use StageBridge\Staging\StagingTarget;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\Storage\StorageKey;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * Environment transformation and the staging safety profile.
 *
 * Files: a fresh wp-config.php, an .htaccess with the staging rewrite base,
 * on IIS a web.config with the staging rewrite rule and
 * the safety profile must use plugin. Live's wp-settings.php replaces the
 * staging guard's placeholder later, once the first baseline is complete
 * (open(), StagingGuard). Database: the staging URLs, no
 * indexing, the default uploads folder inside the staging site, the safety
 * profile settings, a new protected storage secret and StageBridge's own
 * tables. Everything here only writes the staging site and can run again.
 */
final class StagingConfigurator {

	/**
	 * File names staging's server never hands out: copies of wp-config.php, database dumps, backups an
	 * editor leaves behind and files with passwords. The password of a staging site is asked by WordPress,
	 * so it does not cover files.
	 *
	 * A server also matches the last part of a page address. Those hold no dot, or end in .html, so every
	 * name needs a dot or a tilde, and pages, scripts, styles, pictures and fonts are never refused.
	 */
	private const PRIVATE_NAMES = '(?i)^(?!.*\.(css|m?js|map|html?|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|eot)$)((?=.*[.~]).*wp[-_ ]?config(?!ur)|.*\.(sql|mysql|dump|wpress|daf|sqlite3?)([.~_-]|$)|.*\.(bak|old|orig|save|swp|swo)[0-9]*$|.*~$|\.env(\.|$)|\.htpasswd$)';

	/**
	 * First line of the StageBridge block of the staging .htaccess.
	 */
	public const BLOCK_BEGIN = '# BEGIN StageBridge staging';

	/**
	 * Last line of the StageBridge block of the staging .htaccess.
	 */
	public const BLOCK_END = '# END StageBridge staging';

	/**
	 * Second line of staging's own web.config, which tells it apart from the guard's and from any other.
	 */
	public const WEB_CONFIG_SIGNATURE = '<!-- StageBridge staging rules. StageBridge wrote this file when it created this staging site. -->';

	/**
	 * First line of staging's own web.config.
	 */
	private const XML_DECLARATION = '<?xml version="1.0" encoding="UTF-8"?>';

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Staging site.
	 *
	 * @var StagingTarget
	 */
	private $target;

	/**
	 * Staging database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Filesystem for the staging folder.
	 *
	 * @var Filesystem
	 */
	private $fs;

	/**
	 * Live database, compared with the staging connection before every change.
	 *
	 * @var \wpdb
	 */
	private $live_db;

	/**
	 * What needs saying about the last write_files() without stopping the job.
	 *
	 * @var list<string>
	 */
	private $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live   Live site.
	 * @param StagingTarget   $target Staging site.
	 * @param \wpdb           $db     Staging database with the staging prefix.
	 * @param Filesystem      $fs      Filesystem for the staging folder.
	 * @param \wpdb           $live_db Live database.
	 */
	public function __construct( LiveEnvironment $live, StagingTarget $target, \wpdb $db, Filesystem $fs, \wpdb $live_db ) {
		$this->live    = $live;
		$this->target  = $target;
		$this->db      = $db;
		$this->fs      = $fs;
		$this->live_db = $live_db;
	}

	/**
	 * Write the safety profile, wp-config.php, .htaccess and on IIS web.config.
	 *
	 * Runs after configure_database(), so staging's settings are in place too.
	 * Each file replaces what is there in one rename, so the placeholder
	 * wp-config.php is never missing before the real one is in place. The
	 * placeholder that holds the name of wp-settings.php stays, and stops
	 * every request until open().
	 *
	 * @throws StagingFailure When the safety profile template cannot be read.
	 */
	public function write_files(): void {
		$root = $this->target->root();

		$template = SafetyProfile::contents();
		if ( '' === $template ) {
			throw new StagingFailure( __( 'The staging safety plugin is missing from StageBridge.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$this->write( $root . '/wp-content/mu-plugins/' . SafetyProfile::FILE, $template );

		$this->write(
			$root . '/wp-config.php',
			WpConfig::render(
				array(
					'db_name'      => $this->target->db_name(),
					'db_user'      => $this->target->db_user(),
					'db_password'  => $this->target->db_password(),
					'db_host'      => $this->target->db_host(),
					'db_charset'   => $this->live->db_charset(),
					'db_collate'   => $this->live->db_collate(),
					'table_prefix' => $this->target->prefix(),
					'home'         => $this->target->url(),
					'pair_uuid'    => $this->target->pair_uuid(),
					'constants'    => $this->live->constants(),
				)
			),
			self::live_config_rights( $this->live, $root )
		);

		$this->write( $root . '/.htaccess', $this->htaccess() );
		$guard          = new StagingGuard( $root, $this->fs );
		$this->warnings = array();
		if ( ! self::tighten_config( $this->live, $root ) ) {
			$this->warnings[] = self::open_config_warning();
		}
		if ( self::on_iis() ) {
			$this->write_web_config( $guard );
		}
		// Elsewhere the guard's web.config goes, as before. On IIS staging's own rules replaced it in one rename.
		$guard->release_deny();
	}

	/**
	 * What needs saying about the last write_files() without stopping the job.
	 *
	 * @return list<string>
	 */
	public function warnings(): array {
		return $this->warnings;
	}

	/**
	 * Write staging's own web.config in place of the guard's, or of the one
	 * an earlier try of configure wrote, in one rename.
	 *
	 * A web.config that is neither (somebody put it there, or it is a link
	 * or a folder) is never overwritten or deleted: staging keeps it, and a
	 * warning says that staging's rewrite rules were not written, like a
	 * foreign wp-config.php is never touched. Unlike that one it does not
	 * stop the job: it cannot load WordPress with a database of its own, and
	 * whoever can write it can write any file in the folder.
	 *
	 * @param StagingGuard $guard The guard of the staging folder.
	 */
	private function write_web_config( StagingGuard $guard ): void {
		$file = $this->target->root() . '/web.config';
		if ( null !== $this->fs->stat( $file ) && ! $guard->is_guard( 'web.config' ) && ! $this->holds_own_web_config( $file ) ) {
			$this->warnings[] = __( 'The staging folder already held a web.config file that StageBridge did not write, so StageBridge left it as it is and did not add the staging rewrite rules. If staging pages other than the home page answer 404 or show the live site, add the WordPress rewrite rule for the staging folder to that file and start its rules with a clear element.', 'stagebridge' );
			return;
		}
		$this->write( $file, $this->web_config() );
	}

	/**
	 * Whether a staging file is a plain file that starts like staging's own web.config.
	 *
	 * @param string $file Absolute file.
	 */
	private function holds_own_web_config( string $file ): bool {
		$stat = $this->fs->stat( $file );
		if ( null === $stat || $stat->is_link() || ! $stat->is_file() || $stat->size() > StagingWriter::MAX_READ ) {
			return false;
		}
		return self::is_own_web_config( $this->fs->read( $file, 0, max( 1, $stat->size() ) ) );
	}

	/**
	 * Whether this request runs on IIS 7 or later, as WordPress itself detects it.
	 */
	private static function on_iis(): bool {
		return ! empty( $GLOBALS['is_iis7'] ) || self::iis_rewrites();
	}

	/**
	 * Whether IIS has the URL Rewrite module, as WordPress itself decides
	 * before it writes rewrite rules to live's web.config.
	 */
	private static function iis_rewrites(): bool {
		return function_exists( 'iis7_supports_permalinks' ) && iis7_supports_permalinks();
	}

	/**
	 * Open staging: put live's wp-settings.php in place of the guard's placeholder, the last file that stops every
	 * request. The copy held it back (CopyPlan).
	 *
	 * Does nothing when staging is open already, as after an earlier version, which opened it before the baseline.
	 *
	 * @param LiveEnvironment $live Live site.
	 * @param string          $root Staging folder.
	 * @param Filesystem      $fs   Filesystem for the staging folder.
	 * @throws StagingFailure When live's wp-settings.php cannot be read.
	 */
	public static function open( LiveEnvironment $live, string $root, Filesystem $fs ): void {
		if ( ! ( new StagingGuard( $root, $fs ) )->is_guard( CopyPlan::HELD_ROOT_FILE ) ) {
			return;
		}
		$file   = $root . '/' . CopyPlan::HELD_ROOT_FILE;
		$source = $live->root() . '/' . CopyPlan::HELD_ROOT_FILE;
		$reader = new NativeFilesystem();
		$writer = new StagingWriter( $root, $fs );
		$stat   = $reader->stat( $source );
		if ( null === $stat ) {
			// Live has none, so staging has none either.
			$writer->delete( $file, $root );
			return;
		}
		if ( $stat->is_link() || ! $stat->is_file() || $stat->size() > StagingWriter::MAX_READ ) {
			throw new StagingFailure( __( 'StageBridge could not read the live wp-settings.php file.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$contents = $reader->read( $source, 0, max( 1, $stat->size() ) );
		if ( strlen( $contents ) !== $stat->size() ) {
			throw new StagingFailure( __( 'StageBridge could not read the live wp-settings.php file.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$writer->write( $file, $contents );
	}

	/**
	 * Point the staging options at staging and install StageBridge's tables there.
	 *
	 * @param array<string, mixed> $profile Safety profile settings.
	 * @throws StagingFailure When a setting or table cannot be written, or staging may be the live database.
	 */
	public function configure_database( array $profile ): void {
		SchemaGuard::check_connection( $this->target, $this->db, $this->live_db );

		$this->set_option( 'siteurl', $this->target->url() );
		$this->set_option( 'home', $this->target->url() );
		$this->set_option( 'blog_public', '0' );
		$this->set_option( 'upload_path', '' );
		$this->set_option( 'upload_url_path', '' );
		$this->set_option( SafetyProfile::OPTION, serialize( $profile ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stored the way update_option() stores arrays.
		// Staging records who changes what from its creation on, so its record covers every change there. Live's record is not staging's.
		$this->set_option( PersonChanges::OPTION, serialize( PersonChanges::fresh( 0 ) ), 'no' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Stored the way update_option() stores arrays.
		// A background permission names a live person and a live job, with a hash derived from their password: live's own.
		// It lives in live's jobs table, which the copy never takes, and staging's own tables below start empty. Rows
		// under the names grants had before schema version 10, and the option that says one is open, are removed.
		$this->delete_background_permissions();
		$this->delete_sign_in_keys();
		try {
			$own  = StorageKey::stored( $this->db, $this->options_table() );
			$live = StorageKey::stored( $this->live_db, $this->live->table_prefix() . 'options' );
		} catch ( DatabaseFailure $e ) {
			throw new StagingFailure( $e->getMessage(), $e->detail() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		if ( ! StorageKey::valid( $own ) || $own === $live ) {
			// Staging names its private files with its own secret, never live's.
			$this->set_option( ProtectedStorage::SECRET_OPTION, bin2hex( random_bytes( 32 ) ), 'no' );
		}

		// Plugins bound to an outside account, such as Site Kit, must not act as live from here.
		$disconnector = new StagingDisconnector( $this->target, $this->db, $this->live_db, $this->live->table_prefix() );
		$disconnector->run();
		if ( '' !== $disconnector->warning() ) {
			// A new staging site must never be left connected.
			throw new StagingFailure( $disconnector->warning() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}

		$schema = new Schema( $this->target->prefix(), $this->db->get_charset_collate() );
		foreach ( $schema->create_statements() as $key => $sql ) {
			SchemaGuard::check( $this->target, $this->db, $this->live_db, $this->live->table_prefix(), $schema->table( $key ) );
			$sql = (string) preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql );
			if ( false === $this->db->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Schema statements with checked staging table names.
				throw new StagingFailure( __( 'StageBridge could not create its tables on the staging site.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		}
	}

	/**
	 * The staging .htaccess for this staging site.
	 */
	public function htaccess(): string {
		return self::render_htaccess( $this->target->url_path() );
	}

	/**
	 * The staging .htaccess: no server page cache, the noindex header on
	 * every response, the marker denied, and WordPress rewrites for the
	 * staging path.
	 *
	 * The headers are set by the server with "always", so they also reach
	 * static files, 304 responses and any response a server cache sends.
	 *
	 * @param string $base URL path of the staging site, with slashes on both ends.
	 */
	public static function render_htaccess( string $base ): string {
		return self::render_block() . "\n\n" . implode(
			"\n",
			array(
				'# BEGIN WordPress',
				'<IfModule mod_rewrite.c>',
				'RewriteEngine On',
				'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
				'RewriteBase ' . $base,
				'RewriteRule ^index\.php$ - [L]',
				'RewriteCond %{REQUEST_FILENAME} !-f',
				'RewriteCond %{REQUEST_FILENAME} !-d',
				'RewriteRule . ' . $base . 'index.php [L]',
				'</IfModule>',
				'# END WordPress',
				'',
			)
		);
	}

	/**
	 * The staging web.config for this staging site and this server.
	 */
	public function web_config(): string {
		return self::render_web_config( $this->target->url_path(), $this->target->pair_uuid(), self::iis_rewrites() );
	}

	/**
	 * Staging's own web.config for IIS: the marker hidden, the noindex
	 * header on every response, and WordPress's IIS rule
	 * (WP_Rewrite::iis7_url_rewrite_rules) for the staging path.
	 *
	 * A subfolder inherits live's rules, so the rules start with a clear:
	 * live's WordPress rule never answers staging, and a rule of the same
	 * name never meets another (IIS answers 500.19 for that). The rule is
	 * named after the pair, never WordPress's own "WordPress: <home>". The
	 * marker and the header are removed before they are added for the same
	 * reason. The rewrite section is left out when IIS has no URL Rewrite
	 * module, because IIS answers 500.19 for a section it does not know.
	 * Apache, LiteSpeed and nginx never read this file.
	 *
	 * @param string $base      URL path of the staging site, with slashes on both ends.
	 * @param string $pair_uuid Pair UUID of the staging site.
	 * @param bool   $rewrite   Whether IIS has the URL Rewrite module.
	 */
	public static function render_web_config( string $base, string $pair_uuid, bool $rewrite ): string {
		$lines = array(
			self::XML_DECLARATION,
			self::WEB_CONFIG_SIGNATURE,
			'<configuration>',
			"\t<system.webServer>",
			"\t\t<security>",
			"\t\t\t<requestFiltering>",
			"\t\t\t\t<hiddenSegments>",
			"\t\t\t\t\t<remove segment=\"" . self::xml( StagingFolder::MARKER ) . '" />',
			"\t\t\t\t\t<add segment=\"" . self::xml( StagingFolder::MARKER ) . '" />',
			"\t\t\t\t</hiddenSegments>",
			"\t\t\t</requestFiltering>",
			"\t\t</security>",
			"\t\t<httpProtocol>",
			"\t\t\t<customHeaders>",
			"\t\t\t\t<remove name=\"X-Robots-Tag\" />",
			"\t\t\t\t<add name=\"X-Robots-Tag\" value=\"noindex, nofollow\" />",
			"\t\t\t</customHeaders>",
			"\t\t</httpProtocol>",
		);
		if ( $rewrite ) {
			$lines = array_merge(
				$lines,
				array(
					"\t\t<rewrite>",
					"\t\t\t<rules>",
					"\t\t\t\t<clear />",
					"\t\t\t\t<rule name=\"" . self::xml( 'StageBridge staging ' . $pair_uuid ) . '" patternSyntax="Wildcard">',
					"\t\t\t\t\t<match url=\"*\" />",
					"\t\t\t\t\t<conditions>",
					"\t\t\t\t\t\t<add input=\"{REQUEST_FILENAME}\" matchType=\"IsFile\" negate=\"true\" />",
					"\t\t\t\t\t\t<add input=\"{REQUEST_FILENAME}\" matchType=\"IsDirectory\" negate=\"true\" />",
					"\t\t\t\t\t</conditions>",
					"\t\t\t\t\t<action type=\"Rewrite\" url=\"" . self::xml( $base . 'index.php' ) . '" />',
					"\t\t\t\t</rule>",
					"\t\t\t</rules>",
					"\t\t</rewrite>",
				)
			);
		}
		$lines[] = "\t</system.webServer>";
		$lines[] = '</configuration>';
		$lines[] = '';
		return implode( "\n", $lines );
	}

	/**
	 * Whether a web.config is staging's own: its first two lines are the ones render_web_config() writes.
	 *
	 * @param string $contents Contents of a web.config.
	 */
	public static function is_own_web_config( string $contents ): bool {
		return 0 === strpos( $contents, self::XML_DECLARATION . "\n" . self::WEB_CONFIG_SIGNATURE . "\n" );
	}

	/**
	 * Text for an XML attribute.
	 *
	 * @param string $text Text.
	 */
	private static function xml( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Access rules that refuse everyone, for Apache 2.4 and for older servers.
	 *
	 * @return list<string>
	 */
	private static function refuse_all(): array {
		return array(
			'<IfModule mod_authz_core.c>',
			"\tRequire all denied",
			'</IfModule>',
			'<IfModule !mod_authz_core.c>',
			"\tOrder deny,allow",
			"\tDeny from all",
			'</IfModule>',
		);
	}

	/**
	 * Replace the StageBridge block of an .htaccess, or put it first when there is none. Nothing else changes.
	 *
	 * @param string $htaccess Current .htaccess.
	 * @param bool   $caching  Whether caching is being tested on this staging site.
	 */
	public static function with_block( string $htaccess, bool $caching = false ): string {
		$start = strpos( $htaccess, self::BLOCK_BEGIN );
		$end   = false === $start ? false : strpos( $htaccess, self::BLOCK_END, $start );
		if ( false === $start || false === $end ) {
			return self::render_block( $caching ) . "\n" . $htaccess;
		}
		return substr( $htaccess, 0, $start ) . self::render_block( $caching ) . substr( $htaccess, $end + strlen( self::BLOCK_END ) );
	}

	/**
	 * The StageBridge block of the staging .htaccess, from its BEGIN line to its END line.
	 *
	 * @param bool $caching Whether caching is being tested, so the server cache is not switched off.
	 */
	public static function render_block( bool $caching = false ): string {
		// Without these three lines and this header a cache on the server may keep pages.
		$lookup = $caching ? array() : array( '<IfModule LiteSpeed>', 'CacheLookup off', '</IfModule>' );
		$header = $caching ? array() : array( 'Header always set X-LiteSpeed-Cache-Control "no-cache"' );
		return implode(
			"\n",
			array_merge(
				array(
					self::BLOCK_BEGIN,
					'<Files "' . StagingFolder::MARKER . '">',
				),
				self::refuse_all(),
				array(
					'</Files>',
					'<FilesMatch "' . self::PRIVATE_NAMES . '">',
				),
				self::refuse_all(),
				array( '</FilesMatch>' ),
				$lookup,
				array(
					'<IfModule mod_headers.c>',
					'Header always set X-Robots-Tag "noindex, nofollow"',
				),
				$header,
				array(
					'</IfModule>',
					self::BLOCK_END,
				)
			)
		);
	}

	/**
	 * Create or replace a staging option.
	 *
	 * @param string $name     Option name.
	 * @param string $value    Stored value.
	 * @param string $autoload Autoload flag.
	 * @throws StagingFailure When it cannot be written.
	 */
	private function set_option( string $name, string $value, string $autoload = 'yes' ): void {
		$db    = $this->db;
		$table = $this->options_table();
		$done  = $db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
			$db->prepare(
				'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)',
				$table,
				$name,
				$value,
				$autoload
			)
		);
		if ( false === $done ) {
			throw new StagingFailure( __( 'A staging setting could not be saved.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Delete live's sign in keys, which WordPress keeps as options when wp-config.php has none.
	 *
	 * Staging's wp-config.php defines new ones, so nothing on staging reads these, and with them someone
	 * who can read staging's database could open what live seals with its keys.
	 *
	 * @throws StagingFailure When one cannot be deleted.
	 */
	private function delete_sign_in_keys(): void {
		foreach ( array_merge( array_map( 'strtolower', WpConfig::SALTS ), array( 'secret_key' ) ) as $name ) {
			if ( false === $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s', $this->options_table(), $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
				throw new StagingFailure( __( 'A staging setting could not be saved.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		}
	}

	/**
	 * Remove rows the copy brought from live under the option names grants had before schema version 10, and set
	 * the option that says a grant is open to '0'.
	 *
	 * @throws StagingFailure When one cannot be removed.
	 */
	private function delete_background_permissions(): void {
		$db    = $this->db;
		$table = $this->options_table();
		$names = $db->get_col( $db->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name = %s', $table, $db->esc_like( BackgroundJobs::GRANT_PREFIX ) . '%', BackgroundJobs::ANY_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( BackgroundJobs::ANY_OPTION !== $name && 1 !== preg_match( '/^' . preg_quote( BackgroundJobs::GRANT_PREFIX, '/' ) . '[0-9]+$/D', $name ) ) {
				continue;
			}
			if ( BackgroundJobs::ANY_OPTION === $name ) {
				continue;
			}
			if ( false === $db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s', $table, $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
				throw new StagingFailure( __( 'A staging setting could not be saved.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		}
		// Staging holds no grant: an autoloaded '0', so its admin pages pay no query for it either.
		$this->set_option( BackgroundJobs::ANY_OPTION, '0' );
	}

	/**
	 * Staging options table, checked to carry the staging prefix.
	 *
	 * @throws StagingFailure When it does not.
	 */
	private function options_table(): string {
		$table = $this->target->prefix() . 'options';
		if ( ! $this->target->owns_table( $table, $this->live->table_prefix() ) ) {
			throw new StagingFailure( __( 'StageBridge refused to write a table without the staging prefix.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		return $table;
	}

	/**
	 * Rights and group staging's wp-config.php may have: those of live's, in live's folder or as WordPress allows the
	 * one above it, without the people a shut live folder keeps out.
	 *
	 * @param LiveEnvironment $live Live site.
	 * @param string          $root Absolute staging folder.
	 * @return array{int, int|null}|null Null when it cannot be found.
	 */
	public static function live_config_rights( LiveEnvironment $live, string $root ): ?array {
		foreach ( array( $live->root(), dirname( $live->root() ) ) as $folder ) {
			$file = @realpath( $folder . '/wp-config.php' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The folder above may be out of reach.
			if ( false !== $file ) {
				$rights = FileRights::with_group( $file );
				return null === $rights ? null : FileRights::outside( $rights, dirname( $file ), $root );
			}
		}
		return null;
	}

	/**
	 * What to say when the server refused to close staging's wp-config.php.
	 */
	public static function open_config_warning(): string {
		return __( 'The server did not let StageBridge make the staging wp-config.php as private as the live one. It holds the staging database password, so please set its rights by hand.', 'stagebridge' );
	}

	/**
	 * Close a staging wp-config.php that is open to more people than live's, as earlier versions wrote it.
	 *
	 * Only ever takes rights away, and only from a plain file of this PHP account in the staging folder.
	 *
	 * @param LiveEnvironment $live Live site.
	 * @param string          $root Staging folder, already known to belong to this staging site.
	 */
	public static function tighten_config( LiveEnvironment $live, string $root ): bool {
		$file = $root . '/wp-config.php';
		$like = self::live_config_rights( $live, $root );
		$now  = FileRights::with_group( $file );
		if ( null === $like || null === $now || ! is_file( $file ) ) {
			return true;
		}
		// The staging folder can be shut itself, as one made by a hosting panel often is.
		$open = FileRights::outside( $now, $root, $live->root() );
		if ( 0 === ( $open[0] & ~( $like[0] | 0600 ) ) && ( 0 === ( $open[0] & 0070 ) || $open[1] === $like[1] ) ) {
			return true;
		}
		// Root changes nothing in a folder of another account, which could put a link in place of the file.
		if ( FileRights::root_in_other_hands( $root ) ) {
			return true;
		}
		return FileRights::place( $file, 'wp-config.php', ( $now[0] & $like[0] ) | 0600, $like[1] );
	}

	/**
	 * Write a file atomically inside the staging folder.
	 *
	 * @param string                    $file     Absolute file.
	 * @param string                    $contents Contents.
	 * @param array{int, int|null}|null $like     Rights and group of another file this one must be as private as.
	 * @throws UnsafePath When the file is outside the staging folder or reached through a symlink.
	 */
	private function write( string $file, string $contents, ?array $like = null ): void {
		( new StagingWriter( $this->target->root(), $this->fs ) )->write( $file, $contents, $like );
	}
}
