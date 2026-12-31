<?php
/**
 * Home screen.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Deploy\BackgroundCheck;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\Refusal;
use StageBridge\Deploy\ResultRows;
use StageBridge\Kernel\BringBack;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Recovery\RecoveryService;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Staging\Pair;
use StageBridge\Staging\StagingService;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\WooCommerce\ProductAdapter;

defined( 'ABSPATH' ) || exit;

/**
 * One screen, two sites: live on the left, staging on the right, and what is
 * waiting between them.
 *
 * It shows one state at a time: no staging yet, staging being made, ready,
 * looking for changes, changes to review, copying, and done with undo. The
 * review opens as a panel over the same screen.
 */
final class HomeScreen {

	/**
	 * Review groups a person sees as changes, in the order they are listed.
	 */
	private const CHANGE_GROUPS = array( 'conflicts', 'additions', 'modifications', 'merges', 'deletions' );

	/**
	 * Seconds a prepared check stays fresh. An older one is checked again when Home opens.
	 */
	public const PREPARED_TTL = 1800;

	/**
	 * Option names named under a plugin row that removes settings, before the rest are only counted.
	 */
	private const REMOVING_SHOWN = 10;

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Deployment service.
	 *
	 * @var DeploymentService
	 */
	private $deployments;

	/**
	 * Open checks loaded once for this render, also settling orphan checks.
	 *
	 * @var list<Job>
	 */
	private $open_checks = array();

	/**
	 * Whether live has more than one staging site, for this render.
	 *
	 * @var bool
	 */
	private $several = false;

	/**
	 * The staging site shown, once Home has one.
	 *
	 * @var Pair|null
	 */
	private $shown = null;

	/**
	 * The address recommended when live uses Elementor Pro.
	 *
	 * @var ElementorAddress|null
	 */
	private $elementor;

	/**
	 * Builds the recovery service, only while a full restore is open.
	 *
	 * @var (callable(): RecoveryService)|null
	 */
	private $recovery;

	/**
	 * Constructor.
	 *
	 * @param StagingService                     $staging     Staging service.
	 * @param DeploymentService                  $deployments Deployment service.
	 * @param ElementorAddress|null              $elementor   The address recommended for Elementor Pro, read from WordPress when null.
	 * @param (callable(): RecoveryService)|null $recovery    Builds the recovery service, which tells whether an open restore can go on.
	 */
	public function __construct( StagingService $staging, DeploymentService $deployments, ?ElementorAddress $elementor = null, ?callable $recovery = null ) {
		$this->staging     = $staging;
		$this->deployments = $deployments;
		$this->elementor   = $elementor;
		$this->recovery    = $recovery;
	}

