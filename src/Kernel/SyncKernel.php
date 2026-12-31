<?php
/**
 * The synchronization kernel.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\AddsItems;
use StageBridge\Kernel\Contracts\CommitsBaselines;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Contracts\ResumesPlanning;
use StageBridge\Kernel\Contracts\SealsRecovery;
use StageBridge\Kernel\Jobs\Budget;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\RunnableItems;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Jobs\Progress;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Resources\BaselineEntry;

defined( 'ABSPATH' ) || exit;

/**
 * Plan, review, approve and run sync jobs.
 *
 * Storage agnostic: sites, stores and adapters are passed in through the
 * contracts. The REST job runner (Phase 6) calls step() once per browser
 * request with a fresh budget until the job is finished.
 */
final class SyncKernel {

	/**
	 * Job lease lifetime in seconds. A dead request blocks its job for at most this long.
	 */
	public const JOB_LEASE_TTL = 60;

	/**
	 * Baseline entries of excluded resources one request retires (retire_excluded()).
	 */
	private const RETIRE_BATCH = 500;

	/**
	 * Requests in a row that may stop at the same planning position before the check fails.
	 */
	public const PLAN_TRIES = 3;

	/**
	 * Stored items read per page when planning finishes.
	 */
	private const OUTLINE_PAGE = 1000;

	/**
	 * Items of one type kept whole in memory while a request plans it. A type with more is read back
	 * in outline when planning finishes, like a type an earlier request started: a push to staging of a
	 * 20,000 post site planned in one request otherwise held every item with its plan data (60 MB).
	 */
	public const PLANNED_IN_MEMORY = 2000;

	/**
	 * Finalization phase of a job whose items are terminal while its recovery storage is sealed.
	 */
	public const PHASE_SEAL = 'seal';

	public const DIRECTION_PUSH = 'push';
	public const DIRECTION_PULL = 'pull';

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
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Planner.
	 *
	 * @var Planner
	 */
	private $planner;

	/**
	 * Executor.
	 *
	 * @var Executor
	 */
	private $executor;

	/**
	 * Recovery payload store.
	 *
	 * @var RecoveryStore
	 */
	private $recovery;

	/**
	 * Approved field times loaded once per baseline job and direction of the check.
	 *
	 * @var array<string,array<string,array<string,int>>>
	 */
	private $field_times = array();

	/**
	 * Creation time of each baseline job, loaded once.
	 *
	 * @var array<int|string,int>
	 */
	private $baseline_times = array();

	/**
	 * Direction of each baseline job, loaded with its creation time.
	 *
	 * @var array<int|string,string>
	 */
	private $baseline_ways = array();

	/**
	 * Constructor.
	 *
	 * @param JobStore      $jobs     Job store.
	 * @param LeaseManager  $leases   Leases.
	 * @param RecoveryStore $recovery Recovery copies.
	 * @param Clock         $clock    Clock.
	 */
	public function __construct( JobStore $jobs, LeaseManager $leases, RecoveryStore $recovery, Clock $clock ) {
		$this->recovery = $recovery;
		$this->jobs     = $jobs;
		$this->leases   = $leases;
		$this->clock    = $clock;
		$this->planner  = new Planner();
		$this->executor = new Executor( $jobs, $leases, $recovery );
	}

	/**
	 * Discover, compare and plan a job, then hold it for review.
	 *
	 * Idempotent: the same operation ID returns the same job. A job whose
	 * planning was interrupted is planned again; items already stored are kept.
	 *
	 * When an adapter needs more than one request to discover its resources,
	 * or the budget is spent after a resource type, the job is returned still
	 * in planning with the progress in its metrics. Call plan() again with the
	 * same operation ID to continue.
	 *
	 * With a store that ResumesPlanning, each type's items are stored as soon
	 * as the type is planned and the job keeps a cursor (metrics plan_cursor):
	 * the types, how many are done and how many requests in a row started at
	 * that position. A later request continues with the next type. A type
	 * that a request did not finish, even one that died while storing it, is
	 * discarded and planned again as a whole. A new cursor (or other types)
	 * discards every stored item first. Once every type is stored, the
	 * earlier items are read back in pages without their plan data and put
	 * in run order exactly as one request would (Planner::order()).
	 *
	 * @param SyncContext          $context      Sites and baseline.
	 * @param string               $operation_id Immutable operation ID chosen by the caller.
	 * @param string               $direction    Push or pull, recorded on the job.
	 * @param array<string, mixed> $scope        Scope the caller chose, recorded on a new job. The context decides what is planned.
	 * @param Budget|null          $budget       Limits of this request, null for none: at least one type is planned.
	 * @param float|null           $started      Microtime the request started, now when null.
	 * @param string|null          $owner        Holder of the job lease, renewed before each write; null when the caller holds no lease.
	 * @throws PlanningStalled When three requests in a row stopped at the same place without finishing it.
	 * @throws \InvalidArgumentException When the operation ID or direction is invalid.
	 */
	public function plan( SyncContext $context, string $operation_id, string $direction, array $scope = array(), ?Budget $budget = null, ?float $started = null, ?string $owner = null ): Job {
		$this->executor->begin_request();
		$this->planner->record_converged_with(
			function ( array $items ) use ( $context, $owner ): array {
				return $this->record_converged( $context, $items, $owner );
			}
		);
		$this->planner->adopt_with(
			function ( Job $job, string $type, callable $work ) use ( $context, $owner ): bool {
				return $this->adopt( $context, $job, $type, $work, $owner );
			}
		);
		try {
			return $this->plan_job( $context, $operation_id, $direction, $scope, $budget, $started, $owner );
		} finally {
			$this->planner->record_converged_with( null );
			$this->planner->adopt_with( null );
		}
	}

	/**
	 * Note, for diagnosis, each planning request that loads a paged type's discovery keys
	 * (Planner::note_discovery_with()). A noter that fails never stops planning.
	 *
	 * @param callable|null $noter function ( Job $job, string $type, string $phase, array<string, int> $keys ): void.
	 */
	public function note_discovery_with( ?callable $noter ): void {
		$this->planner->note_discovery_with( $noter );
	}

