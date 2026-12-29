<?php
/**
 * Settings screen.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Database\TableSpace;
use StageBridge\Deploy\BackgroundCheck;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\IgnoredSelfChanges;
use StageBridge\Deploy\SyncScope;
use StageBridge\Files\Packages;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Staging\Configure\CacheTesting;
use StageBridge\Staging\Pair;
use StageBridge\Staging\StagingInstalledPackages;
use StageBridge\Staging\StagingService;

defined( 'ABSPATH' ) || exit;

/**
 * Two short groups: what pulls and pushes copy, and the staging site. How
 * long undo and backups are kept sits below them.
 */
final class SettingsScreen {

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Deployment service, for the pull Home prepared. Null when not given.
	 *
	 * @var DeploymentService|null
	 */
	private $deployments;

	/**
	 * Constructor.
	 *
	 * @param StagingService         $staging     Staging service.
	 * @param DeploymentService|null $deployments Deployment service.
	 */
	public function __construct( StagingService $staging, ?DeploymentService $deployments = null ) {
		$this->staging     = $staging;
		$this->deployments = $deployments;
	}

	/**
	 * Render the settings.
	 */
	public function render(): void {
		echo '<div class="sb-page">';
		echo '<div class="sb-page-head"><h1 class="sb-page-title">' . esc_html__( 'Settings', 'stagebridge' ) . '</h1></div>';
		Admin::notice_area();
		Admin::progress_area();

		$this->scope();
		$this->background_check();
		$this->appearance();
		$this->staging_sites();
		$this->ignored_changes();
		$this->retention();

		echo '<p class="sb-muted sb-small">' . esc_html__( 'Passwords, wp-config.php, user accounts and WordPress itself are never copied.', 'stagebridge' ) . '</p>';
		echo '</div>';
	}

