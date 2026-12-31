<?php
/**
 * History screen.
 *
 * @package StageBridge
 */

namespace StageBridge\Admin;

use StageBridge\Deploy\DeploymentService;
use StageBridge\Deploy\Refusal;
use StageBridge\Files\Packages;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Recovery\UsedByNow;
use StageBridge\Recovery\PartNames;
use StageBridge\Recovery\RecoveryService;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\Reconnect\ReconnectLog;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;
use StageBridge\WordPress\References;

defined( 'ABSPATH' ) || exit;

/**
 * Every pull and push with undo, removed items to bring back, and full
 * backups (restore points) behind a second tab.
 *
 * Like the other screens it only reads. Every action is a call to the
 * stagebridge/v1 routes made by assets/js/admin.js, and downloads are a form
 * POST to the authenticated download route.
 */
final class HistoryScreen {

	/**
	 * Removed items listed before "Show all removed items".
	 */
	private const REMOVED_SHOWN = 25;

	/**
	 * Recovery service.
	 *
	 * @var RecoveryService
	 */
	private $recovery;

	/**
	 * Constructor.
	 *
	 * @param RecoveryService $recovery Recovery service, which also reads the pulls and pushes listed.
	 */
	public function __construct( RecoveryService $recovery ) {
		$this->recovery = $recovery;
	}

