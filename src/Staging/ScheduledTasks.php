<?php
/**
 * Runs the due WP-Cron tasks of a staging site once, when a person asks.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron is off on staging, so tasks a plugin planned never run there. This
 * does what wp-cron.php does, in the request of the person who pressed the
 * button and within a time limit: each due task is planned again or removed
 * first, then run. The safety profile stays on, so emails are held and
 * payment, webhook and live calls are blocked as always. What a task changes
 * is not a person's change.
 */
final class ScheduledTasks {

	/**
	 * Option holding the time a run began, so two runs never overlap. WordPress's own cron lock.
	 */
	private const LOCK = 'doing_cron';

	/**
	 * Tasks due now.
	 *
	 * @param int $now Current time.
	 */
	public static function due( int $now ): int {
		$count = 0;
		foreach ( self::events() as $time => $hooks ) {
			if ( $time > $now ) {
				break;
			}
			foreach ( $hooks as $events ) {
				$count += count( $events );
			}
		}
		return $count;
	}

	/**
	 * Run what is due.
	 *
	 * @param int   $now     Current time.
	 * @param float $seconds Most seconds before the next task is left for another run.
	 * @return array{busy: bool, ran: int, failed: list<string>, left: int}
	 */
	public static function run( int $now, float $seconds = 20.0 ): array {
		$result = array(
			'busy'   => false,
			'ran'    => 0,
			'failed' => array(),
			'left'   => 0,
		);
		$lock   = (float) get_transient( self::LOCK );
		if ( $lock > 0 && $lock + WP_CRON_LOCK_TIMEOUT > microtime( true ) ) {
			$result['busy'] = true;
			$result['left'] = self::due( $now );
			return $result;
		}
		$mine = sprintf( '%.22F', microtime( true ) );
		set_transient( self::LOCK, $mine );

		$began = microtime( true );
		add_filter( 'wp_doing_cron', '__return_true' );
		PersonChanges::pause();
		try {
			foreach ( self::events() as $time => $hooks ) {
				if ( $time > $now ) {
					break;
				}
				foreach ( $hooks as $hook => $events ) {
					foreach ( $events as $event ) {
						if ( microtime( true ) - $began >= $seconds ) {
							break 3;
						}
						$args = (array) ( $event['args'] ?? array() );
						if ( ! empty( $event['schedule'] ) ) {
							wp_reschedule_event( $time, (string) $event['schedule'], $hook, $args );
						}
						wp_unschedule_event( $time, $hook, $args );
						// What a task prints would break this request's answer.
						$level = ob_get_level();
						ob_start();
						try {
							do_action_ref_array( $hook, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The planned task's own hook, as wp-cron.php runs it.
							++$result['ran'];
						} catch ( \Throwable $e ) {
							$result['failed'][] = $hook;
						} finally {
							// A buffer the task made permanent cannot be removed.
							while ( ob_get_level() > $level && ( ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
								ob_end_clean();
							}
						}
					}
				}
			}
		} finally {
			PersonChanges::resume();
			remove_filter( 'wp_doing_cron', '__return_true' );
			if ( get_transient( self::LOCK ) === $mine ) {
				delete_transient( self::LOCK );
			}
		}
		$result['left'] = self::due( $now );
		return $result;
	}

	/**
	 * Planned tasks by time, oldest first.
	 *
	 * @return array<int, array<string, array<string, array<string, mixed>>>>
	 */
	private static function events(): array {
		$events = _get_cron_array();
		ksort( $events );
		return $events;
	}
}
