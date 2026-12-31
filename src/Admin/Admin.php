<?php
/**
 * Admin screens.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Deploy\BackgroundJobs;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\SyncScope;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Recovery\PartNames;
use StageBridge\Recovery\OpenRestore;
use StageBridge\Recovery\RecoveryService;
use StageBridge\Rest\Controller;
use StageBridge\Staging\StagingService;

defined( 'ABSPATH' ) || exit;

/**
 * The StageBridge screens: Home, History and Settings on the live site, and
 * one read only page on a staging site.
 *
 * Screens only read. Every action (preflight, create, remove, plan, approve,
 * cancel, resolve, run, roll back, restore) is a call to the stagebridge/v1
 * REST routes made by assets/js/admin.js, so the same capability and nonce
 * check guards it. The screens load no external assets.
 *
 * Words depend on the site the screen runs on. On live, staging changes are
 * pulled in and live changes are pushed to staging. On staging, its changes
 * are pushed to live.
 */
final class Admin {

	public const PAGE_HOME     = 'stagebridge';
	public const PAGE_HISTORY  = 'stagebridge-history';
	public const PAGE_SETTINGS = 'stagebridge-settings';

	/**
	 * Hooks WordPress prints admin notices from.
	 */
	public const NOTICE_HOOKS = array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' );

	/**
	 * Builds the staging service.
	 *
	 * @var callable(): StagingService
	 */
	private $staging;

	/**
	 * Builds the deployment service.
	 *
	 * @var callable(): DeploymentService
	 */
	private $deployments;

	/**
	 * Builds the recovery service.
	 *
	 * @var callable(): RecoveryService
	 */
	private $recovery;

	/**
	 * Hook suffixes of the screens.
	 *
	 * @var list<string>
	 */
	private $hooks = array();

	/**
	 * Constructor. Services are built only when a permitted screen needs them.
	 *
	 * @param callable(): StagingService         $staging     Builds the staging service.
	 * @param callable(): DeploymentService      $deployments Builds the deployment service.
	 * @param (callable(): RecoveryService)|null $recovery    Builds the recovery service, from the deployment service when null.
	 */
	public function __construct( callable $staging, callable $deployments, ?callable $recovery = null ) {
		$this->staging     = $staging;
		$this->deployments = $deployments;
		$this->recovery    = $recovery ?? function (): RecoveryService {
			return RecoveryService::for_current_site( $this->deployments() );
		};
	}

