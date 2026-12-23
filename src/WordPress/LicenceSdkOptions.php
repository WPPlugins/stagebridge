<?php
/**
 * Options a shared licensing SDK writes, which each site keeps whole.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Option names that every plugin built on one widely used licensing and updates SDK shares (prefix "fs_",
 * or "fs_dbg_" in the SDK's development mode): the accounts, licences and activations of the site it runs
 * on (ContentPolicy::is_kept_per_site() reads is_listed()).
 *
 * A pull would carry staging's licence data into live, and a push would carry live's activation into
 * staging, where it would count as a second site. So each site keeps them whole, with or without
 * StageBridge Pro, whichever plugin wrote them. NAMES is the same list Pro keeps for its own licence
 * (SDK 2.13.5), kept equal by a Pro unit test. Community never loads Pro code. Each product built on the
 * SDK also keeps an API cache named fs_cache_{product ID} (fs_dbg_cache_{product ID}), matched by
 * CACHE_PATTERN because the product IDs of other plugins cannot be known. Transients are never
 * synchronized, so the SDK's transients need no entry.
 */
final class LicenceSdkOptions {

	/**
	 * Exact names, lowercase.
	 */
	public const NAMES = array(
		'fs_accounts',
		'fs_options',
		'fs_api_cache',
		'fs_gdpr',
		'fs_clone_management',
		'fs_dbg_accounts',
		'fs_dbg_options',
		'fs_dbg_api_cache',
		'fs_dbg_gdpr',
		'fs_dbg_clone_management',
		'fs_active_plugins',
		'fs_debug_mode',
		'fs_storage_logger',
	);

	/**
	 * The API cache of one product: the prefix and the product ID, digits only.
	 */
	private const CACHE_PATTERN = '/^fs_(?:dbg_)?cache_[0-9]+$/D';

	/**
	 * Whether an option is one the SDK writes for the site it runs on. Compared without regard to case,
	 * the way MySQL compares option names.
	 *
	 * @param string $name Option name.
	 */
	public static function is_listed( string $name ): bool {
		$lower = strtolower( $name );
		return in_array( $lower, self::NAMES, true ) || 1 === preg_match( self::CACHE_PATTERN, $lower );
	}
}
