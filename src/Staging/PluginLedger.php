<?php
/**
 * Staging notes which settings and tables each plugin creates.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Answer;
use StageBridge\Recovery\DatabaseFailure;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\PluginOwnership;

defined( 'ABSPATH' ) || exit;

/**
 * On a staging site, records the options and database tables each plugin or
 * theme creates, so a pull can move a plugin with the setup done on staging.
 *
 * It learns from five moments: the options and tables that appear while a
 * plugin is being activated, settings a plugin registers, options a
 * plugin's own code adds or changes, and tables a plugin's own code creates. Whose code
 * it is comes from the call stack: the first file inside a plugin or theme
 * folder. The ledger is one option, written at most once per request.
 */
final class PluginLedger {

	/**
	 * This file, relative to the StageBridge folder.
	 */
	private const LEDGER_FILE = 'src/Staging/PluginLedger.php';

	/**
	 * Recorded this request, per package.
	 *
	 * @var array<string, array{options: array<string, true>, tables: array<string, true>}>
	 */
	private $found = array();

	/**
	 * Option names and tables before the plugin being activated ran its code.
	 *
	 * @var array{options: array<string, true>, tables: array<string, true>}|null
	 */
	private $before;

	/**
	 * Whether the shutdown save is queued.
	 *
	 * @var bool
	 */
	private $queued = false;

	/**
	 * Stack frames source, for tests. Null reads the real call stack.
	 *
	 * @var callable|null
	 */
	private $frames;

	/**
	 * Constructor.
	 *
	 * @param callable|null $frames Returns stack frames, innermost first. Null reads the real call stack.
	 */
	public function __construct( ?callable $frames = null ) {
		$this->frames = $frames;
	}

	/**
	 * Listen. Only on a staging site.
	 */
	public static function register(): void {
		if ( ! defined( 'STAGEBRIDGE_STAGING' ) ) {
			return;
		}
		$ledger = new self();
		add_action( 'activate_plugin', array( $ledger, 'before_activation' ), 0 );
		add_action( 'activated_plugin', array( $ledger, 'after_activation' ), PHP_INT_MAX );
		add_action( 'register_setting', array( $ledger, 'setting' ), 10, 2 );
		add_action( 'added_option', array( $ledger, 'option' ) );
		add_action( 'updated_option', array( $ledger, 'updated' ) );
		add_filter( 'query', array( $ledger, 'query' ) );
	}

	/**
	 * Remember what exists before a plugin's activation code runs.
	 */
	public function before_activation(): void {
		// Null when the database did not answer: with a part missing, everything on the site would look new.
		$this->before = $this->snapshot();
	}

	/**
	 * Everything that appeared during activation belongs to that plugin.
	 *
	 * @param string $plugin Plugin basename, for example "akismet/akismet.php".
	 */
	public function after_activation( $plugin ): void {
		if ( null === $this->before ) {
			return;
		}
		$package = self::package_of_basename( (string) $plugin );
		$after   = $this->snapshot();
		if ( null === $after ) {
			$this->before = null;
			return;
		}
		foreach ( array( 'options', 'tables' ) as $kind ) {
			foreach ( array_keys( array_diff_key( $after[ $kind ], $this->before[ $kind ] ) ) as $name ) {
				$this->add( $package, $kind, (string) $name );
			}
		}
		$this->before = null;
	}

	/**
	 * A setting registered by plugin or theme code.
	 *
	 * @param string $group Option group.
	 * @param string $name  Option name.
	 */
	public function setting( $group, $name ): void {
		$this->add( $this->caller(), 'options', (string) $name );
	}

	/**
	 * An option added by plugin or theme code.
	 *
	 * @param string $name Option name.
	 */
	public function option( $name ): void {
		$name = (string) $name;
		if ( PluginOwnership::LEDGER_OPTION === $name || ContentPolicy::is_plugin_option_excluded( $name ) ) {
			return;
		}
		$this->add( $this->caller(), 'options', $name );
	}

