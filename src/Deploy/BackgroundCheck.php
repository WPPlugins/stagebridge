<?php
/**
 * The background pull check.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Database\Installer;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;

defined( 'ABSPATH' ) || exit;

/**
 * Live prepares the pull check by itself, from WP-Cron, so Home shows it at once (Daniel, 2026-11-24).
 *
 * Every five minutes, and only if someone opened Home in the last seven days
 * and the switch in Settings is on, cron reads staging's last change value
 * (the same one Home asks for). Only when it moved since the last completed
 * check does it start the pull check, or continue one still planning, with the one job
 * runner, the job leases and the persistent cursor, in small batches inside
 * the request budget, until the check waits for review.
 *
 * It plans and nothing else: it never calls approve, resolve or
 * begin_execution, never touches an approved or running job, and leaves
 * the pair alone while anything else is open. It runs as the system: no user is
 * logged in or invented, the job records source "background" and initiator
 * "system:cron". Planning a pull reads staging in scope and asks only live's own
 * adapters, so it makes no call to staging's runtime.
 *
 * Filter stagebridge_background_cron_disabled (bool): for tests and hosts only. It overrides what
 * DISABLE_WP_CRON says, for a host that runs wp-cron.php from the system's cron on time and wants
 * Home to rely on the background check, or for a test that must drive the events by hand.
 */
final class BackgroundCheck {

	/**
	 * Job the run that just ended stopped at (budget used up while still planning), 0 otherwise.
	 *
	 * @var int
	 */
	private $continued = 0;

	/**
	 * Cron hook.
	 */
	public const HOOK = 'stagebridge_background_check';

	/**
	 * Cron interval name.
	 */
	public const INTERVAL = 'stagebridge_five_minutes';

	/**
	 * Seconds between runs.
	 */
	public const INTERVAL_SECONDS = 300;

	/**
	 * Option with the switch from Settings: 1 (default) or 0.
	 */
	public const ENABLED_OPTION = 'stagebridge_background_check';

	/**
	 * Option with the time Home was last opened on live, written at most once an hour. Not autoloaded.
	 */
	public const HOME_OPTION = 'stagebridge_home_opened';

	/**
	 * Option with the change value of staging at each pair's last completed background check. Not autoloaded.
	 */
	public const SEEN_OPTION = 'stagebridge_background_seen';

	/**
	 * Cron hook of the single event Home asks for to run the check now (Daniel, 2026-11-24).
	 *
	 * Its own hook, not HOOK: WordPress drops a single event that sits within ten minutes of an
	 * event with the same hook, and the recurring one always does.
	 */
	public const NOW_HOOK = 'stagebridge_background_check_now';

	/**
	 * Option with the change value of staging at each pair's last check that found nothing to pull. Not autoloaded.
	 */
	public const MATCH_OPTION = 'stagebridge_background_match';

	/**
	 * Option with the one-shot permit to replace one unapproved review: job_id, signal and expires. Not autoloaded.
	 */
	public const PERMIT_OPTION = 'stagebridge_background_permit';

	/**
	 * Option with the planning check the run chain is continuing and how many steps in a row it was queued for. Not autoloaded.
	 */
	public const CHAIN_OPTION = 'stagebridge_background_chain';

	/**
	 * Most steps in a row queued at once for one check. After that the next step waits for the five minute event,
	 * so a check that never finishes cannot keep cron busy for ever.
	 */
	public const CHAIN_LIMIT = 200;

	/**
	 * Start of the option names holding the time a review of a pair was last given a permit to be replaced
	 * (the pair ID follows). Not autoloaded. Written only through claim_replacement(), so two tabs cannot both win.
	 */
	public const REPLACED_PREFIX = 'stagebridge_background_replaced_';

	/**
	 * Seconds after replacing a review during which Home asks for no other replacement of that pair. A review
	 * staging moves past again and again, for example because a plugin keeps rewriting a page there, stays on
	 * screen with its Pull button instead of being checked again every few minutes for ever.
	 */
	public const REPLACE_COOLDOWN = 600;

