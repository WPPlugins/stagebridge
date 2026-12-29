<?php
/**
 * The admitted catalog storage manifest. No WooCommerce PHP is loaded here.
 *
 * @package StageBridge
 */

namespace StageBridge\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Site-local facts, including while reading a staging database scope.
 *
 * Admission follows the stored format on each site, not the plugin version
 * (Daniel's decision): the product data store, the lookup table structure
 * and every stored value are checked. An unrecognised value makes that
 * product unsupported; an unrecognised storage structure blocks products
 * with a note. Versions are shown only as information.
 */
final class Catalog {
	/** Tax configuration per site for this request.
	 *
	 * @var array<string,list<string>> */
	private static $tax_classes = array();

	/** Version the fixtures were captured from. Information only, never an admission gate. */
	public const VERSION = '11.2.1';
	public const PLUGIN  = 'woocommerce/woocommerce.php';

	/** Lookup columns StageBridge reads to verify, repair and protect a product. */
	public const LOOKUP_COLUMNS = array( 'product_id', 'sku', 'min_price', 'max_price', 'stock_quantity', 'stock_status', 'tax_status', 'tax_class', 'total_sales' );
	public const FIELDS         = array( 'title', 'description', 'short_description', 'status', 'slug', 'date_created', 'menu_order', 'product_type', 'pricing', 'sku', 'categories', 'tags', 'featured_image', 'gallery', 'weight', 'length', 'width', 'height', 'tax_status', 'tax_class', 'shipping_class', 'upsells', 'cross_sells', 'attributes', 'default_attributes' );

	/**
	 * Fields of a variation a person edits in the product editor. Its title,
	 * slug and excerpt are generated from its product and attribute choices,
	 * and its tax status is its product's, so they are never fields.
	 */
	public const VARIATION_FIELDS = array( 'parent', 'description', 'status', 'menu_order', 'pricing', 'sku', 'featured_image', 'weight', 'length', 'width', 'height', 'tax_class', 'shipping_class', 'attributes' );

	/**
	 * Key of the site the global connection reads now, for request caches.
	 *
	 * A separate staging database may use live's table prefix, so the prefix
	 * alone never names a site: the connection and its database do too.
	 */
	public static function site_key(): string {
		global $wpdb;
		return spl_object_id( $wpdb ) . "\0" . (string) $wpdb->dbname . "\0" . $wpdb->prefix;
	}

	/** Read activation from this site's storage, never loaded coordinator classes. */
	public static function active(): bool {
		return in_array( self::PLUGIN, (array) get_option( 'active_plugins', array() ), true );
	}

	/** Whether WooCommerce itself runs in this request. Another plugin can have a content type named "product" too.
	 */
	public static function runs(): bool {
		return post_type_exists( 'product' ) && class_exists( 'WooCommerce', false );
	}

	/** Whether this site's product storage has a structure StageBridge recognises.
	 * Reads the lookup table structure only, so it also works in a staging scope.
	 *
	 * @return string "recognised", "missing" (WooCommerce has not installed it yet) or "unrecognised".
	 */
	public static function storage(): string {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_product_meta_lookup';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Storage structure preflight, read fresh.
		if ( '' !== $wpdb->last_error ) {
			return 'unrecognised';
		}
		if ( $found !== $table ) {
			return 'missing';
		}
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Storage structure preflight, read fresh.
		if ( array() === $columns ) {
			return 'unrecognised';
		}
		return self::lookup_structure( array_map( 'strval', $columns ) );
	}

	/** Classify lookup table columns.
	 *
	 * @param string[] $columns Column names, none when the table is missing.
	 */
	public static function lookup_structure( array $columns ): string {
		if ( array() === $columns ) {
			return 'missing';
		}
		return array() === array_diff( self::LOOKUP_COLUMNS, $columns ) ? 'recognised' : 'unrecognised';
	}

	/** Translated note for a storage structure that blocks products, or null.
	 *
	 * @param string $storage Result of storage().
	 */
	public static function storage_note( string $storage ): ?string {
		if ( 'missing' === $storage ) {
			return __( 'WooCommerce must install its product lookup table before products can be copied.', 'stagebridge' );
		}
		if ( 'recognised' !== $storage ) {
			return __( 'WooCommerce stores products in a structure StageBridge does not recognise on this site. Products are left untouched.', 'stagebridge' );
		}
		return null;
	}

	/** Editable decimal spelling, with no rounding or floating-point conversion.
	 *
	 * @param string $value Stored decimal.
	 * @throws \RuntimeException If storage is not an admitted decimal.
	 */
	public static function decimal( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		if ( 1 !== preg_match( '/^\d+(?:\.\d+)?$/D', $value ) ) {
			throw new \RuntimeException( esc_html__( 'This product has an unsupported price format.', 'stagebridge' ) );
		}
		$parts = explode( '.', $value, 2 );
		$whole = ltrim( $parts[0], '0' );
		$part  = rtrim( $parts[1] ?? '', '0' );
		return ( '' === $whole ? '0' : $whole ) . ( '' === $part ? '' : '.' . $part );
	}

	/** Source configuration used by the requirement gate.
	 *
	 * @param string|null $storage Storage structure already read by the caller, or null to read it.
	 * @return array<string,string>
	 */
	public static function platform( ?string $storage = null ): array {
		return array(
			'plugin'         => 'woocommerce',
			'name'           => 'WooCommerce',
			'resource_name'  => __( 'WooCommerce products', 'stagebridge' ),
			'resource_noun'  => __( 'products', 'stagebridge' ),
			// Information only; never an admission gate.
			'version'        => (string) get_option( 'woocommerce_version', '' ),
			'active'         => self::active() ? 'yes' : 'no',
			'storage'        => self::active() ? ( $storage ?? self::storage() ) : '',
			'currency'       => (string) get_option( 'woocommerce_currency', '' ),
			'weight_unit'    => (string) get_option( 'woocommerce_weight_unit', '' ),
			'dimension_unit' => (string) get_option( 'woocommerce_dimension_unit', '' ),
			'tax_classes'    => (string) wp_json_encode( self::tax_classes() ),
			'decimals'       => (string) get_option( 'woocommerce_price_num_decimals', '' ),
		);
	}

	/** Translated labels for the narrow reviewed manifest.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'title'              => __( 'Title', 'stagebridge' ),
			'description'        => __( 'Description', 'stagebridge' ),
			'short_description'  => __( 'Short description', 'stagebridge' ),
			'status'             => __( 'Status', 'stagebridge' ),
			'slug'               => __( 'Slug', 'stagebridge' ),
			'date_created'       => __( 'Publication date', 'stagebridge' ),
			'pricing'            => __( 'Regular price, sale price and schedule', 'stagebridge' ),
			'categories'         => __( 'Product categories', 'stagebridge' ),
			'tags'               => __( 'Product tags', 'stagebridge' ),
			'featured_image'     => __( 'Featured image', 'stagebridge' ),
			'gallery'            => __( 'Gallery images (ordered)', 'stagebridge' ),
			'weight'             => __( 'Weight', 'stagebridge' ),
			'length'             => __( 'Length', 'stagebridge' ),
			'width'              => __( 'Width', 'stagebridge' ),
			'height'             => __( 'Height', 'stagebridge' ),
			'tax_status'         => __( 'Tax status', 'stagebridge' ),
			'tax_class'          => __( 'Tax class', 'stagebridge' ),
			'shipping_class'     => __( 'Shipping class', 'stagebridge' ),
			'upsells'            => __( 'Upsells', 'stagebridge' ),
			'cross_sells'        => __( 'Cross-sells', 'stagebridge' ),
			'sku'                => __( 'SKU', 'stagebridge' ),
			'menu_order'         => __( 'Menu order', 'stagebridge' ),
			'product_type'       => __( 'Product type', 'stagebridge' ),
			'attributes'         => __( 'Attributes', 'stagebridge' ),
			'default_attributes' => __( 'Default attribute choices', 'stagebridge' ),
		);
	}

	/** Translated labels of a variation's fields.
	 *
	 * @return array<string,string>
	 */
	public static function variation_labels(): array {
		$labels               = array_intersect_key( self::labels(), array_flip( self::VARIATION_FIELDS ) );
		$labels['parent']     = __( 'Product it belongs to', 'stagebridge' );
		$labels['status']     = __( 'Enabled', 'stagebridge' );
		$labels['attributes'] = __( 'Attribute choices', 'stagebridge' );
		return $labels;
	}

	/** Configured semantic tax class slugs; no tax rates travel.
	 *
	 * @return list<string>
	 */
	public static function tax_classes(): array {
		if ( ! self::active() ) {
			return array( '' );
		}
		global $wpdb;
		$site = self::site_key();
		if ( isset( self::$tax_classes[ $site ] ) ) {
			return self::$tax_classes[ $site ];
		}
		self::$tax_classes[ $site ] = array();
		$table                      = $wpdb->prefix . 'wc_tax_rate_classes';
		$found                      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Site-local configuration preflight, never catalog discovery.
		if ( $found !== $table ) {
			return array();
		}
		$classes = $wpdb->get_col( $wpdb->prepare( 'SELECT slug FROM %i ORDER BY slug', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Pinned WooCommerce tax class configuration, no rates or product rows.
		if ( '' !== $wpdb->last_error ) {
			return array();
		}
		$classes = array_values( array_unique( array_merge( array( '' ), array_map( 'strval', $classes ) ) ) );
		sort( $classes, SORT_STRING );
		self::$tax_classes[ $site ] = $classes;
		return $classes;
	}

	/** Product type, read without invoking a loaded WooCommerce factory.
	 *
	 * @param int $id Product ID.
	 */
	public static function product_type( int $id ): string {
		if ( 'product_variation' === get_post_type( $id ) ) {
			return 'variation';
		}
		$terms = get_the_terms( $id, 'product_type' );
		$types = is_array( $terms ) ? wp_list_pluck( $terms, 'slug' ) : $terms;
		if ( is_wp_error( $types ) ) {
			return 'unknown';
		}
		// WooCommerce's CPT factory treats an absent product_type term as simple.
		return empty( $types ) ? 'simple' : ( 1 === count( $types ) ? (string) $types[0] : 'unknown' );
	}
}
