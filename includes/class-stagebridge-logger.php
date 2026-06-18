<?php
/**
 * StageBridge_Logger — Writes and retrieves operation logs stored in a custom DB table.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Logger {

    const TABLE = 'stagebridge_logs';

    /** Write a log entry. */
    public static function log( $message, $level = 'info', $context = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->insert( $table, array(
            'level'      => sanitize_text_field( $level ),
            'message'    => sanitize_text_field( $message ),
            'context'    => sanitize_text_field( $context ),
            'created_at' => current_time( 'mysql' ),
        ) );
    }

    /** Retrieve recent log entries. */
    public static function get_logs( $limit = 200 ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $table = stagebridge_sql_identifier( $table );
        if ( '' === $table ) {
            return array();
        }
        return $wpdb->get_results(
            $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit )
        );
    }

    /** Clear all logs. */
    public static function clear() {
        global $wpdb;
        $table = stagebridge_sql_identifier( $wpdb->prefix . self::TABLE );
        if ( '' !== $table ) {
            $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
        }
    }

    /** Create the logs table. */
    public static function create_table() {
        global $wpdb;
        $table      = stagebridge_sql_identifier( $wpdb->prefix . self::TABLE );
        if ( '' === $table ) {
            return;
        }
        $table_sql  = $wpdb->prepare( '%i', $table );
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table_sql} (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            level      VARCHAR(20)     NOT NULL DEFAULT 'info',
            message    TEXT            NOT NULL,
            context    VARCHAR(100)    NOT NULL DEFAULT '',
            created_at DATETIME        NOT NULL,
            PRIMARY KEY (id),
            KEY level (level)
        ) {$charset_collate};";
        if ( ! stagebridge_include_wp_admin_file( 'includes/upgrade.php' ) ) {
            return;
        }
        dbDelta( $sql );
    }
}
