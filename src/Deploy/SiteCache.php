<?php
/**
 * Clears live's whole page cache after a pull.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the page cache plugin of this site to forget every page (Daniel, 2026-12-21).
 *
 * A pull writes a menu, a header design, a setting or a plugin without the
 * hooks a cache plugin listens to, and each of those shows on pages the pull
 * did not touch. A page that was removed has no address left to clear. So
 * after a pull into live, or an undo of one, the whole page cache goes once.
 * Every call is the cache plugin's own public function or hook.
 */
final class SiteCache {

	/**
	 * Clear the whole page cache of every cache plugin found on this site.
	 *
	 * @return list<string> Cache plugins that were asked, named as in LiveCache.
	 */
	public static function clear(): array {
		$asked = array();
		foreach ( self::layers() as $name => $clear ) {
			try {
				$clear();
				$asked[] = $name;
			} catch ( \Throwable $e ) {
				// A cache plugin failing must never fail the pull: the content itself is written and verified.
				continue;
			}
		}

		try {
			/**
			 * Fires after a pull into live, or an undo of one, changed this site, for cache layers that hold whole pages.
			 */
			do_action( 'stagebridge_purge_site' );
		} catch ( \Throwable $e ) {
			// The same rule: the pull is finished.
			unset( $e );
		}

		return $asked;
	}

	/**
	 * Whether this site says it has a page cache, whichever plugin it is.
	 */
	public static function present(): bool {
		/**
		 * Filters whether this site has a page cache. Return false when none needs clearing by hand.
		 *
		 * @param bool $present Whether WP_CACHE is on and its drop in is there.
		 */
		return (bool) apply_filters( 'stagebridge_has_page_cache', defined( 'WP_CACHE' ) && WP_CACHE && file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) );
	}

	/**
	 * How each cache plugin active on this site clears everything.
	 *
	 * @return array<string, callable(): void>
	 */
	private static function layers(): array {
		$layers = array();

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Each cache plugin's own hooks.
		$hooks = array(
			'litespeed'        => 'litespeed_purge_all',
			'wp-fastest-cache' => 'wpfc_clear_all_cache',
			'hummingbird'      => 'wphb_clear_page_cache',
			'cache-enabler'    => 'cache_enabler_clear_site_cache',
			'breeze'           => 'breeze_clear_all_cache',
		);
		foreach ( $hooks as $name => $hook ) {
			if ( false !== has_action( $hook ) ) {
				$layers[ $name ] = static function () use ( $hook ): void {
					do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- One of the names above.
				};
			}
		}
		// phpcs:enable

		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			$layers['wp-super-cache'] = static function (): void {
				// On a network only this site's pages, never the other sites'.
				wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
			};
		}
		$functions = array(
			'wp-rocket'      => 'rocket_clean_domain',
			'w3-total-cache' => 'w3tc_flush_all',
			'wp-optimize'    => 'wpo_cache_flush',
			'siteground'     => 'sg_cachepress_purge_everything',
		);
		foreach ( $functions as $name => $function ) {
			if ( function_exists( $function ) ) {
				$layers[ $name ] = static function () use ( $function ): void {
					$function();
				};
			}
		}
		return $layers;
	}
}
