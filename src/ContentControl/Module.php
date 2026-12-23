<?php
/**
 * Community Content Control module.
 *
 * @package StageBridge
 */

namespace StageBridge\ContentControl;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Carries Content Control's rules, and keeps on each site what the plugin notes about itself there.
 *
 * No Content Control PHP is loaded by registration.
 */
final class Module implements AdapterModule, CarriesContent, KeepsLocalSettings {

	/**
	 * Settings each site keeps, read in Content Control 2.7.6. All but the last say which version ran and
	 * which of its own upgrade steps are done on this site's data (classes/Plugin/Install.php,
	 * classes/Plugin/Core.php, inc/functions/upgrades.php): with the other site's answer Content Control
	 * would skip a step this site still needs. The last names this site's log file.
	 */
	private const LOCAL_SETTINGS = array(
		'content_control_version',
		'content_control_data_versioning',
		'content_control_completed_upgrades',
		'content_control_installed_on',
		'content_control_debug_log_token',
	);

	/** Module ID. */
	public function get_id(): string {
		return 'content-control';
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
	 * Settings each site keeps whole.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		return self::LOCAL_SETTINGS;
	}

	/**
	 * Rules.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array( RestrictionAdapter::POST_TYPE );
	}

	/**
	 * Rules have no terms.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return false;
	}

	/**
	 * What a rule protects.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return RestrictionAdapter::META_SETTINGS === $key;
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
	 * Register the rules and claim their post type.
	 *
	 * @param AdapterRegistry $registry     Registry.
	 * @param LocalSite       $site         Site.
	 * @param bool            $running_site Runtime ownership, not needed.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->references()->claim_post_type( RestrictionAdapter::POST_TYPE, RestrictionAdapter::TYPE );
		$registry->register( new RestrictionAdapter( $site ) );
	}

	/**
	 * Content Control keeps no tables.
	 *
	 * @return array<string, string>
	 */
	public function table_classifications(): array {
		return array();
	}
}