	/**
	 * Record, as its new baseline, the state of each resource both sites hold alike that differs
	 * from its baseline, so a check plans no item for it (Daniel, 2026-11-30). Nothing changes on
	 * either site and nothing else is written: exactly the baseline entry running the item would
	 * commit (Executor::converged_baseline()), read again under each resource's lease and recorded
	 * only while both sites still hold what was compared. Only while this request holds the job lease
	 * and the job is still planning. Each entry is true
	 * on its own, so a request that dies halfway leaves only correct entries, and a retry records
	 * the same again.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param JobItem[]   $items   Converged items of one job (Executor::records_converged()).
	 * @param string|null $owner   Holder of the job lease, null when the caller holds none.
	 * @return array<string, true> UUIDs recorded.
	 */
	private function record_converged( SyncContext $context, array $items, ?string $owner ): array {
		if ( array() === $items ) {
			return array();
		}
		$job_id = (int) $items[0]->job_id;
		if ( null !== $owner && ! $this->leases->acquire( 'job:' . $job_id, $owner, self::JOB_LEASE_TTL, $job_id ) ) {
			return array();
		}
		// Each resource is held as a pull or an undo holds it while writing it (Executor::lease_key()), so
		// none of them can write it between the reads below and the record. One another job holds stays an item.
		$holder = $owner ?? 'plan:' . $job_id;
		$held   = array();
		$found  = array();
		try {
			foreach ( $items as $item ) {
				if ( $item->job_id !== $job_id ) {
					continue;
				}
				$lease = Executor::lease_key( $context->pair_id(), $item->uuid );
				if ( ! $this->leases->acquire( $lease, $holder, Executor::RESOURCE_LEASE_TTL, $job_id ) ) {
					continue;
				}
				$held[] = $lease;
				// Read again under the lease.
				$entry = $this->executor->converged_baseline( $item, $context );
				if ( null !== $entry ) {
					$found[ $item->uuid ] = $entry;
				}
			}
			$job = $this->jobs->find( $job_id );
			if ( array() === $found || null === $job || JobStatus::PLANNING !== $job->status ) {
				// A check discarded meanwhile records nothing: what it read may be out of date.
				return array();
			}
			$baseline = $context->baseline();
			if ( $baseline instanceof CommitsBaselines ) {
				$baseline->commit_many( array_values( $found ) );
			} else {
				foreach ( $found as $entry ) {
					$baseline->commit( $entry );
				}
			}
		} finally {
			foreach ( $held as $lease ) {
				$this->leases->release( $lease, $holder );
			}
		}
		return array_fill_keys( array_map( 'strval', array_keys( $found ) ), true );
	}

