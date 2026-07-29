<?php
/**
 * StageBridge_Sync — Overwrites staging with production. All steps report via StageBridge_Progress.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Sync {

    const JOB_TTL = 7200;

    private $db;
    private $fs;

    public function __construct() {
        $this->db     = new StageBridge_Database();
        $this->fs     = new StageBridge_Filesystem();
    }

    /**
     * Prepare a persistent file plan so sync copying can run in short requests.
     */
    public function prepare_file_job( $excluded_paths = array(), $include_large_files = false ) {
        global $wpdb;

        $include_large_files = (bool) $include_large_files;
        $this->fs->configure_large_file_policy( $include_large_files );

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
        if (
            (string) $prod_prefix === (string) $staging_prefix ||
            untrailingslashit( wp_normalize_path( $prod_dir ) ) === untrailingslashit( wp_normalize_path( $staging_dir ) )
        ) {
            return new WP_Error( 'unsafe_sync_target', 'StageBridge refused to sync because production and staging resolve to the same database or folder.' );
        }

        $job_id         = 'stagebridge_sync_' . wp_generate_password( 12, false );
        $operation_lock = new StageBridge_Operation_Lock( $prod_dir );
        $locked         = $operation_lock->acquire( 'sync', $job_id );
        if ( is_wp_error( $locked ) ) {
            return $locked;
        }

        $prepared = false;
        register_shutdown_function( function() use ( &$prepared, $operation_lock, $job_id ) {
            if ( ! $prepared ) {
                $operation_lock->release( $job_id );
            }
        } );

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

        $heartbeat = function() use ( $operation_lock, $job_id ) {
            return $operation_lock->heartbeat( $job_id );
        };
        $baseline_files          = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
        $prod_inventory_root     = $is_staging ? $prod_dir : '';
        $staging_inventory_root  = $is_staging ? '' : $staging_dir;
        $prod_delta              = null;
        $staging_delta           = null;
        $relative_roots          = array();
        $using_inventory         = false;
        $previous_prod_inventory = $this->fs->read_file_inventory( get_option( 'stagebridge_production_file_inventory', array() ), $prod_inventory_root );
        $previous_staging_inventory = $this->fs->read_file_inventory( get_option( 'stagebridge_staging_file_inventory', array() ), $staging_inventory_root );

        if ( ! empty( $baseline_files ) && ! empty( $previous_prod_inventory ) && ! empty( $previous_staging_inventory ) ) {
            $prod_delta = $this->fs->build_file_inventory_delta(
                $prod_dir,
                $previous_prod_inventory,
                $excludes,
                function( $checked ) use ( $heartbeat ) {
                    $result = $heartbeat();
                    if ( is_wp_error( $result ) ) {
                        throw new RuntimeException( $result->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking production file inventory: ' . (int) $checked . ' file(s) checked', 5, 100 );
                }
            );
            $staging_delta = $this->fs->build_file_inventory_delta(
                $staging_dir,
                $previous_staging_inventory,
                $excludes,
                function( $checked ) use ( $heartbeat ) {
                    $result = $heartbeat();
                    if ( is_wp_error( $result ) ) {
                        throw new RuntimeException( $result->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking staging file inventory: ' . (int) $checked . ' file(s) checked', 5, 100 );
                }
            );
            if ( ! is_wp_error( $prod_delta ) && ! is_wp_error( $staging_delta ) ) {
                $using_inventory = true;
                $relative_roots  = array_values( array_unique( array_merge(
                    (array) $prod_delta['changed_paths'],
                    (array) $staging_delta['changed_paths'],
                    (array) $staging_delta['deleted_paths']
                ) ) );
                StageBridge_Progress::log( 'File inventory narrowed sync to ' . count( $relative_roots ) . ' changed path(s).', 'info', 'sync' );
            } else {
                StageBridge_Progress::log( 'File inventory cache unavailable. Continuing with a full safe file check.', 'warning', 'sync' );
            }
        }

        if ( $using_inventory && empty( $relative_roots ) ) {
            $smart_plan = array(
                'checked'       => (int) $prod_delta['checked'],
                'copy_paths'    => array(),
                'equal_paths'   => array(),
                'conflict_paths'=> array(),
            );
        } else {
            $smart_plan = $this->fs->build_changed_file_plan(
                $prod_dir,
                $staging_dir,
                $baseline_files,
                $excludes,
                'sync',
                false,
                function( $checked ) use ( $heartbeat ) {
                    $result = $heartbeat();
                    if ( is_wp_error( $result ) ) {
                        throw new RuntimeException( $result->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking file changes: ' . (int) $checked . ' file(s) checked', 5, 100 );
                },
                $relative_roots
            );
        }
        if ( is_wp_error( $smart_plan ) ) {
            $operation_lock->release( $job_id );
            return $smart_plan;
        }

        if ( $using_inventory && is_array( $prod_delta['current'] ) && is_array( $staging_delta['current'] ) ) {
            $prod_inventory = $this->fs->write_file_inventory( $prod_delta['current'], $prod_inventory_root, 'production-file-inventory' );
            if ( ! is_wp_error( $prod_inventory ) ) {
                update_option( 'stagebridge_production_file_inventory', $prod_inventory, false );
            }
            $staging_inventory = $this->fs->write_file_inventory( $staging_delta['current'], $staging_inventory_root, 'staging-file-inventory' );
            if ( ! is_wp_error( $staging_inventory ) ) {
                update_option( 'stagebridge_staging_file_inventory', $staging_inventory, false );
                $this->store_staging_option( $staging_prefix, 'stagebridge_staging_file_inventory', $staging_inventory );
            }
        }

        $records = $this->fs->create_planned_file_records( $prod_dir, (array) $smart_plan['copy_paths'], $staging_dir, false );
        if ( is_wp_error( $records ) ) {
            $operation_lock->release( $job_id );
            return $records;
        }
        $list_path = '';
        if ( ! empty( $records ) ) {
            $list_path = $this->fs->write_file_list( $records, $job_id . '_files' );
            if ( is_wp_error( $list_path ) ) {
                $operation_lock->release( $job_id );
                return $list_path;
            }
        }

        // Copied paths are captured during transfer. Only already-equal paths
        // need this small follow-up metadata list.
        $baseline_paths = array_values( array_unique( (array) $smart_plan['equal_paths'] ) );
        $baseline_list_path = '';
        if ( ! empty( $baseline_paths ) ) {
            $baseline_list_path = $this->fs->write_file_list( $baseline_paths, $job_id . '_baseline' );
            if ( is_wp_error( $baseline_list_path ) ) {
                $this->fs->delete_file_list( $list_path );
                $operation_lock->release( $job_id );
                return $baseline_list_path;
            }
        }

        $large_files = $this->fs->get_skipped_large_files();
        $job = array(
            'job_id'          => $job_id,
            'prod_dir'        => $prod_dir,
            'staging_dir'     => $staging_dir,
            'staging_prefix'  => $staging_prefix,
            'excludes'        => $excludes,
            'list_path'       => $list_path,
            'copy_total'      => count( $records ),
            'copy_offset'     => 0,
            'files_compared'  => (int) $smart_plan['checked'],
            'files_copied'    => 0,
            'using_inventory' => $using_inventory,
            'stale_paths'     => $using_inventory ? (array) $prod_delta['deleted_paths'] : array(),
            'include_large_files' => $include_large_files,
            'large_files_skipped' => $large_files,
            'baseline_list_path' => $baseline_list_path,
            'baseline_total'     => count( $baseline_paths ),
            'baseline_offset'    => 0,
            'baseline_chunks'    => array(),
            'baseline_seed_empty'=> empty( $baseline_files ),
            'baseline_done'      => false,
            'cleanup_done'       => false,
            'baseline_delete_paths' => array(),
            'done'            => false,
            'created_at'      => time(),
        );
        if ( ! set_transient( $job_id, $job, self::JOB_TTL ) ) {
            $this->fs->delete_file_list( $list_path );
            $this->fs->delete_file_list( $baseline_list_path );
            $operation_lock->release( $job_id );
            return new WP_Error( 'sync_job_store_failed', 'StageBridge could not save the resumable sync job. Please try again.' );
        }
        $prepared = true;
        StageBridge_Progress::log( count( $records ) . ' changed file(s) queued for time-limited sync batches.', 'info', 'sync' );
        if ( ! empty( $large_files['count'] ) ) {
            StageBridge_Progress::log(
                (int) $large_files['count'] . ' large file(s) omitted from sync by default (' . $this->fs->format_size( (int) $large_files['size'] ) . ').',
                'warning',
                'sync'
            );
        }

        return array(
            'job_id'         => $job_id,
            'files_compared' => $job['files_compared'],
            'files_total'    => $job['copy_total'],
            'files_done'     => false,
            'large_files_skipped' => $large_files,
        );
    }

    public function step_file_job( $job_id, $batch_size = 0 ) {
        $job = get_transient( $job_id );
        if ( ! is_array( $job ) || empty( $job['job_id'] ) ) {
            return new WP_Error( 'sync_job_missing', 'Sync file job not found or expired.' );
        }
        $operation_lock = new StageBridge_Operation_Lock( $job['prod_dir'] );
        $heartbeat      = $operation_lock->heartbeat( $job['job_id'] );
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }
        if ( ! empty( $job['done'] ) ) {
            return $this->sync_file_job_response( $job );
        }

        $batch_size = max( 25, min( 5000, (int) $batch_size ?: (int) get_option( 'stagebridge_file_batch_size', 150 ) ) );
        $offset     = (int) $job['copy_offset'];
        $slice      = array();
        if ( (int) $job['copy_total'] > 0 ) {
            $slice = $this->fs->read_file_list_slice( $job['list_path'], $offset, $batch_size );
            if ( is_wp_error( $slice ) ) {
                return $slice;
            }
            if ( empty( $slice ) && $offset < (int) $job['copy_total'] ) {
                return new WP_Error( 'sync_file_list_incomplete', 'The resumable sync file list ended unexpectedly. Start a fresh sync.' );
            }
        }

        if ( ! empty( $slice ) ) {
            $result = $this->fs->copy_planned_files(
                $job['prod_dir'],
                $job['staging_dir'],
                $slice,
                function() use ( $operation_lock, $job ) {
                    $heartbeat = $operation_lock->heartbeat( $job['job_id'] );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                },
                new StageBridge_Request_Budget(),
                true
            );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $job['copy_offset'] += (int) $result['processed'];
            $job['files_copied'] += (int) $result['copied'];

            $processed_slice = array_slice( $slice, 0, (int) $result['processed'] );
            $processed_paths = array_map( static function( $record ) {
                return is_array( $record ) ? (string) ( $record['path'] ?? '' ) : (string) $record;
            }, $processed_slice );
            $captured = $this->fs->create_dual_environment_manifest_slice(
                $job['prod_dir'],
                $job['staging_dir'],
                $processed_paths,
                $job['excludes']
            );
            if ( is_wp_error( $captured ) ) {
                return $captured;
            }
            if ( ! empty( $captured ) ) {
                $chunk_path = $this->fs->write_job_data_chunk(
                    $job['job_id'],
                    'baseline-copy-' . count( $job['baseline_chunks'] ),
                    $captured
                );
                if ( is_wp_error( $chunk_path ) ) {
                    return $chunk_path;
                }
                $job['baseline_chunks'][] = $chunk_path;
            }
        }

        $total     = max( 1, (int) $job['copy_total'] );
        $done      = min( $total, (int) $job['copy_offset'] );
        $phase_pct = (int) round( ( $done / $total ) * 100 );
        StageBridge_Progress::update( "Copying changed files: {$done} / {$job['copy_total']}", 5 + (int) round( $phase_pct * 0.45 ), 100, $phase_pct );

        if ( $job['copy_offset'] >= $job['copy_total'] && empty( $job['cleanup_done'] ) ) {
            $baseline = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
            $cleanup  = ( ! empty( $job['using_inventory'] ) && empty( $job['stale_paths'] ) )
                ? array( 'deleted' => 0, 'deleted_paths' => array() )
                : $this->fs->delete_stale_files_from_baseline(
                    $job['prod_dir'],
                    $job['staging_dir'],
                    $baseline,
                    $job['excludes'],
                    true,
                    (array) $job['stale_paths'],
                    'sync'
                );
            if ( is_wp_error( $cleanup ) ) {
                StageBridge_Progress::log( 'Could not remove stale staging files: ' . $cleanup->get_error_message(), 'warning', 'sync' );
                $cleanup = array( 'deleted' => 0, 'deleted_paths' => array() );
            }
            $job['baseline_delete_paths'] = (array) ( $cleanup['deleted_paths'] ?? array() );
            $job['cleanup_done'] = true;
            $this->fs->delete_file_list( $job['list_path'] );
            StageBridge_Progress::log( 'Time-limited sync file batches complete.', 'info', 'sync' );
        }

        if ( ! empty( $job['cleanup_done'] ) && empty( $job['baseline_done'] ) ) {
            $baseline_total  = (int) $job['baseline_total'];
            $baseline_offset = (int) $job['baseline_offset'];

            if ( $baseline_offset < $baseline_total ) {
                $baseline_slice = $this->fs->read_file_list_slice(
                    $job['baseline_list_path'],
                    $baseline_offset,
                    $batch_size
                );
                if ( is_wp_error( $baseline_slice ) ) {
                    return $baseline_slice;
                }

                $processed = 0;
                $manifest  = $this->fs->create_dual_environment_manifest_slice(
                    $job['prod_dir'],
                    $job['staging_dir'],
                    $baseline_slice,
                    $job['excludes'],
                    new StageBridge_Request_Budget(),
                    $processed
                );
                if ( is_wp_error( $manifest ) ) {
                    return $manifest;
                }
                if ( 0 === $processed && $baseline_offset < $baseline_total ) {
                    return new WP_Error( 'sync_baseline_stalled', 'The resumable sync safety baseline could not make progress.' );
                }

                $chunk_path = $this->fs->write_job_data_chunk(
                    $job['job_id'],
                    'baseline-' . count( $job['baseline_chunks'] ),
                    $manifest
                );
                if ( is_wp_error( $chunk_path ) ) {
                    return $chunk_path;
                }
                $job['baseline_chunks'][] = $chunk_path;
                $job['baseline_offset']  += $processed;
            }

            if ( (int) $job['baseline_offset'] >= $baseline_total ) {
                $stored = $this->finish_file_job_baseline( $job );
                if ( is_wp_error( $stored ) ) {
                    return $stored;
                }
                $job['baseline_done'] = true;
                $job['done']          = true;
                $this->fs->delete_file_list( $job['baseline_list_path'] );
                StageBridge_Progress::log( 'Resumable file safety baseline stored.', 'info', 'sync' );
            } else {
                $baseline_pct = $baseline_total > 0
                    ? (int) round( ( (int) $job['baseline_offset'] / $baseline_total ) * 100 )
                    : 100;
                StageBridge_Progress::update(
                    'Building file safety baseline: ' . (int) $job['baseline_offset'] . ' / ' . $baseline_total,
                    47 + (int) round( $baseline_pct * 0.03 ),
                    100,
                    $baseline_pct
                );
            }
        }

        set_transient( $job_id, $job, self::JOB_TTL );
        return $this->sync_file_job_response( $job );
    }

    public function abort_file_job( $job_id ) {
        $job = get_transient( $job_id );
        if ( is_array( $job ) ) {
            $this->fs->delete_file_list( $job['list_path'] ?? '' );
            $this->fs->delete_file_list( $job['baseline_list_path'] ?? '' );
            foreach ( (array) ( $job['baseline_chunks'] ?? array() ) as $chunk_path ) {
                $this->fs->delete_file_list( $chunk_path );
            }
            ( new StageBridge_Operation_Lock( $job['prod_dir'] ?? '' ) )->release( $job_id );
        }
        delete_transient( $job_id );
        return true;
    }

    private function sync_file_job_response( $job ) {
        return array(
            'job_id'         => $job['job_id'],
            'files_done'     => ! empty( $job['done'] ),
            'done_files'     => (int) $job['copy_offset'],
            'total_files'    => (int) $job['copy_total'],
            'files_compared' => (int) $job['files_compared'],
            'files_copied'   => (int) $job['files_copied'],
            'stage'          => ! empty( $job['baseline_done'] ) ? 'done' : ( ! empty( $job['cleanup_done'] ) ? 'baseline' : 'copy' ),
            'baseline_done'  => (int) ( $job['baseline_offset'] ?? 0 ),
            'baseline_total' => (int) ( $job['baseline_total'] ?? 0 ),
        );
    }

    private function finish_file_job_baseline( $job ) {
        $manifest = ! empty( $job['baseline_seed_empty'] )
            ? array()
            : $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
        $affected_paths = array();

        foreach ( (array) $job['baseline_chunks'] as $chunk_path ) {
            $chunk = $this->fs->read_job_data_chunk( $chunk_path );
            if ( is_wp_error( $chunk ) ) {
                return $chunk;
            }
            $manifest = array_replace( $manifest, $chunk );
            $affected_paths = array_merge( $affected_paths, array_keys( $chunk ) );
        }
        foreach ( (array) $job['baseline_delete_paths'] as $relative ) {
            unset( $manifest[ ltrim( wp_normalize_path( (string) $relative ), '/' ) ] );
        }
        $affected_paths = array_merge( $affected_paths, (array) $job['baseline_delete_paths'] );
        if ( ! empty( $job['baseline_seed_empty'] ) ) {
            $affected_paths = array();
        }

        $baseline = $this->fs->write_file_baseline( $manifest, '', $affected_paths );
        if ( is_wp_error( $baseline ) ) {
            return $baseline;
        }
        update_option( 'stagebridge_push_file_baseline', $baseline, false );

        $prod_inventory_data = $this->fs->manifest_to_file_inventory( $manifest, 'production' );
        $staging_inventory_data = $this->fs->manifest_to_file_inventory( $manifest, 'staging' );
        $prod_inventory = $this->fs->write_file_inventory( $prod_inventory_data, '', 'production-file-inventory' );
        if ( ! is_wp_error( $prod_inventory ) ) {
            update_option( 'stagebridge_production_file_inventory', $prod_inventory, false );
        }

        $staging_baseline = $this->fs->write_file_baseline( $manifest, $job['staging_dir'], $affected_paths );
        if ( is_wp_error( $staging_baseline ) ) {
            return $staging_baseline;
        }
        $this->store_staging_option( $job['staging_prefix'], 'stagebridge_push_file_baseline', $staging_baseline );

        $staging_inventory = $this->fs->write_file_inventory(
            $staging_inventory_data,
            $job['staging_dir'],
            'staging-file-inventory'
        );
        if ( ! is_wp_error( $staging_inventory ) ) {
            update_option( 'stagebridge_staging_file_inventory', $staging_inventory, false );
            $this->store_staging_option( $job['staging_prefix'], 'stagebridge_staging_file_inventory', $staging_inventory );
        }

        foreach ( (array) $job['baseline_chunks'] as $chunk_path ) {
            $this->fs->delete_file_list( $chunk_path );
        }
        return true;
    }

    /**
     * Sync production into staging.
     *
     * @param bool       $backup_first    Take a staging backup before overwriting.
     * @param array      $excluded_paths  Relative paths to exclude from file copy.
     * @param array|null $selected_tables Production table names to sync (null = all).
     * @return array|WP_Error
     */
    public function run( $backup_first = true, $excluded_paths = array(), $selected_tables = null, $pre_backup_id = '', $prepared_file_job_id = '', $include_large_files = false ) {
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
        $prepared_file_job_id = sanitize_key( (string) $prepared_file_job_id );
        $prepared_file_job    = '' !== $prepared_file_job_id ? get_transient( $prepared_file_job_id ) : array();
        if ( '' !== $prepared_file_job_id ) {
            if ( ! is_array( $prepared_file_job ) || empty( $prepared_file_job['done'] ) ) {
                return new WP_Error( 'sync_files_incomplete', 'The resumable sync file transfer has not finished.' );
            }
            if (
                untrailingslashit( wp_normalize_path( $prepared_file_job['prod_dir'] ?? '' ) ) !== untrailingslashit( wp_normalize_path( $prod_dir ) ) ||
                untrailingslashit( wp_normalize_path( $prepared_file_job['staging_dir'] ?? '' ) ) !== untrailingslashit( wp_normalize_path( $staging_dir ) )
            ) {
                return new WP_Error( 'sync_job_environment_changed', 'The staging environment changed while sync was running. Start a fresh sync.' );
            }
        }
        $include_large_files = ! empty( $prepared_file_job )
            ? ! empty( $prepared_file_job['include_large_files'] )
            : (bool) $include_large_files;
        $this->fs->configure_large_file_policy( $include_large_files );

        $operation_owner = ! empty( $prepared_file_job['job_id'] )
            ? (string) $prepared_file_job['job_id']
            : 'sync_' . wp_generate_password( 12, false );
        $operation_lock  = new StageBridge_Operation_Lock( $prod_dir );
        $operation_result = ! empty( $prepared_file_job )
            ? $operation_lock->heartbeat( $operation_owner )
            : $operation_lock->acquire( 'sync', $operation_owner );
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
            'files_compared' => (int) ( $prepared_file_job['files_compared'] ?? 0 ),
            'files_copied'   => (int) ( $prepared_file_job['files_copied'] ?? 0 ),
            'tables_synced'  => 0,
            'tables_removed' => 0,
            'backup_taken'   => (bool) $backup_first || '' !== $pre_backup_id,
            'backup_id'      => $pre_backup_id,
            'backup_type'    => ( $backup_first || '' !== $pre_backup_id ) ? 'full' : '',
            'database_skipped' => false,
            'generated_files_copied' => 0,
            'large_files_skipped' => (int) ( $prepared_file_job['large_files_skipped']['count'] ?? 0 ),
            'large_files_skipped_size' => (int) ( $prepared_file_job['large_files_skipped']['size'] ?? 0 ),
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
            $message = 'Prepare the pre-sync safety backup first, then retry sync with its backup ID.';
            StageBridge_Progress::fail( $message );
            return new WP_Error( 'pre_sync_backup_required', $message );
        } else {
            StageBridge_Progress::log( 'Pre-sync staging backup skipped by user choice.', 'warning', 'sync' );
        }

        $heartbeat = $heartbeat_operation();
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }

        // ---- Files ----
        if ( empty( $prepared_file_job ) ) {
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
        $prod_inventory_root    = $is_staging ? $prod_dir : '';
        $staging_inventory_root = $is_staging ? '' : $staging_dir;
        $prod_delta             = null;
        $staging_delta          = null;
        $relative_roots         = array();
        $using_inventory        = false;
        $previous_prod_inventory = $this->fs->read_file_inventory( get_option( 'stagebridge_production_file_inventory', array() ), $prod_inventory_root );
        $previous_staging_inventory = $this->fs->read_file_inventory( get_option( 'stagebridge_staging_file_inventory', array() ), $staging_inventory_root );
        if ( ! empty( $previous_prod_inventory ) && ! empty( $previous_staging_inventory ) ) {
            $prod_delta = $this->fs->build_file_inventory_delta(
                $prod_dir,
                $previous_prod_inventory,
                $excludes,
                function( $checked ) use ( $heartbeat_operation ) {
                    $heartbeat = $heartbeat_operation();
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking production file inventory: ' . (int) $checked . ' file(s) checked', 5, 100 );
                }
            );
            $staging_delta = $this->fs->build_file_inventory_delta(
                $staging_dir,
                $previous_staging_inventory,
                $excludes,
                function( $checked ) use ( $heartbeat_operation ) {
                    $heartbeat = $heartbeat_operation();
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                    StageBridge_Progress::update( 'Checking staging file inventory: ' . (int) $checked . ' file(s) checked', 5, 100 );
                }
            );
            if ( is_wp_error( $prod_delta ) || is_wp_error( $staging_delta ) ) {
                $message = is_wp_error( $prod_delta ) ? $prod_delta->get_error_message() : $staging_delta->get_error_message();
                StageBridge_Progress::log( 'File inventory cache unavailable: ' . $message . ' Continuing with a full safe file check.', 'warning', 'sync' );
                $prod_delta = null;
                $staging_delta = null;
            } else {
                $using_inventory = true;
                $relative_roots = array_values( array_unique( array_merge(
                    (array) $prod_delta['changed_paths'],
                    (array) $staging_delta['changed_paths'],
                    (array) $staging_delta['deleted_paths']
                ) ) );
                StageBridge_Progress::log(
                    'File inventory cache narrowed sync check to ' . count( $relative_roots ) . ' path(s)' .
                    ( ! empty( $prod_delta['deleted'] ) ? ' and ' . (int) $prod_delta['deleted'] . ' deleted production path(s)' : '' ) . '.',
                    'info',
                    'sync'
                );
            }
        }

        if ( $using_inventory && empty( $relative_roots ) ) {
            $smart_plan = array(
                'baseline_available' => ! empty( $baseline_files ),
                'checked'            => (int) $prod_delta['checked'],
                'copy_paths'         => array(),
                'conflict_paths'     => array(),
                'equal_paths'        => array(),
                'production_only_paths' => array(),
                'source_changed'     => 0,
                'dest_changed'       => 0,
                'new_files'          => 0,
                'unchanged'          => (int) $prod_delta['unchanged'],
            );
        } else {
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
                },
                $relative_roots
            );
        }

        if ( $using_inventory && is_array( $prod_delta['current'] ) && is_array( $staging_delta['current'] ) ) {
            $prod_inventory = $this->fs->write_file_inventory( $prod_delta['current'], $prod_inventory_root, 'production-file-inventory' );
            if ( is_wp_error( $prod_inventory ) ) {
                StageBridge_Progress::log( $prod_inventory->get_error_message(), 'warning', 'sync' );
            } else {
                update_option( 'stagebridge_production_file_inventory', $prod_inventory, false );
            }
            $staging_inventory = $this->fs->write_file_inventory( $staging_delta['current'], $staging_inventory_root, 'staging-file-inventory' );
            if ( is_wp_error( $staging_inventory ) ) {
                StageBridge_Progress::log( $staging_inventory->get_error_message(), 'warning', 'sync' );
            } else {
                update_option( 'stagebridge_staging_file_inventory', $staging_inventory, false );
                $this->store_staging_option( $staging_prefix, 'stagebridge_staging_file_inventory', $staging_inventory );
            }
        }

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
            $stale_candidate_paths = $using_inventory ? (array) $prod_delta['deleted_paths'] : array();
            if ( $using_inventory && empty( $stale_candidate_paths ) ) {
                $cleanup = array( 'deleted' => 0, 'skipped' => 0, 'deleted_paths' => array(), 'skipped_paths' => array() );
            } else {
                $cleanup = $this->fs->delete_stale_files_from_baseline( $prod_dir, $staging_dir, $baseline_files, $excludes, true, $stale_candidate_paths, 'sync' );
                if ( is_wp_error( $cleanup ) ) {
                    StageBridge_Progress::log( 'Could not delete stale staging files: ' . $cleanup->get_error_message(), 'warning', 'sync' );
                } elseif ( ! empty( $cleanup['deleted'] ) ) {
                    StageBridge_Progress::log( 'Deleted ' . (int) $cleanup['deleted'] . ' stale staging file(s).', 'info', 'sync' );
                }
            }
        }
        $report['files_compared'] = (int) $files_compared;
        $report['files_copied'] = (int) $result;
        StageBridge_Progress::log( "File check complete ({$result} changed files copied).", 'info', 'sync' );
        } else {
            $excludes = (array) ( $prepared_file_job['excludes'] ?? array() );
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::update( 'Changed files copied in time-limited batches.', 50, 100, 100 );
            StageBridge_Progress::log(
                'Resumable file transfer complete (' . (int) $report['files_copied'] . ' changed file(s) copied).',
                'info',
                'sync'
            );
        }

        $heartbeat = $heartbeat_operation();
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }

        if ( null === $selected_tables ) {
            $selected_tables = $this->db->get_default_backup_tables( $prod_prefix, false );
        }
        $has_db_selection = ! ( is_array( $selected_tables ) && empty( $selected_tables ) );
        $changed_tables   = array();
        $phase_index++;
        if ( $has_db_selection ) {
            // ---- Database ----
            StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
            StageBridge_Progress::update( 'Comparing database tables...', 55, 100, 0 );
            $url_update_tables = array();
            $baseline = $this->db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );

            if ( null !== $selected_tables ) {
                $changed_tables = $this->db->get_changed_tables_since_baseline( $prod_prefix, $staging_prefix, $selected_tables, $baseline, 'dest_signature', $heartbeat_operation );
                if ( is_wp_error( $changed_tables ) ) {
                    StageBridge_Progress::fail( $changed_tables->get_error_message() );
                    return $changed_tables;
                }
                if ( ! empty( $changed_tables ) ) {
                    $cloned = $this->db->clone_tables( $prod_prefix, $staging_prefix, $changed_tables, $heartbeat_operation );
                    if ( is_wp_error( $cloned ) ) {
                        StageBridge_Progress::fail( $cloned->get_error_message() );
                        return $cloned;
                    }
                }
                $report['tables_synced'] = count( $changed_tables );
                $url_update_tables = $this->map_tables_to_prefix( $changed_tables, $prod_prefix, $staging_prefix );
                StageBridge_Progress::log( count( $changed_tables ) . ' of ' . count( $selected_tables ) . ' selected tables changed since the last baseline and synced.', 'info', 'sync' );
            } else {
                $dropped = $this->db->drop_orphaned_tables( $prod_prefix, $staging_prefix );
                $changed_tables = $this->db->get_changed_tables_since_baseline( $prod_prefix, $staging_prefix, null, $baseline, 'dest_signature', $heartbeat_operation );
                if ( is_wp_error( $changed_tables ) ) {
                    StageBridge_Progress::fail( $changed_tables->get_error_message() );
                    return $changed_tables;
                }
                if ( ! empty( $changed_tables ) ) {
                    $cloned = $this->db->clone_tables( $prod_prefix, $staging_prefix, $changed_tables, $heartbeat_operation );
                    if ( is_wp_error( $cloned ) ) {
                        StageBridge_Progress::fail( $cloned->get_error_message() );
                        return $cloned;
                    }
                }
                $report['tables_synced']  = count( $changed_tables );
                $report['tables_removed'] = (int) $dropped;
                $url_update_tables = $this->map_tables_to_prefix( $changed_tables, $prod_prefix, $staging_prefix );
                StageBridge_Progress::log( count( $changed_tables ) . ' production table(s) changed since the last baseline and synced' . ( $dropped ? "; {$dropped} stale tables removed" : '' ) . '.', 'info', 'sync' );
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
        $report['generated_files_copied'] = (int) ( $generated_result['copied'] ?? 0 );
        $generated_paths = array_values( array_unique( array_merge(
            (array) ( $generated_result['copy_paths'] ?? array() ),
            (array) ( $generated_result['equal_paths'] ?? array() )
        ) ) );
        if ( ! empty( $generated_paths ) ) {
            $current_baseline = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
            $updated_baseline = $this->fs->merge_file_baseline(
                $current_baseline,
                $prod_dir,
                $generated_paths,
                array(),
                '',
                $staging_dir,
                'sync'
            );
            if ( is_wp_error( $updated_baseline ) ) {
                return $updated_baseline;
            }
            update_option( 'stagebridge_push_file_baseline', $updated_baseline, false );
            $updated_manifest = $this->fs->read_file_baseline( $updated_baseline );
            $staging_baseline = $this->fs->write_file_baseline( $updated_manifest, $staging_dir, $generated_paths );
            if ( ! is_wp_error( $staging_baseline ) ) {
                $this->store_staging_option( $staging_prefix, 'stagebridge_push_file_baseline', $staging_baseline );
            }
        }

        // ---- Metadata ----
        $phase_index++;
        StageBridge_Progress::phase( $phase_index, $phase_total, $phase_labels[ $phase_index - 1 ] );
        StageBridge_Progress::update( 'Saving sync metadata...', 97, 100, 0 );
        if ( ! empty( $prepared_file_job ) && ! empty( $prepared_file_job['baseline_done'] ) ) {
            StageBridge_Progress::log( 'Resumable file safety baseline retained from the completed file job.', 'info', 'sync' );
        } else {
            $this->store_push_file_baseline( $prod_dir, $excludes, $staging_prefix, $staging_dir );
        }
        if ( $has_db_selection && ( ! empty( $report['tables_synced'] ) || ! empty( $report['tables_removed'] ) || empty( get_option( 'stagebridge_push_db_baseline', array() ) ) ) ) {
            $this->store_push_db_baseline( $prod_prefix, $staging_prefix, $staging_dir, $selected_tables, $changed_tables );
        } elseif ( $has_db_selection ) {
            StageBridge_Progress::log( 'Existing push database baseline retained because no database tables changed during sync.', 'info', 'sync' );
        }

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
        if ( ! empty( $prepared_file_job ) ) {
            $this->fs->delete_file_list( $prepared_file_job['list_path'] ?? '' );
            $this->fs->delete_file_list( $prepared_file_job['baseline_list_path'] ?? '' );
            foreach ( (array) ( $prepared_file_job['baseline_chunks'] ?? array() ) as $chunk_path ) {
                $this->fs->delete_file_list( $chunk_path );
            }
            delete_transient( $prepared_file_job_id );
        }

        return $report;
    }

    // ----------------------------------------------------------------
    // Support file helpers
    // ----------------------------------------------------------------

    private function copy_missing_generated_files( $prod_dir, $staging_dir, $prod_url, $staging_url, $excludes, $heartbeat_callback = null ) {
        $warmup_started = time() - 1;
        $this->warm_generated_assets( $prod_url, $staging_url );
        $recent_paths = $this->fs->build_recent_file_path_list(
            $prod_dir,
            $excludes,
            $warmup_started,
            function( $checked ) use ( $heartbeat_callback ) {
                if ( is_callable( $heartbeat_callback ) ) {
                    $heartbeat = call_user_func( $heartbeat_callback );
                    if ( is_wp_error( $heartbeat ) ) {
                        throw new RuntimeException( $heartbeat->get_error_message() );
                    }
                }
                StageBridge_Progress::update( 'Checking generated files: ' . (int) $checked . ' file(s) scanned', 94, 100 );
            }
        );
        if ( is_wp_error( $recent_paths ) ) {
            return $recent_paths;
        }

        $baseline = $this->fs->read_file_baseline( get_option( 'stagebridge_push_file_baseline', array() ) );
        $plan = array( 'copy_paths' => array(), 'equal_paths' => array() );
        if ( ! empty( $recent_paths ) ) {
            $plan = $this->fs->build_changed_file_plan(
                $prod_dir,
                $staging_dir,
                $baseline,
                $excludes,
                'sync',
                false,
                null,
                $recent_paths
            );
            if ( is_wp_error( $plan ) ) {
                return $plan;
            }
        }
        $relative_paths = (array) $plan['copy_paths'];

        $total = count( $relative_paths );
        if ( 0 === $total ) {
            StageBridge_Progress::log( 'Generated file check complete: no changed included files found.', 'info', 'sync' );
            StageBridge_Progress::update( 'Generated files checked.', 96, 100, 100 );
            return array(
                'copied'      => 0,
                'copy_paths'  => array(),
                'equal_paths' => (array) ( $plan['equal_paths'] ?? array() ),
            );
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
        return array(
            'copied'      => (int) $copied,
            'copy_paths'  => $relative_paths,
            'equal_paths' => (array) ( $plan['equal_paths'] ?? array() ),
        );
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
            $staging_defs .= "define( 'STAGEBRIDGE_PRODUCTION_UPLOADS_PATH', '" . addslashes( untrailingslashit( stagebridge_uploads_base_dir() ) ) . "' );\n";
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

    private function store_push_db_baseline( $prod_prefix, $staging_prefix = '', $staging_dir = '', $selected_tables = null, $changed_tables = null ) {
        $suffixes = null;
        if ( is_array( $selected_tables ) ) {
            $suffixes = array();
            foreach ( $selected_tables as $table ) {
                $table = (string) $table;
                if ( 0 === strpos( $table, $prod_prefix ) ) {
                    $suffixes[] = substr( $table, strlen( $prod_prefix ) );
                }
            }
            $suffixes = array_values( array_unique( array_filter( $suffixes ) ) );
        }

        $existing = $this->db->read_push_baseline( get_option( 'stagebridge_push_db_baseline', array() ) );
        if ( empty( $existing['tables'] ) || ! is_array( $changed_tables ) ) {
            $baseline = $this->db->create_push_row_baseline( $prod_prefix, $suffixes );
            $baseline = $this->db->prepare_pair_baseline( $baseline, $staging_prefix, $prod_prefix );
        } else {
            $baseline               = $existing;
            $baseline['created_at'] = current_time( 'mysql' );
            $baseline['tables']     = isset( $baseline['tables'] ) && is_array( $baseline['tables'] )
                ? $baseline['tables']
                : array();

            $baseline_scope_suffixes = is_array( $suffixes )
                ? $suffixes
                : array_map( function( $table ) use ( $prod_prefix ) {
                    return substr( (string) $table, strlen( $prod_prefix ) );
                }, $this->db->get_tables( $prod_prefix ) );
            $selected_lookup = array_fill_keys( array_filter( $baseline_scope_suffixes ), true );
            foreach ( array_keys( $baseline['tables'] ) as $baseline_suffix ) {
                if ( ! isset( $selected_lookup[ $baseline_suffix ] ) ) {
                    unset( $baseline['tables'][ $baseline_suffix ] );
                }
            }

            $changed_suffixes = array();
            foreach ( $changed_tables as $table ) {
                $table = (string) $table;
                if ( 0 === strpos( $table, $prod_prefix ) ) {
                    $changed_suffixes[] = substr( $table, strlen( $prod_prefix ) );
                }
            }
            $changed_suffixes = array_values( array_unique( array_filter( $changed_suffixes ) ) );
            $content_suffixes = $this->db->smart_push_table_suffixes();

            foreach ( $changed_suffixes as $suffix ) {
                if ( in_array( $suffix, $content_suffixes, true ) ) {
                    $header = $this->db->create_push_table_baseline_header( $prod_prefix, $staging_prefix, $suffix );
                    if ( ! empty( $header ) ) {
                        $baseline['tables'][ $suffix ] = $header;
                    }
                } else {
                    $partial = $this->db->create_push_row_baseline( $prod_prefix, array( $suffix ) );
                    $partial = $this->db->prepare_pair_baseline( $partial, $staging_prefix, $prod_prefix );
                    if ( isset( $partial['tables'][ $suffix ] ) ) {
                        $baseline['tables'][ $suffix ] = $partial['tables'][ $suffix ];
                    }
                }
            }

            if (
                count( array_intersect( $content_suffixes, $baseline_scope_suffixes ) ) === count( $content_suffixes ) &&
                ! empty( array_intersect( $content_suffixes, $changed_suffixes ) )
            ) {
                $content_baseline = array(
                    'tables'          => array(),
                    'content_objects' => $this->db->create_push_content_object_baseline( $prod_prefix ),
                );
                $content_baseline = $this->db->prepare_pair_baseline( $content_baseline, $staging_prefix, $prod_prefix );
                $baseline['content_objects'] = $content_baseline['content_objects'];
            }
            StageBridge_Progress::log(
                'Database baseline refreshed only for ' . count( $changed_suffixes ) . ' changed table(s).',
                'info',
                'sync'
            );
        }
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
        StageBridge_Progress::log(
            'Push database baseline stored for ' . count( (array) ( $baseline['tables'] ?? array() ) ) .
            ' selected table(s) and ' . $count . ' tracked row(s).',
            'info',
            'sync'
        );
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
