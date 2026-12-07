<?php
/**
 * Diagnostics for the site's debug log.
 *
 * @package StageBridge
 */

namespace StageBridge;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a diagnostic line only when the site owner has turned on WordPress's debug log, never into
 * a production error log. Callers pass a sanitized message: no paths, no exception text.
 */
final class DebugLog {

	/**
	 * Write one line when WP_DEBUG and WP_DEBUG_LOG are both on.
	 *
	 * @param string $message Sanitized diagnostic.
	 */
	public static function write( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only with WP_DEBUG_LOG on, as the site owner chose.
		}
	}
}
