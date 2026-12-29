<?php
/**
 * Requests WordPress or a plugin sends by itself, even with a person's cookies.
 *
 * @package StageBridge
 */

namespace StageBridge\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Tells background work apart from a person's save: the Heartbeat (which
 * also carries autosaves), the post lock release, Action Scheduler's async
 * queue runner (an admin-ajax loopback sent with the admin's cookies when an
 * admin page shuts down), the rest of any request in which Action
 * Scheduler started a scheduled action, whichever runner started it, and the
 * rest of a request in which StageBridge's background runner continues a job.
 *
 * Once a scheduled action starts, the request is background until it ends,
 * so a missed end hook (an ignored or invalid action) can never leave it
 * stuck. PersonChanges and the staging change signal both use this one
 * rule, so they always agree.
 *
 * On a staging site the async runner and WP-Cron are already off (staging
 * safety profile), so scheduled actions run there only through WP-CLI or
 * the Run link on the Scheduled Actions screen. WP-Cron itself is checked by
 * the callers.
 */
final class BackgroundRequest {

	/**
	 * Admin-ajax actions that are never a person saving something, matched
	 * exactly: core's Heartbeat and post lock release, the legacy autosave
	 * action, StageBridge's reserved action name and Action Scheduler's
	 * async runner. A third party's "autosave_settings" is not one of them.
	 */
	public const AJAX = array( 'heartbeat', 'autosave', 'wp-remove-post-lock', 'stagebridge', 'as_async_request_queue_runner' );

	/**
	 * Admin-ajax actions that only exist to update a plugin or theme.
	 */
	public const UPDATE_AJAX = array( 'update-plugin', 'update-theme' );

	/**
	 * Actions of update.php and update-core.php that update plugins or
	 * themes, one or in bulk. Core updates are not listed: core files are
	 * never synchronized.
	 */
	public const UPDATE_PAGE = array( 'upgrade-plugin', 'upgrade-theme', 'update-selected', 'update-selected-themes', 'do-plugin-upgrade', 'do-theme-upgrade' );

	/**
	 * Whether WordPress's upgrader is installing a plugin or theme now, from
	 * its pre install hook until it completes or fails.
	 *
	 * @var bool
	 */
	private static $upgrading = false;

	/**
	 * How many upgrader_process_complete dispatches are running. Core's
	 * translation updater completes a nested one at priority 20, which must
	 * not close the window of the install that is still finishing.
	 *
	 * @var int
	 */
	private static $completing = 0;

	/**
	 * Whether Action Scheduler started a scheduled action in this request.
	 *
	 * @var bool
	 */
	private static $scheduled = false;

	/**
	 * Whether StageBridge's background runner continues a job in this request.
	 *
	 * @var bool
	 */
	private static $runner = false;

	/**
	 * The background runner continues a job in this request: the rest of it is background work, even once
	 * the approver is set as the current user. Set before that, never cleared until the request ends.
	 */
	public static function runner(): void {
		self::$runner = true;
	}

	/**
	 * Follow Action Scheduler's actions. Safe to call more than once.
	 */
	public static function listen(): void {
		if ( false === has_action( 'action_scheduler_before_execute', array( self::class, 'scheduled' ) ) ) {
			add_action( 'action_scheduler_before_execute', array( self::class, 'scheduled' ), 0, 0 );
		}
	}

	/**
	 * Follow WordPress's upgrader: what a plugin or theme writes while it is
	 * installed or updated is its own bookkeeping, not a person's save, even
	 * though a signed in person started the request. Safe to call more than
	 * once. Not part of now(): the staging change signal still wants to hear
	 * that an update changed the site.
	 */
	public static function listen_upgrader(): void {
		if ( false !== has_action( 'upgrader_pre_install', array( self::class, 'upgrade_starts' ) ) ) {
			return;
		}
		// First in line, so options a plugin writes in its own pre install hook are inside the window.
		add_filter( 'upgrader_pre_install', array( self::class, 'upgrade_starts' ), PHP_INT_MIN, 1 );
		// A refused or failed install, whichever step failed.
		add_filter( 'upgrader_pre_install', array( self::class, 'upgrade_ends_on_error' ), PHP_INT_MAX, 1 );
		add_filter( 'upgrader_install_package_result', array( self::class, 'upgrade_ends_on_error' ), PHP_INT_MAX, 1 );
		add_filter( 'upgrader_post_install', array( self::class, 'upgrade_ends_on_error' ), PHP_INT_MAX, 1 );
		// Done, last in line, so a plugin's own completion hooks are inside the window.
		if ( false === has_action( 'upgrader_process_complete', array( self::class, 'upgrade_completing' ) ) ) {
			add_action( 'upgrader_process_complete', array( self::class, 'upgrade_completing' ), PHP_INT_MIN, 0 );
			add_action( 'upgrader_process_complete', array( self::class, 'upgrade_ends' ), PHP_INT_MAX, 0 );
		}
	}

	/**
	 * The upgrader is about to install: open the window. Public for the hook only.
	 *
	 * @param mixed $response Filter value, passed on unchanged.
	 * @return mixed
	 */
	public static function upgrade_starts( $response = true ) {
		self::$upgrading = true;
		return $response;
	}

	/**
	 * Close the window when the upgrader's result is an error. Public for the hooks only.
	 *
	 * @param mixed $response Filter value, passed on unchanged.
	 * @return mixed
	 */
	public static function upgrade_ends_on_error( $response = true ) {
		if ( $response instanceof \WP_Error ) {
			self::$upgrading = false;
		}
		return $response;
	}