	/** Render the current person's choice, saved as soon as it changes. */
	private function appearance(): void {
		$choices = array(
			'system' => __( 'Follow the system', 'stagebridge' ),
			'light'  => __( 'Light', 'stagebridge' ),
			'dark'   => __( 'Dark', 'stagebridge' ),
		);
		echo '<section class="sb-section"><form id="stagebridge-appearance-form"><fieldset><legend class="sb-section-label">' . esc_html__( 'Appearance', 'stagebridge' ) . '</legend>';
		foreach ( $choices as $value => $label ) {
			echo '<label class="sb-choice"><input type="radio" name="color_scheme" value="' . esc_attr( $value ) . '"' . checked( ColorScheme::get(), $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset></form></section>';
	}

	/**
	 * Which parts of the site every pull and push copies.
	 */
	private function scope(): void {
		$chosen = SyncScope::get();
		$help   = array(
			'content'  => __( 'Posts, pages, products and other content, with their categories, menus and Elementor designs.', 'stagebridge' ),
			'media'    => __( 'The media library entries.', 'stagebridge' ),
			'settings' => __( 'Selected site settings and the Elementor site style: colors and fonts.', 'stagebridge' ),
			'files'    => __( 'Uploaded files, and plugins and themes with their settings and whether they are switched on.', 'stagebridge' ),
		);
		$names  = array(
			'content'  => __( 'Content', 'stagebridge' ),
			'media'    => __( 'Media', 'stagebridge' ),
			'settings' => __( 'Site settings and design', 'stagebridge' ),
			'files'    => __( 'Files', 'stagebridge' ),
		);

		echo '<section class="sb-section" aria-labelledby="sb-scope-title">';
		echo '<form id="stagebridge-settings-form" novalidate><fieldset><legend id="sb-scope-title" class="sb-section-label">' . esc_html__( 'What pulls and pushes copy', 'stagebridge' ) . '</legend>';
		foreach ( array_keys( DeploymentService::scopes() ) as $group ) {
			$id = 'stagebridge-scope-' . $group;
			echo '<div class="sb-row"><div class="sb-row-text"><label for="' . esc_attr( $id ) . '">' . esc_html( $names[ $group ] ?? $group ) . '</label>';
			echo '<p class="sb-muted sb-small">' . esc_html( $help[ $group ] ?? '' ) . '</p></div>';
			echo '<input type="checkbox" class="sb-switch" role="switch" id="' . esc_attr( $id ) . '" name="scope[]" value="' . esc_attr( $group ) . '"' . checked( in_array( $group, $chosen, true ), true, false ) . '></div>';
		}
		echo '</fieldset></form></section>';
	}

	/**
	 * The switch for the background check.
	 */
	private function background_check(): void {
		echo '<section class="sb-section" aria-labelledby="sb-background-title"><h2 id="sb-background-title" class="sb-section-label">' . esc_html__( 'Looking for changes', 'stagebridge' ) . '</h2>';
		echo '<form id="stagebridge-background-form" novalidate><div class="sb-row"><div class="sb-row-text"><label for="stagebridge-background-check">' . esc_html__( 'Check for changes in the background', 'stagebridge' ) . '</label>';
		echo '<p class="sb-muted sb-small">' . esc_html__( 'Every five minutes, while Home has been opened in the last 7 days, WordPress looks at staging and prepares the pull so Home shows it at once. It only looks: nothing is changed on live until you review and approve.', 'stagebridge' ) . '</p>';
		$health = BackgroundCheck::health();
		// Without a staging site nothing is scheduled, which is no problem.
		$note = 'unscheduled' === $health ? '' : BackgroundCheck::problem_note( $health );
		if ( '' !== $note ) {
			echo '<p class="sb-small" role="status">' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
		echo '<input type="checkbox" class="sb-switch" role="switch" id="stagebridge-background-check" name="background_check" value="1"' . checked( BackgroundCheck::enabled(), true, false ) . '></div></form></section>';
	}

	/**
	 * The staging site: address, setup, protections, and removing it.
	 */
	private function staging_sites(): void {
		$pairs = array();
		foreach ( $this->staging->pairs() as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host ) {
				$pairs[] = $pair;
			}
		}

		// Named when live has several finished staging sites, as Home counts them: one still being made does not count.
		$several = count(
			array_filter(
				$pairs,
				static function ( Pair $pair ): bool {
					return Pair::STATUS_ACTIVE === $pair->status;
				}
			)
		) > 1;
		echo '<section class="sb-section" aria-labelledby="sb-staging-settings-title"><h2 id="sb-staging-settings-title" class="sb-section-label">' . esc_html( $several ? __( 'Staging sites', 'stagebridge' ) : __( 'Staging site', 'stagebridge' ) ) . '</h2>';
		if ( array() === $pairs ) {
			echo '<div class="sb-row"><div class="sb-row-text">' . esc_html__( 'There is no staging site yet.', 'stagebridge' ) . '</div><a class="sb-btn sb-btn-secondary" href="' . esc_url( Admin::url( Admin::PAGE_HOME ) ) . '">' . esc_html__( 'Create staging', 'stagebridge' ) . '</a></div>';
		}
		// Back from a successful Reconnect.
		if ( isset( $_GET['reconnected'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message to show.
			if ( isset( $_GET['link'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a message to show.
				echo '<div class="notice notice-warning inline" role="alert"><p>' . esc_html__( 'Staging is reconnected, but its new secret key did not reach it. Until it does, live refuses plugin and theme updates made on staging. Press Reconnect staging once more.', 'stagebridge' ) . '</p></div>';
			} else {
				echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'Staging is reconnected. Home checks for changes again now.', 'stagebridge' ) . '</p></div>';
			}
		}
		foreach ( $pairs as $pair ) {
			$name    = Admin::pair_name( $pair );
			$problem = $this->staging->problem_of( $pair );
			if ( $several ) {
				// Each staging site under its own name, so its rows and its Reconnect are told apart.
				echo '<h3 class="sb-subsection-title" id="sb-staging-' . esc_attr( (string) $pair->id ) . '">' . esc_html( $name ) . '</h3>';
			}
			if ( null !== $problem ) {
				Admin::unreachable_notice( $problem, false, $pair, $several );
			}
			echo '<div class="sb-row"><div class="sb-row-text">' . esc_html__( 'Address', 'stagebridge' ) . '<p class="sb-muted sb-small"><a href="' . esc_url( $pair->peer_url ) . '">' . esc_html( HomeScreen::host( $pair->peer_url ) ) . '</a></p></div></div>';
			echo '<div class="sb-row"><div class="sb-row-text">' . esc_html__( 'Setup', 'stagebridge' ) . '<p class="sb-muted sb-small">' . esc_html( Admin::topology( $pair->topology ) ) . '</p></div></div>';
			echo '<div class="sb-row"><div class="sb-row-text">' . esc_html__( 'Private, hidden from search engines, emails held and payment calls blocked', 'stagebridge' ) . '<p class="sb-muted sb-small">' . esc_html__( 'Always on', 'stagebridge' ) . '</p></div><span class="sb-ok"><span aria-hidden="true">&#10003;</span><span class="screen-reader-text">' . esc_html__( 'On', 'stagebridge' ) . '</span></span></div>';
			$this->cache_testing( $pair, $name, null === $problem );
			if ( 'owner' === $problem ) {
				// The notice above asks. Reconnect is for a site that moved together with its database: it asks the same question.
				$this->reconnect( $pair, false );
				continue;
			}
			$this->reconnect( $pair, null !== $problem );
			if ( $this->staging->removal_blocks( $pair->id ) ) {
				echo '<p>' . esc_html__( 'Removal is unfinished. Retry removing staging before starting another check.', 'stagebridge' ) . '</p>';
				$forget = Admin::delete_files_button( $this->staging, $this->staging->stopped_removal( $pair->id ), $name );
				if ( '' !== $forget ) {
					echo wp_kses( '<div class="sb-row"><div class="sb-row-text">' . esc_html__( 'The staging database cannot be reached', 'stagebridge' ) . '<p class="sb-muted sb-small">' . esc_html__( 'When it is gone for good, StageBridge can still delete the files of this staging site. It then no longer appears in StageBridge.', 'stagebridge' ) . '</p></div>' . $forget . '</div>', Markup::allowed() );
				}
			}
			echo '<div class="sb-row"><div class="sb-row-text">' . esc_html__( 'Remove staging', 'stagebridge' ) . '<p class="sb-muted sb-small">' . esc_html__( 'Deletes the staging copy. Its pulls and pushes can then no longer be undone. Your live site is not touched.', 'stagebridge' ) . '</p></div>';
			$unpulled = null === $problem ? $this->unpulled( $pair ) : null;
			echo wp_kses( '<button type="button" class="sb-btn sb-btn-danger-quiet" data-stagebridge-remove="' . esc_attr( (string) $pair->id ) . '" data-name="' . esc_attr( $name ) . '"' . ( null === $unpulled ? '' : ' data-unpulled="' . esc_attr( (string) $unpulled ) . '"' ) . '>' . esc_html__( 'Remove', 'stagebridge' ) . Admin::context( $name ) . '</button></div>', Markup::allowed() );
		}
		/**
		 * At the end of the staging sites section, for example a link to a screen that lists them. Called by
		 * reference so a list of one staging site still arrives as a list.
		 *
		 * @param Pair[] $pairs Staging sites of this live site.
		 */
		do_action_ref_array( 'stagebridge_settings_staging_sites', array( $pairs ) );
		echo '</section>';
	}

	/**
	 * The switch that lets page caching be tested on a staging site, and why it is off.
	 *
	 * @param Pair   $pair      Live pair.
	 * @param string $name      Name of the staging site.
	 * @param bool   $reachable Whether staging can be reached.
	 */
	private function cache_testing( Pair $pair, string $name, bool $reachable ): void {
		$id     = 'stagebridge-cache-testing-' . $pair->id;
		$on     = CacheTesting::is_on( $pair );
		$locked = CacheTesting::has_password( $pair );
		echo '<div class="sb-row"><div class="sb-row-text"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Allow cache testing on staging', 'stagebridge' ) . '</label>';
		echo '<p class="sb-muted sb-small" id="' . esc_attr( $id ) . '-help">' . esc_html__( 'Page caching and scheduled tasks (WP-Cron) are off on staging, so you always see your latest edit and no plugin does its live work twice. Switch this on to try a cache plugin there. Both then run on staging, and scheduled tasks of every plugin run too. Emails stay held and payment calls stay blocked. Switch it off when you are done.', 'stagebridge' ) . '</p>';
		if ( $locked ) {
			echo '<p class="sb-small">' . esc_html__( 'Not available while staging has a password: a cached page would be shown without asking for it.', 'stagebridge' ) . '</p>';
		}
		echo '</div><input type="checkbox" class="sb-switch stagebridge-cache-testing" role="switch" id="' . esc_attr( $id ) . '" data-pair="' . esc_attr( (string) $pair->id ) . '" data-name="' . esc_attr( $name ) . '" aria-describedby="' . esc_attr( $id ) . '-help"' . checked( $on, true, false ) . disabled( ( $locked || ! $reachable ) && ! $on, true, false ) . '></div>';
	}

	/**
	 * Reconnect staging: for a site that moved to another server. Opens by itself when staging cannot be reached.
	 *
	 * The page only holds the empty form. admin.js makes the calls: check, then reconnect. A password is
	 * never filled in or echoed, and the stored folder is the only thing prefilled. Every ID ends with the
	 * pair ID, so each staging site's button opens and fills its own form.
	 *
	 * @param Pair $pair   Live pair.
	 * @param bool $broken Whether staging cannot be reached.
	 */
	private function reconnect( Pair $pair, bool $broken ): void {
		$root = (string) ( $pair->security_meta['target']['root'] ?? '' );
		$id   = (string) $pair->id;
		echo '<div class="sb-row" id="stagebridge-reconnect-' . esc_attr( $id ) . '"><div class="sb-row-text">' . esc_html__( 'Reconnect staging', 'stagebridge' ) . '<p class="sb-muted sb-small">' . esc_html__( 'Use this when your site moved to a new server and StageBridge cannot reach staging any more. Nothing is copied: StageBridge finds the staging site again and saves its new location. It also gives both sites a new secret key and ends plugin and theme updates of staging that are still open, so use it too when such an update keeps pull and push waiting.', 'stagebridge' ) . '</p></div>';
		echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-reconnect-open="' . esc_attr( (string) $pair->id ) . '" aria-controls="stagebridge-reconnect-form-' . esc_attr( $id ) . '" aria-expanded="' . ( $broken ? 'true' : 'false' ) . '">' . esc_html__( 'Reconnect staging', 'stagebridge' ) . '</button>', Markup::allowed() );
		echo '</div>';
		echo '<form id="stagebridge-reconnect-form-' . esc_attr( $id ) . '" class="sb-form sb-reconnect" data-pair="' . esc_attr( (string) $pair->id ) . '" data-name="' . esc_attr( HomeScreen::host( $pair->peer_url ) ) . '" novalidate autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other"' . ( $broken ? '' : ' hidden' ) . '>';
		echo '<div class="sb-field"><label class="sb-field-label" for="stagebridge-reconnect-path-' . esc_attr( $id ) . '">' . esc_html__( 'Staging folder', 'stagebridge' ) . '</label>';
		echo '<input class="sb-input sb-reconnect-path" type="text" id="stagebridge-reconnect-path-' . esc_attr( $id ) . '" name="reconnect_path" value="' . esc_attr( $root ) . '" data-default="' . esc_attr( $root ) . '" autocomplete="off" spellcheck="false" aria-describedby="stagebridge-reconnect-path-help-' . esc_attr( $id ) . '">';
		echo '<p class="sb-muted sb-small" id="stagebridge-reconnect-path-help-' . esc_attr( $id ) . '">' . esc_html__( 'The folder of the staging site on this server. StageBridge uses the saved folder unless you change it here.', 'stagebridge' ) . '</p></div>';
		echo '<div id="stagebridge-reconnect-fields-' . esc_attr( $id ) . '" class="sb-reconnect-fields"></div>';
		echo '<div id="stagebridge-reconnect-result-' . esc_attr( $id ) . '" class="sb-reconnect-result" role="status" aria-live="polite"></div>';
		echo '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary" id="stagebridge-reconnect-check-' . esc_attr( $id ) . '" data-stagebridge-reconnect-check="' . esc_attr( (string) $pair->id ) . '">' . esc_html__( 'Find and check staging', 'stagebridge' ) . '</button>';
		echo '<button type="button" class="sb-btn sb-btn-primary" id="stagebridge-reconnect-save-' . esc_attr( $id ) . '" data-stagebridge-reconnect-save="' . esc_attr( (string) $pair->id ) . '" hidden>' . esc_html__( 'Reconnect now', 'stagebridge' ) . '</button></div>';
		echo '</form>';
	}

	/**
	 * Staging changes not pulled into live yet, from the pull Home prepared.
	 *
	 * Only reads that prepared check and staging's last change marker, never
	 * compares the sites. Null when there is none, it is too old to trust, or
	 * staging changed after it.
	 *
	 * @param Pair $pair Pair.
	 */
	private function unpulled( Pair $pair ): ?int {
		if ( null === $this->deployments ) {
			return null;
		}
		foreach ( $this->deployments->open_jobs() as $job ) {
			if ( $job->pair_id !== $pair->id || SyncKernel::DIRECTION_PUSH !== $job->direction || JobStatus::REVIEW !== $job->status ) {
				continue;
			}
			if ( HomeScreen::is_stale( $job ) ) {
				return null;
			}
			try {
				// Staging changed after the check: its count no longer holds.
				$signal = $job->scope['signal'] ?? null;
				if ( null === $signal || (int) $signal !== $this->deployments->staging_changed( $pair->id ) ) {
					return null;
				}
				// The number the review stored when it was last built, unless a choice moved it since.
				$stored = $this->deployments->stored_change_count( $job );
				if ( null !== $stored ) {
					return $stored;
				}
				// Only the number is shown: no further row is named, so no site is read for a name.
				return HomeScreen::change_count( $this->deployments->review( $job->id, null, 0.0, false ) );
			} catch ( \Exception $e ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * The plugins and themes whose own changes are ignored, each with a button to stop (Daniel, 2026-11-22).
	 */
	private function ignored_changes(): void {
		echo '<section class="sb-section" aria-labelledby="sb-ignored-title"><h2 id="sb-ignored-title" class="sb-section-label">' . esc_html__( 'Ignored plugin changes', 'stagebridge' ) . '</h2>';
		$any = false;
		foreach ( IgnoredSelfChanges::all() as $pair_id => $directions ) {
			$pair = $this->staging->pair( $pair_id );
			if ( null === $pair ) {
				continue;
			}
			foreach ( $directions as $direction => $records ) {
				foreach ( $records as $package => $record ) {
					$any   = true;
					$name  = '' !== (string) ( $record['name'] ?? '' ) ? (string) $record['name'] : ucwords( str_replace( array( '-', '_' ), ' ', (string) preg_replace( '/\.php$/i', '', basename( $package ) ) ) );
					$from  = (string) ( $record['source_version'] ?? '' );
					$to    = (string) ( $record['destination_version'] ?? '' );
					$ended = $this->ended( $pair, (string) $direction, $package, $from, $to );
					/* translators: 1: version on the source site, 2: version on the destination site. */
					$versions = $from === $to ? sprintf( __( 'Version %s on both sites', 'stagebridge' ), $from ) : sprintf( __( 'Versions %1$s and %2$s', 'stagebridge' ), $from, $to );
					// The kernel's push is the person's pull into live: Home and History word it with Admin::direction_name().
					/* translators: 1: staging site address, 2: what the check does, such as "Pull from staging". */
					$where = sprintf( __( '%1$s, %2$s', 'stagebridge' ), HomeScreen::host( $pair->peer_url ), Admin::direction_name( (string) $direction ) );
					echo '<div class="sb-row"><div class="sb-row-text">' . esc_html( $name ) . '<p class="sb-muted sb-small">' . esc_html( $where . ', ' . $versions ) . ', ';
					/* translators: %s: date the plugin's own changes were ignored. */
					echo esc_html( sprintf( __( 'ignored on %s', 'stagebridge' ), Admin::date( (int) ( $record['ignored_at'] ?? 0 ) ) ) ) . '</p>';
					if ( $ended ) {
						echo '<p class="sb-small">' . esc_html__( 'Ended because the version changed', 'stagebridge' ) . '</p>';
					}
					echo '</div>';
					echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-stop-ignoring="' . esc_attr( $package ) . '" data-pair="' . esc_attr( (string) $pair_id ) . '" data-direction="' . esc_attr( (string) $direction ) . '">' . esc_html( $ended ? __( 'Remove', 'stagebridge' ) : __( 'Stop ignoring', 'stagebridge' ) ) . Admin::context( $name ) . '</button>', Markup::allowed() );
					echo '</div>';
				}
			}
		}
		if ( ! $any ) {
			echo '<p class="sb-muted sb-small">' . esc_html__( 'No plugin or theme changes are ignored.', 'stagebridge' ) . '</p>';
		} else {
			echo '<p class="sb-muted sb-small">' . esc_html__( 'A new version on either site ends this by itself.', 'stagebridge' ) . '</p>';
		}
		echo '</section>';
	}

	/**
	 * Whether either site's version is no longer the one saved. Read only for the rows listed here.
	 *
	 * @param Pair   $pair      Pair.
	 * @param string $direction pull or push.
	 * @param string $package   Package key.
	 * @param string $source    Saved version on the source.
	 * @param string $dest      Saved version on the destination.
	 */
	private function ended( Pair $pair, string $direction, string $package, string $source, string $dest ): bool {
		$kind = 0 === strpos( $package, 'themes/' ) ? Packages::THEME : Packages::PLUGIN;
		$slug = (string) preg_replace( '/\.php$/i', '', basename( $package ) );
		$live = self::live_version( $kind, $slug );
		try {
			$stg = ( new StagingInstalledPackages( $this->staging ) )->installed( (int) $pair->id, $kind, $slug );
		} catch ( \Exception $e ) {
			// Staging cannot be reached, for example after a server move: the versions are not known, so nothing is said to have ended.
			return false;
		}
		$stg = null === $stg ? null : (string) $stg['version'];
		return 'push' === $direction ? ( $stg !== $source || $live !== $dest ) : ( $live !== $source || $stg !== $dest );
	}

	/**
	 * Version of a plugin or theme on this site, or null when it is not installed.
	 *
	 * @param string $kind plugin or theme.
	 * @param string $slug Folder name, or file name without .php.
	 */
	private static function live_version( string $kind, string $slug ): ?string {
		if ( Packages::THEME === $kind ) {
			$theme = wp_get_theme( $slug );
			return $theme->exists() ? (string) $theme->get( 'Version' ) : null;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $file => $data ) {
			if ( 0 === strpos( $file, $slug . '/' ) || $file === $slug . '.php' ) {
				return (string) $data['Version'];
			}
		}
		return null;
	}

	/**
	 * How long undo and full backups are kept.
	 */
	private function retention(): void {
		$settings = RecoverySettings::load()->to_array();
		$fields   = array(
			'checkpoint_days'    => array( __( 'Keep undo for (days)', 'stagebridge' ), 1, 365, __( 'How long each pull and push can be undone.', 'stagebridge' ) ),
			'restore_points'     => array( __( 'Full backups to keep', 'stagebridge' ), 1, 50, __( 'The oldest is removed when a new one is complete. The newest backup of each part of the site always stays, unless it gets too old.', 'stagebridge' ) ),
			'restore_point_days' => array( __( 'Remove full backups older than (days)', 'stagebridge' ), 0, 3650, __( '0 keeps them regardless of age.', 'stagebridge' ) ),
			'quota_mb'           => array( __( 'Storage limit (MB)', 'stagebridge' ), 0, 1048576, __( '0 for no limit. The limit counts the real space used by all backups together. Data shared between backups is counted once. A backup or pull that would go over it stops before changing anything. No backups are removed to make room.', 'stagebridge' ) ),
		);

		echo '<section class="sb-section" aria-labelledby="sb-keep-title"><h2 id="sb-keep-title" class="sb-section-label">' . esc_html__( 'Undo and backups', 'stagebridge' ) . '</h2>';
		echo '<form id="stagebridge-retention-form" novalidate>';
		foreach ( $fields as $name => list( $label, $min, $max, $help ) ) {
			$id = 'stagebridge-' . str_replace( '_', '-', $name );
			echo '<div class="sb-row"><div class="sb-row-text"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><p class="sb-muted sb-small">' . esc_html( $help ) . '</p></div>';
			echo '<input class="sb-input sb-input-number" type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" value="' . esc_attr( (string) (int) $settings[ $name ] ) . '"></div>';
		}
		echo '</form>';
		$this->space();
		echo '<div class="sb-actions sb-actions-end"><button type="button" class="sb-btn sb-btn-secondary" id="stagebridge-clean-up">' . esc_html__( 'Clean up now', 'stagebridge' ) . '</button>';
		echo '<button type="button" class="sb-btn sb-btn-primary" id="stagebridge-save-settings">' . esc_html__( 'Save settings', 'stagebridge' ) . '</button></div>';
		echo '</section>';
	}

	/**
	 * The room StageBridge's tables take in the database. Clean up now gives back what can go.
	 */
	private function space(): void {
		$usage = TableSpace::for_current_site()->usage();
		$text  = sprintf(
			/* translators: %s: size, such as "339 MB". */
			__( 'StageBridge uses %s in this site\'s database, for undo, full backups and its record of both sites.', 'stagebridge' ),
			(string) size_format( $usage['used'], 1 )
		);
		if ( $usage['free'] >= TableSpace::REBUILD_BYTES ) {
			/* translators: %s: size, such as "336 MB". */
			$text .= ' ' . sprintf( __( 'Another %s is empty space the database still holds.', 'stagebridge' ), (string) size_format( $usage['free'], 1 ) );
		}
		$text .= ' ' . __( 'Clean up now removes what old checks found and gives empty space back. What you can still undo is kept.', 'stagebridge' );
		echo '<div class="sb-row" id="stagebridge-space"><div class="sb-row-text">' . esc_html__( 'Space used in the database', 'stagebridge' ) . '<p class="sb-muted sb-small">' . esc_html( $text ) . '</p></div></div>';
	}
}
