<?php
/**
 * Early recovery of interrupted package switches, including front end requests.
 *
 * @package StageBridge
 */

namespace StageBridge\Files;

use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * One autoloaded option read when idle. No scans, storage setup or hashing
 * happen unless a switch notice exists. Failed recovery records administrator
 * attention and blocks the affected job without failing the site request.
 */
final class SwitchRecovery {

	public const OPTION = 'stagebridge_pending_package_switch';

	public const ATTENTION  = 'stagebridge_package_switch_attention';
	public const RETIREMENT = 'stagebridge_package_retirement_attention';

	public const ORPHANS = 'stagebridge_package_orphans';

	/** Digest of the leftover folders an administrator dismissed the notice for. */
	public const ORPHANS_DISMISSED = 'stagebridge_package_orphans_dismissed';

	/** Only current writers vouch for the translated message, never diagnostics. */
	public const MESSAGE_VERSION = 1;

	/**
	 * Absence is read from alloptions too, avoiding a missing-option SQL query.
	 *
	 * @return mixed Pending descriptor or an empty string.
	 */
	private static function pending_notice() {
		$options = wp_load_alloptions();
		return isset( $options[ self::OPTION ] ) ? maybe_unserialize( $options[ self::OPTION ] ) : '';
	}

	/** Keep recovery failures inside StageBridge, on every kind of request. */
	public static function recover_safely(): void {
		try {
			if ( '' === self::pending_notice() ) {
				return;
			}
			self::recover();
		} catch ( \Throwable $error ) {
			$notice = get_option( self::OPTION );
			if ( self::is_final( $notice ) ) {
				self::clear_attention( $notice );
				return;
			}
			$message  = FailureDetails::message( $error, __( 'The package recovery could not be completed. Please retry package recovery.', 'stagebridge' ) );
			$previous = get_option( self::ATTENTION, false );
			if ( is_array( $previous ) && ( $previous['notice'] ?? null ) === $notice && ( $previous['message'] ?? null ) === $message && self::MESSAGE_VERSION === ( $previous['message_user_facing'] ?? null ) ) {
				return;
			}
			$detail = FailureDetails::clean( $error->getMessage() );
			update_option(
				self::ATTENTION,
				array(
					'message'             => $message,
					'message_user_facing' => self::MESSAGE_VERSION,
					'detail_admin'        => $detail,
					'notice'              => get_option( self::OPTION ),
					'time'                => time(),
				),
				true
			);
		}
	}

