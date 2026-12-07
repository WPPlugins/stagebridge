<?php
/**
 * Astra adapter registration through Community contracts.
 *
 * @package StageBridge
 */

namespace StageBridge\Astra;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/** Always register cheap shells; hooks load only for the active parent theme. */
final class Module implements AdapterModule, CarriesContent {
	/** No post types of their own: Astra layout fields belong to portable posts.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array();
	}
	/** No taxonomies.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return false;
	}
	/** The layout fields LayoutAdapter carries, where Astra is the active theme.
	 *
	 * @param string $key Meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return Manifest::owns( $key ) && Manifest::active();
	}
	/** Nothing outside post metadata.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array();
	}
	/** Module ID. */
	public function get_id(): string {
		return 'astra';
	}
	/** Community contract. */
	public function get_contract_version(): string {
		return '1.0.0';
	}
	/** Lazy editor attribution, no theme PHP loading.
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		add_action(
			'after_setup_theme',
			static function (): void {
				if ( Manifest::active() ) {
					LayoutChanges::register();
				}
			},
			20
		);
		// Last, so another filter can never hand a layout field to the generic post adapter.
		add_filter( 'stagebridge_portable_post_meta', array( $this, 'reserved' ), PHP_INT_MAX );
	}

	/** Leave layout fields out of generic post metadata on a site where Astra is the active theme.
	 * Core keys are never layout fields, so they stay.
	 *
	 * @param mixed $keys Portable post meta keys.
	 * @return mixed
	 */
	public function reserved( $keys ) {
		return is_array( $keys ) && Manifest::active() ? array_values( array_diff( $keys, Manifest::keys() ) ) : $keys;
	}
	/** Register after owner adapters.
	 *
	 * @param AdapterRegistry $registry Registry.
	 * @param LocalSite       $site Services.
	 * @param bool            $running_site Actual runtime.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$registry->register( new LayoutAdapter( $site, $running_site ) );
	}
	/** No tables claimed.
	 *
	 * @return array<string,string>
	 */
	public function table_classifications(): array {
		return array();
	}
}
