<?php
/**
 * Community Rank Math post SEO module.
 *
 * @package StageBridge
 */

namespace StageBridge\RankMath;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalIdSettingKeyPatterns;
use StageBridge\Contracts\KeepsLocalIdSettingKeys;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/** No Rank Math PHP is loaded by registration. */
final class Module implements AdapterModule, KeepsLocalIdSettingKeys, KeepsLocalIdSettingKeyPatterns, KeepsLocalSettings, CarriesContent {
	/** No post types of their own: Rank Math SEO fields belong to portable posts.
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
	/** The editorial fields PostAdapter carries, where Rank Math is active; scores and other values Rank Math computes are not fields.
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
		return 'rankmath';
	}
	/** Community contract. */
	public function get_contract_version(): string {
		return '1.0.0';
	}
	/**
	 * Lazy editor attribution; hooks load only where Rank Math is active.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
		add_action( 'init', array( PostChanges::class, 'register' ), 20 );
		// Last, so another filter can never hand a Rank Math key to the generic post adapter.
		add_filter( 'stagebridge_portable_post_meta', array( self::class, 'reserved' ), PHP_INT_MAX );
	}
	/**
	 * Leave every Rank Math post key out of generic post metadata, on every site: the
	 * editorial ones travel only through the overlay, and everything Rank Math computes
	 * or keeps by itself (SEO scores, schema, link counts, analytics object IDs, image
	 * caches, permalinks for redirections) never travels. Untranslated prefix check only.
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
	 * Keys holding a local post, attachment, term or user ID, from Rank Math 1.0.280's
	 * settings pages (includes/settings, includes/modules/local-seo and sitemap views): a
	 * CMB2 file field stores its attachment ID as `<field>_id`, the Local SEO pages and the
	 * HTML sitemap page are page IDs, and the sitemap exclusions are comma separated
	 * post, term and user IDs. Numeric IDs are local, so they never arrive from the other site.
	 */
	private const LOCAL_ID_KEYS = array(
		'rank-math-options-titles'  => array( 'knowledgegraph_logo_id', 'open_graph_image_id', 'homepage_facebook_image_id', 'local_seo_about_page', 'local_seo_contact_page' ),
		'rank-math-options-sitemap' => array( 'exclude_posts', 'exclude_terms', 'exclude_users', 'html_sitemap_page' ),
	);
	/**
	 * Top-level keys of a Rank Math setting that hold local IDs.
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_keys( string $option ): array {
		return self::LOCAL_ID_KEYS[ $option ] ?? array();
	}
	/**
	 * The per post type default social image (`pt_<type>_facebook_image_id`), by pattern: its
	 * post type may not be registered in this request (its plugin can arrive with the same push).
	 *
	 * @param string $option Option name.
	 * @return list<string>
	 */
	public function local_id_setting_key_patterns( string $option ): array {
		return 'rank-math-options-titles' === $option ? array( '/^pt_.+_facebook_image_id$/D' ) : array();
	}
	/**
	 * Whole settings each site keeps: Rank Math's own record of its installed release
	 * (a version from the other site would skip or rerun its upgrade routines), and
	 * its settings backups (whole copies of its settings, local IDs included), and
	 * the bookkeeping lists of its Content AI and block converters, which hold local
	 * post IDs. Rank Math keeps term SEO in term metadata, not in a setting.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		return array( 'rank_math_version', 'rank_math_db_version', 'rank_math_backups', 'rank_math_content_ai_posts', 'rank_math_yoast_block_posts', 'rank_math_aioseo_block_posts' );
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
	 * Rank Math's own tables (includes/class-installer.php) never enter generic table
	 * transfer: analytics, 404 logs and redirections are records each site's visitors
	 * and people make; link counts and caches are rebuilt by each site.
	 *
	 * @return array<string,string>
	 */
	public function table_classifications(): array {
		return array_merge(
			array_fill_keys( array( 'rank_math_analytics_gsc', 'rank_math_analytics_objects', 'rank_math_analytics_inspections', 'rank_math_404_logs', 'rank_math_redirections' ), 'transactional' ),
			array_fill_keys( array( 'rank_math_internal_links', 'rank_math_internal_meta', 'rank_math_redirections_cache' ), 'derived' )
		);
	}
}
