<?php
/**
 * StageBridge_Admin — Admin menu registration, page routing, and AJAX handler wiring.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Admin {

    public function __construct() {
        add_action( 'admin_menu',            array( $this, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'admin_notices',         array( $this, 'admin_notices' ) );

        // Polling endpoint gets its own early hook so it can close the session
        // before WordPress acquires a session lock — this prevents the poll from
        // being blocked behind a running operation (the session lock deadlock).
        add_action( 'wp_ajax_stagebridge_get_progress', array( $this, 'handle_get_progress' ), 1 );

        // All other AJAX handlers.
        // Selector endpoints — session released immediately.
        add_action( 'wp_ajax_stagebridge_get_file_tree', array( $this, 'handle_get_file_tree' ), 1 );
        add_action( 'wp_ajax_stagebridge_get_db_tables', array( $this, 'handle_get_db_tables' ), 1 );

        $ajax_actions = array(
            'stagebridge_clone_init',
            'stagebridge_clone_chunk',
            'stagebridge_clone_finish',
            'stagebridge_clone_abort',
            'stagebridge_operation_preview',
            'stagebridge_operation_kill',
            'stagebridge_sync_files_init',
            'stagebridge_sync_files_step',
            'stagebridge_sync_files_abort',
            'stagebridge_sync',
            'stagebridge_push_request',
            'stagebridge_push_resume_status',
            'stagebridge_push_init',
            'stagebridge_push_step',
            'stagebridge_push_confirm',
            'stagebridge_backup_init',
            'stagebridge_backup_chunk',
            'stagebridge_backup_finish',
            'stagebridge_backup_abort',
            'stagebridge_backup_create',
            'stagebridge_backup_restore',
            'stagebridge_backup_restore_preflight',
            'stagebridge_backup_restore_init',
            'stagebridge_backup_restore_step',
            'stagebridge_backup_restore_abort',
            'stagebridge_backup_delete',
            'stagebridge_backup_delete_bulk',
            'stagebridge_delete_staging',
            'stagebridge_save_settings',
            'stagebridge_save_selection_preferences',
            'stagebridge_clear_logs',
            'stagebridge_get_status',
            'stagebridge_staging_diagnostic',
            'stagebridge_get_autologin_url',
        );
        foreach ( $ajax_actions as $action ) {
            add_action( 'wp_ajax_' . $action, array( $this, 'handle_ajax' ) );
        }
    }

    // ----------------------------------------------------------------
    // Menu
    // ----------------------------------------------------------------

    public function register_menu() {
        add_menu_page(
            'StageBridge',
            'StageBridge',
            'manage_options',
            'stagebridge',
            array( $this, 'render_dashboard' ),
            'dashicons-controls-repeat',
            75
        );

        add_submenu_page( 'stagebridge', 'Dashboard',  'Dashboard',  'manage_options', 'stagebridge',          array( $this, 'render_dashboard' ) );
        add_submenu_page( 'stagebridge', 'Backups',    'Backups',    'manage_options', 'stagebridge-backups',  array( $this, 'render_backups' ) );
        add_submenu_page( 'stagebridge', 'Settings',   'Settings',   'manage_options', 'stagebridge-settings', array( $this, 'render_settings' ) );
        add_submenu_page( 'stagebridge', 'Logs',       'Logs',       'manage_options', 'stagebridge-logs',     array( $this, 'render_logs' ) );
    }

    // ----------------------------------------------------------------
    // Asset enqueuing
    // ----------------------------------------------------------------

    public function enqueue_assets( $hook ) {
        if ( strpos( $hook, 'stagebridge' ) === false ) return;

        $asset_base = $this->get_request_plugin_url();

        wp_enqueue_style(
            'stagebridge-admin',
            $asset_base . 'admin/css/admin.css',
            array(),
            STAGEBRIDGE_VERSION
        );

        wp_enqueue_script(
            'stagebridge-admin',
            $asset_base . 'admin/js/admin.js',
            array(),       // No jQuery dependency — pure vanilla JS
            STAGEBRIDGE_VERSION,
            false          // Load in <head> so the script tag appears AFTER wp_localize_script
        );

        // wp_localize_script must be called AFTER wp_enqueue_script.
        // It inlines var StageBridge = {...} immediately before the <script> tag,
        // guaranteeing StageBridge is defined when admin.js executes.

        wp_localize_script( 'stagebridge-admin', 'StageBridge', array(
            'ajax_url'        => $this->get_request_admin_url( 'admin-ajax.php' ),
            'nonce'           => wp_create_nonce( 'stagebridge_nonce' ),
            'plugin_url'      => $asset_base,
            'staging_url'     => $this->get_expected_staging_url(),
            'default_excludes'=> StageBridge_Filesystem::get_default_excludes(),
            'retry_attempts'  => max( 1, min( 10, (int) get_option( 'stagebridge_retry_attempts', 3 ) ) ),
            'file_batch_size' => max( 25, min( 1000, (int) get_option( 'stagebridge_file_batch_size', 150 ) ) ),
            'batch_cooldown'  => max( 0, min( 5000, (int) get_option( 'stagebridge_batch_cooldown_ms', 500 ) ) ),
            'strings'         => array(
                'confirm_push'      => 'WARNING: This will overwrite your live production site with staging data. This cannot be undone. Are you absolutely sure?',
                'confirm_delete'    => 'Are you sure you want to delete the staging environment? This will remove all staging files and database tables.',
                'confirm_restore'   => 'Are you sure you want to restore this backup? Current data will be overwritten.',
                'working'           => 'Working...',
                'done'              => 'Done.',
                'error'             => 'An error occurred. Check the logs for details.',
            ),
        ) );
    }

    private function get_request_origin() {
        $host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
        $scheme = is_ssl() ? 'https' : 'http';
        return $scheme . '://' . $host;
    }

    private function is_request_for_staging() {
        if ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ) {
            return true;
        }
        $slug = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        $path        = wp_parse_url( $request_uri, PHP_URL_PATH );
        $path = '/' . trim( (string) $path, '/' ) . '/';
        return '' !== $slug && false !== strpos( $path, '/' . $slug . '/' );
    }

    private function get_request_base_url() {
        $slug = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        $mode = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );
        $path = $this->is_request_for_staging() && 'subdirectory' === $mode && '' !== $slug ? '/' . $slug : '';
        return untrailingslashit( $this->get_request_origin() . $path );
    }

    private function post_text( $key, $default = '' ) {
        return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
    }

    private function post_key( $key, $default = '' ) {
        return isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : $default;
    }

    private function post_int( $key, $default = 0 ) {
        return isset( $_POST[ $key ] ) ? (int) wp_unslash( $_POST[ $key ] ) : $default;
    }

    private function post_bool( $key ) {
        if ( ! isset( $_POST[ $key ] ) ) {
            return false;
        }
        $value = strtolower( trim( (string) wp_unslash( $_POST[ $key ] ) ) );
        return in_array( $value, array( '1', 'true', 'yes', 'on' ), true );
    }

    private function post_json_array( $key, $default = array() ) {
        if ( ! isset( $_POST[ $key ] ) ) {
            return $default;
        }
        $decoded = json_decode( wp_unslash( $_POST[ $key ] ), true );
        return is_array( $decoded ) ? $this->sanitize_json_array( $decoded ) : $default;
    }

    private function sanitize_json_array( $value ) {
        $clean = array();

        foreach ( $value as $key => $item ) {
            $clean_key = is_int( $key ) ? $key : sanitize_key( $key );
            if ( is_array( $item ) ) {
                $clean[ $clean_key ] = $this->sanitize_json_array( $item );
            } elseif ( is_bool( $item ) || is_int( $item ) || is_float( $item ) || null === $item ) {
                $clean[ $clean_key ] = $item;
            } else {
                $clean[ $clean_key ] = sanitize_text_field( (string) $item );
            }
        }

        return $clean;
    }

    private function get_request_admin_url( $path = '' ) {
        $path = ltrim( (string) $path, '/' );
        return '' === $path ? admin_url() : admin_url( $path );
    }

    private function get_request_plugin_url() {
        return trailingslashit( plugins_url( '', STAGEBRIDGE_PLUGIN_FILE ) );
    }

    private function get_expected_staging_url() {
        $slug = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        if ( '' === $slug ) {
            return '';
        }
        $prod_url = defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL
            ? untrailingslashit( STAGEBRIDGE_PRODUCTION_URL )
            : $this->get_request_origin();
        $mode = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );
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

    // ----------------------------------------------------------------
    // Page renderers
    // ----------------------------------------------------------------

    public function render_dashboard() {
        include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/dashboard.php';
    }

    public function render_backups() {
        $backup              = new StageBridge_Backup();
        $stagebridge_backups = $backup->list_backups();
        include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/backups.php';
    }

    public function render_settings() {
        include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/settings.php';
    }

    public function render_logs() {
        $logs = StageBridge_Logger::get_logs( 300 );
        include STAGEBRIDGE_PLUGIN_DIR . 'admin/views/logs.php';
    }

    // ----------------------------------------------------------------
    // Admin notices
    // ----------------------------------------------------------------

    public function admin_notices() {
        $is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
        if ( $is_staging || get_option( 'stagebridge_staging_exists' ) ) {
            $staging_url = $is_staging ? get_option( 'siteurl', '' ) : get_option( 'stagebridge_staging_url', '' );
            echo '<div class="notice notice-info is-dismissible"><p>';
            echo '<strong>StageBridge:</strong> Your staging site is active. ';
            if ( $staging_url ) {
                echo '<a href="' . esc_url( $staging_url ) . '">View Staging</a> &middot; ';
            }
            echo '<a href="' . esc_url( admin_url( 'admin.php?page=stagebridge' ) ) . '">Manage</a>';
            echo '</p></div>';
        }
    }

    // ----------------------------------------------------------------
    // Progress polling endpoint (session-lock-free)
    // ----------------------------------------------------------------

    /**
     * Dedicated handler for the progress polling endpoint.
     *
     * Called at priority 1 — before WordPress does anything that would hold a
     * session lock. We close the session immediately so this request never
     * queues behind a long-running operation.
     */
    public function handle_get_progress() {
        // Release the PHP session lock right away so the operation request
        // (which runs in parallel) is never blocked waiting for us.
        if ( session_status() === PHP_SESSION_ACTIVE ) {
            session_write_close();
        }

        if ( ! check_ajax_referer( 'stagebridge_nonce', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Invalid nonce.' ) );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
        }

        wp_send_json_success( StageBridge_Progress::get_for_response() );
    }

    // ----------------------------------------------------------------
    // File tree handler (for backup selector)
    // ----------------------------------------------------------------

    public function handle_get_file_tree() {
        if ( session_status() === PHP_SESSION_ACTIVE ) session_write_close();
        check_ajax_referer( 'stagebridge_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        $rel_path  = $this->post_text( 'path' );
        $source    = $this->post_text( 'source', 'production' );
        $context   = $this->post_key( 'context' );
        $preference_context = $this->normalize_selection_context(
            $this->post_key( 'preference_context' ),
            $source
        );
        $selection_preferences = $this->get_selection_preferences( $preference_context );
        $abs_base  = realpath( $this->get_source_base_path( $source ) );
        $full_path = $rel_path
            ? realpath( $abs_base . DIRECTORY_SEPARATOR . ltrim( $rel_path, '/\\' ) )
            : $abs_base;

        if ( ! $full_path || strpos( $full_path, $abs_base ) !== 0 || ! is_dir( $full_path ) ) {
            wp_send_json_error( array( 'message' => 'Invalid path.' ) );
        }

        // Standard WordPress files/folders at the install root.
        // Anything NOT in this list at root level is non-WP and unchecked by default.
        $wp_root_items = array(
            'wp-admin', 'wp-content', 'wp-includes',
            'index.php', 'wp-activate.php', 'wp-blog-header.php',
            'wp-comments-post.php', 'wp-config.php', 'wp-config-sample.php',
            'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php',
            'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php',
            'xmlrpc.php', '.htaccess', 'robots.txt', 'readme.html',
            'license.txt', 'wp-config-sample.php',
        );

        $is_root       = ( '' === $rel_path );
        $backups_rel   = StageBridge_Backup::get_backup_relative_path();
        $staging_slug  = get_option( 'stagebridge_staging_slug', 'staging' );
        $large_file_context = in_array( $context, array( 'backup', 'clone', 'sync', 'push' ), true );
        $large_file_threshold = StageBridge_Filesystem::get_large_file_threshold();
        $fs = new StageBridge_Filesystem();
        $automatic_excludes = $this->get_automatic_file_excludes( $fs, $abs_base, $context );

        $entries = is_readable( $full_path ) ? scandir( $full_path ) : false;
        if ( false === $entries ) {
            wp_send_json_success( array( 'items' => array() ) );
            return;
        }

        $dirs  = array();
        $files = array();

        foreach ( $entries as $entry ) {
            if ( '.' === $entry || '..' === $entry ) continue;

            $item_full = $full_path . DIRECTORY_SEPARATOR . $entry;
            $item_rel  = $rel_path ? ltrim( $rel_path, '/' ) . '/' . $entry : $entry;

            // Determine default checked state.
            // false = unchecked by default, true = checked by default.
            $default_checked = true;
            $automatic_excluded = $this->is_excluded_rel_path( $item_rel, $automatic_excludes );
            $remembered_excluded = $this->is_remembered_path_excluded( $item_rel, $selection_preferences['excluded_paths'] );

            if ( $automatic_excluded ) {
                $default_checked = false;
            }
            if ( $is_root && ! in_array( $entry, $wp_root_items, true ) ) {
                // Non-WordPress item at root level.
                $default_checked = false;
            }
            if ( $item_rel === $backups_rel || $item_rel === $staging_slug ) {
                // Backup store and staging folder — always exclude by default.
                $default_checked = false;
            }
            if ( '' === $rel_path && in_array( $context, array( 'sync', 'push' ), true ) && in_array( $entry, array( 'wp-config.php', '.htaccess' ), true ) ) {
                // Environment-sensitive files are visible but unchecked by default for sync/push.
                $default_checked = false;
            }
            // Archive/export/log files anywhere — unchecked by default.
            if ( ! is_dir( $item_full ) && preg_match( '/\.(zip|tar|tar\.gz|tgz|gz|sql|sql\.gz|wpress|log)$/i', $entry ) ) {
                $default_checked = false;
            }
            if ( $remembered_excluded ) {
                $default_checked = false;
            }

            if ( is_dir( $item_full ) ) {
                $children = is_readable( $item_full ) ? scandir( $item_full ) : false;
                $count    = false !== $children ? max( 0, count( $children ) - 2 ) : 0;
                $dirs[]   = array(
                    'name'            => $entry,
                    'rel'             => $item_rel,
                    'type'            => 'dir',
                    'child_count'     => $count,
                    'has_children'    => $count > 0,
                    'default_checked' => $default_checked,
                    'automatic_excluded' => $automatic_excluded,
                    'remembered_excluded' => $remembered_excluded,
                );
            } else {
                $file_size = is_file( $item_full ) ? (int) filesize( $item_full ) : 0;
                $files[] = array(
                    'name'            => $entry,
                    'rel'             => $item_rel,
                    'type'            => 'file',
                    'size'            => $file_size,
                    'is_large'        => $large_file_context && $file_size >= $large_file_threshold,
                    'default_checked' => $default_checked,
                    'automatic_excluded' => $automatic_excluded,
                    'remembered_excluded' => $remembered_excluded,
                );
            }
        }

        usort( $dirs,  function( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );
        usort( $files, function( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );

        $response = array(
            'items'   => array_merge( $dirs, $files ),
            'is_root' => $is_root,
        );

        if ( $is_root ) {
            $summary_excludes = array_values( array_unique( array_merge(
                $automatic_excludes,
                $selection_preferences['excluded_paths']
            ) ) );
            $summary = $this->get_source_file_summary(
                $abs_base,
                $summary_excludes,
                $large_file_context ? $large_file_threshold : 0
            );
            $response['summary'] = array(
                'file_count' => $summary['file_count'],
                'total_size' => $summary['total_size'],
                'total_size_formatted' => $fs->format_size( $summary['total_size'] ),
                'large_file_count' => $summary['large_file_count'],
                'large_file_size' => $summary['large_file_size'],
                'large_file_size_formatted' => $fs->format_size( $summary['large_file_size'] ),
                'large_file_threshold' => $large_file_threshold,
                'large_file_threshold_formatted' => $fs->format_size( $large_file_threshold ),
                'large_file_examples' => $summary['large_file_examples'],
                'large_files' => $summary['large_files'],
                'automatic_exclusions' => $automatic_excludes,
                'remembered_exclusions' => $selection_preferences['excluded_paths'],
            );
            $response['remembered_excluded_paths'] = $selection_preferences['excluded_paths'];
        }

        wp_send_json_success( $response );
    }

    // ----------------------------------------------------------------
    // DB tables handler (for backup selector)
    // ----------------------------------------------------------------

    public function handle_get_db_tables() {
        if ( session_status() === PHP_SESSION_ACTIVE ) session_write_close();
        check_ajax_referer( 'stagebridge_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error();

        global $wpdb;
        $source = $this->post_text( 'source', 'production' );
        $prefix = $this->get_source_db_prefix( $source );
        $preference_context = $this->normalize_selection_context(
            $this->post_key( 'preference_context' ),
            $source
        );
        $selection_preferences = $this->get_selection_preferences( $preference_context );
        $remembered_excluded = array_fill_keys(
            array_map( 'strval', (array) $selection_preferences['excluded_table_suffixes'] ),
            true
        );

        $db     = new StageBridge_Database();
        $tables = $db->get_table_info( $prefix );
        $large_count = 0;
        $large_size  = 0;
        $automatic_excluded_tables = array();
        $remembered_excluded_tables = array();
        foreach ( $tables as &$table ) {
            $name   = (string) ( $table['name'] ?? '' );
            $suffix = 0 === strpos( $name, $prefix ) ? substr( $name, strlen( $prefix ) ) : $name;
            $policy_default = ! empty( $table['default_selected'] );
            $base_default = $policy_default && ! isset( $remembered_excluded[ $suffix ] );
            $size_policy_applies = ! empty( $table['is_large'] ) && empty( $table['is_essential'] );
            $table['base_default_selected'] = $base_default;
            $table['remembered_excluded']   = isset( $remembered_excluded[ $suffix ] );
            $table['default_selected']      = $base_default && ! $size_policy_applies;
            $table['automatic_excluded']    = ! $policy_default || $size_policy_applies;
            if ( $table['automatic_excluded'] ) {
                $automatic_excluded_tables[] = $name;
            }
            if ( $table['remembered_excluded'] ) {
                $remembered_excluded_tables[] = $name;
            }
            if ( $size_policy_applies ) {
                $large_count++;
                $large_size += (int) ( $table['size'] ?? 0 );
            }
        }
        unset( $table );

        wp_send_json_success( array(
            'tables' => $tables,
            'prefix' => $prefix,
            'large_table_count' => $large_count,
            'large_table_size' => $large_size,
            'large_table_threshold' => StageBridge_Database::get_large_table_threshold(),
            'automatic_excluded_tables' => $automatic_excluded_tables,
            'remembered_excluded_tables' => $remembered_excluded_tables,
        ) );
    }

    // ----------------------------------------------------------------
    // AJAX dispatcher
    // ----------------------------------------------------------------

    public function handle_ajax() {
        check_ajax_referer( 'stagebridge_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
        }

        // Release the PHP session lock before doing any real work.
        // This is critical: without it, any parallel polling request (stagebridge_get_progress)
        // is blocked waiting for this session to finish — causing both to hang.
        if ( session_status() === PHP_SESSION_ACTIVE ) {
            session_write_close();
        }

        $action = str_replace( 'stagebridge_', '', $this->post_key( 'action' ) );

        switch ( $action ) {

            case 'clone_init':
                $cloner         = new StageBridge_Cloner();
                $excluded_paths = $this->post_json_array( 'excluded_paths' );
                $result         = $cloner->clone_init( array(
                    'staging_slug'   => $this->post_text( 'staging_slug', 'staging' ),
                    'staging_url_mode' => $this->post_text( 'staging_url_mode', 'subdirectory' ),
                    'staging_subdomain' => $this->post_text( 'staging_subdomain', 'staging' ),
                    'excluded_paths' => $excluded_paths,
                    'selected_tables' => '' !== $this->post_text( 'selected_tables' )
                        ? $this->post_json_array( 'selected_tables' )
                        : null,
                    'include_large_files' => $this->post_bool( 'include_large_files' ),
                    'include_large_tables' => $this->post_bool( 'include_large_tables' ),
                ) );
                $this->send_result( $result, 'Clone initialised.', true );
                break;

            case 'clone_chunk':
                $cloner = new StageBridge_Cloner();
                $result = $cloner->clone_chunk(
                    $this->post_text( 'job_id' ),
                    $this->post_int( 'batch_size' )
                );
                $this->send_result( $result, 'Chunk copied.', true );
                break;

            case 'clone_finish':
                $cloner = new StageBridge_Cloner();
                $result = $cloner->clone_finish(
                    $this->post_text( 'job_id' ),
                    $this->post_int( 'batch_size' )
                );
                $this->send_result( $result, 'Clone complete.', true );
                break;

            case 'clone_abort':
                $cloner = new StageBridge_Cloner();
                $result = $cloner->abort_job( $this->post_text( 'job_id' ) );
                $this->send_result( $result, 'Incomplete clone cleaned up.', true );
                break;

            case 'operation_preview':
                $excluded_paths  = $this->post_json_array( 'excluded_paths' );
                $selected_tables = '' !== $this->post_text( 'selected_tables' )
                    ? $this->post_json_array( 'selected_tables' )
                    : null;
                $result = $this->operation_preview(
                    $this->post_text( 'operation', 'sync' ),
                    $excluded_paths,
                    $selected_tables,
                    $this->post_bool( 'include_large_files' ),
                    $this->post_bool( 'include_large_tables' )
                );
                $this->send_result( $result, 'Preview ready.', true );
                break;

            case 'operation_kill':
                $result = $this->kill_running_operation(
                    $this->post_text( 'operation' ),
                    $this->post_text( 'job_id' )
                );
                $this->send_result( $result, 'Running operation cleared.', true );
                break;

            case 'sync':
                $sync            = new StageBridge_Sync();
                $excluded_paths  = $this->post_json_array( 'excluded_paths' );
                $selected_tables = '' !== $this->post_text( 'selected_tables' )
                    ? $this->post_json_array( 'selected_tables' )
                    : null;
                $result = $sync->run(
                    $this->post_bool( 'backup_first' ),
                    $excluded_paths,
                    $selected_tables,
                    $this->post_text( 'pre_backup_id' ),
                    $this->post_text( 'file_job_id' ),
                    $this->post_bool( 'include_large_files' )
                );
                $this->send_result( $result, 'Production synced to staging.', true );
                break;

            case 'sync_files_init':
                $sync   = new StageBridge_Sync();
                $result = $sync->prepare_file_job(
                    $this->post_json_array( 'excluded_paths' ),
                    $this->post_bool( 'include_large_files' )
                );
                $this->send_result( $result, 'Sync file transfer prepared.', true );
                break;

            case 'sync_files_step':
                $sync   = new StageBridge_Sync();
                $result = $sync->step_file_job(
                    $this->post_text( 'job_id' ),
                    $this->post_int( 'batch_size' )
                );
                $this->send_result( $result, 'Sync file batch complete.', true );
                break;

            case 'sync_files_abort':
                $sync   = new StageBridge_Sync();
                $result = $sync->abort_file_job( $this->post_text( 'job_id' ) );
                $this->send_result( $result, 'Incomplete sync file transfer cleaned up.', true );
                break;

            case 'push_request':
                // Return a short-lived token the user must confirm with.
                $push  = new StageBridge_Push();
                $token = $push->generate_push_token();
                wp_send_json_success( array( 'token' => $token, 'message' => 'Please confirm the push operation.' ) );
                break;

            case 'push_resume_status':
                $push = new StageBridge_Push();
                wp_send_json_success( array( 'job_id' => $push->get_resumable_job_id() ) );
                break;

            case 'push_init':
                $push            = new StageBridge_Push();
                $excluded_paths  = $this->post_json_array( 'excluded_paths' );
                $selected_tables = '' !== $this->post_text( 'selected_tables' )
                    ? $this->post_json_array( 'selected_tables' )
                    : null;
                $result = $push->init_job( array(
                    'push_files'      => $this->post_bool( 'push_files' ),
                    'push_db'         => $this->post_bool( 'push_db' ),
                    'token'           => $this->post_text( 'token' ),
                    'excluded_paths'  => $excluded_paths,
                    'selected_tables' => $selected_tables,
                    'force_overwrite' => $this->post_bool( 'force_overwrite' ),
                    'include_live_store_data' => $this->post_bool( 'include_live_store_data' ),
                    'include_large_files' => $this->post_bool( 'include_large_files' ),
                    'include_large_tables' => $this->post_bool( 'include_large_tables' ),
                    'skip_pre_backup' => $this->post_bool( 'skip_pre_backup' ),
                    'pre_backup_id'   => $this->post_text( 'pre_backup_id' ),
                    'pre_backup_dir'  => $this->post_text( 'pre_backup_dir' ),
                ) );
                $this->send_result( $result, 'Push initialised.', true );
                break;

            case 'push_step':
                $push   = new StageBridge_Push();
                $result = $push->step_job(
                    $this->post_text( 'job_id' ),
                    $this->post_int( 'batch_size' )
                );
                $this->send_result( $result, 'Push step complete.', true );
                break;

            case 'push_confirm':
                $this->send_result(
                    new WP_Error( 'stepped_push_required', 'Please refresh StageBridge and start the push again using the resumable push flow.' ),
                    '',
                    true
                );
                break;

            case 'backup_init':
                $backup          = new StageBridge_Backup();
                $excluded_paths  = $this->post_json_array( 'excluded_paths' );
                $selected_tables = '' !== $this->post_text( 'selected_tables' )
                    ? $this->post_json_array( 'selected_tables' )
                    : null;
                $result = $backup->backup_init(
                    $this->post_text( 'backup_type', 'full' ),
                    $this->post_text( 'backup_label' ),
                    $this->post_text( 'backup_source', 'production' ),
                    $excluded_paths,
                    $selected_tables,
                    $this->post_bool( 'include_large_files' ),
                    $this->post_bool( 'include_large_tables' )
                );
                $this->send_result( $result, 'Backup initialised.', true );
                break;

            case 'backup_chunk':
                $backup = new StageBridge_Backup();
                $result = $backup->backup_chunk(
                    $this->post_text( 'job_id' ),
                    $this->post_int( 'batch_size' )
                );
                $this->send_result( $result, 'Chunk processed.', true );
                break;

            case 'backup_finish':
                $backup = new StageBridge_Backup();
                $result = $backup->backup_finish(
                    $this->post_text( 'job_id' ),
                    $this->post_int( 'batch_size' )
                );
                $this->send_result( $result, 'Backup complete.', true );
                break;

            case 'backup_abort':
                $backup = new StageBridge_Backup();
                $result = $backup->backup_abort( $this->post_text( 'job_id' ) );
                $this->send_result( $result, 'Incomplete backup cleaned up.', true );
                break;

            case 'backup_create':
                // Legacy single-call path — only used for DB-only backups now.
                // File backups go through init/chunk/finish via JS.
                $backup = new StageBridge_Backup();
                $type   = $this->post_text( 'backup_type', 'db' );
                $source = $this->post_text( 'backup_source', 'production' );
                $label  = $this->post_text( 'backup_label' );
                $owner  = 'backup_db_' . wp_generate_password( 12, false );
                $lock   = new StageBridge_Operation_Lock();
                $locked = $lock->acquire( 'backup', $owner );
                if ( is_wp_error( $locked ) ) {
                    $this->send_result( $locked, '' );
                    break;
                }
                register_shutdown_function( function() use ( $lock, $owner ) {
                    $lock->release( $owner );
                } );
                $manifest = $backup->create_db_only( $label, $source );
                $lock->release( $owner );
                $this->send_result( $manifest, 'Backup created.', true );
                break;

            case 'backup_restore_init':
                $backup = new StageBridge_Backup();
                $result = $backup->restore_init(
                    $this->post_text( 'backup_id' ),
                    $this->post_text( 'pre_restore_backup_id' )
                );
                $this->send_result( $result, 'Restore initialised.', true );
                break;

            case 'backup_restore_preflight':
                $backup = new StageBridge_Backup();
                $result = $backup->restore_preflight( $this->post_text( 'backup_id' ) );
                $this->send_result( $result, 'Restore preflight ready.', true );
                break;

            case 'backup_restore_step':
                $backup = new StageBridge_Backup();
                $result = $backup->restore_step( $this->post_text( 'job_id' ), $this->post_int( 'batch_size' ) );
                $this->send_result( $result, 'Restore step complete.', true );
                break;

            case 'backup_restore_abort':
                $backup = new StageBridge_Backup();
                $result = $backup->restore_abort( $this->post_text( 'job_id' ) );
                $this->send_result( $result, 'Restore lock released.', true );
                break;

            case 'backup_restore':
                $this->send_result( new WP_Error( 'stepped_restore_required', 'Please refresh StageBridge and restart the restore using the resumable restore flow.' ), '' );
                break;

            case 'backup_delete':
                $backup = new StageBridge_Backup();
                $owner  = 'backup_delete_' . wp_generate_password( 12, false );
                $lock   = new StageBridge_Operation_Lock();
                $locked = $lock->acquire( 'backup_delete', $owner );
                if ( is_wp_error( $locked ) ) {
                    $this->send_result( $locked, '' );
                    break;
                }
                register_shutdown_function( function() use ( $lock, $owner ) {
                    $lock->release( $owner );
                } );
                $result = $backup->delete( $this->post_text( 'backup_id' ) );
                $lock->release( $owner );
                $this->send_result( $result, 'Backup deleted.' );
                break;

            case 'backup_delete_bulk':
                $backup = new StageBridge_Backup();
                $ids = $this->post_json_array( 'backup_ids' );
                if ( ! is_array( $ids ) || empty( $ids ) ) {
                    $this->send_result( new WP_Error( 'no_backups_selected', 'No backups selected.' ), '' );
                    break;
                }

                $owner  = 'backup_delete_' . wp_generate_password( 12, false );
                $lock   = new StageBridge_Operation_Lock();
                $locked = $lock->acquire( 'backup_delete', $owner );
                if ( is_wp_error( $locked ) ) {
                    $this->send_result( $locked, '' );
                    break;
                }
                register_shutdown_function( function() use ( $lock, $owner ) {
                    $lock->release( $owner );
                } );

                $deleted = array();
                $failed  = array();
                foreach ( $ids as $id ) {
                    $id = sanitize_text_field( $id );
                    if ( '' === $id ) continue;
                    $result = $backup->delete( $id );
                    if ( is_wp_error( $result ) ) {
                        $failed[] = array( 'id' => $id, 'message' => $result->get_error_message() );
                    } else {
                        $deleted[] = $id;
                    }
                }
                $lock->release( $owner );

                $this->send_result( array(
                    'deleted' => $deleted,
                    'failed'  => $failed,
                    'count'   => count( $deleted ),
                ), count( $deleted ) . ' backup(s) deleted.', true );
                break;

            case 'delete_staging':
                $result = $this->delete_staging();
                $this->send_result( $result, 'Staging environment deleted.' );
                break;

            case 'save_settings':
                $result = $this->save_settings();
                $this->send_result( $result, 'Settings saved.' );
                break;

            case 'save_selection_preferences':
                $result = $this->save_selection_preferences();
                $this->send_result( $result, 'Selection preferences saved.' );
                break;

            case 'clear_logs':
                StageBridge_Logger::clear();
                wp_send_json_success( array( 'message' => 'Logs cleared.' ) );
                break;

            case 'get_autologin_url':
                $url = stagebridge_instance()->generate_autologin_url();
                if ( $url ) {
                    wp_send_json_success( array( 'url' => $url ) );
                } else {
                    wp_send_json_error( array( 'message' => 'Could not generate login URL. Are you logged in?' ) );
                }
                break;

            case 'get_status':
                wp_send_json_success( array(
                    'staging_exists'   => (bool) ( ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ) || get_option( 'stagebridge_staging_exists' ) ),
                    'staging_url'      => get_option( 'stagebridge_staging_url', '' ),
                    'staging_created'  => get_option( 'stagebridge_staging_created', '' ),
                    'staging_last_sync'=> get_option( 'stagebridge_staging_last_sync', '' ),
                    'next_backup'      => stagebridge_instance()->scheduler->get_next_run(),
                ) );
                break;

            case 'staging_diagnostic':
                $result = $this->staging_diagnostic();
                $this->send_result( $result, 'Staging diagnostic ready.', true );
                break;

            default:
                wp_send_json_error( array( 'message' => 'Unknown action.' ) );
        }
    }

    private function staging_diagnostic() {
        global $wpdb;

        $mode           = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'inspect';
        $staging_dir    = $this->get_staging_path();
        $staging_prefix = get_option( 'stagebridge_staging_prefix', 'stg_' );

        if ( 'file_trace' === $mode ) {
            return $this->staging_file_trace_diagnostic();
        }

        if ( 'file_audit' === $mode ) {
            return $this->staging_file_audit_diagnostic();
        }

        $options_table = $staging_prefix . 'options';
        $options_sql = stagebridge_sql_identifier( $options_table );
        if ( '' === $options_sql ) {
            return new WP_Error( 'staging_options_invalid', 'Staging options table name is invalid.' );
        }

        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options_table ) );
        if ( $exists !== $options_table ) {
            return new WP_Error( 'staging_options_missing', 'Staging options table not found.' );
        }

        if ( 'safe_plugins' === $mode ) {
            $safe_plugins = array(
                STAGEBRIDGE_PLUGIN_BASENAME,
                'stagebridge/stagebridge.php',
            );
            $wpdb->update(
                $options_table,
                array( 'option_value' => maybe_serialize( $safe_plugins ) ),
                array( 'option_name' => 'active_plugins' )
            );
        }

        $active = $wpdb->get_var( $wpdb->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
            $options_sql,
            'active_plugins'
        ) );
        $plugins = maybe_unserialize( $active );
        if ( ! is_array( $plugins ) ) {
            $plugins = array();
        }

        $debug_path = trailingslashit( $staging_dir ) . trailingslashit( stagebridge_content_relative_path() ) . 'debug.log';
        $debug_tail = '';
        if ( is_readable( $debug_path ) ) {
            $debug_tail = stagebridge_read_local_file_tail( $debug_path, 12000 );
        }

        return array(
            'mode'           => $mode,
            'staging_dir'    => $staging_dir,
            'staging_prefix' => $staging_prefix,
            'active_plugins' => array_values( $plugins ),
            'debug_log'      => $debug_tail,
        );
    }

    private function staging_file_trace_diagnostic() {
        $paths = $this->post_json_array( 'paths' );
        if ( empty( $paths ) ) {
            return new WP_Error( 'paths_required', 'No relative file paths were provided.' );
        }

        $fs          = new StageBridge_Filesystem();
        $prod_dir    = stagebridge_site_root_path();
        $staging_dir = $this->get_staging_path();
        $excludes    = $this->diagnostic_excludes( $fs, $prod_dir );
        $baseline    = $fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
        $prod_url    = untrailingslashit( get_option( 'siteurl' ) );
        $staging_url = untrailingslashit( get_option( 'stagebridge_staging_url', $prod_url . '/' . get_option( 'stagebridge_staging_slug', 'staging' ) ) );

        $results = array();
        foreach ( $paths as $path ) {
            $relative = $this->normalize_diagnostic_relative_path( $path );
            if ( '' === $relative ) {
                continue;
            }

            $source_path = trailingslashit( $prod_dir ) . $relative;
            $dest_path   = trailingslashit( $staging_dir ) . $relative;

            $results[] = array(
                'relative'          => $relative,
                'excluded'          => $fs->is_relative_path_excluded( $relative, $excludes ),
                'baseline_present'  => isset( $baseline[ $relative ] ),
                'source'            => $this->diagnostic_file_info( $source_path ),
                'staging'           => $this->diagnostic_file_info( $dest_path ),
                'production_url'    => trailingslashit( $prod_url ) . $relative,
                'staging_url'       => trailingslashit( $staging_url ) . $relative,
            );
        }

        return array(
            'mode'         => 'file_trace',
            'production'   => $prod_dir,
            'staging'      => $staging_dir,
            'excludes'     => $excludes,
            'results'      => $results,
        );
    }

    private function staging_file_audit_diagnostic() {
        $fs          = new StageBridge_Filesystem();
        $prod_dir    = stagebridge_site_root_path();
        $staging_dir = $this->get_staging_path();
        $excludes    = $this->diagnostic_excludes( $fs, $prod_dir );
        $prefix      = isset( $_POST['prefix'] ) ? $this->normalize_diagnostic_relative_path( wp_unslash( $_POST['prefix'] ) ) : '';
        $limit       = isset( $_POST['limit'] ) ? max( 1, min( 200, absint( wp_unslash( $_POST['limit'] ) ) ) ) : 50;

        $prod_real = realpath( trailingslashit( $prod_dir ) . $prefix );
        if ( false === $prod_real || ! is_dir( $prod_real ) ) {
            $prod_real = realpath( $prod_dir );
            $prefix    = '';
        }

        if ( false === $prod_real || ! is_dir( $prod_real ) ) {
            return new WP_Error( 'production_path_missing', 'Production path not found.' );
        }

        $prod_base    = trailingslashit( wp_normalize_path( realpath( $prod_dir ) ) );
        $staging_base = trailingslashit( wp_normalize_path( $staging_dir ) );
        $checked      = 0;
        $missing      = 0;
        $examples     = array();

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $prod_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) {
                    continue;
                }

                $source_path = wp_normalize_path( $file->getRealPath() );
                if ( 0 !== strpos( $source_path, $prod_base ) ) {
                    continue;
                }

                $relative = ltrim( substr( $source_path, strlen( $prod_base ) ), '/' );
                if ( $fs->is_relative_path_excluded( $relative, $excludes ) ) {
                    continue;
                }

                $checked++;
                $dest_path = $staging_base . $relative;
                if ( file_exists( $dest_path ) ) {
                    continue;
                }

                $missing++;
                if ( count( $examples ) < $limit ) {
                    $examples[] = array(
                        'relative' => $relative,
                        'source'   => $this->diagnostic_file_info( $source_path ),
                        'staging'  => $this->diagnostic_file_info( $dest_path ),
                    );
                }
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'file_audit_failed', 'Could not audit files: ' . $e->getMessage() );
        }

        return array(
            'mode'       => 'file_audit',
            'prefix'     => $prefix,
            'production' => $prod_dir,
            'staging'    => $staging_dir,
            'checked'    => $checked,
            'missing'    => $missing,
            'examples'   => $examples,
        );
    }

    private function diagnostic_excludes( $fs, $prod_dir ) {
        $staging_slug = get_option( 'stagebridge_staging_slug', 'staging' );

        return $fs->prepare_excludes( $prod_dir, array_merge(
            (array) get_option( 'stagebridge_excludes', array() ),
            array(
                $staging_slug,
                StageBridge_Backup::get_backup_relative_path(),
            ),
            stagebridge_runtime_exclude_paths()
        ) );
    }

    private function normalize_diagnostic_relative_path( $path ) {
        $path = ltrim( wp_normalize_path( sanitize_text_field( (string) $path ) ), '/' );
        $path = preg_replace( '#/+#', '/', $path );
        $parts = array();
        foreach ( explode( '/', $path ) as $part ) {
            if ( '' === $part || '.' === $part || '..' === $part ) {
                continue;
            }
            $parts[] = $part;
        }

        return implode( '/', $parts );
    }

    private function diagnostic_file_info( $path ) {
        $path = wp_normalize_path( $path );

        return array(
            'path'       => $path,
            'exists'     => file_exists( $path ),
            'is_file'    => is_file( $path ),
            'readable'   => is_readable( $path ),
            'writable'   => file_exists( $path ) ? is_writable( $path ) : is_writable( dirname( $path ) ),
            'size'       => is_file( $path ) ? (int) filesize( $path ) : null,
            'mtime'      => is_file( $path ) ? (int) filemtime( $path ) : null,
        );
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /** Delete the staging environment entirely. */
    private function delete_staging() {
        global $wpdb;

        if ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ) {
            return new WP_Error( 'delete_from_production_only', 'Delete staging from the production dashboard.' );
        }
        $staging_dir  = $this->get_staging_path();
        $staging_pref = get_option( 'stagebridge_staging_prefix', 'stg_' );
        $site_root    = trailingslashit( wp_normalize_path( stagebridge_site_root_path() ) );
        $target       = trailingslashit( wp_normalize_path( $staging_dir ) );
        if ( $target === $site_root || 0 !== strpos( $target, $site_root ) ) {
            return new WP_Error( 'unsafe_staging_path', 'StageBridge refused to delete an unsafe staging path.' );
        }
        if ( '' === $staging_pref || (string) $staging_pref === (string) $wpdb->prefix ) {
            return new WP_Error( 'unsafe_staging_prefix', 'StageBridge refused to delete the active production database tables.' );
        }
        $operation_owner = 'delete_staging_' . wp_generate_password( 10, false );
        $operation_lock  = new StageBridge_Operation_Lock();
        $operation_result = $operation_lock->acquire( 'delete staging', $operation_owner );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }
        register_shutdown_function( function() use ( $operation_lock, $operation_owner ) {
            $operation_lock->release( $operation_owner );
        } );

        StageBridge_Progress::start( 'delete_staging', 0, array(
            'current' => 1,
            'total'   => 3,
            'label'   => 'Deleting staging files',
            'labels'  => array( 'Deleting staging files', 'Deleting staging tables', 'Updating metadata' ),
        ) );
        StageBridge_Progress::update( 'Deleting staging files...', 10, 100 );
        $fs = new StageBridge_Filesystem();
        $deleted_files = $fs->delete_directory( $staging_dir );
        if ( ! $deleted_files && is_dir( $staging_dir ) ) {
            return new WP_Error( 'staging_files_delete_failed', 'StageBridge could not delete all staging files. Database tables were left untouched.' );
        }
        StageBridge_Progress::log( 'Staging files deleted.', 'warning', 'admin' );

        StageBridge_Progress::phase( 2, 3, 'Deleting staging tables', array( 'Deleting staging files', 'Deleting staging tables', 'Updating metadata' ) );
        StageBridge_Progress::update( 'Deleting staging database tables...', 65, 100 );
        $db = new StageBridge_Database();
        $dropped_tables = $db->drop_tables( $staging_pref );
        if ( is_wp_error( $dropped_tables ) ) {
            StageBridge_Progress::fail( $dropped_tables->get_error_message() );
            return $dropped_tables;
        }
        StageBridge_Progress::log( 'Staging database tables deleted.', 'warning', 'admin' );

        StageBridge_Progress::phase( 3, 3, 'Updating metadata', array( 'Deleting staging files', 'Deleting staging tables', 'Updating metadata' ) );
        StageBridge_Progress::update( 'Updating staging metadata...', 90, 100 );
        delete_option( 'stagebridge_staging_exists' );
        delete_option( 'stagebridge_staging_url' );
        delete_option( 'stagebridge_staging_created' );
        delete_option( 'stagebridge_staging_last_sync' );

        StageBridge_Logger::log( 'Staging environment deleted.', 'warning', 'admin' );
        StageBridge_Progress::complete( 'Staging environment deleted.' );
        $operation_lock->release( $operation_owner );
        return true;
    }

    private function get_source_base_path( $source ) {
        $is_staging   = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;

        if ( 'staging' === $source ) {
            return $is_staging ? stagebridge_site_root_path() : $this->get_staging_path();
        }

        if ( $is_staging ) {
            if ( defined( 'STAGEBRIDGE_PRODUCTION_PATH' ) && STAGEBRIDGE_PRODUCTION_PATH ) {
                return STAGEBRIDGE_PRODUCTION_PATH;
            }
            return dirname( untrailingslashit( stagebridge_site_root_path() ) );
        }

        return stagebridge_site_root_path();
    }

    private function get_staging_path() {
        $staging_slug = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        return trailingslashit( stagebridge_site_root_path() . $staging_slug );
    }

    private function get_source_db_prefix( $source ) {
        global $wpdb;

        $is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;

        if ( 'staging' === $source ) {
            return $is_staging ? $wpdb->prefix : get_option( 'stagebridge_staging_prefix', 'stg_' );
        }

        if ( ! $is_staging ) {
            return $wpdb->prefix;
        }

        if ( defined( 'STAGEBRIDGE_PRODUCTION_PREFIX' ) && STAGEBRIDGE_PRODUCTION_PREFIX ) {
            return STAGEBRIDGE_PRODUCTION_PREFIX;
        }

        $prod_dir = $this->get_source_base_path( 'production' );
        $config   = trailingslashit( $prod_dir ) . 'wp-config.php';
        if ( ! file_exists( $config ) ) {
            $config = dirname( rtrim( $prod_dir, '/\\' ) ) . '/wp-config.php';
        }

        if ( file_exists( $config ) ) {
            $contents = stagebridge_read_local_file( $config );
            if ( preg_match( "/\\\$table_prefix\s*=\s*['\"]([^'\"]+)['\"]/", $contents, $m ) ) {
                return $m[1];
            }
        }

        return 'wp_';
    }

    private function get_source_file_summary( $base_path, $excludes, $large_file_threshold = 0 ) {
        $base_path = realpath( $base_path );
        $summary = array(
            'file_count' => 0,
            'total_size' => 0,
            'large_file_count' => 0,
            'large_file_size' => 0,
            'large_file_examples' => array(),
            'large_files' => array(),
        );

        if ( ! $base_path || ! is_dir( $base_path ) ) {
            return $summary;
        }

        $base = rtrim( str_replace( '\\', '/', $base_path ), '/' ) . '/';

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $base_path, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                $real = str_replace( '\\', '/', $file->getRealPath() );
                $rel  = strpos( $real, $base ) === 0 ? substr( $real, strlen( $base ) ) : basename( $real );
                if ( $this->is_excluded_rel_path( $rel, $excludes ) ) continue;

                $file_size = (int) $file->getSize();
                $summary['file_count']++;
                $summary['total_size'] += $file_size;
                if ( $large_file_threshold > 0 && $file_size >= $large_file_threshold ) {
                    $summary['large_file_count']++;
                    $summary['large_file_size'] += $file_size;
                    $summary['large_files'][] = array(
                        'path' => $rel,
                        'size' => $file_size,
                    );
                    if ( count( $summary['large_file_examples'] ) < 8 ) {
                        $summary['large_file_examples'][] = array(
                            'path' => $rel,
                            'size' => $file_size,
                        );
                    }
                }
            }
        } catch ( Exception $e ) {
            StageBridge_Logger::log( 'Could not calculate file summary: ' . $e->getMessage(), 'warning', 'admin' );
        }

        return $summary;
    }

    private function get_automatic_file_excludes( $fs, $source_path, $context ) {
        $context = sanitize_key( (string) $context );
        $extra = array(
            StageBridge_Backup::get_backup_relative_path(),
        );

        if ( in_array( $context, array( 'clone', 'sync', 'push' ), true ) ) {
            $extra = array_merge( $extra, array(
                get_option( 'stagebridge_staging_slug', 'staging' ),
                'wp-config.php',
                '.htaccess',
                '.htpasswd',
                'index.php',
                'robots.txt',
                '.maintenance',
            ) );
        }

        return $fs->prepare_excludes(
            $source_path,
            array_merge(
                (array) get_option( 'stagebridge_excludes', array() ),
                $extra,
                stagebridge_runtime_exclude_paths()
            ),
            false
        );
    }

    private function is_excluded_rel_path( $rel_path, $excludes ) {
        $rel_path = ltrim( str_replace( '\\', '/', $rel_path ), '/' );
        $basename = basename( $rel_path );
        $in_code_dir = preg_match( stagebridge_content_code_relative_pattern(), $rel_path );
        foreach ( (array) $excludes as $exclude ) {
            $exclude = ltrim( trim( str_replace( '\\', '/', $exclude ) ), '/' );
            if ( '' === $exclude ) continue;
            if ( false !== strpos( $exclude, '*' ) && ( fnmatch( $exclude, $rel_path ) || fnmatch( $exclude, $basename ) ) ) {
                if ( $in_code_dir && false === strpos( $exclude, '/' ) ) {
                    continue;
                }
                return true;
            }
            if ( 0 === strpos( $exclude, '.' ) && false === strpos( $exclude, '/' ) && false === strpos( $exclude, '*' ) && substr( $basename, -strlen( $exclude ) ) === $exclude ) {
                return true;
            }
            if ( $rel_path === $exclude || strpos( $rel_path, $exclude . '/' ) === 0 ) {
                return true;
            }
        }
        return false;
    }

    private function operation_preview( $operation, $excluded_paths = array(), $selected_tables = null, $include_large_files = false, $include_large_tables = false ) {
        $is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
        if ( ! $is_staging && ! get_option( 'stagebridge_staging_exists', false ) ) {
            return new WP_Error( 'no_staging', 'No staging environment found.' );
        }

        $operation    = 'push' === $operation ? 'push' : 'sync';
        $is_push      = 'push' === $operation;
        $staging_slug = get_option( 'stagebridge_staging_slug', 'staging' );

        if ( $is_push && ! $is_staging ) {
            return new WP_Error( 'push_from_staging_only', 'Push preview is available from the staging site.' );
        }

        $source_dir    = $is_push ? $this->get_source_base_path( 'staging' ) : $this->get_source_base_path( 'production' );
        $dest_dir      = $is_push ? $this->get_source_base_path( 'production' ) : $this->get_source_base_path( 'staging' );
        $source_prefix = $is_push ? $this->get_source_db_prefix( 'staging' ) : $this->get_source_db_prefix( 'production' );
        $dest_prefix   = $is_push ? $this->get_source_db_prefix( 'production' ) : $this->get_source_db_prefix( 'staging' );
        $woocommerce   = StageBridge_WooCommerce::get_summary( $is_push ? $dest_prefix : $source_prefix );

        $fs = new StageBridge_Filesystem();
        $fs->configure_large_file_policy( (bool) $include_large_files );
        $excludes = $fs->prepare_excludes( $source_dir, array_merge(
            (array) get_option( 'stagebridge_excludes', array() ),
            (array) $excluded_paths,
            array_merge( array( StageBridge_Backup::get_backup_relative_path() ), stagebridge_runtime_exclude_paths() )
        ) );
        if ( ! $is_push ) {
            $excludes[] = $staging_slug;
        } else {
            $excludes[] = 'wp-config.php';
            $excludes[] = '.htaccess';
            $excludes[] = 'robots.txt';
            $excludes[] = '.maintenance';
        }

        $db = new StageBridge_Database();

        if ( $is_push ) {
            $files = $this->operation_preview_push_files( $fs, $source_dir, $dest_dir, $excludes );
            if ( is_wp_error( $files ) ) return $files;
        } else {
            $files = $fs->preview_directory_changes( $source_dir, $dest_dir, $excludes, true );
            if ( is_wp_error( $files ) ) return $files;
        }
        $large_files = $fs->get_skipped_large_files();

        if ( is_array( $selected_tables ) && empty( $selected_tables ) ) {
            $table_total = 0;
            $changed_tables = array();
        } else {
            $tables = null === $selected_tables
                ? $db->get_default_backup_tables( $source_prefix, (bool) $include_large_tables )
                : (array) $selected_tables;
            if ( $is_push ) {
                $tables = StageBridge_WooCommerce::filter_core_operational_tables( $tables, $source_prefix );
                if ( ! empty( $woocommerce['detected'] ) ) {
                    $tables = StageBridge_WooCommerce::filter_protected_tables( $tables, $source_prefix );
                }
            }
            $table_total = count( $tables );
            $baseline = $db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );
            $changed_tables = $is_push
                ? $db->get_changed_tables_since_baseline( $source_prefix, $dest_prefix, $tables, $baseline, 'source_signature' )
                : $db->get_changed_tables_since_baseline( $source_prefix, $dest_prefix, $tables, $baseline, 'dest_signature' );
            if ( is_wp_error( $changed_tables ) ) return $changed_tables;
        }

        $db_plan = array();
        if ( $is_push && ! empty( $changed_tables ) ) {
            $db_plan = $db->get_push_conflict_plan(
                $source_prefix,
                $dest_prefix,
                $changed_tables,
                isset( $baseline ) ? $baseline : $db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) )
            );
        }

        return array(
            'operation' => $operation,
            'files'     => $files,
            'database'  => array(
                'total'    => $table_total,
                'changed'  => count( $changed_tables ),
                'examples' => array_slice( array_values( $changed_tables ), 0, 12 ),
                'smart'     => count( (array) ( $db_plan['smart_tables'] ?? array() ) ),
                'whole'     => count( (array) ( $db_plan['whole_tables'] ?? array() ) ),
                'conflicts' => count( (array) ( $db_plan['conflict_tables'] ?? array() ) ),
                'untracked' => count( (array) ( $db_plan['untracked_tables'] ?? array() ) ),
            ),
            'woocommerce' => $woocommerce,
            'large_files' => $large_files,
        );
    }

    private function operation_preview_push_files( $fs, $source_dir, $dest_dir, $excludes ) {
        $baseline_option = get_option( 'stagebridge_push_file_baseline', array() );
        $baseline_files  = $fs->read_file_baseline( $baseline_option );
        $inventory_delta = null;
        $relative_roots  = array();
        $using_inventory = false;

        $previous_inventory = $fs->read_file_inventory( get_option( 'stagebridge_staging_file_inventory', array() ) );
        if ( ! empty( $previous_inventory ) ) {
            $inventory_delta = $fs->build_file_inventory_delta( $source_dir, $previous_inventory, $excludes );
            if ( ! is_wp_error( $inventory_delta ) ) {
                $using_inventory = true;
                $relative_roots  = (array) ( $inventory_delta['changed_paths'] ?? array() );
            }
        }

        if ( $using_inventory && empty( $relative_roots ) ) {
            $file_plan = array(
                'baseline_available'    => ! empty( $baseline_files ),
                'checked'               => (int) ( $inventory_delta['checked'] ?? 0 ),
                'copy_paths'            => array(),
                'conflict_paths'        => array(),
                'equal_paths'           => array(),
                'production_only_paths' => array(),
                'source_changed'        => 0,
                'dest_changed'          => 0,
                'new_files'             => 0,
                'unchanged'             => (int) ( $inventory_delta['unchanged'] ?? 0 ),
            );
        } else {
            $file_plan = $fs->build_changed_file_plan(
                $source_dir,
                $dest_dir,
                $baseline_files,
                $excludes,
                'push',
                false,
                null,
                $relative_roots
            );
            if ( is_wp_error( $file_plan ) ) {
                return $file_plan;
            }
        }

        $deleted_paths = $using_inventory ? (array) ( $inventory_delta['deleted_paths'] ?? array() ) : array();
        $copy_paths    = array_values( (array) ( $file_plan['copy_paths'] ?? array() ) );
        $checked_count = $using_inventory ? (int) ( $inventory_delta['checked'] ?? 0 ) : (int) ( $file_plan['checked'] ?? 0 );
        $new_paths     = array_values( array_filter( $copy_paths, static function( $path ) use ( $baseline_files ) {
            return ! isset( $baseline_files[ $path ] );
        } ) );
        $changed_paths = array_values( array_diff( $copy_paths, $new_paths ) );
        $examples      = array();

        foreach ( array_slice( $new_paths, 0, 8 ) as $path ) {
            $examples[] = array( 'type' => 'new', 'path' => $path );
        }
        foreach ( array_slice( $changed_paths, 0, max( 0, 8 - count( $examples ) ) ) as $path ) {
            $examples[] = array( 'type' => 'changed', 'path' => $path );
        }
        foreach ( array_slice( $deleted_paths, 0, max( 0, 8 - count( $examples ) ) ) as $path ) {
            $examples[] = array( 'type' => 'deleted', 'path' => $path );
        }

        $conflict_examples = array_map(
            static function( $path ) {
                return array(
                    'type' => 'conflict',
                    'path' => $path,
                );
            },
            array_slice( (array) ( $file_plan['conflict_paths'] ?? array() ), 0, 12 )
        );

        return array(
            'total'    => $checked_count,
            'new'      => count( $new_paths ),
            'changed'  => count( $changed_paths ),
            'deleted'  => count( $deleted_paths ),
            'examples' => $examples,
            'execution_plan' => array(
                'checked'          => (int) ( $file_plan['checked'] ?? 0 ),
                'inventory_checked'=> $checked_count,
                'copy'             => count( $copy_paths ),
                'conflicts'        => count( (array) ( $file_plan['conflict_paths'] ?? array() ) ),
                'production_only'  => count( (array) ( $file_plan['production_only_paths'] ?? array() ) ),
                'copy_examples'    => array_slice( $copy_paths, 0, 12 ),
                'conflict_examples'=> array_slice( (array) ( $file_plan['conflict_paths'] ?? array() ), 0, 12 ),
                'using_inventory'  => $using_inventory,
                'deleted_candidates'=> count( $deleted_paths ),
            ),
            'conflicts' => array(
                'baseline_available' => ! empty( $file_plan['baseline_available'] ),
                'both_changed'       => count( (array) ( $file_plan['conflict_paths'] ?? array() ) ),
                'examples'           => $conflict_examples,
            ),
        );
    }

    private function normalize_selection_context( $context, $source = 'production' ) {
        $context = sanitize_key( (string) $context );
        $source  = 'staging' === $source ? 'staging' : 'production';
        if ( 'backup' === $context || '' === $context ) {
            $context = 'backup-' . $source;
        }

        $allowed = array(
            'clone',
            'sync',
            'push',
            'backup-production',
            'backup-staging',
        );
        return in_array( $context, $allowed, true ) ? $context : 'backup-' . $source;
    }

    private function get_selection_preferences( $context ) {
        unset( $context );
        return stagebridge_get_universal_selection_preferences();
    }

    private function is_remembered_path_excluded( $path, $excluded_paths ) {
        $path = trim( wp_normalize_path( (string) $path ), '/' );
        foreach ( (array) $excluded_paths as $excluded ) {
            $excluded = trim( wp_normalize_path( (string) $excluded ), '/' );
            if ( '' !== $excluded && ( $path === $excluded || 0 === strpos( $path, $excluded . '/' ) ) ) {
                return true;
            }
        }
        return false;
    }

    private function save_selection_preferences() {
        $source  = 'staging' === $this->post_text( 'source' ) ? 'staging' : 'production';

        if ( $this->post_bool( 'reset' ) ) {
            update_option( 'stagebridge_selection_preferences', array(
                'excluded_paths'          => array(),
                'excluded_table_suffixes' => array(),
            ), false );
            return true;
        }

        $current = stagebridge_get_universal_selection_preferences();
        $paths   = array();
        foreach ( $this->post_json_array( 'excluded_paths' ) as $path ) {
            $path = trim( wp_normalize_path( (string) $path ), '/' );
            if ( '' !== $path && false === strpos( $path, '..' ) ) {
                $paths[] = $path;
            }
        }
        $current['excluded_paths'] = array_values( array_unique( $paths ) );

        if ( isset( $_POST['selected_tables'] ) && '' !== $this->post_text( 'selected_tables' ) ) {
            $selected = array_fill_keys( array_map( 'strval', $this->post_json_array( 'selected_tables' ) ), true );
            $prefix   = $this->get_source_db_prefix( $source );
            $include_large_tables = $this->post_bool( 'include_large_tables' );
            $excluded_suffixes = array();
            $db = new StageBridge_Database();

            foreach ( $db->get_table_info( $prefix ) as $table ) {
                $name = (string) ( $table['name'] ?? '' );
                if ( '' === $name || isset( $selected[ $name ] ) ) {
                    continue;
                }
                // Operational/cache tables already omitted by policy are
                // displayed separately and are not saved as user choices.
                if ( empty( $table['default_selected'] ) ) {
                    continue;
                }
                // A policy-omitted large table is not a remembered user choice.
                if (
                    ! $include_large_tables &&
                    ! empty( $table['is_large'] ) &&
                    empty( $table['is_essential'] )
                ) {
                    continue;
                }
                $excluded_suffixes[] = 0 === strpos( $name, $prefix )
                    ? substr( $name, strlen( $prefix ) )
                    : $name;
            }
            $current['excluded_table_suffixes'] = array_values( array_unique( $excluded_suffixes ) );
        }

        update_option( 'stagebridge_selection_preferences', $current, false );
        return true;
    }

    /** Save settings from the settings page. */
    private function save_settings() {
        $fields = array(
            'stagebridge_staging_slug'             => 'sanitize_file_name',
            'stagebridge_staging_url_mode'         => 'sanitize_key',
            'stagebridge_staging_subdomain'        => 'sanitize_title',
            'stagebridge_backup_schedule'          => 'sanitize_text_field',
            'stagebridge_backup_type'              => 'sanitize_text_field',
            'stagebridge_backup_retention'         => 'intval',
            'stagebridge_retry_attempts'           => 'intval',
            'stagebridge_file_batch_size'          => 'intval',
            'stagebridge_batch_cooldown_ms'        => 'intval',
            'stagebridge_large_file_threshold_mb'  => 'intval',
            'stagebridge_large_table_threshold_mb' => 'intval',
            'stagebridge_notify_email'             => 'sanitize_email',
            'stagebridge_staging_password_user'    => 'sanitize_text_field',
            'stagebridge_staging_password'         => 'sanitize_text_field',
        );

        foreach ( $fields as $key => $sanitizer ) {
            if ( isset( $_POST[ $key ] ) ) {
                if ( in_array( $key, array( 'stagebridge_staging_slug', 'stagebridge_staging_url_mode', 'stagebridge_staging_subdomain' ), true ) && ( ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ) || get_option( 'stagebridge_staging_exists', false ) ) ) {
                    continue;
                }
                $value = call_user_func( $sanitizer, wp_unslash( $_POST[ $key ] ) );
                if ( 'stagebridge_staging_url_mode' === $key && ! in_array( $value, array( 'subdirectory', 'subdomain' ), true ) ) {
                    $value = 'subdirectory';
                }
                if ( 'stagebridge_staging_subdomain' === $key && '' === $value ) {
                    $value = 'staging';
                }
                if ( 'stagebridge_retry_attempts' === $key ) {
                    $value = max( 1, min( 10, (int) $value ) );
                }
                if ( 'stagebridge_file_batch_size' === $key ) {
                    $value = max( 25, min( 1000, (int) $value ) );
                }
                if ( 'stagebridge_batch_cooldown_ms' === $key ) {
                    $value = max( 0, min( 5000, (int) $value ) );
                }
                if ( 'stagebridge_large_file_threshold_mb' === $key ) {
                    $value = max( 1, min( 102400, (int) $value ) );
                }
                if ( 'stagebridge_large_table_threshold_mb' === $key ) {
                    $value = max( 1, min( 102400, (int) $value ) );
                }
                $this->update_known_setting( $key, $value );
            }
        }

        // Checkboxes.
        update_option( 'stagebridge_notify_email_enabled',     $this->post_bool( 'stagebridge_notify_email_enabled' ) );
        update_option( 'stagebridge_staging_password_enabled', $this->post_bool( 'stagebridge_staging_password_enabled' ) );
        update_option( 'stagebridge_staging_block_emails',     $this->post_bool( 'stagebridge_staging_block_emails' ) );
        update_option( 'stagebridge_staging_block_webhooks',   $this->post_bool( 'stagebridge_staging_block_webhooks' ) );
        update_option( 'stagebridge_staging_pause_actions',    $this->post_bool( 'stagebridge_staging_pause_actions' ) );

        // Exclusions (newline-separated textarea -> array).
        if ( isset( $_POST['stagebridge_excludes'] ) ) {
            $lines = explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['stagebridge_excludes'] ) ) );
            $lines = array_filter( array_map( 'trim', $lines ) );
            update_option( 'stagebridge_excludes', array_values( $lines ) );
        }

        // Update cron schedule.
        $scheduler = new StageBridge_Scheduler();
        $scheduler->schedule( get_option( 'stagebridge_backup_schedule', 'off' ) );

        return true;
    }

    private function update_known_setting( $key, $value ) {
        switch ( $key ) {
            case 'stagebridge_staging_slug':
                return update_option( 'stagebridge_staging_slug', $value );
            case 'stagebridge_staging_url_mode':
                return update_option( 'stagebridge_staging_url_mode', $value );
            case 'stagebridge_staging_subdomain':
                return update_option( 'stagebridge_staging_subdomain', $value );
            case 'stagebridge_backup_schedule':
                return update_option( 'stagebridge_backup_schedule', $value );
            case 'stagebridge_backup_type':
                return update_option( 'stagebridge_backup_type', $value );
            case 'stagebridge_backup_retention':
                return update_option( 'stagebridge_backup_retention', $value );
            case 'stagebridge_retry_attempts':
                return update_option( 'stagebridge_retry_attempts', $value );
            case 'stagebridge_file_batch_size':
                return update_option( 'stagebridge_file_batch_size', $value );
            case 'stagebridge_batch_cooldown_ms':
                return update_option( 'stagebridge_batch_cooldown_ms', $value );
            case 'stagebridge_large_file_threshold_mb':
                return update_option( 'stagebridge_large_file_threshold_mb', $value );
            case 'stagebridge_large_table_threshold_mb':
                return update_option( 'stagebridge_large_table_threshold_mb', $value );
            case 'stagebridge_notify_email':
                return update_option( 'stagebridge_notify_email', $value );
            case 'stagebridge_staging_password_user':
                return update_option( 'stagebridge_staging_password_user', $value );
            case 'stagebridge_staging_password':
                return update_option( 'stagebridge_staging_password', $value );
        }

        return false;
    }

    private function kill_running_operation( $operation = '', $job_id = '' ) {
        $operation = sanitize_key( (string) $operation );
        $job_id    = sanitize_key( (string) $job_id );
        $lock      = new StageBridge_Operation_Lock();
        $state     = $lock->read();

        if ( '' === $operation && ! empty( $state['operation'] ) ) {
            $operation = sanitize_key( $state['operation'] );
        }
        if ( '' === $job_id && ! empty( $state['owner'] ) ) {
            $job_id = sanitize_key( $state['owner'] );
        }

        $cleanup = array();
        if ( '' !== $job_id && 0 === strpos( $job_id, 'stagebridge_clone_' ) ) {
            $result = ( new StageBridge_Cloner() )->abort_job( $job_id );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $cleanup[] = 'clone';
        } elseif ( '' !== $job_id && 0 === strpos( $job_id, 'stagebridge_job_' ) ) {
            $result = ( new StageBridge_Backup() )->backup_abort( $job_id );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $cleanup[] = 'backup';
        } elseif ( '' !== $job_id && 0 === strpos( $job_id, 'stagebridge_restore_' ) ) {
            $result = ( new StageBridge_Backup() )->restore_abort( $job_id );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $cleanup[] = 'restore';
        } elseif ( '' !== $job_id && 0 === strpos( $job_id, 'stagebridge_sync_' ) ) {
            $result = ( new StageBridge_Sync() )->abort_file_job( $job_id );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $cleanup[] = 'sync';
        }

        if ( 'push' === $operation || ( '' !== $job_id && 0 === strpos( $job_id, 'push_' ) ) ) {
            $result = ( new StageBridge_Push() )->abort_active_job( $job_id );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $cleanup[] = 'push';
        }

        if ( '' !== $job_id ) {
            delete_transient( $job_id );
        }

        $released = $lock->force_release();
        if ( is_wp_error( $released ) ) {
            return $released;
        }

        StageBridge_Progress::clear();
        StageBridge_Logger::log( 'Running operation lock cleared by an administrator.', 'warning', 'admin' );

        return array(
            'operation' => $operation,
            'job_id'    => $job_id,
            'cleanup'   => $cleanup,
        );
    }

    /** Unified AJAX response helper. */
    private function send_result( $result, $success_message, $is_data = false ) {
        if ( is_wp_error( $result ) ) {
            StageBridge_Logger::log( $result->get_error_message(), 'error', 'admin' );
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        } else {
            if ( $is_data ) {
                wp_send_json_success( array( 'message' => $success_message, 'data' => $result ) );
            } else {
                wp_send_json_success( array( 'message' => $success_message ) );
            }
        }
    }
}

new StageBridge_Admin();
