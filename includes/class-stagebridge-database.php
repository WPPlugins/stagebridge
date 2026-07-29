<?php
/**
 * StageBridge_Database — Handles all database operations: cloning tables, search/replace,
 * SQL export and import.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Database {

    /**
     * Return the configured table-size safety threshold in bytes.
     *
     * @return int
     */
    public static function get_large_table_threshold() {
        $threshold_mb = max(
            1,
            min( 102400, (int) get_option( 'stagebridge_large_table_threshold_mb', 100 ) )
        );
        $threshold = $threshold_mb * 1024 * 1024;

        /**
         * Filters the large-table safety threshold.
         *
         * @param int $threshold Size in bytes.
         */
        return max( 1024 * 1024, (int) apply_filters( 'stagebridge_large_table_threshold', $threshold ) );
    }

    /**
     * Return table names, row counts, and sizes for all tables with $prefix.
     * Used by the backup selector UI.
     *
     * @param  string $prefix
     * @return array  [ ['name'=>..., 'rows'=>..., 'size'=>..., 'engine'=>...], ... ]
     */
    public function get_table_info( $prefix ) {
        global $wpdb;
        $large_table_threshold = self::get_large_table_threshold();
        $like   = $wpdb->esc_like( $prefix ) . '%';
        $rows   = $wpdb->get_results(
            $wpdb->prepare( "SHOW TABLE STATUS LIKE %s", $like ),
            ARRAY_A
        );
        $result = array();
        foreach ( (array) $rows as $t ) {
            $table_name = isset( $t['Name'] ) ? (string) $t['Name'] : '';
            $size = (int) $t['Data_length'] + (int) $t['Index_length'];
            $is_essential = $this->is_essential_wordpress_table( $table_name, $prefix );
            $result[] = array(
                'name'   => $table_name,
                'rows'   => (int) $t['Rows'],
                'size'   => $size,
                'engine' => $t['Engine'],
                'default_selected' => $this->is_backup_table_selected_by_default( $table_name, $prefix ),
                'is_large' => $size >= $large_table_threshold,
                'is_essential' => $is_essential,
            );
        }
        return $result;
    }

    /**
     * Return tables included in automatic and default backup selections.
     *
     * Configuration and security settings remain included. Only disposable
     * operational logs, scan results, traffic data, and caches are omitted.
     *
     * @param string $prefix Database table prefix.
     * @return array
     */
    public function get_default_backup_tables( $prefix, $include_large_tables = false ) {
        $selected = array();
        $universal_exclusions = function_exists( 'stagebridge_universal_excluded_table_suffixes' )
            ? array_fill_keys( stagebridge_universal_excluded_table_suffixes(), true )
            : array();
        foreach ( $this->get_table_info( $prefix ) as $table ) {
            $table_name = (string) $table['name'];
            $suffix = 0 === strpos( $table_name, $prefix )
                ? substr( $table_name, strlen( $prefix ) )
                : $table_name;
            if (
                ! empty( $table['default_selected'] ) &&
                ! isset( $universal_exclusions[ $suffix ] ) &&
                (
                    $include_large_tables ||
                    empty( $table['is_large'] ) ||
                    ! empty( $table['is_essential'] )
                )
            ) {
                $selected[] = $table_name;
            }
        }
        return $selected;
    }

    /**
     * Return large-table omission details for a table selection.
     *
     * @param string $prefix          Source table prefix.
     * @param array  $selected_tables Selected full table names.
     * @return array
     */
    public function get_large_table_omissions( $prefix, $selected_tables ) {
        $selected = array_fill_keys( array_map( 'strval', (array) $selected_tables ), true );
        $omitted  = array();
        $size     = 0;

        foreach ( $this->get_table_info( $prefix ) as $table ) {
            if (
                empty( $table['is_large'] ) ||
                ! empty( $table['is_essential'] ) ||
                isset( $selected[ $table['name'] ] )
            ) {
                continue;
            }
            $omitted[] = array(
                'table' => (string) $table['name'],
                'size'  => (int) $table['size'],
                'rows'  => (int) $table['rows'],
            );
            $size += (int) $table['size'];
        }

        return array(
            'count'     => count( $omitted ),
            'size'      => $size,
            'threshold' => self::get_large_table_threshold(),
            'examples'  => array_slice( $omitted, 0, 12 ),
        );
    }

    /**
     * Check whether a table contains core WordPress site data.
     *
     * Core tables remain selected regardless of the automatic large-table
     * threshold. Administrators can still deliberately uncheck them in the
     * selector when performing a partial operation.
     *
     * @param string $table  Full table name.
     * @param string $prefix Database prefix for the current environment.
     * @return bool
     */
    public function is_essential_wordpress_table( $table, $prefix ) {
        $table  = (string) $table;
        $prefix = (string) $prefix;
        $suffix = 0 === strpos( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : $table;

        // Also recognize site-specific tables when a multisite base prefix is supplied.
        $suffix = preg_replace( '/^\d+_/', '', $suffix );

        return in_array(
            $suffix,
            array(
                'commentmeta',
                'comments',
                'links',
                'options',
                'postmeta',
                'posts',
                'termmeta',
                'terms',
                'term_relationships',
                'term_taxonomy',
                'usermeta',
                'users',
                'blogmeta',
                'blogs',
                'registration_log',
                'signups',
                'site',
                'sitemeta',
                'sitecategories',
            ),
            true
        );
    }

    /**
     * Check whether a table is selected by default for database backups.
     *
     * @param string $table  Full table name.
     * @param string $prefix Database table prefix.
     * @return bool
     */
    public function is_backup_table_selected_by_default( $table, $prefix ) {
        $table  = (string) $table;
        $prefix = (string) $prefix;
        $suffix = 0 === strpos( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : $table;

        if ( $this->is_stagebridge_operational_table( $table, $prefix ) ) {
            return false;
        }

        $operational_tables = array(
            'actionscheduler_logs',
            'rank_math_404_logs',
            'rank_math_redirections_cache',
            'redirection_404',
            'wfblockediplog',
            'wfblocks7',
            'wfcrawlers',
            'wffilechanges',
            'wffilemods',
            'wfhits',
            'wfhoover',
            'wfissues',
            'wfknownfilelist',
            'wflivetraffichuman',
            'wflocs',
            'wflogins',
            'wfnotifications',
            'wfpendingissues',
            'wfreversecache',
            'wfsecurityevents',
            'wfsnipcache',
            'wfstatus',
            'wftrafficrates',
        );

        return ! in_array( $suffix, $operational_tables, true );
    }

    /**
     * Check whether a table belongs to StageBridge's runtime bookkeeping.
     *
     * These tables contain backup manifests, operation locks, progress, logs,
     * and legacy state from pre-release builds. They should not be pushed,
     * synced, exported into new backups, or restored from old backups as site
     * content.
     *
     * @param string $table  Full table name.
     * @param string $prefix Database prefix for the current environment.
     * @return bool
     */
    public function is_stagebridge_operational_table( $table, $prefix = '' ) {
        $table  = trim( (string) $table, " `\t\n\r\0\x0B" );
        $prefix = (string) $prefix;
        $suffix = '' !== $prefix && 0 === strpos( $table, $prefix )
            ? substr( $table, strlen( $prefix ) )
            : $table;

        if ( in_array( $suffix, array( 'stagebridge_logs', 'stagebridge_state', 'wsp_logs', 'wsp_state' ), true ) ) {
            return true;
        }

        return (bool) preg_match( '/^(?:stagebridge_(?:logs|state|tmp_|old_|failed_))/', $suffix );
    }

    /**
     * Remove StageBridge runtime tables from a table list.
     *
     * @param array  $tables Full table names.
     * @param string $prefix Database prefix for the current environment.
     * @return array
     */
    public function filter_stagebridge_operational_tables( $tables, $prefix ) {
        return array_values( array_filter( (array) $tables, function( $table ) use ( $prefix ) {
            return ! $this->is_stagebridge_operational_table( $table, $prefix );
        } ) );
    }

    /**
     * Create fresh StageBridge runtime tables for a cloned environment.
     *
     * Runtime logs and state are intentionally not cloned from production.
     * The staging copy still needs empty tables under its own prefix.
     *
     * @param string $prefix Destination database prefix.
     * @return true|WP_Error
     */
    public function ensure_stagebridge_runtime_tables( $prefix ) {
        global $wpdb;

        $prefix = (string) $prefix;
        if ( '' === $prefix || ! preg_match( '/^[A-Za-z0-9_]+$/', $prefix ) ) {
            return new WP_Error( 'invalid_runtime_prefix', 'StageBridge could not prepare its staging database tables.' );
        }
        if ( ! stagebridge_include_wp_admin_file( 'includes/upgrade.php' ) ) {
            return new WP_Error( 'upgrade_api_unavailable', 'WordPress could not load its database upgrade tools.' );
        }

        $logs_table  = stagebridge_sql_identifier( $prefix . 'stagebridge_logs' );
        $state_table = stagebridge_sql_identifier( $prefix . 'stagebridge_state' );
        if ( '' === $logs_table || '' === $state_table ) {
            return new WP_Error( 'invalid_runtime_table', 'StageBridge could not prepare its staging database tables.' );
        }

        $logs_sql  = $wpdb->prepare( '%i', $logs_table );
        $state_sql = $wpdb->prepare( '%i', $state_table );
        $collation = $wpdb->get_charset_collate();

        dbDelta(
            "CREATE TABLE {$logs_sql} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                level VARCHAR(20) NOT NULL DEFAULT 'info',
                message TEXT NOT NULL,
                context VARCHAR(100) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY level (level)
            ) {$collation};"
        );
        dbDelta(
            "CREATE TABLE {$state_sql} (
                option_name VARCHAR(191) NOT NULL,
                option_value LONGTEXT NOT NULL,
                PRIMARY KEY (option_name)
            ) {$collation};"
        );

        if (
            $logs_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $logs_table ) ) ) ||
            $state_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $state_table ) ) )
        ) {
            return new WP_Error( 'runtime_table_create_failed', 'StageBridge could not create its staging runtime tables.' );
        }

        return true;
    }

    /** Return all table names that begin with the given prefix. */
    public function get_tables( $prefix ) {
        global $wpdb;
        $like   = $wpdb->esc_like( $prefix ) . '%';
        $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
        return (array) $tables;
    }

    /**
     * Clone tables from $source_prefix to $dest_prefix.
     * @param string     $source_prefix
     * @param string     $dest_prefix
     * @param array|null $specific_tables Specific source table names to clone (null = all with prefix).
     */
    public function clone_tables( $source_prefix, $dest_prefix, $specific_tables = null, $heartbeat_callback = null ) {
        global $wpdb;

        $source_tables = null === $specific_tables ? $this->get_tables( $source_prefix ) : (array) $specific_tables;
        if ( empty( $source_tables ) ) {
            return new WP_Error( 'no_tables', 'No source tables found for prefix: ' . $source_prefix );
        }

        foreach ( $source_tables as $source_table ) {
            $heartbeat = $this->run_optional_heartbeat( $heartbeat_callback );
            if ( is_wp_error( $heartbeat ) ) {
                return $heartbeat;
            }
            $suffix     = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;
            $source_sql = stagebridge_sql_identifier( $source_table );
            $dest_sql   = stagebridge_sql_identifier( $dest_table );
            if ( '' === $source_sql || '' === $dest_sql ) {
                return new WP_Error( 'invalid_table_name', 'Invalid table name while cloning.' );
            }

            $tmp_table = $dest_prefix . 'stagebridge_tmp_' . substr( md5( $source_table . microtime( true ) ), 0, 12 );
            $old_table = $dest_prefix . 'stagebridge_old_' . substr( md5( $dest_table . microtime( true ) ), 0, 12 );
            $tmp_sql   = stagebridge_sql_identifier( $tmp_table );
            $old_sql   = stagebridge_sql_identifier( $old_table );
            if ( '' === $tmp_sql || '' === $old_sql ) {
                return new WP_Error( 'invalid_temp_table_name', 'Could not prepare a safe temporary database table.' );
            }
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
            if ( false === $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $tmp_sql, $source_sql ) ) ) {
                return new WP_Error( 'dest_table_create_failed', 'Could not create destination table: ' . $dest_table );
            }
            if ( false === $wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $tmp_sql, $source_sql ) ) ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
                return new WP_Error( 'dest_table_copy_failed', 'Could not completely copy database table: ' . $source_table );
            }
            if ( $this->table_exists( $dest_table ) ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old_sql ) );
                $renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i, %i TO %i', $dest_sql, $old_sql, $tmp_sql, $dest_sql ) );
                if ( false !== $renamed ) {
                    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old_sql ) );
                }
            } else {
                $renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $tmp_sql, $dest_sql ) );
            }
            if ( false === $renamed ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
                return new WP_Error( 'dest_table_swap_failed', 'Could not safely activate destination table: ' . $dest_table );
            }

            StageBridge_Logger::log( "Cloned table: {$source_table} -> {$dest_table}", 'info', 'db_clone' );
            $heartbeat = $this->run_optional_heartbeat( $heartbeat_callback );
            if ( is_wp_error( $heartbeat ) ) {
                return $heartbeat;
            }
        }

        return true;
    }

    public function get_changed_tables( $source_prefix, $dest_prefix, $specific_tables = null, $heartbeat_callback = null ) {
        $source_tables = null === $specific_tables ? $this->get_tables( $source_prefix ) : (array) $specific_tables;
        $source_tables = $this->filter_stagebridge_operational_tables( $source_tables, $source_prefix );
        $changed       = array();

        foreach ( $source_tables as $source_table ) {
            $heartbeat = $this->run_optional_heartbeat( $heartbeat_callback );
            if ( is_wp_error( $heartbeat ) ) {
                return $heartbeat;
            }
            $suffix     = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;

            if ( ! $this->table_exists( $dest_table ) || $this->table_has_changed( $source_table, $dest_table ) ) {
                $changed[] = $source_table;
            }
        }

        return $changed;
    }

    public function get_changed_tables_since_baseline( $source_prefix, $dest_prefix, $specific_tables = null, $baseline = array(), $signature_key = 'source_signature', $heartbeat_callback = null ) {
        $source_tables = null === $specific_tables ? $this->get_tables( $source_prefix ) : (array) $specific_tables;
        $source_tables = $this->filter_stagebridge_operational_tables( $source_tables, $source_prefix );
        $baseline_tables = is_array( $baseline ) && isset( $baseline['tables'] ) && is_array( $baseline['tables'] )
            ? $baseline['tables']
            : array();
        $signature_key = in_array( $signature_key, array( 'source_signature', 'dest_signature', 'signature' ), true ) ? $signature_key : 'source_signature';
        $changed       = array();

        foreach ( $source_tables as $source_table ) {
            $heartbeat = $this->run_optional_heartbeat( $heartbeat_callback );
            if ( is_wp_error( $heartbeat ) ) {
                return $heartbeat;
            }

            $suffix     = substr( (string) $source_table, strlen( (string) $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;
            $base       = isset( $baseline_tables[ $suffix ] ) && is_array( $baseline_tables[ $suffix ] )
                ? $baseline_tables[ $suffix ]
                : array();

            if ( ! $this->table_exists( $source_table ) ) {
                continue;
            }

            if ( ! $this->table_exists( $dest_table ) ) {
                $changed[] = $source_table;
                continue;
            }

            $base_sig = isset( $base[ $signature_key ] ) ? (string) $base[ $signature_key ] : '';
            if ( '' === $base_sig && 'dest_signature' === $signature_key ) {
                $base_sig = isset( $base['signature'] ) ? (string) $base['signature'] : '';
            }
            if ( '' === $base_sig && 'source_signature' === $signature_key ) {
                $base_sig = isset( $base['signature'] ) ? (string) $base['signature'] : '';
            }

            if ( '' !== $base_sig ) {
                if ( ! $this->table_matches_signature( $source_table, $base_sig ) ) {
                    $changed[] = $source_table;
                }
                continue;
            }

            if ( $this->table_has_changed( $source_table, $dest_table ) ) {
                $changed[] = $source_table;
            }
        }

        return $changed;
    }

    public function clone_changed_tables( $source_prefix, $dest_prefix, $specific_tables = null, $heartbeat_callback = null ) {
        $changed = $this->get_changed_tables( $source_prefix, $dest_prefix, $specific_tables, $heartbeat_callback );
        if ( is_wp_error( $changed ) ) {
            return $changed;
        }
        if ( empty( $changed ) ) {
            return array(
                'changed' => 0,
                'total'   => null === $specific_tables ? count( $this->get_tables( $source_prefix ) ) : count( (array) $specific_tables ),
                'tables'  => array(),
            );
        }

        $result = $this->clone_tables( $source_prefix, $dest_prefix, $changed, $heartbeat_callback );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return array(
            'changed' => count( $changed ),
            'total'   => null === $specific_tables ? count( $this->get_tables( $source_prefix ) ) : count( (array) $specific_tables ),
            'tables'  => $changed,
        );
    }

    private function run_optional_heartbeat( $callback ) {
        if ( ! is_callable( $callback ) ) {
            return true;
        }

        $result = call_user_func( $callback );
        return is_wp_error( $result ) ? $result : true;
    }

    public function smart_push_table_suffixes() {
        return array(
            'posts',
            'postmeta',
            'term_relationships',
            'terms',
            'termmeta',
            'term_taxonomy',
        );
    }

    private function content_object_table_suffixes() {
        return array( 'posts', 'postmeta', 'term_relationships', 'terms', 'termmeta', 'term_taxonomy' );
    }

    public function create_push_row_baseline( $prefix, $specific_suffixes = null ) {
        global $wpdb;

        $suffixes = null === $specific_suffixes
            ? array_map( function( $table ) use ( $prefix ) {
                return substr( $table, strlen( $prefix ) );
            }, $this->filter_stagebridge_operational_tables( $this->get_tables( $prefix ), $prefix ) )
            : (array) $specific_suffixes;
        $suffixes = array_values( array_filter( array_map( 'strval', $suffixes ), function( $suffix ) use ( $prefix ) {
            return ! $this->is_stagebridge_operational_table( $prefix . $suffix, $prefix );
        } ) );
        $baseline = array(
            'created_at' => current_time( 'mysql' ),
            'tables'     => array(),
            'content_objects' => array(),
        );
        $content_suffixes     = $this->content_object_table_suffixes();
        $use_content_baseline = count( array_intersect( $content_suffixes, $suffixes ) ) === count( $content_suffixes );

        foreach ( $suffixes as $suffix ) {
            $table = $prefix . $suffix;
            if ( ! $this->table_exists( $table ) ) continue;

            $pk = $this->get_primary_key( $table );
            $signature = $this->get_table_signature( $table );
            $uses_object_baseline = $use_content_baseline && in_array( $suffix, $content_suffixes, true );
            $baseline['tables'][ $suffix ] = array(
                'primary_key' => $pk,
                'signature'   => $signature,
                'source_signature' => $signature,
                'dest_signature'   => $signature,
                'rows'        => $pk && ! $uses_object_baseline ? $this->create_row_signature_map( $table, $pk ) : array(),
            );
        }

        if ( $use_content_baseline ) {
            $baseline['content_objects'] = $this->create_push_content_object_baseline( $prefix );
        }

        return $baseline;
    }

    /**
     * Build the non-row portion of one paired table baseline.
     *
     * @param string $dest_prefix   Production/destination table prefix.
     * @param string $source_prefix Staging/source table prefix.
     * @param string $suffix        Prefix-free table name.
     * @return array
     */
    public function create_push_table_baseline_header( $dest_prefix, $source_prefix, $suffix ) {
        $suffix     = (string) $suffix;
        $dest_table = (string) $dest_prefix . $suffix;
        if ( '' === $suffix || ! $this->table_exists( $dest_table ) ) {
            return array();
        }

        $source_table     = (string) $source_prefix . $suffix;
        $dest_signature   = $this->get_table_signature( $dest_table );
        $source_signature = $this->table_exists( $source_table )
            ? $this->get_table_signature( $source_table )
            : $dest_signature;

        return array(
            'primary_key'      => $this->get_primary_key( $dest_table ),
            'signature'        => $dest_signature,
            'source_signature' => $source_signature,
            'dest_signature'   => $dest_signature,
            'rows'             => array(),
        );
    }

    /**
     * Build a bounded row-signature slice for one table.
     *
     * @param string $table
     * @param string $primary_key
     * @param int    $offset
     * @param int    $limit
     * @return array
     */
    public function create_push_row_baseline_slice( $table, $primary_key, $offset, $limit ) {
        global $wpdb;

        $offset    = max( 0, (int) $offset );
        $limit     = max( 1, min( 1000, (int) $limit ) );
        $table_sql = stagebridge_sql_identifier( $table );
        $pk_sql    = stagebridge_sql_identifier( $primary_key );
        if ( '' === $table_sql || '' === $pk_sql || ! $this->table_exists( $table ) ) {
            return array(
                'rows'        => array(),
                'processed'   => 0,
                'next_offset' => $offset,
                'done'        => true,
            );
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i ASC LIMIT %d OFFSET %d', $table_sql, $pk_sql, $limit, $offset ),
            ARRAY_A
        );
        $map = array();
        foreach ( (array) $rows as $row ) {
            if ( ! array_key_exists( $primary_key, $row ) ) {
                continue;
            }
            $map[ (string) $row[ $primary_key ] ] = $this->row_signature( $row );
        }

        $processed = count( (array) $rows );
        return array(
            'rows'        => $map,
            'processed'   => $processed,
            'next_offset' => $offset + $processed,
            'done'        => $processed < $limit,
        );
    }

    /**
     * Build a bounded row-signature slice using the primary key as a cursor.
     *
     * Keyset pagination avoids rescanning every preceding row as OFFSET grows.
     * The returned cursor is safe to checkpoint between resumable requests.
     *
     * @param string $table
     * @param string $primary_key
     * @param mixed  $after_key Null for the first slice.
     * @param int    $limit
     * @return array
     */
    public function create_push_row_baseline_slice_after_key( $table, $primary_key, $after_key, $limit ) {
        global $wpdb;

        $limit     = max( 1, min( 2000, (int) $limit ) );
        $table_sql = stagebridge_sql_identifier( $table );
        $pk_sql    = stagebridge_sql_identifier( $primary_key );
        if ( '' === $table_sql || '' === $pk_sql || ! $this->table_exists( $table ) ) {
            return array(
                'rows'      => array(),
                'processed' => 0,
                'last_key'  => $after_key,
                'done'      => true,
            );
        }

        if ( null === $after_key ) {
            $query = $wpdb->prepare(
                'SELECT * FROM %i ORDER BY %i ASC LIMIT %d',
                $table_sql,
                $pk_sql,
                $limit
            );
        } else {
            $query = $wpdb->prepare(
                'SELECT * FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d',
                $table_sql,
                $pk_sql,
                (string) $after_key,
                $pk_sql,
                $limit
            );
        }

        $rows     = $wpdb->get_results( $query, ARRAY_A );
        $map      = array();
        $last_key = $after_key;
        foreach ( (array) $rows as $row ) {
            if ( ! array_key_exists( $primary_key, $row ) ) {
                continue;
            }
            $last_key = $row[ $primary_key ];
            $map[ (string) $last_key ] = $this->row_signature( $row );
        }

        $processed = count( (array) $rows );
        return array(
            'rows'      => $map,
            'processed' => $processed,
            'last_key'  => $last_key,
            'done'      => $processed < $limit,
        );
    }

    /**
     * Return content object IDs used by the object-level smart-push baseline.
     *
     * @param string $prefix
     * @return array
     */
    public function get_push_content_object_ids( $prefix ) {
        return $this->get_post_object_ids( $prefix );
    }

    /**
     * Build the complete object-level content baseline in bounded slices.
     *
     * @param string $prefix
     * @param int    $slice_size
     * @return array
     */
    public function create_push_content_object_baseline( $prefix, $slice_size = 100 ) {
        $ids        = $this->get_push_content_object_ids( $prefix );
        $slice_size = max( 10, min( 500, (int) $slice_size ) );
        $map        = array();

        foreach ( array_chunk( $ids, $slice_size ) as $slice ) {
            $map = array_replace(
                $map,
                $this->create_push_content_object_baseline_slice( $prefix, $slice )
            );
        }

        return $map;
    }

    /**
     * Build a bounded content-object baseline slice.
     *
     * A fresh clone has matching object identities on both environments.
     * Staging values are normalized back to production during later smart-push
     * comparisons, so the production signature is the shared starting point.
     *
     * @param string $prefix
     * @param array  $post_ids
     * @return array
     */
    public function create_push_content_object_baseline_slice( $prefix, $post_ids ) {
        $map     = array();
        $entries = $this->get_post_object_entries( $prefix, $post_ids );
        foreach ( $entries as $post_id => $entry ) {
            if ( '' === (string) ( $entry['signature'] ?? '' ) ) {
                continue;
            }
            $map[ (string) $post_id ] = array(
                'signature'        => (string) $entry['signature'],
                'source_signature' => (string) $entry['signature'],
                'dest_signature'   => (string) $entry['signature'],
                'identity'         => (string) ( $entry['identity'] ?? '' ),
                'source_id'        => $post_id,
                'dest_id'          => $post_id,
            );
        }
        return $map;
    }

    public function prepare_pair_baseline( $baseline, $source_prefix, $dest_prefix ) {
        $baseline = is_array( $baseline ) ? $baseline : array();
        foreach ( (array) ( $baseline['tables'] ?? array() ) as $suffix => $entry ) {
            $source_signature = $this->get_table_signature( $source_prefix . $suffix );
            $dest_signature   = $this->get_table_signature( $dest_prefix . $suffix );
            $baseline['tables'][ $suffix ]['source_signature'] = $source_signature;
            $baseline['tables'][ $suffix ]['dest_signature']   = $dest_signature;
            $baseline['tables'][ $suffix ]['signature']        = $dest_signature;
        }

        if ( empty( $baseline['content_objects'] ) ) {
            return $baseline;
        }

        $source_objects = $this->create_post_object_signature_map( $source_prefix );
        $source_by_identity = array();
        foreach ( $source_objects as $candidate ) {
            $identity = (string) ( $candidate['identity'] ?? '' );
            if ( '' !== $identity && ! isset( $source_by_identity[ $identity ] ) ) {
                $source_by_identity[ $identity ] = $candidate;
            }
        }
        foreach ( (array) ( $baseline['content_objects'] ?? array() ) as $dest_id => $entry ) {
            $identity = (string) ( $entry['identity'] ?? '' );
            $source_entry = $source_objects[ (string) $dest_id ] ?? array();
            if ( empty( $source_entry ) && '' !== $identity && isset( $source_by_identity[ $identity ] ) ) {
                $source_entry = $source_by_identity[ $identity ];
            }
            $baseline['content_objects'][ (string) $dest_id ]['source_signature'] = (string) ( $source_entry['signature'] ?? $entry['signature'] ?? '' );
            $baseline['content_objects'][ (string) $dest_id ]['dest_signature']   = (string) ( $entry['dest_signature'] ?? $entry['signature'] ?? '' );
            $baseline['content_objects'][ (string) $dest_id ]['source_id']        = (int) ( $source_entry['source_id'] ?? $source_entry['dest_id'] ?? $dest_id );
            $baseline['content_objects'][ (string) $dest_id ]['dest_id']          = (int) $dest_id;
        }

        return $baseline;
    }

    public function write_push_baseline( $baseline, $site_root = '' ) {
        $base = $site_root ? trailingslashit( wp_normalize_path( $site_root ) ) : stagebridge_site_root_path();
        $dir  = $base . stagebridge_uploads_relative_path( 'stagebridge/baselines' );
        if ( ! wp_mkdir_p( $dir ) ) {
            return new WP_Error( 'db_baseline_dir_failed', 'Could not create the database baseline directory.' );
        }
        stagebridge_write_local_file( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        stagebridge_write_local_file( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );

        $path = trailingslashit( $dir ) . 'push-db-baseline.json';
        if ( ! stagebridge_write_local_file_atomic( $path, wp_json_encode( is_array( $baseline ) ? $baseline : array() ) ) ) {
            return new WP_Error( 'db_baseline_write_failed', 'Could not write the database baseline.' );
        }
        return array(
            'created_at' => current_time( 'mysql' ),
            'file'       => stagebridge_uploads_relative_path( 'stagebridge/baselines/push-db-baseline.json' ),
            'tables'     => count( (array) ( $baseline['tables'] ?? array() ) ),
        );
    }

    public function read_push_baseline( $stored, $site_root = '' ) {
        if ( is_array( $stored ) && isset( $stored['content_objects'], $stored['tables'] ) ) {
            return $stored;
        }
        if ( ! is_array( $stored ) || empty( $stored['file'] ) ) {
            return array();
        }

        $base    = $site_root ? trailingslashit( wp_normalize_path( $site_root ) ) : stagebridge_site_root_path();
        $allowed = $base . stagebridge_uploads_relative_path( 'stagebridge/baselines' );
        $path    = $base . ltrim( wp_normalize_path( $stored['file'] ), '/' );
        $real    = realpath( $path );
        if ( false === $real || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( trailingslashit( $allowed ) ) ) ) {
            return array();
        }
        $data = wp_json_file_decode( $real, array( 'associative' => true ) );
        return is_array( $data ) ? $data : array();
    }

    public function get_push_conflict_plan( $source_prefix, $dest_prefix, $source_tables, $baseline ) {
        $baseline_tables = is_array( $baseline ) && isset( $baseline['tables'] ) && is_array( $baseline['tables'] )
            ? $baseline['tables']
            : array();

        $plan = array(
            'smart_tables'    => array(),
            'whole_tables'    => array(),
            'conflict_tables' => array(),
            'untracked_tables'=> array(),
        );

        foreach ( (array) $source_tables as $source_table ) {
            $suffix     = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;
            $base       = isset( $baseline_tables[ $suffix ] ) && is_array( $baseline_tables[ $suffix ] )
                ? $baseline_tables[ $suffix ]
                : array();
            $has_content_baseline = ! empty( $baseline['content_objects'] ) && is_array( $baseline['content_objects'] );

            if ( ! $this->table_exists( $dest_table ) ) {
                $plan['whole_tables'][] = $source_table;
                continue;
            }

            if ( in_array( $suffix, $this->content_object_table_suffixes(), true ) && $has_content_baseline ) {
                if ( $this->get_table_columns( $source_table ) === $this->get_table_columns( $dest_table ) ) {
                    $plan['smart_tables'][] = $source_table;
                } else {
                    $plan['conflict_tables'][] = $source_table;
                }
                continue;
            }

            if ( $this->get_table_schema_signature( $source_table ) !== $this->get_table_schema_signature( $dest_table ) ) {
                $base_sig = isset( $base['signature'] ) ? (string) $base['signature'] : '';
                $dest_sig = $this->get_table_signature( $dest_table );
                if ( '' !== $base_sig && $this->table_signature_matches_baseline( $dest_sig, $base_sig ) ) {
                    $plan['whole_tables'][] = $source_table;
                } else {
                    $plan['conflict_tables'][] = $source_table;
                }
                continue;
            }

            $source_pk = $this->get_primary_key( $source_table );
            $dest_pk   = $this->get_primary_key( $dest_table );
            $base_pk   = isset( $base['primary_key'] ) ? (string) $base['primary_key'] : '';
            $base_rows = isset( $base['rows'] ) && is_array( $base['rows'] ) ? $base['rows'] : array();

            if ( $source_pk && $source_pk === $dest_pk && $source_pk === $base_pk && ! empty( $base_rows ) ) {
                $plan['smart_tables'][] = $source_table;
                continue;
            }

            $base_sig = isset( $base['signature'] ) ? (string) $base['signature'] : '';
            if ( '' === $base_sig ) {
                $plan['untracked_tables'][] = $source_table;
                continue;
            }

            $dest_sig = $this->get_table_signature( $dest_table );
            if ( $this->table_signature_matches_baseline( $dest_sig, $base_sig ) ) {
                $plan['whole_tables'][] = $source_table;
            } else {
                $plan['conflict_tables'][] = $source_table;
            }
        }

        return $plan;
    }

    public function smart_push_rows( $source_prefix, $dest_prefix, $source_tables, $baseline, $source_url, $dest_url, $source_path, $dest_path, $options = array() ) {
        global $wpdb;

        $options = wp_parse_args( $options, array(
            'protect_woocommerce_data' => true,
            'force_overwrite' => false,
            'heartbeat_callback' => null,
        ) );

        $baseline_tables = is_array( $baseline ) && isset( $baseline['tables'] ) && is_array( $baseline['tables'] )
            ? $baseline['tables']
            : array();

        $summary = array(
            'rows_pushed'    => 0,
            'rows_skipped'   => 0,
            'row_conflicts'  => 0,
            'write_errors'   => 0,
            'tables_touched' => array(),
            'tables_skipped' => array(),
            'conflicts'      => array(),
            'baseline_row_updates' => array(),
            'baseline_row_deletes' => array(),
            'baseline_content_updates' => array(),
            'baseline_content_deletes' => array(),
        );

        $content_tables = array();
        $source_tables  = array_values( array_unique( (array) $source_tables ) );
        foreach ( $source_tables as $index => $source_table ) {
            $suffix = substr( $source_table, strlen( $source_prefix ) );
            if ( in_array( $suffix, $this->content_object_table_suffixes(), true ) ) {
                $content_tables[] = $source_table;
                unset( $source_tables[ $index ] );
            }
        }
        $source_tables = array_values( $source_tables );

        if ( ! empty( $content_tables ) && ! empty( $baseline['content_objects'] ) && is_array( $baseline['content_objects'] ) ) {
            $object_summary = $this->smart_push_post_objects(
                $source_prefix,
                $dest_prefix,
                $baseline,
                $source_url,
                $dest_url,
                $source_path,
                $dest_path,
                $options
            );
            $summary['rows_pushed'] += (int) $object_summary['rows_pushed'];
            $summary['rows_skipped'] += (int) $object_summary['rows_skipped'];
            $summary['row_conflicts'] += (int) $object_summary['row_conflicts'];
            $summary['write_errors'] += (int) $object_summary['write_errors'];
            $summary['tables_touched'] = array_merge( $summary['tables_touched'], $content_tables );
            $summary['conflicts'] = array_merge( $summary['conflicts'], $object_summary['conflicts'] );
            $summary['baseline_content_updates'] = (array) $object_summary['baseline_updates'];
            $summary['baseline_content_deletes'] = (array) $object_summary['baseline_deletes'];
        } elseif ( ! empty( $content_tables ) ) {
            $summary['tables_skipped'] = array_merge( $summary['tables_skipped'], $content_tables );
            StageBridge_Logger::log( 'Skipped object-level content push: no content object baseline available.', 'warning', 'db_push' );
        }

        foreach ( (array) $source_tables as $source_table ) {
            $suffix = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;
            if ( ! $this->table_exists( $source_table ) || ! $this->table_exists( $dest_table ) ) {
                $summary['tables_skipped'][] = $source_table;
                continue;
            }

            $pk = $this->get_primary_key( $source_table );
            if ( ! $pk || $pk !== $this->get_primary_key( $dest_table ) ) {
                $summary['tables_skipped'][] = $source_table;
                continue;
            }

            $table_baseline = isset( $baseline_tables[ $suffix ]['rows'] ) && is_array( $baseline_tables[ $suffix ]['rows'] )
                ? $baseline_tables[ $suffix ]['rows']
                : array();

            if ( empty( $table_baseline ) ) {
                $summary['tables_skipped'][] = $source_table;
                StageBridge_Logger::log( 'Skipped smart database push for ' . $source_table . ': no row baseline available.', 'warning', 'db_push' );
                continue;
            }

            $summary['tables_touched'][] = $source_table;
            $chunk  = 300;
            $candidate_ids = $this->get_changed_row_ids_for_table(
                $source_table,
                $dest_table,
                $pk,
                $table_baseline,
                isset( $baseline['created_at'] ) ? (string) $baseline['created_at'] : ''
            );

            if ( is_array( $candidate_ids ) ) {
                StageBridge_Logger::log( 'Smart database push checking ' . count( $candidate_ids ) . ' candidate row(s) in ' . $source_table . '.', 'info', 'db_push' );
                $id_chunks = array_chunk( $candidate_ids, $chunk );
                foreach ( $id_chunks as $ids ) {
                    $rows = $this->get_rows_by_primary_keys( $source_table, $pk, $ids );
                    $this->smart_push_row_batch( $rows, $pk, $source_table, $dest_table, $suffix, $table_baseline, $summary, $source_url, $dest_url, $source_path, $dest_path, $options );
                    $this->run_heartbeat_callback( $options );
                }
                $this->smart_push_deleted_rows( $candidate_ids, $pk, $source_table, $dest_table, $suffix, $table_baseline, $summary, $options );
                continue;
            }

            $offset = 0;
            $source_sql = stagebridge_sql_identifier( $source_table );
            $pk_sql     = stagebridge_sql_identifier( $pk );
            if ( '' === $source_sql || '' === $pk_sql ) {
                $summary['tables_skipped'][] = $source_table;
                continue;
            }
            do {
                $rows = $wpdb->get_results(
                    $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i ASC LIMIT %d OFFSET %d', $source_sql, $pk_sql, $chunk, $offset ),
                    ARRAY_A
                );
                if ( empty( $rows ) ) break;
                $this->smart_push_row_batch( $rows, $pk, $source_table, $dest_table, $suffix, $table_baseline, $summary, $source_url, $dest_url, $source_path, $dest_path, $options );
                $this->run_heartbeat_callback( $options );

                $offset += $chunk;
            } while ( count( $rows ) === $chunk );
            $this->smart_push_deleted_rows( array_keys( $table_baseline ), $pk, $source_table, $dest_table, $suffix, $table_baseline, $summary, $options );
        }

        $summary['tables_touched'] = array_values( array_unique( $summary['tables_touched'] ) );
        $summary['tables_skipped'] = array_values( array_unique( $summary['tables_skipped'] ) );

        return $summary;
    }

    /**
     * Drop all tables with $prefix, or a specific list of full table names.
     * @param string     $prefix
     * @param array|null $specific_tables Full table names to drop (null = all with prefix).
     */
    public function drop_tables( $prefix, $specific_tables = null ) {
        global $wpdb;
        $tables = null === $specific_tables ? $this->get_tables( $prefix ) : (array) $specific_tables;
        foreach ( $tables as $table ) {
            $table_sql = stagebridge_sql_identifier( $table );
            if ( '' !== $table_sql ) {
                $dropped = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table_sql ) );
                if ( false === $dropped || $wpdb->last_error ) {
                    return new WP_Error( 'table_drop_failed', 'Could not delete database table ' . $table . ': ' . $wpdb->last_error );
                }
            }
        }
        return count( $tables );
    }

    private function smart_push_row_batch( $rows, $pk, $source_table, $dest_table, $suffix, $table_baseline, &$summary, $source_url, $dest_url, $source_path, $dest_path, $options = array() ) {
        global $wpdb;
        $dest_sql = stagebridge_sql_identifier( $dest_table );
        $pk_sql   = stagebridge_sql_identifier( $pk );
        if ( '' === $dest_sql || '' === $pk_sql ) {
            return;
        }

        foreach ( (array) $rows as $source_row ) {
            if ( StageBridge_WooCommerce::should_skip_smart_row( $suffix, $source_row ) ) {
                $summary['rows_skipped']++;
                continue;
            }

            $row_id = (string) $source_row[ $pk ];
            $source_sig = $this->row_signature( $source_row, $source_url, $dest_url, $source_path, $dest_path );
            $base_sig   = isset( $table_baseline[ $row_id ] ) ? $table_baseline[ $row_id ] : '';

            $dest_row = $wpdb->get_row(
                $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s LIMIT 1', $dest_sql, $pk_sql, $source_row[ $pk ] ),
                ARRAY_A
            );
            $dest_sig = $dest_row ? $this->row_signature( $dest_row ) : '';

            if ( $base_sig && $source_sig === $base_sig ) {
                $summary['rows_skipped']++;
                continue;
            }

            if ( empty( $options['force_overwrite'] ) && $base_sig && $dest_row && $dest_sig !== $base_sig && $dest_sig !== $source_sig ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, $suffix, $row_id );
                continue;
            }

            if ( empty( $options['force_overwrite'] ) && ! $base_sig && $dest_row && $dest_sig !== $source_sig ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, $suffix, $row_id );
                continue;
            }

            if ( ! $dest_row || $dest_sig !== $source_sig ) {
                $row_to_write = $this->normalize_row_values( $source_row, $source_url, $dest_url, $source_path, $dest_path );
                $result = $wpdb->replace( $dest_table, $row_to_write );
                if ( false === $result ) {
                    $summary['write_errors']++;
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, $suffix, $row_id );
                } else {
                    $summary['rows_pushed']++;
                    $summary['baseline_row_updates'][ $suffix ][ $row_id ] = $source_sig;
                }
            } else {
                $summary['rows_skipped']++;
                $summary['baseline_row_updates'][ $suffix ][ $row_id ] = $source_sig;
            }
        }
    }

    private function smart_push_deleted_rows( $candidate_ids, $pk, $source_table, $dest_table, $suffix, $table_baseline, &$summary, $options = array() ) {
        global $wpdb;

        $candidate_ids = array_values( array_unique( array_map( 'strval', (array) $candidate_ids ) ) );
        if ( empty( $candidate_ids ) ) {
            return;
        }

        $source_sql = stagebridge_sql_identifier( $source_table );
        $dest_sql   = stagebridge_sql_identifier( $dest_table );
        $pk_sql     = stagebridge_sql_identifier( $pk );
        if ( '' === $source_sql || '' === $dest_sql || '' === $pk_sql ) {
            return;
        }

        foreach ( array_chunk( $candidate_ids, 300 ) as $ids ) {
            $source_rows = $this->get_rows_by_primary_keys( $source_table, $pk, $ids );
            $source_set  = array();
            foreach ( $source_rows as $row ) {
                $source_set[ (string) $row[ $pk ] ] = true;
            }

            foreach ( $ids as $row_id ) {
                if ( isset( $source_set[ $row_id ] ) || ! isset( $table_baseline[ $row_id ] ) ) {
                    continue;
                }

                $dest_row = $wpdb->get_row(
                    $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s LIMIT 1', $dest_sql, $pk_sql, $row_id ),
                    ARRAY_A
                );
                if ( ! $dest_row ) {
                    $summary['baseline_row_deletes'][ $suffix ][] = $row_id;
                    continue;
                }
                if ( StageBridge_WooCommerce::should_skip_smart_row( $suffix, $dest_row ) ) {
                    $summary['rows_skipped']++;
                    continue;
                }

                $dest_sig = $this->row_signature( $dest_row );
                if ( empty( $options['force_overwrite'] ) && $dest_sig !== (string) $table_baseline[ $row_id ] ) {
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, $suffix, $row_id );
                    continue;
                }

                $deleted = $wpdb->delete( $dest_table, array( $pk => $row_id ) );
                if ( false === $deleted ) {
                    $summary['write_errors']++;
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, $suffix, $row_id );
                    continue;
                }
                $summary['rows_pushed']++;
                $summary['baseline_row_deletes'][ $suffix ][] = $row_id;
            }
        }
    }

    private function get_rows_by_primary_keys( $table, $pk, $ids ) {
        global $wpdb;

        $ids = array_values( array_filter( array_map( 'strval', (array) $ids ), 'strlen' ) );
        if ( empty( $ids ) ) {
            return array();
        }

        $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
        $table_sql    = stagebridge_sql_identifier( $table );
        $pk_sql       = stagebridge_sql_identifier( $pk );
        if ( '' === $table_sql || '' === $pk_sql ) {
            return array();
        }
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE %i IN ({$placeholders}) ORDER BY %i ASC",
                array_merge( array( $table_sql, $pk_sql ), $ids, array( $pk_sql ) )
            ),
            ARRAY_A
        );
    }

    private function get_changed_row_ids_for_table( $source_table, $dest_table, $pk, $table_baseline, $baseline_time ) {
        global $wpdb;

        if ( '' === $baseline_time ) {
            return null;
        }

        $timestamp_column = $this->get_change_timestamp_column( $source_table );
        if ( '' === $timestamp_column || $timestamp_column !== $this->get_change_timestamp_column( $dest_table ) ) {
            return null;
        }

        $baseline_ids = array_map( 'strval', array_keys( (array) $table_baseline ) );
        $source_sql   = stagebridge_sql_identifier( $source_table );
        $dest_sql     = stagebridge_sql_identifier( $dest_table );
        $pk_sql       = stagebridge_sql_identifier( $pk );
        $time_sql     = stagebridge_sql_identifier( $timestamp_column );
        if ( '' === $source_sql || '' === $dest_sql || '' === $pk_sql || '' === $time_sql ) {
            return null;
        }
        $source_ids = $wpdb->get_col(
            $wpdb->prepare( 'SELECT %i FROM %i WHERE %i >= %s', $pk_sql, $source_sql, $time_sql, $baseline_time )
        );
        $dest_ids = $wpdb->get_col(
            $wpdb->prepare( 'SELECT %i FROM %i WHERE %i >= %s', $pk_sql, $dest_sql, $time_sql, $baseline_time )
        );

        $existing_source = array_flip( array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i', $pk_sql, $source_sql ) ) ) );
        $deleted_ids = array();
        foreach ( $baseline_ids as $id ) {
            if ( ! isset( $existing_source[ $id ] ) ) {
                $deleted_ids[] = $id;
            }
        }

        $ids = array_values( array_unique( array_merge(
            array_map( 'strval', (array) $source_ids ),
            array_map( 'strval', (array) $dest_ids ),
            $deleted_ids
        ) ) );

        sort( $ids, SORT_NATURAL );
        return $ids;
    }

    private function get_change_timestamp_column( $table ) {
        $columns = $this->get_table_columns( $table );
        foreach ( array( 'updated_at', 'modified_at', 'date_modified', 'last_modified', 'updated', 'modified', 'created_at', 'date_created' ) as $candidate ) {
            if ( in_array( $candidate, $columns, true ) ) {
                return $candidate;
            }
        }
        return '';
    }

    private function get_table_columns( $table ) {
        global $wpdb;
        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql ) {
            return array();
        }
        $columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table_sql ), 0 );
        return array_map( 'strval', (array) $columns );
    }

    public function drop_orphaned_tables( $source_prefix, $dest_prefix ) {
        $source_suffixes = array_map( function( $table ) use ( $source_prefix ) {
            return substr( $table, strlen( $source_prefix ) );
        }, $this->get_tables( $source_prefix ) );

        $dropped = 0;
        foreach ( $this->get_tables( $dest_prefix ) as $dest_table ) {
            if ( $this->is_stagebridge_operational_table( $dest_table, $dest_prefix ) ) {
                continue;
            }
            $suffix = substr( $dest_table, strlen( $dest_prefix ) );
            if ( ! in_array( $suffix, $source_suffixes, true ) ) {
                $result = $this->drop_tables( $dest_prefix, array( $dest_table ) );
                if ( is_wp_error( $result ) ) {
                    StageBridge_Logger::log( $result->get_error_message(), 'warning', 'db_sync' );
                    continue;
                }
                $dropped++;
            }
        }

        return $dropped;
    }

    public function table_signature( $table ) {
        return $this->get_table_signature( $table );
    }

    public function table_matches_signature( $table, $baseline_signature ) {
        return $this->table_signature_matches_baseline( $this->get_table_signature( $table ), (string) $baseline_signature );
    }

    public function cleanup_table_snapshots() {
        global $wpdb;

        $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', 'stagebridge\\_old\\_%' ) );
        foreach ( (array) $tables as $table ) {
            $table_sql = stagebridge_sql_identifier( $table );
            if ( '' !== $table_sql ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table_sql ) );
            }
        }
    }

    public function has_table_snapshot( $dest_prefix, $suffix ) {
        global $wpdb;

        $pattern = 'stagebridge_old_' . substr( md5( $dest_prefix . (string) $suffix ), 0, 12 ) . '\_%';
        return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
    }

    public function rollback_table_snapshots( $dest_prefix, $suffixes ) {
        global $wpdb;

        foreach ( array_reverse( array_values( array_unique( (array) $suffixes ) ) ) as $suffix ) {
            $pattern = 'stagebridge_old_' . substr( md5( $dest_prefix . (string) $suffix ), 0, 12 ) . '\_%';
            $snapshots = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
            rsort( $snapshots, SORT_STRING );
            $snapshot = reset( $snapshots );
            if ( ! $snapshot ) {
                continue;
            }
            $dest_table = $dest_prefix . $suffix;
            $failed_table = 'stagebridge_failed_' . time() . '_' . substr( md5( $dest_table ), 0, 8 );
            $snapshot_sql = stagebridge_sql_identifier( $snapshot );
            $dest_sql = stagebridge_sql_identifier( $dest_table );
            $failed_sql = stagebridge_sql_identifier( $failed_table );
            if ( '' === $snapshot_sql || '' === $dest_sql || '' === $failed_sql ) {
                continue;
            }
            $rolled_back = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i, %i TO %i', $dest_sql, $failed_sql, $snapshot_sql, $dest_sql ) );
            if ( false !== $rolled_back ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $failed_sql ) );
            }
        }
    }

    public function swap_clone_tables( $source_prefix, $dest_prefix, $source_tables ) {
        global $wpdb;

        $swapped = 0;
        foreach ( (array) $source_tables as $source_table ) {
            if ( ! $this->table_exists( $source_table ) ) {
                return new WP_Error( 'source_table_missing', 'Source table not found: ' . $source_table );
            }

            $suffix     = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;
            $tmp_table  = $dest_prefix . 'stagebridge_tmp_' . substr( md5( $source_table . microtime( true ) ), 0, 12 );
            $old_table  = 'stagebridge_old_' . substr( md5( $dest_table ), 0, 12 ) . '_' . gmdate( 'YmdHis' ) . '_' . substr( md5( wp_generate_password( 8, false ) ), 0, 6 );
            $source_sql = stagebridge_sql_identifier( $source_table );
            $dest_sql   = stagebridge_sql_identifier( $dest_table );
            $tmp_sql    = stagebridge_sql_identifier( $tmp_table );
            $old_sql    = stagebridge_sql_identifier( $old_table );
            if ( '' === $source_sql || '' === $dest_sql || '' === $tmp_sql || '' === $old_sql ) {
                return new WP_Error( 'invalid_table_name', 'Invalid table name while swapping tables.' );
            }

            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
            $created = $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $tmp_sql, $source_sql ) );
            if ( false === $created ) {
                return new WP_Error( 'tmp_table_create_failed', 'Could not create temporary table for: ' . $source_table );
            }

            $inserted = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $tmp_sql, $source_sql ) );
            if ( false === $inserted ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
                return new WP_Error( 'tmp_table_copy_failed', 'Could not copy table data for: ' . $source_table );
            }

            if ( $this->table_exists( $dest_table ) ) {
                $renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i, %i TO %i', $dest_sql, $old_sql, $tmp_sql, $dest_sql ) );
                if ( false === $renamed ) {
                    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
                    return new WP_Error( 'table_swap_failed', 'Could not swap table into production: ' . $dest_table );
                }
                StageBridge_Logger::log( "Kept previous production table snapshot: {$old_table}", 'info', 'db_push' );
            } else {
                $renamed = $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $tmp_sql, $dest_sql ) );
                if ( false === $renamed ) {
                    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tmp_sql ) );
                    return new WP_Error( 'table_swap_failed', 'Could not create production table: ' . $dest_table );
                }
            }

            $swapped++;
            StageBridge_Logger::log( "Safely swapped table: {$source_table} -> {$dest_table}", 'info', 'db_push' );
        }

        return $swapped;
    }

    /**
     * Fix prefix-dependent meta_keys and option_names after a table clone.
     *
     * When WordPress tables are cloned from prefix A to prefix B, two things
     * remain broken until this runs:
     *
     *  1. usermeta rows still have meta_key = 'A_capabilities', 'A_user_level' etc.
     *     WordPress looks for 'B_capabilities' so every user appears to have no role,
     *     causing "Sorry, you are not allowed to access this page" on the dashboard.
     *
     *  2. The options table still has option_name = 'A_user_roles'. WordPress looks
     *     for 'B_user_roles' so the role definitions are invisible.
     *
     * This method renames every meta_key / option_name that starts with the old
     * prefix to start with the new prefix instead.
     *
     * @param string $old_prefix  e.g. 'wp_'
     * @param string $new_prefix  e.g. 'stg_'
     */
    public function fix_prefix_references( $old_prefix, $new_prefix ) {
        global $wpdb;

        $usermeta_table = $new_prefix . 'usermeta';
        $options_table  = $new_prefix . 'options';

        // 1. usermeta: rename every meta_key that begins with the old prefix.
        //    Uses CONCAT/SUBSTRING to surgically replace only the leading prefix,
        //    avoiding any accidental mid-string replacements.
        $old_len = strlen( $old_prefix );
        if ( $this->table_exists( $usermeta_table ) ) {
            $usermeta_sql = stagebridge_sql_identifier( $usermeta_table );
            if ( '' === $usermeta_sql ) {
                return;
            }
            $wpdb->query( $wpdb->prepare(
                "UPDATE %i
                 SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) )
                 WHERE meta_key LIKE %s",
                $usermeta_sql,
                $new_prefix,
                $old_len + 1,
                $wpdb->esc_like( $old_prefix ) . '%'
            ) );
            StageBridge_Logger::log( "Fixed usermeta prefix: {$old_prefix} -> {$new_prefix}", 'info', 'db_clone' );
        }

        // 2. options: rename every option_name that begins with the old prefix.
        //    Catches wp_user_roles, wp_dashboard_widget_options, etc.
        if ( $this->table_exists( $options_table ) ) {
            $options_sql = stagebridge_sql_identifier( $options_table );
            if ( '' === $options_sql ) {
                return;
            }
            $wpdb->query( $wpdb->prepare(
                "UPDATE %i
                 SET option_name = CONCAT( %s, SUBSTRING( option_name, %d ) )
                 WHERE option_name LIKE %s",
                $options_sql,
                $new_prefix,
                $old_len + 1,
                $wpdb->esc_like( $old_prefix ) . '%'
            ) );
            StageBridge_Logger::log( "Fixed options prefix: {$old_prefix} -> {$new_prefix}", 'info', 'db_clone' );
        }
    }

    public function repair_user_capabilities( $old_prefix, $new_prefix, $user_id = 0 ) {
        global $wpdb;

        $usermeta_table = $new_prefix . 'usermeta';
        $options_table  = $new_prefix . 'options';
        $user_id        = (int) $user_id;

        if ( $this->table_exists( $usermeta_table ) ) {
            $usermeta_sql = stagebridge_sql_identifier( $usermeta_table );
            if ( '' === $usermeta_sql ) {
                return;
            }
            $where_user = $user_id > 0 ? $wpdb->prepare( ' AND user_id = %d', $user_id ) : '';

            foreach ( array( 'capabilities', 'user_level', 'user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id' ) as $key ) {
                $old_key = $old_prefix . $key;
                $new_key = $new_prefix . $key;

                $sql = $wpdb->prepare(
                    "UPDATE %i
                     SET meta_key = %s
                     WHERE meta_key = %s{$where_user}",
                    $usermeta_sql,
                    $new_key,
                    $old_key
                );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is built immediately above with $wpdb->prepare(); $where_user is also prepared.
                $wpdb->query( $sql );
            }
        }

        if ( $this->table_exists( $options_table ) ) {
            $options_sql = stagebridge_sql_identifier( $options_table );
            if ( '' === $options_sql ) {
                return;
            }
            $wpdb->query( $wpdb->prepare(
                "UPDATE %i
                 SET option_name = %s
                 WHERE option_name = %s",
                $options_sql,
                $new_prefix . 'user_roles',
                $old_prefix . 'user_roles'
            ) );
        }
    }

    /** Return true if a table exists in the current database. */
    private function table_exists( $table ) {
        global $wpdb;
        return (bool) $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
        );
    }

    private function get_primary_key( $table ) {
        global $wpdb;
        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql ) {
            return '';
        }
        $columns = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table_sql ) );
        $keys = array();
        foreach ( (array) $columns as $col ) {
            if ( 'PRI' === $col->Key ) {
                $keys[] = $col->Field;
            }
        }
        return 1 === count( $keys ) ? $keys[0] : '';
    }

    private function create_row_signature_map( $table, $pk ) {
        $map       = array();
        $after_key = null;
        $chunk     = 1000;
        do {
            $slice = $this->create_push_row_baseline_slice_after_key( $table, $pk, $after_key, $chunk );
            $map   = array_replace( $map, (array) $slice['rows'] );
            if ( ! empty( $slice['done'] ) || 0 === (int) $slice['processed'] ) {
                break;
            }
            $after_key = $slice['last_key'];
        } while ( true );

        return $map;
    }

    private function create_post_object_signature_map( $prefix ) {
        return $this->create_push_content_object_baseline( $prefix );
    }

    private function smart_push_post_objects( $source_prefix, $dest_prefix, $baseline, $source_url, $dest_url, $source_path, $dest_path, $options = array() ) {
        $summary = array(
            'rows_pushed'   => 0,
            'rows_skipped'  => 0,
            'row_conflicts' => 0,
            'write_errors'  => 0,
            'conflicts'     => array(),
            'baseline_updates' => array(),
            'baseline_deletes' => array(),
        );

        $baseline_objects = $this->normalize_content_object_baseline(
            isset( $baseline['content_objects'] ) && is_array( $baseline['content_objects'] )
                ? $baseline['content_objects']
                : array()
        );
        $protected_object_ids = $this->get_protected_post_object_id_map( $source_prefix ) + $this->get_protected_post_object_id_map( $dest_prefix );
        foreach ( array_keys( $baseline_objects ) as $baseline_id ) {
            if ( isset( $protected_object_ids[ (string) (int) $baseline_id ] ) ) {
                unset( $baseline_objects[ $baseline_id ] );
            }
        }
        $baseline_time = isset( $baseline['created_at'] ) ? (string) $baseline['created_at'] : '';

        $baseline_identities = array();
        $baseline_source_ids = array();
        $source_to_target_ids = array();
        foreach ( $baseline_objects as $baseline_id => $baseline_object ) {
            $identity = isset( $baseline_object['identity'] ) ? (string) $baseline_object['identity'] : '';
            if ( '' !== $identity ) {
                $baseline_identities[ $identity ] = (int) $baseline_id;
            }
            $source_id = (int) ( $baseline_object['source_id'] ?? $baseline_id );
            $dest_id   = (int) ( $baseline_object['dest_id'] ?? $baseline_id );
            if ( $source_id > 0 && $dest_id > 0 ) {
                $baseline_source_ids[ (string) $source_id ] = (int) $baseline_id;
                $source_to_target_ids[ (string) $source_id ] = $dest_id;
            }
        }

        $journal_ids  = $this->get_content_change_journal_ids( $source_prefix );
        $modified_ids = $this->get_changed_post_object_ids_since( $source_prefix, $baseline_time );
        if ( is_array( $journal_ids ) ) {
            $source_ids = $this->merge_post_object_ids( $journal_ids, $modified_ids );
        } else {
            $source_ids = $modified_ids;
        }

        $auxiliary_changed = $this->content_auxiliary_tables_changed( $source_prefix, $dest_prefix, $baseline );
        if ( $auxiliary_changed ) {
            $source_ids = array_values( array_unique( array_merge( $source_ids, $this->get_post_object_ids( $source_prefix ) ) ) );
            StageBridge_Logger::log( 'Smart content push expanded to all content objects because metadata changed outside the content journal.', 'info', 'db_push' );
        } elseif ( empty( $source_ids ) && $this->content_source_table_changed( $source_prefix, $baseline, 'posts' ) ) {
            $source_ids = $this->get_post_object_ids( $source_prefix );
            StageBridge_Logger::log( 'Smart content push expanded to all content objects because the posts table changed but no journal or timestamp candidates were found.', 'warning', 'db_push' );
        } elseif ( is_array( $journal_ids ) ) {
            StageBridge_Logger::log(
                'Smart content push using ' . count( $source_ids ) . ' candidate object(s) from the change journal and modified timestamps.',
                'info',
                'db_push'
            );
        }

        sort( $source_ids, SORT_NUMERIC );

        $source_entries       = array();
        $source_identity_map  = array();
        $matched_source_ids   = array();
        $written_source_ids   = array();

        foreach ( $source_ids as $post_id ) {
            $post_id = (int) $post_id;
            $entry   = $this->get_post_object_entry( $source_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path );
            if ( '' === $entry['signature'] ) {
                continue;
            }
            $source_entries[ (string) $post_id ] = $entry;
            if ( '' !== $entry['identity'] ) {
                $source_identity_map[ $entry['identity'] ] = $post_id;
            }
        }

        if ( is_array( $journal_ids ) ) {
            $deleted_ids = array();
            foreach ( array_map( 'intval', $journal_ids ) as $journal_id ) {
                if ( isset( $baseline_source_ids[ (string) $journal_id ] ) ) {
                    $deleted_ids[] = (int) $baseline_source_ids[ (string) $journal_id ];
                }
            }
        } else {
            $deleted_source_ids = $this->get_deleted_post_object_ids_since_baseline(
                $source_prefix,
                array_map( 'intval', array_keys( $baseline_source_ids ) )
            );
            $deleted_ids = array_values( array_filter( array_map( function( $source_id ) use ( $baseline_source_ids ) {
                return (int) ( $baseline_source_ids[ (string) $source_id ] ?? 0 );
            }, $deleted_source_ids ) ) );
        }
        $deleted_ids = array_values( array_filter( array_map( 'intval', (array) $deleted_ids ), function( $baseline_id ) use ( $baseline_objects, $source_prefix ) {
            $baseline_key = (string) $baseline_id;
            if ( ! isset( $baseline_objects[ $baseline_key ]['identity'] ) ) {
                return true;
            }
            $identity = (string) $baseline_objects[ $baseline_key ]['identity'];
            if ( '' === $identity ) {
                return true;
            }
            return 0 === $this->find_post_object_id_by_identity( $source_prefix, $identity );
        } ) );

        $candidate_baseline_ids = $deleted_ids;
        foreach ( $source_entries as $source_id => $source_entry ) {
            if ( isset( $baseline_source_ids[ $source_id ] ) ) {
                $candidate_baseline_ids[] = (int) $baseline_source_ids[ $source_id ];
                continue;
            }
            if ( '' !== $source_entry['identity'] && isset( $baseline_identities[ $source_entry['identity'] ] ) ) {
                $candidate_baseline_ids[] = (int) $baseline_identities[ $source_entry['identity'] ];
            }
        }
        $candidate_baseline_ids = array_values( array_unique( array_filter( array_map( 'intval', $candidate_baseline_ids ) ) ) );
        sort( $candidate_baseline_ids, SORT_NUMERIC );

        StageBridge_Logger::log(
            'Smart content push checking ' . count( $source_entries ) . ' changed source object(s) and ' . count( $candidate_baseline_ids ) . ' baseline match(es).',
            'info',
            'db_push'
        );

        $heartbeat_counter = 0;
        foreach ( $candidate_baseline_ids as $baseline_id ) {
            if ( 0 === $heartbeat_counter++ % 50 ) {
                $this->run_heartbeat_callback( $options );
            }
            $baseline_key   = (string) $baseline_id;
            $baseline_entry = isset( $baseline_objects[ $baseline_key ] ) ? $baseline_objects[ $baseline_key ] : array(
                'signature' => '',
                'identity'  => '',
            );
            $baseline_source_sig = isset( $baseline_entry['source_signature'] ) ? (string) $baseline_entry['source_signature'] : (string) ( $baseline_entry['signature'] ?? '' );
            $baseline_dest_sig   = isset( $baseline_entry['dest_signature'] ) ? (string) $baseline_entry['dest_signature'] : (string) ( $baseline_entry['signature'] ?? '' );
            $baseline_identity = isset( $baseline_entry['identity'] ) ? (string) $baseline_entry['identity'] : '';

            $source_match_id = 0;
            $baseline_source_id = (int) ( $baseline_entry['source_id'] ?? $baseline_id );
            $baseline_dest_id   = (int) ( $baseline_entry['dest_id'] ?? $baseline_id );
            if ( isset( $source_entries[ (string) $baseline_source_id ] ) ) {
                $source_match_id = $baseline_source_id;
            }
            if ( ! $source_match_id && '' !== $baseline_identity && isset( $source_identity_map[ $baseline_identity ] ) ) {
                $source_match_id = (int) $source_identity_map[ $baseline_identity ];
            }

            $dest_entry = $this->get_post_object_entry( $dest_prefix, $baseline_dest_id );
            $dest_sig   = $dest_entry['signature'];

            if ( ! $source_match_id ) {
                if ( '' !== $dest_sig && '' !== $baseline_dest_sig && $dest_sig !== $baseline_dest_sig ) {
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, 'post_object', $baseline_dest_id );
                    continue;
                }

                if ( $this->delete_post_object( $dest_prefix, $baseline_dest_id ) ) {
                    $summary['rows_pushed']++;
                    $summary['baseline_deletes'][] = $baseline_key;
                } else {
                    $summary['rows_skipped']++;
                    if ( '' === $dest_sig ) {
                        $summary['baseline_deletes'][] = $baseline_key;
                    } else {
                        $summary['write_errors']++;
                    }
                }
                continue;
            }

            $source_key   = (string) $source_match_id;
            $source_entry = $source_entries[ $source_key ];
            $matched_source_ids[ $source_key ] = true;

            if ( '' !== $baseline_source_sig && $source_entry['signature'] === $baseline_source_sig ) {
                $summary['rows_skipped']++;
                continue;
            }

            if ( '' !== $dest_sig && '' !== $baseline_dest_sig && $dest_sig !== $baseline_dest_sig && $dest_sig !== $source_entry['signature'] ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $baseline_dest_id );
                continue;
            }

            $source_to_target_ids[ $source_key ] = $baseline_dest_id;
            $written = $this->write_post_object(
                $source_prefix,
                $dest_prefix,
                $source_match_id,
                $source_url,
                $dest_url,
                $source_path,
                $dest_path,
                array(
                    'target_post_id' => $baseline_dest_id,
                    'id_map'         => $source_to_target_ids,
                    'protect_woocommerce_data' => ! empty( $options['protect_woocommerce_data'] ),
                )
            );
            if ( false === $written ) {
                $summary['write_errors']++;
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $baseline_dest_id );
            } else {
                $summary['rows_pushed']++;
                $source_to_target_ids[ $source_key ] = (int) $written;
                $written_source_ids[ $source_key ] = true;
                $summary['baseline_updates'][ (string) $written ] = $this->make_content_baseline_entry( $source_entry, $this->get_post_object_entry( $dest_prefix, (int) $written ) );
                if ( (string) $written !== $baseline_key ) {
                    $summary['baseline_deletes'][] = $baseline_key;
                }
            }
        }

        foreach ( $source_entries as $source_key => $source_entry ) {
            if ( 0 === $heartbeat_counter++ % 50 ) {
                $this->run_heartbeat_callback( $options );
            }
            if ( isset( $matched_source_ids[ $source_key ] ) ) {
                continue;
            }

            $source_id  = (int) $source_key;
            $dest_entry = $this->get_post_object_entry( $dest_prefix, $source_id );
            $dest_row_exists = $this->post_object_row_exists( $dest_prefix, $source_id );

            if ( '' === $dest_entry['signature'] && ! $dest_row_exists ) {
                $written = $this->write_post_object(
                    $source_prefix,
                    $dest_prefix,
                    $source_id,
                    $source_url,
                    $dest_url,
                    $source_path,
                    $dest_path,
                    array(
                        'target_post_id' => $source_id,
                        'id_map'         => $source_to_target_ids,
                        'protect_woocommerce_data' => ! empty( $options['protect_woocommerce_data'] ),
                    )
                );
                if ( false === $written ) {
                    $summary['write_errors']++;
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, 'post_object', $source_id );
                } else {
                    $summary['rows_pushed']++;
                    $source_to_target_ids[ $source_key ] = (int) $written;
                    $written_source_ids[ $source_key ] = true;
                    $summary['baseline_updates'][ (string) $written ] = $this->make_content_baseline_entry( $source_entry, $this->get_post_object_entry( $dest_prefix, (int) $written ) );
                }
                continue;
            }

            if ( '' !== $source_entry['identity'] ) {
                $dest_match_id = $this->find_post_object_id_by_identity( $dest_prefix, $source_entry['identity'] );
                if ( $dest_match_id > 0 && $dest_match_id !== $source_id ) {
                    $dest_identity_entry = $this->get_post_object_entry( $dest_prefix, $dest_match_id );
                    if ( $dest_identity_entry['signature'] === $source_entry['signature'] ) {
                        $summary['rows_skipped']++;
                        $source_to_target_ids[ $source_key ] = $dest_match_id;
                        $summary['baseline_updates'][ (string) $dest_match_id ] = $this->make_content_baseline_entry( $source_entry, $dest_identity_entry );
                    } else {
                        $summary['row_conflicts']++;
                        $this->add_row_conflict( $summary, 'post_object', $dest_match_id );
                    }
                    continue;
                }
            }

            if (
                ( $dest_row_exists && '' === $dest_entry['signature'] ) ||
                (
                    '' !== $source_entry['identity'] &&
                    '' !== $dest_entry['identity'] &&
                    $source_entry['identity'] !== $dest_entry['identity']
                )
            ) {
                StageBridge_Logger::log(
                    'Post ID collision detected for staging content item ' . $source_id . '; inserting it as a new production object.',
                    'warning',
                    'db_push'
                );
                $written = $this->write_post_object(
                    $source_prefix,
                    $dest_prefix,
                    $source_id,
                    $source_url,
                    $dest_url,
                    $source_path,
                    $dest_path,
                    array(
                        'insert_as_new' => true,
                        'id_map'        => $source_to_target_ids,
                        'protect_woocommerce_data' => ! empty( $options['protect_woocommerce_data'] ),
                    )
                );
                if ( false === $written ) {
                    $summary['write_errors']++;
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, 'post_object', $source_id );
                } else {
                    $summary['rows_pushed']++;
                    $source_to_target_ids[ $source_key ] = (int) $written;
                    $written_source_ids[ $source_key ] = true;
                    $summary['baseline_updates'][ (string) $written ] = $this->make_content_baseline_entry( $source_entry, $this->get_post_object_entry( $dest_prefix, (int) $written ) );
                }
                continue;
            }

            if ( $dest_entry['signature'] === $source_entry['signature'] ) {
                $summary['rows_skipped']++;
                $source_to_target_ids[ $source_key ] = $source_id;
                $summary['baseline_updates'][ (string) $source_id ] = $this->make_content_baseline_entry( $source_entry, $dest_entry );
                continue;
            }

            $summary['row_conflicts']++;
            $this->add_row_conflict( $summary, 'post_object', $source_id );
        }

        foreach ( array_keys( $written_source_ids ) as $source_id ) {
            $target_id = (int) ( $source_to_target_ids[ (string) $source_id ] ?? 0 );
            if ( $target_id <= 0 || ! $this->rewrite_post_object_references( $source_prefix, $dest_prefix, (int) $source_id, $target_id, $source_to_target_ids ) ) {
                $summary['write_errors']++;
                continue;
            }
            if ( isset( $source_entries[ (string) $source_id ] ) ) {
                $summary['baseline_updates'][ (string) $target_id ] = $this->make_content_baseline_entry(
                    $source_entries[ (string) $source_id ],
                    $this->get_post_object_entry( $dest_prefix, $target_id )
                );
            }
        }

        return $summary;
    }

    private function post_object_row_exists( $prefix, $post_id ) {
        global $wpdb;

        $posts_table = stagebridge_sql_identifier( (string) $prefix . 'posts' );
        if ( '' === $posts_table || ! $this->table_exists( (string) $prefix . 'posts' ) ) {
            return false;
        }

        return null !== $wpdb->get_var(
            $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d LIMIT 1', $posts_table, (int) $post_id )
        );
    }

    private function run_heartbeat_callback( $options ) {
        if ( is_callable( $options['heartbeat_callback'] ?? null ) ) {
            $result = call_user_func( $options['heartbeat_callback'] );
            if ( is_wp_error( $result ) ) {
                throw new RuntimeException( $result->get_error_message() );
            }
        }
    }

    private function get_content_change_journal_ids( $prefix ) {
        global $wpdb;

        $options_table = stagebridge_sql_identifier( $prefix . 'options' );
        if ( '' === $options_table || ! $this->table_exists( $prefix . 'options' ) ) {
            return null;
        }
        $raw = $wpdb->get_var( $wpdb->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1',
            $options_table,
            'stagebridge_content_change_journal'
        ) );
        if ( null === $raw ) {
            return null;
        }
        $journal = maybe_unserialize( $raw );
        if ( ! is_array( $journal ) || isset( $journal['*'] ) ) {
            return null;
        }
        return array_values( array_filter( array_map( 'absint', array_keys( $journal ) ) ) );
    }

    private function merge_post_object_ids( $first, $second ) {
        $ids = array_merge( (array) $first, (array) $second );
        $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private function rewrite_post_object_references( $source_prefix, $dest_prefix, $source_id, $target_id, $id_map ) {
        global $wpdb;

        $source_posts = stagebridge_sql_identifier( $source_prefix . 'posts' );
        $dest_posts   = stagebridge_sql_identifier( $dest_prefix . 'posts' );
        if ( '' !== $source_posts && '' !== $dest_posts ) {
            $parent = $wpdb->get_var( $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $source_posts, $source_id ) );
            if ( null !== $parent ) {
                if ( false === $wpdb->update( $dest_prefix . 'posts', array(
                    'post_parent' => $this->remap_post_object_reference_id( $parent, $id_map ),
                ), array( 'ID' => $target_id ) ) ) {
                    return false;
                }
            }
        }

        $dest_meta = stagebridge_sql_identifier( $dest_prefix . 'postmeta' );
        if ( '' === $dest_meta || ! $this->table_exists( $dest_prefix . 'postmeta' ) ) {
            return true;
        }
        $keys = array( '_thumbnail_id', '_menu_item_object_id', '_menu_item_menu_item_parent' );
        $placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN ({$placeholders})",
                array_merge( array( $dest_meta, $target_id ), $keys )
            ),
            ARRAY_A
        );
        foreach ( $rows as $row ) {
            $mapped = $this->remap_post_object_meta_value( $row['meta_key'], $row['meta_value'], $id_map );
            if ( (string) $mapped !== (string) $row['meta_value'] ) {
                if ( false === $wpdb->update( $dest_prefix . 'postmeta', array( 'meta_value' => $mapped ), array( 'meta_id' => (int) $row['meta_id'] ) ) ) {
                    return false;
                }
            }
        }
        clean_post_cache( $target_id );
        return true;
    }

    private function get_post_object_ids( $prefix ) {
        global $wpdb;

        $ids = array();
        $posts_table = $prefix . 'posts';
        $posts_sql   = stagebridge_sql_identifier( $posts_table );

        if ( '' !== $posts_sql && $this->table_exists( $posts_table ) ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare( 'SELECT ID, post_type FROM %i WHERE post_type <> %s AND post_status <> %s ORDER BY ID ASC', $posts_sql, 'revision', 'auto-draft' ),
                ARRAY_A
            );
            foreach ( (array) $rows as $row ) {
                if ( StageBridge_WooCommerce::is_protected_post_type( $row['post_type'] ) ) {
                    continue;
                }
                $ids[] = (int) $row['ID'];
            }
        }

        $ids = array_values( array_unique( array_filter( $ids ) ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private function get_protected_post_object_id_map( $prefix ) {
        global $wpdb;

        $posts_table = stagebridge_sql_identifier( (string) $prefix . 'posts' );
        if ( '' === $posts_table || ! $this->table_exists( (string) $prefix . 'posts' ) ) {
            return array();
        }

        $types = StageBridge_WooCommerce::protected_post_types();
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT ID FROM %i WHERE post_type IN (%s, %s, %s, %s, %s)',
                $posts_table,
                $types[0],
                $types[1],
                $types[2],
                $types[3],
                $types[4]
            )
        );

        return array_fill_keys( array_map( 'strval', array_map( 'intval', (array) $ids ) ), true );
    }

    private function content_auxiliary_tables_changed( $source_prefix, $dest_prefix, $baseline ) {
        $baseline_tables = isset( $baseline['tables'] ) && is_array( $baseline['tables'] ) ? $baseline['tables'] : array();

        foreach ( array( 'postmeta', 'term_relationships' ) as $suffix ) {
            $base_source_sig = (string) ( $baseline_tables[ $suffix ]['source_signature'] ?? $baseline_tables[ $suffix ]['signature'] ?? '' );
            $base_dest_sig   = (string) ( $baseline_tables[ $suffix ]['dest_signature'] ?? $baseline_tables[ $suffix ]['signature'] ?? '' );
            if ( '' === $base_source_sig || '' === $base_dest_sig ) {
                continue;
            }

            $source_table = $source_prefix . $suffix;
            $dest_table   = $dest_prefix . $suffix;
            if ( ! $this->table_exists( $source_table ) || ! $this->table_exists( $dest_table ) ) {
                return true;
            }

            if (
                ! $this->table_signature_matches_baseline( $this->get_table_signature( $source_table ), $base_source_sig ) ||
                ! $this->table_signature_matches_baseline( $this->get_table_signature( $dest_table ), $base_dest_sig )
            ) {
                return true;
            }
        }

        return false;
    }

    private function content_source_table_changed( $source_prefix, $baseline, $suffix ) {
        $baseline_tables = isset( $baseline['tables'] ) && is_array( $baseline['tables'] ) ? $baseline['tables'] : array();
        $suffix          = (string) $suffix;
        $base_source_sig = (string) ( $baseline_tables[ $suffix ]['source_signature'] ?? $baseline_tables[ $suffix ]['signature'] ?? '' );
        if ( '' === $base_source_sig ) {
            return false;
        }

        $source_table = $source_prefix . $suffix;
        if ( ! $this->table_exists( $source_table ) ) {
            return true;
        }

        return ! $this->table_signature_matches_baseline( $this->get_table_signature( $source_table ), $base_source_sig );
    }

    private function get_changed_post_object_ids_since( $prefix, $baseline_time = '' ) {
        global $wpdb;

        $posts_table = $prefix . 'posts';
        $posts_sql   = stagebridge_sql_identifier( $posts_table );
        if ( '' === $posts_sql || ! $this->table_exists( $posts_table ) ) {
            return array();
        }

        if ( '' === $baseline_time ) {
            return $this->get_post_object_ids( $prefix );
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT ID, post_type FROM %i WHERE post_type <> %s AND post_status <> %s AND (post_modified_gmt >= %s OR post_date_gmt >= %s) ORDER BY ID ASC',
                $posts_sql,
                'revision',
                'auto-draft',
                get_gmt_from_date( $baseline_time ),
                get_gmt_from_date( $baseline_time )
            ),
            ARRAY_A
        );

        $ids = array();
        foreach ( (array) $rows as $row ) {
            if ( StageBridge_WooCommerce::is_protected_post_type( $row['post_type'] ) ) {
                continue;
            }
            $ids[] = (int) $row['ID'];
        }
        $ids = array_values( array_unique( array_filter( $ids ) ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private function get_deleted_post_object_ids_since_baseline( $prefix, $baseline_ids ) {
        $baseline_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $baseline_ids ) ) ) );
        if ( empty( $baseline_ids ) ) {
            return array();
        }

        $existing = array_flip( array_map( 'strval', $this->filter_post_object_ids( $prefix, $baseline_ids ) ) );
        $deleted  = array();

        foreach ( $baseline_ids as $id ) {
            if ( ! isset( $existing[ (string) $id ] ) ) {
                $deleted[] = (int) $id;
            }
        }

        sort( $deleted, SORT_NUMERIC );
        return $deleted;
    }

    private function filter_post_object_ids( $prefix, $ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
        if ( empty( $ids ) ) {
            return array();
        }

        $valid_ids = array_flip( array_map( 'strval', $this->get_post_object_ids( $prefix ) ) );
        $filtered  = array();

        foreach ( $ids as $id ) {
            if ( isset( $valid_ids[ (string) $id ] ) ) {
                $filtered[] = (int) $id;
            }
        }

        sort( $filtered, SORT_NUMERIC );

        return $filtered;
    }

    private function post_object_signature( $prefix, $post_id, $search_url = '', $replace_url = '', $search_path = '', $replace_path = '' ) {
        $entry = $this->get_post_object_entry( $prefix, $post_id, $search_url, $replace_url, $search_path, $replace_path );
        return $entry['signature'];
    }

    private function get_post_object_entry( $prefix, $post_id, $search_url = '', $replace_url = '', $search_path = '', $replace_path = '' ) {
        $object = $this->read_post_object( $prefix, $post_id, $search_url, $replace_url, $search_path, $replace_path );
        if ( empty( $object['post'] ) ) {
            return array(
                'id'        => (int) $post_id,
                'object'    => $object,
                'signature' => '',
                'identity'  => '',
            );
        }

        return array(
            'id'        => (int) $post_id,
            'object'    => $object,
            'signature' => $this->post_object_signature_from_object( $object ),
            'identity'  => $this->post_object_identity_from_object( $object ),
        );
    }

    /**
     * Read a bounded set of content objects with a fixed number of queries.
     *
     * The returned object shape matches read_post_object(), while avoiding
     * separate post, metadata, taxonomy, and term-meta queries per object.
     *
     * @param string $prefix
     * @param array  $post_ids
     * @param string $search_url
     * @param string $replace_url
     * @param string $search_path
     * @param string $replace_path
     * @return array
     */
    private function get_post_object_entries( $prefix, $post_ids, $search_url = '', $replace_url = '', $search_path = '', $replace_path = '' ) {
        global $wpdb;

        $post_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $post_ids ) ) ) );
        if ( empty( $post_ids ) ) {
            return array();
        }

        $objects = array();
        foreach ( $post_ids as $post_id ) {
            $objects[ (string) $post_id ] = array(
                'post'  => array(),
                'meta'  => array(),
                'terms' => array(),
            );
        }

        $placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
        $posts_table  = $prefix . 'posts';
        $posts_sql    = stagebridge_sql_identifier( $posts_table );
        if ( '' === $posts_sql || ! $this->table_exists( $posts_table ) ) {
            return array();
        }

        $post_rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE ID IN ({$placeholders}) ORDER BY ID ASC",
                array_merge( array( $posts_sql ), $post_ids )
            ),
            ARRAY_A
        );
        $parent_rows = array();
        foreach ( (array) $post_rows as $post ) {
            $post_id = (int) ( $post['ID'] ?? 0 );
            if (
                $post_id <= 0 ||
                ( isset( $post['post_type'] ) && ( 'revision' === $post['post_type'] || StageBridge_WooCommerce::is_protected_post_type( $post['post_type'] ) ) ) ||
                ( isset( $post['post_status'] ) && 'auto-draft' === $post['post_status'] )
            ) {
                unset( $objects[ (string) $post_id ] );
                continue;
            }
            $objects[ (string) $post_id ]['post'] = $this->normalize_row_values( $post, $search_url, $replace_url, $search_path, $replace_path );
            $parent_rows[ (string) $post_id ]      = array(
                'post_parent' => (int) ( $post['post_parent'] ?? 0 ),
                'post_name'   => (string) ( $post['post_name'] ?? '' ),
            );
        }
        foreach ( $objects as $post_id => $object ) {
            if ( empty( $object['post'] ) ) {
                unset( $objects[ $post_id ] );
            }
        }
        if ( empty( $objects ) ) {
            return array();
        }

        $parent_rows = $this->load_post_parent_rows( $posts_sql, $parent_rows );
        foreach ( $objects as $post_id => &$object ) {
            $object['identity_parent_path'] = $this->get_post_parent_slug_path_from_rows( (int) $post_id, $parent_rows );
        }
        unset( $object );

        $active_ids          = array_map( 'intval', array_keys( $objects ) );
        $active_placeholders = implode( ', ', array_fill( 0, count( $active_ids ), '%d' ) );
        $postmeta_table      = $prefix . 'postmeta';
        $postmeta_sql        = stagebridge_sql_identifier( $postmeta_table );
        if ( '' !== $postmeta_sql && $this->table_exists( $postmeta_table ) ) {
            $meta_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ({$active_placeholders})",
                    array_merge( array( $postmeta_sql ), $active_ids )
                ),
                ARRAY_A
            );
            foreach ( (array) $meta_rows as $row ) {
                $post_id = (string) (int) $row['post_id'];
                if ( ! isset( $objects[ $post_id ] ) ) {
                    continue;
                }
                unset( $row['post_id'] );
                $objects[ $post_id ]['meta'][] = $this->normalize_row_values( $row, $search_url, $replace_url, $search_path, $replace_path );
            }
            foreach ( $objects as &$object ) {
                usort( $object['meta'], array( $this, 'sort_assoc_rows' ) );
            }
            unset( $object );
        }

        $term_rows            = array();
        $term_ids             = array();
        $terms_table          = $prefix . 'term_relationships';
        $terms_sql            = stagebridge_sql_identifier( $terms_table );
        $term_taxonomy_table  = $prefix . 'term_taxonomy';
        $term_taxonomy_sql    = stagebridge_sql_identifier( $term_taxonomy_table );
        $terms_lookup_table   = $prefix . 'terms';
        $terms_lookup_sql     = stagebridge_sql_identifier( $terms_lookup_table );
        $has_taxonomy_lookups = '' !== $term_taxonomy_sql && '' !== $terms_lookup_sql &&
            $this->table_exists( $term_taxonomy_table ) && $this->table_exists( $terms_lookup_table );

        if ( '' !== $terms_sql && $this->table_exists( $terms_table ) ) {
            if ( $has_taxonomy_lookups ) {
                $term_rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT tr.object_id, tr.term_taxonomy_id, tr.term_order, tt.taxonomy, tt.description, t.term_id, t.slug, t.name, t.term_group, pt.slug AS parent_slug FROM %i AS tr LEFT JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN %i AS t ON t.term_id = tt.term_id LEFT JOIN %i AS pt ON pt.term_id = tt.parent WHERE tr.object_id IN ({$active_placeholders})",
                        array_merge(
                            array( $terms_sql, $term_taxonomy_sql, $terms_lookup_sql, $terms_lookup_sql ),
                            $active_ids
                        )
                    ),
                    ARRAY_A
                );
            } else {
                $term_rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT object_id, term_taxonomy_id, term_order FROM %i WHERE object_id IN ({$active_placeholders})",
                        array_merge( array( $terms_sql ), $active_ids )
                    ),
                    ARRAY_A
                );
            }
            foreach ( (array) $term_rows as $row ) {
                if ( ! empty( $row['term_id'] ) ) {
                    $term_ids[] = (int) $row['term_id'];
                }
            }
        }

        $term_meta_by_id = array();
        $term_ids        = array_values( array_unique( array_filter( $term_ids ) ) );
        $termmeta_table  = $prefix . 'termmeta';
        $termmeta_sql    = stagebridge_sql_identifier( $termmeta_table );
        if ( ! empty( $term_ids ) && '' !== $termmeta_sql && $this->table_exists( $termmeta_table ) ) {
            $term_placeholders = implode( ', ', array_fill( 0, count( $term_ids ), '%d' ) );
            $term_meta_rows    = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT term_id, meta_key, meta_value FROM %i WHERE term_id IN ({$term_placeholders})",
                    array_merge( array( $termmeta_sql ), $term_ids )
                ),
                ARRAY_A
            );
            foreach ( (array) $term_meta_rows as $term_meta ) {
                $term_id = (string) (int) $term_meta['term_id'];
                unset( $term_meta['term_id'] );
                $term_meta_by_id[ $term_id ][] = $term_meta;
            }
            foreach ( $term_meta_by_id as &$term_meta ) {
                usort( $term_meta, array( $this, 'sort_assoc_rows' ) );
            }
            unset( $term_meta );
        }

        foreach ( (array) $term_rows as $row ) {
            $post_id = (string) (int) $row['object_id'];
            if ( ! isset( $objects[ $post_id ] ) ) {
                continue;
            }
            $term_id = (string) (int) ( $row['term_id'] ?? 0 );
            $objects[ $post_id ]['terms'][] = array(
                'term_taxonomy_id' => (string) $row['term_taxonomy_id'],
                'term_order'       => (string) $row['term_order'],
                'taxonomy'         => isset( $row['taxonomy'] ) ? (string) $row['taxonomy'] : '',
                'slug'             => isset( $row['slug'] ) ? (string) $row['slug'] : '',
                'name'             => isset( $row['name'] ) ? (string) $row['name'] : '',
                'description'      => isset( $row['description'] ) ? (string) $row['description'] : '',
                'term_group'       => isset( $row['term_group'] ) ? (int) $row['term_group'] : 0,
                'meta'             => $term_meta_by_id[ $term_id ] ?? array(),
                'parent_slug'      => isset( $row['parent_slug'] ) ? (string) $row['parent_slug'] : '',
            );
        }

        $entries = array();
        foreach ( $objects as $post_id => $object ) {
            usort( $object['terms'], array( $this, 'sort_assoc_rows' ) );
            $entries[ (string) $post_id ] = array(
                'id'        => (int) $post_id,
                'object'    => $object,
                'signature' => $this->post_object_signature_from_object( $object ),
                'identity'  => $this->post_object_identity_from_object( $object ),
            );
        }

        return $entries;
    }

    private function load_post_parent_rows( $posts_sql, $rows ) {
        global $wpdb;

        $rows = is_array( $rows ) ? $rows : array();
        for ( $depth = 0; $depth < 100; $depth++ ) {
            $missing = array();
            foreach ( $rows as $row ) {
                $parent_id = (int) ( $row['post_parent'] ?? 0 );
                if ( $parent_id > 0 && ! isset( $rows[ (string) $parent_id ] ) ) {
                    $missing[] = $parent_id;
                }
            }
            $missing = array_values( array_unique( $missing ) );
            if ( empty( $missing ) ) {
                break;
            }

            $placeholders = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );
            $parent_rows  = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT ID, post_parent, post_name FROM %i WHERE ID IN ({$placeholders})",
                    array_merge( array( $posts_sql ), $missing )
                ),
                ARRAY_A
            );
            if ( empty( $parent_rows ) ) {
                break;
            }
            foreach ( $parent_rows as $parent_row ) {
                $rows[ (string) (int) $parent_row['ID'] ] = array(
                    'post_parent' => (int) $parent_row['post_parent'],
                    'post_name'   => (string) $parent_row['post_name'],
                );
            }
        }

        return $rows;
    }

    private function get_post_parent_slug_path_from_rows( $post_id, $rows ) {
        $post_id = (int) $post_id;
        $parts   = array();
        $seen    = array();
        $parent  = isset( $rows[ (string) $post_id ] ) ? (int) $rows[ (string) $post_id ]['post_parent'] : 0;

        while ( $parent > 0 && count( $parts ) < 100 && empty( $seen[ $parent ] ) ) {
            $seen[ $parent ] = true;
            if ( ! isset( $rows[ (string) $parent ] ) ) {
                break;
            }
            $row = $rows[ (string) $parent ];
            array_unshift( $parts, sanitize_title( (string) $row['post_name'] ) );
            $parent = (int) $row['post_parent'];
        }

        return implode( '/', array_filter( $parts, 'strlen' ) );
    }

    private function read_post_object( $prefix, $post_id, $search_url = '', $replace_url = '', $search_path = '', $replace_path = '' ) {
        global $wpdb;

        $post_id = (int) $post_id;
        $object = array(
            'post' => array(),
            'meta' => array(),
            'terms' => array(),
        );

        $posts_table = $prefix . 'posts';
        $posts_sql   = stagebridge_sql_identifier( $posts_table );
        if ( '' !== $posts_sql && $this->table_exists( $posts_table ) ) {
            $post = $wpdb->get_row(
                $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d LIMIT 1', $posts_sql, $post_id ),
                ARRAY_A
            );
            if ( $post ) {
                if ( ( isset( $post['post_type'] ) && ( 'revision' === $post['post_type'] || StageBridge_WooCommerce::is_protected_post_type( $post['post_type'] ) ) ) || ( isset( $post['post_status'] ) && 'auto-draft' === $post['post_status'] ) ) {
                    return $object;
                }
                $object['post'] = $this->normalize_row_values( $post, $search_url, $replace_url, $search_path, $replace_path );
                $object['identity_parent_path'] = $this->get_post_parent_slug_path( $prefix, $post_id );
            }
        }

        $postmeta_table = $prefix . 'postmeta';
        $postmeta_sql   = stagebridge_sql_identifier( $postmeta_table );
        if ( '' !== $postmeta_sql && $this->table_exists( $postmeta_table ) ) {
            $meta_rows = $wpdb->get_results(
                $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d', $postmeta_sql, $post_id ),
                ARRAY_A
            );
            foreach ( (array) $meta_rows as $row ) {
                $object['meta'][] = $this->normalize_row_values( $row, $search_url, $replace_url, $search_path, $replace_path );
            }
            usort( $object['meta'], array( $this, 'sort_assoc_rows' ) );
        }

        $terms_table = $prefix . 'term_relationships';
        $terms_sql   = stagebridge_sql_identifier( $terms_table );
        if ( '' !== $terms_sql && $this->table_exists( $terms_table ) ) {
            $term_taxonomy_table = $prefix . 'term_taxonomy';
            $term_taxonomy_sql   = stagebridge_sql_identifier( $term_taxonomy_table );
            $terms_lookup_table  = $prefix . 'terms';
            $terms_lookup_sql    = stagebridge_sql_identifier( $terms_lookup_table );
            if ( '' !== $term_taxonomy_sql && '' !== $terms_lookup_sql && $this->table_exists( $term_taxonomy_table ) && $this->table_exists( $terms_lookup_table ) ) {
                $term_rows = $wpdb->get_results(
                    $wpdb->prepare(
                        'SELECT tr.term_taxonomy_id, tr.term_order, tt.taxonomy, tt.description, t.term_id, t.slug, t.name, t.term_group, pt.slug AS parent_slug FROM %i AS tr LEFT JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN %i AS t ON t.term_id = tt.term_id LEFT JOIN %i AS pt ON pt.term_id = tt.parent WHERE tr.object_id = %d',
                        $terms_sql,
                        $term_taxonomy_sql,
                        $terms_lookup_sql,
                        $terms_lookup_sql,
                        $post_id
                    ),
                    ARRAY_A
                );
            } else {
                $term_rows = $wpdb->get_results(
                    $wpdb->prepare( 'SELECT term_taxonomy_id, term_order FROM %i WHERE object_id = %d', $terms_sql, $post_id ),
                    ARRAY_A
                );
            }
            foreach ( (array) $term_rows as $row ) {
                $term_meta = array();
                $termmeta_table = $prefix . 'termmeta';
                $termmeta_sql = stagebridge_sql_identifier( $termmeta_table );
                if ( ! empty( $row['term_id'] ) && '' !== $termmeta_sql && $this->table_exists( $termmeta_table ) ) {
                    $term_meta = $wpdb->get_results(
                        $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE term_id = %d', $termmeta_sql, (int) $row['term_id'] ),
                        ARRAY_A
                    );
                    usort( $term_meta, array( $this, 'sort_assoc_rows' ) );
                }
                $object['terms'][] = array(
                    'term_taxonomy_id' => (string) $row['term_taxonomy_id'],
                    'term_order'       => (string) $row['term_order'],
                    'taxonomy'         => isset( $row['taxonomy'] ) ? (string) $row['taxonomy'] : '',
                    'slug'             => isset( $row['slug'] ) ? (string) $row['slug'] : '',
                    'name'             => isset( $row['name'] ) ? (string) $row['name'] : '',
                    'description'      => isset( $row['description'] ) ? (string) $row['description'] : '',
                    'term_group'       => isset( $row['term_group'] ) ? (int) $row['term_group'] : 0,
                    'meta'             => $term_meta,
                    'parent_slug'      => isset( $row['parent_slug'] ) ? (string) $row['parent_slug'] : '',
                );
            }
            usort( $object['terms'], array( $this, 'sort_assoc_rows' ) );
        }

        return $object;
    }

    private function write_post_object( $source_prefix, $dest_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path, $options = array() ) {
        global $wpdb;

        $options = wp_parse_args( $options, array(
            'target_post_id' => (int) $post_id,
            'insert_as_new'  => false,
            'id_map'         => array(),
            'protect_woocommerce_data' => true,
        ) );

        $source = $this->read_post_object( $source_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path );
        if ( empty( $source['post'] ) ) {
            return false;
        }

        $source_post_id = (int) $post_id;
        $target_post_id = max( 0, (int) $options['target_post_id'] );
        $id_map         = is_array( $options['id_map'] ) ? $options['id_map'] : array();
        $existing_target = $target_post_id > 0 ? $this->read_post_object( $dest_prefix, $target_post_id ) : array();

        $posts_table = $dest_prefix . 'posts';
        $post_row    = $source['post'];
        $wpdb->query( 'START TRANSACTION' );

        if ( isset( $post_row['post_parent'] ) ) {
            $post_row['post_parent'] = $this->remap_post_object_reference_id( $post_row['post_parent'], $id_map );
        }

        if ( $options['insert_as_new'] ) {
            $post_to_insert = $post_row;
            unset( $post_to_insert['ID'], $post_to_insert['guid'] );

            if ( false === $wpdb->insert( $posts_table, $post_to_insert ) ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }

            $target_post_id = (int) $wpdb->insert_id;
            $id_map[ (string) $source_post_id ] = $target_post_id;
            $guid = add_query_arg( 'p', $target_post_id, untrailingslashit( (string) $dest_url ) . '/' );
            if ( false === $wpdb->update( $posts_table, array( 'guid' => esc_url_raw( $guid ) ), array( 'ID' => $target_post_id ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
        } else {
            if ( $target_post_id > 0 ) {
                $post_row['ID'] = $target_post_id;
            }

            if ( $target_post_id > 0 && $target_post_id !== $source_post_id ) {
                $existing_target = $this->read_post_object( $dest_prefix, $target_post_id );
                if ( ! empty( $existing_target['post']['guid'] ) ) {
                    $post_row['guid'] = $existing_target['post']['guid'];
                }
            }

            if ( false === $wpdb->replace( $posts_table, $post_row ) ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }

            $target_post_id = isset( $post_row['ID'] ) ? (int) $post_row['ID'] : $target_post_id;
            $id_map[ (string) $source_post_id ] = $target_post_id;
        }

        $postmeta_table = $dest_prefix . 'postmeta';
        if ( $this->table_exists( $postmeta_table ) ) {
            $meta_to_write = $source['meta'];
            $is_product = isset( $source['post']['post_type'] ) && in_array( $source['post']['post_type'], array( 'product', 'product_variation' ), true );
            $is_coupon  = isset( $source['post']['post_type'] ) && 'shop_coupon' === $source['post']['post_type'];
            if ( ! empty( $options['protect_woocommerce_data'] ) && empty( $options['insert_as_new'] ) && $is_product && ! empty( $existing_target['post'] ) ) {
                $meta_to_write = array_values( array_filter( $meta_to_write, function( $meta ) {
                    return ! StageBridge_WooCommerce::is_protected_product_meta_key( isset( $meta['meta_key'] ) ? $meta['meta_key'] : '' );
                } ) );
                foreach ( (array) $existing_target['meta'] as $meta ) {
                    if ( StageBridge_WooCommerce::is_protected_product_meta_key( isset( $meta['meta_key'] ) ? $meta['meta_key'] : '' ) ) {
                        $meta_to_write[] = $meta;
                    }
                }
            }
            if ( ! empty( $options['protect_woocommerce_data'] ) && empty( $options['insert_as_new'] ) && $is_coupon && ! empty( $existing_target['post'] ) ) {
                $meta_to_write = array_values( array_filter( $meta_to_write, function( $meta ) {
                    return ! StageBridge_WooCommerce::is_protected_coupon_meta_key( isset( $meta['meta_key'] ) ? $meta['meta_key'] : '' );
                } ) );
                foreach ( (array) $existing_target['meta'] as $meta ) {
                    if ( StageBridge_WooCommerce::is_protected_coupon_meta_key( isset( $meta['meta_key'] ) ? $meta['meta_key'] : '' ) ) {
                        $meta_to_write[] = $meta;
                    }
                }
            }

            if ( false === $wpdb->delete( $postmeta_table, array( 'post_id' => $target_post_id ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
            foreach ( $meta_to_write as $meta ) {
                $meta_value = isset( $meta['meta_value'] ) ? $meta['meta_value'] : '';
                $meta_value = $this->remap_post_object_meta_value(
                    isset( $meta['meta_key'] ) ? $meta['meta_key'] : '',
                    $meta_value,
                    $id_map
                );
                if ( false === $wpdb->insert( $postmeta_table, array(
                    'post_id'    => $target_post_id,
                    'meta_key'   => isset( $meta['meta_key'] ) ? $meta['meta_key'] : '',
                    'meta_value' => $meta_value,
                ) ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return false;
                }
            }
        }

        $terms_table = $dest_prefix . 'term_relationships';
        if ( $this->table_exists( $terms_table ) ) {
            $terms_to_write = $source['terms'];
            $is_product = isset( $source['post']['post_type'] ) && in_array( $source['post']['post_type'], array( 'product', 'product_variation' ), true );
            if ( ! empty( $options['protect_woocommerce_data'] ) && empty( $options['insert_as_new'] ) && $is_product && ! empty( $existing_target['post'] ) ) {
                $terms_to_write = array_values( array_filter( $terms_to_write, function( $term ) {
                    return ! StageBridge_WooCommerce::is_protected_product_term(
                        isset( $term['taxonomy'] ) ? $term['taxonomy'] : '',
                        isset( $term['slug'] ) ? $term['slug'] : ''
                    );
                } ) );
                foreach ( (array) $existing_target['terms'] as $term ) {
                    if ( StageBridge_WooCommerce::is_protected_product_term(
                        isset( $term['taxonomy'] ) ? $term['taxonomy'] : '',
                        isset( $term['slug'] ) ? $term['slug'] : ''
                    ) ) {
                        $terms_to_write[] = $term;
                    }
                }
            }

            if ( false === $wpdb->delete( $terms_table, array( 'object_id' => $target_post_id ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
            $written_term_taxonomy_ids = array_values( array_filter( array_map( function( $term ) {
                return (int) ( $term['term_taxonomy_id'] ?? 0 );
            }, (array) ( $existing_target['terms'] ?? array() ) ) ) );
            foreach ( $terms_to_write as $term ) {
                $term_taxonomy_id = $this->resolve_dest_term_taxonomy_id( $dest_prefix, $term );
                if ( $term_taxonomy_id <= 0 || false === $wpdb->insert( $terms_table, array(
                    'object_id'        => $target_post_id,
                    'term_taxonomy_id' => $term_taxonomy_id,
                    'term_order'       => (int) $term['term_order'],
                ) ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return false;
                }
                $written_term_taxonomy_ids[] = $term_taxonomy_id;
            }
            $term_taxonomy_table = $dest_prefix . 'term_taxonomy';
            $relationships_sql = stagebridge_sql_identifier( $terms_table );
            if ( $this->table_exists( $term_taxonomy_table ) && '' !== $relationships_sql ) {
                foreach ( array_unique( $written_term_taxonomy_ids ) as $term_taxonomy_id ) {
                    $count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_taxonomy_id = %d', $relationships_sql, $term_taxonomy_id ) );
                    if ( false === $wpdb->update( $term_taxonomy_table, array( 'count' => $count ), array( 'term_taxonomy_id' => $term_taxonomy_id ) ) ) {
                        $wpdb->query( 'ROLLBACK' );
                        return false;
                    }
                }
            }
        }

        if ( isset( $is_product ) && $is_product && ! $this->sync_product_lookup_rows( $source_prefix, $dest_prefix, $source_post_id, $target_post_id, ! empty( $options['protect_woocommerce_data'] ) ) ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }

        $wpdb->query( 'COMMIT' );
        clean_post_cache( $target_post_id );
        clean_object_term_cache( $target_post_id, isset( $source['post']['post_type'] ) ? $source['post']['post_type'] : 'post' );

        if ( isset( $is_product ) && $is_product && function_exists( 'wc_get_product' ) ) {
            clean_post_cache( $target_post_id );
            if ( function_exists( 'wc_delete_product_transients' ) ) {
                wc_delete_product_transients( $target_post_id );
            }
        }

        return $target_post_id;
    }

    private function resolve_dest_term_taxonomy_id( $dest_prefix, $term ) {
        global $wpdb;

        $taxonomy = sanitize_key( (string) ( $term['taxonomy'] ?? '' ) );
        $slug     = sanitize_title( (string) ( $term['slug'] ?? '' ) );
        if ( '' === $taxonomy || '' === $slug ) {
            return 0;
        }

        $terms_table = $dest_prefix . 'terms';
        $taxonomy_table = $dest_prefix . 'term_taxonomy';
        $terms_sql = stagebridge_sql_identifier( $terms_table );
        $taxonomy_sql = stagebridge_sql_identifier( $taxonomy_table );
        if ( '' === $terms_sql || '' === $taxonomy_sql || ! $this->table_exists( $terms_table ) || ! $this->table_exists( $taxonomy_table ) ) {
            return 0;
        }

        $existing = $wpdb->get_var( $wpdb->prepare(
            'SELECT tt.term_taxonomy_id FROM %i AS tt INNER JOIN %i AS t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 1',
            $taxonomy_sql,
            $terms_sql,
            $taxonomy,
            $slug
        ) );
        $parent_id = 0;
        $parent_slug = sanitize_title( (string) ( $term['parent_slug'] ?? '' ) );
        if ( '' !== $parent_slug ) {
            $parent_id = (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT t.term_id FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s LIMIT 1',
                $terms_sql,
                $taxonomy_sql,
                $parent_slug,
                $taxonomy
            ) );
        }
        if ( $existing ) {
            $dest_term_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_taxonomy_id = %d', $taxonomy_sql, $existing ) );
            if ( $dest_term_id > 0 ) {
                if ( false === $wpdb->update( $terms_table, array(
                    'name'       => (string) ( $term['name'] ?? $slug ),
                    'term_group' => (int) ( $term['term_group'] ?? 0 ),
                ), array( 'term_id' => $dest_term_id ) ) ) {
                    return 0;
                }
                if ( false === $wpdb->update( $taxonomy_table, array(
                    'description' => (string) ( $term['description'] ?? '' ),
                    'parent'      => $parent_id,
                ), array( 'term_taxonomy_id' => (int) $existing ) ) ) {
                    return 0;
                }
                if ( ! $this->sync_dest_term_meta( $dest_prefix, $dest_term_id, (array) ( $term['meta'] ?? array() ) ) ) {
                    return 0;
                }
            }
            return (int) $existing;
        }

        $inserted = $wpdb->insert( $terms_table, array(
            'name'       => (string) ( $term['name'] ?? $slug ),
            'slug'       => $slug,
            'term_group' => (int) ( $term['term_group'] ?? 0 ),
        ) );
        if ( false === $inserted ) {
            return 0;
        }
        $term_id = (int) $wpdb->insert_id;
        $inserted = $wpdb->insert( $taxonomy_table, array(
            'term_id'     => $term_id,
            'taxonomy'    => $taxonomy,
            'description' => (string) ( $term['description'] ?? '' ),
            'parent'      => $parent_id,
            'count'       => 0,
        ) );
        $term_taxonomy_id = (int) $wpdb->insert_id;
        if ( false === $inserted || ! $this->sync_dest_term_meta( $dest_prefix, $term_id, (array) ( $term['meta'] ?? array() ) ) ) {
            return 0;
        }
        return $term_taxonomy_id;
    }

    private function sync_dest_term_meta( $dest_prefix, $term_id, $meta_rows ) {
        global $wpdb;

        $table = $dest_prefix . 'termmeta';
        if ( ! $this->table_exists( $table ) ) {
            return empty( $meta_rows );
        }
        if ( false === $wpdb->delete( $table, array( 'term_id' => (int) $term_id ) ) ) {
            return false;
        }
        foreach ( (array) $meta_rows as $meta ) {
            if ( false === $wpdb->insert( $table, array(
                'term_id'    => (int) $term_id,
                'meta_key'   => (string) ( $meta['meta_key'] ?? '' ),
                'meta_value' => (string) ( $meta['meta_value'] ?? '' ),
            ) ) ) {
                return false;
            }
        }
        return true;
    }

    private function sync_product_lookup_rows( $source_prefix, $dest_prefix, $source_id, $target_id, $protect_live_data ) {
        global $wpdb;

        $source_table = $source_prefix . 'wc_product_meta_lookup';
        $dest_table   = $dest_prefix . 'wc_product_meta_lookup';
        if ( $this->table_exists( $source_table ) && $this->table_exists( $dest_table ) ) {
            $source_sql = stagebridge_sql_identifier( $source_table );
            $dest_sql   = stagebridge_sql_identifier( $dest_table );
            $source_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d LIMIT 1', $source_sql, $source_id ), ARRAY_A );
            $dest_row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d LIMIT 1', $dest_sql, $target_id ), ARRAY_A );
            if ( $source_row ) {
                $source_row['product_id'] = $target_id;
                if ( $protect_live_data && $dest_row ) {
                    foreach ( array( 'stock_quantity', 'stock_status', 'total_sales' ) as $column ) {
                        if ( array_key_exists( $column, $dest_row ) ) {
                            $source_row[ $column ] = $dest_row[ $column ];
                        }
                    }
                }
                if ( false === $wpdb->replace( $dest_table, $source_row ) ) {
                    return false;
                }
            }
        }

        $source_table = $source_prefix . 'wc_product_attributes_lookup';
        $dest_table   = $dest_prefix . 'wc_product_attributes_lookup';
        if ( $this->table_exists( $source_table ) && $this->table_exists( $dest_table ) ) {
            $source_sql = stagebridge_sql_identifier( $source_table );
            $source_rows = $wpdb->get_results(
                $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d OR product_or_parent_id = %d', $source_sql, $source_id, $source_id ),
                ARRAY_A
            );
            $dest_sql = stagebridge_sql_identifier( $dest_table );
            if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE product_id = %d OR product_or_parent_id = %d', $dest_sql, $target_id, $target_id ) ) ) {
                return false;
            }
            foreach ( $source_rows as $row ) {
                if ( isset( $row['product_id'] ) && (int) $row['product_id'] === (int) $source_id ) {
                    $row['product_id'] = $target_id;
                }
                if ( isset( $row['product_or_parent_id'] ) && (int) $row['product_or_parent_id'] === (int) $source_id ) {
                    $row['product_or_parent_id'] = $target_id;
                }
                if ( false === $wpdb->insert( $dest_table, $row ) ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function delete_post_object( $prefix, $post_id ) {
        global $wpdb;

        $deleted = false;
        $wpdb->query( 'START TRANSACTION' );
        foreach ( array(
            'postmeta' => array( 'column' => 'post_id' ),
            'term_relationships' => array( 'column' => 'object_id' ),
            'posts' => array( 'column' => 'ID' ),
        ) as $suffix => $config ) {
            $table = $prefix . $suffix;
            if ( ! $this->table_exists( $table ) ) {
                continue;
            }
            $result = $wpdb->delete( $table, array( $config['column'] => (int) $post_id ) );
            if ( false === $result ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
            if ( false !== $result ) {
                $deleted = true;
            }
        }

        $wpdb->query( 'COMMIT' );
        clean_post_cache( (int) $post_id );

        return $deleted;
    }

    private function sort_assoc_rows( $a, $b ) {
        return strcmp( wp_json_encode( $a ), wp_json_encode( $b ) );
    }

    private function normalize_content_object_baseline( $content_objects ) {
        $normalized = array();

        foreach ( (array) $content_objects as $post_id => $entry ) {
            $signature = '';
            $source_signature = '';
            $dest_signature = '';
            $identity  = '';
            $source_id = (int) $post_id;
            $dest_id   = (int) $post_id;

            if ( is_array( $entry ) ) {
                $signature = isset( $entry['signature'] ) ? (string) $entry['signature'] : '';
                $source_signature = isset( $entry['source_signature'] ) ? (string) $entry['source_signature'] : $signature;
                $dest_signature = isset( $entry['dest_signature'] ) ? (string) $entry['dest_signature'] : $signature;
                $identity  = isset( $entry['identity'] ) ? (string) $entry['identity'] : '';
                $source_id = isset( $entry['source_id'] ) ? (int) $entry['source_id'] : (int) $post_id;
                $dest_id   = isset( $entry['dest_id'] ) ? (int) $entry['dest_id'] : (int) $post_id;
            } else {
                $signature = (string) $entry;
                $source_signature = $signature;
                $dest_signature = $signature;
            }

            $normalized[ (string) (int) $post_id ] = array(
                'signature' => $signature,
                'source_signature' => $source_signature,
                'dest_signature' => $dest_signature,
                'identity'  => $identity,
                'source_id' => $source_id,
                'dest_id'   => $dest_id,
            );
        }

        return $normalized;
    }

    private function make_content_baseline_entry( $source_entry, $dest_entry ) {
        return array(
            'signature'        => (string) ( $source_entry['signature'] ?? '' ),
            'source_signature' => (string) ( $source_entry['signature'] ?? '' ),
            'dest_signature'   => (string) ( $dest_entry['signature'] ?? '' ),
            'identity'         => (string) ( $source_entry['identity'] ?? $dest_entry['identity'] ?? '' ),
            'source_id'        => (int) ( $source_entry['id'] ?? 0 ),
            'dest_id'          => (int) ( $dest_entry['id'] ?? 0 ),
        );
    }

    private function post_object_signature_from_object( $object ) {
        if ( empty( $object['post'] ) ) {
            return '';
        }

        $signature_object = $this->post_object_signature_data( $object );

        return md5( wp_json_encode( $signature_object ) );
    }

    private function post_object_signature_data( $object ) {
        $signature_object = $object;
        unset( $signature_object['identity_parent_path'] );
        $post_type = isset( $signature_object['post']['post_type'] ) ? $signature_object['post']['post_type'] : '';
        if ( in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
            // Stock-only WooCommerce updates refresh these timestamps. Stock is
            // preserved separately, so they must not create a content conflict.
            unset( $signature_object['post']['post_modified'], $signature_object['post']['post_modified_gmt'] );
            $signature_object['meta'] = array_values( array_filter( (array) $signature_object['meta'], function( $meta ) {
                return ! StageBridge_WooCommerce::is_protected_product_meta_key( isset( $meta['meta_key'] ) ? $meta['meta_key'] : '' );
            } ) );
            $signature_object['terms'] = array_values( array_filter( (array) $signature_object['terms'], function( $term ) {
                return ! StageBridge_WooCommerce::is_protected_product_term(
                    isset( $term['taxonomy'] ) ? $term['taxonomy'] : '',
                    isset( $term['slug'] ) ? $term['slug'] : ''
                );
            } ) );
        }
        if ( 'shop_coupon' === $post_type ) {
            unset( $signature_object['post']['post_modified'], $signature_object['post']['post_modified_gmt'] );
            $signature_object['meta'] = array_values( array_filter( (array) $signature_object['meta'], function( $meta ) {
                return ! StageBridge_WooCommerce::is_protected_coupon_meta_key( isset( $meta['meta_key'] ) ? $meta['meta_key'] : '' );
            } ) );
        }

        return $signature_object;
    }

    private function post_object_identity_from_object( $object ) {
        if ( empty( $object['post'] ) || ! is_array( $object['post'] ) ) {
            return '';
        }

        $post_type = isset( $object['post']['post_type'] ) ? sanitize_key( (string) $object['post']['post_type'] ) : 'post';
        $post_name = isset( $object['post']['post_name'] ) ? sanitize_title( (string) $object['post']['post_name'] ) : '';
        if ( '' !== $post_name ) {
            $parent_path = isset( $object['identity_parent_path'] ) ? trim( strtolower( (string) $object['identity_parent_path'] ), '/' ) : '';
            return 'slug2:' . $post_type . '|' . $parent_path . '|' . strtolower( $post_name );
        }

        $guid = isset( $object['post']['guid'] ) ? untrailingslashit( strtolower( (string) $object['post']['guid'] ) ) : '';
        if ( '' !== $guid ) {
            return 'guid:' . $post_type . '|' . $guid;
        }

        return '';
    }

    private function find_post_object_id_by_identity( $prefix, $identity ) {
        global $wpdb;

        $identity    = (string) $identity;
        $posts_table = $prefix . 'posts';
        $posts_sql   = stagebridge_sql_identifier( $posts_table );
        if ( '' === $identity || '' === $posts_sql || ! $this->table_exists( $posts_table ) ) {
            return 0;
        }

        $parts = explode( '|', $identity, 2 );
        if ( 2 !== count( $parts ) ) {
            return 0;
        }

        list( $type, $value ) = $parts;
        $value = (string) $value;

        if ( 0 === strpos( $type, 'slug:' ) ) {
            $post_type = substr( $type, 5 );
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT ID FROM %i WHERE post_type = %s AND post_name = %s AND post_status <> %s ORDER BY ID ASC LIMIT 1',
                    $posts_sql,
                    $post_type,
                    $value,
                    'auto-draft'
                )
            );
        }

        if ( 0 === strpos( $type, 'slug2:' ) ) {
            $post_type = substr( $type, 6 );
            $separator = strrpos( $value, '|' );
            if ( false === $separator ) {
                return 0;
            }
            $parent_path = substr( $value, 0, $separator );
            $post_name   = substr( $value, $separator + 1 );
            $candidate_ids = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT ID FROM %i WHERE post_type = %s AND post_name = %s AND post_status <> %s ORDER BY ID ASC',
                    $posts_sql,
                    $post_type,
                    $post_name,
                    'auto-draft'
                )
            );
            foreach ( (array) $candidate_ids as $candidate_id ) {
                if ( $parent_path === $this->get_post_parent_slug_path( $prefix, (int) $candidate_id ) ) {
                    return (int) $candidate_id;
                }
            }
            return 0;
        }

        if ( 0 === strpos( $type, 'guid:' ) ) {
            $post_type = substr( $type, 5 );
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT ID FROM %i WHERE post_type = %s AND guid = %s AND post_status <> %s ORDER BY ID ASC LIMIT 1',
                    $posts_sql,
                    $post_type,
                    $value,
                    'auto-draft'
                )
            );
        }

        return 0;
    }

    private function get_post_parent_slug_path( $prefix, $post_id ) {
        global $wpdb;

        $posts_table = stagebridge_sql_identifier( $prefix . 'posts' );
        if ( '' === $posts_table || ! $this->table_exists( $prefix . 'posts' ) ) {
            return '';
        }
        $parent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $posts_table, (int) $post_id ) );
        $parts  = array();
        $seen   = array();
        while ( $parent > 0 && count( $parts ) < 100 && empty( $seen[ $parent ] ) ) {
            $seen[ $parent ] = true;
            $row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_parent, post_name FROM %i WHERE ID = %d', $posts_table, $parent ), ARRAY_A );
            if ( ! $row ) {
                break;
            }
            array_unshift( $parts, sanitize_title( (string) $row['post_name'] ) );
            $parent = (int) $row['post_parent'];
        }
        return implode( '/', array_filter( $parts, 'strlen' ) );
    }

    private function remap_post_object_reference_id( $value, $id_map ) {
        $string = trim( (string) $value );
        if ( '' === $string || ! is_numeric( $string ) ) {
            return $value;
        }

        $key = (string) (int) $string;
        if ( isset( $id_map[ $key ] ) ) {
            return (int) $id_map[ $key ];
        }

        return (int) $string;
    }

    private function remap_post_object_meta_value( $meta_key, $meta_value, $id_map ) {
        if ( ! is_scalar( $meta_value ) ) {
            return $meta_value;
        }

        $post_reference_keys = array(
            '_thumbnail_id',
            '_menu_item_object_id',
            '_menu_item_menu_item_parent',
        );

        if ( in_array( (string) $meta_key, $post_reference_keys, true ) ) {
            return (string) $this->remap_post_object_reference_id( $meta_value, $id_map );
        }

        return $meta_value;
    }

    private function row_signature( $row, $search_url = '', $replace_url = '', $search_path = '', $replace_path = '' ) {
        $row = $this->normalize_row_values( $row, $search_url, $replace_url, $search_path, $replace_path );
        ksort( $row );
        return md5( wp_json_encode( $row ) );
    }

    private function normalize_row_values( $row, $search_url = '', $replace_url = '', $search_path = '', $replace_path = '' ) {
        foreach ( $row as $key => $value ) {
            if ( null === $value ) continue;
            if ( '' !== $search_url && $search_url !== $replace_url ) {
                $value = $this->maybe_replace( $search_url, $replace_url, $value );
            }
            if ( '' !== $search_path && $search_path !== $replace_path ) {
                $value = $this->maybe_replace( $search_path, $replace_path, $value );
            }
            $row[ $key ] = $value;
        }
        return $row;
    }

    private function add_row_conflict( &$summary, $table_suffix, $row_id ) {
        if ( count( $summary['conflicts'] ) >= 20 ) return;
        $summary['conflicts'][] = array(
            'table' => $table_suffix,
            'row'   => $row_id,
        );
    }

    private function table_has_changed( $source_table, $dest_table ) {
        $source_sig = $this->get_table_signature( $source_table );
        $dest_sig   = $this->get_table_signature( $dest_table );

        if ( ! $source_sig || ! $dest_sig ) return true;

        return $source_sig !== $dest_sig;
    }

    private function get_table_signature( $table ) {
        global $wpdb;

        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql ) {
            return '';
        }

        $schema_hash = $this->get_table_schema_signature( $table );

        $checksum = $wpdb->get_row( $wpdb->prepare( 'CHECKSUM TABLE %i', $table_sql ), ARRAY_A );
        if ( $checksum && isset( $checksum['Checksum'] ) && null !== $checksum['Checksum'] ) {
            return 'schema:' . $schema_hash . '|checksum:' . $checksum['Checksum'];
        }

        $status = $wpdb->get_row(
            $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ),
            ARRAY_A
        );
        if ( ! $status ) return '';

        return 'schema:' . $schema_hash . '|status:' . md5( wp_json_encode( array(
            'rows'        => (int) $status['Rows'],
            'data_length' => (int) $status['Data_length'],
            'index_length'=> (int) $status['Index_length'],
            'auto_inc'    => isset( $status['Auto_increment'] ) ? (int) $status['Auto_increment'] : 0,
            'update_time' => isset( $status['Update_time'] ) ? (string) $status['Update_time'] : '',
        ) ) );
    }

    private function get_table_schema_signature( $table ) {
        global $wpdb;

        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql ) {
            return '';
        }
        $create_row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table_sql ), ARRAY_N );
        $create_sql = isset( $create_row[1] ) ? (string) $create_row[1] : '';
        $create_sql = preg_replace( '/\s+AUTO_INCREMENT=\d+/i', '', $create_sql );
        return md5( preg_replace( '/\s+/', ' ', trim( $create_sql ) ) );
    }

    private function table_signature_matches_baseline( $current, $baseline ) {
        $current  = (string) $current;
        $baseline = (string) $baseline;
        if ( '' === $current || '' === $baseline ) {
            return false;
        }
        if ( hash_equals( $current, $baseline ) ) {
            return true;
        }

        foreach ( array( 'checksum:', 'status:' ) as $marker ) {
            if ( 0 === strpos( $baseline, $marker ) ) {
                $position = strpos( $current, '|' . $marker );
                return false !== $position && hash_equals( $baseline, substr( $current, $position + 1 ) );
            }
        }
        return false;
    }

    /**
     * Serialization-safe search/replace across all tables with $prefix.
     */
    public function search_replace( $search, $replace, $prefix, $progress = array() ) {
        $tables = isset( $progress['tables'] ) && is_array( $progress['tables'] )
            ? array_values( array_filter( array_map( 'sanitize_text_field', $progress['tables'] ) ) )
            : $this->get_tables( $prefix );
        $tables = array_values( array_filter( $tables, function( $table ) use ( $prefix ) {
            return is_string( $table ) && 0 === strpos( $table, $prefix ) && $this->table_exists( $table );
        } ) );

        if ( empty( $tables ) ) {
            if ( ! empty( $progress['start'] ) || ! empty( $progress['end'] ) ) {
                $label = isset( $progress['label'] ) ? sanitize_text_field( $progress['label'] ) : 'Updating URLs';
                StageBridge_Progress::update( $label . ' complete.', isset( $progress['end'] ) ? (int) $progress['end'] : 100, 100 );
            }
            return true;
        }

        $total_tables = max( 1, count( $tables ) );
        $start = isset( $progress['start'] ) ? (int) $progress['start'] : 0;
        $end   = isset( $progress['end'] ) ? (int) $progress['end'] : 0;
        $label = isset( $progress['label'] ) ? sanitize_text_field( $progress['label'] ) : 'Updating URLs';
        $heartbeat_callback = isset( $progress['heartbeat_callback'] ) && is_callable( $progress['heartbeat_callback'] )
            ? $progress['heartbeat_callback']
            : null;

        foreach ( $tables as $index => $table ) {
            $offset = 0;
            $candidate_columns = $this->get_search_replace_candidate_columns( $table, array( array( $search, $replace ) ) );
            if ( is_wp_error( $candidate_columns ) ) {
                return $candidate_columns;
            }
            if ( empty( $candidate_columns ) ) {
                continue;
            }
            do {
                if ( $start || $end ) {
                    $pct = $start + (int) round( ( ( $index / $total_tables ) * max( 1, $end - $start ) ) );
                    StageBridge_Progress::update(
                        $label . ': table ' . ( $index + 1 ) . ' / ' . $total_tables . ', row ' . $offset,
                        $pct,
                        100
                    );
                }

                $result = $this->search_replace_table_chunk(
                    $table,
                    array( array( $search, $replace ) ),
                    $offset,
                    300,
                    $candidate_columns
                );
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
                if ( $heartbeat_callback ) {
                    $heartbeat = call_user_func( $heartbeat_callback );
                    if ( is_wp_error( $heartbeat ) ) {
                        return $heartbeat;
                    }
                }

                $offset = (int) $result['next_offset'];
            } while ( empty( $result['done'] ) );
        }

        if ( $start || $end ) {
            StageBridge_Progress::update( $label . ' complete.', $end, 100 );
        }

        return true;
    }

    public function search_replace_table( $table, $replacements ) {
        $offset = 0;
        $total  = 0;
        do {
            $result = $this->search_replace_table_chunk( $table, $replacements, $offset, 300 );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            $total += (int) $result['processed'];
            $offset = (int) $result['next_offset'];
        } while ( empty( $result['done'] ) );

        return $total;
    }

    /**
     * Serialization-safe search/replace for one table chunk.
     *
     * @param string $table        Full table name.
     * @param array  $replacements Array of [ search, replace ] pairs.
     * @param int    $offset       Row offset for this chunk.
     * @param int    $limit        Rows to process.
     * @return array|WP_Error
     */
    public function search_replace_table_chunk( $table, $replacements, $offset = 0, $limit = 200, $candidate_columns = null ) {
        global $wpdb;

        $offset = max( 0, (int) $offset );
        $limit  = max( 10, min( 1000, (int) $limit ) );

        $columns = $this->get_described_columns( $table );
        if ( empty( $columns ) ) return array( 'done' => true, 'processed' => 0, 'next_offset' => $offset );

        $pk = $this->get_primary_key_from_columns( $columns );
        if ( ! $pk ) {
            return array( 'done' => true, 'processed' => 0, 'next_offset' => $offset );
        }

        $text_cols = $this->get_text_columns_from_columns( $columns );
        if ( empty( $text_cols ) ) {
            return array( 'done' => true, 'processed' => 0, 'next_offset' => $offset );
        }
        if ( is_array( $candidate_columns ) ) {
            $allowed = array_fill_keys( array_map( 'strval', $candidate_columns ), true );
            $text_cols = array_values( array_filter( $text_cols, static function( $column ) use ( $allowed ) {
                return isset( $allowed[ (string) $column ] );
            } ) );
            if ( empty( $text_cols ) ) {
                return array( 'done' => true, 'processed' => 0, 'next_offset' => $offset );
            }
        }

        $candidate_where = $this->build_search_replace_candidate_where( $text_cols, $replacements );
        if ( empty( $candidate_where['sql'] ) ) {
            return array( 'done' => true, 'processed' => 0, 'next_offset' => $offset );
        }

        $table_sql   = stagebridge_sql_identifier( $table );
        $select_cols = array_filter( array_unique( array_merge( array( $pk ), $text_cols ) ) );
        $select_cols = array_values( array_filter( array_map( static function( $column ) {
            return stagebridge_sql_identifier( $column );
        }, $select_cols ) ) );
        if ( '' === $table_sql || empty( $select_cols ) ) {
            return array( 'done' => true, 'processed' => 0, 'next_offset' => $offset );
        }

        $select_sql = implode( ', ', array_fill( 0, count( $select_cols ), '%i' ) );
        $params = array_merge( $select_cols, array( $table_sql ), $candidate_where['params'], array( $limit, $offset ) );
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT {$select_sql} FROM %i WHERE {$candidate_where['sql']} LIMIT %d OFFSET %d", $params ),
            ARRAY_A
        );
        if ( ! is_array( $rows ) ) {
            return new WP_Error( 'search_replace_chunk_failed', 'Could not read table chunk: ' . $table );
        }

        $changed = 0;
        foreach ( $rows as $row ) {
            $update = array();
            foreach ( $text_cols as $col ) {
                if ( ! isset( $row[ $col ] ) ) continue;
                $original = $row[ $col ];
                $updated  = $original;
                foreach ( (array) $replacements as $pair ) {
                    if ( ! is_array( $pair ) || count( $pair ) < 2 ) continue;
                    try {
                        $updated = $this->maybe_replace( $pair[0], $pair[1], $updated );
                    } catch ( Throwable $e ) {
                        StageBridge_Progress::log( 'Skipped URL replacement in ' . $table . '.' . $col . ' at row ' . $offset . ': ' . $e->getMessage(), 'warning', 'cloner' );
                        $updated = $original;
                        break;
                    }
                }
                if ( $updated !== $original ) {
                    $update[ $col ] = $updated;
                }
            }
            if ( ! empty( $update ) && isset( $row[ $pk ] ) ) {
                if ( false !== $wpdb->update( $table, $update, array( $pk => $row[ $pk ] ) ) ) {
                    $changed++;
                }
            }
        }

        $processed = count( $rows );
        $next_offset = $changed > 0 ? 0 : $offset + $processed;
        return array(
            'done'        => $processed < $limit,
            'processed'   => $processed,
            'changed'     => $changed,
            'next_offset' => $next_offset,
            'table'       => $table,
            'offset'      => $offset,
        );
    }

    /**
     * Find text columns that actually contain one of the replacement needles.
     *
     * This allows long operations to skip URL replacement for plugin tables that
     * were swapped but never contained staging URLs or filesystem paths.
     *
     * @param string $table        Full table name.
     * @param array  $replacements Array of [ search, replace ] pairs.
     * @return array|WP_Error
     */
    public function get_search_replace_candidate_columns( $table, $replacements ) {
        global $wpdb;

        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql ) {
            return array();
        }

        $columns = $this->get_described_columns( $table );
        if ( empty( $columns ) ) {
            return array();
        }

        $text_cols = $this->get_text_columns_from_columns( $columns );
        $needles   = $this->get_search_replace_needles( $replacements );
        if ( empty( $text_cols ) || empty( $needles ) ) {
            return array();
        }

        $candidate_where = $this->build_search_replace_candidate_where( $text_cols, $replacements );
        if ( empty( $candidate_where['sql'] ) ) {
            return array();
        }

        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM %i WHERE {$candidate_where['sql']} LIMIT 1",
                array_merge( array( $table_sql ), $candidate_where['params'] )
            )
        );
        if ( '' !== $wpdb->last_error ) {
            return new WP_Error( 'search_replace_candidate_check_failed', 'Could not check URL replacement candidates for table: ' . $table );
        }
        if ( null === $found ) {
            return array();
        }

        /*
         * If a table has many text columns or search variants, another round of
         * per-column probing can cost more than it saves. Returning all text
         * columns still gives the caller the important win: skip tables with no
         * staging URL/path candidates at all.
         */
        if ( count( $text_cols ) > 4 || count( $needles ) > 2 ) {
            return array_values( $text_cols );
        }

        $candidate_columns = array();
        foreach ( $text_cols as $col ) {
            $col_sql = stagebridge_sql_identifier( $col );
            if ( '' === $col_sql ) {
                continue;
            }

            foreach ( $needles as $needle ) {
                $found = $wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT 1 FROM %i WHERE %i LIKE %s LIMIT 1',
                        $table_sql,
                        $col_sql,
                        '%' . $wpdb->esc_like( $needle ) . '%'
                    )
                );
                if ( '' !== $wpdb->last_error ) {
                    return new WP_Error( 'search_replace_candidate_check_failed', 'Could not check URL replacement candidates for table: ' . $table );
                }
                if ( null !== $found ) {
                    $candidate_columns[] = (string) $col;
                    break;
                }
            }
        }

        return array_values( array_unique( $candidate_columns ) );
    }

    private function get_described_columns( $table ) {
        global $wpdb;
        $table_sql = stagebridge_sql_identifier( $table );
        if ( '' === $table_sql ) {
            return array();
        }
        return (array) $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table_sql ) );
    }

    private function get_primary_key_from_columns( $columns ) {
        foreach ( (array) $columns as $col ) {
            if ( isset( $col->Key, $col->Field ) && 'PRI' === $col->Key ) {
                return $col->Field;
            }
        }
        return '';
    }

    private function get_text_columns_from_columns( $columns ) {
        $text_cols = array();
        foreach ( (array) $columns as $col ) {
            if ( ! isset( $col->Field, $col->Type ) ) continue;
            if ( preg_match( '/char|text|blob|json|enum|set/i', $col->Type ) ) {
                $text_cols[] = $col->Field;
            }
        }
        return $text_cols;
    }

    private function get_column_names_from_columns( $columns ) {
        $names = array();
        foreach ( (array) $columns as $col ) {
            if ( isset( $col->Field ) && '' !== (string) $col->Field ) {
                $names[] = (string) $col->Field;
            }
        }
        return $names;
    }

    private function get_order_columns_from_columns( $columns ) {
        $primary = array();
        foreach ( (array) $columns as $col ) {
            if ( isset( $col->Key, $col->Field ) && 'PRI' === $col->Key ) {
                $primary[] = (string) $col->Field;
            }
        }

        if ( ! empty( $primary ) ) {
            return $primary;
        }

        $names = $this->get_column_names_from_columns( $columns );
        return empty( $names ) ? array() : array( $names[0] );
    }

    private function build_search_replace_candidate_where( $text_cols, $replacements ) {
        global $wpdb;

        $clauses = array();
        $params  = array();
        $needles = $this->get_search_replace_needles( $replacements );
        if ( empty( $needles ) ) {
            return array( 'sql' => '', 'params' => array() );
        }

        foreach ( (array) $text_cols as $col ) {
            $safe_col = stagebridge_sql_identifier( $col );
            if ( '' === $safe_col ) {
                continue;
            }
            foreach ( $needles as $needle ) {
                $clauses[] = '%i LIKE %s';
                $params[]  = $safe_col;
                $params[]  = '%' . $wpdb->esc_like( $needle ) . '%';
            }
        }

        return array(
            'sql'    => implode( ' OR ', $clauses ),
            'params' => $params,
        );
    }

    private function get_search_replace_needles( $replacements ) {
        $needles = array();
        foreach ( (array) $replacements as $pair ) {
            if ( ! is_array( $pair ) || count( $pair ) < 2 || ! is_string( $pair[0] ) || '' === $pair[0] ) {
                continue;
            }

            $search = $pair[0];
            $needles[] = $search;
            $needles[] = rawurlencode( $search );

            $json_escaped = str_replace( '/', '\\/', $search );
            if ( $json_escaped !== $search ) {
                $needles[] = $json_escaped;
                $needles[] = rawurlencode( $json_escaped );
            }
        }

        return array_values( array_filter( array_unique( $needles ), static function( $needle ) {
            return is_string( $needle ) && '' !== $needle;
        } ) );
    }

    /**
     * Replace $search with $replace inside a value that may be serialized.
     */
    public function maybe_replace( $search, $replace, $data ) {
        if ( ! is_string( $data ) || '' === $data || ! $this->contains_replace_candidate( $data, $search ) ) {
            return $data;
        }

        if ( is_serialized( $data ) ) {
            $unserialized = $this->safe_unserialize( $data );
            if ( false !== $unserialized || 'b:0;' === $data ) {
                if ( $this->contains_incomplete_class( $unserialized ) ) {
                    StageBridge_Logger::log( 'Skipped URL replacement in serialized object payload that could not be safely hydrated.', 'warning', 'db_replace' );
                    return $data;
                }
                $result = $this->recursive_replace( $search, $replace, $unserialized );
                $encoded = serialize( $result );
                if ( ! $this->serialized_shape_matches( $unserialized, $encoded ) ) {
                    StageBridge_Logger::log( 'Skipped URL replacement because serialized payload failed integrity verification.', 'warning', 'db_replace' );
                    return $data;
                }
                return $encoded;
            }
            StageBridge_Logger::log( 'Skipped URL replacement in invalid serialized payload.', 'warning', 'db_replace' );
            return $data;
        }

        $trimmed = trim( $data );
        if ( $this->looks_like_json( $trimmed ) ) {
            $decoded = json_decode( $data, true );
            if ( JSON_ERROR_NONE === json_last_error() ) {
                return $this->replace_text_tokens_preserving_encoding( $search, $replace, $data );
            }
            StageBridge_Logger::log( 'Skipped URL replacement in invalid JSON-like payload.', 'warning', 'db_replace' );
            return $data;
        }

        $url_decoded = rawurldecode( $data );
        if ( $url_decoded !== $data && $this->looks_like_json( trim( $url_decoded ) ) ) {
            $decoded = json_decode( $url_decoded, true );
            if ( JSON_ERROR_NONE === json_last_error() ) {
                return $this->replace_text_tokens_preserving_encoding( $search, $replace, $data );
            }
        }

        return $this->replace_text_tokens_preserving_encoding( $search, $replace, $data );
    }

    private function looks_like_json( $value ) {
        if ( '' === $value ) return false;
        $first = substr( $value, 0, 1 );
        $last  = substr( $value, -1 );
        return ( '{' === $first && '}' === $last ) || ( '[' === $first && ']' === $last );
    }

    private function contains_replace_candidate( $data, $search ) {
        if ( false !== strpos( $data, $search ) ) return true;
        if ( false !== strpos( $data, rawurlencode( $search ) ) ) return true;
        $json_escaped = str_replace( '/', '\\/', $search );
        if ( $json_escaped !== $search && false !== strpos( $data, $json_escaped ) ) return true;
        return $json_escaped !== $search && false !== strpos( $data, rawurlencode( $json_escaped ) );
    }

    private function replace_text_tokens_preserving_encoding( $search, $replace, $data ) {
        $pairs = array(
            $search => $replace,
            rawurlencode( $search ) => rawurlencode( $replace ),
        );

        $json_search  = str_replace( '/', '\\/', $search );
        $json_replace = str_replace( '/', '\\/', $replace );
        if ( $json_search !== $search ) {
            $pairs[ $json_search ] = $json_replace;
            $pairs[ rawurlencode( $json_search ) ] = rawurlencode( $json_replace );
        }

        foreach ( $pairs as $from => $to ) {
            if ( '' === $from || $from === $to ) {
                continue;
            }
            $data = $this->replace_string_idempotently( $from, $to, $data );
        }

        return $data;
    }

    private function replace_string_idempotently( $search, $replace, $data ) {
        if ( ! is_string( $data ) || '' === $search || $search === $replace ) {
            return $data;
        }

        if ( false === strpos( $replace, $search ) ) {
            return str_replace( $search, $replace, $data );
        }

        $placeholder = '%%STAGEBRIDGE_REPLACE_' . md5( $search . '|' . $replace ) . '%%';
        while ( false !== strpos( $data, $placeholder ) ) {
            $placeholder .= '_';
        }

        $data = str_replace( $replace, $placeholder, $data );
        $data = str_replace( $search, $replace, $data );
        return str_replace( $placeholder, $replace, $data );
    }

    private function serialized_shape_matches( $original, $encoded ) {
        if ( ! is_serialized( $encoded ) ) return false;
        $decoded = $this->safe_unserialize( $encoded );
        if ( false === $decoded && 'b:0;' !== $encoded ) return false;
        return $this->value_shape( $original ) === $this->value_shape( $decoded );
    }

    private function safe_unserialize( $value ) {
        set_error_handler( static function() {
            return true;
        } );

        try {
            return unserialize( $value, array( 'allowed_classes' => false ) );
        } finally {
            restore_error_handler();
        }
    }

    private function value_shape( $value ) {
        if ( is_array( $value ) ) {
            $shape = array();
            foreach ( $value as $key => $child ) {
                $shape[ is_scalar( $key ) ? (string) $key : gettype( $key ) ] = $this->value_shape( $child );
            }
            ksort( $shape );
            return array( 'array', $shape );
        }
        if ( is_object( $value ) ) {
            $shape = array();
            foreach ( get_object_vars( $value ) as $key => $child ) {
                $shape[ $key ] = $this->value_shape( $child );
            }
            ksort( $shape );
            return array( 'object', get_class( $value ), $shape );
        }
        return gettype( $value );
    }

    /** Detect serialized objects that were intentionally not hydrated. */
    private function contains_incomplete_class( $data ) {
        if ( is_object( $data ) ) {
            return '__PHP_Incomplete_Class' === get_class( $data );
        }
        if ( is_array( $data ) ) {
            foreach ( $data as $key => $value ) {
                if ( $this->contains_incomplete_class( $key ) || $this->contains_incomplete_class( $value ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Recursively replace strings, including inside arrays and objects. */
    private function recursive_replace( $search, $replace, $data ) {
        if ( is_string( $data ) ) {
            return $this->replace_string_idempotently( $search, $replace, $data );
        }
        if ( is_array( $data ) ) {
            $new = array();
            foreach ( $data as $key => $value ) {
                $new_key        = $this->recursive_replace( $search, $replace, $key );
                $new[ $new_key ] = $this->recursive_replace( $search, $replace, $value );
            }
            return $new;
        }
        if ( is_object( $data ) ) {
            foreach ( get_object_vars( $data ) as $key => $value ) {
                $data->$key = $this->recursive_replace( $search, $replace, $value );
            }
            return $data;
        }
        return $data;
    }

    /**
     * Prepare a resumable SQL export state.
     *
     * Instead of repeatedly appending to one growing SQL file, StageBridge writes
     * small SQL part files. This keeps each request light and avoids expensive
     * whole-file rewrites while remaining compatible with the WordPress
     * filesystem API.
     *
     * @param string     $prefix          Table prefix.
     * @param string     $dest_file       Destination SQL file path (used as base name).
     * @param array|null $specific_tables Exact table names to export, or null for all.
     * @return array|WP_Error
     */
    public function begin_sql_export( $prefix, $dest_file, $specific_tables = null ) {
        $tables = null === $specific_tables ? $this->get_tables( $prefix ) : array_values( array_filter( array_map( 'strval', (array) $specific_tables ) ) );
        $tables = $this->filter_stagebridge_operational_tables( $tables, $prefix );
        if ( empty( $tables ) ) {
            return new WP_Error( 'no_tables', 'No tables found for prefix: ' . $prefix );
        }

        $dir       = wp_normalize_path( dirname( $dest_file ) );
        $base_name = sanitize_file_name( basename( (string) $dest_file, '.sql' ) );
        $base_name = '' !== $base_name ? $base_name : 'database';

        wp_mkdir_p( $dir );

        return array(
            'prefix'              => (string) $prefix,
            'dest_dir'            => $dir,
            'base_name'           => $base_name,
            'tables'              => $tables,
            'table_index'         => 0,
            'offset'              => 0,
            'cursor_column'       => '',
            'cursor_value'        => null,
            'page_size'           => 100,
            'adaptive_batch_size' => 0,
            'table_started'       => false,
            'header_written'      => false,
            'footer_written'      => false,
            'part_index'          => 0,
            'files'               => array(),
            'bytes_written'       => 0,
            'rows_done'           => 0,
            'rows_total_estimate' => 0,
            'row_estimates'       => $this->get_sql_export_row_estimates( (string) $prefix, $tables ),
        );
    }

    /**
     * Process one resumable SQL export step.
     *
     * @param array $state      Export state, passed by reference.
     * @param int   $batch_size Rows to export in this request.
     * @return array|WP_Error
     */
    public function step_sql_export( &$state, $batch_size = 0 ) {
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Backup export must address validated dynamic WordPress table names.
        global $wpdb;

        if ( ! is_array( $state ) || empty( $state['dest_dir'] ) || empty( $state['tables'] ) ) {
            return new WP_Error( 'export_state_missing', 'SQL export state is missing or invalid.' );
        }

        $tables               = array_values( array_map( 'strval', (array) $state['tables'] ) );
        $table_count          = count( $tables );
        $requested_batch_size = $this->normalize_export_batch_size( $batch_size );
        $batch_size           = ! empty( $state['adaptive_batch_size'] )
            ? $this->normalize_export_batch_size( (int) $state['adaptive_batch_size'] )
            : max( 1000, $requested_batch_size );
        $max_bytes            = 2 * 1024 * 1024;
        $max_statement_bytes  = 512 * 1024;
        $max_statement_rows   = 500;
        $buffer               = '';
        $remaining            = $batch_size;
        $completed            = array();
        $budget               = new StageBridge_Request_Budget( 5 );
        $request_rows = 0;

        if ( empty( $state['header_written'] ) ) {
            $buffer .= "-- StageBridge SQL Export\n";
            $buffer .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . "\n\n";
            $buffer .= "SET FOREIGN_KEY_CHECKS=0;\n\n";
            $state['header_written'] = true;
        }

        while ( $remaining > 0 && (int) $state['table_index'] < $table_count ) {
            if ( $budget->should_yield( $request_rows ) ) {
                break;
            }
            $table     = $tables[ (int) $state['table_index'] ];
            $table_sql = stagebridge_sql_identifier( $table );
            if ( '' === $table_sql ) {
                $state['table_index']++;
                $state['offset']        = 0;
                $state['cursor_column'] = '';
                $state['cursor_value']  = null;
                $state['page_size']     = 100;
                $state['table_started'] = false;
                continue;
            }

            $table_identifier = $wpdb->prepare( '%i', $table_sql );
            $columns          = $this->get_described_columns( $table );
            $column_names     = $this->get_column_names_from_columns( $columns );
            $select_cols      = array_values( array_filter( array_map( static function( $column ) {
                return stagebridge_sql_identifier( $column );
            }, $column_names ) ) );
            $primary_columns  = array();
            foreach ( $columns as $column ) {
                if ( isset( $column->Key, $column->Field ) && 'PRI' === $column->Key ) {
                    $primary_columns[] = (string) $column->Field;
                }
            }
            $order_columns = ! empty( $primary_columns )
                ? $primary_columns
                : $this->get_order_columns_from_columns( $columns );

            // Keyset pagination is safe only when the cursor uniquely identifies a row.
            $cursor_column = 1 === count( $primary_columns ) ? $primary_columns[0] : '';
            $cursor_sql       = '' !== $cursor_column ? stagebridge_sql_identifier( $cursor_column ) : '';

            if ( empty( $select_cols ) ) {
                $state['table_index']++;
                $state['offset']        = 0;
                $state['cursor_column'] = '';
                $state['cursor_value']  = null;
                $state['page_size']     = 100;
                $state['table_started'] = false;
                continue;
            }

            if ( empty( $state['table_started'] ) ) {
                $create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table_sql ), ARRAY_N );
                if ( ! $create || empty( $create[1] ) ) {
                    return new WP_Error( 'table_export_missing', 'Could not read table structure for export: ' . $table );
                }

                $schema = 'DROP TABLE IF EXISTS ' . $table_identifier . ";\n" . $create[1] . ";\n\n";
                if ( strlen( $buffer ) + strlen( $schema ) > $max_bytes && '' !== $buffer ) {
                    break;
                }

                $buffer .= $schema;
                $state['table_started'] = true;
            }

            $page_size   = max( 10, min( 1000, (int) ( $state['page_size'] ?? 100 ) ) );
            $query_limit = min( $remaining, $page_size );
            $offset      = max( 0, (int) $state['offset'] );
            $select_sql  = implode( ', ', array_fill( 0, count( $select_cols ), '%i' ) );

            if ( '' !== $cursor_sql ) {
                $state['cursor_column'] = $cursor_column;
                if ( null === $state['cursor_value'] ) {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            "SELECT {$select_sql} FROM %i ORDER BY %i ASC LIMIT %d",
                            array_merge( $select_cols, array( $table_sql, $cursor_sql, $query_limit ) )
                        ),
                        ARRAY_A
                    );
                } else {
                    $rows = $wpdb->get_results(
                        $wpdb->prepare(
                            "SELECT {$select_sql} FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d",
                            array_merge( $select_cols, array( $table_sql, $cursor_sql, (string) $state['cursor_value'], $cursor_sql, $query_limit ) )
                        ),
                        ARRAY_A
                    );
                }
            } elseif ( ! empty( $order_columns ) ) {
                $order_cols = array_values( array_filter( array_map( static function( $column ) {
                    return stagebridge_sql_identifier( $column );
                }, $order_columns ) ) );
                $order_sql  = implode( ', ', array_fill( 0, count( $order_cols ), '%i' ) );
                $rows       = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT {$select_sql} FROM %i ORDER BY {$order_sql} ASC LIMIT %d OFFSET %d",
                        array_merge( $select_cols, array( $table_sql ), $order_cols, array( $query_limit, $offset ) )
                    ),
                    ARRAY_A
                );
            } else {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT {$select_sql} FROM %i LIMIT %d OFFSET %d",
                        array_merge( $select_cols, array( $table_sql, $query_limit, $offset ) )
                    ),
                    ARRAY_A
                );
            }

            if ( empty( $rows ) ) {
                if ( strlen( $buffer ) + 1 > $max_bytes && '' !== $buffer ) {
                    break;
                }

                $buffer .= "\n";
                $completed[]             = $table;
                $state['table_index']   += 1;
                $state['offset']         = 0;
                $state['cursor_column']  = '';
                $state['cursor_value']   = null;
                $state['page_size']      = 100;
                $state['table_started']  = false;
                continue;
            }

            $row_payload_bytes = 0;
            foreach ( $rows as $row ) {
                foreach ( $row as $value ) {
                    $row_payload_bytes += null === $value ? 4 : strlen( (string) $value );
                }
            }
            if ( $row_payload_bytes > 1536 * 1024 ) {
                $state['page_size'] = max( 10, (int) floor( $query_limit * ( ( 768 * 1024 ) / $row_payload_bytes ) ) );
            } elseif ( $row_payload_bytes < 256 * 1024 && count( $rows ) === $query_limit ) {
                $state['page_size'] = min( 1000, max( 10, (int) ceil( $page_size * 1.5 ) ) );
            }

            $written_rows    = 0;
            $insert_cols     = array_keys( $rows[0] );
            $insert_sql      = $this->quote_sql_identifier_list( $insert_cols );
            $insert_prefix   = 'INSERT INTO ' . $table_identifier . ' (' . $insert_sql . ') VALUES ';
            $statement_rows  = array();
            $statement_bytes = strlen( $insert_prefix ) + 2;
            if ( '' === $insert_sql ) {
                return new WP_Error( 'table_export_columns', 'Could not prepare table columns for export: ' . $table );
            }
            foreach ( $rows as $row ) {
                if ( $budget->should_yield( $request_rows + $written_rows + count( $statement_rows ) ) ) {
                    break;
                }
                $values = array_map( array( $this, 'sql_export_value' ), array_values( $row ) );
                $tuple  = '(' . implode( ', ', $values ) . ')';
                $tuple_bytes = strlen( $tuple ) + ( empty( $statement_rows ) ? 0 : 2 );

                if (
                    ! empty( $statement_rows ) &&
                    ( count( $statement_rows ) >= $max_statement_rows || $statement_bytes + $tuple_bytes > $max_statement_bytes )
                ) {
                    $line = $insert_prefix . implode( ', ', $statement_rows ) . ";\n";
                    if ( $written_rows > 0 && strlen( $buffer ) + strlen( $line ) > $max_bytes ) {
                        break;
                    }
                    $buffer       .= $line;
                    $written_rows += count( $statement_rows );
                    $statement_rows  = array();
                    $statement_bytes = strlen( $insert_prefix ) + 2;
                }

                $statement_rows[] = $tuple;
                $statement_bytes += $tuple_bytes;
            }

            if ( ! empty( $statement_rows ) ) {
                $line = $insert_prefix . implode( ', ', $statement_rows ) . ";\n";
                if ( 0 === $written_rows || strlen( $buffer ) + strlen( $line ) <= $max_bytes ) {
                    $buffer       .= $line;
                    $written_rows += count( $statement_rows );
                }
            }

            if ( 0 === $written_rows ) {
                break;
            }

            $state['offset']    = $offset + $written_rows;
            $state['rows_done'] = (int) $state['rows_done'] + $written_rows;
            $remaining         -= $written_rows;
            $request_rows      += $written_rows;
            if ( '' !== $cursor_sql ) {
                $last_row = $rows[ $written_rows - 1 ];
                if ( isset( $last_row[ $cursor_column ] ) ) {
                    $state['cursor_value'] = (string) $last_row[ $cursor_column ];
                }
            }

            if ( $written_rows < count( $rows ) ) {
                break;
            }

            if ( count( $rows ) < $query_limit ) {
                if ( strlen( $buffer ) + 1 > $max_bytes ) {
                    break;
                }

                $buffer .= "\n";
                $completed[]             = $table;
                $state['table_index']   += 1;
                $state['offset']         = 0;
                $state['cursor_column']  = '';
                $state['cursor_value']   = null;
                $state['page_size']      = 100;
                $state['table_started']  = false;
            }
        }

        if ( (int) $state['table_index'] >= $table_count && empty( $state['footer_written'] ) ) {
            $footer = "SET FOREIGN_KEY_CHECKS=1;\n";
            if ( strlen( $buffer ) + strlen( $footer ) > $max_bytes && '' !== $buffer ) {
                $this->write_sql_export_part( $state, $buffer );
                $buffer = '';
            }
            $buffer .= $footer;
            $state['footer_written'] = true;
        }

        if ( '' !== $buffer ) {
            $result = $this->write_sql_export_part( $state, $buffer );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        $rows_total = isset( $state['rows_total_estimate'] ) ? (int) $state['rows_total_estimate'] : 0;
        if ( 0 === $rows_total ) {
            $rows_total = array_sum( array_map( 'intval', (array) ( $state['row_estimates'] ?? array() ) ) );
            $state['rows_total_estimate'] = $rows_total;
        }

        $elapsed = $budget->elapsed();
        if ( $request_rows > 0 ) {
            if ( $elapsed < 2.0 && $request_rows >= min( $batch_size, 250 ) ) {
                $state['adaptive_batch_size'] = min( 5000, max( $requested_batch_size, (int) ceil( $batch_size * 1.5 ) ) );
            } elseif ( $elapsed > 4.25 ) {
                $state['adaptive_batch_size'] = max( 50, (int) floor( $batch_size * 0.65 ) );
            } else {
                $state['adaptive_batch_size'] = $batch_size;
            }
        }

        $done          = ! empty( $state['footer_written'] );
        $current_index = min( max( 0, (int) $state['table_index'] ), max( 0, $table_count - 1 ) );
        $current_table = ( $done || empty( $tables[ $current_index ] ) ) ? '' : $tables[ $current_index ];
        $table_rows    = $current_table && isset( $state['row_estimates'][ $current_table ] ) ? (int) $state['row_estimates'][ $current_table ] : 0;
        $table_offset  = max( 0, (int) ( $state['offset'] ?? 0 ) );
        $table_ratio   = $table_rows > 0 ? min( 1, $table_offset / max( 1, $table_rows ) ) : 0;
        $overall       = $done ? 1 : min( 1, ( $current_index + $table_ratio ) / max( 1, $table_count ) );

        return array(
            'done'                => $done,
            'current_table'       => $current_table,
            'table_index'         => $done ? $table_count : ( $current_index + 1 ),
            'table_count'         => $table_count,
            'table_offset'        => $table_offset,
            'table_rows_estimate' => $table_rows,
            'rows_done'           => (int) $state['rows_done'],
            'rows_total_estimate' => $rows_total,
            'progress'            => $overall,
            'batch_size'          => $batch_size,
            'query_page_size'     => max( 10, min( 1000, (int) ( $state['page_size'] ?? 100 ) ) ),
            'rows_exported'       => $request_rows,
            'request_seconds'     => $elapsed,
            'next_batch_size'     => (int) ( $state['adaptive_batch_size'] ?? $batch_size ),
            'bytes_written'       => (int) ( $state['bytes_written'] ?? 0 ),
            'files'               => array_values( array_map( 'strval', (array) ( $state['files'] ?? array() ) ) ),
            'completed_tables'    => $completed,
            'step_label'          => $done
                ? 'Database export complete.'
                : $this->build_sql_export_step_label( $current_table, $current_index + 1, max( 1, $table_count ), $table_offset, $table_rows ),
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * Export tables to SQL part files in one request.
     *
     * This wrapper remains for non-interactive paths while sharing the same
     * efficient part-file writer used by resumable backups.
     *
     * @param string     $prefix          Table prefix.
     * @param string     $dest_file       Destination SQL file path (used as base name).
     * @param array|null $specific_tables Exact table names to export, or null for all.
     * @return array|WP_Error
     */
    public function export_to_sql( $prefix, $dest_file, $specific_tables = null, $step_callback = null ) {
        $state = $this->begin_sql_export( $prefix, $dest_file, $specific_tables );
        if ( is_wp_error( $state ) ) {
            return $state;
        }

        do {
            $result = $this->step_sql_export( $state, 1500 );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            if ( is_callable( $step_callback ) ) {
                $callback_result = call_user_func( $step_callback, $state, $result );
                if ( is_wp_error( $callback_result ) ) {
                    return $callback_result;
                }
            }
        } while ( empty( $result['done'] ) );

        return array(
            'files' => array_values( array_map( 'strval', (array) ( $state['files'] ?? array() ) ) ),
            'size'  => (int) ( $state['bytes_written'] ?? 0 ),
        );
    }

    private function get_sql_export_row_estimates( $prefix, $tables ) {
        $rows      = array();
        $row_total = 0;
        $allowed   = array_fill_keys( array_values( array_map( 'strval', (array) $tables ) ), true );

        foreach ( $this->get_table_info( $prefix ) as $info ) {
            $name = isset( $info['name'] ) ? (string) $info['name'] : '';
            if ( '' === $name || ! isset( $allowed[ $name ] ) ) {
                continue;
            }
            $row_count    = max( 0, (int) ( $info['rows'] ?? 0 ) );
            $rows[ $name ] = $row_count;
            $row_total    += $row_count;
        }

        return $rows;
    }

    private function write_sql_export_part( &$state, $content ) {
        $content = (string) $content;
        if ( '' === $content ) {
            return true;
        }

        $state['part_index'] = max( 0, (int) ( $state['part_index'] ?? 0 ) ) + 1;
        $file_name           = sanitize_file_name(
            sprintf(
                '%1$s-%2$06d.sql',
                (string) ( $state['base_name'] ?? 'database' ),
                (int) $state['part_index']
            )
        );
        $path = trailingslashit( (string) $state['dest_dir'] ) . $file_name;

        if ( ! stagebridge_write_local_file( $path, $content ) ) {
            return new WP_Error( 'file_write', 'Cannot write SQL export part: ' . $file_name );
        }

        $state['files'][]         = $file_name;
        $state['bytes_written']   = (int) ( $state['bytes_written'] ?? 0 ) + stagebridge_local_file_size( $path );

        return true;
    }

    private function build_sql_export_step_label( $table, $table_index, $table_count, $table_offset, $table_rows ) {
        $table = (string) $table;
        if ( '' === $table ) {
            return 'Exporting database...';
        }

        if ( $table_rows > 0 ) {
            return 'Exporting database: ' . $table . ' (' . $table_index . ' / ' . $table_count . '), row ' . min( $table_offset, $table_rows ) . ' / ' . $table_rows;
        }

        return 'Exporting database: ' . $table . ' (' . $table_index . ' / ' . $table_count . ')';
    }

    private function normalize_export_batch_size( $batch_size = 0 ) {
        $batch_size = $batch_size > 0 ? (int) $batch_size : 300;
        return max( 25, min( 5000, $batch_size ) );
    }

    private function sql_export_value( $value ) {
        global $wpdb;

        if ( null === $value ) {
            return 'NULL';
        }

        if ( is_bool( $value ) ) {
            $value = $value ? '1' : '0';
        }

        $prepared = $wpdb->prepare( '%s', (string) $value );
        if ( ! is_string( $prepared ) ) {
            return "''";
        }

        // wpdb removes this temporary escaping only when a query is executed.
        // Export files must remove it explicitly to preserve literal percent signs.
        return $wpdb->remove_placeholder_escape( $prepared );
    }

    /**
     * Import a SQL file by splitting on ';' and executing each statement.
     */
    public function import_sql( $sql_file, &$import_state = null ) {
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Restore executes SQL generated by this plugin's backup exporter.
        global $wpdb;
        if ( ! file_exists( $sql_file ) ) {
            return new WP_Error( 'file_missing', 'SQL file not found: ' . $sql_file );
        }

        $sql     = stagebridge_read_local_file( $sql_file );
        $sql     = $this->recover_export_placeholder_tokens( $sql );
        $queries = $this->split_sql_statements( $sql );
        if ( ! is_array( $import_state ) ) {
            $import_state = array();
        }
        if ( empty( $import_state['prepared_tables'] ) || ! is_array( $import_state['prepared_tables'] ) ) {
            $import_state['prepared_tables'] = array();
        }

        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
        foreach ( $queries as $query ) {
            if ( empty( $query ) || strpos( $query, '--' ) === 0 ) continue;
            $query  = $this->normalize_export_insert_identifiers( $query );
            $query_table = $this->get_import_query_table( $query );
            if ( '' !== $query_table && $this->is_stagebridge_operational_table( $query_table, $wpdb->prefix ) ) {
                continue;
            }
            $is_insert   = 1 === preg_match( '/\A\s*INSERT\s+INTO\b/i', $query );

            if ( $is_insert && '' !== $query_table && empty( $import_state['prepared_tables'][ $query_table ] ) ) {
                $table_sql = stagebridge_sql_identifier( $query_table );
                $cleared   = '' === $table_sql ? false : $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table_sql ) );
                if ( false === $cleared || $wpdb->last_error ) {
                    $message = 'SQL import failed while preparing table ' . $query_table . ': ' . $wpdb->last_error;
                    StageBridge_Logger::log( $message, 'error', 'db_import' );
                    $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
                    return new WP_Error( 'sql_import_prepare_failed', $message );
                }
                $import_state['prepared_tables'][ $query_table ] = true;
            }

            if ( $is_insert ) {
                $query = preg_replace( '/\A(\s*)INSERT\s+INTO\b/i', '$1REPLACE INTO', $query, 1 );
            }

            $result = $wpdb->query( $query );
            if ( false === $result || $wpdb->last_error ) {
                $message = 'SQL import failed: ' . $wpdb->last_error;
                $snippet = substr( preg_replace( '/\s+/', ' ', $query ), 0, 220 );
                StageBridge_Logger::log( $message . ' Query: ' . $snippet, 'error', 'db_import' );
                $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
                return new WP_Error( 'sql_import_failed', $message . ' Query: ' . $snippet );
            }

            if (
                '' !== $query_table &&
                1 === preg_match( '/\A\s*(?:DROP\s+TABLE|CREATE\s+TABLE)\b/i', $query )
            ) {
                $import_state['prepared_tables'][ $query_table ] = true;
            }
        }
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        return true;
    }

    private function get_import_query_table( $query ) {
        $matched = preg_match(
            '/\A\s*(?:INSERT\s+INTO|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?)\s+(?:`([^`]+)`|([A-Za-z0-9_]+))/i',
            (string) $query,
            $matches
        );
        if ( 1 !== $matched ) {
            return '';
        }

        $table = ! empty( $matches[1] ) ? $matches[1] : ( $matches[2] ?? '' );
        return stagebridge_sql_identifier( $table );
    }

    /**
     * Quote a list of validated SQL identifiers for an export statement.
     *
     * @param array $columns Column names.
     * @return string
     */
    private function quote_sql_identifier_list( $columns ) {
        global $wpdb;

        $quoted = array();
        foreach ( (array) $columns as $column ) {
            $column = trim( (string) $column, " `\t\n\r\0\x0B" );
            $column = stagebridge_sql_identifier( $column );
            if ( '' === $column ) {
                return '';
            }

            $prepared = $wpdb->prepare( '%i', $column );
            if ( ! is_string( $prepared ) || '' === $prepared ) {
                return '';
            }
            $quoted[] = $wpdb->remove_placeholder_escape( $prepared );
        }

        return implode( ', ', $quoted );
    }

    /**
     * Repair column lists written by the short-lived unquoted export format.
     *
     * This keeps existing backups restorable when a table has a column whose
     * name is also a MariaDB keyword, such as `key` or `values`.
     *
     * @param string $query SQL statement.
     * @return string
     */
    private function normalize_export_insert_identifiers( $query ) {
        $normalized = preg_replace_callback(
            '/\A(\s*INSERT\s+INTO\s+(?:`[^`]+`|[A-Za-z0-9_]+)\s*)\(([^)]*)\)(\s+VALUES\s*\()/i',
            function( $matches ) {
                $columns = preg_split( '/\s*,\s*/', trim( (string) $matches[2] ) );
                $quoted  = $this->quote_sql_identifier_list( $columns );
                if ( '' === $quoted ) {
                    return $matches[0];
                }

                return $matches[1] . '(' . $quoted . ')' . $matches[3];
            },
            (string) $query,
            1
        );

        return null === $normalized ? (string) $query : $normalized;
    }

    /**
     * Recover literal percent signs from backups created before the exporter
     * removed wpdb's temporary placeholder escaping.
     *
     * @param string $sql SQL export contents.
     * @return string
     */
    private function recover_export_placeholder_tokens( $sql ) {
        $count     = 0;
        $recovered = preg_replace( '/\{[a-f0-9]{64}\}/i', '%', (string) $sql, -1, $count );

        if ( null === $recovered ) {
            return (string) $sql;
        }

        if ( $count > 0 ) {
            StageBridge_Logger::log(
                sprintf( 'Recovered %d escaped percent sign(s) from a legacy SQL backup part.', $count ),
                'warning',
                'db_import'
            );
        }

        return $recovered;
    }

    private function split_sql_statements( $sql ) {
        $statements = array();
        $current    = '';
        $length     = strlen( $sql );
        $quote      = '';

        for ( $i = 0; $i < $length; $i++ ) {
            $char = $sql[ $i ];
            $next = ( $i + 1 < $length ) ? $sql[ $i + 1 ] : '';

            if ( '' === $quote && $this->is_sql_line_comment_start( $sql, $i ) ) {
                while ( $i < $length && "\n" !== $sql[ $i ] ) {
                    $i++;
                }
                continue;
            }

            if ( '' === $quote && '#' === $char ) {
                while ( $i < $length && "\n" !== $sql[ $i ] ) {
                    $i++;
                }
                continue;
            }

            if ( '' === $quote && '/' === $char && '*' === $next ) {
                $i += 2;
                while ( $i < $length ) {
                    if ( '*' === $sql[ $i ] && ( $i + 1 < $length ) && '/' === $sql[ $i + 1 ] ) {
                        $i++;
                        break;
                    }
                    $i++;
                }
                continue;
            }

            $current .= $char;

            if ( '' !== $quote ) {
                if ( '`' === $quote ) {
                    if ( '`' === $char && '`' === $next ) {
                        $current .= $next;
                        $i++;
                        continue;
                    }
                    if ( '`' === $char ) {
                        $quote = '';
                    }
                    continue;
                }

                if ( $char === $quote && ! $this->is_sql_quote_escaped( $sql, $i ) ) {
                    $quote = '';
                }
                continue;
            }

            if ( "'" === $char || '"' === $char || '`' === $char ) {
                $quote = $char;
                continue;
            }

            if ( ';' === $char ) {
                $statement = trim( substr( $current, 0, -1 ) );
                if ( '' !== $statement ) {
                    $statements[] = $statement;
                }
                $current = '';
            }
        }

        $tail = trim( $current );
        if ( '' !== $tail ) {
            $statements[] = $tail;
        }

        return $statements;
    }

    private function is_sql_quote_escaped( $sql, $index ) {
        $backslashes = 0;
        for ( $i = $index - 1; $i >= 0; $i-- ) {
            if ( '\\' !== $sql[ $i ] ) {
                break;
            }
            $backslashes++;
        }

        return 1 === ( $backslashes % 2 );
    }

    private function is_sql_line_comment_start( $sql, $index ) {
        if ( '-' !== ( $sql[ $index ] ?? '' ) || '-' !== ( $sql[ $index + 1 ] ?? '' ) ) {
            return false;
        }

        $before = $index > 0 ? $sql[ $index - 1 ] : '';
        $after  = $sql[ $index + 2 ] ?? '';

        $valid_before = '' === $before || preg_match( '/\s/', $before );
        $valid_after  = '' === $after || preg_match( '/\s/', $after );

        return $valid_before && $valid_after;
    }
}