	/**
	 * Whether this live site made a staging site, as far as can be told now.
	 *
	 * @param Pair $pair Live pair.
	 */
	private function made( Pair $pair ): bool {
		try {
			return $this->staging->owns( $pair );
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Say in one line when the server lets other accounts open a folder that holds backups.
	 *
	 * @param Pair[] $pairs Staging sites.
	 */
	private function open_storage( array $pairs ): void {
		$storages = array( ProtectedStorage::folder_in( (string) wp_get_upload_dir()['basedir'] ) );
		foreach ( $pairs as $pair ) {
			// The stored folder only: Home also opens when the stored passwords no longer do.
			$root = (string) ( $pair->security_meta['target']['root'] ?? '' );
			if ( '' !== $root && $this->made( $pair ) ) {
				$storages[] = ProtectedStorage::folder_in( $root . '/wp-content/uploads' );
			}
		}
		foreach ( $storages as $storage ) {
			if ( $storage->is_open() && ! $storage->close() ) {
				/* translators: %s: folder on the server. */
				echo '<div class="sb-admin-notice sb-admin-notice-warning"><p>' . esc_html( sprintf( __( 'Other accounts on this server may be able to read your StageBridge backups, because StageBridge could not make this folder private: %s. Ask your host to set its permissions to 700.', 'stagebridge' ), $storage->base() ) ) . '</p></div>';
				return;
			}
		}
	}

	/**
	 * Render the state the sites are in.
	 */
	public function render(): void {
		$this->open_checks = $this->deployments->open_jobs();
		Admin::notice_area();

		// What refreshing the staging safety code did. The refresh itself runs once after an
		// update and before every check, including the one this screen starts, never on render.
		$refreshed = ( new SafetyRefresher( $this->staging ) )->take_notice();
		if ( null !== $refreshed ) {
			echo '<div class="sb-admin-notice sb-admin-notice-' . esc_attr( $refreshed['type'] ) . '"><p>' . esc_html( $refreshed['message'] ) . '</p></div>';
		}

		$restore = $this->deployments->restore_found_open();
		if ( null !== $restore ) {
			// Live can be partly restored: nothing else is shown or offered until the restore is finished.
			echo '<div class="sb-home">';
			self::restoring( $restore, null !== $this->recovery && ( $this->recovery )()->paused_too_long( $restore ) );
			echo '</div>';
			return;
		}

		$pairs = $this->live_pairs();
		$pair  = $this->chosen_pair( $pairs );
		$this->open_storage( $pairs );
		$this->several = count( $pairs ) > 1;
		if ( null !== $pair && 1 === count( $pairs ) ) {
			// No other staging site to make a review stale: Home asks the database nothing more for it.
			$this->deployments->note_only_staging_site( $pair->id );
		}
		$jobs   = $this->staging->unfinished_jobs( 10 );
		$making = null;
		$broken = null;
		$gone   = null;
		foreach ( $jobs as $job ) {
			if ( StagingService::JOB_PROVISION === $job->job_type ) {
				if ( JobStatus::FAILED === $job->status ) {
					$broken = $broken ?? $job;
				} else {
					$making = $making ?? $job;
				}
			} elseif ( ( JobStatus::FAILED !== $job->status || null !== $pair ) && ( null === $pair || $job->pair_id === $pair->id ) && $this->staging->removal_blocks( $job->pair_id ) ) {
				$gone = $gone ?? $job;
			}
		}

		// Begun by the site this one was copied from, as far as can be told: it is not continued or cleaned up here.
		$foreign = null;
		foreach ( array( $gone, $making, $broken ) as $job ) {
			$foreign = $foreign ?? ( null !== $job && ! $this->owns( $job ) ? $job : null );
		}

		echo '<div class="sb-home">';
		if ( null !== $foreign ) {
			// With a finished staging site, its own notice below asks.
			$known = $this->staging->pair_for_job( $foreign );
			if ( null === $known || Pair::STATUS_ACTIVE !== $known->status ) {
				Admin::not_own_unfinished_notice( $foreign );
			}
			$gone   = $gone === $foreign ? null : $gone;
			$making = $making === $foreign ? null : $making;
			$broken = $broken === $foreign ? null : $broken;
		}
		if ( null !== $gone ) {
			$this->removing( $gone, $this->forget( $gone ) );
		} elseif ( null === $pair && null !== $making ) {
			$this->creating( $making );
		} elseif ( null === $pair ) {
			$this->first_visit( $broken, null === $broken ? '' : $this->forget( $this->staging->stopped_clean_up( $broken->id ) ) );
		} else {
			/**
			 * Above the staging site Home shows, for example a way to switch to another one.
			 *
			 * @param Pair   $pair  Staging site shown.
			 * @param Pair[] $pairs Every staging site Home can show.
			 */
			do_action( 'stagebridge_home_sites', $pair, $pairs );
			$this->ready( $pair );
			/**
			 * Whether Home lists the other staging sites as plain links, for a plugin that shows its own list.
			 *
			 * @param bool   $show  Whether to list them.
			 * @param Pair[] $pairs Every staging site Home can show.
			 */
			if ( count( $pairs ) > 1 && false !== apply_filters( 'stagebridge_home_other_pairs', true, $pairs ) ) {
				$this->other_pairs( $pairs, $pair );
			}
			if ( null !== $making ) {
				// Another staging site is still being made: the way back to it, run only when pressed so the
				// check of the staging site shown is not held up.
				echo '<div class="sb-panel sb-making"><p>' . esc_html__( 'Another staging site is being made.', 'stagebridge' ) . '</p>';
				echo wp_kses( '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-resume="' . esc_attr( (string) $making->id ) . '">' . esc_html__( 'Continue', 'stagebridge' ) . Admin::context( __( 'Making staging', 'stagebridge' ) ) . '</button></div></div>', Markup::allowed() );
			}
			if ( null !== $broken ) {
				// Another staging site that could not be finished still holds files and tables.
				echo '<div class="sb-panel sb-leftover"><p>' . esc_html__( 'Another staging site could not be finished. Clean it up to remove what it left behind.', 'stagebridge' ) . '</p>';
				echo '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-clean-up="' . esc_attr( (string) $broken->id ) . '">' . esc_html__( 'Clean up', 'stagebridge' ) . '</button></div>';
				echo wp_kses( $this->forget( $this->staging->stopped_clean_up( $broken->id ) ), Markup::allowed() );
				echo '</div>';
			}
		}
		echo '</div>';
	}

	/**
	 * Whether this live site began a creation or removal. When that cannot be read, its own step says so.
	 *
	 * @param Job $job Provision or removal job.
	 */
	private function owns( Job $job ): bool {
		try {
			return $this->staging->owns_job( $job );
		} catch ( \RuntimeException $e ) {
			return true;
		}
	}

	/**
	 * No staging site yet: one button, with the setup options folded away.
	 *
	 * @param Job|null $broken A staging site that could not be finished.
	 * @param string   $forget The way to forget it when its database is gone (forget()), or empty.
	 */
	private function first_visit( ?Job $broken, string $forget = '' ): void {
		self::title( __( 'Try changes in private', 'stagebridge' ), __( 'before anyone sees them.', 'stagebridge' ) );

		echo '<div class="sb-sites">';
		$this->live_card( __( 'Stays online and untouched while staging is made.', 'stagebridge' ) );
		echo wp_kses( '<div class="sb-bridge sb-bridge-idle" aria-hidden="true">' . self::line() . '</div>', Markup::allowed() );

		echo '<section class="sb-site sb-site-empty" aria-labelledby="sb-staging-title">';
		echo '<div class="sb-shot sb-shot-empty">';
		if ( null !== $broken ) {
			echo '<div class="sb-broken"><p><strong>' . esc_html__( 'The last staging site could not be finished.', 'stagebridge' ) . '</strong></p>';
			if ( '' !== $broken->error ) {
				echo '<p>' . esc_html( FailureDetails::error_for_person( $broken ) ) . '</p>';
			}
			if ( FailureDetails::worth_showing( FailureDetails::error_for_person( $broken ), FailureDetails::for_person( $broken ) ) ) {
				/* translators: %s: a translated explanation of the failure. */
				echo '<p class="sb-muted sb-small">' . esc_html( sprintf( __( 'Details: %s', 'stagebridge' ), FailureDetails::for_person( $broken ) ) ) . '</p>';
			}
			echo '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-clean-up="' . esc_attr( (string) $broken->id ) . '">' . esc_html__( 'Clean up first', 'stagebridge' ) . '</button></div>';
			echo wp_kses( $forget, Markup::allowed() );
			FailureDetails::render_technical( $broken );
			echo '</div>';
		} else {
			echo '<button type="button" class="sb-btn sb-btn-primary sb-btn-large" id="stagebridge-create" data-stagebridge-create="1">' . esc_html__( 'Create staging', 'stagebridge' ) . '</button>';
		}
		echo '</div>';
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-none" aria-hidden="true"></span><h2 id="sb-staging-title">' . esc_html__( 'Staging', 'stagebridge' ) . '</h2><span class="sb-muted">' . esc_html__( 'Usually a few minutes', 'stagebridge' ) . '</span></div>';
		echo '<p class="sb-muted sb-small">' . esc_html__( 'A private copy on this server. Hidden from search engines, with emails held and payment calls blocked. StageBridge picks the best setup for your hosting.', 'stagebridge' ) . '</p>';
		echo '<div id="stagebridge-preflight" class="sb-preflight" aria-live="polite"></div>';
		self::progress_slot();
		echo '</section>';
		echo '</div>';

		if ( null === $broken ) {
			$live      = $this->staging->live_database();
			$elementor = $this->elementor ?? new ElementorAddress();
			$where     = \StageBridge\Staging\StagingLocation::recall();
			$note      = $elementor->note( $where );
			if ( '' !== $note ) {
				echo '<p class="sb-muted sb-elementor-address">' . esc_html( $note ) . '</p>';
			}
			StagingForm::render(
				$elementor->fill( $where ) + array(
					'db_host' => $live['host'],
					'db_user' => $live['user'],
				)
			);
		}
	}

	/**
	 * Staging being made.
	 *
	 * @param Job $job Provision job.
	 */
	private function creating( Job $job ): void {
		self::title( __( 'Making your staging site', 'stagebridge' ), __( 'Your live site stays online.', 'stagebridge' ) );

		echo '<div class="sb-sites">';
		$this->live_card( __( 'Untouched', 'stagebridge' ) );
		echo wp_kses( '<div class="sb-bridge" aria-hidden="true">' . self::arrow( 'right' ) . '</div>', Markup::allowed() );
		echo '<section class="sb-site" aria-labelledby="sb-staging-title">';
		echo '<div class="sb-shot sb-shot-filling" aria-hidden="true"></div>';
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-staging" aria-hidden="true"></span><h2 id="sb-staging-title">' . esc_html__( 'Staging', 'stagebridge' ) . '</h2></div>';
		self::progress_slot( false );
		self::resume( $job, __( 'Making staging', 'stagebridge' ) );
		echo '</section></div>';
	}

	/**
	 * A full restore that has not finished. admin.js presses the button as soon as the screen opens, so it goes on here.
	 * One that was paused too long is ended by the server instead (RecoveryService::run()), and the screen says so first.
	 * When it stops without reaching its end, admin.js shows the last part in place of the rest.
	 *
	 * @param Job  $job     Full restore job.
	 * @param bool $expired Whether it was paused too long to go on.
	 */
	private static function restoring( Job $job, bool $expired ): void {
		$name = RecoveryService::job_name( $job );
		echo '<div data-stagebridge-open-job="' . esc_attr( (string) $job->id ) . '">';
		if ( $expired ) {
			self::title( __( 'A full restore was paused too long.', 'stagebridge' ), __( 'StageBridge ends it now.', 'stagebridge' ) );
			/* translators: %s: what is ended, such as: The full restore of "Before the update". */
			$text   = sprintf( __( '%s cannot go on, because that would replace what was saved on this site since it paused. You can start it again afterwards.', 'stagebridge' ), $name );
			$button = __( 'End the restore', 'stagebridge' );
		} else {
			self::title( __( 'A full restore is not finished.', 'stagebridge' ), __( 'Live may be partly restored until then.', 'stagebridge' ) );
			/* translators: %s: what goes on, such as: The full restore of "Before the update". */
			$text   = sprintf( __( '%s goes on while this page is open and pauses when you close it. Keep the page open until it is finished.', 'stagebridge' ), $name );
			$button = __( 'Continue the restore', 'stagebridge' );
		}
		echo '<div class="sb-restoring"><p>' . esc_html( $text ) . '</p>';
		self::progress_slot( false );
		echo wp_kses( '<p><button type="button" class="sb-btn sb-btn-primary" data-stagebridge-resume="' . esc_attr( (string) $job->id ) . '" data-stagebridge-auto="1">' . esc_html( $button ) . '</button></p>', Markup::allowed() );
		echo '</div></div>';
		echo '<div data-stagebridge-ended-job="' . esc_attr( (string) $job->id ) . '" hidden>';
		self::title( __( 'The full restore has stopped.', 'stagebridge' ), '' );
		echo '<p><a class="sb-btn sb-btn-secondary" href="' . esc_url( Admin::url( Admin::PAGE_HOME ) ) . '">' . esc_html__( 'Back to Home', 'stagebridge' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * The row with "Delete the files of this staging site", escaped, or empty when it is not offered.
	 *
	 * @param Job|null $stopped Removal that stopped.
	 */
	private function forget( ?Job $stopped ): string {
		$button = Admin::delete_files_button( $this->staging, $stopped, __( 'Staging', 'stagebridge' ) );
		return '' === $button ? '' : '<div class="sb-actions">' . $button . '</div>';
	}

	/**
	 * Staging being removed.
	 *
	 * @param Job    $job    Removal job.
	 * @param string $forget The way to forget the staging site when its database is gone (forget()), or empty.
	 */
	private function removing( Job $job, string $forget = '' ): void {
		self::title( __( 'Removing staging', 'stagebridge' ), __( 'Your live site is not touched.', 'stagebridge' ) );
		echo '<div class="sb-sites">';
		$this->live_card( '' );
		echo wp_kses( '<div class="sb-bridge" aria-hidden="true">' . self::line() . '</div>', Markup::allowed() );
		echo '<section class="sb-site sb-site-empty" aria-labelledby="sb-staging-title"><div class="sb-shot sb-shot-empty" aria-hidden="true"></div>';
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-none" aria-hidden="true"></span><h2 id="sb-staging-title">' . esc_html__( 'Staging', 'stagebridge' ) . '</h2></div>';
		self::progress_slot( false );
		if ( JobStatus::FAILED === $job->status ) {
			echo '<p>' . esc_html__( 'Removal stopped. Retry removing staging before starting another check.', 'stagebridge' ) . '</p>';
			echo '<p>' . esc_html( FailureDetails::error_for_person( $job ) ) . '</p>';
			FailureDetails::render_technical( $job );
			echo '<button type="button" class="sb-btn sb-btn-danger-quiet" data-stagebridge-remove="' . esc_attr( (string) $job->pair_id ) . '" data-name="' . esc_attr__( 'Staging', 'stagebridge' ) . '">' . esc_html__( 'Retry removal', 'stagebridge' ) . '</button>';
			echo wp_kses( $forget, Markup::allowed() );
		} else {
			self::resume( $job, __( 'Removing staging', 'stagebridge' ) );
		}
		echo '</section></div>';
	}

	/**
	 * Which plugins and themes have their own changes ignored in a check, and where to manage that.
	 *
	 * @param array<string, mixed> $review Review.
	 */
	private static function ignored_summary( array $review ): void {
		$ignored = (array) ( $review['ignored_list'] ?? array() );
		if ( array() !== $ignored ) {
			echo '<ul class="sb-muted sb-small sb-self-ignored">';
			foreach ( $ignored as $entry ) {
				echo '<li>' . esc_html(
					sprintf(
						/* translators: 1: plugin or theme name, 2: number of files. */
						_n( '%1$s\'s own changes are ignored (%2$s file).', '%1$s\'s own changes are ignored (%2$s files).', (int) $entry['files'], 'stagebridge' ),
						(string) $entry['name'],
						number_format_i18n( (int) $entry['files'] )
					)
				) . '</li>';
			}
			echo '</ul><p class="sb-muted sb-small"><a href="' . esc_url( Admin::url( Admin::PAGE_SETTINGS ) ) . '">' . esc_html__( 'Manage ignored plugin changes in Settings', 'stagebridge' ) . '</a></p>';
		}
	}

	/**
	 * Staging exists: whatever the open push or pull needs, or the way to start one.
	 *
	 * @param Pair $pair Pair shown.
	 */
	private function ready( Pair $pair ): void {
		// Opening Home on live starts a pull: it is the signal that the background check is wanted.
		// With several staging sites the visit counts for the one shown, so only staging sites someone looks at are read.
		$this->shown = $pair;
		BackgroundCheck::note_home_open( null, false, $this->several ? $pair->id : 0, $pair->id );
		BackgroundCheck::maybe_schedule( true );
		// A staging site that cannot be reached, for example after a server move, gets a notice and the way to Reconnect.
		// Nothing below can work without it, so no check, review or button that needs staging is built.
		$problem = $this->staging->problem_of( $pair );
		if ( null !== $problem ) {
			$this->unreachable( $pair, $problem );
			return;
		}
		// While WordPress really runs the background check, Home leaves the check to it (Daniel, 2026-11-24):
		// it starts no check in the browser, shows what the server has and asks the server to run now.
		$health = BackgroundCheck::health();
		$signal = 0;
		if ( 'ok' === $health ) {
			try {
				$signal = $this->deployments->staging_changed( $pair->id );
			} catch ( Refusal $e ) {
				$signal = 0;
			}
		}
		// A staging value that cannot be read says nothing about a match, so the browser keeps checking then.
		$bg   = 'ok' === $health && $signal > 0;
		$note = BackgroundCheck::problem_note( $health );
		if ( '' !== $note ) {
			echo '<div class="notice notice-warning inline" role="status"><p>' . esc_html( $note ) . '</p></div>';
		}
		$job              = $this->current_job( $pair );
		$moved            = false;
		$changed_settings = false;

		// A check prepared long ago is checked again rather than trusted. Its conflict choices carry over.
		// It is recognised before its review is built, which reads every item.
		$stale = 0;
		// An update waiting to be installed is never called stale: it is not a check, so it waits for the person however long it takes.
		$install = null !== $job && DeploymentService::PACKAGE_INSTALL === $job->job_type;
		// So is one that no longer shows what a check would find: staging changed since, or the parts chosen in Settings did.
		if ( null !== $job && ! $install && $bg ) {
			// The review stays as the last known state. The server replaces it, so its age does not matter, only whether staging moved.
			$moved = $this->deployments->outdated( $job );
			// The chosen parts or the ignored plugins changed: such a review waits for its replacement. Only a staging that moved keeps Pull usable.
			$changed_settings = $moved && $this->deployments->outdated_unusable( $job );
		} elseif ( null !== $job && ! $install && ( self::is_stale( $job ) || $this->deployments->outdated( $job ) ) ) {
			$stale = $job->id;
			$job   = null;
		}

		// A link to a review that was finished, cancelled, replaced or belongs to another site opens plain Home: say so.
		$wanted = isset( $_GET['review'] ) ? absint( wp_unslash( $_GET['review'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the message to show.
		if ( $wanted > 0 && ( null === $job || $job->id !== $wanted || JobStatus::REVIEW !== $job->status ) ) {
			echo '<div class="notice notice-info inline" role="status"><p>' . esc_html__( 'That review is no longer open.', 'stagebridge' ) . '</p></div>';
		}

		$review = null;
		if ( null !== $job && JobStatus::REVIEW === $job->status ) {
			try {
				$review = $this->deployments->review( $job->id, null, null, false );
			} catch ( Refusal $e ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( $e->getMessage() ) . '</p></div>';
				// A check that cannot be shown is dropped, an update that cannot be shown can still be cancelled.
				$job = $install ? $job : null;
			}
		}

		// Only what would run if the person pulled now is ready (Daniel, 2026-12-06): an unticked removal or offer is said apart.
		$now   = null === $review ? array(
			'ready'    => 0,
			'removals' => 0,
			'switches' => 0,
			'left'     => 0,
			'choices'  => 0,
			'offers'   => 0,
		) : self::now( $review );
		$count = $now['ready'];
		// Changes left unticked: nothing is ready, but the sites still differ until the person chooses.
		$waits = $now['removals'] + $now['switches'] + $now['left'] + $now['choices'];
		// Only items the person set aside differ (Daniel, 2026-12-14): the sites match apart from those.
		$aside = $now['left'] > 0 && 0 === $now['removals'] && 0 === $now['switches'] && 0 === $now['choices'];
		// The review also holds what plugins changed by themselves: it still opens from Home when only those are left.
		$own = null === $review ? array() : self::self_rows_left_out( $review );
		// Items deleted on the destination that can be brought back, unticked: they too open the review from Home.
		$offers = $now['offers'];
		$push   = null === $job || SyncKernel::DIRECTION_PUSH === $job->direction;
		if ( $bg && null !== $job && null !== $review && $push && ! $install && ! $moved ) {
			// Remembered so that "Both sites match" can be said at once later, when no check is open.
			BackgroundCheck::note_result( $pair->id, (int) ( $job->scope['signal'] ?? 0 ), 0 === $count && 0 === $waits && 0 === $offers, BackgroundCheck::basis( $pair->id, $this->deployments ) );
		}
		$planning = $bg && null !== $job && JobStatus::PLANNING === $job->status && SyncKernel::DIRECTION_PUSH === $job->direction && ! $install && 'background' === ( $job->scope['source'] ?? '' );
		$matches  = $bg && null === $job && BackgroundCheck::seen_value( $pair->id ) === $signal && BackgroundCheck::matched_value( $pair->id, BackgroundCheck::basis( $pair->id, $this->deployments ) ) === $signal;

		$install = null !== $job && DeploymentService::PACKAGE_INSTALL === $job->job_type;
		if ( $install && JobStatus::REVIEW === $job->status ) {
			self::title(
				sprintf(
					/* translators: %s: plugin or theme name and version. */
					__( 'An update of %s is waiting', 'stagebridge' ),
					self::install_label( $job )
				),
				__( 'Live is not changed. Review it or cancel it before anything else is pulled or pushed.', 'stagebridge' )
			);
		} elseif ( $install && ( JobStatus::READY === $job->status || JobStatus::RUNNING === $job->status ) ) {
			self::title(
				sprintf(
					/* translators: %s: plugin or theme name and version. */
					__( 'Installing %s on staging', 'stagebridge' ),
					self::install_label( $job )
				),
				__( 'Live is not changed.', 'stagebridge' )
			);
		} elseif ( $install && JobStatus::PLANNING === $job->status ) {
			self::title( __( 'Preparing the update', 'stagebridge' ), __( 'Live is not changed.', 'stagebridge' ) );
			echo '<p class="sb-center"><button type="button" class="sb-btn-link sb-small sb-progress-cancel" data-stagebridge-cancel="' . esc_attr( (string) $job->id ) . '">' . esc_html__( 'Not now, discard this update', 'stagebridge' ) . '</button></p>';
		} elseif ( $matches ) {
			self::title( __( 'Both sites match.', 'stagebridge' ), __( 'Nothing new on staging to pull in.', 'stagebridge' ) );
		} elseif ( $planning || ( $bg && null === $job && ( BackgroundCheck::seen_value( $pair->id ) === $signal || $this->deployments->discarded_at( $pair->id ) === $signal ) ) ) {
			// Two meanings, one line. Planning: the server's check is running right now. No open check and staging
			// as the last check saw it: only a pull, push or undo of ours ran since, which dropped the "both sites
			// match" record, so the server checks again. Neither says staging changed, because it did not. Neither says
			// "ready" either: a pull, push or undo changed one site, so the two may differ until the check has looked.
			// The same when the newest job is a check discarded at staging's present value: staging did not change.
			self::title( __( 'Live and staging may differ.', 'stagebridge' ), __( 'Checking staging in the background.', 'stagebridge' ) );
		} elseif ( $bg && null === $job ) {
			self::title( __( 'Staging or live changed. Checking in the background.', 'stagebridge' ), '' );
		} elseif ( null === $job ) {
			self::title( __( 'Live and staging are ready.', 'stagebridge' ), __( 'Looking for new changes on staging.', 'stagebridge' ) );
		} elseif ( JobStatus::PLANNING === $job->status ) {
			self::title( __( 'Looking for changes', 'stagebridge' ), $push ? __( 'Comparing staging with live.', 'stagebridge' ) : __( 'Comparing live with staging.', 'stagebridge' ) );
			// A check that is still looking can always be discarded, even while its steps fail.
			echo '<p class="sb-center"><button type="button" class="sb-btn-link sb-small sb-progress-cancel" data-stagebridge-cancel="' . esc_attr( (string) $job->id ) . '">' . esc_html__( 'Not now, discard this check', 'stagebridge' ) . '</button></p>';
		} elseif ( null !== $review && 0 === $count && $aside ) {
			self::title(
				/* translators: %s: number of items the person left unticked in the review. */
				sprintf( _n( 'Both sites match, apart from %s item you set aside', 'Both sites match, apart from %s items you set aside', $now['left'], 'stagebridge' ), number_format_i18n( $now['left'] ) ),
				$push ? __( 'Nothing new on staging to pull in.', 'stagebridge' ) : __( 'Nothing new on live to push.', 'stagebridge' )
			);
			self::ignored_summary( $review );
			self::set_aside_line( $job );
			$this->own_changes_line( $job, $own );
			self::offers_line( $job, $offers );
		} elseif ( null !== $review && 0 === $count && $waits > 0 ) {
			self::title(
				$push ? __( 'Nothing is ready to pull in.', 'stagebridge' ) : __( 'Nothing is ready to push to staging.', 'stagebridge' ),
				$push ? __( 'Live stays as it is until you choose.', 'stagebridge' ) : __( 'Staging stays as it is until you choose.', 'stagebridge' )
			);
			self::waiting_lines( $job, $now, ! empty( $review['restored'] ) );
			$this->own_changes_line( $job, $own );
			self::offers_line( $job, $offers );
		} elseif ( null !== $review && 0 === $count ) {
			self::title( __( 'Both sites match.', 'stagebridge' ), $push ? __( 'Nothing new on staging to pull in.', 'stagebridge' ) : __( 'Nothing new on live to push.', 'stagebridge' ) );
			self::ignored_summary( $review );
			$this->own_changes_line( $job, $own );
			self::offers_line( $job, $offers );
			if ( '' !== $review['htaccess'] ) {
				// Never copied, so the sites still match. Said here too, because no review opens.
				echo '<p class="sb-muted sb-small sb-htaccess">' . esc_html( $review['htaccess'] ) . '</p>';
			}
		} elseif ( null !== $review ) {
			self::title(
				$push
					/* translators: %s: number of changes. */
					? sprintf( _n( '%s change on staging', '%s changes on staging', $count, 'stagebridge' ), number_format_i18n( $count ) )
					/* translators: %s: number of changes. */
					: sprintf( _n( '%s change on live', '%s changes on live', $count, 'stagebridge' ), number_format_i18n( $count ) ),
				$push ? _n( 'is ready to pull in.', 'are ready to pull in.', $count, 'stagebridge' ) : _n( 'is ready to push to staging.', 'are ready to push to staging.', $count, 'stagebridge' )
			);
			self::waiting_lines( $job, $now, ! empty( $review['restored'] ) );
			self::offers_line( $job, $offers );
		} else {
			self::title(
				$push ? __( 'Pulling changes from staging', 'stagebridge' ) : __( 'Pushing changes to staging', 'stagebridge' ),
				$push ? __( 'Live stays online for visitors.', 'stagebridge' ) : __( 'Staging stays as it is until this finishes.', 'stagebridge' )
			);
		}

		echo '<div class="sb-sites">';
		$this->live_card( '' );

		echo '<div class="sb-bridge">';
		echo wp_kses( self::arrow( $push ? 'left' : 'right' ), Markup::allowed() );
		$waiting = null !== $job && JobStatus::REVIEW === $job->status && ( $count > 0 || $install );
		if ( $install && JobStatus::REVIEW === $job->status ) {
			// Both ways out are always here, so an update left waiting can be reached again from Home.
			if ( null !== $review ) {
				echo '<button type="button" class="sb-btn sb-btn-primary sb-btn-large" data-stagebridge-review-open="' . esc_attr( (string) $job->id ) . '" aria-controls="sb-drawer" aria-expanded="false">' . esc_html__( 'Review it', 'stagebridge' ) . '</button>';
			}
			echo '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-cancel="' . esc_attr( (string) $job->id ) . '">' . esc_html__( 'Cancel it', 'stagebridge' ) . '</button>';
			self::progress_slot( false, 'left' );
		} elseif ( $bg && ( null === $job || $planning ) ) {
			// The server checks: Check again is only for a person who wants a check in the browser now.
			if ( $matches ) {
				echo '<span class="sb-match" aria-hidden="true"></span>';
			}
			self::check_button( $pair, SyncKernel::DIRECTION_PUSH, __( 'Check again', 'stagebridge' ), null === $job ? 0 : $job->id, false );
			self::check_button( $pair, SyncKernel::DIRECTION_PULL, __( 'or push live to staging', 'stagebridge' ), null === $job ? 0 : $job->id, false );
			self::progress_slot( true, 'left' );
		} elseif ( null === $job ) {
			// Home prepares the pull as soon as it opens: admin.js starts the check this button would start.
			self::check_button( $pair, SyncKernel::DIRECTION_PUSH, __( 'Pull from staging', 'stagebridge' ), $stale, true );
			self::check_button( $pair, SyncKernel::DIRECTION_PULL, __( 'or push live to staging', 'stagebridge' ), $stale, false );
			// admin.js turns the line to the right if a push to staging starts instead.
			self::progress_slot( true, 'left' );
		} elseif ( null !== $review && 0 === $count ) {
			if ( 0 === $waits || $aside ) {
				echo '<span class="sb-match" aria-hidden="true"></span>';
			}
			self::held_note( $review );
			if ( $waits > 0 && ! $push ) {
				// Choices wait in this push to staging: checking staging instead drops them, so it asks first.
				self::check_button( $pair, SyncKernel::DIRECTION_PULL, __( 'Check again', 'stagebridge' ), $job->id, false );
				self::check_button( $pair, SyncKernel::DIRECTION_PUSH, __( 'or pull from staging', 'stagebridge' ), $job->id, false, self::drop_confirm( false ) );
			} else {
				self::check_button( $pair, SyncKernel::DIRECTION_PUSH, __( 'Check again', 'stagebridge' ), $job->id, false, $push ? self::watch( $job ) : array() );
				// Choices wait in this pull: checking live instead drops them, so it asks first.
				self::check_button( $pair, SyncKernel::DIRECTION_PULL, __( 'or push live to staging', 'stagebridge' ), $job->id, false, $waits > 0 ? self::drop_confirm( true ) : array() );
			}
			if ( $push ) {
				// Standing list item 27: what waits here, or "both sites match", may be out of date once staging
				// moved. Said on Home itself, as for a review with changes. Check again is the button just above.
				echo '<p class="sb-stale sb-small" id="sb-stale" role="status"' . ( $bg && $moved ? ' data-stagebridge-background-moved' : ' hidden' ) . '>';
				if ( $changed_settings && null !== $this->deployments->outdated_by_other_pair( $job ) ) {
					echo esc_html__( 'Live changed since this check because another staging site was pulled. A new check is running in the background.', 'stagebridge' );
				} else {
					echo esc_html( $changed_settings ? __( 'The settings changed or StageBridge was updated since this check. A new check is running in the background.', 'stagebridge' ) : __( 'Staging or live changed since this check. Check again to see what changed since.', 'stagebridge' ) );
				}
				echo '</p>';
			}
			self::progress_slot( true, $push ? 'left' : 'right' );
		} elseif ( null !== $review ) {
			$label = $install ? __( 'Install on staging', 'stagebridge' ) : ( $push
				/* translators: %s: number of changes. */
				? sprintf( _n( 'Pull %s change', 'Pull %s changes', $count, 'stagebridge' ), number_format_i18n( $count ) )
				/* translators: %s: number of changes. */
				: sprintf( _n( 'Push %s change', 'Push %s changes', $count, 'stagebridge' ), number_format_i18n( $count ) ) );
			echo '<button type="button" class="sb-btn sb-btn-primary sb-btn-large" data-stagebridge-review-open="' . esc_attr( (string) $job->id ) . '" aria-controls="sb-drawer" aria-expanded="false"' . ( $changed_settings ? ' disabled' : '' ) . '>' . esc_html( $label ) . '</button>';
			// Choosing the other direction drops this review, with the choices made in it, so admin.js asks first:
			// in another tab the review may be open with choices already made.
			$drop = self::drop_confirm( $push );
			if ( $push ) {
				self::check_button( $pair, SyncKernel::DIRECTION_PULL, __( 'or push live to staging', 'stagebridge' ), $job->id, false, $drop );
				// Hidden until staging changes after this check. While the background check is on, the page shows it
				// at once when staging moved, and the review stays usable: every item is checked again as it is applied.
				echo '<p class="sb-stale sb-small" id="sb-stale" role="status"' . ( $bg && $moved ? ' data-stagebridge-background-moved' : ' hidden' ) . '>';
				if ( $changed_settings && null !== $this->deployments->outdated_by_other_pair( $job ) ) {
					echo esc_html__( 'Live changed since this check because another staging site was pulled. A new check is running in the background.', 'stagebridge' ) . ' ';
				} elseif ( $changed_settings ) {
					echo esc_html__( 'The settings changed or StageBridge was updated since this check. A new check is running in the background.', 'stagebridge' ) . ' ';
				} else {
					echo esc_html__( 'Staging or live changed since this check.', 'stagebridge' ) . ' ';
					if ( $bg ) {
						echo esc_html__( 'You can still pull what is listed here. Changes made since are not included.', 'stagebridge' ) . ' ';
					}
				}
				self::check_button( $pair, SyncKernel::DIRECTION_PUSH, __( 'Check again', 'stagebridge' ), $job->id, false, self::watch( $job ) );
				echo '</p>';
			} else {
				self::check_button( $pair, SyncKernel::DIRECTION_PUSH, __( 'or pull from staging', 'stagebridge' ), $job->id, false, $drop );
			}
			self::progress_slot( true, $push ? 'left' : 'right' );
		} else {
			self::progress_slot( false, $push ? 'left' : 'right' );
			self::resume( $job, Admin::direction( $job ) );
		}
		if ( $bg && ! $install && $push ) {
			// A review nobody approved is never replaced from cron, so a moved staging only says so there and leaves Check again to the person.
			// Held: staging moved again right after a replacement, so the page asks for no other one for a while.
			$state = $planning ? 'planning' : ( $matches ? 'match' : ( null === $job ? 'moved' : ( JobStatus::REVIEW !== $job->status ? '' : ( $moved ? ( ! $changed_settings && BackgroundCheck::cooling( $pair->id ) ? 'held' : 'stale' ) : 'review' ) ) ) );
			if ( '' !== $state ) {
				// admin.js reads this: no browser check starts, it only watches and asks the server to run now.
				echo '<span hidden data-stagebridge-background data-pair="' . esc_attr( (string) $pair->id ) . '" data-signal="' . esc_attr( (string) $signal ) . '" data-state="' . esc_attr( $state ) . '"' . ( 'held' === $state ? ' data-retry="' . esc_attr( (string) BackgroundCheck::cooling_left( $pair->id ) ) . '"' : '' ) . ' data-job="' . esc_attr( null === $job ? '0' : $job->id . ':' . $job->status ) . '"></span>';
			}
		}
		echo '</div>';

		$this->staging_card( $pair );
		echo '</div>';
		Admin::progress_steps();

		/**
		 * Fires on live's Home, below the two sites, so a registered module can add a card.
		 *
		 * Only live's Home fires it, and only once a staging site exists. The callback prints its
		 * own markup and escapes every value it prints: Community adds no escaping on top.
		 * Nothing here is loaded until a callback is added, and a module must not do work on
		 * this hook beyond printing, because Home renders on every visit.
		 *
		 * @param Pair     $pair    The staging site this Home shows.
		 * @param Job|null $waiting An update of a plugin or theme that waits for review on staging, or null.
		 */
		do_action( 'stagebridge_home_cards', $pair, $install && JobStatus::REVIEW === $job->status ? $job : null );

		if ( null !== $review && ( $count > 0 || $install || array() !== $own || $offers > 0 || $waits > 0 ) ) {
			// The button in the drawer counts every row, minus the ones left out, so it gets the whole count.
			$this->drawer( $job, $review, self::total_count( $review ) );
		}

		$this->finished();
		if ( ! $waiting ) {
			$this->recent( $pair );
		}
	}

	/**
	 * Staging exists but cannot be reached: say so and offer Reconnect, instead of starting checks that would fail.
	 *
	 * @param Pair   $pair    Pair shown.
	 * @param string $problem What StagingService::problem_of() found.
	 */
	private function unreachable( Pair $pair, string $problem ): void {
		if ( 'owner' === $problem ) {
			self::title( __( 'Whose staging site is this?', 'stagebridge' ), __( 'Your live site is not touched.', 'stagebridge' ) );
			Admin::unreachable_notice( $problem, true, $pair, $this->several );
			return;
		}
		self::title( __( 'StageBridge cannot reach staging.', 'stagebridge' ), __( 'Your live site is not touched.', 'stagebridge' ) );
		Admin::unreachable_notice( $problem, true, $pair, $this->several );
		echo '<div class="sb-sites">';
		$this->live_card( '' );
		echo wp_kses( '<div class="sb-bridge" aria-hidden="true">' . self::line() . '</div>', Markup::allowed() );
		echo '<section class="sb-site sb-site-empty" aria-labelledby="sb-staging-title"><div class="sb-shot sb-shot-empty" aria-hidden="true"></div>';
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-none" aria-hidden="true"></span><h2 id="sb-staging-title">' . esc_html( self::pair_name( $pair ) ) . '</h2><span class="sb-muted">' . esc_html__( 'Not reachable', 'stagebridge' ) . '</span></div>';
		echo '</section></div>';
	}

	/**
	 * One quiet line under "Both sites match" when plugins or themes changed their own files.
	 *
	 * @param Job|null                         $job Open check.
	 * @param array<int, array<string, mixed>> $own Rows left out by default.
	 */
	private function own_changes_line( ?Job $job, array $own ): void {
		if ( null === $job || array() === $own ) {
			return;
		}
		$text = 1 === count( $own )
			/* translators: %s: plugin or theme name. */
			? sprintf( __( '%s changed its own files.', 'stagebridge' ), (string) $own[0]['label'] )
			/* translators: %s: number of plugins and themes. */
			: sprintf( _n( '%s plugin or theme changed its own files.', '%s plugins or themes changed their own files.', count( $own ), 'stagebridge' ), number_format_i18n( count( $own ) ) );
		echo '<p class="sb-muted sb-small sb-own-changes">' . esc_html( $text ) . ' <button type="button" class="sb-btn-link sb-small" data-stagebridge-review-open="' . esc_attr( (string) $job->id ) . '" aria-controls="sb-drawer" aria-expanded="false">' . esc_html__( 'Review them', 'stagebridge' ) . '</button></p>';
	}

	/**
	 * The link under "Both sites match, apart from ..." that opens the review of the items set aside.
	 *
	 * @param Job $job Open check.
	 */
	private static function set_aside_line( Job $job ): void {
		echo '<p class="sb-muted sb-small sb-waiting-line"><button type="button" class="sb-btn-link sb-small" data-stagebridge-review-open="' . esc_attr( (string) $job->id ) . '" aria-controls="sb-drawer" aria-expanded="false">' . esc_html__( 'Review them', 'stagebridge' ) . '</button></p>';
	}

	/**
	 * Rows of a review that offer to bring back an item the destination deleted.
	 *
	 * @param array<string, mixed> $review Review data.
	 */
	public static function offers( array $review ): int {
		$count = 0;
		foreach ( (array) ( $review['groups']['bring_back'] ?? array() ) as $row ) {
			if ( is_array( $row ) && ! empty( $row['bring_back'] ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * One quiet line under "Both sites match" when items deleted on the destination can be brought back.
	 *
	 * @param Job|null $job    Open check.
	 * @param int      $offers Rows offering to bring an item back.
	 */
	private static function offers_line( ?Job $job, int $offers ): void {
		if ( null === $job || $offers < 1 ) {
			return;
		}
		$text = SyncKernel::DIRECTION_PUSH === $job->direction
			/* translators: %s: number of items. */
			? _n( '%s item deleted on live can be brought back from staging.', '%s items deleted on live can be brought back from staging.', $offers, 'stagebridge' )
			/* translators: %s: number of items. */
			: _n( '%s item deleted on staging can be brought back from live.', '%s items deleted on staging can be brought back from live.', $offers, 'stagebridge' );
		echo '<p class="sb-muted sb-small sb-bring-back-line">' . esc_html( sprintf( $text, number_format_i18n( $offers ) ) ) . ' <button type="button" class="sb-btn-link sb-small" data-stagebridge-review-open="' . esc_attr( (string) $job->id ) . '" aria-controls="sb-drawer" aria-expanded="false">' . esc_html__( 'Review them', 'stagebridge' ) . '</button></p>';
	}

	/**
	 * The question asked before checking the other direction drops an open review with its choices.
	 *
	 * @param bool $push Whether the open review is a pull from staging (push direction).
	 * @return array<string, string>
	 */
	private static function drop_confirm( bool $push ): array {
		return array( 'confirm-replace' => $push ? __( 'A pull from staging is waiting for review, with any choices made in it. Checking live instead discards that review.', 'stagebridge' ) : __( 'A push of live to staging is waiting for review, with any choices made in it. Checking staging instead discards that review.', 'stagebridge' ) );
	}

	/**
	 * Quiet lines under the title for changes left unticked (Daniel, 2026-12-06): they do not run if the person
	 * pulls or pushes now, so they are never called ready, and each line opens the review to tick them.
	 *
	 * @param Job                                                                                   $job Open check.
	 * @param array{ready: int, removals: int, switches: int, left: int, choices: int, offers: int} $now What Home counted (now()).
	 * @param bool                                                                                  $restored Whether a full restore caused these choices.
	 */
	private static function waiting_lines( Job $job, array $now, bool $restored ): void {
		$push  = SyncKernel::DIRECTION_PUSH === $job->direction;
		$lines = array();
		if ( $now['removals'] > 0 ) {
			$lines[] = sprintf(
				$push
					/* translators: %s: number of items. */
					? _n( '%s item removed on staging waits for your choice.', '%s items removed on staging wait for your choice.', $now['removals'], 'stagebridge' )
					/* translators: %s: number of items. */
					: _n( '%s item removed on live waits for your choice.', '%s items removed on live wait for your choice.', $now['removals'], 'stagebridge' ),
				number_format_i18n( $now['removals'] )
			);
		}
		if ( $now['switches'] > 0 ) {
			/* translators: %s: number of plugins. */
			$lines[] = sprintf( _n( '%s plugin switched off on staging waits for your choice.', '%s plugins switched off on staging wait for your choice.', $now['switches'], 'stagebridge' ), number_format_i18n( $now['switches'] ) );
		}
		if ( $now['choices'] > 0 ) {
			$lines[] = $restored
				/* translators: %s: number of items. */
				? sprintf( _n( '%s item differs after the full restore and waits for your choice.', '%s items differ after the full restore and wait for your choice.', $now['choices'], 'stagebridge' ), number_format_i18n( $now['choices'] ) )
				/* translators: %s: number of items. */
				: sprintf( _n( '%s item edited on both sites waits for your choice.', '%s items edited on both sites wait for your choice.', $now['choices'], 'stagebridge' ), number_format_i18n( $now['choices'] ) );
		}
		if ( $now['left'] > 0 ) {
			/* translators: %s: number of changes. */
			$lines[] = sprintf( _n( '%s change is left for later.', '%s changes are left for later.', $now['left'], 'stagebridge' ), number_format_i18n( $now['left'] ) );
		}
		foreach ( $lines as $text ) {
			echo '<p class="sb-muted sb-small sb-waiting-line">' . esc_html( $text ) . ' <button type="button" class="sb-btn-link sb-small" data-stagebridge-review-open="' . esc_attr( (string) $job->id ) . '" aria-controls="sb-drawer" aria-expanded="false">' . esc_html__( 'Review them', 'stagebridge' ) . '</button></p>';
		}
	}

	/**
	 * Name and version of the update an install job carries.
	 *
	 * @param Job $job Package install job.
	 */
	public static function install_label( Job $job ): string {
		return trim( Admin::package_name( $job ) . ' ' . (string) ( $job->scope['version'] ?? '' ) );
	}

	/**
	 * The review: what will change, the items changed on both sites first.
	 *
	 * @param Job                  $job    Job in review.
	 * @param array<string, mixed> $review Review data.
	 * @param int                  $count  Changes shown.
	 */
	private function drawer( Job $job, array $review, int $count ): void {
		$push = SyncKernel::DIRECTION_PUSH === $job->direction;
		$open = isset( $_GET['review'] ) || isset( $_GET['job'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only opens the panel.

		echo '<div id="sb-drawer" class="sb-drawer' . ( $open ? ' sb-open-on-load' : '' ) . '" hidden>';
		echo '<div class="sb-drawer-backdrop"></div>';
		echo '<div class="sb-drawer-panel" role="dialog" aria-modal="true" aria-labelledby="sb-drawer-title" tabindex="-1">';
		echo '<div class="sb-drawer-head"><div><h2 id="sb-drawer-title">' . esc_html( Admin::direction( $job ) ) . '</h2>';
		if ( $this->several && null !== $this->shown && $this->shown->id === $job->pair_id ) {
			/* translators: %s: name of the staging site. */
			echo '<p class="sb-small sb-drawer-site">' . esc_html( sprintf( __( 'Staging site: %s', 'stagebridge' ), self::pair_name( $this->shown ) ) ) . '</p>';
		}
		$install = DeploymentService::PACKAGE_INSTALL === $job->job_type;
		if ( $install ) {
			echo '<p class="sb-muted">' . esc_html(
				sprintf(
				/* translators: %s: plugin or theme name. */
					__( 'The new version replaces the folder of %s on staging. Live is not changed.', 'stagebridge' ),
					Admin::package_name( $job )
				)
			) . '</p></div>';
		} else {
			echo '<p class="sb-muted">' . esc_html( $push ? __( 'Everything listed here is copied to live.', 'stagebridge' ) : __( 'Everything listed here is copied to staging.', 'stagebridge' ) ) . '</p></div>';
		}
		echo '<button type="button" class="sb-close" data-stagebridge-review-close="1"><span aria-hidden="true">&times;</span><span class="screen-reader-text">' . esc_html__( 'Close the review', 'stagebridge' ) . '</span></button></div>';

		echo '<div class="sb-drawer-body">';
		if ( $push ) {
			echo '<p class="sb-drawer-stale sb-small" id="sb-drawer-stale" role="status" hidden>' . esc_html__( 'Staging or live changed since you opened this. Close the review to see the new changes.', 'stagebridge' ) . ' ';
			// Checking again keeps the choices made here where nothing changed since.
			echo '<button type="button" class="sb-btn-link sb-small" data-stagebridge-check="' . esc_attr( (string) $job->pair_id ) . '" data-direction="push" data-replace="' . esc_attr( (string) $job->id ) . '">' . esc_html__( 'Check again now', 'stagebridge' ) . '</button></p>';
		}
		if ( '' !== (string) ( $review['restored'] ?? '' ) ) {
			// After a full restore every difference is a choice (Daniel, 2026-11-17): say why, up front.
			echo '<div class="notice notice-info inline sb-small sb-restored-note"><p>' . esc_html( (string) $review['restored'] ) . '</p>';
			if ( '' !== (string) ( $review['restored_uuid'] ?? '' ) ) {
				// One answer for every choice the restore caused, under the same lease and selection version as a single choice.
				$keep_live    = $push ? 'keep_destination' : 'keep_source';
				$keep_staging = $push ? 'keep_source' : 'keep_destination';
				echo '<p class="sb-actions">';
				echo '<button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-restore-all="' . esc_attr( $keep_live ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $review['restored_uuid'] ) . '">' . esc_html__( 'Keep live for all', 'stagebridge' ) . '</button> ';
				echo '<button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-restore-all="' . esc_attr( $keep_staging ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $review['restored_uuid'] ) . '">' . esc_html__( 'Keep staging for all', 'stagebridge' ) . '</button>';
				echo '</p>';
			}
			echo '</div>';
		}
		$versions = (array) ( $review['versions'] ?? array() );
		if ( isset( $versions['live'], $versions['staging'] ) && '' !== (string) $versions['live'] && '' !== (string) $versions['staging'] ) {
			// Different WordPress versions (DeploymentService::defer_version_items()): why theme and setting rows start unticked.
			echo '<p class="notice notice-info inline sb-small sb-version-note" role="status">' . esc_html(
				sprintf(
					/* translators: 1: WordPress version live runs, such as 6.9.1. 2: WordPress version staging runs. */
					__( 'Live runs WordPress %1$s and staging runs WordPress %2$s. Theme and setting items that the newer WordPress made by itself are left unticked.', 'stagebridge' ),
					(string) $versions['live'],
					(string) $versions['staging']
				)
			) . '</p>';
		}
		// Only what stops something from moving is shown up front. Everything else waits, folded, under the list.
		$notes = array();
		foreach ( (array) $review['compatibility'] as $note ) {
			if ( 'error' === $note['level'] ) {
				echo '<ul class="sb-notes"><li class="stagebridge-error"><strong>' . esc_html__( 'Needs attention:', 'stagebridge' ) . '</strong> ' . esc_html( $note['message'] ) . '</li></ul>';
			} elseif ( 'warning' === $note['level'] ) {
				$notes[] = (string) $note['message'];
			}
		}

		$kept_back = array_map( 'strval', (array) ( $review['kept_back'] ?? array() ) );
		if ( array() !== $kept_back ) {
			// A choice made in the check this one replaced is never undone silently.
			echo '<p class="sb-drawer-kept sb-small" role="status">' . esc_html(
				sprintf(
					/* translators: %s: list of item names. */
					__( 'Changed since you made your choices, so left out until you look again and tick it: %s', 'stagebridge' ),
					implode( ', ', $kept_back )
				)
			) . '</p>';
		}
		// Two rows with the same name, such as two products both called "T-shirt", say which is which.
		$names = array();
		foreach ( array( 'conflicts', 'additions', 'modifications', 'merges', 'deletions' ) as $group ) {
			foreach ( (array) $review['groups'][ $group ] as $item ) {
				$names[ (string) $item['label'] ] = ( $names[ (string) $item['label'] ] ?? 0 ) + 1;
			}
		}
		foreach ( (array) $review['groups']['conflicts'] as $item ) {
			$this->conflict( $job, $item, ( $names[ (string) $item['label'] ] ?? 0 ) > 1 );
		}

		$tags = array(
			'additions'     => array( 'new', __( 'New', 'stagebridge' ) ),
			'modifications' => array( 'changed', __( 'Changed', 'stagebridge' ) ),
			'merges'        => array( 'changed', __( 'Changed', 'stagebridge' ) ),
			'deletions'     => array( 'removed', __( 'Removed', 'stagebridge' ) ),
		);
		// A plugin or theme whose version differs between the two sites is Updated, not only Changed.
		$package_versions = array();
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && isset( $manifest['package'] ) ) {
				$package_versions[ (string) $manifest['package'] ] = array( (string) ( $manifest['source_version'] ?? '' ), (string) ( $manifest['destination_version'] ?? '' ) );
			}
		}
		// A plugin's or theme's switch is a tick inside its row. Only a switch with no row of its files or settings stands alone.
		$switches = array();
		$parents  = array();
		foreach ( $tags as $group => list( $class, $tag ) ) {
			foreach ( (array) $review['groups'][ $group ] as $item ) {
				if ( 'package' !== $item['type'] ) {
					continue;
				}
				if ( 'activation' === ( $item['part'] ?? '' ) ) {
					$switches[ (string) $item['key'] ] = $item;
				} elseif ( empty( $item['self_changed'] ) ) {
					$parents[ (string) $item['key'] ] = true;
				}
			}
		}
		$listed         = false;
		$deferred       = 0;
		$removals       = 0;
		$self_rows      = array();
		$generated_rows = array();
		// An overlay removal listed with its page, post or product is one item with it.
		$folded = self::folded( $review );
		$count -= count( $folded );
		foreach ( $tags as $group => list( $class, $tag ) ) {
			foreach ( (array) $review['groups'][ $group ] as $item ) {
				$row_tag   = $tag;
				$is_switch = 'package' === $item['type'] && 'activation' === ( $item['part'] ?? '' );
				if ( $is_switch && isset( $parents[ (string) $item['key'] ] ) ) {
					// Drawn inside its plugin's or theme's row.
					if ( ! empty( $item['deferred'] ) ) {
						++$deferred;
					}
					continue;
				}
				if ( $is_switch ) {
					$row_tag = self::switch_text( (string) ( $item['switch'] ?? '' ) );
				}
				if ( in_array( $group, array( 'modifications', 'merges' ), true ) && 'package' === $item['type'] && isset( $package_versions[ (string) $item['key'] ] ) ) {
					list( $from, $to ) = $package_versions[ (string) $item['key'] ];
					if ( '' !== $from && '' !== $to && $from !== $to ) {
						$row_tag = __( 'Updated', 'stagebridge' );
					}
				}
				if ( ! $listed ) {
					echo '<fieldset class="sb-changes"><legend class="sb-changes-legend">' . esc_html__( 'Untick anything you want to leave for later', 'stagebridge' ) . '</legend><ul class="sb-items">';
					$listed = true;
				}
				$id      = 'sb-include-' . (string) $item['uuid'];
				$bundled = 'package' === $item['type'];
				// A tick that removes something from the destination: the button says how many (Daniel, 2026-12-06).
				$removal = $push && 'deletions' === $group && ! $is_switch;
				if ( ! empty( $item['deferred'] ) && ! isset( $folded[ (string) $item['uuid'] ] ) ) {
					// An overlay listed with its page, post or product is left with it, not counted again.
					++$deferred;
				}
				// Files a plugin or theme changed by itself go in their own collapsed group.
				$own       = ! empty( $item['self_changed'] );
				$generated = ! empty( $item['generated'] );
				if ( $own || $generated ) {
					ob_start();
				}
				// A row with a field list puts the list on its own line after the title and kind.
				$fielded  = ! empty( $item['field_labels'] ) && ! empty( $item['available_fields'] ) && empty( $item['deferred'] );
				$settings = $bundled && ! empty( $item['field_labels'] );
				echo '<li class="sb-item' . ( empty( $item['deferred'] ) ? '' : ' sb-item-later' ) . ( $fielded || $settings ? ' sb-item-fields' : '' ) . '">';
				if ( $generated ) {
					echo '<input type="checkbox" class="sb-include" id="' . esc_attr( $id ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-folder="' . esc_attr( (string) $item['folder'] ) . '"' . ( $removal ? ' data-removal="1"' : '' ) . ( empty( $item['closed'] ) ? '' : ' data-closed="' . esc_attr( implode( ', ', (array) $item['closed'] ) ) . '"' ) . checked( empty( $item['deferred'] ), true, false ) . '>';
				} elseif ( $bundled ) {
					// A plugin or theme is one row: all its files are pulled or left together.
					// Files a plugin changed by itself are ticked apart from its settings and switch.
					echo '<input type="checkbox" class="sb-include" id="' . esc_attr( $id ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-package="' . esc_attr( (string) $item['key'] ) . '" data-part="' . esc_attr( $own ? 'files' : ( 'activation' === ( $item['part'] ?? '' ) ? 'activation' : 'main' ) ) . '"' . ( $removal ? ' data-removal="1"' : '' ) . checked( empty( $item['deferred'] ), true, false ) . '>';
				} elseif ( '' === (string) $item['package'] ) {
					// An overlay listed with its page, post or product counts on that row: admin.js counts nothing for its tick.
					echo '<input type="checkbox" class="sb-include" id="' . esc_attr( $id ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '"' . ( $removal ? ' data-removal="1"' : '' ) . ( isset( $folded[ (string) $item['uuid'] ] ) ? ' data-with-owner="1"' : '' ) . ( empty( $item['closed'] ) ? '' : ' data-closed="' . esc_attr( implode( ', ', (array) $item['closed'] ) ) . '"' ) . checked( empty( $item['deferred'] ), true, false ) . disabled( ! empty( $item['owner_held'] ) || ! empty( $item['removal_held'] ), true, false ) . '>';
				} else {
					echo '<span class="sb-include-none" aria-hidden="true"></span>';
				}
				echo '<span class="sb-tag sb-tag-' . esc_attr( $class ) . '">' . esc_html( $row_tag ) . '</span>';
				echo '<span class="sb-item-name">';
				$name = esc_html( (string) $item['label'] );
				if ( ( $names[ (string) $item['label'] ] ?? 0 ) > 1 ) {
					$name .= self::which( $item, $push );
				}
				echo wp_kses( $bundled || '' === (string) $item['package'] ? '<label for="' . esc_attr( $id ) . '">' . $name . '</label>' : $name, Markup::allowed() );

				if ( 'plugin_setting' === $item['type'] ) {
					echo ' <span class="sb-muted sb-small">' . esc_html( (string) $item['key'] ) . '</span>';
				}
				self::target_note( $item, $push );
				self::below_note( $item, $push );
				if ( ! empty( $item['restore_note'] ) ) {
					// A removal a full restore caused starts unticked (DeploymentService::defer_restore_removals()).
					echo ' <span class="sb-muted sb-small sb-restore-note">' . esc_html( (string) $item['restore_note'] ) . '</span>';
				}
				if ( ! empty( $item['closed'] ) ) {
					// The rules that close a folder are never copied (ClosedFolders).
					/* translators: %s: names of folders, such as uploads/private. */
					echo ' <span class="sb-item-warning sb-small sb-closed-folder">' . esc_html( sprintf( __( 'Closed to visitors on staging: %s. Live has no such rule yet, so anyone who knows the address of a file could open it there.', 'stagebridge' ), implode( ', ', (array) $item['closed'] ) ) ) . '</span>';
				}
				if ( ! empty( $item['failure'] ) ) {
					// Why it failed, in words for people: the reason written for them when there is one (UserFacingFailure), else
					// DeploymentService::failure_note(). Never any other stored error text.
					echo ' <span class="sb-item-warning sb-small sb-item-failure">' . esc_html( (string) ( ! empty( $item['error_message'] ) ? $item['error_message'] : $item['failure'] ) ) . '</span>';
				}
				if ( ! empty( $item['owner_held'] ) ) {
					echo ' <span class="sb-muted sb-small">' . esc_html__( 'Held: it goes only when the page, post or product it belongs to is removed.', 'stagebridge' ) . '</span>';
				}
				if ( ! empty( $item['follows_removal'] ) ) {
					// Its translations are linked again without a removed item (GroupFollowers): one choice with that removal.
					echo ' <span class="sb-muted sb-small">' . esc_html__( 'Goes with the removal of a translation it is linked to: ticked and left out with that removal.', 'stagebridge' ) . '</span>';
				}
				if ( ! empty( $item['with_offer'] ) ) {
					echo ' <span class="sb-muted sb-small">' . esc_html__( 'Linked again to the translation brought back with it.', 'stagebridge' ) . '</span>';
				}
				if ( 'additions' === $group && in_array( $item['type'], array( ProductAdapter::TYPE, ProductAdapter::VARIATION_TYPE ), true ) ) {
					// Stock is never copied (docs/plugin-adapters.md): a new product cannot be sold yet, so its row says so, not only a folded note.
					echo ' <span class="sb-item-warning sb-small">' . esc_html( $push ? __( 'Arrives on live out of stock and cannot be sold until you set its stock there.', 'stagebridge' ) : __( 'Arrives on staging out of stock and cannot be sold until you set its stock there.', 'stagebridge' ) ) . '</span>';
				}
				if ( $generated ) {
					echo ' <span class="sb-muted sb-small">' . esc_html(
						sprintf(
						/* translators: %s: number of files. */
							_n( '%s file', '%s files', (int) $item['files'], 'stagebridge' ),
							number_format_i18n( (int) $item['files'] )
						)
					) . '</span>';
				} elseif ( $bundled ) {
					echo ( 'deletions' === $group ? ', ' : ' ' ) . '<span class="sb-muted sb-small">' . esc_html( self::versions( $item ) ) . '</span>';
				} elseif ( ! empty( $item['media_files'] ) ) {
					// An image with its size files is one row and one tick (DeploymentService::group_media_files()).
					echo ' <span class="sb-muted sb-small">' . esc_html(
						sprintf(
						/* translators: %s: number of files. */
							_n( '%s file', '%s files', (int) $item['media_files'], 'stagebridge' ),
							number_format_i18n( (int) $item['media_files'] )
						)
					) . '</span>';
				}
				if ( $push && 'deletions' !== $group && ! empty( $item['dropped'] ) ) {
					// Counted on the button as a removal (DeploymentService::tally()), so the row says what goes.
					/* translators: %s: number of files. */
					echo ' <span class="sb-muted sb-small sb-dropped-files">' . esc_html( sprintf( _n( 'Removes %s old file from live that staging no longer has.', 'Removes %s old files from live that staging no longer has.', (int) $item['dropped'], 'stagebridge' ), number_format_i18n( (int) $item['dropped'] ) ) ) . '</span>';
				}
				if ( 'merges' === $group && array() !== $item['fields'] ) {
					echo ' <span class="sb-muted sb-small">' . esc_html( implode( ', ', (array) $item['fields'] ) ) . '</span>';
				}
				if ( array() !== (array) $item['warnings'] ) {
					// The notes under the list say these items are marked here.
					echo ' <span class="sb-item-mark">' . esc_html__( 'See the notes below', 'stagebridge' ) . '</span>';
				}
				foreach ( (array) $item['warnings'] as $warning ) {
					$note_label = (string) $item['label'];
					if ( 'plugin_setting' === $item['type'] ) {
						/* translators: 1: readable setting name, 2: exact option name, to distinguish identical labels. */
						$note_label = sprintf( __( '%1$s (%2$s)', 'stagebridge' ), $note_label, (string) $item['key'] );
					}
					/* translators: 1: an item name, 2: what is said about it. */
					$notes[] = sprintf( __( '%1$s: %2$s', 'stagebridge' ), $note_label, (string) $warning );
				}
				echo '</span><span class="sb-item-kind">' . esc_html( $generated ? __( 'Plugin files', 'stagebridge' ) : self::kind( $item ) ) . '</span>';
				if ( $settings ) {
					self::setting_fields( (array) $item['field_labels'] );
					if ( ! empty( $item['removing'] ) ) {
						self::removing_names( (array) $item['removing'], $push );
					}
				} elseif ( $fielded ) {
					$labels = (array) $item['field_labels'];
					$legend = isset( $item['legend'] ) && is_string( $item['legend'] ) && '' !== $item['legend'] ? $item['legend'] : __( 'Fields to copy', 'stagebridge' );
					// Everything of a new item is copied, so its fields wait folded under one row.
					$fold = 'additions' === $group;
					if ( $fold ) {
						$total = count( (array) $item['available_fields'] );
						/* translators: %s: number of fields. */
						echo '<details class="sb-new-fields"><summary>' . esc_html( sprintf( _n( '%s field, all copied', '%s fields, all copied', $total, 'stagebridge' ), number_format_i18n( $total ) ) ) . '</summary>';
					}
					echo '<fieldset class="sb-product-fields" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '"><legend>' . esc_html( $legend ) . '</legend>';
					foreach ( (array) $item['available_fields'] as $field ) {
						echo '<label><input type="checkbox" class="sb-product-field" value="' . esc_attr( (string) $field ) . '"' . checked( in_array( $field, (array) $item['selected_fields'], true ), true, false ) . '> ' . esc_html( $labels[ $field ] ?? (string) $field ) . '</label> ';
					}
					echo '</fieldset>';
					if ( $fold ) {
						echo '</details>';
					}
				}
				if ( $own && $bundled && (int) $item['files'] <= \StageBridge\Deploy\IgnoredSelfChanges::MAX_FILES ) {
					// Hides this plugin's own changes in later checks while both versions stay as they are (Daniel, 2026-11-22).
					echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-ignore-self="' . esc_attr( (string) $item['key'] ) . '" data-pair="' . esc_attr( (string) $job->pair_id ) . '" data-job="' . esc_attr( (string) $job->id ) . '">' . esc_html__( 'Ignore', 'stagebridge' ) . Admin::context( (string) $item['label'] ) . '</button>', Markup::allowed() );
				}
				if ( $bundled && ! $own && ! $is_switch && isset( $switches[ (string) $item['key'] ] ) && ! empty( $switches[ (string) $item['key'] ]['removal'] ) ) {
					// Deleted on staging: its switch follows its removal, one choice for both (Daniel, 2026-12-06).
					echo '<span class="sb-item-sub sb-muted sb-small">' . esc_html__( 'Switched off on live only if you tick its removal.', 'stagebridge' ) . '</span>';
					echo wp_kses( self::switch_off_note( $push ), Markup::allowed() );
				} elseif ( $bundled && ! $own && ! $is_switch && isset( $switches[ (string) $item['key'] ] ) ) {
					$sub = $switches[ (string) $item['key'] ];
					$sid = 'sb-include-' . (string) $sub['uuid'];
					echo '<span class="sb-item-sub"><input type="checkbox" class="sb-include" id="' . esc_attr( $sid ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-package="' . esc_attr( (string) $sub['key'] ) . '" data-part="activation"' . checked( empty( $sub['deferred'] ), true, false ) . '> <label for="' . esc_attr( $sid ) . '">' . esc_html( self::switch_text( (string) ( $sub['switch'] ?? '' ) ) ) . '</label></span>';
					if ( 'off' === ( $sub['switch'] ?? '' ) ) {
						echo wp_kses( self::switch_off_note( $push, true ), Markup::allowed() );
					}
				} elseif ( $is_switch && 'off' === ( $item['switch'] ?? '' ) ) {
					echo wp_kses( self::switch_off_note( $push, true ), Markup::allowed() );
				}
				echo '</li>';
				if ( $generated ) {
					$generated_rows[] = (string) ob_get_clean();
				} elseif ( $own ) {
					$self_rows[] = (string) ob_get_clean();
				}
			}
		}
		if ( $listed ) {
			echo '</ul>';
			if ( array() !== $self_rows ) {
				echo '<details class="sb-fyi sb-self-changed"><summary>' . esc_html(
					/* translators: %s: number of plugins and themes. */
					sprintf( _n( 'Changed by the plugin itself: %s plugin or theme', 'Changed by the plugin itself: %s plugins or themes', count( $self_rows ), 'stagebridge' ), number_format_i18n( count( $self_rows ) ) )
				) . '</summary><p class="sb-muted sb-small">' . esc_html__( 'The version is the same on both sites, so a plugin or theme changed these files by itself. They are left out unless you tick them.', 'stagebridge' ) . '</p><ul class="sb-items">';
				echo wp_kses( implode( '', $self_rows ), Markup::allowed() );
				echo '</ul></details>';
			}
			if ( array() !== $generated_rows ) {
				echo '<details class="sb-fyi sb-generated"><summary>' . esc_html__( 'Files a plugin may have generated', 'stagebridge' ) . '</summary><p class="sb-muted sb-small">' . esc_html__( 'These files are in a plugin’s own uploads folder and are not in the Media Library, so they are left out unless you tick them.', 'stagebridge' ) . '</p><ul class="sb-items">';
				echo wp_kses( implode( '', $generated_rows ), Markup::allowed() );
				echo '</ul></details>';
			}
			echo '</fieldset>';
		}
		$bringing = self::bring_back( $job, (array) ( $review['groups']['bring_back'] ?? array() ) );
		self::ignored_summary( $review );

		$kept = (int) $review['totals']['destination_only'];
		if ( $kept > 0 ) {
			echo '<p class="sb-muted sb-small">' . esc_html(
				$push
					/* translators: %s: number of items. */
					? sprintf( _n( '%s item exists only on live. It is kept as it is.', '%s items exist only on live. They are kept as they are.', $kept, 'stagebridge' ), number_format_i18n( $kept ) )
					/* translators: %s: number of items. */
					: sprintf( _n( '%s item exists only on staging. It is kept as it is.', '%s items exist only on staging. They are kept as they are.', $kept, 'stagebridge' ), number_format_i18n( $kept ) )
			) . '</p>';
		}
		self::kept_files( (array) ( $job->metrics[ \StageBridge\Kernel\PictureFiles::KEPT ] ?? array() ), $push );
		if ( '' !== (string) ( $review['htaccess'] ?? '' ) ) {
			echo '<p class="sb-muted sb-small sb-htaccess">' . esc_html( (string) $review['htaccess'] ) . '</p>';
		}
		self::held_note( $review );
		$blocked = array_values(
			array_filter(
				(array) $review['groups']['blocked'],
				static function ( $item ): bool {
					return is_array( $item ) && empty( $item['blocked_only'] ) && empty( $item['held_with_owner'] ) && empty( $item['parent_held'] );
				}
			)
		);
		self::owner_held_note( $review );
		self::parent_held_note( $review, $push );
		if ( array() !== $blocked ) {
			echo '<details class="sb-blocked"><summary>' . esc_html(
				/* translators: %s: number of items. */
				sprintf( _n( '%s item is left as it is because a plugin it needs is missing', '%s items are left as they are because a plugin they need is missing', count( $blocked ), 'stagebridge' ), number_format_i18n( count( $blocked ) ) )
			) . '</summary><ul class="sb-items">';
			foreach ( $blocked as $item ) {
				echo '<li class="sb-item"><span class="sb-item-name">' . esc_html( (string) $item['label'] ) . ' <span class="sb-muted sb-small">' . esc_html( (string) $item['blocked'] ) . '</span></span><span class="sb-item-kind">' . esc_html( self::kind( $item, false ) ) . '</span></li>';
			}
			echo '</ul></details>';
		}
		if ( $review['truncated'] ) {
			/* translators: %d: number of items. */
			echo '<p class="sb-muted sb-small">' . esc_html( sprintf( __( 'Only the first %d items of each kind are listed. Everything is copied.', 'stagebridge' ), DeploymentService::REVIEW_LIMIT ) ) . '</p>';
		}
		if ( array() !== $notes ) {
			echo '<details class="sb-fyi"><summary>' . esc_html(
				/* translators: %s: number of notes. */
				Admin::review_notes( $push, count( $notes ) )
			) . '</summary><ul>';
			foreach ( array_unique( $notes ) as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';

		// The button counts the ticked changes only. Choices for items changed on both sites are
		// saved by the same click, so with nothing ticked it still saves them (browser retest on ec5e353).
		// A choice that takes the source version is a change: the progress and the result count it so.
		$taking = 0;
		foreach ( (array) ( $review['groups']['conflicts'] ?? array() ) as $row ) {
			if ( self::takes_source( $row ) ) {
				++$taking;
			}
		}
		$conflicts  = (int) ( $review['totals']['conflicts'] ?? 0 );
		$choices    = max( 0, $conflicts - $taking );
		$included   = max( 0, $count - $deferred - $conflicts ) + $taking + $bringing;
		$may_remove = array() !== (array) $review['groups']['deletions'] || array() !== (array) $review['groups']['conflicts'] || array() !== (array) $review['groups']['modifications'] || array() !== (array) $review['groups']['merges'];
		if ( $push && $may_remove && DeploymentService::PACKAGE_INSTALL !== $job->job_type ) {
			// Everything the pull will remove from live, as the server counts it (DeploymentService::tally()).
			// Only additions remove nothing, so a review of those alone reads no more.
			try {
				$removals = $this->deployments->tally( $job->id )['removals'];
			} catch ( Refusal $e ) {
				$removals = 0;
			}
		}
		$label = DeploymentService::PACKAGE_INSTALL === $job->job_type ? __( 'Install on staging', 'stagebridge' ) : ( 0 === $included && ( $choices > 0 || $deferred > 0 ) ? __( 'Save the choices, change nothing else', 'stagebridge' ) : self::approve_text( $push, $included, $removals ) );
		echo '<div class="sb-drawer-foot">';
		// admin.js fills these: a choice still saving, or one that could not be saved and keeps the button off.
		echo '<p class="stagebridge-error sb-small" id="sb-drawer-error" role="alert" hidden></p>';
		echo '<p class="sb-muted sb-small sb-center" id="sb-drawer-saving" role="status" hidden>' . esc_html__( 'Saving your choices…', 'stagebridge' ) . '</p>';
		echo '<button type="button" class="sb-btn sb-btn-primary sb-btn-large sb-btn-block" data-stagebridge-approve="' . esc_attr( (string) $job->id ) . '" data-direction="' . esc_attr( $push ? 'pull' : 'push' ) . '" data-count="' . esc_attr( (string) $included ) . '" data-choices="' . esc_attr( (string) $choices ) . '" data-left="' . esc_attr( (string) $deferred ) . '" data-removals="' . esc_attr( (string) $removals ) . '" data-selection="' . esc_attr( (string) DeploymentService::selection( $job ) ) . '"' . ( empty( $review['closed'] ) ? '' : ' data-closed="' . esc_attr( implode( ', ', (array) $review['closed'] ) ) . '"' ) . disabled( $included < 1 && $choices < 1 && $deferred < 1, true, false ) . '>' . esc_html( $label ) . '</button>';
		$days = RecoverySettings::load()->checkpoint_days();
		/* translators: %d: number of days. */
		echo '<p class="sb-muted sb-small sb-center">' . esc_html( sprintf( _n( 'A safety copy is saved first. You can undo this for %d day, as long as you keep this staging site.', 'A safety copy is saved first. You can undo this for %d days, as long as you keep this staging site.', $days, 'stagebridge' ), $days ) ) . '</p>';
		echo '<button type="button" class="sb-btn-link sb-small sb-center" data-stagebridge-cancel="' . esc_attr( (string) $job->id ) . '">' . esc_html__( 'Not now, discard this check', 'stagebridge' ) . '</button>';
		echo '</div></div></div>';
	}

	/**
	 * The pull or push button's words: how many changes, and how many of them remove something.
	 *
	 * @param bool $push     Whether it pulls into live.
	 * @param int  $changes  Ticked changes.
	 * @param int  $removals Ticked changes that remove an item from the destination.
	 */
	public static function approve_text( bool $push, int $changes, int $removals ): string {
		$text = sprintf(
			$push
				/* translators: %s: number of changes. */
				? _n( 'Pull %s change into live', 'Pull %s changes into live', $changes, 'stagebridge' )
				/* translators: %s: number of changes. */
				: _n( 'Push %s change to staging', 'Push %s changes to staging', $changes, 'stagebridge' ),
			number_format_i18n( $changes )
		);
		if ( ! $push || $removals < 1 ) {
			// Only a pull into live asks about removals: a push to staging is a copy of live.
			return $text;
		}
		/* translators: %s: number of items removed. */
		$removing = sprintf( _n( 'removing %s item', 'removing %s items', $removals, 'stagebridge' ), number_format_i18n( $removals ) );
		/* translators: 1: what the button pulls or pushes, such as "Pull 3 changes into live", 2: how many items it removes, such as "removing 1 item". */
		return sprintf( _x( '%1$s, %2$s', 'pull or push button with removals', 'stagebridge' ), $text, $removing );
	}

	/**
	 * Items deleted on the destination and kept unchanged on the source, each with an unticked box to bring
	 * it back (Daniel, 2026-12-06, DeploymentService::settle_offers()). A row that cannot be brought back
	 * says why and has no box.
	 *
	 * @param Job                              $job  Job in review.
	 * @param array<int, array<string, mixed>> $rows Rows of the bring_back group.
	 * @return int Rows ticked.
	 */
	private static function bring_back( Job $job, array $rows ): int {
		if ( array() === $rows ) {
			return 0;
		}
		$push   = SyncKernel::DIRECTION_PUSH === $job->direction;
		$ticked = 0;
		echo '<fieldset class="sb-changes sb-bring-back"><legend class="sb-changes-legend">' . esc_html( $push ? __( 'Deleted on live', 'stagebridge' ) : __( 'Deleted on staging', 'stagebridge' ) ) . '</legend>';
		echo '<p class="sb-muted sb-small">' . esc_html( $push ? __( 'These were deleted on live and are unchanged on staging. They stay deleted unless you tick one to bring it back.', 'stagebridge' ) : __( 'These were deleted on staging and are unchanged on live. They stay deleted unless you tick one to bring it back.', 'stagebridge' ) ) . '</p><ul class="sb-items">';
		foreach ( $rows as $item ) {
			$label = (string) ( $item['label'] ?? '' );
			/* translators: %s: item name. */
			$title   = sprintf( $push ? __( 'Deleted on live: %s', 'stagebridge' ) : __( 'Deleted on staging: %s', 'stagebridge' ), $label );
			$offered = ! empty( $item['bring_back'] );
			$later   = ! $offered || ! empty( $item['deferred'] );
			echo '<li class="sb-item' . ( $later ? ' sb-item-later' : '' ) . '">';
			if ( $offered ) {
				$id = 'sb-include-' . (string) $item['uuid'];
				echo '<input type="checkbox" class="sb-include" id="' . esc_attr( $id ) . '" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '" data-bring-back="1"' . checked( empty( $item['deferred'] ), true, false ) . '>';
				if ( empty( $item['deferred'] ) ) {
					++$ticked;
				}
			} else {
				echo '<span class="sb-include-none" aria-hidden="true"></span>';
			}
			echo '<span class="sb-item-name">' . esc_html( $title );
			if ( $offered ) {
				echo ' <label for="' . esc_attr( 'sb-include-' . (string) $item['uuid'] ) . '" class="sb-small">' . wp_kses( esc_html( $push ? __( 'Bring back from staging', 'stagebridge' ) : __( 'Bring back from live', 'stagebridge' ) ) . Admin::context( $label ), Markup::allowed() ) . '</label>';
				foreach ( (array) ( $item['warnings'] ?? array() ) as $warning ) {
					// Such as a members plugin that limits it on staging only.
					echo ' <span class="sb-item-warning sb-small">' . esc_html( (string) $warning ) . '</span>';
				}
				foreach ( (array) ( $item['keeps_links'] ?? array() ) as $kept ) {
					// A translation a person linked elsewhere stays where it is (GroupFollowers::KEEPS).
					/* translators: %s: title of a translation. */
					$note = $push ? __( '%s stays with its current translation on live.', 'stagebridge' ) : __( '%s stays with its current translation on staging.', 'stagebridge' );
					echo ' <span class="sb-muted sb-small">' . esc_html( sprintf( $note, (string) $kept ) ) . '</span>';
				}
				if ( ! empty( $item['new_number'] ) ) {
					echo ' <span class="sb-item-warning">' . esc_html( self::new_number_note() ) . '</span>';
				}
			} else {
				echo ' <span class="sb-muted sb-small">' . esc_html( self::not_offered_text( $item, $push ) ) . '</span>';
			}
			echo '</span><span class="sb-item-kind">' . esc_html( self::kind( $item ) ) . '</span></li>';
		}
		echo '</ul></fieldset>';
		return $ticked;
	}

	/**
	 * What a row says about a page that was deleted for good on live and would be made again there.
	 */
	private static function new_number_note(): string {
		return __( 'It was deleted for good on live, so it would come back there under a new number. If another plugin decides who may see it, that rule may not fit it any more. Check who can see it right after the pull.', 'stagebridge' );
	}

	/**
	 * Why a deleted item is not offered to bring back.
	 *
	 * @param array<string, mixed> $item Row.
	 * @param bool                 $push Whether it pulls into live.
	 */
	private static function not_offered_text( array $item, bool $push ): string {
		if ( BringBack::REFUSED === ( $item['bring_back_blocked'] ?? '' ) ) {
			/* translators: %s: why the site would refuse it, for example that it already has a translation in that language. */
			return sprintf( __( 'Not offered: %s', 'stagebridge' ), (string) ( $item['refusal'] ?? '' ) );
		}
		if ( 'menu' === ( $item['type'] ?? '' ) ) {
			return $push ? __( 'Not offered, because another menu on live has the same name.', 'stagebridge' ) : __( 'Not offered, because another menu on staging has the same name.', 'stagebridge' );
		}
		return $push ? __( 'Not offered, because another item on live has the same name.', 'stagebridge' ) : __( 'Not offered, because another item on staging has the same name.', 'stagebridge' );
	}

	/**
	 * Settings copied with a package; its checkbox selects them together.
	 *
	 * @param array<string, string> $labels Readable names keyed by exact option name.
	 */
	private static function setting_fields( array $labels ): void {
		echo '<ul class="sb-product-fields sb-setting-fields sb-small">';
		foreach ( $labels as $key => $label ) {
			/* translators: %s: exact option name of a plugin setting, such as woocommerce_currency. */
			$name = sprintf( __( 'Option name: %s', 'stagebridge' ), (string) $key );
			echo '<li>' . esc_html( $label ) . ' <span class="sb-muted sb-small sb-option-name">' . esc_html( $name ) . '</span></li>';
		}
		echo '</ul>';
	}

	/**
	 * The settings a plugin's row removes from the destination, by option name: the first ten and a count of the rest.
	 *
	 * @param array<int|string, mixed> $names     Exact option names, sorted.
	 * @param bool                     $into_live Whether the destination is live (a pull), not staging.
	 */
	private static function removing_names( array $names, bool $into_live ): void {
		$names = array_values( array_map( 'strval', $names ) );
		$shown = array_slice( $names, 0, self::REMOVING_SHOWN );
		$more  = count( $names ) - count( $shown );
		echo '<p class="sb-removing-names sb-muted sb-small"><span class="sb-removing-lead">' . esc_html( $into_live ? __( 'Removes from live:', 'stagebridge' ) : __( 'Removes from staging:', 'stagebridge' ) ) . '</span> ';
		echo esc_html( implode( ', ', $shown ) );
		if ( $more > 0 ) {
			/* translators: %s: number of further option names not listed. */
			echo esc_html( ' ' . sprintf( _n( 'and %s more', 'and %s more', $more, 'stagebridge' ), number_format_i18n( $more ) ) );
		}
		echo '</p>';
	}

	/**
	 * Whether a conflict's saved choice copies the source version, so it counts as a change.
	 *
	 * @param array<string, mixed> $item Conflict row.
	 */
	private static function takes_source( array $item ): bool {
		return in_array( (string) ( $item['resolution'] ?? '' ), array( \StageBridge\Kernel\Jobs\Resolution::KEEP_SOURCE, \StageBridge\Kernel\Jobs\Resolution::CONFIRM_DELETION ), true );
	}

	/**
	 * One item changed on both sites, with the choice of which version to keep.
	 *
	 * @param Job                  $job       Job in review.
	 * @param array<string, mixed> $item      Conflict item.
	 * @param bool                 $same_name Whether another row has the same name.
	 */
	private function conflict( Job $job, array $item, bool $same_name = false ): void {
		$push    = SyncKernel::DIRECTION_PUSH === $job->direction;
		$name    = 'sb-resolve-' . (string) $item['uuid'];
		$choices = array(
			'keep_source'      => $push ? __( 'Use staging', 'stagebridge' ) : __( 'Use live', 'stagebridge' ),
			'keep_destination' => $push ? __( 'Keep live', 'stagebridge' ) : __( 'Keep staging', 'stagebridge' ),
			'skip'             => __( 'Decide later', 'stagebridge' ),
		);

		echo '<fieldset class="sb-conflict" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '" data-takes="' . ( self::takes_source( $item ) ? '1' : '0' ) . '">';
		$bundled = 'package' === $item['type'];
		echo '<legend><span class="sb-item-name">' . wp_kses( esc_html( (string) $item['label'] ) . ( $same_name ? self::which( $item, SyncKernel::DIRECTION_PUSH === $job->direction ) : '' ), Markup::allowed() );
		if ( 'plugin_setting' === $item['type'] ) {
			echo ' <span class="sb-muted sb-small">' . esc_html( (string) $item['key'] ) . '</span>';
		} elseif ( $bundled ) {
			// The versions are told in the sentence below, by site: "4.4.1 to 4.3.6" would read as a change that is not planned.
			echo ' <span class="sb-muted sb-small">' . esc_html( self::versions( $item, false ) ) . '</span>';
		}
		echo '</span> <span class="sb-item-kind">' . esc_html( self::kind( $item ) ) . '</span></legend>';
		if ( $bundled && ! empty( $item['field_labels'] ) ) {
			self::setting_fields( (array) $item['field_labels'] );
		}
		echo '<p class="sb-small">' . esc_html( self::parent_conflict_text( $item, $push ) ?? self::undo_conflict_text( $item, $push ) ?? self::conflict_text( (string) $item['conflict_type'], $push ) ) . '</p>';
		self::target_note( $item, $push );
		self::below_note( $item, $push );
		if ( ! empty( $item['new_number'] ) && '' === (string) ( $item['twin'] ?? '' ) ) {
			echo '<p class="sb-small sb-item-warning">' . esc_html( self::new_number_note() ) . '</p>';
		}
		$which = $bundled ? self::conflict_versions( $item, $push ) : '';
		if ( '' !== $which ) {
			echo '<p class="sb-small sb-muted">' . esc_html( $which ) . '</p>';
		}
		if ( $push && $bundled && '' !== (string) ( $item['to'] ?? '' ) && ! empty( $item['dropped'] ) ) {
			// Once chosen, the button counts it as a removal (DeploymentService::tally()), so the choice says what goes.
			/* translators: %s: number of files. */
			echo '<p class="sb-small sb-muted sb-dropped-files">' . esc_html( sprintf( _n( 'Use staging also removes %s old file from live that staging no longer has.', 'Use staging also removes %s old files from live that staging no longer has.', (int) $item['dropped'], 'stagebridge' ), number_format_i18n( (int) $item['dropped'] ) ) ) . '</p>';
		}
		if ( '' !== (string) ( $item['twin'] ?? '' ) ) {
			// Putting it there would make a second one with the same name: never offered.
			unset( $choices['keep_source'] );
		}
		echo '<div class="sb-seg">';
		foreach ( $choices as $value => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( (string) $item['resolution'], $value, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		echo '</div>';
		if ( $bundled ) {
			// The choice always covers every file of the plugin or theme.
			echo '<input type="hidden" class="sb-whole-group" value="1">';
		} else {
			echo '<details class="sb-versions" data-job="' . esc_attr( (string) $job->id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '" data-source="' . esc_attr( $push ? __( 'Staging', 'stagebridge' ) : __( 'Live', 'stagebridge' ) ) . '" data-destination="' . esc_attr( $push ? __( 'Live', 'stagebridge' ) : __( 'Staging', 'stagebridge' ) ) . '"><summary>' . esc_html__( 'Show both versions', 'stagebridge' ) . '</summary><div class="sb-versions-body"></div></details>';
		}
		echo '<span class="sb-conflict-state sb-small" role="status" aria-live="polite"></span>';
		echo '</fieldset>';
	}

	/**
	 * Kind of a review row: its adapter's own label (ReviewLabels), else the generic name.
	 *
	 * @param array<string,mixed> $item    Review row.
	 * @param bool                $subtype Use the post type of a post, when known.
	 */
	private static function kind( array $item, bool $subtype = true ): string {
		if ( isset( $item['type_label'] ) && is_string( $item['type_label'] ) && '' !== $item['type_label'] ) {
			return $item['type_label'];
		}
		return Admin::type( (string) ( $item['type'] ?? '' ), (string) ( $item['key'] ?? '' ), $subtype ? (string) ( $item['subtype'] ?? '' ) : '' );
	}

	/**
	 * Version change of a bundled plugin or theme, for example "8.9.1 to 9.0.2" or "1,214 files".
	 *
	 * @param array<string, mixed> $item    Bundled review entry.
	 * @param bool                 $changes Whether a different version on the two sites reads as "8.9.1 to 9.0.2". A conflict says it by site instead.
	 */
	private static function versions( array $item, bool $changes = true ): string {
		$from    = (string) ( $item['from'] ?? '' );
		$to      = (string) ( $item['to'] ?? '' );
		$files   = (int) ( $item['files'] ?? 0 );
		$parts   = array();
		$removed = (bool) ( $item['removed'] ?? ( '' !== $from && '' === $to ) );
		if ( $changes && '' !== $from && '' !== $to && $from !== $to ) {
			/* translators: 1: version on the destination, 2: version on the source. */
			$parts[] = sprintf( __( '%1$s to %2$s', 'stagebridge' ), $from, $to );
		} elseif ( '' !== $to && '' === $from && $files > 0 ) {
			/* translators: %s: version. */
			$parts[] = sprintf( __( 'version %s', 'stagebridge' ), $to );
		} elseif ( $files > 0 && ! $removed ) {
			/* translators: %s: number of files. */
			$parts[] = sprintf( _n( '%s file changed', '%s files changed', $files, 'stagebridge' ), number_format_i18n( $files ) );
		}

		$settings = (int) ( $item['settings'] ?? 0 );
		if ( $settings > 0 ) {
			/* translators: %s: number of settings. */
			$parts[] = sprintf( _n( 'with %s setting', 'with %s settings', $settings, 'stagebridge' ), number_format_i18n( $settings ) );
		}
		$tables = (int) ( $item['tables'] ?? 0 );
		if ( $tables > 0 ) {
			/* translators: %s: number of database tables. */
			$parts[] = sprintf( _n( 'and %s table', 'and %s tables', $tables, 'stagebridge' ), number_format_i18n( $tables ) );
		}
		if ( $removed ) {
			$parts[] = self::switch_text( 'off' );
		} elseif ( '' !== self::switch_text( (string) ( $item['switch'] ?? '' ) ) ) {
			$parts[] = self::switch_text( (string) $item['switch'] );
		}
		return implode( ', ', $parts );
	}

	/**
	 * What switching a plugin on or off, or changing the active theme, is called.
	 *
	 * @param string $state on, off or theme.
	 */
	private static function switch_text( string $state ): string {
		$text = array(
			'on'    => __( 'will be switched on', 'stagebridge' ),
			'off'   => __( 'will be switched off', 'stagebridge' ),
			'theme' => __( 'becomes the active theme', 'stagebridge' ),
		);
		return $text[ $state ] ?? '';
	}

	/**
	 * What switching a plugin off on live can do that this review cannot show (cwaj.org, 2026-12: a plugin deleted
	 * its own page and 22,000 revisions). On staging only the list of active plugins changes, so nothing is said there.
	 *
	 * @param bool $push Whether staging is copied to live.
	 * @param bool $own  Whether the switch has a tick of its own, which starts unticked (Daniel, 2026-12-22).
	 */
	private static function switch_off_note( bool $push, bool $own = false ): string {
		return $push ? '<span class="sb-item-warning sb-small sb-switch-note">' . ( $own ? esc_html__( 'Left out unless you tick it.', 'stagebridge' ) . ' ' : '' ) . esc_html__( 'Switching a plugin off runs its own clean up code on live. That can delete pages or data the plugin made, and this review cannot show it. Undo switches the plugin on again but may not bring those back.', 'stagebridge' ) . '</span>' : '';
	}

	/**
	 * The versions of a plugin or theme in conflict, by site, and what choosing the source would do.
	 *
	 * Nothing is copied until a person chooses, so it never reads as a change that is planned. This holds after a full restore too,
	 * when the two sites can hold different versions of a plugin.
	 *
	 * @param array<string, mixed> $item Bundled conflict row, with from (destination) and to (source) versions.
	 * @param bool                 $push Whether staging is copied to live.
	 * @return string The sentences, or an empty string when the versions are unknown or equal.
	 */
	private static function conflict_versions( array $item, bool $push ): string {
		$destination = (string) ( $item['from'] ?? '' );
		$source      = (string) ( $item['to'] ?? '' );
		if ( '' === $destination || '' === $source || $destination === $source ) {
			return '';
		}
		$text = $push
			/* translators: 1: version on live, 2: version on staging. */
			? sprintf( __( 'Live has version %1$s and staging has version %2$s.', 'stagebridge' ), $destination, $source )
			/* translators: 1: version on staging, 2: version on live. */
			: sprintf( __( 'Staging has version %1$s and live has version %2$s.', 'stagebridge' ), $destination, $source );
		$take = $push
			/* translators: %s: version on staging. */
			? sprintf( __( 'Nothing is copied unless you choose Use staging, which would put version %s on live.', 'stagebridge' ), $source )
			/* translators: %s: version on live. */
			: sprintf( __( 'Nothing is copied unless you choose Use live, which would put version %s on staging.', 'stagebridge' ), $source );
		return $text . ' ' . $take;
	}

	/**
	 * Why a menu that holds changed items is a conflict (Planner::follow_parents()), or why a held setting or dependant waits, null for any other conflict.
	 *
	 * @param array<string, mixed> $item Conflict row.
	 * @param bool                 $push Whether staging is copied to live.
	 */
	public static function parent_conflict_text( array $item, bool $push ): ?string {
		$held_by = (string) ( $item['held_by'] ?? '' );
		if ( 'plugin_setting' === ( $item['type'] ?? '' ) && 'group_held' === ( $item['conflict_type'] ?? '' ) ) {
			// A setting is not a file: it waits for its own plugin or theme (PackageChanges::plan()).
			return '' === $held_by
				? __( 'Held back because a file of its plugin or theme needs a decision.', 'stagebridge' )
				: sprintf(
					/* translators: %s: name of the parent theme or required plugin. */
					__( 'Held back because its plugin or theme needs %s, which is held back for a decision.', 'stagebridge' ),
					$held_by
				);
		}
		if ( '' !== $held_by && 'group_held' === ( $item['conflict_type'] ?? '' ) ) {
			return sprintf(
				/* translators: %s: name of the parent theme or required plugin. */
				__( 'Held back because it needs %s, which is held back for a decision.', 'stagebridge' ),
				$held_by
			);
		}
		$twin = (string) ( $item['twin'] ?? '' );
		if ( '' !== $twin && ! empty( $item['twin_removed'] ) ) {
			return sprintf(
				$push
					/* translators: %s: title of the other one on live. */
					? __( 'Live still has another one named %s, which is removed this time. To put this one on live, choose Decide later here and check again afterwards.', 'stagebridge' )
					/* translators: %s: title of the other one on staging. */
					: __( 'Staging still has another one named %s, which is removed this time. To put this one on staging, choose Decide later here and check again afterwards.', 'stagebridge' ),
				$twin
			);
		}
		if ( '' !== $twin && ! in_array( $item['type'] ?? '', array( '', 'menu' ), true ) ) {
			return sprintf(
				$push
					/* translators: %s: title of the other one on live. */
					? __( 'Live already has another one named %s that was not copied from staging. Putting this one on live would make a second one, so it is not offered. Keep live leaves live as it is. To copy it anyway, rename or remove one of the two and check again.', 'stagebridge' )
					/* translators: %s: title of the other one on staging. */
					: __( 'Staging already has another one named %s that was not copied from live. Putting this one on staging would make a second one, so it is not offered. Keep staging leaves staging as it is. To copy it anyway, rename or remove one of the two and check again.', 'stagebridge' ),
				$twin
			);
		}
		if ( '' !== $twin ) {
			return sprintf(
				$push
					/* translators: %s: name of the other menu on live. */
					? __( 'Live already has another menu named %s that was not copied from staging. Putting this one on live would make a second menu, so it is not offered. Keep live leaves live as it is. To copy it anyway, rename or remove one of the two menus and check again.', 'stagebridge' )
					/* translators: %s: name of the other menu on staging. */
					: __( 'Staging already has another menu named %s that was not copied from live. Putting this one on staging would make a second menu, so it is not offered. Keep staging leaves staging as it is. To copy it anyway, rename or remove one of the two menus and check again.', 'stagebridge' ),
				$twin
			);
		}
		$comments = (int) ( $item['visitor_comments'] ?? 0 );
		if ( $push && $comments > 0 && 'delete_vs_modify' === ( $item['conflict_type'] ?? '' ) ) {
			// Only live's adapters count comments (HoldsVisitorComments), so this is only ever a copy into live.
			return sprintf(
				/* translators: %d: number of comments. */
				_n( 'Deleted on staging, but it has %d comment on live, which staging does not have. Use staging moves it to the trash on live with its comments, and they are deleted for good when the trash is emptied. Keep live keeps it with its comments.', 'Deleted on staging, but it has %d comments on live, which staging does not have. Use staging moves it to the trash on live with its comments, and they are deleted for good when the trash is emptied. Keep live keeps it with its comments.', $comments, 'stagebridge' ),
				$comments
			);
		}
		if ( (int) ( $item['children'] ?? 0 ) > 0 && 'modify_vs_delete' === ( $item['conflict_type'] ?? '' ) ) {
			return $push
				? __( 'Deleted on live, but staging still has it and changed what is in it. Use staging puts it back on live with all its items. Keep live keeps it deleted.', 'stagebridge' )
				: __( 'Deleted on staging, but live still has it and changed what is in it. Use live puts it back on staging with all its items. Keep staging keeps it deleted.', 'stagebridge' );
		}
		return null;
	}

	/**
	 * Why an item is in conflict that an Undo made again as private and nobody touched since, or null.
	 *
	 * @param array<string, mixed> $item Conflict row.
	 * @param bool                 $push Whether staging is copied to live.
	 */
	private static function undo_conflict_text( array $item, bool $push ): ?string {
		if ( empty( $item['made_by_undo'] ) ) {
			return null;
		}
		// Only the site that still has it can hold what the Undo made.
		return ( 'delete_vs_modify' === $item['conflict_type'] ) === $push
			? __( 'Deleted on staging. An Undo made it again on live, and it waits there until you publish it.', 'stagebridge' )
			: __( 'Deleted on live. An Undo made it again on staging, and it waits there until you publish it.', 'stagebridge' );
	}

	/**
	 * Why an item is in conflict, in the words of the sites.
	 *
	 * @param string $type Conflict type.
	 * @param bool   $push Whether staging is copied to live.
	 */
	private static function conflict_text( string $type, bool $push ): string {
		$names = array(
			'same_field_changed'               => __( 'Edited on both sites since the last sync. Which version should stay?', 'stagebridge' ),
			'both_modified'                    => __( 'Edited on both sites since the last sync. Which version should stay?', 'stagebridge' ),
			'delete_vs_modify'                 => $push ? __( 'Deleted on staging, but edited on live.', 'stagebridge' ) : __( 'Deleted on live, but edited on staging.', 'stagebridge' ),
			'modify_vs_delete'                 => $push ? __( 'Edited on staging, but deleted on live.', 'stagebridge' ) : __( 'Edited on live, but deleted on staging.', 'stagebridge' ),
			'unknown_changed_on_both'          => __( 'Created on both sites with different content.', 'stagebridge' ),
			'resurrection_collision'           => __( 'Deleted earlier, then created again differently on both sites.', 'stagebridge' ),
			'destination_changed_after_review' => $push ? __( 'Live changed after this check.', 'stagebridge' ) : __( 'Staging changed after this check.', 'stagebridge' ),
			'source_changed_after_review'      => $push ? __( 'Staging changed after this check.', 'stagebridge' ) : __( 'Live changed after this check.', 'stagebridge' ),
			'group_held'                       => __( 'Held back because another file of the same plugin or theme needs a decision.', 'stagebridge' ),
		);
		return $names[ $type ] ?? $type;
	}

	/**
	 * The finished pull or push the address asks about, or null.
	 */
	private function finished_job(): ?Job {
		// "done" follows a job that just ended. "result" is the same list, kept when Home loads itself again and linked from Recently.
		$id  = isset( $_GET['done'] ) ? absint( wp_unslash( $_GET['done'] ) ) : ( isset( $_GET['result'] ) ? absint( wp_unslash( $_GET['result'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the message to show.
		$job = $id > 0 ? $this->deployments->job( $id ) : null;
		return null !== $job && in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ? $job : null;
	}

	/**
	 * How a finished push or pull ended: a list that names each item, and right after it ended a short message with undo.
	 */
	private function finished(): void {
		$job = $this->finished_job();
		if ( null === $job ) {
			return;
		}
		$fresh = isset( $_GET['done'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the message to show.
		if ( DeploymentService::PACKAGE_INSTALL === $job->job_type ) {
			if ( $fresh ) {
				$this->install_done_toast( $job );
			}
			return;
		}
		if ( DeploymentService::JOB_TYPE !== $job->job_type ) {
			return;
		}
		try {
			$lists = $this->deployments->results( $job->id );
		} catch ( Refusal $e ) {
			return;
		}
		$listed = self::result_list( $job, $lists );
		if ( $fresh ) {
			$this->done_toast( $job, $lists, $listed );
		}
	}

	/**
	 * What happened to each item of a finished push or pull. What failed or was left is open to read at once;
	 * what went as asked is folded.
	 *
	 * @param Job                                                                 $job   Finished push or pull.
	 * @param array<string, array{count: int, rows: list<array<string, string>>}> $lists Result lists (DeploymentService::results()).
	 * @return bool Whether anything was listed.
	 */
	private static function result_list( Job $job, array $lists ): bool {
		if ( 0 === array_sum( array_column( $lists, 'count' ) ) ) {
			return false;
		}
		$push   = SyncKernel::DIRECTION_PUSH === $job->direction;
		$titles = array(
			/* translators: %s: number of items. */
			ResultRows::FAILED   => _n( '%s failed', '%s failed', $lists[ ResultRows::FAILED ]['count'], 'stagebridge' ),
			/* translators: %s: number of items. */
			ResultRows::LEFT     => _n( '%s was ticked but not finished', '%s were ticked but not finished', $lists[ ResultRows::LEFT ]['count'], 'stagebridge' ),
			/* translators: %s: number of items. */
			ResultRows::WAITING  => _n( '%s edited on both sites waits for your choice', '%s edited on both sites wait for your choice', $lists[ ResultRows::WAITING ]['count'], 'stagebridge' ),
			/* translators: %s: number of items. */
			ResultRows::UNTICKED => _n( '%s was not ticked and stays as it was', '%s were not ticked and stay as they were', $lists[ ResultRows::UNTICKED ]['count'], 'stagebridge' ),
			ResultRows::KEPT     => $push
				/* translators: %s: number of items. */
				? _n( '%s kept as it is on live, as you chose', '%s kept as they are on live, as you chose', $lists[ ResultRows::KEPT ]['count'], 'stagebridge' )
				/* translators: %s: number of items. */
				: _n( '%s kept as it is on staging, as you chose', '%s kept as they are on staging, as you chose', $lists[ ResultRows::KEPT ]['count'], 'stagebridge' ),
			/* translators: %s: number of items. */
			ResultRows::SAME     => _n( '%s already matched and needed no change', '%s already matched and needed no change', $lists[ ResultRows::SAME ]['count'], 'stagebridge' ),
			ResultRows::COPIED   => $push
				/* translators: %s: number of items. */
				? _n( '%s pulled into live', '%s pulled into live', $lists[ ResultRows::COPIED ]['count'], 'stagebridge' )
				/* translators: %s: number of items. */
				: _n( '%s pushed to staging', '%s pushed to staging', $lists[ ResultRows::COPIED ]['count'], 'stagebridge' ),
		);
		echo '<section class="sb-result" aria-labelledby="sb-result"><h2 id="sb-result">' . esc_html( $push ? __( 'What this pull did', 'stagebridge' ) : __( 'What this push did', 'stagebridge' ) ) . '</h2>';
		foreach ( $titles as $outcome => $title ) {
			$count = $lists[ $outcome ]['count'];
			if ( 0 === $count ) {
				continue;
			}
			$heading = sprintf( $title, number_format_i18n( $count ) );
			$folded  = in_array( $outcome, array( ResultRows::UNTICKED, ResultRows::KEPT, ResultRows::SAME, ResultRows::COPIED ), true );
			echo $folded ? '<details class="sb-fyi sb-result-' . esc_attr( $outcome ) . '"><summary>' . esc_html( $heading ) . '</summary>' : '<div class="sb-result-' . esc_attr( $outcome ) . '"><h3>' . esc_html( $heading ) . '</h3>';
			echo '<ul class="sb-items">';
			foreach ( $lists[ $outcome ]['rows'] as $row ) {
				self::result_row( $row, $push );
			}
			$more = $count - count( $lists[ $outcome ]['rows'] );
			if ( $more > 0 ) {
				/* translators: %s: number of items. */
				echo '<li class="sb-item"><span class="sb-item-name sb-muted">' . esc_html( sprintf( _n( 'and %s more', 'and %s more', $more, 'stagebridge' ), number_format_i18n( $more ) ) ) . '</span></li>';
			}
			echo $folded ? '</ul></details>' : '</ul></div>';
		}
		echo '</section>';
		return true;
	}

	/**
	 * Why a row would be left as the destination has it, hidden while what it points at comes along (admin.js follows the ticks).
	 *
	 * @param array<string, mixed> $item Review row.
	 * @param bool                 $push Whether live is written to.
	 */
	private static function target_note( array $item, bool $push ): void {
		$text = TargetNotes::text( (string) ( $item['target_state'] ?? '' ), (string) ( $item['target_name'] ?? '' ), $push, (string) ( $item['type'] ?? '' ) );
		if ( '' !== $text ) {
			echo ' <span class="sb-item-warning sb-small" id="sb-target-' . esc_attr( (string) $item['uuid'] ) . '"' . ( empty( $item['target_waits'] ) ? ' hidden' : '' ) . '>' . esc_html( $text ) . '</span>';
		}
	}

	/**
	 * The pages below a removed one that only the destination has.
	 *
	 * @param array<string, mixed> $item Review row.
	 * @param bool                 $push Whether live is written to.
	 */
	private static function below_note( array $item, bool $push ): void {
		$names = (string) ( $item['left_below'] ?? '' );
		if ( '' !== $names ) {
			$text = $push
				/* translators: %s: names of pages. */
				? __( 'Below it is something that only live has: %s. That stays on live, but its address can change, because the address of the page above it is part of it.', 'stagebridge' )
				/* translators: %s: names of pages. */
				: __( 'Below it is something that only staging has: %s. That stays on staging, but its address can change, because the address of the page above it is part of it.', 'stagebridge' );
			echo ' <span class="sb-item-warning sb-small sb-left-below">' . esc_html( sprintf( $text, $names ) ) . '</span>';
		}
	}

	/**
	 * One item of the result list, with why it failed or was left when that is known.
	 *
	 * @param array<string, string> $row  Row of ResultRows::lists().
	 * @param bool                  $push Whether live was written to.
	 */
	private static function result_row( array $row, bool $push ): void {
		$switches = array(
			'on'    => __( 'switch on', 'stagebridge' ),
			'off'   => __( 'switch off', 'stagebridge' ),
			'theme' => __( 'active theme', 'stagebridge' ),
		);
		$note     = $switches[ $row['switch'] ?? '' ] ?? '';
		echo '<li class="sb-item"><span class="sb-item-name">' . esc_html( $row['label'] );
		if ( '' !== $note ) {
			echo ' <span class="sb-muted sb-small">' . esc_html( $note ) . '</span>';
		}
		if ( '' !== $row['error'] ) {
			// The reason written for people when there is one, never any other stored error text.
			echo ' <span class="sb-item-warning sb-small sb-item-failure">' . esc_html( '' !== ( $row['why'] ?? '' ) ? $row['why'] : DeploymentService::failure_note( $row['error'] ) ) . '</span>';
		} elseif ( '' !== ( $row['target'] ?? '' ) ) {
			echo ' <span class="sb-item-warning sb-small">' . esc_html( TargetNotes::text( $row['target'], $row['names'] ?? '', $push, $row['type'] ?? '' ) ) . '</span>';
		} elseif ( '' !== $row['late'] ) {
			$text = 'part' === $row['late']
				? __( 'Something changed after the check, so only a part of this was copied. Check again to see the rest.', 'stagebridge' )
				: __( 'Something changed after the check, so this was left as it was. Check again to see it.', 'stagebridge' );
			echo ' <span class="sb-muted sb-small">' . esc_html( $text ) . '</span>';
		} elseif ( '' !== ( $row['kept'] ?? '' ) ) {
			echo ' <span class="sb-item-warning sb-small">' . esc_html( TargetNotes::kept( $row['kept'], $push ) ) . '</span>';
		}
		echo '</span><span class="sb-item-kind">' . esc_html( 'generated' === $row['type'] ? __( 'Plugin files', 'stagebridge' ) : self::kind( $row ) ) . '</span></li>';
	}

	/**
	 * A short message after a push or pull finished, with undo.
	 *
	 * @param Job                                                                 $job    Finished push or pull.
	 * @param array<string, array{count: int, rows: list<array<string, string>>}> $lists  Result lists.
	 * @param bool                                                                $listed Whether the page lists each item.
	 */
	private function done_toast( Job $job, array $lists, bool $listed ): void {
		$copied   = $lists[ ResultRows::COPIED ]['count'];
		$later    = $lists[ ResultRows::LEFT ]['count'];
		$failed   = $lists[ ResultRows::FAILED ]['count'];
		$kept     = $lists[ ResultRows::KEPT ]['count'];
		$unticked = $lists[ ResultRows::UNTICKED ]['count'];
		$waiting  = $lists[ ResultRows::WAITING ]['count'];
		$same     = $lists[ ResultRows::SAME ]['count'];
		$push     = SyncKernel::DIRECTION_PUSH === $job->direction;
		if ( 0 === $copied && $kept > 0 ) {
			$text = $push
				/* translators: %s: number of choices. */
				? sprintf( _n( '%s choice recorded. Live was not changed.', '%s choices recorded. Live was not changed.', $kept, 'stagebridge' ), number_format_i18n( $kept ) )
				/* translators: %s: number of choices. */
				: sprintf( _n( '%s choice recorded. Staging was not changed.', '%s choices recorded. Staging was not changed.', $kept, 'stagebridge' ), number_format_i18n( $kept ) );
		} elseif ( 0 === $copied && $same > 0 ) {
			// Everything applied was already there: nothing needed changing.
			$text = Admin::done_title( $job->direction, 0 );
		} else {
			$text = '';
		}
		$text = '' !== $text ? $text : ( $push
			/* translators: %s: number of changes. */
			? sprintf( _n( '%s change pulled into live.', '%s changes pulled into live.', $copied, 'stagebridge' ), number_format_i18n( $copied ) )
			/* translators: %s: number of changes. */
			: sprintf( _n( '%s change pushed to staging.', '%s changes pushed to staging.', $copied, 'stagebridge' ), number_format_i18n( $copied ) ) );
		if ( $kept > 0 && $copied > 0 ) {
			$text .= ' ' . ( $push
				/* translators: %s: number of choices. */
				? sprintf( _n( '%s choice kept live as it was.', '%s choices kept live as it was.', $kept, 'stagebridge' ), number_format_i18n( $kept ) )
				/* translators: %s: number of choices. */
				: sprintf( _n( '%s choice kept staging as it was.', '%s choices kept staging as it was.', $kept, 'stagebridge' ), number_format_i18n( $kept ) ) );
		}
		if ( $later > 0 ) {
			/* translators: %s: number of items. */
			$text .= ' ' . sprintf( _n( '%s left as it was.', '%s left as they were.', $later, 'stagebridge' ), number_format_i18n( $later ) );
		}
		if ( $failed > 0 ) {
			/* translators: %s: number of items. */
			$text .= ' ' . sprintf( _n( '%s failed.', '%s failed.', $failed, 'stagebridge' ), number_format_i18n( $failed ) );
		}
		if ( $waiting > 0 ) {
			/* translators: %s: number of items. */
			$text .= ' ' . sprintf( _n( '%s edited on both sites waits for your choice.', '%s edited on both sites wait for your choice.', $waiting, 'stagebridge' ), number_format_i18n( $waiting ) );
		}
		if ( $unticked > 0 ) {
			// Said apart from what was ticked, so the numbers add up to what the button counted.
			/* translators: %s: number of items. */
			$text .= ' ' . sprintf( _n( '%s was not ticked and stays as it was.', '%s were not ticked and stay as they were.', $unticked, 'stagebridge' ), number_format_i18n( $unticked ) );
		}
		$meanwhile = $this->deployments->changed_meanwhile( $job );
		if ( $meanwhile > 0 ) {
			/* translators: %s: number of items. */
			$text .= ' ' . sprintf( _n( '%s item changed meanwhile and was left for the next check.', '%s items changed meanwhile and were left for the next check.', $meanwhile, 'stagebridge' ), number_format_i18n( $meanwhile ) );
		}
		foreach ( (array) ( $job->metrics['warnings'] ?? array() ) as $warning ) {
			$text .= ' ' . (string) $warning;
		}
		if ( ! empty( $job->metrics['elementor_css_note'] ) ) {
			$text .= ' ' . (string) $job->metrics['elementor_css_note'];
		}
		echo '<div class="sb-toast" role="status"><span>' . esc_html( $text ) . ( $listed ? ' <a class="sb-toast-link" href="#sb-result">' . esc_html__( 'See each item', 'stagebridge' ) . '</a>' : '' ) . '</span>';
		echo '<a class="sb-btn sb-btn-inverse" href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'checkpoint' => $job->id ) ) ) . '">' . esc_html__( 'Undo', 'stagebridge' ) . '</a></div>';
	}

	/**
	 * The result of an update installed on staging: where it is, that live is not changed, and Undo.
	 *
	 * When staging reported a problem (undo_prominent) the warning is an alert and Undo is the main button.
	 *
	 * @param Job $job Finished install.
	 */
	private function install_done_toast( Job $job ): void {
		$prominent = ! empty( $job->metrics['undo_prominent'] );
		$text      = sprintf(
			/* translators: %s: package name and version, such as "astra-pro 4.2". */
			__( '%s is installed on staging. Live is not changed. Pull it into live when tested.', 'stagebridge' ),
			trim( Admin::package_name( $job ) . ' ' . (string) ( $job->scope['version'] ?? '' ) )
		);
		foreach ( (array) ( $job->metrics['warnings'] ?? array() ) as $warning ) {
			$text .= ' ' . (string) $warning;
		}
		echo '<div class="sb-toast' . ( $prominent ? ' sb-toast-alert' : '' ) . '" role="' . ( $prominent ? 'alert' : 'status' ) . '"><span>' . esc_html( $text ) . '</span>';
		echo wp_kses( HistoryScreen::undo_link( $job->id, Admin::install_title( $job ), '', $prominent, true ), Markup::allowed() ) . '</div>';
	}

	/**
	 * The last finished pushes and pulls, each with undo.
	 *
	 * @param Pair $pair Pair shown.
	 */
	private function recent( Pair $pair ): void {
		$rows = array();
		foreach ( $this->deployments->recent_jobs( 10 ) as $job ) {
			if ( $job->pair_id !== $pair->id || ! in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
				continue;
			}
			$changes = $this->deployments->real_changes( $job );
			if ( 0 === $changes['count'] ) {
				continue;
			}
			$rows[] = array( $job, $changes );
			if ( count( $rows ) >= 3 ) {
				break;
			}
		}
		if ( array() === $rows ) {
			return;
		}
		echo '<section class="sb-recent" aria-labelledby="sb-recent-title"><h2 id="sb-recent-title">' . esc_html__( 'Recently', 'stagebridge' ) . '</h2><ul>';
		foreach ( $rows as list( $job, $changes ) ) {
			$title = DeploymentService::STAGING_UPDATE === $job->job_type ? Admin::staging_update_title( $job ) : Admin::copied_title( $job->direction, $changes, $changes['count'] );
			// The same moment History shows for it (a real site, rc.10: History said 6:55 PM, Home 6:56 PM).
			$when = Admin::date( $this->deployments->happened_at( $job ) );
			echo '<li><span class="sb-recent-what">' . esc_html( $title ) . '</span><span class="sb-muted sb-small">' . esc_html( $when ) . '</span>';
			$ran = Admin::background_text( $job );
			if ( '' !== $ran ) {
				echo '<span class="sb-muted sb-small sb-recent-background">' . esc_html( $ran ) . '</span>';
			}
			if ( DeploymentService::JOB_TYPE === $job->job_type ) {
				$details = Admin::url(
					Admin::PAGE_HOME,
					array(
						'pair'   => $pair->id,
						'result' => $job->id,
					)
				);
				echo wp_kses( '<a href="' . esc_url( $details . '#sb-result' ) . '">' . esc_html__( 'Details', 'stagebridge' ) . Admin::context( $title . ' ' . $when ) . '</a>', Markup::allowed() );
			}
			if ( $this->deployments->fully_undone( $job ) ) {
				// Everything it changed is back as it was, so there is nothing left to undo.
				echo '<span class="sb-muted sb-small sb-recent-undone">' . esc_html__( 'Undone', 'stagebridge' ) . '</span></li>';
				continue;
			}
			echo wp_kses( '<a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'checkpoint' => $job->id ) ) ) . '">' . esc_html__( 'Undo', 'stagebridge' ) . Admin::context( $title . ' ' . $when ) . '</a></li>', Markup::allowed() );
		}
		echo '</ul></section>';
	}

	/**
	 * Links to the other staging sites, when there is more than one.
	 *
	 * @param Pair[] $pairs Pairs.
	 * @param Pair   $shown Pair shown.
	 */
	private function other_pairs( array $pairs, Pair $shown ): void {
		echo '<nav class="sb-pairs" aria-label="' . esc_attr__( 'Staging sites', 'stagebridge' ) . '"><span class="sb-muted sb-small">' . esc_html__( 'Other staging sites:', 'stagebridge' ) . '</span>';
		foreach ( $pairs as $pair ) {
			if ( $pair->id !== $shown->id ) {
				echo ' <a class="sb-small" href="' . esc_url( Admin::url( Admin::PAGE_HOME, array( 'pair' => $pair->id ) ) ) . '">' . esc_html( self::pair_name( $pair ) ) . '</a>';
			}
		}
		echo '</nav>';
	}

	/**
	 * The live site card.
	 *
	 * @param string $note Line under the name, or empty for the address.
	 */
	private function live_card( string $note ): void {
		$home = home_url( '/' );
		echo '<section class="sb-site sb-site-live" aria-labelledby="sb-live-title">';
		echo wp_kses( SitePreview::markup( $home, (string) get_bloginfo( 'name' ), 'live' ), Markup::allowed() );
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-live" aria-hidden="true"></span><h2 id="sb-live-title">' . esc_html__( 'Live', 'stagebridge' ) . '</h2><span class="sb-muted">' . esc_html( self::host( $home ) ) . '</span></div>';
		if ( '' !== $note ) {
			echo '<p class="sb-muted sb-small">' . esc_html( $note ) . '</p>';
		}
		echo '<div class="sb-actions"><a class="sb-btn sb-btn-secondary" href="' . esc_url( $home ) . '" target="_blank" rel="noopener">' . esc_html__( 'Visit site', 'stagebridge' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'stagebridge' ) . '</span></a></div>';
		echo '</section>';
	}

	/**
	 * The staging site card.
	 *
	 * @param Pair $pair Pair.
	 */
	private function staging_card( Pair $pair ): void {
		echo '<section class="sb-site sb-site-staging" aria-labelledby="sb-staging-title">';
		// A staging site behind password protection would ask for the password inside the preview.
		$gated = '' !== (string) ( $pair->security_meta['target']['http_auth_user'] ?? '' );
		echo wp_kses( SitePreview::markup( $gated ? '' : $pair->peer_url, (string) get_bloginfo( 'name' ), 'staging' ), Markup::allowed() );
		echo '<div class="sb-site-label"><span class="sb-dot sb-dot-staging" aria-hidden="true"></span><h2 id="sb-staging-title">' . esc_html( $this->several ? self::pair_name( $pair ) : ( '' !== $pair->label ? $pair->label : __( 'Staging', 'stagebridge' ) ) ) . '</h2><span class="sb-muted">' . esc_html__( 'Private', 'stagebridge' ) . '</span></div>';
		echo wp_kses( '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-open="' . esc_attr( (string) $pair->id ) . '">' . esc_html__( 'Open staging', 'stagebridge' ) . self::context_new_tab() . '</button></div>', Markup::allowed() );
		echo '</section>';
	}

	/**
	 * Screen reader note that a button opens a new tab.
	 */
	private static function context_new_tab(): string {
		return '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'stagebridge' ) . '</span>';
	}

	/**
	 * The big two line heading.
	 *
	 * @param string $first  First line.
	 * @param string $second Second line, quieter.
	 */
	private static function title( string $first, string $second ): void {
		echo '<h1 class="sb-title">' . esc_html( $first ) . ( '' === $second ? '' : '<span class="sb-title-more">' . esc_html( $second ) . '</span>' ) . '</h1>';
	}

	/**
	 * The progress area: between the cards when a direction is given, else inside a card.
	 *
	 * @param bool   $hidden Hidden until a job runs.
	 * @param string $flow   Direction the bridge fills, "left" toward live or "right" toward staging, or empty for a card.
	 */
	private static function progress_slot( bool $hidden = true, string $flow = '' ): void {
		Admin::progress_area( $hidden, '' === $flow ? 'card' : 'bridge', $flow );
	}

	/**
	 * A button that resumes a job, pressed by admin.js as soon as the screen opens.
	 *
	 * @param Job    $job  Job.
	 * @param string $what What the job does.
	 */
	private static function resume( Job $job, string $what ): void {
		echo wp_kses( '<button type="button" class="sb-btn-link sb-small" data-stagebridge-resume="' . esc_attr( (string) $job->id ) . '" data-stagebridge-auto="1">' . esc_html__( 'Resume', 'stagebridge' ) . Admin::context( $what ) . '</button>', Markup::allowed() );
	}

	/**
	 * A dashed line with an arrow head.
	 *
	 * @param string $to Left or right.
	 */
	private static function arrow( string $to ): string {
		return '<svg class="sb-arrow sb-arrow-' . ( 'left' === $to ? 'left' : 'right' ) . '" width="140" height="20" viewBox="0 0 140 20" aria-hidden="true" focusable="false"><path class="sb-arrow-line" d="M2 10h130"/><path class="sb-arrow-head" d="M128 4l8 6l-8 6"/></svg>';
	}

	/**
	 * A dashed line without a head.
	 */
	private static function line(): string {
		return '<svg class="sb-arrow sb-arrow-quiet" width="140" height="20" viewBox="0 0 140 20" aria-hidden="true" focusable="false"><path class="sb-arrow-line" d="M2 10h136"/></svg>';
	}

	/**
	 * A button that starts a check of one direction.
	 *
	 * @param Pair                  $pair    Pair.
	 * @param string                $dir     Push or pull.
	 * @param string                $label   Label.
	 * @param int                   $replace Open check of the pair to cancel first, or 0.
	 * @param bool                  $prepare Whether admin.js starts this check as soon as Home opens.
	 * @param array<string, string> $watch   Attributes that let admin.js keep the check current, see watch().
	 */
	private static function check_button( Pair $pair, string $dir, string $label, int $replace, bool $prepare, array $watch = array() ): void {
		$primary = SyncKernel::DIRECTION_PUSH === $dir && $prepare;
		$busy    = __( 'Looking for changes', 'stagebridge' );
		echo '<button type="button" class="' . esc_attr( ( $primary ? 'sb-btn sb-btn-primary sb-btn-large' : ( SyncKernel::DIRECTION_PUSH === $dir ? 'sb-btn sb-btn-secondary' : 'sb-btn-link sb-small' ) ) . ( $prepare ? ' sb-btn-busy' : '' ) ) . '" data-stagebridge-check="' . esc_attr( (string) $pair->id ) . '" data-direction="' . esc_attr( $dir ) . '"';
		if ( $replace > 0 ) {
			echo ' data-replace="' . esc_attr( (string) $replace ) . '"';
		}
		if ( $prepare ) {
			// admin.js can run late, so the button is busy from the first paint and keeps its real label for looking( false ).
			echo ' data-prepare="1" data-quiet-label="' . esc_attr( $label ) . '" aria-busy="true" disabled';
			$label = $busy;
		}
		foreach ( $watch as $name => $value ) {
			echo ' data-' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
		echo '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * Attributes for the button admin.js uses to keep a pull check current.
	 *
	 * While Home is on screen, admin.js asks staging when it last changed and
	 * compares with the value recorded when this check began. The check made
	 * again keeps the choices of this one where nothing changed since.
	 *
	 * @param Job $job Push direction check in review.
	 * @return array<string, string>
	 */
	private static function watch( Job $job ): array {
		$watch = array( 'watch' => '1' );
		if ( isset( $job->scope['signal'] ) ) {
			$watch['signal'] = (string) (int) $job->scope['signal'];
		}
		return $watch;
	}

	/**
	 * Whether a check in review is too old to trust.
	 *
	 * Conflict choices made in it are not lost: the check made again keeps
	 * them where nothing changed since.
	 *
	 * @param Job $job Job in review.
	 */
	public static function is_stale( Job $job ): bool {
		return JobStatus::REVIEW === $job->status && time() - $job->created_at >= self::PREPARED_TTL;
	}

	/**
	 * Name the files deleted on the other site that stay, because a picture here uses them.
	 *
	 * @param array<string, mixed> $kept How many, and names of some (PictureFiles::KEPT).
	 * @param bool                 $push Whether live is written to.
	 */
	private static function kept_files( array $kept, bool $push ): void {
		$count = (int) ( $kept['count'] ?? 0 );
		if ( $count < 1 ) {
			return;
		}
		$names = implode( ', ', array_map( 'strval', (array) ( $kept['names'] ?? array() ) ) ) . ( $count > count( (array) ( $kept['names'] ?? array() ) ) ? ', …' : '' );
		echo '<p class="sb-muted sb-small">' . esc_html(
			$push
				/* translators: 1: number of files, 2: their names. */
				? sprintf( _n( '%1$s file deleted on staging stays on live, because a picture there still uses it: %2$s', '%1$s files deleted on staging stay on live, because pictures there still use them: %2$s', $count, 'stagebridge' ), number_format_i18n( $count ), $names )
				/* translators: 1: number of files, 2: their names. */
				: sprintf( _n( '%1$s file deleted on live stays on staging, because a picture there still uses it: %2$s', '%1$s files deleted on live stay on staging, because pictures there still use them: %2$s', $count, 'stagebridge' ), number_format_i18n( $count ), $names )
		) . '</p>';
	}

	/**
	 * Quiet note about changes that cannot be copied; never asks for approval.
	 *
	 * @param array<string,mixed> $review Review.
	 */
	private static function held_note( array $review ): void {
		$held = array();
		foreach ( (array) ( $review['groups']['blocked'] ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['blocked_only'] ) ) {
				$held[] = $item;
			}
		}
		if ( array() === $held ) {
			return;
		}
		echo '<details class="sb-fyi sb-held"><summary>' . esc_html(
			/* translators: %s: number of items. */
			sprintf( _n( '%s item has a change StageBridge cannot copy. It is left as it is on both sites.', '%s items have a change StageBridge cannot copy. They are left as they are on both sites.', count( $held ), 'stagebridge' ), number_format_i18n( count( $held ) ) )
		) . '</summary><ul class="sb-items">';
		foreach ( $held as $item ) {
			echo '<li class="sb-item"><span class="sb-item-name">' . esc_html( (string) ( $item['label'] ?? '' ) ) . ' <span class="sb-muted sb-small">' . esc_html( (string) ( $item['blocked'] ?? '' ) ) . '</span></span><span class="sb-item-kind">' . esc_html( self::kind( $item, false ) ) . '</span></li>';
		}
		echo '</ul></details>';
	}

	/**
	 * Settings of a page, post or product kept because their owner is not removed (Planner::follow_owners()).
	 *
	 * @param array<string,mixed> $review Review.
	 */
	private static function owner_held_note( array $review ): void {
		$held = array();
		foreach ( (array) ( $review['groups']['blocked'] ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['held_with_owner'] ) ) {
				$held[] = $item;
			}
		}
		if ( array() === $held ) {
			return;
		}
		echo '<details class="sb-fyi sb-held"><summary>' . esc_html(
			/* translators: %s: number of items. */
			sprintf( _n( '%s item is kept until the page, post or product it belongs to is removed.', '%s items are kept until the page, post or product they belong to is removed.', count( $held ), 'stagebridge' ), number_format_i18n( count( $held ) ) )
		) . '</summary><ul class="sb-items">';
		foreach ( $held as $item ) {
			echo '<li class="sb-item"><span class="sb-item-name">' . esc_html( (string) ( $item['label'] ?? '' ) ) . '</span><span class="sb-item-kind">' . esc_html( self::kind( $item, false ) ) . '</span></li>';
		}
		echo '</ul></details>';
	}

	/**
	 * Menu items held with their menu (ParentFollowers): never written where their menu is not.
	 *
	 * @param array<string,mixed> $review Review.
	 * @param bool                $push   Whether staging is copied to live.
	 */
	private static function parent_held_note( array $review, bool $push ): void {
		$held = array();
		foreach ( (array) ( $review['groups']['blocked'] ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['parent_held'] ) ) {
				$held[] = $item;
			}
		}
		if ( array() === $held ) {
			return;
		}
		echo '<details class="sb-fyi sb-held"><summary>' . esc_html(
			/* translators: %s: number of menu items. */
			sprintf( _n( '%s menu item waits for its menu.', '%s menu items wait for their menu.', count( $held ), 'stagebridge' ), number_format_i18n( count( $held ) ) )
		) . '</summary><ul class="sb-items">';
		foreach ( $held as $item ) {
			echo '<li class="sb-item"><span class="sb-item-name">' . esc_html( (string) ( $item['label'] ?? '' ) ) . ' <span class="sb-muted sb-small">' . esc_html( self::parent_held_text( (string) ( $item['parent_state'] ?? '' ), $push ) ) . '</span></span><span class="sb-item-kind">' . esc_html( self::kind( $item, false ) ) . '</span></li>';
		}
		echo '</ul></details>';
	}

	/**
	 * Why a menu item waits for its menu, in the words of the sites.
	 *
	 * @param string $state ParentFollowers state: decide, left_out or missing.
	 * @param bool   $push  Whether staging is copied to live.
	 */
	public static function parent_held_text( string $state, bool $push ): string {
		switch ( $state ) {
			case 'decide':
				return $push
					? __( 'Its menu was deleted on live. Choose Use staging on the menu to put both back.', 'stagebridge' )
					: __( 'Its menu was deleted on staging. Choose Use live on the menu to put both back.', 'stagebridge' );
			case 'twin':
				return $push
					? __( 'Not added, because another menu on live has the same name as its menu.', 'stagebridge' )
					: __( 'Not added, because another menu on staging has the same name as its menu.', 'stagebridge' );
			case 'left_out':
				return __( 'Left out together with its menu.', 'stagebridge' );
			default:
				return $push
					? __( 'Not added, because its menu is not on live. A menu item without its menu would be invisible.', 'stagebridge' )
					: __( 'Not added, because its menu is not on staging. A menu item without its menu would be invisible.', 'stagebridge' );
		}
	}

	/**
	 * Rows whose only change is a field that cannot be copied (blocked-only).
	 * They are never changes ready to copy; Home mentions them quietly.
	 *
	 * @param array<string,mixed> $review Review.
	 */
	public static function held_count( array $review ): int {
		$count = 0;
		foreach ( (array) ( $review['groups']['blocked'] ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['blocked_only'] ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * What tells a row apart from another row of the same name: a product's SKU, else the ID on its site, escaped.
	 *
	 * A plugin, theme or setting row already shows its folder or option name, so it adds nothing.
	 *
	 * @param array<string, mixed> $item Review row.
	 * @param bool                 $push Whether this is a pull into live (the kernel's push).
	 */
	private static function which( array $item, bool $push ): string {
		$key = (string) ( $item['key'] ?? '' );
		if ( 'package' === ( $item['type'] ?? '' ) || 'plugin_setting' === ( $item['type'] ?? '' ) || ! empty( $item['generated'] ) || '' === $key ) {
			return '';
		}
		$staging = ( 'source' === ( $item['key_side'] ?? 'source' ) ) === $push;
		$sku     = (string) ( $item['sku'] ?? '' );
		if ( '' !== $sku ) {
			/* translators: %s: the product's SKU. */
			$text = sprintf( __( 'SKU %s', 'stagebridge' ), $sku );
		} elseif ( ctype_digit( $key ) ) {
			$text = $staging
				/* translators: %s: the item's ID number on the staging site. */
				? sprintf( __( 'ID %s on staging', 'stagebridge' ), $key )
				/* translators: %s: the item's ID number on the live site. */
				: sprintf( __( 'ID %s on live', 'stagebridge' ), $key );
		} else {
			// A file or another item named by its key: the key itself.
			$text = 0 === strpos( $key, '#' ) ? '' : $key;
		}
		return '' === $text ? '' : ' <span class="sb-muted sb-small">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Rows a plugin or theme changed by itself that are left out unless a person ticks them.
	 *
	 * They are not changes a person made (docs/internal-changes.md), so Home does not count them.
	 *
	 * @param array<string, mixed> $review Review data.
	 * @return array<int, array<string, mixed>>
	 */
	public static function self_rows_left_out( array $review ): array {
		$rows = array();
		foreach ( self::CHANGE_GROUPS as $group ) {
			foreach ( (array) ( $review['groups'][ $group ] ?? array() ) as $item ) {
				if ( is_array( $item ) && ! empty( $item['self_changed'] ) && ! empty( $item['deferred'] ) ) {
					$rows[] = $item;
				}
			}
		}
		return $rows;
	}

	/**
	 * Overlay removal rows (SEO data, a theme layout) listed next to the page, post or product they go with
	 * (DeploymentService::tally()). A person sees the two as one item, so they are counted once, on the owner.
	 *
	 * @param array<string, mixed> $review Review data.
	 * @return array<string, true> Row UUIDs.
	 */
	public static function folded( array $review ): array {
		$listed = array();
		foreach ( self::CHANGE_GROUPS as $group ) {
			foreach ( (array) ( $review['groups'][ $group ] ?? array() ) as $item ) {
				if ( is_array( $item ) && isset( $item['uuid'] ) ) {
					$listed[ (string) $item['uuid'] ] = true;
				}
			}
		}
		$folded = array();
		foreach ( (array) ( $review['groups']['deletions'] ?? array() ) as $item ) {
			$owner = is_array( $item ) ? (string) ( $item['follows_owner'] ?? '' ) : '';
			if ( '' !== $owner && isset( $listed[ $owner ] ) ) {
				$folded[ (string) $item['uuid'] ] = true;
			}
		}
		return $folded;
	}

	/**
	 * What Home says about a review (Daniel, 2026-12-06): how many changes would run if the person pulled
	 * or pushed now, and apart from those the removals and other changes left unticked and the unticked
	 * offers to bring an item back. A conflict counts as ready: it needs a choice before anything runs.
	 * The changes a plugin or theme made by itself that are left out have their own line.
	 *
	 * @param array<string, mixed> $review Review data.
	 * @return array{ready: int, removals: int, switches: int, left: int, choices: int, offers: int}
	 */
	public static function now( array $review ): array {
		$folded  = self::folded( $review );
		$parents = array();
		foreach ( self::CHANGE_GROUPS as $group ) {
			foreach ( (array) ( $review['groups'][ $group ] ?? array() ) as $item ) {
				if ( is_array( $item ) && 'package' === ( $item['type'] ?? '' ) && 'activation' !== ( $item['part'] ?? '' ) && empty( $item['self_changed'] ) ) {
					$parents[ (string) ( $item['key'] ?? '' ) ] = true;
				}
			}
		}
		$counts = array(
			'ready'    => 0,
			'removals' => 0,
			'switches' => 0,
			'left'     => 0,
			'choices'  => 0,
			'offers'   => 0,
		);
		foreach ( self::CHANGE_GROUPS as $group ) {
			$rows = (array) ( $review['groups'][ $group ] ?? array() );
			if ( ! isset( $review['unlisted'] ) ) {
				// Rows the review counted but did not list (REVIEW_LIMIT) are ticked as far as Home can tell.
				$counts['ready'] += max( 0, (int) ( $review['totals'][ $group ] ?? 0 ) - count( $rows ) );
			}
			foreach ( $rows as $item ) {
				if ( ! is_array( $item ) || isset( $folded[ (string) ( $item['uuid'] ?? '' ) ] ) ) {
					continue;
				}
				if ( 'conflicts' === $group ) {
					// Only a conflict that takes the source's version runs (R18-3). Keep and Decide later change nothing.
					++$counts[ self::takes_source( $item ) ? 'ready' : 'choices' ];
				} elseif ( empty( $item['deferred'] ) ) {
					++$counts['ready'];
				} elseif ( ! empty( $item['switch_off'] ) ) {
					// Left out unless ticked, so it is said even when the rest of its plugin is ready (Daniel, 2026-12-22).
					// It starts that way, so it waits for a choice: nobody set it aside.
					++$counts['switches'];
				} elseif ( ! empty( $item['self_changed'] ) || ( 'package' === ( $item['type'] ?? '' ) && 'activation' === ( $item['part'] ?? '' ) && isset( $parents[ (string) ( $item['key'] ?? '' ) ] ) ) ) {
					// Said on its own line, or a switch drawn inside its plugin's or theme's row.
					continue;
				} elseif ( 'deletions' === $group ) {
					++$counts['removals'];
				} else {
					++$counts['left'];
				}
			}
		}
		foreach ( (array) ( $review['unlisted'] ?? array() ) as $key => $number ) {
			$counts[ $key ] += (int) $number;
		}
		foreach ( (array) ( $review['groups']['bring_back'] ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['bring_back'] ) ) {
				++$counts[ empty( $item['deferred'] ) ? 'ready' : 'offers' ];
			}
		}
		return $counts;
	}

	/**
	 * Every row in the change groups of a review, a plugin's own changes included.
	 *
	 * @param array<string, mixed> $review Review data.
	 */
	public static function total_count( array $review ): int {
		$count = 0;
		foreach ( self::CHANGE_GROUPS as $group ) {
			$count += (int) ( $review['totals'][ $group ] ?? 0 );
		}
		return $count;
	}

	/**
	 * Number of changes a person made in a review: the rows of the group "Changed by the plugin
	 * itself" that are left out by default are not counted.
	 *
	 * @param array<string, mixed> $review Review data.
	 */
	public static function change_count( array $review ): int {
		return max( 0, self::total_count( $review ) - count( self::self_rows_left_out( $review ) ) );
	}

	/**
	 * The open push or pull of a pair, or the one named in the address.
	 *
	 * @param Pair $pair Pair.
	 */
	private function current_job( Pair $pair ): ?Job {
		$id = isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the job to show.
		if ( $id > 0 ) {
			$job = $this->deployments->job( $id );
			if ( null !== $job && $job->pair_id === $pair->id && in_array( $job->status, DeploymentService::OPEN, true ) ) {
				return $job;
			}
		}
		foreach ( $this->open_checks as $job ) {
			if ( $job->pair_id === $pair->id ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Active same host staging sites of this live site.
	 *
	 * @return list<Pair>
	 */
	private function live_pairs(): array {
		$pairs = array();
		foreach ( $this->staging->pairs() as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host && Pair::STATUS_ACTIVE === $pair->status ) {
				$pairs[] = $pair;
			}
		}
		return $pairs;
	}

	/**
	 * The pair named in the address, or the first one.
	 *
	 * @param Pair[] $pairs Pairs.
	 */
	private function chosen_pair( array $pairs ): ?Pair {
		$id    = isset( $_GET['pair'] ) ? absint( wp_unslash( $_GET['pair'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the site to show.
		$uuid  = isset( $_GET['staging'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['staging'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the site to show: the link from a staging site names it by its pair UUID.
		$named = null;
		foreach ( $pairs as $pair ) {
			if ( ( $id > 0 && $pair->id === $id ) || ( '' !== $uuid && strtolower( $pair->pair_uuid ) === $uuid ) ) {
				$named = $pair;
				break;
			}
		}
		if ( count( $pairs ) < 2 ) {
			return $named ?? ( $pairs[0] ?? null );
		}
		if ( null === $named ) {
			// Back from a check, a review or a finished job, the address names the job: Home stays on its staging site.
			$named = $this->pair_of_job( $pairs );
		}
		$chosen = $named ?? $pairs[0];
		/**
		 * Which staging site Home shows when live has several, for example the one the person chose last.
		 *
		 * Only a staging site of the list counts: anything else keeps Community's choice.
		 *
		 * @param Pair|null $chosen       The staging site in ?pair or ?staging, else the first.
		 * @param Pair[]    $pairs        Every staging site Home can show.
		 * @param bool      $from_address Whether the address named the staging site.
		 */
		$filtered = apply_filters( 'stagebridge_home_pair', $chosen, $pairs, null !== $named );
		if ( $filtered instanceof Pair ) {
			foreach ( $pairs as $pair ) {
				if ( $pair->id === $filtered->id ) {
					return $pair;
				}
			}
		}
		return $chosen;
	}

	/**
	 * The staging site of the job the address names in ?job, ?review, ?done or ?result, or null.
	 *
	 * @param Pair[] $pairs Pairs.
	 */
	private function pair_of_job( array $pairs ): ?Pair {
		$id = 0;
		foreach ( array( 'job', 'review', 'done', 'result' ) as $key ) {
			if ( 0 === $id && isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the site to show.
				$id = absint( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the site to show.
			}
		}
		$job = $id > 0 ? $this->deployments->job( $id ) : null;
		if ( null !== $job ) {
			foreach ( $pairs as $pair ) {
				if ( $pair->id === $job->pair_id ) {
					return $pair;
				}
			}
		}
		return null;
	}

	/**
	 * Name of a staging site for links.
	 *
	 * @param Pair $pair Pair.
	 */
	private static function pair_name( Pair $pair ): string {
		return Admin::pair_name( $pair );
	}

	/**
	 * Address without the scheme, for display.
	 *
	 * @param string $url Address.
	 */
	public static function host( string $url ): string {
		return untrailingslashit( (string) preg_replace( '#^https?://#i', '', $url ) );
	}
}
