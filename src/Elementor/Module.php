<?php
/**
 * What the Elementor adapters carry, as a Community module.
 *
 * @package StageBridge
 */

namespace StageBridge\Elementor;

use StageBridge\Container;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Contracts\Module as ModuleContract;

defined( 'ABSPATH' ) || exit;

/**
 * The Elementor adapters are built with the core adapters
 * (ElementorAdapters), so this module registers nothing. It only declares
 * what they carry, so a person's change on staging moves the change signal,
 * and the settings Elementor rewrites by itself that each site keeps.
 */
final class Module implements ModuleContract, CarriesContent, KeepsLocalSettings {

	/**
	 * When the usage tracking choice was last saved. Elementor 4.4.2 writes it itself
	 * (includes/tracker.php: set_last_update_time(), hooked on update_option_elementor_allow_tracking,
	 * which the Settings page saves), so it is a record of that site's saves, never a person's setting.
	 * The choice itself (elementor_allow_tracking) is a consent, listed unticked (ContentPolicy::is_consent_name()).
	 */
	private const TRACKING_TIME_OPTION = 'elementor_allow_tracking_last_update';

	/**
	 * When each version of Elementor was installed on this site. Elementor 4.4.2 writes it itself on every
	 * install or upgrade (core/upgrade/manager.php:15 INSTALLS_HISTORY_META, update_db_version() at :82-101),
	 * so it is a record of that site's updates, never a person's setting.
	 */
	private const INSTALL_HISTORY_OPTION = 'elementor_install_history';

	/**
	 * The same record for Elementor Pro, whose upgrade manager extends Elementor's and names its own
	 * option through get_install_history_meta() (core/upgrade/manager.php:19-21 in Elementor 4.4.2 is
	 * the method it overrides).
	 */
	private const PRO_INSTALL_HISTORY_OPTION = 'elementor_pro_install_history';

	/**
	 * Metadata the Elementor adapters copy.
	 */
	private const CARRIED_META = array( Elementor::META_DATA, Elementor::META_EDIT_MODE, Elementor::META_TEMPLATE_TYPE, Elementor::META_PAGE_SETTINGS );

	/** Module ID. */
	public function get_id(): string {
		return 'elementor';
	}

	/** Community contract. */
	public function get_contract_version(): string {
		return '1.0.0';
	}

	/**
	 * Nothing to register.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
	}

	/**
	 * Library templates and the kit (TemplateAdapter, KitAdapter), while Elementor is active.
	 * Elementor Pro's library types are left to Pro; saving one only costs live one more check.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return AfterChanges::active() ? array( Elementor::LIBRARY ) : array();
	}

	/**
	 * No taxonomies.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return false;
	}

	/**
	 * Elementor data, page and kit settings of portable posts and library
	 * posts (DocumentAdapter, TemplateAdapter, KitAdapter), while Elementor is
	 * active. CSS and element caches Elementor generates are not carried.
	 *
	 * @param string $key Meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return in_array( $key, self::CARRIED_META, true ) && AfterChanges::active();
	}

	/**
	 * Nothing else.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array();
	}

	/**
	 * Settings each site keeps whole: never listed, compared, copied or deleted (KeepsLocalSettings).
	 *
	 * Also Elementor Pro's display conditions cache (Elementor::PRO_CONDITIONS_OPTION, decided for Daniel on
	 * 2026-12-08): location, then template post ID, then condition strings, derived from that site's own
	 * template meta, so it holds that site's own post IDs. Copied, it would give the other site's template
	 * numbers and the wrong header or footer, or none. Kept here rather than only as bookkeeping
	 * (ContentPolicy::is_bookkeeping_name()), so it stays on each site even when Elementor Pro is new to the
	 * destination, where a plugin otherwise brings all its settings. StageBridge Pro rebuilds each site's
	 * cache from its own templates after a job.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		return array( self::TRACKING_TIME_OPTION, self::INSTALL_HISTORY_OPTION, self::PRO_INSTALL_HISTORY_OPTION, Elementor::PRO_CONDITIONS_OPTION );
	}
}
