<?php
/**
 * StageBridge_Backup — Chunked backup system.
 *
 * File zipping is split into small chunks processed
 * by sequential AJAX calls, so no single HTTP request ever runs long enough
 * to trigger a server 503/504 gateway timeout.
 *
 * Job lifecycle:
 *   1. backup_init()   — creates job state transient, returns job_id
 *   2. backup_chunk()  — called repeatedly; processes one batch, returns progress
 *   3. backup_finish() — resumable final phases for DB export, manifest, cleanup
 *
 * Database export is also checkpointed across short requests.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Backup {

    /** Files processed per chunk. Keep conservative for shared hosting. */
    const CHUNK_SIZE = 150;
    const DB_CHUNK_SIZE = 300;
    const DEFAULT_ARCHIVE_PART_BYTES = 268435456;
    const DEFAULT_REQUEST_BYTES      = 67108864;
    const MIN_REQUEST_BYTES          = 8388608;
    const MAX_REQUEST_BYTES          = 268435456;

    /** Transient TTL for job state (2 hours). */
    const JOB_TTL = 7200;

    private $db;
    private $fs;

    public function __construct() {
        $this->db = new StageBridge_Database();
        $this->fs = new StageBridge_Filesystem();
    }

    public function get_backup_dir() {
        $dir     = stagebridge_uploads_base_dir() . 'stagebridge/backups';
        wp_mkdir_p( $dir );
        $this->fs->protect_directory( $dir );
        return $dir;
    }

    public static function get_backup_relative_path() {
        $backup_dir = wp_normalize_path( stagebridge_uploads_base_dir() . 'stagebridge/backups' );
        $root_dir   = wp_normalize_path( stagebridge_site_root_path() );

        if ( $root_dir && 0 === strpos( trailingslashit( $backup_dir ), $root_dir ) ) {
            return trim( substr( $backup_dir, strlen( $root_dir ) ), '/' );
        }

        return stagebridge_uploads_relative_path( 'stagebridge/backups' );
    }

    // ================================================================
    // Chunked file backup — called once per AJAX round-trip
    // ================================================================

    /**
     * Step 1 — Initialise a new backup job.
     * Scans the file list (fast, no array — just a count), stores job state,
     * and returns the job_id for the frontend to pass back in each chunk call.
     *
     * @return array|WP_Error  { job_id, total_files, backup_id, type, needs_db }
     */
    public function backup_init( $type = 'full', $label = '', $source = 'production', $excluded_paths = array(), $selected_tables = null, $include_large_files = false, $include_large_tables = false ) {
        global $wpdb;

        $include_large_files = (bool) $include_large_files;
        $this->fs->configure_large_file_policy( $include_large_files );

        $timestamp  = gmdate( 'Ymd-His' );
        $backup_id  = $this->unique_backup_id( $source . '-' . $type . '-' . $timestamp );
        $backup_dir = $this->get_backup_dir() . '/' . $backup_id;

        $needs_files = in_array( $type, array( 'full', 'files' ), true );
        $needs_db    = in_array( $type, array( 'full', 'db' ),    true );

        if ( 'staging' === $source ) {
            $source_dir = $this->get_source_dir( 'staging' );
            $db_prefix  = $this->get_source_prefix( 'staging' );
        } else {
            $source_dir = $this->get_source_dir( 'production' );
            $db_prefix  = $this->get_source_prefix( 'production' );
        }

        $default_excluded_tables = array();
        if ( $needs_db && null === $selected_tables ) {
            $all_tables              = $this->db->get_tables( $db_prefix );
            $selected_tables         = $this->db->get_default_backup_tables( $db_prefix, (bool) $include_large_tables );
            $default_excluded_tables = array_values( array_diff( $all_tables, $selected_tables ) );
        }
        $large_tables = $needs_db && is_array( $selected_tables )
            ? $this->db->get_large_table_omissions( $db_prefix, $selected_tables )
            : array(
                'count' => 0,
                'size' => 0,
                'threshold' => StageBridge_Database::get_large_table_threshold(),
                'examples' => array(),
            );

        $needs_db_export = $needs_db && ! ( is_array( $selected_tables ) && empty( $selected_tables ) );

        if ( $needs_db && ! $needs_files && is_array( $selected_tables ) && empty( $selected_tables ) ) {
            $error = new WP_Error( 'no_tables_selected', 'No database tables selected for backup.' );
            StageBridge_Progress::fail( $error->get_error_message() );
            return $error;
        }

        $job_id = 'stagebridge_job_' . wp_generate_password( 12, false );
        $operation_lock = new StageBridge_Operation_Lock();
        $operation_result = $operation_lock->acquire( 'backup', $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }
        $initialization_complete = false;
        register_shutdown_function( function() use ( &$initialization_complete, $operation_lock, $job_id ) {
            if ( ! $initialization_complete ) {
                $operation_lock->release( $job_id );
            }
        } );
        if ( ! wp_mkdir_p( $backup_dir ) ) {
            $operation_lock->release( $job_id );
            return new WP_Error( 'backup_dir', 'Cannot create backup directory.' );
        }

        StageBridge_Progress::start( 'backup' );
        StageBridge_Progress::log( "Backup initialising: {$backup_id}", 'info', 'backup' );
        if ( ! empty( $default_excluded_tables ) ) {
            StageBridge_Progress::log(
                count( $default_excluded_tables ) . ' operational, log/cache, or large table(s) excluded by default.',
                'info',
                'backup'
            );
        }
        if ( ! empty( $large_tables['count'] ) ) {
            StageBridge_Progress::log(
                (int) $large_tables['count'] . ' large database table(s) omitted from backup by default (' . $this->fs->format_size( (int) $large_tables['size'] ) . ').',
                'warning',
                'backup'
            );
        }

        $file_list    = array();
        $list_path    = '';
        $total_files  = 0;
        $large_files  = array(
            'count'     => 0,
            'size'      => 0,
            'threshold' => StageBridge_Filesystem::get_large_file_threshold(),
            'examples'  => array(),
        );
        if ( $needs_files ) {
            if ( ! class_exists( 'ZipArchive' ) ) {
                $error = new WP_Error(
                    'no_zip',
                    'The ZipArchive PHP extension is not available on this server. File backups require ZIP compression.'
                );
                StageBridge_Progress::fail( $error->get_error_message() );
                $operation_lock->release( $job_id );
                return $error;
            }
            StageBridge_Progress::log( 'Scanning files...', 'info', 'backup' );
            $all_excludes = $this->fs->prepare_excludes( $source_dir, array_merge(
                (array) get_option( 'stagebridge_excludes', array() ),
                (array) $excluded_paths
            ) );
            $result = $this->fs->build_file_list( $source_dir, $all_excludes );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                $operation_lock->release( $job_id );
                return $result;
            }
            $file_list = $result;
            $total_files = count( $file_list );
            $large_files = $this->fs->get_skipped_large_files();
            StageBridge_Progress::log( $total_files . ' files to compress.', 'info', 'backup' );
            if ( ! empty( $large_files['count'] ) ) {
                StageBridge_Progress::log(
                    (int) $large_files['count'] . ' large file(s) omitted from backup by default (' . $this->fs->format_size( (int) $large_files['size'] ) . ').',
                    'warning',
                    'backup'
                );
            }
        }

        if ( $needs_files ) {
            $list_path = $this->fs->write_file_list( $file_list, $job_id );
            if ( is_wp_error( $list_path ) ) {
                StageBridge_Progress::fail( $list_path->get_error_message() );
                $operation_lock->release( $job_id );
                return $list_path;
            }
            unset( $file_list );
        }

        $job = array(
            'job_id'          => $job_id,
            'backup_id'       => $backup_id,
            'backup_dir'      => $backup_dir,
            'type'            => $type,
            'label'           => $label ?: ucfirst( $source ) . ' ' . ucfirst( $type ) . ' Backup',
            'source'          => $source,
            'source_dir'      => $source_dir,
            'db_prefix'       => $db_prefix,
            'needs_files'     => $needs_files,
            'needs_db'        => $needs_db,
            'file_list_path'  => $list_path,
            'total_files'     => $total_files,
            'done_files'      => 0,
            'zip_path'        => $backup_dir . '/files-00001.zip',
            'archive_parts'   => array(),
            'archive_part'    => 1,
            'part_source_bytes' => 0,
            'request_bytes'   => self::DEFAULT_REQUEST_BYTES,
            'bytes_processed' => 0,
            'stored_files'    => 0,
            'files_size'      => 0,
            'files_done'      => false,
            'db_done'         => ! $needs_db_export,
            'db_size'         => 0,
            'db_files'        => array(),
            'db_export_state' => array(),
            'selected_tables' => $selected_tables, // null = all tables
            'include_large_files' => $include_large_files,
            'large_files_omitted' => $large_files,
            'include_large_tables' => (bool) $include_large_tables,
            'large_tables_omitted' => $large_tables,
            'finish_stage'    => $needs_db_export ? 'db' : 'manifest',
            'manifest'        => array(),
            'completed'       => false,
            'created_at'      => current_time( 'mysql' ),
        );

        if ( ! set_transient( $job_id, $job, self::JOB_TTL ) ) {
            $this->fs->delete_file_list( $list_path );
            $this->fs->delete_directory( $backup_dir );
            $operation_lock->release( $job_id );
            return new WP_Error( 'backup_job_save_failed', 'Could not save the resumable backup job.' );
        }
        $initialization_complete = true;

        return array(
            'job_id'           => $job_id,
            'total_files'      => $job['total_files'],
            'backup_id'        => $backup_id,
            'needs_files'      => $needs_files,
            'needs_db'         => $needs_db,
            'needs_db_export'  => $needs_db_export,
            'phase_labels'     => $this->get_backup_phase_labels( $job ),
            'large_files_omitted' => $large_files,
            'large_tables_omitted' => $large_tables,
        );
    }

    /**
     * Step 2 — Process one chunk of files (CHUNK_SIZE at a time).
     * Must be called repeatedly until 'files_done' => true is returned.
     *
     * @param  string $job_id
     * @return array|WP_Error  { done, files_done, done_files, total_files, percent }
     */
    public function backup_chunk( $job_id, $batch_size = 0 ) {
        $job = get_transient( $job_id );
        if ( ! $job ) {
            return new WP_Error( 'job_missing', 'Backup job not found or expired. Please start again.' );
        }
        $operation_lock = new StageBridge_Operation_Lock();
        $operation_result = $operation_lock->heartbeat( $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }

        if ( $job['files_done'] ) {
            return array( 'files_done' => true, 'done_files' => $job['done_files'], 'total_files' => $job['total_files'] );
        }

        $offset = (int) $job['done_files'];
        $batch_size = $this->get_chunk_size( $batch_size );
        $slice = $this->fs->read_file_list_slice( $job['file_list_path'] ?? '', $offset, $batch_size );
        if ( is_wp_error( $slice ) ) {
            return $slice;
        }

        if ( empty( $slice ) ) {
            // Nothing left — mark files done.
            $job['files_done'] = true;
            set_transient( $job_id, $job, self::JOB_TTL );
            StageBridge_Progress::log( 'All files compressed into backup archive.', 'info', 'backup' );
            return array( 'files_done' => true, 'done_files' => $job['done_files'], 'total_files' => $job['total_files'] );
        }

        $source_real = realpath( rtrim( $job['source_dir'], '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Backup source not found or unreadable.' );
        }
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'no_zip', 'The ZipArchive PHP extension is not available on this server.' );
        }
        if ( ! wp_mkdir_p( $job['backup_dir'] ) ) {
            return new WP_Error( 'backup_dir', 'Cannot create backup directory.' );
        }

        $part_number = max( 1, (int) ( $job['archive_part'] ?? 1 ) );
        $zip_path    = $this->get_archive_part_path( $job['backup_dir'], $part_number );
        $zip         = $this->open_backup_archive_part( $zip_path );
        if ( is_wp_error( $zip ) ) {
            return $zip;
        }

        $errors           = array();
        $missing          = 0;
        $processed        = 0;
        $processed_bytes  = 0;
        $stored_files     = 0;
        $part_bytes       = max( 0, (int) ( $job['part_source_bytes'] ?? 0 ) );
        $part_limit       = $this->get_archive_part_size();
        $request_limit    = $this->get_backup_request_byte_limit( $job );
        $budget           = new StageBridge_Request_Budget();
        foreach ( $slice as $real_path ) {
            if (
                $processed > 0 &&
                ( $budget->should_yield( $processed ) || $processed_bytes >= $request_limit )
            ) {
                break;
            }
            $resolved_path = realpath( $real_path );
            if ( false === $resolved_path || ! is_file( $resolved_path ) ) {
                $missing++;
                $processed++;
                continue;
            }
            $real_path = $resolved_path;
            $file_size = max( 0, (int) stagebridge_local_file_size( $real_path ) );
            if ( $processed > 0 && $processed_bytes + $file_size > $request_limit ) {
                break;
            }
            if ( $part_bytes > 0 && $part_bytes + $file_size > $part_limit ) {
                if ( ! $zip->close() ) {
                    return new WP_Error( 'zip_close', 'Could not finalise backup archive part ' . $part_number . '.' );
                }
                $this->register_archive_part( $job, $zip_path );
                $part_number++;
                $part_bytes = 0;
                $zip_path   = $this->get_archive_part_path( $job['backup_dir'], $part_number );
                $zip        = $this->open_backup_archive_part( $zip_path );
                if ( is_wp_error( $zip ) ) {
                    return $zip;
                }
            }

            $relative = str_replace( '\\', '/', substr( $real_path, strlen( $source_real ) + 1 ) );
            if ( ! $zip->addFile( $real_path, $relative ) ) {
                $errors[] = $relative;
                $processed++;
                continue;
            }
            if ( $this->should_store_without_compression( $relative ) ) {
                $stored = method_exists( $zip, 'setCompressionIndex' )
                    ? $zip->setCompressionIndex( max( 0, $zip->numFiles - 1 ), ZipArchive::CM_STORE )
                    : ( method_exists( $zip, 'setCompressionName' ) && $zip->setCompressionName( $relative, ZipArchive::CM_STORE ) );
                if ( $stored ) {
                    $stored_files++;
                }
            }
            if ( method_exists( $zip, 'setMtimeName' ) ) {
                $zip->setMtimeName( $relative, is_file( $real_path ) ? (int) filemtime( $real_path ) : 0 );
            }
            $part_bytes      += $file_size;
            $processed_bytes += $file_size;
            $processed++;
        }
        if ( ! $zip->close() ) {
            return new WP_Error( 'zip_close', 'Could not finalise backup archive part ' . $part_number . '.' );
        }
        $this->register_archive_part( $job, $zip_path );

        if ( ! empty( $errors ) ) {
            return new WP_Error(
                'backup_zip_write_failed',
                sprintf( '%d file(s) could not be added to the backup archive.', count( $errors ) ),
                array( 'files' => array_slice( $errors, 0, 20 ) )
            );
        }

        $job['done_files'] += $processed;
        $job['archive_part'] = $part_number;
        $job['zip_path'] = $zip_path;
        $job['part_source_bytes'] = $part_bytes;
        $job['bytes_processed'] = (int) ( $job['bytes_processed'] ?? 0 ) + $processed_bytes;
        $job['stored_files'] = (int) ( $job['stored_files'] ?? 0 ) + $stored_files;
        $job['files_size'] = $this->get_archive_parts_size( $job['backup_dir'], $job['archive_parts'] ?? array() );
        $job['request_bytes'] = $this->calculate_next_backup_request_bytes( $processed_bytes, $budget->elapsed(), $request_limit );
        $pct = $job['total_files'] > 0
            ? min( 95, (int) round( ( $job['done_files'] / $job['total_files'] ) * 90 ) + 5 )
            : 50;

        StageBridge_Progress::update(
            'Compressing files: ' . $job['done_files'] . ' / ' . $job['total_files'],
            $pct,
            100
        );

        if ( $missing ) {
            StageBridge_Progress::log( "ZIP chunk: {$missing} source file(s) disappeared before compression and were omitted.", 'warning', 'backup' );
        }
        if ( $stored_files ) {
            StageBridge_Progress::log(
                sprintf( 'Stored %d already-compressed file(s) without recompressing them.', $stored_files ),
                'info',
                'backup'
            );
        }

        // Check if this was the last chunk.
        if ( $job['done_files'] >= $job['total_files'] ) {
            $job['files_done'] = true;
            StageBridge_Progress::log(
                sprintf(
                    'File compression complete (%1$d files across %2$d archive part(s)).',
                    $job['done_files'],
                    count( (array) $job['archive_parts'] )
                ),
                'info',
                'backup'
            );
        }

        set_transient( $job_id, $job, self::JOB_TTL );

        return array(
            'files_done'  => $job['files_done'],
            'done_files'  => $job['done_files'],
            'total_files' => $job['total_files'],
            'percent'     => $pct,
            'batch_size'  => $batch_size,
            'bytes_processed' => $processed_bytes,
            'request_bytes'   => $job['request_bytes'],
            'archive_parts'   => count( (array) $job['archive_parts'] ),
        );
    }

    /**
     * Step 3 — Finish the backup in resumable phases.
     *
     * The heavy endgame is split into small requests:
     *   - database export
     *   - manifest write
     *   - cleanup / prune
     *
     * @param string $job_id
     * @param int    $batch_size
     * @return array|WP_Error
     */
    public function backup_finish( $job_id, $batch_size = 0 ) {
        $job = get_transient( $job_id );
        if ( ! $job ) {
            return new WP_Error( 'job_missing', 'Backup job not found or expired.' );
        }

        if ( ! empty( $job['completed'] ) && ! empty( $job['manifest'] ) && is_array( $job['manifest'] ) ) {
            return $this->build_backup_finish_response(
                $job,
                true,
                'done',
                100,
                'Backup complete.',
                100,
                'Backup already completed.',
                $job['manifest']
            );
        }
        $operation_lock = new StageBridge_Operation_Lock();
        $operation_result = $operation_lock->heartbeat( $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }

        $stage        = isset( $job['finish_stage'] ) ? (string) $job['finish_stage'] : ( $this->job_needs_db_export( $job ) ? 'db' : 'manifest' );
        $phase_labels = $this->get_backup_phase_labels( $job );
        $phase_total  = count( $phase_labels );

        if ( 'db' === $stage ) {
            if ( ! $this->job_needs_db_export( $job ) ) {
                $job['finish_stage'] = 'manifest';
                set_transient( $job_id, $job, self::JOB_TTL );
                $stage = 'manifest';
            } else {
                StageBridge_Progress::phase(
                    $this->get_backup_phase_position( $job, 'db' ),
                    $phase_total,
                    'Exporting database',
                    $phase_labels
                );

                $sql_state = isset( $job['db_export_state'] ) && is_array( $job['db_export_state'] ) && ! empty( $job['db_export_state'] )
                    ? $job['db_export_state']
                    : $this->db->begin_sql_export(
                        $job['db_prefix'],
                        trailingslashit( $job['backup_dir'] ) . 'database.sql',
                        $job['selected_tables'] ?? null
                    );

                if ( is_wp_error( $sql_state ) ) {
                    StageBridge_Progress::fail( $sql_state->get_error_message() );
                    return $sql_state;
                }

                $result = $this->db->step_sql_export( $sql_state, $this->normalize_db_chunk_size( $batch_size ) );
                if ( is_wp_error( $result ) ) {
                    StageBridge_Progress::fail( $result->get_error_message() );
                    return $result;
                }

                $job['db_export_state'] = $sql_state;
                $job['db_files']        = $result['files'];
                $job['db_size']         = (int) $result['bytes_written'];
                $job['db_done']         = ! empty( $result['done'] );

                $progress_percent = $this->get_backup_finish_progress_percent( $job, 'db', (float) $result['progress'] );
                $phase_percent    = max( 0, min( 100, (int) round( (float) $result['progress'] * 100 ) ) );
                $progress_label   = (string) $result['step_label'];
                StageBridge_Progress::update( $progress_label, $progress_percent, 100, $phase_percent );

                $log_message = '';
                if ( ! empty( $result['completed_tables'] ) ) {
                    $completed_tables = array_map( 'sanitize_text_field', (array) $result['completed_tables'] );
                    $latest_tables    = array_slice( $completed_tables, -3 );
                    $log_message      = sprintf(
                        'Exported %1$d database table(s); latest: %2$s.',
                        count( $completed_tables ),
                        implode( ', ', $latest_tables )
                    );
                    StageBridge_Progress::log( $log_message, 'info', 'backup' );
                } elseif ( ! empty( $result['done'] ) ) {
                    $log_message = 'Database export complete.';
                    StageBridge_Progress::log( $log_message, 'info', 'backup' );
                } elseif ( ! empty( $result['rows_exported'] ) ) {
                    $log_message = $progress_label;
                    StageBridge_Progress::log( $log_message, 'info', 'backup' );
                }

                if ( ! empty( $result['done'] ) ) {
                    $job['finish_stage'] = 'manifest';
                }

                set_transient( $job_id, $job, self::JOB_TTL );

                return $this->build_backup_finish_response(
                    $job,
                    false,
                    'db',
                    $progress_percent,
                    $progress_label,
                    $phase_percent,
                    $log_message
                );
            }
        }

        if ( 'manifest' === $stage ) {
            StageBridge_Progress::phase(
                $this->get_backup_phase_position( $job, 'manifest' ),
                $phase_total,
                'Writing manifest',
                $phase_labels
            );

            $manifest = $this->write_backup_manifest( $job );
            if ( is_wp_error( $manifest ) ) {
                StageBridge_Progress::fail( $manifest->get_error_message() );
                return $manifest;
            }

            $job['manifest']     = $manifest;
            $job['finish_stage'] = 'cleanup';
            set_transient( $job_id, $job, self::JOB_TTL );

            StageBridge_Progress::update( 'Writing backup manifest...', $this->get_backup_finish_progress_percent( $job, 'manifest' ), 100, 100 );
            StageBridge_Progress::log( 'Backup manifest written.', 'info', 'backup' );

            return $this->build_backup_finish_response(
                $job,
                false,
                'manifest',
                $this->get_backup_finish_progress_percent( $job, 'manifest' ),
                'Writing backup manifest...',
                100,
                'Backup manifest written.'
            );
        }

        StageBridge_Progress::phase(
            $this->get_backup_phase_position( $job, 'cleanup' ),
            $phase_total,
            'Final cleanup',
            $phase_labels
        );

        StageBridge_Progress::update( 'Final cleanup...', $this->get_backup_finish_progress_percent( $job, 'cleanup' ), 100, 100 );
        $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
        $this->prune_auto_backups();

        $manifest = ! empty( $job['manifest'] ) && is_array( $job['manifest'] )
            ? $job['manifest']
            : $this->write_backup_manifest( $job );
        if ( is_wp_error( $manifest ) ) {
            StageBridge_Progress::fail( $manifest->get_error_message() );
            return $manifest;
        }

        $job['manifest']        = $manifest;
        $job['completed']       = true;
        $job['finish_stage']    = 'done';
        $job['file_list_path']  = '';
        $job['db_export_state'] = array();
        set_transient( $job_id, $job, self::JOB_TTL );

        $size_fmt = $this->fs->format_size( (int) ( $manifest['size'] ?? 0 ) );
        StageBridge_Progress::complete( "Backup complete: {$job['backup_id']} ({$size_fmt})" );
        StageBridge_Progress::log( 'Backup saved to: ' . $job['backup_dir'], 'info', 'backup' );
        $this->maybe_notify( 'Backup Created', "Backup '{$job['label']}' ({$size_fmt}) created successfully." );
        $operation_lock->release( $job_id );

        return $this->build_backup_finish_response(
            $job,
            true,
            'cleanup',
            100,
            'Backup complete.',
            100,
            'Backup complete.',
            $manifest
        );
    }

    public function backup_abort( $job_id ) {
        $job_id = sanitize_key( (string) $job_id );
        if ( '' === $job_id ) {
            return true;
        }

        $job = get_transient( $job_id );
        if ( is_array( $job ) && empty( $job['completed'] ) ) {
            $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
            $backup_dir = isset( $job['backup_dir'] ) ? wp_normalize_path( (string) $job['backup_dir'] ) : '';
            $allowed    = trailingslashit( wp_normalize_path( $this->get_backup_dir() ) );
            if ( '' !== $backup_dir && 0 === strpos( trailingslashit( $backup_dir ), $allowed ) && is_dir( $backup_dir ) ) {
                $this->fs->delete_directory( $backup_dir );
            }
        }

        delete_transient( $job_id );
        ( new StageBridge_Operation_Lock() )->release( $job_id );
        return true;
    }

    // ================================================================
    // Single-call DB-only backup (fast, no chunking needed)
    // ================================================================

    /**
     * Convenience wrapper for scheduled/automatic backups (type = 'db').
     * Also used internally. For file backups, use init/chunk/finish.
     */
    public function create_db_only( $label = '', $source = 'production' ) {
        global $wpdb;

        $timestamp  = gmdate( 'Ymd-His' );
        $backup_id  = $this->unique_backup_id( $source . '-db-' . $timestamp );
        $backup_dir = $this->get_backup_dir() . '/' . $backup_id;
        wp_mkdir_p( $backup_dir );

        StageBridge_Progress::start( 'backup' );
        StageBridge_Progress::log( "DB backup started: {$backup_id}", 'info', 'backup' );
        StageBridge_Progress::update( 'Exporting database...', 10, 100 );

        $db_prefix = $this->get_source_prefix( $source );

        $selected_tables = $this->db->get_default_backup_tables( $db_prefix, false );
        $large_tables = $this->db->get_large_table_omissions( $db_prefix, $selected_tables );
        $sql_path = $backup_dir . '/database.sql';
        $result   = $this->db->export_to_sql( $db_prefix, $sql_path, $selected_tables );
        if ( is_wp_error( $result ) ) {
            StageBridge_Progress::fail( $result->get_error_message() );
            return $result;
        }

        $manifest = array(
            'id'         => $backup_id,
            'type'       => 'db',
            'source'     => $source,
            'source_url' => $this->get_source_url( $source ),
            'source_path'=> untrailingslashit( wp_normalize_path( $this->get_source_dir( $source ) ) ),
            'db_prefix'  => $db_prefix,
            'label'      => $label ?: ucfirst( $source ) . ' DB Backup',
            'created_at' => current_time( 'mysql' ),
            'files'      => array_values( array_map( 'strval', (array) ( $result['files'] ?? array() ) ) ),
            'size'       => (int) ( $result['size'] ?? 0 ),
            'large_tables_omitted' => $large_tables,
        );
        $manifest = $this->finalize_manifest_size( $backup_dir, $manifest );
        $manifest = $this->add_backup_checksums( $backup_dir, $manifest );
        $manifest = $this->finalize_manifest_size( $backup_dir, $manifest );
        if ( ! stagebridge_write_local_file( $backup_dir . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) ) ) {
            return new WP_Error( 'manifest_write_failed', 'Could not write backup manifest.' );
        }

        $size_fmt = $this->fs->format_size( $manifest['size'] );
        StageBridge_Progress::complete( "DB backup complete: {$backup_id} ({$size_fmt})" );

        $this->prune_auto_backups();
        $this->maybe_notify( 'Backup Created', "DB backup '{$manifest['label']}' created." );

        return $manifest;
    }

    /**
     * Refresh the database portion of an existing safety backup after the
     * production lock is acquired, closing the pre-lock consistency gap.
     */
    public function refresh_database_snapshot( $backup_id, $source = 'production', $step_callback = null, $backup_dir_hint = '' ) {
        $backup_id = sanitize_file_name( (string) $backup_id );
        if ( '' === $backup_id ) {
            return new WP_Error( 'backup_id_missing', 'Safety backup ID is missing.' );
        }

        $dir = $this->resolve_backup_dir( $backup_id, $backup_dir_hint );
        if ( is_wp_error( $dir ) ) {
            return $dir;
        }

        $manifest_path = trailingslashit( $dir ) . 'manifest.json';
        $manifest = wp_json_file_decode( $manifest_path, array( 'associative' => true ) );
        if ( ! is_array( $manifest ) || ! in_array( $manifest['type'] ?? '', array( 'full', 'db' ), true ) ) {
            return new WP_Error( 'backup_manifest_invalid', 'The prepared safety backup has no restorable database snapshot.' );
        }

        $db_prefix = $this->get_source_prefix( $source );
        $include_large_tables = ! empty( $manifest['include_large_tables'] );
        $result = $this->db->export_to_sql(
            $db_prefix,
            trailingslashit( $dir ) . 'database-checkpoint.sql',
            $this->db->get_default_backup_tables( $db_prefix, $include_large_tables ),
            $step_callback
        );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $old_db_files = array_values( array_filter( (array) ( $manifest['files'] ?? array() ), function( $file ) {
            return (bool) preg_match( '/^database(?:-checkpoint)?(?:-\d+)?\.sql$/', basename( (string) $file ) );
        } ) );
        $files = array_values( array_filter( (array) ( $manifest['files'] ?? array() ), function( $file ) {
            return ! preg_match( '/^database(?:-checkpoint)?(?:-\d+)?\.sql$/', basename( (string) $file ) );
        } ) );
        $manifest['files'] = array_merge( $files, (array) $result['files'] );
        $manifest['database_checkpoint_at'] = current_time( 'mysql' );
        $manifest = $this->finalize_manifest_size( $dir, $manifest );
        $manifest = $this->add_backup_checksums( $dir, $manifest );
        $manifest = $this->finalize_manifest_size( $dir, $manifest );
        if ( ! stagebridge_write_local_file_atomic( $manifest_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT ) ) ) {
            return new WP_Error( 'backup_manifest_write_failed', 'Could not update the safety backup manifest.' );
        }
        foreach ( $old_db_files as $file ) {
            $path = trailingslashit( $dir ) . basename( (string) $file );
            if ( file_exists( $path ) ) {
                wp_delete_file( $path );
            }
        }
        $manifest = $this->finalize_manifest_size( $dir, $manifest );
        $manifest = $this->add_backup_checksums( $dir, $manifest );
        $manifest = $this->finalize_manifest_size( $dir, $manifest );
        if ( ! stagebridge_write_local_file_atomic( $manifest_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT ) ) ) {
            return new WP_Error( 'backup_manifest_write_failed', 'Could not finalize the safety backup manifest.' );
        }

        return $manifest;
    }

    private function resolve_backup_dir( $backup_id, $backup_dir_hint = '' ) {
        $backup_id = sanitize_file_name( (string) $backup_id );
        $root      = trailingslashit( wp_normalize_path( $this->get_backup_dir() ) );
        $dir       = realpath( $root . $backup_id );

        if ( false !== $dir && 0 === strpos( wp_normalize_path( trailingslashit( $dir ) ), $root ) ) {
            return wp_normalize_path( $dir );
        }

        $hint = trim( (string) $backup_dir_hint );
        if ( '' === $hint ) {
            return new WP_Error( 'backup_not_found', 'The prepared safety backup could not be found.' );
        }

        $hint_dir = realpath( wp_normalize_path( $hint ) );
        if ( false === $hint_dir ) {
            return new WP_Error( 'backup_not_found', 'The prepared safety backup could not be found.' );
        }

        $hint_dir = wp_normalize_path( $hint_dir );
        $expected_suffix = '/stagebridge/backups/' . $backup_id . '/';
        if ( substr( trailingslashit( $hint_dir ), -strlen( $expected_suffix ) ) !== $expected_suffix ) {
            return new WP_Error( 'backup_not_found', 'The prepared safety backup could not be found.' );
        }

        $manifest = wp_json_file_decode( trailingslashit( $hint_dir ) . 'manifest.json', array( 'associative' => true ) );
        if ( ! is_array( $manifest ) || (string) ( $manifest['id'] ?? '' ) !== $backup_id ) {
            return new WP_Error( 'backup_not_found', 'The prepared safety backup could not be found.' );
        }

        return $hint_dir;
    }

    /**
     * Single-request backup used by WP-Cron. Interactive file backups should
     * still use backup_init()/backup_chunk()/backup_finish().
     */
    public function create( $type = 'db', $label = '', $source = 'production', $progress_phase = array() ) {
        global $wpdb;

        $type = in_array( $type, array( 'full', 'files', 'db' ), true ) ? $type : 'db';
        if ( 'db' === $type ) {
            return $this->create_db_only( $label, $source );
        }

        $timestamp  = gmdate( 'Ymd-His' );
        $backup_id  = $this->unique_backup_id( $source . '-' . $type . '-' . $timestamp );
        $backup_dir = $this->get_backup_dir() . '/' . $backup_id;
        wp_mkdir_p( $backup_dir );

        $source_dir = $this->get_source_dir( $source );
        $db_prefix  = $this->get_source_prefix( $source );

        StageBridge_Progress::start( 'backup', 0, $progress_phase );
        StageBridge_Progress::log( "Backup started: {$backup_id}", 'info', 'backup' );
        $this->fs->configure_large_file_policy( false );

        $manifest = array(
            'id'         => $backup_id,
            'type'       => $type,
            'source'     => $source,
            'source_url' => $this->get_source_url( $source ),
            'source_path'=> untrailingslashit( wp_normalize_path( $source_dir ) ),
            'db_prefix'  => $db_prefix,
            'label'      => $label ?: ucfirst( $source ) . ' ' . ucfirst( $type ) . ' Backup',
            'created_at' => current_time( 'mysql' ),
            'files'      => array(),
            'size'       => 0,
        );

        $result = $this->create_multipart_archive(
            $source_dir,
            $backup_dir,
            $this->fs->prepare_excludes( $source_dir, (array) get_option( 'stagebridge_excludes', array() ) ),
            function( $done, $total ) {
                $pct = $total > 0 ? min( 80, (int) round( ( $done / $total ) * 75 ) + 5 ) : 5;
                StageBridge_Progress::update( "Compressing files: {$done} / {$total}", $pct, 100 );
            }
        );
        if ( is_wp_error( $result ) ) {
            StageBridge_Progress::fail( $result->get_error_message() );
            return $result;
        }
        $large_files = $this->fs->get_skipped_large_files();
        $manifest['large_files_omitted'] = $large_files;
        if ( ! empty( $large_files['count'] ) ) {
            StageBridge_Progress::log(
                (int) $large_files['count'] . ' large file(s) omitted from scheduled backup by default (' . $this->fs->format_size( (int) $large_files['size'] ) . ').',
                'warning',
                'backup'
            );
        }
        $manifest['file_archive_format'] = 'multipart-zip-v1';
        $manifest['file_archive_parts']  = array_values( (array) ( $result['parts'] ?? array() ) );
        $manifest['files'] = array_merge( $manifest['files'], $manifest['file_archive_parts'] );

        if ( 'full' === $type ) {
            StageBridge_Progress::update( 'Exporting database...', 85, 100 );
            $sql_path = $backup_dir . '/database.sql';
            $selected_tables = $this->db->get_default_backup_tables( $db_prefix, false );
            $manifest['large_tables_omitted'] = $this->db->get_large_table_omissions( $db_prefix, $selected_tables );
            $result   = $this->db->export_to_sql( $db_prefix, $sql_path, $selected_tables );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }
            $manifest['files'] = array_merge( $manifest['files'], array_values( array_map( 'strval', (array) ( $result['files'] ?? array() ) ) ) );
            $manifest['size'] += (int) ( $result['size'] ?? 0 );
        }

        $manifest['size'] += (int) ( $result['size'] ?? 0 );
        $manifest = $this->finalize_manifest_size( $backup_dir, $manifest );
        $manifest = $this->add_backup_checksums( $backup_dir, $manifest );
        $manifest = $this->finalize_manifest_size( $backup_dir, $manifest );
        if ( ! stagebridge_write_local_file( $backup_dir . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) ) ) {
            return new WP_Error( 'manifest_write_failed', 'Could not write backup manifest.' );
        }

        $size_fmt = $this->fs->format_size( $manifest['size'] );
        StageBridge_Progress::complete( "Backup complete: {$backup_id} ({$size_fmt})" );

        $this->prune_auto_backups();
        $this->maybe_notify( 'Backup Created', "Backup '{$manifest['label']}' ({$size_fmt}) created successfully." );

        return $manifest;
    }

    private function get_chunk_size( $batch_size = 0 ) {
        $default    = (int) get_option( 'stagebridge_file_batch_size', self::CHUNK_SIZE );
        $batch_size = $batch_size > 0 ? (int) $batch_size : $default;
        return max( 25, min( 5000, $batch_size ) );
    }

    private function get_archive_part_size() {
        $bytes = (int) apply_filters( 'stagebridge_backup_archive_part_bytes', self::DEFAULT_ARCHIVE_PART_BYTES );
        return max( 32 * MB_IN_BYTES, min( 2 * GB_IN_BYTES, $bytes ) );
    }

    private function get_archive_part_name( $part_number ) {
        return sprintf( 'files-%05d.zip', max( 1, (int) $part_number ) );
    }

    private function get_archive_part_path( $backup_dir, $part_number ) {
        return trailingslashit( $backup_dir ) . $this->get_archive_part_name( $part_number );
    }

    private function open_backup_archive_part( $path ) {
        $archive = new ZipArchive();
        $mode    = file_exists( $path ) ? ZipArchive::CREATE : ZipArchive::CREATE | ZipArchive::OVERWRITE;
        $result  = $archive->open( $path, $mode );
        if ( true !== $result ) {
            return new WP_Error( 'zip_open', 'Cannot open backup ZIP part for writing. Error code: ' . $result );
        }
        return $archive;
    }

    private function register_archive_part( &$job, $path ) {
        if ( ! file_exists( $path ) ) {
            return;
        }
        $name = sanitize_file_name( basename( $path ) );
        if ( '' === $name ) {
            return;
        }
        $parts = array_values( array_unique( array_merge( (array) ( $job['archive_parts'] ?? array() ), array( $name ) ) ) );
        natsort( $parts );
        $job['archive_parts'] = array_values( $parts );
    }

    private function get_archive_parts_size( $backup_dir, $parts ) {
        $size = 0;
        foreach ( (array) $parts as $part ) {
            $size += stagebridge_local_file_size( trailingslashit( $backup_dir ) . sanitize_file_name( (string) $part ) );
        }
        return $size;
    }

    private function get_backup_request_byte_limit( $job ) {
        $bytes = (int) ( $job['request_bytes'] ?? self::DEFAULT_REQUEST_BYTES );
        $bytes = (int) apply_filters( 'stagebridge_backup_request_byte_limit', $bytes, $job );
        return max( self::MIN_REQUEST_BYTES, min( self::MAX_REQUEST_BYTES, $bytes ) );
    }

    private function calculate_next_backup_request_bytes( $bytes, $elapsed, $previous_limit ) {
        $bytes          = max( 0, (int) $bytes );
        $elapsed        = max( 0.001, (float) $elapsed );
        $previous_limit = max( self::MIN_REQUEST_BYTES, (int) $previous_limit );
        if ( 0 === $bytes ) {
            return max( self::MIN_REQUEST_BYTES, (int) floor( $previous_limit * 0.75 ) );
        }

        $observed_per_second = $bytes / $elapsed;
        $target              = (int) round( $observed_per_second * 6.0 );
        $smoothed            = (int) round( ( $previous_limit * 0.4 ) + ( $target * 0.6 ) );
        return max( self::MIN_REQUEST_BYTES, min( self::MAX_REQUEST_BYTES, $smoothed ) );
    }

    private function should_store_without_compression( $relative_path ) {
        $extension = strtolower( (string) pathinfo( $relative_path, PATHINFO_EXTENSION ) );
        return in_array(
            $extension,
            array(
                '7z', 'avif', 'bz2', 'flac', 'gif', 'gz', 'heic', 'heif', 'jpeg', 'jpg',
                'm4a', 'm4v', 'mkv', 'mov', 'mp3', 'mp4', 'ogg', 'ogv', 'pdf', 'png',
                'rar', 'tgz', 'webm', 'webp', 'woff', 'woff2', 'xz', 'zip',
            ),
            true
        );
    }

    private function create_multipart_archive( $source_dir, $backup_dir, $excludes, $progress_callback = null ) {
        $files = $this->fs->build_file_list( $source_dir, $excludes );
        if ( is_wp_error( $files ) ) {
            return $files;
        }

        $source_real = realpath( rtrim( $source_dir, '/\\' ) );
        if ( false === $source_real ) {
            return new WP_Error( 'source_missing', 'Backup source not found or unreadable.' );
        }

        $part_limit  = $this->get_archive_part_size();
        $part_number = 1;
        $part_bytes  = 0;
        $parts       = array();
        $total       = count( $files );
        $done        = 0;
        $archive     = null;
        $archive_path = '';

        foreach ( $files as $real_path ) {
            $resolved_path = realpath( $real_path );
            if ( false === $resolved_path || ! is_file( $resolved_path ) ) {
                $done++;
                continue;
            }
            $real_path = $resolved_path;

            $file_size = max( 0, (int) stagebridge_local_file_size( $real_path ) );
            if ( $archive instanceof ZipArchive && $part_bytes > 0 && $part_bytes + $file_size > $part_limit ) {
                if ( ! $archive->close() ) {
                    return new WP_Error( 'zip_close', 'Could not finalise scheduled backup archive part.' );
                }
                $parts[] = basename( $archive_path );
                $archive = null;
                $part_number++;
                $part_bytes = 0;
            }

            if ( ! ( $archive instanceof ZipArchive ) ) {
                $archive_path = $this->get_archive_part_path( $backup_dir, $part_number );
                $archive      = $this->open_backup_archive_part( $archive_path );
                if ( is_wp_error( $archive ) ) {
                    return $archive;
                }
            }

            $relative = str_replace( '\\', '/', substr( $real_path, strlen( $source_real ) + 1 ) );
            if ( ! $archive->addFile( $real_path, $relative ) ) {
                $archive->close();
                return new WP_Error( 'backup_zip_write_failed', 'Could not add file to scheduled backup: ' . $relative );
            }
            if ( $this->should_store_without_compression( $relative ) ) {
                if ( method_exists( $archive, 'setCompressionIndex' ) ) {
                    $archive->setCompressionIndex( max( 0, $archive->numFiles - 1 ), ZipArchive::CM_STORE );
                } elseif ( method_exists( $archive, 'setCompressionName' ) ) {
                    $archive->setCompressionName( $relative, ZipArchive::CM_STORE );
                }
            }
            if ( method_exists( $archive, 'setMtimeName' ) ) {
                $archive->setMtimeName( $relative, (int) filemtime( $real_path ) );
            }

            $part_bytes += $file_size;
            $done++;
            if ( is_callable( $progress_callback ) && ( 0 === $done % 100 || $done === $total ) ) {
                call_user_func( $progress_callback, $done, $total );
            }
        }

        if ( $archive instanceof ZipArchive ) {
            if ( ! $archive->close() ) {
                return new WP_Error( 'zip_close', 'Could not finalise scheduled backup archive part.' );
            }
            $parts[] = basename( $archive_path );
        }

        $parts = array_values( array_unique( array_map( 'sanitize_file_name', $parts ) ) );
        return array(
            'parts' => $parts,
            'size'  => $this->get_archive_parts_size( $backup_dir, $parts ),
        );
    }

    private function unique_backup_id( $base_id ) {
        $base_id = sanitize_file_name( (string) $base_id );
        $candidate = $base_id;
        $counter = 2;
        while ( is_dir( trailingslashit( $this->get_backup_dir() ) . $candidate ) && $counter < 1000 ) {
            $candidate = $base_id . '-' . $counter;
            $counter++;
        }
        return $candidate;
    }

    private function normalize_db_chunk_size( $batch_size = 0 ) {
        $batch_size = $batch_size > 0 ? (int) $batch_size : self::DB_CHUNK_SIZE;
        return max( 25, min( 5000, $batch_size ) );
    }

    private function job_needs_db_export( $job ) {
        return ! empty( $job['needs_db'] ) && ! ( is_array( $job['selected_tables'] ?? null ) && empty( $job['selected_tables'] ) );
    }

    private function get_backup_phase_labels( $job ) {
        $labels = array();
        if ( ! empty( $job['needs_files'] ) ) {
            $labels[] = 'Scanning files';
            $labels[] = 'Compressing files';
        }
        if ( $this->job_needs_db_export( $job ) ) {
            $labels[] = 'Exporting database';
        }
        $labels[] = 'Writing manifest';
        $labels[] = 'Final cleanup';
        return $labels;
    }

    private function get_backup_phase_position( $job, $stage ) {
        $label = '';
        switch ( (string) $stage ) {
            case 'db':
                $label = 'Exporting database';
                break;
            case 'manifest':
                $label = 'Writing manifest';
                break;
            case 'cleanup':
            case 'done':
                $label = 'Final cleanup';
                break;
        }

        $labels = $this->get_backup_phase_labels( $job );
        $index  = array_search( $label, $labels, true );
        return false === $index ? max( 1, count( $labels ) ) : ( (int) $index + 1 );
    }

    private function get_backup_finish_progress_percent( $job, $stage, $progress = 1 ) {
        $progress = max( 0, min( 1, (float) $progress ) );
        $has_files = ! empty( $job['needs_files'] );
        $has_db    = $this->job_needs_db_export( $job );

        switch ( (string) $stage ) {
            case 'db':
                $start = $has_files ? 93 : 8;
                $end   = $has_files ? 98 : 96;
                return $start + (int) round( ( $end - $start ) * $progress );
            case 'manifest':
                if ( $has_files && $has_db ) {
                    return 99;
                }
                return $has_files ? 97 : 98;
            case 'cleanup':
                return 99;
            case 'done':
                return 100;
        }

        return $has_files ? 95 : 50;
    }

    private function build_backup_finish_response( $job, $done, $stage, $progress_percent, $progress_label, $phase_percent, $log_message = '', $manifest = array() ) {
        $response_manifest = is_array( $manifest ) ? $manifest : array();
        if ( ! empty( $job['backup_dir'] ) && ! empty( $response_manifest['id'] ) ) {
            $response_manifest['backup_dir'] = wp_normalize_path( (string) $job['backup_dir'] );
        }

        return array(
            'done'             => (bool) $done,
            'stage'            => (string) $stage,
            'phase'            => array(
                'current' => $this->get_backup_phase_position( $job, $stage ),
                'total'   => count( $this->get_backup_phase_labels( $job ) ),
                'label'   => $this->get_backup_phase_labels( $job )[ max( 0, $this->get_backup_phase_position( $job, $stage ) - 1 ) ] ?? '',
                'labels'  => $this->get_backup_phase_labels( $job ),
                'percent' => (int) $phase_percent,
            ),
            'progress_percent' => (int) $progress_percent,
            'progress_label'   => (string) $progress_label,
            'phase_percent'    => (int) $phase_percent,
            'log_message'      => (string) $log_message,
            'manifest'         => $response_manifest,
        );
    }

    private function write_backup_manifest( $job ) {
        $manifest = array(
            'id'         => $job['backup_id'],
            'type'       => $job['type'],
            'source'     => $job['source'],
            'source_url' => $this->get_source_url( $job['source'] ),
            'source_path'=> untrailingslashit( wp_normalize_path( $this->get_source_dir( $job['source'] ) ) ),
            'db_prefix'  => $this->get_source_prefix( $job['source'] ),
            'label'      => $job['label'],
            'created_at' => $job['created_at'],
            'files'      => $this->get_backup_manifest_files( $job ),
            'file_archive_format' => 'multipart-zip-v1',
            'file_archive_parts'  => array_values( (array) ( $job['archive_parts'] ?? array() ) ),
            'size'       => (int) ( $job['files_size'] ?? 0 ) + (int) ( $job['db_size'] ?? 0 ),
            'large_files_omitted' => (array) ( $job['large_files_omitted'] ?? array() ),
            'large_tables_omitted' => (array) ( $job['large_tables_omitted'] ?? array() ),
            'include_large_tables' => ! empty( $job['include_large_tables'] ),
            'database_table_suffixes' => $this->get_manifest_database_table_suffixes( $job ),
        );

        $manifest = $this->finalize_manifest_size( $job['backup_dir'], $manifest );
        $manifest = $this->add_backup_checksums( $job['backup_dir'], $manifest );
        $manifest = $this->finalize_manifest_size( $job['backup_dir'], $manifest );
        $manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT );
        if ( ! stagebridge_write_local_file( trailingslashit( $job['backup_dir'] ) . 'manifest.json', $manifest_json ) ) {
            return new WP_Error( 'manifest_write_failed', 'Could not write backup manifest.' );
        }

        return $manifest;
    }

    private function finalize_manifest_size( $backup_dir, $manifest ) {
        $manifest_path = trailingslashit( $backup_dir ) . 'manifest.json';
        $base_size     = 0;
        foreach ( $this->get_backup_manifest_files_from_manifest( $manifest ) as $file_name ) {
            $base_size += stagebridge_local_file_size( trailingslashit( $backup_dir ) . $file_name );
        }

        $manifest['size'] = $base_size;
        for ( $i = 0; $i < 3; $i++ ) {
            $manifest_json   = wp_json_encode( $manifest, JSON_PRETTY_PRINT );
            $manifest_size   = strlen( (string) $manifest_json );
            $computed_total  = $base_size + $manifest_size;
            if ( (int) $manifest['size'] === $computed_total ) {
                break;
            }
            $manifest['size'] = $computed_total;
        }

        if ( ! empty( $manifest['size'] ) && stagebridge_write_local_file( $manifest_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT ) ) ) {
            $manifest['size'] = $base_size + stagebridge_local_file_size( $manifest_path );
        }

        return $manifest;
    }

    private function add_backup_checksums( $backup_dir, $manifest ) {
        $manifest['checksums'] = array();
        $manifest['file_sizes'] = array();
        foreach ( $this->get_backup_manifest_files_from_manifest( $manifest ) as $file_name ) {
            $path = trailingslashit( $backup_dir ) . $file_name;
            if ( is_file( $path ) && is_readable( $path ) ) {
                $size = stagebridge_local_file_size( $path );
                $manifest['file_sizes'][ $file_name ] = $size;
                if ( $size <= 256 * MB_IN_BYTES ) {
                    $manifest['checksums'][ $file_name ] = hash_file( 'sha256', $path );
                }
            }
        }
        return $manifest;
    }

    private function verify_backup_checksums( $backup_dir, $manifest ) {
        foreach ( (array) ( $manifest['file_sizes'] ?? array() ) as $file_name => $expected_size ) {
            $file_name = basename( (string) $file_name );
            $path = trailingslashit( $backup_dir ) . $file_name;
            if ( ! is_file( $path ) || stagebridge_local_file_size( $path ) !== (int) $expected_size ) {
                return new WP_Error( 'backup_integrity_size', 'The backup is incomplete or changed: ' . $file_name );
            }
        }
        if ( empty( $manifest['checksums'] ) || ! is_array( $manifest['checksums'] ) ) {
            return true;
        }
        foreach ( $manifest['checksums'] as $file_name => $expected ) {
            $file_name = basename( (string) $file_name );
            $path = trailingslashit( $backup_dir ) . $file_name;
            if ( ! is_file( $path ) || ! is_readable( $path ) ) {
                return new WP_Error( 'backup_integrity_missing', 'The backup is incomplete. Missing file: ' . $file_name );
            }
            $actual = hash_file( 'sha256', $path );
            if ( ! is_string( $actual ) || ! hash_equals( (string) $expected, $actual ) ) {
                return new WP_Error( 'backup_integrity_failed', 'The backup failed its integrity check: ' . $file_name );
            }
        }
        return true;
    }

    private function get_backup_manifest_files( $job ) {
        $files = array();
        if ( ! empty( $job['needs_files'] ) ) {
            foreach ( (array) ( $job['archive_parts'] ?? array() ) as $part ) {
                $part = sanitize_file_name( (string) $part );
                if ( '' !== $part && file_exists( trailingslashit( $job['backup_dir'] ) . $part ) ) {
                    $files[] = $part;
                }
            }
            if ( empty( $files ) && ! empty( $job['zip_path'] ) && file_exists( $job['zip_path'] ) ) {
                $files[] = sanitize_file_name( basename( $job['zip_path'] ) );
            }
        }

        foreach ( (array) ( $job['db_files'] ?? array() ) as $file_name ) {
            $file_name = sanitize_file_name( (string) $file_name );
            if ( '' !== $file_name ) {
                $files[] = $file_name;
            }
        }

        return array_values( array_unique( $files ) );
    }

    private function get_backup_archive_files( $backup_dir, $manifest ) {
        $files = array();
        foreach ( $this->get_backup_manifest_files_from_manifest( $manifest ) as $file_name ) {
            if ( 'files.zip' !== $file_name && ! preg_match( '/^files-\d{5}\.zip$/', $file_name ) ) {
                continue;
            }
            $path = trailingslashit( $backup_dir ) . $file_name;
            if ( is_file( $path ) ) {
                $files[] = $path;
            }
        }

        if ( empty( $files ) && is_file( trailingslashit( $backup_dir ) . 'files.zip' ) ) {
            $files[] = trailingslashit( $backup_dir ) . 'files.zip';
        }

        natsort( $files );
        return array_values( $files );
    }

    private function get_backup_manifest_files_from_manifest( $manifest ) {
        $files = array();
        foreach ( (array) ( $manifest['files'] ?? array() ) as $file_name ) {
            $file_name = sanitize_file_name( (string) $file_name );
            if ( '' !== $file_name ) {
                $files[] = $file_name;
            }
        }
        return array_values( array_unique( $files ) );
    }

    private function get_backup_database_files( $backup_dir, $manifest ) {
        $files = array();
        foreach ( $this->get_backup_manifest_files_from_manifest( $manifest ) as $file_name ) {
            if (
                in_array( $file_name, array( 'database.sql', 'database-checkpoint.sql' ), true ) ||
                preg_match( '/^database(?:-checkpoint)?-\d+\.sql$/', $file_name )
            ) {
                $path = trailingslashit( $backup_dir ) . $file_name;
                if ( file_exists( $path ) ) {
                    $files[] = $path;
                }
            }
        }

        natsort( $files );
        return array_values( $files );
    }

    // ================================================================
    // List / Delete / Restore
    // ================================================================

    public function list_backups() {
        $base    = $this->get_backup_dir();
        $backups = array();
        foreach ( (array) glob( $base . '/*/manifest.json' ) as $mf ) {
            $data = wp_json_file_decode( $mf, array( 'associative' => true ) );
            if ( $data ) {
                $data['path']           = dirname( $mf );
                $data['size_formatted'] = $this->fs->format_size( $data['size'] ?? 0 );
                $backups[]              = $data;
            }
        }
        usort( $backups, function( $a, $b ) { return strcmp( $b['created_at'], $a['created_at'] ); } );
        return $backups;
    }

    public function delete( $backup_id ) {
        $dir = $this->get_backup_dir() . '/' . sanitize_file_name( $backup_id );
        if ( ! is_dir( $dir ) ) {
            return new WP_Error( 'not_found', 'Backup not found: ' . $backup_id );
        }
        return $this->fs->delete_directory( $dir );
    }

    public function restore_preflight( $backup_id ) {
        $backup_id  = sanitize_file_name( $backup_id );
        $dir        = $this->get_backup_dir() . '/' . $backup_id;
        $manifest_f = $dir . '/manifest.json';
        if ( ! file_exists( $manifest_f ) ) {
            return new WP_Error( 'not_found', 'Backup not found: ' . $backup_id );
        }

        $manifest = wp_json_file_decode( $manifest_f, array( 'associative' => true ) );
        if ( ! is_array( $manifest ) ) {
            return new WP_Error( 'corrupt', 'Corrupt backup manifest.' );
        }

        $source = sanitize_key( (string) ( $manifest['source'] ?? 'production' ) );
        $source = in_array( $source, array( 'production', 'staging' ), true ) ? $source : 'production';
        $archive_files = $this->get_backup_archive_files( $dir, $manifest );
        $files_dir     = $dir . '/files';
        $sql_files     = array_values( $this->get_backup_database_files( $dir, $manifest ) );
        $has_files     = ! empty( $archive_files ) || is_dir( $files_dir );
        $has_db    = ! empty( $sql_files );
        $phase     = $this->get_restore_phase_plan( $has_files, $has_db );

        return array(
            'backup_id'      => $backup_id,
            'label'          => sanitize_text_field( (string) ( $manifest['label'] ?? $backup_id ) ),
            'type'           => sanitize_key( (string) ( $manifest['type'] ?? 'full' ) ),
            'source'         => $source,
            'source_label'   => ucfirst( $source ),
            'created_at'     => sanitize_text_field( (string) ( $manifest['created_at'] ?? '' ) ),
            'size'           => (int) ( $manifest['size'] ?? 0 ),
            'size_formatted' => $this->fs->format_size( (int) ( $manifest['size'] ?? 0 ) ),
            'has_files'      => $has_files,
            'has_database'   => $has_db,
            'phase_labels'   => $phase['labels'],
        );
    }

    public function restore_init( $backup_id, $pre_restore_backup_id = '' ) {
        $dir        = $this->get_backup_dir() . '/' . sanitize_file_name( $backup_id );
        $manifest_f = $dir . '/manifest.json';
        if ( ! file_exists( $manifest_f ) ) {
            return new WP_Error( 'not_found', 'Backup not found: ' . $backup_id );
        }
        $manifest = wp_json_file_decode( $manifest_f, array( 'associative' => true ) );
        if ( ! is_array( $manifest ) ) {
            return new WP_Error( 'corrupt', 'Corrupt backup manifest.' );
        }
        $integrity = $this->verify_backup_checksums( $dir, $manifest );
        if ( is_wp_error( $integrity ) ) {
            return $integrity;
        }

        $source = sanitize_key( (string) ( $manifest['source'] ?? 'production' ) );
        $source = in_array( $source, array( 'production', 'staging' ), true ) ? $source : 'production';
        $pre_restore_backup_id = sanitize_file_name( (string) $pre_restore_backup_id );
        $dest   = $this->get_source_dir( $source );
        $archive_files = $this->get_backup_archive_files( $dir, $manifest );
        $files_dir     = $dir . '/files';
        $sql_files     = array_values( $this->get_backup_database_files( $dir, $manifest ) );
        $job_id = 'stagebridge_restore_' . wp_generate_password( 12, false );
        $operation_lock = new StageBridge_Operation_Lock();
        $operation_result = $operation_lock->acquire( 'restore_' . $source, $job_id );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }
        $file_mode  = ! empty( $archive_files ) ? 'zip' : ( is_dir( $files_dir ) ? 'directory' : 'none' );
        $file_total = 0;
        $archive_counts = array();
        $file_list_path = '';
        if ( 'zip' === $file_mode ) {
            foreach ( $archive_files as $archive_path ) {
                $archive = new ZipArchive();
                if ( true !== $archive->open( $archive_path ) ) {
                    $operation_lock->release( $job_id );
                    return new WP_Error( 'zip_open', 'Cannot open backup archive part: ' . basename( $archive_path ) );
                }
                $part_total = (int) $archive->numFiles;
                $archive_counts[] = $part_total;
                $file_total += $part_total;
                $archive->close();
            }
        } elseif ( 'directory' === $file_mode ) {
            $file_list = $this->fs->build_file_list( $files_dir, array() );
            if ( is_wp_error( $file_list ) ) {
                $operation_lock->release( $job_id );
                return $file_list;
            }
            $file_total = count( $file_list );
            $file_list_path = $this->fs->write_file_list( $file_list, $job_id . '_restore' );
            if ( is_wp_error( $file_list_path ) ) {
                $operation_lock->release( $job_id );
                return $file_list_path;
            }
        }

        $phase = $this->get_restore_phase_plan( 'none' !== $file_mode, ! empty( $sql_files ) );
        $job = array(
            'job_id'       => $job_id,
            'backup_id'    => sanitize_file_name( $backup_id ),
            'backup_dir'   => $dir,
            'manifest'     => $manifest,
            'source'       => $source,
            'dest'         => $dest,
            'file_mode'    => $file_mode,
            'zip_path'     => $archive_files[0] ?? '',
            'archive_files'=> $archive_files,
            'archive_counts'=> $archive_counts,
            'archive_index'=> 0,
            'archive_offset'=> 0,
            'files_dir'    => $files_dir,
            'file_list_path'=> $file_list_path,
            'file_offset'  => 0,
            'file_total'   => $file_total,
            'sql_files'    => $sql_files,
            'sql_index'    => 0,
            'import_state' => array( 'prepared_tables' => array() ),
            'current_user_access' => $this->capture_restore_user_access( $this->get_source_prefix( $source ) ),
            'pre_restore_backup_id' => $pre_restore_backup_id,
            'phase'        => $phase,
            'stage'        => 'none' !== $file_mode ? 'files' : ( ! empty( $sql_files ) ? 'db' : 'normalize' ),
            'created_at'   => time(),
        );
        $saved = $this->save_restore_job( $job );
        if ( is_wp_error( $saved ) ) {
            $operation_lock->release( $job_id );
            return $saved;
        }

        StageBridge_Progress::start( 'restore', 0, array(
            'current' => 1,
            'total'   => $phase['total'],
            'label'   => $phase['labels'][0] ?? 'Restoring backup',
            'labels'  => $phase['labels'],
        ) );
        if ( '' !== $pre_restore_backup_id ) {
            StageBridge_Progress::log( 'Pre-restore safety backup completed: ' . $pre_restore_backup_id, 'info', 'restore' );
        } else {
            StageBridge_Progress::log( 'Pre-restore safety backup skipped by user choice.', 'warning', 'restore' );
        }
        StageBridge_Progress::log( 'Restore job prepared: ' . sanitize_file_name( $backup_id ), 'info', 'restore' );

        return array(
            'job_id'       => $job_id,
            'phase_labels' => $phase['labels'],
            'file_total'   => $file_total,
            'sql_total'    => count( $sql_files ),
        );
    }

    public function restore_step( $job_id, $batch_size = 0 ) {
        $job = $this->load_restore_job( $job_id );
        if ( empty( $job ) || empty( $job['job_id'] ) ) {
            return new WP_Error( 'restore_job_missing', 'Restore job not found or expired.' );
        }
        $operation_lock = new StageBridge_Operation_Lock();
        $heartbeat = $operation_lock->heartbeat( $job['job_id'] );
        if ( is_wp_error( $heartbeat ) ) {
            return $heartbeat;
        }
        ignore_user_abort( true );
        $phase = $job['phase'];
        if ( 'files' === $job['stage'] ) {
            StageBridge_Progress::phase( $phase['positions']['files'], $phase['total'], 'Restoring files', $phase['labels'] );
            $limit = max( 10, min( 1000, (int) $batch_size ?: 100 ) );
            $result = 'zip' === $job['file_mode']
                ? $this->restore_zip_chunk( $job, $limit )
                : $this->restore_directory_chunk( $job, $limit );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }
            $file_pct = $job['file_total'] > 0 ? min( 100, (int) round( $job['file_offset'] / $job['file_total'] * 100 ) ) : 100;
            StageBridge_Progress::update( 'Restoring files: ' . $job['file_offset'] . ' / ' . $job['file_total'], 10, 100, $file_pct );
            if ( $job['file_offset'] >= $job['file_total'] ) {
                $job['stage'] = ! empty( $job['sql_files'] ) ? 'db' : 'normalize';
                StageBridge_Progress::log( 'Files restored.', 'info', 'restore' );
            }
            $saved = $this->save_restore_job( $job );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
            return array( 'finished' => false, 'stage' => $job['stage'], 'progress' => StageBridge_Progress::get_for_response() );
        }

        if ( 'db' === $job['stage'] ) {
            StageBridge_Progress::phase( $phase['positions']['db'], $phase['total'], 'Restoring database', $phase['labels'] );
            $sql = $job['sql_files'][ (int) $job['sql_index'] ] ?? '';
            if ( $sql ) {
                $import_state = $job['import_state'];
                $result = $this->db->import_sql( $sql, $import_state );
                if ( is_wp_error( $result ) ) {
                    StageBridge_Progress::fail( $result->get_error_message() );
                    return $result;
                }
                $job['import_state'] = $import_state;
                $job['sql_index']++;
                $access_restore = $this->restore_restore_user_access( $job['current_user_access'] ?? array(), $this->get_source_prefix( $job['source'] ) );
                if ( is_wp_error( $access_restore ) ) {
                    StageBridge_Progress::fail( $access_restore->get_error_message() );
                    return $access_restore;
                }
            }
            $db_total = max( 1, count( $job['sql_files'] ) );
            $db_pct   = min( 100, (int) round( $job['sql_index'] / $db_total * 100 ) );
            StageBridge_Progress::update( 'Restoring database part ' . $job['sql_index'] . ' / ' . $db_total, 70, 100, $db_pct );
            if ( $job['sql_index'] >= count( $job['sql_files'] ) ) {
                $job['stage'] = 'normalize';
                wp_cache_flush();
                StageBridge_Progress::log( 'Database restored.', 'info', 'restore' );
            }
            $saved = $this->save_restore_job( $job );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
            return array( 'finished' => false, 'stage' => $job['stage'], 'progress' => StageBridge_Progress::get_for_response() );
        }

        if ( 'normalize' === $job['stage'] ) {
            StageBridge_Progress::phase( $phase['positions']['normalize'], $phase['total'], 'Normalizing site data', $phase['labels'] );
            $normalize = $this->normalize_restored_environment_step( $job, $batch_size );
            if ( is_wp_error( $normalize ) ) {
                StageBridge_Progress::fail( $normalize->get_error_message() );
                return $normalize;
            }
            if ( ! empty( $normalize['done'] ) ) {
                $access_restore = $this->restore_restore_user_access( $job['current_user_access'] ?? array(), $this->get_source_prefix( $job['source'] ) );
                if ( is_wp_error( $access_restore ) ) {
                    StageBridge_Progress::fail( $access_restore->get_error_message() );
                    return $access_restore;
                }
                $job['stage'] = 'finish';
            }
            $saved = $this->save_restore_job( $job );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
            return array( 'finished' => false, 'stage' => $job['stage'], 'progress' => StageBridge_Progress::get_for_response() );
        }

        StageBridge_Progress::phase( $phase['positions']['finish'], $phase['total'], 'Finishing restore', $phase['labels'] );
        $plugin_restore = $this->restore_deferred_stagebridge_files( $job );
        if ( is_wp_error( $plugin_restore ) ) {
            StageBridge_Progress::fail( $plugin_restore->get_error_message() );
            return $plugin_restore;
        }
        StageBridge_Progress::complete( 'Restore complete.' );
        $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
        $operation_lock->release( $job['job_id'] );
        $this->delete_restore_job( $job['job_id'] );
        $this->maybe_notify( 'Restore Complete', "Backup '{$job['backup_id']}' restored." );
        return array( 'finished' => true, 'stage' => 'complete', 'progress' => StageBridge_Progress::get_for_response() );
    }

    public function restore_abort( $job_id ) {
        $job = $this->load_restore_job( $job_id );
        if ( empty( $job ) || empty( $job['job_id'] ) ) {
            return true;
        }
        $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
        $operation_lock = new StageBridge_Operation_Lock();
        $operation_lock->release( $job['job_id'] );
        $this->delete_restore_job( $job['job_id'] );
        return true;
    }

    private function restore_job_path( $job_id ) {
        $dir = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . 'uploads/stagebridge/jobs';
        wp_mkdir_p( $dir );
        if ( ! file_exists( trailingslashit( $dir ) . 'index.php' ) ) {
            stagebridge_write_local_file( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        }
        if ( ! file_exists( trailingslashit( $dir ) . '.htaccess' ) ) {
            stagebridge_write_local_file( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );
        }
        return trailingslashit( $dir ) . sanitize_key( $job_id ) . '.php';
    }

    private function save_restore_job( $job ) {
        $path = $this->restore_job_path( $job['job_id'] ?? '' );
        $payload = "<?php exit; ?>\n" . wp_json_encode( $job );
        return stagebridge_write_local_file_atomic( $path, $payload )
            ? true
            : new WP_Error( 'restore_job_write_failed', 'Could not save the restore checkpoint.' );
    }

    private function load_restore_job( $job_id ) {
        $path = $this->restore_job_path( $job_id );
        if ( ! file_exists( $path ) ) {
            return array();
        }
        $contents = stagebridge_read_local_file( $path );
        $newline  = strpos( $contents, "\n" );
        if ( false === $newline || '<?php exit; ?>' !== trim( substr( $contents, 0, $newline ) ) ) {
            return array();
        }
        $job = json_decode( substr( $contents, $newline + 1 ), true );
        return is_array( $job ) ? $job : array();
    }

    private function delete_restore_job( $job_id ) {
        $path = $this->restore_job_path( $job_id );
        if ( file_exists( $path ) ) {
            wp_delete_file( $path );
        }
    }

    private function capture_restore_user_access( $prefix ) {
        global $wpdb;

        $user_id = get_current_user_id();
        $users   = stagebridge_sql_identifier( $prefix . 'users' );
        $meta    = stagebridge_sql_identifier( $prefix . 'usermeta' );
        if ( ! $user_id || '' === $users || '' === $meta ) {
            return array();
        }
        return array(
            'user_id' => $user_id,
            'user'    => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $users, $user_id ), ARRAY_A ),
            'meta'    => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d', $meta, $user_id ), ARRAY_A ),
        );
    }

    private function restore_restore_user_access( $access, $prefix ) {
        global $wpdb;

        if ( empty( $access['user_id'] ) || empty( $access['user'] ) ) {
            return true;
        }
        $user_id = (int) $access['user_id'];
        $users   = $prefix . 'users';
        $meta    = $prefix . 'usermeta';
        if ( false === $wpdb->replace( $users, (array) $access['user'] ) ) {
            return new WP_Error( 'restore_admin_user_failed', 'The restore could not preserve the initiating administrator account.' );
        }
        if ( false === $wpdb->delete( $meta, array( 'user_id' => $user_id ) ) ) {
            return new WP_Error( 'restore_admin_meta_failed', 'The restore could not preserve the initiating administrator permissions.' );
        }
        foreach ( (array) ( $access['meta'] ?? array() ) as $row ) {
            unset( $row['umeta_id'] );
            $row['user_id'] = $user_id;
            if ( false === $wpdb->insert( $meta, $row ) ) {
                return new WP_Error( 'restore_admin_meta_failed', 'The restore could not preserve the initiating administrator permissions.' );
            }
        }
        clean_user_cache( $user_id );
        return true;
    }

    private function restore_zip_chunk( &$job, $limit ) {
        $archive_files = array_values( (array) ( $job['archive_files'] ?? array() ) );
        if ( empty( $archive_files ) && ! empty( $job['zip_path'] ) ) {
            $archive_files[] = $job['zip_path'];
        }

        $budget    = new StageBridge_Request_Budget();
        $processed = 0;
        while ( $processed < $limit && (int) $job['file_offset'] < (int) $job['file_total'] ) {
            $archive_index = max( 0, (int) ( $job['archive_index'] ?? 0 ) );
            $archive_path  = $archive_files[ $archive_index ] ?? '';
            if ( '' === $archive_path ) {
                return new WP_Error( 'zip_part_missing', 'A multipart backup archive is missing.' );
            }

            $archive = new ZipArchive();
            if ( true !== $archive->open( $archive_path ) ) {
                return new WP_Error( 'zip_open', 'Cannot open backup archive part: ' . basename( $archive_path ) );
            }

            $part_offset = max( 0, (int) ( $job['archive_offset'] ?? 0 ) );
            $part_total  = (int) $archive->numFiles;
            while ( $part_offset < $part_total && $processed < $limit ) {
                if ( $budget->should_yield( $processed ) ) {
                    $archive->close();
                    return true;
                }

                $name           = (string) $archive->getNameIndex( $part_offset );
                $raw_normalized = wp_normalize_path( $name );
                $normalized     = ltrim( $raw_normalized, '/' );
                $opsys          = 0;
                $attributes     = 0;
                $archive->getExternalAttributesIndex( $part_offset, $opsys, $attributes );
                $unix_mode = ( $attributes >> 16 ) & 0xF000;
                if (
                    '' === $normalized ||
                    0 === strpos( $raw_normalized, '/' ) ||
                    preg_match( '#(^|/)\.\.(/|$)#', $normalized ) ||
                    preg_match( '#^[A-Za-z]:/#', $normalized ) ||
                    0xA000 === $unix_mode
                ) {
                    $archive->close();
                    return new WP_Error( 'unsafe_zip_entry', 'The backup contains an unsafe ZIP path and cannot be restored.' );
                }

                if ( ! $this->is_stagebridge_plugin_relative_path( $normalized ) && ! $archive->extractTo( $job['dest'], array( $name ) ) ) {
                    $archive->close();
                    return new WP_Error( 'zip_extract', 'Could not restore file: ' . $normalized );
                }

                $part_offset++;
                $job['archive_offset'] = $part_offset;
                $job['file_offset']++;
                $processed++;
            }

            $archive->close();
            if ( $part_offset >= $part_total ) {
                $job['archive_index'] = $archive_index + 1;
                $job['archive_offset'] = 0;
            }
        }
        return true;
    }

    private function restore_directory_chunk( &$job, $limit ) {
        $slice = $this->fs->read_file_list_slice( $job['file_list_path'], $job['file_offset'], $limit );
        if ( is_wp_error( $slice ) ) {
            return $slice;
        }
        $source_root = trailingslashit( wp_normalize_path( $job['files_dir'] ) );
        $budget      = new StageBridge_Request_Budget();
        $processed   = 0;
        foreach ( $slice as $source ) {
            if ( $budget->should_yield( $processed ) ) {
                break;
            }
            $real = realpath( $source );
            if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), $source_root ) ) {
                return new WP_Error( 'restore_source_invalid', 'A legacy backup file path is invalid.' );
            }
            $relative = substr( wp_normalize_path( $real ), strlen( $source_root ) );
            if ( $this->is_stagebridge_plugin_relative_path( $relative ) ) {
                $job['file_offset']++;
                $processed++;
                continue;
            }
            $copied = $this->fs->copy_file_preserving_mtime( $real, trailingslashit( $job['dest'] ) . $relative, $job['dest'] );
            if ( true !== $copied ) {
                return is_wp_error( $copied ) ? $copied : new WP_Error( 'restore_copy_failed', 'Could not restore file: ' . $relative );
            }
            $job['file_offset']++;
            $processed++;
        }
        return true;
    }

    private function restore_deferred_stagebridge_files( $job ) {
        unset( $job );
        StageBridge_Progress::log( 'Current StageBridge plugin files preserved during restore.', 'info', 'restore' );
        return true;
    }

    private function is_stagebridge_plugin_relative_path( $relative ) {
        $plugin = trailingslashit( strtolower( $this->stagebridge_plugin_relative_path() ) );
        $relative = strtolower( ltrim( wp_normalize_path( (string) $relative ), '/' ) );
        return 0 === strpos( trailingslashit( $relative ), $plugin );
    }

    private function stagebridge_plugin_relative_path() {
        $root = trailingslashit( wp_normalize_path( stagebridge_site_root_path() ) );
        $plugin = untrailingslashit( wp_normalize_path( STAGEBRIDGE_PLUGIN_DIR ) );
        if ( 0 === strpos( $plugin, $root ) ) {
            return trim( substr( $plugin, strlen( $root ) ), '/' );
        }
        return trailingslashit( stagebridge_content_relative_path() ) . 'plugins/stagebridge';
    }

    public function restore( $backup_id ) {
        $dir        = $this->get_backup_dir() . '/' . sanitize_file_name( $backup_id );
        $manifest_f = $dir . '/manifest.json';
        if ( ! file_exists( $manifest_f ) ) {
            return new WP_Error( 'not_found', 'Backup not found: ' . $backup_id );
        }
        $manifest = wp_json_file_decode( $manifest_f, array( 'associative' => true ) );
        if ( ! $manifest ) {
            return new WP_Error( 'corrupt', 'Corrupt backup manifest.' );
        }
        $integrity = $this->verify_backup_checksums( $dir, $manifest );
        if ( is_wp_error( $integrity ) ) {
            return $integrity;
        }

        $source = isset( $manifest['source'] ) ? sanitize_key( (string) $manifest['source'] ) : 'production';
        if ( ! in_array( $source, array( 'production', 'staging' ), true ) ) {
            $source = 'production';
        }

        $dest          = $this->get_source_dir( $source );
        $files_dir     = $dir . '/files';
        $archive_files = $this->get_backup_archive_files( $dir, $manifest );
        $sql_files     = $this->get_backup_database_files( $dir, $manifest );
        $has_files     = is_dir( $files_dir ) || ! empty( $archive_files );
        $has_db    = ! empty( $sql_files );
        $phase     = $this->get_restore_phase_plan( $has_files, $has_db );
        $restore_owner = 'restore_' . wp_generate_password( 12, false );
        $operation_lock = new StageBridge_Operation_Lock();
        $operation_result = $operation_lock->acquire( 'restore', $restore_owner );
        if ( is_wp_error( $operation_result ) ) {
            return $operation_result;
        }

        ignore_user_abort( true );

        StageBridge_Progress::start( 'restore', 0, array(
            'current' => 1,
            'total'   => $phase['total'],
            'label'   => $phase['labels'][0] ?? 'Restoring backup',
            'labels'  => $phase['labels'],
        ) );
        StageBridge_Progress::log( "Restore started: {$backup_id}", 'info', 'restore' );

        $restore_lock = $this->lock_restore_environment( $dest, $restore_owner );
        if ( is_wp_error( $restore_lock ) ) {
            $operation_lock->release( $restore_owner );
            StageBridge_Progress::fail( $restore_lock->get_error_message() );
            return $restore_lock;
        }
        register_shutdown_function( function() use ( $dest, $restore_owner, $operation_lock ) {
            $this->unlock_restore_environment( $dest, $restore_owner );
            $operation_lock->release( $restore_owner );
        } );
        StageBridge_Progress::log( 'Target environment locked during restore.', 'warning', 'restore' );

        if ( $has_files ) {
            StageBridge_Progress::phase( $phase['positions']['files'], $phase['total'], 'Restoring files', $phase['labels'] );
        }

        if ( is_dir( $files_dir ) ) {
            StageBridge_Progress::update( 'Restoring files...', 10, 100 );
            $r = $this->fs->copy_directory( $files_dir, $dest );
            if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
            StageBridge_Progress::log( 'Files restored.', 'info', 'restore' );
        }

        if ( ! empty( $archive_files ) ) {
            foreach ( $archive_files as $archive_file ) {
                StageBridge_Progress::update( 'Restoring files from ' . basename( $archive_file ) . '...', 10, 100 );
                $r = $this->fs->unzip( $archive_file, $dest );
                if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
            }
            StageBridge_Progress::log( 'Files restored.', 'info', 'restore' );
        }

        $this->refresh_restore_lock( $dest, $restore_owner );
        $operation_lock->heartbeat( $restore_owner );

        if ( $has_db ) {
            StageBridge_Progress::phase( $phase['positions']['db'], $phase['total'], 'Restoring database', $phase['labels'] );
            StageBridge_Progress::update( 'Restoring database...', 70, 100 );
            $progress_snapshot = StageBridge_Progress::get_raw();
            $import_state = array( 'prepared_tables' => array() );
            foreach ( array_values( $sql_files ) as $sql ) {
                $r = $this->db->import_sql( $sql, $import_state );
                if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
                $this->refresh_restore_lock( $dest, $restore_owner );
                $operation_lock->heartbeat( $restore_owner );
            }
            wp_cache_flush();
            StageBridge_Progress::restore_snapshot( $progress_snapshot );
            StageBridge_Progress::update( 'Database restored.', 90, 100, 100 );
            StageBridge_Progress::log( 'Database restored.', 'info', 'restore' );
        }

        StageBridge_Progress::phase( $phase['positions']['normalize'], $phase['total'], 'Normalizing site data', $phase['labels'] );
        $normalize = $this->normalize_restored_environment( $manifest, $source );
        if ( is_wp_error( $normalize ) ) {
            StageBridge_Progress::fail( $normalize->get_error_message() );
            return $normalize;
        }

        StageBridge_Progress::phase( $phase['positions']['finish'], $phase['total'], 'Finishing restore', $phase['labels'] );
        StageBridge_Progress::update( 'Finishing restore...', 99, 100 );
        StageBridge_Progress::complete( 'Restore complete.' );
        $this->maybe_notify( 'Restore Complete', "Backup '{$backup_id}' restored." );
        $this->unlock_restore_environment( $dest, $restore_owner );
        $operation_lock->release( $restore_owner );
        return true;
    }

    // ================================================================
    // Private helpers
    // ================================================================

    private function prune_auto_backups() {
        $keep    = (int) get_option( 'stagebridge_backup_retention', 7 );
        $backups = $this->list_backups();
        $auto    = array_values( array_filter( $backups, function( $b ) {
            return strpos( $b['label'], 'Scheduled' ) !== false;
        } ) );
        foreach ( array_slice( $auto, $keep ) as $old ) {
            $this->delete( $old['id'] );
            StageBridge_Progress::log( 'Pruned old backup: ' . $old['id'], 'info', 'backup' );
        }
    }

    private function lock_restore_environment( $target_dir, $owner ) {
        $target_dir = trailingslashit( wp_normalize_path( $target_dir ) );
        if ( ! is_dir( $target_dir ) || ! wp_is_writable( $target_dir ) ) {
            return new WP_Error( 'restore_lock_failed', 'The restore target could not be locked because its root is not writable.' );
        }

        $lock_file = $target_dir . '.maintenance';
        if ( file_exists( $lock_file ) ) {
            $existing = stagebridge_read_local_file( $lock_file );
            if ( false === strpos( $existing, 'StageBridge restore owner: ' . sanitize_key( $owner ) ) ) {
                return new WP_Error( 'restore_lock_exists', 'The target site is already in maintenance mode. Finish the existing maintenance task and retry the restore.' );
            }
        }

        return $this->refresh_restore_lock( $target_dir, $owner )
            ? true
            : new WP_Error( 'restore_lock_failed', 'Could not create the restore maintenance lock.' );
    }

    private function refresh_restore_lock( $target_dir, $owner ) {
        $lock_file = trailingslashit( wp_normalize_path( $target_dir ) ) . '.maintenance';
        $contents  = "<?php\n";
        $contents .= '$upgrading = ' . time() . ";\n";
        $contents .= "/* StageBridge restore owner: " . sanitize_key( $owner ) . " */\n";
        return stagebridge_write_local_file( $lock_file, $contents, LOCK_EX );
    }

    private function unlock_restore_environment( $target_dir, $owner ) {
        $lock_file = trailingslashit( wp_normalize_path( $target_dir ) ) . '.maintenance';
        if ( ! file_exists( $lock_file ) ) {
            return;
        }

        $contents = stagebridge_read_local_file( $lock_file );
        if ( false !== strpos( $contents, 'StageBridge restore owner: ' . sanitize_key( $owner ) ) ) {
            wp_delete_file( $lock_file );
        }
    }

    private function maybe_notify( $subject, $body ) {
        if ( ! get_option( 'stagebridge_notify_email_enabled', false ) ) return;
        wp_mail( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ), '[StageBridge] ' . $subject, $body );
    }

    private function get_restore_phase_plan( $has_files, $has_db ) {
        $labels    = array();
        $positions = array();

        if ( $has_files ) {
            $positions['files'] = count( $labels ) + 1;
            $labels[] = 'Restoring files';
        }

        if ( $has_db ) {
            $positions['db'] = count( $labels ) + 1;
            $labels[] = 'Restoring database';
        }

        $positions['normalize'] = count( $labels ) + 1;
        $labels[] = 'Normalizing site data';

        $positions['finish'] = count( $labels ) + 1;
        $labels[] = 'Finishing restore';

        return array(
            'labels'    => $labels,
            'positions' => $positions,
            'total'     => count( $labels ),
        );
    }

    private function normalize_restored_environment( $manifest, $source ) {
        $target_prefix = $this->get_source_prefix( $source );
        $backup_url    = isset( $manifest['source_url'] ) ? untrailingslashit( (string) $manifest['source_url'] ) : '';
        $target_url    = $this->get_source_url( $source );
        $backup_path   = isset( $manifest['source_path'] ) ? untrailingslashit( wp_normalize_path( (string) $manifest['source_path'] ) ) : '';
        $target_path   = untrailingslashit( wp_normalize_path( $this->get_source_dir( $source ) ) );
        $url_tables    = $this->get_restore_url_replace_tables( $target_prefix, $manifest );

        if ( '' === $backup_url ) {
            $backup_url = $this->get_restored_site_url( $target_prefix );
        }

        if ( '' !== $backup_url && '' !== $target_url && $backup_url !== $target_url ) {
            StageBridge_Progress::update( 'Normalizing restored URLs...', 92, 100 );
            StageBridge_Progress::log( 'Applying safe URL normalization after restore.', 'info', 'restore' );
            $result = $this->db->search_replace( $backup_url, $target_url, $target_prefix, array(
                'start' => 92,
                'end'   => 96,
                'label' => 'Normalizing restored URLs',
                'tables' => $url_tables,
            ) );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        if ( '' !== $backup_path && '' !== $target_path && $backup_path !== $target_path ) {
            StageBridge_Progress::update( 'Normalizing restored paths...', 96, 100 );
            StageBridge_Progress::log( 'Applying safe path normalization after restore.', 'info', 'restore' );
            $result = $this->db->search_replace( $backup_path, $target_path, $target_prefix, array(
                'start' => 96,
                'end'   => 99,
                'label' => 'Normalizing restored paths',
                'tables' => $url_tables,
            ) );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        return true;
    }

    private function normalize_restored_environment_step( &$job, $batch_size = 0 ) {
        if ( empty( $job['normalize_state'] ) || ! is_array( $job['normalize_state'] ) ) {
            $manifest      = (array) $job['manifest'];
            $source        = (string) $job['source'];
            $target_prefix = $this->get_source_prefix( $source );
            $backup_url    = isset( $manifest['source_url'] ) ? untrailingslashit( (string) $manifest['source_url'] ) : '';
            $target_url    = $this->get_source_url( $source );
            $backup_path   = isset( $manifest['source_path'] ) ? untrailingslashit( wp_normalize_path( (string) $manifest['source_path'] ) ) : '';
            $target_path   = untrailingslashit( wp_normalize_path( $this->get_source_dir( $source ) ) );
            $tables        = $this->get_restore_url_replace_tables( $target_prefix, $manifest );
            $tasks         = array();

            if ( '' === $backup_url ) {
                $backup_url = $this->get_restored_site_url( $target_prefix );
            }
            if ( '' !== $backup_url && '' !== $target_url && $backup_url !== $target_url ) {
                $tasks[] = array(
                    'search'  => $backup_url,
                    'replace' => $target_url,
                    'label'   => 'Normalizing restored URLs',
                    'tables'  => $tables,
                );
            }
            if ( '' !== $backup_path && '' !== $target_path && $backup_path !== $target_path ) {
                $tasks[] = array(
                    'search'  => $backup_path,
                    'replace' => $target_path,
                    'label'   => 'Normalizing restored paths',
                    'tables'  => $tables,
                );
            }

            $job['normalize_state'] = array(
                'tasks'       => $tasks,
                'task_index'  => 0,
                'table_index' => 0,
                'offset'      => 0,
                'processed'   => 0,
            );
            StageBridge_Progress::log( 'Prepared resumable restore normalization.', 'info', 'restore' );
        }

        $state = &$job['normalize_state'];
        $tasks = (array) $state['tasks'];
        while ( isset( $tasks[ (int) $state['task_index'] ] ) ) {
            $task   = $tasks[ (int) $state['task_index'] ];
            $tables = (array) ( $task['tables'] ?? array() );
            if ( (int) $state['table_index'] >= count( $tables ) ) {
                $state['task_index']++;
                $state['table_index'] = 0;
                $state['offset'] = 0;
                continue;
            }

            $table = (string) $tables[ (int) $state['table_index'] ];
            $limit = max( 50, min( 1000, $batch_size > 0 ? (int) $batch_size : self::DB_CHUNK_SIZE ) );
            $result = $this->db->search_replace_table_chunk(
                $table,
                array( array( (string) $task['search'], (string) $task['replace'] ) ),
                (int) $state['offset'],
                $limit
            );
            if ( is_wp_error( $result ) ) {
                return $result;
            }

            $state['processed'] += (int) $result['processed'];
            if ( ! empty( $result['done'] ) ) {
                $state['table_index']++;
                $state['offset'] = 0;
            } else {
                $state['offset'] = (int) $result['next_offset'];
            }

            $task_count = max( 1, count( $tasks ) );
            $table_count = max( 1, count( $tables ) );
            $overall = ( (int) $state['task_index'] + min( 1, (int) $state['table_index'] / $table_count ) ) / $task_count;
            $phase_percent = min( 99, max( 0, (int) round( $overall * 100 ) ) );
            StageBridge_Progress::update(
                sanitize_text_field( $task['label'] ) . ': table ' . min( (int) $state['table_index'] + 1, $table_count ) . ' / ' . $table_count,
                92 + (int) round( $phase_percent * 0.07 ),
                100,
                $phase_percent
            );

            return array( 'done' => false );
        }

        StageBridge_Progress::update( 'Restore normalization complete.', 99, 100, 100 );
        StageBridge_Progress::log( 'Restore URL and path normalization complete.', 'info', 'restore' );
        return array( 'done' => true );
    }

    private function get_restore_url_replace_tables( $prefix, $manifest = array() ) {
        $table_suffixes = isset( $manifest['database_table_suffixes'] ) && is_array( $manifest['database_table_suffixes'] )
            ? array_values( array_filter( array_map( 'sanitize_key', $manifest['database_table_suffixes'] ) ) )
            : null;
        $existing_tables = $this->db->get_tables( $prefix );
        $tables = null === $table_suffixes
            ? $existing_tables
            : array_map(
                static function( $suffix ) use ( $prefix ) {
                    return $prefix . $suffix;
                },
                $table_suffixes
            );
        $filtered = array();

        foreach ( (array) $tables as $table ) {
            if ( ! in_array( $table, $existing_tables, true ) ) {
                continue;
            }
            if ( $this->should_skip_restore_url_replace_table( $table, $prefix ) ) {
                continue;
            }
            $filtered[] = $table;
        }

        return array_values( $filtered );
    }

    private function get_manifest_database_table_suffixes( $job ) {
        if ( empty( $job['needs_db'] ) ) {
            return array();
        }

        $prefix = (string) ( $job['db_prefix'] ?? '' );
        $tables = $job['selected_tables'] ?? null;
        if ( null === $tables ) {
            $tables = $this->db->get_tables( $prefix );
        }

        $suffixes = array();
        foreach ( (array) $tables as $table ) {
            $table = (string) $table;
            if ( '' === $prefix || 0 !== strpos( $table, $prefix ) ) {
                continue;
            }
            $suffix = sanitize_key( substr( $table, strlen( $prefix ) ) );
            if ( '' !== $suffix ) {
                $suffixes[] = $suffix;
            }
        }

        return array_values( array_unique( $suffixes ) );
    }

    private function should_skip_restore_url_replace_table( $table, $prefix ) {
        if ( $this->db->is_stagebridge_operational_table( $table, $prefix ) ) {
            return true;
        }

        $suffix = 0 === strpos( (string) $table, (string) $prefix )
            ? substr( (string) $table, strlen( (string) $prefix ) )
            : (string) $table;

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

    private function get_restored_site_url( $prefix ) {
        global $wpdb;

        $table = stagebridge_sql_identifier( $prefix . 'options' );
        if ( '' === $table ) {
            return '';
        }

        $site_url = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
                $table,
                'siteurl'
            )
        );
        if ( is_string( $site_url ) && '' !== $site_url ) {
            return untrailingslashit( $site_url );
        }

        $home = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
                $table,
                'home'
            )
        );

        return is_string( $home ) ? untrailingslashit( $home ) : '';
    }

    private function get_source_url( $source ) {
        $source     = 'staging' === $source ? 'staging' : 'production';
        $is_staging = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;

        if ( 'staging' === $source ) {
            if ( $is_staging ) {
                return untrailingslashit( (string) get_option( 'siteurl', home_url() ) );
            }

            $stored = untrailingslashit( (string) get_option( 'stagebridge_staging_url', '' ) );
            if ( '' !== $stored ) {
                return $stored;
            }

            $prod_url = untrailingslashit( (string) get_option( 'siteurl', home_url() ) );
            $slug     = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
            $mode     = get_option( 'stagebridge_staging_url_mode', 'subdirectory' );

            if ( 'subdomain' === $mode ) {
                $subdomain = sanitize_title( (string) get_option( 'stagebridge_staging_subdomain', 'staging' ) );
                if ( '' === $subdomain ) {
                    $subdomain = 'staging';
                }
                $parts  = wp_parse_url( $prod_url );
                $scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : ( is_ssl() ? 'https' : 'http' );
                $host   = ! empty( $parts['host'] ) ? preg_replace( '/^www\./i', '', (string) $parts['host'] ) : wp_parse_url( home_url(), PHP_URL_HOST );
                $port   = ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
                return untrailingslashit( $scheme . '://' . $subdomain . '.' . $host . $port );
            }

            return '' !== $slug ? untrailingslashit( $prod_url . '/' . $slug ) : $prod_url;
        }

        if ( ! $is_staging ) {
            return untrailingslashit( (string) get_option( 'siteurl', home_url() ) );
        }

        if ( defined( 'STAGEBRIDGE_PRODUCTION_URL' ) && STAGEBRIDGE_PRODUCTION_URL ) {
            return untrailingslashit( (string) STAGEBRIDGE_PRODUCTION_URL );
        }

        $staging_url = untrailingslashit( (string) get_option( 'siteurl', home_url() ) );
        $slug        = trim( (string) get_option( 'stagebridge_staging_slug', 'staging' ), '/' );
        if ( '' !== $slug && preg_match( '#/' . preg_quote( $slug, '#' ) . '/?$#', $staging_url ) ) {
            return preg_replace( '#/' . preg_quote( $slug, '#' ) . '/?$#', '', $staging_url );
        }

        $parts         = wp_parse_url( $staging_url );
        $scheme        = ! empty( $parts['scheme'] ) ? $parts['scheme'] : ( is_ssl() ? 'https' : 'http' );
        $staging_host  = ! empty( $parts['host'] ) ? preg_replace( '/^www\./i', '', (string) $parts['host'] ) : '';
        $subdomain     = sanitize_title( (string) get_option( 'stagebridge_staging_subdomain', 'staging' ) );
        $port          = ! empty( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

        if ( '' !== $staging_host && '' !== $subdomain && 0 === strpos( $staging_host, $subdomain . '.' ) ) {
            return untrailingslashit( $scheme . '://' . substr( $staging_host, strlen( $subdomain ) + 1 ) . $port );
        }

        return untrailingslashit( (string) home_url() );
    }

    private function get_source_dir( $source ) {
        $is_staging   = defined( 'STAGEBRIDGE_IS_STAGING' ) && STAGEBRIDGE_IS_STAGING;
        $staging_slug = get_option( 'stagebridge_staging_slug', 'staging' );

        if ( 'staging' === $source ) {
            return $is_staging ? stagebridge_site_root_path() : trailingslashit( stagebridge_site_root_path() . trim( (string) $staging_slug, '/' ) );
        }

        if ( $is_staging ) {
            if ( defined( 'STAGEBRIDGE_PRODUCTION_PATH' ) && STAGEBRIDGE_PRODUCTION_PATH ) {
                return trailingslashit( STAGEBRIDGE_PRODUCTION_PATH );
            }
            return trailingslashit( dirname( untrailingslashit( stagebridge_site_root_path() ) ) );
        }

        return stagebridge_site_root_path();
    }

    private function get_source_prefix( $source ) {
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

        $prod_dir = $this->get_source_dir( 'production' );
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
}
