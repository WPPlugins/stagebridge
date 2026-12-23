<?php
/**
 * Destination cache invalidation at Commit.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/** Clears derived styles and then public page caches, without warming files. */
final class AfterChanges {

	public const PENDING = 'stagebridge_elementor_css_pending';

	/** Clear every generated file and cache: the default, and the only safe choice when unsure. */
	public const EVERYTHING = 'everything';

	/** Leave other generated styles alone: the adapters already cleared the posts the job changed. */
	public const POSTS = 'posts';

	/** Committed items read per query while deciding the scope. */
	private const PAGE = 200;

	/**
	 * Resource types whose change can show inside other pages' CSS or rendering:
	 * media, the kit, library templates (theme builder items and global widgets
	 * among them) and the active theme. Any other Elementor type counts as well.
	 */
	private const SITE_WIDE = array( 'attachment', 'theme_state', Adapters\KitAdapter::TYPE, Adapters\TemplateAdapter::TYPE );

	/** Types decided by their key: options, plugin settings and activations, files. */
	private const BY_KEY = array( 'option', 'plugin_setting', 'plugin_state', 'file' );

	/**
	 * What a finished push, pull or undo still has to clear on its destination.
	 *
	 * The Elementor adapters clear the CSS files and meta of the Elementor pages a
	 * job changed when the kernel regenerates them. Only a job that changed nothing
	 * else that other pages' CSS can depend on keeps that narrow scope. Everything
	 * is cleared when the job changed the kit, a template, media, an Elementor
	 * option, the Elementor plugin or a theme, when regeneration failed for an
	 * Elementor type, or when the job did not pass through regeneration.
	 *
	 * Reads committed job items of the site that runs the job, so call it outside
	 * a staging scope.
	 *
	 * @param Job $job Job after regeneration.
	 */
	public static function scope( Job $job ): string {
		$elementor = array( Adapters\DocumentAdapter::TYPE, Adapters\TemplateAdapter::TYPE, Adapters\KitAdapter::TYPE );
		$failed    = (array) ( $job->metrics['regeneration_failed_admin'] ?? array() );
		if ( ! isset( $job->metrics['regenerated'] ) || array() !== array_intersect( $elementor, array_keys( $failed ) ) ) {
			return self::EVERYTHING;
		}
		try {
			return self::site_wide_change( $job->id ) ? self::EVERYTHING : self::POSTS;
		} catch ( \Throwable $e ) {
			return self::EVERYTHING;
		}
	}

