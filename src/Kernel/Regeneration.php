<?php
/**
 * Derived data after a job.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Contracts\ChecksPackageHealth;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * Tells plugin adapters which of their resources a finished job wrote or
 * removed, so they can clear or rebuild derived data such as generated CSS.
 *
 * Runs once when a deployment or rollback has nothing left to run, before
 * the job is closed. A request that dies here leaves the job running, and
 * the next request runs it again, so adapters must be safe to repeat.
 * A failure is recorded in the job metrics and never fails the job: the
 * resources themselves were written and verified.
 *
 * First the destination's save events run for the resources the job created
 * or updated (Contracts\RebuildsOnSave), one at a time within the
 * request's budget, with the position kept in the job metrics, so plugins
 * rebuild generated files the way a person's save would make them. Then the
 * plugin adapters regenerate, once. Last, the changed pages are opened on the
 * destination to check their local files load (LinkedFilesCheck), also a
 * page at a time.
 */
final class Regeneration {

	/** Changed items read per page. */
	public const PAGE = 20;

	/** Most resources one call announces to a destination that takes groups. Not more than one page. */
	public const GROUP = 20;

	/** Requests that may ask how far a group came before its resources count as failed. */
	private const SETTLE_TRIES = 3;

	/** Seconds of budget a further post or phase of the finish needs before it starts in the same request. */
	public const UNIT_SECONDS = 3.0;

	/** Requests in a row that may die at the same place of the finish before the next one skips it. */
	public const STALL_TRIES = 3;

	/**
	 * Run regeneration for a finished job.
	 *
	 * @param JobStore      $jobs    Job store.
	 * @param Job           $job     Job with nothing left to run. Metrics are updated, not saved.
	 * @param SyncContext   $context Sites of the job.
	 * @param callable|null $more  Called after each page of save events with the pages done; false stops this request. Null runs every page.
	 * @param float|null    $deadline microtime(true) at which the request's budget ends, for the page check. Null for its default.
	 * @return bool Whether regeneration finished. False leaves the job to the next request.
	 */
	public static function run( JobStore $jobs, Job $job, SyncContext $context, ?callable $more = null, ?float $deadline = null ): bool {
		if ( ! empty( $job->metrics['finish_guard']['stopped'] ) || self::stalled( $jobs, $job ) ) {
			return true;
		}
		$done  = 0;
		$began = microtime( true );
		$ok    = self::rebuild_on_save( $jobs, $job, $context, $more, $deadline, $done );
		self::timed( $job, 'save_events', $began );
		if ( ! $ok ) {
			return self::pause( $job );
		}
		if ( empty( $job->metrics['regeneration_done'] ) && ! isset( $job->metrics[ LinkedFilesCheck::METRIC ] ) ) {
			// A new phase starts only with time left for it, or as the first work of a request.
			if ( $done > 0 && ! self::time_left( $deadline ) ) {
				return self::pause( $job );
			}
			self::mark( $jobs, $job );
			$began = microtime( true );
			self::regenerate( $jobs, $job, $context );
			self::timed( $job, 'regenerate', $began );
			++$done;
		}
		$job->metrics['regeneration_done'] = true;
		if ( ! self::package_health( $jobs, $job, $context, $deadline, $done ) ) {
			return self::pause( $job );
		}
		if ( $done > 0 && ! isset( $job->metrics[ LinkedFilesCheck::METRIC ] ) && null !== $context->destination()->linked_files() && ! self::time_left( $deadline ) ) {
			return self::pause( $job );
		}
		self::mark( $jobs, $job );
		// Last, once every rebuild and cache clearing is done: the changed pages can load their files.
		$began    = microtime( true );
		$finished = LinkedFilesCheck::after_job( $jobs, $job, $context, $more, $deadline );
		self::timed( $job, 'page_check', $began );
		unset( $job->metrics['finish_guard']['running'] );
		return $finished;
	}

