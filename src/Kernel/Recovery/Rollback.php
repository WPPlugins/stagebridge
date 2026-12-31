<?php
/**
 * Three way aware rollback of deployments.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Recovery;

use StageBridge\Kernel\PluginRequirements;
use StageBridge\Kernel\FieldSelection;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\IteratesItems;
use StageBridge\Kernel\Contracts\KeepsRemoved;
use StageBridge\Kernel\Contracts\PreservesRecoveryMaterial;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\RestoresRecoveryMaterial;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Executor;
use StageBridge\Kernel\FailedReads;
use StageBridge\Kernel\Fingerprint;
use StageBridge\Kernel\HeldPlaces;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\KeptLinks;
use StageBridge\Kernel\KeptRemoved;
use StageBridge\Kernel\LinkOnlyChange;
use StageBridge\Kernel\Jobs\Budget;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\RunnableItems;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Jobs\Progress;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Planner;
use StageBridge\Kernel\RecoveryMaterial;
use StageBridge\Kernel\Regeneration;
use StageBridge\Kernel\RemovedInJob;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\SyncContext;
use StageBridge\Kernel\UnreadBeforeWrite;
use StageBridge\Kernel\TakenAddress;
use StageBridge\Kernel\Uuid;
use StageBridge\WordPress\OlderForm;

defined( 'ABSPATH' ) || exit;

/**
 * Rolls chosen resources of one deployment back to its checkpoint
 * (sections 19.3 and 19.4).
 *
 * For every resource it compares the checkpoint (before the deployment),
 * the deployed state and the current state:
 *
 * - current equals deployed: nothing changed since, so the checkpoint is restored;
 * - current equals checkpoint: already rolled back, only the baseline is restored;
 * - the deployment deleted it and it exists again: resurrection conflict;
 * - anything else: rollback conflict. Newer work is never overwritten.
 *
 * A rollback is a job of its own, planned, reviewed, approved and run one
 * request at a time like a deployment. Every write keeps a copy of what it
 * replaces first, in the rollback's own private checkpoint. That copy is only
 * for the rollback's failure recovery and retries: a rollback is never
 * offered as Undo, and its items never reach CheckpointEntry. After a restore
 * the baseline goes back to what it was before the deployment, so the next
 * sync offers the rolled back change again, and the stored bucket summaries
 * of the type are reset so a stale summary can never hide that change.
 *
 * @phpstan-import-type Holder from TakenAddress
 */
final class Rollback {

	public const JOB_TYPE = 'rollback';

	/**
	 * Put the previous version back.
	 */
	public const RESTORE = 'restore';

	/**
	 * Bring back a resource the deployment deleted.
	 */
	public const RECREATE = 'recreate';

	/**
	 * Remove a resource the deployment created.
	 */
	public const REMOVE = 'remove';

	/**
	 * Reopen a conflict the deployment settled by keeping the destination.
	 * Only the baseline goes back: nothing is written on either site.
	 */
	public const REOPEN = 'reopen';

	/**
	 * Resolution: restore although the resource changed after the deployment.
	 * The current version is kept as a recovery copy first.
	 */
	public const RESTORE_ANYWAY = 'restore_anyway';

	/**
	 * Resolution: leave the resource as it is.
	 */
	public const SKIP = 'skip';

	public const RESOLUTIONS = array( self::RESTORE_ANYWAY, self::SKIP );

	/**
	 * Choices for a public page Undo makes again under a new number (ClosesToVisitors): publish it at once, or keep it
	 * private until a person looked at it, which is what happens when nobody chose.
	 */
	public const PUBLISH      = 'publish';
	public const KEEP_PRIVATE = 'keep_private';

	/** Plan key: Undo makes it again, or did so before, and would open it to visitors, so the review asks. */
	public const CLOSES = 'closes';

	/** Plan key: the person chose to publish it at once. */
	private const OPENS = 'opens';

	/** Item result key: it was made again as private. The fingerprint it then has. */
	private const CLOSED = 'closed';

	public const ERROR_CORRUPT = 'corrupt_checkpoint';

	/**
	 * Codes of a refused cancel: another request holds the lease of an undo in review, the undo was approved,
	 * or it has finished.
	 */
	public const CANCEL_BUSY     = 1;
	public const CANCEL_APPROVED = 2;
	public const CANCEL_FINISHED = 3;

	/**
	 * Job metric: the last item whose Undo mark was recorded again (refresh_undone()), -1 once all were.
	 */
	private const UNDONE_REFRESHED = 'undone_refreshed';

	/**
	 * Most marks recorded again from one read of their posts.
	 */
	private const UNDONE_GROUP = 100;

	/**
	 * Set on an item whose resource was deleted for good and made again, and on the job while one is not looked at yet.
	 */
	private const MADE_AGAIN = 'made_again';

	/**
	 * Item result keys of such an item whose row can hold fields StageBridge does not know (KeepsUnknownFields): how many
	 * its copy holds, -1 for a copy that never held them, whether something else is in them already, and failed attempts.
	 */
	private const FIELDS       = 'fields_back';
	private const FIELDS_TAKEN = 'fields_taken';
	private const FIELDS_TRIED = 'fields_tried';
	private const FIELDS_TRIES = 3;

	/**
	 * Item result key: what RestoresOwnState answered for it, set once the site's own values are back.
	 */
	private const OWN_STATE = 'own_back';

	/**
	 * Item result key: an attempt at them began, and what it stored may have been used up since.
	 */
	private const OWN_BEGUN = 'own_begun';

	/**
	 * Item result key: fingerprint of what an attempt left that stopped in the middle of its write (remember_half()).
	 */
	private const HALF = 'half_written';

	/**
	 * Item error: the record is back, something it needs is gone (MissesAfterUndo).
	 */
	public const ERROR_INCOMPLETE = 'restored_incomplete';

	/**
	 * Job metric: how many items ended so.
	 */
	public const INCOMPLETE = 'incomplete';

	/** Job metric: this Undo made something again that was gone for good. It stays, for the result (HistoryScreen). */
	public const RENEWED = 'renewed';

	/**
	 * Job metric: where planning stopped (Rollback::cursor()). Gone once the undo waits for review.
	 */
	private const PLAN_CURSOR = 'plan_cursor';

	/**
	 * Deployment items a planning request reads at a time.
	 */
	private const PLAN_PAGE = 200;

	/**
	 * Largest choice for one pass that planning reads by its resources only, instead of every deployment item.
	 */
	private const PLAN_FILTER = 500;

	/** Export field with the UUID of the row a resource is kept on, where it is no overlay (Elementor's DocumentAdapter). */
	private const ROW_FIELD = 'post';

	/**
	 * Job store.
	 *
	 * @var JobStore
	 */
	private $jobs;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Recovery copies.
	 *
	 * @var RecoveryStore
	 */
	private $recovery;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Runtime requirements, once per type in each request.
	 *
	 * @var PluginRequirements
	 */
	private $requirements;

	/**
	 * Types whose bucket summaries this request already reset.
	 *
	 * @var array<string, true>
	 */
	private $buckets_reset = array();

	/**
	 * What the undo being planned leaves with a product that stays, read from its scope once.
	 *
	 * @var array{job: int, uuids: array<string, true>}|null
	 */
	private $kept = null;

	/**
	 * New themes and plugins the site uses by now (KeptInUse), read once a request while an undo is planned.
	 *
	 * @var array{job: int, packages: array<string, true>}|null
	 */
	private $used = null;

	/**
	 * What on live uses a page or picture this undo would remove.
	 *
	 * @var UsedByNow
	 */
	private $uses;

	/**
	 * Resources of the undo being planned, by UUID.
	 *
	 * @var array<string, int>
	 */
	private $chosen = array();

	/**
	 * Items of the undo being planned that are not saved yet.
	 *
	 * @var PlannedItems
	 */
	private $held;

	/**
	 * Constructor.
	 *
	 * @param JobStore      $jobs     Job store.
	 * @param LeaseManager  $leases   Leases.
	 * @param RecoveryStore $recovery Recovery copies.
	 * @param Clock         $clock    Clock.
	 */
	public function __construct( JobStore $jobs, LeaseManager $leases, RecoveryStore $recovery, Clock $clock ) {
		$this->jobs         = $jobs;
		$this->leases       = $leases;
		$this->recovery     = $recovery;
		$this->clock        = $clock;
		$this->requirements = new PluginRequirements();
		$this->uses         = new UsedByNow( $jobs );
		$this->held         = new PlannedItems( $jobs );
	}

