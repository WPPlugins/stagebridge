<?php
/**
 * StageBridge_Sync — Overwrites staging with production. All steps report via StageBridge_Progress.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Sync {

    private $db;
    private $fs;
    private $backup;

    public function __construct() {
        $this->db     = new StageBridge_Database();
        $this->fs     = new StageBridge_Filesystem();
        $this->backup = new StageBridge_Backup();
    }

    /**
     * Sync production into staging.
     *
     * @param bool       $backup_first    Take a staging backup before overwriting.
     * @param array      $excluded_paths  Relative paths to exclude from file copy.
     * @param array|null $selected_tables Production table names to sync (null = all).
     * @return array|WP_Error
     */
    public function run( $backup_first = true, $excluded_paths = array(), $selected_tables = null, $pre_backup_id = '' ) {
        global $wpdb;

        ignore_user_abort( true );

        $is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
        if ( ! $is_staging && ! get_option( 'stagebridge_staging_exists', false ) ) {
            return new WP_Error( 'no_staging', 'No staging environment found. Please clone first.' );
        }

        $staging_slug   = get_option( 'stagebridge_staging_slug', 'staging' );
        $staging_prefix = $is_staging ? $wpdb->prefix : get_option( 'stagebridge_staging_prefix', 'stg_' );
        $site_root      = stagebridge_site_root_path();
        $prod_dir       = $is_staging ? $this->get_production_path( $staging_slug ) : $site_root;
        $staging_dir    = $is_staging ? $site_root : trailingslashit( $site_root . $staging_slug );
        $prod_prefix    = $is_staging ? $this->get_production_prefix( $prod_dir ) : $wpdb->prefix;
        $staging_url    = $is_staging ? get_option( 'siteurl' ) : $this->build_staging_url( get_option( 'siteurl' ), $staging_slug );
        $prod_url       = $is_staging ? $this->get_production_url( $staging_url, $staging_slug ) : get_option( 'siteurl' );
        if (
            (string) $prod_prefix === (string) $staging_prefix ||
            untrailingslashit( wp_normalize_path( $prod_dir ) ) === untrailingslashit( wp_normalize_path( $staging_dir ) )
        ) {
            return new WP_Error( 'unsafe_sync_target', 'StageBridge refused to sync because production and staging resolve to the same database or folder.' );
        }
        $staging_settings = $this->resolve_staging_environment_settings( $staging_url, $prod_url );
        $operation_owner = 'sync_' . wp_generate_password( 12, false );
        $operation_lock  = new StageBridge_Operation_Lock( $prod_dir );
        $operation_result = $operation_lock->acquire( 'sync', $operation_owner );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }
        register_shutdown_function( function() use ( $operation_lock, $operation_owner ) {
            $operation_lock->release( $operation_owner );
        } );
        $heartbeat_operation = function() use ( $operation_lock, $operation_owner ) {
            return $operation_lock->heartbeat( $operation_owner );
        };

        $has_pre_backup = $backup_first || '' !== $pre_backup_id;
        $phase_labels = $has_pre_backup
            ? array( 'Backing up staging', 'Checking file changes', 'Syncing database', 'Writing config', 'Checking generated files', 'Saving metadata' )
            : array( 'Checking file changes', 'Syncing database', 'Writing config', 'Checking generated files', 'Saving metadata' );
        $phase_total = count( $phase_labels );
        $phase_index = 1;

        StageBridge_Progress::start( 'sync', 0, array(
            'current' => $phase_index,
            'total'   => $phase_total,
            'label'   => $phase_labels[ $phase_index - 1 ],
            'labels'  => $phase_labels,
        ) );
        StageBridge_Progress::log( 'Sync (production to staging) started.', 'info', 'sync' );
        $report = array(
            'operation'      => 'sync',
            'files_compared' => 0,
            'files_copied'   => 0,
            'tables_synced'  => 0,
            'tables_removed' => 0,
            'backup_taken'   => (bool) $backup_first || '' !== $pre_backup_id,
            'backup_id'      => $pre_backup_id,
            'backup_type'    => ( $backup_first || '' !== $pre_backup_id ) ? 'full' : '',
            'database_skipped' => false,
            'generated_files_copied' => 0,
        );

        // Optional pre-sync backup of staging.
        if ( '' !== $pre_backup_id ) {
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::log( 'Using completed full staging safety backup: ' . $pre_backup_id, 'info', 'sync' );
            $phase_index++;
            StageBridge_Progress::start( 'sync', 0, array(
                'current' => $phase_index,
                'total'   => $phase_total,
                'label'   => $phase_labels[ $phase_index - 1 ],
                'labels'  => $phase_labels,
            ) );
            StageBridge_Progress::log( 'Full pre-sync backup complete. Starting sync...', 'info', 'sync' );
        } elseif ( $backup_first ) {
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::update( 'Taking full pre-sync staging backup...', 2, 100 );
            $backup_manifest = $this->backup->create( 'full', 'Pre-Sync Staging Backup', 'staging', array(
                'current' => $phase_index,
                'total'   => $phase_total,
                'label'   => $phase_labels[ $phase_index - 1 ],
                'labels'  => $phase_labels,
            ) );
            if ( is_wp_error( $backup_manifest ) ) {
                StageBridge_Progress::fail( 'Could not create pre-sync staging backup. Sync aborted.' );
                return new WP_Error( 'backup_failed', 'Could not create full pre-sync staging backup. Sync aborted.' );
            }
            $report['backup_id'] = $backup_manifest['id'] ?? '';
            $phase_index++;
            StageBridge_Progress::start( 'sync', 0, array(
                'current' => $phase_index,
                'total'   => $phase_total,
                'label'   => $phase_labels[ $phase_index - 1 ],
                'labels'  => $phase_labels,
            ) );
            StageBridge_Progress::log( 'Full pre-sync backup complete. Starting sync...', 'info', 'sync' );
        } else {
            StageBridge_Progress::log( 'Pre-sync staging backup skipped by user choice.', 'warning', 'sync' );
        }

        $heartbeat = $heartbeat_operation();
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }

        // ---- Files ----
        StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
        StageBridge_Progress::update( 'Checking production and staging files...', 5, 100, 0 );

        $excludes = $this->fs->prepare_excludes( $prod_dir, array_merge(
            (array) get_option( 'stagebridge_excludes', array() ),
            (array) $excluded_paths,
            array_merge(
                array(
                    $staging_slug,
                    StageBridge_Backup::get_backup_relative_path(),
                    'wp-config.php',
                    '.htaccess',
                    '.htpasswd',
                    'index.php',
                    'robots.txt',
                    '.maintenance',
                ),
                stagebridge_runtime_exclude_paths()
            )
        ) );

        $files_compared = 0;
        $baseline_option = get_option( 'stagebridge_push_file_baseline', array() );
        $baseline_files  = $this->fs->read_file_baseline( $baseline_option );
        $smart_plan = $this->fs->build_changed_file_plan(
            $prod_dir,
            $staging_dir,
            $baseline_files,
            $excludes,
            'sync',
            false,
            function( $checked ) use ( $heartbeat_operation ) {
                $heartbeat = $heartbeat_operation();
                if ( is_wp_error( $heartbeat ) ) {
                    throw new RuntimeException( $heartbeat->get_error_message() );
                }
                StageBridge_Progress::update( 'Checking file changes: ' . (int) $checked . ' file(s) checked', 5, 100 );
            }
        );

        if ( ! is_wp_error( $smart_plan ) ) {
            $files_compared = (int) $smart_plan['checked'];
            StageBridge_Progress::log( 'Smart file plan ready: ' . count( $smart_plan['copy_paths'] ) . ' changed file(s) to sync after checking ' . $files_compared . ' file(s).', 'info', 'sync' );
            $result = $this->fs->copy_planned_files(
                $prod_dir,
                $staging_dir,
                $smart_plan['copy_paths'],
                function( $done, $total, $file ) use ( $heartbeat_operation ) {
                    $heartbeat = $heartbeat_operation();
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                    $pct = $total > 0 ? (int) round( ( $done / $total ) * 45 ) + 5 : 50;
                    $phase_pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 100;
                    StageBridge_Progress::update( "Copying changed files: {$done} / {$total}", $pct, 100, $phase_pct );
                }
            );
        } else {
            StageBridge_Progress::log( 'Smart file plan unavailable: ' . $smart_plan->get_error_message() . ' Falling back to full file comparison.', 'warning', 'sync' );
            $result = $this->fs->copy_directory(
                $prod_dir,
                $staging_dir,
                $excludes,
                function( $done, $total, $file ) use ( &$files_compared, $heartbeat_operation ) {
                    $heartbeat = $heartbeat_operation();
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                    $files_compared = (int) $total;
                    $pct = $total > 0 ? (int) round( ( $done / $total ) * 45 ) + 5 : 5;
                    $phase_pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
                    StageBridge_Progress::update( "Comparing files and copying changes: {$done} / {$total}", $pct, 100, $phase_pct );
                },
                true,
                true
            );
        }
        if ( is_wp_error( $result ) ) {
            StageBridge_Progress::fail( $result->get_error_message() );
            return $result;
        }
        if ( ! is_wp_error( $smart_plan ) ) {
            $cleanup = $this->fs->delete_stale_files_from_baseline( $prod_dir, $staging_dir, $baseline_files, $excludes, true );
            if ( is_wp_error( $cleanup ) ) {
                StageBridge_Progress::log( 'Could not delete stale staging files: ' . $cleanup->get_error_message(), 'warning', 'sync' );
            } elseif ( ! empty( $cleanup['deleted'] ) ) {
                StageBridge_Progress::log( 'Deleted ' . (int) $cleanup['deleted'] . ' stale staging file(s).', 'info', 'sync' );
            }
        }
        $report['files_compared'] = (int) $files_compared;
        $report['files_copied'] = (int) $result;
        StageBridge_Progress::log( "File check complete ({$result} changed files copied).", 'info', 'sync' );

        $heartbeat = $heartbeat_operation();
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }

        $has_db_selection = ! ( is_array( $selected_tables ) && empty( $selected_tables ) );
        $phase_index++;
        if ( $has_db_selection ) {
            // ---- Database ----
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::update( 'Comparing database tables...', 55, 100, 0 );
            $url_update_tables = array();

            if ( null !== $selected_tables ) {
                $result = $this->db->clone_changed_tables( $prod_prefix, $staging_prefix, $selected_tables, $heartbeat_operation );
                if ( is_wp_error( $result ) ) {
                    StageBridge_Progress::fail( $result->get_error_message() );
                    return $result;
                }
                $report['tables_synced'] = (int) $result['changed'];
                $url_update_tables = $this->map_tables_to_prefix( isset( $result['tables'] ) ? $result['tables'] : array(), $prod_prefix, $staging_prefix );
                StageBridge_Progress::log( $result['changed'] . ' of ' . count( $selected_tables ) . ' selected tables changed and synced.', 'info', 'sync' );
            } else {
                $dropped = $this->db->drop_orphaned_tables( $prod_prefix, $staging_prefix );
                $result  = $this->db->clone_changed_tables( $prod_prefix, $staging_prefix, null, $heartbeat_operation );
                if ( is_wp_error( $result ) ) {
                    StageBridge_Progress::fail( $result->get_error_message() );
                    return $result;
                }
                $report['tables_synced']  = (int) $result['changed'];
                $report['tables_removed'] = (int) $dropped;
                $url_update_tables = $this->map_tables_to_prefix( isset( $result['tables'] ) ? $result['tables'] : array(), $prod_prefix, $staging_prefix );
                StageBridge_Progress::log( $result['changed'] . ' changed tables synced' . ( $dropped ? "; {$dropped} stale tables removed" : '' ) . '.', 'info', 'sync' );
            }

            // Fix prefix-dependent meta_keys / option_names after re-clone.
            $this->db->fix_prefix_references( $prod_prefix, $staging_prefix );
            StageBridge_Progress::log( 'User capabilities and role references updated.', 'info', 'sync' );

            // ---- URLs ----
            StageBridge_Progress::update( 'Updating URLs in database...', 75, 100, 70 );
            $replace_result = $this->db->search_replace( $prod_url, $staging_url, $staging_prefix, array(
                'start' => 75,
                'end'   => 82,
                'label' => 'Updating site URLs',
                'tables' => $url_update_tables,
                'heartbeat_callback' => $heartbeat_operation,
            ) );
            if ( is_wp_error( $replace_result ) ) {
                StageBridge_Progress::fail( $replace_result->get_error_message() );
                return $replace_result;
            }
            $prod_path    = rtrim( $prod_dir, '/' );
            $staging_path = rtrim( $staging_dir, '/' );
            $replace_result = $this->db->search_replace( $prod_path, $staging_path, $staging_prefix, array(
                'start' => 82,
                'end'   => 88,
                'label' => 'Updating file paths',
                'tables' => $url_update_tables,
                'heartbeat_callback' => $heartbeat_operation,
            ) );
            if ( is_wp_error( $replace_result ) ) {
                StageBridge_Progress::fail( $replace_result->get_error_message() );
                return $replace_result;
            }
            StageBridge_WooCommerce::preserve_staging_identity( $prod_prefix, $staging_prefix );
            StageBridge_Progress::log( 'URL replacement complete.', 'info', 'sync' );
            StageBridge_Progress::update( 'Database sync complete.', 88, 100, 100 );
        } else {
            StageBridge_Progress::phase( $phase_index, $phase_total, 'Skipping database' );
            $report['database_skipped'] = true;
            StageBridge_Progress::log( 'No database tables selected; database sync skipped.', 'info', 'sync' );
        }

        // ---- Support files ----
        $phase_index++;
        $heartbeat = $heartbeat_operation();
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }
        StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
        StageBridge_Progress::update( 'Writing staging configuration...', 90, 100, 0 );
        $support_files = $this->write_staging_support_files( $staging_dir, $staging_prefix, $staging_slug, $prod_dir, $prod_url, $prod_prefix, $staging_url, $staging_settings['mode'] );
        if ( is_wp_error( $support_files ) ) {
            StageBridge_Progress::fail( $support_files->get_error_message() );
            return $support_files;
        }

        // ---- Generated files created during finalisation ----
        $phase_index++;
        StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
        StageBridge_Progress::update( 'Checking generated frontend files...', 94, 100, 0 );
        $generated_result = $this->copy_missing_generated_files( $prod_dir, $staging_dir, $prod_url, $staging_url, $excludes, $heartbeat_operation );
        if ( is_wp_error( $generated_result ) ) {
            StageBridge_Progress::fail( $generated_result->get_error_message() );
            return $generated_result;
        }
        $report['generated_files_copied'] = (int) $generated_result;

        // ---- Metadata ----
        $phase_index++;
        StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
        StageBridge_Progress::update( 'Saving sync metadata...', 97, 100, 0 );
        $this->store_push_file_baseline( $prod_dir, $excludes, $staging_prefix, $staging_dir );
        $this->store_push_db_baseline( $prod_prefix, $staging_prefix, $staging_dir );

        $last_sync = current_time( 'mysql' );
        $this->store_staging_environment_options(
            $staging_prefix,
            $staging_slug,
            $staging_url,
            $staging_settings['mode'],
            $staging_settings['subdomain'],
            '',
            $last_sync
        );

        update_option( 'stagebridge_staging_last_sync', $last_sync );

        StageBridge_Progress::complete( 'Sync complete. Staging is now up to date with production.' );
        $this->maybe_notify( 'Sync Complete', 'Production has been synced to staging.' );
        $operation_lock->release( $operation_owner );

        return $report;
    }

    // ----------------------------------------------------------------
    // Support file helpers
    // ----------------------------------------------------------------

    private function copy_missing_generated_files( $prod_dir, $staging_dir, $prod_url, $staging_url, $excludes, $heartbeat_callback = null ) {
        $this->warm_generated_assets( $prod_url, $staging_url );

        $baseline = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
        $plan = $this->fs->build_changed_file_plan(
            $prod_dir,
            $staging_dir,
            $baseline,
            $excludes,
            'sync',
            false,
            function( $checked ) use ( $heartbeat_callback ) {
                if ( is_callable( $heartbeat_callback ) ) {
                    $heartbeat = call_user_func( $heartbeat_callback );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                }
                StageBridge_Progress::update( 'Checking generated files: ' . (int) $checked . ' file(s) checked', 94, 100 );
            }
        );
        if ( is_wp_error( $plan ) ) {
            return $plan;
        }
        $relative_paths = (array) $plan['copy_paths'];

        $total = count( $relative_paths );
        if ( 0 === $total ) {
            StageBridge_Progress::log( 'Generated file check complete: no changed included files found.', 'info', 'sync' );
            StageBridge_Progress::update( 'Generated files checked.', 96, 100, 100 );
            return 0;
        }

        StageBridge_Progress::log( $total . ' generated or late changed file(s) queued for final sync copy.', 'info', 'sync' );
        $copied = $this->fs->copy_planned_files(
            $prod_dir,
            $staging_dir,
            $relative_paths,
            function( $done, $total_count, $file ) use ( $heartbeat_callback ) {
                if ( is_callable( $heartbeat_callback ) ) {
                    $heartbeat = call_user_func( $heartbeat_callback );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                }
                $phase_pct = $total_count > 0 ? (int) round( ( $done / $total_count ) * 100 ) : 100;
                StageBridge_Progress::update( "Copying generated files: {$done} / {$total_count}", 94 + (int) round( $phase_pct * 0.02 ), 100, $phase_pct );
            }
        );

        if ( is_wp_error( $copied ) ) {
            return $copied;
        }

        StageBridge_Progress::log( 'Generated file check complete: ' . (int) $copied . ' changed file(s) copied.', 'info', 'sync' );
        return (int) $copied;
    }

    private function warm_generated_assets( $prod_url, $staging_url ) {
        $urls = array_filter( array_unique( array( $prod_url, $staging_url ) ) );
        foreach ( $urls as $url ) {
            $warm_url = esc_url_raw( add_query_arg( 'stagebridge_warmup', time(), $url ) );
            $response = wp_safe_remote_get( $warm_url, array(
                'timeout'            => 10,
                'redirection'        => 2,
                'reject_unsafe_urls' => true,
                'headers'            => array(
                    'Cache-Control' => 'no-cache',
                ),
            ) );
            if ( is_wp_error( $response ) ) {
                StageBridge_Progress::log( 'Generated file warmup skipped: ' . $response->get_error_message(), 'warning', 'sync' );
            }
        }
    }

    private function write_staging_support_files( $staging_dir, $staging_prefix, $staging_slug, $prod_dir = null, $prod_url = null, $prod_prefix = null, $staging_url = null, $staging_mode = null ) {
        $site_root   = stagebridge_site_root_path();
        $prod_dir    = $prod_dir ? trailingslashit( wp_normalize_path( $prod_dir ) ) : $site_root;
        $prod_url    = $prod_url ?: get_option( 'siteurl' );
        $prod_prefix = $prod_prefix ?: $GLOBALS['wpdb']->prefix;
        $staging_url = $staging_url ?: $this->build_staging_url( $prod_url, $staging_slug );
        $prod_config = $prod_dir . 'wp-config.php';
        if ( ! file_exists( $prod_config ) ) {
            $prod_config = trailingslashit( dirname( untrailingslashit( $site_root ) ) ) . 'wp-config.php';
        }
        if ( file_exists( $prod_config ) ) {
            $config = stagebridge_read_local_file( $prod_config );
            if ( '' === $config ) {
                return new WP_Error( 'staging_config_read_failed', 'Could not read the production wp-config.php file.' );
            }

            // Update table prefix.
            $config = preg_replace(
                "/(\\\$table_prefix\s*=\s*['\"])[^'\"]*(['\"])/",
                '${1}' . $staging_prefix . '${2}',
                $config
            );

            // Strip hardcoded WP_SITEURL / WP_HOME so staging URLs aren't overridden.
            $config = preg_replace(
                "/define\s*\(\s*['\"]WP_SITEURL['\"]\s*,\s*[^)]+\)\s*;[^\n]*/",
                '',
                $config
            );
            $config = preg_replace(
                "/define\s*\(\s*['\"]WP_HOME['\"]\s*,\s*[^)]+\)\s*;[^\n]*/",
                '',
                $config
            );
            $config = preg_replace(
                "/define\s*\(\s*['\"]WP_ENVIRONMENT_TYPE['\"]\s*,\s*[^)]+\)\s*;[^\n]*/",
                '',
                $config
            );

            // Inject correct staging constants.
            $staging_defs = "/** StageBridge: staging environment settings */\n";
            $staging_defs .= "define( 'STAGEBRIDGE_IS_STAGING', true );\n";
            $staging_defs .= "define( 'STAGEBRIDGE_PRODUCTION_PATH', '" . addslashes( untrailingslashit( wp_normalize_path( $prod_dir ) ) ) . "' );\n";
            $staging_defs .= "define( 'STAGEBRIDGE_PRODUCTION_URL', '" . addslashes( untrailingslashit( $prod_url ) ) . "' );\n";
            $staging_defs .= "define( 'STAGEBRIDGE_PRODUCTION_PREFIX', '" . addslashes( $prod_prefix ) . "' );\n";
            $escaped_staging_url = addslashes( $staging_url );
            $staging_defs .= "define( 'WP_SITEURL', '{$escaped_staging_url}' );\n";
            $staging_defs .= "define( 'WP_HOME',    '{$escaped_staging_url}' );\n";
            $staging_defs .= "define( 'WP_ENVIRONMENT_TYPE', 'staging' );\n";

            if ( strpos( $config, "/* That's all" ) !== false ) {
                $config = str_replace(
                    "/* That's all",
                    $staging_defs . "\n/* That's all",
                    $config
                );
            } else {
                $config = preg_replace( '/^<\?php\s*/i', "<?php\n" . $staging_defs . "\n", $config, 1 );
            }

            if ( ! stagebridge_write_local_file( $staging_dir . '/wp-config.php', $config ) ) {
                return new WP_Error( 'staging_config_write_failed', 'Could not write the staging wp-config.php file.' );
            }
        } else {
            return new WP_Error( 'production_config_missing', 'Could not locate production wp-config.php.' );
        }

        $staging_mode = $staging_mode ? $staging_mode : get_option( 'stagebridge_staging_url_mode', 'subdirectory' );
        $base = 'subdomain' === $staging_mode ? '/' : '/' . trim( $staging_slug, '/' ) . '/';
        $htaccess = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase {$base}\nRewriteRule ^index\\.php\$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$base}index.php [L]\n</IfModule>\n# END WordPress\n";

        $pw_enabled  = get_option( 'stagebridge_staging_password_enabled', false );
        $pw_user     = get_option( 'stagebridge_staging_password_user', 'staging' );
        $pw_password = get_option( 'stagebridge_staging_password', '' );

        if ( $pw_enabled && $pw_password ) {
            $htpasswd = $staging_dir . '/.htpasswd';
            if ( ! stagebridge_write_local_file( $htpasswd, stagebridge_htpasswd_line( $pw_user, $pw_password ) ) ) {
                return new WP_Error( 'staging_htpasswd_write_failed', 'Could not write the staging password file.' );
            }
            $htaccess = "AuthType Basic\nAuthName \"Staging Site\"\nAuthUserFile {$htpasswd}\nRequire valid-user\n\n" . $htaccess;
        }

        if ( ! stagebridge_write_local_file( $staging_dir . '/.htaccess', $htaccess ) ) {
            return new WP_Error( 'staging_htaccess_write_failed', 'Could not write the staging .htaccess file.' );
        }
        if ( ! stagebridge_write_local_file( $staging_dir . '/index.php', "<?php\ndefine( 'WP_USE_THEMES', true );\nrequire __DIR__ . '/wp-blog-header.php';\n" ) ) {
            return new WP_Error( 'staging_index_write_failed', 'Could not write the staging index.php file.' );
        }
        if ( ! stagebridge_write_local_file( $staging_dir . '/robots.txt', "User-agent: *\nDisallow: /\n" ) ) {
            return new WP_Error( 'staging_robots_write_failed', 'Could not write the staging robots.txt file.' );
        }

        return true;
    }

    private function store_push_file_baseline( $prod_dir, $excludes, $staging_prefix = '', $staging_dir = '' ) {
        $manifest = $this->fs->create_file_manifest( $prod_dir, $excludes );
        if ( is_wp_error( $manifest ) ) {
            StageBridge_Progress::log( 'Could not store push conflict baseline: ' . $manifest->get_error_message(), 'warning', 'sync' );
            return;
        }

        $baseline = $this->fs->write_file_baseline( $manifest );
        if ( is_wp_error( $baseline ) ) {
            StageBridge_Progress::log( $baseline->get_error_message(), 'warning', 'sync' );
            return;
        }

        update_option( 'stagebridge_push_file_baseline', $baseline, false );
        if ( $staging_dir ) {
            $staging_baseline = $this->fs->write_file_baseline( $manifest, $staging_dir );
            if ( ! is_wp_error( $staging_baseline ) ) {
                $this->store_staging_option( $staging_prefix, 'stagebridge_push_file_baseline', $staging_baseline );
            }
        }
        StageBridge_Progress::log( 'Push conflict baseline stored for ' . count( $manifest ) . ' files.', 'info', 'sync' );
    }

    private function store_staging_option( $staging_prefix, $option_name, $value ) {
        global $wpdb;
        if ( ! $staging_prefix ) return;
        $table = $staging_prefix . 'options';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists !== $table ) return;

        $wpdb->replace( $table, array(
            'option_name'  => $option_name,
            'option_value' => maybe_serialize( $value ),
            'autoload'     => 'no',
        ) );
    }

    private function store_push_db_baseline( $prod_prefix, $staging_prefix = '', $staging_dir = '' ) {
        $baseline = $this->db->create_push_row_baseline( $prod_prefix );
        $baseline = $this->db->prepare_pair_baseline( $baseline, $staging_prefix, $prod_prefix );
        $stored = $this->db->write_push_baseline( $baseline );
        if ( ! is_wp_error( $stored ) ) {
            update_option( 'stagebridge_push_db_baseline', $stored, false );
        }
        if ( $staging_dir ) {
            $staging_stored = $this->db->write_push_baseline( $baseline, $staging_dir );
            if ( ! is_wp_error( $staging_stored ) ) {
                $this->store_staging_option( $staging_prefix, 'stagebridge_push_db_baseline', $staging_stored );
            }
        }
        update_option( 'stagebridge_content_change_journal', array(), false );
        $this->store_staging_option( $staging_prefix, 'stagebridge_content_change_journal', array() );
        $count = 0;
        foreach ( $baseline['tables'] as $table ) {
            $count += isset( $table['rows'] ) ? count( $table['rows'] ) : 0;
        }
        StageBridge_Progress::log( 'Push database row baseline stored for ' . $count . ' content rows.', 'info', 'sync' );
    }

    private function store_staging_environment_options( $staging_prefix, $staging_slug, $staging_url, $staging_mode, $staging_subdomain, $created_at = '', $last_sync = '' ) {
        if ( ! $staging_prefix ) {
            return;
        }

        $this->store_staging_option( $staging_prefix, 'stagebridge_staging_exists', '1' );
        $this->store_staging_option( $staging_prefix, 'stagebridge_staging_slug', trim( (string) $staging_slug, '/' ) );
        $this->store_staging_option( $staging_prefix, 'stagebridge_staging_url_mode', 'subdomain' === $staging_mode ? 'subdomain' : 'subdirectory' );
        $this->store_staging_option( $staging_prefix, 'stagebridge_staging_subdomain', sanitize_title( (string) $staging_subdomain ) ?: 'staging' );
        $this->store_staging_option( $staging_prefix, 'stagebridge_staging_prefix', (string) $staging_prefix );
        $this->store_staging_option( $staging_prefix, 'stagebridge_staging_url', untrailingslashit( (string) $staging_url ) );

        if ( '' !== $created_at ) {
            $this->store_staging_option( $staging_prefix, 'stagebridge_staging_created', (string) $created_at );
        }
        if ( '' !== $last_sync ) {
            $this->store_staging_option( $staging_prefix, 'stagebridge_staging_last_sync', (string) $last_sync );
        }
    }

    private function resolve_staging_environment_settings( $staging_url, $prod_url ) {
        $fallback_subdomain = sanitize_title( get_option( 'stagebridge_staging_subdomain', 'staging' ) );
        if ( '' === $fallback_subdomain ) {
            $fallback_subdomain = 'staging';
        }

        $settings = array(
            'mode'      => get_option( 'stagebridge_staging_url_mode', 'subdirectory' ),
            'subdomain' => $fallback_subdomain,
        );

        $staging_parts = wp_parse_url( untrailingslashit( (string) $staging_url ) );
        $prod_parts    = wp_parse_url( untrailingslashit( (string) $prod_url ) );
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

        $candidate = sanitize_title( substr( $staging_host, 0, -strlen( $suffix ) ) );
        if ( '' === $candidate || false !== strpos( $candidate, '.' ) ) {
            return $settings;
        }

        $settings['mode']      = 'subdomain';
        $settings['subdomain'] = $candidate;

        return $settings;
    }

    private function maybe_notify( $subject, $body ) {
        if ( ! get_option( 'stagebridge_notify_email_enabled', false ) ) return;
        wp_mail( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ), '[StageBridge] ' . $subject, $body );
    }

    private function get_production_path( $staging_slug ) {
        if ( defined( 'STAGEBRIDGE_PRODUCTION_PATH' ) && STAGEBRIDGE_PRODUCTION_PATH ) {
            return trailingslashit( STAGEBRIDGE_PRODUCTION_PATH );
        }
        return trailingslashit( dirname( untrailingslashit( stagebridge_site_root_path() ) ) );
    }

    private function get_production_url( $staging_url, $staging_slug ) {
        if ( defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL ) {
            return untrailingslashit( STAGEBRIDGE_PRODUCTION_URL );
        }
        if ( 'subdomain' === get_option( 'stagebridge_staging_url_mode', 'subdirectory' ) ) {
            $subdomain = sanitize_title( get_option( 'stagebridge_staging_subdomain', 'staging' ) );
            $parts     = wp_parse_url( $staging_url );
            if ( $subdomain && ! empty( $parts['host'] ) && 0 === stripos( $parts['host'], $subdomain . '.' ) ) {
                $scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : ( is_ssl() ? 'https' : 'http' );
                $host   = substr( $parts['host'], strlen( $subdomain ) + 1 );
                $port   = ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
                return untrailingslashit( $scheme . '://' . $host . $port );
            }
        }
        return preg_replace( '#/' . preg_quote( $staging_slug, '#' ) . '/?$#', '', untrailingslashit( $staging_url ) );
    }

    private function build_staging_url( $prod_url, $staging_slug ) {
        $prod_url     = untrailingslashit( (string) $prod_url );
        $staging_slug = trim( (string) $staging_slug, '/' );
        if ( 'subdomain' === get_option( 'stagebridge_staging_url_mode', 'subdirectory' ) ) {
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
        return untrailingslashit( $prod_url . '/' . $staging_slug );
    }

    private function map_tables_to_prefix( $tables, $from_prefix, $to_prefix ) {
        $mapped = array();
        foreach ( (array) $tables as $table ) {
            $table = (string) $table;
            if ( 0 !== strpos( $table, $from_prefix ) ) {
                continue;
            }
            $mapped[] = $to_prefix . substr( $table, strlen( $from_prefix ) );
        }
        return array_values( array_unique( $mapped ) );
    }

    private function get_production_prefix( $prod_dir ) {
        if ( defined( 'STAGEBRIDGE_PRODUCTION_PREFIX' ) && STAGEBRIDGE_PRODUCTION_PREFIX ) {
            return STAGEBRIDGE_PRODUCTION_PREFIX;
        }

        $config = trailingslashit( $prod_dir ) . 'wp-config.php';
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
}
