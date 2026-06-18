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
 *   3. backup_finish() — called when all chunks done; writes manifest, prunes
 *
 * DB-only backups still run in a single call (SQL export is fast).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Backup {

    /** Files processed per chunk. Keep conservative for shared hosting. */
    const CHUNK_SIZE = 150;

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

        StageBridge_Progress::start( 'backup' );
        StageBridge_Progress::log( "Backup initialising: {$backup_id}", 'info', 'backup' );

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
            'files_done'      => false,
            'db_done'         => ! $needs_db,
            'selected_tables' => $selected_tables, // null = all tables
            'created_at'      => current_time( 'mysql' ),
        );

        set_transient( $job_id, $job, self::JOB_TTL );

        return array(
            'job_id'      => $job_id,
            'total_files' => $job['total_files'],
            'backup_id'   => $backup_id,
            'needs_files' => $needs_files,
            'needs_db'    => $needs_db,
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
     * Step 3 — Finish the backup: run DB export (if needed), write manifest, prune.
     * Called once after all file chunks are done.
     *
     * @param  string $job_id
     * @return array|WP_Error  Backup manifest.
     */
    public function backup_finish( $job_id ) {
        $job = get_transient( $job_id );
        if ( ! $job ) {
            return new WP_Error( 'job_missing', 'Backup job not found or expired.' );
        }

        $manifest = array(
            'id'         => $job['backup_id'],
            'type'       => $job['type'],
            'source'     => $job['source'],
            'label'      => $job['label'],
            'created_at' => $job['created_at'],
            'files'      => array(),
            'size'       => 0,
        );

        if ( $job['needs_files'] && file_exists( $job['zip_path'] ) ) {
            $manifest['files'][] = 'files.zip';
        }

        // Database export.
        if ( $job['needs_db'] && is_array( $job['selected_tables'] ) && empty( $job['selected_tables'] ) ) {
            if ( ! $job['needs_files'] ) {
                return new WP_Error( 'no_tables_selected', 'No database tables selected for backup.' );
            }
            StageBridge_Progress::log( 'No database tables selected; database export skipped.', 'info', 'backup' );
        } elseif ( $job['needs_db'] ) {
            StageBridge_Progress::update( 'Exporting database...', 96, 100 );
            StageBridge_Progress::log( 'Exporting database...', 'info', 'backup' );
            $sql_path = $job['backup_dir'] . '/database.sql';
            $result   = $this->db->export_to_sql( $job['db_prefix'], $sql_path, $job['selected_tables'] ?? null );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }
            $manifest['files'][] = 'database.sql';
            StageBridge_Progress::log( 'Database export complete.', 'info', 'backup' );
        }

        $manifest['size'] = $this->fs->get_directory_size( $job['backup_dir'] );
        stagebridge_write_local_file( $job['backup_dir'] . '/manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );

        $size_fmt = $this->fs->format_size( $manifest['size'] );
        StageBridge_Progress::complete( "Backup complete: {$job['backup_id']} ({$size_fmt})" );
        StageBridge_Progress::log( 'Backup saved to: ' . $job['backup_dir'], 'info', 'backup' );

        // Clean up job transient.
        $this->fs->delete_file_list( $job['file_list_path'] ?? '' );
        delete_transient( $job_id );

        $this->prune_auto_backups();
        $this->maybe_notify( 'Backup Created', "Backup '{$job['label']}' ({$size_fmt}) created successfully." );

        return $manifest;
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
        $result   = $this->db->export_to_sql( $db_prefix, $sql_path );
        if ( is_wp_error( $result ) ) {
            StageBridge_Progress::fail( $result->get_error_message() );
            return $result;
        }

        $manifest = array(
            'id'         => $backup_id,
            'type'       => 'db',
            'source'     => $source,
            'label'      => $label ?: ucfirst( $source ) . ' DB Backup',
            'created_at' => current_time( 'mysql' ),
            'files'      => array( 'database.sql' ),
            'size'       => $this->fs->get_directory_size( $backup_dir ),
        );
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
            $result   = $this->db->export_to_sql( $db_prefix, $sql_path );
            if ( is_wp_error( $result ) ) {
                StageBridge_Progress::fail( $result->get_error_message() );
                return $result;
            }
            $manifest['files'][] = 'database.sql';
        }

        $manifest['size'] = $this->fs->get_directory_size( $backup_dir );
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

        StageBridge_Progress::start( 'restore' );
        StageBridge_Progress::log( "Restore started: {$backup_id}", 'info', 'restore' );

        $dest = $this->get_source_dir( $manifest['source'] );

        $files_dir = $dir . '/files';
        if ( is_dir( $files_dir ) ) {
            StageBridge_Progress::update( 'Restoring files...', 10, 100 );
            $r = $this->fs->copy_directory( $files_dir, $dest );
            if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
            StageBridge_Progress::log( 'Files restored.', 'info', 'restore' );
        }

        $zip = $dir . '/files.zip';
        if ( file_exists( $zip ) ) {
            StageBridge_Progress::update( 'Restoring files...', 10, 100 );
            $r = $this->fs->unzip( $zip, $dest );
            if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
            StageBridge_Progress::log( 'Files restored.', 'info', 'restore' );
        }

        $sql = $dir . '/database.sql';
        if ( file_exists( $sql ) ) {
            StageBridge_Progress::update( 'Restoring database...', 70, 100 );
            $r = $this->db->import_sql( $sql );
            if ( is_wp_error( $r ) ) { StageBridge_Progress::fail( $r->get_error_message() ); return $r; }
            StageBridge_Progress::log( 'Database restored.', 'info', 'restore' );
        }

        StageBridge_Progress::complete( 'Restore complete.' );
        $this->maybe_notify( 'Restore Complete', "Backup '{$backup_id}' restored." );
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

    private function maybe_notify( $subject, $body ) {
        if ( ! get_option( 'stagebridge_notify_email_enabled', false ) ) return;
        wp_mail( get_option( 'stagebridge_notify_email', get_option( 'admin_email' ) ), '[StageBridge] ' . $subject, $body );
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
