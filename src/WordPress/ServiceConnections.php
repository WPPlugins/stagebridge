<?php
/**
 * Plugins that hold a connection to an outside service bound to one site.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * The single list of site bound service connections.
 *
 * A connection belongs to one site: the account, property, licence or token a
 * plugin holds for the site it runs on. Two things follow from this list and
 * from nothing else:
 *
 * - A pull or push never discovers, compares, copies or deletes these options
 *   (ContentPolicy::is_kept_per_site reads options()). User meta is not carried
 *   by any pull or push, because StageBridge does not sync users.
 * - Staging is disconnected from them (StagingDisconnector), so a staging copy
 *   cannot act as the live site towards the outside service.
 *
 * Names are exact, with the capitalisation the plugin writes (HubSpot's
 * leadin_portalId has a capital I) and are compared without regard to case,
 * the way MySQL compares option names. Every one was confirmed in the source of
 * the plugin itself, the file is given per name, and nothing is guessed: a plugin
 * whose source could not be read is not listed. The plugin is never switched
 * off. What it does without its connection is given as "behaviour", and
 * StageBridge leaves the plugin as it is.
 *
 * Each name has one of two modes on staging (the "options" and "keep_options" lists of an entry):
 *
 * - clear ("options"): the disconnector deletes the row on staging. Used only where the row holds
 *   connection data and nothing else.
 * - keep ("keep_options"): the row stays on staging, so the plugin's ordinary settings that share the
 *   row survive. It is still never copied by a pull or push in either direction. Safety on staging
 *   then comes from the staging safety plugin (outgoing writes, payment and analytics hosts, WooCommerce
 *   gateways, wp_mail). Used for whole option rows that mix credentials with ordinary settings.
 *
 * Pages a plugin manages itself ("managed_posts", optional, WildApricot Press only): the names of options whose
 * value is the ID of a post the plugin creates and rewrites by itself. Such a post is kept per site, never
 * discovered, compared, listed, copied or deleted by a pull or push in either direction (ManagedPosts), and each
 * site reads the ID from its own option, because post IDs are local. Names are exact, from the plugin's source.
 *
 * Left out on purpose: MailPoet and Smash Balloon Instagram Feed keep their credentials in tables of
 * their own, not in options or user meta, so this registry cannot reach them.
 */
final class ServiceConnections {

	/**
	 * The plugin shows its own sign in or setup screen until someone connects it.
	 */
	public const SETUP_SCREEN = 'setup-screen';

	/**
	 * The plugin switches its own features off, with its own notices, until someone connects it.
	 */
	public const SWITCHES_ITSELF_OFF = 'switches-itself-off';

	/**
	 * Without its options the plugin treats the site as not connected: its own connect or setup
	 * screen, or its feature stays idle. StageBridge switches nothing off.
	 */
	public const NOT_CONNECTED = 'not-connected';

	/**
	 * Every option of the entry is kept on staging (mode keep), so the plugin stays configured there.
	 */
	public const STAYS_CONFIGURED = 'stays-configured';

	/**
	 * The plugin's ordinary settings travel as for any plugin. Only the names the entry lists stay on each site.
	 */
	public const TRAVELS = 'travels';

	/**
	 * Mode of a name that staging's disconnector deletes.
	 */
	public const CLEAR = 'clear';

	/**
	 * Mode of a name that staging keeps (it is still never copied by a pull or push).
	 */
	public const KEEP = 'keep';

	/**
	 * Every option the plugin owns stays on each site (the "settings" entry of a plugin).
	 *
	 * Owned means what staging's ledger recorded as the plugin's (PluginOwnership), by exact name, never a
	 * name that only starts with the plugin's folder name. None of
	 * them is discovered, compared, copied or deleted by a pull or push in either direction, so what the
	 * plugin does by itself on a disconnected staging site never reaches live, even inside a person's request.
	 */
	public const PER_SITE = 'per-site';

	/**
	 * Site Kit by Google, plugin folder google-site-kit.
	 *
	 * Source: github.com/google/site-kit-wp, develop branch, checked 2026-11-29.
	 *
	 * Options, file given per name.
	 * User meta: Site Kit keeps per user data with User_Options (includes/Core/Storage/User_Options.php),
	 * which stores it as user meta named by the site's table prefix and the option name (get_meta_key(),
	 * single site mode). The keys below are the OAuth token, its scopes and the Google account of that user.
	 * Not listed: dismissed items, tours and other settings that bind the user to no account.
	 */
	private const SITE_KIT = array(
		'folder'          => 'google-site-kit',
		'behaviour'       => self::SETUP_SCREEN,
		'settings'        => self::PER_SITE,
		'source'          => 'Site Kit by Google plugin source, github.com/google/site-kit-wp, develop branch, checked 2026-11-29',
		'keep_options'    => array(),
		'options'         => array(
			'googlesitekit_connected_proxy_url', // includes/Core/Authentication/Connected_Proxy_URL.php: the URL the site was connected under, Site Kit asks to reconnect when it differs.
			'googlesitekit_credentials', // includes/Core/Authentication/Credentials.php: the site's registration with Google.
			'googlesitekit_has_connected_admins', // includes/Core/Authentication/Has_Connected_Admins.php: whether a connected administrator exists here.
			'googlesitekit_active_modules', // includes/Core/Modules/Modules.php (OPTION_ACTIVE_MODULES): which Google services are connected here.
			'googlesitekit_disconnected_modules', // includes/Core/Modules/Disconnected_Modules.php: services disconnected here.
			'googlesitekit_search-console_settings', // includes/Modules/Search_Console/Settings.php: propertyID, ownerID.
			'googlesitekit_analytics-4_settings', // includes/Modules/Analytics_4/Settings.php: accountID, propertyID, webDataStreamID, measurementID, ownerID.
			'googlesitekit_tagmanager_settings', // includes/Modules/Tag_Manager/Settings.php: accountID, containerID, ownerID.
			'googlesitekit_adsense_settings', // includes/Modules/AdSense/Settings.php: accountID, clientID.
			'googlesitekit_ads_settings', // includes/Modules/Ads/Settings.php: conversionID.
			'googlesitekit_reader-revenue-manager_settings', // includes/Modules/Reader_Revenue_Manager/Settings.php: publicationID, ownerID.
			'googlesitekit_sign-in-with-google_settings', // includes/Modules/Sign_In_With_Google/Settings.php: clientID.
			'googlesitekit_siwg_existing_client_id', // includes/Modules/Sign_In_With_Google/Existing_Client_ID.php: the Google client of this site.
			'googlesitekit_pagespeed-insights_settings', // includes/Modules/PageSpeed_Insights/Settings.php: ownerID, a local user ID.
			'googlesitekit_key_metrics_setup_completed_by', // includes/Core/Key_Metrics/Key_Metrics_Setup_Completed_By.php: a local user ID.
		),
		'user_meta'       => array(
			'googlesitekit_access_token', // includes/Core/Authentication/Clients/OAuth_Client_Base.php (OPTION_ACCESS_TOKEN), written by Token.php: the user's Google access token, encrypted.
			'googlesitekit_access_token_expires_in', // OAuth_Client_Base.php (OPTION_ACCESS_TOKEN_EXPIRES_IN), Token.php.
			'googlesitekit_access_token_created_at', // OAuth_Client_Base.php (OPTION_ACCESS_TOKEN_CREATED), Token.php.
			'googlesitekit_refresh_token', // OAuth_Client_Base.php (OPTION_REFRESH_TOKEN), Token.php: the user's Google refresh token, encrypted.
			'googlesitekit_auth_scopes', // OAuth_Client_Base.php (OPTION_AUTH_SCOPES): what the user granted.
			'googlesitekit_additional_auth_scopes', // includes/Core/Authentication/Clients/OAuth_Client.php (OPTION_ADDITIONAL_AUTH_SCOPES).
			'googlesitekit_error_code', // OAuth_Client_Base.php (OPTION_ERROR_CODE): the last sign in error of the user.
			'googlesitekit_proxy_access_code', // OAuth_Client_Base.php (OPTION_PROXY_ACCESS_CODE): a code Google's proxy issued to the user.
			'googlesitekit_profile', // includes/Core/Authentication/Profile.php (OPTION): the user's Google account name, email and photo.
			'googlesitekit_site_verified_meta', // includes/Core/Authentication/Verification.php (OPTION): the user verified this site with Search Console.
			'googlesitekit_site_verification_file', // includes/Core/Authentication/Verification_File.php (OPTION): the verification file of that user.
			'googlesitekit_site_verification_meta', // includes/Core/Authentication/Verification_Meta.php (OPTION): the verification tag of that user.
			'googlesitekit_disconnected_reason', // includes/Core/Authentication/Disconnected_Reason.php (OPTION): why the user was disconnected, such as a changed site URL.
		),
		'user_meta_exact' => array(),
	);

