<?php
/**
 * What WordPress data is portable.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

use StageBridge\Elementor\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which post types, statuses, taxonomies, metadata keys and options
 * StageBridge synchronizes. Everything else is left untouched.
 *
 * Defaults are conservative and can be widened with filters, except for the
 * hard exclusions: secrets, environment values and internal records are never
 * portable, whatever a filter returns.
 *
 * Lists are read once per instance, so build one policy per sync request.
 */
final class ContentPolicy {

	/**
	 * Option reference kinds.
	 */
	public const REF_NONE  = '';
	public const REF_POST  = 'post';
	public const REF_POSTS = 'post[]';
	public const REF_TERM  = 'term';

	/**
	 * Post types that are always portable when registered.
	 */
	private const CORE_POST_TYPES = array( 'post', 'page', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' );

	/**
	 * Post types other adapters own, or that are internal records. Never handled by the post adapter.
	 */
	private const NEVER_POST_TYPES = array(
		'attachment',
		'nav_menu_item',
		'revision',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'custom_css',
		'wp_global_styles',
		'wp_font_family',
		'wp_font_face',
		// Elementor's template library and kits: the Elementor adapters own the free types, Pro types stay untouched.
		'elementor_library',
		// The Events Calendar's module owns them (EventsCalendar\Module), also where an extension makes them public.
		'tribe_venue',
		'tribe_organizer',
	);

	/**
	 * Transactional post types left to dedicated adapters. Only a filter can opt them in.
	 */
	private const TRANSACTIONAL_POST_TYPES = array(
		'product',
		'product_variation',
		'shop_order',
		'shop_order_refund',
		'shop_order_placehold',
		'shop_coupon',
		'shop_subscription',
		'download',
		'edd_payment',
		'edd_log',
	);

	/**
	 * Statuses of active content.
	 */
	private const POST_STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Statuses that never count as active content.
	 */
	private const NEVER_POST_STATUSES = array( 'auto-draft', 'trash', 'inherit' );

	/**
	 * Taxonomies that are portable although they are not public.
	 */
	private const CORE_TAXONOMIES = array( 'post_format', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category' );

	/**
	 * Taxonomies other adapters own or that are retired.
	 */
	private const NEVER_TAXONOMIES = array( 'nav_menu', 'link_category' );

	/**
	 * Post meta keys that are core data. Keys handled as payload fields are not listed.
	 */
	private const CORE_POST_META = array( '_wp_page_template', 'footnotes' );

	/**
	 * Extra core meta per post type.
	 */
	private const CORE_POST_META_BY_TYPE = array(
		'wp_template'      => array( 'origin', 'is_wp_suggestion' ),
		'wp_template_part' => array( 'origin' ),
		'wp_block'         => array( 'wp_pattern_sync_status' ),
	);

	/**
	 * Meta keys that are local state or are handled as payload fields.
	 */
	private const RESERVED_META = array(
		'_thumbnail_id',
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_trash_meta_comments_status',
		'_wp_desired_post_slug',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_image_alt',
		'_wp_attachment_backup_sizes',
		'_encloseme',
		'_pingme',
	);

	/**
	 * Default portable options and the kind of local ID each holds.
	 */
	private const OPTIONS = array(
		'blogname'                      => self::REF_NONE,
		'blogdescription'               => self::REF_NONE,
		'date_format'                   => self::REF_NONE,
		'time_format'                   => self::REF_NONE,
		'start_of_week'                 => self::REF_NONE,
		'timezone_string'               => self::REF_NONE,
		'gmt_offset'                    => self::REF_NONE,
		'posts_per_page'                => self::REF_NONE,
		'posts_per_rss'                 => self::REF_NONE,
		'rss_use_excerpt'               => self::REF_NONE,
		'show_on_front'                 => self::REF_NONE,
		'page_on_front'                 => self::REF_POST,
		'page_for_posts'                => self::REF_POST,
		'wp_page_for_privacy_policy'    => self::REF_POST,
		'sticky_posts'                  => self::REF_POSTS,
		'default_category'              => self::REF_TERM,
		'default_post_format'           => self::REF_NONE,
		'site_icon'                     => self::REF_POST,
		'site_logo'                     => self::REF_POST,
		'permalink_structure'           => self::REF_NONE,
		'category_base'                 => self::REF_NONE,
		'tag_base'                      => self::REF_NONE,
		'thumbnail_size_w'              => self::REF_NONE,
		'thumbnail_size_h'              => self::REF_NONE,
		'thumbnail_crop'                => self::REF_NONE,
		'medium_size_w'                 => self::REF_NONE,
		'medium_size_h'                 => self::REF_NONE,
		'medium_large_size_w'           => self::REF_NONE,
		'medium_large_size_h'           => self::REF_NONE,
		'large_size_w'                  => self::REF_NONE,
		'large_size_h'                  => self::REF_NONE,
		'image_default_align'           => self::REF_NONE,
		'image_default_link_type'       => self::REF_NONE,
		'image_default_size'            => self::REF_NONE,
		'uploads_use_yearmonth_folders' => self::REF_NONE,
		'default_comment_status'        => self::REF_NONE,
		'default_ping_status'           => self::REF_NONE,
		'default_pingback_flag'         => self::REF_NONE,
		'require_name_email'            => self::REF_NONE,
		'comment_registration'          => self::REF_NONE,
		'close_comments_for_old_posts'  => self::REF_NONE,
		'close_comments_days_old'       => self::REF_NONE,
		'thread_comments'               => self::REF_NONE,
		'thread_comments_depth'         => self::REF_NONE,
		'page_comments'                 => self::REF_NONE,
		'comments_per_page'             => self::REF_NONE,
		'default_comments_page'         => self::REF_NONE,
		'comment_order'                 => self::REF_NONE,
		'comment_moderation'            => self::REF_NONE,
		'comment_previously_approved'   => self::REF_NONE,
		'comment_max_links'             => self::REF_NONE,
		'show_avatars'                  => self::REF_NONE,
		'avatar_rating'                 => self::REF_NONE,
		'avatar_default'                => self::REF_NONE,
	);

	/**
	 * Options that are environment values, secrets, security settings or local state.
	 */
	private const NEVER_OPTIONS = array(
		'siteurl',
		'home',
		'admin_email',
		'new_admin_email',
		'adminhash',
		'blog_public',
		'upload_path',
		'upload_url_path',
		'active_plugins',
		'recently_activated',
		'uninstall_plugins',
		'auto_update_plugins',
		'auto_update_themes',
		'template',
		'stylesheet',
		'current_theme',
		'theme_switched',
		'cron',
		'rewrite_rules',
		'db_version',
		'db_upgraded',
		'initial_db_version',
		'fresh_site',
		'wplang',
		'users_can_register',
		'default_role',
		'mailserver_url',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'recovery_keys',
		'recovery_mode_email_last_sent',
		'can_compress_scripts',
		'https_detection_errors',
	);

	/**
	 * Name parts that mark a secret or credential.
	 */
	private const SECRET_PATTERN = '/(?:^|[_\-])(?:keys?|salts?|secrets?|tokens?|passwords?|passwd|pass|pwd|apikey|api|licen[cs]es?|credentials?|auth|nonce)(?:$|[_\-])/i';

	/**
	 * WordPress core options: the defaults of populate_options() in
	 * wp-admin/includes/schema.php (WordPress 7.1), plus options core adds
	 * later. They never belong to a plugin, whichever code changes them.
	 * Lower case.
	 */
	private const CORE_OPTIONS = array(
		'siteurl',
		'home',
		'blogname',
		'blogdescription',
		'users_can_register',
		'admin_email',
		'start_of_week',
		'use_smilies',
		'require_name_email',
		'comments_notify',
		'posts_per_rss',
		'rss_use_excerpt',
		'mailserver_url',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'default_category',
		'default_comment_status',
		'default_ping_status',
		'default_pingback_flag',
		'posts_per_page',
		'date_format',
		'time_format',
		'links_updated_date_format',
		'comment_moderation',
		'moderation_notify',
		'permalink_structure',
		'rewrite_rules',
		'hack_file',
		'blog_charset',
		'moderation_keys',
		'active_plugins',
		'category_base',
		'ping_sites',
		'comment_max_links',
		'gmt_offset',
		'default_email_category',
		'recently_edited',
		'template',
		'stylesheet',
		'comment_registration',
		'html_type',
		'use_trackback',
		'default_role',
		'db_version',
		'uploads_use_yearmonth_folders',
		'upload_path',
		'blog_public',
		'default_link_category',
		'show_on_front',
		'tag_base',
		'show_avatars',
		'avatar_rating',
		'upload_url_path',
		'thumbnail_size_w',
		'thumbnail_size_h',
		'thumbnail_crop',
		'medium_size_w',
		'medium_size_h',
		'avatar_default',
		'large_size_w',
		'large_size_h',
		'image_default_link_type',
		'image_default_size',
		'image_default_align',
		'close_comments_for_old_posts',
		'close_comments_days_old',
		'thread_comments',
		'thread_comments_depth',
		'page_comments',
		'comments_per_page',
		'default_comments_page',
		'comment_order',
		'sticky_posts',
		'widget_categories',
		'widget_text',
		'widget_rss',
		'uninstall_plugins',
		'timezone_string',
		'page_for_posts',
		'page_on_front',
		'default_post_format',
		'link_manager_enabled',
		'finished_splitting_shared_terms',
		'site_icon',
		'medium_large_size_w',
		'medium_large_size_h',
		'wp_page_for_privacy_policy',
		'show_comments_cookies_opt_in',
		'admin_email_lifespan',
		'disallowed_keys',
		'comment_previously_approved',
		'auto_plugin_theme_update_emails',
		'auto_update_core_dev',
		'auto_update_core_minor',
		'auto_update_core_major',
		'wp_force_deactivated_plugins',
		'wp_attachment_pages_enabled',
		'wp_notes_notify',
		'initial_db_version',
		'cron',
		'wplang',
		'fresh_site',
		'theme_switched',
		'db_upgraded',
		'can_compress_scripts',
		'recovery_keys',
	);

	/**
	 * Elementor's cached remote update info, one option per version
	 * (elementor_pro_remote_info_api_data_4.4.1, elementor_remote_info_api_data_3.30.0): the name before the version.
	 * Update cache, never a plugin setting: not discovered, not compared, not listed.
	 */
	private const UPDATE_CACHE_NAME_PATTERN = '/^elementor_(?:pro_)?remote_info_api_data_/D';

	/**
	 * Exact names, lowercase, of what binds a site to an outside account but is no service connection entry:
	 * Elementor's connect site key, the key of each site's own Elementor connection (docs/later-2.1.0.md,
	 * before listed unticked as a secret looking setting). Never offered in either direction.
	 */
	private const SITE_KEY_NAMES = array( 'elementor_connect_site_key' );

	/**
	 * Exact names, lowercase, of the times The Events Calendar and its add-ons note for their own caches
	 * (Tribe__Cache::set_last_occurrence()): when a post, a setting or the permalinks last changed on this site.
	 */
	private const SITE_CACHE_TIMES = array( 'tribe_last_updated_option', 'tribe_last_save_post', 'tribe_last_generate_rewrite_rules' );

	/**
	 * A queue batch of a WP Background Processing job (the library Elementor and Elementor Pro copy as
	 * core/base/background-process/wp-background-process.php, and many other plugins ship): the option
	 * {identifier}_batch_{key}, where generate_key( 64 ) is substr( identifier . '_batch_' . md5( microtime() . wp_rand() ), 0, 64 ).
	 * The key is lowercase hex: all 32 characters of the md5, or fewer only when the cut makes the whole
	 * name 64 characters long. The identifier is the plugin's prefix and action (elementor_pro_updater).
	 */
	private const BACKGROUND_BATCH_PATTERN = '/^[a-z0-9]+(?:_[a-z0-9]+)*_batch_([0-9a-f]{8,32})$/D';

	/**
	 * Whether an option is a temporary queue batch of a background process (BACKGROUND_BATCH_PATTERN), such as
	 * Elementor Pro's elementor_pro_updater_batch_a96ee655...: the plugin writes and deletes it by itself while the
	 * job runs, so it is internal bookkeeping, never a plugin setting.
	 *
	 * @param string $name Option name.
	 */
	public static function is_background_batch( string $name ): bool {
		if ( 1 !== preg_match( self::BACKGROUND_BATCH_PATTERN, $name, $match ) ) {
			return false;
		}
		$key = strlen( $match[1] );
		return 32 === $key || 64 === strlen( $name );
	}

	/**
	 * Whether an option is one each site keeps for itself, never copied in either direction:
	 * what binds the site to an outside account (ServiceConnections::options(), in both staging modes, compared without regard to case), cached update data
	 * (UPDATE_CACHE_NAME_PATTERN), the queue batches of a background process (is_background_batch()) and the
	 * accounts, licences and API caches a shared licensing SDK writes for any plugin built on it (LicenceSdkOptions),
	 * the site keys of SITE_KEY_NAMES and the cache times of SITE_CACHE_TIMES.
	 *
	 * @param string $name Option name.
	 */
	public static function is_kept_per_site( string $name ): bool {
		return ServiceConnections::is_listed_option( $name ) || in_array( strtolower( $name ), array_merge( self::SITE_KEY_NAMES, self::SITE_CACHE_TIMES ), true ) || 1 === preg_match( self::UPDATE_CACHE_NAME_PATTERN, strtolower( $name ) ) || self::is_background_batch( $name ) || LicenceSdkOptions::is_listed( $name );
	}

	/**
	 * Words of an option name that a plugin keeps for itself, such as a last
	 * run time, a lock, a cache or a counter (docs/internal-changes.md, rule 4).
	 */
	private const INTERNAL_NAME_PATTERN = '/(?:^|_)(?:last_run|lock|timestamp|time|cache|checksum|count|version|notice|dismissed|sync|cron|queue|nonce|expires)(?:$|_)/i';

	/**
	 * Bookkeeping never attributed to a person's save, even in the same request.
	 *
	 * Status records a plugin writes beside a person's save, or through a
	 * route that also carries real settings, so no request rule can tell
	 * them apart (docs/internal-changes.md, rule 7): "checksums" (Starter
	 * Templates' library check), "shown_for" (WooCommerce's record of the surveys it showed),
	 * "tracked_completed" (WooCommerce's list of tasks it reported) and a
	 * name ending in "rest_ok" (SureRank's REST check). Also what a plugin's
	 * own updater writes, by the shape of its note: a name ending in
	 * "plugin_info_before_update" (Simple History's
	 * SimplePluginLogger_plugin_info_before_update) or in "data_upgrading"
	 * (litespeed.data.upgrading). Bare "before_update" and "upgrading" stay
	 * eligible: backup_before_update and disable_upgrading are a person's. The update window in BackgroundRequest keeps
	 * these out on new sites; the names cover staging sites made before it.
	 * Names ending in "db_version" and the like say which upgrade steps this
	 * site's own database went through (All-In-One Security's
	 * aiowpsec_db_version). Carried to the other site, they would make the
	 * plugin skip those steps there. Bare "version" and
	 * "plugin_version" stay eligible: recaptcha_version is a person's choice.
	 */
	private const BOOKKEEPING_NAME_PATTERN = '/(?:^|_)(?:(?:last_run|last_request|lock|timestamp|checksums?|count|total|sync|cron|queue|nonce|expires|tracker|remote_info|api_data|admin_display_messages|cache_validity|shown_for|tracked_completed)(?:$|_)|(?:plugin_info_before_update|data_upgrading|events_pending|last_update_check|updates_available|cloud_summary|conf_version|(?:db|database|schema|data)_version|msg_pin|rest_ok)$)/i';

	/**
	 * When something last happened, at the end of a name: "last" and a past
	 * tense word, optionally with _on, _at, _time or _date (SureRank's
	 * surerank_last_optimized_on, last_checked, last_synced_at). Never names
	 * starting with show_ or display_, which choose what a page displays.
	 */
	private const LAST_EVENT_PATTERN = '/^(?!(?:.*_)?(?:show|display|hide|enable|disable)_last_)(?:.*_)?last_[a-z0-9]+ed(?:_(?:on|at|time|date))?$/i';

	/**
	 * Exact option names whose plugin-maintained state has no safe common word.
	 */
	private const BOOKKEEPING_NAMES = array(
		'astra_sites_settings', // Starter Templates: plugin-maintained template library state.
		'wcpay_account_data', // WooPayments: cached remote account data.
		'wcpay_onboarding_fields_data', // WooPayments: cached remote onboarding fields.
		'e_editor_counter', // Elementor: how often the editor was opened (decided for Daniel on 2026-11-19).
		'rank_math_indexnow_log', // Rank Math: the log of its Instant Indexing submissions, written during a person's post save.
		'wplmi_site_global_update_info', // WP Last Modified Info: when the site last changed, kept by the plugin.
		'elementor_plugins_page_assets_data', // Elementor: cached data for its Plugins screen notice (decided for Daniel on 2026-11-19).
		'rank_math_sitemap_cache_files', // Rank Math: index of its generated sitemap cache files, Helper::option( 'sitemap_cache_files' ) (decided for Daniel on 2026-11-26).
		'elementor_controls_usage', // Elementor: its usage counter (decided for Daniel on 2026-11-26).
		'elementor_pro_setup_panel_promotion_assets_data', // Elementor Pro: cached promotion data (decided for Daniel on 2026-11-26).
		Elementor::PRO_CONDITIONS_OPTION, // Elementor Pro: its display conditions cache, rebuilt on each site from that site's own templates (decided for Daniel on 2026-12-08). The Elementor module also keeps it per site.
	);

	/**
	 * Plugin state no person writes, decided for Daniel on 2026-11-19, at his
	 * request (docs/internal-changes.md, rule 7): LiteSpeed's status records
	 * (litespeed.gui._summary, litespeed.cloud._summary and every other
	 * litespeed.<part>._summary), and lists of dismissed notices: names ending
	 * in the word "notices" that also hold the word dismissed, allowed, seen
	 * or closed (SureForms' allowed_astra_notices). Other names ending in
	 * notices, such as myplugin_hide_admin_notices or shop_email_notices, can
	 * be a person's switch and stay eligible.
	 */
	private const PLUGIN_STATE_PATTERNS = array(
		'/^litespeed\.[A-Za-z0-9_\-]+\._summary$/',
		'/^(?=(?:.*_)?(?:dismissed|allowed|seen|closed)_).+_notices$/i',
	);

	/**
	 * A usage data opt in: a name ending in the words "usage optin"
	 * (bsf_usage_optin, power_coupons_usage_optin, surecookie_usage_optin)
	 * or "allow tracking" (woocommerce_allow_tracking, elementor_allow_tracking).
	 */
	private const CONSENT_NAME_PATTERN = '/^.+_(?:usage_optin|allow_tracking)$/i';

	/**
	 * Keys inside a setting's value that hold a licence code by another name.
	 */
	private const LICENCE_CODE_PATTERN = '/(?:^|_)(?:purchase|activation)_codes?(?:$|_)/i';

	/**
	 * Last words of a licence field that describe the licence rather than
	 * hold it, so license_type, license_status or license_expires stay
	 * ordinary. Kept small on purpose: anything else about a licence is
	 * listed unticked.
	 */
	private const LICENCE_DESCRIPTIONS = array( 'type', 'status', 'state', 'expires', 'expiry', 'expiration', 'url', 'version', 'name' );

	/**
	 * Parts of a key inside a setting's value that mark a credential. The
	 * key is read with camelCase and punctuation turned into underscores.
	 * Compound names such as api_key, auth_token, app_password, license_key,
	 * private_key, client_secret, access_key or webhook_secret match through
	 * their last part. See also the licence rule in is_secret_field().
	 */
	private const SECRET_FIELD_PATTERN = '/(?:^|_)(?:keys?|secrets?|tokens?|passwords?|passwd|pwd|apikey|credentials?|salts?)(?:$|_)/i';

	/**
	 * Strings that clearly are credentials, wherever they stand in a value.
	 * Case sensitive on purpose: these prefixes are written exactly so.
	 */
	private const CREDENTIAL_PATTERN = '/(?<![A-Za-z0-9])(?:(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{16,}|whsec_[A-Za-z0-9+\/=]{16,}|gh[pousr]_[A-Za-z0-9]{30,}|xox[abprs]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16})(?![A-Za-z0-9])|-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----/';

	/**
	 * Cached lists.
	 *
	 * @var array<string, mixed>
	 */
	private $cache = array();

	/**
	 * Says whether Events Manager is active on the other site of the pair (EventPosts), null for no.
	 *
	 * @var (callable(): bool)|null
	 */
	private $pair_has_events_manager;

	/**
	 * Whether a setting of WordPress holds only a number, such as a size or a count, and never the number of an item.
	 *
	 * @param string $name  Option name.
	 * @param string $value Stored value.
	 */
	public static function only_a_number( string $name, string $value ): bool {
		return self::REF_NONE === ( self::OPTIONS[ $name ] ?? null ) && is_numeric( $value );
	}

	/**
	 * Constructor.
	 *
	 * @param (callable(): bool)|null $pair_has_events_manager Says whether Events Manager is active on the other site of the pair. Asked once, when the post types are first read.
	 */
	public function __construct( ?callable $pair_has_events_manager = null ) {
		$this->pair_has_events_manager = $pair_has_events_manager;
	}

	/**
	 * Post types the post adapter synchronizes.
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		if ( ! isset( $this->cache['post_types'] ) ) {
			$types = array_merge( self::CORE_POST_TYPES, array_values( get_post_types( array( 'public' => true ) ) ) );
			$types = array_diff( $types, self::TRANSACTIONAL_POST_TYPES );

			/**
			 * Post types StageBridge synchronizes.
			 *
			 * Attachments, menu items, revisions and other internal types are
			 * always removed afterwards.
			 *
			 * @param string[] $types Post type names.
			 */
			$types = (array) apply_filters( 'stagebridge_portable_post_types', array_values( array_unique( $types ) ) );

			// Event plugin posts stay as they are on each site, whatever a filter returns (EventPosts).
			$this->cache['post_types'] = $this->clean( $types, array_merge( self::NEVER_POST_TYPES, EventPosts::left_out( null !== $this->pair_has_events_manager && ( $this->pair_has_events_manager )() ) ), 'post_type_exists' );
		}
		return $this->cache['post_types'];
	}

