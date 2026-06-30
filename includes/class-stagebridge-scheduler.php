<?php
/**
 * StageBridge_Scheduler — Registers and manages scheduled (automatic) backups via WP-Cron.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Scheduler {

    const HOOK = 'stagebridge_scheduled_backup';

    public function init() {
        add_action( self::HOOK, array( $this, 'run_scheduled_backup' ) );
        add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );
    }

    /** Add custom cron intervals. */
    public function add_cron_intervals( $schedules ) {
        $schedules['stagebridge_weekly'] = array(
            'interval' => WEEK_IN_SECONDS,
            'display'  => __( 'Once Weekly', 'stagebridge' ),
        );
        return $schedules;
    }

    /**
     * Schedule automatic backups.
     *
     * @param string $frequency 'daily' | 'twicedaily' | 'weekly' | 'off'
     */
    public function schedule( $frequency ) {
        $this->unschedule();

        if ( 'off' === $frequency ) {
            return;
        }

        $valid = array( 'daily', 'twicedaily', 'stagebridge_weekly' );
        if ( 'weekly' === $frequency ) $frequency = 'stagebridge_weekly';

        if ( ! in_array( $frequency, $valid, true ) ) return;

        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time(), $frequency, self::HOOK );
        }

        update_option( 'stagebridge_backup_schedule', $frequency );
        StageBridge_Logger::log( "Scheduled automatic backups: {$frequency}", 'info', 'scheduler' );
    }

    /** Remove the scheduled backup event. */
    public function unschedule() {
        $timestamp = wp_next_scheduled( self::HOOK );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, self::HOOK );
        }
    }

    /** Callback fired by WP-Cron. */
    public function run_scheduled_backup() {
        StageBridge_Logger::log( 'Scheduled backup triggered.', 'info', 'scheduler' );
        $owner = 'scheduled_backup_' . wp_generate_password( 10, false );
        $operation_lock = new StageBridge_Operation_Lock();
        $lock_result = $operation_lock->acquire( 'scheduled backup', $owner );
        if ( is_wp_error( $lock_result ) ) {
            StageBridge_Logger::log( 'Scheduled backup deferred: ' . $lock_result->get_error_message(), 'warning', 'scheduler' );
            return;
        }
        $backup = new StageBridge_Backup();

        $type = get_option( 'stagebridge_backup_type', 'full' );
        $manifest = $backup->create( $type, 'Scheduled ' . ucfirst( $type ) . ' Backup', 'production' );
        $operation_lock->release( $owner );

        if ( is_wp_error( $manifest ) ) {
            StageBridge_Logger::log( 'Scheduled backup failed: ' . $manifest->get_error_message(), 'error', 'scheduler' );
        } else {
            StageBridge_Logger::log( 'Scheduled backup completed: ' . $manifest['id'], 'info', 'scheduler' );
        }
    }

    /** Return the next scheduled backup time as a human-readable string. */
    public function get_next_run() {
        $ts = wp_next_scheduled( self::HOOK );
        return $ts ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : __( 'Not scheduled', 'stagebridge' );
    }
}