	/**
	 * WildApricot Press, plugin folder newpath-wildapricot-press (NewPath Consulting).
	 *
	 * Source: version 1.0.2 from downloads.wordpress.org/plugin/newpath-wildapricot-press.1.0.2.zip,
	 * the file of the plugin's own directory entry, checked 2026-11-29. Constants are in
	 * src/class-wa-integration.php unless another file is named.
	 *
	 * Its encryption key is the site's LOGGED_IN_KEY and LOGGED_IN_SALT (src/class-data-encryption.php),
	 * and staging has keys of its own, so a copy of these values could not even be read there.
	 *
	 * After the disconnect, staging has no wawp_wal_name, no exception and no disabled flag. The plugin then
	 * shows its ordinary "Please enter your WildApricot credentials and license key" notice
	 * (class-activator.php admin_notices_creds_check(), empty_creds_message()) instead of the FATAL ERROR
	 * notice, because valid_wa_credentials() is false without wawp_wal_name (class-wa-integration.php:329) and
	 * fatal_error() is false without wawp-exception-type (wap-exception.php:55). Its settings screen then lists
	 * its tabs, and the plugin sets its own disabled flag again at its next credentials check, which is its
	 * normal not connected state.
	 *
	 * User meta: none. What the plugin stores per user (wawp_wa_user_id, wawp_membership_level_key,
	 * wawp_user_status_key and the like) is member data it reads from WildApricot, not a credential
	 * or token of this site, and it is not listed.
	 */
	private const WILDAPRICOT_PRESS = array(
		'folder'          => 'newpath-wildapricot-press',
		'behaviour'       => self::SWITCHES_ITSELF_OFF,
		'settings'        => self::PER_SITE,
		'source'          => 'WildApricot Press plugin source, version 1.0.2 from downloads.wordpress.org, checked 2026-11-29',
		'keep_options'    => array(),
		'managed_posts'   => array(
			// class-wa-integration.php:242 (LOGIN_PAGE_ID_OPT): the ID of the login page the plugin creates (:534, :536) and rewrites by itself.
			// create_login_page() restores its title and content at :516-523 each time valid credentials are checked (the init hook, :305 and :393),
			// remove_wild_apricot_integration() sets "Access Denied" and an error text at :564-571 when the licence or credentials are invalid or
			// a fatal error is stored (called by class-addon.php:500 from disable_plugin()), and class-deactivator.php:27 deletes the page with
			// the option at :31. Its slug is wawp-wild-apricot-login and its ordinary content is [wawp_custom_login_form] (:505, :512).
			'wawp_wal_page_id',
		),
		'options'         => array(
			'wawp_wal_name', // WA_CREDENTIALS_KEY: the API key, client ID and client secret of the WildApricot authorized application.
			'wawp_admin_refresh_token', // ADMIN_REFRESH_TOKEN_OPTION: the WildApricot refresh token, encrypted.
			'wawp_wa_url_key', // WA_URL_KEY: the WildApricot account URL the site is connected to, encrypted.
			'wawp_license_keys', // src/class-addon.php (WAWP_LICENSE_KEYS_OPTION): the NewPath licence registered for that WildApricot account.
			'_transient_wawp_admin_access_token', // ADMIN_ACCESS_TOKEN_TRANSIENT: the access token, stored by set_transient() in src/admin-settings.php.
			'_transient_timeout_wawp_admin_access_token', // Its expiry row.
			'_transient_wawp_admin_account_id', // ADMIN_ACCOUNT_ID_TRANSIENT: the WildApricot account ID.
			'_transient_timeout_wawp_admin_account_id', // Its expiry row.
			'wawp-exception-type', // src/wap-exception.php:18 (Exception::EXCEPTION_OPTION): the fatal error the plugin last met, such as "decrypting your data". Shown as the FATAL ERROR notice first of all (src/class-activator.php:99), and cleared only by a successful call or a save of the credentials.
			'wawp_disabled', // src/class-addon.php:56 (WAWP_DISABLED_OPTION): the plugin's own disabled flag, set at src/wap-exception.php:29 and class-addon.php:493. Staging has other salts, so the encrypted values copied from live can never be read there and would set both again.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Jetpack, plugin folder jetpack (Automattic). The Jetpack connection is shared with WooPayments.
	 *
	 * Source: Jetpack 16.4 from downloads.wordpress.org, checked 2026-11-29. Files are in
	 * jetpack_vendor/automattic/jetpack-connection/ unless another is named.
	 *
	 * jetpack_options is kept on staging: it is Jetpack's "compact" row and holds the blog ID and master user
	 * beside ordinary settings (version, hide_jitm, social_links and more), so deleting it would lose them.
	 * Without the tokens in jetpack_private_options the site is not connected there.
	 * User meta: none listed.
	 */
	private const JETPACK = array(
		'folder'          => 'jetpack',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'Jetpack plugin source, version 16.4 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'jetpack_private_options', // legacy/class-jetpack-options.php:22 ($grouped_options, "private") and its names at :78-82: blog_token, user_tokens, purchase_token, token_lock. The site's secrets.
			'jetpack_secrets', // src/class-secrets.php:20 (LEGACY_SECRETS_OPTION_NAME), deleted by Secrets::delete_all() at :26: the connection's one time secrets.
			'jetpack_persistent_blog_id', // src/identity-crisis/class-identity-crisis.php:30 (PERSISTENT_BLOG_ID_OPTION_NAME), written at :1057 when the site is registered: the WordPress.com blog ID.
		),
		'keep_options'    => array(
			'jetpack_options', // legacy/class-jetpack-options.php:21 ($grouped_options, "compact"): id and master_user (:92, :94) beside ordinary settings such as hide_jitm (:107).
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * WooPayments, plugin folder woocommerce-payments (Automattic). Uses the same Jetpack connection as Jetpack.
	 *
	 * Source: WooPayments 11.3.0 from downloads.wordpress.org, checked 2026-11-29. The Jetpack names are in
	 * vendor/automattic/jetpack-connection/, its own copy of the same package.
	 */
	private const WOOCOMMERCE_PAYMENTS = array(
		'folder'          => 'woocommerce-payments',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'WooPayments plugin source, version 11.3.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'jetpack_private_options', // vendor/automattic/jetpack-connection/legacy/class-jetpack-options.php:22 ("private"), names at :78-82.
			'jetpack_secrets', // vendor/automattic/jetpack-connection/src/class-secrets.php:20.
			'jetpack_persistent_blog_id', // vendor/automattic/jetpack-connection/src/identity-crisis/class-identity-crisis.php:30.
			'wcpay_account_data', // includes/class-database-cache.php:19 (ACCOUNT_KEY), stored with update_option() at :421: the cached WooPayments (Stripe) account.
		),
		'keep_options'    => array(
			'jetpack_options', // vendor/automattic/jetpack-connection/legacy/class-jetpack-options.php:21 ("compact"): blog id and master user beside ordinary settings.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * WooCommerce Stripe Gateway, plugin folder woocommerce-gateway-stripe (WooCommerce).
	 *
	 * Source: version 11.2.0 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * woocommerce_stripe_settings is kept: it holds the publishable, secret and webhook keys (includes/admin/stripe-settings.php:78, :85, :104)
	 * beside the gateway's ordinary settings (enabled, title and more).
	 */
	private const STRIPE = array(
		'folder'          => 'woocommerce-gateway-stripe',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'WooCommerce Stripe Gateway plugin source, version 11.2.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'wcstripe_cache_live_account_data', // includes/class-wc-stripe-database-cache.php:39 (CACHE_KEY_PREFIX "wcstripe_cache_") and :334 (prefix, mode, "_", key) with the key "account_data" of includes/class-wc-stripe-account.php:18, stored with update_option() at :218: the cached live Stripe account.
			'wcstripe_cache_test_account_data', // The same composition for the mode "test" (class-wc-stripe-database-cache.php:343-348).
		),
		'keep_options'    => array(
			'woocommerce_stripe_settings', // includes/class-wc-stripe.php:17 (SETTINGS_OPTION_NAME): keys and webhook secret beside ordinary settings.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * WooCommerce PayPal Payments, plugin folder woocommerce-paypal-payments (WooCommerce).
	 *
	 * Source: version 4.2.2 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * woocommerce-ppcp-data-common is cleared, not kept: its whole list of keys, GeneralSettings::get_defaults()
	 * (modules/ppcp-settings/src/Data/GeneralSettings.php:66-86), is the merchant connection (client ID and secret, merchant
	 * ID, email, country, seller type, sandbox flags). The plugin's own Blueprint export treats exactly these keys as connection
	 * data (modules/ppcp-compat/src/WooCommerceBlueprint/ConnectionDataSanitizer.php:19-45). Staging loses the sandbox switch only.
	 * woocommerce-ppcp-settings is kept: the legacy row holds client_id and client_secret
	 * (modules/ppcp-settings/src/Service/Migration/SettingsMigration.php:46) beside the old button, payment and styling settings,
	 * which the migrations read (modules/ppcp-settings/services.php:274-280).
	 */
	private const PAYPAL_PAYMENTS = array(
		'folder'          => 'woocommerce-paypal-payments',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'WooCommerce PayPal Payments plugin source, version 4.2.2 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'woocommerce-ppcp-data-common', // modules/ppcp-settings/src/Data/GeneralSettings.php:32 (OPTION_KEY): the merchant connection, see above.
			'woocommerce-ppcp-data-onboarding', // modules/ppcp-settings/src/Data/OnboardingProfile.php:28 (OPTION_KEY): onboarding progress of the connected merchant, reset together with the connection (ConnectionDataSanitizer.php:23, :55).
			'ppcp-webhook', // modules/ppcp-webhooks/src/WebhookRegistrar.php:17 (KEY), stored at :69, deleted at :106: the webhook registered with PayPal for this site.
			'_transient_ppcp-paypal-bearerppcp-bearer', // modules/ppcp-api-client/services.php:513 (new Cache('ppcp-paypal-bearer')) and modules/ppcp-api-client/src/Authentication/PayPalBearer.php:23 (CACHE_KEY 'ppcp-bearer'), stored by Cache::set() with set_transient( prefix . key ) (src/Helper/Cache.php): the PayPal access token.
			'_transient_timeout_ppcp-paypal-bearerppcp-bearer', // Its expiry row.
		),
		'keep_options'    => array(
			'woocommerce-ppcp-settings', // modules/ppcp-wc-gateway/src/Settings/Settings.php:18 (KEY): legacy settings, credentials beside ordinary settings.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Square for WooCommerce, plugin folder woocommerce-square (WooCommerce).
	 *
	 * Source: version 5.5.3 from downloads.wordpress.org, checked 2026-11-29.
	 */
	private const SQUARE = array(
		'folder'          => 'woocommerce-square',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'Square for WooCommerce plugin source, version 5.5.3 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'wc_square_access_tokens', // includes/Settings.php:549 (update_option), :572 (delete_option), :1033 (get_option): the access tokens.
			'wc_square_refresh_tokens', // includes/Settings.php:508, :561, :1047: the refresh tokens.
			'wc_square_refresh_failed', // includes/Handlers/Connection.php:271 and :320 (update_option 'yes'), :174 and :313 (delete_option), includes/Plugin.php:349: the flag that a token refresh failed.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * WP Mail SMTP, plugin folder wp-mail-smtp (WPForms).
	 *
	 * Source: version 4.10.5 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * wp_mail_smtp is kept: one row holds the mailer, sender and the credentials of every provider (src/Options.php:68-95 lists
	 * client_id, client_secret, api_key, secret_key, server_api_token and more).
	 */
	private const WP_MAIL_SMTP = array(
		'folder'          => 'wp-mail-smtp',
		'behaviour'       => self::STAYS_CONFIGURED,
		'settings'        => self::PER_SITE,
		'source'          => 'WP Mail SMTP plugin source, version 4.10.5 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(),
		'keep_options'    => array(
			'wp_mail_smtp', // src/Options.php:200 (META_KEY), read and written at :1479 and :1491.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * FluentSMTP, plugin folder fluent-smtp (WP Manage Ninja).
	 *
	 * Source: version 2.4.5 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * fluentmail-settings is kept: connections with their provider credentials, mappings and misc settings in one row
	 * (app/Functions/helpers.php:875, :1001, app/Services/Mailer/Providers/AmazonSes/Handler.php:242).
	 * _fluent_smtp_notify_settings is kept too, not cleared: it holds the Telegram token and the Slack and Discord webhook URL
	 * (app/Models/Settings.php:314-340) beside ordinary notification settings (enabled, notify_email, notify_days, active_channel).
	 */
	private const FLUENT_SMTP = array(
		'folder'          => 'fluent-smtp',
		'behaviour'       => self::STAYS_CONFIGURED,
		'settings'        => self::PER_SITE,
		'source'          => 'FluentSMTP plugin source, version 2.4.5 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(),
		'keep_options'    => array(
			'fluentmail-settings', // app/Functions/helpers.php:875 (get_option) and :1001 (update_option).
			'_fluent_smtp_notify_settings', // app/Models/Settings.php:342 (get_option), app/Services/NotificationHelper.php:515 (update_option).
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Post SMTP, plugin folder post-smtp (Post SMTP).
	 *
	 * Source: version 4.0.4 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * postman_options is kept: transport settings and credentials in one row (Postman/PostmanOptions.php:59, :189, :198).
	 */
	private const POST_SMTP = array(
		'folder'          => 'post-smtp',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'Post SMTP plugin source, version 4.0.4 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'postman_auth_token', // Postman/Wizard/NewWizard.php:2587 and Postman/PostmanInstaller.php:191 (update_option), :176 (get_option): the Gmail OAuth token and its user email.
			'postman_office365_oauth', // Postman/Wizard/NewWizard.php:2443 and :2504 (update_option): the Microsoft 365 OAuth data.
			'post_smtp_mobile_app_connection', // Postman/Mobile/mobile.php:352 and Postman/Mobile/includes/rest-api/v1/rest-api.php:82 (update_option), mobile.php:401 (delete_option on disconnect): the connected mobile app device.
			'_transient_sendpulse_token', // Postman/Postman-Mail/Services/SendPulse/Handler.php:112 (set_transient), Postman/PostmanInputSanitizer.php:113 (delete_transient): the SendPulse access token.
			'_transient_timeout_sendpulse_token', // Its expiry row.
		),
		'keep_options'    => array(
			'postman_options', // Postman/PostmanOptions.php:59 (POSTMAN_OPTIONS).
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * MonsterInsights, plugin folder google-analytics-for-wordpress (MonsterInsights).
	 *
	 * Source: version 11.3.0 from downloads.wordpress.org, checked 2026-11-29. The two names are the plugin's own
	 * uninstall_auth() list (includes/admin/api-auth.php:820-822). The network options are not listed: multisite is out of scope.
	 */
	private const MONSTERINSIGHTS = array(
		'folder'          => 'google-analytics-for-wordpress',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'MonsterInsights plugin source, version 11.3.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'monsterinsights_site_profile', // includes/admin/api-auth.php:821, includes/auth.php:65: the connected Google Analytics property.
			'monsterinsights_site_tt', // includes/admin/api-auth.php:822, :49 and :53: the site's authentication token.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * ExactMetrics, plugin folder google-analytics-dashboard-for-wp (ExactMetrics).
	 *
	 * Source: version 10.3.0 from downloads.wordpress.org, checked 2026-11-29. The names are the plugin's own
	 * uninstall_auth() list (includes/admin/api-auth.php:820-822).
	 */
	private const EXACTMETRICS = array(
		'folder'          => 'google-analytics-dashboard-for-wp',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'ExactMetrics plugin source, version 10.3.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'exactmetrics_site_profile', // includes/admin/api-auth.php:821, includes/auth.php:65: the connected Google Analytics property.
			'exactmetrics_site_tt', // includes/admin/api-auth.php:822, :49 and :53: the site's authentication token.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Rank Math SEO, plugin folder seo-by-rank-math (Rank Math).
	 *
	 * Source: version 1.0.283 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * Only these account names stay on each site. The "settings" entry is TRAVELS, not PER_SITE: Rank Math's SEO settings keep
	 * travelling in a pull or push as they do today (the Rank Math adapter in src/RankMath reads post meta and is not affected).
	 */
	private const RANK_MATH = array(
		'folder'          => 'seo-by-rank-math',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::TRAVELS,
		'source'          => 'Rank Math SEO plugin source, version 1.0.283 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'rank_math_connect_data', // includes/admin/class-admin-helper.php:107: the Rank Math account (username, email, api_key, plan), deleted at :119 when the registration is dropped.
			'rank_math_google_oauth_tokens', // includes/modules/analytics/google/class-authentication.php:40: the Google access and refresh tokens.
			'rank_math_analytics_all_services', // includes/modules/analytics/class-ajax.php:118 and :403 (update_option): the connected Google accounts, deleted by disconnect_google() at :260.
			'rank_math_google_analytic_options', // includes/modules/analytics/class-ajax.php:568 (update_option), deleted by disconnect_google() at :261: the chosen Search Console and Analytics properties.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Akismet, plugin folder akismet (Automattic).
	 *
	 * Source: version 5.7.2 from downloads.wordpress.org, checked 2026-11-29.
	 */
	private const AKISMET = array(
		'folder'          => 'akismet',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'Akismet plugin source, version 5.7.2 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'wordpress_api_key', // class.akismet.php:150 (get_option) and class-akismet-connector.php:61 (update_option): the Akismet API key.
			'_transient_akismet_connector_key_status', // class-akismet-connector.php:94 (set_transient 'akismet_connector_key_status'), :107 (delete_transient): whether the key was valid.
			'_transient_timeout_akismet_connector_key_status', // Its expiry row.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Mailchimp for WooCommerce, plugin folder mailchimp-for-woocommerce (Mailchimp).
	 *
	 * Source: version 6.4 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * mailchimp-woocommerce is cleared, not kept, although it is the plugin's whole settings blob (bootstrap.php:164): it holds
	 * mailchimp_api_key (admin/partials/tabs/api_key.php:12), and the plugin's uninstall deletes the live Mailchimp store with that
	 * key and the store ID (uninstall.php:39-48: MailChimp_WooCommerce_MailChimpApi::deleteStore). A staging copy that kept the key
	 * could do the same to live's store when staging's plugin is deleted. So staging loses its own ordinary Mailchimp settings too.
	 */
	private const MAILCHIMP_WOOCOMMERCE = array(
		'folder'          => 'mailchimp-for-woocommerce',
		'behaviour'       => self::SETUP_SCREEN,
		'settings'        => self::PER_SITE,
		'source'          => 'Mailchimp for WooCommerce plugin source, version 6.4 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'mailchimp-woocommerce', // bootstrap.php:164 and :1045 (the options blob), uninstall.php:39: the API key and list settings.
			'mailchimp-woocommerce-store_id', // admin/class-mailchimp-woocommerce-admin.php:2427 and bootstrap.php:964 (update_option), uninstall.php:41: the ID of the store in the Mailchimp account.
			'mc-mailchimp_webhook_url', // bootstrap.php:884 (update_option) and :891: the webhook URL, built with an auth secret (bootstrap.php:867-870 mailchimp_build_webhook_url).
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * MC4WP: Mailchimp for WordPress, plugin folder mailchimp-for-wp (ibericode).
	 *
	 * Source: version 4.15.0 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * mc4wp is kept: the API key (config/default-settings.php:6, admin/class-admin.php:252) sits beside debug, tracking and
	 * error mail settings (includes/functions.php:69). The plugin only reads from Mailchimp and writes subscribers when a visitor
	 * submits a form, which the staging safety plugin blocks as an outgoing write.
	 */
	private const MC4WP = array(
		'folder'          => 'mailchimp-for-wp',
		'behaviour'       => self::STAYS_CONFIGURED,
		'settings'        => self::PER_SITE,
		'source'          => 'MC4WP Mailchimp for WordPress plugin source, version 4.15.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(),
		'keep_options'    => array(
			'mc4wp', // includes/functions.php:69 (get_option), uninstall.php:10.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * HubSpot, plugin folder leadin (HubSpot).
	 *
	 * Source: version 11.3.85 from downloads.wordpress.org, checked 2026-11-29. Option names are LEADIN_PREFIX
	 * ("leadin", leadin.php:68) and a suffix in public/data/class-portal-options.php:9-16. The capital I of leadin_portalId
	 * is the plugin's own (class-portal-options.php:9, uninstall.php:16) and is kept exactly.
	 */
	private const HUBSPOT = array(
		'folder'          => 'leadin',
		'behaviour'       => self::SETUP_SCREEN,
		'settings'        => self::PER_SITE,
		'source'          => 'HubSpot plugin source, version 11.3.85 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'leadin_portalId', // public/data/class-portal-options.php:9 (PORTAL_ID), uninstall.php:16: the HubSpot account ID. Capital I.
			'leadin_portal_domain', // class-portal-options.php:10, uninstall.php:18.
			'leadin_account_name', // class-portal-options.php:11, uninstall.php:17.
			'leadin_hublet', // class-portal-options.php:12, uninstall.php:19.
			'leadin_business_unit_id', // class-portal-options.php:16, uninstall.php:21.
			'leadin_refresh_token', // class-portal-options.php:15, uninstall.php:23, public/auth/class-oauth.php:23-24: the OAuth refresh token, encrypted.
			'leadin_access_token', // uninstall.php:22 deletes it as an option (an older version stored the token there).
			'_transient_leadin_access_token', // public/modules/api/class-access-token-api-controller.php:13 (CACHE_KEY) and :113 (set_transient): the short lived access token.
			'_transient_timeout_leadin_access_token', // Its expiry row.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(
			'leadin_email', // public/admin/class-connection.php:96 (add_user_meta, no site prefix), :129 (delete_user_meta on disconnect), uninstall.php:9: the HubSpot email of the user.
		),
	);

	/**
	 * Klaviyo, plugin folder klaviyo (Klaviyo).
	 *
	 * Source: version 3.9.0 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * klaviyo_settings is kept: the public API key (includes/wck-cart-functions.php:209, :301, includes/class-wck-api.php:497)
	 * and the SMS and WhatsApp list settings (includes/wck-consent-functions.php:37-44) share one row.
	 */
	private const KLAVIYO = array(
		'folder'          => 'klaviyo',
		'behaviour'       => self::STAYS_CONFIGURED,
		'settings'        => self::PER_SITE,
		'source'          => 'Klaviyo plugin source, version 3.9.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(),
		'keep_options'    => array(
			'klaviyo_settings', // includes/class-wck-options.php:38 (KLAVIYO_SETTINGS), read at :51.
		),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Facebook for WooCommerce, plugin folder facebook-for-woocommerce (Facebook).
	 *
	 * Source: version 3.7.9 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * The first group is what Connection::disconnect() clears (includes/Handlers/Connection.php:475-494), by the constants of
	 * Connection.php and facebook-commerce.php. The second is the WhatsApp utility connection, which the plugin's own
	 * clear_integration_options() deletes (includes/API/Plugin/WhatsAppSettings/Handler.php:290-302). Not listed: the feed,
	 * upload and external merchant settings IDs, which disconnect() leaves alone.
	 */
	private const FACEBOOK_WOOCOMMERCE = array(
		'folder'          => 'facebook-for-woocommerce',
		'behaviour'       => self::SETUP_SCREEN,
		'settings'        => self::PER_SITE,
		'source'          => 'Facebook for WooCommerce plugin source, version 3.7.9 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'wc_facebook_access_token', // includes/Handlers/Connection.php:58 (OPTION_ACCESS_TOKEN), cleared at :476.
			'wc_facebook_commerce_merchant_settings_id', // Connection.php:72, cleared at :477.
			'wc_facebook_external_business_id', // Connection.php:42, cleared at :478.
			'wc_facebook_commerce_partner_integration_id', // Connection.php:75, cleared at :479.
			'wc_facebook_pixel_id', // facebook-commerce.php:72 (SETTING_FACEBOOK_PIXEL_ID), cleared at Connection.php:480.
			'wc_facebook_product_catalog_id', // facebook-commerce.php:45 (OPTION_PRODUCT_CATALOG_ID), written by update_product_catalog_id() at :2791, called at Connection.php:481.
			'wc_facebook_page_access_token', // facebook-commerce.php:42 (OPTION_PAGE_ACCESS_TOKEN), deleted at Connection.php:482.
			'facebook_config', // facebook-commerce-pixel-event.php:22 (SETTINGS_KEY), deleted at Connection.php:492: the pixel settings.
			'wc_facebook_merchant_access_token', // facebook-commerce.php:213 (DEPRECATED_OPTIONS, constant at :155), deleted at Connection.php:486-488.
			'wc_facebook_system_user_id', // facebook-commerce.php:214 (constant :168).
			'wc_facebook_has_connected_fbe_2', // facebook-commerce.php:215 (constant :188).
			'wc_facebook_has_authorized_pages_read_engagement', // facebook-commerce.php:216 (constant :194).
			'wc_facebook_enable_messenger', // facebook-commerce.php:217 (constant :200).
			'wc_facebook_page_id', // facebook-commerce.php:218 (SETTING_FACEBOOK_PAGE_ID, :69).
			'wc_facebook_business_manager_id', // facebook-commerce.php:219 (constant :158).
			'wc_facebook_ad_account_id', // facebook-commerce.php:220 (constant :161).
			'wc_facebook_profiles', // facebook-commerce.php:221 (constant :177).
			'wc_facebook_installed_features', // facebook-commerce.php:222 (constant :180).
			'wc_facebook_instagram_business_id', // facebook-commerce.php:223.
			'wc_facebook_last_attribute_sync', // facebook-commerce.php:224.
			'wc_facebook_wa_utility_access_token', // includes/Handlers/WhatsAppConnection.php:25, cleared by includes/API/Plugin/WhatsAppSettings/Handler.php:295.
			'wc_facebook_wa_installation_id', // WhatsAppConnection.php:35, Handler.php:296.
			'wc_facebook_wa_business_id', // WhatsAppConnection.php:29, Handler.php:297.
			'wc_facebook_wa_waba_id', // WhatsAppConnection.php:31, Handler.php:298.
			'wc_facebook_wa_phone_number_id', // WhatsAppConnection.php:33, Handler.php:299.
			'wc_facebook_wa_integration_config_id', // WhatsAppConnection.php:37, Handler.php:300.
			'wc_facebook_wa_onboarding_complete', // WhatsAppConnection.php:39, Handler.php:301.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Google for WooCommerce, plugin folder google-listings-and-ads (Automattic).
	 *
	 * Source: version 3.11.0 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * Option names are "gla_" (PluginHelper::get_slug(), src/PluginHelper.php:56-59, Options::prefix_name() at
	 * src/Options/Options.php:209) and the constant of src/Options/OptionsInterface.php. The names are what the plugin's own
	 * disconnect routines delete: src/MerchantCenter/AccountService.php:260-268 (Merchant Center), src/Ads/AccountService.php:324-336
	 * (Ads) and src/API/Site/Controllers/Jetpack/AccountController.php:173-174 (Jetpack). Not listed: plugin_update_pending_jobs
	 * (AccountService.php:270, a job queue, not a connection) and google_connected, which the plugin sets to false and recomputes.
	 */
	private const GOOGLE_LISTINGS_AND_ADS = array(
		'folder'          => 'google-listings-and-ads',
		'behaviour'       => self::SETUP_SCREEN,
		'settings'        => self::PER_SITE,
		'source'          => 'Google for WooCommerce plugin source, version 3.11.0 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'gla_merchant_id', // OptionsInterface.php:45, MerchantCenter/AccountService.php:267.
			'gla_merchant_account_state', // OptionsInterface.php:43, AccountService.php:264.
			'gla_merchant_center', // OptionsInterface.php:44, AccountService.php:265.
			'gla_mapi_data_sources', // OptionsInterface.php:40, AccountService.php:261.
			'gla_mapi_recreated_data_sources', // OptionsInterface.php:41, AccountService.php:262.
			'gla_site_verification', // OptionsInterface.php:51, AccountService.php:266.
			'gla_claimed_url_hash', // OptionsInterface.php:28, AccountService.php:268.
			'gla_contact_info_setup', // OptionsInterface.php:29, AccountService.php:260.
			'gla_mc_setup_completed_at', // OptionsInterface.php:42, AccountService.php:263.
			'gla_ads_id', // OptionsInterface.php:21, Ads/AccountService.php:332.
			'gla_ads_account_ocid', // OptionsInterface.php:16, Ads/AccountService.php:325.
			'gla_ads_account_currency', // OptionsInterface.php:15, Ads/AccountService.php:324.
			'gla_ads_account_state', // OptionsInterface.php:17, Ads/AccountService.php:326.
			'gla_ads_billing_url', // OptionsInterface.php:19, Ads/AccountService.php:327.
			'gla_ads_conversion_action', // OptionsInterface.php:24, Ads/AccountService.php:328.
			'gla_enhanced_conversions_enabled', // OptionsInterface.php:18, Ads/AccountService.php:329.
			'gla_ads_eu_political_declarations_complete', // OptionsInterface.php:25, Ads/AccountService.php:330.
			'gla_ads_has_unclaimed_incentive', // OptionsInterface.php:20, Ads/AccountService.php:331.
			'gla_ads_incentive_applied', // OptionsInterface.php:22, Ads/AccountService.php:333.
			'gla_ads_incentive_apply_error', // OptionsInterface.php:23, Ads/AccountService.php:334.
			'gla_ads_setup_completed_at', // OptionsInterface.php:26, Ads/AccountService.php:335.
			'gla_campaign_convert_status', // OptionsInterface.php:27, Ads/AccountService.php:336.
			'gla_wp_tos_accepted', // OptionsInterface.php:60, Jetpack/AccountController.php:173.
			'gla_jetpack_connected', // OptionsInterface.php:38, Jetpack/AccountController.php:174.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * UpdraftPlus, plugin folder updraftplus (TeamUpdraft).
	 *
	 * Source: version 1.26.16 from downloads.wordpress.org, checked 2026-11-29.
	 *
	 * A staging copy that holds live's remote storage credentials could write into live's remote backups and, through its own
	 * retention, delete them. Remote storage settings are stored as one option per method, "updraft_" and the method ID
	 * (methods/backup-module.php:72, :389), the methods are listed in class-updraftplus.php:18-36. The names below that are only in
	 * UpdraftPlus::get_system_identifiers_list() (class-updraftplus.php:5969-6058, the plugin's own list of reserved option names)
	 * are older flat credential options: no code of this version reads them, an older version stored them.
	 */
	private const UPDRAFTPLUS = array(
		'folder'          => 'updraftplus',
		'behaviour'       => self::NOT_CONNECTED,
		'settings'        => self::PER_SITE,
		'source'          => 'UpdraftPlus plugin source, version 1.26.16 from downloads.wordpress.org, checked 2026-11-29',
		'options'         => array(
			'updraft_dropbox', // class-updraftplus.php:20 (method dropbox), methods/dropbox2.php:15.
			'updraft_s3', // class-updraftplus.php:21.
			'updraft_cloudfiles', // class-updraftplus.php:22.
			'updraft_googledrive', // class-updraftplus.php:23, methods/googledrive.php:1179-1192 (clientid, secret, token).
			'updraft_onedrive', // class-updraftplus.php:24.
			'updraft_ftp', // class-updraftplus.php:25, methods/ftp.php:9-17.
			'updraft_azure', // class-updraftplus.php:26.
			'updraft_sftp', // class-updraftplus.php:27, methods/sftp.php:9-11.
			'updraft_googlecloud', // class-updraftplus.php:28.
			'updraft_backblaze', // class-updraftplus.php:29.
			'updraft_webdav', // class-updraftplus.php:30, methods/webdav.php:8-10.
			'updraft_s3generic', // class-updraftplus.php:31.
			'updraft_pcloud', // class-updraftplus.php:32.
			'updraft_openstack', // class-updraftplus.php:33.
			'updraft_dreamobjects', // class-updraftplus.php:34, methods/dreamobjects.php:336.
			'updraft_dreamhost', // class-updraftplus.php:6035 (reserved name of the older DreamObjects option).
			'updraft_updraftvault', // class-updraftplus.php:19 (method updraftvault) and :6015, its token and email, methods/updraftvault.php:52-68, :200.
			'updraft_googledrive_clientid', // class-updraftplus.php:5988 (older flat option).
			'updraft_googledrive_secret', // class-updraftplus.php:5989.
			'updraft_googledrive_token', // class-updraftplus.php:6011.
			'updraft_dropboxtk_request_token', // class-updraftplus.php:6012.
			'updraft_dropboxtk_access_token', // class-updraftplus.php:6013.
			'updraft_s3generic_login', // class-updraftplus.php:6036.
			'updraft_s3generic_pass', // class-updraftplus.php:6037.
			'updraft_cloudfiles_user', // class-updraftplus.php:6045.
			'updraft_cloudfiles_apikey', // class-updraftplus.php:6046.
			'updraft_s3_login', // class-updraftplus.php:6051.
			'updraft_s3_pass', // class-updraftplus.php:6052.
			'updraft_dreamobjects_login', // class-updraftplus.php:6054.
			'updraft_dreamobjects_pass', // class-updraftplus.php:6055.
			'updraft_ftp_login', // methods/ftp.php:11 and :21 (older flat FTP options, migrated away in May 2014).
			'updraft_ftp_pass', // methods/ftp.php:12 and :19.
			'updraft_central_localkeys', // central/bootstrap.php:155 and :170, class-updraftplus.php:6018: the keys that let UpdraftCentral control this site.
			'updraft_migrator_localkeys', // class-updraftplus.php:6017.
			'updraft_remotesites', // class-updraftplus.php:6016, methods/remotesend.php:391-399: the sites this site sends backups to.
		),
		'keep_options'    => array(),
		'user_meta'       => array(),
		'user_meta_exact' => array(),
	);

	/**
	 * Packages that keep every setting per site, built once per request.
	 *
	 * @var array<string, true>|null
	 */
	private static $per_site = null;

	/**
	 * Option names that hold a managed post's ID, built once per request.
	 *
	 * @var string[]|null
	 */
	private static $managed_posts = null;

	/**
	 * Lowercase option names with their mode, built once per request.
	 *
	 * @var array<string, string>|null
	 */
	private static $modes = null;

	/**
	 * Slugs of the listed plugins, in list order.
	 *
	 * @return string[]
	 */
	public static function slugs(): array {
		return array_keys( self::definitions() );
	}

	/**
	 * One listed plugin.
	 *
	 * @param string $slug Slug from slugs().
	 * @return array{folder: string, behaviour: string, settings: string, source: string, options: string[], keep_options: string[], user_meta: string[], user_meta_exact: string[], managed_posts?: string[]}
	 */
	public static function entry( string $slug ): array {
		return self::definitions()[ $slug ];
	}

	/**
	 * Whether every setting of a package stays on each site.
	 *
	 * @param string $package Package such as "plugins/google-site-kit".
	 */
	public static function keeps_settings_per_site( string $package ): bool {
		if ( null === self::$per_site ) {
			self::$per_site = array();
			foreach ( self::definitions() as $entry ) {
				if ( self::PER_SITE === $entry['settings'] ) {
					self::$per_site[ 'plugins/' . $entry['folder'] ] = true;
				}
			}
		}
		return isset( self::$per_site[ $package ] );
	}

	/**
	 * Every exact option name of every listed plugin, in both modes, as the plugin writes it, without repeats.
	 *
	 * Compare them with is_listed_option(), which ignores case the way MySQL does.
	 *
	 * @return string[]
	 */
	public static function options(): array {
		return array_values( array_unique( array_merge( self::clear_options(), self::keep_options() ) ) );
	}

	/**
	 * The option names the staging disconnector deletes (mode clear), without repeats.
	 *
	 * @return string[]
	 */
	public static function clear_options(): array {
		$names = array();
		foreach ( self::definitions() as $entry ) {
			$names = array_merge( $names, $entry['options'] );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * The option names staging keeps (mode keep), without repeats. A pull or push never copies them either.
	 *
	 * @return string[]
	 */
	public static function keep_options(): array {
		$names = array();
		foreach ( self::definitions() as $entry ) {
			$names = array_merge( $names, $entry['keep_options'] );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * The mode of a listed option name, ignoring case, or null for a name that is not listed.
	 *
	 * @param string $name Option name.
	 * @return string|null "clear", "keep" or null.
	 */
	public static function mode_of( string $name ): ?string {
		if ( null === self::$modes ) {
			self::$modes = array();
			foreach ( self::keep_options() as $listed ) {
				self::$modes[ strtolower( $listed ) ] = self::KEEP;
			}
			foreach ( self::clear_options() as $listed ) {
				self::$modes[ strtolower( $listed ) ] = self::CLEAR;
			}
		}
		return self::$modes[ strtolower( $name ) ] ?? null;
	}

	/**
	 * Whether an option name is listed, in either mode, ignoring case.
	 *
	 * @param string $name Option name.
	 */
	public static function is_listed_option( string $name ): bool {
		return null !== self::mode_of( $name );
	}

	/**
	 * Every option name whose value is the ID of a post its plugin manages itself, without repeats.
	 *
	 * Each site reads the ID from its own option (ManagedPosts). Compare names with is_managed_post_option().
	 *
	 * @return string[]
	 */
	public static function managed_post_options(): array {
		if ( null === self::$managed_posts ) {
			$names = array();
			foreach ( self::definitions() as $entry ) {
				$names = array_merge( $names, $entry['managed_posts'] ?? array() );
			}
			self::$managed_posts = array_values( array_unique( $names ) );
		}
		return self::$managed_posts;
	}

	/**
	 * Whether an option name holds the ID of a post its plugin manages itself, ignoring case the way MySQL does.
	 *
	 * @param string $name Option name.
	 */
	public static function is_managed_post_option( string $name ): bool {
		foreach ( self::managed_post_options() as $listed ) {
			if ( strtolower( $listed ) === strtolower( $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every user meta name of every listed plugin that is stored with the site's table prefix, without the prefix, without repeats.
	 *
	 * @return string[]
	 */
	public static function user_meta(): array {
		$names = array();
		foreach ( self::definitions() as $entry ) {
			$names = array_merge( $names, $entry['user_meta'] );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Every user meta key that a plugin stores exactly as listed, with no site prefix (HubSpot's leadin_email), without repeats.
	 *
	 * @return string[]
	 */
	public static function user_meta_exact(): array {
		$names = array();
		foreach ( self::definitions() as $entry ) {
			$names = array_merge( $names, $entry['user_meta_exact'] );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * The user meta keys as stored: the table prefix of each site then the name, and the keys that carry no prefix.
	 *
	 * @param string[] $prefixes Table prefixes of the sites whose keys are wanted.
	 * @return string[] Exact keys.
	 */
	public static function user_meta_names( array $prefixes ): array {
		$keys = array();
		foreach ( array_unique( $prefixes ) as $prefix ) {
			foreach ( self::user_meta() as $name ) {
				$keys[] = $prefix . $name;
			}
		}
		return array_values( array_unique( array_merge( $keys, self::user_meta_exact() ) ) );
	}

	/**
	 * The listed name behind a stored user meta key, or null when the key is none of them.
	 *
	 * @param string   $key      Stored meta key.
	 * @param string[] $prefixes Table prefixes it may carry.
	 */
	public static function base_user_meta( string $key, array $prefixes ): ?string {
		foreach ( self::user_meta_exact() as $name ) {
			if ( strtolower( $name ) === strtolower( $key ) ) {
				return $name;
			}
		}
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $key, $prefix ) && in_array( substr( $key, strlen( $prefix ) ), self::user_meta(), true ) ) {
				return substr( $key, strlen( $prefix ) );
			}
		}
		return null;
	}

	/**
	 * The listed plugins.
	 *
	 * @return array<string, array{folder: string, behaviour: string, settings: string, source: string, options: string[], keep_options: string[], user_meta: string[], user_meta_exact: string[], managed_posts?: string[]}>
	 */
	private static function definitions(): array {
		return array(
			'site-kit'                => self::SITE_KIT,
			'wildapricot-press'       => self::WILDAPRICOT_PRESS,
			'jetpack'                 => self::JETPACK,
			'woocommerce-payments'    => self::WOOCOMMERCE_PAYMENTS,
			'stripe'                  => self::STRIPE,
			'paypal-payments'         => self::PAYPAL_PAYMENTS,
			'square'                  => self::SQUARE,
			'wp-mail-smtp'            => self::WP_MAIL_SMTP,
			'fluent-smtp'             => self::FLUENT_SMTP,
			'post-smtp'               => self::POST_SMTP,
			'monsterinsights'         => self::MONSTERINSIGHTS,
			'exactmetrics'            => self::EXACTMETRICS,
			'rank-math'               => self::RANK_MATH,
			'akismet'                 => self::AKISMET,
			'mailchimp-woocommerce'   => self::MAILCHIMP_WOOCOMMERCE,
			'mc4wp'                   => self::MC4WP,
			'hubspot'                 => self::HUBSPOT,
			'klaviyo'                 => self::KLAVIYO,
			'facebook-woocommerce'    => self::FACEBOOK_WOOCOMMERCE,
			'google-listings-and-ads' => self::GOOGLE_LISTINGS_AND_ADS,
			'updraftplus'             => self::UPDRAFTPLUS,
		);
	}
}
