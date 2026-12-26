<?php
/**
 * Run WordPress code against the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\WordPress\StagingValues;

defined( 'ABSPATH' ) || exit;

/**
 * Switches the running WordPress to a same host staging site for the length
 * of a callback, then restores live exactly.
 *
 * Inside the scope the global $wpdb is the staging connection with the
 * staging prefix, the object cache is a private in memory cache (live's
 * cache, persistent or not, is neither read, written nor flushed), upload
 * folders and URLs point into the staging site, and WP_HOME or WP_SITEURL
 * constants of live no longer override the staging URLs. No plugin's class
 * is built from what staging stored (WordPress\StagingValues).
 *
 * Constants such as ABSPATH and WP_CONTENT_DIR still name live, so only
 * code that reads the database and the upload folders, like the resource
 * adapters, may run here. Scopes nest; only the outermost switches.
 */
final class StagingScope {

	/**
	 * Staging connection.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Staging uploads folder.
	 *
	 * @var string
	 */
	private $uploads_dir;

	/**
	 * Staging uploads URL.
	 *
	 * @var string
	 */
	private $uploads_url;

	/**
	 * Private object cache, refreshed for each outermost run.
	 *
	 * @var IsolatedObjectCache
	 */
	private $cache;

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private $depth = 0;

	/** Inherited dynamic aliases.
	 *
	 * @var list<string> */
	private $aliases = array();

	/**
	 * Live state saved by the outermost run.
	 *
	 * @var array<string, mixed>
	 */
	private $saved = array();

	/** Work requiring the restored coordinator runtime.
	 *
	 * @var list<callable():void> */
	private $after = array();

	/** Number of outermost runs entered so far.
	 *
	 * @var int */
	private $session = 0;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $db   Staging connection with the staging prefix set.
	 * @param string $root Staging folder.
	 * @param string $url  Staging URL.
	 */
	public function __construct( \wpdb $db, string $root, string $url ) {
		$this->db          = $db;
		$this->uploads_dir = rtrim( $root, '/' ) . '/wp-content/uploads';
		$this->uploads_url = rtrim( $url, '/' ) . '/wp-content/uploads';
		$this->cache       = new IsolatedObjectCache();
	}

	/**
	 * The outermost run now open (or last closed), counted from 1. Work queued for
	 * one run's deferred callbacks can tell a later run apart, also when a failed
	 * run dropped them.
	 */
	public function session(): int {
		return $this->session;
	}

	/**
	 * Staging connection.
	 */
	public function db(): \wpdb {
		return $this->db;
	}

	/**
	 * Run a callback against the staging site.
	 *
	 * @template T
	 * @param callable(): T $callback Callback.
	 * @return T
	 * @throws \Throwable The first deferred failure, after all deferred work runs.
	 */
	public function run( callable $callback ) {
		if ( 0 === $this->depth ) {
			++$this->session;
			$this->enter();
		}
		++$this->depth;
		$completed = false;
		try {
			$result    = $callback();
			$completed = true;
			return $result;
		} finally {
			--$this->depth;
			if ( 0 === $this->depth ) {
				$this->leave();
				$after       = $this->after;
				$this->after = array();
				if ( $completed ) {
					$error = null;
					foreach ( $after as $work ) {
						try {
							$work();
						} catch ( \Throwable $failure ) {
							$error = $error ?? $failure;
						}
					}
					if ( null !== $error ) {
						throw $error;
					}
				}
			}
		}
	}

	/** Run after the outer scope restores the coordinator.
	 *
	 * @param callable():void $callback Deferred work.
	 */
	public function after( callable $callback ): void {
		if ( 0 === $this->depth ) {
			$callback();
		} else {
			$this->after[] = $callback;
		}
	}

	/**
	 * Point upload folders and URLs into the staging site. Public for the filter only.
	 *
	 * @param array<string, mixed> $uploads Upload folder data.
	 * @return array<string, mixed>
	 */
	public function upload_dir( $uploads ): array {
		$uploads            = (array) $uploads;
		$subdir             = isset( $uploads['subdir'] ) ? (string) $uploads['subdir'] : '';
		$uploads['basedir'] = $this->uploads_dir;
		$uploads['baseurl'] = $this->uploads_url;
		$uploads['path']    = $this->uploads_dir . $subdir;
		$uploads['url']     = $this->uploads_url . $subdir;
		return $uploads;
	}

