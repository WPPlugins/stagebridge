<?php
/**
 * Community WPCode module.
 *
 * @package StageBridge
 */

namespace StageBridge\WPCode;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/**
 * Carries WPCode snippets, and keeps on each site what WPCode writes about itself there.
 *
 * No WPCode PHP is loaded by registration.
 */
final class Module implements AdapterModule, CarriesContent, KeepsLocalSettings {

	/**
	 * Settings each site keeps, read in WPCode Lite 2.4.3:
	 * - wpcode_snippets: the code of the active snippets, WPCode's cache (class-wpcode-snippet-cache.php).
	 *   Copied alone it runs code on the other site that no snippet there shows (SnippetCache).
	 * - wpcode_snippets_errors, wpcode_errors_caught: errors its snippets made on this site.
	 * - wpcode_admin_notices: notices a person closed here.
	 * - ihaf_activated: when each version was first used here (class-wpcode-install.php), from which WPCode
	 *   decides which of its own update steps still have to run on this site.
	 */
	private const LOCAL_SETTINGS = array(
		SnippetCache::OPTION,
		'wpcode_snippets_errors',
		'wpcode_errors_caught',
		'wpcode_admin_notices',
		'ihaf_activated',
	);

	/** Module ID. */
	public function get_id(): string {
		return 'wpcode';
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
	 * Snippets.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array( SnippetAdapter::POST_TYPE );
	}

	/**
	 * A snippet's kind of code, place and tags.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return in_array( $taxonomy, array( SnippetAdapter::CODE_TYPE, SnippetAdapter::LOCATION, SnippetAdapter::TAGS ), true );
	}

	/**
	 * A snippet's settings and rules.
	 *
	 * @param string $key Post meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return SnippetAdapter::carries_meta( $key );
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
	 * Register the snippets and claim their post type.
	 *
	 * @param AdapterRegistry $registry     Registry.
	 * @param LocalSite       $site         Site.
	 * @param bool            $running_site Runtime ownership, not needed.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->references()->claim_post_type( SnippetAdapter::POST_TYPE, SnippetAdapter::TYPE );
		$registry->register( new SnippetAdapter( $site ) );
	}

	/**
	 * WPCode keeps no tables.
	 *
	 * @return array<string, string>
	 */
	public function table_classifications(): array {
		return array();
	}
}
