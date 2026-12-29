<?php
/**
 * The background pull check.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

use StageBridge\Database\Answer;
use StageBridge\Database\Installer;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\DatabaseFailure;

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
	 * Pair of that job, 0 otherwise.
	 *
	 * @var int
	 */
	private $continued_pair = 0;

	/**
	 * Whether a cron event of this request already did its work. WP-Cron runs every due event in one request,
	 * and runs Home asked for each name their staging site, so several can be due at once: only the first reads
	 * staging sites and plans, and the others wait for the next request, which keeps one request within its
	 * budget (event()).
	 *
	 * @var bool
	 */
	private static $planned_in_request = false;

	/**
	 * Whether this run took the lease, so it may have read staging sites or planned.
	 *
	 * @var bool
	 */
	private $worked = false;

	/**
	 * When this run began its work under the lease: reading staging sites counts against its budget too.
	 *
	 * @var float
	 */
	private $started = 0.0;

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
	 * Option set once Home has recorded a visit for a staging site (HOME_PREFIX). From then on, a staging site
	 * without its own record counts as not opened. Until then (a site upgraded from before several staging
	 * sites) every staging site goes by HOME_OPTION. Not autoloaded.
	 */
	public const HOME_PAIRS_OPTION = 'stagebridge_home_opened_pairs';

	/**
	 * Option with the ID of the staging site Home showed last, also while live had only one. When Home next
	 * records a visit for another staging site, this one gets the site wide visit as its own record, so a
	 * staging site that was the only one keeps its visits once a second is made. Autoloaded, written only
	 * when it changes.
	 */
	public const HOME_SHOWN_OPTION = 'stagebridge_home_opened_shown';

	/**
	 * Start of the option names holding the time Home was last opened for one staging site (the pair ID
	 * follows), written at most once an hour. One option per staging site, so two tabs never overwrite each
	 * other's visit. Not autoloaded.
	 */
	public const HOME_PREFIX = 'stagebridge_home_opened_pair_';

	/**
	 * Option with the ID of the staging site the background check planned last. The next run starts after it,
	 * so staging sites that all keep changing are planned in turns. Not autoloaded.
	 */
	public const TURN_OPTION = 'stagebridge_background_turn';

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
	 * Option with the one-shot permit to replace one unapproved review, from before several staging sites:
	 * job_id, signal and expires. A run Home asked for still reads it once, for the review it names. New
	 * permits are kept per staging site (PERMIT_PREFIX). Not autoloaded.
	 */
	public const PERMIT_OPTION = 'stagebridge_background_permit';

	/**
	 * Start of the option names holding one staging site's one-shot permit to replace one unapproved review
	 * (the pair ID follows): job_id, signal and expires. One option per staging site, so two tabs never
	 * overwrite each other's permit. Not autoloaded.
	 */
	public const PERMIT_PREFIX = 'stagebridge_background_permit_';

	/**
	 * Option with the planning check the run chain is continuing, its pair, and how many steps in a row it was queued for. Not autoloaded.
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
	 * With several staging sites Home also names the one it shows, so the background check reads only the
	 * staging sites someone looked at in the last seven days (HOME_PREFIX). With one, the site wide time is
	 * all it needs.
	 *
	 * @param int|null $now      Time, now when null.
	 * @param bool     $has_pair Whether a staging site exists.
	 * @param int      $pair_id  Staging site shown, when live has several, or 0.
	 * @param int      $shown    Staging site shown, also when live has one, or 0.
	 * @return bool Whether the site wide time was written.
	 */
	public static function note_home_open( ?int $now = null, bool $has_pair = false, int $pair_id = 0, int $shown = 0 ): bool {
		$now = $now ?? time();
		$was = (int) get_option( self::HOME_SHOWN_OPTION, 0 );
		if ( $pair_id > 0 ) {
			$seen = (int) get_option( self::HOME_PREFIX . $pair_id, 0 );
			if ( $now - $seen >= self::HOME_WRITE_EVERY || $now < $seen ) {
				update_option( self::HOME_PREFIX . $pair_id, $now, false );
				if ( $was > 0 && $was !== $pair_id ) {
					// The staging site Home showed last, maybe while it was the only one and named none, keeps the
					// site wide visit as its own record. That visit was to it or to one shown before it, never later.
					$before = (int) get_option( self::HOME_OPTION, 0 );
					if ( $before > (int) get_option( self::HOME_PREFIX . $was, 0 ) ) {
						update_option( self::HOME_PREFIX . $was, $before, false );
					}
				}
				if ( 0 === $seen && false === get_option( self::HOME_PAIRS_OPTION ) ) {
					update_option( self::HOME_PAIRS_OPTION, 1, false );
				}
			}
		}
		if ( $shown > 0 && $was !== $shown ) {
			// Autoloaded and written only when Home shows another staging site, so a visit costs no query.
			update_option( self::HOME_SHOWN_OPTION, $shown, true );
		}
		$last = (int) get_option( self::HOME_OPTION, 0 );
		if ( $now - $last < self::HOME_WRITE_EVERY && $now >= $last ) {
			return false;
		}
		update_option( self::HOME_OPTION, $now, false );
		self::maybe_schedule( $has_pair );
		return true;
	}

	/**
	 * Seconds since Home was opened for a staging site, null when never. With one staging site, or while Home
	 * has recorded no staging site yet, the site wide time. Otherwise the staging site's own record.
	 *
	 * @param int      $pair_id Pair ID.
	 * @param int|null $now     Time, now when null.
	 * @param bool     $single  Whether live has only this staging site.
	 */
	public static function home_age( int $pair_id, ?int $now = null, bool $single = false ): ?int {
		$now = $now ?? time();
		if ( ! $single && false !== get_option( self::HOME_PAIRS_OPTION ) ) {
			$last = (int) get_option( self::HOME_PREFIX . $pair_id, 0 );
		} else {
			$last = (int) get_option( self::HOME_OPTION, 0 );
		}
		return $last > 0 ? max( 0, $now - $last ) : null;
	}

	/**
	 * Time of the next run Home asked for, of one staging site or of any when null, false when none waits.
	 *
	 * An event names its staging site. One without (queued for the next planning step, or left from before
	 * several staging sites) counts for any.
	 *
	 * @param int|null $pair_id Pair ID, or null for any event.
	 * @return int|false
	 */
	public static function next_now( ?int $pair_id = null ) {
		$next = false;
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( (array) ( $hooks[ self::NOW_HOOK ] ?? array() ) as $event ) {
				$args = $event['args'];
				if ( null === $pair_id || array() === $args || (int) reset( $args ) === $pair_id ) {
					$next = false === $next ? (int) $time : min( $next, (int) $time );
				}
			}
		}
		return $next;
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
		// Every run Home asked for, whichever staging site it names.
		wp_unschedule_hook( self::NOW_HOOK );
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
		return implode( ',', $groups ) . '|' . IgnoredSelfChanges::stamp( $pair_id, SyncKernel::DIRECTION_PUSH ) . '|' . $deployments->match_basis_job( $pair_id );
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
		$pairs = $this->deployments->pairs();
		foreach ( $pairs as $pair ) {
			$known = $known || $pair->id === $pair_id;
		}
		if ( $known && 1 === count( $pairs ) ) {
			// As on Home: with one staging site, its "both sites match" record goes by the newest job of the site.
			$this->deployments->note_only_staging_site( $pair_id );
		}
		if ( ! $known ) {
			throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( 'ok' !== self::health() ) {
			// Off, or cron cannot be relied on: Home falls back to its own check.
			return self::enabled() && ! defined( 'STAGEBRIDGE_STAGING' ) ? 'unavailable' : 'switched_off';
		}
		$age   = self::home_age( $pair_id, (int) $this->clock->now(), 1 === count( $pairs ) );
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
			if ( ! $this->deployments->outdated_unusable( $check ) && self::cooling( $pair_id ) ) {
				// Replaced a moment ago: the review stays, usable, until the person checks again or the pause ends.
				return 'cooling';
			}
			$permit   = true;
			$decision = 'start';
		}
		if ( 'start' !== $decision && 'continue' !== $decision ) {
			return $decision;
		}
		if ( false !== wp_next_scheduled( self::NOW_HOOK, array( $pair_id ) ) ) {
			return 'queued';
		}
		if ( $permit && ! $this->deployments->outdated_unusable( $check ) && ! self::claim_replacement( $pair_id ) ) {
			// Another tab won this moment.
			return 'cooling';
		}
		if ( $permit ) {
			update_option(
				self::PERMIT_PREFIX . $pair_id,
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
		if ( false === wp_schedule_single_event( time(), self::NOW_HOOK, array( $pair_id ) ) ) {
			return 'ended';
		}
		spawn_cron();
		return 'scheduled';
	}

	/**
	 * The permit of one staging site, or null. A permit stored before several staging sites (PERMIT_OPTION)
	 * is left out here: only a run Home asked for reads it, once.
	 *
	 * @param int $pair_id Pair ID.
	 * @return array<string, int>|null
	 */
	public static function permit( int $pair_id ): ?array {
		$stored = get_option( self::PERMIT_PREFIX . $pair_id );
		return is_array( $stored ) ? array_map( 'intval', $stored ) : null;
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
	 * A staging site is gone: forget its pause, Home visits and permit. Hooked to stagebridge_pair_deleted.
	 *
	 * @param mixed $pair_id Pair ID.
	 */
	public static function forget_pair( $pair_id ): void {
		$pair_id = (int) $pair_id;
		delete_option( self::REPLACED_PREFIX . $pair_id );
		// Its Home visits and its permit go with it. Pair IDs are never used again, so nothing else could read them.
		delete_option( self::HOME_PREFIX . $pair_id );
		delete_option( self::PERMIT_PREFIX . $pair_id );
		if ( (int) get_option( self::HOME_SHOWN_OPTION, 0 ) === $pair_id ) {
			delete_option( self::HOME_SHOWN_OPTION );
		}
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
	 * @param bool $now     Whether this is the run Home asked for (NOW_HOOK), the only one a permit counts for.
	 * @param int  $pair_id Staging site the run Home asked for names, 0 for whichever is next in turn.
	 * @return string What happened: a decide() word, or locked, not_system, staging, busy_step, continued, refused, read_failed or ended.
	 */
	public function run( bool $now = false, int $pair_id = 0 ): string {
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
		if ( $last < 1 ) {
			// WordPress reads a refused question as "never opened", which would end the check until Home is opened.
			try {
				$last = (int) Answer::option( self::HOME_OPTION );
			} catch ( DatabaseFailure $e ) {
				return 'read_failed';
			}
		}
		$age = $last > 0 ? max( 0, (int) $this->clock->now() - $last ) : null;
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
		$this->worked  = true;
		$this->started = microtime( true );
		// The pairs table is read once for the reads before planning (idle cost review, 2026-12-23, finding 3).
		// Planning turns this off first (one()), so every busy check and lease is still read as before.
		$this->deployments->hold_pairs( true );
		try {
			$result = $this->locked( $now, $pair_id );
		} finally {
			$this->deployments->hold_pairs( false );
			$this->leases->release( self::LEASE, $owner );
		}
		if ( 'continued' === $result ) {
			$this->queue_next_step( $this->continued, $this->continued_pair );
		}
		return $result;
	}

	/**
	 * One cron event: the five minute one, or a run Home asked for. Hooked to HOOK and NOW_HOOK.
	 *
	 * Once an event of this request did its work, a later one does nothing: a run Home asked for is put back
	 * for the next request, and the five minute one waits for its next time.
	 *
	 * @param DeploymentService $deployments Deployments.
	 * @param bool              $now         Whether this is a run Home asked for (NOW_HOOK).
	 * @param int               $pair_id     Staging site it names, 0 for whichever is next in turn.
	 * @return string What run() said, or deferred.
	 */
	public static function event( DeploymentService $deployments, bool $now, int $pair_id = 0 ): string {
		if ( self::$planned_in_request ) {
			if ( $now ) {
				// The event was taken off the schedule to run: put it back for the next request, and ask for one.
				wp_schedule_single_event( time(), self::NOW_HOOK, $pair_id > 0 ? array( $pair_id ) : array() );
				if ( ! has_action( 'shutdown', array( self::class, 'spawn_after_shutdown' ) ) ) {
					add_action( 'shutdown', array( self::class, 'spawn_after_shutdown' ) );
				}
			}
			return 'deferred';
		}
		$check  = self::for_current_site( $deployments );
		$result = $check->run( $now, $pair_id );
		if ( $check->worked ) {
			self::$planned_in_request = true;
		}
		return $result;
	}

	/**
	 * Forget that an event of this request planned. A request ends with its PHP process: only a process that
	 * runs several requests, such as the test suite, needs this.
	 */
	public static function forget_request(): void {
		self::$planned_in_request = false;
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
	 * @param int $job_id  The planning check that goes on.
	 * @param int $pair_id Its pair. The next run takes it first, before the staging site named by any event.
	 */
	private function queue_next_step( int $job_id, int $pair_id ): void {
		// An event Home asked for names its staging site and is not this chain's step: only a step already waiting counts.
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
				'pair'  => $pair_id,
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
	 * The run itself, holding the lease (Pro 1.2 design, section 4.7).
	 *
	 * Nothing is read from any staging site while live is busy. Otherwise the staging sites Home was opened for
	 * in the last seven days are taken in order: first the one the run Home asked for names, or for the next
	 * planning step the one whose check the chain continues, then the others in turn after the one planned last.
	 * Each is read and decided as before, and the first that needs planning is planned: at most one per run.
	 * One that cannot be read is passed over.
	 *
	 * @param bool $now   Whether this is the run Home asked for.
	 * @param int  $named Staging site that run names, or 0.
	 */
	private function locked( bool $now, int $named ): string {
		global $wpdb;
		$pairs = $this->deployments->pairs();
		if ( array() === $pairs ) {
			if ( Answer::missing( $wpdb ) ) {
				return 'read_failed';
			}
			self::unschedule();
			return 'no_pair';
		}
		// A permit counts only for the run Home asked for, and is used up by it whatever happens: the permit of
		// the staging site it names, or one from before several staging sites, read once for the review it names.
		$legacy = array();
		$permit = null;
		if ( $now ) {
			$stored = get_option( self::PERMIT_OPTION );
			if ( is_array( $stored ) && isset( $stored['job_id'] ) ) {
				$legacy = $stored;
				delete_option( self::PERMIT_OPTION );
			}
			// Read whether or not an old permit was left: Home may have written this one since the upgrade.
			if ( $named > 0 ) {
				$permit = self::permit( $named );
				if ( null !== $permit ) {
					delete_option( self::PERMIT_PREFIX . $named );
				}
			}
		}
		if ( $this->deployments->background_live_busy() ) {
			return 'busy';
		}

		$first = '';
		$time  = (int) $this->clock->now();
		$chain = get_option( self::CHAIN_OPTION, array() );
		$chain = is_array( $chain ) ? (int) ( $chain['pair'] ?? 0 ) : 0;
		// Only the chain's own step (a run Home asked for that names no staging site) takes the chain first.
		// A run that names one takes that one first, and the five minute run goes by turns alone.
		$lead = $now && 0 === $named ? $chain : $named;
		$cap  = self::seconds_cap( (float) RequestBudget::values()['seconds'] );
		$read = 0;
		foreach ( $this->order( $pairs, $lead, $time ) as $pair_id => $age ) {
			$spent = max( microtime( true ) - $this->started, (float) ( $this->clock->now() - $time ) );
			if ( $read > 0 && $spent >= $cap / 2 ) {
				// Slow staging sites used half of this run: the rest wait for the next run, which starts after them in turn.
				$this->take_turn( $read, $lead );
				break;
			}
			$read = $pair_id;
			if ( $pair_id === $named ) {
				$held = $permit ?? ( array() !== $legacy ? $legacy : null );
			} else {
				$held = array() !== $legacy ? $legacy : null;
			}
			$result = $this->one( $pair_id, $age, $held );
			if ( $pair_id === $chain && 'continue' !== $result['decision'] ) {
				// Its check is no longer planning (reviewed, approved, cancelled, or planned by Home): it goes first no more.
				delete_option( self::CHAIN_OPTION );
			}
			if ( null === $result['planned'] ) {
				$first = '' === $first ? $result['decision'] : $first;
				continue;
			}
			$this->take_turn( $pair_id, $lead );
			return $result['planned'];
		}
		return '' === $first ? 'home_idle' : $first;
	}

	/**
	 * Remember the staging site this run reached in turn, so the next run starts after it. One read first
	 * because Home asked for it, or for the chain, was read out of turn and moves nothing.
	 *
	 * @param int $pair_id Staging site reached.
	 * @param int $lead    Staging site this run read first out of turn, or 0.
	 */
	private function take_turn( int $pair_id, int $lead ): void {
		if ( $pair_id !== $lead && (int) get_option( self::TURN_OPTION, 0 ) !== $pair_id ) {
			update_option( self::TURN_OPTION, $pair_id, false );
		}
	}

	/**
	 * The staging sites this run may read, in the order it reads them, with the seconds since Home was opened for each.
	 *
	 * @param \StageBridge\Staging\Pair[] $pairs Staging sites a pull can come from.
	 * @param int                         $named Staging site that goes first, or 0.
	 * @param int                         $time  Time now.
	 * @return array<int, int|null>
	 */
	private function order( array $pairs, int $named, int $time ): array {
		$ids    = array();
		$age    = array();
		$single = 1 === count( $pairs );
		foreach ( $pairs as $pair ) {
			$age[ $pair->id ] = self::home_age( $pair->id, $time, $single );
			if ( ! self::home_idle( $age[ $pair->id ] ) ) {
				$ids[] = $pair->id;
			}
		}
		/**
		 * Staging sites the background check may read this run. Only staging sites can be taken away here:
		 * one added that is not in the list given is ignored.
		 *
		 * @param list<int> $ids  Pair IDs of the staging sites Home was opened for in the last seven days.
		 * @param int       $lead The staging site this run takes first because Home asked for it or a check of it
		 *                        goes on, 0 in the five minute run.
		 */
		$kept = array_map( 'intval', (array) apply_filters( 'stagebridge_background_check_pairs', $ids, $named ) );
		$ids  = array_values( array_intersect( $ids, $kept ) );
		sort( $ids );

		// In turn: the staging sites after the one planned last, then the rest.
		$turn  = (int) get_option( self::TURN_OPTION, 0 );
		$after = array();
		$rest  = array();
		foreach ( $ids as $id ) {
			if ( $id > $turn ) {
				$after[] = $id;
			} else {
				$rest[] = $id;
			}
		}
		$order = array();
		foreach ( array_merge( array( $named ), $after, $rest ) as $id ) {
			if ( in_array( $id, $ids, true ) && ! array_key_exists( $id, $order ) ) {
				$order[ $id ] = $age[ $id ];
			}
		}
		return $order;
	}

	/**
	 * Read and decide one staging site, and plan it when it needs planning.
	 *
	 * @param int                     $pair_id Pair ID.
	 * @param int|null                $age     Seconds since Home was opened for it.
	 * @param array<string, int>|null $permit  The permit this run holds for it, or null.
	 * @return array{decision: string, planned: ?string} What decide() said, and what planning did, null when nothing was planned.
	 */
	private function one( int $pair_id, ?int $age, ?array $permit ): array {
		// Live is read again for each staging site: a person may approve a job while slow staging sites are read.
		$state = $this->deployments->background_state( $pair_id );
		$check = $state['check'];
		if ( $state['busy'] ) {
			// Its own push, update or undo is open, or it is being removed: nothing of it is read.
			return array(
				'decision' => 'busy',
				'planned'  => null,
			);
		}
		try {
			// A connection this read opens is closed again at once: up to five staging sites are read, and a
			// run that plans one connects to it again (idle cost review, 2026-12-23, finding 2).
			$signal = $this->deployments->staging_changed( $pair_id, false );
		} catch ( Refusal $e ) {
			$signal = 0;
		}
		$decision = self::decide( true, $age, true, $signal, $this->seen( $pair_id ), false, null === $check ? null : $check->status );

		// The five minute run never replaces a review. The run Home asked for may replace the one review its
		// permit names, once: the permit must match job, value and time, and the review must still be out of date.
		$replaces = 0;
		if ( null !== $permit && 'reviewed' === $decision && null !== $check && JobStatus::REVIEW === $check->status
			&& (int) ( $permit['job_id'] ?? 0 ) === $check->id && (int) ( $permit['signal'] ?? 0 ) === $signal && (int) ( $permit['expires'] ?? 0 ) >= (int) $this->clock->now()
			&& $this->deployments->outdated( $check ) ) {
			$decision = 'start';
			$replaces = $check->id;
		}
		if ( 'reviewed' === $decision && null !== $check ) {
			$this->remember( $pair_id, (int) ( $check->scope['signal'] ?? 0 ) );
		}
		if ( 'continue' === $decision || 'start' === $decision ) {
			// Planning reads every pair afresh: it may run for many seconds, and it writes.
			$this->deployments->hold_pairs( false );
		}
		if ( 'continue' === $decision && null !== $check ) {
			return array(
				'decision' => $decision,
				'planned'  => $this->plan( $check, $pair_id ),
			);
		}
		if ( 'start' !== $decision ) {
			return array(
				'decision' => $decision,
				'planned'  => null,
			);
		}
		try {
			$job = $this->deployments->start(
				$pair_id,
				SyncKernel::DIRECTION_PUSH,
				SyncScope::get(),
				self::operation_id( $pair_id, $signal, $this->deployments->last_job_id() ),
				$replaces,
				array(
					'source'    => 'background',
					'initiator' => 'system:cron',
				)
			);
		} catch ( Refusal $e ) {
			// Refused for this staging site alone: the others are still read.
			return array(
				'decision' => 'refused',
				'planned'  => null,
			);
		}
		return array(
			'decision' => $decision,
			'planned'  => $this->plan( $job, $pair_id ),
		);
	}

	/**
	 * Step a planning job until it waits for review, or the run has used its share of time or memory.
	 *
	 * @param Job $job     Job.
	 * @param int $pair_id Pair ID.
	 */
	private function plan( Job $job, int $pair_id ): string {
		$started = $this->started > 0 ? $this->started : microtime( true );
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
					$this->continued      = $job->id;
					$this->continued_pair = $pair_id;
					return 'continued';
				}
			}
		} finally {
			remove_filter( 'stagebridge_request_budget', $budget, PHP_INT_MAX );
		}

		// Review, or ended some other way: the same staging state is not checked again until it moves.
		$this->remember( $pair_id, (int) ( $job->scope['signal'] ?? 0 ) );
		$chain = get_option( self::CHAIN_OPTION, array() );
		if ( is_array( $chain ) && (int) ( $chain['job'] ?? 0 ) === $job->id ) {
			// The chain is over: its staging site no longer goes first.
			delete_option( self::CHAIN_OPTION );
		}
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