	/**
	 * Add the milliseconds a part of the finish took to the job's metrics (finish_ms), so a slow finish shows where its time went.
	 *
	 * @param Job    $job   Job. Metrics are updated, not saved.
	 * @param string $phase save_events, regenerate, page_check, cache or seal.
	 * @param float  $began microtime(true) at the start of the part.
	 */
	public static function timed( Job $job, string $phase, float $began ): void {
		$times                     = (array) ( $job->metrics['finish_ms'] ?? array() );
		$times[ $phase ]           = (int) ( $times[ $phase ] ?? 0 ) + (int) round( ( microtime( true ) - $began ) * 1000 );
		$job->metrics['finish_ms'] = $times;
	}

	/**
	 * Whether at least UNIT_SECONDS of the request's budget are left.
	 *
	 * @param float|null $deadline microtime(true) at which the budget ends, null for none.
	 */
	private static function time_left( ?float $deadline ): bool {
		return null === $deadline || $deadline - microtime( true ) >= self::UNIT_SECONDS;
	}

	/**
	 * End this request normally before the finish is done.
	 *
	 * @param Job $job Job, saved by the caller.
	 * @return false
	 */
	private static function pause( Job $job ): bool {
		unset( $job->metrics['finish_guard']['running'] );
		return false;
	}

	/**
	 * Where the finish is: the save events' position and the later phases.
	 *
	 * @param Job $job Job.
	 */
	private static function place( Job $job ): string {
		$events = (array) ( $job->metrics['rebuild_on_save'] ?? array() );
		return Fingerprint::of(
			array(
				$events['after'] ?? null,
				$events['attempting'] ?? null,
				$events['group']['run'] ?? null,
				$events['done'] ?? null,
				$job->metrics['regeneration_done'] ?? null,
				$job->metrics['package_health'] ?? null,
				$job->metrics[ LinkedFilesCheck::METRIC ] ?? null,
			)
		);
	}

	/**
	 * Save the job marked as in progress at its current place, before work that may end the request.
	 *
	 * @param JobStore $jobs Job store.
	 * @param Job      $job  Job.
	 */
	private static function mark( JobStore $jobs, Job $job ): void {
		$guard                        = (array) ( $job->metrics['finish_guard'] ?? array() );
		$guard['running']             = true;
		$guard['place']               = self::place( $job );
		$job->metrics['finish_guard'] = $guard;
		$jobs->save( $job );
	}

	/**
	 * Whether the finish stopped at the same place in three requests in a
	 * row, as PlanningStalled does for planning: a plugin's regeneration,
	 * cache clearing or page check that kills the request every time would
	 * otherwise keep the job from ever closing. Then the rest of the finish
	 * is skipped with one note.
	 *
	 * Only a request that did not end normally counts: each request marks the
	 * job as in progress before its work and clears the mark when it returns,
	 * also when it stops on its budget. A request that finds the mark still
	 * set knows its predecessor died; when it died at the same place as the
	 * one before, that is one more try. Save events mark each resource as
	 * well, so a request that dies on one post moves on to the next.
	 *
	 * @param JobStore $jobs Job store.
	 * @param Job      $job  Job.
	 */
	private static function stalled( JobStore $jobs, Job $job ): bool {
		$guard = (array) ( $job->metrics['finish_guard'] ?? array() );
		$tries = 0;
		if ( ! empty( $guard['running'] ) ) {
			$tries = ( $guard['place'] ?? '' ) === self::place( $job ) ? (int) ( $guard['tries'] ?? 0 ) + 1 : 1;
		}
		if ( $tries >= self::STALL_TRIES ) {
			$job->metrics['finish_guard']           = array( 'stopped' => true );
			$job->metrics['elementor_css_finished'] = true;
			self::warn( $job, __( 'StageBridge stopped rebuilding generated files and clearing caches because a plugin stopped the request at the same place three times. The copied content is in place. Open the changed pages and click Update, and clear your caches.', 'stagebridge' ) );
			return true;
		}
		$job->metrics['finish_guard'] = array( 'tries' => $tries );
		self::mark( $jobs, $job );
		return false;
	}