	/**
	 * The upgrader completed: close the window. Public for the hook only.
	 */
	public static function upgrade_ends(): void {
		self::$completing = max( 0, self::$completing - 1 );
		if ( 0 === self::$completing ) {
			self::$upgrading = false;
		}
		// Core's translation updater, which runs between the two, strips the upgrader's filters for the rest of the request.
		self::listen_upgrader();
	}

	/**
	 * A completion dispatch starts: nested ones do not close the window. Public for the hook only.
	 */
	public static function upgrade_completing(): void {
		++self::$completing;
	}

	/**
	 * Whether this request, right now, is a plugin or theme being installed
	 * or updated: inside the upgrader's window, or a request that exists only
	 * to update (admin-ajax update-plugin and update-theme, and the update
	 * actions of update.php and update-core.php, one by one or in bulk).
	 */
	public static function updating(): bool {
		if ( self::$upgrading ) {
			return true;
		}
		$action = self::action();
		if ( '' === $action ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			return in_array( $action, self::UPDATE_AJAX, true );
		}
		global $pagenow;
		return in_array( (string) $pagenow, array( 'update.php', 'update-core.php' ), true ) && in_array( $action, self::UPDATE_PAGE, true );
	}

	/**
	 * A scheduled action starts: the rest of this request is background. Public for the hook only.
	 */
	public static function scheduled(): void {
		self::$scheduled = true;
	}

	/**
	 * Start afresh, as a new request would. For tests.
	 */
	public static function forget_request(): void {
		self::$runner     = false;
		self::$scheduled  = false;
		self::$upgrading  = false;
		self::$completing = 0;
	}

	/**
	 * Whether this request is one of StageBridge's own REST requests, such as the staging side of a check or a
	 * pull. Read from the address, so it is true from the first line of the request until its last, whoever is
	 * signed in while it runs and whatever a plugin does in reaction. The rest_route parameter counts only on the
	 * REST entry itself (the site's root or its index.php), and a path counts only when it starts with the site's
	 * REST prefix, names no other route in a parameter and has no dots that lead elsewhere, so a crafted address on
	 * another script or route is still a person's request.
	 */
	public static function own_rest_request(): bool {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only tells requests apart, compared with a fixed path.
		// Two slashes at the start would read as the name of another site, and hide the script the server runs.
		$path = (string) wp_parse_url( (string) preg_replace( '#^/{2,}#', '/', $uri ), PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		// An empty home path (a site at the domain root) matches every path. PHP 7.4 warns on an empty needle.
		if ( '' !== $home && 0 !== strpos( $path, $home ) ) {
			return false;
		}
		$path = substr( $path, strlen( $home ) );
		if ( '' === $path || '/' === $path || '/index.php' === $path ) {
			return self::is_own_route( $_GET['rest_route'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Only tells requests apart, compared with a fixed prefix.
		}
		// phpcs:disable WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- Only tells requests apart, compared with a fixed prefix.
		if ( ( isset( $_GET['rest_route'] ) && ! self::is_own_route( $_GET['rest_route'] ) ) || ( isset( $_POST['rest_route'] ) && ! self::is_own_route( $_POST['rest_route'] ) ) ) {
			// WordPress runs the route named here, not the one in the path.
			return false;
		}
		// phpcs:enable WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		if ( 1 === preg_match( '#(?:^|[/\\\\])\.\.?(?:[/\\\\]|$)#', rawurldecode( $path ) ) ) {
			// The server resolves the dots and may run another script than the path begins with.
			return false;
		}
		return 1 === preg_match( '#^(/index\.php)?/' . preg_quote( rest_get_url_prefix(), '#' ) . '/stagebridge/#', $path );
	}

	/**
	 * Whether a rest_route parameter names one of StageBridge's own routes.
	 *
	 * @param mixed $route Parameter as sent.
	 */
	private static function is_own_route( $route ): bool {
		return is_string( $route ) && 0 === strpos( ltrim( wp_unslash( $route ), '/' ), 'stagebridge/' );
	}

	/**
	 * Whether a WP-CLI command line runs WP-Cron events (wp cron ...): scheduled work, never a person's save,
	 * even though WP-CLI itself counts as a person. The command is the first word that is neither an option nor
	 * the value of a global option given after a space (--path /var/www).
	 *
	 * @param array<int|string, mixed> $argv Command line, the program first.
	 */
	public static function cli_cron( array $argv ): bool {
		$skip = false;
		foreach ( array_slice( array_values( $argv ), 1 ) as $argument ) {
			if ( $skip ) {
				$skip = false;
				continue;
			}
			if ( ! is_string( $argument ) ) {
				continue;
			}
			if ( 0 === strpos( $argument, '-' ) ) {
				// A global option that takes a value: "--path=/x" carries it, "--path /x" has it next.
				$skip = in_array( $argument, array( '--path', '--url', '--user', '--ssh', '--http', '--require' ), true );
				continue;
			}
			return 'cron' === $argument;
		}
		return false;
	}

	/**
	 * Whether this request, right now, is background work.
	 */
	public static function now(): bool {
		if ( self::$runner || self::$scheduled || self::own_rest_request() ) {
			return true;
		}
		if ( ! wp_doing_ajax() ) {
			return false;
		}
		return in_array( self::action(), self::AJAX, true );
	}

	/**
	 * The request's action, sanitized, or '' when there is none or it is not a string.
	 */
	private static function action(): string {
		if ( ! isset( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells requests apart; nothing is changed with it.
			return '';
		}
		return sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only tells requests apart; nothing is changed with it.
	}
}
