<?php
/**
 * StageBridge_Progress — Writes incremental progress data to a transient so the frontend
 * can poll it while a long-running AJAX operation is still executing.
 *
 * Data shape stored under the transient:
 * {
 *   operation : string,
 *   status    : 'running'|'complete'|'failed',
 *   percent   : int 0-100,
 *   step      : string  (current human-readable step label),
 *   total     : int     (total units of work, 0 = indeterminate),
 *   current   : int     (units processed so far),
 *   logs      : array   (last 100 entries, each { time, level, message }),
 *   started   : string  (mysql datetime),
 *   updated   : string  (mysql datetime),
 *   error     : string  (set on failure),
 * }
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class StageBridge_Progress {

    const TRANSIENT     = 'stagebridge_progress';
    const TTL           = 3600; // 1 hour — cleans itself up
    const MAX_LOG_LINES = 100;

    // ----------------------------------------------------------------
    // Write helpers
    // ----------------------------------------------------------------

    /**
     * Begin tracking a new operation.
     * Call at the very start of any long-running AJAX handler.
     */
    public static function start( $operation, $total = 0, $phase = array() ) {
        $data = array(
            'operation' => $operation,
            'status'    => 'running',
            'percent'   => 0,
            'step'      => 'Starting...',
            'phase'     => self::normalise_phase( $phase ),
            'total'     => (int) $total,
            'current'   => 0,
            'logs'      => array(),
            'started'   => current_time( 'mysql' ),
            'updated'   => current_time( 'mysql' ),
            'error'     => '',
        );
        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    public static function phase( $current, $total, $label, $labels = null, $percent = null ) {
        $data = self::get_raw();
        if ( ! $data ) return;

        if ( null === $labels && ! empty( $data['phase']['labels'] ) && is_array( $data['phase']['labels'] ) ) {
            $labels = $data['phase']['labels'];
        }

        if ( null === $percent && ! empty( $data['phase'] ) && (int) ( $data['phase']['current'] ?? 0 ) === (int) $current ) {
            $percent = $data['phase']['percent'] ?? null;
        }

        $data['phase']   = self::normalise_phase( array(
            'current' => $current,
            'total'   => $total,
            'label'   => $label,
            'labels'  => $labels,
            'percent' => $percent,
        ) );
        $data['updated'] = current_time( 'mysql' );

        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    /**
     * Update the current step label and optional progress counters.
     */
    public static function update( $step, $current = null, $total = null, $phase_percent = null ) {
        $data = self::get_raw();
        if ( ! $data ) return;

        $data['step']    = $step;
        $data['updated'] = current_time( 'mysql' );

        if ( null !== $current ) $data['current'] = (int) $current;
        if ( null !== $total )   $data['total']   = (int) $total;

        if ( $data['total'] > 0 ) {
            $next_percent = min( 99, (int) round( ( $data['current'] / $data['total'] ) * 100 ) );
            $data['percent'] = max( (int) ( $data['percent'] ?? 0 ), $next_percent );
        }

        if ( null !== $phase_percent && ! empty( $data['phase'] ) && is_array( $data['phase'] ) ) {
            $data['phase']['percent'] = max( 0, min( 100, (int) round( $phase_percent ) ) );
        }

        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    /**
     * Append a log line to the progress log (also calls StageBridge_Logger).
     */
    public static function log( $message, $level = 'info', $context = '' ) {
        // Always persist to the DB log table.
        StageBridge_Logger::log( $message, $level, $context );

        // Also append to the live progress log.
        $data = self::get_raw();
        if ( ! $data ) return;

        $data['logs'][] = array(
            'time'    => gmdate( 'H:i:s' ),
            'level'   => $level,
            'message' => $message,
        );

        // Keep only the most recent lines.
        if ( count( $data['logs'] ) > self::MAX_LOG_LINES ) {
            $data['logs'] = array_slice( $data['logs'], -self::MAX_LOG_LINES );
        }

        $data['updated'] = current_time( 'mysql' );
        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    /**
     * Mark the operation as complete with 100% progress.
     */
    public static function complete( $message = 'Done.' ) {
        $data = self::get_raw();
        if ( ! $data ) return;

        $data['status']  = 'complete';
        $data['percent'] = 100;
        $data['step']    = $message;
        $data['updated'] = current_time( 'mysql' );
        if ( ! empty( $data['phase']['total'] ) ) {
            $data['phase']['current'] = (int) $data['phase']['total'];
            $data['phase']['percent'] = 100;
        }

        $data['logs'][] = array(
            'time'    => gmdate( 'H:i:s' ),
            'level'   => 'info',
            'message' => $message,
        );

        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    /**
     * Mark the operation as failed.
     */
    public static function fail( $error_message ) {
        $data = self::get_raw();
        if ( ! $data ) {
            // Create minimal data so the UI knows something failed.
            $data = array(
                'operation' => 'unknown',
                'logs'      => array(),
                'updated'   => current_time( 'mysql' ),
            );
        }

        $data['status']  = 'failed';
        $data['error']   = $error_message;
        $data['step']    = 'Failed: ' . $error_message;
        $data['updated'] = current_time( 'mysql' );

        $data['logs'][] = array(
            'time'    => gmdate( 'H:i:s' ),
            'level'   => 'error',
            'message' => $error_message,
        );

        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    // ----------------------------------------------------------------
    // Read helpers
    // ----------------------------------------------------------------

    /** Return the full progress array, or null if none exists. */
    public static function get_raw() {
        $data = get_transient( self::TRANSIENT );
        return ( false === $data ) ? null : $data;
    }

    /** Return the progress array formatted for JSON output to the frontend. */
    public static function get_for_response() {
        $data = self::get_raw();
        if ( ! $data ) {
            return array(
                'status'  => 'idle',
                'percent' => 0,
                'step'    => '',
                'phase'   => self::normalise_phase(),
                'logs'    => array(),
            );
        }
        return $data;
    }

    /** Delete the transient (call after frontend has acknowledged completion). */
    public static function clear() {
        delete_transient( self::TRANSIENT );
    }

    /** Restore progress after a raw database import has replaced the options table. */
    public static function restore_snapshot( $data ) {
        if ( ! is_array( $data ) || empty( $data['operation'] ) ) {
            return;
        }

        $data['updated'] = current_time( 'mysql' );
        set_transient( self::TRANSIENT, $data, self::TTL );
    }

    private static function normalise_phase( $phase = array() ) {
        $phase = is_array( $phase ) ? $phase : array();
        $labels = array();
        foreach ( (array) ( $phase['labels'] ?? array() ) as $label ) {
            $label = sanitize_text_field( $label );
            if ( '' !== $label ) {
                $labels[] = $label;
            }
        }

        return array(
            'current' => max( 0, (int) ( $phase['current'] ?? 0 ) ),
            'total'   => max( 0, (int) ( $phase['total'] ?? 0 ) ),
            'label'   => sanitize_text_field( $phase['label'] ?? '' ),
            'labels'  => $labels,
            'percent' => isset( $phase['percent'] ) ? max( 0, min( 100, (int) round( $phase['percent'] ) ) ) : null,
        );
    }
}
