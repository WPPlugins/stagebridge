<?php
/**
 * WP Mail SMTP records each site keeps, as a Community module.
 *
 * @package StageBridge
 */

namespace StageBridge\WpMailSmtp;

use StageBridge\Container;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Contracts\Module as ModuleContract;

defined( 'ABSPATH' ) || exit;

/**
 * Declares the settings WP Mail SMTP writes by itself as it sends mail on a site. They count that
 * site's mail, so each site keeps its own: never listed, compared, copied or deleted. Its connection
 * (the wp_mail_smtp row) is kept per site through ServiceConnections, not here. No WP Mail SMTP PHP
 * is loaded by registration.
 *
 * Every name was read in WP Mail SMTP 4.10.5:
 * - wp_mail_smtp_lite_sent_email_counter: src/Reports/Reports.php:25 (SENT_EMAILS_COUNTER_OPTION_KEY),
 *   raised by one for each email sent in increment_sent_emails_counter() at :141-146.
 * - wp_mail_smtp_lite_weekly_sent_email_counter: src/Reports/Reports.php:34 (WEEKLY_SENT_EMAILS_COUNTER_OPTION_KEY),
 *   the count per week in increment_weekly_sent_emails_counter() at :165-181.
 * - wp_mail_smtp_lite_weekly_failed_email_counter: src/Reports/Reports.php:43 (WEEKLY_FAILED_EMAILS_COUNTER_OPTION_KEY),
 *   the same count for failed emails, written at :262.
 * - wp_mail_smtp_summary_report_email_last_sent_week: src/Tasks/Reports/SummaryEmailTask.php:83, the week
 *   the summary email was last sent, written by the scheduled task before it sends.
 */
final class Module implements ModuleContract, KeepsLocalSettings {

	/**
	 * Records WP Mail SMTP writes by itself on each site.
	 */
	private const LOCAL_SETTINGS = array(
		'wp_mail_smtp_lite_sent_email_counter',
		'wp_mail_smtp_lite_weekly_sent_email_counter',
		'wp_mail_smtp_lite_weekly_failed_email_counter',
		'wp_mail_smtp_summary_report_email_last_sent_week',
	);

	/**
	 * Module ID.
	 */
	public function get_id(): string {
		return 'wp-mail-smtp';
	}

	/**
	 * Community contract.
	 */
	public function get_contract_version(): string {
		return '1.0.0';
	}

	/**
	 * Nothing to register: only the declared settings are used.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
	}

	/**
	 * Settings each site keeps whole: never listed, compared, copied or deleted (KeepsLocalSettings).
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		return self::LOCAL_SETTINGS;
	}
}