	/**
	 * Render the tab asked for in the query string.
	 */
	public function render(): void {
		$tab        = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$rollback   = isset( $_GET['rollback'] ) ? absint( wp_unslash( $_GET['rollback'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$checkpoint = isset( $_GET['checkpoint'] ) ? absint( wp_unslash( $_GET['checkpoint'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$removed    = isset( $_GET['removed'] ) ? sanitize_key( wp_unslash( $_GET['removed'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
		$backups    = 'backups' === $tab;

		echo '<div class="sb-page sb-history">';
		echo '<div class="sb-page-head"><h1 class="sb-page-title">' . esc_html__( 'History', 'stagebridge' ) . '</h1>';
		echo '<nav class="sb-tabs" aria-label="' . esc_attr__( 'History', 'stagebridge' ) . '">';
		echo '<a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY ) ) . '"' . ( $backups ? '' : ' aria-current="page"' ) . '>' . esc_html__( 'Changes', 'stagebridge' ) . '</a>';
		echo '<a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'tab' => 'backups' ) ) ) . '"' . ( $backups ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Full backups', 'stagebridge' ) . '</a>';
		echo '</nav></div>';
		Admin::notice_area();
		Admin::progress_area();
		foreach ( $this->recovery->unreachable_pairs() as $unreachable ) {
			Admin::unreachable_notice( $unreachable['problem'], true, $unreachable['pair'], $unreachable['of'] > 1 );
		}

		try {
			if ( $rollback > 0 ) {
				$this->rollback( $rollback );
			} elseif ( $backups ) {
				$this->backups();
			} else {
				$this->changes( $checkpoint, 'all' === $removed );
			}
		} catch ( Refusal $e ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $e->getMessage() ) . '</p></div>';
			echo '<p><a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY ) ) . '">' . esc_html__( 'Back to History', 'stagebridge' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * The one time undo storage reset: its progress or stop, and its finished report.
	 *
	 * @param array<string, mixed> $overview Recovery overview.
	 */
	private function checkpoint_reset( array $overview ): void {
		$reset = $overview['checkpoint_reset'] ?? null;
		if ( is_array( $reset ) ) {
			if ( 'failed' === $reset['status'] ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The one time undo storage reset stopped.', 'stagebridge' ) . ' ' . esc_html( (string) $reset['error'] ) . '</p>';
				echo '<p><button type="button" class="button" id="stagebridge-checkpoint-reset-retry">' . esc_html__( 'Retry the storage reset', 'stagebridge' ) . '</button></p></div>';
			} elseif ( '' !== (string) $reset['waiting'] ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The one time undo storage reset is waiting.', 'stagebridge' ) . ' ' . esc_html( (string) $reset['waiting'] ) . '</p></div>';
			}
		}
		$notice = $overview['checkpoint_notice'] ?? null;
		if ( ! is_array( $notice ) || ! empty( $notice['dismissed'] ) ) {
			return;
		}
		echo '<div class="notice notice-info inline sb-reset-report"><p>' . esc_html( (string) $notice['message'] ) . '</p>';
		if ( (int) $notice['kept'] > 0 ) {
			/* translators: %d: number of files. */
			echo '<p>' . esc_html( sprintf( _n( 'The storage reset kept %d file it could not prove was its own:', 'The storage reset kept %d files it could not prove were its own:', (int) $notice['kept'], 'stagebridge' ), (int) $notice['kept'] ) ) . '</p><ul>';
			foreach ( (array) $notice['kept_names'] as $kept ) {
				echo '<li><span class="sb-item-name">' . esc_html( (string) $kept['name'] ) . '</span> ' . esc_html( (string) $kept['reason'] ) . '</li>';
			}
			echo '</ul>';
		}
		if ( (int) $notice['preserved_rows'] > 0 ) {
			/* translators: %d: number of records. */
			echo '<p>' . esc_html( sprintf( _n( '%d old undo record was kept because its file was kept:', '%d old undo records were kept because their files were kept:', (int) $notice['preserved_rows'], 'stagebridge' ), (int) $notice['preserved_rows'] ) ) . '</p><ul>';
			foreach ( (array) $notice['preserved_names'] as $name ) {
				echo '<li><span class="sb-item-name">' . esc_html( (string) $name ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '<p><button type="button" class="button-link" id="stagebridge-checkpoint-reset-dismiss" data-job="' . esc_attr( (string) (int) $notice['job'] ) . '" data-hash="' . esc_attr( (string) $notice['hash'] ) . '">' . esc_html__( 'Dismiss', 'stagebridge' ) . '</button></p></div>';
	}

	/**
	 * Every finished pull and push, one opened to choose what to undo.
	 *
	 * With one opened, only that row is built: the other rows and the removed list are left out.
	 *
	 * @param int  $open        Deployment whose items are shown.
	 * @param bool $all_removed Whether every removed item is listed, not the newest ones.
	 */
	private function changes( int $open, bool $all_removed = false ): void {
		/**
		 * Which staging site History lists, when live has several: a pair ID, or 0 for every one.
		 *
		 * @param int $pair_id Pair ID, or 0 for all.
		 */
		$only     = 0 === $open ? max( 0, (int) apply_filters( 'stagebridge_history_pair', 0 ) ) : 0;
		$overview = $open > 0 ? $this->recovery->history_row_overview( $open ) : $this->recovery->history_overview( $all_removed ? 0 : self::REMOVED_SHOWN, $only );
		$this->checkpoint_reset( $overview );
		$this->open_jobs( (array) $overview['open'] );

		// Reconnects are listed among the pulls and pushes by their time, newest first like the rest.
		$reconnects = 0 === $open ? ReconnectLog::all() : array();
		if ( $only > 0 ) {
			$reconnects = array_values(
				array_filter(
					$reconnects,
					static function ( array $entry ) use ( $only ): bool {
						return (int) $entry['pair'] === $only;
					}
				)
			);
		}
		$sites = $this->recovery->staging_sites();
		if ( 0 === $open ) {
			/**
			 * Above the History list, for example a choice of which staging site to list.
			 *
			 * @param \StageBridge\Staging\Pair[] $sites Staging sites of this live site.
			 * @param int                          $shown The staging site listed, or 0 for every one.
			 */
			do_action_ref_array( 'stagebridge_history_filters', array( $sites, $only ) );
		}
		// With rows of more than one staging site, each row says which one it belongs to, removed ones too.
		$recovery = $this->recovery;
		$names    = self::site_names(
			$sites,
			array_merge( array_column( (array) $overview['checkpoints'], 'pair_id' ), array_column( $reconnects, 'pair' ) ),
			static function ( int $pair_id ) use ( $recovery ): string {
				return $recovery->staging_site_name( $pair_id );
			}
		);
		usort(
			$reconnects,
			static function ( array $a, array $b ): int {
				return $b['at'] <=> $a['at'];
			}
		);

		if ( array() === $overview['checkpoints'] ) {
			$reset = $overview['checkpoint_notice'] ?? null;
			echo '<p class="sb-empty">' . esc_html( is_array( $reset ) ? __( 'Nothing has been pulled or pushed since this version of StageBridge was installed.', 'stagebridge' ) : __( 'Nothing has been pulled or pushed yet.', 'stagebridge' ) ) . '</p>';
		} else {
			echo '<ul class="sb-events">';
			foreach ( (array) $overview['checkpoints'] as $row ) {
				$id                       = (int) $row['job_id'];
				list( $due, $reconnects ) = self::reconnects_due( $reconnects, (int) $row['finished_at'] );
				foreach ( $due as $entry ) {
					self::reconnect_item( $entry, $names );
				}
				if ( ! empty( $row['unreadable'] ) ) {
					echo '<li class="sb-event"><div class="sb-event-row"><span class="sb-event-what">' . esc_html__( 'This entry could not be read.', 'stagebridge' ) . '</span><span class="sb-muted sb-small">' . esc_html( Admin::date( (int) $row['finished_at'] ) ) . '</span></div></li>';
					continue;
				}
				$job   = $overview['deployments'][ $id ] ?? null;
				$title = null === $job ? Admin::done_title( (string) $row['direction'], (int) $row['changed'] ) : Admin::copied_title( (string) $row['direction'], $row['changes'], (int) $row['changed'] );
				if ( null !== $job && DeploymentService::PACKAGE_INSTALL === $job->job_type ) {
					$title = Admin::install_title( $job );
				}
				if ( null !== $job && DeploymentService::STAGING_UPDATE === $job->job_type ) {
					$title = Admin::staging_update_title( $job );
				}
				$only = 0 === (int) $row['changed'] && (int) ( $row['choices'] ?? 0 ) > 0;
				if ( $only ) {
					$title = Admin::choices_title( (string) $row['direction'], (int) $row['choices'] );
				}
				$problems = Admin::unapplied_text( (string) $row['direction'], (array) ( $row['unapplied'] ?? array() ) );
				if ( '' !== $problems ) {
					$title = 0 === (int) $row['changed'] ? rtrim( $title, '.' ) . ': ' . $problems : $title . '. ' . $problems;
				}
				// The time the kept copies were taken, which the undo deadline counts from, so the two always agree.
				$when   = Admin::date( (int) ( $row['created_at'] ?? 0 ) > 0 ? (int) $row['created_at'] : (int) $row['finished_at'] );
				$undone = ! empty( $row['undone'] );
				echo '<li class="sb-event' . ( $id === $open ? ' sb-event-open' : '' ) . '">';
				echo '<div class="sb-event-row"><span class="sb-event-what">' . esc_html( $title ) . '</span>';
				self::site_tag( $names, (int) ( $row['pair_id'] ?? 0 ) );
				echo '<span class="sb-muted sb-small">' . esc_html( $when ) . '</span>';
				if ( $undone && $id !== $open ) {
					// Everything it changed is back as it was, so there is nothing left to undo.
					echo '<span class="sb-muted sb-small sb-recent-undone">' . esc_html__( 'Undone', 'stagebridge' ) . '</span>';
				} elseif ( $id !== $open && ( (int) $row['changed'] > 0 || $only ) && ! empty( $row['undo_available'] ) ) {
					// Undoing Keep choices asks about those conflicts again and changes nothing on either site.
					echo wp_kses( self::undo_link( $id, $title, $when, null !== $job && ! empty( $job->metrics['undo_prominent'] ), false, false ), Markup::allowed() );
				} elseif ( ! empty( $row['gone'] ) ) {
					echo '<span class="sb-muted sb-small sb-recent-undone">' . esc_html( \StageBridge\Recovery\RecoveryService::gone_text() ) . '</span>';
				} elseif ( $only && array() === (array) ( $row['unapplied'] ?? array() ) ) {
					// Choices recorded by an older version, which kept no way to ask about them again.
					echo '<span class="sb-muted sb-small sb-recent-undone">' . esc_html__( 'Nothing to undo', 'stagebridge' ) . '</span>';
				}
				echo '</div>';
				if ( ! empty( $row['partial_undo'] ) && ( ! $undone || ! empty( $row['partial_undo']['incomplete'] ) ) ) {
					// An Undo that only went back in part, or left everything, says how much it put back and left.
					$part = (array) $row['partial_undo'];
					echo '<p class="sb-muted sb-small sb-partial-undo">' . esc_html( self::partial_undo_text( (int) $part['back'], (int) $part['left'], (int) ( $part['incomplete'] ?? 0 ) ) ) . ' <a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'rollback' => (int) $part['rollback_id'] ) ) ) . '">' . esc_html__( 'See what was left', 'stagebridge' ) . '</a></p>';
				}
				foreach ( (array) ( $row['failures'] ?? array() ) as $failure ) {
					/* translators: 1: an item name, 2: what is said about it. */
					echo '<p class="sb-muted sb-small sb-item-failure">' . esc_html( sprintf( __( '%1$s: %2$s', 'stagebridge' ), (string) $failure['label'], (string) $failure['message'] ) ) . '</p>';
				}
				if ( null !== $job && DeploymentService::PACKAGE_INSTALL === $job->job_type && ! empty( $job->metrics['undo_prominent'] ) ) {
					// Staging reported a problem with the update: the warning stands out and Undo is the main button.
					echo wp_kses( self::install_alert( $job ), Markup::allowed() );
				} else {
					foreach ( null === $job ? array() : (array) ( $job->metrics['warnings'] ?? array() ) as $warning ) {
						echo '<p class="sb-muted sb-small">' . esc_html( (string) $warning ) . '</p>';
					}
				}
				if ( null !== $job && ! empty( $job->metrics['elementor_css_note'] ) ) {
					echo '<p class="sb-muted sb-small">' . esc_html( (string) $job->metrics['elementor_css_note'] ) . '</p>';
				}
				$ran = null === $job ? '' : Admin::background_text( $job );
				if ( '' !== $ran ) {
					echo '<p class="sb-muted sb-small sb-event-background">' . esc_html( $ran ) . '</p>';
				}
				if ( $id === $open ) {
					$this->checkpoint( $id, (int) $row['expires_at'], $job );
				}
				echo '</li>';
			}
			foreach ( $reconnects as $entry ) {
				self::reconnect_item( $entry, $names );
			}
			$reconnects = array();
			echo '</ul>';
		}

		if ( array() !== $reconnects ) {
			// No pull or push to list them among.
			echo '<ul class="sb-events sb-reconnects">';
			foreach ( $reconnects as $entry ) {
				self::reconnect_item( $entry, $names );
			}
			echo '</ul>';
		}
		$this->deleted( (array) $overview['deleted'], (int) ( $overview['deleted_total'] ?? 0 ) );
		if ( $open > 0 ) {
			echo '<p><a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY ) ) . '">' . esc_html__( 'Back to History', 'stagebridge' ) . '</a></p>';
		}
		foreach ( (array) $overview['cancelled'] as $cancelled ) {
			echo '<p class="sb-muted sb-small">' . esc_html__( 'Undo', 'stagebridge' ) . ': ' . esc_html( Admin::status( $cancelled ) ) . ': ' . esc_html( $cancelled->error ) . ' <span>' . esc_html( Admin::date( (int) $cancelled->finished_at ) ) . '</span></p>';
		}

		$days = (int) ( $overview['settings']['checkpoint_days'] ?? 0 );
		if ( $days > 0 ) {
			/* translators: %d: number of days. */
			echo '<p class="sb-muted sb-small">' . esc_html( sprintf( _n( 'Each pull and push can be undone for %d day, as long as you keep its staging site.', 'Each pull and push can be undone for %d days, as long as you keep its staging site.', $days, 'stagebridge' ), $days ) ) . '</p>';
		}
	}

	/**
	 * Split the reconnects (newest first) into those that belong above a row finished at a time, and the rest.
	 *
	 * A row with no finish time (below 1) has no place in the order, so it releases none of them.
	 *
	 * @param array<int, array{at: int, pair: int, changed: array<int, string>}> $reconnects Newest first.
	 * @param int                                                                $time       When the row finished.
	 * @return array{0: array<int, array{at: int, pair: int, changed: array<int, string>}>, 1: array<int, array{at: int, pair: int, changed: array<int, string>}>}
	 */
	public static function reconnects_due( array $reconnects, int $time ): array {
		$due = array();
		while ( $time >= 1 && array() !== $reconnects && $reconnects[0]['at'] >= $time ) {
			$due[] = array_shift( $reconnects );
		}
		return array( $due, $reconnects );
	}

	/**
	 * The name of each staging site a list holds rows of, or nothing when they all belong to one.
	 *
	 * A staging site that was removed since keeps the name it had then: its ID is never used again.
	 *
	 * @param \StageBridge\Staging\Pair[] $sites    Staging sites live has now.
	 * @param array<int, mixed>           $pair_ids Pair ID of each row.
	 * @param callable|null               $removed  Name of a staging site that is no longer listed, by pair ID.
	 * @return array<int, string> Name by pair ID.
	 */
	public static function site_names( array $sites, array $pair_ids, ?callable $removed = null ): array {
		$ids = array_unique( array_filter( array_map( 'intval', $pair_ids ) ) );
		if ( count( $ids ) < 2 ) {
			return array();
		}
		$names = array();
		$open  = array_map(
			static function ( $site ): int {
				return (int) $site->id;
			},
			$sites
		);
		foreach ( $ids as $id ) {
			$names[ $id ] = __( 'Removed staging site', 'stagebridge' );
			$was          = null !== $removed && ! in_array( $id, $open, true ) ? (string) $removed( $id ) : '';
			if ( '' !== $was && $names[ $id ] !== $was ) {
				// A removed staging site keeps the name it had when it was removed, marked so a new one of that name differs.
				/* translators: %s: name or address a removed staging site had. */
				$names[ $id ] = sprintf( __( '%s (removed)', 'stagebridge' ), $was );
			}
		}
		foreach ( $sites as $site ) {
			if ( isset( $names[ $site->id ] ) ) {
				$names[ $site->id ] = Admin::pair_name( $site );
			}
		}
		return $names;
	}

	/**
	 * The staging site a row belongs to, when the list names them.
	 *
	 * @param array<int, string> $names   Name by pair ID.
	 * @param int                $pair_id The row's pair.
	 */
	private static function site_tag( array $names, int $pair_id ): void {
		if ( isset( $names[ $pair_id ] ) ) {
			echo '<span class="sb-muted sb-small sb-event-site">' . esc_html( $names[ $pair_id ] ) . '</span>';
		}
	}

	/**
	 * One line for staging being reconnected after a server move. Dates only: nothing secret is ever recorded.
	 *
	 * @param array{at: int, pair: int, changed: array<int, string>} $entry Reconnect record.
	 * @param array<int, string>                                     $names Staging site names by pair ID, empty when rows are not named.
	 */
	private static function reconnect_item( array $entry, array $names = array() ): void {
		echo '<li class="sb-event sb-event-reconnect"><div class="sb-event-row"><span class="sb-event-what">' . esc_html__( 'Reconnected staging', 'stagebridge' ) . '</span>';
		self::site_tag( $names, (int) $entry['pair'] );
		echo '<span class="sb-muted sb-small">' . esc_html( Admin::date( $entry['at'] ) ) . '</span></div></li>';
	}

	/**
	 * What an undone update on staging says: "StageBridge put back Astra Pro 4.2 on staging."
	 *
	 * @param Job $source The package_install or staging_update job that was undone.
	 */
	public static function package_undo_text( Job $source ): string {
		$name = Admin::package_name( $source );
		$old  = trim( (string) ( $source->scope['old'] ?? '' ) );
		if ( '' === $old ) {
			/* translators: %s: plugin or theme name. */
			return sprintf( __( 'StageBridge put back the earlier version of %s on staging.', 'stagebridge' ), $name );
		}
		/* translators: 1: plugin or theme name, 2: the version that is back. */
		return sprintf( __( 'StageBridge put back %1$s %2$s on staging.', 'stagebridge' ), $name, $old );
	}

	/**
	 * The link to a pull or push's Undo page.
	 *
	 * @param int    $id        Deployment ID.
	 * @param string $title     What it did, read out after the link text.
	 * @param string $when      When it finished, read out after the link text.
	 * @param bool   $prominent Show it as the main button.
	 * @param bool   $inverse   Show it on the dark toast.
	 * @param bool   $named     Whether to add the title and date for screen readers. A list row already says them next to the link, so History leaves them out.
	 */
	public static function undo_link( int $id, string $title, string $when, bool $prominent, bool $inverse = false, bool $named = true ): string {
		$class = $inverse ? 'sb-btn sb-btn-inverse' : ( $prominent ? 'sb-btn sb-btn-primary' : '' );
		return '<a' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . ' href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'checkpoint' => $id ) ) ) . '">' . esc_html__( 'Undo', 'stagebridge' ) . ( $named ? Admin::context( trim( $title . ' ' . $when ) ) : '' ) . '</a>';
	}

	/**
	 * The warning of an update that staging reported a problem with, shown as an alert.
	 *
	 * @param Job $job A package_install job.
	 * @return string Escaped markup, or an empty string when staging reported no problem.
	 */
	public static function install_alert( Job $job ): string {
		if ( empty( $job->metrics['undo_prominent'] ) ) {
			return '';
		}
		$html = '<div class="notice notice-warning inline sb-install-alert" role="alert">';
		foreach ( (array) ( $job->metrics['warnings'] ?? array() ) as $warning ) {
			$html .= '<p>' . esc_html( (string) $warning ) . '</p>';
		}
		return $html . '<p>' . self::undo_link( $job->id, Admin::install_title( $job ), '', true ) . '</p></div>';
	}

	/**
	 * Jobs still open: a rollback waiting for review, or one to resume.
	 *
	 * Each says in visible words what it is and how far it is. A backup being made is run and
	 * cancelled on the Full backups tab only: on the Changes tab it is named with a link there,
	 * so it never keeps Undo waiting without a reason (browser test 2026-11-17, issues 3 and 14).
	 *
	 * @param array<int, mixed> $jobs    Open jobs.
	 * @param bool              $backups Whether this is the Full backups tab.
	 */
	private function open_jobs( array $jobs, bool $backups = false ): void {
		foreach ( $jobs as $job ) {
			if ( ! $job instanceof Job ) {
				continue;
			}
			if ( Rollback::JOB_TYPE === $job->job_type && JobStatus::REVIEW === $job->status ) {
				echo '<div class="notice notice-info inline"><p>' . esc_html__( 'An undo is waiting for you.', 'stagebridge' ) . ' <a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'rollback' => $job->id ) ) ) . '">' . esc_html__( 'Open it', 'stagebridge' ) . '</a></p></div>';
				continue;
			}
			/* translators: 1: what the job is, 2: how far it is, such as "Running or paused". */
			$what = sprintf( __( '%1$s: %2$s.', 'stagebridge' ), RecoveryService::job_name( $job ), Admin::status( $job ) );
			if ( RestorePoints::JOB_CREATE === $job->job_type && ! $backups ) {
				echo '<div class="notice notice-info inline sb-open-backup"><p>' . esc_html( $what ) . ' ' . esc_html__( 'Clean up waits until it has finished. Undo works while it runs.', 'stagebridge' ) . ' <a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'tab' => 'backups' ) ) ) . '">' . esc_html__( 'Follow or cancel it on Full backups', 'stagebridge' ) . '</a></p></div>';
				continue;
			}
			echo '<div class="sb-open-job" data-stagebridge-open-job="' . esc_attr( (string) $job->id ) . '"><p class="sb-open-job-what">' . esc_html( $what ) . '</p><p class="sb-actions">';
			echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-resume="' . esc_attr( (string) $job->id ) . '" data-stagebridge-auto="1">' . esc_html__( 'Resume', 'stagebridge' ) . Admin::context( RecoveryService::job_name( $job ) ) . '</button>', Markup::allowed() );
			if ( RestorePoints::JOB_CREATE === $job->job_type && empty( $job->scope['parent'] ) && 'cleanup_failed' !== $job->phase ) {
				echo wp_kses( '<button type="button" class="sb-btn sb-btn-danger-quiet" data-stagebridge-cancel-point="' . esc_attr( (string) $job->id ) . '" data-name="' . esc_attr( RecoveryService::job_name( $job ) ) . '">' . esc_html__( 'Stop the backup', 'stagebridge' ) . Admin::context( RecoveryService::job_name( $job ) ) . '</button>', Markup::allowed() );
			}
			echo '</p></div>';
		}
	}

	/**
	 * The items of one pull or push, to tick what should go back.
	 *
	 * @param int      $deployment_id Deployment job ID.
	 * @param int      $expires_at    When its kept copies are removed.
	 * @param Job|null $job      The deployment, when known.
	 */
	private function checkpoint( int $deployment_id, int $expires_at, ?Job $job = null ): void {
		// One page of entries: each is compared with what the site holds now, and a large pull has thousands.
		// The browser asks for the other pages (rows()) and adds them to this form.
		$detail = $this->recovery->checkpoint( $deployment_id, '', RecoveryService::CHECKPOINT_PAGE );
		$next   = (string) ( $detail['next'] ?? '' );

		$undoable = '' !== $next ? 1 : 0;
		foreach ( $detail['entries'] as $entry ) {
			if ( ! in_array( $entry['state'], array( 'unavailable', 'restored', 'kept' ), true ) ) {
				++$undoable;
			}
		}

		$update = null !== $job && DeploymentService::STAGING_UPDATE === $job->job_type ? $job : null;
		$folder = null !== $update;
		echo '<form id="stagebridge-checkpoint-form" class="sb-panel" data-deployment="' . esc_attr( (string) $deployment_id ) . '"' . ( '' !== $next ? ' data-next="' . esc_attr( $next ) . '"' : '' ) . '>';
		if ( null !== $update ) {
			/* translators: %s: plugin or theme name. */
			echo '<p>' . esc_html( sprintf( __( 'Undo puts the whole old folder of %s back on the staging site. Files the update added are removed, and changes made inside this folder since the update are replaced. This site is not changed.', 'stagebridge' ), Admin::package_name( $update ) ) ) . '</p>';
		}
		if ( array() === $detail['entries'] ) {
			echo '<p>' . esc_html__( 'Nothing in this pull or push can be undone.', 'stagebridge' ) . '</p>';
		} elseif ( $folder ) {
			// One whole folder: there is nothing to pick, so no line asks to tick.
			echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'The old folder', 'stagebridge' ) . '</legend>';
		} else {
			echo '<fieldset><legend>' . esc_html( $undoable > 0 ? __( 'Tick what should go back to how it was before', 'stagebridge' ) : __( 'Nothing in this pull or push can be undone.', 'stagebridge' ) ) . '</legend>';
		}
		echo wp_kses( self::rows( $detail['entries'], $job, $update ), Markup::allowed() );
		if ( array() !== $detail['entries'] ) {
			if ( '' !== $next ) {
				echo '<p class="sb-muted sb-small" id="stagebridge-checkpoint-more" aria-live="polite">' . esc_html__( 'Reading the other items of this pull or push', 'stagebridge' ) . '</p>';
			}
			echo '</fieldset>';
		}
		if ( $expires_at > 0 && $undoable > 0 ) {
			/* translators: %s: date. */
			echo '<p class="sb-muted sb-small">' . esc_html( sprintf( __( 'Can be undone until %s.', 'stagebridge' ), Admin::date( $expires_at ) ) ) . '</p>';
		}
		echo '<div class="sb-actions sb-actions-end"><a class="sb-btn sb-btn-secondary" href="' . esc_url( Admin::url( Admin::PAGE_HISTORY ) ) . '">' . esc_html__( 'Close', 'stagebridge' ) . '</a>';
		if ( $undoable > 0 ) {
			// Undo waits until the browser has read every page of items.
			echo '<button type="button" class="sb-btn sb-btn-primary" id="stagebridge-rollback-selected"' . ( '' !== $next ? ' disabled' : '' ) . '>' . esc_html( $folder ? __( 'Undo this update', 'stagebridge' ) : __( 'Undo the ticked items', 'stagebridge' ) ) . '</button>';
		}
		echo '</div>';
		echo '</form>';
	}

	/**
	 * The rows of the Undo panel for some entries: one per entry, and one per plugin or theme for its files.
	 * The first page is part of the panel, the other pages come through the checkpoint route.
	 *
	 * @param list<array<string, mixed>> $entries Checkpoint entries.
	 * @param Job|null                   $job     The deployment, when known.
	 * @param Job|null                   $update  The staging update this is the folder of, when it is one.
	 * @return string Escaped markup.
	 */
	public static function rows( array $entries, ?Job $job, ?Job $update = null ): string {
		$manifests = null === $job ? array() : (array) ( $job->metrics['packages'] ?? array() );
		ob_start();
		foreach ( self::package_groups( $entries, $manifests, null === $update ) as $group ) {
			if ( '' !== $group['package'] ) {
				self::package_row( $group );
				continue;
			}
			foreach ( $group['entries'] as $entry ) {
				self::entry_row( $entry, $update );
			}
		}
		return (string) ob_get_clean();
	}

	/**
	 * One row of the Undo panel: a box, what goes back, and what kind of thing it is.
	 *
	 * @param array<string, mixed> $entry  Checkpoint entry.
	 * @param Job|null             $update The staging update this is the folder of, when it is one.
	 */
	private static function entry_row( array $entry, ?Job $update ): void {
		$id = 'stagebridge-entry-' . (string) $entry['uuid'];
		echo '<div class="sb-check-row"><input type="checkbox" id="' . esc_attr( $id ) . '" name="uuids[]" value="' . esc_attr( (string) $entry['uuid'] ) . '" data-undo="' . esc_attr( (string) $entry['action'] ) . '"' . ( empty( $entry['makes_again'] ) ? '' : ' data-undo-again="1"' ) . esc_attr( self::checkpoint_choice( (string) $entry['state'] ) ) . '>';
		echo '<label for="' . esc_attr( $id ) . '"><span class="sb-item-name">' . esc_html( (string) $entry['label'] ) . '</span>';
		if ( 'kept' !== $entry['state'] ) {
			// What Undo keeps says so in its own reason below.
			echo ' <span class="sb-muted sb-small">' . esc_html( self::action( (string) $entry['action'] ) ) . '</span>';
		}
		if ( 'restorable' !== $entry['state'] ) {
			echo ' <span class="sb-muted sb-small">' . esc_html( '' !== (string) ( $entry['reason'] ?? '' ) ? (string) $entry['reason'] : self::state( (string) $entry['state'] ) ) . '</span>';
		}
		self::option_line( $entry );
		echo '</label><span class="sb-item-kind">' . esc_html( null !== $update ? self::folder_kind( (string) ( $update->scope['kind'] ?? '' ) ) : Admin::type( (string) $entry['type'] ) ) . '</span></div>';
	}

	/**
	 * The files of one plugin or theme: one row to tick, the files listed under a disclosure.
	 *
	 * Undo already puts back every file of a package together, so the row carries all of them and
	 * there is no box for a single file.
	 *
	 * @param array{package: string, kind: string, name: string, from: string, to: string, action: string, entries: list<array<string, mixed>>} $group Package group.
	 */
	private static function package_row( array $group ): void {
		$id      = 'stagebridge-package-' . md5( $group['package'] );
		$uuids   = array();
		$note    = '';
		$prefix  = $group['package'] . '/';
		$blocked = false;
		foreach ( $group['entries'] as $entry ) {
			$why = '' !== (string) ( $entry['reason'] ?? '' ) ? (string) $entry['reason'] : self::state( (string) $entry['state'] );
			if ( 'unavailable' === $entry['state'] ) {
				// Undo puts back the whole package or none of it, so one file that cannot come back stops the row.
				$blocked = true;
				$note    = '' === $note ? $why : $note;
				continue;
			}
			if ( 'restored' === $entry['state'] ) {
				$note = '' === $note ? $why : $note;
				continue;
			}
			$uuids[] = (string) $entry['uuid'];
			if ( '' === $note && 'restorable' !== $entry['state'] ) {
				$note = $why;
			}
		}
		if ( $blocked ) {
			$uuids = array();
		}
		echo '<div class="sb-check-row sb-package-row"><input type="checkbox" id="' . esc_attr( $id ) . '" data-package="' . esc_attr( $group['package'] ) . '" data-uuids="' . esc_attr( implode( ' ', $uuids ) ) . '" data-undo="' . esc_attr( $group['action'] ) . '"' . ( $blocked ? ' data-blocked="1"' : '' ) . ( array() === $uuids ? ' disabled' : ' checked' ) . '>';
		echo '<label for="' . esc_attr( $id ) . '"><span class="sb-item-name">' . esc_html( $group['name'] ) . '</span> <span class="sb-muted sb-small">' . esc_html( self::package_action( $group ) ) . '</span>';
		if ( '' !== $note ) {
			echo ' <span class="sb-muted sb-small">' . esc_html( $note ) . '</span>';
		}
		echo '</label><span class="sb-item-kind">' . esc_html( self::folder_kind( $group['kind'] ) ) . '</span></div>';
		$count = count( $group['entries'] );
		if ( 1 === $count && self::path_of( $group['entries'][0] ) === $group['package'] ) {
			// A plugin that is one file has nothing to disclose.
			return;
		}
		/* translators: %s: number of files. */
		echo '<details class="sb-package-files"><summary><span class="sb-files-count">' . esc_html( sprintf( _n( 'Show %s file', 'Show %s files', $count, 'stagebridge' ), number_format_i18n( $count ) ) ) . '</span>' . wp_kses( Admin::context( $group['name'] ), Markup::allowed() ) . '</summary><ul>';
		foreach ( $group['entries'] as $entry ) {
			$key = self::path_of( $entry );
			echo '<li><span class="sb-package-file">' . esc_html( \StageBridge\Files\PortableName::shown( 0 === strpos( $key, $prefix ) ? substr( $key, strlen( $prefix ) ) : $key ) ) . '</span>';
			if ( $entry['action'] !== $group['action'] ) {
				echo ' <span class="sb-muted sb-small">' . esc_html( self::action( (string) $entry['action'] ) ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul></details>';
	}

	/**
	 * What undoing a plugin or theme does, with its version change when both are known.
	 *
	 * @param array{package: string, kind: string, name: string, from: string, to: string, action: string, entries: list<array<string, mixed>>} $group Package group.
	 */
	private static function package_action( array $group ): string {
		if ( Rollback::RESTORE !== $group['action'] || '' === $group['to'] ) {
			return self::action( $group['action'] );
		}
		if ( '' === $group['from'] || $group['from'] === $group['to'] ) {
			/* translators: %s: the version that comes back. */
			return sprintf( __( 'goes back to version %s', 'stagebridge' ), $group['to'] );
		}
		/* translators: 1: the version now, 2: the version that comes back. */
		return sprintf( __( 'goes back from version %1$s to %2$s', 'stagebridge' ), $group['from'], $group['to'] );
	}

	/**
	 * The portable path of a file entry. A long path is kept under a hash key, which the service resolves into `path`.
	 *
	 * @param array<string, mixed> $entry Entry or undo item.
	 */
	private static function path_of( array $entry ): string {
		$path = (string) ( $entry['path'] ?? '' );
		if ( '' !== $path ) {
			return $path;
		}
		$key = (string) ( $entry['key'] ?? '' );
		return '' !== $key && '#' !== $key[0] ? $key : '';
	}

	/**
	 * What an Undo put back and what it left, with the files of a plugin or theme counted once together, as the panel counts them.
	 *
	 * A package counts as put back when any of its files was, and as left otherwise.
	 *
	 * @param array<int, array<string, mixed>> $items Undo items.
	 * @return array{back: int, left: int, incomplete: int} Those that are back but not whole count as back too.
	 */
	public static function undo_counts( array $items ): array {
		$part  = 0;
		$back  = 0;
		$left  = 0;
		$units = array();
		foreach ( $items as $item ) {
			$done = 'committed' === $item['status'] && 'already_restored' !== $item['reason'];
			if ( 'failed' === $item['status'] && Rollback::ERROR_INCOMPLETE === ( $item['error'] ?? '' ) ) {
				$done = true;
				++$part;
			}
			$path    = 'file' === ( $item['type'] ?? '' ) && Rollback::REOPEN !== ( $item['action'] ?? '' ) ? self::path_of( $item ) : '';
			$package = '' === $path ? '' : Packages::of( $path );
			if ( '' === $package || ! in_array( Packages::kind( $package ), array( Packages::PLUGIN, Packages::THEME ), true ) ) {
				$done ? ++$back : ++$left;
				continue;
			}
			$units[ $package ] = ( $units[ $package ] ?? false ) || $done;
		}
		foreach ( $units as $done ) {
			$done ? ++$back : ++$left;
		}
		return array(
			'back'       => $back,
			'left'       => $left,
			'incomplete' => $part,
		);
	}

	/**
	 * Entries of an Undo, with the files of each plugin or theme together.
	 *
	 * A group with a package is every file of that plugin or theme, placed where its first file was. Every
	 * other entry is a group of its own with no package.
	 *
	 * @param array<int, array<string, mixed>> $entries   Checkpoint entries.
	 * @param array<int, mixed>                $manifests Packages the deployment recorded: name and versions of each.
	 * @param bool                             $group     Whether to group at all. An update's folder is one entry already.
	 * @return list<array{package: string, kind: string, name: string, from: string, to: string, action: string, entries: list<array<string, mixed>>}>
	 */
	public static function package_groups( array $entries, array $manifests, bool $group = true ): array {
		$groups = array();
		$at     = array();
		foreach ( $entries as $entry ) {
			$key     = self::path_of( $entry );
			$package = $group && 'file' === ( $entry['type'] ?? '' ) && Rollback::REOPEN !== ( $entry['action'] ?? '' ) && '' !== $key ? Packages::of( $key ) : '';
			$kind    = '' === $package ? '' : Packages::kind( $package );
			if ( ! in_array( $kind, array( Packages::PLUGIN, Packages::THEME ), true ) ) {
				$groups[] = array(
					'package' => '',
					'kind'    => '',
					'name'    => '',
					'from'    => '',
					'to'      => '',
					'action'  => '',
					'entries' => array( $entry ),
				);
				continue;
			}
			if ( ! isset( $at[ $package ] ) ) {
				$name = '';
				$from = '';
				$to   = '';
				foreach ( $manifests as $manifest ) {
					if ( is_array( $manifest ) && ( $manifest['package'] ?? '' ) === $package ) {
						$from = (string) ( $manifest['source_version'] ?? '' );
						$to   = (string) ( $manifest['destination_version'] ?? '' );
					}
				}
				$at[ $package ] = count( $groups );
				$groups[]       = array(
					'package' => $package,
					'kind'    => $kind,
					'name'    => '',
					'from'    => $from,
					'to'      => $to,
					'action'  => '',
					'entries' => array(),
				);
			}
			$label = (string) ( $entry['label'] ?? '' );
			if ( '' === $groups[ $at[ $package ] ]['name'] && '' !== $label && '#' !== $label[0] && false === strpos( $label, '/' ) ) {
				// A file whose name was not read is labelled by its path: only a real name counts.
				$groups[ $at[ $package ] ]['name'] = $label;
			}
			$groups[ $at[ $package ] ]['entries'][] = $entry;
		}
		foreach ( $groups as $index => $one ) {
			if ( '' === $one['package'] ) {
				continue;
			}
			if ( '' === $one['name'] ) {
				$groups[ $index ]['name'] = basename( $one['package'] );
			}
			$actions                    = array_unique( array_map( 'strval', array_column( $one['entries'], 'action' ) ) );
			$groups[ $index ]['action'] = in_array( Rollback::RESTORE, $actions, true ) ? Rollback::RESTORE : (string) reset( $actions );
		}
		return $groups;
	}

	/**
	 * The result of an Undo that went back only in part: "Undo put back 1 item and left 2 items as they are.", or not at all.
	 *
	 * @param int $back Items put back.
	 * @param int $left Items left as they are.
	 * @param int $part Of those put back, the ones that are not whole.
	 */
	public static function partial_undo_text( int $back, int $left, int $part = 0 ): string {
		if ( $part > 0 ) {
			/* translators: %s: number of items. */
			$text = 0 === $left ? sprintf( _n( 'Undo put back %s item.', 'Undo put back %s items.', $back, 'stagebridge' ), number_format_i18n( $back ) ) : self::partial_undo_text( $back, $left );
			/* translators: %s: number of items. */
			return $text . ' ' . sprintf( _n( '%s of them is back but not whole.', '%s of them are back but not whole.', $part, 'stagebridge' ), number_format_i18n( $part ) );
		}
		if ( 0 === $back ) {
			/* translators: %s: number of items. */
			return sprintf( _n( 'Undo changed nothing: %s item was left as it is.', 'Undo changed nothing: %s items were left as they are.', $left, 'stagebridge' ), number_format_i18n( $left ) );
		}
		/* translators: 1: items put back, 2: items left as they are. */
		return sprintf( __( 'Undo put back %1$s and left %2$s.', 'stagebridge' ), sprintf( _n( '%s item', '%s items', $back, 'stagebridge' ), number_format_i18n( $back ) ), sprintf( _n( '%s item as it is', '%s items as they are', $left, 'stagebridge' ), number_format_i18n( $left ) ) );
	}

	/**
	 * What the one item of a whole folder Undo is: a plugin or a theme.
	 *
	 * @param string $kind The update's kind, plugin or theme.
	 */
	private static function folder_kind( string $kind ): string {
		return 'theme' === $kind ? __( 'Theme', 'stagebridge' ) : __( 'Plugin', 'stagebridge' );
	}

	/**
	 * Every available undo starts selected; unavailable items cannot be selected.
	 *
	 * @param string $state Checkpoint state.
	 */
	public static function checkpoint_choice( string $state ): string {
		return in_array( $state, array( 'unavailable', 'restored', 'kept' ), true ) ? ' disabled' : ' checked';
	}

	/**
	 * Removed items that can still be brought back.
	 *
	 * A plugin switched off or a theme switched away from was not removed: its
	 * pull or push lists it under Undo, not here.
	 *
	 * @param array<int, mixed> $deleted Deleted items.
	 * @return list<array<string, mixed>>
	 */
	public static function bring_back_rows( array $deleted ): array {
		$rows = array();
		foreach ( $deleted as $item ) {
			if ( ! is_array( $item ) || in_array( (string) ( $item['state'] ?? '' ), array( 'unavailable', 'restored' ), true ) ) {
				continue;
			}
			if ( in_array( (string) ( $item['type'] ?? '' ), array( PluginStateAdapter::TYPE, ThemeStateAdapter::TYPE ), true ) ) {
				continue;
			}
			$rows[] = $item;
		}
		return $rows;
	}

	/**
	 * Items a pull or push removed that can still be brought back.
	 *
	 * @param array<int, mixed> $deleted Deleted items.
	 * @param int               $total   How many removed items there are, when only the newest are given.
	 */
	private function deleted( array $deleted, int $total = 0 ): void {
		$rows = self::bring_back_rows( $deleted );
		if ( array() === $rows ) {
			return;
		}
		echo '<section class="sb-section" aria-labelledby="sb-deleted-title"><h2 id="sb-deleted-title" class="sb-section-title">' . esc_html__( 'Removed items you can bring back', 'stagebridge' ) . '</h2><ul class="sb-events">';
		foreach ( $rows as $item ) {
			echo '<li class="sb-event"><div class="sb-event-row"><span class="sb-event-what">' . esc_html( (string) $item['label'] ) . ' <span class="sb-item-kind">' . esc_html( Admin::type( (string) $item['type'] ) ) . '</span></span>';
			self::setting_key( $item );
			echo '<span class="sb-muted sb-small">' . esc_html( Admin::date( (int) $item['deleted_at'] ) ) . '</span>';
			echo wp_kses( '<button type="button" class="sb-btn-link" data-stagebridge-rollback-start="' . esc_attr( (string) $item['deployment_id'] ) . '" data-uuids="' . esc_attr( (string) $item['uuid'] ) . '"' . ( empty( $item['makes_again'] ) ? '' : ' data-undo-again="1"' ) . '>' . esc_html__( 'Bring back', 'stagebridge' ) . Admin::context( (string) $item['label'] ) . '</button></div></li>', Markup::allowed() );
		}
		echo '</ul>';
		if ( $total > count( $rows ) ) {
			echo '<p><a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY, array( 'removed' => 'all' ) ) ) . '">' . esc_html__( 'Show all removed items', 'stagebridge' ) . '</a></p>';
		}
		echo '</section>';
	}

	/**
	 * What an undo will do, items changed since asking for a choice.
	 *
	 * @param int $job_id Rollback job ID.
	 */
	private function rollback( int $job_id ): void {
		$items = $this->recovery->rollback_items( $job_id );
		$job   = $this->recovery->job( $job_id );
		if ( null === $job ) {
			return;
		}
		$review = JobStatus::REVIEW === $job->status;
		$whole  = false;
		$source = null;
		$folder = ! empty( $job->scope['folder'] );
		$counts = array();

		echo '<section class="sb-panel" aria-labelledby="sb-undo-title">';
		echo '<h2 id="sb-undo-title" class="sb-section-title">' . esc_html( $review ? __( 'Ready to undo', 'stagebridge' ) : Admin::status( $job ) ) . '</h2>';
		if ( '' !== $job->error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( FailureDetails::error_for_person( $job ) ) . '</p>';
			FailureDetails::render_technical( $job );
			echo '</div>';
		}
		if ( in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
			// The result of an undo, in words: browser test 2026-11-17, issue 9 ended with no message at all.
			$counts = self::undo_counts( $items );
			$back   = $counts['back'];
			$left   = $counts['left'];
			$part   = $counts['incomplete'];
			$source = $this->recovery->undone_job( $job );
			if ( JobStatus::COMPLETED === $job->status && null !== $source && in_array( $source->job_type, array( DeploymentService::PACKAGE_INSTALL, DeploymentService::STAGING_UPDATE ), true ) ) {
				// An update on staging is one plugin or theme: say which one and which version went back, not how many items.
				$text  = self::package_undo_text( $source );
				$left  = 0;
				$whole = true;
			} elseif ( 0 === $back ) {
				$text = __( 'Undo finished, but it put nothing back. Each item below says why.', 'stagebridge' );
			} elseif ( $left > 0 ) {
				/* translators: 1: items put back, 2: items left as they are. */
				$text = sprintf( __( 'Undo finished: %1$s put back, %2$s left as they are. Each item below says why.', 'stagebridge' ), number_format_i18n( $back ), number_format_i18n( $left ) );
			} else {
				/* translators: %s: number of items. */
				$text = sprintf( _n( 'Undo finished: %s item put back.', 'Undo finished: %s items put back.', $back, 'stagebridge' ), number_format_i18n( $back ) );
			}
			if ( $part > 0 ) {
				/* translators: %s: number of items. */
				$text .= ' ' . sprintf( _n( '%s of them is back but not whole. Its row below says what to check.', '%s of them are back but not whole. Their rows below say what to check.', $part, 'stagebridge' ), number_format_i18n( $part ) );
			}
			$private = count( array_filter( array_filter( $items, array( self::class, 'came_back' ) ), array( self::class, 'back_private' ) ) );
			if ( $private > 0 ) {
				/* translators: %s: number of items. */
				$text .= ' ' . sprintf( _n( 'Visitors do not find %s of them until you publish it.', 'Visitors do not find %s of them until you publish them.', $private, 'stagebridge' ), number_format_i18n( $private ) );
			}
			echo '<div class="notice notice-' . ( 0 === $left && 0 === $part && 0 === $private ? 'success' : 'warning' ) . ' inline" role="status"><p>' . esc_html( $text ) . '</p></div>';
			foreach ( (array) ( $job->metrics['warnings'] ?? array() ) as $warning ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( (string) $warning ) . '</p></div>';
			}
		}
		if ( $review ? array() !== array_filter( $items, array( self::class, 'makes_again' ) ) : ( ! empty( $job->metrics[ Rollback::RENEWED ] ) && ( $counts['back'] ?? 0 ) > 0 ) ) {
			// StageBridge can't know whether a plugin keeps any, so it says no more than that.
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'What Undo makes again may come back without settings that other plugins keep in their own tables or options, such as the SEO texts of a category, so you may have to set those again.', 'stagebridge' ) . esc_html( self::open_note( $items, $review ) ) . '</p></div>';
		}
		$unread = RecoveryService::unread_note( $job );
		if ( '' !== $unread ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $unread ) . '</p></div>';
		}
		// The list of what an undo is doing is replaced by its progress while it runs.
		$running = in_array( $job->status, array( JobStatus::READY, JobStatus::RUNNING ), true );
		echo '<ul class="sb-items sb-undo-preview"' . ( $running ? ' hidden' : '' ) . '>';
		$count = 0;
		if ( $review ) {
			$items = self::with_their_picture( $items );
		}
		// A finished Undo lists a plugin or theme once, with its files under a disclosure, as the choice screen does.
		$grouped   = ! $review && ! $running && ! $folder;
		$manifests = $grouped && null !== $source ? (array) ( $source->metrics['packages'] ?? array() ) : array();
		foreach ( self::package_groups( $items, $manifests, $grouped ) as $group ) {
			if ( '' !== $group['package'] ) {
				self::finished_package( $group, $job->status );
				continue;
			}
			foreach ( $group['entries'] as $item ) {
				// Counted: what the undo will put back. An item changed since is counted once it is chosen to be undone anyway.
				if ( empty( $item['blocked'] ) && ( '' === $item['conflict_type'] || Rollback::RESTORE_ANYWAY === ( $item['resolution'] ?? '' ) || ! $review ) ) {
					++$count;
				}
				self::undo_item( $item, $job, $review, $whole, $folder, self::back_private( $item ) ? $this->recovery->edit_address( $job, $item ) : '' );
			}
		}
		echo '</ul>';

		if ( $review ) {
			echo '<div class="sb-actions sb-actions-end sb-undo-preview">';
			echo '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-rollback-cancel="' . esc_attr( (string) $job_id ) . '">' . esc_html__( 'Cancel', 'stagebridge' ) . '</button>';
			/* translators: %s: number of items. */
			echo '<button type="button" class="sb-btn sb-btn-primary" data-stagebridge-rollback-approve="' . esc_attr( (string) $job_id ) . '" data-count="' . esc_attr( (string) $count ) . '">' . esc_html( $folder ? __( 'Undo this update', 'stagebridge' ) : sprintf( _n( 'Undo %s item', 'Undo %s items', $count, 'stagebridge' ), number_format_i18n( $count ) ) ) . '</button>';
			echo '</div>';
		} elseif ( in_array( $job->status, array( JobStatus::READY, JobStatus::RUNNING ), true ) ) {
			echo '<p><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-resume="' . esc_attr( (string) $job_id ) . '" data-stagebridge-auto="1">' . esc_html__( 'Resume', 'stagebridge' ) . '</button></p>';
		} else {
			echo '<p><a href="' . esc_url( Admin::url( Admin::PAGE_HISTORY ) ) . '">' . esc_html__( 'Back to History', 'stagebridge' ) . '</a></p>';
		}
		echo '</section>';
	}

	/**
	 * The items of an Undo in review, with a word on each file that stays with its picture (UsedByNow::picture_stays()):
	 * a file is never said to be removed when its picture is kept.
	 *
	 * @param array<int, array<string, mixed>> $items Undo items.
	 * @return array<int, array<string, mixed>>
	 */
	public static function with_their_picture( array $items ): array {
		$kept = array();
		$asks = array();
		foreach ( $items as $item ) {
			$uuid = (string) ( $item['uuid'] ?? '' );
			if ( ! empty( $item['blocked'] ) || self::chosen_to_stay( $item ) ) {
				$kept[ $uuid ] = true;
			} elseif ( 'conflict' === $item['status'] ) {
				$asks[ $uuid ] = true;
			}
		}
		foreach ( $items as $index => $item ) {
			$picture = $item['picture'] ?? null;
			if ( null === $picture || ! empty( $item['blocked'] ) || 'pending' !== $item['status'] ) {
				continue;
			}
			if ( '' === $picture || isset( $kept[ $picture ] ) ) {
				$items[ $index ]['blocked'] = UsedByNow::picture_note();
			} elseif ( isset( $asks[ $picture ] ) ) {
				$items[ $index ]['blocked'] = __( 'Stays, unless you choose to undo its picture.', 'stagebridge' );
			}
		}
		return $items;
	}

	/**
	 * Whether a person chose to keep an item of an Undo as it is.
	 *
	 * @param array<string, mixed> $item Undo item.
	 */
	private static function chosen_to_stay( array $item ): bool {
		return 'skipped' === $item['status'] && Rollback::SKIP === ( $item['resolution'] ?? '' );
	}

	/**
	 * Whether an Undo in review makes an item again, unless its answer or a block leaves it.
	 *
	 * @param array<string, mixed> $item Undo item.
	 */
	private static function makes_again( array $item ): bool {
		return ! empty( $item['makes_again'] ) && empty( $item['blocked'] ) && ! self::chosen_to_stay( $item );
	}

	/**
	 * One item of an Undo's list: what it is, what happens or happened to it, and the answers to a conflict.
	 *
	 * @param array<string, mixed> $item   Undo item.
	 * @param Job                  $job    The Undo.
	 * @param bool                 $review Whether the Undo waits for review.
	 * @param bool                 $whole  Whether a finished update's sentence says it all, so no item has a status.
	 * @param bool                 $folder Whether the Undo is one whole folder.
	 * @param string               $edit   Where a person looks at one that was made again as private.
	 */
	private static function undo_item( array $item, Job $job, bool $review, bool $whole, bool $folder, string $edit = '' ): void {
		$job_id = $job->id;
		echo '<li class="sb-item"><span class="sb-item-name">' . esc_html( (string) $item['label'] );
		if ( $whole || self::says_action( $item, $job->status ) ) {
			echo ' <span class="sb-muted sb-small">' . esc_html( self::action( (string) $item['action'] ) ) . '</span>';
		}
		self::option_line( $item );
		// After a finished update undo every file reads as already as it was, because it now is: the sentence above says what went back.
		$status = $whole ? '' : self::item_status( $item, $job->status );
		if ( '' !== $status ) {
			echo '<span class="sb-item-warning">' . esc_html( $status ) . '</span>';
		}
		if ( $review && ! empty( $item['fields_unknown'] ) && empty( $item['blocked'] ) && ! self::chosen_to_stay( $item ) ) {
			echo '<span class="sb-item-warning">' . esc_html(
				\StageBridge\Kernel\Recovery\CheckpointEntry::FIELDS_DELETED === $item['fields_unknown']
					? __( 'It was deleted for good on this site since. Fields other plugins kept on it, such as a picture or an icon, went with it and will not come back.', 'stagebridge' )
					: __( 'Fields other plugins kept on it, such as a picture or an icon, will not come back. The copy was made by an earlier version of StageBridge, which did not keep them.', 'stagebridge' )
			) . '</span>';
		}
		self::private_line( $item, $job_id, $review, $edit );
		if ( '' !== $item['conflict_type'] && $review ) {
			echo '<span class="sb-actions">';
			foreach ( Rollback::RESOLUTIONS as $resolution ) {
				if ( ( $item['resolution'] ?? '' ) === $resolution ) {
					// The chosen answer is shown as the row's status instead of as a button.
					continue;
				}
				$label = Rollback::RESTORE_ANYWAY === $resolution ? __( 'Undo anyway', 'stagebridge' ) : __( 'Keep as it is', 'stagebridge' );
				echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-rollback-resolve="' . esc_attr( $resolution ) . '" data-job="' . esc_attr( (string) $job_id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '">' . esc_html( $label ) . Admin::context( (string) $item['label'] ) . '</button>', Markup::allowed() );
			}
			echo '</span>';
		}
		echo '</span><span class="sb-item-kind">' . esc_html( $folder ? self::folder_kind( (string) ( $job->scope['kind'] ?? '' ) ) : Admin::type( (string) $item['type'] ) ) . '</span></li>';
	}

	/**
	 * Whether an Undo put an item back, whole or not.
	 *
	 * @param array<string, mixed> $item Undo item.
	 */
	private static function came_back( array $item ): bool {
		return 'committed' === $item['status'] || Rollback::ERROR_INCOMPLETE === ( $item['error'] ?? '' );
	}

	/**
	 * Whether an Undo made an item again and left it private, also one that failed because it did not read back the same:
	 * it is there, and nobody else would say that visitors do not find it. The same when an Undo before this one did.
	 *
	 * @param array<string, mixed> $item Undo item.
	 */
	private static function back_private( array $item ): bool {
		return ! empty( $item['stays_private'] ) && ( self::came_back( $item ) || ( 'failed' === $item['status'] && '' !== (string) ( $item['new_key'] ?? '' ) )
			|| ( 'skipped' === $item['status'] && 'already_restored' === ( $item['reason'] ?? '' ) ) );
	}

	/**
	 * What an Undo that makes categories or pictures again says about who may see them. WordPress has no private ones.
	 *
	 * @param array<int, array<string, mixed>> $items  Undo items.
	 * @param bool                             $review Whether the Undo waits for review.
	 */
	private static function open_note( array $items, bool $review ): string {
		foreach ( $items as $item ) {
			if ( in_array( $item['type'] ?? '', array( References::TYPE_TERM, References::TYPE_ATTACHMENT ), true ) && self::makes_again( $item ) && ( $review || self::came_back( $item ) ) ) {
				return ' ' . __( 'If another plugin decides who may see a category or a picture, set that rule again too. Undo cannot keep those private.', 'stagebridge' );
			}
		}
		return '';
	}

	/**
	 * What a row says about who sees a page that is made again under a new number, and the other choice.
	 *
	 * @param array<string, mixed> $item   Undo item.
	 * @param int                  $job_id The Undo.
	 * @param bool                 $review Whether the Undo waits for review.
	 * @param string               $edit   Where a person looks at it once it is back.
	 */
	private static function private_line( array $item, int $job_id, bool $review, string $edit ): void {
		$used = '' === (string) ( $item['private_use'] ?? '' ) ? '' : ' ' . sprintf(
			/* translators: %s: how the site uses a page, such as "it is your homepage, it is in a menu". */
			__( 'Take care, %s.', 'stagebridge' ),
			(string) $item['private_use']
		);
		if ( self::back_private( $item ) ) {
			$back = 'draft' === ( $item['waits_as'] ?? '' )
				? __( 'It is back, but as a draft. Check who may see it, then publish it. Until then visitors do not find it.', 'stagebridge' )
				: __( 'It is back, but private. Check who may see it, then publish it. Until then visitors do not find it.', 'stagebridge' );
			echo '<span class="sb-item-warning">' . esc_html( $back . $used );
			if ( '' !== $edit ) {
				echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Open it in the editor', 'stagebridge' ) . wp_kses( Admin::context( (string) $item['label'] ), Markup::allowed() ) . '</a>';
			}
			echo '</span>';
			return;
		}
		if ( ! $review || empty( $item['can_open'] ) || ! empty( $item['blocked'] ) || self::chosen_to_stay( $item ) || 'conflict' === $item['status'] ) {
			return;
		}
		$private = ! empty( $item['stays_private'] );
		echo '<span class="sb-item-warning">' . esc_html(
			$private
				? __( 'This has to be made again. If another plugin decides who may see it, that rule may not fit it any more. It stays private until you have looked at it and published it. Until then visitors do not find it.', 'stagebridge' ) . $used
				: __( 'It will be published at once, as you chose. If another plugin decides who may see it, set that rule again.', 'stagebridge' )
		) . '</span><span class="sb-actions">';
		echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary sb-btn-small" data-stagebridge-rollback-resolve="' . esc_attr( $private ? Rollback::PUBLISH : Rollback::KEEP_PRIVATE ) . '" data-job="' . esc_attr( (string) $job_id ) . '" data-uuid="' . esc_attr( (string) $item['uuid'] ) . '">' . esc_html( $private ? __( 'Publish it at once', 'stagebridge' ) : __( 'Keep it private', 'stagebridge' ) ) . Admin::context( (string) $item['label'] ) . '</button>', Markup::allowed() );
		echo '</span>';
	}

	/**
	 * Whether a row says what Undo does to its item. Once the Undo is over, only when it did it: an item it left
	 * as it was is never said to have been removed or to have gone back, and one it always leaves (a new product) never is.
	 *
	 * @param array<string, mixed> $item       Undo item.
	 * @param string               $job_status Status of the Undo.
	 */
	private static function says_action( array $item, string $job_status ): bool {
		if ( ! empty( $item['blocked'] ) || self::chosen_to_stay( $item ) ) {
			return false;
		}
		return in_array( $job_status, array( JobStatus::PLANNING, JobStatus::REVIEW, JobStatus::READY, JobStatus::RUNNING ), true )
			|| 'committed' === $item['status']
			|| ( 'already_restored' === ( $item['reason'] ?? '' ) && 'failed' !== $item['status'] && in_array( $job_status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) );
	}

	/**
	 * A plugin or theme in a finished Undo's list: one row, with its files and what became of each under a disclosure.
	 *
	 * @param array{package: string, kind: string, name: string, from: string, to: string, action: string, entries: list<array<string, mixed>>} $group  Package group.
	 * @param string                                                                                                                            $status Status of the Undo.
	 */
	private static function finished_package( array $group, string $status ): void {
		$prefix   = $group['package'] . '/';
		$statuses = array();
		$did      = array();
		foreach ( $group['entries'] as $entry ) {
			if ( self::says_action( $entry, $status ) ) {
				$did[] = (string) $entry['action'];
			}
			$text = self::item_status( $entry, $status );
			if ( '' !== $text ) {
				$statuses[ $text ] = $text;
			}
		}
		echo '<li class="sb-item sb-package-item"><span class="sb-item-name">' . esc_html( $group['name'] );
		if ( in_array( $group['action'], $did, true ) ) {
			// Not when only files the pull added went and the changed ones stayed: the files below say so.
			echo ' <span class="sb-muted sb-small">' . esc_html( self::package_action( $group ) ) . '</span>';
		}
		foreach ( $statuses as $text ) {
			echo '<span class="sb-item-warning">' . esc_html( $text ) . '</span>';
		}
		$count = count( $group['entries'] );
		if ( 1 !== $count || self::path_of( $group['entries'][0] ) !== $group['package'] ) {
			/* translators: %s: number of files. */
			echo '<details class="sb-package-files"><summary>' . esc_html( sprintf( _n( 'Show %s file', 'Show %s files', $count, 'stagebridge' ), number_format_i18n( $count ) ) ) . wp_kses( Admin::context( $group['name'] ), Markup::allowed() ) . '</summary><ul>';
			foreach ( $group['entries'] as $entry ) {
				$key = self::path_of( $entry );
				echo '<li><span class="sb-package-file">' . esc_html( \StageBridge\Files\PortableName::shown( 0 === strpos( $key, $prefix ) ? substr( $key, strlen( $prefix ) ) : $key ) ) . '</span>';
				if ( $entry['action'] !== $group['action'] && self::says_action( $entry, $status ) ) {
					echo ' <span class="sb-muted sb-small">' . esc_html( self::action( (string) $entry['action'] ) ) . '</span>';
				} elseif ( array() !== $did && ! self::says_action( $entry, $status ) ) {
					// Some files were put back and this one was not, so it says so itself.
					echo ' <span class="sb-muted sb-small">' . esc_html( self::item_status( $entry, $status ) ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul></details>';
		}
		echo '</span><span class="sb-item-kind">' . esc_html( self::folder_kind( $group['kind'] ) ) . '</span></li>';
	}

	/**
	 * A plugin setting's exact option name on a line of its own under its Undo row, so the row's
	 * sentence ends with what Undo does (a real site, rc.10: "... goes back to the earlier version
	 * elementor_editor_break_lines") and the name stays visible and read out to everyone.
	 *
	 * @param array<string, mixed> $item Checkpoint or rollback item.
	 */
	private static function option_line( array $item ): void {
		if ( 'plugin_setting' === ( $item['type'] ?? '' ) && ! empty( $item['key'] ) ) {
			/* translators: %s: exact option name of a plugin setting, such as elementor_editor_break_lines. */
			echo ' <span class="sb-muted sb-small sb-option-name">' . esc_html( sprintf( __( 'Option name: %s', 'stagebridge' ), (string) $item['key'] ) ) . '</span>';
		}
	}

	/**
	 * Keep the exact option name beside readable plugin setting labels in the list of removed items.
	 *
	 * @param array<string, mixed> $item Checkpoint or rollback item.
	 */
	private static function setting_key( array $item ): void {
		if ( 'plugin_setting' === $item['type'] && ! empty( $item['key'] ) ) {
			echo ' <span class="sb-muted sb-small">' . esc_html( (string) $item['key'] ) . '</span>';
		}
	}

	/**
	 * What a backup holds and the disk space it takes, in plain words.
	 *
	 * "Site data 10 GB: database 7.4 GB, uploads 2.1 GB. On disk 10 GB." Backups made before the
	 * parts were counted show the site data only as a total, and older ones show no disk space.
	 *
	 * @param array<string, mixed> $point Described restore point.
	 * @param string               $size  Its full size, formatted.
	 */
	private static function point_size( array $point, string $size ): string {
		$later = PartNames::later();
		$parts = array();
		foreach ( (array) ( $point['part_bytes'] ?? array() ) as $part => $bytes ) {
			if ( isset( $later[ (string) $part ] ) && in_array( (string) $part, (array) $point['parts'], true ) ) {
				/* translators: 1: part of a backup, such as uploads, 2: its size. */
				$parts[] = sprintf( _x( '%1$s %2$s', 'part of a backup and its size', 'stagebridge' ), $later[ (string) $part ], (string) size_format( (int) $bytes ) );
			}
		}
		$text = array() === $parts
			/* translators: %s: size of the site data a backup holds. */
			? sprintf( __( 'Site data %s.', 'stagebridge' ), $size )
			/* translators: 1: size of the site data a backup holds, 2: comma separated sizes of its parts. */
			: sprintf( __( 'Site data %1$s: %2$s.', 'stagebridge' ), $size, implode( ', ', $parts ) );
		if ( isset( $point['new_bytes'] ) ) {
			/* translators: %s: disk space a backup takes. */
			$text .= ' ' . sprintf( __( 'On disk %s.', 'stagebridge' ), (string) size_format( (int) $point['new_bytes'] ) );
		}
		return $text;
	}

	/**
	 * Full backups: list, make, restore, download, delete.
	 */
	private function backups(): void {
		$overview = $this->recovery->backups_overview();
		$this->open_jobs( (array) $overview['open'], true );
		$points = (array) $overview['restore_points'];
		$names  = RecoveryService::parts();
		$shared = $this->recovery->shared_storage_note();
		if ( null !== $shared ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $shared ) . '</p></div>';
		}
		if ( '' !== (string) ( $overview['storage_reset'] ?? '' ) ) {
			echo '<div class="notice notice-' . ( empty( $overview['storage_retry'] ) ? 'info' : 'warning' ) . ' inline"><p>' . esc_html( (string) $overview['storage_reset'] ) . '</p>';
			if ( ! empty( $overview['storage_retry'] ) ) {
				echo '<p><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-restore-reset-retry="1">' . esc_html__( 'Retry removing older full backups', 'stagebridge' ) . '</button></p>';
			}
			echo '</div>';
		}
		if ( ! empty( $overview['storage_repair']['job'] ) ) {
			$repair = (array) $overview['storage_repair'];
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A full restore started by an earlier StageBridge version stopped part way. Check that the site works, or recover it from an independent backup. Then confirm here so older full backups can be removed.', 'stagebridge' ) . '</p>';
			if ( array() !== (array) ( $repair['tables'] ?? array() ) ) {
				/* translators: %s: comma separated table names. */
				echo '<p class="sb-muted sb-small">' . esc_html( sprintf( __( 'Tables involved: %s', 'stagebridge' ), implode( ', ', array_map( 'strval', (array) $repair['tables'] ) ) ) ) . '</p>';
			}
			echo '<p><button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-restore-reset-repaired="' . esc_attr( (string) (int) $repair['job'] ) . '">' . esc_html__( 'I checked the site or recovered it from an independent backup', 'stagebridge' ) . '</button></p></div>';
		}
		if ( ! empty( $overview['cleanup']['unreadable_point'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'A full backup could not be read, so nothing was cleaned up. Check that the private folder in uploads can be read. Delete the backup only if it is damaged.', 'stagebridge' ) . '</p></div>';
		}

		echo '<p class="sb-muted">' . esc_html__( 'A full backup is a private copy, on your server, of the database, uploads, plugins, must use plugins and themes. It is not a copy of every file: WordPress itself, wp-config.php, translations and other folders are not in it. Use one if something bigger goes wrong, and keep the backups of your host as well.', 'stagebridge' ) . '</p>';
		echo '<details class="sb-fyi sb-not-in-backup"><summary>' . esc_html__( 'What is not in a full backup', 'stagebridge' ) . '</summary><ul class="sb-items">';
		foreach ( self::not_in_backup() as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></details>';

		echo '<form id="stagebridge-restore-point-form" class="sb-panel" novalidate>';
		echo '<h2 class="sb-section-title">' . esc_html__( 'Make a full backup now', 'stagebridge' ) . '</h2>';
		echo '<div class="sb-field"><label class="sb-field-label" for="stagebridge-point-label">' . esc_html__( 'Name', 'stagebridge' ) . '</label><input class="sb-input" type="text" id="stagebridge-point-label" name="label" maxlength="190" autocomplete="off"></div>';
		echo '<fieldset><legend>' . esc_html__( 'Include', 'stagebridge' ) . '</legend>';
		foreach ( $names as $part => $label ) {
			echo '<label class="sb-choice"><input type="checkbox" name="parts[]" value="' . esc_attr( $part ) . '" checked> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset>';
		echo '<div class="sb-actions"><button type="button" class="sb-btn sb-btn-primary" id="stagebridge-make-point">' . esc_html__( 'Make backup', 'stagebridge' ) . '</button></div></form>';

		if ( array() === $points ) {
			echo '<p class="sb-empty">' . esc_html__( 'No full backups yet.', 'stagebridge' ) . '</p>';
		} else {
			echo '<ul class="sb-events">';
			foreach ( $points as $point ) {
				$parts = array();
				foreach ( (array) $point['parts'] as $part ) {
					$parts[] = $names[ (string) $part ] ?? (string) $part;
				}
				$name = '' !== (string) $point['label'] ? (string) $point['label'] : Admin::date( (int) $point['created_at'] );
				if ( 0 === (int) $point['size'] && (int) ( $point['tables'] ?? 0 ) > 0 ) {
					// Restore points made before the database part counted towards the size.
					/* translators: %d: number of database tables. */
					$size = sprintf( _n( '%d table', '%d tables', (int) $point['tables'], 'stagebridge' ), (int) $point['tables'] );
				} else {
					$size = (string) size_format( (int) $point['size'] );
				}
				$size     = self::point_size( $point, $size );
				$versions = (array) $point['versions'];

				echo '<li class="sb-event"><div class="sb-event-row"><span class="sb-event-what">' . esc_html( $name ) . '</span>';
				echo '<span class="sb-muted sb-small sb-point-size">' . esc_html( $size ) . '</span><span class="sb-muted sb-small">' . esc_html( Admin::date( (int) $point['created_at'] ) ) . '</span></div>';
				/* translators: 1: parts of the site, 2: WordPress version, 3: PHP version. */
				echo '<p class="sb-muted sb-small">' . esc_html( sprintf( __( '%1$s. WordPress %2$s, PHP %3$s.', 'stagebridge' ), implode( ', ', $parts ), (string) ( $versions['wordpress'] ?? '' ), (string) ( $versions['php'] ?? '' ) ) ) . '</p>';
				foreach ( (array) ( $point['left_out'] ?? array() ) as $note ) {
					echo '<p class="sb-small sb-point-left-out">' . esc_html( (string) $note ) . '</p>';
				}
				$question = '';
				$until    = Admin::date( (int) ( $point['until'] ?? 0 ) );
				if ( 'oldest' === ( $point['way_back'] ?? '' ) ) {
					$why = '' === $until
						? __( 'A restore stopped part way. This is the oldest backup left from before a try, so it is kept until a restore has finished or you delete it.', 'stagebridge' )
						/* translators: %s: date and time. */
						: sprintf( __( 'A restore stopped part way before a later one finished. This is the oldest backup left from before a try, so it is kept until %s in case you want to go back.', 'stagebridge' ), $until );
					echo '<p class="sb-small">' . esc_html( $why ) . '</p>';
					/* translators: %s: name of the backup. */
					$question = sprintf( __( 'Delete the backup %s? A restore stopped part way, and this is the oldest backup left from before a try. This cannot be undone.', 'stagebridge' ), $name );
				} elseif ( 'later' === ( $point['way_back'] ?? '' ) ) {
					$why = '' === $until
						? __( 'Made before a later try of a restore that stopped. It holds what was changed on the site since, and may hold a half restored site. It is kept until a restore has finished or you delete it.', 'stagebridge' )
						/* translators: %s: date and time. */
						: sprintf( __( 'Made before a later try of a restore that stopped. It holds what was changed on the site since, and may hold a half restored site. A later restore has finished, so it is kept until %s.', 'stagebridge' ), $until );
					echo '<p class="sb-small">' . esc_html( $why ) . '</p>';
					/* translators: %s: name of the backup. */
					$question = sprintf( __( 'Delete the backup %s? It was made before a later try of a restore that stopped, and may be the only backup of what was changed on the site since. This cannot be undone.', 'stagebridge' ), $name );
				} elseif ( ! empty( $point['tried'] ) ) {
					echo '<p class="sb-small">' . esc_html__( 'A restore of this backup stopped part way. It is kept so you can try again, until a restore has finished or you delete it.', 'stagebridge' ) . '</p>';
				}
				echo wp_kses( '<details class="sb-point-actions"><summary>' . esc_html__( 'Restore, download or delete', 'stagebridge' ) . Admin::context( $name ) . '</summary>', Markup::allowed() );
				echo '<fieldset class="stagebridge-restore-parts" data-point="' . esc_attr( (string) $point['id'] ) . '">';
				/* translators: %s: backup label or date. */
				echo '<legend>' . esc_html( sprintf( __( 'Parts to restore from %s', 'stagebridge' ), $name ) ) . '</legend>';
				foreach ( (array) $point['parts'] as $part ) {
					echo '<label class="sb-choice"><input type="checkbox" value="' . esc_attr( (string) $part ) . '" checked> ' . esc_html( $names[ (string) $part ] ?? (string) $part ) . '</label>';
				}
				echo '</fieldset><div class="sb-actions">';
				if ( $point['available'] ?? true ) {
					echo wp_kses( '<button type="button" class="sb-btn sb-btn-primary" data-stagebridge-restore="' . esc_attr( (string) $point['id'] ) . '" data-name="' . esc_attr( $name ) . '">' . esc_html__( 'Restore', 'stagebridge' ) . Admin::context( $name ) . '</button>', Markup::allowed() );
					echo wp_kses( '<button type="button" class="sb-btn sb-btn-secondary" data-stagebridge-download="' . esc_attr( (string) $point['id'] ) . '">' . esc_html__( 'Download', 'stagebridge' ) . Admin::context( $name ) . '</button>', Markup::allowed() );
				} else {
					echo '<p class="sb-muted">' . esc_html( (string) ( $point['unavailable_reason'] ?? '' ) ) . '</p>';
				}
				echo wp_kses( '<button type="button" class="sb-btn sb-btn-danger-quiet" data-stagebridge-delete-point="' . esc_attr( (string) $point['id'] ) . '" data-name="' . esc_attr( $name ) . '" data-question="' . esc_attr( $question ) . '">' . esc_html__( 'Delete', 'stagebridge' ) . Admin::context( $name ) . '</button>', Markup::allowed() );
				echo '</div></details></li>';
			}
			echo '</ul>';
			echo '<p class="sb-muted sb-small">' . esc_html__( 'A restore first makes a backup of the parts being restored as they are now. StageBridge settings, active plugins and theme and the site address are never rolled back. Your own account stays as it is now. Other users, with their passwords and roles, come back as they were in the backup. They keep their logins unless the backup brings back a different password for them or does not hold their account, for example when their password changed or their account was created after the backup. Nothing is switched on or off.', 'stagebridge' ) . ' <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Plugins screen', 'stagebridge' ) . '</a></p>';
		}

		$storage = (array) $overview['storage'];
		// What the backups use is their own new storage. The whole protected storage also holds undo
		// copies and work in progress, which is what the limit counts (browser test 2026-11-17, issue 14).
		$backups = 0;
		foreach ( $points as $point ) {
			$backups += (int) ( $point['new_bytes'] ?? $point['size'] ?? 0 );
		}
		$used = (int) $storage['used'];
		echo '<p class="sb-muted sb-small">' . esc_html(
			(int) $storage['quota'] > 0
				/* translators: 1: size of all backups, 2: size of everything StageBridge keeps, 3: limit. */
				? sprintf( __( 'All backups together use %1$s of real space. With undo copies and work in progress StageBridge keeps %2$s. The storage limit is %3$s. Data shared between backups is stored once. A new backup is refused if it would go over this limit. No backups are removed to make room.', 'stagebridge' ), (string) size_format( $backups ), (string) size_format( $used ), (string) size_format( (int) $storage['quota'] ) )
				/* translators: 1: size of all backups, 2: size of everything StageBridge keeps. */
				: sprintf( __( 'All backups together use %1$s of real space. With undo copies and work in progress StageBridge keeps %2$s. Data shared between backups is stored once. There is no limit.', 'stagebridge' ), (string) size_format( $backups ), (string) size_format( $used ) )
		) . '</p>';
		echo '<p class="sb-muted sb-small">' . esc_html__( 'Site data is what a restore puts back: the database exported as text, and the files. On disk is the space StageBridge keeps for a backup. Data two backups share is stored once and counted with the oldest backup that still uses it.', 'stagebridge' ) . '</p>';
		echo '<p class="sb-muted sb-small">' . esc_html__( 'Deleting a full backup may not free space yet because another full backup still uses its packs. The next full backup can copy needed data into new packs. Old packs are removed only after no kept full backup uses them.', 'stagebridge' ) . '</p>';
	}

	/**
	 * What the undo review says about a page or picture live uses by now.
	 *
	 * @param string $used_by What uses it, or an empty text for nothing.
	 * @param bool   $warn    Whether to say what undoing it does.
	 */
	private static function uses_text( string $used_by, bool $warn = true ): string {
		if ( '' === $used_by ) {
			return '';
		}
		/* translators: %s: list of what uses a page or picture, such as: it is your homepage, "Our team" uses it. */
		$text = sprintf( __( 'Live uses it now: %s.', 'stagebridge' ), $used_by );
		return $warn ? $text . ' ' . __( 'Undoing it moves it to the trash.', 'stagebridge' ) : $text;
	}

	/**
	 * Why Undo asks before removing a post that has comments on live (Daniel, 2026-12-21).
	 *
	 * @param int $count Comments on it on live.
	 */
	public static function comments_text( int $count ): string {
		return sprintf(
			/* translators: %d: number of comments. */
			_n( 'It has %d comment on live since the pull, which staging does not have. Undoing it moves it to the trash with its comments, and they are deleted for good when the trash is emptied.', 'It has %d comments on live since the pull, which staging does not have. Undoing it moves it to the trash with its comments, and they are deleted for good when the trash is emptied.', $count, 'stagebridge' ),
			$count
		);
	}

	/**
	 * Translated status of an undo item, with why it needs a choice.
	 *
	 * @param array<string, mixed> $item       Item.
	 * @param string               $job_status Status of the undo. While it waits for review a row says what undoing it would do; once it is over, what became of the row.
	 */
	private static function item_status( array $item, string $job_status = JobStatus::REVIEW ): string {
		if ( ! empty( $item['blocked'] ) ) {
			return (string) $item['blocked'];
		}
		if ( self::chosen_to_stay( $item ) ) {
			return __( 'Kept as it is, as you chose.', 'stagebridge' );
		}
		$comments      = (int) ( $item['visitor_comments'] ?? 0 );
		$comments_only = ! empty( $item['comments_only'] );
		$used_by       = (string) ( $item['used_by'] ?? '' );
		$use_only      = ! empty( $item['use_only'] );
		// It failed after it was written and was not edited after that. A save while it was written can't be told apart.
		$part_written = ! empty( $item['part_written'] ) && 'changed_after_deployment' === $item['conflict_type'];
		if ( $part_written && Rollback::RESTORE_ANYWAY === ( $item['resolution'] ?? '' ) && 'pending' === $item['status'] ) {
			return __( 'The earlier version will be put back.', 'stagebridge' );
		}
		if ( $use_only && Rollback::RESTORE_ANYWAY === ( $item['resolution'] ?? '' ) && 'changed_after_deployment' === $item['conflict_type'] && 'pending' === $item['status'] ) {
			return __( 'Will be moved to the trash, although live uses it.', 'stagebridge' );
		}
		if ( $comments_only && Rollback::RESTORE_ANYWAY === ( $item['resolution'] ?? '' ) && 'changed_after_deployment' === $item['conflict_type'] && 'pending' === $item['status'] ) {
			return __( 'Will be moved to the trash with its comments.', 'stagebridge' );
		}
		if ( Rollback::RESTORE_ANYWAY === ( $item['resolution'] ?? '' ) && '' !== $item['conflict_type'] && 'pending' === $item['status'] ) {
			return __( 'Will be undone, overwriting newer work.', 'stagebridge' );
		}
		if ( 'corrupt_checkpoint' === $item['error'] ) {
			return __( 'Failed: the kept copy is damaged, so nothing was changed.', 'stagebridge' );
		}
		if ( 'failed' === $item['status'] ) {
			// Before anything about a conflict: an item whose Undo anyway failed is not one that was left alone.
			return self::failed_status( $item );
		}
		if ( 'committed' !== $item['status'] && in_array( $job_status, array( JobStatus::COMPLETED, JobStatus::PARTIAL ), true ) ) {
			// A finished undo: the item was left as it is, so say so instead of what undoing it would have done.
			if ( $part_written ) {
				return __( 'Left as it is: Undo anyway was not chosen.', 'stagebridge' );
			}
			if ( 'changed_after_deployment' === $item['conflict_type'] && $comments_only ) {
				return __( 'Left as it is: it has comments on live.', 'stagebridge' );
			}
			if ( 'changed_after_deployment' === $item['conflict_type'] && $use_only ) {
				return __( 'Left as it is: live uses it now.', 'stagebridge' );
			}
			if ( 'changed_after_deployment' === $item['conflict_type'] ) {
				return __( 'Left as it is: it was edited again since.', 'stagebridge' );
			}
			if ( 'resurrection' === $item['conflict_type'] ) {
				return __( 'Left as it is: it was created again since it was removed.', 'stagebridge' );
			}
		}
		if ( 'committed' !== $item['status'] && in_array( $job_status, array( JobStatus::CANCELLED, JobStatus::FAILED ), true ) ) {
			// The undo stopped before it reached this row.
			return __( 'Not undone.', 'stagebridge' );
		}
		if ( $part_written && 'committed' !== $item['status'] && ! empty( $item['cut_off'] ) ) {
			return __( 'This was cut off part way and has changed since, by that or because someone edited it. Undo anyway puts the earlier version back, also over newer work.', 'stagebridge' );
		}
		if ( $part_written && 'committed' !== $item['status'] ) {
			return __( 'It did not arrive as it was reviewed, for example because another plugin changed it, or because someone saved it at that moment. Undo anyway puts the earlier version back.', 'stagebridge' );
		}
		if ( 'changed_after_deployment' === $item['conflict_type'] && 'committed' !== $item['status'] && $comments_only ) {
			return trim( self::comments_text( $comments ) . ' ' . self::uses_text( $used_by ) );
		}
		if ( 'changed_after_deployment' === $item['conflict_type'] && 'committed' !== $item['status'] && $use_only ) {
			return self::uses_text( $used_by );
		}
		if ( 'changed_after_deployment' === $item['conflict_type'] && 'committed' !== $item['status'] ) {
			$edited = __( 'Edited again since. Undoing it would overwrite newer work.', 'stagebridge' );
			if ( '' !== ( $item['named_now'] ?? '' ) ) {
				/* translators: %s: name of a page, a category or another item, as it is called on the site now. */
				$edited .= ' ' . sprintf( __( 'It is called "%s" now.', 'stagebridge' ), (string) $item['named_now'] );
			}
			if ( ! empty( $item['no_trash'] ) ) {
				$edited .= ' ' . __( 'It is deleted for good, there is no trash for it.', 'stagebridge' );
			}
			return trim( $edited . ' ' . ( $comments > 0 ? self::comments_text( $comments ) . ' ' : '' ) . self::uses_text( $used_by ) );
		}
		if ( 'destination_changed_after_review' === $item['conflict_type'] && $use_only ) {
			return trim( __( 'Live started to use it after you asked, so it was left as it is.', 'stagebridge' ) . ' ' . self::uses_text( $used_by, false ) );
		}
		if ( 'destination_changed_after_review' === $item['conflict_type'] && $comments_only ) {
			return __( 'A comment arrived after you asked, so it was left as it is.', 'stagebridge' );
		}
		if ( 'resurrection' === $item['conflict_type'] && 'committed' !== $item['status'] ) {
			return __( 'Created again since it was removed.', 'stagebridge' );
		}
		if ( 'destination_changed_after_review' === $item['conflict_type'] ) {
			return __( 'Changed after you asked, so it was left as it is.', 'stagebridge' );
		}
		if ( 'already_restored' === $item['reason'] ) {
			return self::back_private( $item ) ? '' : __( 'Already as it was before.', 'stagebridge' );
		}
		if ( 'superseded' === $item['reason'] ) {
			return __( 'A later pull or push settled this choice again, so it was left as it is.', 'stagebridge' );
		}
		return 'pending' === $item['status'] ? '' : Admin::item_status( $item );
	}

	/**
	 * A plain reason for each kind of failure of an undo item; the server's own text stays in the database.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	private static function failed_status( array $item ): string {
		if ( '' !== (string) ( $item['message'] ?? '' ) ) {
			return (string) $item['message'];
		}
		switch ( (string) $item['error'] ) {
			case 'verification_failed':
				return __( 'Failed: it was put back but did not read back the same, for example because another plugin changed it while it was saved.', 'stagebridge' );
			case 'absence_verification_failed':
				return __( 'Failed: it was still here after it was removed.', 'stagebridge' );
			default:
				return __( 'Failed: StageBridge could not keep a copy of the current version first, or something unexpected stopped it, so it was left as it is.', 'stagebridge' );
		}
	}

	/**
	 * What undo does to an item.
	 *
	 * @param string $action Action.
	 */
	private static function action( string $action ): string {
		$names = array(
			Rollback::RESTORE  => __( 'goes back to the earlier version', 'stagebridge' ),
			Rollback::RECREATE => __( 'comes back', 'stagebridge' ),
			Rollback::REMOVE   => __( 'is removed again', 'stagebridge' ),
			Rollback::REOPEN   => __( 'is asked about again, nothing on either site changes', 'stagebridge' ),
		);
		return $names[ $action ] ?? $action;
	}

	/**
	 * Translated state of a kept item.
	 *
	 * @param string $state State.
	 */
	private static function state( string $state ): string {
		$names = array(
			'restorable'   => __( 'Can be undone', 'stagebridge' ),
			'changed'      => __( 'Edited again since', 'stagebridge' ),
			'part_written' => __( 'Did not arrive as reviewed', 'stagebridge' ),
			'resurrected'  => __( 'Created again since', 'stagebridge' ),
			'restored'     => __( 'Already as it was before', 'stagebridge' ),
			'kept'         => __( 'Undo leaves it as it is', 'stagebridge' ),
			'unavailable'  => __( 'Cannot be undone: the kept copy or the staging site is gone', 'stagebridge' ),
		);
		return $names[ $state ] ?? $state;
	}

	/**
	 * What no full backup holds, by design. What one backup could not take is listed with that backup.
	 *
	 * @return list<string>
	 */
	private static function not_in_backup(): array {
		return array(
			__( 'WordPress itself, and in the main folder of the site wp-config.php, .htaccess and all other files and folders.', 'stagebridge' ),
			__( 'Other files and folders in wp-content, such as languages (translations), fonts, a gallery folder of a plugin, and files like object-cache.php.', 'stagebridge' ),
			__( 'In uploads: caches, logs, exports, backups of other plugins, folders for temporary files, styles that plugins make again, program files, .htaccess files and data of security plugins.', 'stagebridge' ),
			__( 'Files with passwords for the server, such as .env and .htpasswd, and settings of the server, such as php.ini.', 'stagebridge' ),
			__( 'StageBridge itself and some must use plugins that belong to your host.', 'stagebridge' ),
			__( 'Empty folders, and linked files or folders that lead somewhere else.', 'stagebridge' ),
			__( 'Settings that hold licence keys or access tokens, and database tables of another WordPress site.', 'stagebridge' ),
			__( 'What a rule on this site tells StageBridge to leave out.', 'stagebridge' ),
		);
	}
}