	/**
	 * Whether the post adapter handles a post type.
	 *
	 * @param string $post_type Post type.
	 */
	public function is_portable_post_type( string $post_type ): bool {
		return in_array( $post_type, $this->post_types(), true );
	}

	/**
	 * Statuses of active posts. Posts in any other status read as absent.
	 *
	 * @return list<string>
	 */
	public function post_statuses(): array {
		if ( ! isset( $this->cache['post_statuses'] ) ) {
			/**
			 * Post statuses StageBridge treats as active content.
			 *
			 * @param string[] $statuses Status names.
			 */
			$statuses = (array) apply_filters( 'stagebridge_portable_post_statuses', self::POST_STATUSES );

			$this->cache['post_statuses'] = $this->clean( $statuses, self::NEVER_POST_STATUSES );
		}
		return $this->cache['post_statuses'];
	}

	/**
	 * Taxonomies whose terms and relationships StageBridge synchronizes.
	 *
	 * @return list<string>
	 */
	public function taxonomies(): array {
		if ( ! isset( $this->cache['taxonomies'] ) ) {
			$taxonomies = array_merge( self::CORE_TAXONOMIES, array_values( get_taxonomies( array( 'public' => true ) ) ) );

			if ( \StageBridge\WooCommerce\Catalog::active() ) {
				$taxonomies = array_merge( $taxonomies, array( 'product_cat', 'product_tag', 'product_shipping_class' ) );
			}

			/**
			 * Taxonomies StageBridge synchronizes. Menus are always handled separately.
			 *
			 * @param string[] $taxonomies Taxonomy names.
			 */
			$taxonomies = (array) apply_filters( 'stagebridge_portable_taxonomies', array_values( array_unique( $taxonomies ) ) );

			$never = self::NEVER_TAXONOMIES;
			if ( Multilingual::polylang() ) {
				// Polylang's languages and translation groups, whatever a filter says: never synced as terms.
				$never = array_merge( $never, Multilingual::POLYLANG_TAXONOMIES );
			}
			$this->cache['taxonomies'] = $this->clean( $taxonomies, $never, 'taxonomy_exists' );
		}
		return $this->cache['taxonomies'];
	}

