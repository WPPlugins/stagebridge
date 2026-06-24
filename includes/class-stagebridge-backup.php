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
 * DB-only backups still run in a single call (SQL export is fast).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Backup {

    /** Files processed per chunk. Keep conservative for shared hosting. */
    const CHUNK_SIZE = 150;
    const DB_CHUNK_SIZE = 300;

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
    public function backup_init( $type = 'full', $label = '', $source = 'production', $excluded_paths = array(), $selected_tables = null ) {
        global $wpdb;

        $timestamp  = gmdate( 'Ymd-His' );
        $backup_id  = $source . '-' . $type . '-' . $timestamp;
        $backup_dir = $this->get_backup_dir() . '/' . $backup_id;
        wp_mkdir_p( $backup_dir );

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
            $selected_tables         = $this->db->get_default_backup_tables( $db_prefix );
            $default_excluded_tables = array_values( array_diff( $all_tables, $selected_tables ) );
        }

        $needs_db_export = $needs_db && ! ( is_array( $selected_tables ) && empty( $selected_tables ) );

        if ( $needs_db && ! $needs_files && is_array( $selected_tables ) && empty( $selected_tables ) ) {
            $error = new WP_Error( 'no_tables_selected', 'No database tables selected for backup.' );
            StageBridge_Progress::fail( $error->get_error_message() );
            return $error;
        }

        StageBridge_Progress::start( 'backup' );
        StageBridge_Progress::log( "Backup initialising: {$backup_id}", 'info', 'backup' );
        if ( ! empty( $default_excluded_tables ) ) {
            StageBridge_Progress::log(
                count( $default_excluded_tables ) . ' operational log/cache table(s) excluded by default.',
                'info',
                'backup'
            );
        }

        $file_list    = array();
        $list_path    = '';
        $total_files  = 0;
        if ( $needs_files ) {
            if ( ! class_exists( 'ZipArchive' ) ) {
                $error = new WP_Error(
                    'no_zip',
                    'The ZipArchive PHP extension is not available on this server. File backups require ZIP compression.'
                );
                StageBridge_Progress::fail( $error->get_error_message() );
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
                return $result;
            }
            $file_list = $result;
            $total_files = count( $file_list );
            StageBridge_Progress::log( $total_files . ' files to compress.', 'info', 'backup' );
        }

        $job_id = 'stagebridge_job_' . wp_generate_password( 12, false );
        if ( $needs_files ) {
            $list_path = $this->fs->write_file_list( $file_list, $job_id );
            if ( is_wp_error( $list_path ) ) {
                StageBridge_Progress::fail( $list_path->get_error_message() );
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
            'zip_path'        => $backup_dir . '/files.zip',
            'files_size'      => 0,
            'files_done'      => false,
            'db_done'         => ! $needs_db_export,
            'db_size'         => 0,
            'db_files'        => array(),
            'db_export_state' => array(),
            'selected_tables' => $selected_tables, // null = all tables
            'finish_stage'    => $needs_db_export ? 'db' : 'manifest',
            'manifest'        => array(),
            'completed'       => false,
            'created_at'      => current_time( 'mysql' ),
        );

        set_transient( $job_id, $job, self::JOB_TTL );

        return array(
            'job_id'           => $job_id,
            'total_files'      => $job['total_files'],
            'backup_id'        => $backup_id,
            'needs_files'      => $needs_files,
            'needs_db'         => $needs_db,
            'needs_db_export'  => $needs_db_export,
            'phase_labels'     => $this->get_backup_phase_labels( $job ),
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

        if ( $job['files_done'] ) {
            return array( 'files_done' => true, 'done_files' => $job['done_files'], 'total_files' => $job['total_files'] );
        }

        $offset = $job['done_files'];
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

        $zip_path = $job['zip_path'] ?? ( $job['backup_dir'] . '/files.zip' );
        $zip = new ZipArchive();
        $mode = 0 === (int) $offset ? ZipArchive::CREATE | ZipArchive::OVERWRITE : ZipArchive::CREATE;
        $rc = $zip->open( $zip_path, $mode );
        if ( true !== $rc ) {
            return new WP_Error( 'zip_open', 'Cannot open backup ZIP for writing. Error code: ' . $rc );
        }

        $errors = 0;
        foreach ( $slice as $real_path ) {
            if ( ! file_exists( $real_path ) ) { $errors++; continue; }
            $relative = str_replace( '\\', '/', substr( $real_path, strlen( $source_real ) + 1 ) );
            if ( ! $zip->addFile( $real_path, $relative ) ) {
                $errors++;
                continue;
            }
            if ( method_exists( $zip, 'setMtimeName' ) ) {
                $zip->setMtimeName( $relative, is_file( $real_path ) ? (int) filemtime( $real_path ) : 0 );
            }
        }
        $zip->close();

        $job['done_files'] += count( $slice );
        $job['files_size']  = stagebridge_local_file_size( $zip_path );
        $pct = $job['total_files'] > 0
            ? min( 95, (int) round( ( $job['done_files'] / $job['total_files'] ) * 90 ) + 5 )
            : 50;

        StageBridge_Progress::update(
            'Compressing files: ' . $job['done_files'] . ' / ' . $job['total_files'],
            $pct,
            100
        );

        if ( $errors ) {
            StageBridge_Progress::log( "ZIP chunk: {$errors} files skipped.", 'warning', 'backup' );
        }

        // Check if this was the last chunk.
        if ( $job['done_files'] >= $job['total_files'] ) {
            $job['files_done'] = true;
            StageBridge_Progress::log( 'File compression complete (' . $job['done_files'] . ' files).', 'info', 'backup' );
        }

        set_transient( $job_id, $job, self::JOB_TTL );

        return array(
            'files_done'  => $job['files_done'],
            'done_files'  => $job['done_files'],
            'total_files' => $job['total_files'],
            'percent'     => $pct,
            'batch_size'  => $batch_size,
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
        $backup_id  = $source . '-db-' . $timestamp;
        $backup_dir = $this->get_backup_dir() . '/' . $backup_id;
        wp_mkdir_p( $backup_dir );

        StageBridge_Progress::start( 'backup' );
        StageBridge_Progress::log( "DB backup started: {$backup_id}", 'info', 'backup' );
        StageBridge_Progress::update( 'Exporting database...', 10, 100 );

        $db_prefix = $this->get_source_prefix( $source );

        $sql_path = $backup_dir . '/database.sql';
        $result   = $this->db->export_to_sql( $db_prefix, $sql_path, $this->db->get_default_backup_tables( $db_prefix ) );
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
        );
        $manifest = $this->finalize_manifest_size( $backup_dir, $manifest );
        stagebridge_write_local_file( $backup_dir . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );

        $size_fmt = $this->fs->format_size( $manifest['size'] );
        StageBridge_Progress::complete( "DB backup complete: {$backup_id} ({$size_fmt})" );

        $this->prune_auto_backups();
        $this->maybe_notify( 'Backup Created', "DB backup '{$manifest['label']}' created." );

        return $manifest;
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
        $backup_id  = $source . '-' . $type . '-' . $timestamp;
        $backup_dir = $this->get_backup_dir() . '/' . $backup_id;
        wp_mkdir_p( $backup_dir );

        $source_dir = $this->get_source_dir( $source );
        $db_prefix  = $this->get_source_prefix( $source );

        StageBridge_Progress::start( 'backup', 0, $progress_phase );
        StageBridge_Progress::log( "Backup started: {$backup_id}", 'info', 'backup' );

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

        $zip_path = $backup_dir . '/files.zip';
        $result   = $this->fs->zip_directory(
            $source_dir,
            $zip_path,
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
        $manifest['files'][] = 'files.zip';

        if ( 'full' === $type ) {
            StageBridge_Progress::update( 'Exporting database...', 85, 100 );
            $sql_path = $backup_dir . '/database.sql';
            $result   = $this->db->export_to_sql( $db_prefix, $sql_path, $this->db->get_default_backup_tables( $db_prefix ) );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }
            $manifest['files'] = array_merge( $manifest['files'], array_values( array_map( 'strval', (array) ( $result['files'] ?? array() ) ) ) );
            $manifest['size'] += (int) ( $result['size'] ?? 0 );
        }

        $manifest['size'] += stagebridge_local_file_size( $zip_path );
        $manifest = $this->finalize_manifest_size( $backup_dir, $manifest );
        stagebridge_write_local_file( $backup_dir . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );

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

    private function normalize_db_chunk_size( $batch_size = 0 ) {
        $batch_size = $batch_size > 0 ? (int) $batch_size : self::DB_CHUNK_SIZE;
        return max( 50, min( 5000, $batch_size ) );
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
            'manifest'         => is_array( $manifest ) ? $manifest : array(),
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
            'size'       => (int) ( $job['files_size'] ?? 0 ) + (int) ( $job['db_size'] ?? 0 ),
        );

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

    private function get_backup_manifest_files( $job ) {
        $files = array();
        if ( ! empty( $job['needs_files'] ) && ! empty( $job['zip_path'] ) && file_exists( $job['zip_path'] ) ) {
            $files[] = 'files.zip';
        }

        foreach ( (array) ( $job['db_files'] ?? array() ) as $file_name ) {
            $file_name = sanitize_file_name( (string) $file_name );
            if ( '' !== $file_name ) {
                $files[] = $file_name;
            }
        }

        return array_values( array_unique( $files ) );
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
            if ( 'database.sql' === $file_name || preg_match( '/^database-\d+\.sql$/', $file_name ) ) {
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

        $source = isset( $manifest['source'] ) ? sanitize_key( (string) $manifest['source'] ) : 'production';
        if ( ! in_array( $source, array( 'production', 'staging' ), true ) ) {
            $source = 'production';
        }

        $dest      = $this->get_source_dir( $source );
        $files_dir = $dir . '/files';
        $zip       = $dir . '/files.zip';
        $sql_files = $this->get_backup_database_files( $dir, $manifest );
        $has_files = is_dir( $files_dir ) || file_exists( $zip );
        $has_db    = ! empty( $sql_files );
        $phase     = $this->get_restore_phase_plan( $has_files, $has_db );

        StageBridge_Progress::start( 'restore', 0, array(
            'current' => 1,
            'total'   => $phase['total'],
            'label'   => $phase['labels'][0] ?? 'Restoring backup',
            'labels'  => $phase['labels'],
        ) );
        StageBridge_Progress::log( "Restore started: {$backup_id}", 'info', 'restore' );

        $restore_lock = $this->lock_restore_environment( $dest );
        if ( is_wp_error( $restore_lock ) ) {
            StageBridge_Progress::fail( $restore_lock->get_error_message() );
            return $restore_lock;
        }
        register_shutdown_function( function() use ( $dest ) {
            $this->unlock_restore_environment( $dest );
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

        if ( file_exists( $zip ) ) {
            StageBridge_Progress::update( 'Restoring files...', 10, 100 );
            $r = $this->fs->unzip( $zip, $dest );
            if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
            StageBridge_Progress::log( 'Files restored.', 'info', 'restore' );
        }

        $this->refresh_restore_lock( $dest );

        if ( $has_db ) {
            StageBridge_Progress::phase( $phase['positions']['db'], $phase['total'], 'Restoring database', $phase['labels'] );
            StageBridge_Progress::update( 'Restoring database...', 70, 100 );
            $progress_snapshot = StageBridge_Progress::get_raw();
            $import_state = array( 'prepared_tables' => array() );
            foreach ( array_values( $sql_files ) as $sql ) {
                $r = $this->db->import_sql( $sql, $import_state );
                if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
                $this->refresh_restore_lock( $dest );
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
        $this->unlock_restore_environment( $dest );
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

    private function lock_restore_environment( $target_dir ) {
        $target_dir = trailingslashit( wp_normalize_path( $target_dir ) );
        if ( ! is_dir( $target_dir ) || ! wp_is_writable( $target_dir ) ) {
            return new WP_Error( 'restore_lock_failed', 'The restore target could not be locked because its root is not writable.' );
        }

        $lock_file = $target_dir . '.maintenance';
        if ( file_exists( $lock_file ) ) {
            $existing = stagebridge_read_local_file( $lock_file );
            if ( false === strpos( $existing, 'StageBridge: target locked during restore.' ) ) {
                return new WP_Error( 'restore_lock_exists', 'The target site is already in maintenance mode. Finish the existing maintenance task and retry the restore.' );
            }
        }

        return $this->refresh_restore_lock( $target_dir )
            ? true
            : new WP_Error( 'restore_lock_failed', 'Could not create the restore maintenance lock.' );
    }

    private function refresh_restore_lock( $target_dir ) {
        $lock_file = trailingslashit( wp_normalize_path( $target_dir ) ) . '.maintenance';
        $contents  = "<?php\n";
        $contents .= '$upgrading = ' . time() . ";\n";
        $contents .= "/* StageBridge: target locked during restore. */\n";
        return stagebridge_write_local_file( $lock_file, $contents, LOCK_EX );
    }

    private function unlock_restore_environment( $target_dir ) {
        $lock_file = trailingslashit( wp_normalize_path( $target_dir ) ) . '.maintenance';
        if ( ! file_exists( $lock_file ) ) {
            return;
        }

        $contents = stagebridge_read_local_file( $lock_file );
        if ( false !== strpos( $contents, 'StageBridge: target locked during restore.' ) ) {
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
        $url_tables    = $this->get_restore_url_replace_tables( $target_prefix );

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

    private function get_restore_url_replace_tables( $prefix ) {
        $tables   = $this->db->get_tables( $prefix );
        $filtered = array();

        foreach ( (array) $tables as $table ) {
            if ( $this->should_skip_restore_url_replace_table( $table, $prefix ) ) {
                continue;
            }
            $filtered[] = $table;
        }

        return array_values( $filtered );
    }

    private function should_skip_restore_url_replace_table( $table, $prefix ) {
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