	/**
	 * Let plugin adapters regenerate, then run the destination finalizer.
	 *
	 * @param JobStore    $jobs    Job store.
	 * @param Job         $job     Job. Metrics are updated, not saved.
	 * @param SyncContext $context Sites of the job.
	 */
	private static function regenerate( JobStore $jobs, Job $job, SyncContext $context ): void {
		$adapters = array();
		foreach ( $context->shared_types() as $type ) {
			$adapter = $context->destination()->adapters()->get( $type );
			if ( $adapter instanceof PluginAdapter ) {
				$adapters[ $type ] = $adapter;
			}
		}

		if ( array() === $adapters ) {
			self::finish( $jobs, $job, $context );
			return;
		}
		$keys = array();
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job->id, array( ItemStatus::COMMITTED ), array_keys( $adapters ) ) as $item ) {
			if ( 'already_restored' === $item->plan_string( 'reason' ) || in_array( $item->action, array( Action::ADOPT, Action::TOMBSTONE, Action::SKIP ), true ) ) {
				continue;
			}
			if ( ! isset( $adapters[ $item->type ] ) ) {
				continue;
			}
			if ( $adapters[ $item->type ] instanceof \StageBridge\Kernel\Contracts\RepairsDerivedData && $adapters[ $item->type ]->repairs_derived_data() && true === ( $item->result['lookup_repaired'] ?? false ) ) {
				continue;
			}
			$key = $item->result['local_key'] ?? null;
			$key = is_string( $key ) ? $key : $item->plan_string( 'destination_key' );
			if ( null !== $key && '' !== $key ) {
				$keys[ $item->type ][ $key ] = true;
			}
		}

		foreach ( $keys as $type => $set ) {
			try {
				$adapters[ $type ]->regenerate( array_map( 'strval', array_keys( $set ) ) );
				$job->metrics['regenerated'][ $type ] = count( $set );
			} catch ( \Exception $e ) {
				$job->metrics['regeneration_failed_admin'][ $type ] = Jobs\FailureDetails::clean( $e->getMessage() );
			}
		}
		self::finish( $jobs, $job, $context );
	}

	/**
	 * Fire the destination's save events for the created and updated
	 * resources, one at a time. Deleted, adopted, tombstoned, skipped, failed
	 * and conflicting items, and items already as the undo wanted them, fire
	 * nothing.
	 *
	 * Before each resource the position is saved with that resource marked as
	 * being attempted. A request that finds its predecessor's mark still
	 * there knows the request died on that resource (a plugin hook called
	 * exit or wp_die, or ran out of time or memory): it counts it as failed
	 * and moves on, so no retry dies on the same resource again. The budget
	 * is checked after each resource.
	 *
	 * After the events each resource's fingerprint is read again: when a
	 * plugin changed what the job just wrote, a note names it.
	 *
	 * @param JobStore      $jobs    Job store. The job is saved before each resource.
	 * @param Job           $job     Job.
	 * @param SyncContext   $context Sites of the job.
	 * @param callable|null $more     Whether to go on, given the resources done in this request.
	 * @param float|null    $deadline microtime(true) at which the request's budget ends; null for none.
	 * @param int           $done     Resources fired in this request, counted up.
	 * @return bool Whether every resource is done.
	 */
	private static function rebuild_on_save( JobStore $jobs, Job $job, SyncContext $context, ?callable $more, ?float $deadline, int &$done ): bool {
		$rebuild = $context->destination()->rebuild();
		$state   = (array) ( $job->metrics['rebuild_on_save'] ?? array() );
		if ( null === $rebuild || ! empty( $state['done'] ) ) {
			return true;
		}
		$state += array(
			'after'  => 0,
			'posts'  => 0,
			'failed' => 0,
		);
		if ( isset( $state['attempting'] ) ) {
			// The previous request died while this resource's events ran.
			self::failed( $job, $state, (string) ( $state['attempting_key'] ?? '' ), 'The request stopped while plugins reacted to this save.' );
			$state['after'] = max( (int) $state['after'], (int) $state['attempting'] );
			unset( $state['attempting'], $state['attempting_key'] );
		}
		if ( $rebuild instanceof Contracts\RebuildsInGroups ) {
			return self::rebuild_groups( $jobs, $job, $context, $rebuild, $state, $more, $deadline, $done );
		}
		while ( true ) {
			$page = self::changed( $jobs, $job->id, $rebuild->types(), (int) $state['after'] );
			foreach ( $page as $item ) {
				$key = self::announced_key( $item );
				if ( null === $key ) {
					$state['after'] = $item->id;
					continue;
				}
				if ( $done > 0 && ( ( null !== $more && ! $more( $done ) ) || ! self::time_left( $deadline ) ) ) {
					$job->metrics['rebuild_on_save'] = $state;
					return false;
				}
				$adapter = $context->destination()->adapters()->get( $item->type );
				$before  = null === $adapter ? null : $adapter->fingerprint( $key );

				$state['attempting']             = $item->id;
				$state['attempting_key']         = $key;
				$job->metrics['rebuild_on_save'] = $state;
				self::mark( $jobs, $job );
				try {
					$failed = $rebuild->rebuild( array( $key ), $deadline );
				} catch ( RebuildUnavailable $e ) {
					unset( $state['attempting'], $state['attempting_key'] );
					$state['done']                   = true;
					$state['unavailable']            = true;
					$job->metrics['rebuild_on_save'] = $state;
					self::warn( $job, $rebuild->unavailable_note() );
					return true;
				}
				unset( $state['attempting'], $state['attempting_key'] );
				$state['after'] = $item->id;
				++$state['posts'];
				++$done;
				foreach ( $failed as $failed_key => $message ) {
					self::failed( $job, $state, (string) $failed_key, (string) $message );
				}
				if ( null !== $adapter && null !== $before && $adapter->fingerprint( $key ) !== $before ) {
					self::warn( $job, $rebuild->drift_note( $item->plan_string( 'label' ) ?? $key ) );
				}
				$job->metrics['rebuild_on_save'] = $state;
			}
			if ( count( $page ) < self::PAGE ) {
				break;
			}
		}
		self::rebuilt( $job, $rebuild, $state );
		return true;
	}

	/**
	 * Fire the save events of a destination that takes several resources with one call.
	 *
	 * The group is saved with the job before it is sent, with each resource's
	 * fingerprint. A request that finds one its predecessor left asks the
	 * destination how far it came, and goes on after the last resource that
	 * ended. So only the resource that stopped a request counts as failed, the
	 * others of its group are neither repeated nor skipped. The first call of a
	 * job names one resource and tells whether the destination can take more.
	 *
	 * @param JobStore                   $jobs     Job store. The job is saved before each group.
	 * @param Job                        $job      Job.
	 * @param SyncContext                $context  Sites of the job.
	 * @param Contracts\RebuildsInGroups $rebuild  Save events of the destination.
	 * @param array<string, mixed>       $state    Position.
	 * @param callable|null              $more     Whether to go on, given the resources done in this request.
	 * @param float|null                 $deadline microtime(true) at which the request's budget ends; null for none.
	 * @param int                        $done     Resources fired in this request, counted up.
	 * @return bool Whether every resource is done.
	 */
	private static function rebuild_groups( JobStore $jobs, Job $job, SyncContext $context, Contracts\RebuildsInGroups $rebuild, array $state, ?callable $more, ?float $deadline, int &$done ): bool {
		while ( true ) {
			$settle = isset( $state['group'] );
			$page   = self::changed( $jobs, $job->id, $rebuild->types(), (int) $state['after'] );
			if ( ! $settle ) {
				$group = array();
				foreach ( $page as $item ) {
					$key = self::announced_key( $item );
					if ( null !== $key ) {
						$group[ $item->id ] = array(
							'type' => $item->type,
							'key'  => $key,
						);
					} elseif ( array() === $group ) {
						$state['after'] = $item->id;
					}
					if ( count( $group ) >= ( empty( $state['groups'] ) ? 1 : self::GROUP ) ) {
						break;
					}
				}
				if ( array() === $group ) {
					if ( count( $page ) < self::PAGE ) {
						break;
					}
					continue;
				}
				if ( $done > 0 && ( ( null !== $more && ! $more( $done ) ) || ! self::time_left( $deadline ) ) ) {
					$job->metrics['rebuild_on_save'] = $state;
					return false;
				}
				foreach ( $group as $id => $sent ) {
					$adapter                = $context->destination()->adapters()->get( $sent['type'] );
					$group[ $id ]['before'] = null === $adapter ? null : $adapter->fingerprint( $sent['key'] );
				}
				$state['group'] = array(
					'run'   => Uuid::v4(),
					'at'    => time(),
					'items' => $group,
				);

				$job->metrics['rebuild_on_save'] = $state;
				self::mark( $jobs, $job );
			}

			$run  = (string) ( $state['group']['run'] ?? '' );
			$sent = (array) ( $state['group']['items'] ?? array() );
			$keys = array_map( 'strval', array_column( $sent, 'key' ) );
			try {
				$answer = $settle ? $rebuild->settle_group( $run, $keys ) : $rebuild->rebuild_group( $run, $keys, $deadline );
			} catch ( RebuildUnavailable $e ) {
				unset( $state['group'] );
				$state['done']                   = true;
				$state['unavailable']            = true;
				$job->metrics['rebuild_on_save'] = $state;
				self::warn( $job, $rebuild->unavailable_note() );
				return true;
			} catch ( RebuildUnanswered $e ) {
				$tries = (int) ( $state['group']['tries'] ?? 0 ) + 1;
				if ( $tries < self::SETTLE_TRIES ) {
					$state['group']['tries']         = $tries;
					$job->metrics['rebuild_on_save'] = $state;
					return false;
				}
				// Nobody can say what became of the group: no resource is called rebuilt, and none is announced twice.
				$answer = array(
					'ended'  => count( $keys ),
					'failed' => array_fill_keys( $keys, $e->getMessage() ),
					'groups' => ! empty( $state['groups'] ),
				);
			}

			if ( $answer['ended'] < 1 && time() - (int) ( $state['group']['at'] ?? 0 ) < Contracts\RebuildsInGroups::KEPT ) {
				// The request that saved the group stopped before the destination began: send it as a new one.
				unset( $state['group'] );
				self::group_over( $jobs, $job, $rebuild, $state, $run );
				continue;
			}
			if ( $answer['ended'] < 1 ) {
				// So late the record may be gone though the group ran.
				$answer['ended']  = count( $keys );
				$answer['failed'] = array_fill_keys( $keys, 'The record of the save events is gone.' );
			}

			$labels = array();
			foreach ( $page as $item ) {
				$labels[ $item->id ] = $item->plan_string( 'label' );
			}
			foreach ( array_slice( $sent, 0, max( 1, $answer['ended'] ), true ) as $id => $one ) {
				$key            = (string) $one['key'];
				$state['after'] = (int) $id;
				++$state['posts'];
				++$done;
				if ( isset( $answer['failed'][ $key ] ) ) {
					self::failed( $job, $state, $key, $answer['failed'][ $key ] );
				}
				$adapter = $context->destination()->adapters()->get( (string) $one['type'] );
				if ( null !== $adapter && null !== $one['before'] && $adapter->fingerprint( $key ) !== $one['before'] ) {
					self::warn( $job, $rebuild->drift_note( $labels[ $id ] ?? $key ) );
				}
			}
			unset( $state['group'] );
			if ( ! $settle ) {
				$state['groups'] = $answer['groups'];
			}
			self::group_over( $jobs, $job, $rebuild, $state, $run );
		}
		self::rebuilt( $job, $rebuild, $state );
		return true;
	}

	/**
	 * Save the job past a group, and only then let the destination forget the group.
	 *
	 * @param JobStore                   $jobs    Job store.
	 * @param Job                        $job     Job.
	 * @param Contracts\RebuildsInGroups $rebuild Save events of the destination.
	 * @param array<string, mixed>       $state   Position after the group.
	 * @param string                     $run     ID of the group.
	 */
	private static function group_over( JobStore $jobs, Job $job, Contracts\RebuildsInGroups $rebuild, array $state, string $run ): void {
		$job->metrics['rebuild_on_save'] = $state;
		self::mark( $jobs, $job );
		$rebuild->forget_group( $run );
	}

	/**
	 * Local key of a changed item whose save events run, null for one that fires nothing.
	 *
	 * @param \StageBridge\Kernel\Jobs\JobItem $item Item.
	 */
	private static function announced_key( Jobs\JobItem $item ): ?string {
		$key = $item->result['local_key'] ?? null;
		$key = is_string( $key ) ? $key : $item->plan_string( 'destination_key' );
		return 'already_restored' === $item->plan_string( 'reason' ) || '' === $key ? null : $key;
	}

	/**
	 * Note that the save events of every resource ran.
	 *
	 * @param Job                      $job     Job.
	 * @param Contracts\RebuildsOnSave $rebuild Save events of the destination.
	 * @param array<string, mixed>     $state   Position.
	 */
	private static function rebuilt( Job $job, Contracts\RebuildsOnSave $rebuild, array $state ): void {
		$state['done']                   = true;
		$job->metrics['rebuild_on_save'] = $state;
		if ( $state['failed'] > 0 ) {
			self::warn( $job, $rebuild->note( (int) $state['failed'] ) );
		}
	}

	/**
	 * After a package install: ask staging, in its own request, whether the installed plugin or theme
	 * has the version the install left and runs without an error.
	 *
	 * Runs once, only for a destination that has a health check (an install into staging) and a job
	 * that names its package. A problem never fails the job, the files are in place: it adds one note
	 * and marks the job so its Undo is shown prominently. Nothing is undone automatically. A request
	 * that died while asking counts as not answered.
	 *
	 * @param JobStore    $jobs     Job store.
	 * @param Job         $job      Job. Metrics are updated, not saved.
	 * @param SyncContext $context  Sites of the job.
	 * @param float|null  $deadline microtime(true) at which the request's budget ends.
	 * @param int         $done     Units of work done in this request, raised by one when the check ran.
	 * @return bool False when this request has no time left for it.
	 */
	private static function package_health( JobStore $jobs, Job $job, SyncContext $context, ?float $deadline, int &$done ): bool {
		$health = $context->destination()->package_health();
		$kind   = (string) ( $job->scope['kind'] ?? '' );
		$slug   = (string) ( $job->scope['slug'] ?? '' );
		$state  = (array) ( $job->metrics['package_health'] ?? array() );
		if ( null === $health || '' === $kind || '' === $slug || ! empty( $state['done'] ) ) {
			return true;
		}
		if ( ! empty( $state['attempting'] ) ) {
			$result = array(
				'state'  => ChecksPackageHealth::STATE_UNKNOWN,
				'name'   => '',
				'reason' => __( 'the check was interrupted', 'stagebridge' ),
			);
		} else {
			if ( $done > 0 && ! self::time_left( $deadline ) ) {
				return false;
			}
			$job->metrics['package_health'] = array( 'attempting' => true );
			self::mark( $jobs, $job );
			$result = $health->check( $kind, $slug, (string) ( $job->scope['version'] ?? '' ), $deadline );
			++$done;
		}

		$name                           = '' === $result['name'] ? $slug : $result['name'];
		$job->metrics['package_health'] = array(
			'done'  => true,
			'state' => $result['state'],
		);
		if ( ChecksPackageHealth::STATE_OK === $result['state'] ) {
			return true;
		}
		$job->metrics['package_health']['reason'] = $result['reason'];

		$job->metrics['undo_prominent'] = true;
		if ( ChecksPackageHealth::STATE_ERROR === $result['state'] ) {
			/* translators: 1: plugin or theme name, 2: what is wrong. */
			self::warn( $job, sprintf( __( 'Installed, but staging reports an error: %1$s: %2$s. The files are in place. Undo puts the previous version back.', 'stagebridge' ), $name, rtrim( $result['reason'], '. ' ) ) );
		} else {
			/* translators: 1: plugin or theme name, 2: why staging could not be asked. */
			self::warn( $job, sprintf( __( 'Installed, but StageBridge could not check that %1$s runs on staging: %2$s. Open staging and look at it before you push it. Undo puts the previous version back.', 'stagebridge' ), $name, rtrim( $result['reason'], '. ' ) ) );
		}
		return true;
	}

	/**
	 * Count one resource whose save events failed, with a few diagnostics.
	 *
	 * @param Job                  $job     Job.
	 * @param array<string, mixed> $state   Position, changed in place.
	 * @param string               $key     Local key.
	 * @param string               $message Diagnostic.
	 */
	private static function failed( Job $job, array &$state, string $key, string $message ): void {
		$state['failed'] = (int) ( $state['failed'] ?? 0 ) + 1;
		$admin           = (array) ( $job->metrics['rebuild_on_save_failed_admin'] ?? array() );
		// A few diagnostics are enough; the count stays exact.
		if ( count( $admin ) < 10 ) {
			$admin[ $key ]                                = Jobs\FailureDetails::clean( $message );
			$job->metrics['rebuild_on_save_failed_admin'] = $admin;
		}
	}

	/**
	 * Add one note to the job.
	 *
	 * @param Job    $job  Job.
	 * @param string $note Translated note.
	 */
	private static function warn( Job $job, string $note ): void {
		$warnings                 = (array) ( $job->metrics['warnings'] ?? array() );
		$warnings[]               = $note;
		$job->metrics['warnings'] = $warnings;
	}

	/**
	 * One page of a job's committed creates, updates and merges of some types, in item order.
	 *
	 * @param JobStore $jobs   Job store.
	 * @param int      $job_id Job.
	 * @param string[] $types  Resource types.
	 * @param int      $after  Item ID to start after.
	 * @return list<\StageBridge\Kernel\Jobs\JobItem>
	 */
	public static function changed( JobStore $jobs, int $job_id, array $types, int $after ): array {
		return $jobs instanceof Contracts\PagesChangedItems
			? $jobs->changed_after( $job_id, $types, $after, self::PAGE )
			: self::changed_page( $jobs, $job_id, $types, $after );
	}

	/**
	 * One page of committed creates and updates from a store that cannot page them.
	 *
	 * @param JobStore $jobs   Job store.
	 * @param int      $job_id Job.
	 * @param string[] $types  Resource types.
	 * @param int      $after  Item ID to start after.
	 * @return list<\StageBridge\Kernel\Jobs\JobItem>
	 */
	private static function changed_page( JobStore $jobs, int $job_id, array $types, int $after ): array {
		if ( array() === $types ) {
			return array();
		}
		$page = array();
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $jobs, $job_id, array( ItemStatus::COMMITTED ), $types ) as $item ) {
			if ( $item->id > $after && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) ) {
				$page[] = $item;
			}
		}
		usort(
			$page,
			static function ( \StageBridge\Kernel\Jobs\JobItem $a, \StageBridge\Kernel\Jobs\JobItem $b ): int {
				return $a->id <=> $b->id;
			}
		);
		return array_slice( $page, 0, self::PAGE );
	}

	/**
	 * Finish Elementor caches only for an eligible destination with applied changes.
	 *
	 * @param JobStore    $jobs Job store.
	 * @param Job         $job Finished job.
	 * @param SyncContext $context Sites of the job.
	 */
	private static function finish( JobStore $jobs, Job $job, SyncContext $context ): void {
		if ( $context->destination()->finish_active() && ! isset( $job->metrics['elementor_css_finished'] ) && $jobs->has_applied( $job->id ) ) {
			// Present even when nothing was regenerated, so the finalizer knows the kernel already
			// cleared what this job changed and can leave everything else alone.
			$job->metrics['regenerated'] = $job->metrics['regenerated'] ?? array();
			$context->destination()->finish( $job );
		}
	}
}