	/** Explain recovery and offer a nonce protected administrator retry. */
	public static function admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			// Everything below needs it: read no option for anyone else (the clean up of a finished journal is not theirs to trigger).
			return;
		}
		$retirement = get_option( self::RETIREMENT, array() );
		if ( is_array( $retirement ) ) {
			foreach ( $retirement as $path => $reason ) {
				// Older entries may contain developer messages without a trusted explanation.
				$message = __( 'Package cleanup needs administrator attention.', 'stagebridge' );
				$cleaned = FailureDetails::clean( (string) $path );
				echo '<div class="notice notice-error"><p>' . ( '' === $cleaned ? '' : esc_html( $cleaned ) . ': ' ) . esc_html( $message ) . '</p>';
				self::explanation( $reason );
				if ( current_user_can( 'unfiltered_html' ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="stagebridge_dismiss_package_retirement"><input type="hidden" name="entry" value="' . esc_attr( hash( 'sha256', (string) $path ) ) . '">';
					wp_nonce_field( 'stagebridge_dismiss_package_retirement:' . (string) $path );
					submit_button( __( 'Dismiss', 'stagebridge' ), 'secondary' );
					echo '</form>';
				}
				echo '</div>';
			}
		}
		self::orphans_notice();
		$problem = get_option( self::ATTENTION, false );
		if ( is_array( $problem ) && self::is_final( $problem['notice'] ?? null ) ) {
			self::clear_attention( $problem['notice'] );
			return;
		}
		if ( ! current_user_can( 'unfiltered_html' ) || ! is_array( $problem ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html__( 'StageBridge could not finish recovery of this package journal. Keep its build and old folders. Restore any moved site paths or protected storage, then retry. Recovery will finish the switch or restore the original packages; resume the job afterward. Other journals can recover automatically.', 'stagebridge' ) . '</p><p>' . esc_html__( 'Package recovery needs administrator attention.', 'stagebridge' ) . '</p>';
		self::explanation( $problem );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="stagebridge_retry_package_switch">';
		wp_nonce_field( 'stagebridge_retry_package_switch:' . hash( 'sha256', maybe_serialize( $problem['notice'] ?? null ) ) );
		submit_button( __( 'Retry package recovery', 'stagebridge' ), 'secondary' );
		echo '</form></div>';
	}

	/**
	 * Every leftover folder recorded by the clean up, sorted and without repeats.
	 *
	 * @return string[]
	 */
	private static function orphan_paths(): array {
		$orphans = get_option( self::ORPHANS, array() );
		$paths   = array();
		foreach ( is_array( $orphans ) ? $orphans : array() as $group ) {
			foreach ( (array) $group as $path ) {
				$cleaned = FailureDetails::clean( (string) $path );
				if ( '' !== $cleaned ) {
					$paths[] = $cleaned;
				}
			}
		}
		$paths = array_values( array_unique( $paths ) );
		sort( $paths );
		return $paths;
	}

	/**
	 * Identity of a set of leftover folders, so a dismissal holds until a different folder shows up.
	 *
	 * @param string[] $paths Cleaned folder paths, sorted.
	 */
	public static function orphan_digest( array $paths ): string {
		return hash( 'sha256', implode( "\n", $paths ) );
	}

	/** The notice about leftover old package folders: which folders, what to do, and a Dismiss. */
	private static function orphans_notice(): void {
		$paths = self::orphan_paths();
		if ( array() === $paths ) {
			return;
		}
		$digest = self::orphan_digest( $paths );
		if ( get_option( self::ORPHANS_DISMISSED, '' ) === $digest ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'StageBridge found old plugin or theme folders left over from a package replacement. They hold the previous copy of a plugin or theme. StageBridge keeps them because it cannot tell whether one is the only surviving copy, and it never deletes them by itself.', 'stagebridge' ) . '</p><ul>';
		foreach ( $paths as $path ) {
			echo '<li><code>' . esc_html( $path ) . '</code></li>';
		}
		echo '</ul><p>' . esc_html__( 'What to do: check that your site and its plugins and themes work as expected. If they do, delete these folders with your host\'s file manager or FTP. They sit in your WordPress plugins and themes folders, usually wp-content/plugins and wp-content/themes. If something is broken, leave them where they are and contact support, because a folder may hold the working copy.', 'stagebridge' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="stagebridge_dismiss_package_orphans"><input type="hidden" name="digest" value="' . esc_attr( $digest ) . '">';
		wp_nonce_field( 'stagebridge_dismiss_package_orphans:' . $digest );
		submit_button( __( 'Dismiss', 'stagebridge' ), 'secondary' );
		echo '</form></div>';
	}

	/** Handle the dismissal and go back to the screen it came from. */
	public static function handle_dismiss_orphans(): void {
		self::dismiss_orphans();
		$back = wp_get_referer();
		wp_safe_redirect( false === $back ? admin_url( 'admin.php?page=stagebridge' ) : $back );
		exit;
	}

	/**
	 * Hide the notice for the folders it listed. This only records that the folders were seen: it
	 * changes no file and starts no job, so it asks for manage_options, the same as seeing the notice.
	 */
	public static function dismiss_orphans(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot dismiss this notice.', 'stagebridge' ) );
		}
		$digest = isset( $_POST['digest'] ) && is_string( $_POST['digest'] ) ? sanitize_text_field( wp_unslash( $_POST['digest'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line, against this value.
		check_admin_referer( 'stagebridge_dismiss_package_orphans:' . $digest );
		// Only the set of folders being shown can be dismissed, never one that has changed since.
		if ( self::orphan_digest( self::orphan_paths() ) === $digest ) {
			update_option( self::ORPHANS_DISMISSED, $digest, false );
		}
	}

	/**
	 * Render only a versioned translated explanation, with current roots cleaned.
	 *
	 * @param mixed $entry Recorded attention; legacy entries are untrusted.
	 */
	private static function explanation( $entry ): void {
		if ( ! is_array( $entry ) || self::MESSAGE_VERSION !== ( $entry['message_user_facing'] ?? null ) ) {
			return;
		}
		$message = FailureDetails::clean( (string) ( $entry['message'] ?? '' ) );
		if ( '' !== trim( $message ) ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}
	}

	/** Handle the administrator request and return to StageBridge. */
	public static function handle_dismiss_retirement(): void {
		self::dismiss_retirement();
		wp_safe_redirect( admin_url( 'admin.php?page=stagebridge' ) );
		exit;
	}

	/** Dismiss one retirement explanation after administrator review. */
	public static function dismiss_retirement(): void {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			wp_die( esc_html__( 'You cannot dismiss package retirement notices.', 'stagebridge' ) );
		}
		$entry   = isset( $_POST['entry'] ) && is_string( $_POST['entry'] ) ? sanitize_text_field( wp_unslash( $_POST['entry'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked against the matched stored key below.
		$notices = get_option( self::RETIREMENT, array() );
		if ( ! is_array( $notices ) ) {
			return;
		}
		// Match the stored key without sending its unredacted value to the browser.
		foreach ( array_keys( $notices ) as $path ) {
			if ( hash( 'sha256', (string) $path ) === $entry ) {
				check_admin_referer( 'stagebridge_dismiss_package_retirement:' . (string) $path );
				PackageCleanup::resolve_attention( (string) $path );
				return;
			}
		}
	}

	/** Retry only the journal currently needing attention. */
	public static function retry(): void {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			wp_die( esc_html__( 'You cannot recover package switches.', 'stagebridge' ) );
		}
		$problem = get_option( self::ATTENTION, false );
		check_admin_referer( 'stagebridge_retry_package_switch:' . hash( 'sha256', maybe_serialize( is_array( $problem ) ? ( $problem['notice'] ?? null ) : null ) ) );
		if ( is_array( $problem ) && ( $problem['notice'] ?? null ) === self::pending_notice() ) {
			self::recover_safely();
		} elseif ( is_array( $problem ) && self::is_final( $problem['notice'] ?? null ) ) {
			self::clear_attention( $problem['notice'] );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=stagebridge' ) );
	}

	/**
	 * Inspect a contained journal without changing paths.
	 *
	 * @param mixed $notice Descriptor.
	 */
	private static function is_final( $notice ): bool {
		try {
			if ( ! is_array( $notice ) || ! is_array( $notice['roots'] ?? null ) || ! is_string( $notice['storage'] ?? null ) || ! is_string( $notice['journal'] ?? null ) ) {
				return false;
			}
			$locations = new Locations( $notice['roots'], ABSPATH, true );
			$uploads   = $locations->get( Location::UPLOADS );
			if ( null === $uploads || $notice['storage'] !== $uploads->root() . '/' . ProtectedStorage::FOLDER ) {
				return false;
			}
			$storage = new ProtectedStorage( $notice['storage'], '', new WpFilesystem( $locations->code_roots() ), new SystemClock() );
			$state   = $storage->read_json( $storage->path( ProtectedStorage::AREA_JOBS, $notice['journal'] ) );
			return null !== $state && in_array( $state['phase'] ?? '', array( 'switched', 'rolled_back' ), true );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Clear only attention belonging to this descriptor.
	 *
	 * @param array<string,mixed> $notice Journal descriptor.
	 */
	private static function clear_attention( array $notice ): void {
		$problem = get_option( self::ATTENTION, false );
		if ( is_array( $problem ) && ( $problem['notice'] ?? null ) === $notice ) {
			delete_option( self::ATTENTION );
		}
	}

	/**
	 * Publish a notice before any rename. Only one switch can be pending per site.
	 *
	 * @param array<string,mixed> $notice Journal descriptor, generated from FileSite.
	 * @throws \RuntimeException When another switch is pending or the notice cannot be saved.
	 */
	public static function announce( array $notice ): void {
		$existing = get_option( self::OPTION, '' );
		if ( is_array( $existing ) && $existing !== $notice ) {
			self::recover();
		}
		global $wpdb;
		self::store_notice( $wpdb, $wpdb->options, $notice );
	}

	/**
	 * Compare and store a notice atomically, also for a scoped staging database.
	 *
	 * @param \wpdb               $db Destination connection.
	 * @param string              $table Destination options table.
	 * @param array<string,mixed> $notice Descriptor.
	 * @throws \RuntimeException When another switch owns the notice or persistence fails.
	 */
	public static function store_notice( \wpdb $db, string $table, array $notice ): void {
		self::clear_final_notice( $db, $table );
		$value = maybe_serialize( $notice );
		$db->query( $db->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = IF(option_value = %s OR option_value = VALUES(option_value), VALUES(option_value), option_value)', $table, self::OPTION, $value, 'yes', '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique option row serializes pending switches.
		$stored = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Must confirm persistence before renaming.
		if ( $stored !== $value ) {
			throw new \RuntimeException( 'Cannot register the destination package switch journal.' );
		}
		self::forget_notice_cache();
	}

	/**
	 * A coordinator may retire only a final journal, using compare and swap.
	 *
	 * @param \wpdb  $db Destination database.
	 * @param string $table Destination options table.
	 */
	private static function clear_final_notice( \wpdb $db, string $table ): void {
		$value  = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Scoped staging cache may be stale.
		$notice = is_string( $value ) ? maybe_unserialize( $value ) : null;
		if ( ! is_array( $notice ) || ! is_array( $notice['roots'] ?? null ) || ! is_string( $notice['storage'] ?? null ) || ! is_string( $notice['journal'] ?? null ) ) {
			return;
		}
		$locations = new Locations( $notice['roots'], ABSPATH, true );
		$uploads   = $locations->get( Location::UPLOADS );
		if ( null === $uploads || $notice['storage'] !== $uploads->root() . '/' . ProtectedStorage::FOLDER ) {
			return;
		}
		$storage = new ProtectedStorage( $notice['storage'], '', new WpFilesystem( $locations->code_roots() ), new SystemClock() );
		$state   = $storage->read_json( $storage->path( ProtectedStorage::AREA_JOBS, $notice['journal'] ) );
		if ( null !== $state && in_array( $state['phase'] ?? '', array( 'switched', 'rolled_back' ), true ) ) {
			$db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $table, self::OPTION, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Never remove another worker's notice.
			self::forget_notice_cache();
		}
	}

	/**
	 * Clear a final journal's notice before its protected files expire.
	 *
	 * @param \wpdb  $db Destination connection.
	 * @param string $table Destination options table.
	 * @param string $journal Final journal basename.
	 * @throws \RuntimeException When notice cleanup cannot be persisted.
	 */
	public static function clear_notice( \wpdb $db, string $table, string $journal ): void {
		$value  = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Scoped notice compare and swap.
		$notice = is_string( $value ) ? maybe_unserialize( $value ) : null;
		if ( is_array( $notice ) && ( $notice['journal'] ?? null ) === $journal ) {
			$deleted = $db->query( $db->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $table, self::OPTION, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Preserve any newer notice.
			if ( false === $deleted ) {
				throw new \RuntimeException( 'Cannot retire the final package switch notice.' );
			}
			self::forget_notice_cache();
		}
	}

	/**
	 * Direct option writes must invalidate both positive and negative caches.
	 */
	private static function forget_notice_cache(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Called before any other StageBridge plugins_loaded work, on every request.
	 *
	 * @throws UnsafePath When the notice is invalid.
	 * @throws \RuntimeException When a pending journal is missing.
	 */
	public static function recover(): void {
		global $wpdb;
		$notice = self::pending_notice();
		if ( '' === $notice ) {
			return;
		}
		if ( ! is_array( $notice ) ) {
			throw new UnsafePath( 'Invalid package switch notice.' );
		}
		if ( ! is_array( $notice['roots'] ?? null ) || ! is_string( $notice['storage'] ?? null ) || ! is_string( $notice['journal'] ?? null ) ) {
			throw new UnsafePath( 'Invalid package switch notice.' );
		}
		$roots = array();
		foreach ( $notice['roots'] as $key => $root ) {
			if ( ! is_string( $root ) ) {
				throw new UnsafePath( 'Invalid package location.' );
			}
			$roots[ (string) $key ] = $root;
		}
		$locations = new Locations( $roots, ABSPATH, true );
		$uploads   = $locations->get( Location::UPLOADS );
		if ( null === $uploads || $notice['storage'] !== $uploads->root() . '/' . ProtectedStorage::FOLDER ) {
			throw new UnsafePath( 'The switch journal must be in this destination’s protected storage.' );
		}
		$fs      = new WpFilesystem( $locations->code_roots() );
		$clock   = new SystemClock();
		$storage = new ProtectedStorage( $notice['storage'], '', $fs, $clock );
		$file    = $storage->path( ProtectedStorage::AREA_JOBS, $notice['journal'] );
		/** Saved state.
		 *
		 * @var array{phase:string,renames:list<array{target:string,build:string,old:string,existed:bool,install:bool}>}|null $state
		 */
		$state = $storage->read_json( $file );
		if ( null === $state ) {
			throw new \RuntimeException( 'The pending package switch journal is missing.' );
		}
		$site = new FileSite( $locations, $fs, $storage, $clock );
		( new PackageJournal( $site, $file ) )->recover( $state );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::OPTION, maybe_serialize( $notice ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Never clear a newer worker's notice.
		self::clear_attention( $notice );
		self::forget_notice_cache();
	}
}
