<?php
/**
 * StageBridge_Database — Handles all database operations: cloning tables, search/replace,
 * SQL export and import.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Database {

    /**
     * Return table names, row counts, and sizes for all tables with $prefix.
     * Used by the backup selector UI.
     *
     * @param  string $prefix
     * @return array  [ ['name'=>..., 'rows'=>..., 'size'=>..., 'engine'=>...], ... ]
     */
    public function get_table_info( $prefix ) {
        global $wpdb;
        $like   = $wpdb->esc_like( $prefix ) . '%';
        $rows   = $wpdb->get_results(
            $wpdb->prepare( "SHOW TABLE STATUS LIKE %s", $like ),
            ARRAY_A
        );
        $result = array();
        foreach ( (array) $rows as $t ) {
            $table_name = isset( $t['Name'] ) ? (string) $t['Name'] : '';
            $result[] = array(
                'name'   => $table_name,
                'rows'   => (int) $t['Rows'],
                'size'   => (int) $t['Data_length'] + (int) $t['Index_length'],
                'engine' => $t['Engine'],
                'default_selected' => $this->is_backup_table_selected_by_default( $table_name, $prefix ),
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
    public function get_default_backup_tables( $prefix ) {
        return array_values( array_filter( $this->get_tables( $prefix ), function( $table ) use ( $prefix ) {
            return $this->is_backup_table_selected_by_default( $table, $prefix );
        } ) );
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

    /** Return all table names that begin with the given prefix. */
    public function get_tables( $prefix ) {        global $wpdb;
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
    public function clone_tables( $source_prefix, $dest_prefix, $specific_tables = null ) {
        global $wpdb;

        $source_tables = null === $specific_tables ? $this->get_tables( $source_prefix ) : (array) $specific_tables;
        if ( empty( $source_tables ) ) {
            return new WP_Error( 'no_tables', 'No source tables found for prefix: ' . $source_prefix );
        }

        foreach ( $source_tables as $source_table ) {
            $suffix     = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;
            $source_sql = stagebridge_sql_identifier( $source_table );
            $dest_sql   = stagebridge_sql_identifier( $dest_table );
            if ( '' === $source_sql || '' === $dest_sql ) {
                return new WP_Error( 'invalid_table_name', 'Invalid table name while cloning.' );
            }

            // Drop destination if it already exists.
            $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $dest_sql ) );

            // Create and populate.
            $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $dest_sql, $source_sql ) );
            $wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $dest_sql, $source_sql ) );

            StageBridge_Logger::log( "Cloned table: {$source_table} -> {$dest_table}", 'info', 'db_clone' );
        }

        return true;
    }

    public function get_changed_tables( $source_prefix, $dest_prefix, $specific_tables = null ) {
        $source_tables = null === $specific_tables ? $this->get_tables( $source_prefix ) : (array) $specific_tables;
        $changed       = array();

        foreach ( $source_tables as $source_table ) {
            $suffix     = substr( $source_table, strlen( $source_prefix ) );
            $dest_table = $dest_prefix . $suffix;

            if ( ! $this->table_exists( $dest_table ) || $this->table_has_changed( $source_table, $dest_table ) ) {
                $changed[] = $source_table;
            }
        }

        return $changed;
    }

    public function clone_changed_tables( $source_prefix, $dest_prefix, $specific_tables = null ) {
        $changed = $this->get_changed_tables( $source_prefix, $dest_prefix, $specific_tables );
        if ( empty( $changed ) ) {
            return array(
                'changed' => 0,
                'total'   => null === $specific_tables ? count( $this->get_tables( $source_prefix ) ) : count( (array) $specific_tables ),
                'tables'  => array(),
            );
        }

        $result = $this->clone_tables( $source_prefix, $dest_prefix, $changed );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return array(
            'changed' => count( $changed ),
            'total'   => null === $specific_tables ? count( $this->get_tables( $source_prefix ) ) : count( (array) $specific_tables ),
            'tables'  => $changed,
        );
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
        return array( 'posts', 'postmeta', 'term_relationships' );
    }

    public function create_push_row_baseline( $prefix, $specific_suffixes = null ) {
        global $wpdb;

        $suffixes = null === $specific_suffixes
            ? array_map( function( $table ) use ( $prefix ) {
                return substr( $table, strlen( $prefix ) );
            }, $this->get_tables( $prefix ) )
            : (array) $specific_suffixes;
        $baseline = array(
            'created_at' => current_time( 'mysql' ),
            'tables'     => array(),
            'content_objects' => array(),
        );

        foreach ( $suffixes as $suffix ) {
            $table = $prefix . $suffix;
            if ( ! $this->table_exists( $table ) ) continue;

            $pk = $this->get_primary_key( $table );
            $baseline['tables'][ $suffix ] = array(
                'primary_key' => $pk,
                'signature'   => $this->get_table_signature( $table ),
                'rows'        => $pk ? $this->create_row_signature_map( $table, $pk ) : array(),
            );
        }

        $baseline['content_objects'] = $this->create_post_object_signature_map( $prefix );

        return $baseline;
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
                $plan['smart_tables'][] = $source_table;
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
            if ( $dest_sig === $base_sig ) {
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
        ) );

        $baseline_tables = is_array( $baseline ) && isset( $baseline['tables'] ) && is_array( $baseline['tables'] )
            ? $baseline['tables']
            : array();

        $summary = array(
            'rows_pushed'    => 0,
            'rows_skipped'   => 0,
            'row_conflicts'  => 0,
            'tables_touched' => array(),
            'tables_skipped' => array(),
            'conflicts'      => array(),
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
            $summary['tables_touched'] = array_merge( $summary['tables_touched'], $content_tables );
            $summary['conflicts'] = array_merge( $summary['conflicts'], $object_summary['conflicts'] );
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
                }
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

                $offset += $chunk;
            } while ( count( $rows ) === $chunk );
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
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table_sql ) );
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
            if ( ! empty( $options['protect_woocommerce_data'] ) && StageBridge_WooCommerce::should_skip_smart_row( $suffix, $source_row ) ) {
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

            if ( $base_sig && $dest_row && $dest_sig !== $base_sig && $dest_sig !== $source_sig ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, $suffix, $row_id );
                continue;
            }

            if ( ! $base_sig && $dest_row && $dest_sig !== $source_sig ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, $suffix, $row_id );
                continue;
            }

            if ( ! $dest_row || $dest_sig !== $source_sig ) {
                $row_to_write = $this->normalize_row_values( $source_row, $source_url, $dest_url, $source_path, $dest_path );
                $result = $wpdb->replace( $dest_table, $row_to_write );
                if ( false === $result ) {
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, $suffix, $row_id );
                } else {
                    $summary['rows_pushed']++;
                }
            } else {
                $summary['rows_skipped']++;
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
            $suffix = substr( $dest_table, strlen( $dest_prefix ) );
            if ( ! in_array( $suffix, $source_suffixes, true ) ) {
                $this->drop_tables( $dest_prefix, array( $dest_table ) );
                $dropped++;
            }
        }

        return $dropped;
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
            $old_table  = 'stagebridge_old_' . substr( md5( $source_table . wp_generate_password( 8, false ) ), 0, 12 ) . '_' . $suffix;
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
        global $wpdb;
        $map    = array();
        $offset = 0;
        $chunk  = 500;
        $table_sql = stagebridge_sql_identifier( $table );
        $pk_sql    = stagebridge_sql_identifier( $pk );
        if ( '' === $table_sql || '' === $pk_sql ) {
            return $map;
        }

        do {
            $rows = $wpdb->get_results(
                $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i ASC LIMIT %d OFFSET %d', $table_sql, $pk_sql, $chunk, $offset ),
                ARRAY_A
            );
            if ( empty( $rows ) ) break;
            foreach ( $rows as $row ) {
                $map[ (string) $row[ $pk ] ] = $this->row_signature( $row );
            }
            $offset += $chunk;
        } while ( count( $rows ) === $chunk );

        return $map;
    }

    private function create_post_object_signature_map( $prefix ) {
        global $wpdb;

        $posts_table = $prefix . 'posts';
        $posts_sql   = stagebridge_sql_identifier( $posts_table );
        if ( '' === $posts_sql || ! $this->table_exists( $posts_table ) ) {
            return array();
        }

        $ids = $this->get_post_object_ids( $prefix );

        $map = array();
        foreach ( $ids as $id ) {
            $entry = $this->get_post_object_entry( $prefix, $id );
            if ( '' === $entry['signature'] ) {
                continue;
            }
            $map[ (string) $id ] = array(
                'signature' => $entry['signature'],
                'identity'  => $entry['identity'],
            );
        }

        return $map;
    }

    private function smart_push_post_objects( $source_prefix, $dest_prefix, $baseline, $source_url, $dest_url, $source_path, $dest_path, $options = array() ) {
        $summary = array(
            'rows_pushed'   => 0,
            'rows_skipped'  => 0,
            'row_conflicts' => 0,
            'conflicts'     => array(),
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
        foreach ( $baseline_objects as $baseline_id => $baseline_object ) {
            $identity = isset( $baseline_object['identity'] ) ? (string) $baseline_object['identity'] : '';
            if ( '' !== $identity ) {
                $baseline_identities[ $identity ] = (int) $baseline_id;
            }
        }

        $source_ids = $this->get_changed_post_object_ids_since( $source_prefix, $baseline_time );

        if ( $this->content_auxiliary_tables_changed( $source_prefix, $dest_prefix, $baseline ) ) {
            $source_ids = array_values( array_unique( array_merge( $source_ids, $this->get_post_object_ids( $source_prefix ) ) ) );
            StageBridge_Logger::log( 'Smart content push expanded to all content objects because post metadata or relationships changed.', 'info', 'db_push' );
        }

        sort( $source_ids, SORT_NUMERIC );

        $source_entries       = array();
        $source_identity_map  = array();
        $matched_source_ids   = array();
        $source_to_target_ids = array();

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

        $deleted_ids = $this->get_deleted_post_object_ids_since_baseline(
            $source_prefix,
            array_map( 'intval', array_keys( $baseline_objects ) )
        );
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
            if ( isset( $baseline_objects[ $source_id ] ) ) {
                $candidate_baseline_ids[] = (int) $source_id;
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

        foreach ( $candidate_baseline_ids as $baseline_id ) {
            $baseline_key   = (string) $baseline_id;
            $baseline_entry = isset( $baseline_objects[ $baseline_key ] ) ? $baseline_objects[ $baseline_key ] : array(
                'signature' => '',
                'identity'  => '',
            );
            $baseline_sig   = isset( $baseline_entry['signature'] ) ? (string) $baseline_entry['signature'] : '';
            $baseline_identity = isset( $baseline_entry['identity'] ) ? (string) $baseline_entry['identity'] : '';

            $source_match_id = 0;
            if ( isset( $source_entries[ $baseline_key ] ) ) {
                $source_match_id = $baseline_id;
            }
            if ( ! $source_match_id && '' !== $baseline_identity && isset( $source_identity_map[ $baseline_identity ] ) ) {
                $source_match_id = (int) $source_identity_map[ $baseline_identity ];
            }

            $dest_entry = $this->get_post_object_entry( $dest_prefix, $baseline_id );
            $dest_sig   = $dest_entry['signature'];

            if ( ! $source_match_id ) {
                if ( '' !== $dest_sig && '' !== $baseline_sig && $dest_sig !== $baseline_sig ) {
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, 'post_object', $baseline_id );
                    continue;
                }

                if ( $this->delete_post_object( $dest_prefix, $baseline_id ) ) {
                    $summary['rows_pushed']++;
                } else {
                    $summary['rows_skipped']++;
                }
                continue;
            }

            $source_key   = (string) $source_match_id;
            $source_entry = $source_entries[ $source_key ];
            $matched_source_ids[ $source_key ] = true;

            if ( '' !== $baseline_sig && $source_entry['signature'] === $baseline_sig ) {
                $summary['rows_skipped']++;
                continue;
            }

            if ( '' !== $dest_sig && '' !== $baseline_sig && $dest_sig !== $baseline_sig && $dest_sig !== $source_entry['signature'] ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $baseline_id );
                continue;
            }

            $source_to_target_ids[ $source_key ] = $baseline_id;
            $written = $this->write_post_object(
                $source_prefix,
                $dest_prefix,
                $source_match_id,
                $source_url,
                $dest_url,
                $source_path,
                $dest_path,
                array(
                    'target_post_id' => $baseline_id,
                    'id_map'         => $source_to_target_ids,
                    'protect_woocommerce_data' => ! empty( $options['protect_woocommerce_data'] ),
                )
            );
            if ( false === $written ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $baseline_id );
            } else {
                $summary['rows_pushed']++;
                $source_to_target_ids[ $source_key ] = (int) $written;
            }
        }

        foreach ( $source_entries as $source_key => $source_entry ) {
            if ( isset( $matched_source_ids[ $source_key ] ) ) {
                continue;
            }

            $source_id  = (int) $source_key;
            $dest_entry = $this->get_post_object_entry( $dest_prefix, $source_id );

            if ( '' === $dest_entry['signature'] ) {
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
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, 'post_object', $source_id );
                } else {
                    $summary['rows_pushed']++;
                    $source_to_target_ids[ $source_key ] = (int) $written;
                }
                continue;
            }

            if ( '' !== $source_entry['identity'] ) {
                $dest_match_id = $this->find_post_object_id_by_identity( $dest_prefix, $source_entry['identity'] );
                if ( $dest_match_id > 0 && $dest_match_id !== $source_id ) {
                    $dest_identity_entry = $this->get_post_object_entry( $dest_prefix, $dest_match_id );
                    if ( $dest_identity_entry['signature'] === $source_entry['signature'] ) {
                        $summary['rows_skipped']++;
                    } else {
                        $summary['row_conflicts']++;
                        $this->add_row_conflict( $summary, 'post_object', $dest_match_id );
                    }
                    continue;
                }
            }

            if (
                '' !== $source_entry['identity'] &&
                '' !== $dest_entry['identity'] &&
                $source_entry['identity'] !== $dest_entry['identity']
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
                    $summary['row_conflicts']++;
                    $this->add_row_conflict( $summary, 'post_object', $source_id );
                } else {
                    $summary['rows_pushed']++;
                    $source_to_target_ids[ $source_key ] = (int) $written;
                }
                continue;
            }

            if ( $dest_entry['signature'] === $source_entry['signature'] ) {
                $summary['rows_skipped']++;
                continue;
            }

            $summary['row_conflicts']++;
            $this->add_row_conflict( $summary, 'post_object', $source_id );
        }

        return $summary;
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
            $base_sig = isset( $baseline_tables[ $suffix ]['signature'] ) ? (string) $baseline_tables[ $suffix ]['signature'] : '';
            if ( '' === $base_sig ) {
                continue;
            }

            $source_table = $source_prefix . $suffix;
            $dest_table   = $dest_prefix . $suffix;
            if ( ! $this->table_exists( $source_table ) || ! $this->table_exists( $dest_table ) ) {
                return true;
            }

            if ( $this->get_table_signature( $source_table ) !== $base_sig || $this->get_table_signature( $dest_table ) !== $base_sig ) {
                return true;
            }
        }

        return false;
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
                        'SELECT tr.term_taxonomy_id, tr.term_order, tt.taxonomy, t.slug FROM %i AS tr LEFT JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN %i AS t ON t.term_id = tt.term_id WHERE tr.object_id = %d',
                        $terms_sql,
                        $term_taxonomy_sql,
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
                $object['terms'][] = array(
                    'term_taxonomy_id' => (string) $row['term_taxonomy_id'],
                    'term_order'       => (string) $row['term_order'],
                    'taxonomy'         => isset( $row['taxonomy'] ) ? (string) $row['taxonomy'] : '',
                    'slug'             => isset( $row['slug'] ) ? (string) $row['slug'] : '',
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

        if ( isset( $post_row['post_parent'] ) ) {
            $post_row['post_parent'] = $this->remap_post_object_reference_id( $post_row['post_parent'], $id_map );
        }

        if ( $options['insert_as_new'] ) {
            $post_to_insert = $post_row;
            unset( $post_to_insert['ID'], $post_to_insert['guid'] );

            $inserted = wp_insert_post( wp_slash( $post_to_insert ), true, false );
            if ( is_wp_error( $inserted ) || ! $inserted ) {
                return false;
            }

            $target_post_id = (int) $inserted;
            $id_map[ (string) $source_post_id ] = $target_post_id;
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
                return false;
            }

            $target_post_id = isset( $post_row['ID'] ) ? (int) $post_row['ID'] : $target_post_id;
            $id_map[ (string) $source_post_id ] = $target_post_id;
        }

        $postmeta_table = $dest_prefix . 'postmeta';
        if ( $this->table_exists( $postmeta_table ) ) {
            $meta_to_write = $source['meta'];
            $is_product = isset( $source['post']['post_type'] ) && in_array( $source['post']['post_type'], array( 'product', 'product_variation' ), true );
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

            $wpdb->delete( $postmeta_table, array( 'post_id' => $target_post_id ) );
            foreach ( $meta_to_write as $meta ) {
                $meta_value = isset( $meta['meta_value'] ) ? $meta['meta_value'] : '';
                $meta_value = $this->remap_post_object_meta_value(
                    isset( $meta['meta_key'] ) ? $meta['meta_key'] : '',
                    $meta_value,
                    $id_map
                );
                $wpdb->insert( $postmeta_table, array(
                    'post_id'    => $target_post_id,
                    'meta_key'   => isset( $meta['meta_key'] ) ? $meta['meta_key'] : '',
                    'meta_value' => $meta_value,
                ) );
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

            $wpdb->delete( $terms_table, array( 'object_id' => $target_post_id ) );
            foreach ( $terms_to_write as $term ) {
                $wpdb->insert( $terms_table, array(
                    'object_id'        => $target_post_id,
                    'term_taxonomy_id' => (int) $term['term_taxonomy_id'],
                    'term_order'       => (int) $term['term_order'],
                ) );
            }
        }

        if ( isset( $is_product ) && $is_product && function_exists( 'wc_get_product' ) ) {
            clean_post_cache( $target_post_id );
            if ( function_exists( 'wc_delete_product_transients' ) ) {
                wc_delete_product_transients( $target_post_id );
            }
            $product = wc_get_product( $target_post_id );
            if ( $product ) {
                $product->save();
            }
        }

        return $target_post_id;
    }

    private function delete_post_object( $prefix, $post_id ) {
        global $wpdb;

        $deleted = false;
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
            if ( false !== $result ) {
                $deleted = true;
            }
        }

        return $deleted;
    }

    private function sort_assoc_rows( $a, $b ) {
        return strcmp( wp_json_encode( $a ), wp_json_encode( $b ) );
    }

    private function normalize_content_object_baseline( $content_objects ) {
        $normalized = array();

        foreach ( (array) $content_objects as $post_id => $entry ) {
            $signature = '';
            $identity  = '';

            if ( is_array( $entry ) ) {
                $signature = isset( $entry['signature'] ) ? (string) $entry['signature'] : '';
                $identity  = isset( $entry['identity'] ) ? (string) $entry['identity'] : '';
            } else {
                $signature = (string) $entry;
            }

            $normalized[ (string) (int) $post_id ] = array(
                'signature' => $signature,
                'identity'  => $identity,
            );
        }

        return $normalized;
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

        return $signature_object;
    }

    private function post_object_identity_from_object( $object ) {
        if ( empty( $object['post'] ) || ! is_array( $object['post'] ) ) {
            return '';
        }

        $post_type = isset( $object['post']['post_type'] ) ? sanitize_key( (string) $object['post']['post_type'] ) : 'post';
        $post_name = isset( $object['post']['post_name'] ) ? sanitize_title( (string) $object['post']['post_name'] ) : '';
        if ( '' !== $post_name ) {
            return 'slug:' . $post_type . '|' . strtolower( $post_name );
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

        $checksum = $wpdb->get_row( $wpdb->prepare( 'CHECKSUM TABLE %i', $table_sql ), ARRAY_A );
        if ( $checksum && isset( $checksum['Checksum'] ) && null !== $checksum['Checksum'] ) {
            return 'checksum:' . $checksum['Checksum'];
        }

        $status = $wpdb->get_row(
            $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ),
            ARRAY_A
        );
        if ( ! $status ) return '';

        return 'status:' . md5( wp_json_encode( array(
            'rows'        => (int) $status['Rows'],
            'data_length' => (int) $status['Data_length'],
            'index_length'=> (int) $status['Index_length'],
            'auto_inc'    => isset( $status['Auto_increment'] ) ? (int) $status['Auto_increment'] : 0,
            'update_time' => isset( $status['Update_time'] ) ? (string) $status['Update_time'] : '',
        ) ) );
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

        foreach ( $tables as $index => $table ) {
            $offset = 0;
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
                    300
                );
                if ( is_wp_error( $result ) ) {
                    return $result;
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
    public function search_replace_table_chunk( $table, $replacements, $offset = 0, $limit = 200 ) {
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
        $needles = array();
        foreach ( (array) $replacements as $pair ) {
            if ( ! is_array( $pair ) || count( $pair ) < 2 || ! is_string( $pair[0] ) || '' === $pair[0] ) continue;
            $needles[] = $pair[0];
        }
        $needles = array_values( array_unique( $needles ) );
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

        $tables      = array_values( array_map( 'strval', (array) $state['tables'] ) );
        $table_count = count( $tables );
        $batch_size  = $this->normalize_export_batch_size( $batch_size );
        $max_bytes   = 2 * 1024 * 1024;
        $buffer      = '';
        $remaining   = $batch_size;
        $completed   = array();

        if ( empty( $state['header_written'] ) ) {
            $buffer .= "-- StageBridge SQL Export\n";
            $buffer .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . "\n\n";
            $buffer .= "SET FOREIGN_KEY_CHECKS=0;\n\n";
            $state['header_written'] = true;
        }

        while ( $remaining > 0 && (int) $state['table_index'] < $table_count ) {
            $table     = $tables[ (int) $state['table_index'] ];
            $table_sql = stagebridge_sql_identifier( $table );
            if ( '' === $table_sql ) {
                $state['table_index']++;
                $state['offset']        = 0;
                $state['cursor_column'] = '';
                $state['cursor_value']  = null;
                $state['table_started'] = false;
                continue;
            }

            $table_identifier = $wpdb->prepare( '%i', $table_sql );
            $columns          = $this->get_described_columns( $table );
            $column_names     = $this->get_column_names_from_columns( $columns );
            $select_cols      = array_values( array_filter( array_map( static function( $column ) {
                return stagebridge_sql_identifier( $column );
            }, $column_names ) ) );
            $order_columns    = $this->get_order_columns_from_columns( $columns );
            $cursor_column    = 1 === count( $order_columns ) ? $order_columns[0] : '';
            $cursor_sql       = '' !== $cursor_column ? stagebridge_sql_identifier( $cursor_column ) : '';

            if ( empty( $select_cols ) ) {
                $state['table_index']++;
                $state['offset']        = 0;
                $state['cursor_column'] = '';
                $state['cursor_value']  = null;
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

            $query_limit = min( $remaining, 250 );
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
                $state['table_started']  = false;
                continue;
            }

            $written_rows = 0;
            $insert_cols  = array_keys( $rows[0] );
            $insert_sql   = $this->quote_sql_identifier_list( $insert_cols );
            if ( '' === $insert_sql ) {
                return new WP_Error( 'table_export_columns', 'Could not prepare table columns for export: ' . $table );
            }
            foreach ( $rows as $row ) {
                $values = array_map( array( $this, 'sql_export_value' ), array_values( $row ) );
                $line   = 'INSERT INTO ' . $table_identifier . ' (' . $insert_sql . ') VALUES (' . implode( ', ', $values ) . ");\n";

                if ( $written_rows > 0 && strlen( $buffer ) + strlen( $line ) > $max_bytes ) {
                    break;
                }

                $buffer .= $line;
                $written_rows++;
            }

            if ( 0 === $written_rows ) {
                break;
            }

            $state['offset']    = $offset + $written_rows;
            $state['rows_done'] = (int) $state['rows_done'] + $written_rows;
            $remaining         -= $written_rows;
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
    public function export_to_sql( $prefix, $dest_file, $specific_tables = null ) {
        $state = $this->begin_sql_export( $prefix, $dest_file, $specific_tables );
        if ( is_wp_error( $state ) ) {
            return $state;
        }

        do {
            $result = $this->step_sql_export( $state, 1500 );
            if ( is_wp_error( $result ) ) {
                return $result;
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
        return max( 50, min( 5000, $batch_size ) );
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
