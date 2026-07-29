<?php
/**
 * StageBridge_Filesystem — File and directory operations.
 *
 * Key changes vs v1:
 *  - copy_directory and zip_directory accept an optional $progress_callback
 *    callable( $done, $total, $filename ) for live progress reporting.
 *  - Both methods do a pre-flight file count so progress % is accurate.
 *  - All ZipArchive calls are wrapped with detailed error codes and logging.
 *  - realpath() failures are handled gracefully.
 *  - Long operations are chunked by callers so hosts can keep normal limits.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Filesystem {

    private $wp_filesystem = null;
    private $large_file_limit = 0;
    private $skipped_large_files = array();

    /**
     * Files at or above this size are omitted from staging transfers by default.
     *
     * Clone, sync, push, and backup callers enable this policy unless the
     * administrator explicitly opts in to transferring large files.
     *
     * @return int Bytes.
     */
    public static function get_large_file_threshold() {
        $threshold_mb = max(
            1,
            min( 102400, (int) get_option( 'stagebridge_large_file_threshold_mb', 256 ) )
        );
        $threshold = $threshold_mb * 1024 * 1024;

        /**
         * Filters the staging-transfer large-file threshold.
         *
         * @param int $threshold Size in bytes.
         */
        $threshold = (int) apply_filters( 'stagebridge_large_file_threshold', $threshold );
        return max( 1024 * 1024, $threshold );
    }

    /**
     * Configure large-file omission for this filesystem operation.
     *
     * @param bool $include_large_files Whether the administrator opted in.
     */
    public function configure_large_file_policy( $include_large_files = false ) {
        $this->large_file_limit    = $include_large_files ? 0 : self::get_large_file_threshold();
        $this->skipped_large_files = array();
    }

    public function get_skipped_large_files() {
        $files = array_values( $this->skipped_large_files );
        $size  = 0;
        foreach ( $files as $file ) {
            $size += (int) ( $file['size'] ?? 0 );
        }

        return array(
            'count'     => count( $files ),
            'size'      => $size,
            'threshold' => self::get_large_file_threshold(),
            'examples'  => array_slice( $files, 0, 12 ),
        );
    }

    public static function get_default_excludes() {
        $content = trim( stagebridge_content_relative_path(), '/' );
        $uploads = trim( stagebridge_uploads_relative_path(), '/' );

        return array(
            trailingslashit( $content ) . 'cache',
            trailingslashit( $content ) . 'upgrade',
            trailingslashit( $content ) . 'ai1wm-backups',
            trailingslashit( $content ) . 'backup-db',
            trailingslashit( $content ) . 'backups',
            trailingslashit( $content ) . 'wflogs',
            trailingslashit( $uploads ) . 'backup',
            trailingslashit( $uploads ) . 'backups',
            trailingslashit( $uploads ) . 'backupbuddy_backups',
            trailingslashit( $uploads ) . 'updraft',
            trailingslashit( $uploads ) . 'wpvividbackups',
            trailingslashit( $uploads ) . 'duplicator*',
            trailingslashit( $uploads ) . 'backwpup-*',
            'wp-snapshots',
            '*.zip',
            '*.tar',
            '*.tar.gz',
            '*.tgz',
            '*.gz',
            '*.sql',
            '*.sql.gz',
            '*.wpress',
            '*.log',
            '.maintenance',
            '.user.ini',
            'wordfence-waf.php',
            '.git',
            '.svn',
            'node_modules',
        );
    }

    /**
     * Merge static exclusions with dynamic root-level exclusions.
     *
     * Root-level folders outside wp-admin/wp-content/wp-includes are commonly
     * subdomain document roots, parked apps, archived sites, or host-managed folders.
     * Excluding them keeps StageBridge operations focused on the active
     * WordPress install instead of silently pulling unrelated sites into
     * backups, clones, syncs, or pushes.
     *
     * @param string $source
     * @param array  $excludes
     * @return array
     */
    public function prepare_excludes( $source, $excludes = array(), $include_universal = true ) {
        $universal_excludes = $include_universal && function_exists( 'stagebridge_universal_excluded_paths' )
            ? stagebridge_universal_excluded_paths()
            : array();
        return array_values( array_unique( array_filter( array_map( 'trim', array_merge(
            self::get_default_excludes(),
            stagebridge_runtime_exclude_paths(),
            $universal_excludes,
            (array) $excludes,
            $this->get_root_non_wordpress_excludes( $source )
        ) ) ) ) );
    }

    /**
     * Detect top-level folders that should not be treated as part of the
     * current WordPress install.
     *
     * @param string $source
     * @return array Relative root folder names.
     */
    public function get_root_non_wordpress_excludes( $source ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return array();
        }

        $keep = array(
            'wp-admin',
            'wp-content',
            'wp-includes',
        );

        $excludes = array();
        try {
            $it = new DirectoryIterator( $source_real );
            foreach ( $it as $item ) {
                if ( $item->isDot() || ! $item->isDir() ) {
                    continue;
                }

                $name = $item->getFilename();
                if ( in_array( $name, $keep, true ) ) {
                    continue;
                }

                $excludes[] = str_replace( '\\', '/', $name );
            }
        } catch ( Exception $e ) {
            return array();
        }

        return $excludes;
    }

    /**
     * Copy a file through the WordPress filesystem API and preserve mtimes for
     * StageBridge's incremental comparisons. Destination writes are restricted
     * to the operation destination root passed by the caller.
     *
     * @param string $source
     * @param string $dest
     * @param string $dest_root
     * @return bool|WP_Error
     */
    public function copy_file_preserving_mtime( $source, $dest, $dest_root ) {
        $source_real = realpath( $source );
        if ( false === $source_real || ! is_file( $source_real ) ) {
            return new WP_Error( 'source_file_missing', 'Source file not found.' );
        }

        $dest_dir = dirname( $dest );
        if ( ! wp_mkdir_p( $dest_dir ) ) {
            return new WP_Error( 'dest_dir_create', 'Could not create destination directory.' );
        }

        if ( ! $this->is_path_inside_root( $dest, $dest_root ) ) {
            return new WP_Error( 'dest_not_allowed', 'Destination path is outside the allowed operation root.' );
        }

        $filesystem = $this->get_wp_filesystem();
        if ( is_wp_error( $filesystem ) ) {
            return $filesystem;
        }

        $copied = $filesystem->copy( $source_real, $dest, true, FS_CHMOD_FILE );
        if ( ! $copied ) {
            return false;
        }

        $mtime = is_file( $source_real ) ? (int) filemtime( $source_real ) : 0;
        if ( $mtime > 0 && method_exists( $filesystem, 'touch' ) ) {
            $filesystem->touch( $dest, $mtime );
        }

        return true;
    }

    private function get_wp_filesystem() {
        if ( $this->wp_filesystem ) {
            return $this->wp_filesystem;
        }

        $filesystem = stagebridge_wp_filesystem();
        if ( is_wp_error( $filesystem ) ) {
            return $filesystem;
        }

        $this->wp_filesystem = $filesystem;
        return $this->wp_filesystem;
    }

    private function is_path_inside_root( $path, $root ) {
        $root = wp_normalize_path( rtrim( (string) $root, '/\\' ) );
        if ( '' === $root ) {
            return false;
        }

        $root_real = realpath( $root );
        if ( $root_real ) {
            $root = wp_normalize_path( rtrim( $root_real, '/\\' ) );
        }

        $candidate_dir = dirname( $path );
        $candidate_real = realpath( $candidate_dir );
        $candidate = wp_normalize_path( $candidate_real ? $candidate_real : $candidate_dir );

        return 0 === strpos( trailingslashit( $candidate ), trailingslashit( $root ) );
    }

    // ----------------------------------------------------------------
    // File list builder (used by chunked backup)
    // ----------------------------------------------------------------

    /**
     * Return a flat array of absolute file paths under $source, excluding $excludes.
     * This is intentionally a single fast pass with no file operations — just paths.
     * Chunked callers should persist this list outside the database and store
     * only the list path in their transient/job state.
     *
     * @param  string $source
     * @param  array  $excludes
     * @return array|WP_Error
     */
    public function build_file_list( $source, $excludes = array() ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $list = array();
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                $real        = $file->getRealPath();
                if ( $this->is_excluded_path( $real, $source_real, $excludes ) ) continue;
                $list[] = $real;
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'list_fail', 'Cannot scan files: ' . $e->getMessage() );
        }

        return $list;
    }

    /**
     * Build a small final-pass copy list for files that appeared or changed
     * after a long clone started, plus any included source file still missing
     * from the destination.
     *
     * @param string $source
     * @param string $dest
     * @param array  $excludes
     * @param int    $since_ts Unix timestamp captured when the clone started.
     * @return array|WP_Error
     */
    public function build_reconcile_file_list( $source, $dest, $excludes = array(), $since_ts = 0 ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $dest_base   = rtrim( wp_normalize_path( $dest ), '/\\' ) . '/';
        $source_base = rtrim( wp_normalize_path( $source_real ), '/\\' ) . '/';
        $since_ts    = max( 0, (int) $since_ts );
        $list        = array();

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;

                $real = $file->getRealPath();
                if ( $this->is_excluded_path( $real, $source_real, $excludes ) ) continue;

                $real_normalized = wp_normalize_path( $real );
                if ( 0 !== strpos( $real_normalized, $source_base ) ) continue;

                $relative  = substr( $real_normalized, strlen( $source_base ) );
                $dest_path = $dest_base . $relative;
                $mtime     = is_file( $real ) ? (int) filemtime( $real ) : 0;
                $real_size = is_file( $real ) ? (int) filesize( $real ) : -1;
                $dest_size = is_file( $dest_path ) ? (int) filesize( $dest_path ) : -2;

                if (
                    ! file_exists( $dest_path )
                    || ( $since_ts > 0 && $mtime >= $since_ts )
                    || $real_size !== $dest_size
                ) {
                    $list[] = $real;
                }
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'reconcile_list_fail', 'Cannot reconcile files: ' . $e->getMessage() );
        }

        return $list;
    }

    /**
     * Return source-relative paths for files modified after a captured time.
     *
     * This keeps the generated-file safety pass plugin-agnostic: any plugin or
     * theme can generate files during warmup without StageBridge needing to know
     * its folder names in advance.
     *
     * @param string        $source
     * @param array         $excludes
     * @param int           $since_ts Unix timestamp captured before warmup.
     * @param callable|null $progress_callback Optional callback receiving checked count.
     * @return array|WP_Error
     */
    public function build_recent_file_path_list( $source, $excludes = array(), $since_ts = 0, $progress_callback = null ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $source_base = rtrim( wp_normalize_path( $source_real ), '/\\' ) . '/';
        $since_ts    = max( 0, (int) $since_ts );
        $checked     = 0;
        $list        = array();

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;

                $real = $file->getRealPath();
                if ( $this->is_excluded_path( $real, $source_real, $excludes ) ) continue;

                $checked++;
                if ( is_callable( $progress_callback ) && 0 === $checked % 500 ) {
                    call_user_func( $progress_callback, $checked );
                }

                $changed_ts = max( (int) $file->getMTime(), (int) $file->getCTime() );
                if ( $since_ts <= 0 || $changed_ts < $since_ts ) {
                    continue;
                }

                $real_normalized = wp_normalize_path( $real );
                if ( 0 !== strpos( $real_normalized, $source_base ) ) continue;

                $list[] = substr( $real_normalized, strlen( $source_base ) );
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'recent_file_scan_fail', 'Cannot check recent files: ' . $e->getMessage() );
        }

        if ( is_callable( $progress_callback ) ) {
            call_user_func( $progress_callback, $checked );
        }

        return array_values( array_unique( $list ) );
    }

    /**
     * Build a copy list for included source files that are still absent from
     * the destination. Used after staging config is written, where existing
     * destination files must not be overwritten.
     *
     * @param string $source
     * @param string $dest
     * @param array  $excludes
     * @param array  $relative_roots Optional source-relative roots to scan.
     * @return array|WP_Error
     */
    public function build_missing_file_list( $source, $dest, $excludes = array(), $relative_roots = array() ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $dest_base   = rtrim( wp_normalize_path( $dest ), '/\\' ) . '/';
        $source_base = rtrim( wp_normalize_path( $source_real ), '/\\' ) . '/';
        $list        = array();

        try {
            $iterators = $this->build_source_file_iterators( $source_base, $relative_roots );
            if ( is_wp_error( $iterators ) ) {
                return $iterators;
            }
            foreach ( $iterators as $it ) {
                foreach ( $it as $file ) {
                    if ( ! $file->isFile() ) continue;

                    $real = $file->getRealPath();
                    if ( $this->is_excluded_path( $real, $source_real, $excludes ) ) continue;

                    $real_normalized = wp_normalize_path( $real );
                    if ( 0 !== strpos( $real_normalized, $source_base ) ) continue;

                    $relative  = substr( $real_normalized, strlen( $source_base ) );
                    $dest_path = $dest_base . $relative;
                    if ( ! file_exists( $dest_path ) ) {
                        $list[] = $real;
                    }
                }
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'missing_list_fail', 'Cannot check missing files: ' . $e->getMessage() );
        }

        return $list;
    }

    public function get_job_dir() {
        $dir     = stagebridge_uploads_base_dir() . 'stagebridge/jobs';
        $this->protect_directory( $dir );
        return $dir;
    }

    public function get_baseline_dir( $site_root = '' ) {
        $dir = $site_root
            ? trailingslashit( wp_normalize_path( $site_root ) ) . stagebridge_uploads_relative_path( 'stagebridge/baselines' )
            : stagebridge_uploads_base_dir() . 'stagebridge/baselines';
        $this->protect_directory( $dir );
        return wp_normalize_path( $dir );
    }

    public function write_file_baseline( $manifest, $site_root = '', $affected_paths = array() ) {
        $manifest = is_array( $manifest ) ? $manifest : array();
        $dir      = trailingslashit( $this->get_baseline_dir( $site_root ) );
        $index_path = $dir . 'push-file-baseline-index.json';
        $previous_index = array();
        if ( is_file( $index_path ) ) {
            $decoded = wp_json_file_decode( $index_path, array( 'associative' => true ) );
            if ( is_array( $decoded ) ) {
                $previous_index = $decoded;
            }
        }

        $affected_shards = array();
        foreach ( array_unique( (array) $affected_paths ) as $relative ) {
            $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
            if ( '' === $relative ) {
                continue;
            }
            $affected_shards[ sprintf( '%02x', hexdec( substr( md5( $relative ), 0, 2 ) ) % 64 ) ] = true;
        }
        $partial_update = ! empty( $affected_shards ) && ! empty( $previous_index['shards'] );

        $shards = array();
        foreach ( $manifest as $relative => $signature ) {
            $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
            if ( '' === $relative || ! is_array( $signature ) ) {
                continue;
            }
            $shard = sprintf( '%02x', hexdec( substr( md5( $relative ), 0, 2 ) ) % 64 );
            if ( $partial_update && ! isset( $affected_shards[ $shard ] ) ) {
                continue;
            }
            $shards[ $shard ][ $relative ] = $signature;
        }

        $index = array(
            'version'    => 2,
            'format'     => 'sharded-dual-environment',
            'created_at' => current_time( 'mysql' ),
            'count'      => count( $manifest ),
            'shards'     => $partial_update ? (array) $previous_index['shards'] : array(),
        );
        if ( $partial_update ) {
            foreach ( array_keys( $affected_shards ) as $shard ) {
                unset( $index['shards'][ $shard ] );
            }
        }
        ksort( $shards );
        foreach ( $shards as $shard => $entries ) {
            ksort( $entries );
            $encoded  = wp_json_encode( $entries );
            $checksum = md5( $encoded );
            $filename = 'push-file-baseline-' . $shard . '.json';
            $path     = $dir . $filename;
            $previous = $previous_index['shards'][ $shard ] ?? array();

            if ( ! $partial_update || (string) ( $previous['checksum'] ?? '' ) !== $checksum || ! is_file( $path ) ) {
                if ( ! stagebridge_write_local_file_atomic( $path, $encoded ) ) {
                    return new WP_Error( 'baseline_write_failed', 'Could not write a file baseline shard.' );
                }
            }
            $index['shards'][ $shard ] = array(
                'file'     => stagebridge_uploads_relative_path( 'stagebridge/baselines/' . $filename ),
                'count'    => count( $entries ),
                'checksum' => $checksum,
            );
        }

        if ( ! stagebridge_write_local_file_atomic( $index_path, wp_json_encode( $index ) ) ) {
            return new WP_Error( 'baseline_index_write_failed', 'Could not write the file baseline index.' );
        }

        foreach ( array_keys( (array) ( $previous_index['shards'] ?? array() ) ) as $shard ) {
            if ( isset( $index['shards'][ $shard ] ) || ! preg_match( '/^[0-9a-f]{2}$/', (string) $shard ) ) {
                continue;
            }
            $obsolete_path = $dir . 'push-file-baseline-' . $shard . '.json';
            if ( is_file( $obsolete_path ) ) {
                wp_delete_file( $obsolete_path );
            }
        }

        return array(
            'version'    => 2,
            'format'     => 'sharded-dual-environment',
            'created_at' => $index['created_at'],
            'index'      => stagebridge_uploads_relative_path( 'stagebridge/baselines/push-file-baseline-index.json' ),
            'count'      => $index['count'],
            'shards'     => count( $index['shards'] ),
        );
    }

    public function read_file_baseline( $baseline, $site_root = '' ) {
        if ( is_array( $baseline ) && isset( $baseline['files'] ) && is_array( $baseline['files'] ) ) {
            return $baseline['files'];
        }

        if ( ! is_array( $baseline ) ) {
            return array();
        }

        $base     = $site_root ? trailingslashit( wp_normalize_path( $site_root ) ) : stagebridge_site_root_path();
        if ( ! empty( $baseline['index'] ) ) {
            $relative   = ltrim( wp_normalize_path( (string) $baseline['index'] ), '/' );
            $index_path = $base . $relative;
            $allowed    = trailingslashit( $base ) . stagebridge_uploads_relative_path( 'stagebridge/baselines' );
            $allowed_real = realpath( $allowed );
            $allowed    = false !== $allowed_real ? $allowed_real : $allowed;
            $real_index = realpath( $index_path );
            if ( false === $real_index || 0 !== strpos( wp_normalize_path( $real_index ), wp_normalize_path( trailingslashit( $allowed ) ) ) ) {
                return array();
            }

            $index = wp_json_file_decode( $real_index, array( 'associative' => true ) );
            if ( ! is_array( $index ) || empty( $index['shards'] ) ) {
                return array();
            }

            $manifest = array();
            foreach ( $index['shards'] as $shard ) {
                $shard_relative = ltrim( wp_normalize_path( (string) ( $shard['file'] ?? '' ) ), '/' );
                if ( '' === $shard_relative ) {
                    return array();
                }
                $shard_real = realpath( $base . $shard_relative );
                if ( false === $shard_real || 0 !== strpos( wp_normalize_path( $shard_real ), wp_normalize_path( trailingslashit( $allowed ) ) ) ) {
                    return array();
                }
                $entries = wp_json_file_decode( $shard_real, array( 'associative' => true ) );
                if ( ! is_array( $entries ) ) {
                    return array();
                }
                $expected_checksum = (string) ( $shard['checksum'] ?? '' );
                if ( '' === $expected_checksum || ! hash_equals( $expected_checksum, md5( wp_json_encode( $entries ) ) ) ) {
                    return array();
                }
                $manifest = array_replace( $manifest, $entries );
            }
            return $manifest;
        }

        if ( empty( $baseline['file'] ) ) {
            return array();
        }

        $relative = ltrim( str_replace( '\\', '/', (string) $baseline['file'] ), '/' );
        $path     = $base . $relative;
        $allowed  = trailingslashit( $base ) . stagebridge_uploads_relative_path( 'stagebridge/baselines' );
        $real     = realpath( $path );

        if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( trailingslashit( $allowed ) ) ) ) {
            return array();
        }

        $data = wp_json_file_decode( $real, array( 'associative' => true ) );
        return is_array( $data ) ? $data : array();
    }

    public function write_file_inventory( $inventory, $site_root = '', $name = 'file-inventory' ) {
        $inventory = is_array( $inventory ) ? $inventory : array();
        $name      = sanitize_key( $name );
        if ( '' === $name ) {
            $name = 'file-inventory';
        }

        $filename = $name . '.json';
        $path     = trailingslashit( $this->get_baseline_dir( $site_root ) ) . $filename;

        if ( ! stagebridge_write_local_file_atomic( $path, wp_json_encode( $inventory ) ) ) {
            return new WP_Error( 'inventory_write_failed', 'Could not write file inventory cache.' );
        }

        return array(
            'created_at' => current_time( 'mysql' ),
            'file'       => stagebridge_uploads_relative_path( 'stagebridge/baselines/' . $filename ),
            'count'      => count( $inventory ),
        );
    }

    public function read_file_inventory( $inventory, $site_root = '' ) {
        if ( is_array( $inventory ) && isset( $inventory['files'] ) && is_array( $inventory['files'] ) ) {
            return $inventory['files'];
        }

        if ( ! is_array( $inventory ) || empty( $inventory['file'] ) ) {
            return array();
        }

        $base     = $site_root ? trailingslashit( wp_normalize_path( $site_root ) ) : stagebridge_site_root_path();
        $relative = ltrim( str_replace( '\\', '/', (string) $inventory['file'] ), '/' );
        $path     = $base . $relative;
        $allowed  = trailingslashit( $base ) . stagebridge_uploads_relative_path( 'stagebridge/baselines' );
        $real     = realpath( $path );

        if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( trailingslashit( $allowed ) ) ) ) {
            return array();
        }

        $data = wp_json_file_decode( $real, array( 'associative' => true ) );
        return is_array( $data ) ? $data : array();
    }

    public function manifest_to_file_inventory( $manifest, $environment = '' ) {
        $inventory = array();
        foreach ( (array) $manifest as $relative => $signature ) {
            if ( ! is_array( $signature ) ) {
                continue;
            }
            if ( $environment && isset( $signature[ $environment ] ) && is_array( $signature[ $environment ] ) ) {
                $signature = $signature[ $environment ];
            }
            $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
            if ( '' === $relative ) {
                continue;
            }
            $inventory[ $relative ] = array(
                'size'  => isset( $signature['size'] ) ? (int) $signature['size'] : 0,
                'mtime' => isset( $signature['mtime'] ) ? (int) $signature['mtime'] : 0,
            );
            if ( isset( $signature['ctime'] ) ) {
                $inventory[ $relative ]['ctime'] = (int) $signature['ctime'];
            }
            if ( isset( $signature['hash'] ) ) {
                $inventory[ $relative ]['hash'] = (string) $signature['hash'];
            }
        }

        return $inventory;
    }

    public function create_file_inventory( $source, $excludes = array(), $progress_callback = null, $relative_roots = array() ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $source_base = trailingslashit( wp_normalize_path( $source_real ) );
        $inventory   = array();
        $checked     = 0;

        try {
            $iterators = $this->build_source_file_iterators( $source_base, $relative_roots );
            if ( is_wp_error( $iterators ) ) {
                return $iterators;
            }

            $seen = array();
            foreach ( $iterators as $it ) {
                foreach ( $it as $file ) {
                    if ( ! $file->isFile() ) {
                        continue;
                    }
                    $real_path = $file->getRealPath();
                    if ( ! $real_path || isset( $seen[ $real_path ] ) ) {
                        continue;
                    }
                    $seen[ $real_path ] = true;
                    if ( $this->is_excluded_path( $real_path, $source_base, $excludes ) ) {
                        continue;
                    }

                    $relative = str_replace( '\\', '/', substr( wp_normalize_path( $real_path ), strlen( $source_base ) ) );
                    $inventory[ $relative ] = $this->get_file_inventory_metadata( $file, $relative );
                    $checked++;

                    if ( is_callable( $progress_callback ) && 0 === $checked % 500 ) {
                        call_user_func( $progress_callback, $checked, $relative );
                    }
                }
            }

            if ( is_callable( $progress_callback ) ) {
                call_user_func( $progress_callback, $checked, '' );
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'inventory_fail', 'Cannot create file inventory: ' . $e->getMessage() );
        }

        return $inventory;
    }

    public function build_file_inventory_delta( $source, $previous_inventory, $excludes = array(), $progress_callback = null, $relative_roots = array() ) {
        $previous_inventory = is_array( $previous_inventory ) ? $previous_inventory : array();
        $current_inventory  = $this->create_file_inventory( $source, $excludes, $progress_callback, $relative_roots );
        if ( is_wp_error( $current_inventory ) ) {
            return $current_inventory;
        }

        $changed_paths = array();
        $deleted_paths = array();
        $new_count     = 0;
        $changed_count = 0;
        $unchanged     = 0;

        foreach ( $current_inventory as $relative => $metadata ) {
            if ( ! isset( $previous_inventory[ $relative ] ) ) {
                $changed_paths[] = $relative;
                $new_count++;
                continue;
            }

            if ( ! $this->file_inventory_metadata_matches( $metadata, $previous_inventory[ $relative ] ) ) {
                $changed_paths[] = $relative;
                $changed_count++;
                continue;
            }

            $unchanged++;
        }

        foreach ( $previous_inventory as $relative => $metadata ) {
            $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
            if (
                '' === $relative ||
                isset( $current_inventory[ $relative ] ) ||
                isset( $this->skipped_large_files[ $relative ] ) ||
                $this->is_excluded( $relative, $excludes )
            ) {
                continue;
            }
            $deleted_paths[] = $relative;
        }

        return array(
            'current'       => $current_inventory,
            'changed_paths' => array_values( array_unique( $changed_paths ) ),
            'deleted_paths' => array_values( array_unique( $deleted_paths ) ),
            'checked'       => count( $current_inventory ),
            'new'           => $new_count,
            'changed'       => $changed_count,
            'deleted'       => count( $deleted_paths ),
            'unchanged'     => $unchanged,
        );
    }

    public function write_file_list( $paths, $job_id ) {
        $job_id = sanitize_key( $job_id );
        if ( '' === $job_id ) {
            return new WP_Error( 'job_id_missing', 'Cannot store file list without a job ID.' );
        }

        $path  = trailingslashit( $this->get_job_dir() ) . $job_id . '-files.jsonl';
        $lines = array();
        foreach ( (array) $paths as $file_path ) {
            $lines[] = wp_json_encode( is_array( $file_path ) ? $file_path : (string) $file_path );
        }

        if ( ! stagebridge_write_local_file( $path, implode( "\n", $lines ) . "\n" ) ) {
            return new WP_Error( 'file_list_write_failed', 'Could not create temporary StageBridge file list.' );
        }

        return $path;
    }

    public function read_file_list_slice( $path, $offset, $limit ) {
        $offset = max( 0, (int) $offset );
        $limit  = max( 1, (int) $limit );

        if ( ! $path || ! file_exists( $path ) ) {
            return new WP_Error( 'file_list_missing', 'Temporary StageBridge file list is missing. Please restart the operation.' );
        }

        $slice = array();
        $file  = new SplFileObject( $path, 'r' );
        $file->seek( $offset );

        while ( ! $file->eof() && count( $slice ) < $limit ) {
            $line = trim( (string) $file->current() );
            if ( '' !== $line ) {
                $decoded = json_decode( $line, true );
                if ( ( is_string( $decoded ) && '' !== $decoded ) || ( is_array( $decoded ) && ! empty( $decoded['path'] ) ) ) {
                    $slice[] = $decoded;
                }
            }
            $file->next();
        }

        return $slice;
    }

    public function delete_file_list( $path ) {
        if ( $path && file_exists( $path ) ) {
            wp_delete_file( $path );
        }
    }

    /**
     * Count copyable files under $source while honoring the same exclusions as
     * copy_directory(). Used when callers need an initial total without storing
     * a full path list in WordPress options/transients.
     *
     * @param  string $source
     * @param  array  $excludes
     * @return int|WP_Error
     */
    public function count_files( $source, $excludes = array() ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $total = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                if ( ! $this->is_excluded_path( $file->getRealPath(), $source_real, $excludes ) ) $total++;
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'count_fail', 'Cannot count files: ' . $e->getMessage() );
        }

        return $total;
    }

    /**
     * Preview changed/new files between two directories without copying.
     *
     * @param string $source
     * @param string $dest
     * @param array  $excludes
     * @param bool   $include_deletes Count destination files missing from source.
     * @return array|WP_Error
     */
    public function preview_directory_changes( $source, $dest, $excludes = array(), $include_deletes = false ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $source_base = rtrim( $source_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $dest_base   = rtrim( $dest, '/\\' ) . DIRECTORY_SEPARATOR;

        $summary = array(
            'total'    => 0,
            'new'      => 0,
            'changed'  => 0,
            'deleted'  => 0,
            'examples' => array(),
        );

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_base, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                $real_path = $file->getRealPath();
                if ( $this->is_excluded_path( $real_path, $source_base, $excludes ) ) continue;

                $relative  = substr( $real_path, strlen( $source_base ) );
                $dest_path = $dest_base . $relative;
                $summary['total']++;

                if ( ! file_exists( $dest_path ) ) {
                    $summary['new']++;
                    $this->add_preview_example( $summary, 'new', $relative );
                } elseif ( $this->file_has_changed( $real_path, $dest_path ) ) {
                    $summary['changed']++;
                    $this->add_preview_example( $summary, 'changed', $relative );
                }
            }

            if ( $include_deletes && is_dir( $dest_base ) ) {
                $dit = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator( $dest_base, RecursiveDirectoryIterator::SKIP_DOTS )
                );
                foreach ( $dit as $file ) {
                    if ( ! $file->isFile() ) continue;
                    $dest_path = $file->getRealPath();
                    if ( $this->is_excluded_path( $dest_path, $dest_base, $excludes ) ) continue;

                    $relative = substr( $dest_path, strlen( $dest_base ) );
                    if ( ! file_exists( $source_base . $relative ) ) {
                        $summary['deleted']++;
                        $this->add_preview_example( $summary, 'deleted', $relative );
                    }
                }
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'preview_fail', 'Cannot preview files: ' . $e->getMessage() );
        }

        return $summary;
    }

    /**
     * Create a compact file fingerprint manifest for later conflict checks.
     *
     * @param string $source
     * @param array  $excludes
     * @return array|WP_Error
     */
    public function create_file_manifest( $source, $excludes = array() ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $source_base = rtrim( $source_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $manifest = array();

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_base, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                $real_path = $file->getRealPath();
                if ( $this->is_excluded_path( $real_path, $source_base, $excludes ) ) continue;

                $relative = str_replace( '\\', '/', substr( $real_path, strlen( $source_base ) ) );
                $manifest[ $relative ] = $this->get_file_signature( $real_path, $this->should_hash_baseline_file( $real_path, $relative ) );
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'manifest_fail', 'Cannot create file manifest: ' . $e->getMessage() );
        }

        return $manifest;
    }

    /**
     * Create manifest entries for an already prepared slice of source paths.
     *
     * Reusing operation file lists avoids rescanning an entire site during
     * finalisation and lets callers checkpoint baseline work between requests.
     *
     * @param string $source
     * @param array  $paths
     * @param array  $excludes
     * @param StageBridge_Request_Budget|null $request_budget
     * @param int|null                        $processed_count
     * @return array|WP_Error
     */
    public function create_file_manifest_slice( $source, $paths, $excludes = array(), $request_budget = null, &$processed_count = null ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source );
        }

        $source_base = trailingslashit( wp_normalize_path( $source_real ) );
        $manifest    = array();
        $processed   = 0;

        foreach ( (array) $paths as $path_record ) {
            if ( $request_budget instanceof StageBridge_Request_Budget && $request_budget->should_yield( $processed ) ) {
                break;
            }

            $path = is_array( $path_record ) ? (string) ( $path_record['path'] ?? '' ) : (string) $path_record;
            $processed++;
            if ( '' === $path ) {
                continue;
            }

            if ( ! is_file( $path ) ) {
                $path = $source_base . ltrim( wp_normalize_path( $path ), '/' );
            }
            if ( ! is_file( $path ) ) {
                continue;
            }

            $real_path = realpath( $path );
            if ( false === $real_path ) {
                continue;
            }

            $real_path = wp_normalize_path( $real_path );
            if ( 0 !== strpos( $real_path, $source_base ) || $this->is_excluded_path( $real_path, $source_base, $excludes ) ) {
                continue;
            }

            $relative = ltrim( substr( $real_path, strlen( $source_base ) ), '/' );
            if ( '' === $relative ) {
                continue;
            }

            $manifest[ $relative ] = $this->get_file_signature(
                $real_path,
                $this->should_hash_baseline_file( $real_path, $relative )
            );
        }

        $processed_count = $processed;
        return $manifest;
    }

    /**
     * Build inexpensive per-environment baseline records for selected paths.
     *
     * These records are captured while files are already moving through an
     * operation. Separate production and staging metadata lets Smart Push
     * identify which side changed without rereading and hashing every file.
     */
    public function create_dual_environment_manifest_slice( $production_root, $staging_root, $paths, $excludes = array(), $request_budget = null, &$processed_count = null ) {
        $production_real = realpath( rtrim( $production_root, '/\\' ) );
        $staging_real    = realpath( rtrim( $staging_root, '/\\' ) );
        if ( false === $production_real || false === $staging_real || ! is_dir( $production_real ) || ! is_dir( $staging_real ) ) {
            return new WP_Error( 'baseline_environment_missing', 'Cannot capture the file baseline because an environment folder is unavailable.' );
        }

        $production_base = trailingslashit( wp_normalize_path( $production_real ) );
        $staging_base    = trailingslashit( wp_normalize_path( $staging_real ) );
        $manifest        = array();
        $processed       = 0;

        foreach ( (array) $paths as $path_record ) {
            if ( $request_budget instanceof StageBridge_Request_Budget && $request_budget->should_yield( $processed ) ) {
                break;
            }

            $path = is_array( $path_record ) ? (string) ( $path_record['path'] ?? '' ) : (string) $path_record;
            $processed++;
            if ( '' === $path ) {
                continue;
            }

            $normalized = wp_normalize_path( $path );
            if ( 0 === strpos( $normalized, $production_base ) ) {
                $relative = ltrim( substr( $normalized, strlen( $production_base ) ), '/' );
            } elseif ( 0 === strpos( $normalized, $staging_base ) ) {
                $relative = ltrim( substr( $normalized, strlen( $staging_base ) ), '/' );
            } else {
                $relative = ltrim( $normalized, '/' );
            }
            if ( '' === $relative || $this->is_excluded( $relative, $excludes ) ) {
                continue;
            }

            $production_path = $production_base . $relative;
            $staging_path    = $staging_base . $relative;
            if ( ! is_file( $production_path ) || ! is_file( $staging_path ) ) {
                continue;
            }

            $manifest[ $relative ] = array(
                'production' => $this->get_file_metadata( $production_path ),
                'staging'    => $this->get_file_metadata( $staging_path ),
            );
        }

        $processed_count = $processed;
        return $manifest;
    }

    /**
     * Store a resumable operation data chunk in the protected job directory.
     *
     * @param string $job_id
     * @param string $chunk_name
     * @param array  $data
     * @return string|WP_Error
     */
    public function write_job_data_chunk( $job_id, $chunk_name, $data ) {
        $job_id     = sanitize_key( $job_id );
        $chunk_name = sanitize_key( $chunk_name );
        if ( '' === $job_id || '' === $chunk_name ) {
            return new WP_Error( 'job_chunk_name_missing', 'Cannot store an unnamed StageBridge job checkpoint.' );
        }

        $path = trailingslashit( $this->get_job_dir() ) . $job_id . '-' . $chunk_name . '.json';
        if ( ! stagebridge_write_local_file_atomic( $path, wp_json_encode( is_array( $data ) ? $data : array() ) ) ) {
            return new WP_Error( 'job_chunk_write_failed', 'Could not save a StageBridge job checkpoint.' );
        }

        return $path;
    }

    /**
     * Read a resumable operation data chunk.
     *
     * @param string $path
     * @return array|WP_Error
     */
    public function read_job_data_chunk( $path ) {
        $jobs_dir = trailingslashit( wp_normalize_path( $this->get_job_dir() ) );
        $real     = $path ? realpath( $path ) : false;
        if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), $jobs_dir ) ) {
            return new WP_Error( 'job_chunk_missing', 'A StageBridge job checkpoint is missing. Please restart the operation.' );
        }

        $data = wp_json_file_decode( $real, array( 'associative' => true ) );
        return is_array( $data ) ? $data : new WP_Error( 'job_chunk_invalid', 'A StageBridge job checkpoint could not be read.' );
    }

    /**
     * Build a baseline-aware file copy plan using cheap metadata first.
     *
     * A plan lets push/sync avoid hashing and copying every file. When the
     * baseline has mtime data, unchanged files are skipped with only size/mtime
     * checks. Hashing is reserved for possible conflicts when cheap metadata
     * is not enough to decide safely.
     *
     * @param string $source
     * @param string $dest
     * @param array  $baseline
     * @param array  $excludes
     * @param string $mode push|sync
     * @param bool   $force_overwrite
     * @param callable|null $progress_callback Optional callback receiving checked count and relative path.
     * @param array  $relative_roots Optional source-relative roots to scan.
     * @return array|WP_Error
     */
    public function build_changed_file_plan( $source, $dest, $baseline, $excludes = array(), $mode = 'push', $force_overwrite = false, $progress_callback = null, $relative_roots = array() ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        $dest_real   = realpath( rtrim( $dest, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source path not found: ' . $source );
        }
        if ( false === $dest_real || ! is_dir( $dest_real ) ) {
            return new WP_Error( 'dest_missing', 'Destination path not found: ' . $dest );
        }

        $source_base = rtrim( $source_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $dest_base   = rtrim( $dest_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $baseline    = is_array( $baseline ) ? $baseline : array();

        $plan = array(
            'baseline_available' => ! empty( $baseline ),
            'checked'            => 0,
            'copy_paths'         => array(),
            'conflict_paths'     => array(),
            'equal_paths'        => array(),
            'production_only_paths' => array(),
            'source_changed'     => 0,
            'dest_changed'       => 0,
            'new_files'          => 0,
            'unchanged'          => 0,
        );

        try {
            $iterators = $this->build_source_file_iterators( $source_base, $relative_roots );
            if ( is_wp_error( $iterators ) ) {
                return $iterators;
            }
            $seen = array();
            foreach ( $iterators as $it ) {
                foreach ( $it as $file ) {
                    if ( ! $file->isFile() ) continue;
                    $source_path = $file->getRealPath();
                    if ( ! $source_path || isset( $seen[ $source_path ] ) ) continue;
                    $seen[ $source_path ] = true;
                    if ( $this->is_excluded_path( $source_path, $source_base, $excludes ) ) continue;

                    $relative    = str_replace( '\\', '/', substr( $source_path, strlen( $source_base ) ) );
                    $dest_path   = $dest_base . $relative;
                    $dest_exists = is_file( $dest_path );
                    $base_sig    = isset( $baseline[ $relative ] ) && is_array( $baseline[ $relative ] ) ? $baseline[ $relative ] : array();
                    $source_base_sig = $this->baseline_signature_for_side(
                        $base_sig,
                        'push' === $mode ? 'staging' : 'production'
                    );
                    $dest_base_sig = $this->baseline_signature_for_side(
                        $base_sig,
                        'push' === $mode ? 'production' : 'staging'
                    );
                    $source_meta = array(
                        'size'  => (int) $file->getSize(),
                        'mtime' => (int) $file->getMTime(),
                        'ctime' => (int) $file->getCTime(),
                    );

                    $plan['checked']++;
                    if ( is_callable( $progress_callback ) && 0 === $plan['checked'] % 250 ) {
                        call_user_func( $progress_callback, (int) $plan['checked'], $relative );
                    }

                    if ( empty( $base_sig ) ) {
                        $plan['new_files']++;
                        if ( ! is_file( $dest_path ) ) {
                            $plan['copy_paths'][] = $relative;
                        } elseif ( ! $this->file_has_changed( $source_path, $dest_path ) ) {
                            $plan['equal_paths'][] = $relative;
                            $plan['unchanged']++;
                        } elseif ( 'push' === $mode && ! $force_overwrite ) {
                            $plan['conflict_paths'][] = $relative;
                        } else {
                            $plan['copy_paths'][] = $relative;
                        }
                        continue;
                    }

                    $has_baseline_metadata = isset( $source_base_sig['size'], $source_base_sig['mtime'] );
                    $source_meta_matches   = $has_baseline_metadata && $this->signatures_match( $source_meta, $source_base_sig );
                    if ( $source_meta_matches ) {
                        if ( 'push' === $mode && ! $force_overwrite ) {
                            $dest_meta    = $dest_exists ? $this->get_file_metadata( $dest_path ) : array();
                            $dest_changed = ! $dest_exists || ! $this->signatures_match( $dest_meta, $dest_base_sig );
                            if ( $dest_changed ) {
                                $plan['dest_changed']++;
                                $plan['production_only_paths'][] = $relative;
                            }
                            $plan['unchanged']++;
                            continue;
                        }

                        $dest_meta    = $dest_exists ? $this->get_file_metadata( $dest_path ) : array();
                        $dest_changed = ! $dest_exists || ! $this->signatures_match( $dest_meta, $dest_base_sig );
                        if ( $dest_changed ) {
                            $plan['dest_changed']++;
                        }

                        if ( 'sync' === $mode || $force_overwrite ) {
                            if ( $dest_changed ) {
                                $plan['copy_paths'][] = $relative;
                            } else {
                                $plan['unchanged']++;
                            }
                            continue;
                        }
                    }

                    $include_hash = ! empty( $source_base_sig['hash'] ) || ! empty( $dest_base_sig['hash'] );
                    $source_sig   = $source_meta_matches ? $source_meta : $this->get_file_signature( $source_path, $include_hash );
                    $dest_sig     = $dest_exists ? $this->get_file_signature( $dest_path, $include_hash ) : array();
                    $source_changed = ! $this->signatures_match( $source_sig, $source_base_sig );
                    $dest_changed   = ! $dest_exists || ! $this->signatures_match( $dest_sig, $dest_base_sig );

                    if ( $source_changed ) $plan['source_changed']++;
                    if ( $dest_changed )   $plan['dest_changed']++;

                    if ( 'sync' === $mode ) {
                        if ( $source_changed || $dest_changed ) {
                            $plan['copy_paths'][] = $relative;
                        } else {
                            $plan['unchanged']++;
                        }
                        continue;
                    }

                    if ( ! $source_changed ) {
                        if ( $dest_changed ) {
                            if ( $force_overwrite ) {
                                $plan['copy_paths'][] = $relative;
                                continue;
                            }
                            $plan['production_only_paths'][] = $relative;
                        }
                        $plan['unchanged']++;
                        continue;
                    }

                    if ( $dest_changed && ! $force_overwrite ) {
                        if ( ! is_file( $dest_path ) ) {
                            $plan['conflict_paths'][] = $relative;
                            continue;
                        }
                        $source_full = $this->get_file_signature( $source_path, true );
                        $dest_full   = $this->get_file_signature( $dest_path, true );
                        if ( ! $this->signatures_match( $source_full, $dest_full ) ) {
                            $plan['conflict_paths'][] = $relative;
                            continue;
                        }
                        $plan['equal_paths'][] = $relative;
                        $plan['unchanged']++;
                        continue;
                    }

                    $plan['copy_paths'][] = $relative;
                }
            }
            if ( is_callable( $progress_callback ) ) {
                call_user_func( $progress_callback, (int) $plan['checked'], '' );
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'smart_file_plan_failed', 'Cannot build smart file plan: ' . $e->getMessage() );
        }

        $plan['copy_paths']     = array_values( array_unique( $plan['copy_paths'] ) );
        $plan['conflict_paths'] = array_values( array_unique( $plan['conflict_paths'] ) );
        $plan['equal_paths']    = array_values( array_unique( $plan['equal_paths'] ) );
        $plan['production_only_paths'] = array_values( array_unique( $plan['production_only_paths'] ) );

        return $plan;
    }

    public function copy_planned_files( $source, $dest, $paths, $progress_callback = null, $request_budget = null, $return_details = false ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source path not found: ' . $source );
        }

        $source_base = rtrim( $source_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $dest_base   = rtrim( $dest, '/\\' ) . DIRECTORY_SEPARATOR;
        if ( ! wp_mkdir_p( $dest_base ) ) {
            return new WP_Error( 'dest_create', 'Could not create destination: ' . $dest );
        }

        $normalized = array();
        foreach ( (array) $paths as $path ) {
            $record   = is_array( $path ) ? $path : array( 'path' => $path );
            $relative = ltrim( str_replace( '\\', '/', (string) ( $record['path'] ?? '' ) ), '/' );
            if ( '' === $relative || isset( $normalized[ $relative ] ) ) {
                continue;
            }
            $record['path'] = $relative;
            $normalized[ $relative ] = $record;
        }
        $paths = array_values( $normalized );

        $total  = count( $paths );
        $done   = 0;
        $copied = 0;
        $failed = array();

        foreach ( $paths as $record ) {
            if ( $request_budget instanceof StageBridge_Request_Budget && $request_budget->should_yield( $done ) ) {
                break;
            }
            $relative = $record['path'];
            $source_path = $source_base . $relative;
            $dest_path   = $dest_base . $relative;
            $source_check = realpath( $source_path );
            $source_signature = array();
            $already_applied  = false;
            if ( ! $source_check || 0 !== strpos( $source_check, $source_base ) || ! is_file( $source_check ) ) {
                $failed[] = $relative;
                $done++;
                continue;
            }

            if ( ! empty( $record['signature'] ) ) {
                $source_signature = $this->get_file_signature( $source_check, true );
                if ( ! $this->signatures_match( $source_signature, $record['signature'] ) ) {
                    return new WP_Error(
                        'push_source_file_changed',
                        'Staging changed while the push was running. Restart the push so StageBridge can prepare a fresh safety plan.',
                        array( 'path' => $relative )
                    );
                }
            }
            if ( array_key_exists( 'dest_exists', $record ) ) {
                $dest_exists = is_file( $dest_path );
                if ( (bool) $record['dest_exists'] !== $dest_exists ) {
                    $current_dest = $dest_exists ? $this->get_file_signature( $dest_path, true ) : array();
                    if ( $dest_exists && ! empty( $source_signature ) && $this->signatures_match( $current_dest, $source_signature ) ) {
                        $already_applied = true;
                    } else {
                        return new WP_Error( 'push_destination_file_changed', 'Production changed after the push plan was prepared. Restart the push to protect the new live change.', array( 'path' => $relative ) );
                    }
                }
                if ( ! $already_applied && $dest_exists && ! empty( $record['dest_signature'] ) ) {
                    $current_dest = $this->get_file_signature( $dest_path, true );
                    if ( ! $this->signatures_match( $current_dest, $record['dest_signature'] ) ) {
                        if ( ! empty( $source_signature ) && $this->signatures_match( $current_dest, $source_signature ) ) {
                            $already_applied = true;
                        } else {
                            return new WP_Error( 'push_destination_file_changed', 'Production changed after the push plan was prepared. Restart the push to protect the new live change.', array( 'path' => $relative ) );
                        }
                    }
                }
            }

            if ( $already_applied ) {
                $copied++;
            } else {
                $copied_result = $this->copy_file_preserving_mtime( $source_check, $dest_path, $dest_base );
                if ( true === $copied_result ) {
                    $copied++;
                } else {
                    $failed[] = $relative;
                    StageBridge_Progress::log( 'Copy failed: ' . $relative, 'warning', 'filesystem' );
                }
            }

            $done++;
            if ( $progress_callback && ( 0 === $done % 50 || $done === $total ) ) {
                call_user_func( $progress_callback, $done, $total, basename( $relative ) );
            }
        }

        StageBridge_Progress::log( "Smart file plan copied {$copied}/{$done} processed changed file(s).", 'info', 'filesystem' );

        if ( ! empty( $failed ) ) {
            return new WP_Error(
                'planned_file_copy_failed',
                sprintf( '%d of %d processed file copies failed.', count( $failed ), $done ),
                array( 'failed_paths' => array_slice( $failed, 0, 50 ) )
            );
        }

        if ( $return_details ) {
            return array(
                'copied'    => $copied,
                'processed' => $done,
                'yielded'   => $done < $total,
            );
        }

        return $copied;
    }

    public function create_planned_file_records( $source, $relative_paths, $dest = '', $verify_destination = true ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Cannot snapshot the planned files because the source path is unavailable.' );
        }
        $source_base = trailingslashit( wp_normalize_path( $source_real ) );
        $dest_base = $dest ? trailingslashit( wp_normalize_path( $dest ) ) : '';
        $records = array();
        foreach ( array_values( array_unique( (array) $relative_paths ) ) as $relative ) {
            $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
            $real = realpath( $source_base . $relative );
            if ( '' === $relative || false === $real || 0 !== strpos( wp_normalize_path( $real ), $source_base ) || ! is_file( $real ) ) {
                return new WP_Error( 'planned_source_missing', 'A file changed while StageBridge was preparing the push plan: ' . $relative );
            }
            $record = array(
                'path'      => $relative,
                'signature' => $this->get_file_signature( $real, true ),
            );
            if ( $dest_base && $verify_destination ) {
                $dest_path = $dest_base . $relative;
                $record['dest_exists'] = is_file( $dest_path );
                $record['dest_signature'] = is_file( $dest_path ) ? $this->get_file_signature( $dest_path, true ) : array();
            }
            $records[] = $record;
        }
        return $records;
    }

    /**
     * Advance a shared file baseline only for paths known to be reconciled.
     */
    public function merge_file_baseline( $baseline, $source, $set_paths = array(), $delete_paths = array(), $site_root = '', $destination = '', $mode = 'push' ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Cannot update file baseline because the source path is unavailable.' );
        }

        $manifest    = is_array( $baseline ) ? $baseline : array();
        $source_base = trailingslashit( wp_normalize_path( $source_real ) );
        $destination_real = $destination ? realpath( rtrim( $destination, '/\\' ) ) : false;
        $destination_base = false !== $destination_real
            ? trailingslashit( wp_normalize_path( $destination_real ) )
            : '';

        foreach ( array_unique( (array) $set_paths ) as $relative ) {
            $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
            $path     = $source_base . $relative;
            $real     = realpath( $path );
            if ( '' === $relative || false === $real || 0 !== strpos( wp_normalize_path( $real ), $source_base ) || ! is_file( $real ) ) {
                continue;
            }
            $destination_path = $destination_base ? $destination_base . $relative : '';
            if ( $destination_path && is_file( $destination_path ) ) {
                $manifest[ $relative ] = array(
                    'production' => $this->get_file_metadata( 'sync' === $mode ? $real : $destination_path ),
                    'staging'    => $this->get_file_metadata( 'sync' === $mode ? $destination_path : $real ),
                );
            } else {
                $manifest[ $relative ] = $this->get_file_signature( $real, false );
            }
        }

        foreach ( array_unique( (array) $delete_paths ) as $relative ) {
            unset( $manifest[ ltrim( wp_normalize_path( (string) $relative ), '/' ) ] );
        }

        return $this->write_file_baseline(
            $manifest,
            $site_root,
            array_merge( (array) $set_paths, (array) $delete_paths )
        );
    }

    public function is_relative_path_excluded( $relative, $excludes = array() ) {
        return $this->is_excluded( $relative, $excludes );
    }

    /**
     * Compare staging/prod against the stored production baseline.
     *
     * @param string $staging_dir
     * @param string $prod_dir
     * @param array  $baseline
     * @param array  $excludes
     * @return array|WP_Error
     */
    public function detect_push_conflicts( $staging_dir, $prod_dir, $baseline, $excludes = array() ) {
        $staging_real = realpath( rtrim( $staging_dir, '/\\' ) );
        $prod_real    = realpath( rtrim( $prod_dir, '/\\' ) );
        if ( false === $staging_real || ! is_dir( $staging_real ) ) {
            return new WP_Error( 'source_missing', 'Staging path not found: ' . $staging_dir );
        }
        if ( false === $prod_real || ! is_dir( $prod_real ) ) {
            return new WP_Error( 'dest_missing', 'Production path not found: ' . $prod_dir );
        }

        $staging_base = rtrim( $staging_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $prod_base    = rtrim( $prod_real, '/\\' ) . DIRECTORY_SEPARATOR;
        $baseline     = is_array( $baseline ) ? $baseline : array();

        $summary = array(
            'baseline_available' => ! empty( $baseline ),
            'staging_only'       => 0,
            'production_only'    => 0,
            'both_changed'       => 0,
            'conflict_paths'     => array(),
            'examples'           => array(),
        );

        if ( empty( $baseline ) ) {
            return $summary;
        }

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $staging_base, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                $staging_path = $file->getRealPath();
                if ( $this->is_excluded_path( $staging_path, $staging_base, $excludes ) ) continue;

                $relative = str_replace( '\\', '/', substr( $staging_path, strlen( $staging_base ) ) );
                $prod_path = $prod_base . $relative;
                if ( ! is_file( $prod_path ) ) continue;

                if ( empty( $baseline[ $relative ] ) ) {
                    if ( $this->file_has_changed( $staging_path, $prod_path ) ) {
                        $summary['both_changed']++;
                        $summary['conflict_paths'][] = $relative;
                        $this->add_conflict_example( $summary, 'both_new', $relative );
                    }
                    continue;
                }

                $baseline_sig = is_array( $baseline[ $relative ] ) ? $baseline[ $relative ] : array();
                if ( empty( $baseline_sig ) ) {
                    continue;
                }
                $staging_baseline_sig = $this->baseline_signature_for_side( $baseline_sig, 'staging' );
                $production_baseline_sig = $this->baseline_signature_for_side( $baseline_sig, 'production' );

                $staging_meta = array(
                    'size'  => (int) $file->getSize(),
                    'mtime' => (int) $file->getMTime(),
                    'ctime' => (int) $file->getCTime(),
                );
                $prod_meta = $this->get_file_metadata( $prod_path );

                $has_staging_metadata = isset( $staging_baseline_sig['size'], $staging_baseline_sig['mtime'] );
                $has_production_metadata = isset( $production_baseline_sig['size'], $production_baseline_sig['mtime'] );
                $staging_changed = $has_staging_metadata ? ! $this->signatures_match( $staging_meta, $staging_baseline_sig ) : true;
                $prod_changed = $has_production_metadata ? ! $this->signatures_match( $prod_meta, $production_baseline_sig ) : true;

                if ( $staging_changed && $prod_changed ) {
                    // Hash only ambiguous candidates. The baseline itself stays
                    // metadata-only, avoiding a full-site hashing pass.
                    $staging_sig  = $this->get_file_signature( $staging_path, true );
                    $prod_sig     = $this->get_file_signature( $prod_path, true );
                    if ( ! $this->signatures_match( $staging_sig, $prod_sig ) ) {
                        $summary['both_changed']++;
                        $summary['conflict_paths'][] = $relative;
                        $this->add_conflict_example( $summary, 'both_changed', $relative );
                    }
                } elseif ( $staging_changed ) {
                    $summary['staging_only']++;
                } elseif ( $prod_changed ) {
                    $summary['production_only']++;
                    $summary['conflict_paths'][] = $relative;
                    $this->add_conflict_example( $summary, 'production_only', $relative );
                }
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'conflict_scan_fail', 'Cannot scan file conflicts: ' . $e->getMessage() );
        }

        return $summary;
    }

    public function delete_stale_files_from_baseline( $source, $dest, $baseline, $excludes = array(), $force_delete_changed = false, $candidate_paths = array(), $mode = 'push' ) {
        $source_real = realpath( rtrim( $source, '/\\' ) );
        $dest_real   = realpath( rtrim( $dest, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source path not found: ' . $source );
        }
        if ( false === $dest_real || ! is_dir( $dest_real ) ) {
            return new WP_Error( 'dest_missing', 'Destination path not found: ' . $dest );
        }

        $source_base = rtrim( str_replace( '\\', '/', $source_real ), '/' ) . '/';
        $dest_base   = rtrim( str_replace( '\\', '/', $dest_real ), '/' ) . '/';
        $baseline    = is_array( $baseline ) ? $baseline : array();
        $deleted     = 0;
        $skipped     = 0;
        $deleted_paths = array();
        $skipped_paths = array();
        $candidate_paths = array_values( array_filter( array_map( function( $relative ) {
            return ltrim( wp_normalize_path( (string) $relative ), '/' );
        }, (array) $candidate_paths ) ) );

        if ( ! empty( $candidate_paths ) ) {
            $candidate_map = array_fill_keys( $candidate_paths, true );
            $baseline = array_intersect_key( $baseline, $candidate_map );
        }

        foreach ( $baseline as $relative => $signature ) {
            $relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
            if ( '' === $relative || $this->is_excluded( $relative, $excludes ) ) continue;
            if ( ! $this->is_safe_stale_delete_path( $relative ) ) continue;

            $source_path = $source_base . $relative;
            $dest_path   = $dest_base . $relative;

            if ( file_exists( $source_path ) || ! is_file( $dest_path ) ) continue;
            if ( ! $this->source_stale_delete_allowed( $source_base, $relative ) ) continue;

            $dest_signature = $this->baseline_signature_for_side(
                $signature,
                'sync' === $mode ? 'staging' : 'production'
            );
            if ( ! $force_delete_changed && ! $this->signatures_match( $this->get_file_signature( $dest_path, ! empty( $dest_signature['hash'] ) ), $dest_signature ) ) {
                $skipped++;
                $skipped_paths[] = $relative;
                continue;
            }

            if ( wp_delete_file( $dest_path ) ) {
                $deleted++;
                $deleted_paths[] = $relative;
                $this->delete_empty_stale_parent_dirs( $dest_base, $relative );
            }
        }

        if ( $deleted || $skipped ) {
            StageBridge_Progress::log(
                "Stale file cleanup: deleted {$deleted}" . ( $skipped ? ", skipped {$skipped} changed production file(s)" : '' ) . '.',
                $skipped ? 'warning' : 'info',
                'filesystem'
            );
        }

        return array(
            'deleted' => $deleted,
            'skipped' => $skipped,
            'deleted_paths' => $deleted_paths,
            'skipped_paths' => $skipped_paths,
        );
    }

    private function is_safe_stale_delete_path( $relative ) {
        $relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
        if ( preg_match( '#(^|/)(wp-config\.php|\.htaccess|index\.php|wp-load\.php|wp-settings\.php|wp-login\.php|wp-blog-header\.php)$#i', $relative ) ) {
            return false;
        }

        $safe_prefixes = array_merge(
            stagebridge_content_code_relative_prefixes(),
            array( trailingslashit( stagebridge_uploads_relative_path() ) )
        );

        foreach ( $safe_prefixes as $prefix ) {
            if ( 0 === strpos( $relative, $prefix ) ) {
                return true;
            }
        }

        return false;
    }

    private function source_stale_delete_allowed( $source_base, $relative ) {
        $relative = ltrim( str_replace( '\\', '/', $relative ), '/' );

        $uploads_prefix = trailingslashit( stagebridge_uploads_relative_path() );
        if ( 0 === strpos( $relative, $uploads_prefix ) ) {
            return is_dir( dirname( rtrim( $source_base, '/' ) . '/' . $relative ) );
        }

        foreach ( stagebridge_content_code_relative_prefixes() as $prefix ) {
            if ( 0 !== strpos( $relative, $prefix ) ) {
                continue;
            }

            if ( ! is_dir( rtrim( $source_base, '/' ) . '/' . rtrim( $prefix, '/' ) ) ) {
                return false;
            }

            $rest = substr( $relative, strlen( $prefix ) );
            $parts = explode( '/', $rest );
            if ( empty( $parts[0] ) ) {
                return false;
            }

            $package_dir = rtrim( $source_base, '/' ) . '/' . $prefix . $parts[0];
            if ( ! is_dir( $package_dir ) ) {
                return true;
            }

            return count( $parts ) > 2 && is_dir( dirname( rtrim( $source_base, '/' ) . '/' . $relative ) );
        }

        return false;
    }

    private function delete_empty_stale_parent_dirs( $dest_base, $relative ) {
        $relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
        $stop_dirs = array_map( 'untrailingslashit', array_merge(
            stagebridge_content_code_relative_prefixes(),
            array( stagebridge_uploads_relative_path() )
        ) );
        $content_root = trim( stagebridge_content_relative_path(), '/' );

        $dir = dirname( rtrim( $dest_base, '/' ) . '/' . $relative );
        $dest_base = rtrim( str_replace( '\\', '/', $dest_base ), '/' );
        while ( is_dir( $dir ) ) {
            $normalized = ltrim( str_replace( '\\', '/', substr( $dir, strlen( $dest_base ) ) ), '/' );
            if ( in_array( $normalized, $stop_dirs, true ) || '' === $normalized || $content_root === $normalized ) {
                break;
            }
            $filesystem = $this->get_wp_filesystem();
            if ( is_wp_error( $filesystem ) || ! $filesystem->rmdir( $dir ) ) {
                break;
            }
            $dir = dirname( $dir );
        }
    }

    // ----------------------------------------------------------------
    // Directory copy
    // ----------------------------------------------------------------

    /**
     * Recursively copy $source to $dest, honouring $excludes.
     *
     * @param string        $source
     * @param string        $dest
     * @param array         $excludes          Paths relative to the current WordPress root.
     * @param callable|null $progress_callback fn( $done, $total, $filename )
     * @param bool          $incremental       Only copy files whose content differs.
     * @param bool          $delete_extra      Delete destination files missing from source.
     * @return int|WP_Error Files copied, or WP_Error.
     */
    public function copy_directory( $source, $dest, $excludes = array(), $progress_callback = null, $incremental = false, $delete_extra = false ) {
        $source = rtrim( $source, '/\\' ) . DIRECTORY_SEPARATOR;
        $dest   = rtrim( $dest,   '/\\' ) . DIRECTORY_SEPARATOR;

        if ( ! is_dir( $source ) ) {
            return new WP_Error( 'source_missing', 'Source directory not found: ' . $source );
        }
        if ( ! wp_mkdir_p( $dest ) ) {
            return new WP_Error( 'dest_create', 'Could not create destination: ' . $dest );
        }

        // Pass 1 — count only. No array built, minimal memory use.
        $total = $this->count_files( $source, $excludes );
        if ( is_wp_error( $total ) ) {
            return $total;
        }

        StageBridge_Progress::log(
            $incremental ? "File count: {$total} files to compare." : "File count: {$total} files to copy.",
            'info',
            'filesystem'
        );

        // Pass 2 — stream copy directly, no array.
        $processed = 0;
        $copied    = 0;
        $skipped   = 0;
        $errors    = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source, RecursiveDirectoryIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ( $it as $item ) {
                if ( $item->isDir() ) continue;
                $real_path   = $item->getRealPath();
                if ( $this->is_excluded_path( $real_path, $source, $excludes ) ) continue;

                $relative  = substr( $real_path, strlen( $source ) );
                $dest_path = $dest . $relative;
                if ( $incremental && ! $this->file_has_changed( $real_path, $dest_path ) ) {
                    $skipped++;
                } else {
                    $copied_result = $this->copy_file_preserving_mtime( $real_path, $dest_path, $dest );
                    if ( true === $copied_result ) {
                        $copied++;
                    } else {
                        $errors++;
                        StageBridge_Progress::log( 'Copy failed: ' . $relative, 'warning', 'filesystem' );
                    }
                }

                $processed++;
                if ( $progress_callback && ( $processed % 50 === 0 || $processed === $total ) ) {
                    call_user_func( $progress_callback, $processed, $total, basename( $real_path ) );
                }
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'copy_exception', 'Copy error: ' . $e->getMessage() );
        }

        $deleted = 0;
        if ( $delete_extra ) {
            $deleted = $this->delete_extra_files( $source, $dest, $excludes );
        }

        StageBridge_Progress::log(
            "Compared {$processed}/{$total} files; copied {$copied}" .
            ( $skipped ? ", skipped {$skipped} unchanged" : '' ) .
            ( $deleted ? ", deleted {$deleted} stale" : '' ) .
            ( $errors ? " ({$errors} failed)" : '' ),
            'info', 'filesystem'
        );
        if ( $errors ) {
            return new WP_Error(
                'directory_copy_incomplete',
                sprintf( '%d file(s) could not be copied. The operation stopped to avoid an incomplete site.', $errors )
            );
        }
        return $copied;
    }

    // ----------------------------------------------------------------
    // ZIP
    // ----------------------------------------------------------------

    /**
     * Create a ZIP archive of $source.
     *
     * @param string        $source
     * @param string        $dest_zip
     * @param array         $excludes
     * @param callable|null $progress_callback fn( $done, $total, $filename )
     * @return string|WP_Error Path to ZIP, or WP_Error.
     */
    public function zip_directory( $source, $dest_zip, $excludes = array(), $progress_callback = null ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error(
                'no_zip',
                'The ZipArchive PHP extension is not available on this server. ' .
                'Contact your host to enable it, or use a Database-Only backup in the meantime.'
            );
        }

        $source_real = realpath( rtrim( $source, '/\\' ) );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found or unreadable: ' . $source );
        }

        $zip_dir = dirname( $dest_zip );
        if ( ! wp_mkdir_p( $zip_dir ) ) {
            return new WP_Error( 'zip_dir_create', 'Cannot create ZIP directory: ' . $zip_dir );
        }
        if ( ! wp_is_writable( $zip_dir ) ) {
            return new WP_Error( 'zip_not_writable', 'ZIP directory is not writable: ' . $zip_dir );
        }

        // Pass 1 — count only. Iterates file system once with no array storage.
        $total = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                if ( ! $this->is_excluded_path( $file->getRealPath(), $source_real, $excludes ) ) $total++;
            }
        } catch ( Exception $e ) {
            return new WP_Error( 'count_fail', 'Cannot count files: ' . $e->getMessage() );
        }

        StageBridge_Progress::log( "File count: {$total} files to zip.", 'info', 'backup' );

        // Open ZIP.
        $zip = new ZipArchive();
        $rc  = $zip->open( $dest_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE );
        if ( true !== $rc ) {
            $reasons = array(
                ZipArchive::ER_EXISTS => 'File already exists.',
                ZipArchive::ER_INVAL  => 'Invalid argument.',
                ZipArchive::ER_MEMORY => 'Memory allocation failure.',
                ZipArchive::ER_NOENT  => 'No such file.',
                ZipArchive::ER_OPEN   => 'Cannot open file — check permissions.',
                ZipArchive::ER_READ   => 'Read error.',
                ZipArchive::ER_SEEK   => 'Seek error.',
            );
            return new WP_Error(
                'zip_open',
                'Cannot create ZIP at ' . $dest_zip . ': ' . ( $reasons[ $rc ] ?? 'Error code ' . $rc )
            );
        }

        // Pass 2 — stream directly into ZIP. No array, constant memory use.
        $done   = 0;
        $errors = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $file ) {
                if ( ! $file->isFile() ) continue;
                $real        = $file->getRealPath();
                if ( $this->is_excluded_path( $real, $source_real, $excludes ) ) continue;

                $relative = substr( $real, strlen( $source_real ) + 1 );

                if ( ! @$zip->addFile( $real, $relative ) ) {
                    $errors++;
                    // Only log first 20 failures to avoid flooding progress log.
                    if ( $errors <= 20 ) {
                        StageBridge_Progress::log( 'ZIP skipped: ' . $relative, 'warning', 'backup' );
                    }
                }
                $done++;

                if ( $progress_callback && ( $done % 200 === 0 || $done === $total ) ) {
                    call_user_func( $progress_callback, $done, $total, basename( $real ) );
                }

                // Flush and reopen every 5000 files to release ZipArchive's
                // internal memory buffer — critical for very large sites.
                if ( $done % 5000 === 0 ) {
                    $zip->close();
                    $zip->open( $dest_zip, ZipArchive::CREATE );
                }
            }

            $zip->close();

        } catch ( Exception $e ) {
            try { $zip->close(); } catch ( Exception $ignored ) {}
            return new WP_Error( 'zip_exception', 'ZIP exception: ' . $e->getMessage() );
        }

        if ( ! file_exists( $dest_zip ) || filesize( $dest_zip ) < 22 ) {
            return new WP_Error( 'zip_empty', 'ZIP was not created or is empty. Check disk space and permissions.' );
        }

        StageBridge_Progress::log(
            'ZIP complete: ' . $this->format_size( filesize( $dest_zip ) ) .
            ( $errors ? " ({$errors} files skipped)" : '' ),
            'info', 'backup'
        );
        return $dest_zip;
    }

    // ----------------------------------------------------------------
    // Utilities
    // ----------------------------------------------------------------

    public function delete_directory( $path ) {
        if ( ! is_dir( $path ) ) return true;
        $filesystem = $this->get_wp_filesystem();
        if ( is_wp_error( $filesystem ) ) {
            return false;
        }
        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $path, RecursiveDirectoryIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ( $files as $f ) {
                if ( $f->isDir() ) {
                    $filesystem->rmdir( $f->getRealPath() );
                } else {
                    wp_delete_file( $f->getRealPath() );
                }
            }
        } catch ( Exception $e ) {
            StageBridge_Progress::log( 'delete_directory error: ' . $e->getMessage(), 'warning', 'filesystem' );
        }
        return $filesystem->rmdir( $path );
    }

    public function unzip( $zip_file, $dest ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'no_zip', 'ZipArchive is not available.' );
        }
        $zip = new ZipArchive();
        if ( true !== $zip->open( $zip_file ) ) {
            return new WP_Error( 'zip_open', 'Cannot open ZIP: ' . $zip_file );
        }
        wp_mkdir_p( $dest );
        for ( $index = 0; $index < (int) $zip->numFiles; $index++ ) {
            $name           = (string) $zip->getNameIndex( $index );
            $raw_normalized = wp_normalize_path( $name );
            $normalized     = ltrim( $raw_normalized, '/' );
            $opsys          = 0;
            $attributes     = 0;
            $zip->getExternalAttributesIndex( $index, $opsys, $attributes );
            $unix_mode = ( $attributes >> 16 ) & 0xF000;
            if (
                '' === $normalized ||
                0 === strpos( $raw_normalized, '/' ) ||
                preg_match( '#(^|/)\.\.(/|$)#', $normalized ) ||
                preg_match( '#^[A-Za-z]:/#', $normalized ) ||
                0xA000 === $unix_mode
            ) {
                $zip->close();
                return new WP_Error( 'unsafe_zip_entry', 'The ZIP contains an unsafe path and cannot be extracted.' );
            }
            if ( ! $zip->extractTo( $dest, array( $name ) ) ) {
                $zip->close();
                return new WP_Error( 'zip_extract_failed', 'Could not extract ZIP entry: ' . $normalized );
            }
        }
        $zip->close();
        return true;
    }

    public function get_directory_size( $path ) {
        if ( ! is_dir( $path ) ) return 0;
        $size = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $path, RecursiveDirectoryIterator::SKIP_DOTS )
            );
            foreach ( $it as $f ) $size += $f->getSize();
        } catch ( Exception $e ) {}
        return $size;
    }

    public function format_size( $bytes ) {
        $units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
        $i = 0;
        while ( $bytes >= 1024 && $i < count( $units ) - 1 ) { $bytes /= 1024; $i++; }
        return round( $bytes, 2 ) . ' ' . $units[ $i ];
    }

    public function write_file( $path, $content ) {
        return stagebridge_write_local_file( $path, $content );
    }

    public function protect_directory( $dir ) {
        wp_mkdir_p( $dir );
        if ( ! file_exists( $dir . '/.htaccess' ) ) {
            stagebridge_write_local_file( $dir . '/.htaccess', "Options -Indexes\nDeny from all\n" );
        }
        if ( ! file_exists( $dir . '/index.php' ) ) {
            stagebridge_write_local_file( $dir . '/index.php', "<?php // Silence is golden.\n" );
        }
    }

    private function add_preview_example( &$summary, $type, $relative ) {
        if ( count( $summary['examples'] ) >= 12 ) return;
        $summary['examples'][] = array(
            'type' => $type,
            'path' => str_replace( '\\', '/', $relative ),
        );
    }

    private function add_conflict_example( &$summary, $type, $relative ) {
        if ( count( $summary['examples'] ) >= 12 ) return;
        $summary['examples'][] = array(
            'type' => $type,
            'path' => str_replace( '\\', '/', $relative ),
        );
    }

    // ----------------------------------------------------------------
    // Private helpers
    // ----------------------------------------------------------------

    private function build_source_file_iterators( $source_base, $relative_roots = array() ) {
        $source_base = trailingslashit( wp_normalize_path( $source_base ) );
        $source_real = realpath( $source_base );
        if ( false === $source_real || ! is_dir( $source_real ) ) {
            return new WP_Error( 'source_missing', 'Source not found: ' . $source_base );
        }

        $source_real = trailingslashit( wp_normalize_path( $source_real ) );
        $relative_roots = array_values( array_filter( array_map( function( $root ) {
            return trim( wp_normalize_path( (string) $root ), '/' );
        }, (array) $relative_roots ) ) );

        if ( empty( $relative_roots ) ) {
            return array(
                new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator( $source_real, RecursiveDirectoryIterator::SKIP_DOTS )
                ),
            );
        }

        $iterators = array();
        $seen_roots = array();
        foreach ( $relative_roots as $relative ) {
            if ( isset( $seen_roots[ $relative ] ) ) {
                continue;
            }
            $seen_roots[ $relative ] = true;

            $real = realpath( $source_real . $relative );
            if ( false === $real ) {
                continue;
            }

            $real_normalized = wp_normalize_path( $real );
            if ( 0 !== strpos( trailingslashit( $real_normalized ), $source_real ) && $real_normalized !== untrailingslashit( $source_real ) ) {
                continue;
            }

            if ( is_file( $real ) ) {
                $iterators[] = new ArrayIterator( array( new SplFileInfo( $real ) ) );
            } elseif ( is_dir( $real ) ) {
                $iterators[] = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator( $real, RecursiveDirectoryIterator::SKIP_DOTS )
                );
            }
        }

        return $iterators;
    }

    private function is_excluded( $rel_path, $excludes ) {
        $rel_path = ltrim( str_replace( '\\', '/', $rel_path ), '/' );
        $basename = basename( $rel_path );
        $in_code_dir = preg_match( stagebridge_content_code_relative_pattern(), $rel_path );
        foreach ( $excludes as $exclude ) {
            $exclude = ltrim( trim( str_replace( '\\', '/', $exclude ) ), '/' );
            if ( '' === $exclude ) continue;
            if ( false !== strpos( $exclude, '*' ) ) {
                if ( $in_code_dir && false === strpos( $exclude, '/' ) ) {
                    continue;
                }
                if ( fnmatch( $exclude, $rel_path ) || fnmatch( $exclude, $basename ) ) return true;
            }
            if ( 0 === strpos( $exclude, '.' ) && false === strpos( $exclude, '/' ) && false === strpos( $exclude, '*' ) ) {
                if ( substr( $basename, -strlen( $exclude ) ) === $exclude ) return true;
            }
            if ( $exclude !== '' && ( $rel_path === $exclude || strpos( $rel_path, $exclude . '/' ) === 0 ) ) return true;
        }
        return false;
    }

    private function is_excluded_path( $real_path, $source_base, $excludes ) {
        $paths = array();
        $source_base = rtrim( str_replace( '\\', '/', $source_base ), '/' ) . '/';
        $real_path   = str_replace( '\\', '/', $real_path );

        $paths[] = ltrim( str_replace( array( stagebridge_site_root_path(), '\\' ), array( '', '/' ), $real_path ), '/' );

        if ( strpos( $real_path, $source_base ) === 0 ) {
            $paths[] = ltrim( substr( $real_path, strlen( $source_base ) ), '/' );
        }

        foreach ( array_unique( $paths ) as $rel_path ) {
            if ( $this->is_excluded( $rel_path, $excludes ) ) {
                return true;
            }
        }

        if ( $this->large_file_limit > 0 && is_file( $real_path ) ) {
            $size = (int) filesize( $real_path );
            if ( $size >= $this->large_file_limit ) {
                $relative = strpos( $real_path, $source_base ) === 0
                    ? ltrim( substr( $real_path, strlen( $source_base ) ), '/' )
                    : basename( $real_path );
                $this->skipped_large_files[ $relative ] = array(
                    'path' => $relative,
                    'size' => $size,
                );
                return true;
            }
        }

        return false;
    }

    private function file_has_changed( $source_file, $dest_file ) {
        if ( ! file_exists( $dest_file ) ) return true;
        if ( ! is_file( $source_file ) || ! is_file( $dest_file ) ) return true;
        if ( filesize( $source_file ) !== filesize( $dest_file ) ) return true;

        $source_hash = is_readable( $source_file ) ? hash_file( 'sha1', $source_file ) : false;
        $dest_hash   = is_readable( $dest_file ) ? hash_file( 'sha1', $dest_file ) : false;

        if ( false === $source_hash || false === $dest_hash ) {
            return filemtime( $source_file ) > filemtime( $dest_file );
        }

        return ! hash_equals( $source_hash, $dest_hash );
    }

    private function get_file_signature( $file, $include_hash = true ) {
        $signature = array(
            'size'  => is_file( $file ) ? (int) filesize( $file ) : 0,
            'mtime' => is_file( $file ) ? (int) filemtime( $file ) : 0,
            'ctime' => is_file( $file ) ? (int) filectime( $file ) : 0,
        );
        if ( $include_hash ) {
            $signature['hash'] = is_readable( $file ) ? (string) hash_file( 'sha1', $file ) : '';
        }
        return $signature;
    }

    private function get_file_metadata( $file ) {
        if ( ! is_file( $file ) ) {
            return array();
        }

        return array(
            'size'  => (int) filesize( $file ),
            'mtime' => (int) filemtime( $file ),
            'ctime' => (int) filectime( $file ),
        );
    }

    private function get_file_inventory_metadata( $file, $relative = '' ) {
        if ( $file instanceof SplFileInfo ) {
            $path = $file->getRealPath();
            $metadata = array(
                'size'  => (int) $file->getSize(),
                'mtime' => (int) $file->getMTime(),
                'ctime' => (int) $file->getCTime(),
            );
        } else {
            $path = (string) $file;
            $metadata = array(
                'size'  => is_file( $file ) ? (int) filesize( $file ) : 0,
                'mtime' => is_file( $file ) ? (int) filemtime( $file ) : 0,
                'ctime' => is_file( $file ) ? (int) filectime( $file ) : 0,
            );
        }

        // A compact hash protects rapid same-size edits on filesystems whose
        // timestamps have only one-second precision. Keep this limited to
        // small code/text files; large files remain metadata-only.
        $relative = ltrim( wp_normalize_path( (string) $relative ), '/' );
        if ( '' !== $relative && ! empty( $path ) && is_file( $path ) && $metadata['size'] <= 512 * 1024 && $this->should_hash_baseline_path( $relative ) ) {
            $hash = sha1_file( $path );
            if ( false !== $hash ) {
                $metadata['hash'] = $hash;
            }
        }

        return $metadata;
    }

    private function file_inventory_metadata_matches( $current, $previous ) {
        if ( ! is_array( $current ) || ! is_array( $previous ) ) {
            return false;
        }
        if ( ! isset( $current['size'], $current['mtime'], $previous['size'], $previous['mtime'] ) ) {
            return false;
        }
        if ( (int) $current['size'] !== (int) $previous['size'] || (int) $current['mtime'] !== (int) $previous['mtime'] ) {
            return false;
        }
        if ( isset( $current['ctime'], $previous['ctime'] ) ) {
            if ( (int) $current['ctime'] !== (int) $previous['ctime'] ) {
                return false;
            }
        }
        if ( isset( $current['hash'], $previous['hash'] ) ) {
            return hash_equals( (string) $previous['hash'], (string) $current['hash'] );
        }

        return true;
    }

    private function should_hash_baseline_path( $relative ) {
        $relative = strtolower( ltrim( wp_normalize_path( (string) $relative ), '/' ) );
        if ( preg_match( '/\.(php|phtml|js|mjs|cjs|css|scss|sass|less|json|xml|html?|twig|txt|md|ini|conf|yml|yaml)$/', $relative ) ) {
            return true;
        }

        foreach ( stagebridge_content_code_relative_prefixes() as $prefix ) {
            if ( 0 === strpos( $relative, strtolower( trailingslashit( $prefix ) ) ) ) {
                return true;
            }
        }

        return false;
    }

    private function should_hash_baseline_file( $file, $relative ) {
        if ( $this->should_hash_baseline_path( $relative ) ) {
            return true;
        }
        $size = is_file( $file ) ? (int) filesize( $file ) : 0;
        return $size > 0 && $size <= 32 * MB_IN_BYTES;
    }

    private function baseline_signature_for_side( $signature, $side ) {
        if ( ! is_array( $signature ) ) {
            return array();
        }
        if ( isset( $signature[ $side ] ) && is_array( $signature[ $side ] ) ) {
            return $signature[ $side ];
        }
        return $signature;
    }

    private function signatures_match( $a, $b ) {
        if ( ! is_array( $a ) || ! is_array( $b ) ) return false;
        if ( isset( $a['hash'], $b['hash'] ) && '' !== $a['hash'] && '' !== $b['hash'] ) {
            return hash_equals( (string) $a['hash'], (string) $b['hash'] );
        }
        if ( isset( $a['size'], $a['mtime'], $b['size'], $b['mtime'] ) ) {
            if ( (int) $a['size'] !== (int) $b['size'] || (int) $a['mtime'] !== (int) $b['mtime'] ) {
                return false;
            }
            if ( isset( $a['ctime'], $b['ctime'] ) ) {
                return (int) $a['ctime'] === (int) $b['ctime'];
            }
            return true;
        }
        return isset( $a['size'], $b['size'] ) && (int) $a['size'] === (int) $b['size'];
    }

    private function delete_extra_files( $source, $dest, $excludes ) {
        $deleted = 0;
        $source  = rtrim( str_replace( '\\', '/', $source ), '/' ) . '/';
        $dest    = rtrim( str_replace( '\\', '/', $dest ), '/' ) . '/';

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $dest, RecursiveDirectoryIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ( $it as $item ) {
                $dest_path = str_replace( '\\', '/', $item->getRealPath() );
                $relative    = ltrim( substr( $dest_path, strlen( $dest ) ), '/' );
                if ( $this->is_excluded( $relative, $excludes ) ) continue;

                $source_path = $source . $relative;

                if ( $item->isDir() ) {
                    if ( ! is_dir( $source_path ) ) {
                        $filesystem = $this->get_wp_filesystem();
                        if ( ! is_wp_error( $filesystem ) ) {
                            $filesystem->rmdir( $dest_path );
                        }
                    }
                    continue;
                }

                if ( ! file_exists( $source_path ) ) {
                    if ( wp_delete_file( $dest_path ) ) {
                        $deleted++;
                    }
                }
            }
        } catch ( Exception $e ) {
            StageBridge_Progress::log( 'delete_extra_files error: ' . $e->getMessage(), 'warning', 'filesystem' );
        }

        return $deleted;
    }
}
