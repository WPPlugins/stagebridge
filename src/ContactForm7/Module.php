<?php
/**
 * Community Contact Form 7 module.
 *
 * @package StageBridge
 */

namespace StageBridge\ContactForm7;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalSettingKeys;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\BlockReferences;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the forms (FormAdapter), translates the number a page names one by, and keeps on each site the
 * one entry of the wpcf7 setting that the plugin rewrites by itself.
 *
 * Contact Form 7 6.2.6 keeps its settings in one option, wpcf7, and saves it again on the next
 * admin request: wpcf7_upgrade() in load.php, hooked on admin_init, reads the "version" entry and,
 * when it differs from the plugin's WPCF7_VERSION, calls WPCF7::update_option( 'version', WPCF7_VERSION ).
 * A pull that brought the other site's version made the next read back differ, so the item failed.
 *
 * A destination with no version entry keeps having none: wpcf7_upgrade() then reads the old version as '0' and
 * runs its upgrade steps, which are safe from '0' in 6.2.6 (load.php wpcf7_upgrade(); includes/upgrade.php: the
 * 5.8 step only adds each form's hash, the 3.0 and 3.3 steps return early or find no old table or forms, and
 * modules/recaptcha/recaptcha.php returns while a service with keys is active), so the version is not copied.
 * Every other entry (the keys of its recaptcha, turnstile, stripe, sendinblue and constant-contact
 * services, bulk_validate and the reCAPTCHA warning flag) is a person's setting or a record of their
 * work and is still compared. No Contact Form 7 PHP is loaded by registration.
 */
final class Module implements AdapterModule, CarriesContent, KeepsLocalSettingKeys {

	/**
	 * The option Contact Form 7 keeps all its settings in (WPCF7::get_option() and WPCF7::update_option()).
	 */
	private const OPTION = 'wpcf7';

	/**
	 * Module ID.
	 */
	public function get_id(): string {
		return 'contact-form-7';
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
				$references = (array) $references;
				$references['contact-form-7/contact-form-selector']['id'] = BlockReferences::KIND_POST . ':' . FormAdapter::POST_TYPE;
				return $references;
			}
		);
		add_filter(
			'stagebridge_shortcode_references',
			static function ( $references ) {
				$references                         = (array) $references;
				$references['contact-form-7']['id'] = FormAdapter::POST_TYPE;
				return $references;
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
	 * No taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		unset( $taxonomy );
		return false;
	}

	/**
	 * The parts of a form.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return in_array( $key, FormAdapter::meta_keys(), true );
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
	 * Contact Form 7 keeps no tables.
	 *
	 * @return array<string, string>
	 */
	public function table_classifications(): array {
		return array();
	}

	/**
	 * Keys of the wpcf7 setting each site keeps: the plugin's record of its own installed version.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_setting_keys( string $option ): array {
		return self::OPTION === $option ? array( 'version' ) : array();
	}
}
