<?php
/**
 * Community Yoast post SEO module.
 *
 * @package StageBridge
 */

namespace StageBridge\Yoast;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalIdSettingKeys;
use StageBridge\Contracts\KeepsLocalSettingKeys;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/** No Yoast PHP is loaded by registration. */
final class Module implements AdapterModule, KeepsLocalSettingKeys, KeepsLocalIdSettingKeys, KeepsLocalSettings, CarriesContent {
	/** No post types of their own: Yoast SEO fields belong to portable posts.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array();
	}
	/** No taxonomies.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return false;
	}
	/** The editorial fields PostAdapter carries, where Yoast is active; scores and other values Yoast computes are not fields.
	 *
	 * @param string $key Meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return null !== Manifest::field_of( $key ) && Manifest::active();
	}
	/** Nothing outside post metadata.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array();
	}
	/** Module ID. */
	public function get_id(): string {
		return 'yoast';
	}
	/** Community contract. */
	public function get_contract_version(): string {
		return '1.0.0';
	}
	/**
	 * Lazy editor attribution; hooks load only where Yoast is active.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
		add_action( 'init', array( PostChanges::class, 'register' ), 20 );
		// Last, so another filter can never hand a Yoast key to the generic post adapter.
		add_filter( 'stagebridge_portable_post_meta', array( self::class, 'reserved' ), PHP_INT_MAX );
	}
	/**
	 * Leave every Yoast post key out of generic post metadata, on every site: the
	 * editorial ones travel only through the overlay, and everything Yoast computes
	 * by itself (scores, readability, reading time, cornerstone, links) never travels.
	 * Untranslated prefix check only.
	 *
	 * @param mixed $keys Portable post meta keys.
	 * @return mixed
	 */
	public static function reserved( $keys ) {
		if ( ! is_array( $keys ) ) {
			return $keys;
		}
		return array_values(
			array_filter(
				$keys,
				static function ( $key ): bool {
					return ! is_string( $key ) || 0 !== strpos( $key, Manifest::PREFIX );
				}
			)
		);
	}
	/**
	 * Yoast's record of its installed release, kept by each site. Written as it comes when
	 * a site has none, so Yoast's upgrade routine sees a version.
	 */
	private const LOCAL_KEYS = array(
		'wpseo' => array( 'version', 'previous_version' ),
	);
	/**
	 * Keys holding a local post, attachment or user ID (Yoast 28.8's WPSEO_Option_Titles
	 * and WPSEO_Option_Social defaults, and the logo metadata Yoast derives from the logo
	 * IDs): numeric IDs are local, so they never arrive from the other site.
	 */
	private const LOCAL_ID_KEYS = array(
		'wpseo_titles' => array( 'company_logo_id', 'company_logo_meta', 'person_logo_id', 'person_logo_meta', 'company_or_person_user_id', 'open_graph_frontpage_image_id', 'publishing_principles_id', 'ownership_funding_info_id', 'actionable_feedback_policy_id', 'corrections_policy_id', 'ethics_policy_id', 'diversity_policy_id', 'diversity_staffing_report_id' ),
		'wpseo_social' => array( 'og_default_image_id', 'og_frontpage_image_id' ),
	);
	/**
	 * Top-level keys of a Yoast setting each site keeps.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_setting_keys( string $option ): array {
		return self::LOCAL_KEYS[ $option ] ?? array();
	}
	/**
	 * Top-level keys of a Yoast setting that hold local IDs.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_keys( string $option ): array {
		return self::LOCAL_ID_KEYS[ $option ] ?? array();
	}
	/**
	 * Yoast term SEO is keyed by local term IDs (numeric IDs are local), so each site keeps it whole.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		return array( 'wpseo_taxonomy_meta' );
	}
	/**
	 * Overlay runs after its post or product owner.
	 *
	 * @param AdapterRegistry $registry Registry.
	 * @param LocalSite       $site Scoped site.
	 * @param bool            $running_site Runtime ownership.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$registry->register( new PostAdapter( $site, $running_site ) );
	}
	/**
	 * Generated local IDs never enter generic table transfer, even on first install.
	 *
	 * @return array<string,string>
	 */
	public function table_classifications(): array {
		return array_fill_keys( array( 'yoast_indexable', 'yoast_indexable_hierarchy', 'yoast_primary_term', 'yoast_seo_links', 'yoast_migrations', 'yoast_expiring_store' ), 'derived' );
	}
}
