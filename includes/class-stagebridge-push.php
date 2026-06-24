<?php
/**
 * StageBridge_Push — Pushes staging changes back to production.
 *
 * THIS IS A DESTRUCTIVE OPERATION. A production backup is always taken first.
 * Requires a second confirmation token to prevent accidental pushes.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Push {

    /** @var StageBridge_Database */
    private $db;

    /** @var StageBridge_Filesystem */
    private $fs;

    /** @var StageBridge_Backup */
    private $backup;

    public function __construct() {
        $this->db     = new StageBridge_Database();
        $this->fs     = new StageBridge_Filesystem();
        $this->backup = new StageBridge_Backup();
    }

    /**
     * Push staging to production.
     *
     * @param array $options {
     *   @type bool   $push_files  Whether to push files.
     *   @type bool   $push_db     Whether to push the database.
     *   @type string $token       Confirmation token from the UI.
     * }
     * @return array|WP_Error
     */
    public function run( $options = array() ) {
        global $wpdb;

        $defaults = array(
            'push_files'      => true,
            'push_db'         => true,
            'token'           => '',
            'excluded_paths'  => array(),
            'selected_tables' => null,
            'skip_pre_backup' => false,
            'pre_backup_id'   => '',
            'force_overwrite' => false,
            'include_live_store_data' => false,
        );
        $options = wp_parse_args( $options, $defaults );
        $options['force_overwrite'] = ! empty( $options['force_overwrite'] );
        $options['include_live_store_data'] = $options['force_overwrite'] && ! empty( $options['include_live_store_data'] );

        $expected_token = get_transient( 'stagebridge_push_token' );
        if ( ! $expected_token || ! hash_equals( (string) $expected_token, (string) $options['token'] ) ) {
            return new WP_Error( 'invalid_token', 'Invalid or expired push confirmation token.' );
        }

        if ( ! defined( 'STAGEBRIDGE_IS_STAGING' ) || ! STAGEBRIDGE_IS_STAGING ) {
            return new WP_Error( 'push_from_staging_only', 'Push must be run from the staging site. Switch to staging first, then push to production.' );
        }

        $has_db_selection = $options['push_db'] && ! ( is_array( $options['selected_tables'] ) && empty( $options['selected_tables'] ) );
        if ( ! $options['push_files'] && ! $has_db_selection ) {
            return new WP_Error( 'nothing_selected', 'No files or database tables selected to push.' );
        }

        $staging_slug   = get_option( 'stagebridge_staging_slug', 'staging' );
        $staging_prefix = $wpdb->prefix;
        $staging_dir    = stagebridge_site_root_path();
        $prod_dir       = $this->get_production_path( $staging_slug );
        $prod_prefix    = $this->get_production_prefix( $prod_dir );
        $staging_url    = get_option( 'siteurl' );
        $prod_url       = $this->get_production_url( $staging_url, $staging_slug );
        $woocommerce    = StageBridge_WooCommerce::get_summary( $prod_prefix );
        if ( $has_db_selection && $options['force_overwrite'] && ! empty( $woocommerce['detected'] ) && ! $options['include_live_store_data'] ) {
            return new WP_Error( 'woocommerce_force_consent', 'Confirm that Force Overwrite may replace live WooCommerce orders, customers, stock, sessions, and payment settings.' );
        }
        $protect_woocommerce = ! empty( $woocommerce['detected'] ) && ! $options['include_live_store_data'];

        $phase_labels = array( 'Locking production' );
        if ( empty( $options['skip_pre_backup'] ) || '' !== $options['pre_backup_id'] ) {
            $phase_labels[] = 'Backing up production';
        }
        if ( $options['push_files'] ) {
            $phase_labels[] = 'Checking file changes';
        }
        if ( $has_db_selection ) {
            $phase_labels[] = 'Applying database changes';
        }
        $phase_labels[] = 'Checking generated files';
        $phase_total = count( $phase_labels );
        $phase_index = 1;

        StageBridge_Progress::start( 'push', 0, array(
            'current' => $phase_index,
            'total'   => $phase_total,
            'label'   => $phase_labels[ $phase_index - 1 ],
            'labels'  => $phase_labels,
        ) );
        StageBridge_Progress::log( 'Push (staging to production) started.', 'warning', 'push' );

        $current_user_access = $this->capture_current_user_access( $prod_prefix );
        $report = array(
            'operation'        => 'push',
            'files_compared'   => 0,
            'files_copied'     => 0,
            'generated_files_copied' => 0,
            'files_deleted'    => 0,
            'stale_files_skipped' => 0,
            'tables_pushed'    => 0,
            'backup_id'        => '',
            'backup_type'      => '',
            'files_skipped'    => ! $options['push_files'],
            'database_skipped' => false,
            'file_conflicts'   => 0,
            'conflicted_files_skipped' => 0,
            'production_locked' => false,
            'db_rows_pushed' => 0,
            'db_rows_skipped' => 0,
            'db_row_conflicts' => 0,
            'db_table_conflicts' => 0,
            'db_tables_untracked' => 0,
            'force_overwrite' => (bool) $options['force_overwrite'],
            'woocommerce_protected' => $protect_woocommerce,
            'woocommerce_tables_protected' => 0,
        );

        $lock_result = $this->lock_production( $prod_dir );
        if ( is_wp_error( $lock_result ) ) {
            StageBridge_Progress::fail( 'Could not lock production. Push aborted.' );
            return $lock_result;
        }
        $report['production_locked'] = true;
        StageBridge_Progress::log( 'Production locked during push.', 'warning', 'push' );
        if ( $options['force_overwrite'] ) {
            StageBridge_Progress::log( 'Force overwrite enabled. Production conflict protection will be bypassed for this push.', 'warning', 'push' );
        }
        register_shutdown_function( function() use ( $prod_dir, $prod_prefix, $prod_url, $staging_slug, $staging_prefix ) {
            $this->normalize_production_environment_options( $prod_prefix, $prod_url, $staging_slug, $staging_prefix );
            $this->unlock_production( $prod_dir );
        } );

        if ( ! empty( $options['skip_pre_backup'] ) && '' === $options['pre_backup_id'] ) {
            StageBridge_Progress::log( 'Pre-push production backup skipped by user choice.', 'warning', 'push' );
        } elseif ( ! empty( $options['skip_pre_backup'] ) && ! empty( $options['pre_backup_id'] ) ) {
            $phase_index++;
            $report['backup_id'] = sanitize_text_field( $options['pre_backup_id'] );
            $report['backup_type'] = 'full';
            StageBridge_Progress::phase( $phase_index, $phase_total, 'Backing up production' );
            StageBridge_Progress::log( 'Using completed full production safety backup: ' . $report['backup_id'], 'info', 'push' );
        } else {
            $phase_index++;
            // Safety fallback if a push reaches the server without a prepared backup ID.
            StageBridge_Progress::phase( $phase_index, $phase_total, 'Backing up production' );
            StageBridge_Progress::update( 'Taking full pre-push production backup...', 5, 100 );
            StageBridge_Progress::log( 'Taking full pre-push production backup...', 'info', 'push' );
            $manifest = $this->backup->create( 'full', 'Pre-Push Production Backup', 'production', array(
                'current' => $phase_index,
                'total'   => $phase_total,
                'label'   => $phase_labels[ $phase_index - 1 ],
                'labels'  => $phase_labels,
            ) );
            if ( is_wp_error( $manifest ) ) {
                $this->unlock_production( $prod_dir );
                StageBridge_Progress::fail( 'Could not create full production backup. Push aborted.' );
                return new WP_Error( 'backup_failed', 'Could not create full production backup. Push aborted.' );
            }
            $report['backup_id'] = $manifest['id'] ?? '';
            $report['backup_type'] = 'full';
        }
        $phase_index++;
        StageBridge_Progress::start( 'push', 0, array(
            'current' => $phase_index,
            'total'   => $phase_total,
            'label'   => $phase_labels[ $phase_index - 1 ],
            'labels'  => $phase_labels,
        ) );
        if ( ! empty( $report['backup_id'] ) ) {
            StageBridge_Progress::log( 'Full production backup complete. Starting push...', 'info', 'push' );
        } else {
            StageBridge_Progress::log( 'Starting push without a new safety backup.', 'warning', 'push' );
        }

        // ---- Files ----
        $file_excludes = array();
        if ( $options['push_files'] ) {
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::update( 'Checking production and staging files...', 15, 100, 0 );
            StageBridge_Progress::log( 'Checking file changes before push...', 'info', 'push' );

            $excludes = $this->fs->prepare_excludes( $staging_dir, array_merge(
                array_merge( array(
                    'wp-config.php',
                    '.htaccess',
                    'robots.txt',
                    '.maintenance',
                    StageBridge_Backup::get_backup_relative_path(),
                ), stagebridge_runtime_exclude_paths() ),
                (array) $options['excluded_paths']
            ) );
            $file_excludes = $excludes;

            $baseline_option = get_option( 'stagebridge_push_file_baseline', array() );
            $baseline_files  = $this->fs->read_file_baseline( $baseline_option );

            $smart_plan = $this->fs->build_changed_file_plan(
                $staging_dir,
                $prod_dir,
                $baseline_files,
                $excludes,
                'push',
                $options['force_overwrite']
            );

            if ( $options['force_overwrite'] ) {
                StageBridge_Progress::log( 'File conflict protection skipped because force overwrite is enabled.', 'warning', 'push' );
            } elseif ( ! is_wp_error( $smart_plan ) && ! empty( $smart_plan['conflict_paths'] ) ) {
                $excludes = array_unique( array_merge( $excludes, $smart_plan['conflict_paths'] ) );
                $report['file_conflicts'] = count( $smart_plan['conflict_paths'] );
                $report['conflicted_files_skipped'] = count( $smart_plan['conflict_paths'] );
                StageBridge_Progress::log( count( $smart_plan['conflict_paths'] ) . ' file conflict(s) skipped to protect production changes.', 'warning', 'push' );
            } elseif ( is_wp_error( $smart_plan ) ) {
                $conflicts = $this->detect_file_conflicts( $staging_dir, $prod_dir, $excludes );
                if ( is_wp_error( $conflicts ) ) {
                    StageBridge_Progress::log( 'Could not check file conflicts: ' . $conflicts->get_error_message(), 'warning', 'push' );
                } elseif ( ! empty( $conflicts['conflict_paths'] ) ) {
                    $excludes = array_unique( array_merge( $excludes, $conflicts['conflict_paths'] ) );
                    $report['file_conflicts'] = (int) $conflicts['both_changed'];
                    $report['conflicted_files_skipped'] = count( $conflicts['conflict_paths'] );
                    StageBridge_Progress::log( count( $conflicts['conflict_paths'] ) . ' file conflict(s) skipped to protect production changes.', 'warning', 'push' );
                }
            }

            $files_compared = 0;
            if ( ! is_wp_error( $smart_plan ) ) {
                $files_compared = (int) $smart_plan['checked'];
                StageBridge_Progress::log( 'Smart file plan ready: ' . count( $smart_plan['copy_paths'] ) . ' changed file(s) to copy after checking ' . $files_compared . ' file(s).', 'info', 'push' );
                $result = $this->fs->copy_planned_files(
                    $staging_dir,
                    $prod_dir,
                    $smart_plan['copy_paths'],
                    function( $done, $total ) {
                        $pct = $total > 0 ? (int) round( ( $done / $total ) * 40 ) + 15 : 55;
                        $phase_pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 100;
                        StageBridge_Progress::update( "Copying changed files: {$done} / {$total}", $pct, 100, $phase_pct );
                    }
                );
            } else {
                StageBridge_Progress::log( 'Smart file plan unavailable: ' . $smart_plan->get_error_message() . ' Falling back to full file comparison.', 'warning', 'push' );
                $result = $this->fs->copy_directory(
                    $staging_dir,
                    $prod_dir,
                    $excludes,
                    function( $done, $total ) use ( &$files_compared ) {
                        $files_compared = (int) $total;
                        $pct = $total > 0 ? (int) round( ( $done / $total ) * 40 ) + 15 : 15;
                        $phase_pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
                        StageBridge_Progress::update( "Comparing files and copying changes: {$done} / {$total}", $pct, 100, $phase_pct );
                    },
                    true,
                    false
                );
            }
            if ( is_wp_error( $result ) ) {
                $this->unlock_production( $prod_dir );
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }
            $report['files_compared'] = (int) $files_compared;
            $report['files_copied'] = (int) $result;
            $baseline = get_option( 'stagebridge_push_file_baseline', array() );
            $baseline = $this->fs->read_file_baseline( $baseline );
            $cleanup = $this->fs->delete_stale_files_from_baseline( $staging_dir, $prod_dir, $baseline, $excludes, $options['force_overwrite'] );
            if ( is_wp_error( $cleanup ) ) {
                StageBridge_Progress::log( 'Could not delete stale files: ' . $cleanup->get_error_message(), 'warning', 'push' );
            } else {
                $report['files_deleted'] = (int) $cleanup['deleted'];
                $report['stale_files_skipped'] = (int) $cleanup['skipped'];
            }
            StageBridge_Progress::log( "File check complete ({$result} changed files copied).", 'info', 'push' );
            $this->refresh_push_file_baseline( $prod_dir, $file_excludes );
            $phase_index++;
        }

        // ---- Database ----
        if ( $options['push_db'] && is_array( $options['selected_tables'] ) && empty( $options['selected_tables'] ) ) {
            $report['database_skipped'] = true;
            StageBridge_Progress::log( 'No database tables selected; database push skipped.', 'info', 'push' );
        } elseif ( $options['push_db'] ) {
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::update( 'Applying database changes to production...', 60, 100 );
            StageBridge_Progress::log( 'Applying database changes to production...', 'info', 'push' );

            $staging_tables = $options['selected_tables']
                ? (array) $options['selected_tables']
                : $this->db->get_tables( $staging_prefix );
            if ( $protect_woocommerce ) {
                $before = count( $staging_tables );
                $staging_tables = StageBridge_WooCommerce::filter_protected_tables( $staging_tables, $staging_prefix );
                $report['woocommerce_tables_protected'] = $before - count( $staging_tables );
            }
            $staging_tables = $this->db->get_changed_tables( $staging_prefix, $prod_prefix, $staging_tables );

            if ( empty( $staging_tables ) ) {
                StageBridge_Progress::log( 'No changed database tables found; database push skipped.', 'info', 'push' );
                StageBridge_Progress::update( 'Database already up to date.', 85, 100 );
            } else {
                if ( $options['force_overwrite'] ) {
                    $plan = array(
                        'smart_tables'     => array(),
                        'whole_tables'     => array_values( $staging_tables ),
                        'conflict_tables'  => array(),
                        'untracked_tables' => array(),
                    );
                    StageBridge_Progress::log( 'Database conflict protection skipped because force overwrite is enabled.', 'warning', 'push' );
                } else {
                    $plan = $this->db->get_push_conflict_plan(
                        $staging_prefix,
                        $prod_prefix,
                        $staging_tables,
                        get_option( 'stagebridge_push_db_baseline', array() )
                    );
                }
                $smart_tables = $plan['smart_tables'];
                $whole_tables = $plan['whole_tables'];
                $report['db_table_conflicts'] = count( $plan['conflict_tables'] );
                $report['db_tables_untracked'] = count( $plan['untracked_tables'] );

                if ( ! empty( $plan['conflict_tables'] ) ) {
                    StageBridge_Progress::log( count( $plan['conflict_tables'] ) . ' changed database table(s) skipped to protect production changes.', 'warning', 'push' );
                }
                if ( ! empty( $plan['untracked_tables'] ) ) {
                    StageBridge_Progress::log( count( $plan['untracked_tables'] ) . ' untracked database table(s) skipped because no safe baseline exists.', 'warning', 'push' );
                }

                if ( ! empty( $smart_tables ) ) {
                    StageBridge_Progress::update( 'Applying changed content items...', 62, 100 );
                    StageBridge_Progress::log( 'Smart database push active for changed content items.', 'info', 'push' );
                    $smart = $this->db->smart_push_rows(
                        $staging_prefix,
                        $prod_prefix,
                        $smart_tables,
                        get_option( 'stagebridge_push_db_baseline', array() ),
                        $staging_url,
                        $prod_url,
                        rtrim( $staging_dir, '/' ),
                        rtrim( $prod_dir, '/' ),
                        array( 'protect_woocommerce_data' => $protect_woocommerce )
                    );

                    $report['db_rows_pushed']    = (int) $smart['rows_pushed'];
                    $report['db_rows_skipped']   = (int) $smart['rows_skipped'];
                    $report['db_row_conflicts']  = (int) $smart['row_conflicts'];
                    $report['db_conflict_examples'] = $smart['conflicts'];

                    StageBridge_Progress::log(
                        'Smart database push complete: ' . $smart['rows_pushed'] . ' item(s) pushed, ' .
                        $smart['rows_skipped'] . ' preserved, ' . $smart['row_conflicts'] . ' conflict(s) skipped.',
                        $smart['row_conflicts'] ? 'warning' : 'info',
                        'push'
                    );
                }

                if ( ! empty( $whole_tables ) ) {
                    $result = $this->db->swap_clone_tables( $staging_prefix, $prod_prefix, $whole_tables );
                    if ( is_wp_error( $result ) ) {
                        $this->unlock_production( $prod_dir );
                        StageBridge_Progress::fail( $result->get_error_message() );
                        return $result;
                    }
                    $report['tables_pushed'] = (int) $result;
                    $this->normalize_production_environment_options( $prod_prefix, $prod_url, $staging_slug, $staging_prefix );
                    StageBridge_Progress::log( (int) $result . ' changed non-content table(s) safely swapped into production.', 'info', 'push' );
                }

                if ( ! empty( $whole_tables ) ) {
                    $this->db->fix_prefix_references( $staging_prefix, $prod_prefix );
                    $this->db->repair_user_capabilities( $staging_prefix, $prod_prefix, get_current_user_id() );
                    $this->restore_current_user_access( $current_user_access, $prod_prefix );
                    StageBridge_Progress::log( 'User capabilities and role references updated.', 'info', 'push' );
                    $url_update_tables = $this->map_tables_to_prefix( $whole_tables, $staging_prefix, $prod_prefix );

                    // Fix URLs in production for table-level imports.
                    StageBridge_Progress::update( 'Updating URLs...', 88, 100 );
                    $replace_result = $this->db->search_replace( $staging_url, $prod_url, $prod_prefix, array(
                        'start' => 88,
                        'end'   => 92,
                        'label' => 'Updating site URLs',
                        'tables' => $url_update_tables,
                    ) );
                    if ( is_wp_error( $replace_result ) ) {
                        $this->unlock_production( $prod_dir );
                        StageBridge_Progress::fail( $replace_result->get_error_message() );
                        return $replace_result;
                    }
                    $prod_path    = rtrim( $prod_dir, '/' );
                    $staging_path = rtrim( $staging_dir, '/' );
                    $replace_result = $this->db->search_replace( $staging_path, $prod_path, $prod_prefix, array(
                        'start' => 92,
                        'end'   => 95,
                        'label' => 'Updating file paths',
                        'tables' => $url_update_tables,
                    ) );
                    if ( is_wp_error( $replace_result ) ) {
                        $this->unlock_production( $prod_dir );
                        StageBridge_Progress::fail( $replace_result->get_error_message() );
                        return $replace_result;
                    }
                }

                $this->normalize_production_environment_options( $prod_prefix, $prod_url, $staging_slug, $staging_prefix );
                $this->refresh_push_db_baseline( $prod_prefix );
            }
        } else {
            $report['database_skipped'] = true;
        }

        // ---- Generated files ----
        $generated_phase = array_search( 'Checking generated files', $phase_labels, true ) + 1;
        StageBridge_Progress::phase( $generated_phase, $phase_total, 'Checking generated files' );
        StageBridge_Progress::update( 'Checking generated files...', 95, 100, 0 );
        $generated_excludes = ! empty( $file_excludes ) ? $file_excludes : $this->prepare_push_excludes( $staging_dir, (array) $options['excluded_paths'] );
        $generated_result = $this->copy_missing_generated_files( $staging_dir, $prod_dir, $staging_url, $prod_url, $generated_excludes );
        if ( is_wp_error( $generated_result ) ) {
            $this->unlock_production( $prod_dir );
            StageBridge_Progress::fail( $generated_result->get_error_message() );
            return $generated_result;
        }
        $report['generated_files_copied'] = (int) $generated_result;
        $this->refresh_push_file_baseline( $prod_dir, $generated_excludes );

        $this->unlock_production( $prod_dir );
        StageBridge_Progress::log( 'Production lock released.', 'info', 'push' );
        StageBridge_Progress::complete( 'Push complete. Production has been updated.' );
        StageBridge_Logger::log( 'Push completed successfully.', 'info', 'push' );
        $this->maybe_notify( 'Push Complete', 'Staging has been pushed to production successfully.' );
        delete_transient( 'stagebridge_push_token' );

        return $report;
    }

    public function init_job( $options = array() ) {
        global $wpdb;

        $defaults = array(
            'push_files'      => true,
            'push_db'         => true,
            'token'           => '',
            'excluded_paths'  => array(),
            'selected_tables' => null,
            'skip_pre_backup' => false,
            'pre_backup_id'   => '',
            'force_overwrite' => false,
            'include_live_store_data' => false,
        );
        $options = wp_parse_args( $options, $defaults );
        $options['force_overwrite'] = ! empty( $options['force_overwrite'] );
        $options['include_live_store_data'] = $options['force_overwrite'] && ! empty( $options['include_live_store_data'] );

        $expected_token = get_transient( 'stagebridge_push_token' );
        if ( ! $expected_token || ! hash_equals( (string) $expected_token, (string) $options['token'] ) ) {
            return new WP_Error( 'invalid_token', 'Invalid or expired push confirmation token.' );
        }

        if ( ! defined( 'STAGEBRIDGE_IS_STAGING' ) || ! STAGEBRIDGE_IS_STAGING ) {
            return new WP_Error( 'push_from_staging_only', 'Push must be run from the staging site. Switch to staging first, then push to production.' );
        }

        $has_db_selection = $options['push_db'] && ! ( is_array( $options['selected_tables'] ) && empty( $options['selected_tables'] ) );
        if ( ! $options['push_files'] && ! $has_db_selection ) {
            return new WP_Error( 'nothing_selected', 'No files or database tables selected to push.' );
        }

        $staging_slug   = get_option( 'stagebridge_staging_slug', 'staging' );
        $staging_prefix = $wpdb->prefix;
        $staging_dir    = stagebridge_site_root_path();
        $prod_dir       = $this->get_production_path( $staging_slug );
        $prod_prefix    = $this->get_production_prefix( $prod_dir );
        $staging_url    = get_option( 'siteurl' );
        $prod_url       = $this->get_production_url( $staging_url, $staging_slug );
        $woocommerce    = StageBridge_WooCommerce::get_summary( $prod_prefix );
        if ( $has_db_selection && $options['force_overwrite'] && ! empty( $woocommerce['detected'] ) && ! $options['include_live_store_data'] ) {
            return new WP_Error( 'woocommerce_force_consent', 'Confirm that Force Overwrite may replace live WooCommerce orders, customers, stock, sessions, and payment settings.' );
        }
        $protect_woocommerce = ! empty( $woocommerce['detected'] ) && ! $options['include_live_store_data'];

        $has_pre_backup = ! empty( $options['skip_pre_backup'] ) && '' !== sanitize_text_field( $options['pre_backup_id'] );
        $phase_labels = array();
        if ( $has_pre_backup ) {
            $phase_labels[] = 'Backing up production';
        }
        $phase_labels[] = 'Locking production';
        if ( $options['push_files'] ) {
            $phase_labels[] = 'Checking file changes';
        }
        if ( $has_db_selection ) {
            $phase_labels[] = 'Applying database changes';
        }
        $phase_labels[] = 'Checking generated files';
        $phase_labels[] = 'Finishing push';

        $start_phase_index = $has_pre_backup ? 2 : 1;
        StageBridge_Progress::start( 'push', 0, array(
            'current' => $start_phase_index,
            'total'   => count( $phase_labels ),
            'label'   => $phase_labels[ $start_phase_index - 1 ],
            'labels'  => $phase_labels,
        ) );
        StageBridge_Progress::log( 'Push job initialising.', 'warning', 'push' );

        $lock_result = $this->lock_production( $prod_dir );
        if ( is_wp_error( $lock_result ) ) {
            StageBridge_Progress::fail( 'Could not lock production. Push aborted.' );
            return $lock_result;
        }

        $staging_tables = array();
        $smart_tables   = array();
        $whole_tables   = array();
        $plan           = array(
            'smart_tables'     => array(),
            'whole_tables'     => array(),
            'conflict_tables'  => array(),
            'untracked_tables' => array(),
        );
        if ( $has_db_selection ) {
            $staging_tables = $options['selected_tables']
                ? (array) $options['selected_tables']
                : $this->db->get_tables( $staging_prefix );
            $protected_table_count = 0;
            if ( $protect_woocommerce ) {
                $before = count( $staging_tables );
                $staging_tables = StageBridge_WooCommerce::filter_protected_tables( $staging_tables, $staging_prefix );
                $protected_table_count = $before - count( $staging_tables );
            }
            $staging_tables = $this->db->get_changed_tables( $staging_prefix, $prod_prefix, $staging_tables );

            if ( $options['force_overwrite'] ) {
                $plan = array(
                    'smart_tables'     => array(),
                    'whole_tables'     => array_values( $staging_tables ),
                    'conflict_tables'  => array(),
                    'untracked_tables' => array(),
                );
            } else {
                $plan = $this->db->get_push_conflict_plan(
                    $staging_prefix,
                    $prod_prefix,
                    $staging_tables,
                    get_option( 'stagebridge_push_db_baseline', array() )
                );
            }
            $smart_tables = $plan['smart_tables'];
            $whole_tables = $plan['whole_tables'];
        }

        $job_id = 'push_' . wp_generate_password( 12, false );
        $job = array(
            'job_id'        => $job_id,
            'created_at'    => time(),
            'phase_labels'  => $phase_labels,
            'options'       => array(
                'push_files'      => (bool) $options['push_files'],
                'push_db'         => (bool) $options['push_db'],
                'excluded_paths'  => (array) $options['excluded_paths'],
                'selected_tables' => $options['selected_tables'],
                'skip_pre_backup' => (bool) $options['skip_pre_backup'],
                'pre_backup_id'   => sanitize_text_field( $options['pre_backup_id'] ),
                'force_overwrite' => (bool) $options['force_overwrite'],
                'include_live_store_data' => (bool) $options['include_live_store_data'],
                'protect_woocommerce_data' => $protect_woocommerce,
            ),
            'env'           => array(
                'staging_slug'   => $staging_slug,
                'staging_prefix' => $staging_prefix,
                'prod_prefix'    => $prod_prefix,
                'staging_dir'    => $staging_dir,
                'prod_dir'       => $prod_dir,
                'staging_url'    => $staging_url,
                'prod_url'       => $prod_url,
            ),
            'current_user_access' => $this->capture_current_user_access( $prod_prefix ),
            'files_done'    => ! $options['push_files'],
            'smart_done'    => empty( $smart_tables ),
            'smart_tables'  => $smart_tables,
            'whole_tables'  => array_values( $whole_tables ),
            'whole_index'   => 0,
            'replace_table' => '',
            'replace_offset'=> 0,
            'report'        => array(
                'operation'        => 'push',
                'files_compared'   => 0,
                'files_copied'     => 0,
                'generated_files_copied' => 0,
                'files_deleted'    => 0,
                'stale_files_skipped' => 0,
                'tables_pushed'    => 0,
                'backup_id'        => sanitize_text_field( $options['pre_backup_id'] ),
                'backup_type'      => '' !== sanitize_text_field( $options['pre_backup_id'] ) ? 'full' : '',
                'files_skipped'    => ! $options['push_files'],
                'database_skipped' => ! $has_db_selection,
                'file_conflicts'   => 0,
                'conflicted_files_skipped' => 0,
                'production_locked' => true,
                'db_rows_pushed' => 0,
                'db_rows_skipped' => 0,
                'db_row_conflicts' => 0,
                'db_table_conflicts' => count( $plan['conflict_tables'] ),
                'db_tables_untracked' => count( $plan['untracked_tables'] ),
                'force_overwrite' => (bool) $options['force_overwrite'],
                'woocommerce_protected' => $protect_woocommerce,
                'woocommerce_tables_protected' => isset( $protected_table_count ) ? (int) $protected_table_count : 0,
            ),
        );

        $this->save_job( $job );
        if ( $has_pre_backup ) {
            StageBridge_Progress::log( 'Using completed full production safety backup: ' . sanitize_text_field( $options['pre_backup_id'] ), 'info', 'push' );
        }
        StageBridge_Progress::log( 'Production locked. Push will continue in short steps.', 'warning', 'push' );
        if ( ! empty( $options['skip_pre_backup'] ) && '' === sanitize_text_field( $options['pre_backup_id'] ) ) {
            StageBridge_Progress::log( 'Pre-push production backup skipped by user choice.', 'warning', 'push' );
        }
        if ( $options['force_overwrite'] ) {
            StageBridge_Progress::log( 'Force overwrite enabled. Production conflict protection will be bypassed for this push.', 'warning', 'push' );
        }
        if ( $protect_woocommerce ) {
            StageBridge_Progress::log( 'WooCommerce protection active. Live orders, customers, stock, sessions, and payment settings will stay on production.', 'info', 'push' );
        } elseif ( ! empty( $woocommerce['detected'] ) && $options['include_live_store_data'] ) {
            StageBridge_Progress::log( 'Live WooCommerce data was explicitly included in Force Overwrite.', 'warning', 'push' );
        }
        if ( ! empty( $plan['conflict_tables'] ) ) {
            StageBridge_Progress::log( count( $plan['conflict_tables'] ) . ' changed database table(s) will be skipped to protect production changes.', 'warning', 'push' );
        }
        if ( ! empty( $plan['untracked_tables'] ) ) {
            StageBridge_Progress::log( count( $plan['untracked_tables'] ) . ' untracked database table(s) will be skipped because no safe baseline exists.', 'warning', 'push' );
        }

        return array(
            'job_id'       => $job_id,
            'current_phase' => $start_phase_index,
            'phase_labels' => $phase_labels,
            'tables'       => count( $staging_tables ),
            'whole_tables' => count( $whole_tables ),
            'smart_tables' => count( $smart_tables ),
            'conflict_tables' => count( $plan['conflict_tables'] ),
            'untracked_tables' => count( $plan['untracked_tables'] ),
        );
    }

    public function step_job( $job_id, $batch_size = 0 ) {
        $job = $this->load_job( $job_id );
        if ( ! $job ) {
            return new WP_Error( 'push_job_missing', 'Push job not found or expired.' );
        }

        $env     = $job['env'];
        $labels  = (array) $job['phase_labels'];
        $total   = count( $labels );
        $phase   = 1;

        try {
            if ( empty( $job['files_done'] ) ) {
                $phase = array_search( 'Checking file changes', $labels, true ) + 1;
                StageBridge_Progress::phase( $phase, $total, 'Checking file changes' );
                $result = $this->run_job_files_step( $job );
                if ( is_wp_error( $result ) ) throw new Exception( $result->get_error_message() );
                $this->save_job( $job );
                return $this->job_response( $job, false, 'Files pushed.' );
            }

            if ( empty( $job['smart_done'] ) ) {
                $phase = array_search( 'Applying database changes', $labels, true ) + 1;
                StageBridge_Progress::phase( $phase, $total, 'Applying database changes' );
                $this->run_job_smart_db_step( $job );
                $this->save_job( $job );
                return $this->job_response( $job, false, 'Content rows pushed.' );
            }

            if ( ! empty( $job['replace_table'] ) ) {
                $phase = array_search( 'Applying database changes', $labels, true ) + 1;
                StageBridge_Progress::phase( $phase, $total, 'Applying database changes' );
                $done = $this->run_job_replace_step( $job, $batch_size );
                $this->save_job( $job );
                return $this->job_response( $job, false, $done ? 'Table URLs updated.' : 'Updating table URLs...' );
            }

            if ( (int) $job['whole_index'] < count( (array) $job['whole_tables'] ) ) {
                $phase = array_search( 'Applying database changes', $labels, true ) + 1;
                StageBridge_Progress::phase( $phase, $total, 'Applying database changes' );
                $this->run_job_table_swap_step( $job );
                $this->save_job( $job );
                return $this->job_response( $job, false, 'Database table swapped.' );
            }

            if ( empty( $job['generated_done'] ) ) {
                $phase = array_search( 'Checking generated files', $labels, true ) + 1;
                StageBridge_Progress::phase( $phase, $total, 'Checking generated files' );
                $done = $this->run_job_generated_files_step( $job, $batch_size );
                $this->save_job( $job );
                return $this->job_response( $job, false, $done ? 'Generated files checked.' : 'Checking generated files...' );
            }

            $phase = array_search( 'Finishing push', $labels, true ) + 1;
            StageBridge_Progress::phase( $phase, $total, 'Finishing push' );
            $this->finish_job( $job );
            $this->delete_job( $job['job_id'] );
            return $this->job_response( $job, true, 'Push complete. Production has been updated.' );
        } catch ( Throwable $e ) {
            $this->fs->delete_file_list( $job['generated_list_path'] ?? '' );
            $this->unlock_production( $env['prod_dir'] );
            $this->delete_job( $job['job_id'] );
            StageBridge_Progress::fail( $e->getMessage() );
            return new WP_Error( 'push_job_failed', $e->getMessage() );
        }
    }

    /**
     * Generate a single-use confirmation token for a push operation.
     * Returns the token so it can be displayed in the UI.
     *
     * @return string
     */
    public function generate_push_token() {
        $token = wp_generate_password( 16, false );
        set_transient( 'stagebridge_push_token', $token, 30 * MINUTE_IN_SECONDS );
        return $token;
    }

    private function run_job_files_step( &$job ) {
        $env = $job['env'];
        $options = $job['options'];
        $excludes = $this->fs->prepare_excludes( $env['staging_dir'], array_merge(
            array_merge( array(
                'wp-config.php',
                '.htaccess',
                'robots.txt',
                '.maintenance',
                StageBridge_Backup::get_backup_relative_path(),
            ), stagebridge_runtime_exclude_paths() ),
            (array) $options['excluded_paths']
        ) );

        StageBridge_Progress::update( 'Checking production and staging files...', 15, 100, 0 );
        StageBridge_Progress::log( 'Checking file changes before push...', 'info', 'push' );

        $baseline_option = get_option( 'stagebridge_push_file_baseline', array() );
        $baseline_files  = $this->fs->read_file_baseline( $baseline_option );

        $smart_plan = $this->fs->build_changed_file_plan(
            $env['staging_dir'],
            $env['prod_dir'],
            $baseline_files,
            $excludes,
            'push',
            ! empty( $options['force_overwrite'] )
        );

        if ( ! empty( $options['force_overwrite'] ) ) {
            StageBridge_Progress::log( 'File conflict protection skipped because force overwrite is enabled.', 'warning', 'push' );
        } elseif ( ! is_wp_error( $smart_plan ) && ! empty( $smart_plan['conflict_paths'] ) ) {
            $excludes = array_unique( array_merge( $excludes, $smart_plan['conflict_paths'] ) );
            $job['report']['file_conflicts'] = count( $smart_plan['conflict_paths'] );
            $job['report']['conflicted_files_skipped'] = count( $smart_plan['conflict_paths'] );
            StageBridge_Progress::log( count( $smart_plan['conflict_paths'] ) . ' file conflict(s) skipped to protect production changes.', 'warning', 'push' );
        } else {
            if ( is_wp_error( $smart_plan ) ) {
                $conflicts = $this->detect_file_conflicts( $env['staging_dir'], $env['prod_dir'], $excludes );
                if ( is_wp_error( $conflicts ) ) {
                    StageBridge_Progress::log( 'Could not check file conflicts: ' . $conflicts->get_error_message(), 'warning', 'push' );
                } elseif ( ! empty( $conflicts['conflict_paths'] ) ) {
                    $excludes = array_unique( array_merge( $excludes, $conflicts['conflict_paths'] ) );
                    $job['report']['file_conflicts'] = (int) $conflicts['both_changed'];
                    $job['report']['conflicted_files_skipped'] = count( $conflicts['conflict_paths'] );
                    StageBridge_Progress::log( count( $conflicts['conflict_paths'] ) . ' file conflict(s) skipped to protect production changes.', 'warning', 'push' );
                }
            }
        }

        $files_compared = 0;
        if ( ! is_wp_error( $smart_plan ) ) {
            $files_compared = (int) $smart_plan['checked'];
            StageBridge_Progress::log( 'Smart file plan ready: ' . count( $smart_plan['copy_paths'] ) . ' changed file(s) to copy after checking ' . $files_compared . ' file(s).', 'info', 'push' );
            $result = $this->fs->copy_planned_files(
                $env['staging_dir'],
                $env['prod_dir'],
                $smart_plan['copy_paths'],
                function( $done, $total ) {
                    $pct = $total > 0 ? (int) round( ( $done / $total ) * 40 ) + 15 : 55;
                    $phase_pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 100;
                    StageBridge_Progress::update( "Copying changed files: {$done} / {$total}", $pct, 100, $phase_pct );
                }
            );
        } else {
            StageBridge_Progress::log( 'Smart file plan unavailable: ' . $smart_plan->get_error_message() . ' Falling back to full file comparison.', 'warning', 'push' );
            $result = $this->fs->copy_directory(
                $env['staging_dir'],
                $env['prod_dir'],
                $excludes,
                function( $done, $total ) use ( &$files_compared ) {
                    $files_compared = (int) $total;
                    $pct = $total > 0 ? (int) round( ( $done / $total ) * 40 ) + 15 : 15;
                    $phase_pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
                    StageBridge_Progress::update( "Comparing files and copying changes: {$done} / {$total}", $pct, 100, $phase_pct );
                },
                true,
                false
            );
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $job['report']['files_compared'] = (int) $files_compared;
        $job['report']['files_copied'] = (int) $result;
        $baseline = get_option( 'stagebridge_push_file_baseline', array() );
        $baseline = $this->fs->read_file_baseline( $baseline );
        $cleanup = $this->fs->delete_stale_files_from_baseline( $env['staging_dir'], $env['prod_dir'], $baseline, $excludes, ! empty( $options['force_overwrite'] ) );
        if ( is_wp_error( $cleanup ) ) {
            StageBridge_Progress::log( 'Could not delete stale files: ' . $cleanup->get_error_message(), 'warning', 'push' );
        } else {
            $job['report']['files_deleted'] = (int) $cleanup['deleted'];
            $job['report']['stale_files_skipped'] = (int) $cleanup['skipped'];
        }
        StageBridge_Progress::log( "File check complete ({$result} changed files copied).", 'info', 'push' );
        $this->refresh_push_file_baseline( $env['prod_dir'], $excludes );
        $job['files_done'] = true;
        $job['generated_excludes'] = $excludes;

        return true;
    }

    private function run_job_generated_files_step( &$job, $batch_size = 0 ) {
        $env = $job['env'];
        $options = $job['options'];

        if ( empty( $job['generated_prepared'] ) ) {
            StageBridge_Progress::update( 'Checking generated files...', 95, 100, 0 );
            $excludes = ! empty( $job['generated_excludes'] )
                ? (array) $job['generated_excludes']
                : $this->prepare_push_excludes( $env['staging_dir'], (array) $options['excluded_paths'] );

            $this->warm_generated_assets( $env['staging_url'], $env['prod_url'] );
            $missing_files = $this->fs->build_missing_file_list( $env['staging_dir'], $env['prod_dir'], $excludes );
            if ( is_wp_error( $missing_files ) ) {
                return $missing_files;
            }

            $job['generated_excludes'] = $excludes;
            $job['generated_total'] = count( $missing_files );
            $job['generated_done_count'] = 0;
            $job['generated_list_path'] = '';

            if ( $job['generated_total'] > 0 ) {
                $list_path = $this->fs->write_file_list( $missing_files, $job['job_id'] . '_generated' );
                if ( is_wp_error( $list_path ) ) {
                    return $list_path;
                }
                $job['generated_list_path'] = $list_path;
            }

            unset( $missing_files );
            $job['generated_prepared'] = true;
            StageBridge_Progress::log( $job['generated_total'] . ' generated or late file(s) queued for final production copy.', 'info', 'push' );

            if ( empty( $job['generated_total'] ) ) {
                $job['generated_done'] = true;
                StageBridge_Progress::log( 'Generated file check complete: no missing included files found.', 'info', 'push' );
                $this->refresh_push_file_baseline( $env['prod_dir'], $excludes );
                return true;
            }
        }

        $batch_size = $this->normalize_file_batch_size( $batch_size );
        $offset     = isset( $job['generated_done_count'] ) ? (int) $job['generated_done_count'] : 0;
        $slice      = $this->fs->read_file_list_slice( $job['generated_list_path'] ?? '', $offset, $batch_size );
        if ( is_wp_error( $slice ) ) {
            return $slice;
        }

        foreach ( $slice as $real_path ) {
            if ( ! file_exists( $real_path ) ) {
                $job['generated_done_count']++;
                continue;
            }

            $source_root = $env['staging_dir'];
            $relative    = substr( wp_normalize_path( $real_path ), strlen( trailingslashit( wp_normalize_path( $source_root ) ) ) );
            $dest_path   = trailingslashit( $env['prod_dir'] ) . $relative;
            if ( file_exists( $dest_path ) ) {
                $job['generated_done_count']++;
                continue;
            }

            $copied = $this->fs->copy_file_preserving_mtime( $real_path, $dest_path, $env['prod_dir'] );
            if ( true === $copied ) {
                $job['report']['generated_files_copied'] = isset( $job['report']['generated_files_copied'] ) ? (int) $job['report']['generated_files_copied'] + 1 : 1;
            } else {
                StageBridge_Progress::log( 'Generated file copy failed: ' . $relative, 'warning', 'push' );
            }
            $job['generated_done_count']++;
        }

        $total     = max( 1, (int) ( $job['generated_total'] ?? 0 ) );
        $done      = min( $total, (int) ( $job['generated_done_count'] ?? 0 ) );
        $phase_pct = (int) round( ( $done / $total ) * 100 );
        StageBridge_Progress::update( "Copying generated files: {$done} / {$total}", 95 + (int) round( $phase_pct * 0.02 ), 100, $phase_pct );

        if ( $done >= $total ) {
            $job['generated_done'] = true;
            $this->fs->delete_file_list( $job['generated_list_path'] ?? '' );
            $this->refresh_push_file_baseline( $env['prod_dir'], (array) $job['generated_excludes'] );
            StageBridge_Progress::log( 'Generated file check complete.', 'info', 'push' );
            return true;
        }

        return false;
    }

    private function run_job_smart_db_step( &$job ) {
        $env = $job['env'];
        StageBridge_Progress::update( 'Applying changed content items...', 60, 100, 10 );
        StageBridge_Progress::log( 'Smart database push active for changed content items.', 'info', 'push' );

        $smart = $this->db->smart_push_rows(
            $env['staging_prefix'],
            $env['prod_prefix'],
            (array) $job['smart_tables'],
            get_option( 'stagebridge_push_db_baseline', array() ),
            $env['staging_url'],
            $env['prod_url'],
            rtrim( $env['staging_dir'], '/' ),
            rtrim( $env['prod_dir'], '/' ),
            array( 'protect_woocommerce_data' => ! empty( $job['options']['protect_woocommerce_data'] ) )
        );

        $job['report']['db_rows_pushed']    = (int) $smart['rows_pushed'];
        $job['report']['db_rows_skipped']   = (int) $smart['rows_skipped'];
        $job['report']['db_row_conflicts']  = (int) $smart['row_conflicts'];
        $job['report']['db_conflict_examples'] = $smart['conflicts'];
        $job['smart_done'] = true;
        StageBridge_Progress::update( 'Changed content items applied.', 62, 100, 35 );

        StageBridge_Progress::log(
            'Smart database push complete: ' . $smart['rows_pushed'] . ' item(s) pushed, ' .
            $smart['rows_skipped'] . ' preserved, ' . $smart['row_conflicts'] . ' conflict(s) skipped.',
            $smart['row_conflicts'] ? 'warning' : 'info',
            'push'
        );
    }

    private function run_job_table_swap_step( &$job ) {
        $env = $job['env'];
        $tables = (array) $job['whole_tables'];
        $index = (int) $job['whole_index'];
        $table = $tables[ $index ] ?? '';
        if ( ! $table ) {
            $job['whole_index'] = count( $tables );
            return;
        }

        $suffix = substr( $table, strlen( $env['staging_prefix'] ) );
        $total_tables = max( 1, count( (array) $job['whole_tables'] ) );
        $phase_pct    = 35 + (int) round( min( 1, ( (int) $job['whole_index'] / $total_tables ) ) * 45 );
        StageBridge_Progress::update( 'Swapping database table: ' . $suffix, 65, 100, $phase_pct );
        StageBridge_Progress::log( 'Swapping database table: ' . $table, 'info', 'push' );

        $result = $this->db->swap_clone_tables( $env['staging_prefix'], $env['prod_prefix'], array( $table ) );
        if ( is_wp_error( $result ) ) {
            throw new Exception( esc_html( $result->get_error_message() ) );
        }

        $job['report']['tables_pushed'] += (int) $result;
        $job['replace_table'] = $env['prod_prefix'] . $suffix;
        $job['replace_offset'] = 0;
        $this->normalize_production_environment_options( $env['prod_prefix'], $env['prod_url'], $env['staging_slug'], $env['staging_prefix'], $env['staging_url'] );
        StageBridge_Progress::log( 'Safely swapped table ' . $suffix . ' into production.', 'info', 'push' );
    }

    private function run_job_replace_step( &$job, $batch_size = 0 ) {
        $env = $job['env'];
        $table = $job['replace_table'];
        $offset = (int) $job['replace_offset'];
        $replacements = array(
            array( $env['staging_url'], $env['prod_url'] ),
            array( rtrim( $env['staging_dir'], '/' ), rtrim( $env['prod_dir'], '/' ) ),
        );

        $limit  = $this->normalize_db_batch_size( $batch_size );
        $total_tables = max( 1, count( (array) $job['whole_tables'] ) );
        $table_rows   = $this->count_table_rows( $table );
        $table_ratio  = $table_rows > 0 ? min( 1, $offset / $table_rows ) : 0;
        $overall      = min( 1, ( (int) $job['whole_index'] + $table_ratio ) / $total_tables );
        $pct          = 82 + (int) round( $overall * 10 );
        $label        = $table_rows > 0
            ? 'Updating URLs: table ' . ( (int) $job['whole_index'] + 1 ) . ' / ' . $total_tables . ', row ' . min( $offset, $table_rows ) . ' / ' . $table_rows
            : 'Updating URLs: table ' . ( (int) $job['whole_index'] + 1 ) . ' / ' . $total_tables;
        $phase_pct = 35 + (int) round( $overall * 60 );
        StageBridge_Progress::update( $label, $pct, 100, $phase_pct );
        $result = $this->db->search_replace_table_chunk( $table, $replacements, $offset, $limit );
        if ( is_wp_error( $result ) ) {
            throw new Exception( esc_html( $result->get_error_message() ) );
        }

        if ( ! empty( $result['done'] ) ) {
            $job['replace_table'] = '';
            $job['replace_offset'] = 0;
            $job['whole_index'] = (int) $job['whole_index'] + 1;
            $this->db->fix_prefix_references( $env['staging_prefix'], $env['prod_prefix'] );
            $this->db->repair_user_capabilities( $env['staging_prefix'], $env['prod_prefix'], get_current_user_id() );
            $this->restore_current_user_access( $job['current_user_access'], $env['prod_prefix'] );
            $this->normalize_production_environment_options( $env['prod_prefix'], $env['prod_url'], $env['staging_slug'], $env['staging_prefix'], $env['staging_url'] );
            StageBridge_Progress::log( 'Table URL replacement complete for ' . $table . '.', 'info', 'push' );
            return true;
        }

        $job['replace_offset'] = (int) $result['next_offset'];
        return false;
    }

    private function finish_job( &$job ) {
        $env = $job['env'];
        $this->fs->delete_file_list( $job['generated_list_path'] ?? '' );
        $this->normalize_production_environment_options( $env['prod_prefix'], $env['prod_url'], $env['staging_slug'], $env['staging_prefix'], $env['staging_url'] );
        $this->refresh_push_db_baseline( $env['prod_prefix'] );
        $this->unlock_production( $env['prod_dir'] );
        StageBridge_Progress::log( 'Production lock released.', 'info', 'push' );
        StageBridge_Progress::complete( 'Push complete. Production has been updated.' );
        StageBridge_Logger::log( 'Push completed successfully.', 'info', 'push' );
        $this->maybe_notify( 'Push Complete', 'Staging has been pushed to production successfully.' );
        delete_transient( 'stagebridge_push_token' );
    }

    private function job_response( $job, $finished, $message ) {
        $total_tables = count( (array) $job['whole_tables'] );
        $progress = StageBridge_Progress::get_for_response();
        return array(
            'job_id'     => $job['job_id'],
            'finished'   => (bool) $finished,
            'message'    => $message,
            'whole_done' => (int) $job['whole_index'],
            'whole_total'=> $total_tables,
            'progress'   => $progress,
            'report'     => $finished ? $job['report'] : null,
        );
    }

    private function save_job( $job ) {
        update_option( 'stagebridge_push_job_' . sanitize_key( $job['job_id'] ), $job, false );
    }

    private function load_job( $job_id ) {
        $job_id = sanitize_key( $job_id );
        $job = get_option( 'stagebridge_push_job_' . $job_id, false );
        return is_array( $job ) ? $job : false;
    }

    private function delete_job( $job_id ) {
        delete_option( 'stagebridge_push_job_' . sanitize_key( $job_id ) );
    }

    private function normalize_db_batch_size( $batch_size = 0 ) {
        $default    = (int) get_option( 'stagebridge_db_batch_size', 300 );
        $batch_size = $batch_size > 0 ? (int) $batch_size : $default;
        return max( 50, min( 5000, $batch_size ) );
    }

    private function count_table_rows( $table ) {
        global $wpdb;

        $table = stagebridge_sql_identifier( $table );
        if ( '' === $table ) {
            return 0;
        }
        $count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
        return null === $count ? 0 : max( 0, (int) $count );
    }

    private function maybe_notify( $subject, $body ) {
        if ( ! get_option( 'stagebridge_notify_email_enabled', false ) ) return;
        wp_mail( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ), '[StageBridge] ' . $subject, $body );
    }

    private function lock_production( $prod_dir ) {
        $prod_dir = trailingslashit( $prod_dir );
        if ( ! is_dir( $prod_dir ) || ! wp_is_writable( $prod_dir ) ) {
            return new WP_Error( 'production_lock_failed', 'Production could not be locked because the production root is not writable.' );
        }

        $lock_file = $prod_dir . '.maintenance';
        $contents  = "<?php\n";
        $contents .= '$upgrading = ' . time() . ";\n";
        $contents .= "/* StageBridge: production is temporarily locked during staging push. */\n";

        if ( ! stagebridge_write_local_file( $lock_file, $contents, LOCK_EX ) ) {
            return new WP_Error( 'production_lock_failed', 'Could not create the production lock file.' );
        }

        return true;
    }

    private function unlock_production( $prod_dir ) {
        $lock_file = trailingslashit( $prod_dir ) . '.maintenance';
        if ( file_exists( $lock_file ) ) {
            wp_delete_file( $lock_file );
        }
    }

    private function detect_file_conflicts( $staging_dir, $prod_dir, $excludes ) {
        $baseline = get_option( 'stagebridge_push_file_baseline', array() );
        $files = $this->fs->read_file_baseline( $baseline );
        return $this->fs->detect_push_conflicts( $staging_dir, $prod_dir, $files, $excludes );
    }

    private function prepare_push_excludes( $staging_dir, $excluded_paths = array() ) {
        return $this->fs->prepare_excludes( $staging_dir, array_merge(
            array_merge( array(
                'wp-config.php',
                '.htaccess',
                'robots.txt',
                '.maintenance',
                StageBridge_Backup::get_backup_relative_path(),
            ), stagebridge_runtime_exclude_paths() ),
            (array) $excluded_paths
        ) );
    }

    private function copy_missing_generated_files( $staging_dir, $prod_dir, $staging_url, $prod_url, $excludes ) {
        $this->warm_generated_assets( $staging_url, $prod_url );

        $missing_files = $this->fs->build_missing_file_list( $staging_dir, $prod_dir, $excludes );
        if ( is_wp_error( $missing_files ) ) {
            return $missing_files;
        }

        $staging_real = realpath( rtrim( $staging_dir, '/\\' ) );
        if ( false === $staging_real ) {
            return new WP_Error( 'source_missing', 'Source path not found: ' . $staging_dir );
        }

        $staging_base   = trailingslashit( wp_normalize_path( $staging_real ) );
        $relative_paths = array();
        foreach ( $missing_files as $path ) {
            $normalized = wp_normalize_path( $path );
            if ( 0 === strpos( $normalized, $staging_base ) ) {
                $relative_paths[] = substr( $normalized, strlen( $staging_base ) );
            }
        }

        $total = count( $relative_paths );
        if ( 0 === $total ) {
            StageBridge_Progress::log( 'Generated file check complete: no missing included files found.', 'info', 'push' );
            StageBridge_Progress::update( 'Generated files checked.', 97, 100, 100 );
            return 0;
        }

        StageBridge_Progress::log( $total . ' generated or late file(s) queued for final production copy.', 'info', 'push' );
        $copied = $this->fs->copy_planned_files(
            $staging_dir,
            $prod_dir,
            $relative_paths,
            function( $done, $total_count ) {
                $phase_pct = $total_count > 0 ? (int) round( ( $done / $total_count ) * 100 ) : 100;
                StageBridge_Progress::update( "Copying generated files: {$done} / {$total_count}", 95 + (int) round( $phase_pct * 0.02 ), 100, $phase_pct );
            }
        );

        if ( is_wp_error( $copied ) ) {
            return $copied;
        }

        StageBridge_Progress::log( 'Generated file check complete: ' . (int) $copied . ' missing file(s) copied.', 'info', 'push' );
        return (int) $copied;
    }

    private function warm_generated_assets( $staging_url, $prod_url ) {
        $urls = array_filter( array_unique( array( $staging_url, $prod_url ) ) );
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
                StageBridge_Progress::log( 'Generated file warmup skipped: ' . $response->get_error_message(), 'warning', 'push' );
            }
        }
    }

    private function normalize_file_batch_size( $batch_size = 0 ) {
        $default    = (int) get_option( 'stagebridge_file_batch_size', 150 );
        $batch_size = $batch_size > 0 ? (int) $batch_size : $default;
        return max( 25, min( 5000, $batch_size ) );
    }

    private function capture_current_user_access( $prefix ) {
        global $wpdb;

        $user_id = get_current_user_id();
        if ( ! $user_id ) return array();

        $users_table    = $prefix . 'users';
        $usermeta_table = $prefix . 'usermeta';
        $users_table    = stagebridge_sql_identifier( $users_table );
        $usermeta_table = stagebridge_sql_identifier( $usermeta_table );
        if ( '' === $users_table || '' === $usermeta_table ) return array();
        $meta_keys = array(
            $prefix . 'capabilities',
            $prefix . 'user_level',
            'session_tokens',
        );

        $meta_placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );

        return array(
            'user_id' => $user_id,
            'user'    => $wpdb->get_row(
                $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $users_table, $user_id ),
                ARRAY_A
            ),
            'meta'    => $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT meta_key, meta_value FROM %i WHERE user_id = %d AND meta_key IN ({$meta_placeholders})",
                    array_merge( array( $usermeta_table, $user_id ), $meta_keys )
                ),
                ARRAY_A
            ),
        );
    }

    private function restore_current_user_access( $snapshot, $prefix ) {
        global $wpdb;

        if ( empty( $snapshot['user_id'] ) ) return;
        $user_id = (int) $snapshot['user_id'];
        $users_table    = $prefix . 'users';
        $usermeta_table = $prefix . 'usermeta';
        $users_table    = stagebridge_sql_identifier( $users_table );
        $usermeta_table = stagebridge_sql_identifier( $usermeta_table );
        if ( '' === $users_table || '' === $usermeta_table ) return;

        if ( ! empty( $snapshot['user'] ) ) {
            $wpdb->replace( $users_table, $snapshot['user'] );
        }

        if ( ! empty( $snapshot['meta'] ) ) {
            $meta_keys = wp_list_pluck( $snapshot['meta'], 'meta_key' );
            $meta_placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM %i WHERE user_id = %d AND meta_key IN ({$meta_placeholders})",
                    array_merge( array( $usermeta_table, $user_id ), $meta_keys )
                )
            );

            foreach ( $snapshot['meta'] as $row ) {
                $wpdb->insert( $usermeta_table, array(
                    'user_id'    => $user_id,
                    'meta_key'   => $row['meta_key'],
                    'meta_value' => $row['meta_value'],
                ) );
            }
        }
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

        return preg_replace(
            '#(?:/' . preg_quote( trim( $staging_slug, '/' ), '#' ) . ')+/?$#',
            '',
            untrailingslashit( $staging_url )
        );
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

    private function normalize_production_environment_options( $prod_prefix, $prod_url, $staging_slug, $staging_prefix, $staging_url = '' ) {
        global $wpdb;

        $options_table = $prod_prefix . 'options';
        $staging_url   = $staging_url ? untrailingslashit( $staging_url ) : untrailingslashit( $prod_url ) . '/' . trim( $staging_slug, '/' );

        $this->set_prefixed_option( $options_table, 'siteurl', untrailingslashit( $prod_url ) );
        $this->set_prefixed_option( $options_table, 'home', untrailingslashit( $prod_url ) );
        $this->set_prefixed_option( $options_table, 'stagebridge_staging_exists', '1' );
        $this->set_prefixed_option( $options_table, 'stagebridge_staging_slug', trim( $staging_slug, '/' ) );
        $this->set_prefixed_option( $options_table, 'stagebridge_staging_url_mode', get_option( 'stagebridge_staging_url_mode', 'subdirectory' ) );
        $this->set_prefixed_option( $options_table, 'stagebridge_staging_subdomain', get_option( 'stagebridge_staging_subdomain', 'staging' ) );
        $this->set_prefixed_option( $options_table, 'stagebridge_staging_prefix', $staging_prefix );
        $this->set_prefixed_option( $options_table, 'stagebridge_staging_url', $staging_url );
        if ( StageBridge_WooCommerce::is_detected( $prod_prefix ) ) {
            $this->set_prefixed_option( $options_table, 'wc_subscriptions_siteurl', untrailingslashit( $prod_url ) );
        }

        StageBridge_Progress::log( 'Production staging options normalized after database push.', 'info', 'push' );
        StageBridge_Logger::log( 'Production staging options normalized after database push.', 'info', 'push' );
    }

    private function refresh_push_file_baseline( $prod_dir, $excludes ) {
        $manifest = $this->fs->create_file_manifest( $prod_dir, $excludes );
        if ( is_wp_error( $manifest ) ) {
            StageBridge_Progress::log( 'Could not refresh push file baseline: ' . $manifest->get_error_message(), 'warning', 'push' );
            return;
        }

        $baseline = $this->fs->write_file_baseline( $manifest );
        if ( is_wp_error( $baseline ) ) {
            StageBridge_Progress::log( $baseline->get_error_message(), 'warning', 'push' );
            return;
        }

        update_option( 'stagebridge_push_file_baseline', $baseline, false );

        StageBridge_Progress::log( 'Push file baseline refreshed for ' . count( $manifest ) . ' production files.', 'info', 'push' );
    }

    private function refresh_push_db_baseline( $prod_prefix ) {
        $baseline = $this->db->create_push_row_baseline( $prod_prefix );
        update_option( 'stagebridge_push_db_baseline', $baseline, false );

        $tables = isset( $baseline['tables'] ) && is_array( $baseline['tables'] ) ? count( $baseline['tables'] ) : 0;
        StageBridge_Progress::log( 'Push database baseline refreshed for ' . $tables . ' production table(s).', 'info', 'push' );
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

    private function set_prefixed_option( $options_table, $name, $value ) {
        global $wpdb;

        $updated = $wpdb->update(
            $options_table,
            array( 'option_value' => $value ),
            array( 'option_name' => $name ),
            array( '%s' ),
            array( '%s' )
        );

        if ( 0 === $updated ) {
            $options_table = stagebridge_sql_identifier( $options_table );
            if ( '' === $options_table ) {
                return;
            }
            $exists = $wpdb->get_var( $wpdb->prepare(
                'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1',
                $options_table,
                $name
            ) );
            if ( ! $exists ) {
                $wpdb->insert(
                    $options_table,
                    array(
                        'option_name'  => $name,
                        'option_value' => $value,
                        'autoload'     => 'no',
                    ),
                    array( '%s', '%s', '%s' )
                );
            }
        }
    }
}