	/**
	 * Whether terms of a taxonomy are portable.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function is_portable_taxonomy( string $taxonomy ): bool {
		return in_array( $taxonomy, $this->taxonomies(), true );
	}

	/**
	 * Portable taxonomies registered for a post type, sorted.
	 *
	 * @param string $post_type Post type.
	 * @return list<string>
	 */
	public function taxonomies_for( string $post_type ): array {
		$taxonomies = array_values( array_intersect( get_object_taxonomies( $post_type ), $this->taxonomies() ) );
		sort( $taxonomies, SORT_STRING );
		return $taxonomies;
	}

	/**
	 * Post meta keys StageBridge owns for a post type, sorted. All other keys are left untouched.
	 *
	 * @param string $post_type Post type.
	 * @return list<string>
	 */
	public function post_meta_keys( string $post_type ): array {
		$key = 'post_meta:' . $post_type;
		if ( ! isset( $this->cache[ $key ] ) ) {
			$keys = array_merge( self::CORE_POST_META, self::CORE_POST_META_BY_TYPE[ $post_type ] ?? array() );

			/**
			 * Post meta keys StageBridge synchronizes for a post type.
			 *
			 * Only claim keys whose values are portable: no numeric IDs of
			 * other resources, no secrets and no environment values.
			 *
			 * @param string[] $keys      Meta keys.
			 * @param string   $post_type Post type.
			 */
			$keys = (array) apply_filters( 'stagebridge_portable_post_meta', $keys, $post_type );

			$this->cache[ $key ] = $this->meta_keys( $keys );
		}
		return $this->cache[ $key ];
	}

