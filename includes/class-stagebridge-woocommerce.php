<?php
/**
 * WooCommerce safety policy for staging environments and production pushes.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_WooCommerce {

    public static function is_detected( $prefix = '' ) {
        global $wpdb;

        $prefix = $prefix ? (string) $prefix : $wpdb->prefix;
        if ( '' !== self::read_option( $prefix, 'woocommerce_db_version' ) ) {
            return true;
        }

        foreach ( array( 'wc_product_meta_lookup', 'woocommerce_order_items', 'wc_orders' ) as $suffix ) {
            if ( self::table_exists( $prefix . $suffix ) ) {
                return true;
            }
        }

        return false;
    }

    public static function is_hpos_enabled( $prefix = '' ) {
        global $wpdb;

        $prefix = $prefix ? (string) $prefix : $wpdb->prefix;
        $enabled = self::read_option( $prefix, 'woocommerce_custom_orders_table_enabled' );

        return 'yes' === $enabled && self::table_exists( $prefix . 'wc_orders' );
    }

    public static function get_summary( $prefix = '' ) {
        global $wpdb;

        $prefix   = $prefix ? (string) $prefix : $wpdb->prefix;
        $detected = self::is_detected( $prefix );
        $hpos     = $detected && self::is_hpos_enabled( $prefix );
        $orders   = 0;
        $customers = 0;

        if ( $detected ) {
            if ( $hpos ) {
                $orders = self::count_rows( $prefix . 'wc_orders' );
            } else {
                $posts_table = stagebridge_sql_identifier( $prefix . 'posts' );
                if ( '' !== $posts_table && self::table_exists( $prefix . 'posts' ) ) {
                    $orders = (int) $wpdb->get_var(
                        $wpdb->prepare(
                            'SELECT COUNT(*) FROM %i WHERE post_type IN (%s, %s, %s)',
                            $posts_table,
                            'shop_order',
                            'shop_order_refund',
                            'shop_subscription'
                        )
                    );
                }
            }

            if ( self::table_exists( $prefix . 'wc_customer_lookup' ) ) {
                $customers = self::count_rows( $prefix . 'wc_customer_lookup' );
            }
        }

        $present_tables = array_filter( self::protected_table_suffixes(), function( $suffix ) use ( $prefix ) {
            return self::table_exists( $prefix . $suffix );
        } );

        return array(
            'detected'         => $detected,
            'hpos'             => $hpos,
            'orders'           => $orders,
            'customers'        => $customers,
            'protected_tables' => count( $present_tables ),
            'categories'       => array( 'Orders', 'Customers', 'Stock', 'Sessions', 'Payment settings' ),
        );
    }

    public static function protected_table_suffixes() {
        return array(
            'wc_orders',
            'wc_order_addresses',
            'wc_order_operational_data',
            'wc_orders_meta',
            'woocommerce_order_items',
            'woocommerce_order_itemmeta',
            'wc_order_stats',
            'wc_order_product_lookup',
            'wc_order_tax_lookup',
            'wc_order_coupon_lookup',
            'wc_customer_lookup',
            'wc_product_meta_lookup',
            'wc_product_attributes_lookup',
            'woocommerce_sessions',
            'wc_reserved_stock',
            'wc_download_log',
            'woocommerce_downloadable_product_permissions',
            'woocommerce_payment_tokens',
            'woocommerce_payment_tokenmeta',
            'woocommerce_api_keys',
            'woocommerce_webhooks',
            'wc_webhooks',
            'wc_rate_limits',
            'actionscheduler_actions',
            'actionscheduler_claims',
            'actionscheduler_groups',
            'actionscheduler_logs',
        );
    }

    public static function core_operational_table_suffixes() {
        return array(
            'users',
            'usermeta',
            'comments',
            'commentmeta',
        );
    }

    public static function filter_core_operational_tables( $tables, $source_prefix ) {
        $protected = array_flip( self::core_operational_table_suffixes() );

        return array_values( array_filter( (array) $tables, function( $table ) use ( $protected, $source_prefix ) {
            $suffix = 0 === strpos( (string) $table, (string) $source_prefix )
                ? substr( (string) $table, strlen( (string) $source_prefix ) )
                : (string) $table;
            return ! isset( $protected[ $suffix ] );
        } ) );
    }

    public static function filter_protected_tables( $tables, $source_prefix ) {
        $protected = array_flip( self::protected_table_suffixes() );

        return array_values( array_filter( (array) $tables, function( $table ) use ( $protected, $source_prefix ) {
            $suffix = 0 === strpos( (string) $table, (string) $source_prefix )
                ? substr( (string) $table, strlen( (string) $source_prefix ) )
                : (string) $table;
            return ! isset( $protected[ $suffix ] );
        } ) );
    }

    public static function protected_post_types() {
        return array(
            'shop_order',
            'shop_order_refund',
            'shop_subscription',
            'shop_order_placehold',
            'shop_webhook',
        );
    }

    public static function is_protected_post_type( $post_type ) {
        return in_array( sanitize_key( (string) $post_type ), self::protected_post_types(), true );
    }

    public static function protected_product_meta_keys() {
        return array(
            '_stock',
            '_stock_status',
            '_manage_stock',
            '_backorders',
            '_low_stock_amount',
            'total_sales',
            '_edit_lock',
            '_edit_last',
        );
    }

    public static function is_protected_coupon_meta_key( $meta_key ) {
        $meta_key = (string) $meta_key;
        if ( in_array( $meta_key, array( 'usage_count', '_used_by' ), true ) ) {
            return true;
        }
        return 0 === strpos( $meta_key, '_coupon_held_' ) || 0 === strpos( $meta_key, '_maybe_used_by_' );
    }

    public static function is_protected_product_meta_key( $meta_key ) {
        return in_array( (string) $meta_key, self::protected_product_meta_keys(), true );
    }

    public static function is_protected_product_term( $taxonomy, $slug ) {
        if ( 'product_visibility' !== (string) $taxonomy ) {
            return false;
        }

        $slug = sanitize_title( (string) $slug );
        return 'outofstock' === $slug || 0 === strpos( $slug, 'rated-' );
    }

    public static function is_protected_option_name( $option_name ) {
        $option_name = (string) $option_name;

        if ( in_array( $option_name, array(
            'cron',
            'wc_subscriptions_siteurl',
            'wcpay_account_data',
            'wcpay_onboarding_test_mode',
        ), true ) ) {
            return true;
        }

        foreach ( array(
            '/^wcpay_/',
            '/^woocommerce_.*_settings$/',
            '/^woocommerce_webhook_/',
            '/^_transient_(timeout_)?woocommerce_/',
            '/^_site_transient_(timeout_)?woocommerce_/',
        ) as $pattern ) {
            if ( preg_match( $pattern, $option_name ) ) {
                return true;
            }
        }

        return false;
    }

    public static function is_core_operational_option_name( $option_name ) {
        $option_name = (string) $option_name;
        if ( in_array( $option_name, array( 'cron', 'recently_edited', 'stagebridge_content_change_journal' ), true ) ) {
            return true;
        }
        foreach ( array(
            '/^_transient_/',
            '/^_site_transient_/',
            '/^session_/',
            '/^wordfence_/',
            '/^itsec_/',
            '/^aiowps_/',
        ) as $pattern ) {
            if ( preg_match( $pattern, $option_name ) ) {
                return true;
            }
        }
        return false;
    }

    public static function should_skip_smart_row( $table_suffix, $row ) {
        if ( 'options' !== (string) $table_suffix || empty( $row['option_name'] ) ) {
            return false;
        }

        return self::is_core_operational_option_name( $row['option_name'] ) || self::is_protected_option_name( $row['option_name'] );
    }

    public static function preserve_staging_identity( $production_prefix, $staging_prefix ) {
        $production_siteurl = self::read_option( $production_prefix, 'wc_subscriptions_siteurl' );
        if ( '' === $production_siteurl ) {
            return;
        }

        self::write_option( $staging_prefix, 'wc_subscriptions_siteurl', $production_siteurl );
    }

    private static function read_option( $prefix, $option_name ) {
        global $wpdb;

        $table = stagebridge_sql_identifier( (string) $prefix . 'options' );
        if ( '' === $table || ! self::table_exists( (string) $prefix . 'options' ) ) {
            return '';
        }

        $value = $wpdb->get_var(
            $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $table, $option_name )
        );

        return null === $value ? '' : (string) $value;
    }

    private static function write_option( $prefix, $option_name, $option_value ) {
        global $wpdb;

        $table = stagebridge_sql_identifier( (string) $prefix . 'options' );
        if ( '' === $table || ! self::table_exists( (string) $prefix . 'options' ) ) {
            return false;
        }

        $existing = $wpdb->get_var(
            $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1', $table, $option_name )
        );

        if ( null === $existing ) {
            return false !== $wpdb->insert( (string) $prefix . 'options', array(
                'option_name'  => $option_name,
                'option_value' => $option_value,
                'autoload'     => 'no',
            ) );
        }

        return false !== $wpdb->update(
            (string) $prefix . 'options',
            array( 'option_value' => $option_value ),
            array( 'option_name' => $option_name )
        );
    }

    private static function table_exists( $table ) {
        global $wpdb;

        return (string) $table === (string) $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( (string) $table ) )
        );
    }

    private static function count_rows( $table ) {
        global $wpdb;

        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql || ! self::table_exists( $table ) ) {
            return 0;
        }

        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table_sql ) );
    }
}
