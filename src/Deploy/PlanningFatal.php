<?php
/**
 * Why a check request died.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Kernel\Contracts\MergesMetrics;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\JobStatus;

defined( 'ABSPATH' ) || exit;

/**
 * A request that runs out of memory (or hits another fatal error) is cut off
 * without a word: the browser sees a server error and the next request
 * starts at the same place. While a planning request runs, a shutdown
 * function notes on the job what PHP said, so that when planning gives up
 * after three tries the message and the technical details name the cause.
 *
 * Only the kind (out of memory or not), the start of PHP's message and the
 * file below wp-content with its line are kept, as three scalar metrics.
 */
final class PlanningFatal {

	/**
	 * Metric holding 1 when the fatal error was running out of memory.
	 */
	public const MEMORY = 'plan_fatal_memory';

	/**
	 * Metric holding the start of PHP's message.
	 */
	public const TEXT = 'plan_fatal_text';

	/**
	 * Metric holding the file below wp-content and line.
	 */
	public const WHERE = 'plan_fatal_where';

	/**
	 * Fatal error types that end a request.
	 */
	private const FATAL = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_PARSE;

	/**
	 * Memory held back so the shutdown function can run after PHP ran out of
	 * it: freed first thing in shutdown().
	 */
	private const RESERVE_BYTES = 262144;

	/**
	 * Job store and job ID being watched.
	 *
	 * @var array{0: MergesMetrics, 1: int}|null
	 */
	private static $watching = null;

	/**
	 * Whether the shutdown function is registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * The memory reserve.
	 *
	 * @var string|null
	 */
	private static $reserve = null;

	/**
	 * Watch the planning request of a job until clear() is called.
	 *
	 * @param MergesMetrics $jobs   Job store.
	 * @param int           $job_id Job ID.
	 */
	public static function watch( MergesMetrics $jobs, int $job_id ): void {
		self::$watching = array( $jobs, $job_id );
		self::$reserve  = str_repeat( 'x', self::RESERVE_BYTES );
		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( array( self::class, 'shutdown' ) );
		}
	}

	/**
	 * The request ended normally or with an exception that was handled.
	 */
	public static function clear(): void {
		self::$watching = null;
		self::$reserve  = null;
	}

	/**
	 * Shutdown function: record a fatal error of a watched request.
	 *
	 * After an out of memory error it runs under the same limit, so the
	 * reserve goes first and the work is one small statement with no
	 * cleaning: the message is cleaned when it is read.
	 */
	public static function shutdown(): void {
		if ( null !== self::$reserve ) {
			self::$reserve = null;
		}
		if ( null === self::$watching ) {
			return;
		}
		$error = error_get_last();
		if ( ! is_array( $error ) || 0 === ( (int) $error['type'] & self::FATAL ) ) {
			return;
		}
		list( $jobs, $job_id ) = self::$watching;
		self::$watching        = null;
		try {
			self::record( $jobs, $job_id, $error );
		} catch ( \Throwable $ignored ) {
			// The request is already dying: noting why must never make it worse.
			return;
		}
	}

	/**
	 * Note a fatal error on a job that is still being planned, with one
	 * metrics only statement that cannot overwrite a newer request's work.
	 *
	 * @param MergesMetrics                                              $jobs   Job store.
	 * @param int                                                        $job_id Job ID.
	 * @param array{type: int, message: string, file: string, line: int} $error  PHP's last error.
	 */
	public static function record( MergesMetrics $jobs, int $job_id, array $error ): void {
		global $wpdb;
		$message  = (string) $error['message'];
		$previous = $wpdb instanceof \wpdb ? $wpdb->suppress_errors( true ) : null;
		try {
			self::write( $jobs, $job_id, $message, $error );
		} finally {
			if ( null !== $previous ) {
				$wpdb->suppress_errors( $previous );
			}
		}
	}

	/**
	 * The write of record(), so its database errors can be kept quiet.
	 *
	 * @param MergesMetrics                                              $jobs    Job store.
	 * @param int                                                        $job_id  Job ID.
	 * @param string                                                     $message PHP's message.
	 * @param array{type: int, message: string, file: string, line: int} $error   PHP's last error.
	 */
	private static function write( MergesMetrics $jobs, int $job_id, string $message, array $error ): void {
		$jobs->merge_metrics(
			$job_id,
			array(
				self::MEMORY => false !== stripos( $message, 'allowed memory size' ) || false !== stripos( $message, 'out of memory' ) ? 1 : 0,
				self::TEXT   => self::cut( $message, 160 ),
				self::WHERE  => self::cut( self::relative( (string) $error['file'] ), 120 ) . ':' . (int) $error['line'],
			),
			JobStatus::PLANNING
		);
	}

	/**
	 * At most this many bytes of a text, never ending inside a multibyte character.
	 *
	 * @param string $text  Text.
	 * @param int    $bytes Most bytes.
	 */
	private static function cut( string $text, int $bytes ): string {
		$part = substr( $text, 0, $bytes );
		while ( '' !== $part && 1 !== preg_match( '//u', $part ) ) {
			$part = substr( $part, 0, -1 );
		}
		return $part;
	}

	/**
	 * The metrics that hold what record() wrote.
	 *
	 * @return list<string>
	 */
	public static function metric_names(): array {
		return array( self::MEMORY, self::TEXT, self::WHERE );
	}

	/**
	 * The technical sentence for what record() wrote, cleaned, or '' when nothing was recorded.
	 *
	 * @param array<string, mixed> $metrics Job metrics.
	 */
	public static function detail( array $metrics ): string {
		if ( ! isset( $metrics[ self::TEXT ] ) ) {
			return '';
		}
		return FailureDetails::clean( sprintf( 'PHP fatal error: %1$s in %2$s.', (string) $metrics[ self::TEXT ], (string) ( $metrics[ self::WHERE ] ?? '' ) ) );
	}

	/**
	 * A cursor as short text for the technical details: the position inside the type.
	 *
	 * @param array<string, mixed> $cursor Stored planning cursor.
	 */
	public static function cursor_text( array $cursor ): string {
		$position = array(
			'done' => (int) ( $cursor['done'] ?? 0 ),
			'page' => (array) ( $cursor['page'] ?? array() ),
		);
		return substr( (string) wp_json_encode( $position ), 0, 400 );
	}

	/**
	 * A file as a path below wp-content, or its name when it lies elsewhere.
	 *
	 * @param string $file Path from PHP.
	 */
	private static function relative( string $file ): string {
		$file  = str_replace( '\\', '/', $file );
		$found = strpos( $file, '/wp-content/' );
		if ( false !== $found ) {
			return substr( $file, $found + strlen( '/wp-content/' ) );
		}
		return basename( $file );
	}
}