	/**
	 * Term meta keys StageBridge owns for a taxonomy, sorted. None by default.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>
	 */
	public function term_meta_keys( string $taxonomy ): array {
		$key = 'term_meta:' . $taxonomy;
		if ( ! isset( $this->cache[ $key ] ) ) {
			/**
			 * Term meta keys StageBridge synchronizes for a taxonomy.
			 *
			 * @param string[] $keys     Meta keys.
			 * @param string   $taxonomy Taxonomy.
			 */
			$keys = (array) apply_filters( 'stagebridge_portable_term_meta', array(), $taxonomy );

			$this->cache[ $key ] = $this->meta_keys( $keys );
		}
		return $this->cache[ $key ];
	}

	/**
	 * Portable options and the kind of local ID each holds.
	 *
	 * @return array<string, string>
	 */
	public function options(): array {
		if ( ! isset( $this->cache['options'] ) ) {
			/**
			 * Options StageBridge synchronizes, mapped to the kind of local ID
			 * the value holds: '' for none, 'post', 'post[]' or 'term'.
			 *
			 * Secrets, environment values and security settings are removed
			 * afterwards whatever this filter returns.
			 *
			 * @param array<string, string> $options Option names and reference kinds.
			 */
			$options = (array) apply_filters( 'stagebridge_portable_options', self::OPTIONS );

			$clean = array();
			foreach ( $options as $name => $kind ) {
				$name = (string) $name;
				// A setting a module keeps on each site (Contracts\KeepsLocalSettings) is never portable, whatever filters say.
				if ( ! self::is_excluded_option( $name ) && ! \StageBridge\Modules\ModuleRegistry::keeps_local_setting( $name ) ) {
					$clean[ $name ] = in_array( $kind, array( self::REF_POST, self::REF_POSTS, self::REF_TERM ), true ) ? $kind : self::REF_NONE;
				}
			}
			ksort( $clean, SORT_STRING );

			$this->cache['options'] = $clean;
		}
		return $this->cache['options'];
	}

