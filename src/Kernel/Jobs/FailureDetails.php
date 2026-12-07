<?php
/**
 * Separate messages for people from administrator diagnostics.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Jobs;

use StageBridge\Kernel\Contracts\UserFacingFailure;
use StageBridge\Staging\Database\DbError;
use StageBridge\Database\Schema;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\StagingService;

defined( 'ABSPATH' ) || exit;

/** Job detail is public only when its writer explicitly trusted the message. */
final class FailureDetails {

	/** Earlier writers allowed database identifiers in public detail. */
	private const DETAIL_VERSION = 2;

	/**
	 * A fixed translated message, optionally replaced by a trusted failure.
	 *
	 * @param \Throwable $cause    Failure.
	 * @param string     $fallback Translated sentence for this kind of failure.
	 */
	public static function message( \Throwable $cause, string $fallback ): string {
		return $cause instanceof UserFacingFailure ? $cause->getMessage() : $fallback;
	}

	/**
	 * Record the public sentence and a separate cleaned diagnostic.
	 *
	 * @param Job        $job      Failed job.
	 * @param \Throwable $cause    Failure.
	 * @param string     $fallback Translated sentence for this kind of failure.
	 * @param string     $detail   Additional server detail, if any.
	 */
	public static function record( Job $job, \Throwable $cause, string $fallback, string $detail = '' ): void {
		$job->metrics['error_detail']             = self::message( $cause, $fallback );
		$job->metrics['error_detail_user_facing'] = self::DETAIL_VERSION;
		$job->metrics['detail_admin']             = self::clean( $cause->getMessage() . ( '' === $detail ? '' : ' ' . $detail ), array( (string) ( $job->scope['target']['root'] ?? '' ) ) );
		unset( $job->metrics['detail'] );
	}

