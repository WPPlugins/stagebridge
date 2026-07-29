<?php
/**
 * StageBridge_Core — Plugin bootstrap singleton.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Core {

    private static $instance = null;
    public $scheduler;

    private function __construct() {
        $this->scheduler = new StageBridge_Scheduler();
        $this->scheduler->init();

        add_action( 'init', array( $this, 'maybe_normalize_production_staging_options' ), 1 );
        add_action( 'init', array( $this, 'maybe_normalize_staging_options' ), 1 );
        add_action( 'admin_bar_menu',      array( $this, 'add_admin_bar_item' ), 100 );
        add_action( 'wp_enqueue_scripts',  array( $this, 'staging_toolbar_css' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'staging_toolbar_css' ) );
        add_action( 'admin_init',      array( $this, 'maybe_normalize_production_staging_options' ) );
        add_action( 'template_redirect', array( $this, 'maybe_show_operation_maintenance' ), 0 );
        add_action( 'admin_init', array( $this, 'maybe_show_operation_maintenance' ), 0 );

        add_filter( 'pre_wp_mail', array( $this, 'maybe_block_staging_email' ), 10, 2 );
        add_filter( 'woocommerce_webhook_should_deliver', array( $this, 'maybe_block_staging_webhook' ), 10, 3 );
        add_filter( 'action_scheduler_allow_async_request_runner', array( $this, 'maybe_disable_staging_action_runner' ) );
        add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( $this, 'maybe_disable_staging_action_batches' ) );
        add_action( 'wp_loaded', array( $this, 'maybe_pause_staging_scheduled_actions' ), PHP_INT_MAX );

        // Auto-login handler — runs on staging through WordPress' own endpoint.
        add_action( 'admin_post_nopriv_stagebridge_autologin', array( $this, 'handle_autologin' ) );
        add_action( 'admin_post_stagebridge_autologin', array( $this, 'handle_autologin' ) );
    }

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // ----------------------------------------------------------------
    // Activation / Deactivation / Uninstall
    // ----------------------------------------------------------------

    public static function activate() {
        StageBridge_Logger::create_table();

        global $wpdb;
        $table = stagebridge_sql_identifier( $wpdb->prefix . 'stagebridge_state' );
        if ( '' === $table ) {
            return;
        }
        $table_sql = $wpdb->prepare( '%i', $table );
        $sql       = "CREATE TABLE {$table_sql} (
            `option_name`  VARCHAR(191) NOT NULL,
            `option_value` LONGTEXT     NOT NULL,
            PRIMARY KEY (`option_name`)
        ) {$wpdb->get_charset_collate()};";
        if ( ! stagebridge_include_wp_admin_file( 'includes/upgrade.php' ) ) {
            return;
        }
        dbDelta( $sql );

        add_option( 'stagebridge_staging_slug',             'staging' );
        add_option( 'stagebridge_staging_url_mode',         'subdirectory' );
        add_option( 'stagebridge_staging_subdomain',        'staging' );
        add_option( 'stagebridge_staging_prefix',           'stg_' );
        add_option( 'stagebridge_staging_exists',           false );
        add_option( 'stagebridge_backup_schedule',          'off' );
        add_option( 'stagebridge_backup_type',              'full' );
        add_option( 'stagebridge_backup_retention',         7 );
        add_option( 'stagebridge_notify_email_enabled',     false );
        add_option( 'stagebridge_notify_email',             get_option( 'admin_email' ) );
        add_option( 'stagebridge_staging_password_enabled', false );
        add_option( 'stagebridge_staging_password_user',    'staging' );
        add_option( 'stagebridge_staging_password',         '' );
        add_option( 'stagebridge_excludes',                 StageBridge_Filesystem::get_default_excludes() );
        add_option( 'stagebridge_selection_preferences',    array(
            'excluded_paths'          => array(),
            'excluded_table_suffixes' => array(),
        ) );
        add_option( 'stagebridge_retry_attempts',           3 );
        add_option( 'stagebridge_file_batch_size',          150 );
        add_option( 'stagebridge_batch_cooldown_ms',        500 );
        add_option( 'stagebridge_large_file_threshold_mb',  256 );
        add_option( 'stagebridge_large_table_threshold_mb', 100 );
        add_option( 'stagebridge_staging_block_emails',     true );
        add_option( 'stagebridge_staging_block_webhooks',   true );
        add_option( 'stagebridge_staging_pause_actions',    true );

        $backup = new StageBridge_Backup();
        $backup->get_backup_dir();

        StageBridge_Logger::log( 'StageBridge activated.', 'info', 'core' );
    }

    public static function deactivate() {
        $scheduler = new StageBridge_Scheduler();
        $scheduler->unschedule();
        StageBridge_Logger::log( 'StageBridge deactivated.', 'info', 'core' );
    }

    public static function uninstall() {
        global $wpdb;
        $options_table = stagebridge_sql_identifier( $wpdb->options );
        if ( '' !== $options_table ) {
            $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE option_name LIKE %s',
                    $options_table,
                    $wpdb->esc_like( 'stagebridge_' ) . '%'
                )
            );
        }
        $logs_table  = stagebridge_sql_identifier( $wpdb->prefix . 'stagebridge_logs' );
        $state_table = stagebridge_sql_identifier( $wpdb->prefix . 'stagebridge_state' );
        if ( '' !== $logs_table ) {
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $logs_table ) );
        }
        if ( '' !== $state_table ) {
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $state_table ) );
        }
    }

    public function maybe_show_operation_maintenance() {
        if ( wp_doing_ajax() || ( is_admin() && current_user_can( 'manage_options' ) ) ) {
            return;
        }
        $state = ( new StageBridge_Operation_Lock() )->read();
        $current_environment = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ? 'staging' : 'production';
        if ( empty( $state['operation'] ) || 'restore_' . $current_environment !== sanitize_key( $state['operation'] ) ) {
            return;
        }
        status_header( 503 );
        header( 'Retry-After: 60' );
        wp_die(
            esc_html__( 'This site is briefly unavailable while a verified backup is restored. Please try again shortly.', 'stagebridge' ),
            esc_html__( 'Maintenance in progress', 'stagebridge' ),
            array( 'response' => 503 )
        );
    }

    // ----------------------------------------------------------------
    // Admin bar — staging indicator + "Switch to Staging" on production
    // ----------------------------------------------------------------

    public function add_admin_bar_item( $wp_admin_bar ) {
        $is_staging = $this->is_current_request_staging_environment();

        if ( $is_staging ) {
            // On staging: show a plain indicator label.
            $prod_url = defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL
                ? untrailingslashit( STAGEBRIDGE_PRODUCTION_URL )
                : $this->derive_production_url_from_staging_url( get_option( 'siteurl' ) );

            $wp_admin_bar->add_node( array(
                'id'    => 'stagebridge-staging-indicator',
                'title' => '&#9679; STAGING',
                'href'  => '#',
                'meta'  => array( 'title' => 'You are on the staging environment' ),
            ) );
            $wp_admin_bar->add_node( array(
                'id'    => 'stagebridge-switch-production',
                'title' => '&#9664; Switch to Production',
                'href'  => $prod_url . '/wp-admin/',
                'meta'  => array( 'title' => 'Return to production admin' ),
            ) );
        } else {
            // On production: show a "Switch to Staging" link if staging exists.
            if ( ! get_option( 'stagebridge_staging_exists' ) ) return;
            if ( ! current_user_can( 'manage_options' ) ) return;

            $token_url = $this->generate_autologin_url();

            $wp_admin_bar->add_node( array(
                'id'    => 'stagebridge-switch-staging',
                'title' => '&#9654; Switch to Staging',
                'href'  => $token_url,
                'meta'  => array( 'title' => 'Log directly into your staging environment' ),
            ) );
        }
    }

    // ----------------------------------------------------------------
    // Toolbar colour override (replaces the body::before banner)
    // ----------------------------------------------------------------

    public function staging_toolbar_css() {
        if ( ! $this->is_current_request_staging_environment() ) return;
        wp_register_style( 'stagebridge-toolbar', false, array(), STAGEBRIDGE_VERSION );
        wp_enqueue_style( 'stagebridge-toolbar' );
        wp_add_inline_style( 'stagebridge-toolbar', '
            /* Recolour the entire WP toolbar orange on staging */
            #wpadminbar {
                background: #b45309 !important;
            }
            #wpadminbar .ab-top-menu > li.hover > .ab-item,
            #wpadminbar .ab-top-menu > li > .ab-item:focus,
            #wpadminbar > #wp-toolbar > #wp-admin-bar-root-default li:hover > .ab-item,
            #wpadminbar .menupop.hover > .ab-item {
                background: #92400e !important;
            }
            #wpadminbar #wp-admin-bar-stagebridge-staging-indicator > .ab-item {
                color: #fef3c7 !important;
                font-weight: 700;
                letter-spacing: .03em;
            }
        ' );
    }

    private function is_current_request_staging_environment() {
        return defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
    }

    public function maybe_block_staging_email( $return, $attributes ) {
        unset( $attributes );
        if ( $this->is_current_request_staging_environment() && get_option( 'stagebridge_staging_block_emails', true ) ) {
            return true;
        }

        return $return;
    }

    public function maybe_block_staging_webhook( $should_deliver, $webhook, $argument ) {
        unset( $webhook, $argument );
        if ( $this->is_current_request_staging_environment() && get_option( 'stagebridge_staging_block_webhooks', true ) ) {
            return false;
        }

        return $should_deliver;
    }

    public function maybe_disable_staging_action_runner( $allowed ) {
        if ( $this->is_current_request_staging_environment() && get_option( 'stagebridge_staging_pause_actions', true ) ) {
            return false;
        }

        return $allowed;
    }

    public function maybe_disable_staging_action_batches( $batches ) {
        if ( $this->is_current_request_staging_environment() && get_option( 'stagebridge_staging_pause_actions', true ) ) {
            return 0;
        }

        return $batches;
    }

    public function maybe_pause_staging_scheduled_actions() {
        if ( ! $this->is_current_request_staging_environment() || ! get_option( 'stagebridge_staging_pause_actions', true ) ) {
            return;
        }

        remove_all_actions( 'action_scheduler_run_queue' );
    }

    // ----------------------------------------------------------------
    // Auto-login: generate token on production, consume on staging
    // ----------------------------------------------------------------

    /**
     * Generate a signed one-time token and return the full staging login URL.
     * The token is stored in the staging filesystem for 2 minutes so the
     * staging site can read it even though it uses a different table prefix.
     *
     * Called from the production admin bar and from the AJAX handler.
     */
    public function generate_autologin_url() {
        $user  = wp_get_current_user();
        if ( ! $user->exists() ) return '';
        if ( ! user_can( $user, 'manage_options' ) ) return '';

        $staging_url = trailingslashit( $this->get_expected_staging_url() );
        $staging_dir = trailingslashit( $this->get_staging_path() );
        if ( ! $staging_url || ! is_dir( $staging_dir ) ) return '';

        $token = wp_generate_password( 48, false, false );
        $data  = array(
            'token_sha256' => hash( 'sha256', $token ),
            'expires'    => time() + ( 2 * MINUTE_IN_SECONDS ),
            'user_id'    => $user->ID,
            'user_login' => $user->user_login,
            'user_email' => $user->user_email,
            'display_name' => $user->display_name,
            'admin_caps' => $this->get_autologin_admin_caps( $user ),
        );

        $saved = $this->store_autologin_token( $staging_dir, $token, $data );
        if ( ! $saved ) return '';

        return add_query_arg( array(
            'action'      => 'stagebridge_autologin',
            'stagebridge_al_token'  => $token,
            'redirect_to'   => $staging_url . 'wp-admin/',
        ), $staging_url . 'wp-admin/admin-post.php' );
    }

    public function maybe_normalize_production_staging_options() {
        if ( $this->is_current_request_staging_environment() ) return;
        if ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ) return;
        if ( ! get_option( 'stagebridge_staging_exists', false ) ) return;

        $prod_url = $this->get_request_origin();
        if ( untrailingslashit( (string) get_option( 'siteurl', '' ) ) !== $prod_url ) {
            update_option( 'siteurl', $prod_url, false );
            StageBridge_Logger::log( 'Normalized production siteurl option to ' . $prod_url . '.', 'warning', 'core' );
        }
        if ( untrailingslashit( (string) get_option( 'home', '' ) ) !== $prod_url ) {
            update_option( 'home', $prod_url, false );
            StageBridge_Logger::log( 'Normalized production home option to ' . $prod_url . '.', 'warning', 'core' );
        }

        $expected = $this->get_expected_staging_url();
        if ( ! $expected ) return;

        $current = untrailingslashit( (string) get_option( 'stagebridge_staging_url', '' ) );
        if ( $current !== $expected ) {
            update_option( 'stagebridge_staging_url', $expected, false );
            StageBridge_Logger::log( 'Normalized production staging URL option to ' . $expected . '.', 'warning', 'core' );
        }
    }

    public function maybe_normalize_staging_options() {
        if ( ! $this->is_current_request_staging_environment() ) return;

        $expected = untrailingslashit( get_option( 'siteurl', $this->get_request_origin() ) );

        if ( untrailingslashit( (string) get_option( 'siteurl', '' ) ) !== $expected ) {
            update_option( 'siteurl', $expected, false );
            StageBridge_Logger::log( 'Normalized staging siteurl option to ' . $expected . '.', 'warning', 'core' );
        }
        if ( untrailingslashit( (string) get_option( 'home', '' ) ) !== $expected ) {
            update_option( 'home', $expected, false );
            StageBridge_Logger::log( 'Normalized staging home option to ' . $expected . '.', 'warning', 'core' );
        }
        if ( untrailingslashit( (string) get_option( 'stagebridge_staging_url', '' ) ) !== $expected ) {
            update_option( 'stagebridge_staging_url', $expected, false );
        }
        if ( ! get_option( 'stagebridge_staging_exists', false ) ) {
            update_option( 'stagebridge_staging_exists', true, false );
            StageBridge_Logger::log( 'Normalized staging environment flag on staging.', 'info', 'core' );
        }

        $production_url = defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL
            ? untrailingslashit( STAGEBRIDGE_PRODUCTION_URL )
            : $this->derive_production_url_from_staging_url( $expected );
        $settings = $this->infer_staging_request_settings( $expected, $production_url );

        if ( get_option( 'stagebridge_staging_url_mode', 'subdirectory' ) !== $settings['mode'] ) {
            update_option( 'stagebridge_staging_url_mode', $settings['mode'], false );
            StageBridge_Logger::log( 'Normalized staging URL mode to ' . $settings['mode'] . '.', 'warning', 'core' );
        }

        if ( 'subdomain' === $settings['mode'] && get_option( 'stagebridge_staging_subdomain', 'staging' ) !== $settings['subdomain'] ) {
            update_option( 'stagebridge_staging_subdomain', $settings['subdomain'], false );
            StageBridge_Logger::log( 'Normalized staging subdomain to ' . $settings['subdomain'] . '.', 'warning', 'core' );
        }
    }

    private function get_expected_staging_url() {
        $slug = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        if ( '' === $slug ) return '';

        $prod_url = defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL
            ? untrailingslashit( STAGEBRIDGE_PRODUCTION_URL )
            : $this->get_request_origin();

        return $this->build_staging_url( $prod_url, $slug );
    }

    private function get_request_origin() {
        $host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
        $scheme = is_ssl() ? 'https' : 'http';
        return $scheme . '://' . $host;
    }

    private function get_staging_path() {
        $slug = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        return trailingslashit( stagebridge_site_root_path() . $slug );
    }

    private function build_staging_url( $prod_url, $slug ) {
        $prod_url = untrailingslashit( (string) $prod_url );
        $slug     = trim( (string) $slug, '/' );
        $mode     = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );

        if ( 'subdomain' === $mode ) {
            $subdomain = sanitize_title( get_option( 'stagebridge_staging_subdomain', 'staging' ) );
            if ( '' === $subdomain ) {
                $subdomain = 'staging';
            }
            $parts  = wp_parse_url( $prod_url );
            $scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : ( is_ssl() ? 'https' : 'http' );
            $host   = ! empty( $parts['host'] ) ? $parts['host'] : wp_parse_url( home_url(), PHP_URL_HOST );
            $port   = ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
            return untrailingslashit( $scheme . '://' . $subdomain . '.' . preg_replace( '/^www\./i', '', $host ) . $port );
        }

        return untrailingslashit( $prod_url . '/' . $slug );
    }

    private function derive_production_url_from_staging_url( $staging_url ) {
        $staging_url = untrailingslashit( (string) $staging_url );
        $slug        = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        $mode        = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );

        if ( 'subdomain' === $mode ) {
            $subdomain = sanitize_title( get_option( 'stagebridge_staging_subdomain', 'staging' ) );
            $parts     = wp_parse_url( $staging_url );
            if ( ! empty( $parts['host'] ) && $subdomain && 0 === stripos( $parts['host'], $subdomain . '.' ) ) {
                $scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : ( is_ssl() ? 'https' : 'http' );
                $host   = substr( $parts['host'], strlen( $subdomain ) + 1 );
                $port   = ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
                return untrailingslashit( $scheme . '://' . $host . $port );
            }
        }

        return preg_replace( '#/' . preg_quote( $slug, '#' ) . '/?$#', '', $staging_url );
    }

    private function infer_staging_request_settings( $staging_url, $production_url ) {
        $fallback_subdomain = sanitize_title( get_option( 'stagebridge_staging_subdomain', 'staging' ) );
        if ( '' === $fallback_subdomain ) {
            $fallback_subdomain = 'staging';
        }

        $settings = array(
            'mode'      => 'subdirectory',
            'subdomain' => $fallback_subdomain,
        );

        $staging_parts = wp_parse_url( untrailingslashit( (string) $staging_url ) );
        $prod_parts    = wp_parse_url( untrailingslashit( (string) $production_url ) );
        $staging_host  = isset( $staging_parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', (string) $staging_parts['host'] ) ) : '';
        $prod_host     = isset( $prod_parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', (string) $prod_parts['host'] ) ) : '';

        if ( '' === $staging_host || '' === $prod_host || $staging_host === $prod_host ) {
            return $settings;
        }

        $suffix = '.' . $prod_host;
        if ( strlen( $staging_host ) <= strlen( $suffix ) ) {
            return $settings;
        }

        if ( 0 !== substr_compare( $staging_host, $suffix, -strlen( $suffix ), strlen( $suffix ), true ) ) {
            return $settings;
        }

        $candidate = substr( $staging_host, 0, -strlen( $suffix ) );
        $candidate = sanitize_title( $candidate );
        if ( '' === $candidate || false !== strpos( $candidate, '.' ) ) {
            return $settings;
        }

        $settings['mode']      = 'subdomain';
        $settings['subdomain'] = $candidate;

        return $settings;
    }

    /**
     * Consume a stagebridge_al_token token on the staging side.
     */
    public function handle_autologin() {
        if ( ! defined( 'STAGEBRIDGE_IS_STAGING' ) || ! STAGEBRIDGE_IS_STAGING ) return;
        $raw_token = isset( $_GET['stagebridge_al_token'] ) ? wp_unslash( $_GET['stagebridge_al_token'] ) : '';
        if ( '' === $raw_token ) return;

        $token = sanitize_text_field( $raw_token );
        $data  = $this->consume_autologin_token( stagebridge_site_root_path(), $token );

        if ( ! $data || empty( $data['user_id'] ) ) {
            wp_die( 'This login link has expired or is invalid. Please go back and try again.', 'Login Failed', array( 'response' => 403 ) );
        }

        $user = get_user_by( 'id', (int) $data['user_id'] );
        if ( ! $user && ! empty( $data['user_login'] ) ) {
            $user = get_user_by( 'login', sanitize_user( $data['user_login'] ) );
        }
        if ( ! $user && ! empty( $data['user_email'] ) ) {
            $user = get_user_by( 'email', sanitize_email( $data['user_email'] ) );
        }
        if ( ! $user ) {
            $user_id = wp_insert_user( array(
                'user_login'   => sanitize_user( $data['user_login'] ?? 'stagebridge-admin' ),
                'user_email'   => sanitize_email( $data['user_email'] ?? get_option( 'admin_email' ) ),
                'display_name' => sanitize_text_field( $data['display_name'] ?? $data['user_login'] ?? 'StageBridge Admin' ),
                'user_pass'    => wp_generate_password( 32, true, true ),
                'role'         => 'administrator',
            ) );
            if ( ! is_wp_error( $user_id ) ) {
                $user = get_user_by( 'id', (int) $user_id );
            }
        }
        if ( $user && $this->staging_user_needs_admin_repair( $user ) ) {
            $admin_caps = $this->get_staging_admin_caps( $data );
            $this->force_staging_admin_caps( $user->ID, $admin_caps );
            clean_user_cache( $user->ID );
            $user = get_user_by( 'id', $user->ID );
        }
        if ( ! $user || ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'edit_pages' ) ) {
            wp_die( 'Could not prepare an administrator account on staging.', 'Login Failed', array( 'response' => 403 ) );
        }

        // Log the user in.
        wp_clear_auth_cookie();
        wp_set_current_user( $user->ID );
        wp_set_auth_cookie( $user->ID, true );

        StageBridge_Logger::log( "Auto-login: {$user->user_login} logged into staging.", 'info', 'autologin' );

        $raw_redirect = isset( $_GET['redirect_to'] ) ? wp_unslash( $_GET['redirect_to'] ) : '';
        $redirect = '' !== $raw_redirect
            ? esc_url_raw( $raw_redirect )
            : admin_url();

        wp_safe_redirect( $redirect );
        exit;
    }

    private function get_autologin_dir( $site_root ) {
        return trailingslashit( $site_root ) . stagebridge_uploads_relative_path( 'stagebridge/autologin' );
    }

    private function get_autologin_file( $site_root, $token ) {
        return $this->get_autologin_dir( $site_root ) . '/' . hash( 'sha256', $token ) . '.php';
    }

    private function store_autologin_token( $staging_dir, $token, $data ) {
        $dir = $this->get_autologin_dir( $staging_dir );
        if ( ! wp_mkdir_p( $dir ) ) return false;

        stagebridge_write_local_file( $dir . '/.htaccess', $this->get_autologin_htaccess() );
        if ( ! file_exists( $dir . '/index.php' ) ) {
            stagebridge_write_local_file( $dir . '/index.php', "<?php\nif ( ! defined( 'ABSPATH' ) ) {\n    exit;\n}\n" );
        }
        $this->prune_autologin_tokens( $dir );

        return stagebridge_write_local_file(
            $this->get_autologin_file( $staging_dir, $token ),
            "<?php exit; ?>\n" . wp_json_encode( $data )
        );
    }

    private function consume_autologin_token( $site_root, $token ) {
        $file = $this->get_autologin_file( $site_root, $token );
        if ( ! file_exists( $file ) ) return false;

        $data = $this->read_autologin_token_file( $file );
        wp_delete_file( $file ); // single-use, even for expired or malformed files.

        if ( ! is_array( $data ) || empty( $data['token_sha256'] ) || empty( $data['expires'] ) ) {
            return false;
        }
        if ( time() > (int) $data['expires'] ) {
            return false;
        }
        $valid = hash_equals( $data['token_sha256'], hash( 'sha256', $token ) );
        if ( ! $valid ) {
            return false;
        }

        return $data;
    }

    private function prune_autologin_tokens( $dir ) {
        foreach ( glob( trailingslashit( $dir ) . '*.php' ) ?: array() as $file ) {
            if ( 'index.php' === wp_basename( $file ) ) {
                continue;
            }
            $data = $this->read_autologin_token_file( $file );
            if ( ! is_array( $data ) || empty( $data['expires'] ) || time() > (int) $data['expires'] ) {
                wp_delete_file( $file );
            }
        }
    }

    private function read_autologin_token_file( $file ) {
        $contents = stagebridge_read_local_file( $file );
        $newline  = strpos( $contents, "\n" );
        if ( false === $newline || '<?php exit; ?>' !== trim( substr( $contents, 0, $newline ) ) ) {
            return array();
        }

        $data = json_decode( substr( $contents, $newline + 1 ), true );
        return is_array( $data ) ? $data : array();
    }

    private function get_autologin_htaccess() {
        return "DirectoryIndex index.php\n" .
            "<IfModule mod_authz_core.c>\n" .
            "<FilesMatch \"\\.json$\">\nRequire all denied\n</FilesMatch>\n" .
            "</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n" .
            "<FilesMatch \"\\.json$\">\nOrder allow,deny\nDeny from all\n</FilesMatch>\n" .
            "</IfModule>\n";
    }

    private function force_staging_admin_caps( $user_id, $caps = array() ) {
        global $wpdb;

        update_user_meta( $user_id, $wpdb->prefix . 'capabilities', $caps ? $caps : $this->get_staging_admin_caps() );
        update_user_meta( $user_id, $wpdb->prefix . 'user_level', 10 );
    }

    private function get_autologin_admin_caps( $user ) {
        $caps = array();

        foreach ( (array) $user->allcaps as $cap => $grant ) {
            if ( $grant ) {
                $caps[ $cap ] = true;
            }
        }

        return $caps;
    }

    private function get_staging_admin_caps( $data = array() ) {
        $caps = array( 'administrator' => true );

        if ( ! empty( $data['admin_caps'] ) && is_array( $data['admin_caps'] ) ) {
            foreach ( $data['admin_caps'] as $cap => $grant ) {
                if ( $grant ) {
                    $caps[ sanitize_key( $cap ) ] = true;
                }
            }
        }

        $role = wp_roles()->get_role( 'administrator' );
        if ( $role ) {
            foreach ( (array) $role->capabilities as $cap => $grant ) {
                if ( $grant ) {
                    $caps[ $cap ] = true;
                }
            }
        }

        foreach ( $this->get_default_admin_caps() as $cap ) {
            $caps[ $cap ] = true;
        }

        return $caps;
    }

    private function get_default_admin_caps() {
        return array(
            'read', 'manage_options', 'edit_pages', 'edit_others_pages', 'edit_published_pages',
            'publish_pages', 'delete_pages', 'delete_others_pages', 'delete_published_pages',
            'read_private_pages', 'edit_posts', 'edit_others_posts', 'edit_published_posts',
            'publish_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts',
            'read_private_posts', 'upload_files', 'edit_theme_options', 'activate_plugins',
            'install_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins', 'switch_themes',
            'install_themes', 'update_themes', 'delete_themes', 'edit_users', 'list_users',
            'create_users', 'delete_users', 'promote_users', 'remove_users', 'manage_categories',
            'moderate_comments', 'import', 'export', 'unfiltered_html',
            'level_0', 'level_1', 'level_2', 'level_3', 'level_4', 'level_5',
            'level_6', 'level_7', 'level_8', 'level_9', 'level_10',
        );
    }

    private function staging_user_needs_admin_repair( $user ) {
        if ( ! $user || ! $user->exists() ) {
            return false;
        }

        if ( ! in_array( 'administrator', (array) $user->roles, true ) ) {
            return true;
        }

        return ! user_can( $user, 'manage_options' ) || ! user_can( $user, 'edit_pages' );
    }
}