	/**
	 * Whether an option is portable on this site.
	 *
	 * @param string $name Option name.
	 */
	public function is_portable_option( string $name ): bool {
		return isset( $this->options()[ $name ] );
	}

	/**
	 * Whether an option is excluded no matter what filters say.
	 *
	 * @param string $name Option name.
	 */
	public static function is_excluded_option( string $name ): bool {
		$lower = strtolower( $name );

		return '' === $name
			|| in_array( $lower, self::NEVER_OPTIONS, true )
			|| self::is_secret_name( $name )
			|| 0 === strpos( $lower, 'stagebridge' )
			|| 0 === strpos( $lower, '_transient' )
			|| 0 === strpos( $lower, '_site_transient' )
			|| '_user_roles' === substr( $lower, -11 );
	}

	/**
	 * Whether a name looks like a secret or credential, for example "stripe_api_key".
	 *
	 * @param string $name Option or meta key.
	 */
	public static function is_secret_name( string $name ): bool {
		return 1 === preg_match( self::SECRET_PATTERN, self::words( $name ) );
	}

	/**
	 * Whether a key inside a setting's value names a credential, for example
	 * "api_key", "clientSecret", "password", "license", "license_key",
	 * "purchase_code" or "activation_key". Narrower than the option name
	 * rule: "api", "auth" or "pass" alone (api_url, auth_type, pass_through)
	 * describe configuration, not a secret, and so do licence fields whose
	 * last word only describes the licence (license_type, license_status,
	 * license_expires, license_url).
	 *
	 * @param string $key Array key or property name.
	 */
	public static function is_secret_field( string $key ): bool {
		$words = self::words( $key );
		if ( 1 === preg_match( self::SECRET_FIELD_PATTERN, $words ) || 1 === preg_match( self::LICENCE_CODE_PATTERN, $words ) ) {
			return true;
		}
		// A licence field holds the licence itself (license, license_key,
		// licenseCode, licence_number), unless its last word only describes
		// the licence (license_type, license_status, license_url).
		if ( 1 !== preg_match( '/(?:^|_)licen[cs]e(?:$|_)/i', $words ) ) {
			return false;
		}
		$parts = explode( '_', strtolower( trim( $words, '_' ) ) );
		return ! in_array( (string) end( $parts ), self::LICENCE_DESCRIPTIONS, true );
	}

