<?php
/**
 * Provisioning preflight.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging\Preflight;

use StageBridge\Files\Exclusions;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Cloning\CopyPlan;
use StageBridge\Staging\Cloning\DatabaseCloner;
use StageBridge\Staging\Database\DatabaseChoice;
use StageBridge\Staging\Database\DatabaseDetector;
use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Staging\Database\StagingDb;
use StageBridge\Staging\StagingFailure;
use StageBridge\Staging\LiveEnvironment;
use StageBridge\Staging\StagingFolder;
use StageBridge\Staging\StagingRequest;
use StageBridge\Staging\StagingTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Section 17.2: everything that must hold before provisioning writes anything.
 *
 * Checks only read, with one exception: when the staging database is
 * reachable, empty for the staging prefix and kept apart from live, a probe
 * table carrying the staging prefix is created, written, altered and
 * dropped, because shared hosts often grant less than SHOW GRANTS claims.
 *
 * Disk space needs the size of the files to copy, which can take several
 * requests to measure, so run() reports it as pending and the provision job
 * calls disk() once it has measured.
 */
final class Preflight {

	/**
	 * Oldest PHP version StageBridge runs on.
	 */
	public const MIN_PHP = '7.4.0';

	/**
	 * Longest table name the database accepts.
	 */
	public const MAX_TABLE_NAME = 64;

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Host facts.
	 *
	 * @var Host
	 */
	private $host;

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live Live site.
	 * @param \wpdb           $wpdb Live database.
	 * @param Host            $host Host facts.
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Host $host ) {
		$this->live = $live;
		$this->wpdb = $wpdb;
		$this->host = $host;
	}

	/**
	 * Run every check except disk space.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param string[]      $busy   Folders and table keys of other staging sites and unfinished provisions.
	 */
	public function run( StagingTarget $target, array $busy ): PreflightReport {
		$report = new PreflightReport();

		$this->php( $report );
		$this->site( $report );
		$this->live_prefix( $report );
		$this->target( $report, $target );
		$this->folder( $report, $target );
		$this->database( $report, $target, $busy );
		$this->prefix_names( $report, $target );
		$this->table_names( $report, $target );
		$report->add( 'disk_space', Check::PENDING, __( 'Free disk space is checked once the files to copy have been measured.', 'stagebridge' ) );
		$this->limits( $report, $target );

		if ( in_array( $target->root(), $busy, true ) || in_array( $target->tables_key(), $busy, true ) ) {
			$report->add( 'concurrent', Check::FAIL, __( 'Another staging site or an unfinished staging job already uses this folder or these database tables.', 'stagebridge' ) );
		} elseif ( self::nested_folder( $target->root(), $busy ) ) {
			// Removing the outer staging site would empty the inner one.
			$report->add( 'concurrent', Check::FAIL, __( 'This folder is inside another staging site\'s folder, or holds one. Choose a folder outside every other staging site.', 'stagebridge' ) );
		} elseif ( array() !== DatabaseDetector::overlapping_prefixes( $busy, $target->db_host(), $target->db_name(), $target->prefix() ) ) {
			// Removing one of the two staging sites must never be able to take the other one's tables.
			$report->add( 'concurrent', Check::FAIL, __( 'Another staging site in this database uses a table prefix that starts with this prefix, or this prefix starts with its prefix. Choose a different table prefix.', 'stagebridge' ) );
		} else {
			$report->add( 'concurrent', Check::PASS, __( 'No other staging job uses this folder or these tables.', 'stagebridge' ) );
		}

		return $report;
	}

	/**
	 * Check free disk space for the measured files.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 * @param int             $bytes  Bytes of files to copy.
	 */
	public function disk( PreflightReport $report, StagingTarget $target, int $bytes ): void {
		$free = $this->host->free_space( dirname( $target->root() ) );
		/* translators: %s: size such as "120 MB". */
		$need = sprintf( __( 'The staging files need about %s.', 'stagebridge' ), size_format( $bytes ) );

		if ( null === $free ) {
			$report->add( 'disk_space', Check::WARN, $need . ' ' . __( 'The free disk space could not be read, so make sure there is enough.', 'stagebridge' ) );
			return;
		}
		// Ten percent and 50 MB of headroom for the database, logs and the site itself.
		$required = (int) ( $bytes * 1.1 ) + 52428800;
		if ( $free < $required ) {
			/* translators: %s: size such as "120 MB". */
			$report->add( 'disk_space', Check::FAIL, $need . ' ' . sprintf( __( 'Only %s is free.', 'stagebridge' ), size_format( $free ) ) );
			return;
		}
		$report->add( 'disk_space', $free < 2 * $required ? Check::WARN : Check::PASS, $need . ' ' . sprintf( /* translators: %s: size such as "120 MB". */ __( '%s is free.', 'stagebridge' ), size_format( $free ) ) );
	}

	/**
	 * PHP version and the extensions provisioning needs.
	 *
	 * @param PreflightReport $report Report.
	 */
	private function php( PreflightReport $report ): void {
		if ( version_compare( $this->host->php_version(), self::MIN_PHP, '<' ) ) {
			/* translators: 1: PHP version in use, 2: required version. */
			$report->add( 'php', Check::FAIL, sprintf( __( 'PHP %1$s is too old. StageBridge needs PHP %2$s or newer.', 'stagebridge' ), $this->host->php_version(), '7.4' ) );
			return;
		}
		foreach ( array( 'mysqli', 'json' ) as $extension ) {
			if ( ! $this->host->has_extension( $extension ) ) {
				/* translators: %s: PHP extension name. */
				$report->add( 'php', Check::FAIL, sprintf( __( 'The PHP extension %s is missing.', 'stagebridge' ), $extension ) );
				return;
			}
		}
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			$report->add( 'php', Check::FAIL, __( 'PHP cannot encrypt the stored staging credentials (sodium is missing).', 'stagebridge' ) );
			return;
		}
		$report->add( 'php', Check::PASS, __( 'PHP is compatible.', 'stagebridge' ) );
	}

	/**
	 * The live table prefix. An empty one cannot be told apart from any staging prefix.
	 *
	 * @param PreflightReport $report Report.
	 */
	private function live_prefix( PreflightReport $report ): void {
		if ( '' === $this->live->table_prefix() ) {
			$report->add( 'live_prefix', Check::FAIL, __( 'Your site\'s database tables have no prefix. StageBridge needs a table prefix (for example wp_) to keep staging apart from your live site.', 'stagebridge' ) );
			return;
		}
		$report->add( 'live_prefix', Check::PASS, __( 'The live database tables have a prefix.', 'stagebridge' ) );
	}

	/**
	 * Multisite, staging of staging, and the WordPress layout.
	 *
	 * @param PreflightReport $report Report.
	 */
	private function site( PreflightReport $report ): void {
		$report->add(
			'multisite',
			$this->live->is_multisite() ? Check::FAIL : Check::PASS,
			$this->live->is_multisite() ? __( 'Staging sites for multisite networks are not supported.', 'stagebridge' ) : __( 'This is a single site.', 'stagebridge' )
		);
		$report->add(
			'staging_site',
			$this->live->is_staging() ? Check::FAIL : Check::PASS,
			$this->live->is_staging() ? __( 'This site is itself a StageBridge staging site. Create staging sites from the live site.', 'stagebridge' ) : __( 'This is not a staging site.', 'stagebridge' )
		);

		$content = $this->live->content_dir();
		if ( $this->live->home() !== $this->live->siteurl() ) {
			$report->add( 'layout', Check::FAIL, __( 'WordPress is installed in its own folder (the WordPress address differs from the site address). Automatic staging does not support this layout yet.', 'stagebridge' ) );
		} elseif ( $this->live->plugins_dir() !== $content . '/plugins' || $this->live->themes_dir() !== $content . '/themes' || $this->live->mu_plugins_dir() !== $content . '/mu-plugins' ) {
			$report->add( 'layout', Check::FAIL, __( 'The plugin, theme or must use plugin folder was moved out of the content folder. Automatic staging does not support this layout.', 'stagebridge' ) );
		} else {
			$report->add( 'layout', Check::PASS, __( 'The WordPress folder layout is supported.', 'stagebridge' ) );
		}
	}

	/**
	 * The staging URL, its scheme and its domain.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 */
	private function target( PreflightReport $report, StagingTarget $target ): void {
		$live_host    = strtolower( (string) wp_parse_url( $this->live->home(), PHP_URL_HOST ) );
		$staging_host = strtolower( (string) wp_parse_url( $target->url(), PHP_URL_HOST ) );
		$live_https   = 'https' === wp_parse_url( $this->live->home(), PHP_URL_SCHEME );
		$https        = 'https' === wp_parse_url( $target->url(), PHP_URL_SCHEME );
		$subdomain    = StagingRequest::SUBDOMAIN === $target->topology();

		$problem = null;
		if ( $subdomain && $staging_host === $live_host ) {
			$problem = __( 'The staging URL must use another host name than the live site.', 'stagebridge' );
		} else {
			try {
				new StagingFolder( $target->root(), $this->live, new NativeFilesystem() );
				CopyPlan::for_live( $this->live, $target->root(), Exclusions::defaults() );
			} catch ( UnsafePath $e ) {
				$problem = __( 'The staging folder must not be the live folder, contain it, or sit in or around wp-admin, wp-includes or the content folder.', 'stagebridge' );
			}
		}
		if ( null !== $problem ) {
			$report->add( 'target', Check::FAIL, $problem );
		} elseif ( ! $subdomain && null !== get_page_by_path( basename( $target->root() ), OBJECT, array( 'page', 'post' ) ) ) {
			$report->add( 'target', Check::WARN, __( 'Live has a page with the same address as the staging folder. Visitors to that address will see the staging site.', 'stagebridge' ) );
		} else {
			/* translators: %s: staging URL. */
			$report->add( 'target', Check::PASS, sprintf( __( 'The staging site will be at %s.', 'stagebridge' ), $target->url() ) );
		}

		if ( $live_https && ! $https ) {
			$report->add( 'https', Check::FAIL, __( 'The live site uses HTTPS, so the staging site must use HTTPS too.', 'stagebridge' ) );
		} elseif ( $https && $subdomain ) {
			$report->add( 'https', Check::WARN, __( 'Make sure the HTTPS certificate covers the staging subdomain.', 'stagebridge' ) );
		} else {
			$report->add( 'https', Check::PASS, __( 'The staging URL uses the same scheme as live.', 'stagebridge' ) );
		}

		if ( ! $subdomain ) {
			$report->add( 'domain', Check::PASS, __( 'A subfolder needs no domain setup.', 'stagebridge' ) );
		} elseif ( $this->host->resolves( $staging_host ) ) {
			$report->add( 'domain', Check::PASS, __( 'The staging subdomain resolves.', 'stagebridge' ) );
		} else {
			$report->add( 'domain', Check::WARN, __( 'The staging subdomain does not resolve yet. Add it in your hosting panel and point it at the staging folder.', 'stagebridge' ) );
		}
	}

	/**
	 * The staging folder, write access and the WordPress filesystem method.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 */
	private function folder( PreflightReport $report, StagingTarget $target ): void {
		$fs     = new NativeFilesystem();
		$root   = $target->root();
		$parent = dirname( $root );
		$stat   = $fs->stat( $root );

		if ( null === $stat ) {
			$report->add( 'directory', Check::PASS, __( 'The staging folder does not exist yet and will be created.', 'stagebridge' ) );
		} elseif ( ! $stat->is_dir() || $stat->is_link() ) {
			$report->add( 'directory', Check::FAIL, __( 'Something other than a folder already exists at the staging path.', 'stagebridge' ) );
		} elseif ( array() !== $fs->list_dir( $root ) ) {
			$report->add( 'directory', Check::FAIL, __( 'The staging folder already exists and is not empty.', 'stagebridge' ) );
		} else {
			$report->add( 'directory', Check::PASS, __( 'The staging folder exists and is empty.', 'stagebridge' ) );
		}

		$parent_stat = $fs->stat( $parent );
		$config      = null === $parent_stat ? null : $fs->stat( $parent . '/wp-config.php' );
		if ( null !== $config && ! $config->is_dir() && null === $fs->stat( $parent . '/wp-settings.php' ) ) {
			// wp-load.php would read a wp-config.php one folder up when its own folder has none. Staging
			// gets its own placeholder wp-config.php before anything is copied (StagingGuard), and configure
			// replaces it with the real one in one step, so that file is never read.
			$report->add( 'parent_config', Check::PASS, __( 'The folder that holds the staging folder has a wp-config.php file of its own. The staging site gets its own wp-config.php before anything is copied, so it never reads that file.', 'stagebridge' ) );
		}
		if ( null === $parent_stat || ! $parent_stat->is_dir() ) {
			$report->add( 'permissions', Check::FAIL, __( 'The folder that should hold the staging folder does not exist.', 'stagebridge' ) );
		} elseif ( ! $this->allowed_by_open_basedir( $root ) ) {
			$report->add( 'permissions', Check::FAIL, __( 'The host does not let PHP reach the staging folder (open_basedir).', 'stagebridge' ) );
		} elseif ( ! $this->host->is_writable( null === $stat ? $parent : $root ) ) {
			$report->add( 'permissions', Check::FAIL, __( 'PHP cannot write to the staging folder.', 'stagebridge' ) );
		} else {
			$report->add( 'permissions', Check::PASS, __( 'PHP can write the staging folder.', 'stagebridge' ) );
		}

		if ( true === $this->host->constant( 'DISALLOW_FILE_MODS' ) ) {
			$report->add( 'wp_filesystem', Check::FAIL, __( 'File changes are switched off on this site (DISALLOW_FILE_MODS).', 'stagebridge' ) );
		} elseif ( null !== $parent_stat && $parent_stat->is_dir() && 'direct' !== $this->host->filesystem_method( null === $stat ? $parent : $root ) ) {
			$report->add( 'wp_filesystem', Check::FAIL, __( 'WordPress needs FTP or SSH credentials to write there. StageBridge only writes where WordPress can write directly.', 'stagebridge' ) );
		} else {
			$report->add( 'wp_filesystem', Check::PASS, __( 'WordPress can write files directly.', 'stagebridge' ) );
		}
	}

	/**
	 * Connection, separation from live, foreign tables, existing tables and privileges.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 * @param string[]        $busy   Folders and table keys of other staging sites and unfinished provisions.
	 */
	private function database( PreflightReport $report, StagingTarget $target, array $busy ): void {
		$live_prefix = $this->live->table_prefix();
		$prefix      = $target->prefix();

		if ( '' === $live_prefix ) {
			// Reported by the live_prefix check. No comparison may run on an empty prefix.
			$this->skip_database( $report );
			return;
		}

		$db = StagingDb::connect( $target->db_host(), $target->db_name(), $target->db_user(), $target->db_password() );
		if ( null === $db && $target->creates_database() ) {
			$this->database_to_create( $report, $target );
			return;
		}
		if ( null === $db ) {
			$report->add( 'database_connection', Check::FAIL, __( 'StageBridge cannot connect to the staging database with these settings.', 'stagebridge' ) );
			$this->skip_database( $report );
			return;
		}

		try {
			$report->add( 'database_connection', Check::PASS, __( 'The staging database can be reached.', 'stagebridge' ) );

			$staging_identity = StagingDb::identity_of( $db );
			$live_identity    = StagingDb::identity_of( $this->wpdb );
			$same_database    = $live_identity === $staging_identity;
			if ( '' === $staging_identity || '' === $live_identity ) {
				$report->add( 'database_separation', Check::FAIL, __( 'StageBridge cannot tell whether the staging database is the live database.', 'stagebridge' ) );
			} elseif ( ! $target->shares_live_database() && $same_database ) {
				$report->add( 'database_separation', Check::FAIL, __( 'The separate database is the live database. Choose another database, or use a table prefix instead.', 'stagebridge' ) );
			} elseif ( $same_database && 0 === strcasecmp( $prefix, $live_prefix ) ) {
				// Some servers read table names without their letter case, so WP_ and wp_ are never told apart here.
				$report->add( 'database_separation', Check::FAIL, __( 'The staging table prefix must differ from the live table prefix.', 'stagebridge' ) );
			} elseif ( $same_database && ( 0 === stripos( $prefix, $live_prefix ) || 0 === stripos( $live_prefix, $prefix ) ) ) {
				$report->add( 'database_separation', Check::FAIL, __( 'The staging table prefix must not start with the live prefix, or the other way round, so live and staging tables can never be confused.', 'stagebridge' ) );
			} else {
				$report->add( 'database_separation', Check::PASS, __( 'Staging tables are kept apart from live tables.', 'stagebridge' ) );
			}

			if ( $target->shares_live_database() || $same_database ) {
				$report->add( 'database_contents', Check::PASS, __( 'Staging shares this database and only uses tables with its own prefix.', 'stagebridge' ) );
			} elseif ( array() !== DatabaseDetector::foreign_tables( $db, $busy, $target->db_host(), $target->db_name() ) ) {
				$report->add( 'database_contents', Check::FAIL, __( 'The staging database already holds tables that do not belong to StageBridge. Choose an empty database.', 'stagebridge' ) );
			} else {
				$report->add( 'database_contents', Check::PASS, __( 'The staging database is empty or holds only StageBridge staging sites.', 'stagebridge' ) );
			}

			$existing = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $prefix ) . '%' ) );
			if ( array() !== $existing ) {
				/* translators: %s: the table found, such as "the table stg_options". */
				$report->add( 'database_tables', Check::FAIL, sprintf( __( 'Tables with the staging prefix already exist in the staging database, for example %s.', 'stagebridge' ), DatabaseChoice::describe( 'table', (string) reset( $existing ) ) ) );
			} else {
				$report->add( 'database_tables', Check::PASS, __( 'No tables use the staging prefix yet.', 'stagebridge' ) );
			}

			if ( Check::PASS !== ( $report->get( 'database_separation' )->status ?? '' ) || Check::PASS !== ( $report->get( 'database_contents' )->status ?? '' ) || Check::PASS !== ( $report->get( 'database_tables' )->status ?? '' ) ) {
				$report->add( 'database_privileges', Check::PENDING, __( 'Privileges are checked once the database problems are fixed.', 'stagebridge' ) );
			} else {
				try {
					$probed = $this->probe( $db, $target );
				} catch ( StagingFailure $e ) {
					$report->add( 'database_privileges', Check::FAIL, $e->getMessage() );
					$probed = null;
				}
				if ( true === $probed ) {
					$report->add( 'database_privileges', Check::PASS, __( 'The staging database user can create, change and drop tables.', 'stagebridge' ) );
				} elseif ( false === $probed ) {
					$report->add( 'database_privileges', Check::FAIL, __( 'The staging database user cannot create, change and drop tables.', 'stagebridge' ) );
				}
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * No staging table name goes over the database limit of 64 characters.
	 *
	 * A staging table is named with the staging prefix and the live name without the live prefix.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 */
	private function table_names( PreflightReport $report, StagingTarget $target ): void {
		$live_prefix = $this->live->table_prefix();
		$longest     = '';
		$length      = 0;
		foreach ( DatabaseCloner::tables_to_copy( $this->wpdb, $live_prefix, $target ) as $table ) {
			$size = strlen( $target->prefix() ) + strlen( $table ) - strlen( $live_prefix );
			if ( $size > $length ) {
				$longest = $target->prefix() . substr( $table, strlen( $live_prefix ) );
				$length  = $size;
			}
		}
		if ( $length > self::MAX_TABLE_NAME ) {
			/* translators: 1: staging table name, 2: its length in characters. */
			$report->add( 'table_names', Check::FAIL, sprintf( __( 'The table name %1$s would be %2$d characters long on staging, over the database limit of 64. Choose a shorter table prefix.', 'stagebridge' ), $longest, $length ) );
			return;
		}
		$report->add( 'table_names', Check::PASS, __( 'Every staging table name fits the database limit of 64 characters.', 'stagebridge' ) );
	}

	/**
	 * Live rows already named with the staging prefix.
	 *
	 * The copy leaves them out, so the renamed live roles and capabilities
	 * are the only ones on staging. A warning, because nothing is lost from
	 * live and the person may want to know an earlier tool left them.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 */
	private function prefix_names( PreflightReport $report, StagingTarget $target ): void {
		if ( '' === $this->live->table_prefix() ) {
			$report->add( 'prefix_names', Check::PENDING, __( 'Checked once the live table prefix is fixed.', 'stagebridge' ) );
			return;
		}
		$named = DatabaseDetector::live_name_found( $this->wpdb, $this->live->table_prefix(), $target->prefix() );
		if ( array() !== $named ) {
			$label = DatabaseChoice::describe( $named['kind'], $named['name'] );
			if ( '' !== $label ) {
				/* translators: 1: table prefix such as sbs4k7q_, 2: what was found, such as "the option row stg_user_roles". */
				$report->add( 'prefix_names', Check::WARN, sprintf( __( 'This site already has %2$s, named with the staging prefix %1$s, probably left by an earlier staging tool. StageBridge leaves those rows out of staging, so staging gets the live roles. Leave the prefix empty to let StageBridge choose a free one.', 'stagebridge' ), $target->prefix(), $label ) );
				return;
			}
			/* translators: %s: table prefix such as sbs4k7q_. */
			$report->add( 'prefix_names', Check::WARN, sprintf( __( 'This site already has settings or user data named with the staging prefix %s, probably left by an earlier staging tool. StageBridge leaves those rows out of staging, so staging gets the live roles. Leave the prefix empty to let StageBridge choose a free one.', 'stagebridge' ), $target->prefix() ) );
			return;
		}
		$report->add( 'prefix_names', Check::PASS, __( 'No live settings or user data use the staging prefix.', 'stagebridge' ) );
	}

	/**
	 * A separate database that provisioning creates first, so it cannot be reached yet.
	 *
	 * The detector found that the live user may create it. The job creates
	 * it before its own preflight, which then runs every database check.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 */
	private function database_to_create( PreflightReport $report, StagingTarget $target ): void {
		$report->add( 'database_connection', Check::PASS, __( 'The staging database does not exist yet. StageBridge creates it when you create the staging site.', 'stagebridge' ) );
		if ( strtolower( $target->db_name() ) === strtolower( $this->live->db_name() ) ) {
			$report->add( 'database_separation', Check::FAIL, __( 'The separate database is the live database. Choose another database, or use a table prefix instead.', 'stagebridge' ) );
		} else {
			$report->add( 'database_separation', Check::PASS, __( 'Staging tables are kept apart from live tables.', 'stagebridge' ) );
		}
		$report->add( 'database_contents', Check::PASS, __( 'A new database is empty.', 'stagebridge' ) );
		$report->add( 'database_tables', Check::PASS, __( 'No tables use the staging prefix yet.', 'stagebridge' ) );
		$report->add( 'database_privileges', Check::PENDING, __( 'Privileges are checked once the staging database has been created.', 'stagebridge' ) );
	}

	/**
	 * Report the database checks that need a connection as not run.
	 *
	 * @param PreflightReport $report Report.
	 */
	private function skip_database( PreflightReport $report ): void {
		foreach ( array( 'database_separation', 'database_contents', 'database_tables', 'database_privileges' ) as $id ) {
			$report->add( $id, Check::PENDING, __( 'Checked once the staging database can be reached.', 'stagebridge' ) );
		}
	}

	/**
	 * Create, write, alter and drop a probe table with the staging prefix.
	 *
	 * Every schema change passes the run time database guard first.
	 *
	 * @param StagingDb     $db     Staging connection.
	 * @param StagingTarget $target Staging site.
	 * @throws StagingFailure When the guard refuses. Nothing is left behind.
	 */
	private function probe( StagingDb $db, StagingTarget $target ): bool {
		$table   = $target->prefix() . 'sbprobe' . bin2hex( random_bytes( 3 ) );
		$guard   = function () use ( $db, $target, $table ): void {
			SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), $table );
		};
		$created = false;
		try {
			$guard();
			$created = false !== $db->query( $db->prepare( 'CREATE TABLE %i (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, value longtext NULL, PRIMARY KEY (id))', $table ) );
			if ( ! $created ) {
				return false;
			}
			if ( false === $db->query( $db->prepare( 'INSERT INTO %i (value) VALUES (%s)', $table, 'probe' ) ) || 'probe' !== $db->get_var( $db->prepare( 'SELECT value FROM %i LIMIT 1', $table ) ) ) {
				return false;
			}
			$guard();
			return false !== $db->query( $db->prepare( 'ALTER TABLE %i ADD KEY value_key (value(10))', $table ) );
		} finally {
			if ( $created ) {
				$guard();
				$db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		}
	}

	/**
	 * Execution time, memory and web server.
	 *
	 * @param PreflightReport $report Report.
	 * @param StagingTarget   $target Staging site.
	 */
	private function limits( PreflightReport $report, StagingTarget $target ): void {
		$notes = array();

		$time = (int) $this->host->ini( 'max_execution_time' );
		if ( $time > 0 && $time < 30 ) {
			/* translators: %d: seconds. */
			$notes[] = sprintf( __( 'Requests may only run for %d seconds, so provisioning takes more steps.', 'stagebridge' ), $time );
		}
		$memory = wp_convert_hr_to_bytes( $this->host->ini( 'memory_limit' ) );
		if ( $memory > 0 && $memory < 134217728 ) {
			$notes[] = __( 'PHP has less than 128 MB of memory, so provisioning takes more steps.', 'stagebridge' );
		}
		if ( StagingRequest::SUBFOLDER === $target->topology() && false !== stripos( $this->host->server_software(), 'nginx' ) ) {
			$notes[] = __( 'nginx ignores .htaccess files: add a location rule that sends the staging folder to its own index.php.', 'stagebridge' );
		}

		if ( array() === $notes ) {
			$report->add( 'host_limits', Check::PASS, __( 'The host limits suit provisioning.', 'stagebridge' ) );
		} else {
			$report->add( 'host_limits', Check::WARN, implode( ' ', $notes ) );
		}
	}

	/**
	 * Whether open_basedir lets PHP reach a path.
	 *
	 * @param string $path Absolute path.
	 */
	private function allowed_by_open_basedir( string $path ): bool {
		$setting = $this->host->ini( 'open_basedir' );
		if ( '' === $setting ) {
			return true;
		}
		foreach ( explode( PATH_SEPARATOR, $setting ) as $allowed ) {
			$allowed = rtrim( $allowed, '/' );
			if ( '' !== $allowed && ( $path === $allowed || 0 === strpos( $path, $allowed . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a staging folder is inside another staging site's folder, or holds one. The exact same
	 * folder is reported by the check before this one.
	 *
	 * @param string   $root Folder of the new staging site.
	 * @param string[] $busy Folders and table keys of other staging sites and unfinished jobs.
	 */
	private static function nested_folder( string $root, array $busy ): bool {
		foreach ( $busy as $other ) {
			if ( StagingFolder::overlaps( $root, $other ) ) {
				return true;
			}
		}
		return false;
	}
}