	/**
	 * Adopt a type for the pair (Planner::adopt()) while holding it, so two plannings, a check and a
	 * deployment, never pair its resources at the same time. A type another planning holds is tried
	 * again in a later request.
	 *
	 * @param SyncContext $context Sites.
	 * @param Job         $job     Job being planned.
	 * @param string      $type    Resource type.
	 * @param callable    $work    The adoption, returning whether it adopted the type.
	 * @param string|null $owner   Holder of the job lease, null when the caller holds none.
	 * @throws IncompleteWork When another planning holds the type.
	 */
	private function adopt( SyncContext $context, Job $job, string $type, callable $work, ?string $owner ): bool {
		$key    = 'adopt:' . $context->pair_id() . ':' . $type;
		$holder = $owner ?? 'plan:' . $job->id;
		if ( ! $this->leases->acquire( $key, $holder, Executor::RESOURCE_LEASE_TTL, $job->id ) ) {
			throw new IncompleteWork( 'adopting', array( 'type' => $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Progress kept in the job, never rendered as HTML.
		}
		try {
			return (bool) $work();
		} finally {
			$this->leases->release( $key, $holder );
		}
	}

	/**
	 * Plan a job (plan()).
	 *
	 * @param SyncContext          $context      Sites and baseline.
	 * @param string               $operation_id Immutable operation ID chosen by the caller.
	 * @param string               $direction    Push or pull, recorded on the job.
	 * @param array<string, mixed> $scope        Scope the caller chose.
	 * @param Budget|null          $budget       Limits of this request.
	 * @param float|null           $started      Microtime the request started.
	 * @param string|null          $owner        Holder of the job lease.
	 * @throws PlanningStalled When three requests in a row stopped at the same place without finishing it.
	 * @throws \InvalidArgumentException When the operation ID or direction is invalid.
	 */
	private function plan_job( SyncContext $context, string $operation_id, string $direction, array $scope, ?Budget $budget, ?float $started, ?string $owner ): Job {
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new \InvalidArgumentException( 'Operation IDs must be UUIDs.' );
		}
		if ( self::DIRECTION_PUSH !== $direction && self::DIRECTION_PULL !== $direction ) {
			throw new \InvalidArgumentException( 'Direction must be push or pull.' );
		}

		$job = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $job && JobStatus::PLANNING !== $job->status ) {
			return $job;
		}

		if ( null === $job ) {
			$job        = new Job( $operation_id, $context->pair_id(), $direction, $this->now() );
			$job->scope = $scope;
			$job        = $this->jobs->create( $job );
		}

		$times_loader = function ( string $type, array $entries ) use ( $direction ): array {
			$needed = array();
			foreach ( $entries as $entry ) {
				$key = $entry->job_id() . ':' . $type . ':' . $direction;
				if ( ! isset( $this->field_times[ $key ][ $entry->uuid() ] ) ) {
					$needed[ $entry->job_id() ][] = $entry->uuid();
				}
			}
			foreach ( $needed as $id => $uuids ) {
				$key     = $id . ':' . $type . ':' . $direction;
				$results = $this->jobs->results_for_resources( $id, $type, $uuids );
				if ( ! isset( $this->baseline_times[ $id ] ) ) {
					// When the baseline was recorded: the time fields it has no hash for are judged from.
					$recorded                    = $this->jobs->find( (int) $id );
					$this->baseline_times[ $id ] = null === $recorded ? 0 : (int) $recorded->created_at;
					$this->baseline_ways[ $id ]  = null === $recorded ? '' : $recorded->direction;
				}
				foreach ( $uuids as $uuid ) {
					$this->field_times[ $key ][ $uuid ] = (array) ( $results[ $uuid ]['baseline_field_times'] ?? array( '*' => 0 ) );
					// A rewritten baseline that still lacks fields carries their original time.
					if ( ! isset( $this->field_times[ $key ][ $uuid ][ FieldSelection::SINCE ] ) ) {
						$this->field_times[ $key ][ $uuid ][ FieldSelection::SINCE ] = $this->baseline_times[ $id ];
					}
					// Half made there (finish() takes the mark of a whole one away): that job's source has it whole. Or a
					// later job that left some of it open says which way it was going.
					$way = (string) ( $results[ $uuid ][ Executor::HALF_MADE ] ?? ( empty( $results[ $uuid ]['partial_create'] ) ? '' : $this->baseline_ways[ $id ] ) );
					if ( in_array( $way, array( self::DIRECTION_PUSH, self::DIRECTION_PULL ), true ) ) {
						$this->field_times[ $key ][ $uuid ][ FieldSelection::HALF_MADE ] = $way === $direction ? FieldSelection::WHOLE_ON_SOURCE : FieldSelection::WHOLE_ON_DESTINATION;
					}
				}
			}
			$times = array();
			foreach ( $entries as $entry ) {
				$times[ $entry->uuid() ] = $this->field_times[ $entry->job_id() . ':' . $type . ':' . $direction ][ $entry->uuid() ];
			}
			return $times;
		};

		$store = $this->jobs;
		if ( ! $store instanceof ResumesPlanning ) {
			try {
				$items = $this->planner->plan( $context, $job, array(), $times_loader );
			} catch ( IncompleteWork $e ) {
				// Discovery needs another request, for example to finish hashing large files.
				$job->metrics['planning'] = $e->progress();
				// Only while still in planning: a check discarded meanwhile stays discarded.
				return $this->jobs->save_if_status( $job, JobStatus::PLANNING ) ? $job : $this->job( $job->id );
			}
			return $this->hold_for_review( $job, $items, true );
		}

		$started = $started ?? microtime( true );
		$refused = self::refused( $store, $context );
		$types   = $context->shared_types();
		if ( ! $this->holds( $job, $owner ) ) {
			return $this->job( $job->id );
		}
		$cursor = $job->metrics['plan_cursor'] ?? null;
		if ( ! is_array( $cursor ) || array_values( array_map( 'strval', (array) ( $cursor['types'] ?? array() ) ) ) !== $types ) {
			// A new plan, or the sites offer other types than when planning started: whatever an earlier
			// plan of this job stored goes, numbered or not, so no stale row is kept or run.
			$store->discard_all( $job->id );
			self::require_answers( $store, $context, $refused );
			$this->planner->begin( $job );
			$cursor = array(
				'types' => $types,
				'done'  => 0,
			);
		}
		$tries = (int) ( $cursor['tries'] ?? 0 );
		if ( $tries >= self::PLAN_TRIES ) {
			$stalled_type = (string) ( $types[ (int) ( $cursor['done'] ?? 0 ) ] ?? '' );
			$stalled_page = (array) ( $cursor['page'] ?? array() );
			throw new PlanningStalled( 'Planning was stopped at the same place in three requests in a row.', $stalled_type, $stalled_page ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		// Counted before the work starts: a request the host stops never sets it back.
		$cursor['tries']             = $tries + 1;
		$job->metrics['plan_cursor'] = $cursor;
		// What an earlier request's fatal error said is about that request: this one says its own, if it dies.
		foreach ( array( 'plan_fatal_memory', 'plan_fatal_text', 'plan_fatal_where', 'plan_read_failure' ) as $metric ) {
			unset( $job->metrics[ $metric ] );
		}
		if ( ! $this->save_planning( $job ) ) {
			return $this->job( $job->id );
		}

		$first    = (int) ( $cursor['done'] ?? 0 );
		$position = (array) ( $cursor['page'] ?? array() );
		$after    = (int) ( $cursor['after'] ?? 0 );
		// A type an earlier request started is read back from the store at the end; types this request
		// planned from their first page stay in memory, unless a late group hold changed stored items.
		$resumed  = array() !== $position;
		$planned  = array();
		$readback = array();
		$total    = count( $types );
		$pages    = 0;
		$index    = $first;
		$this->planner->begin_request();
		while ( $index < $total ) {
			if ( $pages > 0 && null !== $budget && $budget->is_exhausted( microtime( true ) - $started, $pages ) ) {
				$job->metrics['planning'] = array(
					'stage' => 'comparing',
					'done'  => $index,
					'total' => $total,
				);
				return $this->save_planning( $job ) ? $job : $this->job( $job->id );
			}
			$type = $types[ $index ];
			if ( 0 === $pages ) {
				// Whatever a request that died before finishing this page stored of it. Earlier pages stay.
				$store->discard_planned( $job->id, $type, $after );
			}
			$metrics = $job->metrics;
			try {
				$page = $this->planner->pages( $context, $type )
					? $this->planner->plan_page( $context, $job, $type, $position, $times_loader )
					: array(
						'items' => $this->planner->plan_one( $context, $job, $type, $times_loader ),
						'next'  => null,
						'late'  => array(),
					);
			} catch ( IncompleteWork $e ) {
				// Discovery needs another request, for example to finish hashing large files. The page is
				// planned again, so nothing it noted (left out counts) is kept. What adoption gave each type
				// before it is kept: its identities are written, so the check's later requests read no keys. Not when
				// the database refused something this request read: the next request adopts again, with every answer.
				$adopted      = $job->metrics[ Planner::ADOPTED_AHEAD ] ?? null;
				$job->metrics = $metrics;
				if ( null !== $adopted && self::refused( $store, $context ) === $refused ) {
					$job->metrics[ Planner::ADOPTED_AHEAD ] = $adopted;
				}
				$job->metrics['planning']             = $e->progress();
				$job->metrics['plan_cursor']['tries'] = 0;
				return $this->save_planning( $job ) ? $job : $this->job( $job->id );
			}
			if ( ! $this->holds( $job, $owner ) ) {
				return $this->job( $job->id );
			}
			$this->store_items( $page['items'] );
			if ( empty( $job->metrics[ GroupFollowers::METRIC ] ) && GroupFollowers::leads( $context, $page['items'] ) ) {
				// Saved with the cursor below: ordering then reads the linked items whole (GroupFollowers::tie()).
				$job->metrics[ GroupFollowers::METRIC ] = true;
			}
			++$pages;
			if ( ( $index === $first && $resumed ) || isset( $readback[ $type ] ) ) {
				$readback[ $type ] = true;
			} elseif ( count( $planned[ $type ] ?? array() ) + count( $page['items'] ) > self::PLANNED_IN_MEMORY ) {
				// Stored already: read back in outline at the end instead of held whole.
				$readback[ $type ] = true;
				unset( $planned[ $type ] );
			} else {
				foreach ( $page['items'] as $item ) {
					$planned[ $type ][] = $item;
				}
			}
			if ( null === $page['next'] ) {
				if ( array() !== $page['late'] ) {
					if ( ! $this->holds( $job, $owner ) ) {
						return $this->job( $job->id );
					}
					$this->hold_late( $store, $context, $job, $type, $page['late'] );
					$readback[ $type ] = true;
				}
				$job->metrics['plan_cursor'] = array(
					'types' => $types,
					'done'  => $index + 1,
					'tries' => 0,
				);
				++$index;
				$position = array();
				$after    = 0;
			} else {
				$position                    = $page['next'];
				$after                       = $this->last_planned( $store, $job->id, $type, $after );
				$job->metrics['plan_cursor'] = array(
					'types' => $types,
					'done'  => $index,
					'page'  => $position,
					'after' => $after,
					'tries' => 0,
				);
			}
			// Before the job says this page is done: the next request plans it again.
			self::require_answers( $store, $context, $refused );
			if ( ! $this->save_planning( $job ) ) {
				// Discarded while this request planned: it stays discarded.
				return $this->job( $job->id );
			}
		}
		foreach ( array_keys( $readback ) as $type ) {
			unset( $planned[ $type ] );
		}
		$planned = array_merge( array(), ...array_values( $planned ) );

		// Types planned by earlier requests are read back in pages in the order stored (by ID: an
		// interrupted renumbering may have set some seqs), without their plan data; this request's
		// are still in memory.
		$earlier = array_values( array_unique( array_merge( array_slice( $types, 0, $first ), array_keys( $readback ) ) ) );
		$outline = array();
		$after   = 0;
		while ( array() !== $earlier ) {
			$page = $store->planned_outline( $job->id, $earlier, $after, self::OUTLINE_PAGE );
			foreach ( $page as $item ) {
				$outline[] = $item;
				$after     = (int) $item->id;
			}
			if ( count( $page ) < self::OUTLINE_PAGE ) {
				break;
			}
		}

		// Only overlay removals and the owners they follow, children with their parents (ParentFollowers)
		// and members of linked groups (GroupFollowers) need their plan data (Planner::order()).
		$related = ParentFollowers::types( $context, $types ) + ( empty( $job->metrics[ GroupFollowers::METRIC ] ) ? array() : GroupFollowers::types( $context, $types ) );
		$whole   = array();
		$ids     = array();
		foreach ( $outline as $index => $item ) {
			if ( Planner::may_follow( $context, $item ) || isset( $related[ $item->type ] ) ) {
				$ids[ (int) $item->id ] = $index;
			}
		}
		foreach ( $planned as $item ) {
			if ( Planner::may_follow( $context, $item ) || isset( $related[ $item->type ] ) ) {
				$whole[ $item->operation_id ] = true;
			}
		}
		foreach ( $this->load_whole( $store, $job->id, $ids ) as $index => $item ) {
			$outline[ $index ]            = $item;
			$whole[ $item->operation_id ] = true;
		}
		$owners = array();
		foreach ( array_merge( $outline, $planned ) as $item ) {
			if ( isset( $whole[ $item->operation_id ] ) ) {
				$owner_uuid = Planner::owner_of( $context, $item );
				if ( null !== $owner_uuid ) {
					$owners[ $owner_uuid ] = true;
				}
			}
		}
		$ids = array();
		foreach ( $outline as $index => $item ) {
			if ( isset( $owners[ $item->uuid ] ) && ! isset( $whole[ $item->operation_id ] ) ) {
				$ids[ (int) $item->id ] = $index;
			}
		}
		foreach ( $this->load_whole( $store, $job->id, $ids ) as $index => $item ) {
			$outline[ $index ]            = $item;
			$whole[ $item->operation_id ] = true;
		}
		foreach ( $planned as $item ) {
			if ( isset( $owners[ $item->uuid ] ) ) {
				$whole[ $item->operation_id ] = true;
			}
		}

		$all    = array_merge( $outline, $planned );
		$before = array();
		foreach ( $all as $item ) {
			if ( isset( $whole[ $item->operation_id ] ) ) {
				$before[ $item->operation_id ] = self::planned_state( $item );
			}
		}
		$ordered = $this->planner->order( $context, $types, $all );
		if ( ! $this->holds( $job, $owner ) ) {
			return $this->job( $job->id );
		}
		$seq = array();
		foreach ( $ordered as $item ) {
			$seq[ $item->operation_id ] = $item->seq;
			if ( ! isset( $before[ $item->operation_id ] ) || self::planned_state( $item ) === $before[ $item->operation_id ] ) {
				continue;
			}
			// Attached to an owner's removal, or held: Planner::order() gives the same result when repeated.
			$saved = 0 === (int) $item->id ? $this->jobs->find_item( $job->id, $item->uuid ) : $item;
			if ( null !== $saved ) {
				$item->id = $saved->id;
				$this->jobs->save_item( $item );
			}
		}
		$store->renumber( $job->id, $seq );
		self::require_answers( $store, $context, $refused );
		unset( $job->metrics['plan_cursor'], $job->metrics[ GroupFollowers::METRIC ] );

		return $this->hold_for_review( $job, $ordered, false );
	}

	/**
	 * How much of what a check reads and stores the database refused so far in this request.
	 *
	 * @param ResumesPlanning $store   Store.
	 * @param SyncContext     $context Sites and baseline.
	 */
	private static function refused( ResumesPlanning $store, SyncContext $context ): int {
		$count = $store->refused();
		foreach ( array( $context->baseline(), $context->source()->identities(), $context->destination()->identities() ) as $table ) {
			// One table can be several of them, and then counts more than once: only a change of the sum matters.
			$count += $table instanceof Contracts\CountsRefused ? $table->refused() : 0;
		}
		return $count;
	}

	/**
	 * Stop this request when the database refused something it asked or stored since a count. The job stays in
	 * planning and its next request does the work again; after the usual tries the check stops (PlanningStalled).
	 *
	 * @param ResumesPlanning $store   Store.
	 * @param SyncContext     $context Sites and baseline.
	 * @param int             $refused Count before (refused()).
	 * @throws \RuntimeException When there was one.
	 */
	private static function require_answers( ResumesPlanning $store, SyncContext $context, int $refused ): void {
		if ( self::refused( $store, $context ) !== $refused ) {
			throw new \RuntimeException( 'The database refused a part of the plan.' );
		}
	}

	/**
	 * Hold, among a type's stored items, the changes of groups whose conflict
	 * a later page found (Planner::hold_late()), saving only what it changed.
	 *
	 * @param ResumesPlanning $store   Store.
	 * @param SyncContext     $context Sites.
	 * @param Job             $job     Job in planning.
	 * @param string          $type    Resource type.
	 * @param string[]        $late    Groups.
	 */
	private function hold_late( ResumesPlanning $store, SyncContext $context, Job $job, string $type, array $late ): void {
		$after = 0;
		do {
			$outline = $store->planned_outline( $job->id, array( $type ), $after, self::OUTLINE_PAGE );
			$ids     = array();
			foreach ( $outline as $item ) {
				$ids[] = (int) $item->id;
				$after = (int) $item->id;
			}
			if ( array() !== $ids ) {
				foreach ( $this->planner->hold_late( $context, $type, $store->planned_items( $job->id, $ids ), $late ) as $item ) {
					$this->jobs->save_item( $item );
				}
			}
			$full = self::OUTLINE_PAGE === count( $outline );
		} while ( $full );
	}

	/**
	 * The largest ID among a type's stored items, so the next request keeps
	 * every finished page when it discards an unfinished one.
	 *
	 * @param ResumesPlanning $store  Store.
	 * @param int             $job_id Job ID.
	 * @param string          $type   Resource type.
	 * @param int             $after  The largest ID before this page.
	 */
	private function last_planned( ResumesPlanning $store, int $job_id, string $type, int $after ): int {
		do {
			$outline = $store->planned_outline( $job_id, array( $type ), $after, self::OUTLINE_PAGE );
			foreach ( $outline as $item ) {
				$after = max( $after, (int) $item->id );
			}
			$full = self::OUTLINE_PAGE === count( $outline );
		} while ( $full );
		return $after;
	}

	/**
	 * Whether this request still holds the job lease, renewing it. A retry may
	 * have taken the job over once this request ran past its lease: then it
	 * writes nothing more.
	 *
	 * @phpstan-impure
	 *
	 * @param Job         $job   Job.
	 * @param string|null $owner Lease holder, null when the caller holds none.
	 */
	private function holds( Job $job, ?string $owner ): bool {
		return null === $owner || $this->leases->acquire( 'job:' . $job->id, $owner, self::JOB_LEASE_TTL, $job->id );
	}

	/**
	 * Save a job that is still planning, false when it was discarded meanwhile.
	 *
	 * @phpstan-impure
	 *
	 * @param Job $job Job.
	 */
	private function save_planning( Job $job ): bool {
		return $this->jobs->save_if_status( $job, JobStatus::PLANNING );
	}

	/**
	 * Whole items for some outline items, read from the store.
	 *
	 * @param ResumesPlanning $store  Store.
	 * @param int             $job_id Job ID.
	 * @param array<int,int>  $ids    Item ID to its index in the outline.
	 * @return array<int,JobItem> Outline index to its whole item.
	 */
	private function load_whole( ResumesPlanning $store, int $job_id, array $ids ): array {
		$loaded = array();
		if ( array() === $ids ) {
			return $loaded;
		}
		foreach ( $store->planned_items( $job_id, array_keys( $ids ) ) as $item ) {
			if ( isset( $ids[ (int) $item->id ] ) ) {
				$loaded[ $ids[ (int) $item->id ] ] = $item;
			}
		}
		return $loaded;
	}

	/**
	 * What Planner::order() may change on an item, besides its seq.
	 *
	 * @param JobItem $item Item.
	 */
	private static function planned_state( JobItem $item ): string {
		return serialize( array( $item->action, $item->status, $item->conflict_type, $item->conflict_data, $item->plan ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared in memory only, never stored.
	}

	/**
	 * Store planned items, a few multi row statements when the store can.
	 *
	 * @param JobItem[] $items Items.
	 */
	private function store_items( array $items ): void {
		if ( $this->jobs instanceof AddsItems ) {
			// The operation IDs keep a retried plan from storing an item twice.
			$this->jobs->add_items( $items );
			return;
		}
		foreach ( $items as $item ) {
			$this->jobs->add_item( $item );
		}
	}

	/**
	 * Whether a planned item only moves the baseline or is left as it is: a deletion both sites made, a record both
	 * sites already agree on, an item that stays as it is. These are never counted as planned changes. A conflict
	 * is always counted.
	 *
	 * @param JobItem $item Planned item.
	 */
	public static function is_bookkeeping( JobItem $item ): bool {
		if ( '' !== $item->conflict_type || ItemStatus::CONFLICT === $item->status ) {
			return false;
		}
		return ! empty( $item->plan['baseline_only'] ) || in_array( $item->action, array( Action::ADOPT, Action::TOMBSTONE, Action::SKIP, Action::NONE ), true );
	}

	/**
	 * Count a finished plan and hold the job for review.
	 *
	 * @param Job       $job   Job in planning.
	 * @param JobItem[] $items Its items in run order.
	 * @param bool      $store Whether the items still need storing.
	 */
	private function hold_for_review( Job $job, array $items, bool $store ): Job {
		$planned = array();
		foreach ( $items as $item ) {
			if ( self::is_bookkeeping( $item ) ) {
				continue;
			}
			$planned[ $item->action ] = ( $planned[ $item->action ] ?? 0 ) + 1;
		}
		if ( $store ) {
			$this->store_items( $items );
		}

		unset( $job->metrics['planning'] );
		$job->metrics['planned'] = $planned;
		$job->status             = JobStatus::REVIEW;
		$job->phase              = 'review';
		if ( ! $this->jobs->save_if_status( $job, JobStatus::PLANNING ) ) {
			// Discarded while this request planned: it stays discarded.
			return $this->job( $job->id );
		}

		return $job;
	}

	/**
	 * Every item of a job, in execution order. This is what the review screen shows.
	 *
	 * @param int $job_id Job ID.
	 * @return list<JobItem>
	 */
	public function items( int $job_id ): array {
		return $this->jobs->items( $job_id );
	}

	/**
	 * Every item of a job in execution order, read a page at a time where the store can, so a job with
	 * thousands of items is never held in memory at once. Saving an item while the loop runs is safe.
	 *
	 * @param int $job_id Job ID.
	 * @return iterable<JobItem>
	 */
	public function each_item( int $job_id ): iterable {
		return $this->jobs instanceof \StageBridge\Kernel\Contracts\IteratesItems ? $this->jobs->each_of( $job_id ) : $this->jobs->items( $job_id );
	}

	/**
	 * Resolve a conflict before the job is approved.
	 *
	 * @param int    $job_id     Job ID.
	 * @param string $uuid       Resource UUID.
	 * @param string $resolution One of the Resolution constants.
	 * @throws \LogicException When the job is no longer in review.
	 * @throws \InvalidArgumentException When the resolution does not fit the item.
	 */
	public function resolve( int $job_id, string $uuid, string $resolution ): JobItem {
		$job = $this->job( $job_id );
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new \LogicException( 'Conflicts can only be resolved while the job is in review.' );
		}
		if ( ! in_array( $resolution, Resolution::ALL, true ) ) {
			throw new \InvalidArgumentException( 'Unknown resolution.' );
		}

		$item = $this->jobs->find_item( $job_id, $uuid );
		if ( null === $item || '' === $item->conflict_type ) {
			throw new \InvalidArgumentException( 'Only conflicts can be resolved.' );
		}
		if ( Resolution::KEEP_SOURCE === $resolution && isset( $item->plan['twin'] ) ) {
			// The destination holds another resource under the same name: never a second one (Planner::follow_parents()).
			throw new \InvalidArgumentException( 'The destination already has another resource with the same name.' );
		}
		$item = $this->apply_resolution( $item, $resolution );

		// An owner and its overlays (OverlayAdapter) are decided together: keeping
		// the destination's overlay keeps its owner, and confirming the owner's
		// removal takes its changed overlays along.
		$owner_uuid = isset( $item->plan['follows_owner'] ) ? (string) $item->plan['follows_owner'] : $item->uuid;
		$owner      = $owner_uuid === $item->uuid ? $item : $this->jobs->find_item( $job_id, $owner_uuid );
		$linked     = null === $owner ? array() : array_merge( array( $owner->uuid ), array_map( 'strval', (array) ( $owner->plan['overlay_followers'] ?? array() ) ) );
		foreach ( $linked as $other ) {
			if ( $other === $item->uuid ) {
				continue;
			}
			$sibling = $this->jobs->find_item( $job_id, $other );
			if ( null !== $sibling && '' !== $sibling->conflict_type && ItemStatus::CONFLICT === $sibling->status ) {
				$this->apply_resolution( $sibling, $resolution );
			}
		}
		if ( null !== $owner ) {
			$this->align_followers( $job_id, $this->jobs->find_item( $job_id, $owner->uuid ) ?? $owner );
		}
		// A parent and its children are decided together: putting it back brings them, keeping it deleted keeps them out.
		$this->align_children( $job_id, $item );
		$this->align_group( $job_id, $item );
		PictureFiles::align( $this->jobs, $item );

		return $item;
	}

	/**
	 * Make the group members tied to a removal or an offer follow it (GroupFollowers).
	 *
	 * @param int     $job_id Job ID.
	 * @param JobItem $item   Removal or offer as saved.
	 */
	private function align_group( int $job_id, JobItem $item ): void {
		foreach ( (array) ( $item->plan[ GroupFollowers::FOLLOWERS ] ?? array() ) as $uuid ) {
			$member = $this->jobs->find_item( $job_id, (string) $uuid );
			if ( null === $member ) {
				continue;
			}
			$removals = array();
			foreach ( (array) ( $member->plan[ GroupFollowers::FOLLOWS ] ?? array() ) as $removal_uuid ) {
				$removal = (string) $removal_uuid === $item->uuid ? $item : $this->jobs->find_item( $job_id, (string) $removal_uuid );
				if ( null !== $removal ) {
					$removals[] = $removal;
				}
			}
			if ( GroupFollowers::align_removal( $removals, $member ) ) {
				$this->jobs->save_item( $member );
			}
		}
		foreach ( (array) ( $item->plan[ GroupFollowers::OFFER_LINKS ] ?? array() ) as $uuid ) {
			$member = $this->jobs->find_item( $job_id, (string) $uuid );
			if ( null !== $member && GroupFollowers::align_offer( $item, $member ) ) {
				$this->jobs->save_item( $member );
			}
		}
	}

	/**
	 * Whether every removal a member's relinking follows is taken (GroupFollowers).
	 *
	 * @param int     $job_id Job ID.
	 * @param JobItem $member Member.
	 */
	private function removals_taken( int $job_id, JobItem $member ): bool {
		foreach ( (array) ( $member->plan[ GroupFollowers::FOLLOWS ] ?? array() ) as $uuid ) {
			$removal = $this->jobs->find_item( $job_id, (string) $uuid );
			if ( null === $removal || ! GroupFollowers::takes( $removal ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Make a parent's children follow it (ParentFollowers).
	 *
	 * @param int     $job_id Job ID.
	 * @param JobItem $parent_item Parent item as saved.
	 */
	private function align_children( int $job_id, JobItem $parent_item ): void {
		foreach ( (array) ( $parent_item->plan['parent_children'] ?? array() ) as $uuid ) {
			$child = $this->jobs->find_item( $job_id, (string) $uuid );
			if ( null !== $child && ParentFollowers::align( $parent_item, $child ) ) {
				$this->jobs->save_item( $child );
			}
		}
	}

	/**
	 * Make an owner's overlay removals follow it: left out while its removal is undecided, kept or
	 * left out, back when it is applied (OwnerFollowers).
	 *
	 * @param int     $job_id Job ID.
	 * @param JobItem $owner  Owner item as saved.
	 */
	private function align_followers( int $job_id, JobItem $owner ): void {
		foreach ( (array) ( $owner->plan['overlay_followers'] ?? array() ) as $uuid ) {
			$follower = $this->jobs->find_item( $job_id, (string) $uuid );
			if ( null !== $follower && OwnerFollowers::align( $owner, $follower ) ) {
				$this->jobs->save_item( $follower );
			}
		}
	}

	/**
	 * Apply one resolution to one conflicting item.
	 *
	 * @param JobItem $item       Conflicting item.
	 * @param string  $resolution One of the Resolution constants.
	 * @throws \InvalidArgumentException When the resolution does not fit the item.
	 */
	private function apply_resolution( JobItem $item, string $resolution ): JobItem {
		$source_present      = null !== $item->plan_string( 'source_fingerprint' );
		$destination_present = null !== $item->plan_string( 'destination_fingerprint' );
		$forced              = false;
		$status              = ItemStatus::PENDING;

		switch ( $resolution ) {
			case Resolution::KEEP_SOURCE:
				$forced = true;
				if ( $source_present ) {
					$action = $destination_present ? Action::UPDATE : Action::CREATE;
				} else {
					$action = $destination_present ? Action::DELETE : Action::TOMBSTONE;
				}
				break;

			case Resolution::CONFIRM_DELETION:
				if ( $source_present || ! $destination_present ) {
					throw new \InvalidArgumentException( 'Deletion can only be confirmed when the source deleted the resource and the destination still has it.' );
				}
				$forced = true;
				$action = Action::DELETE;
				break;

			case Resolution::KEEP_DESTINATION:
			case Resolution::PRESERVE_DESTINATION:
				if ( isset( $item->plan['twin'] ) && $source_present && ! $destination_present
					&& ( null === $item->plan_string( 'baseline_fingerprint' ) || BaselineEntry::STATE_ACTIVE !== $item->plan_string( 'baseline_state' ) ) ) {
					// The source's resource was never on the destination, which has another one with its name: keeping the
					// destination records nothing, so no baseline claims it is on both sites and a sync the other way never
					// deletes it. The question is asked again at the next check.
					$action = Action::SKIP;
					$status = ItemStatus::SKIPPED;
					break;
				}
				// Moving the baseline to the source state makes the destination version read as a destination change from now on.
				$action = $source_present ? Action::ADOPT : Action::TOMBSTONE;
				break;

			default:
				$action = Action::SKIP;
				$status = ItemStatus::SKIPPED;
		}

		if ( Resolution::KEEP_SOURCE === $resolution && isset( $item->plan['selected_fields'] ) ) {
			$item->plan['selected_fields'] = array_values( array_unique( array_merge( (array) $item->plan['selected_fields'], (array) ( ! empty( $item->conflict_data['fields'] ) ? $item->conflict_data['fields'] : array_keys( (array) $item->plan['source_fields'] ) ) ) ) );
		}

		$item->action             = $action;
		$item->status             = $status;
		$item->plan['resolution'] = $resolution;
		$item->plan['forced']     = $forced;
		$this->jobs->save_item( $item );

		return $item;
	}

	/**
	 * Leave a planned change out of this job, or put it back, before the job is approved.
	 *
	 * A deferred item is skipped like a conflict decided later: nothing is
	 * applied and the baseline keeps its old state, so the next check offers
	 * the change again. References to it wait as for any skipped item. The
	 * planned action is kept on the item so ticking it again restores it.
	 * Conflicts are decided with resolve() instead.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $uuid   Resource UUID.
	 * @param bool   $defer  True to leave it out, false to put it back.
	 * @throws \LogicException When the job is no longer in review, or the item is a conflict or has nothing to apply (\InvalidArgumentException).
	 */
	public function defer( int $job_id, string $uuid, bool $defer ): JobItem {
		$job = $this->job( $job_id );
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new \LogicException( 'Changes can only be left out while the job is in review.' );
		}
		return $this->defer_item( $job_id, $uuid, $defer );
	}

	/**
	 * Leave many planned changes out of a job in review, those that can be left out (defer()).
	 *
	 * @param int      $job_id Job ID.
	 * @param string[] $uuids  Resource UUIDs.
	 * @throws \LogicException When the job is no longer in review.
	 */
	public function defer_all( int $job_id, array $uuids ): void {
		if ( array() === $uuids ) {
			return;
		}
		if ( JobStatus::REVIEW !== $this->job( $job_id )->status ) {
			throw new \LogicException( 'Changes can only be left out while the job is in review.' );
		}
		if ( $this->jobs instanceof \StageBridge\Kernel\Contracts\SavesTogether ) {
			// During together() the items that go with these are read at once too.
			$linked = array();
			foreach ( $uuids as $uuid ) {
				$plan = $this->jobs->find_item( $job_id, $uuid )->plan ?? array();
				foreach ( array( 'overlay_followers', BringBack::FOLLOWERS, 'parent_children', GroupFollowers::FOLLOWERS, GroupFollowers::OFFER_LINKS ) as $key ) {
					$linked = array_merge( $linked, array_map( 'strval', (array) ( $plan[ $key ] ?? array() ) ) );
				}
			}
			$this->jobs->read_more( $linked );
		}
		foreach ( $uuids as $uuid ) {
			try {
				$this->defer_item( $job_id, $uuid, true );
			} catch ( \LogicException $e ) {
				continue;
			}
		}
	}

	/**
	 * Leave one planned change out or put it back, once the job is known to be in review.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $uuid   Resource UUID.
	 * @param bool   $defer  True to leave it out, false to put it back.
	 * @throws \InvalidArgumentException When the item is a conflict or has nothing to apply.
	 */
	private function defer_item( int $job_id, string $uuid, bool $defer ): JobItem {
		$item = $this->jobs->find_item( $job_id, $uuid );
		if ( null === $item || '' !== $item->conflict_type ) {
			throw new \InvalidArgumentException( 'Only planned changes that are not conflicts can be left out.' );
		}
		if ( isset( $item->plan[ BringBack::WITH ] ) ) {
			// Brought back only with the page, post or product it belongs to (BringBack::align()).
			throw new \InvalidArgumentException( 'This goes with the item it belongs to.' );
		}
		if ( ! $defer && isset( $item->plan['follows_owner'] ) ) {
			// An overlay removal is applied only with its owner's removal, so it cannot be ticked on its own.
			$owner = $this->jobs->find_item( $job_id, (string) $item->plan['follows_owner'] );
			if ( null === $owner || ! OwnerFollowers::takes( $owner ) ) {
				throw new \InvalidArgumentException( 'This removal follows the page, post or product it belongs to.' );
			}
		}
		if ( ! $defer && isset( $item->plan[ GroupFollowers::FOLLOWS ] ) && ! $this->removals_taken( $job_id, $item ) ) {
			// A relinking that depends on another member's removal is applied only with that removal.
			throw new \InvalidArgumentException( 'This change goes with a removal.' );
		}
		if ( ! $defer && isset( $item->plan[ GroupFollowers::WITH_OFFER ] ) ) {
			// Relinked only with the member brought back.
			$offer = $this->jobs->find_item( $job_id, (string) $item->plan[ GroupFollowers::WITH_OFFER ] );
			if ( null === $offer || ! GroupFollowers::ticked( $offer ) ) {
				throw new \InvalidArgumentException( 'This change goes with an item brought back.' );
			}
		}

		$deferred = ! empty( $item->plan['deferred'] );
		if ( $defer === $deferred ) {
			return $item;
		}
		if ( $defer ) {
			if ( ItemStatus::PENDING !== $item->status || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ) {
				throw new \InvalidArgumentException( 'Only planned changes that are not conflicts can be left out.' );
			}
			$item->plan['deferred']       = true;
			$item->plan['planned_action'] = $item->action;
			$item->action                 = Action::SKIP;
			$item->status                 = ItemStatus::SKIPPED;
		} else {
			$item->action = (string) $item->plan['planned_action'];
			$item->status = ItemStatus::PENDING;
			unset( $item->plan['deferred'], $item->plan['planned_action'], $item->plan['deferred_with_owner'], $item->plan[ GroupFollowers::HELD ] );
			$parent_uuid = $item->plan_string( 'follows_parent' );
			$parent_item = null === $parent_uuid ? null : $this->jobs->find_item( $job_id, $parent_uuid );
			if ( null !== $parent_item ) {
				// Ticked again on its own: it still waits for its parent when the parent does not arrive.
				ParentFollowers::align( $parent_item, $item );
			}
		}
		$this->jobs->save_item( $item );
		if ( ! empty( $item->plan['overlay_followers'] ) ) {
			$this->align_followers( $job_id, $item );
		}
		foreach ( (array) ( $item->plan[ BringBack::FOLLOWERS ] ?? array() ) as $follower_uuid ) {
			// Its overlays are brought back with it, or left with it.
			$follower = $this->jobs->find_item( $job_id, (string) $follower_uuid );
			if ( null !== $follower && BringBack::align( $item, $follower ) ) {
				$this->jobs->save_item( $follower );
			}
		}
		$this->align_children( $job_id, $item );
		$this->align_group( $job_id, $item );

		return $item;
	}

	/**
	 * Approve a reviewed job so it can run. Unresolved conflicts are left alone.
	 *
	 * @param int $job_id Job ID.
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
	 * Cancel a job that is still being planned or reviewed. Nothing was applied, so nothing is undone.
	 *
	 * Idempotent: cancelling a cancelled job returns it.
	 *
	 * @param int $job_id Job ID.
	 * @throws \LogicException When the job was already approved or has finished.
	 */
	public function cancel( int $job_id ): Job {
		$job = $this->job( $job_id );
		if ( JobStatus::CANCELLED === $job->status ) {
			return $job;
		}
		if ( JobStatus::PLANNING !== $job->status && JobStatus::REVIEW !== $job->status ) {
			throw new \LogicException( 'Only jobs in planning or review can be cancelled.' );
		}

		$status           = $job->status;
		$job->status      = JobStatus::CANCELLED;
		$job->phase       = 'done';
		$job->finished_at = $this->now();
		if ( ! $this->jobs->save_if_status( $job, $status ) ) {
			return $this->job( $job_id );
		}

		return $job;
	}

	/**
	 * Do one request's worth of work.
	 *
	 * Claims the job lease, runs items in order until the budget is spent,
	 * stores the cursor, releases the lease and reports progress. Always
	 * processes at least one item so a tight budget cannot stall a job.
	 *
	 * @param int         $job_id  Job ID.
	 * @param SyncContext $context Sites and baseline.
	 * @param string      $owner   Token identifying this browser coordinator.
	 * @param Budget      $budget  Limits for this request.
	 * @throws \Exception When a save fails; the lease is freed first.
	 */
	public function step( int $job_id, SyncContext $context, string $owner, Budget $budget ): Progress {
		$job = $this->job( $job_id );

		if ( JobStatus::READY !== $job->status && JobStatus::RUNNING !== $job->status ) {
			return new Progress( $job->id, $job->status, 0, $this->jobs->count_items( $job->id ) );
		}

		$lease = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, self::JOB_LEASE_TTL, $job->id ) ) {
			return new Progress( $job->id, $job->status, 0, $this->jobs->count_items( $job->id ), true );
		}

		$processed = 0;
		$switch    = null;
		try {
			$started = $this->clock->now();
			$this->executor->begin_request(
				function () use ( $budget, $started ): bool {
					return $budget->is_exhausted( $this->clock->now() - $started, 0 );
				}
			);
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
					if ( ! $this->retire_excluded( $job, $context ) ) {
						// Old baseline entries of excluded files are still being retired; the next request goes on.
						break;
					}
					if ( self::PHASE_SEAL !== $job->phase ) {
						if ( ! isset( $job->metrics['rebuild_on_save'] ) ) {
							$this->executor->record_blocked( $job, $context );
						}
						$more = function ( int $done ) use ( $budget, $started ): bool {
							return ! $budget->is_exhausted( $this->clock->now() - $started, $done );
						};
						if ( ! PictureFiles::look_at_new( $this->jobs, $job, $context, $more ) ) {
							// Pictures are still being looked at; the next request goes on.
							break;
						}
						// The page check gets what is left of this request's seconds as a wall clock deadline.
						$deadline = microtime( true ) + max( 0.0, $budget->seconds() - ( $this->clock->now() - $started ) );
						if ( ! Regeneration::run( $this->jobs, $job, $context, $more, $deadline ) ) {
							// Plugins are still rebuilding generated files; the next request goes on.
							break;
						}
					}
					$began  = microtime( true );
					$sealed = ! ( $this->recovery instanceof SealsRecovery ) || $this->recovery->seal_recovery( $job );
					Regeneration::timed( $job, 'seal', $began );
					if ( ! $sealed ) {
						// Resources are committed. Only the recovery storage is still being finished.
						$job->phase = self::PHASE_SEAL;
						break;
					}
					$this->finish( $job );
					break;
				}

				$item    = $next[0];
				$before  = clone $item;
				$outcome = ItemAtWork::during(
					function ( \Exception $why ) use ( $job, $item, $before, $context, $owner, $lease ): void {
						$this->executor->stopped( $job, $item, $before, $context, $owner, $why );
						$this->leases->release( $lease, $owner );
					},
					function () use ( $job, $item, $context, $owner ): string {
						return $this->executor->execute( $job, $item, $context, $owner );
					}
				);
				if ( Executor::BUSY === $outcome ) {
					// Another request holds this resource. Try again next request.
					break;
				}

				++$processed;
				$job->cursor = array( 'seq' => $next[0]->seq );

				if ( Executor::PAUSED === $outcome ) {
					// The adapter spent this request's budget. The item continues next request. How far it got is
					// kept with the cursor, also for an item still pending, such as a large file the late change
					// check hashes before anything is written: each chunk moves the job, so a background run of it
					// is progress and never counts towards a stall (JobStepper::signature()).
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
	 * Tombstone the baseline entries of excluded resources the plan left out (Planner::without_excluded()).
	 *
	 * Such a resource is never read, written or removed on either site: only StageBridge's own
	 * record of it goes, so later checks no longer find it. Nothing is deleted and no item is
	 * stored. Runs once every item of an approved pull or push ran, in batches within the request.
	 *
	 * @param Job         $job     Running job.
	 * @param SyncContext $context Its context.
	 * @return bool Whether none is left.
	 */
	private function retire_excluded( Job $job, SyncContext $context ): bool {
		$noted = (array) ( $job->metrics[ Planner::EXCLUDED_BASELINE ] ?? array() );
		if ( array() === $noted ) {
			return true;
		}
		if ( ! $context->advances_baseline() ) {
			unset( $job->metrics[ Planner::EXCLUDED_BASELINE ] );
			return true;
		}
		$batch = array_slice( $noted, 0, self::RETIRE_BATCH, true );
		foreach ( array_keys( $batch ) as $uuid ) {
			$uuid  = (string) $uuid;
			$entry = $context->baseline()->get( $uuid );
			if ( null !== $entry && ! $entry->is_tombstoned() && self::still_excluded( $uuid, $entry->type(), $context ) ) {
				$context->baseline()->commit( BaselineEntry::tombstone( $uuid, $entry->type(), $entry->fingerprint(), $job->id ) );
				$context->source()->identities()->unmap( $uuid );
				$context->destination()->identities()->unmap( $uuid );
			}
			unset( $noted[ $uuid ] );
		}
		if ( array() === $noted ) {
			unset( $job->metrics[ Planner::EXCLUDED_BASELINE ] );
			return true;
		}
		$job->metrics[ Planner::EXCLUDED_BASELINE ] = $noted;
		return false;
	}

	/**
	 * Whether a resource is still excluded now, by the rules of the sites as they run this request.
	 *
	 * The exclusions may have changed since the check noted it (an update, or the
	 * stagebridge_file_exclusions filter): an entry no longer excluded keeps its baseline.
	 *
	 * @param string      $uuid    Resource UUID.
	 * @param string      $type    Resource type.
	 * @param SyncContext $context Context.
	 */
	private static function still_excluded( string $uuid, string $type, SyncContext $context ): bool {
		foreach ( array( $context->source(), $context->destination() ) as $site ) {
			$adapter = $site->adapter( $type );
			if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\ExcludesResources ) {
				continue;
			}
			$key = $site->identities()->local_key_for( $uuid );
			if ( null !== $key && $adapter->is_excluded( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Close a job with nothing left to run. When the database does not say how its items ended, the next request does.
	 *
	 * @param Job $job Job.
	 */
	private function finish( Job $job ): void {
		$end = RunnableItems::at_end( $this->jobs, $job->id );
		if ( null === $end ) {
			return;
		}
		// A conflict left to decide later is no problem of the job: only failures and conflicts found while it ran are.
		$job->status           = $end['unapplied'] > 0 || PictureFiles::incomplete( $job ) ? JobStatus::PARTIAL : JobStatus::COMPLETED;
		$job->phase            = 'done';
		$job->finished_at      = $this->now();
		$job->metrics['items'] = $end['items'];
	}

	/**
	 * Load a job.
	 *
	 * @param int $job_id Job ID.
	 * @throws \InvalidArgumentException When the job does not exist.
	 */
	private function job( int $job_id ): Job {
		$job = $this->jobs->find( $job_id );
		if ( null === $job ) {
			throw new \InvalidArgumentException( 'Unknown job.' );
		}
		return $job;
	}

	/**
	 * Current Unix time.
	 */
	private function now(): int {
		return (int) $this->clock->now();
	}

	/**
	 * Approve independent fields while leaving conflicting or unticked fields alone.
	 *
	 * @param int      $job_id Job.
	 * @param string   $uuid Resource.
	 * @param string[] $fields Selected fields.
	 * @throws \LogicException When review has closed.
	 * @throws \InvalidArgumentException When a field was not offered.
	 */
	public function select_fields( int $job_id, string $uuid, array $fields ): JobItem {
		$job = $this->job( $job_id );
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new \LogicException( 'Fields can only be selected during review.' );
		}
		$item = $this->jobs->find_item( $job_id, $uuid );
		if ( null === $item || ! in_array( $item->status, array( ItemStatus::PENDING, ItemStatus::CONFLICT ), true ) || ! empty( $item->plan['deferred'] ) || ( Action::CONFLICT === $item->action && ( ConflictType::SAME_FIELD_CHANGED !== $item->conflict_type || empty( $item->conflict_data['fields'] ) ) ) || ! isset( $item->plan['available_fields'] ) || isset( $item->plan['blocked'] ) || array() !== array_diff( $fields, (array) $item->plan['available_fields'] ) ) {
			throw new \InvalidArgumentException( 'Select only independently approved fields.' );
		}
		$item->plan['selected_fields'] = array_values( array_unique( $fields ) );
		$this->jobs->save_item( $item );
		return $item;
	}
}
