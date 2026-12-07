<?php
/**
 * Attribution for supported catalog editor routes, separate from stock and order writes.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * A person's catalog save records each field's stored state (StoredState),
 * the same state ProductAdapter::authored_fields() compares, for products
 * and variations that already have an identity. A product, variation,
 * attribute or term a person creates has no identity yet and is new to the
 * next plan, so all of it travels. Price sync of a product from its
 * variations, stock, totals, lookups and transients are WooCommerce's own
 * derived values and are never a field, so they are never recorded.
 */
final class CatalogChanges {
	/** Fired after a product or variation save that is not WooCommerce's order bookkeeping, by someone who may edit products or WP-CLI (catalog_change(); the literal is in after_product()). */
	public const SAVED = 'stagebridge_woocommerce_catalog_saved';
	/** WooCommerce 11.2.1 product editor AJAX actions that save a person's catalog input. */
	public const EDITOR_AJAX = array( 'woocommerce_save_variations', 'woocommerce_add_variation', 'woocommerce_link_all_variations', 'woocommerce_save_attributes', 'woocommerce_bulk_edit_variations' );

	/** Local adapter state.
	 *
	 * @var PersonChanges */
	private $recorder;
	/** Local adapter state.
	 *
	 * @var bool */
	private $rest_catalog = false;
	/** Local adapter state.
	 *
	 * @var array<int,array<string,array<string,string>>> */
	private $before = array();
	/** Fields of each identity being saved, by product ID.
	 *
	 * @var array<int,array<string,list<string>>> */
	private $fields = array();
	/** Products whose stock WooCommerce is writing now (wc_update_product_stock()), by ID.
	 *
	 * @var array<int,true> */
	private $stock = array();
	/** Whether this REST request is about orders, refunds or the shop's checkout.
	 *
	 * @var bool */
	private $rest_order = false;

