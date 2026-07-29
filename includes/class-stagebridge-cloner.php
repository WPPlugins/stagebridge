<?php
/**
 * StageBridge_Cloner — Clone system.
 *
 * The file transfer intentionally uses StageBridge_Filesystem::copy_directory(), the
 * same path used by sync. Earlier versions stored large path payloads in a
 * transient and copied from that list in chunks; on larger installs that could
 * leave staging incomplete when the stored list became unreliable.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Cloner {

    const JOB_TTL    = 7200;

    private $db;
    private $fs;

    public function __construct() {
        $this->db = new StageBridge_Database();
        $this->fs = new StageBridge_Filesystem();
    }

    // ================================================================
    // Step 1 — Initialise
    // ================================================================

    /**
     * Count source files and store the clone job.
     * The staging directory is NOT created yet, so the scan cannot see files
     * being written into the destination.
     *
     * @param  array $args { staging_slug, excluded_paths, selected_tables, staging_prefix, include_large_files, include_large_tables }
     * @return array|WP_Error { job_id, total_files, staging_slug, staging_url }
     */
    public function clone_init( $args = array() ) {
        global $wpdb;

        if ( defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING ) {
            return new WP_Error( 'clone_from_production_only', 'Create staging from the production dashboard, not from staging.' );
        }
        if ( get_option( 'stagebridge_staging_exists', false ) ) {
            return new WP_Error( 'staging_already_exists', 'A staging environment already exists. Delete it before creating another one.' );
        }

        $staging_slug   = sanitize_file_name( $args['staging_slug']   ?? get_option( 'stagebridge_staging_slug', 'staging' ) );
        if ( '' === $staging_slug || in_array( strtolower( $staging_slug ), array( '.', '..', 'wp-admin', 'wp-content', 'wp-includes' ), true ) ) {
            return new WP_Error( 'invalid_staging_folder', 'Choose a safe staging folder name.' );
        }
        $staging_prefix = preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $args['staging_prefix'] ?? 'stg_' ) );
        if ( '' === $staging_prefix || $staging_prefix === $wpdb->prefix ) {
            $staging_prefix = 'stagebridge_' . substr( md5( stagebridge_site_root_path() ), 0, 8 ) . '_';
        }
        $excluded_paths      = (array) ( $args['excluded_paths'] ?? array() );
        $selected_tables     = isset( $args['selected_tables'] ) && is_array( $args['selected_tables'] )
            ? array_values( array_map( 'strval', $args['selected_tables'] ) )
            : null;
        if ( is_array( $selected_tables ) && empty( $selected_tables ) ) {
            return new WP_Error( 'no_clone_tables', 'Select at least one database table before creating staging.' );
        }
        $include_large_files = ! empty( $args['include_large_files'] );
        $include_large_tables = ! empty( $args['include_large_tables'] );
        $this->fs->configure_large_file_policy( $include_large_files );
        $prod_url       = get_option( 'siteurl' );
        $staging_mode   = sanitize_key( $args['staging_url_mode'] ?? get_option( 'stagebridge_staging_url_mode', 'subdirectory' ) );
        if ( ! in_array( $staging_mode, array( 'subdirectory', 'subdomain' ), true ) ) {
            $staging_mode = 'subdirectory';
        }
        $staging_subdomain = sanitize_title( $args['staging_subdomain'] ?? get_option( 'stagebridge_staging_subdomain', 'staging' ) );
        if ( '' === $staging_subdomain ) {
            $staging_subdomain = 'staging';
        }
        $staging_url    = $this->build_staging_url( $prod_url, $staging_slug, $staging_mode, $staging_subdomain );
        $prod_root      = stagebridge_site_root_path();
        $staging_dir    = trailingslashit( $prod_root . $staging_slug );
        $normalized_root = trailingslashit( wp_normalize_path( $prod_root ) );
        $normalized_dest = trailingslashit( wp_normalize_path( $staging_dir ) );
        if ( $normalized_dest === $normalized_root || 0 !== strpos( $normalized_dest, $normalized_root ) ) {
            return new WP_Error( 'invalid_staging_path', 'The staging target must be a separate folder inside this WordPress installation.' );
        }
        $job_id         = 'stagebridge_clone_' . wp_generate_password( 12, false );
        $operation_lock = new StageBridge_Operation_Lock( $prod_root );
        $operation_result = $operation_lock->acquire( 'clone', $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }
        $initialization_complete = false;
        register_shutdown_function( function() use ( &$initialization_complete, $operation_lock, $job_id ) {
            if ( ! $initialization_complete ) {
                $operation_lock->release( $job_id );
            }
        } );

        $phase_labels = array(
            'Scanning files',
            'Copying files',
            'Reconciling files',
            'Cloning database',
            'Updating URLs',
            'Writing config',
            'Checking generated files',
            'Saving metadata',
        );

        StageBridge_Progress::start( 'clone', 0, array(
            'current' => 1,
            'total'   => count( $phase_labels ),
            'label'   => $phase_labels[0],
            'labels'  => $phase_labels,
        ) );
        StageBridge_Progress::log( 'Clone initialising. Target: ' . $staging_url, 'info', 'cloner' );
        StageBridge_Progress::update( 'Scanning files...', 2, 100, 0 );

        // Build excludes — merge plugin defaults + settings + user selections.
        $excludes = $this->fs->prepare_excludes( $prod_root, array_merge(
            (array) get_option( 'stagebridge_excludes', array() ),
            $excluded_paths,
            array(
                $staging_slug, // Critical: never copy staging into itself.
                'wp-config.php',
                '.htaccess',
                '.htpasswd',
                'index.php',
                'robots.txt',
                '.maintenance',
            )
        ) );

        // Build the file list before staging exists, then copy it in paced AJAX batches.
        $file_list = $this->fs->build_file_list( $prod_root, $excludes );
        if ( is_wp_error( $file_list ) ) {
            $operation_lock->release( $job_id );
            StageBridge_Progress::fail( $file_list->get_error_message() );
            return $file_list;
        }
        $total_files = count( $file_list );
        $large_files = $this->fs->get_skipped_large_files();
        if ( null === $selected_tables ) {
            $selected_tables = $this->db->get_default_backup_tables( $wpdb->prefix, $include_large_tables );
        }
        $large_tables = $this->db->get_large_table_omissions( $wpdb->prefix, $selected_tables );
        $list_path   = $this->fs->write_file_list( $file_list, $job_id );
        if ( is_wp_error( $list_path ) ) {
            $operation_lock->release( $job_id );
            StageBridge_Progress::fail( $list_path->get_error_message() );
            return $list_path;
        }
        unset( $file_list );

        StageBridge_Progress::log( $total_files . ' files found.', 'info', 'cloner' );
        if ( ! empty( $large_files['count'] ) ) {
            StageBridge_Progress::log(
                (int) $large_files['count'] . ' large file(s) omitted from staging by default (' . $this->fs->format_size( (int) $large_files['size'] ) . ').',
                'warning',
                'cloner'
            );
        }
        if ( ! empty( $large_tables['count'] ) ) {
            StageBridge_Progress::log(
                (int) $large_tables['count'] . ' large database table(s) omitted from staging by default.',
                'warning',
                'cloner'
            );
        }

        $job = array(
            'job_id'          => $job_id,
            'staging_slug'    => $staging_slug,
            'staging_prefix'  => $staging_prefix,
            'staging_dir'     => $staging_dir,
            'staging_url'     => $staging_url,
            'staging_mode'    => $staging_mode,
            'staging_subdomain' => $staging_subdomain,
            'source_root'     => untrailingslashit( wp_normalize_path( $prod_root ) ),
            'prod_url'        => $prod_url,
            'prod_prefix'     => $wpdb->prefix,
            'excludes'        => $excludes,
            'include_large_files' => $include_large_files,
            'include_large_tables' => $include_large_tables,
            'large_files_skipped' => $large_files,
            'selected_tables' => $selected_tables,
            'large_tables_skipped' => $large_tables,
            'file_list_path'  => $list_path,
            'cloned_tables'   => array(),
            'phase_labels'    => $phase_labels,
            'total_files'     => $total_files,
            'done_files'      => 0,
            'files_done'      => false,
            'transfer_baseline_capture' => true,
            'transfer_baseline_chunks'  => array(),
            'started_at_ts'    => time(),
            'created_at'      => current_time( 'mysql' ),
        );

        if ( ! set_transient( $job_id, $job, self::JOB_TTL ) ) {
            $this->fs->delete_file_list( $list_path );
            $operation_lock->release( $job_id );
            return new WP_Error( 'clone_job_save_failed', 'Could not save the resumable clone job.' );
        }
        $initialization_complete = true;

        return array(
            'job_id'      => $job_id,
            'total_files' => $job['total_files'],
            'staging_slug' => $staging_slug,
            'staging_url'  => $staging_url,
            'large_files_skipped' => $large_files,
            'large_tables_skipped' => $large_tables,
        );
    }

    // ================================================================
    // Step 2 — Copy files
    // ================================================================

    /**
     * Copy files using the same transfer path as sync.
     *
     * @param  string $job_id
     * @return array|WP_Error { files_done, done_files, total_files }
     */
    public function clone_chunk( $job_id, $batch_size = 0 ) {
        $job = get_transient( $job_id );
        if ( ! $job ) {
            return new WP_Error( 'job_missing', 'Clone job not found or expired. Please start again.' );
        }
        $operation_lock = new StageBridge_Operation_Lock( $job['source_root'] ?? '' );
        $operation_result = $operation_lock->heartbeat( $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }

        if ( $job['files_done'] ) {
            return array( 'files_done' => true, 'done_files' => $job['done_files'], 'total_files' => $job['total_files'] );
        }

        if ( empty( $job['prepared'] ) ) {
            StageBridge_Progress::phase( 2, count( $job['phase_labels'] ), 'Copying files', $job['phase_labels'] );
            StageBridge_Progress::update( 'Preparing staging files...', 5, 100, 0 );
            $this->fs->delete_directory( $job['staging_dir'] );
            wp_mkdir_p( $job['staging_dir'] );
            $job['prepared'] = true;
        }

        $batch_size = $this->normalize_file_batch_size( $batch_size );
        $offset     = (int) $job['done_files'];
        $slice = $this->fs->read_file_list_slice( $job['file_list_path'] ?? '', $offset, $batch_size );
        if ( is_wp_error( $slice ) ) {
            return $slice;
        }

        $budget         = new StageBridge_Request_Budget();
        $processed      = 0;
        $baseline_paths = array();
        foreach ( $slice as $real_path ) {
            if ( $budget->should_yield( $processed ) ) {
                break;
            }
            if ( ! file_exists( $real_path ) ) {
                $job['done_files']++;
                $processed++;
                continue;
            }
            $source_real = isset( $job['source_root'] ) ? $job['source_root'] : dirname( $real_path );
            $relative    = substr( $real_path, strlen( $source_real ) + 1 );
            $dest_path   = trailingslashit( $job['staging_dir'] ) . $relative;
            $copied_result = $this->fs->copy_file_preserving_mtime( $real_path, $dest_path, $job['staging_dir'] );
            if ( true !== $copied_result ) {
                return is_wp_error( $copied_result )
                    ? $copied_result
                    : new WP_Error( 'clone_file_copy_failed', 'Clone stopped because a file could not be copied: ' . $relative );
            }
            $job['done_files']++;
            $processed++;
            $baseline_paths[] = $relative;
        }
        if ( ! empty( $baseline_paths ) ) {
            $captured = $this->append_transfer_baseline_chunk( $job_id, $job, $baseline_paths );
            if ( is_wp_error( $captured ) ) {
                return $captured;
            }
        }

        $total = (int) $job['total_files'];
        $pct   = $total > 0 ? min( 75, (int) round( ( $job['done_files'] / $total ) * 70 ) + 5 ) : 75;
        $phase_pct = $total > 0 ? (int) round( ( $job['done_files'] / $total ) * 100 ) : 0;
        StageBridge_Progress::update( "Copying files: {$job['done_files']} / {$total}", $pct, 100, $phase_pct );

        if ( $job['done_files'] >= $total ) {
            $job['files_done'] = true;
            StageBridge_Progress::log( 'File copy complete (' . $job['done_files'] . ' files).', 'info', 'cloner' );
        }

        set_transient( $job_id, $job, self::JOB_TTL );

        return array(
            'files_done'  => $job['files_done'],
            'done_files'  => $job['done_files'],
            'total_files' => $job['total_files'],
            'batch_size'  => $batch_size,
        );
    }

    public function abort_job( $job_id ) {
        global $wpdb;

        $job_id = sanitize_key( (string) $job_id );
        if ( '' === $job_id ) {
            return true;
        }

        $job         = get_transient( $job_id );
        $source_root = is_array( $job ) ? (string) ( $job['source_root'] ?? '' ) : '';
        if ( is_array( $job ) && empty( $job['completed'] ) ) {
            $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
            $this->fs->delete_file_list( $job['reconcile_file_list_path'] ?? '' );
            $this->fs->delete_file_list( $job['final_files_list_path'] ?? '' );
            $this->fs->delete_file_list( $job['metadata_content_ids_path'] ?? '' );
            $this->delete_job_chunks( $job['metadata_file_chunks'] ?? array() );
            $this->delete_job_chunks( $job['transfer_baseline_chunks'] ?? array() );
            $this->delete_job_chunks( $job['metadata_db_chunks'] ?? array() );
            $source_root = trailingslashit( wp_normalize_path( $source_root ) );
            $staging_dir = ! empty( $job['staging_dir'] ) ? trailingslashit( wp_normalize_path( $job['staging_dir'] ) ) : '';
            if ( '' !== $staging_dir && $staging_dir !== $source_root && 0 === strpos( $staging_dir, $source_root ) ) {
                $this->fs->delete_directory( $job['staging_dir'] );
            }
            if ( ! empty( $job['staging_prefix'] ) && (string) $job['staging_prefix'] !== (string) $wpdb->prefix ) {
                $this->db->drop_tables( $job['staging_prefix'] );
            }
        }

        delete_transient( $job_id );
        ( new StageBridge_Operation_Lock( $source_root ) )->release( $job_id );
        return true;
    }

    // ================================================================
    // Step 3 — Finish (DB + config)
    // ================================================================

    /**
     * Clone the database, fix URL references, write config files, save meta.
     *
     * @param  string $job_id
     * @return true|WP_Error
     */
    public function clone_finish( $job_id, $batch_size = 0 ) {
        $job = get_transient( $job_id );
        if ( ! $job ) {
            return new WP_Error( 'job_missing', 'Clone job not found or expired.' );
        }
        $this->fs->configure_large_file_policy( ! empty( $job['include_large_files'] ) );
        if ( ! empty( $job['completed'] ) ) {
            return array( 'finished' => true, 'step' => 'complete' );
        }
        $operation_lock = new StageBridge_Operation_Lock( $job['source_root'] ?? '' );
        $operation_result = $operation_lock->heartbeat( $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }

        $staging_dir    = $job['staging_dir'];
        $staging_slug   = $job['staging_slug'];
        $staging_prefix = $job['staging_prefix'];
        $staging_url    = $job['staging_url'];
        $prod_url       = $job['prod_url'];
        $prod_prefix    = $job['prod_prefix'];
        $phase_labels   = ! empty( $job['phase_labels'] ) && is_array( $job['phase_labels'] )
            ? $job['phase_labels']
            : array( 'Scanning files', 'Copying files', 'Cloning database', 'Updating URLs', 'Writing config', 'Saving metadata' );
        $phase_total    = count( $phase_labels );

        if ( empty( $job['reconcile_done'] ) ) {
            StageBridge_Progress::phase( 3, $phase_total, 'Reconciling files', $phase_labels );

            if ( empty( $job['reconcile_prepared'] ) ) {
                StageBridge_Progress::update( 'Checking for files created during clone...', 76, 100, 0 );
                $reconcile_list = $this->fs->build_reconcile_file_list(
                    $job['source_root'],
                    $staging_dir,
                    $job['excludes'],
                    isset( $job['started_at_ts'] ) ? (int) $job['started_at_ts'] : 0
                );
                if ( is_wp_error( $reconcile_list ) ) {
                    StageBridge_Progress::fail( $reconcile_list->get_error_message() );
                    return $reconcile_list;
                }

                $job['reconcile_total'] = count( $reconcile_list );
                $job['reconcile_done_files'] = 0;
                $job['reconcile_file_list_path'] = '';

                if ( $job['reconcile_total'] > 0 ) {
                    $reconcile_path = $this->fs->write_file_list( $reconcile_list, $job_id . '_reconcile' );
                    if ( is_wp_error( $reconcile_path ) ) {
                        StageBridge_Progress::fail( $reconcile_path->get_error_message() );
                        return $reconcile_path;
                    }
                    $job['reconcile_file_list_path'] = $reconcile_path;
                }

                unset( $reconcile_list );
                $job['reconcile_prepared'] = true;
                set_transient( $job_id, $job, self::JOB_TTL );
                StageBridge_Progress::log( $job['reconcile_total'] . ' late or missing file(s) queued for final copy.', 'info', 'cloner' );

                if ( empty( $job['reconcile_total'] ) ) {
                    $job['reconcile_done'] = true;
                    set_transient( $job_id, $job, self::JOB_TTL );
                    StageBridge_Progress::log( 'File reconciliation complete.', 'info', 'cloner' );
                    return array(
                        'finished'         => false,
                        'step'             => 'reconcile',
                        'next_step'        => 'database',
                        'progress_percent' => 78,
                        'progress_label'   => 'Files reconciled. Preparing database clone...',
                    );
                }
            }

            $batch_size = $this->normalize_file_batch_size( $batch_size );
            $offset     = isset( $job['reconcile_done_files'] ) ? (int) $job['reconcile_done_files'] : 0;
            $slice      = $this->fs->read_file_list_slice( $job['reconcile_file_list_path'] ?? '', $offset, $batch_size );
            if ( is_wp_error( $slice ) ) {
                StageBridge_Progress::fail( $slice->get_error_message() );
                return $slice;
            }

            $budget         = new StageBridge_Request_Budget();
            $processed      = 0;
            $baseline_paths = array();
            foreach ( $slice as $real_path ) {
                if ( $budget->should_yield( $processed ) ) {
                    break;
                }
                if ( ! file_exists( $real_path ) ) {
                    $job['reconcile_done_files']++;
                    $processed++;
                    continue;
                }
                $source_real = isset( $job['source_root'] ) ? $job['source_root'] : dirname( $real_path );
                $relative    = substr( wp_normalize_path( $real_path ), strlen( wp_normalize_path( $source_real ) ) + 1 );
                $dest_path   = trailingslashit( $staging_dir ) . $relative;
                $copied_result = $this->fs->copy_file_preserving_mtime( $real_path, $dest_path, $staging_dir );
                if ( true !== $copied_result ) {
                    return is_wp_error( $copied_result )
                        ? $copied_result
                        : new WP_Error( 'clone_reconcile_copy_failed', 'Clone reconciliation stopped because a file could not be copied: ' . $relative );
                }
                $job['reconcile_done_files']++;
                $processed++;
                $baseline_paths[] = $relative;
            }
            if ( ! empty( $baseline_paths ) ) {
                $captured = $this->append_transfer_baseline_chunk( $job_id, $job, $baseline_paths );
                if ( is_wp_error( $captured ) ) {
                    return $captured;
                }
            }

            $total     = max( 1, (int) ( $job['reconcile_total'] ?? 0 ) );
            $done      = min( $total, (int) ( $job['reconcile_done_files'] ?? 0 ) );
            $phase_pct = (int) round( ( $done / $total ) * 100 );
            StageBridge_Progress::update( "Reconciling files: {$done} / {$total}", 76 + (int) round( $phase_pct * 0.02 ), 100, $phase_pct );

            if ( $done >= $total ) {
                $job['reconcile_done'] = true;
                StageBridge_Progress::log( 'File reconciliation complete.', 'info', 'cloner' );
                set_transient( $job_id, $job, self::JOB_TTL );
                return array(
                    'finished'         => false,
                    'step'             => 'reconcile',
                    'next_step'        => 'database',
                    'progress_percent' => 78,
                    'progress_label'   => 'Files reconciled. Preparing database clone...',
                );
            }

            set_transient( $job_id, $job, self::JOB_TTL );
            return array(
                'finished'         => false,
                'step'             => 'reconcile',
                'next_step'        => 'reconcile',
                'progress_percent' => 76 + (int) round( $phase_pct * 0.02 ),
                'progress_label'   => "Reconciling files: {$done} / {$total}",
            );
        }

        if ( empty( $job['db_done'] ) ) {
            StageBridge_Progress::phase( 4, $phase_total, 'Cloning database', $phase_labels );
            if ( ! isset( $job['db_tables'] ) || ! is_array( $job['db_tables'] ) ) {
                $job['db_tables']      = isset( $job['selected_tables'] ) && is_array( $job['selected_tables'] )
                    ? $job['selected_tables']
                    : $this->db->get_default_backup_tables( $prod_prefix, false );
                $job['db_table_index'] = 0;
                set_transient( $job_id, $job, self::JOB_TTL );
                StageBridge_Progress::log( "Cloning DB with prefix '{$staging_prefix}' in resumable table steps...", 'info', 'cloner' );
            }

            $table_count = count( $job['db_tables'] );
            $table_index = (int) ( $job['db_table_index'] ?? 0 );
            if ( $table_index < $table_count ) {
                $budget    = new StageBridge_Request_Budget();
                $processed = 0;
                while ( $table_index < $table_count && ! $budget->should_yield( $processed ) ) {
                    $source_table = (string) $job['db_tables'][ $table_index ];
                    $table_label  = $this->table_label( $source_table, $prod_prefix );
                    $phase_pct    = $table_count > 0 ? (int) round( ( $table_index / $table_count ) * 100 ) : 100;
                    StageBridge_Progress::update(
                        'Cloning database: ' . $table_label . ' (' . ( $table_index + 1 ) . ' / ' . $table_count . ')',
                        78 + (int) round( $phase_pct * 0.02 ),
                        100,
                        $phase_pct
                    );

                    $result = $this->db->clone_tables(
                        $prod_prefix,
                        $staging_prefix,
                        array( $source_table ),
                        function() use ( $operation_lock, $job_id ) {
                            return $operation_lock->heartbeat( $job_id );
                        }
                    );
                    if ( is_wp_error( $result ) ) {
                        StageBridge_Progress::fail( $result->get_error_message() );
                        return $result;
                    }

                    $job['cloned_tables'][] = $source_table;
                    $job['cloned_tables']   = array_values( array_unique( array_map( 'strval', $job['cloned_tables'] ) ) );
                    $table_index++;
                    $processed++;
                    $job['db_table_index'] = $table_index;
                    set_transient( $job_id, $job, self::JOB_TTL );
                }

                if ( $table_index < $table_count ) {
                    return array(
                        'finished'         => false,
                        'step'             => 'database',
                        'next_step'        => 'database',
                        'progress_percent' => 78 + (int) round( ( $table_index / max( 1, $table_count ) ) * 2 ),
                        'progress_label'   => 'Cloned database table ' . $table_index . ' / ' . $table_count . '.',
                    );
                }
            }

            $runtime_tables = $this->db->ensure_stagebridge_runtime_tables( $staging_prefix );
            if ( is_wp_error( $runtime_tables ) ) {
                StageBridge_Progress::fail( $runtime_tables->get_error_message() );
                return $runtime_tables;
            }
            $job['db_done'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            StageBridge_Progress::log( 'Database tables cloned.', 'info', 'cloner' );
            return array(
                'finished'         => false,
                'step'             => 'database',
                'next_step'        => 'urls',
                'progress_percent' => 80,
                'progress_label'   => 'Database cloned. Preparing URL updates...',
            );
        }

        if ( empty( $job['urls_done'] ) ) {
            StageBridge_Progress::phase( 5, $phase_total, 'Updating URLs', $phase_labels );
            $raw_tables = isset( $job['url_replace_tables'] ) && is_array( $job['url_replace_tables'] )
                ? $job['url_replace_tables']
                : $this->map_cloned_tables_to_staging(
                    isset( $job['cloned_tables'] ) && is_array( $job['cloned_tables'] )
                        ? $job['cloned_tables']
                        : (array) ( $job['db_tables'] ?? array() ),
                    $prod_prefix,
                    $staging_prefix
                );
            $tables = $this->filter_url_replace_tables( $raw_tables, $staging_prefix );
            $table_index = isset( $job['url_replace_table_index'] ) ? (int) $job['url_replace_table_index'] : 0;
            if ( $tables !== $raw_tables && $table_index > 0 ) {
                $table_index = $this->remap_filtered_table_index( $raw_tables, $tables, $table_index );
            }
            $offset      = isset( $job['url_replace_offset'] ) ? (int) $job['url_replace_offset'] : 0;
            $row_limit   = $this->normalize_db_batch_size( $batch_size );
            $prod_path    = untrailingslashit( stagebridge_site_root_path() );
            $staging_path = untrailingslashit( wp_normalize_path( $staging_dir ) );

            if ( empty( $tables ) || $table_index >= count( $tables ) ) {
                StageBridge_WooCommerce::preserve_staging_identity( $prod_prefix, $staging_prefix );
                $job['urls_done'] = true;
                set_transient( $job_id, $job, self::JOB_TTL );
                StageBridge_Progress::log( 'URL and path replacement complete.', 'info', 'cloner' );
                return array( 'finished' => false, 'step' => 'urls', 'next_step' => 'capabilities' );
            }

            $job['url_replace_tables'] = $tables;
            $table = $tables[ $table_index ];
            $total_tables = max( 1, count( $tables ) );
            $table_rows   = $this->count_table_rows( $table );
            $table_ratio  = $table_rows > 0 ? min( 1, $offset / $table_rows ) : 0;
            $overall      = min( 1, ( $table_index + $table_ratio ) / $total_tables );
            $url_pct      = 82 + (int) round( $overall * 8 );
            $table_label  = $this->table_label( $table, $staging_prefix );
            $url_label    = $table_rows > 0
                ? 'Updating URLs: ' . $table_label . ' (' . ( $table_index + 1 ) . ' / ' . $total_tables . '), row ' . min( $offset, $table_rows ) . ' / ' . $table_rows
                : 'Updating URLs: ' . $table_label . ' (' . ( $table_index + 1 ) . ' / ' . $total_tables . ')';
                $url_phase_pct = max( 0, min( 100, (int) round( ( ( $url_pct - 80 ) / 8 ) * 100 ) ) );
                StageBridge_Progress::update( $url_label, $url_pct, 100, $url_phase_pct );
            $result = $this->db->search_replace_table_chunk(
                $table,
                array(
                    array( $prod_url, $staging_url ),
                    array( $prod_path, $staging_path ),
                ),
                $offset,
                $row_limit
            );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }

            if ( ! empty( $result['done'] ) ) {
                $job['url_replace_table_index'] = $table_index + 1;
                $job['url_replace_offset'] = 0;
                StageBridge_Progress::log( 'URL replacement checked table: ' . $table, 'info', 'cloner' );
            } else {
                $job['url_replace_table_index'] = $table_index;
                $job['url_replace_offset'] = (int) $result['next_offset'];
            }
            set_transient( $job_id, $job, self::JOB_TTL );
            return array(
                'finished'         => false,
                'step'             => 'urls',
                'next_step'        => 'urls',
                'progress_percent' => $url_pct,
                'progress_label'   => $url_label,
            );
        }

        if ( empty( $job['caps_done'] ) ) {
            StageBridge_Progress::phase( 5, $phase_total, 'Updating URLs', $phase_labels );
            StageBridge_Progress::update( 'Fixing user capabilities...', 88, 100, 100 );
            $this->db->fix_prefix_references( $prod_prefix, $staging_prefix );
            $job['caps_done'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            StageBridge_Progress::log( 'User capabilities and role references fixed.', 'info', 'cloner' );
            return array(
                'finished'         => false,
                'step'             => 'capabilities',
                'next_step'        => 'config',
                'progress_percent' => 91,
                'progress_label'   => 'User capabilities fixed.',
            );
        }

        if ( empty( $job['config_done'] ) ) {
            StageBridge_Progress::phase( 6, $phase_total, 'Writing config', $phase_labels );
            StageBridge_Progress::update( 'Writing configuration files...', 92, 100, 0 );
            $cfg = $this->write_staging_config( $staging_dir, $staging_prefix, $staging_url, $prod_url, $prod_prefix );
            if ( is_wp_error( $cfg ) ) {
                StageBridge_Progress::fail( $cfg->get_error_message() );
                return $cfg;
            }
            $htaccess = $this->write_staging_htaccess( $staging_dir, $staging_slug, $job['staging_mode'] ?? 'subdirectory' );
            if ( is_wp_error( $htaccess ) ) {
                StageBridge_Progress::fail( $htaccess->get_error_message() );
                return $htaccess;
            }
            $index = $this->write_staging_index( $staging_dir );
            if ( is_wp_error( $index ) ) {
                StageBridge_Progress::fail( $index->get_error_message() );
                return $index;
            }
            $this->neutralize_staging_runtime_files( $staging_dir );
            if ( ! stagebridge_write_local_file( $staging_dir . '/robots.txt', "User-agent: *\nDisallow: /\n" ) ) {
                $error = new WP_Error( 'staging_robots_write_failed', 'Could not write the staging robots.txt file.' );
                StageBridge_Progress::fail( $error->get_error_message() );
                return $error;
            }
            $job['config_done'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            StageBridge_Progress::log( 'wp-config.php, .htaccess, robots.txt written.', 'info', 'cloner' );
            return array(
                'finished'         => false,
                'step'             => 'config',
                'next_step'        => 'final_files',
                'progress_percent' => 94,
                'progress_label'   => 'Configuration files written.',
            );
        }

        if ( empty( $job['final_files_done'] ) ) {
            StageBridge_Progress::phase( 7, $phase_total, 'Checking generated files', $phase_labels );

            if ( empty( $job['final_files_prepared'] ) ) {
                StageBridge_Progress::update( 'Checking generated files...', 95, 100, 0 );
                $warmup_started = time() - 1;
                $this->warm_generated_assets( $prod_url, $staging_url );
                $recent_files = $this->fs->build_recent_file_path_list(
                    $job['source_root'],
                    $job['excludes'],
                    $warmup_started,
                    function( $checked ) {
                        StageBridge_Progress::update( 'Checking generated files: ' . (int) $checked . ' file(s) scanned', 95, 100 );
                    }
                );
                if ( is_wp_error( $recent_files ) ) {
                    StageBridge_Progress::fail( $recent_files->get_error_message() );
                    return $recent_files;
                }

                $job['final_files_total'] = count( $recent_files );
                $job['final_files_done_count'] = 0;
                $job['final_files_list_path'] = '';

                if ( $job['final_files_total'] > 0 ) {
                    $final_path = $this->fs->write_file_list( $recent_files, $job_id . '_final_files' );
                    if ( is_wp_error( $final_path ) ) {
                        StageBridge_Progress::fail( $final_path->get_error_message() );
                        return $final_path;
                    }
                    $job['final_files_list_path'] = $final_path;
                }

                unset( $recent_files );
                $job['final_files_prepared'] = true;
                StageBridge_Progress::log( $job['final_files_total'] . ' generated or late file(s) queued for final copy.', 'info', 'cloner' );

                if ( empty( $job['final_files_total'] ) ) {
                    $job['final_files_done'] = true;
                    set_transient( $job_id, $job, self::JOB_TTL );
                    StageBridge_Progress::log( 'Generated file check complete.', 'info', 'cloner' );
                    return array(
                        'finished'         => false,
                        'step'             => 'final_files',
                        'next_step'        => 'metadata',
                        'progress_percent' => 97,
                        'progress_label'   => 'Generated files checked.',
                    );
                }

                set_transient( $job_id, $job, self::JOB_TTL );
            }

            $batch_size = $this->normalize_file_batch_size( $batch_size );
            $offset     = isset( $job['final_files_done_count'] ) ? (int) $job['final_files_done_count'] : 0;
            $slice      = $this->fs->read_file_list_slice( $job['final_files_list_path'] ?? '', $offset, $batch_size );
            if ( is_wp_error( $slice ) ) {
                StageBridge_Progress::fail( $slice->get_error_message() );
                return $slice;
            }

            $copied_result = $this->fs->copy_planned_files(
                $job['source_root'],
                $staging_dir,
                $slice,
                null,
                new StageBridge_Request_Budget(),
                true
            );
            if ( is_wp_error( $copied_result ) ) {
                return $copied_result;
            }
            $processed_slice = array_slice( $slice, 0, (int) $copied_result['processed'] );
            if ( ! empty( $processed_slice ) ) {
                $captured = $this->append_transfer_baseline_chunk( $job_id, $job, $processed_slice );
                if ( is_wp_error( $captured ) ) {
                    return $captured;
                }
            }
            $job['final_files_done_count'] += (int) $copied_result['processed'];

            $total     = max( 1, (int) ( $job['final_files_total'] ?? 0 ) );
            $done      = min( $total, (int) ( $job['final_files_done_count'] ?? 0 ) );
            $phase_pct = (int) round( ( $done / $total ) * 100 );
            StageBridge_Progress::update( "Copying generated files: {$done} / {$total}", 95 + (int) round( $phase_pct * 0.02 ), 100, $phase_pct );

            if ( $done >= $total ) {
                $job['final_files_done'] = true;
                StageBridge_Progress::log( 'Generated file check complete.', 'info', 'cloner' );
                set_transient( $job_id, $job, self::JOB_TTL );
                return array(
                    'finished'         => false,
                    'step'             => 'final_files',
                    'next_step'        => 'metadata',
                    'progress_percent' => 97,
                    'progress_label'   => 'Generated files checked.',
                );
            }

            set_transient( $job_id, $job, self::JOB_TTL );
            return array(
                'finished'         => false,
                'step'             => 'final_files',
                'next_step'        => 'final_files',
                'progress_percent' => 95 + (int) round( $phase_pct * 0.02 ),
                'progress_label'   => "Copying generated files: {$done} / {$total}",
            );
        }

        StageBridge_Progress::phase( 8, $phase_total, 'Saving metadata', $phase_labels );

        if ( empty( $job['metadata_options_done'] ) ) {
            StageBridge_Progress::update( 'Saving staging details...', 97, 100, 5 );
            $created_at = current_time( 'mysql' );
            update_option( 'stagebridge_staging_exists',    true );
            update_option( 'stagebridge_staging_slug',      $staging_slug );
            update_option( 'stagebridge_staging_url_mode',  $job['staging_mode'] ?? 'subdirectory' );
            update_option( 'stagebridge_staging_subdomain', $job['staging_subdomain'] ?? 'staging' );
            update_option( 'stagebridge_staging_prefix',    $staging_prefix );
            update_option( 'stagebridge_staging_url',       $staging_url );
            update_option( 'stagebridge_staging_created',   $created_at );
            update_option( 'stagebridge_staging_last_sync', $created_at );
            $this->store_staging_environment_options(
                $staging_prefix,
                $staging_slug,
                $staging_url,
                $job['staging_mode'] ?? 'subdirectory',
                $job['staging_subdomain'] ?? 'staging',
                $created_at,
                $created_at
            );
            $job['metadata_options_done'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            StageBridge_Progress::log( 'Staging environment details saved.', 'info', 'cloner' );
            return array(
                'finished'         => false,
                'step'             => 'metadata_options',
                'next_step'        => 'metadata_files',
                'progress_percent' => 97,
                'progress_label'   => 'Staging details saved. Preparing file safety baseline...',
            );
        }

        if ( empty( $job['metadata_file_baseline_done'] ) ) {
            $file_result = $this->build_clone_file_baseline_step(
                $job_id,
                $job,
                $batch_size,
                $staging_prefix,
                $staging_dir
            );
            if ( is_wp_error( $file_result ) ) {
                StageBridge_Progress::fail( $file_result->get_error_message() );
                return $file_result;
            }
            return $file_result;
        }

        if ( empty( $job['metadata_db_baseline_done'] ) ) {
            $db_result = $this->build_clone_db_baseline_step(
                $job_id,
                $job,
                $batch_size,
                $prod_prefix,
                $staging_prefix,
                $staging_dir
            );
            if ( is_wp_error( $db_result ) ) {
                StageBridge_Progress::fail( $db_result->get_error_message() );
                return $db_result;
            }
            return $db_result;
        }

        StageBridge_Progress::update( 'Finalising staging metadata...', 99, 100, 95 );

        $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
        $this->fs->delete_file_list( $job['reconcile_file_list_path'] ?? '' );
        $this->fs->delete_file_list( $job['final_files_list_path'] ?? '' );
        $this->delete_job_chunks( $job['metadata_file_chunks'] ?? array() );
        $this->delete_job_chunks( $job['transfer_baseline_chunks'] ?? array() );
        $this->delete_job_chunks( $job['metadata_db_chunks'] ?? array() );
        $this->fs->delete_file_list( $job['metadata_content_ids_path'] ?? '' );
        $job['completed'] = true;
        set_transient( $job_id, $job, self::JOB_TTL );
        $operation_lock->release( $job_id );

        StageBridge_Progress::complete( 'Clone complete! Staging ready at: ' . $staging_url );
        $this->maybe_notify( 'Clone Complete', "Staging site ready at: {$staging_url}" );

        return array( 'finished' => true, 'step' => 'complete' );
    }

    // ================================================================
    // Private helpers
    // ================================================================

    private function build_clone_file_baseline_step( $job_id, &$job, $batch_size, $staging_prefix, $staging_dir ) {
        if ( ! empty( $job['transfer_baseline_capture'] ) ) {
            $manifest = array();
            foreach ( (array) ( $job['transfer_baseline_chunks'] ?? array() ) as $chunk_path ) {
                $chunk = $this->fs->read_job_data_chunk( $chunk_path );
                if ( is_wp_error( $chunk ) ) {
                    return $chunk;
                }
                $manifest = array_replace( $manifest, $chunk );
            }

            $stored = $this->store_push_file_baseline_manifest( $manifest, $staging_prefix, $staging_dir );
            if ( is_wp_error( $stored ) ) {
                return $stored;
            }
            $job['metadata_file_baseline_done'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            StageBridge_Progress::log(
                'File safety baseline saved from ' . count( $manifest ) . ' transfer records without a second file scan.',
                'info',
                'cloner'
            );
            return array(
                'finished'         => false,
                'step'             => 'metadata_files',
                'next_step'        => 'metadata_database',
                'progress_percent' => 98,
                'progress_label'   => 'File safety baseline saved. Preparing database baseline...',
            );
        }

        if ( ! isset( $job['metadata_file_sources'] ) || ! is_array( $job['metadata_file_sources'] ) ) {
            $sources = array(
                array(
                    'path'  => (string) ( $job['file_list_path'] ?? '' ),
                    'total' => (int) ( $job['total_files'] ?? 0 ),
                ),
                array(
                    'path'  => (string) ( $job['reconcile_file_list_path'] ?? '' ),
                    'total' => (int) ( $job['reconcile_total'] ?? 0 ),
                ),
                array(
                    'path'  => (string) ( $job['final_files_list_path'] ?? '' ),
                    'total' => (int) ( $job['final_files_total'] ?? 0 ),
                ),
            );
            $job['metadata_file_sources'] = array_values( array_filter( $sources, function( $source ) {
                return ! empty( $source['path'] ) && (int) $source['total'] > 0;
            } ) );
            $job['metadata_file_source_index']  = 0;
            $job['metadata_file_source_offset'] = 0;
            $job['metadata_file_processed']     = 0;
            $job['metadata_file_total']         = array_sum( array_map( function( $source ) {
                return (int) $source['total'];
            }, $job['metadata_file_sources'] ) );
            $job['metadata_file_chunks'] = array();
            set_transient( $job_id, $job, self::JOB_TTL );
        }

        $sources      = $job['metadata_file_sources'];
        $source_index = (int) ( $job['metadata_file_source_index'] ?? 0 );
        if ( $source_index < count( $sources ) ) {
            $source = $sources[ $source_index ];
            $offset = (int) ( $job['metadata_file_source_offset'] ?? 0 );
            $limit  = $this->normalize_file_batch_size( $batch_size );
            $slice  = $this->fs->read_file_list_slice( $source['path'], $offset, $limit );
            if ( is_wp_error( $slice ) ) {
                return $slice;
            }

            if ( empty( $slice ) || $offset >= (int) $source['total'] ) {
                $job['metadata_file_source_index']  = $source_index + 1;
                $job['metadata_file_source_offset'] = 0;
                set_transient( $job_id, $job, self::JOB_TTL );
                return array(
                    'finished'         => false,
                    'step'             => 'metadata_files',
                    'next_step'        => 'metadata_files',
                    'progress_percent' => 98,
                    'progress_label'   => 'Continuing file safety baseline...',
                );
            }

            $request_budget = new StageBridge_Request_Budget();
            $processed      = 0;
            $manifest = $this->fs->create_file_manifest_slice(
                $job['source_root'],
                $slice,
                $job['excludes'] ?? array(),
                $request_budget,
                $processed
            );
            if ( is_wp_error( $manifest ) ) {
                return $manifest;
            }
            if ( $processed <= 0 ) {
                return new WP_Error( 'baseline_no_progress', 'The file safety baseline could not make progress. Please retry the operation.' );
            }

            $chunk_index = count( (array) $job['metadata_file_chunks'] );
            $chunk_path  = $this->fs->write_job_data_chunk(
                $job_id,
                'file-baseline-' . $chunk_index,
                $manifest
            );
            if ( is_wp_error( $chunk_path ) ) {
                return $chunk_path;
            }

            $job['metadata_file_chunks'][]       = $chunk_path;
            $job['metadata_file_source_offset']  = $offset + $processed;
            $job['metadata_file_processed']      = (int) ( $job['metadata_file_processed'] ?? 0 ) + $processed;
            if ( $job['metadata_file_source_offset'] >= (int) $source['total'] ) {
                $job['metadata_file_source_index']  = $source_index + 1;
                $job['metadata_file_source_offset'] = 0;
            }
            set_transient( $job_id, $job, self::JOB_TTL );

            $total     = max( 1, (int) ( $job['metadata_file_total'] ?? 0 ) );
            $done      = min( $total, (int) $job['metadata_file_processed'] );
            $phase_pct = min( 45, 5 + (int) round( ( $done / $total ) * 40 ) );
            StageBridge_Progress::update(
                "Building file safety baseline: {$done} / {$total}",
                97 + (int) floor( $phase_pct / 40 ),
                100,
                $phase_pct
            );
            return array(
                'finished'         => false,
                'step'             => 'metadata_files',
                'next_step'        => 'metadata_files',
                'progress_percent' => 97 + (int) floor( $phase_pct / 40 ),
                'progress_label'   => "Building file safety baseline: {$done} / {$total}",
            );
        }

        $manifest = array();
        foreach ( (array) ( $job['metadata_file_chunks'] ?? array() ) as $chunk_path ) {
            $chunk = $this->fs->read_job_data_chunk( $chunk_path );
            if ( is_wp_error( $chunk ) ) {
                return $chunk;
            }
            $manifest = array_replace( $manifest, $chunk );
        }

        $stored = $this->store_push_file_baseline_manifest( $manifest, $staging_prefix, $staging_dir );
        if ( is_wp_error( $stored ) ) {
            return $stored;
        }
        $job['metadata_file_baseline_done'] = true;
        set_transient( $job_id, $job, self::JOB_TTL );
        StageBridge_Progress::log( 'Resumable file safety baseline complete.', 'info', 'cloner' );
        return array(
            'finished'         => false,
            'step'             => 'metadata_files',
            'next_step'        => 'metadata_database',
            'progress_percent' => 98,
            'progress_label'   => 'File safety baseline saved. Preparing database baseline...',
        );
    }

    private function append_transfer_baseline_chunk( $job_id, &$job, $paths ) {
        $processed = 0;
        $manifest  = $this->fs->create_dual_environment_manifest_slice(
            $job['source_root'],
            $job['staging_dir'],
            $paths,
            $job['excludes'] ?? array(),
            null,
            $processed
        );
        if ( is_wp_error( $manifest ) ) {
            return $manifest;
        }
        if ( empty( $manifest ) ) {
            return true;
        }

        $chunk_path = $this->fs->write_job_data_chunk(
            $job_id,
            'transfer-baseline-' . count( (array) ( $job['transfer_baseline_chunks'] ?? array() ) ),
            $manifest
        );
        if ( is_wp_error( $chunk_path ) ) {
            return $chunk_path;
        }
        $job['transfer_baseline_chunks'][] = $chunk_path;
        return true;
    }

    private function build_clone_db_baseline_step( $job_id, &$job, $batch_size, $prod_prefix, $staging_prefix, $staging_dir ) {
        if ( ! isset( $job['metadata_db_suffixes'] ) || ! is_array( $job['metadata_db_suffixes'] ) ) {
            $suffixes = array();
            $baseline_tables = isset( $job['cloned_tables'] ) && is_array( $job['cloned_tables'] )
                ? $job['cloned_tables']
                : (array) ( $job['db_tables'] ?? array() );
            foreach ( $baseline_tables as $table ) {
                $table = (string) $table;
                if ( 0 === strpos( $table, $prod_prefix ) ) {
                    $suffixes[] = substr( $table, strlen( $prod_prefix ) );
                }
            }
            $job['metadata_db_suffixes'] = array_values( array_unique( array_filter( $suffixes ) ) );
            $content_suffixes            = $this->db->smart_push_table_suffixes();
            $job['metadata_content_baseline_enabled'] =
                count( array_intersect( $content_suffixes, $job['metadata_db_suffixes'] ) ) === count( $content_suffixes );
            $job['metadata_db_table_index']    = 0;
            $job['metadata_db_last_key']       = null;
            $job['metadata_db_current_header'] = array();
            $job['metadata_db_chunks']         = array();
            set_transient( $job_id, $job, self::JOB_TTL );
        }

        $suffixes    = $job['metadata_db_suffixes'];
        $table_count = count( $suffixes );
        $table_index = (int) ( $job['metadata_db_table_index'] ?? 0 );
        if ( $table_index < $table_count ) {
            $budget        = new StageBridge_Request_Budget();
            $processed     = 0;
            $request_chunk = array( 'tables' => array() );
            $active_suffix = (string) $suffixes[ $table_index ];

            while ( $table_index < $table_count && $processed < 10000 && ! $budget->should_yield( $processed ) ) {
                $suffix        = (string) $suffixes[ $table_index ];
                $active_suffix = $suffix;
                $header        = isset( $job['metadata_db_current_header'] ) && is_array( $job['metadata_db_current_header'] )
                    ? $job['metadata_db_current_header']
                    : array();

                if ( empty( $header ) ) {
                    $header = $this->db->create_push_table_baseline_header( $prod_prefix, $staging_prefix, $suffix );
                    if ( empty( $header ) ) {
                        $table_index++;
                        $job['metadata_db_table_index']    = $table_index;
                        $job['metadata_db_last_key']       = null;
                        $job['metadata_db_current_header'] = array();
                        $processed++;
                        continue;
                    }
                    $request_chunk['tables'][ $suffix ] = $header;
                    $job['metadata_db_current_header']  = $header;
                    $job['metadata_db_last_key']        = null;
                } elseif ( ! isset( $request_chunk['tables'][ $suffix ] ) ) {
                    $request_chunk['tables'][ $suffix ] = array( 'rows' => array() );
                }

                $primary_key = (string) ( $header['primary_key'] ?? '' );
                $uses_object_baseline =
                    ! empty( $job['metadata_content_baseline_enabled'] ) &&
                    in_array( $suffix, $this->db->smart_push_table_suffixes(), true );
                if ( '' === $primary_key || $uses_object_baseline ) {
                    $table_index++;
                    $job['metadata_db_table_index']    = $table_index;
                    $job['metadata_db_last_key']       = null;
                    $job['metadata_db_current_header'] = array();
                    $processed++;
                    continue;
                }

                $limit = max( 100, min( 1000, $this->normalize_db_batch_size( $batch_size ) * 2 ) );
                $slice = $this->db->create_push_row_baseline_slice_after_key(
                    $prod_prefix . $suffix,
                    $primary_key,
                    $job['metadata_db_last_key'] ?? null,
                    $limit
                );
                $request_chunk['tables'][ $suffix ]['rows'] = array_replace(
                    (array) ( $request_chunk['tables'][ $suffix ]['rows'] ?? array() ),
                    (array) $slice['rows']
                );
                $job['metadata_db_last_key'] = $slice['last_key'];
                $processed += max( 1, (int) $slice['processed'] );

                if ( ! empty( $slice['done'] ) ) {
                    $table_index++;
                    $job['metadata_db_table_index']    = $table_index;
                    $job['metadata_db_last_key']       = null;
                    $job['metadata_db_current_header'] = array();
                }
            }

            if ( ! empty( $request_chunk['tables'] ) ) {
                $chunk_path = $this->fs->write_job_data_chunk(
                    $job_id,
                    'db-baseline-' . count( (array) $job['metadata_db_chunks'] ),
                    $request_chunk
                );
                if ( is_wp_error( $chunk_path ) ) {
                    return $chunk_path;
                }
                $job['metadata_db_chunks'][] = $chunk_path;
            }
            set_transient( $job_id, $job, self::JOB_TTL );

            $completed_tables = min( $table_count, $table_index );
            $phase_pct        = 45 + (int) round( ( $completed_tables / max( 1, $table_count ) ) * 35 );
            StageBridge_Progress::update(
                'Building database safety baseline: ' . $active_suffix . ' (' . min( $table_count, $table_index + 1 ) . ' / ' . $table_count . ')',
                98,
                100,
                $phase_pct
            );
            if ( $table_index >= $table_count ) {
                StageBridge_Progress::log(
                    'Database baseline rows captured in ' . count( (array) $job['metadata_db_chunks'] ) . ' time-budgeted checkpoint(s).',
                    'info',
                    'cloner'
                );
            } else {
                return array(
                    'finished'         => false,
                    'step'             => 'metadata_database',
                    'next_step'        => 'metadata_database',
                    'progress_percent' => 98,
                    'progress_label'   => 'Building database safety baseline: ' . $active_suffix . ' (' . min( $table_count, $table_index + 1 ) . ' / ' . $table_count . ')',
                );
            }
        }

        if ( empty( $job['metadata_content_ids_prepared'] ) ) {
            $content_ids = ! empty( $job['metadata_content_baseline_enabled'] )
                ? $this->db->get_push_content_object_ids( $prod_prefix )
                : array();
            $content_path = '';
            if ( ! empty( $content_ids ) ) {
                $content_path = $this->fs->write_file_list( $content_ids, $job_id . '_content_baseline' );
                if ( is_wp_error( $content_path ) ) {
                    return $content_path;
                }
            }
            $job['metadata_content_ids_path']     = $content_path;
            $job['metadata_content_total']        = count( $content_ids );
            $job['metadata_content_offset']       = 0;
            $job['metadata_content_ids_prepared'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            return array(
                'finished'         => false,
                'step'             => 'metadata_database',
                'next_step'        => 'metadata_content',
                'progress_percent' => 99,
                'progress_label'   => 'Database tables checkpointed. Preparing content safety baseline...',
            );
        }

        $content_total  = (int) ( $job['metadata_content_total'] ?? 0 );
        $content_offset = (int) ( $job['metadata_content_offset'] ?? 0 );
        if ( $content_offset < $content_total ) {
            $budget        = new StageBridge_Request_Budget();
            $processed     = 0;
            $content_map   = array();
            $content_limit = max( 10, min( 50, (int) floor( $this->normalize_db_batch_size( $batch_size ) / 20 ) ) );
            while ( $content_offset < $content_total && $processed < 500 && ! $budget->should_yield( $processed ) ) {
                $content_ids = $this->fs->read_file_list_slice(
                    $job['metadata_content_ids_path'] ?? '',
                    $content_offset,
                    $content_limit
                );
                if ( is_wp_error( $content_ids ) ) {
                    return $content_ids;
                }
                if ( empty( $content_ids ) ) {
                    $content_offset = $content_total;
                    break;
                }

                $content_map = array_replace(
                    $content_map,
                    $this->db->create_push_content_object_baseline_slice( $prod_prefix, $content_ids )
                );
                $content_offset += count( $content_ids );
                $processed      += count( $content_ids );
            }

            if ( ! empty( $content_map ) ) {
                $chunk_path = $this->fs->write_job_data_chunk(
                    $job_id,
                    'db-baseline-' . count( (array) $job['metadata_db_chunks'] ),
                    array( 'content_objects' => $content_map )
                );
                if ( is_wp_error( $chunk_path ) ) {
                    return $chunk_path;
                }
                $job['metadata_db_chunks'][] = $chunk_path;
            }

            $job['metadata_content_offset'] = $content_offset;
            set_transient( $job_id, $job, self::JOB_TTL );
            $done      = min( $content_total, $content_offset );
            $phase_pct = 80 + (int) round( ( $done / max( 1, $content_total ) ) * 15 );
            StageBridge_Progress::update(
                "Building content safety baseline: {$done} / {$content_total}",
                99,
                100,
                $phase_pct
            );
            return array(
                'finished'         => false,
                'step'             => 'metadata_content',
                'next_step'        => 'metadata_content',
                'progress_percent' => 99,
                'progress_label'   => "Building content safety baseline: {$done} / {$content_total}",
            );
        }

        $baseline = array(
            'created_at'      => current_time( 'mysql' ),
            'tables'          => array(),
            'content_objects' => array(),
        );
        foreach ( (array) ( $job['metadata_db_chunks'] ?? array() ) as $chunk_path ) {
            $chunk = $this->fs->read_job_data_chunk( $chunk_path );
            if ( is_wp_error( $chunk ) ) {
                return $chunk;
            }
            foreach ( (array) ( $chunk['tables'] ?? array() ) as $suffix => $entry ) {
                if ( ! isset( $baseline['tables'][ $suffix ] ) ) {
                    $baseline['tables'][ $suffix ] = array(
                        'primary_key'      => '',
                        'signature'        => '',
                        'source_signature' => '',
                        'dest_signature'   => '',
                        'rows'             => array(),
                    );
                }
                foreach ( array( 'primary_key', 'signature', 'source_signature', 'dest_signature' ) as $key ) {
                    if ( isset( $entry[ $key ] ) && '' !== (string) $entry[ $key ] ) {
                        $baseline['tables'][ $suffix ][ $key ] = $entry[ $key ];
                    }
                }
                if ( ! empty( $entry['rows'] ) && is_array( $entry['rows'] ) ) {
                    $baseline['tables'][ $suffix ]['rows'] = array_replace(
                        $baseline['tables'][ $suffix ]['rows'],
                        $entry['rows']
                    );
                }
            }
            if ( ! empty( $chunk['content_objects'] ) && is_array( $chunk['content_objects'] ) ) {
                $baseline['content_objects'] = array_replace( $baseline['content_objects'], $chunk['content_objects'] );
            }
        }

        $stored = $this->store_push_db_baseline_data( $baseline, $staging_prefix, $staging_dir );
        if ( is_wp_error( $stored ) ) {
            return $stored;
        }
        $job['metadata_db_baseline_done'] = true;
        set_transient( $job_id, $job, self::JOB_TTL );
        StageBridge_Progress::log( 'Resumable database safety baseline complete.', 'info', 'cloner' );
        return array(
            'finished'         => false,
            'step'             => 'metadata_database',
            'next_step'        => 'metadata_complete',
            'progress_percent' => 99,
            'progress_label'   => 'Database safety baseline saved.',
        );
    }

    private function delete_job_chunks( $paths ) {
        foreach ( array_unique( array_filter( (array) $paths ) ) as $path ) {
            $this->fs->delete_file_list( $path );
        }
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
                StageBridge_Progress::log( 'Generated file warmup skipped: ' . $response->get_error_message(), 'warning', 'cloner' );
            }
        }
    }

    private function write_staging_config( $staging_dir, $staging_prefix, $staging_url, $prod_url, $prod_prefix ) {
        $prod_root   = stagebridge_site_root_path();
        $prod_config = $prod_root . 'wp-config.php';
        if ( ! file_exists( $prod_config ) ) {
            $prod_config = trailingslashit( dirname( untrailingslashit( $prod_root ) ) ) . 'wp-config.php';
        }
        if ( ! file_exists( $prod_config ) ) {
            return new WP_Error( 'config_missing', 'Production wp-config.php not found.' );
        }

        $config = stagebridge_read_local_file( $prod_config );
        if ( '' === $config ) {
            return new WP_Error( 'config_read_failed', 'Production wp-config.php could not be read.' );
        }

        // Update table prefix.
        $config = preg_replace(
            "/(\\\$table_prefix\s*=\s*['\"])[^'\"]*(['\"])/",
            '${1}' . $staging_prefix . '${2}',
            $config
        );

        // Strip hardcoded WP_SITEURL / WP_HOME — these override DB values
        // and would point staging assets at the production URL.
        $config = preg_replace( "/define\s*\(\s*['\"]WP_SITEURL['\"]\s*,\s*[^)]+\)\s*;[^\n]*/", '', $config );
        $config = preg_replace( "/define\s*\(\s*['\"]WP_HOME['\"]\s*,\s*[^)]+\)\s*;[^\n]*/",    '', $config );
        $config = preg_replace( "/define\s*\(\s*['\"]WP_CACHE['\"]\s*,\s*[^)]+\)\s*;[^\n]*/",   '', $config );
        $config = preg_replace( "/define\s*\(\s*['\"]WP_ENVIRONMENT_TYPE['\"]\s*,\s*[^)]+\)\s*;[^\n]*/", '', $config );

        // Inject correct staging constants.
        $defs  = "/** StageBridge: staging environment settings */\n";
        $defs .= "define( 'STAGEBRIDGE_IS_STAGING', true );\n";
        $defs .= "define( 'STAGEBRIDGE_PRODUCTION_PATH', '" . addslashes( untrailingslashit( $prod_root ) ) . "' );\n";
        $defs .= "define( 'STAGEBRIDGE_PRODUCTION_UPLOADS_PATH', '" . addslashes( untrailingslashit( stagebridge_uploads_base_dir() ) ) . "' );\n";
        $defs .= "define( 'STAGEBRIDGE_PRODUCTION_URL', '" . addslashes( untrailingslashit( $prod_url ) ) . "' );\n";
        $defs .= "define( 'STAGEBRIDGE_PRODUCTION_PREFIX', '" . addslashes( $prod_prefix ) . "' );\n";
        $escaped_staging_url = addslashes( $staging_url );
        $defs .= "define( 'WP_SITEURL', '{$escaped_staging_url}' );\n";
        $defs .= "define( 'WP_HOME',    '{$escaped_staging_url}' );\n";
        $defs .= "define( 'WP_CACHE', false );\n";
        $defs .= "define( 'WP_ENVIRONMENT_TYPE', 'staging' );\n";

        if ( strpos( $config, "/* That's all" ) !== false ) {
            $config = str_replace( "/* That's all", $defs . "\n/* That's all", $config );
        } else {
            $config = preg_replace( '/^<\?php\s*/i', "<?php\n" . $defs . "\n", $config, 1 );
        }

        return $this->fs->write_file( $staging_dir . '/wp-config.php', $config );
    }

    private function store_push_file_baseline( $prod_dir, $excludes, $staging_prefix = '', $staging_dir = '' ) {
        $manifest = $this->fs->create_file_manifest( $prod_dir, $excludes );
        if ( is_wp_error( $manifest ) ) {
            StageBridge_Progress::log( 'Could not store push conflict baseline: ' . $manifest->get_error_message(), 'warning', 'cloner' );
            return;
        }

        return $this->store_push_file_baseline_manifest( $manifest, $staging_prefix, $staging_dir );
    }

    private function store_push_file_baseline_manifest( $manifest, $staging_prefix = '', $staging_dir = '' ) {
        $manifest = is_array( $manifest ) ? $manifest : array();
        $baseline = $this->fs->write_file_baseline( $manifest );
        if ( is_wp_error( $baseline ) ) {
            StageBridge_Progress::log( $baseline->get_error_message(), 'warning', 'cloner' );
            return $baseline;
        }

        update_option( 'stagebridge_push_file_baseline', $baseline, false );
        $prod_inventory = $this->fs->write_file_inventory( $this->fs->manifest_to_file_inventory( $manifest, 'production' ), '', 'production-file-inventory' );
        if ( ! is_wp_error( $prod_inventory ) ) {
            update_option( 'stagebridge_production_file_inventory', $prod_inventory, false );
        }
        if ( $staging_dir ) {
            $staging_baseline = $this->fs->write_file_baseline( $manifest, $staging_dir );
            if ( ! is_wp_error( $staging_baseline ) ) {
                $this->store_staging_option( $staging_prefix, 'stagebridge_push_file_baseline', $staging_baseline );
            }
            $staging_inventory = $this->fs->write_file_inventory( $this->fs->manifest_to_file_inventory( $manifest, 'staging' ), $staging_dir, 'staging-file-inventory' );
            if ( ! is_wp_error( $staging_inventory ) ) {
                update_option( 'stagebridge_staging_file_inventory', $staging_inventory, false );
                $this->store_staging_option( $staging_prefix, 'stagebridge_staging_file_inventory', $staging_inventory );
            }
        }
        StageBridge_Progress::log( 'Push conflict baseline stored for ' . count( $manifest ) . ' files.', 'info', 'cloner' );
        return true;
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
        return $this->store_push_db_baseline_data( $baseline, $staging_prefix, $staging_dir );
    }

    private function store_push_db_baseline_data( $baseline, $staging_prefix = '', $staging_dir = '' ) {
        $baseline = is_array( $baseline ) ? $baseline : array();
        $stored = $this->db->write_push_baseline( $baseline );
        if ( is_wp_error( $stored ) ) {
            return $stored;
        }
        update_option( 'stagebridge_push_db_baseline', $stored, false );
        if ( $staging_dir ) {
            $staging_stored = $this->db->write_push_baseline( $baseline, $staging_dir );
            if ( is_wp_error( $staging_stored ) ) {
                return $staging_stored;
            }
            $this->store_staging_option( $staging_prefix, 'stagebridge_push_db_baseline', $staging_stored );
        }
        update_option( 'stagebridge_content_change_journal', array(), false );
        $this->store_staging_option( $staging_prefix, 'stagebridge_content_change_journal', array() );
        $count = 0;
        foreach ( $baseline['tables'] as $table ) {
            $count += isset( $table['rows'] ) ? count( $table['rows'] ) : 0;
        }
        StageBridge_Progress::log( 'Push database row baseline stored for ' . $count . ' content rows.', 'info', 'cloner' );
        return true;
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

    private function write_staging_htaccess( $staging_dir, $staging_slug, $staging_mode = 'subdirectory' ) {
        $base = 'subdomain' === $staging_mode ? '/' : '/' . trim( $staging_slug, '/' ) . '/';
        $htaccess  = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n";
        $htaccess .= "RewriteBase {$base}\n";
        $htaccess .= "RewriteRule ^index\\.php\$ - [L]\n";
        $htaccess .= "RewriteCond %{REQUEST_FILENAME} !-f\n";
        $htaccess .= "RewriteCond %{REQUEST_FILENAME} !-d\n";
        $htaccess .= "RewriteRule . {$base}index.php [L]\n";
        $htaccess .= "</IfModule>\n# END WordPress\n";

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

        return stagebridge_write_local_file( $staging_dir . '/.htaccess', $htaccess )
            ? true
            : new WP_Error( 'staging_htaccess_write_failed', 'Could not write the staging .htaccess file.' );
    }

    private function neutralize_staging_runtime_files( $staging_dir ) {
        $content = trailingslashit( stagebridge_content_relative_path() );
        foreach ( array(
            '.user.ini',
            'wordfence-waf.php',
            $content . 'advanced-cache.php',
            $content . 'object-cache.php',
            $content . 'db.php',
        ) as $relative ) {
            $path = trailingslashit( $staging_dir ) . $relative;
            if ( file_exists( $path ) ) {
                wp_delete_file( $path );
                StageBridge_Progress::log( 'Removed production-only runtime file from staging: ' . $relative, 'info', 'cloner' );
            }
        }
    }

    private function normalize_file_batch_size( $batch_size = 0 ) {
        $default    = (int) get_option( 'stagebridge_file_batch_size', 150 );
        $batch_size = $batch_size > 0 ? (int) $batch_size : $default;
        return max( 25, min( 5000, $batch_size ) );
    }

    private function normalize_db_batch_size( $batch_size = 0 ) {
        $default    = (int) get_option( 'stagebridge_db_batch_size', 200 );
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

    private function filter_url_replace_tables( $tables, $prefix ) {
        $filtered = array();
        $skipped  = array();

        foreach ( (array) $tables as $table ) {
            if ( $this->should_skip_url_replace_table( $table, $prefix ) ) {
                $skipped[] = $this->table_label( $table, $prefix );
                continue;
            }
            $filtered[] = $table;
        }

        if ( ! empty( $skipped ) ) {
            StageBridge_Progress::log( 'Skipped URL replacement for operational tables: ' . implode( ', ', $skipped ), 'info', 'cloner' );
        }

        return $filtered;
    }

    /**
     * Map only successfully cloned production tables to their staging names.
     *
     * @param array  $tables         Production table names.
     * @param string $prod_prefix    Production table prefix.
     * @param string $staging_prefix Staging table prefix.
     * @return array
     */
    private function map_cloned_tables_to_staging( $tables, $prod_prefix, $staging_prefix ) {
        $mapped = array();
        foreach ( (array) $tables as $table ) {
            $table = (string) $table;
            if ( '' === $table || 0 !== strpos( $table, $prod_prefix ) ) {
                continue;
            }
            $mapped[] = $staging_prefix . substr( $table, strlen( $prod_prefix ) );
        }
        return array_values( array_unique( $mapped ) );
    }

    private function remap_filtered_table_index( $raw_tables, $filtered_tables, $old_index ) {
        $old_index = max( 0, (int) $old_index );
        $current   = isset( $raw_tables[ $old_index ] ) ? $raw_tables[ $old_index ] : '';

        if ( $current ) {
            $mapped = array_search( $current, $filtered_tables, true );
            if ( false !== $mapped ) {
                return (int) $mapped;
            }
        }

        for ( $i = $old_index + 1, $max = count( $raw_tables ); $i < $max; $i++ ) {
            $mapped = array_search( $raw_tables[ $i ], $filtered_tables, true );
            if ( false !== $mapped ) {
                return (int) $mapped;
            }
        }

        return count( $filtered_tables );
    }

    private function should_skip_url_replace_table( $table, $prefix ) {
        $suffix = $this->table_label( $table, $prefix );

        $exact = array(
            'actionscheduler_logs',
            'wfhits',
            'wflogins',
            'wfblockediplog',
            'wfblocks7',
            'wfcrawlers',
            'wffilechanges',
            'wffilemods',
            'wfknownfilelist',
            'wflivetraffichuman',
            'wfnotifications',
            'wfstatus',
            'wflocs',
            'wfhoover',
            'wfpendingissues',
            'wfreversecache',
            'wfsecurityevents',
            'wfsnipcache',
            'wftrafficrates',
        );

        if ( in_array( $suffix, $exact, true ) ) {
            return true;
        }

        return (bool) preg_match( '/^(?:redirection_404|rank_math_404_logs|rank_math_redirections_cache)$/', $suffix );
    }

    private function table_label( $table, $prefix ) {
        $table = (string) $table;
        return 0 === strpos( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : $table;
    }

    private function write_staging_index( $staging_dir ) {
        return stagebridge_write_local_file( $staging_dir . '/index.php', "<?php\ndefine( 'WP_USE_THEMES', true );\nrequire __DIR__ . '/wp-blog-header.php';\n" )
            ? true
            : new WP_Error( 'staging_index_write_failed', 'Could not write the staging index.php file.' );
    }

    private function build_staging_url( $prod_url, $staging_slug, $mode = null, $subdomain = null ) {
        $prod_url     = untrailingslashit( (string) $prod_url );
        $staging_slug = trim( (string) $staging_slug, '/' );
        $mode         = $mode ?: get_option( 'stagebridge_staging_url_mode', 'subdirectory' );

        if ( 'subdomain' === $mode ) {
            $subdomain = sanitize_title( null === $subdomain ? get_option( 'stagebridge_staging_subdomain', 'staging' ) : $subdomain );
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

    private function maybe_notify( $subject, $body ) {
        if ( ! get_option( 'stagebridge_notify_email_enabled', false ) ) return;
        wp_mail( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ), '[StageBridge] ' . $subject, $body );
    }
}
