<?php
/**
 * Uninstall StageBridge — called when the plugin is deleted from WP Admin.
 * Removes all options and custom database tables.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Remove all plugin options.
$stagebridge_options_table = preg_match( '/^[A-Za-z0-9_]+$/', $wpdb->options ) ? $wpdb->options : '';
if ( '' !== $stagebridge_options_table ) {
    $wpdb->query(
        $wpdb->prepare(
            'DELETE FROM %i WHERE option_name LIKE %s',
            $stagebridge_options_table,
            $wpdb->esc_like( 'stagebridge_' ) . '%'
        )
    );
}

// Drop custom tables.
$stagebridge_logs_table  = $wpdb->prefix . 'stagebridge_logs';
$stagebridge_state_table = $wpdb->prefix . 'stagebridge_state';
if ( preg_match( '/^[A-Za-z0-9_]+$/', $stagebridge_logs_table ) ) {
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $stagebridge_logs_table ) );
}
if ( preg_match( '/^[A-Za-z0-9_]+$/', $stagebridge_state_table ) ) {
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $stagebridge_state_table ) );
}
