<?php
/**
 * Community WPForms module.
 *
 * @package StageBridge
 */

namespace StageBridge\WPForms;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\BlockReferences;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Carries WPForms forms (FormAdapter) and translates the number a page, a shortcode or an Elementor widget
 * names one by. Entries, payments and logs live in WPForms' own tables and stay on each site.
 *
 * No WPForms PHP is loaded by registration.
 */
final class Module implements AdapterModule, CarriesContent {

	/**
	 * Module ID.
	 */
	public function get_id(): string {
		return 'wpforms';
	}

	/**
	 * Community contract.
	 */
	public function get_contract_version(): string {
		return '1.4.0';
	}

	/**
	 * Say where pages name a form by its number.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
		add_filter(
			'stagebridge_block_references',
			static function ( $references ) {
				$references                                    = (array) $references;
				$references['wpforms/form-selector']['formId'] = BlockReferences::KIND_POST_TEXT . ':' . FormAdapter::POST_TYPE;
				return $references;
			}
		);
		add_filter(
			'stagebridge_shortcode_references',
			static function ( $references ) {
				$references                  = (array) $references;
				$references['wpforms']['id'] = FormAdapter::POST_TYPE;
				return $references;
			}
		);
		add_filter(
			'stagebridge_elementor_references',
			static function ( $widgets ) {
				$widgets                       = (array) $widgets;
				$widgets['wpforms']['form_id'] = 'post:' . FormAdapter::POST_TYPE;
				return $widgets;
			}
		);
	}

	/**
	 * Forms.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array( FormAdapter::POST_TYPE );
	}

	/**
	 * A form's tags.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return FormAdapter::TAGS === $taxonomy;
	}

	/**
	 * None: a form is its post. WPForms keeps counts and locations in post meta.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		unset( $key );
		return false;
	}

	/**
	 * None: a save shows in the post hooks.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array();
	}

	/**
	 * Register the forms and claim their post type.
	 *
	 * @param AdapterRegistry $registry     Registry.
	 * @param LocalSite       $site         Site.
	 * @param bool            $running_site Runtime ownership, not needed.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->references()->claim_post_type( FormAdapter::POST_TYPE, FormAdapter::TYPE );
		$registry->register( new FormAdapter( $site ) );
	}

	/**
	 * No table is carried: entries, payments and logs belong to the visitors of each site.
	 *
	 * @return array<string, string>
	 */
	public function table_classifications(): array {
		return array();
	}
}
