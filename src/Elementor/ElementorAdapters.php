<?php
/**
 * The Elementor adapters of one site.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

use StageBridge\Elementor\Adapters\DocumentAdapter;
use StageBridge\Elementor\Adapters\KitAdapter;
use StageBridge\Elementor\Adapters\TemplateAdapter;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the basic Elementor adapter of StageBridge Community: library
 * templates, the active kit and the Elementor design of posts.
 *
 * Library posts are claimed from the post references, so a template or kit
 * referenced from a design or from content travels as a UUID.
 *
 * Registration order is dependency order: templates and the kit come after
 * attachments and menus, designs after the posts they belong to.
 *
 * When Elementor has never been installed on either site, the adapters find
 * nothing and cost one query each during discovery.
 */
final class ElementorAdapters {

	/**
	 * Register the adapters.
	 *
	 * @param AdapterRegistry $registry    Registry, after the core post and menu adapters.
	 * @param LocalSite       $site        The site.
	 * @param bool            $running_site Whether this site is the one WordPress is running, not a staging scope.
	 */
	public function register( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$documents = new Documents( new ElementorTree( $site->references(), $site->blocks() ) );
		$css       = new CssCache( $running_site );

		$site->references()->claim(
			static function ( \WP_Post $post ) use ( $site ): ?string {
				if ( KitAdapter::is_kit( $post, $site ) ) {
					return KitAdapter::TYPE;
				}
				return TemplateAdapter::is_template( $post, $site ) ? TemplateAdapter::TYPE : null;
			}
		);

		$registry->register( new TemplateAdapter( $site, $documents, $css ) );
		$registry->register( new KitAdapter( $site, $documents, $css ) );
		$registry->register( new DocumentAdapter( $site, $documents, $css ) );
	}
}
