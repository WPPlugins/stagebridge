<?php
/**
 * Why a background run died.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

/**
 * A background run that runs out of memory or hits another fatal error is
 * cut off without a word, and the next run would only see that the last
 * one never finished. While BackgroundJobs::continue_job() steps a job, a
 * shutdown function notes PHP's message on the job's grant and counts the
 * run as one without progress, so the sixth in a row pauses the run as
 * stalled and the notice can say what went wrong.
 *
 * The grant to write is worked out before the step, so after running out of
 * memory the work is one small statement: it writes only while the grant
 * still holds exactly what this request last wrote, so a person's stop or
 * a newer request is never overwritten. Only the start of PHP's message and
 * the file below wp-content with its line are kept, never a server path.
 */
final class BackgroundFatal {

	/**
	 * Fatal error types that end a request.
	 */
	private const FATAL = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_PARSE;

	/**
	 * Memory held back so the shutdown function can run after PHP ran out of it: freed first thing in shutdown().
	 */
	private const RESERVE_BYTES = 262144;

	/**
	 * Most bytes of a message kept on a grant.
	 */
	public const ERROR_BYTES = 500;

	/**
	 * Database, jobs table, job ID, MD5 of the grant this request last wrote, and the grant to write on a fatal error.
	 *
	 * @var array{0: \wpdb, 1: string, 2: int, 3: string, 4: array<string, mixed>}|null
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
	 * Watch a background step until clear() is called.
	 *
	 * @param \wpdb                $wpdb     Database of this site.
	 * @param string               $table    Jobs table, whose background column holds the grant.
	 * @param int                  $job_id   Job ID.
	 * @param string               $written  The grant's JSON exactly as this request last wrote it.
	 * @param array<string, mixed> $on_fatal The grant to write if the step dies, without its message.
	 */
	public static function watch( \wpdb $wpdb, string $table, int $job_id, string $written, array $on_fatal ): void {
		self::$watching = array( $wpdb, $table, $job_id, md5( $written ), $on_fatal );
		self::$reserve  = str_repeat( 'x', self::RESERVE_BYTES );
		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( array( self::class, 'shutdown' ) );
		}
	}

	/**
	 * The step wrote the grant again, before a package switch: watch for what it wrote now.
	 *
	 * @param string               $written  The grant's JSON exactly as this request wrote it.
	 * @param array<string, mixed> $on_fatal The grant to write if the step dies, without its message.
	 */
	public static function rebase( string $written, array $on_fatal ): void {
		if ( null === self::$watching ) {
			return;
		}
		self::$watching[3] = md5( $written );
		self::$watching[4] = $on_fatal;
	}

	/**
	 * Whether a step is being watched.
	 */
	public static function watching(): bool {
		return null !== self::$watching;
	}

	/**
	 * The step ended normally or with an exception that was handled.
	 */
	public static function clear(): void {
		self::$watching = null;
		self::$reserve  = null;
	}

	/**
	 * Shutdown function: note a fatal error of a watched step.
	 */
	public static function shutdown(): void {
		if ( null !== self::$reserve ) {
			self::$reserve = null;
		}
		if ( null === self::$watching ) {
			return;
		}
		$error = error_get_last();
		if ( ! is_array( $error ) ) {
			return;
		}
		try {
			self::record( $error );
		} catch ( \Throwable $ignored ) {
			// The request is already dying: noting why must never make it worse.
			return;
		}
	}

	/**
	 * Note a fatal error on the watched grant with one statement, only while the grant is still what this
	 * request last wrote. Other errors, such as a warning PHP reports last, are not noted.
	 *
	 * @param array<string, mixed> $error PHP's last error: type, message, file and line.
	 * @return bool Whether the grant was written.
	 */
	public static function record( array $error ): bool {
		if ( null === self::$watching || 0 === ( (int) ( $error['type'] ?? 0 ) & self::FATAL ) ) {
			return false;
		}
		list( $wpdb, $table, $job_id, $guard, $grant ) = self::$watching;
		self::$watching                                = null;
		self::$reserve                                 = null;

		$grant['last_error'] = self::cut( (string) ( $error['message'] ?? '' ) . ' in ' . self::relative( (string) ( $error['file'] ?? '' ) ) . ':' . (int) ( $error['line'] ?? 0 ), self::ERROR_BYTES );
		$json                = wp_json_encode( $grant );
		if ( ! is_string( $json ) ) {
			return false;
		}
		$quiet = $wpdb->suppress_errors( true );
		try {
			$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET background = %s WHERE id = %d AND MD5(background) = %s', $table, $json, $job_id, $guard ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One compare and set of one grant, after a fatal error.
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
		return 1 === $done;
	}

	/**
	 * At most this many bytes of a text, never ending inside a multibyte character.
	 *
	 * @param string $text  Text.
	 * @param int    $bytes Most bytes.
	 */
	public static function cut( string $text, int $bytes ): string {
		$part = substr( $text, 0, $bytes );
		while ( '' !== $part && 1 !== preg_match( '//u', $part ) ) {
			$part = substr( $part, 0, -1 );
		}
		return $part;
	}

	/**
	 * A file as a path below wp-content, or its name when it lies elsewhere.
	 *
	 * @param string $file Path from PHP.
	 */
	private static function relative( string $file ): string {
		$file    = str_replace( '\\', '/', $file );
		$content = defined( 'WP_CONTENT_DIR' ) ? rtrim( str_replace( '\\', '/', (string) WP_CONTENT_DIR ), '/' ) . '/' : '';
		if ( '' !== $content && 0 === strpos( $file, $content ) ) {
			return substr( $file, strlen( $content ) );
		}
		$found = strpos( $file, '/wp-content/' );
		if ( false !== $found ) {
			return substr( $file, $found + strlen( '/wp-content/' ) );
		}
		return basename( $file );
	}
}