	/**
	 * Seconds a permit lasts.
	 */
	public const PERMIT_SECONDS = 600;

	/**
	 * Seconds past its time after which the recurring event counts as not running.
	 *
	 * WordPress runs a due event on the first request after it is due, and any visit to the admin is
	 * such a request, so a healthy site is never late by much: Home itself is a visit. Three missed
	 * five minute runs (15 minutes) means cron is blocked or nobody can reach wp-cron.php, and
	 * Home then checks in the browser again so the site never silently stops checking.
	 */
	public const OVERDUE_SECONDS = 900;

	/**
	 * Lease that keeps cron runs from overlapping.
	 */
	public const LEASE = 'cron:bgcheck';

	/**
	 * Seconds a run holds the lease: a run that died is taken over after this.
	 */
	public const LEASE_TTL = 120;

	/**
	 * Days since Home was opened after which cron stops checking.
	 */
	public const HOME_DAYS = 7;

	/**
	 * Most seconds of work in one run.
	 */
	public const WALL_SECONDS = 20.0;

	/**
	 * Share of the memory limit after which a run stops and leaves the rest for the next one.
	 */
	public const MEMORY_SHARE = 0.6;

	/**
	 * Seconds between two writes of the Home option.
	 */
	private const HOME_WRITE_EVERY = 3600;

	/**
	 * Namespace of the operation IDs.
	 */
	private const NAMESPACE = '8d1f6c2e-4b7a-4e39-9c5d-2a0b7e41f6a3';

	/**
	 * Deployments.
	 *
	 * @var DeploymentService
	 */
	private $deployments;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param DeploymentService $deployments Deployments.
	 * @param LeaseManager      $leases      Leases.
	 * @param Clock             $clock       Clock.
	 */
	public function __construct( DeploymentService $deployments, LeaseManager $leases, Clock $clock ) {
		$this->deployments = $deployments;
		$this->leases      = $leases;
		$this->clock       = $clock;
	}

