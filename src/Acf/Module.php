<?php
/**
 * Community Advanced Custom Fields module.
 *
 * @package StageBridge
 */

namespace StageBridge\Acf;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Carries field groups with their fields, and the values people fill in on posts.
 *
 * Post types, taxonomies and options pages made with ACF's own screens are not carried yet, nor are values of
 * terms, users, comments, media and options pages. No ACF PHP is loaded by registration.
 */
final class Module implements AdapterModule, CarriesContent {

	/** Module ID. */
	public function get_id(): string {
		return 'advanced-custom-fields';
	}

	/** Community contract. */
	public function get_contract_version(): string {
		return '1.4.0';
	}

	/**
	 * Nothing to add.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
	}

	/**
	 * Groups and their fields.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array( FieldGroupAdapter::POST_TYPE, Definitions::FIELD );
	}

	/**
	 * No taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		unset( $taxonomy );
		return false;
	}

	/**
	 * Any key can be a field's name while ACF is on. Too many only cost a check.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return '' !== $key && '_' !== $key[0] && FieldGroupAdapter::active();
	}

	/**
	 * ACF's save of the fields on an edit screen.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array( 'acf/save_post' );
	}

	/**
	 * Register the groups before the values, which need their fields.
	 *
	 * @param AdapterRegistry $registry     Registry.
	 * @param LocalSite       $site         Site.
	 * @param bool            $running_site Runtime ownership, not needed.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->references()->claim_post_type( FieldGroupAdapter::POST_TYPE, FieldGroupAdapter::TYPE );
		$registry->register( new FieldGroupAdapter( $site ) );
		$registry->register( new ValuesAdapter( $site ) );
	}

	/**
	 * ACF keeps no tables.
	 *
	 * @return array<string, string>
	 */
	public function table_classifications(): array {
		return array();
	}
}
