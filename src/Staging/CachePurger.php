<?php
/**
 * Purges a server page cache for the staging path only.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Asks a page cache plugin on live to forget the staging address.
 *
 * Runs after a staging site is created and after it is removed, so a copy
 * cached at that address before (for example the live site's 404 page, or
 * an old staging page) is not served. Only a purge of one URL is ever asked
 * for, and only when the cache plugin offers one: this never purges live's
 * cache wholesale. A pull does, see StageBridge\Deploy\SiteCache.
 */
final class CachePurger {

	/**
	 * Purge the staging home URL, with and without a trailing slash.
	 *
	 * @param string $url Staging URL.
	 * @return bool Whether a cache plugin was asked to purge it.
	 */
	public function purge( string $url ): bool {
		$url = untrailingslashit( $url );
		if ( '' === $url ) {
			return false;
		}

		$purged = false;
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
		if ( false !== has_action( 'litespeed_purge_url' ) ) {
			do_action( 'litespeed_purge_url', $url . '/' );
			do_action( 'litespeed_purge_url', $url );
			$purged = true;
		}
		// phpcs:enable

		/**
		 * Fires after StageBridge created or removed a staging site, for cache layers that can purge one URL.
		 *
		 * Purge only this URL and the paths below it, never the whole cache.
		 *
		 * @param string $url Staging URL without a trailing slash.
		 */
		do_action( 'stagebridge_purge_staging_url', $url );

		return $purged;
	}
}