	/**
	 * Hook into WordPress admin.
	 */
	public function register(): void {
		add_action(
			'admin_menu',
			function (): void {
				$this->register_menu();
			}
		);
		PrivacyPolicy::register();
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'in_admin_header', array( $this, 'quiet' ), PHP_INT_MAX );
		add_action( 'admin_notices', array( $this, 'open_restore_notice' ) );
	}

	/**
	 * Say on every admin page that a full restore has not finished: it pauses when the last StageBridge page is closed,
	 * and live can be partly restored until then. Costs no query while no restore is open (OpenRestore).
	 */
	public function open_restore_notice(): void {
		if ( ! OpenRestore::is_marked() || ! Access::can_manage() ) {
			return;
		}
		try {
			$job = $this->deployments()->unfinished_restore();
		} catch ( \RuntimeException $e ) {
			// The database did not answer: the mark stays, so the next page asks again.
			return;
		}
		if ( null === $job ) {
			OpenRestore::forget();
			return;
		}
		if ( ( $this->recovery )()->paused_too_long( $job ) ) {
			/* translators: %s: what is open, such as: The full restore of "Before the update". */
			$first  = sprintf( __( 'StageBridge: %s was paused too long and cannot go on.', 'stagebridge' ), RecoveryService::job_name( $job ) );
			$more   = __( 'Going on would replace what was saved on this site since then. Open StageBridge to end it. You can then start it again.', 'stagebridge' );
			$button = __( 'Open StageBridge', 'stagebridge' );
		} else {
			/* translators: %s: what is open, such as: The full restore of "Before the update". */
			$first  = sprintf( __( 'StageBridge: %s is not finished.', 'stagebridge' ), RecoveryService::job_name( $job ) );
			$more   = __( 'It pauses when no StageBridge page is open, and until it is finished this site may be partly restored.', 'stagebridge' );
			$button = __( 'Continue the restore', 'stagebridge' );
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html( $first ) . '</strong> ' . esc_html( $more ) . '</p><p><a class="button button-primary" href="' . esc_url( self::url( self::PAGE_HOME ) ) . '">' . esc_html( $button ) . '</a></p></div>';
	}

	/**
	 * Carry the person's appearance onto the WordPress page around our screens.
	 *
	 * @param string $classes Existing admin body classes.
	 */
	public function body_class( string $classes ): string {
		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->id, $this->hooks, true ) ) {
			return $classes;
		}
		return $classes . ' stagebridge-scheme-' . ColorScheme::get();
	}

	/**
	 * Keep other notices off the StageBridge screens.
	 *
	 * WordPress core and other plugins print notices at the top of every admin
	 * screen. On StageBridge screens they would crowd the two sites, so the
	 * notice hooks are emptied just before they run, for these screens only.
	 * Every other admin screen still shows them. StageBridge's own messages
	 * are part of its screens and are not affected.
	 */
	public function quiet(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->id, $this->hooks, true ) ) {
			return;
		}
		foreach ( self::NOTICE_HOOKS as $hook ) {
			remove_all_actions( $hook );
		}
	}

	/**
	 * Add the menu for users with both capabilities.
	 *
	 * A staging site gets one page, which points back to live.
	 *
	 * @return list<string> Hook suffixes of the screens added.
	 * @phpstan-impure
	 */
	public function register_menu(): array {
		if ( ! Access::can_manage() ) {
			return array();
		}
		if ( ! function_exists( 'add_menu_page' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$render = function (): void {
			$this->render( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::PAGE_HOME ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the screen to show.
		};

		$this->hooks   = array();
		$this->hooks[] = (string) add_menu_page( __( 'StageBridge', 'stagebridge' ), __( 'StageBridge', 'stagebridge' ), 'manage_options', self::PAGE_HOME, $render, 'dashicons-randomize', 80 );
		if ( self::on_staging() ) {
			return $this->hooks;
		}
		$this->hooks[] = (string) add_submenu_page( self::PAGE_HOME, __( 'StageBridge', 'stagebridge' ), __( 'Home', 'stagebridge' ), 'manage_options', self::PAGE_HOME, $render );
		$this->hooks[] = (string) add_submenu_page( self::PAGE_HOME, __( 'StageBridge history', 'stagebridge' ), __( 'History', 'stagebridge' ), 'manage_options', self::PAGE_HISTORY, $render );
		$this->hooks[] = (string) add_submenu_page( self::PAGE_HOME, __( 'StageBridge settings', 'stagebridge' ), __( 'Settings', 'stagebridge' ), 'manage_options', self::PAGE_SETTINGS, $render );

		return $this->hooks;
	}

	/**
	 * Load the coordinator on StageBridge screens only.
	 *
	 * @param string $hook Hook suffix of the current screen.
	 */
	public function enqueue( string $hook ): void {
		/**
		 * Admin screens that load StageBridge's admin.js and admin.css, so another screen can use the same
		 * create and remove flows. Only adds: Community's own screens always load them.
		 *
		 * @param string[] $hooks Page hook names.
		 */
		$extra = (array) apply_filters( 'stagebridge_admin_screens', $this->hooks );
		$hooks = array_merge( $this->hooks, array_filter( $extra, 'is_string' ) );
		if ( ! in_array( $hook, $hooks, true ) || ! Access::can_manage() ) {
			return;
		}

		$root = dirname( STAGEBRIDGE_FILE );
		wp_enqueue_style( 'stagebridge-admin', plugins_url( 'assets/css/admin.css', STAGEBRIDGE_FILE ), array(), self::asset_version( $root . '/assets/css/admin.css' ) );
		wp_enqueue_script(
			'stagebridge-admin',
			plugins_url( 'assets/js/admin.js', STAGEBRIDGE_FILE ),
			array( 'wp-i18n' ),
			self::asset_version( $root . '/assets/js/admin.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'stagebridge-admin', 'stagebridge', $root . '/languages' );
		wp_localize_script( 'stagebridge-admin', 'stagebridgeAdmin', self::script_data() );
	}

	/**
	 * What admin.js needs: routes, nonces, addresses and translated words.
	 *
	 * @return array<string, mixed>
	 */
	public static function script_data(): array {
		return array(
			'root'          => esc_url_raw( rest_url( Controller::NAMESPACE . '/' ) ),
			'nonce'         => wp_create_nonce( Access::NONCE_ACTION ),
			'restNonce'     => wp_create_nonce( 'wp_rest' ),
			'nonceHeader'   => Access::NONCE_HEADER,
			'nonceField'    => Access::NONCE_FIELD,
			'homeUrl'       => esc_url_raw( self::url( self::PAGE_HOME ) ),
			'historyUrl'    => esc_url_raw( self::url( self::PAGE_HISTORY ) ),
			'settingsUrl'   => esc_url_raw( self::url( self::PAGE_SETTINGS ) ),
			'scope'         => SyncScope::get(),
			'retrySeconds'  => 3,
			'watchSeconds'  => 30,
			// A review choice that has no answer after this long is reported as not saved.
			'choiceSeconds' => 45,
			'strings'       => array(
				'starting'             => __( 'Starting…', 'stagebridge' ),
				'backgroundMoved'      => __( 'Staging or live changed since this check.', 'stagebridge' ),
				'backgroundFallback'   => __( 'The background check did not answer, so Home is looking for changes in your browser instead.', 'stagebridge' ),
				'working'              => __( 'Keep this tab open. If it closes, the job pauses and picks up where it left off.', 'stagebridge' ),
				// A job a person allowed to run in the background goes on when the tab closes.
				'workingBackground'    => __( 'You can close this tab. The job keeps running on the server, and StageBridge shows a notice when it ends.', 'stagebridge' ),
				'waiting'              => __( 'Another request is still working on this job. Waiting for it to finish.', 'stagebridge' ),
				'done'                 => __( 'Finished.', 'stagebridge' ),
				'partial'              => __( 'Finished, but some items failed or were left as they were.', 'stagebridge' ),
				'partialConflicts'     => __( 'Finished. Changes with a conflict were left as they were until you choose what to keep.', 'stagebridge' ),
				'failed'               => __( 'The job stopped:', 'stagebridge' ),
				'details'              => __( 'Details:', 'stagebridge' ),
				'technical'            => __( 'Technical details', 'stagebridge' ),
				'backupsLink'          => __( 'Open Full backups', 'stagebridge' ),
				'cancelled'            => __( 'Cancelled. Nothing was changed.', 'stagebridge' ),
				'serverBusy'           => __( 'Your server is busy. Trying again…', 'stagebridge' ),
				'hostTimeout'          => __( 'Your server did not answer for a while. Nothing is lost: open this screen again to carry on.', 'stagebridge' ),
				'error'                => __( 'StageBridge could not reach the server. Check your connection, then open StageBridge again to resume.', 'stagebridge' ),
				'folderNeeded'         => __( 'Enter the folder the subdomain serves, for example /home/…/public_html/staging', 'stagebridge' ),
				'preflightFail'        => __( 'Staging cannot be made yet. Fix what is listed, then try again.', 'stagebridge' ),
				'checking'             => __( 'Checking the server', 'stagebridge' ),
				'looking'              => __( 'Looking for changes', 'stagebridge' ),
				'cancel'               => __( 'Cancel', 'stagebridge' ),
				/* translators: %s: name or address of the staging site. */
				'confirmRemove'        => __( 'Remove the staging site %s? Its files and database tables are deleted. Pulls and pushes of this staging site can no longer be undone. Your live site is not touched.', 'stagebridge' ),
				'remove'               => __( 'Remove staging', 'stagebridge' ),
				'unpulledOne'          => __( '1 change on staging was not pulled into live yet and will be lost.', 'stagebridge' ),
				/* translators: %s: number of changes. */
				'unpulledMany'         => __( '%s changes on staging were not pulled into live yet and will be lost.', 'stagebridge' ),
				'unpulledUnknown'      => __( 'Changes on staging that were not pulled into live yet will be lost.', 'stagebridge' ),
				'deleteFiles'          => __( 'Delete the files of this staging site', 'stagebridge' ),
				'confirmDeleteFiles'   => __( 'Delete all files of this staging site and end it here? Do this only when its database is gone for good. A changed database password can look the same as a lost database, so check that first. StageBridge cannot delete the tables there: if the database comes back, they are still in it and you delete them by hand. If the database is only down for a moment, wait and remove staging in the normal way. Changes on staging that you have not pulled into live yet are lost. Pulls and pushes of this staging site can no longer be undone. Your live site is not touched.', 'stagebridge' ),
				'confirmCleanUp'       => __( 'Remove what the unfinished staging site left behind? Your live site is not touched.', 'stagebridge' ),
				/* translators: %s: address of the staging site. */
				'confirmForget'        => __( 'Forget the staging site %s on this site? Nothing of the staging site is deleted. Earlier pulls from it can no longer be undone here.', 'stagebridge' ),
				'forget'               => __( 'Forget it here', 'stagebridge' ),
				/* translators: %s: address of the staging site. */
				'confirmOwn'           => __( 'Did this site make the staging site %s, and only move since? After a wrong yes, this site can change and delete a staging site that another site still uses. StageBridge cannot see every site on this server, so it may not find that other site.', 'stagebridge' ),
				'own'                  => __( 'Yes, this site moved', 'stagebridge' ),
				'confirmResetRepaired' => __( 'Confirm only after you checked that the site works, or recovered it from an independent backup. StageBridge then stops that old restore for good and removes the older full backups.', 'stagebridge' ),
				'resetRepaired'        => __( 'Confirm the site is checked', 'stagebridge' ),
				'cleanUp'              => __( 'Clean up', 'stagebridge' ),
				'stopped'              => __( 'Stopped', 'stagebridge' ),
				'stagingRemoved'       => __( 'Staging was removed. Your live site was not changed.', 'stagebridge' ),
				'backupDeleted'        => __( 'Backup deleted.', 'stagebridge' ),
				'preparingDownload'    => __( 'Preparing the download…', 'stagebridge' ),
				'newChanges'           => __( 'New changes found on staging.', 'stagebridge' ),
				'newOnLive'            => __( 'New changes found on live.', 'stagebridge' ),
				'showThem'             => __( 'Show them', 'stagebridge' ),
				'confirmUndoOne'       => self::confirm_undo( 1 ),
				'confirmUndoMany'      => str_replace( number_format_i18n( 2 ), '%s', self::confirm_undo( 2 ) ),
				/* translators: %d: number of items to undo. */
				'undoCount'            => __( 'Undo %d', 'stagebridge' ),
				/* translators: 1: name or date of the backup, 2: the parts chosen, such as "Themes only" or "Database, plugins and uploads". */
				'confirmRestore'       => __( 'Restore the backup %1$s? Parts: %2$s.', 'stagebridge' ),
				'restoreDatabase'      => __( 'The whole database is replaced with the one in the backup: everything saved since then, such as posts, pages, orders, comments, form entries and other accounts, goes back to how it was. Your own login, StageBridge settings, the active plugins and theme and the site address stay as they are.', 'stagebridge' ),
				'restoreSafety'        => __( 'StageBridge first makes a backup of these parts as they are now. Plugins and themes are never switched on or off.', 'stagebridge' ),
				'restoreFinished'      => __( 'Restore finished.', 'stagebridge' ),
				'restoreFailed'        => __( 'The restore did not finish:', 'stagebridge' ),
				'stopRestore'          => __( 'Stop here', 'stagebridge' ),
				'restoreAnywayMeans'   => __( 'If you restore it anyway, those rows will be missing on your site too. StageBridge first makes a backup of your site as it is now, so you can go back.', 'stagebridge' ),
				'restoreAnyway'        => __( 'Restore anyway', 'stagebridge' ),
				'parts'                => PartNames::for_script(),
				'restore'              => __( 'Restore backup', 'stagebridge' ),
				/* translators: %s: name or date of the backup. */
				'confirmDelete'        => __( 'Delete the backup %s? This cannot be undone.', 'stagebridge' ),
				'delete'               => __( 'Delete backup', 'stagebridge' ),
				'chooseItems'          => __( 'Choose at least one item.', 'stagebridge' ),
				'chooseParts'          => __( 'Choose at least one part of the site.', 'stagebridge' ),
				'saved'                => __( 'Settings saved.', 'stagebridge' ),
				'cleanedUp'            => __( 'Clean up finished. Nothing needed removing.', 'stagebridge' ),
				/* translators: %s: name or address of the staging site. */
				'cacheTestingOn'       => __( 'Cache testing is on for %s.', 'stagebridge' ),
				/* translators: %s: name or address of the staging site. */
				'cacheTestingOff'      => __( 'Cache testing is off for %s. If you used a cache plugin there, clear its cache and deactivate it on staging, or visitors may still see saved pages.', 'stagebridge' ),
				'tasksRunning'         => __( 'Running the due tasks…', 'stagebridge' ),
				/* translators: %s: number of tasks. */
				'tasksRan'             => __( 'Tasks run: %s.', 'stagebridge' ),
				/* translators: %s: names of the tasks. */
				'tasksFailed'          => __( 'These tasks failed: %s.', 'stagebridge' ),
				/* translators: %s: number of tasks. */
				'tasksLeft'            => __( 'Still due: %s. Run them again to go on.', 'stagebridge' ),
				'tasksBusy'            => __( 'Scheduled tasks are running already. Try again in a minute.', 'stagebridge' ),
				'cleaningUp'           => __( 'Cleaning up…', 'stagebridge' ),
				/* translators: %s: size, such as "152 MB". */
				'cleanedSpace'         => __( 'Clean up finished. StageBridge now uses %s in the database.', 'stagebridge' ),
				'cleanUpSkipped'       => __( 'Clean up waits until no pull, push, undo or restore is in progress.', 'stagebridge' ),
				/* translators: %s: name of the job, such as: The full backup "Before the shop update". */
				'cleanUpBlocked'       => __( 'Clean up waits until this job has finished or is cancelled: %s.', 'stagebridge' ),
				'openIt'               => __( 'Open it', 'stagebridge' ),
				'cancelPoint'          => __( 'Stop the backup', 'stagebridge' ),
				'thisBackup'           => __( 'this backup', 'stagebridge' ),
				'stopBackup'           => __( 'Stop the backup', 'stagebridge' ),
				'keepRunning'          => __( 'Keep it running', 'stagebridge' ),
				'discardCheck'         => __( 'Not now, discard this check', 'stagebridge' ),
				'cancelUndo'           => __( 'Cancel this undo', 'stagebridge' ),
				'saveChoices'          => __( 'Save the choices, change nothing else', 'stagebridge' ),
				'checkpointMoreFailed' => __( 'Some items of this pull or push could not be read. Reload the page to try again.', 'stagebridge' ),
				'pullAndRemove'        => __( 'Pull and remove', 'stagebridge' ),
				'pullAnyway'           => __( 'Pull anyway', 'stagebridge' ),
				/* translators: %s: names of folders, such as uploads/private. */
				'closedConfirm'        => __( 'Staging closes these folders to visitors: %s. Live has no such rule yet, so anyone who knows the address of a file could open it there.', 'stagebridge' ),
				'pullNow'              => __( 'Pull now?', 'stagebridge' ),
				/* translators: %s: name of the backup. */
				'confirmStopPoint'     => __( 'Stop %s? What it saved so far is removed. Your site is not changed.', 'stagebridge' ),
				'cancellingPoint'      => __( 'Cancelling the backup and removing what it saved so far…', 'stagebridge' ),
				'decided'              => __( 'Saved.', 'stagebridge' ),
				'saving'               => __( 'Saving…', 'stagebridge' ),
				'choiceFailed'         => __( 'This choice was not saved, so the button to start is switched off. Reload the review to see what is saved.', 'stagebridge' ),
				'reloadReview'         => __( 'Reload the review', 'stagebridge' ),
				'choiceTimeout'        => __( 'Your server did not answer in time.', 'stagebridge' ),
				'discardAndCheck'      => __( 'Discard that review', 'stagebridge' ),
				'backToReview'         => __( 'Go back to the open review', 'stagebridge' ),
				'loading'              => __( 'Loading', 'stagebridge' ),
				'field'                => __( 'Field', 'stagebridge' ),
				'deleted'              => __( 'Deleted', 'stagebridge' ),
				'opening'              => __( 'Opening staging in a new tab.', 'stagebridge' ),
				'openingTab'           => __( 'Opening staging. The first page can take several seconds to load.', 'stagebridge' ),
				'notOpened'            => __( 'Staging did not open', 'stagebridge' ),
				'closeTab'             => __( 'You can close this tab and try again from StageBridge on your live site.', 'stagebridge' ),
				/* translators: %s: share of the job done, such as 42. */
				'percentDone'          => __( '%s%% done', 'stagebridge' ),
				'showSteps'            => __( 'Show steps', 'stagebridge' ),
				'hideSteps'            => __( 'Hide steps', 'stagebridge' ),
				'lessThanMinute'       => __( 'Less than a minute left', 'stagebridge' ),
				'stepStates'           => array(
					'done' => __( 'done', 'stagebridge' ),
					'now'  => __( 'in progress', 'stagebridge' ),
					'next' => __( 'next', 'stagebridge' ),
				),
				'checks'               => array(
					'pass'    => __( 'Passed:', 'stagebridge' ),
					'warn'    => __( 'Warning:', 'stagebridge' ),
					'fail'    => __( 'Failed:', 'stagebridge' ),
					'pending' => __( 'Not checked yet:', 'stagebridge' ),
				),
				'phases'               => self::phases(),
			) + self::reconnect_strings(),
		);
	}

	/**
	 * Words of the Reconnect staging form, which admin.js fills in with the answers of the Reconnect routes.
	 *
	 * @return array<string, mixed>
	 */
	private static function reconnect_strings(): array {
		return array(
			'reconnectChecking'          => __( 'Looking for the staging site and checking it…', 'stagebridge' ),
			'reconnecting'               => __( 'Reconnecting staging…', 'stagebridge' ),
			'reconnectFolderMissing'     => __( 'The staging folder is not where StageBridge saved it. Enter the folder the staging site has now, then check again.', 'stagebridge' ),
			'reconnectSuggested'         => __( 'This folder looks like the new place. Check that it is right.', 'stagebridge' ),
			'reconnectValues'            => __( 'The staging site\'s wp-config.php does not give these as plain text. Enter them, then check again.', 'stagebridge' ),
			'reconnectUnreadable'        => __( 'StageBridge could not read the staging site\'s wp-config.php as plain text. Enter the database details, then check again.', 'stagebridge' ),
			'reconnectReady'             => __( 'This is the staging site of this pair. Reconnecting saves these details and gives both sites a new secret key. Nothing else changes.', 'stagebridge' ),
			'reconnectDetail'            => __( 'Detail', 'stagebridge' ),
			'reconnectSaved'             => __( 'Saved now', 'stagebridge' ),
			'reconnectNew'               => __( 'After reconnecting', 'stagebridge' ),
			'reconnectUnchanged'         => __( 'unchanged', 'stagebridge' ),
			'reconnectPasswordChanged'   => __( 'Database password: changed', 'stagebridge' ),
			'reconnectPasswordUnchanged' => __( 'Database password: unchanged', 'stagebridge' ),
			'reconnectDrops'             => __( 'A check that was waiting for review only looked at the old details. It is dropped and Home checks again.', 'stagebridge' ),
			'reconnectEnds'              => __( 'A plugin or theme update of this staging site is still open. If somebody is updating staging right now, wait until that has finished. Reconnecting ends the update on live. A finished backup is kept, so you can still undo the update in History.', 'stagebridge' ),
			'reconnectFields'            => array(
				'db_host'      => __( 'Database host', 'stagebridge' ),
				'db_name'      => __( 'Database name', 'stagebridge' ),
				'db_user'      => __( 'Database user', 'stagebridge' ),
				'db_password'  => __( 'Database password', 'stagebridge' ),
				'table_prefix' => __( 'Table prefix', 'stagebridge' ),
			),
		);
	}

	/**
	 * Version of a StageBridge script or style: the plugin version and a short hash of the file.
	 *
	 * Browsers and edge caches such as Cloudflare keep assets by their URL,
	 * so the URL must change whenever the file does, even within one plugin
	 * version.
	 *
	 * @param string $file Absolute path of the asset.
	 */
	public static function asset_version( string $file ): string {
		$hash = is_readable( $file ) ? hash_file( 'sha256', $file ) : false;
		return STAGEBRIDGE_VERSION . '-' . ( false === $hash ? '0' : substr( $hash, 0, 12 ) );
	}

	/**
	 * Render a screen. Refuses users missing either capability.
	 *
	 * @param string $page Screen slug.
	 */
	public function render( string $page ): void {
		Access::screen();

		echo '<div class="wrap stagebridge ' . esc_attr( ColorScheme::wrapper_class( ColorScheme::get() ) ) . '">';
		if ( self::on_staging() ) {
			( new StagingDashboard( StagingDashboard::live_url( $this->staging() ), StagingDashboard::pair_uuid( $this->staging() ) ) )->render();
		} else {
			switch ( $page ) {
				case self::PAGE_HISTORY:
					self::header( self::PAGE_HISTORY );
					$this->clearing();
					( new HistoryScreen( ( $this->recovery )() ) )->render();
					break;
				case self::PAGE_SETTINGS:
					self::header( self::PAGE_SETTINGS );
					( new SettingsScreen( $this->staging(), $this->deployments() ) )->render();
					break;
				default:
					self::header( self::PAGE_HOME );
					$this->clearing();
					( new HomeScreen( $this->staging(), $this->deployments(), null, $this->recovery ) )->render();
			}
		}
		echo '</div>';
	}

	/**
	 * A pull, push or Undo that finished while a tab cleared the cached copies of its pages, and the tab closed
	 * before all were cleared: the screen goes on with it as it opens, so live does not keep stale pages.
	 */
	private function clearing(): void {
		$job = $this->deployments()->clearing();
		if ( null === $job ) {
			return;
		}
		echo '<p class="sb-muted sb-small sb-clearing">' . esc_html__( 'Clearing the cached copies of the pages the last change touched.', 'stagebridge' ) . ' ';
		echo wp_kses( '<button type="button" class="sb-btn-link sb-small" data-stagebridge-resume="' . esc_attr( (string) $job->id ) . '" data-stagebridge-auto="1" data-stagebridge-clearing="1">' . esc_html__( 'Resume', 'stagebridge' ) . self::context( __( 'Clearing cached pages', 'stagebridge' ) ) . '</button>', Markup::allowed() );
		echo '</p>';
	}

	/**
	 * The quiet header: the name, then History and Settings.
	 *
	 * @param string $current Current screen.
	 */
	private static function header( string $current ): void {
		$links = array(
			self::PAGE_HISTORY  => __( 'History', 'stagebridge' ),
			self::PAGE_SETTINGS => __( 'Settings', 'stagebridge' ),
		);
		echo '<header class="sb-header"><a class="sb-brand" href="' . esc_url( self::url( self::PAGE_HOME ) ) . '"' . ( self::PAGE_HOME === $current ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'StageBridge', 'stagebridge' ) . '</a>';
		echo '<nav class="sb-nav" aria-label="' . esc_attr__( 'StageBridge', 'stagebridge' ) . '">';
		foreach ( $links as $page => $label ) {
			echo '<a href="' . esc_url( self::url( $page ) ) . '"' . ( $page === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav></header>';
	}

	/**
	 * Whether this site is a StageBridge staging site.
	 */
	public static function on_staging(): bool {
		// The same test as LiveEnvironment::is_staging(), without building a service.
		return defined( 'STAGEBRIDGE_STAGING' );
	}

	/**
	 * Address of a StageBridge screen.
	 *
	 * @param string                    $page Screen slug.
	 * @param array<string, int|string> $args Query arguments.
	 */
	public static function url( string $page, array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) );
	}

	/**
	 * Where the coordinator writes messages.
	 */
	public static function notice_area(): void {
		echo '<div id="stagebridge-notice" class="sb-notice-area" role="status" aria-live="polite"></div>';
	}

	/**
	 * The name of a staging site: the one it was given, or its address.
	 *
	 * @param \StageBridge\Staging\Pair $pair Pair.
	 */
	public static function pair_name( \StageBridge\Staging\Pair $pair ): string {
		return '' !== $pair->label ? $pair->label : HomeScreen::host( $pair->peer_url );
	}

	/**
	 * The notice for a staging site StageBridge cannot reach, with the way to Reconnect.
	 *
	 * Home, History and Settings show it instead of failing. A server move is the usual cause, and
	 * Reconnect repairs it without losing the baseline. With several staging sites, each one that
	 * cannot be reached gets its own notice, with its name and a link to its own Reconnect.
	 *
	 * @param string                         $problem "folder", "database", "keys", "moved" or "owner", as StagingService::problem_of() says.
	 * @param bool                           $link    Whether to link to Reconnect, which is on the Settings screen.
	 * @param \StageBridge\Staging\Pair|null $pair    The staging site, for the link to its own Reconnect.
	 * @param bool                           $named   Whether to name it, when live has several.
	 */
	public static function unreachable_notice( string $problem, bool $link = true, ?\StageBridge\Staging\Pair $pair = null, bool $named = false ): void {
		if ( 'owner' === $problem && null !== $pair ) {
			self::not_own_notice( (string) $pair->id, HomeScreen::host( $pair->peer_url ) );
			return;
		}
		$reasons = array(
			'folder'   => __( 'The staging folder is missing.', 'stagebridge' ),
			'moved'    => __( 'This site moved to another folder, and StageBridge still looks for the staging site in the old one.', 'stagebridge' ),
			'database' => __( 'The staging database cannot be reached.', 'stagebridge' ),
			'keys'     => __( 'The saved staging passwords cannot be read, because the site keys in wp-config.php changed.', 'stagebridge' ),
		);
		if ( $named && null !== $pair ) {
			/* translators: %s: name of the staging site. */
			$headline = sprintf( __( 'StageBridge cannot reach the staging site %s.', 'stagebridge' ), self::pair_name( $pair ) );
		} else {
			$headline = __( 'StageBridge cannot reach the staging site.', 'stagebridge' );
		}
		echo '<div class="notice notice-warning inline sb-unreachable" role="status"><p><strong>' . esc_html( $headline ) . '</strong> ' . esc_html( $reasons[ $problem ] ?? $reasons['database'] ) . '</p>';
		echo '<p>' . esc_html__( 'Your site may have moved to a new server. Nothing is lost: the baseline, the history and Undo stay as they are. Reconnect staging points StageBridge at the staging site again.', 'stagebridge' ) . '</p>';
		if ( $link ) {
			echo '<p><a class="sb-btn sb-btn-secondary" href="' . esc_url( self::url( self::PAGE_SETTINGS ) . '#stagebridge-reconnect' . ( null === $pair ? '' : '-' . $pair->id ) ) . '">' . esc_html__( 'Reconnect staging', 'stagebridge' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * The notice for a staging site that another live site seems to have made, with the two ways on.
	 *
	 * @param string $which Pair ID.
	 * @param string $name  Address of the staging site.
	 */
	public static function not_own_notice( string $which, string $name ): void {
		echo '<div class="notice notice-warning inline sb-unreachable" role="status"><p><strong>';
		/* translators: %s: address of the staging site. */
		echo esc_html( sprintf( __( 'The staging site %s seems to belong to another site.', 'stagebridge' ), $name ) );
		echo '</strong> ' . esc_html__( 'A copy of a site still remembers the staging site of the site it was copied from. StageBridge does not read, change or remove that staging site from here.', 'stagebridge' ) . '</p>';
		echo '<p>' . esc_html__( 'Is this site the copy? Then forget the staging site here. The staging site itself stays as it is. Did this site make it, and move since? Then say so, and everything works as before.', 'stagebridge' ) . '</p>';
		echo '<p class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-forget="' . esc_attr( $which ) . '" data-name="' . esc_attr( $name ) . '">' . esc_html__( 'Forget it here', 'stagebridge' ) . '</button> ';
		echo '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-own="' . esc_attr( $which ) . '" data-name="' . esc_attr( $name ) . '">' . esc_html__( 'This is the same site, it moved', 'stagebridge' ) . '</button></p></div>';
	}

	/**
	 * The notice for a staging site that was never finished and that another live site seems to have begun.
	 *
	 * It can only be forgotten here. Nobody's work is in it, so a site that really moved loses the clean up alone.
	 *
	 * @param \StageBridge\Kernel\Jobs\Job $job Creation or clean up.
	 */
	public static function not_own_unfinished_notice( \StageBridge\Kernel\Jobs\Job $job ): void {
		$target = (array) ( $job->scope['target'] ?? array() );
		$name   = HomeScreen::host( (string) ( $target['url'] ?? '' ) );
		echo '<div class="notice notice-warning inline sb-unreachable" role="status"><p><strong>';
		/* translators: %s: address of the staging site. */
		echo esc_html( sprintf( __( 'The unfinished staging site %s seems to belong to another site.', 'stagebridge' ), $name ) );
		echo '</strong> ' . esc_html__( 'A copy of a site still remembers what the site it was copied from was making. StageBridge does not continue it or clean it up from here. You can only forget it.', 'stagebridge' ) . '</p>';
		/* translators: 1: folder, 2: start of the table names, 3: database name. */
		echo '<p>' . esc_html( sprintf( __( 'If this site made it, and no other site uses it, you can delete what is left by hand: the folder %1$s, and the tables whose names start with %2$s in the database %3$s.', 'stagebridge' ), (string) ( $target['root'] ?? '' ), (string) ( $target['prefix'] ?? '' ), (string) ( $target['db_name'] ?? '' ) ) ) . '</p>';
		echo '<p class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-forget="' . esc_attr( 'jobs/' . $job->id ) . '" data-name="' . esc_attr( $name ) . '">' . esc_html__( 'Forget it here', 'stagebridge' ) . '</button></p></div>';
	}

	/**
	 * Where a running job shows how far it is. admin.js fills it.
	 *
	 * The bridge form sits between the two site cards on Home: its line
	 * fills from the site the changes come from toward the other one, with
	 * the percentage large under it, and its steps in progress_steps(). The
	 * card form is used everywhere else and holds its steps itself. A real
	 * progress element, hidden from sight, carries the value for screen
	 * readers; the drawn line is decoration.
	 *
	 * @param bool   $hidden Whether it starts hidden.
	 * @param string $form   "bridge" or "card".
	 * @param string $flow   Direction the line fills: "left" or "right".
	 */
	public static function progress_area( bool $hidden = true, string $form = 'card', string $flow = 'right' ): void {
		$bridge = 'bridge' === $form;
		echo '<div id="stagebridge-progress" class="sb-progress sb-progress-' . ( $bridge ? 'bridge' : 'card' ) . '" data-flow="' . esc_attr( 'left' === $flow ? 'left' : 'right' ) . '"' . ( $hidden ? ' hidden' : '' ) . '>';
		$track  = '<div class="sb-progress-track" aria-hidden="true">';
		$track .= $bridge ? '<svg class="sb-progress-line" width="176" height="20" viewBox="0 0 176 20" focusable="false"><path d="M10 10h156"/><path class="sb-progress-head-left" d="M12 4l-8 6l8 6"/><path class="sb-progress-head-right" d="M164 4l8 6l-8 6"/></svg>' : '';
		$track .= '<span class="sb-progress-fill"></span><span class="sb-progress-runner"></span></div>';
		$now    = '<span class="sb-progress-now"><span class="sb-progress-step"></span> <span class="sb-muted sb-progress-detail"></span></span>';
		$value  = '<strong class="sb-progress-percent" aria-hidden="true"></strong>';
		$toggle = '<button type="button" class="sb-btn-link sb-small sb-progress-toggle" aria-expanded="false" aria-controls="stagebridge-progress-steps" hidden>' . esc_html__( 'Show steps', 'stagebridge' ) . '</button>';
		$eta    = '<span class="sb-muted sb-small sb-progress-eta"></span>';
		$keep   = '<span class="sb-muted sb-small sb-progress-keep"></span>';
		if ( $bridge ) {
			echo wp_kses( $track . $value . $now . $eta . $toggle . $keep, Markup::allowed() );
		} else {
			echo wp_kses( '<div class="sb-progress-headline">' . $now . $value . '</div>' . $track . '<div class="sb-progress-foot">' . $eta . $toggle . '</div>' . $keep, Markup::allowed() );
			self::progress_steps();
		}
		echo '<label class="screen-reader-text" for="stagebridge-progress-bar">' . esc_html__( 'Job progress', 'stagebridge' ) . '</label><progress id="stagebridge-progress-bar" class="screen-reader-text" max="100"></progress>';
		// The text always holds the number the line shows and is hidden from assistive technology. The status below is the
		// announcer: admin.js writes it only when the step changes, at each tenth and at the end.
		echo '<span class="stagebridge-progress-text screen-reader-text" aria-hidden="true"></span><span class="stagebridge-progress-announce screen-reader-text" role="status" aria-live="polite"></span></div>';
	}

	/**
	 * The list of a running job's steps, folded until asked for. admin.js fills it.
	 */
	public static function progress_steps(): void {
		echo '<ol id="stagebridge-progress-steps" class="sb-progress-steps" aria-label="' . esc_attr__( 'Steps', 'stagebridge' ) . '" hidden></ol>';
	}

	/**
	 * "Delete the files of this staging site", escaped, or empty unless the last removal stopped
	 * because the staging database cannot be reached. admin.js asks once more before it starts.
	 *
	 * @param StagingService $staging    Staging service.
	 * @param Job|null       $stopped    Removal that stopped.
	 * @param string         $name       Name of the staging site.
	 * @param string         $return_url Where the person lands afterwards, an address of this site's admin, or empty for Home.
	 */
	public static function delete_files_button( StagingService $staging, ?Job $stopped, string $name, string $return_url = '' ): string {
		if ( null === $stopped || ! $staging->can_delete_files( $stopped ) ) {
			return '';
		}
		return '<button type="button" class="sb-btn sb-btn-danger-quiet" data-stagebridge-delete-files="' . esc_attr( (string) $stopped->id ) . '"' . ( '' === $return_url ? '' : ' data-return="' . esc_url( $return_url ) . '"' ) . '>' . esc_html__( 'Delete the files of this staging site', 'stagebridge' ) . self::context( $name ) . '</button>';
	}

	/**
	 * Words only screen readers hear, naming what a repeated button acts on.
	 *
	 * @param string $what Name of the thing the button acts on.
	 */
	public static function context( string $what ): string {
		return '' === $what ? '' : '<span class="screen-reader-text">: ' . esc_html( $what ) . '</span>';
	}

	/**
	 * Whether a pull, push or other job ran in the background, as History and Home say it, or empty when it never did.
	 *
	 * Read from what the job noted when it ended: how many steps ran in the background, and where its last one ran.
	 *
	 * @param Job $job Job.
	 */
	public static function background_text( Job $job ): string {
		$steps = $job->metrics[ BackgroundJobs::METRIC_STEPS ] ?? 0;
		if ( ! is_numeric( $steps ) || (int) $steps < 1 ) {
			return '';
		}
		if ( 'background' === ( $job->metrics[ BackgroundJobs::METRIC_ENDED_BY ] ?? '' ) ) {
			return __( 'Ran in the background', 'stagebridge' );
		}
		return __( 'Ran partly in the background', 'stagebridge' );
	}

	/**
	 * Local date and time.
	 *
	 * @param int $time Unix time.
	 */
	public static function date( int $time ): string {
		return $time > 0 ? (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $time ) : '';
	}

	/**
	 * Translated names of the steps jobs go through, keyed by phase.
	 *
	 * @return array<string, string>
	 */
	public static function phases(): array {
		return array(
			'preflight' => __( 'Checking the server', 'stagebridge' ),
			'files'     => __( 'Copying files', 'stagebridge' ),
			'database'  => __( 'Copying the database', 'stagebridge' ),
			'configure' => __( 'Switching on privacy and safety', 'stagebridge' ),
			'pair'      => __( 'Connecting the sites', 'stagebridge' ),
			'seed'      => __( 'Remembering how both sites look now', 'stagebridge' ),
			'verify'    => __( 'Checking everything arrived', 'stagebridge' ),
			'plan'      => __( 'Looking for changes', 'stagebridge' ),
			'review'    => __( 'Waiting for you', 'stagebridge' ),
			'start'     => __( 'Starting', 'stagebridge' ),
			'apply'     => __( 'Copying changes', 'stagebridge' ),
			'safety'    => __( 'Saving a safety copy', 'stagebridge' ),
			'swap'      => __( 'Switching to the restored tables', 'stagebridge' ),
			'changes'   => __( 'Looking for changes', 'stagebridge' ),
			'keys'      => __( 'Switching to the restored tables', 'stagebridge' ),
			'finish'    => __( 'Finishing', 'stagebridge' ),
			'done'      => __( 'Done', 'stagebridge' ),
		);
	}

	/**
	 * Translated topology.
	 *
	 * @param string $topology Topology code.
	 */
	public static function topology( string $topology ): string {
		$names = array(
			'subfolder-database' => __( 'Subfolder, own database', 'stagebridge' ),
			'subfolder-prefix'   => __( 'Subfolder, same database with its own tables', 'stagebridge' ),
			'subdomain-database' => __( 'Subdomain, own database', 'stagebridge' ),
			'subdomain-prefix'   => __( 'Subdomain, same database with its own tables', 'stagebridge' ),
		);
		return $names[ $topology ] ?? $topology;
	}

	/**
	 * What a sync job does, in the words of the live site.
	 *
	 * A push copies staging to live, which live calls pulling from staging.
	 *
	 * @param Job $job Job.
	 */
	public static function direction( Job $job ): string {
		if ( DeploymentService::PACKAGE_INSTALL === $job->job_type ) {
			return __( 'Install on staging', 'stagebridge' );
		}
		return self::direction_name( $job->direction );
	}

	/**
	 * What a direction does, in the words of the live site.
	 *
	 * @param string $direction Push or pull.
	 */
	public static function direction_name( string $direction ): string {
		return SyncKernel::DIRECTION_PUSH === $direction
			? __( 'Pull from staging', 'stagebridge' )
			: __( 'Push to staging', 'stagebridge' );
	}

	/**
	 * Review footer in the person's chosen direction.
	 *
	 * @param bool $pull  Whether staging is being pulled into live.
	 * @param int  $count Notes.
	 */
	public static function review_notes( bool $pull, int $count ): string {
		/* translators: %s: number of notes. */
		$format = $pull ? _n( '%s note about this pull', '%s notes about this pull', $count, 'stagebridge' ) : _n( '%s note about this push', '%s notes about this push', $count, 'stagebridge' );
		return sprintf( $format, number_format_i18n( $count ) );
	}

	/**
	 * Undo confirmation, with the right plural.
	 *
	 * @param int $count Selected items.
	 */
	public static function confirm_undo( int $count ): string {
		/* translators: %s: number of items. */
		return sprintf( _n( 'Put %s item back the way it was? A safety copy of how it is now is kept first.', 'Put %s items back the way they were? A safety copy of how they are now is kept first.', $count, 'stagebridge' ), number_format_i18n( $count ) );
	}

	/**
	 * What a finished sync did, for History and the recent list.
	 *
	 * @param string $direction Push or pull.
	 * @param int    $count     Items changed, or a negative number when unknown.
	 */
	public static function done_title( string $direction, int $count = -1 ): string {
		if ( 0 === $count ) {
			return SyncKernel::DIRECTION_PUSH === $direction ? __( 'Nothing was pulled from staging.', 'stagebridge' ) : __( 'Nothing was pushed to staging.', 'stagebridge' );
		}
		if ( $count < 0 ) {
			return SyncKernel::DIRECTION_PUSH === $direction ? __( 'Pulled changes from staging', 'stagebridge' ) : __( 'Pushed changes to staging', 'stagebridge' );
		}
		return SyncKernel::DIRECTION_PUSH === $direction
			/* translators: %s: number of changes. */
			? sprintf( _n( 'Pulled %s change from staging', 'Pulled %s changes from staging', $count, 'stagebridge' ), number_format_i18n( $count ) )
			/* translators: %s: number of changes. */
			: sprintf( _n( 'Pushed %s change to staging', 'Pushed %s changes to staging', $count, 'stagebridge' ), number_format_i18n( $count ) );
	}

	/**
	 * How History names an update installed on staging: "Update installed on staging: astra-pro 4.2".
	 *
	 * @param Job $job A package_install job.
	 */
	public static function install_title( Job $job ): string {
		return trim(
			sprintf(
				/* translators: 1: plugin or theme name, 2: its version. */
				__( 'Update installed on staging: %1$s %2$s', 'stagebridge' ),
				self::package_name( $job ),
				(string) ( $job->scope['version'] ?? '' )
			)
		);
	}

	/**
	 * How History names an update staging's own updater made: "Updated on staging: Astra Pro 4.2 to 4.3".
	 *
	 * @param Job $job A staging_update job.
	 */
	public static function staging_update_title( Job $job ): string {
		$name = self::package_name( $job );
		$old  = (string) ( $job->scope['old'] ?? '' );
		$new  = (string) ( $job->scope['version'] ?? '' );
		if ( JobStatus::FAILED === $job->status ) {
			/* translators: %s: plugin or theme name. */
			return sprintf( __( 'Update of %s did not finish on staging', 'stagebridge' ), $name );
		}
		if ( '' === $new ) {
			/* translators: 1: plugin or theme name, 2: its old version. */
			return trim( sprintf( __( 'Updated on staging: %1$s %2$s', 'stagebridge' ), $name, $old ) );
		}
		/* translators: 1: plugin or theme name, 2: old version, 3: new version. */
		return sprintf( __( 'Updated on staging: %1$s %2$s to %3$s', 'stagebridge' ), $name, $old, $new );
	}

	/**
	 * The display name of the package an install job brings, or its folder name when the header gave none.
	 *
	 * @param Job $job A package_install job.
	 */
	public static function package_name( Job $job ): string {
		$name = trim( (string) ( $job->scope['name'] ?? '' ) );
		return '' !== $name ? $name : (string) ( $job->scope['slug'] ?? '' );
	}

	/**
	 * A finished pull or push that only recorded Keep choices: "Pull from staging recorded 3 choices and changed nothing."
	 *
	 * @param string $direction Push (staging to live) or pull.
	 * @param int    $count     Choices recorded.
	 */
	public static function choices_title( string $direction, int $count ): string {
		return SyncKernel::DIRECTION_PUSH === $direction
			/* translators: %s: number of choices. */
			? sprintf( _n( 'Pull from staging recorded %s choice and changed nothing.', 'Pull from staging recorded %s choices and changed nothing.', $count, 'stagebridge' ), number_format_i18n( $count ) )
			/* translators: %s: number of choices. */
			: sprintf( _n( 'Push to staging recorded %s choice and changed nothing.', 'Push to staging recorded %s choices and changed nothing.', $count, 'stagebridge' ), number_format_i18n( $count ) );
	}

	/**
	 * A finished pull or push named by what it copied: "Home and About pulled from staging".
	 *
	 * Falls back to the count when no name is known.
	 *
	 * @param string                                $direction Push (staging to live) or pull.
	 * @param array{names: list<string>, more: int} $copied    Names and how many more, from DeploymentService::real_changes().
	 * @param int                                   $count     Changes copied.
	 */
	public static function copied_title( string $direction, array $copied, int $count ): string {
		$names = $copied['names'];
		$more  = $copied['more'];
		if ( array() === $names ) {
			return self::done_title( $direction, $count );
		}
		if ( 0 === $more ) {
			$what = 1 === count( $names )
				? $names[0]
				/* translators: 1: the first thing, 2: the second thing. */
				: sprintf( __( '%1$s and %2$s', 'stagebridge' ), $names[0], $names[1] );
		} else {
			$what = sprintf(
				/* translators: 1: names separated by commas, 2: how many more things. */
				_n( '%1$s and %2$s more', '%1$s and %2$s more', $more, 'stagebridge' ),
				implode( __( ', ', 'stagebridge' ), $names ),
				number_format_i18n( $more )
			);
		}
		return SyncKernel::DIRECTION_PUSH === $direction
			/* translators: %s: what was copied, such as "Home and About". */
			? sprintf( __( '%s pulled from staging', 'stagebridge' ), $what )
			/* translators: %s: what was copied, such as "Home and About". */
			: sprintf( __( '%s pushed to staging', 'stagebridge' ), $what );
	}

	/**
	 * Explain items which could not be applied.
	 *
	 * @param string             $direction Deployment direction.
	 * @param array<string, int> $counts    Failures and conflict types.
	 */
	public static function unapplied_text( string $direction, array $counts ): string {
		// Every kind of conflict reads the same to a person, so they are counted in one sentence.
		$merged = array();
		foreach ( $counts as $reason => $count ) {
			$key            = in_array( $reason, array( 'failed', 'source_changed_after_review', 'destination_changed_after_review' ), true ) ? $reason : 'conflict';
			$merged[ $key ] = ( $merged[ $key ] ?? 0 ) + (int) $count;
		}
		$parts = array();
		foreach ( $merged as $reason => $count ) {
			if ( 'failed' === $reason ) {
				/* translators: %s: number of changes. */
				$format = _n( '%s change failed.', '%s changes failed.', $count, 'stagebridge' );
			} elseif ( 'source_changed_after_review' === $reason || 'destination_changed_after_review' === $reason ) {
				$staging = ( 'push' === $direction ) === ( 'source_changed_after_review' === $reason );
				/* translators: %s: number of changes. */
				$format = $staging ? _n( '%s change was not applied because staging changed after the check.', '%s changes were not applied because staging changed after the check.', $count, 'stagebridge' ) : _n( '%s change was not applied because live changed after the check.', '%s changes were not applied because live changed after the check.', $count, 'stagebridge' );
			} else {
				/* translators: %s: number of changes. */
				$format = _n( '%s change was not applied because it has a conflict.', '%s changes were not applied because they have conflicts.', $count, 'stagebridge' );
			}
			$parts[] = sprintf( $format, number_format_i18n( $count ) );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Translated job status.
	 *
	 * @param Job $job Job.
	 */
	public static function status( Job $job ): string {
		$names = array(
			JobStatus::PLANNING  => __( 'Looking for changes', 'stagebridge' ),
			JobStatus::REVIEW    => __( 'Waiting for you', 'stagebridge' ),
			JobStatus::READY     => __( 'Approved, not started', 'stagebridge' ),
			JobStatus::RUNNING   => __( 'Running or paused', 'stagebridge' ),
			JobStatus::COMPLETED => __( 'Done', 'stagebridge' ),
			JobStatus::PARTIAL   => __( 'Done with problems', 'stagebridge' ),
			JobStatus::FAILED    => __( 'Stopped', 'stagebridge' ),
			JobStatus::CANCELLED => __( 'Cancelled', 'stagebridge' ),
		);
		return $names[ $job->status ] ?? $job->status;
	}

	/**
	 * Translated kind of an item, from its type and, for files, its location.
	 *
	 * @param string $type    Resource type.
	 * @param string $key     Local key, a path for files or packages.
	 * @param string $subtype Post type of a post, when known.
	 */
	public static function type( string $type, string $key = '', string $subtype = '' ): string {
		if ( 'woocommerce_product' === $type ) {
			return __( 'Product', 'stagebridge' );
		}
		if ( 'file' === $type ) {
			return self::file_kind( $key );
		}
		if ( 'package' === $type ) {
			if ( 0 === strpos( $key, 'themes/' ) ) {
				return __( 'Theme', 'stagebridge' );
			}
			return 0 === strpos( $key, 'mu-plugins' ) ? __( 'Must use plugins', 'stagebridge' ) : __( 'Plugin', 'stagebridge' );
		}
		if ( 'post' === $type && '' !== $subtype ) {
			$object = get_post_type_object( $subtype );
			if ( null !== $object && isset( $object->labels->singular_name ) && '' !== (string) $object->labels->singular_name ) {
				return (string) $object->labels->singular_name;
			}
		}
		$names = array(
			'post'                       => __( 'Post or page', 'stagebridge' ),
			'term'                       => __( 'Category or tag', 'stagebridge' ),
			'attachment'                 => __( 'Media', 'stagebridge' ),
			'menu'                       => __( 'Menu', 'stagebridge' ),
			'menu_item'                  => __( 'Menu link', 'stagebridge' ),
			'option'                     => __( 'Setting', 'stagebridge' ),
			'plugin_setting'             => __( 'Plugin setting', 'stagebridge' ),
			'plugin_state'               => __( 'Plugin', 'stagebridge' ),
			'theme_state'                => __( 'Theme', 'stagebridge' ),
			'elementor_document'         => __( 'Elementor design', 'stagebridge' ),
			'elementor_template'         => __( 'Elementor template', 'stagebridge' ),
			'elementor_kit'              => __( 'Elementor site style', 'stagebridge' ),
			'astra_post_settings'        => __( 'Astra page settings', 'stagebridge' ),
			'yoast_post_seo'             => __( 'Yoast SEO fields', 'stagebridge' ),
			'rankmath_post_seo'          => __( 'Rank Math SEO fields', 'stagebridge' ),
			'wpcode_snippet'             => __( 'WPCode snippet', 'stagebridge' ),
			'content_control_rule'       => __( 'Content Control rule', 'stagebridge' ),
			'contact_form_7_form'        => __( 'Contact Form 7 form', 'stagebridge' ),
			'wpforms_form'               => __( 'WPForms form', 'stagebridge' ),
			'acf_field_group'            => __( 'ACF field group', 'stagebridge' ),
			'event_venue'                => __( 'Event venue', 'stagebridge' ),
			'event_organizer'            => __( 'Event organizer', 'stagebridge' ),
			'acf_values'                 => __( 'ACF field values', 'stagebridge' ),
			'woocommerce_attribute'      => __( 'Product attribute', 'stagebridge' ),
			'woocommerce_attribute_term' => __( 'Product attribute value', 'stagebridge' ),
			'woocommerce_variation'      => __( 'Product variation', 'stagebridge' ),
		);
		return $names[ $type ] ?? $type;
	}

	/**
	 * Kind of a file from where it lives.
	 *
	 * @param string $path Path relative to wp-content.
	 */
	public static function file_kind( string $path ): string {
		$path = ltrim( str_replace( '\\', '/', $path ), '/' );
		if ( 0 === strpos( $path, 'uploads/' ) ) {
			return __( 'Media file', 'stagebridge' );
		}
		if ( 0 === strpos( $path, 'plugins/' ) || 0 === strpos( $path, 'mu-plugins/' ) ) {
			return __( 'Plugin file', 'stagebridge' );
		}
		if ( 0 === strpos( $path, 'themes/' ) ) {
			return __( 'Theme file', 'stagebridge' );
		}
		return __( 'File', 'stagebridge' );
	}

	/**
	 * Translated status of a review item.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public static function item_status( array $item ): string {
		if ( '' !== $item['error'] ) {
			return __( 'Failed', 'stagebridge' );
		}
		$names = array(
			'pending'   => __( 'Planned', 'stagebridge' ),
			'applying'  => __( 'In progress', 'stagebridge' ),
			'committed' => __( 'Done', 'stagebridge' ),
			'conflict'  => __( 'Undecided', 'stagebridge' ),
			'skipped'   => __( 'Skipped', 'stagebridge' ),
			'failed'    => __( 'Failed', 'stagebridge' ),
		);
		return $names[ (string) $item['status'] ] ?? (string) $item['status'];
	}

	/**
	 * Staging service.
	 */
	private function staging(): StagingService {
		return ( $this->staging )();
	}

	/**
	 * Deployment service.
	 */
	private function deployments(): DeploymentService {
		return ( $this->deployments )();
	}
}