	/**
	 * An existing option changed by plugin or theme code, for example on its admin screen.
	 *
	 * Names that never belong to a plugin and names already recorded this
	 * request are passed over before the call stack is read.
	 *
	 * @param string $name Option name.
	 */
	public function updated( $name ): void {
		$name = (string) $name;
		if ( PluginOwnership::LEDGER_OPTION === $name || ContentPolicy::is_plugin_option_excluded( $name ) || $this->recorded( $name ) ) {
			return;
		}
		$this->add( $this->caller(), 'options', $name );
	}

	/**
	 * A table created by plugin or theme code. The query passes unchanged.
	 *
	 * @param mixed $sql Query, as another filter may have left it.
	 * @return mixed
	 */
	public function query( $sql ) {
		global $wpdb;
		if ( is_string( $sql ) && 1 === preg_match( '/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:`([^`]+)`|([A-Za-z0-9_$]+))/i', $sql, $match ) ) {
			$prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
			$table  = (string) end( $match );
			if ( '' !== $prefix && 0 === strpos( $table, $prefix ) ) {
				$this->add( $this->caller(), 'tables', substr( $table, strlen( $prefix ) ) );
			}
		}
		return $sql;
	}

	/**
	 * Store what this request found, merged with what was stored. Public for the shutdown hook only.
	 */
	public function save(): void {
		try {
			$stored = Answer::option( PluginOwnership::LEDGER_OPTION );
		} catch ( DatabaseFailure $e ) {
			// Better to miss what this request found than to forget everything recorded before.
			return;
		}
		$stored = is_array( $stored ) ? $stored : array();
		$owners = array();
		foreach ( $stored as $package => $owned ) {
			foreach ( array_keys( is_array( $owned ) ? (array) ( $owned['options'] ?? array() ) : array() ) as $name ) {
				if ( ! isset( $owners[ (string) $name ] ) ) {
					$owners[ (string) $name ] = (string) $package;
				}
			}
		}
		foreach ( $this->found as $package => $owned ) {
			foreach ( $owned as $kind => $names ) {
				foreach ( array_keys( $names ) as $name ) {
					if ( 'options' === $kind && isset( $owners[ $name ] ) && $owners[ $name ] !== $package ) {
						// Recorded for another package before: the first owner keeps it.
						continue;
					}
					$stored[ $package ][ $kind ][ $name ] = true;
				}
			}
		}
		update_option( PluginOwnership::LEDGER_OPTION, $stored, false );
		$this->found  = array();
		$this->queued = false;
	}

	/**
	 * What this request found so far. For tests.
	 *
	 * @return array<string, array{options: array<string, true>, tables: array<string, true>}>
	 */
	public function found(): array {
		return $this->found;
	}

	/**
	 * Package of a plugin basename: "akismet/akismet.php" is "plugins/akismet".
	 *
	 * @param string $plugin Plugin basename.
	 */
	public static function package_of_basename( string $plugin ): string {
		$plugin = ltrim( str_replace( '\\', '/', $plugin ), '/' );
		$first  = explode( '/', $plugin )[0];
		return '' === $first ? '' : 'plugins/' . $first;
	}

	/**
	 * Package whose code is running: the first plugin or theme frame behind the ledger's own.
	 */
	public function caller(): string {
		$frames = null === $this->frames ? debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) : (array) call_user_func( $this->frames ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Finds which plugin's code is running.
		return self::caller_in( $frames, (string) WP_PLUGIN_DIR, (string) get_theme_root(), dirname( __DIR__, 2 ) );
	}

