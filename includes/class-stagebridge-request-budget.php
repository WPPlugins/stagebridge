<?php
/**
 * Keeps resumable StageBridge requests below common hosting timeouts.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class StageBridge_Request_Budget {

    const DEFAULT_SECONDS = 8.0;
    const MIN_SECONDS     = 1.0;
    const MAX_SECONDS     = 20.0;

    private $started_at;
    private $deadline;
    private $seconds;

    public function __construct( $seconds = 0 ) {
        $seconds = (float) $seconds;
        if ( $seconds <= 0 ) {
            $seconds = self::DEFAULT_SECONDS;
        }

        $php_limit = (int) ini_get( 'max_execution_time' );
        if ( $php_limit > 0 ) {
            $php_budget = max( self::MIN_SECONDS, (float) $php_limit - 5.0 );
            $seconds    = min( $seconds, $php_budget );
        }

        /**
         * Filters the maximum active processing time for one resumable request.
         *
         * The request returns after this budget and continues from its saved
         * checkpoint in the next request.
         *
         * @param float $seconds Maximum active processing time in seconds.
         */
        $seconds = (float) apply_filters( 'stagebridge_request_time_budget_seconds', $seconds );
        $seconds = max( self::MIN_SECONDS, min( self::MAX_SECONDS, $seconds ) );

        $this->seconds    = $seconds;
        $this->started_at = microtime( true );
        $this->deadline   = $this->started_at + $seconds;
    }

    /**
     * Yield only after useful progress has been made.
     *
     * @param int $processed_items Items completed in the current request.
     * @return bool
     */
    public function should_yield( $processed_items = 0 ) {
        return (int) $processed_items > 0 && microtime( true ) >= $this->deadline;
    }

    public function elapsed() {
        return max( 0.0, microtime( true ) - $this->started_at );
    }

    public function seconds() {
        return $this->seconds;
    }
}
