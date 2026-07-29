<?php
/**
 * StageBridge_Push — Pushes staging changes back to production.
 *
 * THIS IS A DESTRUCTIVE OPERATION. A production backup is always taken first.
 * Requires a second confirmation token to prevent accidental pushes.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Push {

    /** @var string */
    private $lock_owner = '';

    /** @var StageBridge_Database */
    private $db;

    /** @var StageBridge_Filesystem */
    private $fs;

    /** @var StageBridge_Backup */
    private $backup;

    /** @var StageBridge_Operation_Lock */
    private $operation_lock;

    private $active_step_lock_key = '';
    private $active_step_lock_token = '';

    public function __construct() {
        $this->db     = new StageBridge_Database();
        $this->fs     = new StageBridge_Filesystem();
        $this->backup = new StageBridge_Backup();
        $this->operation_lock = new StageBridge_Operation_Lock();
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
        return new WP_Error(
            'stepped_push_required',
            'This legacy one-request push path has been retired. Use the resumable push initialisation and step endpoints.'
        );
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
            'pre_backup_dir'  => '',
            'force_overwrite' => false,
            'include_live_store_data' => false,
            'include_large_files' => false,
            'include_large_tables' => false,
        );
        $options = wp_parse_args( $options, $defaults );
        $options['force_overwrite'] = ! empty( $options['force_overwrite'] );
        $options['include_live_store_data'] = $options['force_overwrite'] && ! empty( $options['include_live_store_data'] );
        $options['include_large_files'] = ! empty( $options['include_large_files'] );
        $options['include_large_tables'] = ! empty( $options['include_large_tables'] );
        $this->fs->configure_large_file_policy( $options['include_large_files'] );

        $token_state = $this->get_push_token_state();
        if ( empty( $token_state['token'] ) || ! hash_equals( (string) $token_state['token'], (string) $options['token'] ) ) {
            return new WP_Error( 'invalid_token', 'Invalid or expired push confirmation token.' );
        }
        if ( ! empty( $token_state['job_id'] ) ) {
            $existing_job = $this->load_job( $token_state['job_id'] );
            if ( $existing_job ) {
                return array(
                    'job_id'         => $existing_job['job_id'],
                    'current_phase'  => $this->get_job_phase_index( $existing_job ),
                    'phase_labels'   => (array) $existing_job['phase_labels'],
                    'tables'         => count( (array) $existing_job['smart_tables'] ) + count( (array) $existing_job['whole_tables'] ),
                    'whole_tables'   => count( (array) $existing_job['whole_tables'] ),
                    'smart_tables'   => count( (array) $existing_job['smart_tables'] ),
                    'conflict_tables'=> (int) ( $existing_job['report']['db_table_conflicts'] ?? 0 ),
                    'untracked_tables'=> (int) ( $existing_job['report']['db_tables_untracked'] ?? 0 ),
                    'resumed'        => true,
                );
            }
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
        if (
            (string) $prod_prefix === (string) $staging_prefix ||
            untrailingslashit( wp_normalize_path( $prod_dir ) ) === untrailingslashit( wp_normalize_path( $staging_dir ) )
        ) {
            return new WP_Error( 'unsafe_push_target', 'StageBridge refused to push because production and staging resolve to the same database or folder.' );
        }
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
        if ( $options['push_files'] ) {
            $phase_labels[] = 'Checking generated files';
        }
        $phase_labels[] = 'Finishing push';

        $start_phase_index = $has_pre_backup ? 2 : 1;
        StageBridge_Progress::start( 'push', 0, array(
            'current' => $start_phase_index,
            'total'   => count( $phase_labels ),
            'label'   => $phase_labels[ $start_phase_index - 1 ],
            'labels'  => $phase_labels,
        ) );
        StageBridge_Progress::log( 'Push job initialising.', 'warning', 'push' );

        $job_id = 'push_' . wp_generate_password( 12, false );
        $operation_result = $this->operation_lock->acquire( 'push', $job_id );
        if ( is_wp_error( $operation_result ) ) {
            StageBridge_Progress::fail( $operation_result->get_error_message() );
            return $operation_result;
        }
        $mutex_result = $this->acquire_push_mutex( $job_id );
        if ( is_wp_error( $mutex_result ) ) {
            $this->operation_lock->release( $job_id );
            StageBridge_Progress::fail( $mutex_result->get_error_message() );
            return $mutex_result;
        }

        $lock_result = $this->lock_production( $prod_dir, $job_id );
        if ( is_wp_error( $lock_result ) ) {
            $this->release_push_mutex( $job_id );
            $this->operation_lock->release( $job_id );
            StageBridge_Progress::fail( 'Could not lock production. Push aborted.' );
            return $lock_result;
        }

        $initialization_complete = false;
        register_shutdown_function( function() use ( &$initialization_complete, $prod_dir, $job_id ) {
            if ( $initialization_complete ) {
                return;
            }
            $this->unlock_production( $prod_dir, $job_id );
            $this->release_push_mutex( $job_id );
            $this->operation_lock->release( $job_id );
        } );

        $locked_checkpoint = array();
        if ( $has_pre_backup ) {
            StageBridge_Progress::log( 'Refreshing the safety backup database snapshot under the production lock...', 'info', 'push' );
            $locked_checkpoint = $this->backup->refresh_database_snapshot(
                sanitize_text_field( $options['pre_backup_id'] ),
                'production',
                function() use ( $prod_dir, $job_id ) {
                    return $this->lock_production( $prod_dir, $job_id, true );
                },
                sanitize_text_field( $options['pre_backup_dir'] )
            );
            if ( is_wp_error( $locked_checkpoint ) ) {
                $this->unlock_production( $prod_dir, $job_id );
                $this->release_push_mutex( $job_id );
                $this->operation_lock->release( $job_id );
                StageBridge_Progress::fail( 'Could not create the locked database checkpoint. Push aborted.' );
                return $locked_checkpoint;
            }
        }

        $staging_tables = array();
        $smart_tables   = array();
        $whole_tables   = array();
        $db_plan_mode   = '';
        $plan           = array(
            'smart_tables'     => array(),
            'whole_tables'     => array(),
            'conflict_tables'  => array(),
            'untracked_tables' => array(),
        );
        if ( $has_db_selection ) {
            $staging_tables = $options['selected_tables']
                ? (array) $options['selected_tables']
                : $this->db->get_default_backup_tables( $staging_prefix, false );
            $before_stagebridge = count( $staging_tables );
            $staging_tables = $this->db->filter_stagebridge_operational_tables( $staging_tables, $staging_prefix );
            $stagebridge_protected_table_count = $before_stagebridge - count( $staging_tables );
            $before_core = count( $staging_tables );
            $staging_tables = StageBridge_WooCommerce::filter_core_operational_tables( $staging_tables, $staging_prefix );
            $core_protected_table_count = $before_core - count( $staging_tables );
            $protected_table_count = 0;
            if ( $protect_woocommerce ) {
                $before = count( $staging_tables );
                $staging_tables = StageBridge_WooCommerce::filter_protected_tables( $staging_tables, $staging_prefix );
                $protected_table_count = $before - count( $staging_tables );
            }
            $baseline = $this->db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );
            $staging_tables = ! empty( $options['force_overwrite'] )
                ? $this->db->get_changed_tables( $staging_prefix, $prod_prefix, $staging_tables )
                : $this->db->get_changed_tables_since_baseline( $staging_prefix, $prod_prefix, $staging_tables, $baseline, 'source_signature' );
            if ( is_wp_error( $staging_tables ) ) {
                return $staging_tables;
            }
            $db_plan_mode = ! empty( $options['force_overwrite'] ) ? 'force_overwrite' : 'baseline';

            if ( $options['force_overwrite'] ) {
                $smart_force_tables = array_values( array_filter( $staging_tables, function( $table ) use ( $staging_prefix ) {
                    return 'options' === substr( (string) $table, strlen( $staging_prefix ) );
                } ) );
                $plan = array(
                    'smart_tables'     => $smart_force_tables,
                    'whole_tables'     => array_values( array_diff( $staging_tables, $smart_force_tables ) ),
                    'conflict_tables'  => array(),
                    'untracked_tables' => array(),
                );
            } else {
                $plan = $this->db->get_push_conflict_plan(
                    $staging_prefix,
                    $prod_prefix,
                    $staging_tables,
                    $baseline
                );
            }
            $smart_tables = $plan['smart_tables'];
            $whole_tables = $plan['whole_tables'];
        }

        $source_table_signatures = array();
        foreach ( $staging_tables as $source_table ) {
            $suffix = substr( (string) $source_table, strlen( $staging_prefix ) );
            if ( 'options' === $suffix ) {
                continue;
            }
            $source_table_signatures[ $suffix ] = $this->db->table_signature( $source_table );
        }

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
                'pre_backup_dir'  => sanitize_text_field( $options['pre_backup_dir'] ),
                'force_overwrite' => (bool) $options['force_overwrite'],
                'include_live_store_data' => (bool) $options['include_live_store_data'],
                'include_large_files' => (bool) $options['include_large_files'],
                'include_large_tables' => (bool) $options['include_large_tables'],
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
            'generated_done'=> ! $options['push_files'],
            'smart_done'    => empty( $smart_tables ),
            'smart_tables'  => $smart_tables,
            'smart_groups'  => $this->build_smart_table_groups( $smart_tables, $staging_prefix ),
            'smart_index'   => 0,
            'whole_tables'  => array_values( $whole_tables ),
            'source_table_signatures' => $source_table_signatures,
            'whole_index'   => 0,
            'replace_table' => '',
            'replace_offset'=> 0,
            'swapped_suffixes' => array(),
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
                'backup_database_checkpoint' => ! empty( $locked_checkpoint['database_checkpoint_at'] ),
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
                'core_operational_tables_protected' => isset( $core_protected_table_count ) ? (int) $core_protected_table_count : 0,
                'stagebridge_operational_tables_protected' => isset( $stagebridge_protected_table_count ) ? (int) $stagebridge_protected_table_count : 0,
                'large_files_skipped' => 0,
                'large_files_skipped_size' => 0,
            ),
        );

        $this->save_job( $job );
        $initialization_complete = true;
        $token_state['job_id'] = $job_id;
        set_transient( $this->push_token_key(), $token_state, 30 * MINUTE_IN_SECONDS );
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
        if ( $has_db_selection ) {
            StageBridge_Progress::log(
                'baseline' === $db_plan_mode
                    ? count( $staging_tables ) . ' database table(s) changed on staging since the last safe baseline.'
                    : count( $staging_tables ) . ' database table difference(s) found for force overwrite.',
                'info',
                'push'
            );
        }
        if ( ! empty( $stagebridge_protected_table_count ) ) {
            StageBridge_Progress::log( (int) $stagebridge_protected_table_count . ' StageBridge operational table(s) protected from push.', 'info', 'push' );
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
        $this->fs->configure_large_file_policy( ! empty( $job['options']['include_large_files'] ) );
        if ( ! empty( $job['completed'] ) ) {
            return $this->job_response( $job, true, 'Push complete. Production has been updated.' );
        }

        $env     = $job['env'];
        $labels  = (array) $job['phase_labels'];
        $total   = count( $labels );
        $phase   = 1;

        if ( ! $this->owns_push_mutex( $job['job_id'] ) ) {
            return new WP_Error( 'push_job_not_owner', 'This push no longer owns the production deployment lock.' );
        }
        $operation_heartbeat = $this->operation_lock->heartbeat( $job['job_id'] );
        if ( is_wp_error( $operation_heartbeat ) ) {
            return $operation_heartbeat;
        }
        $step_lock_key   = 'stagebridge_push_step_lock_' . sanitize_key( $job['job_id'] );
        $step_lock_token = wp_generate_password( 20, false );
        if ( ! add_option( $step_lock_key, array( 'token' => $step_lock_token, 'created_at' => time() ), '', false ) ) {
            $existing_step_lock = get_option( $step_lock_key, array() );
            if ( time() - (int) ( $existing_step_lock['created_at'] ?? time() ) < 30 * MINUTE_IN_SECONDS ) {
                return new WP_Error( 'push_step_busy', 'This push step is already running. StageBridge will retry it shortly.' );
            }
            delete_option( $step_lock_key );
            if ( ! add_option( $step_lock_key, array( 'token' => $step_lock_token, 'created_at' => time() ), '', false ) ) {
                return new WP_Error( 'push_step_busy', 'Could not acquire the push step lock.' );
            }
        }
        $heartbeat = $this->lock_production( $env['prod_dir'], $job['job_id'], true );
        if ( is_wp_error( $heartbeat ) ) {
            delete_option( $step_lock_key );
            return $heartbeat;
        }
        $this->active_step_lock_key = $step_lock_key;
        $this->active_step_lock_token = $step_lock_token;

        try {
            if ( empty( $job['files_done'] ) ) {
                $phase = array_search( 'Checking file changes', $labels, true ) + 1;
                StageBridge_Progress::phase( $phase, $total, 'Checking file changes' );
                $result = $this->run_job_files_step( $job, $batch_size );
                if ( is_wp_error( $result ) ) throw new Exception( $result->get_error_message() );
                $this->save_job( $job );
                return $this->job_response( $job, false, $result ? 'Files pushed.' : 'Copying changed files...' );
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
            $job['completed'] = true;
            $this->delete_job( $job['job_id'] );
            set_transient( $this->completed_job_key( $job['job_id'] ), $job, 2 * HOUR_IN_SECONDS );
            return $this->job_response( $job, true, 'Push complete. Production has been updated.' );
        } catch ( Throwable $e ) {
            $this->fs->delete_file_list( $job['generated_list_path'] ?? '' );
            $this->fs->delete_file_list( $job['files_copy_list_path'] ?? '' );
            $this->db->rollback_table_snapshots( $env['prod_prefix'], (array) ( $job['swapped_suffixes'] ?? array() ) );
            $this->unlock_production( $env['prod_dir'], $job['job_id'] );
            $this->release_push_mutex( $job['job_id'] );
            $this->operation_lock->release( $job['job_id'] );
            $this->delete_job( $job['job_id'] );
            StageBridge_Progress::fail( $e->getMessage() );
            return new WP_Error( 'push_job_failed', $e->getMessage() );
        } finally {
            $current_step_lock = get_option( $step_lock_key, array() );
            if ( is_array( $current_step_lock ) && hash_equals( (string) ( $current_step_lock['token'] ?? '' ), $step_lock_token ) ) {
                delete_option( $step_lock_key );
            }
            $this->active_step_lock_key = '';
            $this->active_step_lock_token = '';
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
        $job_id = '';
        $active = get_option( 'stagebridge_active_push_job', array() );
        if ( is_array( $active ) && (int) ( $active['user_id'] ?? 0 ) === get_current_user_id() && $this->load_job( $active['job_id'] ?? '' ) ) {
            $job_id = sanitize_key( $active['job_id'] );
        }
        set_transient( $this->push_token_key(), array(
            'token'   => $token,
            'user_id' => get_current_user_id(),
            'job_id'  => $job_id,
        ), 30 * MINUTE_IN_SECONDS );
        return $token;
    }

    public function get_resumable_job_id() {
        $active = get_option( 'stagebridge_active_push_job', array() );
        if ( ! is_array( $active ) || (int) ( $active['user_id'] ?? 0 ) !== get_current_user_id() ) {
            return '';
        }
        $job_id = sanitize_key( $active['job_id'] ?? '' );
        return $job_id && $this->load_job( $job_id ) ? $job_id : '';
    }

    public function abort_active_job( $job_id = '' ) {
        $job_id = sanitize_key( (string) $job_id );
        $active = get_option( 'stagebridge_active_push_job', array() );
        if ( '' === $job_id && is_array( $active ) && ! empty( $active['job_id'] ) ) {
            $job_id = sanitize_key( $active['job_id'] );
        }

        if ( '' !== $job_id ) {
            $job = $this->load_job( $job_id );
            $prod_dir = is_array( $job ) && ! empty( $job['env']['prod_dir'] )
                ? trailingslashit( wp_normalize_path( $job['env']['prod_dir'] ) )
                : trailingslashit( wp_normalize_path( $this->get_production_path( get_option( 'stagebridge_staging_slug', 'staging' ) ) ) );
            if ( '' !== $prod_dir ) {
                $this->unlock_production( $prod_dir, $job_id );
            }
            $this->release_push_mutex( $job_id );
            $this->operation_lock->release( $job_id );
            $this->delete_job( $job_id );
            delete_option( 'stagebridge_push_step_lock_' . $job_id );
            delete_transient( $this->completed_job_key( $job_id ) );
        } else {
            delete_option( 'stagebridge_active_push_job' );
        }

        delete_transient( $this->push_token_key() );
        return true;
    }

    private function run_job_files_step( &$job, $batch_size = 0 ) {
        $env = $job['env'];
        $options = $job['options'];

        if ( ! empty( $job['files_prepared'] ) && empty( $job['files_done'] ) ) {
            $batch_size = $this->normalize_file_batch_size( $batch_size );
            $offset = (int) ( $job['files_copy_offset'] ?? 0 );
            $slice  = $this->fs->read_file_list_slice( $job['files_copy_list_path'] ?? '', $offset, $batch_size );
            if ( is_wp_error( $slice ) ) {
                return $slice;
            }
            $copied = $this->fs->copy_planned_files(
                $env['staging_dir'],
                $env['prod_dir'],
                $slice,
                function() use ( $env, $job ) {
                    $heartbeat = $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                },
                new StageBridge_Request_Budget(),
                true
            );
            if ( is_wp_error( $copied ) ) {
                return $copied;
            }
            $processed_slice = array_slice( $slice, 0, (int) $copied['processed'] );
            $copied_paths = array_map( function( $record ) {
                return is_array( $record ) ? (string) ( $record['path'] ?? '' ) : (string) $record;
            }, $processed_slice );
            $baseline = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
            $stored = $this->fs->merge_file_baseline( $baseline, $env['staging_dir'], $copied_paths, array(), '', $env['prod_dir'] );
            if ( is_wp_error( $stored ) ) {
                return $stored;
            }
            update_option( 'stagebridge_push_file_baseline', $stored, false );

            $job['files_copy_offset'] = $offset + (int) $copied['processed'];
            $job['report']['files_copied'] += (int) $copied['copied'];
            $total = max( 1, (int) ( $job['files_copy_total'] ?? 0 ) );
            $done  = min( $total, (int) $job['files_copy_offset'] );
            $phase_pct = (int) round( ( $done / $total ) * 100 );
            StageBridge_Progress::update( "Copying changed files: {$done} / {$total}", 15 + (int) round( $phase_pct * 0.40 ), 100, $phase_pct );
            if ( $done < $total ) {
                return false;
            }

            $baseline = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
            $stale_candidate_paths = ! empty( $job['file_inventory_fast_path'] ) ? (array) ( $job['file_inventory_deleted_paths'] ?? array() ) : array();
            if ( ! empty( $job['file_inventory_fast_path'] ) && empty( $stale_candidate_paths ) ) {
                $cleanup = array(
                    'deleted'       => 0,
                    'skipped'       => 0,
                    'deleted_paths' => array(),
                    'skipped_paths' => array(),
                );
            } else {
                $cleanup = $this->fs->delete_stale_files_from_baseline(
                    $env['staging_dir'],
                    $env['prod_dir'],
                    $baseline,
                    (array) $job['generated_excludes'],
                    ! empty( $options['force_overwrite'] ),
                    $stale_candidate_paths
                );
                if ( is_wp_error( $cleanup ) ) {
                    return $cleanup;
                }
            }
            $stored = $this->fs->merge_file_baseline( $baseline, $env['staging_dir'], array(), (array) $cleanup['deleted_paths'], '', $env['prod_dir'] );
            if ( is_wp_error( $stored ) ) {
                return $stored;
            }
            update_option( 'stagebridge_push_file_baseline', $stored, false );
            $job['report']['files_deleted'] = (int) $cleanup['deleted'];
            $job['report']['stale_files_skipped'] = (int) $cleanup['skipped'];
            $job['files_done'] = true;
            $this->fs->delete_file_list( $job['files_copy_list_path'] ?? '' );
            StageBridge_Progress::log( 'Changed-file copy batches complete.', 'info', 'push' );
            return true;
        }
        $excludes = $this->fs->prepare_excludes( $env['staging_dir'], array_merge(
            array_merge( array(
                'wp-config.php',
                '.htaccess',
                '.htpasswd',
                'index.php',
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

        $inventory_delta = null;
        $relative_roots  = array();
        $using_inventory = false;
        if ( empty( $options['force_overwrite'] ) ) {
            $previous_inventory = $this->fs->read_file_inventory( get_option( 'stagebridge_staging_file_inventory', array() ) );
            if ( ! empty( $previous_inventory ) ) {
                $inventory_delta = $this->fs->build_file_inventory_delta(
                    $env['staging_dir'],
                    $previous_inventory,
                    $excludes,
                    function( $checked ) use ( $env, $job ) {
                        $heartbeat = $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                        if ( is_wp_error( $heartbeat ) ) {
                            throw new RuntimeException( $heartbeat->get_error_message() );
                        }
                        StageBridge_Progress::update( 'Checking file inventory: ' . (int) $checked . ' file(s) checked', 15, 100 );
                    }
                );
                if ( is_wp_error( $inventory_delta ) ) {
                    StageBridge_Progress::log( 'File inventory cache unavailable: ' . $inventory_delta->get_error_message() . ' Continuing with a full safe file check.', 'warning', 'push' );
                    $inventory_delta = null;
                } else {
                    $using_inventory = true;
                    $relative_roots = (array) $inventory_delta['changed_paths'];
                    StageBridge_Progress::log(
                        'File inventory cache narrowed push check to ' . count( $relative_roots ) . ' changed path(s)' .
                        ( ! empty( $inventory_delta['deleted'] ) ? ' and ' . (int) $inventory_delta['deleted'] . ' deleted path(s)' : '' ) . '.',
                        'info',
                        'push'
                    );
                }
            }
        }

        if ( $using_inventory && empty( $relative_roots ) ) {
            $smart_plan = array(
                'baseline_available' => ! empty( $baseline_files ),
                'checked'            => (int) $inventory_delta['checked'],
                'copy_paths'         => array(),
                'conflict_paths'     => array(),
                'equal_paths'        => array(),
                'production_only_paths' => array(),
                'source_changed'     => 0,
                'dest_changed'       => 0,
                'new_files'          => 0,
                'unchanged'          => (int) $inventory_delta['unchanged'],
            );
        } else {
            $smart_plan = $this->fs->build_changed_file_plan(
                $env['staging_dir'],
                $env['prod_dir'],
                $baseline_files,
                $excludes,
                'push',
                ! empty( $options['force_overwrite'] ),
                function( $checked ) use ( $env, $job ) {
                    $heartbeat = $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking file changes: ' . (int) $checked . ' file(s) checked', 15, 100 );
                },
                $relative_roots
            );
        }

        if ( $using_inventory && ! empty( $inventory_delta['current'] ) ) {
            $inventory_pointer = $this->fs->write_file_inventory( $inventory_delta['current'], '', 'staging-file-inventory' );
            if ( is_wp_error( $inventory_pointer ) ) {
                StageBridge_Progress::log( $inventory_pointer->get_error_message(), 'warning', 'push' );
            } else {
                update_option( 'stagebridge_staging_file_inventory', $inventory_pointer, false );
            }
        }

        if ( is_wp_error( $smart_plan ) ) {
            return $smart_plan;
        }

        if ( ! empty( $options['force_overwrite'] ) ) {
            StageBridge_Progress::log( 'File conflict protection skipped because force overwrite is enabled.', 'warning', 'push' );
        } elseif ( ! empty( $smart_plan['conflict_paths'] ) ) {
            $excludes = array_unique( array_merge( $excludes, $smart_plan['conflict_paths'] ) );
            $job['report']['file_conflicts'] = count( $smart_plan['conflict_paths'] );
            $job['report']['conflicted_files_skipped'] = count( $smart_plan['conflict_paths'] );
            StageBridge_Progress::log( count( $smart_plan['conflict_paths'] ) . ' file conflict(s) skipped to protect production changes.', 'warning', 'push' );
        }

        $baseline_result = $this->fs->merge_file_baseline( $baseline_files, $env['staging_dir'], (array) $smart_plan['equal_paths'], array(), '', $env['prod_dir'] );
        if ( is_wp_error( $baseline_result ) ) {
            return $baseline_result;
        }
        update_option( 'stagebridge_push_file_baseline', $baseline_result, false );
        $job['files_prepared'] = true;
        $job['files_copy_offset'] = 0;
        $job['files_copy_total'] = count( (array) $smart_plan['copy_paths'] );
        $job['report']['files_compared'] = (int) $smart_plan['checked'];
        $job['generated_excludes'] = $excludes;
        $job['file_inventory_fast_path'] = $using_inventory;
        $job['file_inventory_deleted_paths'] = $using_inventory ? (array) $inventory_delta['deleted_paths'] : array();
        $large_files = $this->fs->get_skipped_large_files();
        $job['report']['large_files_skipped'] = (int) $large_files['count'];
        $job['report']['large_files_skipped_size'] = (int) $large_files['size'];
        if ( ! empty( $large_files['count'] ) ) {
            StageBridge_Progress::log(
                (int) $large_files['count'] . ' large file(s) omitted from push by default (' . $this->fs->format_size( (int) $large_files['size'] ) . ').',
                'warning',
                'push'
            );
        }
        if ( $job['files_copy_total'] > 0 ) {
            $planned_records = $this->fs->create_planned_file_records(
                $env['staging_dir'],
                $smart_plan['copy_paths'],
                $env['prod_dir'],
                empty( $options['force_overwrite'] )
            );
            if ( is_wp_error( $planned_records ) ) {
                return $planned_records;
            }
            $list_path = $this->fs->write_file_list( $planned_records, $job['job_id'] . '_push' );
            if ( is_wp_error( $list_path ) ) {
                return $list_path;
            }
            $job['files_copy_list_path'] = $list_path;
            StageBridge_Progress::log( $job['files_copy_total'] . ' changed file(s) queued for batched copy.', 'info', 'push' );
            return false;
        }

        $files_compared = 0;
        if ( ! is_wp_error( $smart_plan ) ) {
            $files_compared = (int) $smart_plan['checked'];
            StageBridge_Progress::log( 'Smart file plan ready: ' . count( $smart_plan['copy_paths'] ) . ' changed file(s) to copy after checking ' . $files_compared . ' file(s).', 'info', 'push' );
            $result = $this->fs->copy_planned_files(
                $env['staging_dir'],
                $env['prod_dir'],
                $smart_plan['copy_paths'],
                function( $done, $total ) use ( $env, $job ) {
                    $heartbeat = $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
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
        $stale_candidate_paths = $using_inventory ? (array) $inventory_delta['deleted_paths'] : array();
        if ( $using_inventory && empty( $stale_candidate_paths ) ) {
            $cleanup = array(
                'deleted'       => 0,
                'skipped'       => 0,
                'deleted_paths' => array(),
                'skipped_paths' => array(),
            );
        } else {
            $cleanup = $this->fs->delete_stale_files_from_baseline( $env['staging_dir'], $env['prod_dir'], $baseline, $excludes, ! empty( $options['force_overwrite'] ), $stale_candidate_paths );
            if ( is_wp_error( $cleanup ) ) {
                StageBridge_Progress::log( 'Could not delete stale files: ' . $cleanup->get_error_message(), 'warning', 'push' );
            }
        }
        if ( ! is_wp_error( $cleanup ) ) {
            $job['report']['files_deleted'] = (int) $cleanup['deleted'];
            $job['report']['stale_files_skipped'] = (int) $cleanup['skipped'];
        }
        StageBridge_Progress::log( "File check complete ({$result} changed files copied).", 'info', 'push' );
        if ( ! is_wp_error( $smart_plan ) ) {
            $set_paths    = array_merge( (array) $smart_plan['copy_paths'], (array) $smart_plan['equal_paths'] );
            $delete_paths = ! is_wp_error( $cleanup ) ? (array) $cleanup['deleted_paths'] : array();
            $baseline_result = $this->fs->merge_file_baseline( $baseline_files, $env['staging_dir'], $set_paths, $delete_paths, '', $env['prod_dir'] );
            if ( is_wp_error( $baseline_result ) ) {
                return $baseline_result;
            }
            update_option( 'stagebridge_push_file_baseline', $baseline_result, false );
            StageBridge_Progress::log( 'Shared file baseline advanced only for reconciled paths.', 'info', 'push' );
        }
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

            $warmup_started = time() - 1;
            $this->warm_generated_assets( $env['staging_url'], $env['prod_url'] );
            $recent_paths = $this->fs->build_recent_file_path_list(
                $env['staging_dir'],
                $excludes,
                $warmup_started,
                function( $checked ) use ( $env, $job ) {
                    $heartbeat = $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking generated files: ' . (int) $checked . ' file(s) scanned', 95, 100 );
                }
            );
            if ( is_wp_error( $recent_paths ) ) {
                return $recent_paths;
            }
            $baseline_option = get_option( 'stagebridge_push_file_baseline', array() );
            $baseline_files  = $this->fs->read_file_baseline( $baseline_option );
            $generated_plan = array(
                'copy_paths'     => array(),
                'equal_paths'    => array(),
                'conflict_paths' => array(),
            );
            if ( ! empty( $recent_paths ) ) {
                $generated_plan = $this->fs->build_changed_file_plan(
                    $env['staging_dir'],
                    $env['prod_dir'],
                    $baseline_files,
                    $excludes,
                    'push',
                    ! empty( $options['force_overwrite'] ),
                    null,
                    $recent_paths
                );
                if ( is_wp_error( $generated_plan ) ) {
                    return $generated_plan;
                }
            }

            $missing_files = $this->fs->create_planned_file_records(
                $env['staging_dir'],
                (array) $generated_plan['copy_paths'],
                $env['prod_dir'],
                empty( $options['force_overwrite'] )
            );
            if ( is_wp_error( $missing_files ) ) {
                return $missing_files;
            }

            $job['generated_excludes'] = $excludes;
            $job['generated_equal_paths'] = (array) $generated_plan['equal_paths'];
            $job['generated_copy_paths'] = (array) $generated_plan['copy_paths'];
            $job['report']['generated_file_conflicts'] = count( (array) $generated_plan['conflict_paths'] );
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
                $baseline_result = $this->fs->merge_file_baseline(
                    $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) ),
                    $env['staging_dir'],
                    (array) $job['generated_equal_paths'],
                    array(),
                    '',
                    $env['prod_dir']
                );
                if ( is_wp_error( $baseline_result ) ) {
                    return $baseline_result;
                }
                update_option( 'stagebridge_push_file_baseline', $baseline_result, false );
                StageBridge_Progress::log( 'Generated file check complete: no changed included files found.', 'info', 'push' );
                return true;
            }
        }

        $batch_size = $this->normalize_file_batch_size( $batch_size );
        $offset     = isset( $job['generated_done_count'] ) ? (int) $job['generated_done_count'] : 0;
        $slice      = $this->fs->read_file_list_slice( $job['generated_list_path'] ?? '', $offset, $batch_size );
        if ( is_wp_error( $slice ) ) {
            return $slice;
        }

        $copied = $this->fs->copy_planned_files(
            $env['staging_dir'],
            $env['prod_dir'],
            $slice,
            function() use ( $env, $job ) {
                $heartbeat = $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                if ( is_wp_error( $heartbeat ) ) {
                    throw new RuntimeException( $heartbeat->get_error_message() );
                }
            },
            new StageBridge_Request_Budget(),
            true
        );
        if ( is_wp_error( $copied ) ) {
            return $copied;
        }
        $job['report']['generated_files_copied'] = (int) ( $job['report']['generated_files_copied'] ?? 0 ) + (int) $copied['copied'];
        $job['generated_done_count'] += (int) $copied['processed'];

        $total     = max( 1, (int) ( $job['generated_total'] ?? 0 ) );
        $done      = min( $total, (int) ( $job['generated_done_count'] ?? 0 ) );
        $phase_pct = (int) round( ( $done / $total ) * 100 );
        StageBridge_Progress::update( "Copying generated files: {$done} / {$total}", 95 + (int) round( $phase_pct * 0.02 ), 100, $phase_pct );

        if ( $done >= $total ) {
            $job['generated_done'] = true;
            $this->fs->delete_file_list( $job['generated_list_path'] ?? '' );
            $baseline_result = $this->fs->merge_file_baseline(
                $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) ),
                $env['staging_dir'],
                array_merge( (array) $job['generated_equal_paths'], (array) $job['generated_copy_paths'] ),
                array(),
                '',
                $env['prod_dir']
            );
            if ( is_wp_error( $baseline_result ) ) {
                return $baseline_result;
            }
            update_option( 'stagebridge_push_file_baseline', $baseline_result, false );
            StageBridge_Progress::log( 'Generated file check complete.', 'info', 'push' );
            return true;
        }

        return false;
    }

    private function run_job_smart_db_step( &$job ) {
        $env = $job['env'];
        $groups = (array) ( $job['smart_groups'] ?? array() );
        $index  = (int) ( $job['smart_index'] ?? 0 );
        if ( ! isset( $groups[ $index ] ) ) {
            $job['smart_done'] = true;
            return;
        }
        $tables = (array) $groups[ $index ];
        $source_check = $this->verify_source_tables_unchanged( $job, $tables );
        if ( is_wp_error( $source_check ) ) {
            throw new Exception( $source_check->get_error_message() );
        }
        StageBridge_Progress::update( 'Applying changed content items...', 60, 100, 10 );
        StageBridge_Progress::log( 'Smart database push group ' . ( $index + 1 ) . ' of ' . count( $groups ) . '.', 'info', 'push' );

        $baseline = $this->db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );
        $smart = $this->db->smart_push_rows(
            $env['staging_prefix'],
            $env['prod_prefix'],
            $tables,
            $baseline,
            $env['staging_url'],
            $env['prod_url'],
            rtrim( $env['staging_dir'], '/' ),
            rtrim( $env['prod_dir'], '/' ),
            array(
                'protect_woocommerce_data' => ! empty( $job['options']['protect_woocommerce_data'] ),
                'force_overwrite' => ! empty( $job['options']['force_overwrite'] ),
                'heartbeat_callback' => function() use ( $env, $job ) {
                    return $this->heartbeat_job_locks( $env['prod_dir'], $job['job_id'] );
                },
            )
        );

        if ( ! empty( $smart['write_errors'] ) ) {
            throw new Exception( esc_html( (int) $smart['write_errors'] . ' database write(s) failed. No success report was issued.' ) );
        }

        $job['report']['db_rows_pushed']    += (int) $smart['rows_pushed'];
        $job['report']['db_rows_skipped']   += (int) $smart['rows_skipped'];
        $job['report']['db_row_conflicts']  += (int) $smart['row_conflicts'];
        $job['report']['db_conflict_examples'] = array_slice( array_merge(
            (array) ( $job['report']['db_conflict_examples'] ?? array() ),
            (array) $smart['conflicts']
        ), 0, 20 );
        $baseline = $this->merge_smart_db_baseline( $baseline, $smart, $env['staging_prefix'], $env['prod_prefix'] );
        $stored_baseline = $this->db->write_push_baseline( $baseline );
        if ( is_wp_error( $stored_baseline ) ) {
            throw new Exception( esc_html( $stored_baseline->get_error_message() ) );
        }
        update_option( 'stagebridge_push_db_baseline', $stored_baseline, false );
        $job['smart_index'] = $index + 1;
        $job['smart_done'] = $job['smart_index'] >= count( $groups );
        $group_pct = count( $groups ) ? (int) round( ( $job['smart_index'] / count( $groups ) ) * 100 ) : 100;
        StageBridge_Progress::update( 'Changed database items applied.', 60 + (int) round( $group_pct * 0.05 ), 100, $group_pct );

        StageBridge_Progress::log(
            'Smart database group complete: ' . $smart['rows_pushed'] . ' item(s) pushed, ' .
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
        if ( (string) ( $job['swap_in_progress_suffix'] ?? '' ) === $suffix && $this->db->has_table_snapshot( $env['prod_prefix'], $suffix ) ) {
            $job['swapped_suffixes'][] = $suffix;
            $job['swapped_suffixes'] = array_values( array_unique( $job['swapped_suffixes'] ) );
            $job['replace_table'] = $env['prod_prefix'] . $suffix;
            $job['replace_offset'] = 0;
            $job['swap_in_progress_suffix'] = '';
            StageBridge_Progress::log( 'Recovered the completed table swap for ' . $suffix . ' after an interrupted response.', 'warning', 'push' );
            return;
        }
        $source_check = $this->verify_source_tables_unchanged( $job, array( $table ) );
        if ( is_wp_error( $source_check ) ) {
            throw new Exception( $source_check->get_error_message() );
        }
        if ( empty( $job['options']['force_overwrite'] ) ) {
            $baseline = $this->db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );
            $base_sig = (string) ( $baseline['tables'][ $suffix ]['signature'] ?? '' );
            if ( '' === $base_sig || ! $this->db->table_matches_signature( $env['prod_prefix'] . $suffix, $base_sig ) ) {
                $job['report']['db_table_conflicts']++;
                $job['whole_index'] = (int) $job['whole_index'] + 1;
                StageBridge_Progress::log( 'Skipped table ' . $suffix . ' because production changed after the push plan was prepared.', 'warning', 'push' );
                return;
            }
        }
        $total_tables = max( 1, count( (array) $job['whole_tables'] ) );
        $phase_pct    = 35 + (int) round( min( 1, ( (int) $job['whole_index'] / $total_tables ) ) * 45 );
        StageBridge_Progress::update( 'Swapping database table: ' . $suffix, 65, 100, $phase_pct );
        StageBridge_Progress::log( 'Swapping database table: ' . $table, 'info', 'push' );

        $job['swap_in_progress_suffix'] = $suffix;
        $this->save_job( $job );
        $result = $this->db->swap_clone_tables( $env['staging_prefix'], $env['prod_prefix'], array( $table ) );
        if ( is_wp_error( $result ) ) {
            throw new Exception( esc_html( $result->get_error_message() ) );
        }

        $job['report']['tables_pushed'] += (int) $result;
        $job['swapped_suffixes'][] = $suffix;
        $job['replace_table'] = $env['prod_prefix'] . $suffix;
        $job['replace_offset'] = 0;
        $job['swap_in_progress_suffix'] = '';
        if ( ! isset( $job['replace_candidate_columns'] ) || ! is_array( $job['replace_candidate_columns'] ) ) {
            $job['replace_candidate_columns'] = array();
        }
        $replace_table = $job['replace_table'];
        $replacements = array(
            array( $env['staging_url'], $env['prod_url'] ),
            array( rtrim( $env['staging_dir'], '/' ), rtrim( $env['prod_dir'], '/' ) ),
        );
        $candidate_columns = $this->db->get_search_replace_candidate_columns( $replace_table, $replacements );
        if ( is_wp_error( $candidate_columns ) ) {
            throw new Exception( esc_html( $candidate_columns->get_error_message() ) );
        }
        $job['replace_candidate_columns'][ $replace_table ] = array_values( array_map( 'strval', (array) $candidate_columns ) );
        if ( empty( $candidate_columns ) ) {
            return $this->finish_job_replace_table( $job, $replace_table, 'Safely swapped table ' . $suffix . '; URL replacement skipped because no staging URL or path references were found.' );
        }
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
        if ( ! isset( $job['replace_candidate_columns'] ) || ! is_array( $job['replace_candidate_columns'] ) ) {
            $job['replace_candidate_columns'] = array();
        }
        if ( ! array_key_exists( $table, $job['replace_candidate_columns'] ) ) {
            $candidate_columns = $this->db->get_search_replace_candidate_columns( $table, $replacements );
            if ( is_wp_error( $candidate_columns ) ) {
                throw new Exception( esc_html( $candidate_columns->get_error_message() ) );
            }
            $job['replace_candidate_columns'][ $table ] = array_values( array_map( 'strval', (array) $candidate_columns ) );
            $this->save_job( $job );
        }

        $candidate_columns = (array) $job['replace_candidate_columns'][ $table ];
        if ( empty( $candidate_columns ) ) {
            return $this->finish_job_replace_table( $job, $table, 'URL replacement skipped for ' . $table . '; no staging URL or path references were found.' );
        }

        $limit  = $this->normalize_db_batch_size( $batch_size );
        $total_tables = max( 1, count( (array) $job['whole_tables'] ) );
        $overall      = min( 1, (int) $job['whole_index'] / $total_tables );
        $pct          = 82 + (int) round( $overall * 10 );
        $label        = $offset > 0
            ? 'Updating URLs: table ' . ( (int) $job['whole_index'] + 1 ) . ' / ' . $total_tables . ', row offset ' . $offset
            : 'Updating URLs: table ' . ( (int) $job['whole_index'] + 1 ) . ' / ' . $total_tables;
        $phase_pct = 35 + (int) round( $overall * 60 );
        StageBridge_Progress::update( $label, $pct, 100, $phase_pct );
        $result = $this->db->search_replace_table_chunk( $table, $replacements, $offset, $limit, $candidate_columns );
        if ( is_wp_error( $result ) ) {
            throw new Exception( esc_html( $result->get_error_message() ) );
        }

        if ( ! empty( $result['done'] ) ) {
            return $this->finish_job_replace_table( $job, $table, 'Table URL replacement complete for ' . $table . '.' );
        }

        $job['replace_offset'] = (int) $result['next_offset'];
        return false;
    }

    private function finish_job_replace_table( &$job, $table, $log_message ) {
        $env = $job['env'];
        $completed_suffix = substr( $table, strlen( $env['prod_prefix'] ) );
        $job['replace_table'] = '';
        $job['replace_offset'] = 0;
        $job['whole_index'] = (int) $job['whole_index'] + 1;
        if ( isset( $job['replace_candidate_columns'][ $table ] ) ) {
            unset( $job['replace_candidate_columns'][ $table ] );
        }
        $this->db->fix_prefix_references( $env['staging_prefix'], $env['prod_prefix'] );
        $this->db->repair_user_capabilities( $env['staging_prefix'], $env['prod_prefix'], get_current_user_id() );
        $this->restore_current_user_access( $job['current_user_access'], $env['prod_prefix'] );
        $this->normalize_production_environment_options( $env['prod_prefix'], $env['prod_url'], $env['staging_slug'], $env['staging_prefix'], $env['staging_url'] );
        $this->advance_db_baseline_for_suffix( $env['staging_prefix'], $env['prod_prefix'], $completed_suffix );
        StageBridge_Progress::log( $log_message, 'info', 'push' );
        return true;
    }

    private function finish_job( &$job ) {
        $env = $job['env'];
        $this->fs->delete_file_list( $job['generated_list_path'] ?? '' );
        $this->fs->delete_file_list( $job['files_copy_list_path'] ?? '' );
        $this->normalize_production_environment_options( $env['prod_prefix'], $env['prod_url'], $env['staging_slug'], $env['staging_prefix'], $env['staging_url'] );
        $this->unlock_production( $env['prod_dir'], $job['job_id'] );
        $this->release_push_mutex( $job['job_id'] );
        StageBridge_Progress::log( 'Production lock released.', 'info', 'push' );
        wp_cache_flush();
        $health = wp_safe_remote_get( $env['prod_url'], array(
            'timeout'     => 12,
            'redirection' => 3,
            'headers'     => array( 'X-StageBridge-Health-Check' => '1' ),
        ) );
        $health_code = is_wp_error( $health ) ? 0 : (int) wp_remote_retrieve_response_code( $health );
        $health_body = is_wp_error( $health ) ? '' : strtolower( (string) wp_remote_retrieve_body( $health ) );
        $critical_error_page = false !== strpos( $health_body, 'there has been a critical error' ) || false !== strpos( $health_body, 'there has been a critical error on this website' );
        if ( is_wp_error( $health ) || $health_code < 200 || $health_code >= 400 || $critical_error_page ) {
            StageBridge_Progress::log( 'Post-push health check could not confirm a healthy production response.', 'warning', 'push' );
            $job['report']['health_check'] = 'warning';
            $job['report']['completion_status'] = 'warning';
        } else {
            $job['report']['health_check'] = 'passed';
            $job['report']['completion_status'] = 'success';
            $this->db->cleanup_table_snapshots();
        }
        $this->operation_lock->release( $job['job_id'] );
        do_action( 'stagebridge_after_push', $job['report'], $env );
        if ( empty( $job['report']['database_skipped'] ) && empty( $job['report']['db_row_conflicts'] ) && empty( $job['report']['db_table_conflicts'] ) ) {
            update_option( 'stagebridge_content_change_journal', array(), false );
        }
        $completion_message = 'warning' === $job['report']['completion_status']
            ? 'Push finished, but production health could not be confirmed. Review the site before continuing.'
            : 'Push complete. Production has been updated.';
        StageBridge_Progress::complete( $completion_message );
        StageBridge_Logger::log( $completion_message, 'warning' === $job['report']['completion_status'] ? 'warning' : 'info', 'push' );
        $this->maybe_notify( 'warning' === $job['report']['completion_status'] ? 'Push Needs Review' : 'Push Complete', $completion_message );
        delete_transient( $this->push_token_key() );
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
            'warning'    => $finished && 'warning' === ( $job['report']['completion_status'] ?? '' ),
        );
    }

    private function get_job_phase_index( $job ) {
        $labels = (array) ( $job['phase_labels'] ?? array() );
        $label  = 'Finishing push';
        if ( empty( $job['files_done'] ) ) {
            $label = 'Checking file changes';
        } elseif ( empty( $job['smart_done'] ) || ! empty( $job['replace_table'] ) || (int) ( $job['whole_index'] ?? 0 ) < count( (array) ( $job['whole_tables'] ?? array() ) ) ) {
            $label = 'Applying database changes';
        } elseif ( empty( $job['generated_done'] ) ) {
            $label = 'Checking generated files';
        }
        $index = array_search( $label, $labels, true );
        return false === $index ? 1 : $index + 1;
    }

    private function save_job( $job ) {
        update_option( 'stagebridge_push_job_' . sanitize_key( $job['job_id'] ), $job, false );
    }

    private function load_job( $job_id ) {
        $job_id = sanitize_key( $job_id );
        $job = get_option( 'stagebridge_push_job_' . $job_id, false );
        if ( ! is_array( $job ) ) {
            $job = get_transient( $this->completed_job_key( $job_id ) );
        }
        return is_array( $job ) ? $job : false;
    }

    private function delete_job( $job_id ) {
        delete_option( 'stagebridge_push_job_' . sanitize_key( $job_id ) );
    }

    private function completed_job_key( $job_id ) {
        return 'stagebridge_push_completed_' . sanitize_key( $job_id );
    }

    private function normalize_db_batch_size( $batch_size = 0 ) {
        $default    = (int) get_option( 'stagebridge_db_batch_size', 300 );
        $batch_size = $batch_size > 0 ? (int) $batch_size : $default;
        return max( 50, min( 5000, $batch_size ) );
    }

    private function verify_source_tables_unchanged( &$job, $tables ) {
        $prefix     = (string) ( $job['env']['staging_prefix'] ?? '' );
        $signatures = (array) ( $job['source_table_signatures'] ?? array() );
        foreach ( (array) $tables as $table ) {
            $suffix = substr( (string) $table, strlen( $prefix ) );
            if ( 'options' === $suffix || ! isset( $signatures[ $suffix ] ) ) {
                continue;
            }
            if ( ! $this->db->table_matches_signature( $table, $signatures[ $suffix ] ) ) {
                $job['source_table_signatures'][ $suffix ] = $this->db->table_signature( $table );
                StageBridge_Progress::log(
                    'Staging table ' . $suffix . ' changed after planning. Its source plan was refreshed before applying database changes.',
                    'warning',
                    'push'
                );
            }
        }
        return true;
    }

    private function maybe_notify( $subject, $body ) {
        if ( ! get_option( 'stagebridge_notify_email_enabled', false ) ) return;
        wp_mail( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ), '[StageBridge] ' . $subject, $body );
    }

    private function lock_production( $prod_dir, $owner = '', $heartbeat = false ) {
        $prod_dir = trailingslashit( $prod_dir );
        if ( ! is_dir( $prod_dir ) || ! wp_is_writable( $prod_dir ) ) {
            return new WP_Error( 'production_lock_failed', 'Production could not be locked because the production root is not writable.' );
        }

        $lock_file = $prod_dir . '.maintenance';
        $owner     = sanitize_key( $owner ? $owner : ( $this->lock_owner ? $this->lock_owner : 'legacy_' . wp_generate_password( 10, false ) ) );
        $this->lock_owner = $owner;

        if ( file_exists( $lock_file ) ) {
            $existing = stagebridge_read_local_file( $lock_file );
            $owned    = is_string( $existing ) && false !== strpos( $existing, 'StageBridge owner: ' . $owner );
            if ( ! $owned ) {
                $stagebridge_marker = is_string( $existing ) && false !== strpos( $existing, 'StageBridge owner:' );
                preg_match( '/\$upgrading\s*=\s*(\d+)/', (string) $existing, $matches );
                $age = time() - (int) ( $matches[1] ?? time() );
                if ( $stagebridge_marker && $age >= 30 * MINUTE_IN_SECONDS ) {
                    wp_delete_file( $lock_file );
                } else {
                    return new WP_Error( 'production_already_locked', 'Production is already in maintenance mode or owned by another operation.' );
                }
            }
            if ( $owned && ! $heartbeat ) {
                return true;
            }
        }

        $contents  = "<?php\n";
        $contents .= '$upgrading = ' . time() . ";\n";
        $contents .= "/* StageBridge owner: " . $owner . " */\n";
        $contents .= "/* Production is temporarily locked during staging push. */\n";

        if ( ! stagebridge_write_local_file( $lock_file, $contents, LOCK_EX ) ) {
            return new WP_Error( 'production_lock_failed', 'Could not create the production lock file.' );
        }

        return true;
    }

    private function heartbeat_job_locks( $prod_dir, $job_id ) {
        $maintenance = $this->lock_production( $prod_dir, $job_id, true );
        if ( is_wp_error( $maintenance ) ) {
            return $maintenance;
        }
        $operation = $this->operation_lock->heartbeat( $job_id );
        if ( is_wp_error( $operation ) ) {
            return $operation;
        }
        if ( '' !== $this->active_step_lock_key && '' !== $this->active_step_lock_token ) {
            $current = get_option( $this->active_step_lock_key, array() );
            if ( ! is_array( $current ) || ! hash_equals( (string) ( $current['token'] ?? '' ), $this->active_step_lock_token ) ) {
                return new WP_Error( 'push_step_lock_lost', 'The active push step lost its execution lock.' );
            }
            $current['created_at'] = time();
            update_option( $this->active_step_lock_key, $current, false );
        }
        return true;
    }

    private function unlock_production( $prod_dir, $owner = '' ) {
        $lock_file = trailingslashit( $prod_dir ) . '.maintenance';
        $owner     = sanitize_key( $owner ? $owner : $this->lock_owner );
        if ( file_exists( $lock_file ) && '' !== $owner ) {
            $contents = stagebridge_read_local_file( $lock_file );
            if ( ! is_string( $contents ) || false === strpos( $contents, 'StageBridge owner: ' . $owner ) ) {
                return;
            }
            wp_delete_file( $lock_file );
        }
    }

    private function push_token_key() {
        return 'stagebridge_push_token_' . get_current_user_id();
    }

    private function get_push_token_state() {
        $state = get_transient( $this->push_token_key() );
        if ( ! is_array( $state ) || (int) ( $state['user_id'] ?? 0 ) !== get_current_user_id() ) {
            return array();
        }
        return $state;
    }

    private function acquire_push_mutex( $job_id ) {
        $job_id = sanitize_key( $job_id );
        $active = get_option( 'stagebridge_active_push_job', array() );
        if ( is_array( $active ) && ! empty( $active['job_id'] ) ) {
            $age = time() - (int) ( $active['heartbeat'] ?? $active['created_at'] ?? 0 );
            if ( $age < 30 * MINUTE_IN_SECONDS ) {
                return new WP_Error( 'push_already_running', 'Another production push is already running.' );
            }
            delete_option( 'stagebridge_active_push_job' );
        }

        $created = add_option( 'stagebridge_active_push_job', array(
            'job_id'     => $job_id,
            'user_id'    => get_current_user_id(),
            'created_at' => time(),
            'heartbeat'  => time(),
        ), '', false );

        return $created ? true : new WP_Error( 'push_already_running', 'Another production push is already running.' );
    }

    private function owns_push_mutex( $job_id ) {
        $active = get_option( 'stagebridge_active_push_job', array() );
        if ( ! is_array( $active ) || sanitize_key( $job_id ) !== sanitize_key( $active['job_id'] ?? '' ) ) {
            return false;
        }
        $active['heartbeat'] = time();
        update_option( 'stagebridge_active_push_job', $active, false );
        return true;
    }

    private function release_push_mutex( $job_id ) {
        $active = get_option( 'stagebridge_active_push_job', array() );
        if ( is_array( $active ) && sanitize_key( $job_id ) === sanitize_key( $active['job_id'] ?? '' ) ) {
            delete_option( 'stagebridge_active_push_job' );
        }
    }

    private function prepare_push_excludes( $staging_dir, $excluded_paths = array() ) {
        return $this->fs->prepare_excludes( $staging_dir, array_merge(
            array_merge( array(
                'wp-config.php',
                '.htaccess',
                '.htpasswd',
                'index.php',
                'robots.txt',
                '.maintenance',
                StageBridge_Backup::get_backup_relative_path(),
            ), stagebridge_runtime_exclude_paths() ),
            (array) $excluded_paths
        ) );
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

    private function merge_smart_db_baseline( $baseline, $smart, $source_prefix, $dest_prefix ) {
        $baseline = is_array( $baseline ) ? $baseline : array();
        $baseline['tables'] = isset( $baseline['tables'] ) && is_array( $baseline['tables'] ) ? $baseline['tables'] : array();
        $baseline['content_objects'] = isset( $baseline['content_objects'] ) && is_array( $baseline['content_objects'] ) ? $baseline['content_objects'] : array();

        foreach ( (array) ( $smart['baseline_row_updates'] ?? array() ) as $suffix => $updates ) {
            if ( ! isset( $baseline['tables'][ $suffix ]['rows'] ) || ! is_array( $baseline['tables'][ $suffix ]['rows'] ) ) {
                $baseline['tables'][ $suffix ]['rows'] = array();
            }
            foreach ( (array) $updates as $row_id => $signature ) {
                $baseline['tables'][ $suffix ]['rows'][ (string) $row_id ] = (string) $signature;
            }
        }
        foreach ( (array) ( $smart['baseline_row_deletes'] ?? array() ) as $suffix => $row_ids ) {
            foreach ( (array) $row_ids as $row_id ) {
                unset( $baseline['tables'][ $suffix ]['rows'][ (string) $row_id ] );
            }
        }
        foreach ( (array) ( $smart['baseline_content_updates'] ?? array() ) as $post_id => $entry ) {
            $baseline['content_objects'][ (string) $post_id ] = $entry;
        }
        foreach ( (array) ( $smart['baseline_content_deletes'] ?? array() ) as $post_id ) {
            unset( $baseline['content_objects'][ (string) $post_id ] );
        }

        if ( empty( $smart['row_conflicts'] ) && empty( $smart['write_errors'] ) ) {
            foreach ( (array) ( $smart['tables_touched'] ?? array() ) as $source_table ) {
                $suffix = 0 === strpos( (string) $source_table, (string) $source_prefix )
                    ? substr( (string) $source_table, strlen( (string) $source_prefix ) )
                    : '';
                if ( '' === $suffix || ! isset( $baseline['tables'][ $suffix ] ) ) {
                    continue;
                }
                $baseline['tables'][ $suffix ]['source_signature'] = $this->db->table_signature( $source_prefix . $suffix );
                $baseline['tables'][ $suffix ]['dest_signature']   = $this->db->table_signature( $dest_prefix . $suffix );
                $baseline['tables'][ $suffix ]['signature']        = $baseline['tables'][ $suffix ]['dest_signature'];
            }
        }

        return $baseline;
    }

    private function advance_db_baseline_for_suffix( $staging_prefix, $prod_prefix, $suffix ) {
        $partial  = $this->db->create_push_row_baseline( $prod_prefix, array( $suffix ) );
        $partial  = $this->db->prepare_pair_baseline( $partial, $staging_prefix, $prod_prefix );
        $baseline = $this->db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );
        $baseline = is_array( $baseline ) ? $baseline : array();
        $baseline['tables'] = isset( $baseline['tables'] ) && is_array( $baseline['tables'] ) ? $baseline['tables'] : array();
        if ( isset( $partial['tables'][ $suffix ] ) ) {
            $baseline['tables'][ $suffix ] = $partial['tables'][ $suffix ];
        }
        if ( in_array( $suffix, array( 'posts', 'postmeta', 'term_relationships', 'terms', 'termmeta', 'term_taxonomy' ), true ) && isset( $partial['content_objects'] ) ) {
            $baseline['content_objects'] = $partial['content_objects'];
        }
        $stored = $this->db->write_push_baseline( $baseline );
        if ( ! is_wp_error( $stored ) ) {
            update_option( 'stagebridge_push_db_baseline', $stored, false );
        }
    }

    private function build_smart_table_groups( $tables, $prefix ) {
        $content = array();
        $groups  = array();
        foreach ( (array) $tables as $table ) {
            $suffix = 0 === strpos( (string) $table, (string) $prefix ) ? substr( (string) $table, strlen( (string) $prefix ) ) : '';
            if ( in_array( $suffix, array( 'posts', 'postmeta', 'term_relationships', 'terms', 'termmeta', 'term_taxonomy' ), true ) ) {
                $content[] = $table;
            } else {
                $groups[] = array( $table );
            }
        }
        if ( ! empty( $content ) ) {
            array_unshift( $groups, $content );
        }
        return $groups;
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
