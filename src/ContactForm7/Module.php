<?php
/**
 * Community Contact Form 7 settings module.
 *
 * @package StageBridge
 */

namespace StageBridge\ContactForm7;

use StageBridge\Container;
use StageBridge\Contracts\KeepsLocalSettingKeys;
use StageBridge\Contracts\Module as ModuleContract;

defined( 'ABSPATH' ) || exit;

/**
 * Declares the one entry of Contact Form 7's wpcf7 setting that the plugin rewrites by itself.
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
final class Module implements ModuleContract, KeepsLocalSettingKeys {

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
		return '1.0.0';
	}

	/**
	 * Nothing to register: only the declared keys are used.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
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