	/**
	 * Whether an option name looks like something a plugin keeps for itself,
	 * for example "surerank_last_cron_run" or "jetpack_next_sync_time_sync".
	 * Whole words only, camelCase read as separate words: "timezone" or
	 * "countries" do not match.
	 *
	 * @param string $name Option name.
	 */
	public static function is_internal_name( string $name ): bool {
		return 1 === preg_match( self::INTERNAL_NAME_PATTERN, self::words( $name ) );
	}

	/**
	 * Whether a name clearly marks plugin bookkeeping. Whole words only,
	 * including camelCase; queue_size matches the word "queue".
	 *
	 * @param string $name Option name.
	 */
	public static function is_bookkeeping_name( string $name ): bool {
		if ( in_array( $name, self::BOOKKEEPING_NAMES, true )
			|| 1 === preg_match( self::BOOKKEEPING_NAME_PATTERN, self::words( $name ) )
			|| 1 === preg_match( self::LAST_EVENT_PATTERN, self::words( $name ) )
				|| 1 === preg_match( self::PLUGIN_STATE_PATTERNS[0], $name ) ) {
			return true;
		}
		return 1 === preg_match( self::PLUGIN_STATE_PATTERNS[1], self::words( $name ) );
	}

	/**
	 * Whether a setting is a usage data opt in, a person's consent for that
	 * site (decided for Daniel on 2026-11-19, at his request). It is never
	 * copied automatically: the review lists it unticked, as it lists secret
	 * looking settings, so the person decides for the other site.
	 *
	 * @param string $name Option name.
	 */
	public static function is_consent_name( string $name ): bool {
		return 1 === preg_match( self::CONSENT_NAME_PATTERN, self::words( $name ) );
	}