	/**
	 * The check of this site.
	 *
	 * @param DeploymentService $deployments Deployments.
	 */
	public static function for_current_site( DeploymentService $deployments ): self {
		global $wpdb;
		$clock = new SystemClock();
		return new self( $deployments, new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, Installer::for_wpdb( $wpdb )->schema() ), $clock ), $clock );
	}

	/**
	 * The five minute interval, for the cron_schedules filter.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_interval( array $schedules ): array {
		$schedules[ self::INTERVAL ] = array(
			'interval' => self::INTERVAL_SECONDS,
			'display'  => __( 'Every five minutes (StageBridge)', 'stagebridge' ),
		);
		return $schedules;
	}

	/**
	 * What a run does, from facts alone.
	 *
	 * @param bool        $enabled      The switch in Settings.
	 * @param int|null    $home_age     Seconds since Home was opened on live, null when never.
	 * @param bool        $pair         Whether a staging site exists.
	 * @param int         $signal       Staging's change value now, 0 when it cannot be read.
	 * @param int         $seen         The value at the last completed check.
	 * @param bool        $busy         Whether anything but an unapproved pull check of the pair is open.
	 * @param string|null $check_status Status of the open pull check of the pair, or null.
	 * @return string One of switched_off, home_idle, no_pair, no_signal, busy, continue, reviewed, unchanged, start.
	 */
	public static function decide( bool $enabled, ?int $home_age, bool $pair, int $signal, int $seen, bool $busy, ?string $check_status ): string {
		if ( ! $enabled ) {
			return 'switched_off';
		}
		if ( self::home_idle( $home_age ) ) {
			return 'home_idle';
		}
		if ( ! $pair ) {
			return 'no_pair';
		}
		if ( 0 === $signal ) {
			return 'no_signal';
		}
		if ( $busy ) {
			return 'busy';
		}
		if ( null !== $check_status ) {
			// An open check is never replaced from cron, planning or in review: Home's own poll does that when someone is there.
			return JobStatus::PLANNING === $check_status ? 'continue' : 'reviewed';
		}
		return $signal === $seen ? 'unchanged' : 'start';
	}

	/**
	 * Whether Home was not opened recently enough for cron to work.
	 *
	 * @param int|null $home_age Seconds since Home was opened, null when never.
	 */
	private static function home_idle( ?int $home_age ): bool {
		return null === $home_age || $home_age > self::HOME_DAYS * 86400;
	}

	/**
	 * The operation ID of the check for one pair and one change value, the same on every retry.
	 *
	 * @param int $pair_id Pair ID.
	 * @param int $signal  Staging's change value.
	 * @param int $after   ID of the newest job of the site, 0 for none.
	 */
	public static function operation_id( int $pair_id, int $signal, int $after = 0 ): string {
		// $after is the newest job at the time: a check made after anything finished or was replaced is a new job.
		return Uuid::derive( self::NAMESPACE, $pair_id . '|' . $signal . ( $after > 0 ? '|' . $after : '' ) );
	}

	/**
	 * Seconds of work one run may use: never more than WALL_SECONDS, and no more than the host's request budget.
	 *
	 * @param float $configured Seconds of one request on this host.
	 */
	public static function seconds_cap( float $configured ): float {
		return min( self::WALL_SECONDS, $configured );
	}

	/**
	 * Whether a run used more than its share of the memory limit.
	 *
	 * @param int $used  Bytes in use.
	 * @param int $limit Memory limit in bytes, or -1 or 0 for none.
	 */
	public static function memory_exceeded( int $used, int $limit ): bool {
		return $limit > 0 && $used > (int) ( $limit * self::MEMORY_SHARE );
	}

	/**
	 * Whether the switch in Settings is on. It is on until someone turns it off.
	 */
	public static function enabled(): bool {
		return '0' !== (string) get_option( self::ENABLED_OPTION, '1' );
	}

	/**
	 * Turn the check on or off: off unschedules, on schedules when a staging site exists.
	 *
	 * @param bool $on       The new setting.
	 * @param bool $has_pair Whether a staging site exists.
	 */
	public static function set_enabled( bool $on, bool $has_pair = false ): void {
		update_option( self::ENABLED_OPTION, $on ? '1' : '0', false );
		if ( $on ) {
			// Nothing was watched while it was off: no earlier "both sites match" is trusted.
			delete_option( self::MATCH_OPTION );
			self::maybe_schedule( $has_pair );
		} else {
			self::unschedule();
		}
	}

	/**
	 * Remember that Home was opened on live, at most once an hour.
	 *
	 * A site left alone for seven days had its five minute event removed (run()), so the visit that is
	 * written here schedules it again, when the caller says a staging site exists.
	 *
	 * @param int|null $now      Time, now when null.
	 * @param bool     $has_pair Whether a staging site exists.
	 * @return bool Whether it was written.
	 */
	public static function note_home_open( ?int $now = null, bool $has_pair = false ): bool {
		$now  = $now ?? time();
		$last = (int) get_option( self::HOME_OPTION, 0 );
		if ( $now - $last < self::HOME_WRITE_EVERY && $now >= $last ) {
			return false;
		}
		update_option( self::HOME_OPTION, $now, false );
		self::maybe_schedule( $has_pair );
		return true;
	}

	/**
	 * Schedule the check on live when the switch is on and a staging site exists.
	 *
	 * @param bool      $has_pair   Whether a staging site exists.
	 * @param bool|null $is_staging Whether this is a staging site, from STAGEBRIDGE_STAGING when null.
	 * @return bool Whether the event is scheduled.
	 */
	public static function maybe_schedule( bool $has_pair, ?bool $is_staging = null ): bool {
		if ( $is_staging ?? defined( 'STAGEBRIDGE_STAGING' ) ) {
			return false;
		}
		if ( ! $has_pair || ! self::enabled() ) {
			return false;
		}
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return true;
		}
		if ( ! has_filter( 'cron_schedules', array( self::class, 'add_interval' ) ) ) {
			add_filter( 'cron_schedules', array( self::class, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- A fixed five minute interval, see add_interval().
		}
		return false !== wp_schedule_event( time() + self::INTERVAL_SECONDS, self::INTERVAL, self::HOOK );
	}

	/**
	 * Remove the scheduled events.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::NOW_HOOK );
	}

	/**
	 * Whether the background check can be relied on, from facts alone.
	 *
	 * @param bool      $enabled       The switch in Settings.
	 * @param bool      $cron_disabled Whether DISABLE_WP_CRON is set.
	 * @param int|false $next          Time of the recurring event, false when it is not scheduled.
	 * @param int       $now           Time now.
	 * @return string One of off, cron_disabled, unscheduled, overdue, ok.
	 */
	public static function health_for( bool $enabled, bool $cron_disabled, $next, int $now ): string {
		if ( ! $enabled ) {
			return 'off';
		}
		if ( $cron_disabled ) {
			return 'cron_disabled';
		}
		if ( false === $next ) {
			return 'unscheduled';
		}
		return $now - (int) $next > self::OVERDUE_SECONDS ? 'overdue' : 'ok';
	}

	/**
	 * Whether the background check is on and WordPress is really running it. Only then does Home leave the check to it.
	 *
	 * @param int|null $now Time, now when null.
	 * @return string See health_for(); 'staging' on a staging site, which never checks.
	 */
	public static function health( ?int $now = null ): string {
		if ( defined( 'STAGEBRIDGE_STAGING' ) ) {
			return 'staging';
		}
		/**
		 * Whether the background check treats WP-Cron as switched off. For hosts and tests only.
		 *
		 * @param bool $disabled DISABLE_WP_CRON.
		 */
		$cron_off = (bool) apply_filters( 'stagebridge_background_cron_disabled', defined( 'DISABLE_WP_CRON' ) ? (bool) constant( 'DISABLE_WP_CRON' ) : false );
		return self::health_for( self::enabled(), $cron_off, wp_next_scheduled( self::HOOK ), $now ?? time() );
	}

	/**
	 * A note for Settings and Home when the check cannot be relied on, or an empty string.
	 *
	 * @param string $health A health() word.
	 */
	public static function problem_note( string $health ): string {
		if ( 'cron_disabled' === $health ) {
			return __( 'WordPress has not run the background check because WP-Cron is switched off on this site (DISABLE_WP_CRON). Home looks for changes in your browser instead.', 'stagebridge' );
		}
		if ( 'overdue' === $health || 'unscheduled' === $health ) {
			return __( 'WordPress has not run the background check for over 15 minutes. Home looks for changes in your browser instead.', 'stagebridge' );
		}
		return '';
	}

	/**
	 * Staging's change value at a pair's last completed check.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public static function seen_value( int $pair_id ): int {
		$seen = get_option( self::SEEN_OPTION, array() );
		return is_array( $seen ) && isset( $seen[ $pair_id ] ) ? (int) $seen[ $pair_id ] : 0;
	}

	/**
	 * What a "both sites match" record depends on besides staging's value: the parts chosen in Settings,
	 * what is ignored, and the newest job. A match is claimed only while all of it is as it was.
	 *
	 * @param int               $pair_id     Pair ID.
	 * @param DeploymentService $deployments Deployments.
	 */
	public static function basis( int $pair_id, DeploymentService $deployments ): string {
		$groups = SyncScope::get();
		sort( $groups );
		return implode( ',', $groups ) . '|' . IgnoredSelfChanges::stamp( $pair_id, SyncKernel::DIRECTION_PUSH ) . '|' . $deployments->last_job_id();
	}

	/**
	 * The value at which a pair's last check found nothing to pull, 0 when it found something or the basis changed.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $basis   basis() now.
	 */
	public static function matched_value( int $pair_id, string $basis ): int {
		$match = get_option( self::MATCH_OPTION, array() );
		$one   = is_array( $match ) && isset( $match[ $pair_id ] ) && is_array( $match[ $pair_id ] ) ? $match[ $pair_id ] : array();
		return isset( $one['basis'], $one['signal'] ) && $one['basis'] === $basis ? (int) $one['signal'] : 0;
	}

	/**
	 * Remember what an open check showed: nothing to pull at this value, or something.
	 *
	 * Home calls it for the check it shows, so "Both sites match" can be said at once later, when no check is open.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param int    $signal  Staging's change value the check was made at.
	 * @param bool   $nothing Whether it found nothing to pull.
	 * @param string $basis   basis() now.
	 */
	public static function note_result( int $pair_id, int $signal, bool $nothing, string $basis ): void {
		$match = get_option( self::MATCH_OPTION, array() );
		$match = is_array( $match ) ? $match : array();
		if ( $nothing && $signal > 0 ) {
			$record = array(
				'signal' => $signal,
				'basis'  => $basis,
			);
			if ( ( $match[ $pair_id ] ?? null ) === $record ) {
				return;
			}
			$match[ $pair_id ] = $record;
		} elseif ( isset( $match[ $pair_id ] ) ) {
			unset( $match[ $pair_id ] );
		} else {
			return;
		}
		update_option( self::MATCH_OPTION, $match, false );
	}

	/**
	 * Run the check now, without waiting for the five minute schedule, and without running it in this request.
	 *
	 * Called when Home opens or sees staging move. It applies the same gates as a cron run and only
	 * schedules a single event for now and spawns cron.
	 *
	 * @param int $pair_id     Pair ID.
	 * @param int $refresh_job Open review the page shows, which staging moved past, or 0. Home asks this only when the person is
	 *                         not in the middle of something. It records a permit for that job and value alone.
	 * @return string scheduled, queued, cooling, unavailable, a decide() word, or ended.
	 * @throws Refusal When the pair does not exist.
	 */
	public function request_now( int $pair_id, int $refresh_job = 0 ): string {
		$known = false;
		foreach ( $this->deployments->pairs() as $pair ) {
			$known = $known || $pair->id === $pair_id;
		}
		if ( ! $known ) {
			throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( 'ok' !== self::health() ) {
			// Off, or cron cannot be relied on: Home falls back to its own check.
			return self::enabled() && ! defined( 'STAGEBRIDGE_STAGING' ) ? 'unavailable' : 'switched_off';
		}
		$last  = (int) get_option( self::HOME_OPTION, 0 );
		$age   = $last > 0 ? max( 0, (int) $this->clock->now() - $last ) : null;
		$state = $this->deployments->background_state( $pair_id );
		$check = $state['check'];
		try {
			$signal = $this->deployments->staging_changed( $pair_id );
		} catch ( Refusal $e ) {
			$signal = 0;
		}
		$seen   = self::seen_value( $pair_id );
		$forget = null === $check && $signal > 0 && $signal === $seen && self::matched_value( $pair_id, self::basis( $pair_id, $this->deployments ) ) !== $signal;
		if ( $forget ) {
			// The last check found something, and since then it was pulled, pushed or undone: look again.
			$seen = 0;
		}
		$decision = self::decide( true, $age, true, $signal, $seen, $state['busy'], null === $check ? null : $check->status );
		$permit   = false;
		if ( 'reviewed' === $decision && $refresh_job > 0 && null !== $check && $check->id === $refresh_job && JobStatus::REVIEW === $check->status && $this->deployments->outdated( $check ) ) {
			// A review the chosen parts or the ignored plugins made stale is never held back: only staging moving is paused.
			if ( ! $this->deployments->outdated_by_settings( $check ) && self::cooling( $pair_id ) ) {
				// Replaced a moment ago: the review stays, usable, until the person checks again or the pause ends.
				return 'cooling';
			}
			$permit   = true;
			$decision = 'start';
		}
		if ( 'start' !== $decision && 'continue' !== $decision ) {
			return $decision;
		}
		if ( false !== wp_next_scheduled( self::NOW_HOOK ) ) {
			return 'queued';
		}
		if ( $permit && ! $this->deployments->outdated_by_settings( $check ) && ! self::claim_replacement( $pair_id ) ) {
			// Another tab won this moment.
			return 'cooling';
		}
		if ( $permit ) {
			update_option(
				self::PERMIT_OPTION,
				array(
					'job_id'  => $refresh_job,
					'signal'  => $signal,
					'expires' => (int) $this->clock->now() + self::PERMIT_SECONDS,
				),
				false
			);
		}
		if ( $forget ) {
			$this->forget( $pair_id );
		}
		if ( false === wp_schedule_single_event( time(), self::NOW_HOOK ) ) {
			return 'ended';
		}
		spawn_cron();
		return 'scheduled';
	}

	/**
	 * Seconds left of the pause after a replacement, 0 when there is none.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public static function cooling_left( int $pair_id ): int {
		$at = (int) get_option( self::REPLACED_PREFIX . $pair_id, 0 );
		return $at > 0 ? max( 0, self::REPLACE_COOLDOWN - ( time() - $at ) ) : 0;
	}

	/**
	 * Whether a review of this pair was given a permit to be replaced less than REPLACE_COOLDOWN seconds ago.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public static function cooling( int $pair_id ): bool {
		return self::cooling_left( $pair_id ) > 0;
	}

	/**
	 * Take the one replacement the pause allows, atomically: the first of two tabs asking at once wins, the
	 * other is told to wait. A first claim inserts the row, a later one takes over an old time only if nobody
	 * else did, both in one statement each.
	 *
	 * @param int $pair_id Pair ID.
	 * @return bool Whether this caller may replace the review.
	 */
	public static function claim_replacement( int $pair_id ): bool {
		global $wpdb;
		$name = self::REPLACED_PREFIX . $pair_id;
		$now  = time();
		$old  = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh: another request may have just claimed.
		if ( null === $old ) {
			$won = 1 === (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, (string) $now, 'off' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic claim without option hooks.
		} else {
			if ( is_numeric( $old ) && (int) $old > 0 && $now - (int) $old < self::REPLACE_COOLDOWN ) {
				return false;
			}
			$won = 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, (string) $now, $name, (string) $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic take over of the value that was read.
		}
		if ( $won ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
		return $won;
	}

	/**
	 * A staging site is gone: forget its pause. Hooked to stagebridge_pair_deleted.
	 *
	 * @param mixed $pair_id Pair ID.
	 */
	public static function forget_pair( $pair_id ): void {
		delete_option( self::REPLACED_PREFIX . (int) $pair_id );
	}

	/**
	 * Forget the value seen at a pair's last check, so the next run starts a new one.
	 *
	 * @param int $pair_id Pair ID.
	 */
	private function forget( int $pair_id ): void {
		$seen = get_option( self::SEEN_OPTION, array() );
		if ( is_array( $seen ) && isset( $seen[ $pair_id ] ) ) {
			unset( $seen[ $pair_id ] );
			update_option( self::SEEN_OPTION, $seen, false );
		}
	}

	/**
	 * One cron run.
	 *
	 * @param bool $now Whether this is the run Home asked for (NOW_HOOK), the only one a permit counts for.
	 * @return string What happened: a decide() word, or locked, not_system, staging, busy_step, continued, refused, read_failed or ended.
	 */
	public function run( bool $now = false ): string {
		if ( defined( 'STAGEBRIDGE_STAGING' ) ) {
			// A staging site copies live's cron event with its options. It never checks anything.
			self::unschedule();
			return 'staging';
		}
		if ( 0 !== get_current_user_id() ) {
			return 'not_system';
		}
		// The cheap facts first: nothing is locked or read from staging for a site that is switched off or idle.
		$last = (int) get_option( self::HOME_OPTION, 0 );
		$age  = $last > 0 ? max( 0, (int) $this->clock->now() - $last ) : null;
		if ( ! self::enabled() ) {
			// Nobody wants it: no more cron boots until the switch is turned on (set_enabled()).
			self::unschedule();
			return 'switched_off';
		}
		if ( self::home_idle( $age ) ) {
			// Nobody uses StageBridge: no more cron boots until Home is opened again (note_home_open(), HomeScreen).
			self::unschedule();
			return 'home_idle';
		}

		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( self::LEASE, $owner, self::LEASE_TTL ) ) {
			return 'locked';
		}
		try {
			$result = $this->locked( $age, $now );
		} finally {
			$this->leases->release( self::LEASE, $owner );
		}
		if ( 'continued' === $result ) {
			$this->queue_next_step( $this->continued );
		}
		return $result;
	}

	/**
	 * Ask WP-Cron to run what is due. Hooked to shutdown by queue_next_step().
	 */
	public static function spawn_after_shutdown(): void {
		spawn_cron();
	}

	/**
	 * A step used up its share of this request and the check still plans: run the next step in the next request, now.
	 *
	 * One step per request, each within the time and memory budget and under the lease. Only 'continued' comes here;
	 * every other end (review, ended, refused, busy, locked, switched off, idle, an open pull, push or rollback) queues
	 * nothing, and the next run checks all of those gates again. No second event is queued while one waits, and
	 * after CHAIN_LIMIT steps in a row the five minute event takes over.
	 *
	 * @param int $job_id The planning check that goes on.
	 */
	private function queue_next_step( int $job_id ): void {
		if ( false !== wp_next_scheduled( self::NOW_HOOK ) ) {
			return;
		}
		$chain = get_option( self::CHAIN_OPTION, array() );
		$steps = is_array( $chain ) && (int) ( $chain['job'] ?? 0 ) === $job_id ? (int) ( $chain['steps'] ?? 0 ) : 0;
		if ( $steps >= self::CHAIN_LIMIT ) {
			return;
		}
		update_option(
			self::CHAIN_OPTION,
			array(
				'job'   => $job_id,
				'steps' => $steps + 1,
			),
			false
		);
		if ( false === wp_schedule_single_event( time(), self::NOW_HOOK ) ) {
			return;
		}
		// WP-Cron holds its own lock until its request ends, and spawn_cron() gives up while it is held: ask after shutdown.
		if ( ! has_action( 'shutdown', array( self::class, 'spawn_after_shutdown' ) ) ) {
			add_action( 'shutdown', array( self::class, 'spawn_after_shutdown' ) );
		}
	}

	/**
	 * The run itself, holding the lease.
	 *
	 * @param int|null $age Seconds since Home was opened.
	 * @param bool     $now Whether this is the run Home asked for.
	 */
	private function locked( ?int $age, bool $now ): string {
		$pairs = $this->deployments->pairs();
		if ( array() === $pairs ) {
			self::unschedule();
			return 'no_pair';
		}
		$pair = $pairs[0];
		try {
			$signal = $this->deployments->staging_changed( $pair->id );
		} catch ( Refusal $e ) {
			$signal = 0;
		}
		$state    = $this->deployments->background_state( $pair->id );
		$check    = $state['check'];
		$seen     = $this->seen( $pair->id );
		$decision = self::decide( true, $age, true, $signal, $seen, $state['busy'], null === $check ? null : $check->status );

		// The five minute run never replaces a review. The run Home asked for may replace the one review its
		// permit names, once: the permit is used up whatever happens, and must match job, value and time.
		$replaces = 0;
		$permit   = $now ? get_option( self::PERMIT_OPTION ) : false;
		if ( $now && false !== $permit ) {
			delete_option( self::PERMIT_OPTION );
			if ( 'reviewed' === $decision && null !== $check && JobStatus::REVIEW === $check->status && is_array( $permit )
				&& (int) ( $permit['job_id'] ?? 0 ) === $check->id && (int) ( $permit['signal'] ?? 0 ) === $signal && (int) ( $permit['expires'] ?? 0 ) >= (int) $this->clock->now() ) {
				$decision = 'start';
				$replaces = $check->id;
			}
		}
		if ( 'reviewed' === $decision && null !== $check ) {
			$this->remember( $pair->id, (int) ( $check->scope['signal'] ?? 0 ) );
			return $decision;
		}
		if ( 'continue' === $decision && null !== $check ) {
			return $this->plan( $check, $pair->id );
		}
		if ( 'start' !== $decision ) {
			return $decision;
		}

		try {
			$job = $this->deployments->start(
				$pair->id,
				SyncKernel::DIRECTION_PUSH,
				SyncScope::get(),
				self::operation_id( $pair->id, $signal, $this->deployments->last_job_id() ),
				$replaces,
				array(
					'source'    => 'background',
					'initiator' => 'system:cron',
				)
			);
		} catch ( Refusal $e ) {
			return 'refused';
		}
		return $this->plan( $job, $pair->id );
	}

	/**
	 * Step a planning job until it waits for review, or the run has used its share of time or memory.
	 *
	 * @param Job $job     Job.
	 * @param int $pair_id Pair ID.
	 */
	private function plan( Job $job, int $pair_id ): string {
		$started = microtime( true );
		$cap     = self::seconds_cap( (float) RequestBudget::values()['seconds'] );
		$limit   = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		// Each step keeps to what is left of this run, whatever the host would allow one request.
		$budget = static function ( $values ) use ( $started, $cap ) {
			$values            = is_array( $values ) ? $values : array();
			$left              = max( 1.0, $cap - ( microtime( true ) - $started ) );
			$values['seconds'] = isset( $values['seconds'] ) && is_numeric( $values['seconds'] ) ? min( $left, (float) $values['seconds'] ) : $left;
			return $values;
		};
		add_filter( 'stagebridge_request_budget', $budget, PHP_INT_MAX );
		try {
			while ( JobStatus::PLANNING === $job->status ) {
				try {
					// A new token each step: a request of the browser holding the job's lease makes this one wait, never share.
					$step = $this->deployments->plan_only_step( $job->id, Uuid::v4() );
				} catch ( Refusal $e ) {
					return 'refused';
				} catch ( \StageBridge\WordPress\Adapters\DiscoveryUnreadable $e ) {
					// The database did not list a site's posts or terms. One try per run: the next run tries
					// again, and after the usual tries the check ends (PlanningStalled) with nothing planned.
					return 'read_failed';
				}
				$job = $step['job'];
				if ( JobStatus::PLANNING !== $job->status ) {
					break;
				}
				if ( $step['busy'] ) {
					return 'busy_step';
				}
				if ( microtime( true ) - $started >= $cap || self::memory_exceeded( memory_get_usage( true ), $limit ) ) {
					$this->continued = $job->id;
					return 'continued';
				}
			}
		} finally {
			remove_filter( 'stagebridge_request_budget', $budget, PHP_INT_MAX );
		}

		// Review, or ended some other way: the same staging state is not checked again until it moves.
		$this->remember( $pair_id, (int) ( $job->scope['signal'] ?? 0 ) );
		return JobStatus::REVIEW === $job->status ? 'reviewed' : 'ended';
	}

	/**
	 * Staging's change value at the pair's last completed check.
	 *
	 * @param int $pair_id Pair ID.
	 */
	private function seen( int $pair_id ): int {
		return self::seen_value( $pair_id );
	}

	/**
	 * Remember the value a check was made at.
	 *
	 * @param int $pair_id Pair ID.
	 * @param int $signal  Value.
	 */
	private function remember( int $pair_id, int $signal ): void {
		if ( $signal < 1 ) {
			return;
		}
		$seen = get_option( self::SEEN_OPTION, array() );
		$seen = is_array( $seen ) ? $seen : array();
		if ( isset( $seen[ $pair_id ] ) && (int) $seen[ $pair_id ] === $signal ) {
			return;
		}
		$seen[ $pair_id ] = $signal;
		update_option( self::SEEN_OPTION, $seen, false );
	}
}
