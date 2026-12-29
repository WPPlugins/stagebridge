<?php
/**
 * The WordPress resource adapters of one site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Elementor\ElementorAdapters;
use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\Adapters\AttachmentAdapter;
use StageBridge\WordPress\Adapters\MenuAdapter;
use StageBridge\WordPress\Adapters\MenuItemAdapter;
use StageBridge\WordPress\Adapters\OptionAdapter;
use StageBridge\WordPress\Adapters\PluginSettingAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\PostAdapter;
use StageBridge\WordPress\Adapters\TermAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the core WordPress adapters for the site that is running.
 *
 * Registration order is dependency order: files, terms, attachment
 * records, posts, menus, menu items, the Elementor adapters (templates, kit,
 * designs), then options. The kernel writes in this order and deletes in
 * reverse, so a media file exists before its attachment record and is
 * removed after it.
 */
final class ResourceAdapters {

	/**
	 * Adapters for this site, using the identity map of one pair.
	 *
	 * Plugin settings, which plugins are on and the active theme come last,
	 * so a plugin's files and settings are in place before it is switched on,
	 * and it is switched off before its files are removed.
	 *
	 * @param IdentityMap             $identities   Identity map of this site for the pair.
	 * @param FileAdapter|null        $files        File adapter of this site for the pair, if files are synced.
	 * @param bool                    $running_site Whether this site is the one WordPress is running, not a staging scope.
	 * @param PluginOwnership|null    $ownership    Which settings belong to which plugin, for a pair.
	 * @param string                  $content_dir  This site's wp-content folder, for a pair.
	 * @param array<string,string>    $partner_urls The other site's "home" and "siteurl", for a pair.
	 * @param array<string,string>    $own_urls     This site's own "home" and "siteurl", for a site that is not running.
	 * @param (callable(): bool)|null $partner_has_events_manager Says whether Events Manager is active on the other site (EventPosts), asked only when post types are read.
	 * @param string[]                $recorded_types Resource types the pair matched when staging was made (References::record_types()).
	 */
	public function for_site( IdentityMap $identities, ?FileAdapter $files = null, bool $running_site = true, ?PluginOwnership $ownership = null, string $content_dir = '', array $partner_urls = array(), array $own_urls = array(), ?callable $partner_has_events_manager = null, array $recorded_types = array() ): AdapterRegistry {
		$site     = new LocalSite( $identities, $partner_urls, $own_urls, $partner_has_events_manager );
		$registry = new AdapterRegistry();
		$site->references()->record_types( $recorded_types );

		if ( null !== $files ) {
			$registry->register( $files );
		}

		$registry->register( new TermAdapter( $site ) );
		$registry->register( new AttachmentAdapter( $site ) );
		$registry->register( new PostAdapter( $site ) );
		$registry->register( new MenuAdapter( $site ) );
		$registry->register( new MenuItemAdapter( $site ) );
		( new ElementorAdapters() )->register( $registry, $site, $running_site );
		/**
		 * Register Community and extension adapter modules in this site's scope.
		 *
		 * @param AdapterRegistry $registry Registry in dependency order.
		 * @param LocalSite $site Site-local services.
		 * @param bool $running_site True only in the actual running site.
		 */
		do_action( 'stagebridge_register_resource_adapters', $registry, $site, $running_site );
		$registry->register( new OptionAdapter( $site ) );

		if ( null !== $ownership && '' !== $content_dir ) {
			// The running site may keep plugins and themes outside wp-content.
			$plugins_dir = $running_site ? wp_normalize_path( WP_PLUGIN_DIR ) : $content_dir . '/plugins';
			$themes_dir  = $running_site ? wp_normalize_path( get_theme_root() ) : $content_dir . '/themes';
			$registry->register( new PluginSettingAdapter( $site, $ownership, $plugins_dir, $themes_dir ) );
			$registry->register( new PluginStateAdapter( $site, $plugins_dir, $running_site ) );
			$registry->register( new ThemeStateAdapter( $site, $themes_dir, $running_site ) );
		}

		return $registry;
	}
}