	/**
	 * A name with its word boundaries as underscores: "clientSecret" and
	 * "client-secret" read as "client_Secret" and "client_secret".
	 *
	 * @param string $name Name.
	 */
	private static function words( string $name ): string {
		$name = (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name );
		$name = (string) preg_replace( '/([A-Z]+)([A-Z][a-z])/', '$1_$2', $name );
		return (string) preg_replace( '/[^A-Za-z0-9]+/', '_', $name );
	}

	/**
	 * Whether a plugin or theme setting looks secret, by name or by value
	 * (Daniel, 2026-10-19). A secret setting is listed unticked in the review.
	 *
	 * It is secret when:
	 *
	 * - its option name looks secret (the same name rule as everywhere else,
	 *   camelCase read as separate words), or
	 * - its value, read as WordPress would (a serialized string is unserialized,
	 *   without creating objects), holds at any depth an array key or object
	 *   property that names a credential (see is_secret_field(): for example
	 *   "api_key", "clientSecret" or "password", but not "api_url" or
	 *   "auth_type"), or
	 * - a string in it clearly looks like a credential: a Stripe style key
	 *   (sk_live_, sk_test_, pk_live_, pk_test_, rk_live_, rk_test_), a webhook
	 *   signing secret (whsec_), a GitHub token (ghp_, gho_, ghu_, ghs_, ghr_),
	 *   a Slack token (xoxa-, xoxb-, xoxp-, xoxr-, xoxs-), an AWS access key ID
	 *   (AKIA followed by 16 capitals or digits) or a PEM private key block.
	 *
	 * The value rule is kept narrow so ordinary settings are not flagged:
	 * every prefix needs a long run of key characters after it, and plain
	 * words such as "monkey" or "keyboard" do not match the name rule.
	 * Nesting deeper than 32 levels counts as secret, because it cannot be
	 * checked.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Option value.
	 */
	public static function is_secret_setting( string $name, $value ): bool {
		return self::is_secret_name( $name ) || self::holds_secret( $value, 0 );
	}

	/**
	 * Check literal text, including serialized syntax, for credential strings.
	 *
	 * @param string $value Text to inspect without unserializing it.
	 */
	public static function is_credential_string( string $value ): bool {
		return 1 === preg_match( self::CREDENTIAL_PATTERN, $value );
	}