	/**
	 * Switch to staging.
	 */
	private function enter(): void {
		$this->inherit_plugin_tables();
		// Other scopes and direct SQL may have changed staging since our last run.
		$this->cache = new IsolatedObjectCache();
		$this->saved = array(
			'wpdb'            => $GLOBALS['wpdb'] ?? null,
			'table_prefix'    => $GLOBALS['table_prefix'] ?? null,
			'wp_object_cache' => $GLOBALS['wp_object_cache'] ?? null,
			'home_filter'     => has_filter( 'option_home', '_config_wp_home' ),
			'siteurl_filter'  => has_filter( 'option_siteurl', '_config_wp_siteurl' ),
		);

		foreach ( array( 'blog_id', 'current_blog', 'current_site', 'switched', '_wp_switched_stack' ) as $name ) {
			$this->saved['site_globals'][ $name ] = array( array_key_exists( $name, $GLOBALS ), $GLOBALS[ $name ] ?? null );
		}
		// Saved verbatim: recomputing from the base prefix would lose a site prefix such as destination_4_.
		$this->saved['db_state'] = array();
		foreach ( array_merge( array( 'prefix', 'base_prefix', 'blogid', 'siteid' ), $this->db->tables( 'all', false ) ) as $property ) {
			$this->saved['db_state'][ $property ] = $this->db->$property;
		}

		$GLOBALS['wpdb']            = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in leave().
		$GLOBALS['table_prefix']    = $this->db->prefix; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in leave().
		$GLOBALS['wp_object_cache'] = $this->cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in leave().

		if ( false !== $this->saved['home_filter'] ) {
			remove_filter( 'option_home', '_config_wp_home', (int) $this->saved['home_filter'] );
		}
		if ( false !== $this->saved['siteurl_filter'] ) {
			remove_filter( 'option_siteurl', '_config_wp_siteurl', (int) $this->saved['siteurl_filter'] );
		}
		add_filter( 'upload_dir', array( $this, 'upload_dir' ), PHP_INT_MAX );
		StagingValues::begin();
		self::switched( true );
	}

	/**
	 * Tell modules that the running WordPress now reads and writes the other site.
	 *
	 * @param bool $staging Whether staging was entered, or live is back.
	 */
	private static function switched( bool $staging ): void {
		/**
		 * The site this request reads and writes changed.
		 *
		 * A plugin that keeps what it read of one site in its own memory, outside the object cache, would use
		 * it for the other: its module drops it here. Runs many times in a request, so it must be cheap, must
		 * read nothing and must not fail.
		 *
		 * @param bool $staging Whether staging was entered. False when live is back.
		 */
		do_action( 'stagebridge_site_switched', $staging );
	}

	/**
	 * Preserve plugin-registered wpdb table aliases for hooks running in this scope.
	 *
	 * Core table properties are already set by the destination connection. Only
	 * additional public table aliases are inherited; connection settings and other
	 * plugin state must remain local. Match the site prefix before the base prefix
	 * so multisite aliases retain their site/global distinction.
	 */
	private function inherit_plugin_tables(): void {
		$source = $GLOBALS['wpdb'] ?? null;
		if ( ! $source instanceof \wpdb || $source === $this->db ) {
			return;
		}
		$core = get_class_vars( get_class( $source ) );
		foreach ( $this->aliases as $property ) {
			unset( $this->db->$property );
		}
		$this->aliases = array();
		foreach ( get_object_vars( $source ) as $property => $table ) {
			if ( array_key_exists( $property, $core ) || ! is_string( $table ) || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $table ) ) {
				continue;
			}
			foreach ( array( 'prefix', 'base_prefix' ) as $prefix ) {
				$from = (string) $source->$prefix;
				if ( '' !== $from && 0 === strpos( $table, $from ) && strlen( $table ) > strlen( $from ) ) {
					$this->aliases[]     = $property;
					$this->db->$property = $this->db->$prefix . substr( $table, strlen( $from ) );
					break;
				}
			}
		}
	}

	/**
	 * Restore live.
	 */
	private function leave(): void {
		remove_filter( 'upload_dir', array( $this, 'upload_dir' ), PHP_INT_MAX );
		if ( false !== $this->saved['home_filter'] ) {
			add_filter( 'option_home', '_config_wp_home', (int) $this->saved['home_filter'] );
		}
		if ( false !== $this->saved['siteurl_filter'] ) {
			add_filter( 'option_siteurl', '_config_wp_siteurl', (int) $this->saved['siteurl_filter'] );
		}

		$GLOBALS['wpdb']            = $this->saved['wpdb']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring live.
		$GLOBALS['table_prefix']    = $this->saved['table_prefix']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring live.
		$GLOBALS['wp_object_cache'] = $this->saved['wp_object_cache']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring live.
		foreach ( $this->saved['db_state'] as $property => $value ) {
			$this->db->$property = $value;
		}
		foreach ( $this->saved['site_globals'] as $name => $state ) {
			if ( $state[0] ) {
				$GLOBALS[ $name ] = $state[1]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring WordPress site globals.
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
		$this->saved = array();
		StagingValues::end();
		self::switched( false );
	}
}
