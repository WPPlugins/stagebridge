<?php
/**
 * Run WordPress code against the staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Kernel\ItemAtWork;
use StageBridge\Staging\Database\StagingDb;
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
	 * What staging's own object cache must hear of, null before staging was seen to have one.
	 *
	 * @var CacheNotes|null
	 */
	private $notes = null;

	/**
	 * Object cache drop in of staging.
	 *
	 * @var string
	 */
	private $drop_in;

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

	/** The scope this request is in now, null on its own site.
	 *
	 * @var self|null */
	private static $current = null;

	/** Whether the shutdown function is registered.
	 *
	 * @var bool */
	private static $watched = false;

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
		$this->drop_in     = rtrim( $root, '/' ) . '/wp-content/object-cache.php';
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

	/** The scope this request is in now, or null on its own site. */
	public static function current(): ?self {
		return self::$current;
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
	 * @throws \Throwable The callback's own, or the first deferred failure, after all deferred work runs. An \Error
	 *                    from the placeholder of an object comes as StoppedOnObject, which fails its item only.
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
		} catch ( \Error $e ) {
			$stopped = StagingValues::stopped( $e );
			throw $stopped ?? $e;
		} finally {
			$this->depth = max( 0, $this->depth - 1 );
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
	 * Before PHP 8 a method called on the placeholder of an object ends the request, and nothing can catch that.
	 * run() can then not turn it into a StoppedOnObject, so it is done here, while the request shuts down.
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $error PHP's last error.
	 */
	public static function died( ?array $error ): void {
		if ( null === self::$current || null === $error || E_ERROR !== $error['type'] ) {
			return;
		}
		$stopped = StagingValues::stopped_with( $error['message'] );
		if ( null === $stopped ) {
			return;
		}
		while ( null !== self::$current ) {
			// Back on live first: the job is kept there. What reads staging after this enters it anew.
			$scope        = self::$current;
			$scope->depth = 0;
			$scope->after = array();
			$scope->leave();
		}
		ItemAtWork::stopped( $stopped );
	}

	/**
	 * Switch to staging.
	 */
	private function enter(): void {
		if ( ! self::$watched ) {
			self::$watched = true;
			register_shutdown_function(
				static function (): void {
					self::died( error_get_last() );
				}
			);
		}
		$this->inherit_plugin_tables();
		// Other scopes and direct SQL may have changed staging since our last run.
		$this->cache = new IsolatedObjectCache();
		$this->saved = array(
			'wpdb'            => $GLOBALS['wpdb'] ?? null,
			'table_prefix'    => $GLOBALS['table_prefix'] ?? null,
			'wp_object_cache' => $GLOBALS['wp_object_cache'] ?? null,
			'home_filter'     => has_filter( 'option_home', '_config_wp_home' ),
			'siteurl_filter'  => has_filter( 'option_siteurl', '_config_wp_siteurl' ),
			'scope'           => self::$current,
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
		if ( $this->db instanceof StagingDb && is_file( $this->drop_in ) ) {
			$this->notes = $this->notes ?? new CacheNotes( $this->db, array( $this, 'mark_live' ) );
			$this->notes->begin( $this->cache );
			$this->db->listen( array( $this->notes, 'before' ) );
		}
		self::$current = $this;
		StagingValues::begin();
		self::switched( true );
	}

	/**
	 * Leave an entry in live's lasting object cache, by which staging knows that the cache it uses is live's.
	 *
	 * @return string Key of the entry, empty when live has no such cache.
	 */
	public function mark_live(): string {
		if ( ! wp_using_ext_object_cache() || ! isset( $this->saved['wp_object_cache'] ) ) {
			return '';
		}
		$key                        = hash( 'sha256', $this->uploads_dir . '|' . $this->uploads_url );
		$GLOBALS['wp_object_cache'] = $this->saved['wp_object_cache']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Live's own cache for one entry of ours.
		try {
			wp_cache_set( $key, 1, CacheNotes::LIVE_GROUP, CacheNotes::KEEP );
		} finally {
			$GLOBALS['wp_object_cache'] = $this->cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Staging's again.
		}
		return $key;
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
		if ( array() === $this->saved ) {
			return;
		}
		try {
			if ( null !== $this->notes && $this->db instanceof StagingDb ) {
				$this->db->listen( null );
				$this->notes->end();
			}
		} finally {
			$this->give_back();
		}
	}

	/**
	 * Give live its own database, cache and site back.
	 */
	private function give_back(): void {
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
		self::$current = $this->saved['scope'];
		$this->saved   = array();
		StagingValues::end();
		self::switched( false );
	}
}