	/**
	 * Whether a value holds a secret looking key or a credential looking string.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 */
	private static function holds_secret( $value, int $depth ): bool {
		if ( $depth > 32 ) {
			return true;
		}
		if ( is_string( $value ) ) {
			$inner = self::unserialized( $value );
			if ( null !== $inner ) {
				return self::holds_secret( $inner, $depth + 1 );
			}
			return self::is_credential_string( $value );
		}
		if ( is_object( $value ) ) {
			$properties = array();
			foreach ( (array) $value as $property => $inner ) {
				// Private and protected properties are keyed "\0Class\0name".
				$parts                                = explode( "\0", (string) $property );
				$properties[ (string) end( $parts ) ] = $inner;
			}
			$value = $properties;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $inner ) {
			if ( is_string( $key ) && self::is_secret_field( $key ) ) {
				return true;
			}
			if ( self::holds_secret( $inner, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether content a person builds, such as a form, holds a credential: a text that clearly is one, or a
	 * text of some length under a key that names one. Unlike for a setting, an empty entry or an option such as
	 * "password_strength" is part of the form itself, and "key" alone is the name plugins give an entry's ID.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 */
	public static function carries_credential( $value, int $depth = 0 ): bool {
		if ( is_string( $value ) ) {
			return self::is_credential_string( $value );
		}
		foreach ( is_array( $value ) && $depth <= 32 ? $value : array() as $key => $inner ) {
			if ( is_string( $key ) && is_string( $inner ) && 'key' !== $key && strlen( trim( $inner ) ) >= 8 && self::is_secret_field( $key ) ) {
				return true;
			}
			if ( self::carries_credential( $inner, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A serialized string's value, without creating objects, or null when it is not serialized.
	 *
	 * @param string $value String.
	 * @return mixed|null
	 */
	private static function unserialized( string $value ) {
		$value = trim( $value );
		if ( 'b:0;' === $value ) {
			return false;
		}
		if ( 1 !== preg_match( '/^(?:[aO]:\d+:[{"]|s:\d+:"|[bid]:[^;]*;$|N;$)/', $value ) ) {
			return null;
		}
		$out = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- Read only, objects are never created.
		return false === $out ? null : $out;
	}

	/**
	 * Whether an option can never travel as a plugin's or theme's setting.
	 *
	 * WordPress's own settings, the selected portable options (they travel as
	 * settings of the site), StageBridge's data, transients, locks and
	 * widgets stay out. Secrets are not excluded here: plugin settings that
	 * look like secrets are listed unticked in the review instead.
	 *
	 * @param string $name Option name.
	 */
	public static function is_plugin_option_excluded( string $name ): bool {
		$lower = strtolower( $name );
		return '' === $name
			|| in_array( $lower, self::NEVER_OPTIONS, true )
			|| in_array( $lower, self::CORE_OPTIONS, true )
			|| isset( self::OPTIONS[ $lower ] )
			|| 0 === strpos( $lower, 'stagebridge' )
			|| self::is_kept_per_site( $name )
			|| 0 === strpos( $lower, '_' )
			|| 0 === strpos( $lower, 'widget_' )
			|| 0 === strpos( $lower, 'auto_core_update' )
			|| '_user_roles' === substr( $lower, -11 )
			|| '_lock' === substr( $lower, -5 )
			|| in_array( $lower, array( 'sidebars_widgets', 'can_compress_scripts', 'recovery_keys', 'recovery_mode_email_last_sent', 'nonce_key', 'nonce_salt', 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'secure_auth_key', 'secure_auth_salt', 'finished_splitting_shared_terms', 'site_logo', 'theme_mods_' ), true );
	}


	/**
	 * Remove reserved, internal and secret meta keys, then sort.
	 *
	 * @param array<mixed> $keys Candidate keys.
	 * @return list<string>
	 */
	private function meta_keys( array $keys ): array {
		$clean = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			if ( in_array( $key, self::RESERVED_META, true ) || 0 === strpos( $key, '_menu_item_' ) || 0 === strpos( $key, '_stagebridge' ) || self::is_secret_name( $key ) ) {
				continue;
			}
			$clean[] = $key;
		}
		$clean = array_values( array_unique( $clean ) );
		sort( $clean, SORT_STRING );
		return $clean;
	}

	/**
	 * Strings only, without never-portable names, optionally only registered ones.
	 *
	 * @param array<mixed>                  $names  Candidate names.
	 * @param string[]                      $excluded Names that are always removed.
	 * @param (callable(string): bool)|null $exists Registration check.
	 * @return list<string>
	 */
	private function clean( array $names, array $excluded, ?callable $exists = null ): array {
		$clean = array();
		foreach ( $names as $name ) {
			if ( is_string( $name ) && '' !== $name && ! in_array( $name, $excluded, true ) && ( null === $exists || $exists( $name ) ) ) {
				$clean[] = $name;
			}
		}
		return array_values( array_unique( $clean ) );
	}
}