	/**
	 * Package of the plugin or theme whose code is running, from stack
	 * frames, innermost first.
	 *
	 * Frames outside the plugins and themes folders, such as WordPress's
	 * hook plumbing and option functions, are passed over, and so are the
	 * ledger's own frames. Any other StageBridge or StageBridge Pro frame
	 * means StageBridge itself is writing, for example applying a pull on
	 * staging, so nothing is credited to a plugin further out: the answer is
	 * empty. It is empty too when only WordPress is running.
	 *
	 * @param array<int, array<string, mixed>> $frames  Stack frames, innermost first.
	 * @param string                           $plugins Plugins folder.
	 * @param string                           $themes  Themes folder.
	 * @param string                           $own     StageBridge's own folder, when it may be outside the plugins folder or named otherwise.
	 */
	public static function caller_in( array $frames, string $plugins, string $themes, string $own = '' ): string {
		$roots = array(
			'plugins/' => self::normalize( $plugins ) . '/',
			'themes/'  => self::normalize( $themes ) . '/',
		);
		$own   = '' === $own ? '' : self::normalize( $own ) . '/';
		$self  = self::normalize( __FILE__ );
		foreach ( $frames as $frame ) {
			$file = isset( $frame['file'] ) ? self::normalize( (string) $frame['file'] ) : '';
			if ( '' === $file ) {
				continue;
			}
			if ( '' !== $own && 0 === strpos( $file, $own ) ) {
				if ( $file === $self || self::LEDGER_FILE === substr( $file, strlen( $own ) ) ) {
					continue;
				}
				return '';
			}
			foreach ( $roots as $location => $root ) {
				if ( 0 !== strpos( $file, $root ) ) {
					continue;
				}
				$parts = explode( '/', substr( $file, strlen( $root ) ), 2 );
				if ( 'plugins/' === $location && 1 === preg_match( '/^stagebridge(-pro)?$/', $parts[0] ) ) {
					if ( $file === $self || self::LEDGER_FILE === ( $parts[1] ?? '' ) ) {
						continue 2;
					}
					return '';
				}
				return $location . $parts[0];
			}
		}
		return '';
	}

	/**
	 * Path with forward slashes and no trailing slash.
	 *
	 * @param string $path Path.
	 */
	private static function normalize( string $path ): string {
		return rtrim( (string) preg_replace( '#/+#', '/', str_replace( '\\', '/', $path ) ), '/' );
	}

	/**
	 * Whether a name may be recorded for a package: never WordPress's own
	 * options, a theme's settings for a plugin, or StageBridge's tables,
	 * such as its temporary copy tables.
	 *
	 * @param string $package Package.
	 * @param string $kind    options or tables.
	 * @param string $name    Name.
	 */
	private static function recordable( string $package, string $kind, string $name ): bool {
		if ( 'tables' === $kind ) {
			return 0 !== strpos( strtolower( $name ), 'stagebridge' );
		}
		if ( ContentPolicy::is_plugin_option_excluded( $name ) ) {
			return false;
		}
		return 0 !== strpos( strtolower( $name ), 'theme_mods_' ) || 'themes/' . substr( $name, 11 ) === $package;
	}

	/**
	 * Whether an option was recorded for any package this request.
	 *
	 * @param string $name Option name.
	 */
	private function recorded( string $name ): bool {
		foreach ( $this->found as $owned ) {
			if ( isset( $owned['options'][ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Record one name for a package.
	 *
	 * @param string $package Package, or empty when no plugin or theme is running.
	 * @param string $kind    options or tables.
	 * @param string $name    Name.
	 */
	private function add( string $package, string $kind, string $name ): void {
		if ( '' === $package || '' === $name || ! self::recordable( $package, $kind, $name ) || ( 'options' === $kind && $this->recorded( $name ) ) ) {
			// The first owner found keeps a setting.
			return;
		}
		$this->found[ $package ][ $kind ][ $name ] = true;
		if ( ! isset( $this->found[ $package ]['options'] ) ) {
			$this->found[ $package ]['options'] = array();
		}
		if ( ! isset( $this->found[ $package ]['tables'] ) ) {
			$this->found[ $package ]['tables'] = array();
		}
		if ( ! $this->queued ) {
			$this->queued = true;
			add_action( 'shutdown', array( $this, 'save' ) );
		}
	}

	/**
	 * Option names and tables of this site now, or null when the database did not answer.
	 *
	 * @return array{options: array<string, true>, tables: array<string, true>}|null
	 */
	private function snapshot(): ?array {
		global $wpdb;
		$options = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i', $wpdb->options ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Names only, once per activation.
		if ( Answer::missing( $wpdb ) ) {
			return null;
		}
		$tables = array();
		$names  = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table list, once per activation.
		if ( Answer::missing( $wpdb ) ) {
			return null;
		}
		foreach ( $names as $table ) {
			$tables[ substr( (string) $table, strlen( $wpdb->prefix ) ) ] = true;
		}
		return array(
			'options' => array_fill_keys( array_map( 'strval', $options ), true ),
			'tables'  => $tables,
		);
	}
}
