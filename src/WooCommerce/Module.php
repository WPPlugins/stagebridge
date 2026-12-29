<?php
/**
 * Community's WooCommerce module.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\Container;
use StageBridge\Contracts\AdapterModule;
use StageBridge\Contracts\CarriesContent;
use StageBridge\Contracts\KeepsLocalSettings;
use StageBridge\Kernel\Resources\AdapterRegistry;
use StageBridge\WordPress\LocalSite;

defined( 'ABSPATH' ) || exit;

/** Always register the catalog shell; each site supplies its own activity and runtime gates. */
final class Module implements AdapterModule, KeepsLocalSettings, CarriesContent {
	/**
	 * WooCommerce settings whose whole value is a local post, attachment or
	 * term ID: its pages, placeholder image and default product category.
	 * Each site keeps its own (KeepsLocalSettings), so a numeric ID never
	 * moves to the other site. Trade-off: choosing another shop page or
	 * placeholder image on one site is not copied.
	 */
	private const LOCAL_ID_SETTINGS = array(
		'woocommerce_shop_page_id',
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
		'woocommerce_terms_page_id',
		'woocommerce_terms_and_conditions_page_id',
		'woocommerce_privacy_policy_page_id',
		'woocommerce_refund_returns_page_id',
		'woocommerce_pay_page_id',
		'woocommerce_thanks_page_id',
		'woocommerce_view_order_page_id',
		'woocommerce_review_order_page_id',
		'woocommerce_change_password_page_id',
		'woocommerce_edit_address_page_id',
		'woocommerce_lost_password_page_id',
		'woocommerce_create_page_id',
		'woocommerce_onboarding_homepage_post_id',
		'woocommerce_placeholder_image',
		'default_product_cat',
	);

	/** Settings each site keeps whole; a declaration, nothing is read.
	 *
	 * @return list<string>
	 */
	public function local_settings(): array {
		return self::LOCAL_ID_SETTINGS;
	}
	/** Products and variations travel with ProductAdapter, not the post adapter.
	 *
	 * @return list<string>
	 */
	public function carried_post_types(): array {
		return array( 'product', 'product_variation' );
	}
	/** Global attribute terms (pa_*) travel with AttributeTermAdapter.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public function carries_taxonomy( string $taxonomy ): bool {
		return 0 === strpos( $taxonomy, 'pa_' ) && Catalog::active();
	}
	/** No metadata. Product metadata moves the signal only through a product
	 * or variation save that is not order bookkeeping (CatalogChanges::SAVED),
	 * so stock an order takes, lookups and totals WooCommerce writes by itself
	 * never do.
	 *
	 * @param string $key Meta key.
	 */
	public function carries_post_meta( string $key ): bool {
		return false;
	}
	/** A person's catalog editor save, and attribute definitions, which live in their own table.
	 *
	 * @return list<string>
	 */
	public function change_actions(): array {
		return array( CatalogChanges::SAVED, 'woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted' );
	}
	/** Module identity. */
	public function get_id(): string {
		return 'woocommerce';
	}
	/** Community contract. */
	public function get_contract_version(): string {
		return '1.0.0';
	}
	/** Register lazy hooks, never load WooCommerce. Core registers the shared adapter runtime route.
	 *
	 * @param Container $container Community container.
	 */
	public function register( Container $container ): void {
		add_action( 'woocommerce_init', array( CatalogChanges::class, 'register' ) );
		// Definitions read earlier in this request are stale once WooCommerce writes one.
		foreach ( array( 'woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted' ) as $hook ) {
			add_action( $hook, array( AttributeTaxonomies::class, 'forget' ) );
		}
		// Global attribute terms (pa_*) belong to this module, never to generic terms, even when their archives are public.
		add_filter( 'stagebridge_portable_taxonomies', array( self::class, 'without_attribute_taxonomies' ), PHP_INT_MAX );
	}
	/** Leave attribute taxonomies to AttributeTermAdapter.
	 *
	 * @param mixed $taxonomies Taxonomy names.
	 * @return list<string>
	 */
	public static function without_attribute_taxonomies( $taxonomies ): array {
		return array_values(
			array_filter(
				array_map( 'strval', (array) $taxonomies ),
				static function ( string $taxonomy ): bool {
					return 0 !== strpos( $taxonomy, 'pa_' );
				}
			)
		);
	}
	/** Register owners in dependency order: definitions, their terms, products, then variations.
	 *
	 * @param AdapterRegistry $registry Registry.
	 * @param LocalSite       $site Local services.
	 * @param bool            $running_site Actual WordPress runtime.
	 */
	public function register_adapters( AdapterRegistry $registry, LocalSite $site, bool $running_site ): void {
		$site->references()->claim_post_type( 'product', ProductAdapter::TYPE );
		$site->references()->claim_post_type( 'product_variation', 'woocommerce_variation' );
		$site->references()->claim_linked_terms( array( AttributeTaxonomies::class, 'linked' ), AttributeTermAdapter::TYPE );
		$registry->register( new AttributeAdapter( $site, $running_site ) );
		$registry->register( new AttributeTermAdapter( $site, $running_site ) );
		$registry->register( new ProductAdapter( $site, $running_site ) );
		$registry->register( new ProductAdapter( $site, $running_site, true ) );
	}
	/** WooCommerce creates and maintains these tables; generic provisioning never copies them.
	 *
	 * @return array<string,string>
	 */
	public function table_classifications(): array {
		$tables = array(
			'wc_product_meta_lookup'           => 'derived',
			'wc_product_attributes_lookup'     => 'derived',
			'woocommerce_attribute_taxonomies' => 'definitions',
		);
		foreach ( array( 'woocommerce_sessions', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'woocommerce_downloadable_product_permissions', 'woocommerce_payment_tokens', 'woocommerce_payment_tokenmeta', 'woocommerce_log', 'wc_download_log', 'wc_reserved_stock', 'wc_orders', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders_meta', 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup', 'wc_customer_lookup', 'wc_rate_limits', 'wc_webhooks', 'wc_admin_notes', 'wc_admin_note_actions', 'wc_category_lookup', 'wc_tax_rate_classes', 'woocommerce_tax_rates', 'woocommerce_tax_rate_locations', 'woocommerce_shipping_zones', 'woocommerce_shipping_zone_locations', 'woocommerce_shipping_zone_methods', 'wc_product_download_directories', 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs' ) as $table ) {
			$tables[ $table ] = 'transactional';
		}
		return $tables;
	}
}