	/** Install hooks only when WooCommerce is actually running. */
	public static function register(): void {
		if ( ! Catalog::active() ) {
			return;
		}
		$changes = new self();
		$changes->listen();
		add_action( 'shutdown', array( $changes->recorder, 'save' ) );
	}
	/** Hook this recorder into the request. */
	public function listen(): void {
		foreach ( self::HOOKS as $hook => $spec ) {
			add_filter( $hook, array( $this, $spec[0] ), 10, $spec[1] );
		}
	}
	/** Unhook. For tests. */
	public function stop(): void {
		foreach ( self::HOOKS as $hook => $spec ) {
			remove_filter( $hook, array( $this, $spec[0] ), 10 );
		}
	}
	/** Hooks, methods and accepted arguments. */
	private const HOOKS = array(
		'rest_pre_dispatch'                      => array( 'rest', 3 ),
		'wp_insert_post_data'                    => array( 'post', 2 ),
		'woocommerce_before_product_object_save' => array( 'before_product', 1 ),
		'woocommerce_after_product_object_save'  => array( 'after_product', 1 ),
		'wp_after_insert_post'                   => array( 'after_post', 1 ),
		// wc_update_product_stock() fires these around its own save: orders, refunds and stock edits of order items.
		'woocommerce_product_before_set_stock'   => array( 'before_stock', 1 ),
		'woocommerce_variation_before_set_stock' => array( 'before_stock', 1 ),
		'woocommerce_product_set_stock'          => array( 'after_stock', 1 ),
		'woocommerce_variation_set_stock'        => array( 'after_stock', 1 ),
	);
	/** Recorder shares bounded storage and pause/resume with the kernel. */
	public function __construct() {
		$this->recorder = new PersonChanges();
	}
	/** Recognize only product edit routes, never checkout, orders or stock endpoints.
	 *
	 * @param mixed $result Earlier result.
	 * @param mixed $server REST server.
	 * @param mixed $request REST request.
	 * @return mixed
	 */
	public function rest( $result, $server, $request ) {
		$this->rest_catalog = $request instanceof \WP_REST_Request && in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) && 1 === preg_match( '#^/wc/v3/products(?:/\d+)?(?:/variations(?:/\d+|/batch)?)?$#D', $request->get_route() );
		// Orders, refunds and the Store API (cart and checkout) write stock and sales of the products they hold.
		$this->rest_order = $request instanceof \WP_REST_Request && 1 === preg_match( '#^/wc/(?:store(?:/v\d+)?|v\d+/(?:orders|refunds))(?:/|$)#', $request->get_route() );
		return $result;
	}
	/** Mark before the post content write, which precedes WooCommerce admin pricing.
	 *
	 * @param array<string,mixed> $data Post data.
	 * @param array<string,mixed> $postarr Incoming post.
	 * @return array<string,mixed>
	 */
	public function post( array $data, array $postarr ): array {
		if ( in_array( $data['post_type'] ?? '', array( 'product', 'product_variation' ), true ) ) {
			$this->start( (int) ( $postarr['ID'] ?? 0 ) );
		}
		return $data;
	}
	/** Before WooCommerce changes pricing or SKU.
	 *
	 * @param object $product Product object.
	 */
	public function before_product( $product ): void {
		if ( $product instanceof \WC_Product ) {
			$this->start( $product->get_id() );
		}
	}
	/** Read normalized final properties after CRUD.
	 *
	 * @param object $product Product object.
	 */
	public function after_product( $product ): void {
		if ( $product instanceof \WC_Product ) {
			$this->finish( $product->get_id() );
			if ( $this->catalog_change( $product ) ) {
				/**
				 * A product or variation was saved by someone who may edit
				 * products (or WP-CLI), not by an order, refund or WooCommerce's
				 * stock bookkeeping, whatever the route: editor, REST, batch,
				 * importer or CLI. The change signal still applies its own gate
				 * (not cron, not background work).
				 *
				 * @param int $id Product or variation ID.
				 */
				do_action( 'stagebridge_woocommerce_catalog_saved', $product->get_id() );
			}
		}
	}
	/** WooCommerce is about to write this product's stock for an order or refund.
	 *
	 * @param object $product Product object.
	 */
	public function before_stock( $product ): void {
		if ( $product instanceof \WC_Product ) {
			$this->stock[ $product->get_id() ] = true;
		}
	}
	/** The stock write is over.
	 *
	 * @param object $product Product object.
	 */
	public function after_stock( $product ): void {
		if ( $product instanceof \WC_Product ) {
			unset( $this->stock[ $product->get_id() ] );
		}
	}
	/** Also cover the post-content part of the supported admin screen save.
	 *
	 * @param int $id Post ID.
	 */
	public function after_post( int $id ): void {
		if ( isset( $this->before[ $id ] ) ) {
			$this->finish( $id );
		}
	}
	/** Persist this request's normalized authorship; also used by isolated runtime tests. */
	public function save(): void {
		$this->recorder->save();
	}

	/** Eligibility is explicit, then PersonChanges excludes cron, autosaves and job writes. */
	private function eligible(): bool {
		global $pagenow;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// The product editor saves variations and attributes through these admin AJAX actions; WooCommerce checks their nonces.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells a supported editor save apart; nothing is processed here.
		// Only the admin's own admin-ajax.php, never a front end wc-ajax request, and only for someone who may edit products.
		$editor = wp_doing_ajax() && is_admin() && 'admin-ajax.php' === $pagenow && in_array( $action, self::EDITOR_AJAX, true ) && current_user_can( 'edit_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own product editing capability.
		return in_array( $method, array( 'post', 'put', 'patch' ), true ) && ( $this->rest_catalog || $editor || ( is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) );
	}
	/** A save of the catalog, not one WooCommerce makes for orders. This only
	 * moves the change signal; which fields a person authored is still
	 * eligible()'s question alone.
	 *
	 * @param \WC_Product $product Saved product.
	 */
	private function catalog_change( \WC_Product $product ): bool {
		// First and cheapest: only someone who may edit products, or WP-CLI. A customer's
		// review (rating counts) or checkout saves products too, and visitors stop here.
		if ( ! current_user_can( 'edit_products' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own product editing capability.
			return false;
		}
		if ( isset( $this->stock[ $product->get_id() ] ) || $this->rest_order ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only tells order requests apart; nothing is processed here.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// Front end wc-ajax requests are the cart and checkout; order screens and their admin AJAX actions write order stock.
		// The word "order" only: product_ordering (dragging products into place) is a catalog edit.
		if ( isset( $_GET['wc-ajax'] ) || 0 === strpos( $page, 'wc-orders' ) || ( wp_doing_ajax() && 1 === preg_match( '/(?:^|_)orders?(?:_|$)/', $action ) ) ) {
			return false;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $this->edited_here( $product );
	}
	/** On the product edit screen, only the product being edited or one of its
	 * variations: an order saved there (without HPOS) also writes the stock of
	 * the products it holds, which is WooCommerce's own change.
	 *
	 * @param \WC_Product $product Saved product.
	 */
	private function edited_here( \WC_Product $product ): bool {
		global $pagenow;
		if ( ! in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) {
			return true;
		}
		$edited = isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checked the edit form's nonce; this only tells which post it edits.
		return $edited > 0 && in_array( $edited, array( $product->get_id(), $product->get_parent_id() ), true );
	}
	/** Establish before-save markers for every pair identity of this product or variation.
	 *
	 * @param int $id Product or variation ID.
	 */
	private function start( int $id ): void {
		if ( ! $this->eligible() || $id < 1 || isset( $this->before[ $id ] ) ) {
			return;
		}
		$variation = 'product_variation' === get_post_type( $id );
		$fields    = $variation ? Catalog::VARIATION_FIELDS : Catalog::FIELDS;
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT resource_uuid FROM %i WHERE resource_type = %s AND local_key = %s', $wpdb->prefix . 'stagebridge_resources', $variation ? ProductAdapter::VARIATION_TYPE : ProductAdapter::TYPE, (string) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Pair-local authored identities; never adopt by product ID across sites.
		foreach ( array_unique( array_map( 'strval', (array) $rows ) ) as $uuid ) {
			$this->fields[ $id ][ $uuid ] = $fields;
			foreach ( $fields as $field ) {
				$this->before[ $id ][ $uuid ][ $field ] = StoredState::of( $id, $field );
				$this->recorder->before_field(
					$uuid,
					$field,
					static function () use ( $id, $field ): string {
						return StoredState::of( $id, $field );
					},
					true
				);
			}
		}
		if ( ! isset( $this->before[ $id ] ) ) {
			$this->before[ $id ] = array();
		}
	}
	/** Only fields actually changed in this save acquire new authored evidence.
	 *
	 * @param int $id Product or variation ID.
	 */
	private function finish( int $id ): void {
		foreach ( $this->fields[ $id ] ?? array() as $uuid => $fields ) {
			foreach ( $fields as $field ) {
				if ( ( $this->before[ $id ][ $uuid ][ $field ] ?? null ) !== StoredState::of( $id, $field ) ) {
					$this->recorder->after_field( $uuid, $field );
				}
			}
		}
	}
}