	/**
	 * The cleaned technical diagnostic, for people who may manage StageBridge (manage_options and unfiltered_html): an empty string for anyone else.
	 *
	 * @param Job $job Job.
	 */
	public static function technical( Job $job ): string {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			return '';
		}
		return (string) ( $job->metrics['detail_admin'] ?? '' );
	}

	/**
	 * Print the technical diagnostic as a collapsed block, for administrators only.
	 *
	 * @param Job $job Job.
	 */
	public static function render_technical( Job $job ): void {
		$text = self::technical( $job );
		if ( '' === $text ) {
			return;
		}
		echo '<details class="sb-technical"><summary>' . esc_html__( 'Technical details', 'stagebridge' ) . '</summary><p class="sb-muted sb-small"><code>' . esc_html( $text ) . '</code></p></details>';
	}

	/**
	 * Whether a "Details" line adds anything: not when empty, or when the message already says it.
	 *
	 * @param string $message Message shown to the person.
	 * @param string $detail  Detail that would follow it.
	 */
	public static function worth_showing( string $message, string $detail ): bool {
		return '' !== $detail && false === strpos( $message, $detail );
	}

	/**
	 * Read only explicitly trusted detail; older jobs may contain server text.
	 *
	 * @param Job $job Job.
	 */
	public static function for_person( Job $job ): string {
		return self::DETAIL_VERSION === ( $job->metrics['error_detail_user_facing'] ?? null ) ? (string) ( $job->metrics['error_detail'] ?? '' ) : '';
	}

	/**
	 * Read the error only when its writer explicitly trusted that field.
	 *
	 * Leave legacy server text stored for administrators, never in a response.
	 * Trusting error_detail does not vouch for the separate error field.
	 *
	 * @param Job $job Job.
	 */
	public static function error_for_person( Job $job ): string {
		if ( '' === $job->error || true === ( $job->metrics['error_user_facing'] ?? false ) ) {
			return $job->error;
		}
		switch ( $job->job_type ) {
			case StagingService::JOB_PROVISION:
				return __( 'Staging setup could not be completed.', 'stagebridge' );
			case StagingService::JOB_REMOVE:
				return __( 'Staging could not be removed.', 'stagebridge' );
			case RestorePoints::JOB_CREATE:
				return __( 'The restore point could not be made.', 'stagebridge' );
			case RestorePoints::JOB_RESTORE:
				return __( 'The restore could not be completed.', 'stagebridge' );
			case Rollback::JOB_TYPE:
				return __( 'The rollback could not be completed.', 'stagebridge' );
			case DeploymentService::PACKAGE_INSTALL:
				return __( 'The update could not be installed.', 'stagebridge' );
			case DeploymentService::JOB_TYPE:
				return __( 'The push or pull could not be completed.', 'stagebridge' );
			default:
				return __( 'StageBridge could not complete this job. Please try again.', 'stagebridge' );
		}
	}

	/**
	 * Remove known roots, their symlink targets and sensitive database values.
	 *
	 * Diagnostics stay on the server, even after cleaning. Discovery can fail
	 * during the very failure being recorded; it must never mask that failure.
	 *
	 * @param string   $text  Server text.
	 * @param string[] $roots Additional roots, including a not yet stored target.
	 */
	public static function clean( string $text, array $roots = array() ): string {
		if ( '' === $text ) {
			return '';
		}
		try {
			$paths = array_merge( self::known_paths(), self::resolve_roots( $roots ) );
			// Replace nested roots before their containing site root.
			usort(
				$paths,
				static function ( string $a, string $b ): int {
					return strlen( $b ) <=> strlen( $a );
				}
			);
			foreach ( array_unique( $paths ) as $path ) {
				$path    = str_replace( '\\', '/', $path );
				$windows = 1 === preg_match( '~^(?:[a-z]:/|//)~i', $path );
				$pattern = '~' . str_replace( '/', '[/\\\\]', preg_quote( $path, '~' ) ) . '~' . ( $windows ? 'i' : '' );
				$text    = preg_replace( $pattern, '[site]', $text ) ?? '[diagnostic unavailable]';
			}
			$text = DbError::format( 0, $text );
			return '' === $text ? '' : substr( $text, strlen( 'MySQL error: ' ) );
		} catch ( \Throwable $ignored ) {
			// A broken root provider or path must not expose the uncleaned text.
			return '';
		}
	}

	/**
	 * Discover current WordPress roots for each nonempty diagnostic.
	 *
	 * @return list<string>
	 */
	private static function known_paths(): array {
		$roots = array();
		foreach ( array( 'ABSPATH', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $name ) {
			if ( defined( $name ) ) {
				$roots[] = (string) constant( $name );
			}
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$roots[] = get_theme_root();
		}
		if ( function_exists( 'wp_get_upload_dir' ) ) {
			$uploads = wp_get_upload_dir();
			$roots[] = (string) ( $uploads['basedir'] ?? '' );
		}
		return self::resolve_roots( array_merge( $roots, self::staging_roots() ) );
	}

	/**
	 * Include symlink targets of configured roots.
	 *
	 * @param string[] $roots Configured roots.
	 * @return list<string>
	 */
	private static function resolve_roots( array $roots ): array {
		$paths = array();
		foreach ( $roots as $root ) {
			$root = rtrim( $root, '/\\' );
			if ( '' === $root ) {
				continue;
			}
			$paths[] = $root;
			// Missing roots and unavailable symlinks are normal during cleanup.
			$real = @realpath( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Diagnostics must survive inaccessible roots.
			if ( false !== $real ) {
				$paths[] = rtrim( $real, '/\\' );
			}
		}
		return $paths;
	}

	/**
	 * Stored pair roots, without loading jobs or opening credentials.
	 * Only successful query results are cached; real paths are resolved afresh.
	 *
	 * @return list<string>
	 * @throws \RuntimeException When the pairs query failed.
	 */
	private static function staging_roots(): array {
		global $wpdb;
		static $cached = null;
		if ( ! $wpdb instanceof \wpdb ) {
			return array();
		}
		if ( null !== $cached ) {
			return $cached;
		}
		$schema   = new Schema( $wpdb->prefix, '' );
		$previous = $wpdb->suppress_errors();
		try {
			$result = $wpdb->query( $wpdb->prepare( 'SELECT security_meta FROM %i', $schema->table( 'pairs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One request-cached read, only for nonempty diagnostics.
			if ( false === $result || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'Diagnostic pair roots unavailable.' );
			}
			$rows = $wpdb->get_col(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the successful prepared query's last result without issuing another query.
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		$roots = array();
		foreach ( $rows as $row ) {
			$values = json_decode( (string) $row, true );
			$root   = $values['target']['root'] ?? null;
			if ( is_string( $root ) && '' !== $root ) {
				$roots[] = $root;
			}
		}
		$cached = $roots;
		return $cached;
	}
}
