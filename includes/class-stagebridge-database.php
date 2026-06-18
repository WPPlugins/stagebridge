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
            $result[] = array(
                'name'   => $t['Name'],
                'rows'   => (int) $t['Rows'],
                'size'   => (int) $t['Data_length'] + (int) $t['Index_length'],
                'engine' => $t['Engine'],
            );
        }
        return $result;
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

    public function smart_push_rows( $source_prefix, $dest_prefix, $source_tables, $baseline, $source_url, $dest_url, $source_path, $dest_path ) {
        global $wpdb;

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
                $dest_path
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
                    $this->smart_push_row_batch( $rows, $pk, $source_table, $dest_table, $suffix, $table_baseline, $summary, $source_url, $dest_url, $source_path, $dest_path );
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
                $this->smart_push_row_batch( $rows, $pk, $source_table, $dest_table, $suffix, $table_baseline, $summary, $source_url, $dest_url, $source_path, $dest_path );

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

    private function smart_push_row_batch( $rows, $pk, $source_table, $dest_table, $suffix, $table_baseline, &$summary, $source_url, $dest_url, $source_path, $dest_path ) {
        global $wpdb;
        $dest_sql = stagebridge_sql_identifier( $dest_table );
        $pk_sql   = stagebridge_sql_identifier( $pk );
        if ( '' === $dest_sql || '' === $pk_sql ) {
            return;
        }

        foreach ( (array) $rows as $source_row ) {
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

        $ids    = array();
        $offset = 0;
        $chunk  = 500;

        do {
            $rows = $wpdb->get_col(
                $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type <> %s AND post_status <> %s ORDER BY ID ASC LIMIT %d OFFSET %d', $posts_sql, 'revision', 'auto-draft', $chunk, $offset )
            );
            if ( empty( $rows ) ) break;
            foreach ( $rows as $id ) {
                $ids[] = (int) $id;
            }
            $offset += $chunk;
        } while ( count( $rows ) === $chunk );

        $map = array();
        foreach ( $ids as $id ) {
            $map[ (string) $id ] = $this->post_object_signature( $prefix, $id );
        }

        return $map;
    }

    private function smart_push_post_objects( $source_prefix, $dest_prefix, $baseline, $source_url, $dest_url, $source_path, $dest_path ) {
        $summary = array(
            'rows_pushed'   => 0,
            'rows_skipped'  => 0,
            'row_conflicts' => 0,
            'conflicts'     => array(),
        );

        $baseline_objects = isset( $baseline['content_objects'] ) && is_array( $baseline['content_objects'] )
            ? $baseline['content_objects']
            : array();
        $baseline_time = isset( $baseline['created_at'] ) ? (string) $baseline['created_at'] : '';

        $source_ids = $this->get_changed_post_object_ids_since( $source_prefix, $baseline_time );
        $dest_ids   = $this->get_changed_post_object_ids_since( $dest_prefix, $baseline_time );
        $deleted_ids = $this->get_deleted_post_object_ids_since_baseline( $source_prefix, array_map( 'intval', array_keys( (array) $baseline_objects ) ) );
        $all_ids    = array_values( array_unique( array_merge( $source_ids, $dest_ids, $deleted_ids ) ) );

        if ( $this->content_auxiliary_tables_changed( $source_prefix, $dest_prefix, $baseline ) ) {
            $source_all = $this->get_post_object_ids( $source_prefix );
            $base_all   = $this->filter_post_object_ids( $dest_prefix, array_map( 'intval', array_keys( (array) $baseline_objects ) ) );
            $all_ids    = array_values( array_unique( array_merge( $all_ids, $source_all, $base_all ) ) );
            StageBridge_Logger::log( 'Smart content push expanded to all content objects because post metadata or relationships changed.', 'info', 'db_push' );
        }

        sort( $all_ids, SORT_NUMERIC );

        StageBridge_Logger::log( 'Smart content push checking ' . count( $all_ids ) . ' changed content object(s).', 'info', 'db_push' );

        foreach ( $all_ids as $post_id ) {
            $post_id    = (int) $post_id;
            $base_sig   = isset( $baseline_objects[ (string) $post_id ] ) ? (string) $baseline_objects[ (string) $post_id ] : '';
            $source_sig = $this->post_object_signature( $source_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path );
            $dest_sig   = $this->post_object_signature( $dest_prefix, $post_id );

            if ( '' === $source_sig && '' === $base_sig ) {
                $summary['rows_skipped']++;
                continue;
            }

            if ( '' !== $base_sig && $source_sig === $base_sig ) {
                $summary['rows_skipped']++;
                continue;
            }

            if ( '' !== $base_sig && '' !== $dest_sig && $dest_sig !== $base_sig && $dest_sig !== $source_sig ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $post_id );
                continue;
            }

            if ( '' === $base_sig && '' !== $dest_sig && $dest_sig !== $source_sig ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $post_id );
                continue;
            }

            if ( '' === $source_sig ) {
                if ( $this->delete_post_object( $dest_prefix, $post_id ) ) {
                    $summary['rows_pushed']++;
                }
                continue;
            }

            $written = $this->write_post_object( $source_prefix, $dest_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path );
            if ( false === $written ) {
                $summary['row_conflicts']++;
                $this->add_row_conflict( $summary, 'post_object', $post_id );
            } else {
                $summary['rows_pushed']++;
            }
        }

        return $summary;
    }

    private function get_post_object_ids( $prefix ) {
        global $wpdb;

        $ids = array();
        $posts_table = $prefix . 'posts';
        $posts_sql   = stagebridge_sql_identifier( $posts_table );

        if ( '' !== $posts_sql && $this->table_exists( $posts_table ) ) {
            $rows = $wpdb->get_col(
                $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type <> %s AND post_status <> %s ORDER BY ID ASC', $posts_sql, 'revision', 'auto-draft' )
            );
            $ids = array_map( 'intval', (array) $rows );
        }

        $ids = array_values( array_unique( array_filter( $ids ) ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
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

        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT ID FROM %i WHERE post_type <> %s AND post_status <> %s AND (post_modified_gmt >= %s OR post_date_gmt >= %s) ORDER BY ID ASC',
                $posts_sql,
                'revision',
                'auto-draft',
                get_gmt_from_date( $baseline_time ),
                get_gmt_from_date( $baseline_time )
            )
        );

        $ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $rows ) ) ) );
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
        $object = $this->read_post_object( $prefix, $post_id, $search_url, $replace_url, $search_path, $replace_path );
        if ( empty( $object['post'] ) ) {
            return '';
        }
        return md5( wp_json_encode( $object ) );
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
                if ( ( isset( $post['post_type'] ) && 'revision' === $post['post_type'] ) || ( isset( $post['post_status'] ) && 'auto-draft' === $post['post_status'] ) ) {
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
            $term_rows = $wpdb->get_results(
                $wpdb->prepare( 'SELECT term_taxonomy_id, term_order FROM %i WHERE object_id = %d', $terms_sql, $post_id ),
                ARRAY_A
            );
            foreach ( (array) $term_rows as $row ) {
                $object['terms'][] = array(
                    'term_taxonomy_id' => (string) $row['term_taxonomy_id'],
                    'term_order'       => (string) $row['term_order'],
                );
            }
            usort( $object['terms'], array( $this, 'sort_assoc_rows' ) );
        }

        return $object;
    }

    private function write_post_object( $source_prefix, $dest_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path ) {
        global $wpdb;

        $source = $this->read_post_object( $source_prefix, $post_id, $source_url, $dest_url, $source_path, $dest_path );
        if ( empty( $source['post'] ) ) {
            return false;
        }

        $posts_table = $dest_prefix . 'posts';
        if ( false === $wpdb->replace( $posts_table, $source['post'] ) ) {
            return false;
        }

        $postmeta_table = $dest_prefix . 'postmeta';
        if ( $this->table_exists( $postmeta_table ) ) {
            $wpdb->delete( $postmeta_table, array( 'post_id' => (int) $post_id ) );
            foreach ( $source['meta'] as $meta ) {
                $wpdb->insert( $postmeta_table, array(
                    'post_id'    => (int) $post_id,
                    'meta_key'   => isset( $meta['meta_key'] ) ? $meta['meta_key'] : '',
                    'meta_value' => isset( $meta['meta_value'] ) ? $meta['meta_value'] : '',
                ) );
            }
        }

        $terms_table = $dest_prefix . 'term_relationships';
        if ( $this->table_exists( $terms_table ) ) {
            $wpdb->delete( $terms_table, array( 'object_id' => (int) $post_id ) );
            foreach ( $source['terms'] as $term ) {
                $wpdb->insert( $terms_table, array(
                    'object_id'        => (int) $post_id,
                    'term_taxonomy_id' => (int) $term['term_taxonomy_id'],
                    'term_order'       => (int) $term['term_order'],
                ) );
            }
        }

        return true;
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
     * Export tables to a SQL file.
     * @param string     $prefix         Table prefix.
     * @param string     $dest_file      Destination file path.
     * @param array|null $specific_tables If provided, only export these exact table names.
     * @return string|WP_Error
     */
    public function export_to_sql( $prefix, $dest_file, $specific_tables = null ) {
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Backup export must address validated dynamic WordPress table names.
        global $wpdb;
        $tables = null === $specific_tables ? $this->get_tables( $prefix ) : (array) $specific_tables;
        if ( empty( $tables ) ) {
            return new WP_Error( 'no_tables', 'No tables found for prefix: ' . $prefix );
        }

        if ( ! stagebridge_write_local_file( $dest_file, '' ) ) {
            return new WP_Error( 'file_write', 'Cannot write to: ' . $dest_file );
        }

        $write_sql = static function( $content ) use ( $dest_file ) {
            return stagebridge_append_local_file( $dest_file, $content );
        };

        if ( ! $write_sql( "-- StageBridge SQL Export\n" ) ||
            ! $write_sql( "-- Generated: " . gmdate( 'Y-m-d H:i:s' ) . "\n\n" ) ||
            ! $write_sql( "SET FOREIGN_KEY_CHECKS=0;\n\n" )
        ) {
            return new WP_Error( 'file_write', 'Cannot write to: ' . $dest_file );
        }

        foreach ( $tables as $table ) {
            $table_sql = stagebridge_sql_identifier( $table );
            if ( '' === $table_sql ) {
                continue;
            }
            $table_identifier = $wpdb->prepare( '%i', $table_sql );
            // CREATE statement.
            $create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table_sql ), ARRAY_N );
            if ( ! $create || empty( $create[1] ) ||
                ! $write_sql( 'DROP TABLE IF EXISTS ' . $table_identifier . ";\n" ) ||
                ! $write_sql( $create[1] . ";\n\n" )
            ) {
                return new WP_Error( 'file_write', 'Cannot write table export to: ' . $dest_file );
            }

            // INSERT statements in chunks.
            $offset = 0;
            $chunk  = 500;
            do {
                $rows = $wpdb->get_results(
                    $wpdb->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $table_sql, $chunk, $offset ),
                    ARRAY_A
                );
                if ( empty( $rows ) ) break;
                foreach ( $rows as $row ) {
                    $values = array_map( array( $this, 'sql_export_value' ), array_values( $row ) );
                    if ( ! $write_sql( 'INSERT INTO ' . $table_identifier . ' VALUES (' . implode( ', ', $values ) . ");\n" ) ) {
                        return new WP_Error( 'file_write', 'Cannot write table rows to: ' . $dest_file );
                    }
                }
                $offset += $chunk;
            } while ( count( $rows ) === $chunk );

            if ( ! $write_sql( "\n" ) ) {
                return new WP_Error( 'file_write', 'Cannot write to: ' . $dest_file );
            }
        }

        if ( ! $write_sql( "SET FOREIGN_KEY_CHECKS=1;\n" ) ) {
            return new WP_Error( 'file_write', 'Cannot write to: ' . $dest_file );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return $dest_file;
    }

    private function sql_export_value( $value ) {
        global $wpdb;

        if ( null === $value ) {
            return 'NULL';
        }

        if ( is_bool( $value ) ) {
            $value = $value ? '1' : '0';
        }

        return "'" . $wpdb->_real_escape( (string) $value ) . "'";
    }

    /**
     * Import a SQL file by splitting on ';' and executing each statement.
     */
    public function import_sql( $sql_file ) {
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Restore executes SQL generated by this plugin's backup exporter.
        global $wpdb;
        if ( ! file_exists( $sql_file ) ) {
            return new WP_Error( 'file_missing', 'SQL file not found: ' . $sql_file );
        }

        $sql     = stagebridge_read_local_file( $sql_file );
        $queries = $this->split_sql_statements( $sql );

        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
        foreach ( $queries as $query ) {
            if ( empty( $query ) || strpos( $query, '--' ) === 0 ) continue;
            $wpdb->query( $query );
            if ( $wpdb->last_error ) {
                StageBridge_Logger::log( 'SQL error: ' . $wpdb->last_error, 'error', 'db_import' );
            }
        }
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        return true;
    }

    private function split_sql_statements( $sql ) {
        $statements = array();
        $current    = '';
        $length     = strlen( $sql );
        $quote      = '';
        $escaped    = false;

        for ( $i = 0; $i < $length; $i++ ) {
            $char = $sql[ $i ];
            $next = ( $i + 1 < $length ) ? $sql[ $i + 1 ] : '';

            if ( '' === $quote && '-' === $char && '-' === $next ) {
                while ( $i < $length && "\n" !== $sql[ $i ] ) {
                    $i++;
                }
                continue;
            }

            $current .= $char;

            if ( '' !== $quote ) {
                if ( '\\' === $char && ! $escaped ) {
                    $escaped = true;
                    continue;
                }
                if ( $char === $quote && ! $escaped ) {
                    $quote = '';
                }
                $escaped = false;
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
}
