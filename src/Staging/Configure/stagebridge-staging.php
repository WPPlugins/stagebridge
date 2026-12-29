<?php
/**
 * Plugin Name: StageBridge staging safety
 * Description: Keeps this StageBridge staging site from being indexed, cached, sending email, taking payments, calling webhooks or running live cron jobs.
 * Version:     2.4.1
 * Author:      StageBridge
 * License:     GPL-2.0-or-later
 * Text Domain: stagebridge
 *
 * StageBridge writes this file into the must use plugins of every staging
 * site it creates (section 17.3). It is self contained so it keeps working
 * when the StageBridge plugin is deactivated on staging, and it does nothing
 * unless wp-config.php defines STAGEBRIDGE_STAGING, so a copy that reached a
 * live site by mistake stays inert. File sync never copies it.
 *
 * Settings live in the stagebridge_staging_profile option.
 *
 * @package StageBridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'StageBridge_Staging_Safety_Profile', false ) ) {

	/**
	 * The staging safety profile.
	 */
	final class StageBridge_Staging_Safety_Profile {

		/**
		 * Option holding the settings.
		 */
		const OPTION = 'stagebridge_staging_profile';

		/**
		 * Payment gateway and subscription billing APIs. Never called from staging, by any method.
		 *
		 * Every host below was taken from the gateway's own plugin source or SDK:
		 * Stripe (woocommerce-gateway-stripe, WooPayments), PayPal (WooCommerce
		 * PayPal Payments, PayPal Express Checkout, PayPal for WooCommerce), Square,
		 * Mollie, Braintree (braintree_php Configuration.php: api.braintreegateway.com and
		 * payments.braintree-api.com are its production hosts), Authorize.net, Checkout.com and Klarna
		 * (klarna-payments-for-woocommerce), Razorpay, Paystack, Flutterwave
		 * (rave-payment-forms), Amazon Pay (amazon-pay-api-sdk-php and the WooCommerce
		 * Amazon Pay plugin) and Apple Pay merchant validation (apple-pay-gateway.apple.com
		 * in the Checkout.com plugin). Sandbox hosts are not listed on purpose, so staging
		 * can still test against a gateway's sandbox. A host also blocks its subdomains.
		 */
		const PAYMENT_HOSTS = array(
			'api.stripe.com',
			'connect.stripe.com',
			'files.stripe.com',
			'hooks.stripe.com',
			'api.paypal.com',
			'api-m.paypal.com',
			'api-3t.paypal.com',
			'ipnpb.paypal.com',
			'svcs.paypal.com',
			'payflowpro.paypal.com',
			'api.braintreegateway.com',
			'payments.braintree-api.com',
			'connect.squareup.com',
			'api.squareup.com',
			'api.mollie.com',
			'api.authorize.net',
			'secure.authorize.net',
			'api2.authorize.net',
			'api.checkout.com',
			'checkout-live.adyen.com',
			'api.razorpay.com',
			'api.klarna.com',
			'api-global.klarna.com',
			'api.paystack.co',
			'api.flutterwave.com',
			'pay-api.amazon.com',
			'pay-api.amazon.eu',
			'pay-api.amazon.jp',
			'mws.amazonservices.com',
			'mws-eu.amazonservices.com',
			'mws.amazonservices.jp',
			'apple-pay-gateway.apple.com',
			'api.paddle.com',
			'vendors.paddle.com',
			'api.lemonsqueezy.com',
			'api.gocardless.com',
			'api.recurly.com',
			'api.chargebee.com',
		);

		/**
		 * Payment routes on hosts that serve other things too, so only the route is blocked.
		 *
		 * Host => pattern for the decoded path. public-api.wordpress.com is also Jetpack's
		 * host, and WooPayments sends every request to /wpcom/v2/sites/{id}/wcpay/ or
		 * /wpcom/v2/sites/{id}/transact/ on it (WC_Payments_API_Client::ENDPOINT_BASE,
		 * ENDPOINT_SITE_FRAGMENT, ENDPOINT_REST_BASE and V2_ENDPOINT_REST_BASE). www.paypal.com
		 * is PayPal's website, and /cgi-bin/webscr is where the PayPal plugins post back
		 * instant payment notifications.
		 */
		const PAYMENT_ROUTES = array(
			'public-api.wordpress.com' => '#(^|/)(wcpay|transact)(/|$)#i',
			'www.paypal.com'           => '#^(/[a-z]{2})?/cgi-bin/webscr(/|$)#i',
		);

		/**
		 * Hosts that serve the browser scripts of payment gateways, so their script tags are not printed.
		 * From the same plugin sources as PAYMENT_HOSTS.
		 */
		const PAYMENT_SCRIPT_HOSTS = array(
			'js.stripe.com',
			'www.paypal.com',
			'www.paypalobjects.com',
			'web.squarecdn.com',
			'js.mollie.com',
			'js.braintreegateway.com',
			'js.klarna.com',
			'x.klarnacdn.net',
			'checkout.razorpay.com',
			'js.paystack.co',
			'static-na.payments-amazon.com',
			'static-eu.payments-amazon.com',
			'static-fe.payments-amazon.com',
			'cdn.checkout.com',
			'checkout-web-components.checkout.com',
		);

		/**
		 * Hosts that act as the site's Google account, never called from staging, by any method.
		 *
		 * Taken from the Site Kit by Google source (github.com/google/site-kit-wp, develop):
		 * Google_Proxy PRODUCTION_BASE_URL is sitekit.withgoogle.com and it makes the
		 * proxy calls with wp_remote_request. The module classes use the Google API client
		 * services, whose root URLs are searchconsole (Search_Console), analyticsdata and
		 * analyticsadmin (Analytics_4), tagmanager (Tag_Manager), adsense (AdSense),
		 * pagespeedonline (PageSpeed_Insights), webcontentpublisher (Reader_Revenue_Manager)
		 * and people (OAuth_Client profile), all on googleapis.com. The Google API client's
		 * own OAuth constants are oauth2.googleapis.com for token and revoke and
		 * accounts.google.com for sign in. Not listed on purpose: www.googleapis.com,
		 * fonts.googleapis.com, maps.googleapis.com and fonts.gstatic.com, which pages and
		 * other plugins use without any Google account, so fonts and maps keep working.
		 */
		const GOOGLE_ACCOUNT_HOSTS = array(
			'sitekit.withgoogle.com',
			'searchconsole.googleapis.com',
			'analyticsdata.googleapis.com',
			'analyticsadmin.googleapis.com',
			'tagmanager.googleapis.com',
			'adsense.googleapis.com',
			'pagespeedonline.googleapis.com',
			'webcontentpublisher.googleapis.com',
			'people.googleapis.com',
			'oauth2.googleapis.com',
			'accounts.google.com',
		);

		/**
		 * Production analytics. Scripts are not printed and server side hits are blocked.
		 */
		const ANALYTICS_HOSTS = array(
			'google-analytics.com',
			'analytics.google.com',
			'googletagmanager.com',
			'stats.g.doubleclick.net',
			'connect.facebook.net',
			'static.hotjar.com',
			'script.hotjar.com',
			'plausible.io',
			'cdn.segment.com',
			'api.segment.io',
			'api.mixpanel.com',
			'cdn.mxpnl.com',
			'snap.licdn.com',
			'static.ads-twitter.com',
			'analytics.tiktok.com',
			'bat.bing.com',
			'clarity.ms',
			'stats.wp.com',
			'pixel.wp.com',
		);

		/**
		 * Settings in use.
		 *
		 * @var array<string, mixed>
		 */
		private static $settings = array();

		/**
		 * URL of the wordpress.org update check whose filters are running, empty when none.
		 *
		 * @var string
		 */
		private static $update_check = '';

		/**
		 * Hooks added by register(): hook, callback, priority.
		 *
		 * @var array<int, array{0: string, 1: callable, 2: int}>
		 */
		private static $hooks = array();

		/**
		 * Option name prefix of one time sign in tokens written by the live site.
		 */
		const OPEN_OPTION_PREFIX = 'stagebridge_open_';

		/**
		 * Login action that redeems a sign in token.
		 */
		const OPEN_ACTION = 'stagebridge_open';

		/**
		 * POST field carrying the sign in token.
		 */
		const OPEN_FIELD = 'stagebridge_token';

		/**
		 * Query flag on the staging home URL that marks a sign in request from live.
		 * Login renaming plugins only watch wp-login.php and their own slug, so the
		 * home URL is never answered with a 404 before this plugin sees it.
		 */
		const OPEN_FLAG = 'stagebridge_open';

		/**
		 * Load the settings, ask for HTTP authentication when set, and register every hook.
		 */
		public static function boot(): void {
			self::drop_stale_entries();
			$settings = self::settings();
			$testing  = self::cache_testing( $settings );

			// Before anything else runs: no page cache may keep a copy of staging, unless a person tests caching here.
			if ( ! $testing ) {
				self::no_page_cache();
			}
			if ( ! headers_sent() ) {
				foreach ( self::cache_headers( $testing ) as $name => $value ) {
					header( $name . ': ' . $value );
				}
			}

			if ( ! self::is_cli() && ! self::authorized( $settings, $_SERVER ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Credentials are compared, never stored or printed.
				self::challenge();
			}

			self::register( $settings );
		}

		/**
		 * Start of the names of the rows live leaves about object cache entries of this site (CacheNotes on live).
		 */
		const STALE_PREFIX = 'stagebridge_stale_';

		/**
		 * Drop the object cache entries of this site that a push, or the Undo of one, made old.
		 *
		 * Live writes this site's database directly and lists what it changed in rows of the options table. Each
		 * entry is dropped by its name through this site's own cache, which puts this site's prefix in front. Never a
		 * flush: that can empty a server other sites use too. And nothing at all in a cache that is live's too.
		 */
		public static function drop_stale_entries(): void {
			global $wpdb;
			if ( ! wp_using_ext_object_cache() ) {
				return;
			}
			$after = self::STALE_PREFIX;
			$end   = self::STALE_PREFIX . 'z';
			$other = null;
			$there = null;
			$shown = $wpdb->suppress_errors( true );
			do {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name > %s AND option_name < %s ORDER BY option_name LIMIT 100', $wpdb->options, $after, $end ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past the object cache on purpose.
				$rows = is_array( $rows ) ? $rows : array();
				$more = 100 === count( $rows );
				foreach ( $rows as $row ) {
					$after = (string) $row->option_name;
					$note  = json_decode( (string) $row->option_value, true );
					$note  = is_array( $note ) ? $note : array();
					$live  = (string) ( $note['live'] ?? '' );
					$other = $other ?? self::cache_has_another_address();
					$there = $there ?? self::cache_answers();
					$keys  = $other || ( '' !== $live && false !== wp_cache_get( $live, 'stagebridge_live_cache', true ) ) ? array() : (array) ( $note['keys'] ?? array() );
					foreach ( $keys as $entry ) {
						if ( is_array( $entry ) && is_string( $entry[0] ?? null ) && is_array( $entry[1] ?? null ) ) {
							wp_cache_delete_multiple( array_filter( $entry[1], 'is_string' ), $entry[0] );
						}
					}
					// An open one may still get more. After a minute the request that wrote it is dead, or writes it again.
					if ( $there && ( empty( $note['open'] ) || (int) ( $note['at'] ?? 0 ) < time() - 60 ) ) {
						// Only as it was read: live may have added to it since.
						$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $row->option_name, $row->option_value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Never leaves a cache entry of its own.
					}
				}
			} while ( $more );
			$wpdb->suppress_errors( $shown );
		}

		/**
		 * Whether the cache is there: some are set to go on without a word while their server is away, and then
		 * nothing was dropped and the rows stay for a later request.
		 */
		private static function cache_answers(): bool {
			$now = uniqid( '', true );
			wp_cache_set( 'answers', $now, 'stagebridge_notes', 60 );
			return wp_cache_get( 'answers', 'stagebridge_notes', true ) === $now;
		}

		/**
		 * Whether the cache holds the address of another site, because somebody gave both the same names.
		 *
		 * An entry dropped then comes back with this site's values, its address too, and the other site's visitors
		 * get them. The entry live leaves in its own cache tells it as well, unless Redis dropped it.
		 */
		private static function cache_has_another_address(): bool {
			global $wpdb;
			$cached = wp_cache_get( 'alloptions', 'options', true );
			return is_array( $cached ) && isset( $cached['siteurl'] ) && $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'" ) !== $cached['siteurl']; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compared with the cache.
		}

		/**
		 * The settings as they are in the database.
		 *
		 * Live writes the row directly, so an object cache on staging can still hold an older copy: it is dropped.
		 *
		 * @return array<string, mixed>
		 */
		public static function settings(): array {
			global $wpdb;
			$settings = get_option( self::OPTION );
			if ( wp_using_ext_object_cache() ) {
				$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past the object cache on purpose.
				if ( is_string( $raw ) && maybe_serialize( $settings ) !== $raw ) {
					wp_cache_delete( self::OPTION, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					$settings = get_option( self::OPTION );
				}
			}
			return is_array( $settings ) ? $settings : array();
		}

		/**
		 * Register the hooks for a set of settings.
		 *
		 * @param array<string, mixed> $settings Settings.
		 */
		public static function register( array $settings ): void {
			self::unregister();
			self::$settings = array_merge(
				array(
					'pair_uuid'           => '',
					'live_url'            => '',
					'staging_host'        => '',
					'email'               => 'suppress',
					'email_redirect'      => '',
					'allowed_hosts'       => array(),
					'allowed_live_routes' => array(),
				),
				$settings
			);

			// Discourage indexing, and never cache a page, so a cached copy cannot lose the noindex header.
			// While caching is tested the noindex tag inside each page still goes with the copy.
			$testing = self::cache_testing( self::$settings );
			self::hook( 'pre_option_blog_public', array( __CLASS__, 'not_public' ) );
			if ( ! $testing ) {
				self::hook( 'plugins_loaded', array( __CLASS__, 'no_page_cache' ), 0 );
				self::hook( 'init', array( __CLASS__, 'no_page_cache' ), 0 );
				self::hook( 'send_headers', array( __CLASS__, 'no_page_cache' ), 0 );
			}
			self::hook( 'wp_robots', 'wp_robots_no_robots' );
			self::hook( 'robots_txt', array( __CLASS__, 'robots_txt' ), 99 );
			self::hook( 'wp_headers', array( __CLASS__, 'headers' ) );

			// Email.
			if ( 'redirect' === self::$settings['email'] && is_email( (string) self::$settings['email_redirect'] ) ) {
				self::hook( 'wp_mail', array( __CLASS__, 'redirect_mail' ), 99 );
			} else {
				self::hook( 'pre_wp_mail', array( __CLASS__, 'suppress_mail' ), 99 );
			}

			// Payments, renewals, webhooks and outgoing calls.
			self::hook( 'pre_http_request', array( __CLASS__, 'filter_http' ), 1 );
			self::hook( 'pre_http_request', array( __CLASS__, 'end_update_check' ), PHP_INT_MAX );
			self::hook( 'requests-requests.before_redirect', array( __CLASS__, 'filter_redirect' ), 10, 4 );
			self::hook( 'woocommerce_webhook_should_deliver', '__return_false', 99 );
			self::hook( 'woocommerce_subscriptions_is_duplicate_site', '__return_true', 99 );
			self::hook( 'action_scheduler_allow_async_request_runner', '__return_false', 99 );

			// WooCommerce checkout offers no gateway. Filters only: no WooCommerce setting is changed.
			self::hook( 'woocommerce_available_payment_gateways', array( __CLASS__, 'no_gateways' ), 99 );
			self::hook( 'woocommerce_no_available_payment_methods_message', array( __CLASS__, 'payments_off_message' ), 99 );
			self::hook( 'woocommerce_before_checkout_form', array( __CLASS__, 'checkout_notice' ), 5 );
			self::hook( 'render_block', array( __CLASS__, 'checkout_block_notice' ), 10 );

			// Cron. Cache plugins clean up and preload with it, so it runs while caching is tested.
			if ( ! $testing ) {
				self::hook( 'pre_get_ready_cron_jobs', array( __CLASS__, 'no_cron_jobs' ), 99 );
			}

			// WordPress, plugins and themes never update themselves here: staging would drift from live without anyone asking.
			self::hook( 'automatic_updater_disabled', '__return_true', 99 );

			// Paid plugins that carry the fs_ licence kit keep their licence record here. The kit looks on init at 10,
			// so just before it, after every other place where the site may make this setting itself.
			self::hook( 'init', array( __CLASS__, 'temporary_copy' ), 9 );

			// Analytics and payment scripts.
			self::hook( 'script_loader_tag', array( __CLASS__, 'filter_script' ), 99 );

			// Plugins StageBridge disconnected from their outside services on this site.
			self::hook( 'admin_notices', array( __CLASS__, 'disconnected_notice' ), 10 );

			// Marker.
			self::hook( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 1 );
			self::hook( 'admin_bar_menu', array( __CLASS__, 'quiet_live_badges' ), 9999 );
			self::hook( 'login_message', array( __CLASS__, 'login_message' ) );

			// Signing in from the live site with a one time token.
			// The old wp-login.php address stays for a live site on an older build.
			self::hook( 'login_form_' . self::OPEN_ACTION, array( __CLASS__, 'open_from_live' ) );
			// The new address is the home URL, answered before any plugin (login renamers included) runs its own plugins_loaded hooks.
			self::hook( 'plugins_loaded', array( __CLASS__, 'open_early' ), PHP_INT_MIN );
			self::hook( 'admin_enqueue_scripts', array( __CLASS__, 'marker_style' ) );
			self::hook( 'wp_enqueue_scripts', array( __CLASS__, 'marker_style' ) );
		}

		/**
		 * Tell the fs_ licence kit inside paid plugins that this site is a temporary copy of live.
		 *
		 * Without it the kit tries to register some staging addresses (such as staging.example.com) as a site of
		 * their own. That request is blocked here, the kit then saves an empty record, and the plugin's paid
		 * functions switch off on staging. With it the kit keeps the record that came from live. What it still
		 * sends stays blocked, so nothing changes at the licence service. Kits before 2.5.0 do not know the setting.
		 */
		public static function temporary_copy(): void {
			if ( defined( 'STAGEBRIDGE_STAGING' ) && '' !== (string) STAGEBRIDGE_STAGING && ! defined( 'FS__RESOLVE_CLONE_AS' ) ) {
				define( 'FS__RESOLVE_CLONE_AS', 'temporary_duplicate' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The kit's own name.
			}
		}

		/**
		 * Remove every hook register() added.
		 */
		public static function unregister(): void {
			foreach ( self::$hooks as $hook ) {
				remove_filter( $hook[0], $hook[1], $hook[2] );
			}
			self::$hooks        = array();
			self::$settings     = array();
			self::$update_check = '';
		}

		/**
		 * Whether a request may see the site.
		 *
		 * @param array<string, mixed> $settings Settings.
		 * @param array<string, mixed> $server   Server variables.
		 */
		public static function authorized( array $settings, array $server ): bool {
			$user = isset( $settings['http_auth_user'] ) ? (string) $settings['http_auth_user'] : '';
			$hash = isset( $settings['http_auth_hash'] ) ? (string) $settings['http_auth_hash'] : '';
			if ( '' === $user || '' === $hash ) {
				return true;
			}

			$given_user = isset( $server['PHP_AUTH_USER'] ) ? (string) $server['PHP_AUTH_USER'] : null;
			$given_pass = isset( $server['PHP_AUTH_PW'] ) ? (string) $server['PHP_AUTH_PW'] : null;
			if ( null === $given_user ) {
				$header = '';
				if ( isset( $server['HTTP_AUTHORIZATION'] ) ) {
					$header = (string) $server['HTTP_AUTHORIZATION'];
				} elseif ( isset( $server['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
					$header = (string) $server['REDIRECT_HTTP_AUTHORIZATION'];
				}
				if ( 0 === stripos( $header, 'basic ' ) ) {
					$decoded = base64_decode( substr( $header, 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HTTP basic authentication.
					if ( false !== $decoded && false !== strpos( $decoded, ':' ) ) {
						list( $given_user, $given_pass ) = explode( ':', $decoded, 2 );
					}
				}
			}

			return null !== $given_user && null !== $given_pass && hash_equals( $user, $given_user ) && password_verify( $given_pass, $hash );
		}

		/**
		 * Never public.
		 */
		public static function not_public(): string {
			return '0';
		}

		/**
		 * Disallow every crawler.
		 */
		public static function robots_txt(): string {
			return "User-agent: *\nDisallow: /\n";
		}

		/**
		 * Add the noindex and no cache headers.
		 *
		 * @param array<string, string> $headers Headers.
		 * @return array<string, string>
		 */
		public static function headers( $headers ): array {
			return array_merge( (array) $headers, self::cache_headers( self::cache_testing( self::$settings ) ) );
		}

		/**
		 * Whether a person switched on cache testing for this staging site, in StageBridge's Settings on live.
		 *
		 * Never with a password: a page cache answers before this plugin runs, so it would show pages without asking for it.
		 *
		 * @param array<string, mixed> $settings Settings.
		 */
		public static function cache_testing( array $settings ): bool {
			return ! empty( $settings['cache_testing'] ) && empty( $settings['http_auth_user'] ) && empty( $settings['http_auth_hash'] );
		}

		/**
		 * Headers every staging response carries: noindex, and no copy in any page or browser cache.
		 *
		 * @param bool $testing Whether caching is being tested here, so only noindex is sent.
		 * @return array<string, string>
		 */
		public static function cache_headers( bool $testing = false ): array {
			if ( $testing ) {
				return array( 'X-Robots-Tag' => 'noindex, nofollow' );
			}
			return array(
				'X-Robots-Tag'              => 'noindex, nofollow',
				'X-LiteSpeed-Cache-Control' => 'no-cache',
				'Cache-Control'             => 'no-store, private',
			);
		}

		/**
		 * Tell page cache plugins not to store this request.
		 *
		 * DONOTCACHEPAGE is read by most page cache plugins, and LiteSpeed
		 * Cache also gets its own no cache call, which replaces the cache
		 * header it would send.
		 */
		public static function no_page_cache(): void {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant page cache plugins read.
			}
			do_action( 'litespeed_control_set_nocache', 'StageBridge staging site' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
		}

		/**
		 * Redeem a one time sign in token the live site wrote into this site's options.
		 *
		 * Live stores only the SHA-256 of the token, under a name made from that
		 * hash, with the user ID, the user login, the pair UUID and the expiry.
		 * The row is deleted before anything is checked, so a token works once
		 * whatever happens, and a token only works for that user, on this pair,
		 * before it expires, for a user who may manage options and post
		 * unfiltered HTML here. The token itself is never stored or logged.
		 *
		 * @param mixed     $token     Token as sent by the browser.
		 * @param mixed     $pair_uuid Pair UUID of this staging site.
		 * @param wpdb|null $db        Database holding the options table, this site's when null.
		 * @param string    $table     Options table, this site's when empty.
		 * @param int|null  $now       Current time, now when null.
		 * @return WP_User|WP_Error
		 */
		public static function redeem_token( $token, $pair_uuid, $db = null, $table = '', $now = null ) {
			global $wpdb;
			$db      = $db instanceof wpdb ? $db : $wpdb;
			$table   = '' !== $table ? $table : $db->options;
			$now     = null === $now ? time() : (int) $now;
			$refused = new WP_Error( 'stagebridge_open_refused', __( 'This sign in link is not valid or has expired. Open staging again from the live site.', 'stagebridge' ) );

			if ( ! is_string( $token ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) || ! is_string( $pair_uuid ) || '' === $pair_uuid ) {
				return $refused;
			}

			$hash = hash( 'sha256', $token );
			$name = self::OPEN_OPTION_PREFIX . substr( $hash, 0, 32 );
			$raw  = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past any object cache: live wrote the row directly.
			if ( ! is_string( $raw ) ) {
				return $refused;
			}
			// Single use: only the request that deletes the row may go on.
			if ( 1 !== (int) $db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s', $table, $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Consumes the token.
				return $refused;
			}

			$record = json_decode( $raw, true );
			if ( ! is_array( $record ) || ! is_string( $record['hash'] ?? null ) || ! hash_equals( $record['hash'], $hash ) ) {
				return $refused;
			}
			if ( (int) ( $record['expires'] ?? 0 ) < $now || ! is_string( $record['pair_uuid'] ?? null ) || ! hash_equals( $record['pair_uuid'], $pair_uuid ) ) {
				return $refused;
			}

			$user = get_user_by( 'id', (int) ( $record['user_id'] ?? 0 ) );
			if ( ! $user instanceof WP_User || ! is_string( $record['user_login'] ?? null ) || ! hash_equals( $user->user_login, $record['user_login'] ) ) {
				return $refused;
			}
			if ( ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'unfiltered_html' ) ) {
				return $refused;
			}
			return $user;
		}

		/**
		 * Sign in with a token posted from the live site, then open the dashboard.
		 *
		 * Runs on wp-login.php?action=stagebridge_open. The token comes in the
		 * POST body only, never in the URL, so it stays out of access logs and
		 * browser history.
		 */
		public static function open_from_live(): void {
			self::sign_in_from_request();
			wp_safe_redirect( admin_url() );
			exit;
		}

		/**
		 * Whether this request is a sign in request from live to the home URL.
		 *
		 * @return bool
		 */
		public static function is_open_request(): bool {
			return isset( $_GET[ self::OPEN_FLAG ] ) && '1' === $_GET[ self::OPEN_FLAG ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag only; the one time token in the POST body is the proof.
		}

		/**
		 * Answer a sign in request on the staging home URL before login renaming plugins run.
		 *
		 * Runs first on plugins_loaded. Does nothing for any other request.
		 */
		public static function open_early(): void {
			if ( ! self::is_open_request() ) {
				return;
			}
			self::open_from_live();
		}

		/**
		 * Redeem the token of this request and sign the user in, or refuse with a page.
		 *
		 * The token comes in the POST body only, never in the URL. A GET is refused.
		 */
		private static function sign_in_from_request(): void {
			nocache_headers();
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
			$token  = isset( $_POST[ self::OPEN_FIELD ] ) && is_string( $_POST[ self::OPEN_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::OPEN_FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The one time token is the proof, checked in redeem_token().
			$pair   = defined( 'STAGEBRIDGE_STAGING' ) ? (string) STAGEBRIDGE_STAGING : ( is_string( self::$settings['pair_uuid'] ?? null ) ? self::$settings['pair_uuid'] : '' );

			$user = 'POST' === $method ? self::redeem_token( $token, $pair ) : new WP_Error( 'stagebridge_open_refused', __( 'This sign in link is not valid or has expired. Open staging again from the live site.', 'stagebridge' ) );
			if ( $user instanceof WP_Error ) {
				wp_die( esc_html( $user->get_error_message() ), esc_html__( 'Sign in refused', 'stagebridge' ), array( 'response' => 403 ) );
			}

			wp_set_current_user( $user->ID );
			wp_set_auth_cookie( $user->ID, false, is_ssl() );
			do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, so security plugins see the sign in.
		}

		/**
		 * Pretend email was sent, without sending it.
		 *
		 * @param null|bool $result Short circuit result.
		 * @return mixed
		 */
		public static function suppress_mail( $result ) {
			return null === $result ? true : $result;
		}

		/**
		 * Send every email to one address only, marked as staging.
		 *
		 * @param array<string, mixed> $atts Mail arguments.
		 * @return array<string, mixed>
		 */
		public static function redirect_mail( $atts ): array {
			$atts     = (array) $atts;
			$original = isset( $atts['to'] ) ? implode( ', ', (array) $atts['to'] ) : '';
			$headers  = isset( $atts['headers'] ) ? $atts['headers'] : array();
			$headers  = is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );

			$atts['to']      = (string) self::$settings['email_redirect'];
			$atts['subject'] = sprintf(
				/* translators: 1: original subject, 2: original recipients. */
				__( '[Staging] %1$s (to: %2$s)', 'stagebridge' ),
				isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
				$original
			);
			$atts['headers'] = array_values(
				array_filter(
					$headers,
					static function ( $header ) {
						return 1 !== preg_match( '/^\s*(cc|bcc)\s*:/i', (string) $header );
					}
				)
			);
			return $atts;
		}

		/**
		 * Block payment, Google account and analytics hosts for every method, and outgoing writes such as webhooks.
		 *
		 * This sees only requests made through the WordPress HTTP API, and where they are
		 * sent on to (see filter_redirect()). Reading
		 * (GET and HEAD) other hosts stays possible, so updates and embeds work. Requests to the staging site itself, to hosts in the
		 * allowed_hosts setting and to the live routes in the allowed_live_routes
		 * setting pass. Every other write to live is blocked, also when staging
		 * is a subfolder of the live host.
		 *
		 * The URL WordPress sends decides (see sent_url()), and a URL with no
		 * host left, or a host PHP and Requests could read differently (see
		 * readable_host()), is blocked. When the URL as given differs from it and has a
		 * host of its own, it must pass too, so a URL blocked before the filter
		 * read the sent URL stays blocked.
		 *
		 * @param mixed                $pre  Short circuit value.
		 * @param array<string, mixed> $args Request arguments.
		 * @param string               $url  URL.
		 * @return mixed
		 */
		public static function filter_http( $pre, $args, $url ) {
			if ( false !== $pre ) {
				return $pre;
			}
			$given   = (string) $url;
			$sent    = self::sent_url( $given );
			$verdict = self::judge( $args, $sent );
			if ( ! is_wp_error( $verdict ) && $given !== $sent && '' !== self::host( $given ) ) {
				$as_given = self::judge( $args, $given );
				$verdict  = is_wp_error( $as_given ) ? $as_given : $verdict;
			}
			if ( is_wp_error( $verdict ) ) {
				return $verdict;
			}
			if ( 'update_check' === $verdict ) {
				// A host may answer it through its own proxy, from inside this filter chain: see is_proxied_check().
				self::$update_check = $sent;
			}
			return $pre;
		}

		/**
		 * Judge the address a request is sent on to, as filter_http() judged the first one.
		 *
		 * WordPress follows redirects without asking the filters again. A read may still go anywhere but to the
		 * blocked services. A write may only be sent on to where staging may write. WordPress turns the thrown
		 * error into its usual WP_Error.
		 *
		 * @param mixed $location Address of the next request.
		 * @param mixed $headers  Request headers, not used.
		 * @param mixed $data     Request data, not used.
		 * @param mixed $options  Request options, with the method of the next request.
		 * @throws \WpOrg\Requests\Exception When the address is blocked.
		 */
		public static function filter_redirect( $location, $headers = array(), $data = array(), $options = array() ): void {
			unset( $headers, $data );
			$method  = is_array( $options ) && isset( $options['type'] ) ? (string) $options['type'] : 'GET';
			$verdict = self::judge( array( 'method' => $method ), (string) $location );
			if ( is_wp_error( $verdict ) ) {
				$host    = self::host( (string) $location );
				$message = $verdict->get_error_message();
				if ( '' !== $host ) {
					/* translators: %s: host name. */
					$message = sprintf( __( 'This request was sent on to %s, which the staging site does not contact. On the live site it would go on.', 'stagebridge' ), $host );
				}
				throw new \WpOrg\Requests\Exception( esc_html( $message ), 'stagebridge_staging_blocked' );
			}
		}

		/**
		 * Judge one URL for filter_http(), without changing anything.
		 *
		 * @param array<string, mixed> $args Request arguments.
		 * @param string               $url  URL.
		 * @return WP_Error|string The error when it is blocked, "update_check" when it passes as one of WordPress's update checks, an empty string when it passes otherwise.
		 */
		private static function judge( $args, string $url ) {
			$host = self::host( $url );
			if ( '' === $host || ! self::readable_host( $url ) ) {
				return self::blocked( '' );
			}

			if ( self::matches( $host, array_merge( self::PAYMENT_HOSTS, self::GOOGLE_ACCOUNT_HOSTS, self::ANALYTICS_HOSTS ) ) || self::is_payment_route( $host, $url ) ) {
				return self::blocked( $host );
			}

			$method = strtoupper( isset( $args['method'] ) ? (string) $args['method'] : 'GET' );
			if ( 'GET' === $method || 'HEAD' === $method ) {
				return '';
			}

			if ( self::is_live_route( $host, $url ) ) {
				return '';
			}
			if ( self::is_update_check( $host, $url ) ) {
				return 'update_check';
			}
			if ( self::is_proxied_check( $url ) ) {
				return '';
			}

			$live    = self::without_www( self::host( (string) self::$settings['live_url'] ) );
			$allowed = array();
			foreach ( (array) self::$settings['allowed_hosts'] as $name ) {
				// A name that only holds live, such as example.net for shop.example.net, does not open live.
				if ( self::without_www( $host ) !== $live || strtolower( (string) $name ) === $host ) {
					$allowed[] = $name;
				}
			}
			if ( ! self::on_live_path( $host, $url ) ) {
				foreach ( array( (string) self::$settings['staging_host'], (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) as $own ) {
					$own = strtolower( $own );
					// Where live has staging's host or one below it, what belongs to live's host is live's and not staging's.
					if ( $own === $host || ! self::matches( $live, array( self::without_www( $own ) ) ) || ! self::matches( $host, array( $live ) ) ) {
						$allowed[] = $own;
					}
				}
			}
			if ( self::matches( $host, array_filter( array_map( 'strval', $allowed ) ) ) ) {
				return '';
			}
			return self::blocked( $host );
		}

		/**
		 * Lowercase host of a URL without trailing dots, empty when it has none.
		 *
		 * @param string $url URL.
		 */
		private static function host( string $url ): string {
			return rtrim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '.' );
		}

		/**
		 * A host without a leading "www.", as example.net and www.example.net are nearly always one site.
		 *
		 * @param string $host Host.
		 */
		private static function without_www( string $host ): string {
			return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		}

		/**
		 * Whether PHP and the Requests library WordPress sends with read the same host in a URL.
		 *
		 * PHP's parse_url() takes the port after the last colon of the host and
		 * port, and Requests (WpOrg\Requests\Iri) after the first. Requests also decodes
		 * or encodes characters in the host that PHP keeps as written. So in
		 * "https://api.stripe.com:x.staging.example.net:443/" PHP reads a
		 * subdomain of staging and Requests connects to api.stripe.com, and
		 * "https://%61pi.stripe.com/" is api.stripe.com to Requests only. Both
		 * read alike a host of letters, digits, dots, hyphens and underscores (bucket
		 * and service names use them), where a letter
		 * may be Unicode (Requests sends that name in punycode), or an IPv6
		 * address in brackets, with at most a port of digits after it. The
		 * authority is found as Requests finds it, and its host and port follow
		 * its last "@" for both.
		 *
		 * @param string $url URL.
		 */
		private static function readable_host( string $url ): bool {
			if ( 1 !== preg_match( '#^(?:[^:/?\#]+:)?//([^/?\#]*)#', trim( $url, "\x20\x09\x0A\x0C\x0D" ), $authority ) ) {
				return false;
			}
			$at       = strrpos( $authority[1], '@' );
			$hostport = false === $at ? $authority[1] : substr( $authority[1], $at + 1 );
			if ( 1 !== preg_match( '/^([a-z0-9._\-\p{L}\p{M}\p{N}]+|\[[0-9a-f:.]+\])(?::[0-9]*)?$/iDu', $hostport, $parts ) ) {
				return false;
			}
			// Requests cannot read an address in brackets that is no IPv6 address, and fails without a WordPress error.
			if ( '[' === $parts[1][0] && false === filter_var( substr( $parts[1], 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return false;
			}
			return strtolower( $parts[1] ) === strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		}

		/**
		 * The URL WordPress sends for the URL a request was made with.
		 *
		 * WP_Http::request() runs the pre_http_request filters on the URL as
		 * given, and only afterwards cleans it with wp_kses_bad_protocol() and
		 * the protocols http, https and ssl before it sends it. That drops
		 * leading spaces, tabs and control characters and reads "&colon;",
		 * "&#58;" or "&#x3a;" as a colon, so " https://host/" or
		 * "https&colon;//host/", where PHP finds no host, go to that host. This
		 * cleans the URL the same way, so the filter judges what is sent. With
		 * reject_unsafe_urls, wp_http_validate_url() runs first and either refuses
		 * the URL, so nothing is sent, or returns it with only the letter case of
		 * its scheme changed, which cleans to the same URL.
		 *
		 * @param mixed $url URL the request was made with.
		 */
		private static function sent_url( $url ): string {
			$url = (string) $url;
			if ( '' !== $url && function_exists( 'wp_kses_bad_protocol' ) ) {
				$url = (string) wp_kses_bad_protocol( $url, array( 'http', 'https', 'ssl' ) );
			}
			return $url;
		}

		/**
		 * Whether a request goes to a payment route on a host that serves other things too.
		 *
		 * The path is compared as sent and decoded until it stops changing, with
		 * path parameters cut off and repeated slashes collapsed, and a rest_route or
		 * path query value is checked too, so encoding does not hide a route.
		 *
		 * @param string $host Lowercase host of the request.
		 * @param string $url  URL of the request.
		 */
		private static function is_payment_route( $host, $url ): bool {
			if ( ! isset( self::PAYMENT_ROUTES[ $host ] ) ) {
				return false;
			}
			$pattern = self::PAYMENT_ROUTES[ $host ];
			$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
			$decoded = $path;
			for ( $i = 0; $i < 10; $i++ ) {
				$next = rawurldecode( $decoded );
				if ( $next === $decoded ) {
					break;
				}
				$decoded = $next;
			}
			$candidates = array( self::route_path( $path ), self::route_path( $decoded ) );

			// A route can also travel in the query, as rest_route or path.
			$query = array();
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			foreach ( array( 'rest_route', 'path' ) as $key ) {
				if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) ) {
					$candidates[] = self::route_path( $query[ $key ] );
				}
			}
			foreach ( $candidates as $candidate ) {
				if ( 1 === preg_match( $pattern, $candidate ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * A path with backslashes read as slashes, ";..." path parameters cut off each segment and repeated slashes collapsed.
		 *
		 * @param string $path Path.
		 */
		private static function route_path( $path ): string {
			$segments = explode( '/', str_replace( '\\', '/', $path ) );
			foreach ( $segments as $i => $segment ) {
				$cut = strpos( $segment, ';' );
				if ( false !== $cut ) {
					$segments[ $i ] = substr( $segment, 0, $cut );
				}
			}
			return (string) preg_replace( '#/+#', '/', implode( '/', $segments ) );
		}

		/**
		 * Whether a request is a host's proxy for the update check being handled right now.
		 *
		 * Some hosts, Hostinger for one, answer WordPress's update check on api.wordpress.org
		 * with a POST to the very same path on their own proxy host, made from inside the
		 * pre_http_request filters of that check. Only that exact path passes, and only until
		 * the filters of the check end.
		 *
		 * @param string $url URL of the request.
		 */
		private static function is_proxied_check( $url ): bool {
			if ( '' === self::$update_check ) {
				return false;
			}
			$parts  = wp_parse_url( $url );
			$scheme = strtolower( isset( $parts['scheme'] ) ? (string) $parts['scheme'] : '' );
			$path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';
			if ( ( 'https' !== $scheme && 'http' !== $scheme ) || false !== strpos( $path, '%' ) || false !== strpos( $path, '/.' ) || false !== strpos( $path, '\\' ) ) {
				return false;
			}
			return (string) wp_parse_url( self::$update_check, PHP_URL_PATH ) === $path;
		}

		/**
		 * End the update check window once every pre_http_request filter of that check has run.
		 *
		 * The window holds the URL WordPress sends, so the URL is compared the same way.
		 *
		 * @param mixed                $pre  Short circuit value, returned unchanged.
		 * @param array<string, mixed> $args Request arguments.
		 * @param string               $url  URL.
		 * @return mixed
		 */
		public static function end_update_check( $pre, $args, $url ) {
			unset( $args );
			if ( '' !== self::$update_check && self::sent_url( $url ) === self::$update_check ) {
				self::$update_check = '';
			}
			return $pre;
		}

		/**
		 * Whether a request is one of WordPress's own update checks on wordpress.org.
		 *
		 * WordPress asks for plugin, theme, core and translation updates with a POST,
		 * so these few addresses pass and staging updates the normal way. Nothing
		 * else on wordpress.org does. Encoded characters and dot segments never match.
		 *
		 * @param string $host Lowercase host of the request.
		 * @param string $url  URL of the request.
		 */
		private static function is_update_check( $host, $url ): bool {
			if ( 'api.wordpress.org' !== $host ) {
				return false;
			}
			$parts  = wp_parse_url( $url );
			$scheme = strtolower( isset( $parts['scheme'] ) ? (string) $parts['scheme'] : '' );
			$path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';
			if ( ( 'https' !== $scheme && 'http' !== $scheme ) || false !== strpos( $path, '%' ) || false !== strpos( $path, '/.' ) || false !== strpos( $path, '\\' ) ) {
				return false;
			}
			foreach ( array( '/plugins/update-check/', '/themes/update-check/', '/core/version-check/', '/translations/' ) as $prefix ) {
				if ( 0 === strpos( $path, $prefix ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a request goes to one of the live routes staging may call.
		 *
		 * The host must be live's own host, the scheme http or https, and the
		 * REST route must start with one of the allowed prefixes, in the pretty
		 * form (wp-json) or the rest_route query form. Dot segments and encoded
		 * separators never match.
		 *
		 * @param string $host Lowercase host of the request.
		 * @param string $url  URL of the request.
		 */
		private static function is_live_route( $host, $url ): bool {
			$prefixes = array_filter( array_map( 'strval', (array) self::$settings['allowed_live_routes'] ) );
			$live     = wp_parse_url( (string) self::$settings['live_url'] );
			$parts    = wp_parse_url( $url );
			if ( array() === $prefixes || ! is_array( $live ) || ! is_array( $parts ) || strtolower( (string) ( $live['host'] ?? '' ) ) !== $host || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return false;
			}
			if ( ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
				return false;
			}
			$base = rtrim( (string) ( $live['path'] ?? '' ), '/' );
			$path = (string) ( $parts['path'] ?? '' );
			if ( '' !== $base && 0 !== strpos( $path . '/', $base . '/' ) ) {
				return false;
			}
			$rest = substr( $path, strlen( $base ) );
			if ( 0 === strpos( $rest, '/index.php' ) ) {
				$rest = substr( $rest, strlen( '/index.php' ) );
			}

			$route = '';
			if ( 0 === strpos( $rest, '/wp-json/' ) ) {
				$route = substr( $rest, strlen( '/wp-json/' ) );
			} elseif ( in_array( $rest, array( '', '/' ), true ) && isset( $parts['query'] ) ) {
				$query = array();
				parse_str( (string) $parts['query'], $query );
				$route = isset( $query['rest_route'] ) && is_string( $query['rest_route'] ) ? ltrim( $query['rest_route'], '/' ) : '';
			}
			$route = rawurldecode( $route );
			if ( '' === $route || 1 === preg_match( '#(^|/)\.\.?(/|$)|//|\\\\|[\x00-\x1f]#', $route ) ) {
				return false;
			}
			foreach ( $prefixes as $prefix ) {
				$prefix = rtrim( $prefix, '/' ) . '/';
				if ( 0 === strpos( $route, $prefix ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a request goes to live's part of a host that staging shares with live.
		 *
		 * With staging in a subfolder of the live host, the host alone does not
		 * tell staging from live, so only the staging folder counts as staging.
		 *
		 * @param string $host Lowercase host of the request.
		 * @param string $url  URL of the request.
		 */
		private static function on_live_path( $host, $url ): bool {
			$live_host = self::without_www( self::host( (string) self::$settings['live_url'] ) );
			if ( '' === $live_host || self::without_www( $host ) !== $live_host ) {
				return false;
			}
			$base = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
			if ( '' === $base ) {
				return false;
			}
			$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) . '/';
			return 0 !== strpos( $path, '/' . $base . '/' ) || false !== strpos( $path, '/../' );
		}

		/**
		 * No cron job is ever due.
		 *
		 * @return array<mixed>
		 */
		public static function no_cron_jobs(): array {
			return array();
		}

		/**
		 * Drop script tags that load production analytics or a payment gateway's browser script.
		 *
		 * This covers scripts WordPress prints from its script queue. A script
		 * written straight into a page or template is not seen.
		 *
		 * @param string $tag    Script tag.
		 * @param string $handle Handle.
		 * @param string $src    Source URL.
		 */
		public static function filter_script( $tag, $handle = '', $src = '' ): string {
			$host = rtrim( strtolower( (string) wp_parse_url( (string) $src, PHP_URL_HOST ) ), '.' );
			return '' !== $host && self::matches( $host, array_merge( self::ANALYTICS_HOSTS, self::PAYMENT_HOSTS, self::PAYMENT_SCRIPT_HOSTS ) ) ? '' : (string) $tag;
		}

		/**
		 * Offer WooCommerce checkout no payment gateway.
		 *
		 * Only the list of gateways that may take a payment is emptied, on the
		 * public site and for requests from the checkout. The WooCommerce screens in
		 * the dashboard still list every gateway and its settings. Nothing is saved.
		 *
		 * @param mixed $gateways Available gateways.
		 * @return mixed
		 */
		public static function no_gateways( $gateways ) {
			if ( is_admin() && ! wp_doing_ajax() ) {
				return $gateways;
			}
			return array();
		}

		/**
		 * The words checkout shows where the gateways would be.
		 */
		public static function payments_off_message(): string {
			return self::payments_off_text();
		}

		/**
		 * Say above the classic checkout form that payments are off.
		 */
		public static function checkout_notice(): void {
			if ( function_exists( 'wc_print_notice' ) ) {
				wc_print_notice( self::payments_off_text(), 'notice' );
				return;
			}
			echo '<div class="woocommerce-info" role="status">' . esc_html( self::payments_off_text() ) . '</div>';
		}

		/**
		 * Say above the checkout block that payments are off.
		 *
		 * @param mixed $content Block HTML.
		 * @param mixed $block   Parsed block.
		 * @return mixed
		 */
		public static function checkout_block_notice( $content, $block = array() ) {
			if ( ! is_array( $block ) || ! isset( $block['blockName'] ) || 'woocommerce/checkout' !== $block['blockName'] || ! is_string( $content ) ) {
				return $content;
			}
			return '<div class="woocommerce-info" role="status">' . esc_html( self::payments_off_text() ) . '</div>' . $content;
		}

		/**
		 * The checkout notice text.
		 */
		private static function payments_off_text(): string {
			return __( 'Payments are switched off on this staging site.', 'stagebridge' );
		}

		/**
		 * The translated display name of a plugin the registry lists, by its registry slug.
		 *
		 * @param string $slug Registry slug (ServiceConnections::slugs()).
		 */
		private static function connection_name( string $slug ): string {
			switch ( $slug ) {
				case 'site-kit':
					return __( 'Site Kit by Google', 'stagebridge' );
				case 'wildapricot-press':
					return __( 'WildApricot Press', 'stagebridge' );
				case 'jetpack':
					return __( 'Jetpack', 'stagebridge' );
				case 'woocommerce-payments':
					return __( 'WooPayments', 'stagebridge' );
				case 'stripe':
					return __( 'WooCommerce Stripe Gateway', 'stagebridge' );
				case 'paypal-payments':
					return __( 'WooCommerce PayPal Payments', 'stagebridge' );
				case 'square':
					return __( 'Square for WooCommerce', 'stagebridge' );
				case 'wp-mail-smtp':
					return __( 'WP Mail SMTP', 'stagebridge' );
				case 'fluent-smtp':
					return __( 'FluentSMTP', 'stagebridge' );
				case 'post-smtp':
					return __( 'Post SMTP', 'stagebridge' );
				case 'monsterinsights':
					return __( 'MonsterInsights', 'stagebridge' );
				case 'exactmetrics':
					return __( 'ExactMetrics', 'stagebridge' );
				case 'rank-math':
					return __( 'Rank Math SEO', 'stagebridge' );
				case 'akismet':
					return __( 'Akismet', 'stagebridge' );
				case 'mailchimp-woocommerce':
					return __( 'Mailchimp for WooCommerce', 'stagebridge' );
				case 'mc4wp':
					return __( 'Mailchimp for WordPress', 'stagebridge' );
				case 'hubspot':
					return __( 'HubSpot', 'stagebridge' );
				case 'klaviyo':
					return __( 'Klaviyo', 'stagebridge' );
				case 'facebook-woocommerce':
					return __( 'Facebook for WooCommerce', 'stagebridge' );
				case 'google-listings-and-ads':
					return __( 'Google for WooCommerce', 'stagebridge' );
				case 'updraftplus':
					return __( 'UpdraftPlus', 'stagebridge' );
			}
			return '';
		}

		/**
		 * Say, on the dashboard and the plugins screen, which plugins were disconnected from their outside service here.
		 *
		 * One notice lists them all by name. The plugins stay active. The record in the profile holds names only.
		 */
		public static function disconnected_notice(): void {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen instanceof WP_Screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$record = isset( self::$settings['service_connections'] ) && is_array( self::$settings['service_connections'] ) ? self::$settings['service_connections'] : array();
			$names  = array();
			foreach ( array_keys( $record ) as $slug ) {
				$name = self::connection_name( (string) $slug );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			if ( array() === $names ) {
				return;
			}
			$message = sprintf(
				/* translators: %s: plugin names as a list, such as "Site Kit by Google and Akismet". */
				_n( '%s was disconnected on staging so it cannot act as your live site.', '%s were disconnected on staging so they cannot act as your live site.', count( $names ), 'stagebridge' ),
				wp_sprintf( '%l', $names )
			);
			if ( isset( $record['site-kit'] ) ) {
				// Staging blocks Google account hosts, so Site Kit reports a failed service connection here (google_sk_service_connection_fail).
				$message .= ' ' . __( 'Google services used by Site Kit are blocked on staging on purpose, so Site Kit may report a connection error here.', 'stagebridge' );
			}
			echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
		}

		/**
		 * Show a staging marker in the toolbar.
		 *
		 * @param WP_Admin_Bar $bar Toolbar.
		 */
		public static function admin_bar( $bar ): void {
			$node = array(
				'id'    => 'stagebridge-staging',
				'title' => esc_html__( 'You’re on staging', 'stagebridge' ),
				'meta'  => array(
					'class' => 'stagebridge-staging-marker',
					'title' => esc_attr__( 'This is a StageBridge staging site. Email, payment calls, webhooks and cron are switched off.', 'stagebridge' ),
				),
			);
			if ( class_exists( \StageBridge\Admin\Access::class ) && \StageBridge\Admin\Access::can_manage() ) {
				$node['href'] = esc_url( admin_url( 'admin.php?page=' . \StageBridge\Admin\Admin::PAGE_HOME ) );
			}
			$bar->add_node( $node );
		}

		/**
		 * Remove toolbar badges of other plugins that call this copy live.
		 *
		 * WooCommerce shows its site visibility, "Live", next to the site name.
		 * On staging that contradicts the staging marker and widens the toolbar
		 * until it wraps.
		 *
		 * @param WP_Admin_Bar $bar Toolbar.
		 */
		public static function quiet_live_badges( $bar ): void {
			$bar->remove_node( 'woocommerce-site-visibility-badge' );
		}

		/**
		 * Say on the login screen that this is staging.
		 *
		 * @param string $message Message.
		 */
		public static function login_message( $message ): string {
			return (string) $message . '<p class="message">' . esc_html__( 'Staging site. Changes here reach the live site only when you pull them into live.', 'stagebridge' ) . '</p>';
		}

		/**
		 * Colour the marker.
		 */
		public static function marker_style(): void {
			if ( is_admin_bar_showing() ) {
				wp_add_inline_style( 'admin-bar', '#wpadminbar .stagebridge-staging-marker > .ab-item{background:#b32d2e;color:#fff;font-weight:600}' );
			}
		}

		/**
		 * Add and remember one hook.
		 *
		 * @param string   $hook     Hook.
		 * @param callable $callback Callback.
		 * @param int      $priority Priority.
		 * @param int      $args     Arguments the callback takes.
		 */
		private static function hook( $hook, $callback, $priority = 10, $args = 3 ): void {
			add_filter( $hook, $callback, $priority, $args );
			self::$hooks[] = array( $hook, $callback, $priority );
		}

		/**
		 * Whether a host is one of a list, or a subdomain of one.
		 *
		 * @param string   $host  Host.
		 * @param string[] $hosts List.
		 */
		private static function matches( $host, array $hosts ): bool {
			foreach ( $hosts as $candidate ) {
				$candidate = strtolower( $candidate );
				if ( $host === $candidate || substr( $host, -strlen( '.' . $candidate ) ) === '.' . $candidate ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Error for a blocked request.
		 *
		 * @param string $host Host, empty for a URL without one that PHP and Requests read alike.
		 */
		private static function blocked( $host ): WP_Error {
			if ( '' === $host ) {
				return new WP_Error( 'stagebridge_staging_blocked', __( 'The staging site does not send a request to an address without a valid host name.', 'stagebridge' ) );
			}
			/* translators: %s: host name. */
			return new WP_Error( 'stagebridge_staging_blocked', sprintf( __( 'The staging site does not contact %s.', 'stagebridge' ), $host ) );
		}

		/**
		 * Whether this is a command line request.
		 */
		private static function is_cli(): bool {
			return ( defined( 'WP_CLI' ) && WP_CLI ) || 'cli' === PHP_SAPI;
		}

		/**
		 * Ask for credentials and stop.
		 */
		private static function challenge(): void {
			header( 'WWW-Authenticate: Basic realm="Staging", charset="UTF-8"' );
			status_header( 401 );
			nocache_headers();
			echo esc_html__( 'This staging site needs a user name and password.', 'stagebridge' );
			exit;
		}
	}
}

if ( defined( 'STAGEBRIDGE_STAGING' ) && '' !== (string) STAGEBRIDGE_STAGING ) {
	StageBridge_Staging_Safety_Profile::boot();
}