	/**
	 * Whether a committed item of the job can change other pages' styles.
	 *
	 * @param int $job_id Job.
	 * @throws \RuntimeException When the items cannot be read.
	 */
	private static function site_wide_change( int $job_id ): bool {
		global $wpdb;
		$table = \StageBridge\Database\Installer::for_wpdb( $wpdb )->schema()->table( 'job_items' );
		$after = 0;
		do {
			// Only changes that were applied count, as in Regeneration; Elementor pages keep the narrow scope.
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live job state, read once at Commit.
				$wpdb->prepare(
					'SELECT id, resource_type, plan_data, result FROM %i WHERE job_id = %d AND status = %s AND id > %d AND resource_type <> %s AND item_action NOT IN (%s, %s, %s) ORDER BY id LIMIT %d',
					$table,
					$job_id,
					\StageBridge\Kernel\Jobs\ItemStatus::COMMITTED,
					$after,
					Adapters\DocumentAdapter::TYPE,
					\StageBridge\Kernel\Compare\Action::ADOPT,
					\StageBridge\Kernel\Compare\Action::TOMBSTONE,
					\StageBridge\Kernel\Compare\Action::SKIP,
					self::PAGE
				),
				ARRAY_A
			);
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw new \RuntimeException( 'The job items could not be read.' );
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$type  = (string) $row['resource_type'];
				$plan  = json_decode( (string) $row['plan_data'], true );
				if ( is_array( $plan ) && 'already_restored' === ( $plan['reason'] ?? '' ) ) {
					continue;
				}
				if ( in_array( $type, self::SITE_WIDE, true ) || 0 === strpos( $type, 'elementor_' ) ) {
					return true;
				}
				if ( ! in_array( $type, self::BY_KEY, true ) ) {
					continue;
				}
				$result = json_decode( (string) $row['result'], true );
				$keys   = array( $result['local_key'] ?? null, $plan['destination_key'] ?? null, $plan['source_key'] ?? null );
				foreach ( $keys as $key ) {
					if ( is_string( $key ) && self::key_is_site_wide( $type, $key ) ) {
						return true;
					}
				}
			}
			$full = self::PAGE === count( $rows );
		} while ( $full );
		return false;
	}

	/**
	 * Whether this option, plugin or file can change other pages' styles.
	 *
	 * @param string $type Resource type.
	 * @param string $key  Option name, plugin file or portable path.
	 */
	private static function key_is_site_wide( string $type, string $key ): bool {
		if ( 'file' === $type ) {
			// Media and everything else in uploads, the Elementor plugins themselves, and theme files.
			return 0 === strpos( $key, 'uploads/' ) || 0 === strpos( $key, 'themes/' ) || 1 === preg_match( '#^plugins/elementor(?:-pro)?(?:/|$)#', $key );
		}
		if ( 'plugin_state' === $type ) {
			return 1 === preg_match( '#^(?:plugins/)?elementor(?:-pro)?(?:/|$)#', $key );
		}
		// Options and plugin settings: Elementor's own settings, breakpoints, experiments and kit.
		return 0 === strpos( $key, 'elementor' ) || 0 === strpos( $key, '_elementor' );
	}

	/**
	 * Clear one scope with one cache helper.
	 *
	 * @param CssCache $css   Cache helper.
	 * @param string   $scope EVERYTHING or POSTS.
	 */
	private static function clear( CssCache $css, string $scope ): void {
		if ( self::POSTS !== $scope ) {
			$css->everything( true );
		}
	}

	/** Whether Elementor is active on this destination. */
	public static function active(): bool {
		return in_array( 'elementor/elementor.php', (array) get_option( 'active_plugins', array() ), true );
	}

	/**
	 * Clear scoped staging data and schedule its runtime APIs.
	 *
	 * @param Job         $job   Job.
	 * @param string|null $scope What to clear, from scope() outside the staging scope; null clears everything.
	 */
	public static function stage( Job $job, ?string $scope = null ): void {
		if ( ! self::active() || isset( $job->metrics['elementor_css_finished'] ) ) {
			return;
		}
		$scope = self::POSTS === $scope ? self::POSTS : self::EVERYTHING;
		try {
			self::clear( new CssCache( false ), $scope );
			// 1 is the flag earlier versions wrote; it still means everything.
			update_option( self::PENDING, self::EVERYTHING === $scope ? 1 : $scope, true );
			if ( ! get_option( self::PENDING ) ) {
				self::failure( $job );
			} elseif ( array_intersect(
				array(
					'wp-rocket/wp-rocket.php',
					'w3-total-cache/w3-total-cache.php',
					'wp-super-cache/wp-cache.php',
					'sg-cachepress/sg-cachepress.php',
					'autoptimize/autoptimize.php',
					'litespeed-cache/litespeed-cache.php',
				),
				(array) get_option( 'active_plugins', array() )
			) ) {
				$job->metrics['elementor_css_note'] = __( "Staging's page cache is cleared the next time an administrator opens staging.", 'stagebridge' );
			}
		} catch ( \Throwable $e ) {
			self::failure( $job );
		}
		$job->metrics['elementor_css_finished'] = true;
	}

	/** Consume pending work in staging's authenticated administrator runtime. */
	public static function pending(): void {
		// The alloptions array is already loaded; absence needs no database lookup.
		$options = wp_load_alloptions();
		if ( empty( $options[ self::PENDING ] ) ) {
			return;
		}
		if ( wp_doing_cron() || ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$scope = (string) $options[ self::PENDING ];
		if ( ! delete_option( self::PENDING ) ) {
			return;
		}
		$job = new Job( \StageBridge\Kernel\Uuid::v4(), 0, '', time() );
		// A flag from an earlier version, or any other value, clears everything.
		self::run( $job, true, self::POSTS === $scope ? self::POSTS : self::EVERYTHING );
	}

	/**
	 * Finish a job which applied changes on this site.
	 *
	 * @param Job    $job Finished job in its destination runtime.
	 * @param bool   $pending Whether staging already scheduled runtime cleanup.
	 * @param string $scope EVERYTHING or POSTS, see scope().
	 * @param bool   $pages Whether page caches are cleared here too. False when Deploy\LiveCache clears them after the job.
	 */
	public static function run( Job $job, bool $pending = false, string $scope = self::EVERYTHING, bool $pages = true ): void {
		if ( ( ! $pending && ! self::active() ) || isset( $job->metrics['elementor_css_finished'] ) ) {
			return;
		}
		$job->metrics['elementor_css_finished'] = true;
		$failed                                 = false;
		try {
			self::clear( new CssCache( true ), $scope );
		} catch ( \Throwable $e ) {
			$failed = true;
		}
		$purges = $pages ? array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'sg_cachepress_purge_cache' ) : array();
		foreach ( $purges as $purge ) {
			if ( function_exists( $purge ) ) {
				try {
					call_user_func( $purge );
				} catch ( \Throwable $e ) {
					$failed = true;
				}
			}
		}
		try {
			if ( class_exists( 'autoptimizeCache', false ) && is_callable( array( 'autoptimizeCache', 'clearall' ) ) ) {
				\autoptimizeCache::clearall();
			}
		} catch ( \Throwable $e ) {
			$failed = true;
		}
		foreach ( $pages ? array( 'litespeed_purge_all', 'stagebridge_after_css_regenerated' ) : array( 'stagebridge_after_css_regenerated' ) as $hook ) {
			if ( has_action( $hook ) ) {
				try {
					do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Documented third-party public hooks and our extension hook.
				} catch ( \Throwable $e ) {
					$failed = true;
				}
			}
		}
		if ( $failed ) {
			self::failure( $job );
		}
	}

	/** Translated instruction for a finished job whose cache clearing failed. */
	public static function note(): string {
		return __( "Could not clear Elementor's generated styles. Use Elementor > Tools > Regenerate CSS & Data.", 'stagebridge' );
	}

	/**
	 * Record one sanitized diagnostic and one note per job.
	 *
	 * @param Job $job Job.
	 */
	public static function failure( Job $job ): void {
		if ( isset( $job->metrics['elementor_css_note'] ) ) {
			return;
		}
		$job->metrics['elementor_css_note'] = self::note();
		\StageBridge\DebugLog::write( 'StageBridge: Elementor style or page cache clearing failed.' );
	}
}