	/**
	 * What a deployment's checkpoint holds, in deployment order.
	 *
	 * @param Job $deployment Deployment job.
	 * @return list<CheckpointEntry>
	 */
	public function entries( Job $deployment ): array {
		$entries = array();
		// Read a page at a time where the store can: only the entries stay in memory, not every item twice.
		$items = $this->jobs instanceof IteratesItems ? $this->jobs->each_item( $deployment->id ) : $this->jobs->items( $deployment->id, array( ItemStatus::COMMITTED, ItemStatus::FAILED ) );
		foreach ( $items as $item ) {
			$entry = CheckpointEntry::of( $item );
			if ( null !== $entry ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * Plan a rollback of chosen resources and hold it for review.
	 *
	 * Idempotent: the same operation ID returns the same job.
	 *
	 * @param SyncContext $context      Sites of the deployment, in its direction.
	 * @param Job         $deployment   Finished deployment.
	 * @param string[]    $uuids        Resources to roll back.
	 * @param string      $operation_id Operation ID chosen by the caller.
	 * @param Budget|null $budget       Limits of this request. Once at least one new item was compared and the
	 *                                  budget is spent, the job stays in planning and the next call goes on.
	 *                                  Null plans every item in this call.
	 * @throws \InvalidArgumentException When a value is invalid or a resource is not in the checkpoint.
	 */
	public function plan( SyncContext $context, Job $deployment, array $uuids, string $operation_id, ?Budget $budget = null ): Job {
		try {
			return $this->plan_pages( $context, $deployment, $uuids, $operation_id, $budget );
		} finally {
			self::forget_baselines( $context );
		}
	}

	/**
	 * Plan a rollback a page of the deployment at a time (plan()).
	 *
	 * @param SyncContext $context      Sites of the deployment, in its direction.
	 * @param Job         $deployment   Finished deployment.
	 * @param string[]    $uuids        Resources to roll back.
	 * @param string      $operation_id Operation ID chosen by the caller.
	 * @param Budget|null $budget       Limits of this request.
	 * @throws \InvalidArgumentException When a value is invalid or a resource is not in the checkpoint.
	 */
	private function plan_pages( SyncContext $context, Job $deployment, array $uuids, string $operation_id, ?Budget $budget ): Job {
		// The request's clock starts here, before anything is read: a planning request is held to its budget as a whole.
		$started    = microtime( true );
		$this->used = null;
		$this->held = new PlannedItems( $this->jobs );
		$this->uses->forget(
			null === $budget ? null : static function () use ( $budget, $started ): bool {
				return $budget->is_exhausted( microtime( true ) - $started, 0 );
			},
			array( $this->held, 'save' )
		);
		$this->requirements->forget();
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new \InvalidArgumentException( 'Operation IDs must be UUIDs.' );
		}
		$existing = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( self::JOB_TYPE !== $existing->job_type || (int) ( $existing->scope['deployment'] ?? 0 ) !== $deployment->id ) {
				throw new \InvalidArgumentException( 'The operation ID belongs to another job.' );
			}
			if ( JobStatus::PLANNING !== $existing->status ) {
				return $existing;
			}
		}
		// A failed deployment's committed items keep their undo; the caller admits it only through its sealed checkpoint.
		if ( ! $deployment->is_finished() && JobStatus::FAILED !== $deployment->status ) {
			throw new \InvalidArgumentException( 'Only a finished deployment can be rolled back.' );
		}

		$job = $existing;
		if ( null === $job ) {
			// What the person chose, with what must go with it, is worked out once, when the undo is created.
			$job           = new Job( $operation_id, $deployment->pair_id, $deployment->direction, $this->now() );
			$job->job_type = self::JOB_TYPE;
			$job->phase    = 'plan';
			$brought       = array( 'packages' => array() );
			$choice        = $this->chosen( $context, $deployment, $uuids, $brought );
			$job->scope    = array(
				'deployment' => $deployment->id,
				'uuids'      => array_keys( $choice ),
				// The pass of each, in the same order: fixed now, so an adapter that comes or goes during a long
				// comparison cannot move an entry into a pass that is already done.
				'passes'     => implode( '', $choice ),
				// What stays with a product that stays (KeptByUndo), worked out before anything is removed.
				'kept'       => array_keys( array_intersect_key( KeptByUndo::of( $this->jobs, $context, $deployment ), $choice ) ),
			);
			if ( array() !== $brought['packages'] ) {
				// New themes and plugins, with their settings: whether the site uses one is asked when its files are planned.
				$job->scope[ KeptInUse::SCOPE ] = $brought;
			}
			$job = $this->jobs->create( $job );
		}
		// The scope holds the whole choice already: every later request reads it, not the deployment's items.
		$chosen = self::passes( $job );

		$this->chosen = $chosen;
		$total        = count( $chosen );

		// Restores in deployment order, overlays after their owners, those that depend on others last,
		// then removals of created resources in reverse order, and what describes others at the very end:
		// five passes over the deployment's items.
		// The cursor keeps the pass, the last deployment item handled and the last order number given, so
		// a later request reads on from there instead of reading every item again.
		$cursor   = self::cursor( $job );
		$planned  = isset( $job->metrics[ self::PLAN_CURSOR ] ) ? array_map( 'intval', (array) ( $job->metrics['planned'] ?? array() ) ) : array();
		$fresh    = 0;
		$read     = 0;
		$adapters = $context->destination()->adapters();
		for ( ; $cursor['pass'] < 5; $cursor = self::next_pass( $cursor ) ) {
			$in_pass = array();
			foreach ( $chosen as $uuid => $pass ) {
				if ( $pass < 0 || $pass === $cursor['pass'] ) {
					$in_pass[] = (string) $uuid;
				}
			}
			if ( array() === $in_pass ) {
				// Nothing chosen is planned in this pass: its items are not read at all.
				continue;
			}
			$backward = 3 === $cursor['pass'];
			$page     = array();
			// A short choice is read by its resources only, so undoing one post of a large pull reads one item a pass.
			$walk = $this->walk( $deployment->id, $cursor['seq'], $cursor['id'], $backward, count( $in_pass ) <= self::PLAN_FILTER ? $in_pass : array() );
			while ( true ) {
				if ( array() === $page ) {
					$this->held->save();
					if ( null !== $budget && ( $fresh > 0 || $read > 0 ) && $walk->valid() && $budget->is_exhausted( microtime( true ) - $started, $fresh ) ) {
						// Checked before every page, whatever its items are, and the place is kept: a request never
						// reads on past its budget, and the next one starts where it stopped.
						return $this->pause(
							$job,
							$cursor,
							$planned,
							array(
								'stage' => 'comparing',
								'done'  => $cursor['n'],
								'total' => $total,
							)
						);
					}
					// The next page of this pass, with what earlier requests already planned of it read in one query.
					$page = $this->next_page( $walk, $chosen, $cursor['pass'], $adapters, $job->id );
					if ( array() === $page ) {
						break;
					}
					$read += count( $page );
					self::warm( self::to_plan( $page ), $context );
					if ( $backward ) {
						$this->uses->read( $job, $context, self::to_plan( $page ) );
					}
				}
				$next   = array_shift( $page );
				$item   = $next['item'];
				$entry  = $next['entry'];
				$status = $next['status'];
				if ( null !== $entry ) {
					$seq = $cursor['n'] + 1;
					if ( null === $status && null !== $budget && $fresh > 0 && $budget->is_exhausted( microtime( true ) - $started, $fresh ) ) {
						// This request's share is done: the next request goes on from here.
						return $this->pause(
							$job,
							$cursor,
							$planned,
							array(
								'stage' => 'comparing',
								'done'  => $seq - 1,
								'total' => $total,
							)
						);
					}
					if ( null === $status ) {
						try {
							$planned_item = $this->in_rollback_mode(
								$context,
								$entry->type(),
								function () use ( $context, $deployment, $job, $entry, $seq ): JobItem {
									return $this->plan_in_form( $context, $deployment, $job, $entry, $seq );
								}
							);
						} catch ( IncompleteWork $e ) {
							$progress = $e->progress();
							if ( 'comparing' === $progress['stage'] ) {
								// The search for what live uses: it has no count of its own.
								$progress += array(
									'done'  => $seq - 1,
									'total' => $total,
								);
							}
							return $this->pause( $job, $cursor, $planned, $progress );
						}
						$status = $this->held->add( $planned_item );
						++$fresh;
					}
					$planned[ $status ] = ( $planned[ $status ] ?? 0 ) + 1;
					$cursor['n']        = $seq;
				}
				$cursor['seq'] = $item->seq;
				$cursor['id']  = $item->id;
			}
		}

		$this->held->save();
		unset( $job->metrics['planning'], $job->metrics[ self::PLAN_CURSOR ], $job->metrics[ UsedByNow::SEARCH ] );
		$job->metrics['planned'] = $planned;
		$job->status             = JobStatus::REVIEW;
		$job->phase              = 'review';
		if ( ! $this->jobs->save_if_status( $job, JobStatus::PLANNING ) ) {
			return $this->job( $job->id );
		}

		return $job;
	}

	/**
	 * The resources an undo rolls back: those chosen, every file of a plugin or theme one of them belongs to,
	 * and an overlay with its owner. Read in one pass over the deployment's items, which only keeps UUIDs.
	 *
	 * @param SyncContext $context    Sites of the deployment, in its direction.
	 * @param Job         $deployment Deployment.
	 * @param string[]    $uuids      Resources the person chose.
	 * @param array       $brought    Set to the new themes and plugins among them and the settings that came with those (KeptInUse).
	 * @phpstan-param array{packages: array<string, list<string>>, settings?: array<string, string>} $brought
	 * @return array<string, int> Planning pass by resource, in the order of the deployment.
	 * @throws \InvalidArgumentException When nothing or something not in the checkpoint was chosen.
	 */
	private function chosen( SyncContext $context, Job $deployment, array $uuids, array &$brought ): array {
		$chosen   = array_fill_keys( array_map( 'strval', $uuids ), true );
		$adapters = $context->destination()->adapters();
		$files    = $adapters->get( 'file' );
		$order    = array();
		$packages = array();
		$in       = array();
		$owners   = array();
		$removed  = array();
		$changed  = array();
		$settings = array();
		foreach ( $this->deployment_items( $deployment ) as $item ) {
			$entry = CheckpointEntry::of( $item );
			if ( null === $entry ) {
				continue;
			}
			$uuid           = $entry->uuid();
			$order[ $uuid ] = self::pass_of( $entry, $adapters );
			if ( null !== $entry->follows_owner() ) {
				$owners[ $uuid ] = $entry->follows_owner();
			}
			if ( self::REMOVE === $entry->action() && '' !== KeptInUse::setting_package( $item ) ) {
				$settings[ $uuid ] = KeptInUse::setting_package( $item );
			}
			if ( ! $files instanceof \StageBridge\Files\FileAdapter || 'file' !== $entry->type() || self::REOPEN === $entry->action() ) {
				continue;
			}
			$key  = $entry->destination_key();
			$path = null === $key ? null : $files->path_of( $key );
			if ( null === $path ) {
				continue;
			}
			$package = \StageBridge\Files\Packages::of( $path );
			if ( in_array( \StageBridge\Files\Packages::kind( $package ), array( 'plugin', 'theme' ), true ) ) {
				// Undo puts back a whole plugin or theme or none of it.
				$in[ $package ][] = $uuid;
				if ( self::REMOVE === $entry->action() ) {
					$removed[ $package ][] = $path;
				} else {
					$changed[ $package ] = true;
				}
				if ( isset( $chosen[ $uuid ] ) ) {
					$packages[ $package ] = true;
				}
			}
		}
		foreach ( array_keys( $packages ) as $package ) {
			foreach ( $in[ $package ] as $uuid ) {
				$chosen[ $uuid ] = true;
			}
		}
		// An overlay removed with its owner comes back only with its owner, and the owner brings it back.
		foreach ( $owners as $overlay => $owner ) {
			if ( isset( $chosen[ $overlay ] ) || isset( $chosen[ $owner ] ) ) {
				$chosen[ $overlay ] = true;
				$chosen[ $owner ]   = true;
			}
		}
		$out = array();
		foreach ( $order as $uuid => $pass ) {
			if ( isset( $chosen[ $uuid ] ) ) {
				$out[ (string) $uuid ] = $pass;
			}
		}
		if ( array() === $out || count( $out ) !== count( $chosen ) ) {
			throw new \InvalidArgumentException( 'Choose resources from the checkpoint of this deployment.' );
		}
		$new     = KeptInUse::brought( array_intersect_key( $removed, $packages ), $changed );
		$brought = array(
			'packages' => $new,
			'settings' => array_intersect_key( array_intersect( $settings, array_keys( $new ) ), $out ),
		);
		return $out;
	}

	/**
	 * Whether the undo leaves a resource because a product that stays uses it. An undo created before this was
	 * recorded keeps none.
	 *
	 * @param Job    $job  Undo job.
	 * @param string $uuid Resource.
	 */
	private function stays( Job $job, string $uuid ): bool {
		if ( null === $this->kept || $this->kept['job'] !== $job->id ) {
			$this->kept = array(
				'job'   => $job->id,
				'uuids' => array_fill_keys( array_map( 'strval', (array) ( $job->scope['kept'] ?? array() ) ), true ),
			);
		}
		return isset( $this->kept['uuids'][ $uuid ] );
	}

	/**
	 * The new theme or plugin a file or setting the deployment created belongs to, when the site uses it by now
	 * and this undo does not switch it back. Asked once a request: what a longer comparison finds different is
	 * settled for the whole package before its files are removed (PackageChanges).
	 *
	 * @param Job             $job     Undo job.
	 * @param CheckpointEntry $entry   Entry the undo would remove.
	 * @param string          $key     Local key.
	 * @param SyncContext     $context Context.
	 * @return string Package, empty when none.
	 */
	private function in_use( Job $job, CheckpointEntry $entry, string $key, SyncContext $context ): string {
		$brought = (array) ( $job->scope[ KeptInUse::SCOPE ] ?? array() );
		if ( empty( $brought['packages'] ) ) {
			return '';
		}
		$package = (string) ( $brought['settings'][ $entry->uuid() ] ?? '' );
		$files   = $context->destination()->adapters()->get( 'file' );
		if ( 'file' === $entry->type() && $files instanceof \StageBridge\Files\FileAdapter ) {
			$package = \StageBridge\Files\Packages::of( (string) $files->path_of( $key ) );
		}
		if ( ! isset( $brought['packages'][ $package ] ) ) {
			return '';
		}
		if ( null === $this->used || $this->used['job'] !== $job->id ) {
			// It reads the items of this undo that switch a theme or plugin back.
			$this->held->save();
			$this->used = array(
				'job'      => $job->id,
				'packages' => KeptInUse::used( (array) $brought['packages'], $context, $this->jobs, $this->recovery, $job ),
			);
		}
		return isset( $this->used['packages'][ $package ] ) ? $package : '';
	}

	/**
	 * Every item of a deployment in run order, a page at a time where the store can.
	 *
	 * @param Job $deployment Deployment.
	 * @return iterable<JobItem>
	 */
	private function deployment_items( Job $deployment ): iterable {
		return $this->jobs instanceof IteratesItems ? $this->jobs->each_item( $deployment->id ) : $this->jobs->items( $deployment->id, array( ItemStatus::COMMITTED, ItemStatus::FAILED ) );
	}

	/**
	 * The deployment's items from a position, forward in run order or backward by seq.
	 *
	 * @param int      $deployment_id Deployment.
	 * @param int      $seq           Seq of the last item handled.
	 * @param int      $id            ID of the last item handled.
	 * @param bool     $backward      Later items first.
	 * @param string[] $uuids         Only items of these resources, all when empty.
	 * @return \Iterator<int, JobItem>
	 */
	private function walk( int $deployment_id, int $seq, int $id, bool $backward, array $uuids = array() ): \Iterator {
		if ( $this->jobs instanceof IteratesItems ) {
			return $this->jobs->each_from( $deployment_id, $seq, $id, $backward, self::PLAN_PAGE, $uuids );
		}
		$only  = array_fill_keys( $uuids, true );
		$items = array();
		foreach ( $this->jobs->items( $deployment_id ) as $item ) {
			if ( array() !== $only && ! isset( $only[ $item->uuid ] ) ) {
				continue;
			}
			if ( $backward ? ( $item->seq < $seq || ( $item->seq === $seq && $item->id > $id ) ) : ( $item->seq > $seq || ( $item->seq === $seq && $item->id > $id ) ) ) {
				$items[] = $item;
			}
		}
		if ( $backward ) {
			usort(
				$items,
				static function ( JobItem $a, JobItem $b ): int {
					return array( $b->seq, $a->id ) <=> array( $a->seq, $b->id );
				}
			);
		}
		return new \ArrayIterator( $items );
	}

	/**
	 * Load what the comparison of a page reads, with a few queries for all of it. It decides nothing: each entry
	 * is compared as before, and compared again when it is undone.
	 *
	 * @param CheckpointEntry[] $entries Entries of the page that are not planned yet.
	 * @param SyncContext       $context Context.
	 */
	private static function warm( array $entries, SyncContext $context ): void {
		self::forget_baselines( $context );
		if ( count( $entries ) < 2 ) {
			return;
		}
		$baseline = $context->baseline();
		if ( $baseline instanceof \StageBridge\Kernel\Contracts\ReadsAhead ) {
			// For this page only: the next one is read when its turn comes.
			$baseline->read_ahead(
				array_map(
					static function ( CheckpointEntry $entry ): string {
						return $entry->uuid();
					},
					$entries
				)
			);
		}
		$identities = $context->destination()->identities();
		if ( $identities instanceof \StageBridge\Kernel\Contracts\PrimesIdentities ) {
			$uuids = array();
			foreach ( $entries as $entry ) {
				$uuids[] = $entry->uuid();
			}
			$identities->prime_keys( $uuids );
		}
		$keys = array();
		foreach ( $entries as $entry ) {
			$key = self::REOPEN === $entry->action() ? null : $entry->destination_key();
			if ( null !== $key ) {
				$keys[ $entry->type() ][] = $key;
			}
		}
		foreach ( $keys as $type => $of_type ) {
			$adapter = $context->destination()->adapters()->get( (string) $type );
			if ( $adapter instanceof \StageBridge\Kernel\Contracts\ReadsTogether ) {
				$adapter->warm( $of_type );
			}
		}
	}

	/**
	 * Read baselines from the database again.
	 *
	 * @param SyncContext $context Context.
	 */
	private static function forget_baselines( SyncContext $context ): void {
		$baseline = $context->baseline();
		if ( $baseline instanceof \StageBridge\Kernel\Contracts\ReadsAhead ) {
			$baseline->forget_read_ahead();
		}
	}

	/**
	 * Entries of a page that are not planned yet.
	 *
	 * @param array<int, array{item: JobItem, entry: CheckpointEntry|null, status: string|null}> $page Page.
	 * @return list<CheckpointEntry>
	 */
	private static function to_plan( array $page ): array {
		$entries = array();
		foreach ( $page as $row ) {
			if ( null !== $row['entry'] && null === $row['status'] ) {
				$entries[] = $row['entry'];
			}
		}
		return $entries;
	}

	/**
	 * The next deployment items of one planning pass, each with its checkpoint entry when it belongs to the
	 * pass and was chosen, and the status of its undo item when an earlier request planned it.
	 *
	 * @param \Iterator                                     $walk     Deployment items from the cursor.
	 * @phpstan-param \Iterator<int, JobItem>      $walk
	 * @param array<string, int>                            $chosen   Chosen resources with their pass, -1 when not stored.
	 * @param int                                           $pass     0 restores, 1 products and overlays, 2 resources restored last, 3 removals, 4 what describes others.
	 * @param \StageBridge\Kernel\Resources\AdapterRegistry $adapters Destination adapters.
	 * @param int                                           $job_id   Undo job.
	 * @return list<array{item: JobItem, entry: CheckpointEntry|null, status: string|null}>
	 */
	private function next_page( \Iterator $walk, array $chosen, int $pass, \StageBridge\Kernel\Resources\AdapterRegistry $adapters, int $job_id ): array {
		$page  = array();
		$uuids = array();
		$read  = 0;
		while ( $read < self::PLAN_PAGE && $walk->valid() ) {
			++$read;
			$item  = $walk->current();
			$entry = CheckpointEntry::of( $item );
			if ( null !== $entry && ( ! isset( $chosen[ $entry->uuid() ] ) || ( $chosen[ $entry->uuid() ] < 0 ? self::pass_of( $entry, $adapters ) : $chosen[ $entry->uuid() ] ) !== $pass ) ) {
				$entry = null;
			}
			if ( null !== $entry ) {
				$uuids[] = $entry->uuid();
			}
			$page[] = array(
				'item'   => $item,
				'entry'  => $entry,
				'status' => null,
			);
			$walk->next();
		}
		if ( array() === $uuids ) {
			return $page;
		}
		// Keep completed comparisons across requests, including a retry after an interrupted save.
		$known = $this->statuses( $job_id, $uuids );
		foreach ( $page as $index => $row ) {
			if ( null !== $row['entry'] ) {
				$page[ $index ]['status'] = $known[ $row['entry']->uuid() ] ?? null;
			}
		}
		return $page;
	}

	/**
	 * Status of the undo items already planned for some resources.
	 *
	 * @param int      $job_id Undo job.
	 * @param string[] $uuids  Resources.
	 * @return array<string, string>
	 */
	private function statuses( int $job_id, array $uuids ): array {
		if ( $this->jobs instanceof IteratesItems ) {
			return $this->jobs->statuses_of( $job_id, $uuids );
		}
		$out = array();
		foreach ( $uuids as $uuid ) {
			$found = $this->jobs->find_item( $job_id, $uuid );
			if ( null !== $found ) {
				$out[ $uuid ] = $found->status;
			}
		}
		return $out;
	}

	/**
	 * The chosen resources with the pass each was given when the undo was created. An undo created before
	 * passes were stored has -1 for each, and its passes are read from the adapters as before.
	 *
	 * @param Job $job Undo job.
	 * @return array<string, int>
	 */
	private static function passes( Job $job ): array {
		$uuids  = array_map( 'strval', (array) ( $job->scope['uuids'] ?? array() ) );
		$passes = (string) ( $job->scope['passes'] ?? '' );
		$fixed  = strlen( $passes ) === count( $uuids ) && 1 === preg_match( '/^[0-4]*$/', $passes );
		$out    = array();
		foreach ( $uuids as $index => $uuid ) {
			$out[ $uuid ] = $fixed ? (int) $passes[ $index ] : -1;
		}
		return $out;
	}

	/**
	 * Which planning pass an entry belongs to: 0 restores, 1 products, overlays and other data of a row after
	 * what they belong to or name, 2 resources that depend on others, 3 removals of created resources and what goes back to the
	 * trash, 4 what describes others (DescribesOthers).
	 *
	 * @param CheckpointEntry                               $entry    Entry.
	 * @param \StageBridge\Kernel\Resources\AdapterRegistry $adapters Destination adapters.
	 */
	private static function pass_of( CheckpointEntry $entry, \StageBridge\Kernel\Resources\AdapterRegistry $adapters ): int {
		if ( self::REMOVE === $entry->action() || $entry->removed() ) {
			// What goes back to the trash leaves the site too: WordPress clears a homepage setting with the page it names,
			// so everything that names it goes back first.
			return 3;
		}
		$adapter = $adapters->get( $entry->type() );
		if ( null !== $entry->deployed_fingerprint() && $adapter instanceof \StageBridge\Kernel\Contracts\DescribesOthers ) {
			// After everything it describes, which is still read as it was deployed until then.
			return 4;
		}
		if ( $adapter instanceof \StageBridge\Kernel\Contracts\RestoredLast ) {
			return 2;
		}
		if ( null !== $entry->follows_owner() || $adapter instanceof \StageBridge\Kernel\Contracts\OverlayAdapter ) {
			return 1;
		}
		if ( $adapter instanceof \StageBridge\Kernel\Contracts\ReconcilesRelationships ) {
			// A product names pictures and categories, and counts one that is gone as no longer named: they come back first.
			return 1;
		}
		if ( null !== \StageBridge\Kernel\IdSpaces::space( $entry->type() ) && ! \StageBridge\Kernel\IdSpaces::owns_rows( $entry->type() ) ) {
			// Data on another type's row, such as the Elementor design of a page: the row comes back first.
			return 1;
		}
		return 0;
	}

	/**
	 * Where planning stopped, or the start.
	 *
	 * @param Job $job Undo job.
	 * @return array{pass: int, seq: int, id: int, n: int}
	 */
	private static function cursor( Job $job ): array {
		$saved = $job->metrics[ self::PLAN_CURSOR ] ?? null;
		if ( ! is_array( $saved ) ) {
			return array(
				'pass' => 0,
				'seq'  => -1,
				'id'   => 0,
				'n'    => 0,
			);
		}
		return array(
			'pass' => max( 0, min( 5, (int) ( $saved['pass'] ?? 0 ) ) ),
			'seq'  => (int) ( $saved['seq'] ?? -1 ),
			'id'   => (int) ( $saved['id'] ?? 0 ),
			'n'    => max( 0, (int) ( $saved['n'] ?? 0 ) ),
		);
	}

	/**
	 * The start of the pass after the cursor's: forward from the first item, or backward from the last for removals.
	 *
	 * @param array{pass: int, seq: int, id: int, n: int} $cursor Cursor at the end of a pass.
	 * @return array{pass: int, seq: int, id: int, n: int}
	 */
	private static function next_pass( array $cursor ): array {
		$pass = $cursor['pass'] + 1;
		return array(
			'pass' => $pass,
			'seq'  => 3 === $pass ? PHP_INT_MAX : -1,
			'id'   => 0,
			'n'    => $cursor['n'],
		);
	}

	/**
	 * Keep where planning stopped and what it counted, so the next request goes on from there.
	 *
	 * @param Job                                         $job      Undo job.
	 * @param array{pass: int, seq: int, id: int, n: int} $cursor   Position after the last item handled.
	 * @param array<string, int>                          $planned  Counts by status so far.
	 * @param array<string, mixed>                        $planning What progress shows.
	 */
	private function pause( Job $job, array $cursor, array $planned, array $planning ): Job {
		// The place never counts an item that is not saved.
		$this->held->save();
		$job->metrics['planning']          = $planning;
		$job->metrics['planned']           = $planned;
		$job->metrics[ self::PLAN_CURSOR ] = $cursor;
		if ( ! $this->jobs->save_if_status( $job, JobStatus::PLANNING ) ) {
			return $this->job( $job->id );
		}
		return $job;
	}

	/**
	 * Resolve a rollback conflict before approval, or choose whether what is made again is published at once.
	 *
	 * @param int    $job_id     Rollback job ID.
	 * @param string $uuid       Resource UUID.
	 * @param string $resolution Restore anyway or skip, publish or keep private.
	 * @throws \LogicException When the job is no longer in review.
	 * @throws \InvalidArgumentException When the item is not a conflict or the resolution is unknown.
	 */
	public function resolve( int $job_id, string $uuid, string $resolution ): JobItem {
		$job = $this->job( $job_id );
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new \LogicException( 'Conflicts can only be resolved while the rollback is in review.' );
		}
		if ( in_array( $resolution, array( self::PUBLISH, self::KEEP_PRIVATE ), true ) ) {
			$item = $this->jobs->find_item( $job->id, $uuid );
			if ( null === $item || empty( $item->plan[ self::CLOSES ] ) ) {
				throw new \InvalidArgumentException( 'Only what is made again can be published or kept private.' );
			}
			$item->plan[ self::OPENS ] = self::PUBLISH === $resolution;
			$this->jobs->save_item( $item );
			return $item;
		}
		if ( ! in_array( $resolution, self::RESOLUTIONS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown resolution.' );
		}
		$item = $this->jobs->find_item( $job->id, $uuid );
		if ( null === $item || '' === $item->conflict_type ) {
			throw new \InvalidArgumentException( 'Only conflicts can be resolved.' );
		}

		$item->plan['resolution'] = $resolution;
		if ( self::RESTORE_ANYWAY === $resolution ) {
			$item->status         = ItemStatus::PENDING;
			$item->plan['forced'] = true;
		} else {
			$item->status         = ItemStatus::SKIPPED;
			$item->plan['forced'] = false;
		}
		$this->jobs->save_item( $item );
		return $item;
	}

	/**
	 * Approve a reviewed rollback so it can run.
	 *
	 * @param int $job_id Rollback job ID.
	 */
	public function approve( int $job_id ): Job {
		$job = $this->job( $job_id );
		if ( JobStatus::REVIEW === $job->status ) {
			$job->status = JobStatus::READY;
			$job->phase  = 'apply';
			if ( ! $this->jobs->save_if_status( $job, JobStatus::REVIEW ) ) {
				return $this->job( $job_id );
			}
		}
		return $job;
	}

	/**
	 * Cancel a rollback that has not been approved. Nothing was changed.
	 *
	 * When a person cancels an undo that is still comparing ($wait_for_lease false), it is cancelled without
	 * its lease, as SyncKernel::cancel() cancels a check: every planning request holds the lease for its whole
	 * budget and the browser sends the next one at once, and planning saves only while the undo is still in
	 * planning, so it stops by itself. An undo in review always waits for the lease, so a planning request
	 * that is just finishing is not overtaken.
	 *
	 * What StageBridge cancels by itself waits for the lease in planning too: clean up of expired undos
	 * removes the kept copies next, and a change that starts must not run beside a comparison.
	 *
	 * @param int    $job_id         Rollback job ID.
	 * @param string $reason         Optional translated cancellation reason.
	 * @param bool   $wait_for_lease Whether an undo in planning also waits for the lease. False only for a person's cancel.
	 * @throws \LogicException When approved or finished already (CANCEL_APPROVED, CANCEL_FINISHED), or another
	 *                         request holds the lease (CANCEL_BUSY).
	 */
	public function cancel( int $job_id, string $reason = '', bool $wait_for_lease = true ): Job {
		for ( $attempt = 0; ! $wait_for_lease && $attempt < 2; $attempt++ ) {
			$job = $this->job( $job_id );
			if ( JobStatus::PLANNING !== $job->status ) {
				break;
			}
			$cancelled = $this->cancelled( $job, $reason );
			if ( null !== $cancelled ) {
				return $cancelled;
			}
			// Planning finished in between: the undo waits for review now.
		}
		$job = $this->job( $job_id );
		if ( JobStatus::CANCELLED === $job->status ) {
			return $job;
		}
		if ( JobStatus::PLANNING !== $job->status && JobStatus::REVIEW !== $job->status ) {
			self::refuse_cancel( $job );
		}
		$lease = 'job:' . $job_id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, \StageBridge\Kernel\SyncKernel::JOB_LEASE_TTL, $job_id ) ) {
			throw new \LogicException( 'Another request is running this rollback.', self::CANCEL_BUSY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		try {
			$job = $this->job( $job_id );
			if ( JobStatus::CANCELLED === $job->status ) {
				return $job;
			}
			if ( JobStatus::PLANNING !== $job->status && JobStatus::REVIEW !== $job->status ) {
				self::refuse_cancel( $job );
			}
			$cancelled = $this->cancelled( $job, $reason );
			if ( null !== $cancelled ) {
				return $cancelled;
			}
			// Approved or cancelled by another request in between.
			$job = $this->job( $job_id );
			if ( JobStatus::CANCELLED !== $job->status ) {
				self::refuse_cancel( $job );
			}
			return $job;
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Mark an undo cancelled if its status is still the one read.
	 *
	 * @param Job    $job    Undo in planning or review.
	 * @param string $reason Cancellation reason.
	 * @return Job|null The cancelled undo, or null when its status moved first.
	 */
	private function cancelled( Job $job, string $reason ): ?Job {
		$status           = $job->status;
		$job->status      = JobStatus::CANCELLED;
		$job->phase       = 'done';
		$job->finished_at = $this->now();
		$job->error       = $reason;
		return $this->jobs->save_if_status( $job, $status ) ? $job : null;
	}

	/**
	 * Refuse to cancel an undo that was approved or has finished.
	 *
	 * @param Job $job Undo.
	 * @throws \LogicException Always.
	 */
	private static function refuse_cancel( Job $job ): void {
		if ( JobStatus::READY === $job->status || JobStatus::RUNNING === $job->status ) {
			throw new \LogicException( 'An approved rollback cannot be cancelled.', self::CANCEL_APPROVED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		throw new \LogicException( 'A finished rollback cannot be cancelled.', self::CANCEL_FINISHED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
	}

	/**
	 * One request's worth of rollback.
	 *
	 * @param int         $job_id  Rollback job ID.
	 * @param SyncContext $context Sites of the deployment, in its direction.
	 * @param string      $owner   Coordinator token.
	 * @param Budget      $budget  Limits for this request.
	 * @throws \Exception When a save or a step fails; the lease is freed first.
	 */
	public function step( int $job_id, SyncContext $context, string $owner, Budget $budget ): Progress {
		$this->requirements->forget();
		$began = $this->clock->now();
		$this->uses->forget(
			function () use ( $budget, $began ): bool {
				return $budget->is_exhausted( $this->clock->now() - $began, 0 );
			}
		);
		$job = $this->job( $job_id );
		if ( JobStatus::READY !== $job->status && JobStatus::RUNNING !== $job->status ) {
			return new Progress( $job->id, $job->status, 0, $this->jobs->count_items( $job->id ) );
		}

		$lease = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, \StageBridge\Kernel\SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return new Progress( $job->id, $job->status, 0, $this->jobs->count_items( $job->id ), true );
		}

		$processed = 0;
		$switch    = null;
		try {
			$started             = $this->clock->now();
			$this->buckets_reset = array();
			if ( JobStatus::READY === $job->status ) {
				$job->status     = JobStatus::RUNNING;
				$job->started_at = (int) $started;
				$this->jobs->save( $job );
			}

			$files         = $context->destination()->adapters()->get( 'file' );
			$package_phase = 'done';
			if ( $files instanceof \StageBridge\Files\FileAdapter ) {
				$packages      = $files->package_changes();
				$package_phase = $packages->prepare( $job, $this->jobs, $this->recovery, $context );
				if ( 'ready' === $package_phase ) {
					$switch = $packages;
				}
			}

			$runnable = new RunnableItems( $this->jobs, $job->id );
			while ( 'done' === $package_phase && ( 0 === $processed || ! $budget->is_exhausted( $this->clock->now() - $started, $processed ) ) ) {
				$item = $runnable->next();
				$next = null === $item ? array() : array( $item );
				if ( array() === $next ) {
					if ( $processed > 0 || null === RunnableItems::at_end( $this->jobs, $job->id ) ) {
						// Never on to the end because the database did not list the items that are left.
						break;
					}
					$more = function ( int $done ) use ( $budget, $started ): bool {
						return ! $budget->is_exhausted( $this->clock->now() - $started, $done );
					};
					if ( ! $this->refresh_undone( $job, $context, $more ) ) {
						// More marks to record again; the next request goes on.
						break;
					}
					if ( ! $this->check_made_again( $job, $context, $more ) ) {
						break;
					}
					if ( \StageBridge\Kernel\SyncKernel::PHASE_SEAL !== $job->phase ) {
						// The page check gets what is left of this request's seconds as a wall clock deadline.
						$deadline = microtime( true ) + max( 0.0, $budget->seconds() - ( $this->clock->now() - $started ) );
						if ( ! Regeneration::run( $this->jobs, $job, $context, $more, $deadline ) ) {
							// Plugins are still rebuilding generated files; the next request goes on.
							break;
						}
					}
					if ( $this->recovery instanceof \StageBridge\Kernel\Contracts\SealsRecovery && ! $this->recovery->seal_recovery( $job ) ) {
						// Its private failure recovery material is still being finished.
						$job->phase = \StageBridge\Kernel\SyncKernel::PHASE_SEAL;
						break;
					}
					$end = RunnableItems::at_end( $this->jobs, $job->id );
					if ( null === $end ) {
						break;
					}
					$counts                = $end['items'];
					$open                  = ( $counts[ ItemStatus::CONFLICT ] ?? 0 ) + ( $counts[ ItemStatus::FAILED ] ?? 0 );
					$job->status           = $open > 0 ? JobStatus::PARTIAL : JobStatus::COMPLETED;
					$job->phase            = 'done';
					$job->finished_at      = $this->now();
					$job->metrics['items'] = $counts;
					// Resolved items run later finish with their own pass of refresh_undone().
					unset( $job->metrics[ self::UNDONE_REFRESHED ], $job->metrics[ UsedByNow::SEARCH ] );
					break;
				}

				$item    = $next[0];
				$before  = clone $item;
				$outcome = \StageBridge\Kernel\ItemAtWork::during(
					function ( \Exception $why ) use ( $item, $before, $context, $owner, $lease ): void {
						$this->stopped( $item, $before, $context, $why );
						$this->leases->release( Executor::lease_key( $context->pair_id(), $item->uuid ), $owner );
						$this->leases->release( $lease, $owner );
					},
					function () use ( $job, $item, $context, $owner ): string {
						return $this->execute( $job, $item, $context, $owner );
					}
				);
				if ( Executor::BUSY === $outcome ) {
					break;
				}
				++$processed;
				$job->cursor = array( 'seq' => $next[0]->seq );
				if ( Executor::PAUSED === $outcome ) {
					// How far it got, also for an item still pending whose late change check hashes a large file:
					// each chunk moves the job, so a background run of it is progress (JobStepper::signature()).
					$job->cursor['progress'] = $next[0]->result['progress'] ?? null;
					break;
				}
			}

			$this->jobs->save( $job );
		} catch ( \Exception $e ) {
			// Freed when a save or a step fails, so the next request is not locked out until the lease expires.
			// A request that dies (an \Error, a fatal or a timeout) keeps it until it expires.
			$this->leases->release( $lease, $owner );
			throw $e;
		}
		$progress = new Progress( $job->id, $job->status, $processed, $this->jobs->count_items( $job->id ), false, null !== $switch );
		try {
			if ( null !== $switch ) {
				$switch->switch_packages();
			}
		} finally {
			$this->leases->release( $lease, $owner );
		}
		return $progress;
	}

	/**
	 * Run work with the destination adapter in rollback mode when it has one (KeepsSettingsPerSite),
	 * so an undo can still put back a value that is now kept on each site.
	 *
	 * @template T
	 * @param SyncContext   $context Context.
	 * @param string        $type    Resource type.
	 * @param callable(): T $work  Work.
	 * @return T
	 */
	private function in_rollback_mode( SyncContext $context, string $type, callable $work ) {
		$adapter = $context->destination()->adapters()->get( $type );
		if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\KeepsSettingsPerSite ) {
			return $work();
		}
		$adapter->rollback_mode( true );
		try {
			return $work();
		} finally {
			$adapter->rollback_mode( false );
		}
	}

	/**
	 * Leave an item alone while its plugin is off (KeptByUndo).
	 *
	 * @param JobItem                                       $item    Item.
	 * @param \StageBridge\Kernel\Contracts\ResourceAdapter $adapter Adapter.
	 * @param string|null                                   $key     Local key.
	 * @return bool Whether it was left.
	 */
	private function plugin_off( JobItem $item, \StageBridge\Kernel\Contracts\ResourceAdapter $adapter, ?string $key ): bool {
		$off = null === $key ? null : KeptByUndo::plugin_off( $adapter, $key );
		if ( null !== $off ) {
			PluginRequirements::block( $item, $off );
			$this->save_ended( $item );
		}
		return null !== $off;
	}

	/**
	 * Fingerprint of a resource here, or null when it is absent. Where the deployment removed it, a setting
	 * holding only its empty value (ComparesEmptyAlike), such as a theme's settings that kept only what each
	 * site keeps when a pull removed the rest, is absent: empty and missing are one value.
	 *
	 * @param \StageBridge\Kernel\Contracts\ResourceAdapter $adapter Adapter.
	 * @param string                                        $key     Local key.
	 * @param bool                                          $removed Whether the deployment removed it.
	 */
	public static function present( \StageBridge\Kernel\Contracts\ResourceAdapter $adapter, string $key, bool $removed ): ?string {
		$fingerprint = $adapter->fingerprint( $key );
		if ( $removed && null !== $fingerprint && $adapter instanceof \StageBridge\Kernel\Contracts\ComparesEmptyAlike && in_array( $fingerprint, $adapter->empty_fingerprints_of( $key ), true ) ) {
			return null;
		}
		return $fingerprint;
	}

	/**
	 * Whether Undo can neither read nor write a resource any more (LosesOwners), so it leaves it
	 * as it is and says so. One the push or pull created that is gone by now needs nothing.
	 *
	 * @param \StageBridge\Kernel\Contracts\ResourceAdapter $adapter    Adapter.
	 * @param string|null                                   $key        Local key.
	 * @param string|null                                   $checkpoint Fingerprint before the push or pull, null when it did not exist.
	 */
	public static function unowned( \StageBridge\Kernel\Contracts\ResourceAdapter $adapter, ?string $key, ?string $checkpoint ): bool {
		return null !== $key && $adapter instanceof \StageBridge\Kernel\Contracts\LosesOwners && $adapter->lost_owner( $key, null !== $checkpoint );
	}

	/**
	 * What a person reads about such a resource.
	 */
	public static function unowned_note(): string {
		return __( 'Cannot be undone: StageBridge can no longer tell which plugin this setting belongs to. It stays as the push or pull left it.', 'stagebridge' );
	}

	/**
	 * Plan one resource. One that no longer reads as it was deployed may have been deployed by an earlier
	 * version, whose fingerprints are of an older form of the content (OlderForm): it is read in that form too,
	 * and when that settles it, undone in that form.
	 *
	 * @param SyncContext     $context    Context.
	 * @param Job             $deployment Deployment.
	 * @param Job             $job        Rollback job.
	 * @param CheckpointEntry $entry      Checkpoint entry.
	 * @param int             $seq        Order.
	 */
	private function plan_in_form( SyncContext $context, Job $deployment, Job $job, CheckpointEntry $entry, int $seq ): JobItem {
		$item = $this->plan_item( $context, $deployment, $job, $entry, $seq );
		if ( ItemStatus::CONFLICT !== $item->status || ConflictType::CHANGED_AFTER_DEPLOYMENT !== $item->conflict_type || null === $item->plan_string( 'current_fingerprint' ) ) {
			return $item;
		}
		$older = OlderForm::run(
			function () use ( $context, $deployment, $job, $entry, $seq ): JobItem {
				return $this->plan_item( $context, $deployment, $job, $entry, $seq );
			}
		);
		if ( ItemStatus::CONFLICT === $older->status ) {
			return $item;
		}
		$older->plan['older_form'] = true;
		return $older;
	}

	/**
	 * Whether a resource holds what the checkpoint of an earlier version holds, read in that version's form.
	 *
	 * @param \StageBridge\Kernel\Contracts\ResourceAdapter $adapter Adapter.
	 * @param string                                        $key     Local key.
	 * @param string[]|null                                 $fields  Selected fields, null for the whole resource.
	 * @param string|null                                   $target  Fingerprint of the checkpoint.
	 */
	private static function restored_in_older_form( \StageBridge\Kernel\Contracts\ResourceAdapter $adapter, string $key, ?array $fields, ?string $target ): bool {
		return null !== $target && OlderForm::run(
			static function () use ( $adapter, $key, $fields ): ?string {
				return null === $fields ? $adapter->fingerprint( $key ) : Fingerprint::of( FieldSelection::values( $adapter->export( $key ), $fields ) );
			}
		) === $target;
	}

	/**
	 * Compare checkpoint, deployed and current state of one resource.
	 *
	 * @param SyncContext     $context    Context.
	 * @param Job             $deployment Deployment.
	 * @param Job             $job        Rollback job.
	 * @param CheckpointEntry $entry      Checkpoint entry.
	 * @param int             $seq        Order.
	 */
	private function plan_item( SyncContext $context, Job $deployment, Job $job, CheckpointEntry $entry, int $seq ): JobItem {
		if ( self::REOPEN === $entry->action() ) {
			return $this->plan_reopen( $context, $deployment, $job, $entry, $seq );
		}
		$key     = self::current_key( $context, $entry );
		$current = null === $key ? null : self::present( $context->destination()->adapter( $entry->type() ), $key, null === $entry->deployed_fingerprint() );
		if ( null !== $key && null === $current && self::row_gone( $context, $entry->type(), $key ) ) {
			// An earlier Undo made the page again under another number: compared there, so that newer work is asked about now.
			$row = $this->row_made_again( $entry->type(), $entry->uuid(), $entry->recovery_ref(), $context->destination()->adapter( $entry->type() ), $key, $context );
			if ( null !== $row ) {
				$key     = $row;
				$current = self::kept_on( $context->destination()->adapter( $entry->type() ), $key );
			}
		} elseif ( null !== $current && self::RECREATE === $entry->action() && $key !== $entry->destination_key() && $current !== $entry->checkpoint_fingerprint() ) {
			// A check found it under the new number since.
			$current = self::kept_on( $context->destination()->adapter( $entry->type() ), (string) $key );
		}
		$bare    = null !== $key && null === $current && $key !== $entry->destination_key();
		$trashed = false;
		if ( $entry->removed() && null !== $key && null === $current ) {
			// Written onto what the destination kept in its trash, and in the trash again: compared as the trash holds it (O20-1).
			$current = KeptRemoved::fingerprint_at( $context->destination()->adapter( $entry->type() ), $key );
			$trashed = null !== $current;
		}
		$fields = self::REMOVE === $entry->action() ? null : $entry->selected_fields();
		if ( null !== $fields && null !== $key && null !== $current ) {
			$current = Fingerprint::of( FieldSelection::values( $context->destination()->adapter( $entry->type() )->export( $key ), $fields ) );
		}
		$checkpoint          = $entry->checkpoint_fingerprint();
		$deployed            = $entry->deployed_fingerprint();
		$original_checkpoint = $checkpoint;
		if ( $entry->removed() && null === $current ) {
			// Deleted for good since the deployment: nothing is left to put back in the trash, as before O20-1.
			$checkpoint = null;
		}
		$adapter = $context->destination()->adapter( $entry->type() );
		// Legacy normalisation authenticates whole payloads; selected checkpoints use their field mask.
		if ( null === $fields && $adapter instanceof \StageBridge\Kernel\Contracts\LegacyPayload ) {
			if ( null !== $checkpoint ) {
				$copy  = $this->recovery->load( (string) $entry->recovery_ref() );
				$plain = $copy['payload'];
				unset( $plain[ Executor::RECOVERY_MATERIAL ] );
				if ( $entry->removed() ) {
					$plain = KeptRemoved::comparable( $plain );
				}
				if ( $copy['uuid'] === $entry->uuid() && Fingerprint::of( $plain ) === $checkpoint ) {
					if ( null !== $key && null !== $current && ! $trashed ) {
						$legacy_current = $adapter->restore_legacy_fields( $adapter->export( $key ), $plain );
						if ( Fingerprint::of( $legacy_current ) === $deployed ) {
							$deployed = $current;
						}
					}
					// Authenticate the original copy before excluding the option mirrors.
					$plain      = $adapter->portable_payload( $plain );
					$checkpoint = Fingerprint::of( $plain );
				}
			}
			if ( null !== $key && null !== $current && ! $trashed && Fingerprint::of( $adapter->legacy_payload( $key ) ) === $deployed ) {
				$deployed = $current;
			}
		}

		// Selected field checkpoints recorded in an older export form: compare in today's form. Only an
		// entry still as deployed in the older form is one; the copy is read then, and never for an
		// entry recorded in today's form (efficiency rule), which restore() reads when it runs.
		// Limit: an older entry whose field a person later changed between two forms of "no setting"
		// (for example Astra's "default" stored as "") no longer matches, and is asked about.
		$legacy = null;
		if ( null !== $fields && $adapter instanceof \StageBridge\Kernel\Contracts\LegacySelectedFields && null !== $key && null !== $current
			&& null !== $deployed && $current !== $deployed && $current !== $checkpoint ) {
			$legacy = Fingerprint::of( FieldSelection::values( $adapter->legacy_export( $key ), $fields ) );
			if ( $legacy === $checkpoint ) {
				// Already put back as it was, stored the older way.
				$checkpoint = $current;
			}
		}
		if ( null !== $legacy && $legacy === $deployed ) {
			$deployed = $current;
			if ( null !== $checkpoint && $current !== $checkpoint && null !== $entry->recovery_ref() ) {
				$copy  = $this->recovery->load( (string) $entry->recovery_ref() );
				$plain = $copy['payload'];
				unset( $plain[ Executor::RECOVERY_MATERIAL ] );
				// Authenticate the copy against the recorded checkpoint before converting it.
				if ( $copy['uuid'] === $entry->uuid() && Fingerprint::of( FieldSelection::values( $plain, $fields ) ) === $checkpoint ) {
					$checkpoint = Fingerprint::of( FieldSelection::values( $adapter->current_form( $plain ), $fields ) );
				}
			}
		}

		$baseline = $context->baseline()->get( $entry->uuid() );
		// A deployment that committed no baseline (a package install) has nothing to keep apart.
		$ours = ! $context->advances_baseline() || ( null !== $baseline && $baseline->job_id() === $deployment->id );
		if ( $ours && null !== $key && null !== $current && ! $trashed && null === $fields && $current !== $deployed && $current !== $checkpoint
			&& KeptLinks::as_deployed( $baseline, $context->destination()->name(), $adapter, $key, $deployed ) ) {
			// Relinked here only by StageBridge keeping a group together (KeptLinks): still as deployed.
			$deployed = $current;
		}
		$unlinked = null === $key || null === $current || null !== $fields || $trashed ? null : LinkOnlyChange::of_resource( $adapter, $key );
		$members  = null === $unlinked ? null : LinkOnlyChange::members( $adapter, $key );
		if ( $ours && null !== $unlinked && null !== $baseline && ! $baseline->is_tombstoned() && $current !== $deployed && $current !== $checkpoint
			&& $deployed === $baseline->fingerprint() && array() !== $baseline->fields() && LinkOnlyChange::only_link( LinkOnlyChange::of_fields( $adapter, $baseline->fields() ), $unlinked )
			&& LinkOnlyChange::same_members( $entry->deployed_members(), $members, $this->moved_by( $deployment->id, $entry->type(), $key, $context ) ) ) {
			// Only its link moved, because another member was written, undone or removed since, in the group as deployed
			// but for members the deployment itself removed or wrote after it (LinkOnlyChange): still as deployed. A person
			// who relinked it changed it.
			$deployed = $current;
		}
		if ( $ours && null !== $key && null !== $current && ! $trashed && null === $fields && $current !== $deployed && $current !== $checkpoint && HeldPlaces::has( $adapter )
			&& null !== HeldPlaces::whole( $this->jobs, $deployment->id, $entry->type(), $entry->uuid(), $adapter, $adapter->export( $key ), $deployed ) ) {
			// Only a place a later item of the deployment took from it is gone.
			$deployed = $current;
		}

		// Made again under a new number by an Undo before this one, private and untouched since: it is back already, and
		// what is kept on it, such as its SEO texts, may follow. A person publishes it.
		$private  = ! $ours && null !== $checkpoint && null !== $key && null !== $current && ! $trashed && null === $fields && $current !== $checkpoint
			&& $key !== $entry->destination_key() && $current === $this->closed_fingerprint( $entry, $adapter );
		$status   = ItemStatus::PENDING;
		$conflict = '';
		if ( $private ) {
			$status = ItemStatus::SKIPPED;
		} elseif ( $current === $checkpoint ) {
			// Already back to the checkpoint. Restoring the baseline is all that is left, if it is still ours.
			if ( ! $ours ) {
				$status = ItemStatus::SKIPPED;
			}
		} elseif ( $current === $deployed && $ours ) {
			$status = ItemStatus::PENDING;
		} elseif ( null === $deployed && null !== $current && $entry->removed_it() ) {
			$conflict = ConflictType::RESURRECTION;
		} else {
			$conflict = ConflictType::CHANGED_AFTER_DEPLOYMENT;
		}
		if ( $this->taken( $context, $entry->type(), $key, $entry->uuid() ) ) {
			// The resource came back here under another identity, for example restored from the trash.
			$conflict = ConflictType::RESURRECTION;
		}
		if ( '' !== $conflict ) {
			$status = ItemStatus::CONFLICT;
		}
		// Undo of a resource the deployment created removes it. Comments people left on it here since are this
		// site's own and go with it once the trash is emptied, so Undo asks first, as a pull does before such a
		// removal (Daniel, 2026-12-21). Recorded on every such removal, so one that arrives after the review stops it.
		$comments       = null;
		$comments_alone = false;
		if ( self::REMOVE === $entry->action() && null !== $key && null !== $current && ! $trashed && $adapter instanceof \StageBridge\Kernel\Contracts\HoldsVisitorComments ) {
			$comments = $adapter->visitor_comments( $key );
			if ( $comments['count'] > 0 && '' === $conflict && ItemStatus::PENDING === $status ) {
				$conflict       = ConflictType::CHANGED_AFTER_DEPLOYMENT;
				$status         = ItemStatus::CONFLICT;
				$comments_alone = true;
			}
		}

		$item = new JobItem(
			$job->id,
			Uuid::derive( $job->operation_id, 'rollback:' . $entry->uuid() ),
			$entry->uuid(),
			$entry->type(),
			self::action_of( $entry ),
			$status,
			$seq,
			array(
				'rollback'               => $entry->action(),
				'destination_key'        => $key,
				'original_checkpoint'    => $original_checkpoint,
				'checkpoint_fingerprint' => $checkpoint,
				'deployed_fingerprint'   => $deployed,
				'current_fingerprint'    => $current,
				'checkpoint_ref'         => $entry->recovery_ref(),
				'previous_baseline'      => $entry->previous_baseline(),
				'deployment_item'        => $entry->operation_id(),
				'label'                  => $entry->label(),
				'reason'                 => ItemStatus::SKIPPED === $status ? 'already_restored' : '',
			)
		);
		$off  = null === $key || null !== $current ? null : KeptByUndo::plugin_off( $adapter, $key );
		if ( null !== $off ) {
			PluginRequirements::block( $item, $off );
			return $item;
		}
		if ( 'plugin_setting' === $entry->type() && $entry->setting_label_plain() ) {
			$item->plan['setting_label_plain'] = true;
		}
		if ( null !== $unlinked ) {
			// Another member undone before it in this job may move its link (LinkOnlyChange).
			$item->plan['current_unlinked'] = $unlinked;
			$item->plan['current_members']  = $members;
		}
		if ( $entry->link_moved() ) {
			$item->plan['link_moved'] = true;
		}
		if ( array() !== $entry->unread_links() ) {
			$item->plan[ CheckpointEntry::UNREAD_LINKS ] = $entry->unread_links();
		}
		if ( null !== $checkpoint && null === $current && null === $fields && self::made_anew( $adapter, $key ) ) {
			$item->plan[ CheckpointEntry::MAKES_AGAIN ] = true;
			if ( $this->would_open( $entry, $adapter ) ) {
				$item->plan[ self::CLOSES ] = true;
			}
			if ( null === $entry->kept_fields() ) {
				// Said before the person starts: this copy cannot bring them back. One of an update never holds them, and
				// then it was a person who deleted the resource with them since.
				$item->plan[ CheckpointEntry::FIELDS_UNKNOWN ] = self::RECREATE === $entry->action() ? CheckpointEntry::FIELDS_OLDER_COPY : CheckpointEntry::FIELDS_DELETED;
			}
		}
		if ( null !== $checkpoint && null !== $key && null !== $current && ! $trashed && null === $fields && $key !== $entry->destination_key()
			&& $adapter instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors && null === $adapter->closed_form( $adapter->export( $key ) ) && $this->would_open( $entry, $adapter ) ) {
			// Made again under a new number before, and closed as it is: an Undo anyway does not open it without a word.
			$item->plan[ self::CLOSES ] = true;
		}
		if ( $entry->made_folders() > 0 ) {
			$item->plan[ CheckpointEntry::MADE_FOLDERS ] = $entry->made_folders();
		}
		if ( null !== $comments ) {
			$item->plan['visitor_comments'] = $comments['count'];
			$item->plan['newest_comment']   = $comments['newest'];
			if ( $comments_alone ) {
				// Asked because of the comments alone (HistoryScreen words it so).
				$item->plan['comments_conflict'] = true;
			}
		}
		if ( $entry->removed() ) {
			$item->plan['removed'] = true;
		}
		if ( self::REMOVE === $entry->action() && null !== $key && null !== $current && ! $trashed ) {
			if ( $adapter instanceof \StageBridge\Files\FileAdapter ) {
				$this->uses->note_picture( $item, $adapter, $key, $context, $this->chosen );
			} elseif ( $adapter instanceof \StageBridge\Kernel\Contracts\NamesUses && $this->uses->note( $job, $item, $adapter, $key, $context, $this->chosen )
				&& '' === $conflict && ItemStatus::PENDING === $status ) {
				// Something that stays on live uses it by now, so Undo asks first, as it does because of comments.
				$conflict                   = ConflictType::CHANGED_AFTER_DEPLOYMENT;
				$item->status               = ItemStatus::CONFLICT;
				$item->plan['use_conflict'] = true;
			}
		}
		$covers = self::RECREATE !== $entry->action() || null === $key || null !== $current ? null : $this->covers( $job, $deployment->id, $entry->type(), $adapter, $key, $checkpoint, $context );
		if ( $bare ) {
			$item->plan['bare_row'] = $key;
		}
		if ( self::unowned( $adapter, $key, $original_checkpoint ) ) {
			PluginRequirements::block( $item, self::unowned_note() );
			return $item;
		}
		if ( null !== $covers ) {
			$item->plan['covers'] = $covers;
			if ( '' === $conflict && ItemStatus::PENDING === $status ) {
				$conflict     = ConflictType::CHANGED_AFTER_DEPLOYMENT;
				$item->status = ItemStatus::CONFLICT;
			}
		}
		if ( null !== $key && null !== $current && KeptByUndo::brought( $entry ) && $this->stays( $job, $entry->uuid() ) ) {
			PluginRequirements::block( $item, KeptByUndo::note() );
			return $item;
		}
		if ( self::REMOVE === $entry->action() && null !== $key && null !== $current ) {
			$package = $this->in_use( $job, $entry, $key, $context );
			if ( '' !== $package ) {
				KeptInUse::hold( $item, $package );
				return $item;
			}
			$requirement = KeptByUndo::refusal( $adapter, $key );
			if ( null !== $requirement ) {
				PluginRequirements::block( $item, $requirement );
				return $item;
			}
		}
		if ( null !== $entry->follows_owner() ) {
			$item->plan['follows_owner'] = $entry->follows_owner();
		}
		if ( null !== $entry->material_hash() ) {
			$item->plan['material_hash'] = $entry->material_hash();
		}
		if ( null !== $fields ) {
			$item->plan['selected_fields'] = $fields;
		}
		if ( null !== $entry->selected_fields() ) {
			$item->plan['selected_runtime'] = true;
			$requirement                    = $this->requirements->destination( $context, $item->type );
			if ( null !== $requirement ) {
				PluginRequirements::block( $item, $requirement );
				return $item;
			}
		}
		if ( '' !== $conflict ) {
			$item->conflict_type = $conflict;
			$item->conflict_data = array(
				'checkpoint' => $checkpoint,
				'deployed'   => $deployed,
				'current'    => $current,
				'superseded' => ! $ours,
			);
			if ( self::REMOVE === $entry->action() && null !== $key && null !== $current && ! $trashed && \StageBridge\Kernel\IdSpaces::owns_rows( $entry->type() ) ) {
				// The label is the name in the deployment's review. A person may have given it another one since.
				$holds = $adapter->export( $key );
				$named = $holds['title'] ?? $holds['name'] ?? null;
				if ( is_string( $named ) && '' !== $named && $named !== $entry->label() ) {
					$item->plan['named_now'] = $named;
				}
			}
			if ( ConflictType::CHANGED_AFTER_DEPLOYMENT === $conflict && $entry->still_as_left( $current, $baseline ) ) {
				// Not edited since: it only did not arrive as reviewed (HistoryScreen words it so).
				$item->plan[ CheckpointEntry::PART_WRITTEN ] = true;
				if ( $entry->cut_off() ) {
					$item->plan[ CheckpointEntry::CUT_OFF ] = true;
				}
			}
		}
		return $item;
	}

	/**
	 * Plan reopening a Keep choice. It reads no site content: only whether the
	 * baseline is still the one the choice recorded. A later job that settled the
	 * resource again owns the baseline now, so the item is skipped.
	 *
	 * @param SyncContext     $context    Context.
	 * @param Job             $deployment Deployment.
	 * @param Job             $job        Rollback job.
	 * @param CheckpointEntry $entry      Checkpoint entry.
	 * @param int             $seq        Order.
	 */
	private function plan_reopen( SyncContext $context, Job $deployment, Job $job, CheckpointEntry $entry, int $seq ): JobItem {
		$ours = self::baseline_ours( $context, $entry->uuid(), $deployment->id );
		return new JobItem(
			$job->id,
			Uuid::derive( $job->operation_id, 'rollback:' . $entry->uuid() ),
			$entry->uuid(),
			$entry->type(),
			self::action_of( $entry ),
			$ours ? ItemStatus::PENDING : ItemStatus::SKIPPED,
			$seq,
			array(
				'rollback'               => self::REOPEN,
				'destination_key'        => $entry->destination_key(),
				'checkpoint_fingerprint' => null,
				'deployed_fingerprint'   => $entry->deployed_fingerprint(),
				'previous_baseline'      => $entry->previous_baseline(),
				'deployment_item'        => $entry->operation_id(),
				'label'                  => $entry->label(),
				'reason'                 => $ours ? '' : 'superseded',
			)
		);
	}

	/**
	 * Whether the baseline of a resource is still the one a deployment recorded.
	 *
	 * @param SyncContext $context    Context.
	 * @param string      $uuid       Resource UUID.
	 * @param int         $deployment Deployment job ID.
	 */
	private static function baseline_ours( SyncContext $context, string $uuid, int $deployment ): bool {
		if ( ! $context->advances_baseline() ) {
			return true;
		}
		$baseline = $context->baseline()->get( $uuid );
		return null !== $baseline && $baseline->job_id() === $deployment;
	}

	/**
	 * Run one rollback item under its resource lease.
	 *
	 * @param Job         $job     Rollback job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 * @param string      $owner   Coordinator token.
	 * @return string Executor::RAN, BUSY or PAUSED.
	 * @throws \Exception When the failed item cannot be saved; the lease is freed first.
	 */
	private function execute( Job $job, JobItem $item, SyncContext $context, string $owner ): string {
		$lease = Executor::lease_key( $context->pair_id(), $item->uuid );
		if ( ! $this->leases->acquire( $lease, $owner, Executor::RESOURCE_LEASE_TTL, $job->id ) ) {
			return Executor::BUSY;
		}

		$outcome = Executor::RAN;
		$before  = clone $item;
		try {
			try {
				$this->in_rollback_mode(
					$context,
					$item->type,
					function () use ( $job, $item, $context ): void {
						$restore = function () use ( $job, $item, $context ): void {
							UnreadBeforeWrite::during(
								function () use ( $job, $item, $context ): void {
									\StageBridge\WordPress\ExactFields::during(
										function () use ( $job, $item, $context ): void {
											$this->restore( $job, $item, $context );
										}
									);
								}
							);
						};
						$run     = static function () use ( $item, $restore ): void {
							empty( $item->plan['older_form'] ) ? $restore() : OlderForm::run( $restore );
						};
						if ( self::REMOVE === $item->plan_string( 'rollback' ) ) {
							// What this Undo removed before still counts as there for what named it: nobody changed that.
							RemovedInJob::during( $this->jobs, $job->id, $context->destination()->identities(), $run );
						} else {
							$run();
						}
					}
				);
			} catch ( IncompleteWork $e ) {
				$item->result['progress'] = $e->progress();
				$this->jobs->save_item( $item );
				$outcome = Executor::PAUSED;
			} catch ( \StageBridge\WordPress\SavedMeanwhile $e ) {
				// The database refused the write, as a person saved in the last moment.
				if ( $e->part_written() ) {
					$this->fail( $item, Executor::ERROR_VERIFICATION, $e->getMessage() );
				} else {
					$this->saved_since( $item, null );
				}
			} catch ( CorruptRecoveryCopy $e ) {
				$this->fail( $item, self::ERROR_CORRUPT, $e->getMessage() );
			} catch ( \StageBridge\WordPress\FieldsNotTaken $e ) {
				$this->fail( $item, self::ERROR_INCOMPLETE, $e->getMessage(), true );
			} catch ( \Exception $e ) {
				$this->fail( $item, Executor::ERROR_UNEXPECTED, $e->getMessage() );
			}
			if ( FailedReads::settle( $item, $before, false ) ) {
				$this->remember_half( $item, $before, $context );
				$this->jobs->save_item( $item );
				$outcome = Executor::PAUSED;
			}
			// After that: an item that runs again still waits for its own address.
			$this->end_waiting( $item, $context );
		} catch ( \Exception $e ) {
			// Anything thrown after the lease was taken, also from inside a handler above, frees it.
			// A request that dies (an \Error, a fatal or a timeout) keeps it until it expires.
			$this->leases->release( $lease, $owner );
			throw $e;
		}

		$this->leases->release( $lease, $owner );
		return $outcome;
	}
	/**
	 * PHP ended the request while execute() ran this item, and the item caused it (ItemAtWork): it fails as if it had
	 * thrown. After a failed read it only runs again, as it would have then.
	 *
	 * @param JobItem     $item    Item as far as it came.
	 * @param JobItem     $before  The item before it ran.
	 * @param SyncContext $context Context.
	 * @param \Exception  $why     What it fails with.
	 */
	private function stopped( JobItem $item, JobItem $before, SyncContext $context, \Exception $why ): void {
		$this->fail( $item, Executor::ERROR_UNEXPECTED, $why->getMessage() );
		if ( FailedReads::settle( $item, $before, false ) ) {
			$this->remember_half( $item, $before, $context );
			$this->jobs->save_item( $item );
		}
		$this->end_waiting( $item, $context );
	}


	/**
	 * Whether the folder switch of this rollback covered the item's file.
	 *
	 * @param Job         $job     Rollback job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function switched_by_this_job( Job $job, JobItem $item, SyncContext $context ): bool {
		$switched = $job->metrics['switched_packages'] ?? array();
		$files    = $context->destination()->adapters()->get( 'file' );
		if ( ! is_array( $switched ) || array() === $switched || \StageBridge\Files\FileAdapter::TYPE !== $item->type || ! $files instanceof \StageBridge\Files\FileAdapter ) {
			return false;
		}
		$key  = $item->plan_string( 'destination_key' );
		$path = null === $key ? null : $files->path_of( $key );
		return null !== $path && in_array( \StageBridge\Files\Packages::of( $path ), $switched, true );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Adapters throw these, so they are documented for the caller.
	/**
	 * Remember how an item that runs again leaves its resource: its own half written one is no change of a person.
	 *
	 * Only an attempt that got as far as writing: one that stopped before it may have found a person's change.
	 *
	 * @param JobItem     $item    Item.
	 * @param JobItem     $before  The item before it ran.
	 * @param SyncContext $context Context.
	 */
	private function remember_half( JobItem $item, JobItem $before, SyncContext $context ): void {
		if ( $item->attempts === $before->attempts ) {
			return;
		}
		unset( $item->result[ self::HALF ] );
		if ( ItemStatus::APPLYING !== $item->status || ! isset( $item->result['recovery_ref'] ) || self::RESTORE !== $item->plan_string( 'rollback' ) ) {
			return;
		}
		try {
			$adapter = $context->destination()->adapter( $item->type );
			$key     = $this->item_key( $item, $context );
			if ( null === $key || isset( $item->plan['selected_fields'] ) || ! $adapter instanceof \StageBridge\Kernel\Contracts\KeyedByRowId ) {
				return;
			}
			\StageBridge\WordPress\PostCaches::read_again( $adapter, $key );
			$now = $adapter->fingerprint( $key );
		} catch ( \Exception $e ) {
			// Not known then, so a person is asked, as before.
			return;
		}
		if ( null !== $now ) {
			$item->result[ self::HALF ] = $now;
		}
	}

	/**
	 * Restore one resource: check, keep a copy, write, verify, commit.
	 *
	 * @param Job         $job     Rollback job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 * @throws IncompleteWork When the adapter needs another request.
	 * @throws CorruptRecoveryCopy When the checkpoint copy is unusable.
	 * @throws \RuntimeException When an adapter fails to write.
	 */
	private function restore( Job $job, JobItem $item, SyncContext $context ): void {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		if ( self::REOPEN === $item->plan_string( 'rollback' ) ) {
			// Only the baseline goes back, and only while no later job settled the resource again.
			if ( ! self::baseline_ours( $context, $item->uuid, (int) ( $job->scope['deployment'] ?? 0 ) ) ) {
				$item->status         = ItemStatus::SKIPPED;
				$item->plan['reason'] = 'superseded';
				$this->save_ended( $item );
				return;
			}
			$this->commit( $job, $item, $context, null );
			return;
		}
		$adapter = $context->destination()->adapter( $item->type );
		$key     = $this->item_key( $item, $context );
		if ( $this->taken( $context, $item->type, $key, $item->uuid ) ) {
			// Checked before any write or baseline change: one local resource never gets two identities.
			$this->fail( $item, Executor::ERROR_UNEXPECTED, 'This resource exists again on this site as a separate item, so it was not restored over it.' );
			return;
		}
		if ( null !== $key && \StageBridge\Files\BusyFiles::is_placed( $item ) ) {
			// A visit may have written in it since: that is a change after this Undo.
			$this->commit( $job, $item, $context, $key );
			return;
		}
		// Before the repairs of a stopped attempt, which write.
		if ( ItemStatus::APPLYING === $item->status && $this->plugin_off( $item, $adapter, $key ) ) {
			return;
		}
		\StageBridge\WordPress\PostCaches::read_again( $adapter, $key );
		if ( ItemStatus::APPLYING === $item->status && null !== $key && $adapter instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
			// An earlier attempt may have died inside a removal.
			$adapter->mend_removal( $key );
		}
		Executor::mend( $item, $adapter, $key );
		if ( ItemStatus::APPLYING === $item->status ) {
			// Whatever the repair read is asked again too.
			\StageBridge\WordPress\PostCaches::read_again( $adapter, $key );
		}
		$current = null === $key ? null : self::present( $adapter, $key, null === $item->plan_string( 'current_fingerprint' ) );
		if ( null === $current && ItemStatus::APPLYING !== $item->status && $this->plugin_off( $item, $adapter, $key ) ) {
			// Asked only for what reads absent, as the plan does: switched off since the review it reads absent here too.
			return;
		}
		$row = null === $key || null !== $current ? null : $this->row_made_again( $item->type, $item->uuid, $item->plan_string( 'checkpoint_ref' ), $adapter, $key, $context );
		if ( null !== $row ) {
			// What a person has put on that row since is not this item's: it reads as changed below.
			$key = $row;
			// Like the old number above: a lasting cache can still say that nothing is on it.
			\StageBridge\WordPress\PostCaches::read_again( $adapter, $key );
			$current = self::kept_on( $adapter, $key );
		} elseif ( null !== $key && null !== $current && $key === $item->plan_string( 'bare_row' ) && $current !== $item->plan_string( 'checkpoint_fingerprint' ) ) {
			// Reviewed as a page that was made again with nothing on it, and known under its new number by now.
			$current = self::kept_on( $adapter, $key );
		}
		$removed = ! empty( $item->plan['removed'] ) && $adapter instanceof KeepsRemoved;
		$trashed = false;
		if ( $removed && null !== $key && null === $current ) {
			// In the trash again: read as the trash holds it (O20-1).
			$current = KeptRemoved::fingerprint_at( $adapter, $key );
			$trashed = null !== $current;
		}
		$target = $item->plan_string( 'checkpoint_fingerprint' );
		$fields = isset( $item->plan['selected_fields'] ) ? array_values( array_map( 'strval', (array) $item->plan['selected_fields'] ) ) : null;
		if ( ! empty( $item->plan['selected_runtime'] ) ) {
			$requirement = $this->requirements->destination( $context, $item->type );
			if ( null !== $requirement ) {
				PluginRequirements::block( $item, $requirement );
				$this->save_ended( $item );
				return;
			}
			if ( null !== $fields && null !== $current ) {
				$current = Fingerprint::of( FieldSelection::values( $adapter->export( $key ), $fields ) );
			}
		}

		$planned = $item->plan_string( 'current_fingerprint' );
		if ( null !== $key && null !== $current && $current !== $planned && ! $trashed && null === $fields && HeldPlaces::has( $adapter )
			&& ( $current !== $target || ! isset( $item->result['recovery_ref'] ) ) ) {
			// Only a place another item of this Undo took back from it is gone: as reviewed.
			$whole   = HeldPlaces::whole( $this->jobs, $job->id, $item->type, $item->uuid, $adapter, $adapter->export( $key ), $planned );
			$current = $whole['fingerprint'] ?? $current;
		}

		// Already restored, by an earlier attempt or by hand. An earlier attempt may have linked it through the group the destination keeps (KeptLinks).
		$kept_target = is_array( $item->result['kept_links'] ?? null ) && is_string( $item->result['kept_target'] ?? null ) ? $item->result['kept_target'] : null;
		$link_target = is_string( $item->result['link_target'] ?? null ) ? $item->result['link_target'] : null;
		if ( null !== $key && null !== $current && null !== $target && ! $removed && null === $item->plan_string( 'current_fingerprint' ) && ItemStatus::APPLYING === $item->status && self::restored_in_older_form( $adapter, $key, $fields, $target ) ) {
			// An earlier attempt put back a copy an earlier version made.
			$current = $target;
		}
		$checkpoint = $target;
		if ( is_string( $item->result[ self::CLOSED ] ?? null ) && $current !== $target ) {
			// An earlier attempt made it again as private. One a person published meanwhile stays published.
			$target = $item->result[ self::CLOSED ];
		} else {
			unset( $item->result[ self::CLOSED ] );
		}
		// An earlier attempt that died inside the write can leave a resource that reads as finished while what waits
		// for it was never linked, such as the featured picture of a post: it is written again, whole.
		$again = null !== $key && null !== $target && $current === $target && null === $fields && ! $removed && ItemStatus::APPLYING === $item->status
			&& null === $kept_target && null === $link_target
			&& ( $adapter instanceof \StageBridge\Kernel\Contracts\WaitedFor ? $adapter->links_what_waited() : $adapter instanceof \StageBridge\Kernel\Contracts\FindsOwnCreation );
		// The same for chosen fields of a product and the like: all of them can be back while the price customers pay is not.
		$half_back = null !== $key && null !== $current && null !== $fields && $adapter instanceof SelectedFields && $this->half_put_back( $job, $item, $adapter, $key, $fields );
		if ( $half_back && $current === $target && ! $adapter->verify_fields( $key, FieldSelection::values( $adapter->export( $key ), $fields ), $fields ) ) {
			$again = true;
		}
		if ( ( ! $again && $current === $target ) || ( null !== $kept_target && $current === $kept_target ) || ( null !== $link_target && $current === $link_target ) ) {
			if ( null !== $fields && null !== $key && $adapter instanceof SelectedFields && ! $adapter->verify_fields( $key, FieldSelection::values( $adapter->export( $key ), $fields ), $fields ) ) {
				$this->fail( $item, Executor::ERROR_VERIFICATION, 'Selected recovery fields did not verify.' );
				return;
			}
			// Put back by this job's own folder switch, the item is a real change: the cache clear, the page
			// check and the regeneration treat it as one. Anything else that already matches (a manual fix,
			// an earlier attempt) is not a change of this job, so no follow up runs for it.
			if ( ! $this->switched_by_this_job( $job, $item, $context ) ) {
				$item->plan['reason'] = 'already_restored';
			}
			if ( null === $target && null !== $key && ItemStatus::APPLYING === $item->status && isset( $item->result['removed_key'] ) && $this->removed_as_reviewed( $job, $item, $context, $adapter, $key ) ) {
				// An earlier attempt of this item removed what the deployment created: marked as StageBridge's own Undo (O20-2).
				// Only one that got as far as the removal: gone after an attempt that stopped before it, a person trashed it.
				// And only while it holds what the review found: a request that died inside the removal, before the trash,
				// followed by a person who changed it and trashed it, is that person's deletion.
				self::mark_undone( $item, $adapter, $key );
			}
			if ( null !== $key ) {
				$this->clear_fields( $item, $adapter, $key, false );
			}
			$this->commit( $job, $item, $context, $key );
			return;
		}
		if ( isset( $item->plan['follows_owner'] ) ) {
			// Settings that followed their owner come back only after it; from their own copy when the owner's metadata is gone.
			$owner = $this->jobs->find_item( $job->id, (string) $item->plan['follows_owner'] );
			$back  = null !== $owner && ( ItemStatus::COMMITTED === $owner->status || ( ItemStatus::SKIPPED === $owner->status && 'already_restored' === $owner->plan_string( 'reason' ) ) );
			if ( ! $back || null === $item->plan_string( 'checkpoint_ref' ) ) {
				$this->fail( $item, Executor::ERROR_VERIFICATION, 'These settings come back with the page, post or product they belong to. Restore that first.' );
				return;
			}
		}
		// An earlier attempt of this item that stopped inside restore_removed() left the post as only that attempt
		// leaves it: it goes on (O20-1). A person's change since is still caught below.
		$resuming = $again || $half_back || ( $removed && null !== $key && null !== $target && ItemStatus::APPLYING === $item->status && isset( $item->result['recovery_ref'] )
			&& $this->resumes_restore( $item, $adapter, $key, $target ) );
		if ( null === $target && isset( $item->result['removed_key'] ) && Executor::half_removed( $item, $adapter, $key, $this->recovery ) ) {
			// It died inside its own removal of what the pull or push made: that goes on.
			$resuming = true;
		}
		// Put back under a free address until the one it needs was given up (TakenAddress): this item's own write.
		$parked = TakenAddress::parked( $item, $current );
		// An earlier attempt stopped in the middle of its write because a read failed, and nobody changed it since.
		$half = ItemStatus::APPLYING === $item->status && null !== $current && ( $item->result[ self::HALF ] ?? null ) === $current;
		if ( TakenAddress::gone( $item, $current ) || ( ! $resuming && ! $parked && ! $half && $current !== $item->plan_string( 'current_fingerprint' )
			&& ! ( null !== $current && ! $trashed && null === $fields && LinkOnlyChange::only_link( $item->plan_string( 'current_unlinked' ), LinkOnlyChange::of_resource( $adapter, $key ) )
				&& LinkOnlyChange::same_members( $item->plan['current_members'] ?? null, LinkOnlyChange::members( $adapter, $key ), $this->moved_by( $job->id, $item->type, $key, $context ) ) )
			&& ! ( $removed && ! $trashed && null !== $key && null !== $current && $this->reads_as_reviewed( $job, $item, $context, $adapter, $key ) ) ) ) {
			$elsewhere = $removed || null !== $fields || null === $key || null === $target || null === $current || null !== $item->plan_string( 'current_fingerprint' ) || ItemStatus::APPLYING !== $item->status
				? null : $this->back_elsewhere( $item, $adapter, $key, $context );
			if ( null !== $elsewhere ) {
				$this->fail( $item, Executor::ERROR_VERIFICATION, $elsewhere, true );
				return;
			}
			// Changed since the review. Not when only its link moved, by another member undone before it, in the same
			// group but for members this Undo itself removed, re-created or wrote (LinkOnlyChange). A person who relinked it changed it.
			$item->status        = ItemStatus::CONFLICT;
			$item->conflict_type = ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
			$item->conflict_data = array(
				'late'     => true,
				'expected' => $item->plan_string( 'current_fingerprint' ),
				'found'    => $current,
			);
			// The reason now is the change, not what the review asked about.
			unset( $item->plan['use_conflict'] );
			$this->save_ended( $item );
			return;
		}

		if ( ! $resuming && ! $parked && ! $trashed && null !== $key && null !== $current && ( new ChangedOnRow( $this->jobs, $this->uses, $job, $context ) )->holds( $item, $key ) ) {
			// A page goes with its design, SEO fields and the like, or all of it stays: a person changed or keeps some of it.
			if ( ! \StageBridge\Kernel\IdSpaces::owns_rows( $item->type ) ) {
				$item->status         = ItemStatus::SKIPPED;
				$item->plan['reason'] = 'owner_kept';
				$this->save_ended( $item );
				return;
			}
			$item->status        = ItemStatus::CONFLICT;
			$item->conflict_type = ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
			$item->conflict_data = array(
				'late'     => true,
				'expected' => $item->plan_string( 'current_fingerprint' ),
				'found'    => $current,
			);
			// The reason now is the change, not what the review asked about.
			unset( $item->plan['use_conflict'], $item->plan['comments_conflict'] );
			$this->save_ended( $item );
			return;
		}

		if ( null === $target && null !== $key && null !== $current && isset( $item->plan['newest_comment'] ) && $adapter instanceof \StageBridge\Kernel\Contracts\HoldsVisitorComments ) {
			// A comment arrived, or an older one was approved, after the review: the person agreed to remove the
			// post without it (Daniel, 2026-12-21).
			$comments = $adapter->visitor_comments( $key );
			if ( $comments['newest'] > (int) $item->plan['newest_comment'] || $comments['count'] > (int) ( $item->plan['visitor_comments'] ?? 0 ) ) {
				$item->status                    = ItemStatus::CONFLICT;
				$item->conflict_type             = ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
				$item->conflict_data             = array(
					'late'     => true,
					'expected' => $item->plan_string( 'current_fingerprint' ),
					'found'    => $current,
				);
				$item->plan['visitor_comments']  = $comments['count'];
				$item->plan['newest_comment']    = $comments['newest'];
				$item->plan['comments_conflict'] = true;
				$this->save_ended( $item );
				return;
			}
		}

		if ( null === $target && null !== $key && null !== $current ) {
			if ( $adapter instanceof \StageBridge\Files\FileAdapter && $this->uses->picture_stays( $job, $item, $context ) ) {
				PluginRequirements::block( $item, UsedByNow::picture_note() );
				$this->jobs->save_item( $item );
				return;
			}
			if ( $adapter instanceof \StageBridge\Kernel\Contracts\NamesUses && $this->uses->used_since( $job, $item, $adapter, $key, $context, array( new ChangedOnRow( $this->jobs, $this->uses, $job, $context ), 'user_stays' ) ) ) {
				// Live started to use it after the review, or what used it stays because a person changed it: the person agreed to remove it without that use.
				$item->status               = ItemStatus::CONFLICT;
				$item->conflict_type        = ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
				$item->conflict_data        = array(
					'late'     => true,
					'expected' => $item->plan_string( 'current_fingerprint' ),
					'found'    => $current,
				);
				$item->plan['use_conflict'] = true;
				unset( $item->plan['comments_conflict'] );
				$this->jobs->save_item( $item );
				return;
			}
		}

		if ( self::RECREATE === $item->plan_string( 'rollback' ) && null !== $key && null === $current && ItemStatus::APPLYING !== $item->status ) {
			$covers = $this->covers( $job, (int) ( $job->scope['deployment'] ?? 0 ), $item->type, $adapter, $key, $target, $context );
			if ( null !== $covers && $covers !== $item->plan_string( 'covers' ) ) {
				// The person agreed to put it back without this.
				$item->status        = ItemStatus::CONFLICT;
				$item->conflict_type = ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
				$item->conflict_data = array(
					'late'     => true,
					'expected' => $item->plan_string( 'covers' ),
					'found'    => $covers,
				);
				$this->save_ended( $item );
				return;
			}
		}

		// Read and verify the checkpoint, and any field recovery material, before anything changes.
		$payload  = null;
		$material = null;
		if ( null !== $target ) {
			$copy    = $this->recovery->load( (string) $item->plan_string( 'checkpoint_ref' ) );
			$payload = $copy['payload'];
			$plain   = $payload;
			unset( $plain[ Executor::RECOVERY_MATERIAL ] );
			if ( $removed ) {
				// What the site keeps for itself goes back with the copy, unchecked by its fingerprint (F21-2).
				$plain = KeptRemoved::comparable( $plain );
			}
			if ( null !== $fields ) {
				$plain = FieldSelection::values( $plain, $fields );
			}
			if ( $copy['uuid'] !== $item->uuid || Fingerprint::of( $plain ) !== ( $item->plan_string( 'original_checkpoint' ) ?? $checkpoint ) ) {
				throw new CorruptRecoveryCopy( 'The checkpoint copy does not match its fingerprint.' );
			}
			if ( null !== $fields && $adapter instanceof \StageBridge\Kernel\Contracts\LegacySelectedFields ) {
				// The authenticated copy may be in an older export form: what is written is verified in today's.
				$target = Fingerprint::of( FieldSelection::values( $adapter->current_form( $plain ), $fields ) );
			}
			if ( null === $fields && $adapter instanceof \StageBridge\Kernel\Contracts\LegacyPayload ) {
				$payload = $adapter->portable_payload( $payload );
			}
			if ( null !== $fields && $adapter instanceof RestoresSelectedFields ) {
				try {
					$material = RecoveryMaterial::check( (array) ( $payload[ Executor::RECOVERY_MATERIAL ] ?? array() ), $fields, $item->plan_string( 'material_hash' ) );
				} catch ( \UnexpectedValueException $e ) {
					throw new CorruptRecoveryCopy( $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
				}
			}
		}

		if ( ItemStatus::APPLYING !== $item->status || ! isset( $item->result['progress'] ) ) {
			++$item->attempts;
		}
		// A menu link can also get back a target that is gone, while the link itself is still there.
		$looked = null === $current || \StageBridge\WordPress\References::TYPE_MENU_ITEM === $item->type;
		$fresh  = null !== $payload && null === $current && null === $fields && self::made_anew( $adapter, $key );
		if ( $fresh ) {
			$rows                         = $payload[ Executor::RECOVERY_MATERIAL ][ Executor::UNKNOWN_FIELDS ] ?? null;
			$item->result[ self::FIELDS ] = is_array( $rows ) ? count( $rows ) : ( self::RECREATE === $item->plan_string( 'rollback' ) ? -1 : 0 );
		}
		if ( null !== $payload && ( isset( $item->result[ self::CLOSED ] ) || ( ( $fresh || ! empty( $item->plan[ self::CLOSES ] ) ) && empty( $item->plan[ self::OPENS ] ) && $current !== $checkpoint ) ) ) {
			// Its old number went with it, and with that number every rule another plugin keeps elsewhere about who may
			// see it. Saved with the item before the write, so the next request knows it too.
			$closed = self::closed_form( $adapter, $payload );
			if ( null !== $closed ) {
				$payload = $closed;
				unset( $closed[ Executor::RECOVERY_MATERIAL ] );
				$target                       = Fingerprint::of( $closed );
				$item->result[ self::CLOSED ] = $target;
			}
		}
		if ( $fresh || ( null !== $payload && $looked && $adapter instanceof \StageBridge\Kernel\Contracts\MissesAfterUndo
			&& ( null === $key || ! $adapter instanceof KeepsRemoved || ! $adapter->kept_removed( $key ) ) ) ) {
			// Deleted for good since and made again from the copy, or such a link: looked at once everything else is undone.
			$item->result[ self::MADE_AGAIN ] = true;
			if ( empty( $job->metrics[ self::MADE_AGAIN ] ) || ( $fresh && empty( $job->metrics[ self::RENEWED ] ) ) ) {
				// Saved first: a request that dies here never leaves such an item unchecked.
				$job->metrics[ self::MADE_AGAIN ] = true;
				if ( $fresh ) {
					$job->metrics[ self::RENEWED ] = true;
				}
				$this->jobs->save( $job );
			}
		}
		if ( null !== $payload && null === $current && ! $removed && ItemStatus::APPLYING !== $item->status && $adapter instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
			// Made again, or brought back from the trash: should this request die part way, the next one tells its own half
			// made copy from one a person changed, and knows that the post came out of the trash.
			$back = null !== $key && $adapter instanceof KeepsRemoved && $adapter->kept_removed( $key );

			$item->result[ Executor::OWN_WRITE ] = $adapter->write_mark( $back ? $key : '', $item->operation_id );
		}
		$began        = ItemStatus::APPLYING === $item->status;
		$item->status = ItemStatus::APPLYING;
		$this->jobs->save_item( $item );

		$noted = new \StageBridge\WordPress\UnchangedRow();
		// A rollback is destructive too: keep what it replaces.
		if ( null !== $key && null !== $current && ! $parked && ! $again && ! isset( $item->result['recovery_ref'] ) ) {
			$before   = null === $payload || $trashed ? null : self::last_look( $adapter, $key, $fields );
			$replaced = $trashed ? (array) KeptRemoved::copy_at( $adapter, $key ) : $adapter->export( $key );
			if ( null !== $fields ) {
				$replaced = FieldSelection::values( $replaced, $fields );
			}
			if ( null !== $fields && $adapter instanceof RestoresSelectedFields ) {
				$kept                                    = $adapter->preserve_fields( $key, $fields, $item->operation_id );
				$replaced[ Executor::RECOVERY_MATERIAL ] = $kept;
				$item->result['material_hash']           = RecoveryMaterial::hash( $kept );
			} elseif ( $adapter instanceof PreservesRecoveryMaterial ) {
				$replaced[ Executor::RECOVERY_MATERIAL ] = $adapter->preserve( $key, $item->operation_id );
			}
			$item->result['recovery_ref'] = $this->recovery->capture( $item->operation_id, $item->type, $item->uuid, $replaced );
			if ( null !== $payload ) {
				// Without a payload it is removed next, and the save right before that names the copy too.
				$this->jobs->save_item( $item );
			}
			if ( null !== $before ) {
				// Making that copy takes long enough for a person to save. Noted first, then compared, then written only over that.
				$noted = \StageBridge\WordPress\UnchangedRow::note( $adapter, $key );
				\StageBridge\WordPress\PostCaches::read_again( $adapter, $key );
				if ( self::last_look( $adapter, $key, $fields ) !== $before ) {
					$this->saved_since( $item, $adapter->fingerprint( $key ) );
					return;
				}
			}
		}

		if ( null === $payload ) {
			if ( null !== $key ) {
				// Which member left its group by this Undo (LinkOnlyChange::moved_by_job()). Saved before the removal, with
				// the copy just made, so a retry after a request that died in it knows the removal was this Undo's own
				// (mark_undone()) and finds the copy.
				$item->result['removed_key'] = $key;
				$this->jobs->save_item( $item );
				if ( $this->jobs instanceof \StageBridge\Kernel\Contracts\ConfirmsSaves && ! $this->jobs->last_save_stored() ) {
					// The row does not name the copy: removed now, nothing would lead back to it.
					unset( $item->result['removed_key'] );
					$this->fail( $item, Executor::ERROR_UNEXPECTED, function_exists( '__' ) ? __( 'The database did not save this step, so nothing was removed here. Run Undo again.', 'stagebridge' ) : 'The database did not save this step, so nothing was removed here. Run Undo again.', true );
					return;
				}
				$adapter->remove( $key, $item->operation_id );
				if ( null !== self::present( $adapter, $key, true ) ) {
					$this->fail( $item, Executor::ERROR_ABSENCE, 'The resource is still present after removal.' );
					return;
				}
				// The deployment created it, so nobody deleted it here: in the trash it is marked as StageBridge's own Undo (O20-2).
				self::mark_undone( $item, $adapter, $key );
			}
			$this->commit( $job, $item, $context, $key );
			return;
		}

		$holder = null;
		if ( $removed && null !== $key ) {
			// Its content goes back, then it goes back to the trash with its trash details (O20-1).
			unset( $payload[ Executor::RECOVERY_MATERIAL ] );
			$adapter->restore_removed( $item->uuid, $key, $payload, $item->operation_id );
		} elseif ( null !== $fields && $adapter instanceof RestoresSelectedFields && null !== $material ) {
			$key = $noted->run(
				static function () use ( $adapter, $item, $key, $payload, $fields, $material ): string {
					return $adapter->restore_fields( $item->uuid, $key, FieldSelection::values( $payload, $fields ), $fields, $material, $item->operation_id );
				}
			);
		} elseif ( null !== $fields && $adapter instanceof SelectedFields ) {
			$key = $noted->run(
				static function () use ( $adapter, $item, $key, $payload, $fields ): string {
					return $adapter->apply_fields( $item->uuid, $key, FieldSelection::values( $payload, $fields ), $fields, $item->operation_id );
				}
			);
		} elseif ( $adapter instanceof RestoresRecoveryMaterial ) {
			$key = $noted->run(
				static function () use ( $adapter, $item, $key, $payload ): string {
					return $adapter->restore( $item->uuid, $key, $payload, $item->operation_id );
				}
			);
		} else {
			$rows         = ( $item->result[ self::FIELDS ] ?? 0 ) > 0 ? array_values( (array) ( $payload[ Executor::RECOVERY_MATERIAL ][ Executor::UNKNOWN_FIELDS ] ?? array() ) ) : array();
			$fields_first = static function () use ( $adapter, $rows, $began ): void {
				if ( array() !== $rows && $adapter instanceof \StageBridge\Kernel\Contracts\OpensWithFields ) {
					$adapter->opens_with( $rows, ! $began );
				}
			};
			unset( $payload[ Executor::RECOVERY_MATERIAL ] );
			if ( ! empty( $item->plan['link_moved'] ) && null !== $key && null !== $current ) {
				// The copy's link only said which member the group went through as it was taken: its own fields go back (LinkOnlyChange).
				$payload                     = LinkOnlyChange::linked_as( $adapter, $payload, $adapter->export( $key ) );
				$target                      = Fingerprint::of( $payload );
				$item->result['link_target'] = $target;
				$this->jobs->save_item( $item );
			}
			$given = HeldPlaces::given_since( $this->jobs, (int) ( $job->scope['deployment'] ?? 0 ), $item, $adapter, $key, $payload );
			if ( array() !== $given && HeldPlaces::has( $adapter ) ) {
				// A person gave these places to something else since: theirs stays, everything else goes back.
				$payload                     = $adapter->without_places( $payload, $given );
				$target                      = Fingerprint::of( $payload );
				$item->result['link_target'] = $target;
				$this->jobs->save_item( $item );
			}
			if ( HeldPlaces::take( $this->jobs, $context, $item, $adapter, $key, $payload ) ) {
				$this->jobs->save_item( $item );
			}
			// Also for one in the trash here: what its adapter keeps of it is there too. Reviewed as the deployment left it,
			// a field the copy has no value for is one the deployment gave it, so this Undo takes it back. Read from the
			// review: another member undone before it can have moved its link since.
			$deployed = null !== $item->plan_string( 'current_fingerprint' ) && $item->plan_string( 'current_fingerprint' ) === $item->plan_string( 'deployed_fingerprint' );
			$kept     = null === $key || ( $parked && ! isset( $item->result['kept_links'] ) ) ? null : KeptLinks::prepare( $adapter, $key, $payload, ! $deployed );
			if ( null !== $kept ) {
				// Put back as it is, it would take the resource out of the group it holds together here (KeptLinks).
				$payload = $kept['payload'];
				$target  = Fingerprint::of( $payload );
				unset( $kept['payload'] );
				$item->result['kept_links']  = $kept;
				$item->result['kept_target'] = $target;
				$this->jobs->save_item( $item );
			}
			$marked = static function () use ( $item, $adapter, $began ): void {
				if ( ! empty( $item->result[ Executor::OWN_WRITE ] ) && $adapter instanceof \StageBridge\Kernel\Contracts\FinishesOwnWrite ) {
					$adapter->writes_as( (array) $item->result[ Executor::OWN_WRITE ] + ( $began ? array( 'again' => '1' ) : array() ) );
				}
			};
			// Its address may belong to what the deployment put in its place, which this Undo still has to take back.
			// Never a reason to refuse an Undo: where the holder keeps the address it is put back as before.
			$holder = TakenAddress::holder( $adapter, $item, $key, $payload );
			$after  = null === $holder ? null : TakenAddress::free_after( $this->jobs, $job, $item, $holder, null );
			if ( null !== $holder && null !== $after ) {
				if ( ! $parked ) {
					$meanwhile = array_merge( $payload, array_intersect_key( $holder['meanwhile'], array_flip( $holder['fields'] ) ) );
					TakenAddress::expect( $item, $meanwhile, $holder );
					$this->jobs->save_item( $item );
					$marked();
					$fields_first();
					$key                       = $adapter->apply( $item->uuid, $key, $meanwhile, $item->operation_id );
					$item->result['local_key'] = $key;
					$context->destination()->identities()->map( $item->uuid, $item->type, $key );
				}
				TakenAddress::park( $this->jobs, $item, $after, $adapter->fingerprint( (string) $key ) );
				return;
			}
			// Written again whole ($again), one that waited for its address goes on with the write that gave it that address.
			$marked();
			$fields_first();
			$key = $noted->run(
				static function () use ( $adapter, $item, $key, $payload, $parked, $again ): string {
					return $adapter->apply( $item->uuid, $key, $payload, TakenAddress::operation( $item, $parked || ( $again && TakenAddress::waited( $item ) ) ) );
				}
			);
			if ( ! empty( $item->plan[ CheckpointEntry::UNREAD_LINKS ] ) && $adapter instanceof \StageBridge\Kernel\Contracts\HoldsLinks ) {
				// A parent page in the trash, for one: the copy reads as no parent, and so does this.
				$adapter->restore_unread_links( $key, array_map( 'intval', (array) $item->plan[ CheckpointEntry::UNREAD_LINKS ] ) );
			}
		}
		$item->result['local_key'] = $key;
		$context->destination()->identities()->map( $item->uuid, $item->type, $key );
		if ( $adapter instanceof \StageBridge\Kernel\Contracts\FollowsNewKey && null !== $item->plan_string( 'destination_key' ) ) {
			$adapter->follow_new_key( (string) $item->plan_string( 'destination_key' ), $key );
		}

		$this->clear_fields( $item, $adapter, $key, $fresh && ! $began );

		if ( $removed ) {
			$written = KeptRemoved::fingerprint_at( $adapter, $key );
		} else {
			$written = null !== $fields ? Fingerprint::of( FieldSelection::values( $adapter->export( $key ), $fields ) ) : $adapter->fingerprint( $key );
		}
		if ( ! $removed && $written !== $target && self::restored_in_older_form( $adapter, $key, $fields, $target ) ) {
			// A copy an earlier version made of what it removed: what was put back is what it holds.
			$written = $target;
		}
		if ( $written !== $target || ( null !== $fields && $adapter instanceof SelectedFields && ! $adapter->verify_fields( $key, FieldSelection::values( $payload, $fields ), $fields ) ) ) {
			$slug = null === $holder || null === $written ? null : ( $adapter->export( $key )['slug'] ?? null );
			if ( null !== $holder && null !== $slug && $slug !== $holder['slug'] ) {
				$this->fail( $item, Executor::ERROR_VERIFICATION, self::back_under( $item, (string) $slug, $holder, $context ), true );
				return;
			}
			$this->fail( $item, Executor::ERROR_VERIFICATION, sprintf( 'Expected %1$s, found %2$s.', (string) $target, (string) $written ) );
			return;
		}

		if ( $adapter instanceof \StageBridge\Kernel\Contracts\RepairsDerivedData && $adapter->repairs_derived_data() && null !== $fields ) {
			$item->result['lookup_repaired'] = true;
		}

		$this->commit( $job, $item, $context, $key );
	}

	/**
	 * What a resource holds right before it is written, or only its chosen fields: a save of another field is not written over.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 * @param string[]|null   $fields  Chosen fields, null for all of it.
	 */
	private static function last_look( ResourceAdapter $adapter, string $key, ?array $fields ): string {
		return null !== $fields && $adapter instanceof SelectedFields
			? Fingerprint::of( FieldSelection::values( $adapter->field_fingerprints( $key ), $fields ) )
			: (string) $adapter->fingerprint( $key );
	}

	/**
	 * A person saved the resource while this Undo was about to write it: theirs stays, and they are asked.
	 *
	 * @param JobItem     $item  Item.
	 * @param string|null $found Its fingerprint now.
	 */
	private function saved_since( JobItem $item, ?string $found ): void {
		$item->status        = ItemStatus::CONFLICT;
		$item->conflict_type = ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
		$item->conflict_data = array(
			'late'     => true,
			'expected' => $item->plan_string( 'current_fingerprint' ),
			'found'    => $found,
		);
		unset( $item->plan['use_conflict'], $item->plan['comments_conflict'] );
		$this->save_ended( $item );
	}

	/**
	 * Whether chosen fields are as an earlier attempt of this item that stopped inside its write leaves them: each
	 * holds what this Undo replaces or what it puts back, and nobody saved one of them since the Undo was reviewed.
	 *
	 * @param Job            $job     Rollback job.
	 * @param JobItem        $item    Item.
	 * @param SelectedFields $adapter Destination adapter.
	 * @param string         $key     Destination local key.
	 * @param string[]       $fields  Fields this Undo puts back.
	 */
	private function half_put_back( Job $job, JobItem $item, SelectedFields $adapter, string $key, array $fields ): bool {
		$replaced = $item->result['recovery_ref'] ?? null;
		$copy     = $item->plan_string( 'checkpoint_ref' );
		if ( ItemStatus::APPLYING !== $item->status || ! is_string( $replaced ) || null === $copy || array() !== array_intersect( $fields, $adapter->authored_fields( $key, (int) $job->created_at ) ) ) {
			return false;
		}
		try {
			$before = $this->recovery->load( $replaced );
			$target = $this->recovery->load( $copy );
		} catch ( CorruptRecoveryCopy $e ) {
			// Nothing to compare with: a person decides.
			return false;
		}
		if ( $before['uuid'] !== $item->uuid || $target['uuid'] !== $item->uuid ) {
			return false;
		}
		$now = $adapter->export( $key );
		foreach ( $fields as $field ) {
			$value = Fingerprint::of( FieldSelection::values( $now, array( $field ) ) );
			if ( Fingerprint::of( FieldSelection::values( $before['payload'], array( $field ) ) ) !== $value && Fingerprint::of( FieldSelection::values( $target['payload'], array( $field ) ) ) !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Put the baseline and identities back to before the deployment.
	 *
	 * @param Job         $job     Rollback job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 * @param string|null $key     Destination local key.
	 */
	private function commit( Job $job, JobItem $item, SyncContext $context, ?string $key ): void {
		$baseline = $context->baseline();
		$restored = null === $item->plan_string( 'checkpoint_fingerprint' ) ? null : $key;
		// Identities first: a refused mapping leaves the baseline as it was. A reopened choice keeps both sites' identities.
		if ( self::REOPEN !== $item->plan_string( 'rollback' ) ) {
			if ( null === $restored ) {
				// A resource the destination keeps in its trash now keeps its identity (KeptRemoved), also one the
				// deployment created: the next sync brings back the same one (O20-2).
				if ( ! KeptRemoved::on( $context->destination(), $item->type, $item->uuid ) ) {
					$context->destination()->identities()->unmap( $item->uuid );
				}
			} else {
				$context->destination()->identities()->map( $item->uuid, $item->type, $restored );
			}
		}
		$this->reset_buckets( $job, $item->type, $context );

		$previous = $item->plan['previous_baseline'] ?? null;
		$job_id   = is_array( $previous ) ? (int) ( $previous['job_id'] ?? 0 ) : 0;
		$job_id   = 0 < $job_id ? $job_id : $job->id;
		$kept     = $item->result['kept_links'] ?? null;
		if ( is_array( $previous ) && BaselineEntry::STATE_ACTIVE === ( $previous['state'] ?? '' ) ) {
			$fields = is_array( $previous['fields'] ?? null ) ? array_map( 'strval', $previous['fields'] ) : array();
			if ( is_array( $kept ) ) {
				// Put back linked through the group this site keeps: that link is held in place of the baseline's (KeptLinks).
				$fields = KeptLinks::hold( $fields, $context->destination()->name(), $kept );
			}
			$baseline->commit( BaselineEntry::active( $item->uuid, $item->type, (string) $previous['fingerprint'], $fields, $job_id ) );
			if ( is_array( $kept ) ) {
				KeptLinks::hold_others( $context, $context->destination()->adapter( $item->type ), $kept );
			} else {
				KeptLinks::release( $context, $context->destination()->adapter( $item->type ), $restored );
			}
		} else {
			// Never synced, or deleted before: a tombstone makes the next sync offer it as new.
			$fingerprint = is_array( $previous ) ? (string) $previous['fingerprint'] : (string) ( $item->plan_string( 'deployed_fingerprint' ) ?? '' );
			$baseline->commit( BaselineEntry::tombstone( $item->uuid, $item->type, $fingerprint, $job_id ) );
		}

		$adapter = $context->destination()->adapter( $item->type );
		HeldPlaces::settle( $context, $item, $adapter );
		HeldPlaces::give_back( $this->jobs, $job, $context, $item, $adapter );
		HeldPlaces::release( $context, $item, $adapter );

		$members = null === $restored ? null : LinkOnlyChange::members( $context->destination()->adapter( $item->type ), $restored );
		if ( null !== $members ) {
			// The group as this Undo left it: a member it put back moved by this Undo, not by a person (LinkOnlyChange::moved_by_job()).
			$item->result['deployed_members'] = $members;
		}
		unset( $item->result['progress'] );
		TakenAddress::settle( $item );
		$item->status = ItemStatus::COMMITTED;
		$item->error  = '';
		$this->jobs->save_item( $item );
	}

	/**
	 * Whether what an earlier attempt of an item set out to remove is kept removed holding what the review found:
	 * its fingerprint in use (ComparesRemoved::removed_fingerprint()) is the plan's current fingerprint, or only its
	 * group link differs, in the same group but for members this Undo itself moved, as the check before the removal
	 * accepts (LinkOnlyChange): a member trashed after the one its group is linked through names itself once that
	 * one is in the trash. A person who changed or relinked it changed it.
	 *
	 * @param Job             $job     Rollback job.
	 * @param JobItem         $item    Item.
	 * @param SyncContext     $context Context.
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 */
	private function removed_as_reviewed( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $adapter, string $key ): bool {
		$reviewed = $item->plan_string( 'current_fingerprint' );
		$in_use   = null !== $reviewed && $adapter instanceof \StageBridge\Kernel\Contracts\ComparesRemoved ? $adapter->removed_in_use( $key ) : null;
		if ( null === $in_use ) {
			return false;
		}
		if ( Fingerprint::of( $in_use ) === $reviewed ) {
			return true;
		}
		return LinkOnlyChange::only_link( $item->plan_string( 'current_unlinked' ), LinkOnlyChange::of_payload( $adapter, $in_use ) )
			&& LinkOnlyChange::same_members( $item->plan['current_members'] ?? null, LinkOnlyChange::members( $adapter, $key ), $this->moved_by( $job->id, $item->type, $key, $context ) );
	}

	/**
	 * Whether a resource going back to the trash still reads as reviewed when what this Undo trashed before it
	 * counts as there (RemovedInJob). Only for this comparison: its copies were made with the usual reading.
	 *
	 * @param Job             $job     Undo.
	 * @param JobItem         $item    Item.
	 * @param SyncContext     $context Context.
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 */
	private function reads_as_reviewed( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $adapter, string $key ): bool {
		$now = null;
		RemovedInJob::during(
			$this->jobs,
			$job->id,
			$context->destination()->identities(),
			static function () use ( $adapter, $key, &$now ): void {
				$now = $adapter->fingerprint( $key );
			}
		);
		return null !== $now && $now === $item->plan_string( 'current_fingerprint' );
	}

	/**
	 * Mark what an Undo just moved to the trash, having created it, as StageBridge's own Undo (KeepsRemoved::mark_undone()).
	 * The item remembers it, so the mark is recorded again once the Undo removed all it removes (refresh_undone()).
	 *
	 * @param JobItem         $item    Item.
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 */
	private static function mark_undone( JobItem $item, ResourceAdapter $adapter, string $key ): void {
		if ( $adapter instanceof KeepsRemoved && $adapter->keeps_removed() && $adapter->kept_removed( $key ) ) {
			$adapter->mark_undone( $key );
			$item->result['undone_key'] = $key;
		}
	}

	/**
	 * Once every item ran, whether what this Undo made again is whole (MissesAfterUndo): a picture's file may
	 * come back with another item. One that is not is reported as failed, so the Undo never says it is all done.
	 *
	 * @param Job                 $job     Rollback job.
	 * @param SyncContext         $context Context.
	 * @param callable(int): bool $more    Whether the request may go on after this many.
	 * @return bool Whether all of them were looked at.
	 */
	private function check_made_again( Job $job, SyncContext $context, callable $more ): bool {
		if ( empty( $job->metrics[ self::MADE_AGAIN ] ) ) {
			return true;
		}
		$count = 0;
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $this->jobs, $job->id, array( ItemStatus::COMMITTED, ItemStatus::FAILED ) ) as $item ) {
			// A request that died right after making it had not noted its key yet: its identity has it.
			$key = empty( $item->result[ self::MADE_AGAIN ] ) ? null : $item->result['local_key'] ?? $context->destination()->identities()->local_key_for( $item->uuid );
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( $count > 0 && ! $more( $count ) ) {
				return false;
			}
			++$count;
			$adapter = $context->destination()->adapters()->get( $item->type );
			$fields  = null === $adapter ? '' : $this->fields_back( $item, $adapter, $key );
			if ( null === $fields ) {
				$this->jobs->save_item( $item );
				return false;
			}
			unset( $item->result[ self::MADE_AGAIN ], $item->result[ self::FIELDS ], $item->result[ self::FIELDS_TAKEN ], $item->result[ self::FIELDS_TRIED ], $item->result[ self::OWN_STATE ], $item->result[ self::OWN_BEGUN ] );
			if ( ItemStatus::FAILED === $item->status ) {
				// It says already why it failed.
				$this->jobs->save_item( $item );
				continue;
			}
			$missing = $adapter instanceof \StageBridge\Kernel\Contracts\MissesAfterUndo ? $adapter->missing_after_undo( $key ) : null;
			$missing = trim( (string) $missing . ' ' . $fields );
			if ( '' !== $missing ) {
				$this->fail( $item, self::ERROR_INCOMPLETE, $missing, true );
				$job->metrics[ self::INCOMPLETE ] = (int) ( $job->metrics[ self::INCOMPLETE ] ?? 0 ) + 1;
				continue;
			}
			$this->jobs->save_item( $item );
		}
		unset( $job->metrics[ self::MADE_AGAIN ] );
		return true;
	}

	/**
	 * The payload of a resource with which no visitor can open it, null when none can open this one anyway.
	 *
	 * @param ResourceAdapter      $adapter Adapter.
	 * @param array<string, mixed> $payload Payload, with the recovery material of a copy or without.
	 * @return array<string, mixed>|null
	 */
	private static function closed_form( ResourceAdapter $adapter, array $payload ): ?array {
		return $adapter instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors ? $adapter->closed_form( $payload ) : null;
	}

	/**
	 * Whether visitors could open what an entry's copy makes again.
	 *
	 * @param CheckpointEntry $entry   Entry.
	 * @param ResourceAdapter $adapter Adapter.
	 */
	private function would_open( CheckpointEntry $entry, ResourceAdapter $adapter ): bool {
		return null !== $this->closed_fingerprint( $entry, $adapter );
	}

	/**
	 * Fingerprint of what an entry's copy makes again while no visitor can open it, null when none could anyway.
	 *
	 * @param CheckpointEntry $entry   Entry.
	 * @param ResourceAdapter $adapter Adapter.
	 */
	private function closed_fingerprint( CheckpointEntry $entry, ResourceAdapter $adapter ): ?string {
		if ( null === $entry->recovery_ref() || ! $adapter instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors ) {
			return null;
		}
		try {
			$closed = self::closed_form( $adapter, $this->recovery->load( (string) $entry->recovery_ref() )['payload'] );
		} catch ( CorruptRecoveryCopy $e ) {
			// The Undo of it fails, and says so.
			return null;
		}
		unset( $closed[ Executor::RECOVERY_MATERIAL ] );
		return null === $closed ? null : Fingerprint::of( $closed );
	}

	/**
	 * Where visitors come upon each thing an Undo keeps private, from what the same Undo puts back: the homepage, a
	 * setting or a menu link that names it.
	 *
	 * @param Job $job Undo.
	 * @return array<string, list<array{as: string, name: string, key: string}>> Uses by resource UUID.
	 */
	public function uses_of_private( Job $job ): array {
		$private = array();
		$names   = array();
		foreach ( $this->jobs instanceof IteratesItems ? $this->jobs->each_item( $job->id ) : $this->jobs->items( $job->id ) as $item ) {
			if ( self::stays_private( $item ) ) {
				$private[ $item->uuid ] = array();
			} elseif ( in_array( $item->type, array( 'option', \StageBridge\WordPress\References::TYPE_MENU_ITEM ), true )
				&& in_array( $item->status, array( ItemStatus::PENDING, ItemStatus::APPLYING, ItemStatus::COMMITTED ), true ) && null !== $item->plan_string( 'checkpoint_ref' ) ) {
				$names[] = array( $item->type, (string) $item->plan_string( 'checkpoint_ref' ) );
			}
		}
		foreach ( array() === $private ? array() : $names as list( $type, $reference ) ) {
			try {
				$payload = $this->recovery->load( $reference )['payload'];
			} catch ( CorruptRecoveryCopy $e ) {
				continue;
			}
			$option = 'option' === $type ? (string) ( $payload['name'] ?? '' ) : '';
			foreach ( (array) ( $payload[ 'option' === $type ? 'value' : 'object_ref' ] ?? array() ) as $uuid ) {
				if ( is_string( $uuid ) && isset( $private[ $uuid ] ) ) {
					$private[ $uuid ][] = array(
						'as'   => '' === $option ? 'menu' : UsedByNow::ROLES[ $option ] ?? 'setting',
						'name' => '',
						'key'  => $option,
					);
				}
			}
		}
		return array_filter( $private );
	}

	/**
	 * Fingerprint of the private form in which an Undo made an item again, or an empty text when it did not. While the
	 * item reads the same, nobody published or changed it since.
	 *
	 * @param JobItem $item Item of an Undo.
	 */
	public static function made_private( JobItem $item ): string {
		return is_string( $item->result[ self::CLOSED ] ?? null ) ? $item->result[ self::CLOSED ] : '';
	}

	/**
	 * Whether an item is made again as private: so far as the review knows, or as it was done.
	 *
	 * @param JobItem $item Item.
	 */
	public static function stays_private( JobItem $item ): bool {
		return in_array( $item->status, array( ItemStatus::COMMITTED, ItemStatus::FAILED ), true ) || self::ERROR_INCOMPLETE === $item->error ? isset( $item->result[ self::CLOSED ] ) : ! empty( $item->plan[ self::CLOSES ] ) && empty( $item->plan[ self::OPENS ] );
	}

	/**
	 * Whether writing a resource that is not there makes a new row, and fields StageBridge does not know went with the old one.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string|null     $key     Local key it had.
	 */
	private static function made_anew( ResourceAdapter $adapter, ?string $key ): bool {
		return $adapter instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields && $adapter->keeps_unknown_fields()
			&& ( null === $key || ! $adapter->keeps_row( $key ) );
	}

	/**
	 * Whether undoing a removal makes a new row now, because nothing of the old one is left in the trash.
	 *
	 * @param SyncContext     $context Context.
	 * @param CheckpointEntry $entry   Entry of a removal whose resource is still gone.
	 */
	public static function makes_again( SyncContext $context, CheckpointEntry $entry ): bool {
		$adapter = self::RECREATE === $entry->action() ? $context->destination()->adapters()->get( $entry->type() ) : null;
		return null !== $adapter && self::made_anew( $adapter, self::current_key( $context, $entry ) );
	}

	/**
	 * The fields StageBridge does not know that an item's copy holds.
	 *
	 * @param JobItem $item Item.
	 * @return list<array{0: string, 1: string|null}>
	 */
	private function kept_fields( JobItem $item ): array {
		return array_values( (array) ( $this->material_of( $item )[ Executor::UNKNOWN_FIELDS ] ?? array() ) );
	}

	/**
	 * Recovery material of the copy an item is put back from.
	 *
	 * @param JobItem $item Item.
	 * @return array<string, mixed>
	 */
	private function material_of( JobItem $item ): array {
		$copy = $this->recovery->load( (string) $item->plan_string( 'checkpoint_ref' ) );
		return (array) ( $copy['payload'][ Executor::RECOVERY_MATERIAL ] ?? array() );
	}

	/**
	 * Right after a resource was made again: what other plugins put in such fields meanwhile makes room for its own.
	 * The fields themselves go back at the end (fields_back()), when what the job knows is all written. Those of a menu
	 * link go back at once.
	 *
	 * @param JobItem         $item      Item.
	 * @param ResourceAdapter $adapter   Adapter.
	 * @param string          $key       Its new local key.
	 * @param bool            $just_made Whether this request made it.
	 */
	private function clear_fields( JobItem $item, ResourceAdapter $adapter, string $key, bool $just_made ): void {
		if ( ( $item->result[ self::FIELDS ] ?? 0 ) < 1 || ! $adapter instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields ) {
			return;
		}
		$kept = array();
		try {
			$kept = $this->kept_fields( $item );
			$free = $adapter->clear_unknown_fields( $key, $kept, $just_made );
		} catch ( \Exception $e ) {
			// The resource itself is back. What this leaves is said at the end.
			$free = false;
		}
		if ( ! $free ) {
			$item->result[ self::FIELDS_TAKEN ] = true;
		}
		if ( \StageBridge\WordPress\References::TYPE_MENU_ITEM !== $item->type || array() === $kept ) {
			return;
		}
		try {
			// One of them can hide the link from visitors, and it is in its menu now. No other item reads them, so they
			// need not wait for the end, which an Undo that stops part way does not reach.
			$adapter->restore_unknown_fields( $key, $kept );
			if ( $free ) {
				$item->result[ self::FIELDS ] = 0;
			}
		} catch ( \Exception $e ) {
			// Tried again at the end, which also says when they stay away.
			return;
		}
	}

	/**
	 * Put the fields StageBridge does not know back on a resource this Undo made again, and what is the site's own (RestoresOwnState).
	 *
	 * @param JobItem         $item    Item. Its result is updated, not saved.
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 * @return string|null What a person should know, '' when all is well, null to try again with the next request.
	 */
	private function fields_back( JobItem $item, ResourceAdapter $adapter, string $key ): ?string {
		$kept = (int) ( $item->result[ self::FIELDS ] ?? 0 );
		if ( 0 === $kept || ! $adapter instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields || null === $adapter->fingerprint( $key ) ) {
			return '';
		}
		if ( $adapter instanceof \StageBridge\Kernel\Contracts\RestoresOwnState && ! isset( $item->result[ self::OWN_STATE ] ) ) {
			$again = ! empty( $item->result[ self::OWN_BEGUN ] );
			$said  = null;
			try {
				$material = $this->material_of( $item );
				if ( ! $again ) {
					// Saved first: a request that dies in it may have put the stock back, and the last one can be sold since.
					$item->result[ self::OWN_BEGUN ] = true;
					$this->jobs->save_item( $item );
				}
				// Without that note nothing is stored: the next request could not know of it.
				$noted = $again || ! $this->jobs instanceof \StageBridge\Kernel\Contracts\ConfirmsSaves || $this->jobs->last_save_stored();
				$said  = $noted ? $adapter->restore_own_state( $key, $material, $again ) : null;
				if ( null === $said && ! $again ) {
					unset( $item->result[ self::OWN_BEGUN ] );
				}
			} catch ( \Exception $e ) {
				$said = null;
			}
			if ( null === $said ) {
				return $this->tries_left( $item ) ? null : __( 'It is back, but its stock could not be put back. Check its stock.', 'stagebridge' );
			}
			// Kept, so another attempt at the fields below never writes over a sale made since.
			$item->result[ self::OWN_STATE ] = $said;
		}
		$said = $this->unknown_fields_back( $item, $adapter, $key, $kept );
		return null === $said ? null : trim( (string) ( $item->result[ self::OWN_STATE ] ?? '' ) . ' ' . $said );
	}

	/**
	 * Count a failed attempt of fields_back().
	 *
	 * @param JobItem $item Item. Its result is updated, not saved.
	 * @return bool Whether the next request tries again.
	 */
	private function tries_left( JobItem $item ): bool {
		$item->result[ self::FIELDS_TRIED ] = (int) ( $item->result[ self::FIELDS_TRIED ] ?? 0 ) + 1;
		return $item->result[ self::FIELDS_TRIED ] < self::FIELDS_TRIES;
	}

	/**
	 * Put only the fields StageBridge does not know back.
	 *
	 * @param JobItem                                          $item    Item. Its result is updated, not saved.
	 * @param \StageBridge\Kernel\Contracts\KeepsUnknownFields $adapter Adapter.
	 * @param string                                           $key     Local key.
	 * @param int                                              $kept    How many the copy holds, -1 when it never held them.
	 * @return string|null As fields_back().
	 */
	private function unknown_fields_back( JobItem $item, \StageBridge\Kernel\Contracts\KeepsUnknownFields $adapter, string $key, int $kept ): ?string {
		if ( $kept < 0 ) {
			return __( 'It is back, but without the fields other plugins kept on it, such as a picture or an icon, if it had any. The copy was made by an earlier version of StageBridge, which did not keep them. Open it and check it.', 'stagebridge' );
		}
		try {
			$adapter->restore_unknown_fields( $key, $this->kept_fields( $item ) );
		} catch ( \Exception $e ) {
			return $this->tries_left( $item ) ? null : __( 'It is back, but not all fields other plugins kept on it, such as a picture or an icon, could be put back. Open it and check it.', 'stagebridge' );
		}
		return empty( $item->result[ self::FIELDS_TAKEN ] ) ? '' : __( 'It is back, but the Undo was interrupted, and some fields other plugins keep on it, such as a picture or an icon, may differ from before. Open it and check it.', 'stagebridge' );
	}

	/**
	 * Once every item ran, record again the marks of what this Undo trashed having created it (R1-2): removing a
	 * category or media the deployment created changes the posts that held them, after they were marked.
	 * Budgeted and resumable; a mark is recorded again only while its post is still in the trash this Undo
	 * put it in (KeepsRemoved::refresh_undone()), so running it again changes nothing.
	 *
	 * @param Job                 $job     Rollback job.
	 * @param SyncContext         $context Context.
	 * @param callable(int): bool $more    Whether the request may go on after this many.
	 * @return bool Whether every mark is recorded again.
	 */
	private function refresh_undone( Job $job, SyncContext $context, callable $more ): bool {
		$done = (int) ( $job->metrics[ self::UNDONE_REFRESHED ] ?? 0 );
		if ( $done < 0 ) {
			return true;
		}
		$count = 0;
		$group = array();
		if ( $this->jobs instanceof IteratesItems ) {
			// In run order a page at a time: a large undo never holds all its items for this.
			$items = $this->jobs->each_item( $job->id );
		} else {
			$items = $this->jobs->items( $job->id, array( ItemStatus::COMMITTED ) );
			usort(
				$items,
				static function ( JobItem $a, JobItem $b ): int {
					return $a->seq <=> $b->seq;
				}
			);
		}
		foreach ( $items as $item ) {
			$key = $item->result['undone_key'] ?? null;
			if ( ItemStatus::COMMITTED !== $item->status || $item->seq <= $done || ! is_string( $key ) || '' === $key ) {
				continue;
			}
			// Items of one type that follow each other are done together. The order stays.
			if ( array() !== $group && ( count( $group ) >= self::UNDONE_GROUP || $group[0]->type !== $item->type ) ) {
				if ( ! $this->refresh_group( $job, $context, $group, $more, $count ) ) {
					return false;
				}
				$group = array();
			}
			$group[] = $item;
		}
		if ( array() !== $group && ! $this->refresh_group( $job, $context, $group, $more, $count ) ) {
			return false;
		}
		$job->metrics[ self::UNDONE_REFRESHED ] = -1;
		return true;
	}

	/**
	 * Record the marks of some items of one type again (refresh_undone()), and note the last one done.
	 *
	 * @param Job                 $job     Job. Its metrics are updated, not saved.
	 * @param SyncContext         $context Context.
	 * @param JobItem[]           $items   Items in run order, each with its undone key.
	 * @param callable(int): bool $more    Whether the request may go on after this many.
	 * @param int                 $count   Items done in this request, raised by those done here.
	 * @return bool Whether all of them are done.
	 */
	private function refresh_group( Job $job, SyncContext $context, array $items, callable $more, int &$count ): bool {
		$adapter = $context->destination()->adapters()->get( $items[0]->type );
		$adapter = $adapter instanceof KeepsRemoved && $adapter->keeps_removed() ? $adapter : null;
		$keys    = array();
		foreach ( $items as $item ) {
			$keys[] = (string) $item->result['undone_key'];
		}
		$asked = $count;
		$go_on = static function () use ( $more, &$asked ): bool {
			if ( $asked > 0 && ! $more( $asked ) ) {
				return false;
			}
			++$asked;
			return true;
		};
		if ( $adapter instanceof \StageBridge\Kernel\Contracts\RefreshesUndoneTogether ) {
			$done = $adapter->refresh_undone_together( $keys, $go_on );
		} else {
			$done = 0;
			foreach ( $keys as $key ) {
				if ( ! $go_on() ) {
					break;
				}
				if ( null !== $adapter ) {
					$adapter->refresh_undone( $key );
				}
				++$done;
			}
		}
		if ( $done > 0 ) {
			$job->metrics[ self::UNDONE_REFRESHED ] = $items[ $done - 1 ]->seq;
			$count                                 += $done;
		}
		return $done >= count( $items );
	}

	/**
	 * Whether an earlier attempt of an item stopped inside KeepsRemoved::restore_removed() and left the
	 * resource as only it leaves it (KeepsRemoved::resumes_restore()), read against the item's own copy.
	 *
	 * @param JobItem         $item    Item.
	 * @param ResourceAdapter $adapter Adapter.
	 * @param string          $key     Local key.
	 * @param string          $target  Checkpoint fingerprint.
	 */
	private function resumes_restore( JobItem $item, ResourceAdapter $adapter, string $key, string $target ): bool {
		$ref = $item->plan_string( 'checkpoint_ref' );
		if ( ! $adapter instanceof KeepsRemoved || null === $ref ) {
			return false;
		}
		$copy  = $this->recovery->load( $ref );
		$plain = KeptRemoved::comparable( $copy['payload'] );
		unset( $plain[ Executor::RECOVERY_MATERIAL ] );
		if ( $copy['uuid'] !== $item->uuid || Fingerprint::of( $plain ) !== ( $item->plan_string( 'original_checkpoint' ) ?? $target ) ) {
			// Checked again, and refused, before anything is written.
			return false;
		}
		return $adapter->resumes_restore( $key, $plain, $item->operation_id );
	}

	/**
	 * What to say about a resource an earlier attempt of this item brought back under another address before its request
	 * died: its own belongs to something else. Null when it has its own address, or nothing holds that one.
	 *
	 * @param JobItem         $item    Item, whose resource was not in use at the review.
	 * @param ResourceAdapter $adapter Destination adapter.
	 * @param string          $key     Local key.
	 * @param SyncContext     $context Context.
	 */
	private function back_elsewhere( JobItem $item, ResourceAdapter $adapter, string $key, SyncContext $context ): ?string {
		$ref = $item->plan_string( 'checkpoint_ref' );
		if ( null === $ref || ! $adapter instanceof \StageBridge\Kernel\Contracts\ChecksAddress || null !== TakenAddress::left( $item, $adapter, $key ) ) {
			return null;
		}
		try {
			$copy = $this->recovery->load( $ref );
		} catch ( CorruptRecoveryCopy $e ) {
			return null;
		}
		$found = $adapter->export( $key );
		if ( $copy['uuid'] !== $item->uuid || ! isset( $copy['payload']['slug'], $found['slug'] ) || $copy['payload']['slug'] === $found['slug'] ) {
			return null;
		}
		$payload = $copy['payload'];
		unset( $payload[ Executor::RECOVERY_MATERIAL ] );
		if ( $adapter instanceof \StageBridge\Kernel\Contracts\LegacyPayload ) {
			$payload = $adapter->portable_payload( $payload );
		}
		$holder = TakenAddress::holder( $adapter, $item, $key, $payload );
		if ( null === $holder ) {
			return null;
		}
		$text   = self::back_under( $item, (string) $found['slug'], $holder, $context );
		$target = $item->result['kept_target'] ?? $item->plan_string( 'checkpoint_fingerprint' );
		if ( Fingerprint::of( array_merge( $found, array( 'slug' => $payload['slug'] ) ) ) !== $target ) {
			$text .= ' ' . __( 'It is not the same as before yet, because the Undo was interrupted or someone edited it. Open it and check it.', 'stagebridge' );
		}
		return $text;
	}

	/**
	 * That a resource is back under another address, and what has its own, for people.
	 *
	 * @param JobItem              $item    Item.
	 * @param string               $slug    Address it has now.
	 * @param array<string, mixed> $holder  Holder of its own address (TakenAddress::holder()).
	 * @param SyncContext          $context Context.
	 * @phpstan-param Holder $holder
	 */
	private static function back_under( JobItem $item, string $slug, array $holder, SyncContext $context ): string {
		/* translators: 1: title of a page or another item, 2: address (slug) it has now, such as about-us-2. */
		$back = sprintf( __( '"%1$s" is back under the address "%2$s".', 'stagebridge' ), (string) $item->plan_string( 'label' ), urldecode( $slug ) );
		return $back . ' ' . TakenAddress::message( $holder, $context->destination()->name(), true );
	}

	/**
	 * Reset the stored bucket summaries of a type, once per request.
	 *
	 * Bucket summaries only let the planner skip a bucket whose resources all
	 * matched the baseline. Rollback rewrites per resource baselines, so the
	 * summaries of the type must go before the first rewrite.
	 *
	 * @param Job         $job     Rollback job.
	 * @param string      $type    Resource type.
	 * @param SyncContext $context Context.
	 */
	private function reset_buckets( Job $job, string $type, SyncContext $context ): void {
		if ( isset( $this->buckets_reset[ $type ] ) ) {
			return;
		}
		$baseline = $context->baseline();
		$stale    = array();
		foreach ( $baseline->for_type( $type . Planner::BUCKET_TYPE_SUFFIX ) as $entry ) {
			if ( ! $entry->is_tombstoned() ) {
				$stale[] = $entry;
			}
		}
		foreach ( $stale as $entry ) {
			$baseline->commit( BaselineEntry::tombstone( $entry->uuid(), $entry->type(), $entry->fingerprint(), $job->id ) );
		}
		$this->buckets_reset[ $type ] = true;
	}

	/**
	 * Destination local key of a checkpoint entry now.
	 *
	 * @param SyncContext     $context Context.
	 * @param CheckpointEntry $entry   Entry.
	 */
	public static function current_key( SyncContext $context, CheckpointEntry $entry ): ?string {
		$key = $context->destination()->identities()->local_key_for( $entry->uuid() ) ?? $entry->destination_key();
		if ( null === $key && self::REMOVE === $entry->action() ) {
			// Made, but its reads failed until the item was given up (FailedReads): known by the mark of the operation.
			$adapter = $context->destination()->adapter( $entry->type() );
			$key     = $adapter instanceof \StageBridge\Kernel\Contracts\FindsOwnCreation ? $adapter->created_by_operation( $entry->uuid(), $entry->operation_id() ) : null;
		}
		return $key;
	}

	/**
	 * Whether a job, the deployment or this Undo, itself moved a member into or out of the group of the
	 * resource at a local key (LinkOnlyChange::moved_by_job()), read from its items only when asked.
	 *
	 * @param int         $job_id  The deployment, or this Undo.
	 * @param string      $type    Resource type.
	 * @param string      $key     Local key of the resource whose group is compared.
	 * @param SyncContext $context Context.
	 * @return callable(string, bool): bool
	 */
	private function moved_by( int $job_id, string $type, string $key, SyncContext $context ): callable {
		$identities = $context->destination()->identities();
		return LinkOnlyChange::moved_by_job(
			$this->jobs,
			$job_id,
			$type,
			$key,
			static function ( string $member ) use ( $identities, $type ): ?string {
				return $identities->uuid_for( $type, $member );
			}
		);
	}

	/**
	 * Whether a local key now belongs to another identity on the destination.
	 *
	 * @param SyncContext $context Context.
	 * @param string      $type    Resource type.
	 * @param string|null $key     Local key.
	 * @param string      $uuid    Identity being restored.
	 */
	private function taken( SyncContext $context, string $type, ?string $key, string $uuid ): bool {
		if ( null === $key ) {
			return false;
		}
		$other = $context->destination()->identities()->uuid_for( $type, $key );
		return null !== $other && $other !== $uuid;
	}

	/**
	 * Key of the row that took the place of the one an item was kept on. The Elementor design or the SEO fields of a
	 * page have the number of the page. Deleted from the trash for good and made again by an Undo, the page has a new one.
	 *
	 * @param string          $type      Resource type.
	 * @param string          $uuid      Resource UUID.
	 * @param string|null     $reference Its recovery copy.
	 * @param ResourceAdapter $adapter   Its adapter.
	 * @param string          $key       Local key the item had.
	 * @param SyncContext     $context   Context.
	 * @return string|null Null when nothing took its place.
	 */
	private function row_made_again( string $type, string $uuid, ?string $reference, ResourceAdapter $adapter, string $key, SyncContext $context ): ?string {
		if ( null === $reference || null === \StageBridge\Kernel\IdSpaces::space( $type ) || \StageBridge\Kernel\IdSpaces::owns_rows( $type ) ) {
			return null;
		}
		$copy  = $this->recovery->load( $reference );
		$owner = $copy['payload'][ $adapter instanceof \StageBridge\Kernel\Contracts\OverlayAdapter ? $adapter->owner_field() : self::ROW_FIELD ] ?? null;
		if ( $copy['uuid'] !== $uuid || ! is_string( $owner ) || ! Uuid::is_valid( $owner ) ) {
			return null;
		}
		$row = $context->destination()->identities()->local_key_for( $owner );
		return $row === $key ? null : $row;
	}

	/**
	 * UUID and type of the row that something is kept on, such as the page of an Elementor design, or null.
	 *
	 * @param SyncContext $context Context.
	 * @param string      $type    Type of what is kept on it.
	 * @param string      $key     Local key.
	 * @return array{0: string, 1: string}|null
	 */
	private static function row_of( SyncContext $context, string $type, string $key ): ?array {
		foreach ( \StageBridge\Kernel\IdSpaces::types()[ (string) \StageBridge\Kernel\IdSpaces::space( $type ) ] ?? array() as $row ) {
			$uuid = \StageBridge\Kernel\IdSpaces::owns_rows( $row ) ? $context->destination()->identities()->uuid_for( $row, $key ) : null;
			if ( null !== $uuid ) {
				return array( $uuid, $row );
			}
		}
		return null;
	}

	/**
	 * Whether what is kept on a row names one that no resource has any more.
	 *
	 * @param SyncContext $context Context.
	 * @param string      $type    Resource type.
	 * @param string      $key     Local key.
	 */
	private static function row_gone( SyncContext $context, string $type, string $key ): bool {
		return null !== \StageBridge\Kernel\IdSpaces::space( $type ) && ! \StageBridge\Kernel\IdSpaces::owns_rows( $type ) && null === self::row_of( $context, $type, $key );
	}

	/**
	 * Fingerprint of what is kept on a row that was made again, null for nothing but the name of the row itself.
	 *
	 * @param ResourceAdapter $adapter Adapter of what is kept on it.
	 * @param string          $key     Local key.
	 */
	private static function kept_on( ResourceAdapter $adapter, string $key ): ?string {
		$current = $adapter->fingerprint( $key );
		if ( null !== $current && $adapter instanceof \StageBridge\Kernel\Contracts\OverlayAdapter
			&& array() === array_diff_key( $adapter->export( $key ), array( $adapter->owner_field() => true ) ) ) {
			return null;
		}
		return $current;
	}

	/**
	 * What an Undo would put out of sight or replace on a page, although the page reads as one without a design: a
	 * newer design set aside there, or a text changed since the deployment and since this Undo.
	 *
	 * @param Job             $job        Undo.
	 * @param int             $deployment Deployment.
	 * @param string          $type       Type of what goes back.
	 * @param ResourceAdapter $adapter    Its adapter.
	 * @param string          $key        Local key.
	 * @param string|null     $checkpoint Fingerprint of what goes back.
	 * @param SyncContext     $context    Context.
	 * @return string|null Fingerprint of it, null when nothing is lost.
	 */
	private function covers( Job $job, int $deployment, string $type, ResourceAdapter $adapter, string $key, ?string $checkpoint, SyncContext $context ): ?string {
		if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\KeepsUnused || null === $checkpoint || null === \StageBridge\Kernel\IdSpaces::space( $type ) ) {
			return null;
		}
		$covered = array();
		$aside   = $adapter->kept_unused( $key );
		if ( null !== $aside && $aside !== $checkpoint ) {
			$covered[] = $aside;
		}
		$row  = self::row_of( $context, $type, $key );
		$undo = null === $row ? null : $this->jobs->find_item( $job->id, $row[0] );
		if ( null !== $row && ( null === $undo || ! in_array( $undo->status, array_merge( ItemStatus::RUNNABLE, array( ItemStatus::COMMITTED ) ), true ) ) ) {
			// This Undo does not put the page itself back. As the deployment found or left it, nobody changed it since.
			$item  = $this->jobs->find_item( $deployment, $row[0] );
			$entry = null === $item ? null : CheckpointEntry::of( $item );
			$posts = $context->destination()->adapter( $row[1] );
			$text  = null === $entry || self::REOPEN === $entry->action() ? null : $posts->fingerprint( $key );
			if ( null !== $entry && null !== $text && ! in_array( $text, array( $entry->checkpoint_fingerprint(), $entry->deployed_fingerprint() ), true )
				&& $text !== $this->closed_fingerprint( $entry, $posts ) ) {
				$covered[] = $text;
			}
		}
		return array() === $covered ? null : implode( ':', $covered );
	}

	/**
	 * Destination local key of a rollback item: from an earlier attempt, the identity map or the plan.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function item_key( JobItem $item, SyncContext $context ): ?string {
		$key = $item->result['local_key'] ?? null;
		if ( is_string( $key ) ) {
			return $key;
		}
		return $context->destination()->identities()->local_key_for( $item->uuid ) ?? $item->plan_string( 'destination_key' );
	}

	/**
	 * Kernel action that describes a rollback item.
	 *
	 * @param CheckpointEntry $entry Entry.
	 */
	private static function action_of( CheckpointEntry $entry ): string {
		switch ( $entry->action() ) {
			case self::RECREATE:
				return Action::CREATE;
			case self::REMOVE:
				return Action::DELETE;
			case self::REOPEN:
				return Action::ADOPT;
		}
		return Action::UPDATE;
	}

	/**
	 * Fail an item. The baseline is not touched.
	 *
	 * @param JobItem $item       Item.
	 * @param string  $code       Error code.
	 * @param string  $message    Detail.
	 * @param bool    $for_people Whether the message is translated and names no internal detail.
	 */
	private function fail( JobItem $item, string $code, string $message, bool $for_people = false ): void {
		$item->status                  = ItemStatus::FAILED;
		$item->error                   = $code;
		$item->result['error_message'] = $message;
		unset( $item->result['user_facing'] );
		if ( $for_people ) {
			$item->result['user_facing'] = true;
		}
		$this->save_ended( $item );
	}

	/**
	 * Save an item that ended. One that waits under a free address is saved by end_waiting(), with what it leaves.
	 *
	 * @param JobItem $item Item.
	 */
	private function save_ended( JobItem $item ): void {
		if ( ! TakenAddress::waited( $item ) ) {
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Save a waiting item that ended without its own address, whatever ended it, and name what it leaves under the
	 * free address to the person. It ends as failed, so the Undo never says that it did everything.
	 *
	 * @param JobItem     $item    Item that ran.
	 * @param SyncContext $context Context.
	 */
	private function end_waiting( JobItem $item, SyncContext $context ): void {
		if ( ! TakenAddress::waited( $item ) || in_array( $item->status, ItemStatus::RUNNABLE, true ) ) {
			return;
		}
		$left = TakenAddress::left( $item, $context->destination()->adapter( $item->type ), $this->item_key( $item, $context ), ItemStatus::CONFLICT === $item->status ? array() : null );
		// One a person has renamed or deleted since has nothing left to tell: an Undo writes only what was there before.
		if ( null !== $left && ( TakenAddress::trashed( $left ) || '' === $left['since'] ) ) {
			TakenAddress::tell( $item, $left, $context->destination()->name(), true );
		}
		TakenAddress::settle( $item );
		$this->jobs->save_item( $item );
	}

	/**
	 * Load a rollback job.
	 *
	 * @param int $job_id Job ID.
	 * @throws \InvalidArgumentException When it is not a rollback job.
	 */
	private function job( int $job_id ): Job {
		$job = $this->jobs->find( $job_id );
		if ( null === $job || self::JOB_TYPE !== $job->job_type ) {
			throw new \InvalidArgumentException( 'Unknown rollback.' );
		}
		return $job;
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return (int) $this->clock->now();
	}
}
