<?php
/**
 * Discover, compare and plan.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\AdoptsExistingResources;
use StageBridge\Kernel\Contracts\MatchesNewResources;
use StageBridge\Kernel\Contracts\SourceActivity;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Compare\ThreeWayComparator;
use StageBridge\Kernel\Contracts\BucketedAdapter;
use StageBridge\Kernel\Contracts\ComparesEmptyAlike;
use StageBridge\Kernel\Contracts\ConfirmsBuckets;
use StageBridge\Kernel\Contracts\ExcludesResources;
use StageBridge\Kernel\Contracts\GroupedAdapter;
use StageBridge\Kernel\Contracts\HeldWithPackage;
use StageBridge\Kernel\Contracts\IdentityMap;
use StageBridge\Kernel\Contracts\LeavesOutUnsettled;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\MapsIdentitiesInBulk;
use StageBridge\Kernel\Contracts\PlanningSnapshot;
use StageBridge\Kernel\Contracts\PagesPlanningSnapshot;
use StageBridge\Kernel\Contracts\PrimesIdentities;
use StageBridge\Kernel\Contracts\RequiresIdentityCoverage;
use StageBridge\Kernel\Contracts\MissesAfterUndo;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\PagesBaseline;
use StageBridge\Kernel\Contracts\PagesDiscovery;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\WeighsDiscoveryKeys;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\References;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\Kernel\Resources\DiscoveredResource;
use StageBridge\Kernel\Resources\SideState;

defined( 'ABSPATH' ) || exit;

/**
 * Turns two sites and a baseline into ordered job items.
 *
 * Planning takes no leases and loads no payloads. Field fingerprints are only
 * loaded for resources both sites changed. Unchanged resources produce no item.
 *
 * Bucketed adapters (section 16.3) are compared bucket by bucket. A bucket
 * whose summary is the same on both sites and matches the summary recorded
 * when it last settled is skipped without looking at its resources. Bucket
 * summaries are stored as baseline entries of the type "<type>#bucket". They
 * are a cache of the per resource baseline: one is only recorded when every
 * resource in the bucket compared as unchanged, and anything that changes a
 * resource also changes the bucket summary, so a stale entry never hides work.
 *
 * Items of a plugin adapter whose destination states an unmet requirement
 * (PluginAdapter::requirement()) are planned as skipped and blocked, so the
 * review shows what would change and why it will not.
 *
 * Resources a bucketed adapter left out of its scan (LeavesOutUnsettled) are
 * unknown on that site, never absent: they are left out on both sites and in
 * the baseline, so they get no item and their bucket is never settled. On
 * the destination, the other changes of their group are left out too.
 *
 * A type whose adapters page their discovery (PagesDiscovery), and every
 * bucketed type, is planned a page at a time (plan_page()): source resources
 * with their destination counterparts, then destination only resources,
 * then baseline entries gone from both sites, or a few buckets at a time and
 * with the last of them the entries in no bucket. The items come in the same order however the
 * pages are split across requests, and plan_one() runs the same pages.
 *
 * Planning may throw IncompleteWork when an adapter needs another request
 * to finish discovery. Nothing it wrote is wrong: identity mappings and bucket
 * summaries are only ever confirmations of the current state.
 */
final class Planner {

	/**
	 * Namespace of bucket summary UUIDs.
	 */
	private const BUCKET_NAMESPACE = '6f1d3c52-6a8e-4f4e-9d2b-3b0f5e7a9c41';

	/**
	 * Discovered resources whose identities are read with one query.
	 */
	private const IDENTITY_PAGE = 200;

	/**
	 * Suffix of the baseline type that stores bucket summaries.
	 */
	public const BUCKET_TYPE_SUFFIX = '#bucket';

	/**
	 * Namespace of the UUIDs adoption derives for resources neither site has an identity for (adopted_uuid()).
	 */
	private const ADOPTED_NAMESPACE = '2b8e6c1d-4f7a-4d35-8a9e-5c0b7d3e1f62';

	/**
	 * Job metric holding what adoption gave each type in an earlier request of the job (adopt_ahead()):
	 * true adopted, false waiting for a check a person starts, or NOT_ADOPTED when the pair holds a
	 * baseline of the type. SyncKernel keeps it when a request ends in IncompleteWork, so the check's
	 * later requests read no keys again, and no baseline to learn whether the type has one.
	 */
	public const ADOPTED_AHEAD = 'adopted_ahead';

	/**
	 * Job metric: source UUIDs of new resources match_new() left for a check a person starts, as keys.
	 */
	public const MATCH_WAITS = 'match_waits';

	/**
	 * Seconds one request matches new resources for (match_pairs()), well inside the adoption lease.
	 */
	private const MATCH_SECONDS = 5;

	/**
	 * ADOPTED_AHEAD value of a type the pair holds a baseline of: nothing to adopt in this job.
	 */
	public const NOT_ADOPTED = 'recorded';

	/**
	 * Job metric listing baseline entries of excluded resources a pull or push retires (without_excluded()).
	 */
	public const EXCLUDED_BASELINE = 'excluded_baseline';

	/**
	 * Most entries one job notes; the rest are left out of its plan all the same and retired by a later job.
	 */
	public const EXCLUDED_BASELINE_MAX = 5000;

	/**
	 * Resources discovered per page of a paged type.
	 */
	/**
	 * Ranks below this fit in a packed run order rank (Planner::packed_rank()).
	 */
	private const RANK_LIMIT = 2147483648;

	/**
	 * Items below this fit in a packed sort key (Planner::sorted()): 3 * RANK_LIMIT * INDEX_LIMIT stays below 2^63.
	 */
	private const INDEX_LIMIT = 1073741824;

	public const PAGE_SIZE = 250;

	/**
	 * Bytes of resource data one page reads, for adapters that weigh their
	 * keys (WeighsDiscoveryKeys): a page ends once its keys add up to this,
	 * keeping at least one key. A single resource larger than this is read
	 * on a page of its own.
	 */
	public const PAGE_BYTES = 2097152;

	/**
	 * The least a page of a short memory budget may read.
	 */
	private const MIN_PAGE_BYTES = 131072;

	/**
	 * Memory PHP uses to decode, translate and fingerprint one byte of a
	 * resource's JSON, as measured with Elementor designs.
	 */
	private const MEMORY_PER_BYTE = 20;

	/**
	 * What a paged type reads once per request: its discovery keys, bucket
	 * summaries and baseline. Cleared by begin_request() and for another type.
	 *
	 * @var array<string, mixed>
	 */
	private $page_cache = array();

	/**
	 * Per paged type, read in this request: each site's discovery order by key
	 * (ranks) and its UUIDs by key (ids), kept for order() after the pages.
	 *
	 * @var array<string, array{ranks?: array<int, array<string, int>>, ids?: array<int, array<string, string>>}>
	 */
	private $type_cache = array();

	/**
	 * Comparator.
	 *
	 * @var ThreeWayComparator
	 */
	private $comparator;

	/**
	 * Labels of left out resources recorded per job.
	 */
	private const LEFT_OUT_LIMIT = 50;

	/**
	 * Left out resources counted in the type being planned, by label. Across
	 * types only the listed labels and a count are kept, so the planning
	 * cursor stays small.
	 *
	 * @var array<string, true>
	 */
	private $left_out_seen = array();

	/**
	 * Baseline times for opted-in semantic resources.
	 *
	 * @var array<string,array<string,int>>
	 */
	private $times = array();

	/**
	 * Loads baseline times after unchanged resources are excluded.
	 *
	 * @var callable|null
	 */
	private $times_loader;

	/**
	 * Records the baseline of resources both sites hold alike (record_converged_with()), or null.
	 *
	 * @var callable|null
	 */
	private $converged_recorder;

	/**
	 * Holds a type while it is adopted (adopt_with()), or null.
	 *
	 * @var callable|null
	 */
	private $adoption_guard;

	/**
	 * What adopt() gave each type adopt_ahead() adopted in this request, for the job it was given: true
	 * adopted, false waiting for a check a person starts, null not now; and the adopted types whose result
	 * an earlier request of the job gave (earlier). Null until adopt_ahead() ran.
	 *
	 * @var array{job: int, types: array<string, bool|null>, earlier: array<string, true>}|null
	 */
	private $adopted_ahead = null;

	/**
	 * Told of each request that loads a paged type's discovery keys (note_discovery_with()), or null.
	 *
	 * @var callable|null
	 */
	private $discovery_noter;

	/**
	 * Constructor.
	 *
	 * @param ThreeWayComparator|null $comparator Comparator.
	 */
	public function __construct( ?ThreeWayComparator $comparator = null ) {
		$this->comparator = $comparator ?? new ThreeWayComparator();
	}

	/**
	 * Plan a job in one go.
	 *
	 * Writes run in adapter registration order, deletions afterwards in reverse
	 * order, so dependencies exist before dependents and dependents go first.
	 * SyncKernel::plan() runs the same steps one type at a time across requests.
	 *
	 * @param SyncContext                     $context Sites and baseline.
	 * @param Job                             $job     Stored job.
	 * @param array<string,array<string,int>> $times Baseline authorship times.
	 * @param callable|null                   $times_loader Loads times only for compared baseline entries.
	 * @return list<JobItem>
	 */
	public function plan( SyncContext $context, Job $job, array $times = array(), ?callable $times_loader = null ): array {
		$this->times = $times;
		$this->begin( $job );
		$types = $context->shared_types();
		$items = array();
		foreach ( $types as $type ) {
			$items[] = $this->plan_one( $context, $job, $type, $times_loader );
		}
		return $this->order( $context, $types, array_merge( array(), ...$items ) );
	}

	/**
	 * Let a check record, as the new baseline, the state of each resource both sites hold alike
	 * that differs from its baseline, instead of planning an item for it (Daniel, 2026-11-30).
	 *
	 * The recorder gets the type's converged items (Executor::records_converged()) and returns
	 * the UUIDs whose baseline it recorded: those items are dropped, and count as settled for
	 * their bucket. The rest stay items, as before. Without a recorder nothing is recorded.
	 *
	 * @param callable|null $recorder function ( list<JobItem> $items ): array<string, true>.
	 */
	public function record_converged_with( ?callable $recorder ): void {
		$this->converged_recorder = $recorder;
	}

	/**
	 * Let a caller note, for diagnosis, each request that loads a paged type's discovery keys: the job,
	 * the type, the phase the page starts in and how many keys each site's discovery listed, by site
	 * name. Only from the keys the planner loads anyway. A noter that fails is ignored: a diagnostic
	 * never stops planning.
	 *
	 * @param callable|null $noter function ( Job $job, string $type, string $phase, array<string, int> $keys ): void.
	 */
	public function note_discovery_with( ?callable $noter ): void {
		$this->discovery_noter = $noter;
	}

	/**
	 * Tell the noter that this request loaded a type's discovery keys.
	 *
	 * @param SyncContext        $context Sites.
	 * @param Job                $job     Job.
	 * @param string             $type    Resource type.
	 * @param string             $phase   Phase the page starts in.
	 * @param array<string, int> $source  Source keys.
	 * @param array<string, int> $destination Destination keys.
	 */
	private function note_discovery( SyncContext $context, Job $job, string $type, string $phase, array $source, array $destination ): void {
		if ( null === $this->discovery_noter ) {
			return;
		}
		try {
			( $this->discovery_noter )(
				$job,
				$type,
				$phase,
				array(
					$context->source()->name()      => count( $source ),
					$context->destination()->name() => count( $destination ),
				)
			);
		} catch ( \Throwable $e ) {
			unset( $e ); // Diagnosis only.
		}
	}

	/**
	 * Items left once the recorder recorded the converged ones, and the UUIDs it recorded.
	 *
	 * While a plugin or theme folder is held (a file in it keeps changing), the types that belong to a
	 * plugin or theme (HeldWithPackage: its settings, its switch, the active theme) record nothing: they
	 * stay items, which the review then holds with the folder. Files (the held folder's own are left out
	 * before this) and every other type record as usual.
	 *
	 * @param SyncContext $context Sites.
	 * @param Job         $job     Job.
	 * @param string      $type    Resource type.
	 * @param JobItem[]   $items   Items of the type.
	 * @return array{0: list<JobItem>, 1: array<string, true>}
	 */
	private function record_converged( SyncContext $context, Job $job, string $type, array $items ): array {
		$items = array_values( $items );
		if ( null === $this->converged_recorder ) {
			return array( $items, array() );
		}
		$held_with_package = $context->source()->adapter( $type ) instanceof HeldWithPackage || $context->destination()->adapter( $type ) instanceof HeldWithPackage;
		if ( $held_with_package && ! empty( $job->metrics['left_out_held'] ) ) {
			return array( $items, array() );
		}
		$candidates = array();
		foreach ( $items as $item ) {
			if ( Executor::records_converged( $item, $context ) ) {
				$candidates[] = $item;
			}
		}
		if ( array() === $candidates ) {
			return array( $items, array() );
		}
		$recorded = (array) ( $this->converged_recorder )( $candidates );
		if ( array() === $recorded ) {
			return array( $items, array() );
		}
		$left = array();
		foreach ( $items as $item ) {
			if ( ! isset( $recorded[ $item->uuid ] ) ) {
				$left[] = $item;
			}
		}
		return array( $left, $recorded );
	}

	/**
	 * Start a new plan of a job.
	 *
	 * @param Job $job Job.
	 */
	public function begin( Job $job ): void {
		$this->adopted_ahead = null;
		unset( $job->metrics[ self::ADOPTED_AHEAD ], $job->metrics[ self::MATCH_WAITS ] );
		unset( $job->metrics['left_out'], $job->metrics['left_out_more'], $job->metrics['left_out_groups'], $job->metrics['left_out_held'], $job->metrics['plan_scan'], $job->metrics[ self::EXCLUDED_BASELINE ] );
		$this->left_out_seen = array();
	}

	/**
	 * Baseline entries in no bucket whose resource the adapter excludes, left out of the plan.
	 *
	 * An exclusion added after a pair recorded a resource (Elementor's generated CSS in
	 * uploads/elementor/css on a real site, rc.10) leaves its baseline entry behind: neither
	 * site scans it any more, so every check found it gone from both sites and stored a hidden
	 * tombstone item that a pull then skipped as excluded, keeping the entry for the next check
	 * (about 1,000 pending items per check). Such a resource is never read, written or removed,
	 * so it gets no item. Its UUID is noted on the job (at most EXCLUDED_BASELINE_MAX), and the
	 * pull or push that runs the job tombstones the entry (SyncKernel::retire_excluded()): a check
	 * writes no baseline but a converged one (Daniel, 2026-11-30).
	 *
	 * Only a local key one of the sites still maps to the UUID can say what the resource is.
	 * An entry without one stays an ordinary deletion both sites made.
	 *
	 * @param SyncContext                  $context             Sites and baseline.
	 * @param Job                          $job                 Job being planned.
	 * @param ResourceAdapter              $source_adapter      Source adapter.
	 * @param ResourceAdapter              $destination_adapter Destination adapter.
	 * @param array<string, BaselineEntry> $baseline            Entries in no bucket.
	 * @return array<string, BaselineEntry>
	 */
	private function without_excluded( SyncContext $context, Job $job, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, array $baseline ): array {
		$sides = array();
		foreach ( array( array( $source_adapter, $context->source()->identities() ), array( $destination_adapter, $context->destination()->identities() ) ) as $side ) {
			if ( $side[0] instanceof ExcludesResources ) {
				$sides[] = $side;
			}
		}
		if ( array() === $sides ) {
			return $baseline;
		}
		foreach ( $baseline as $uuid => $entry ) {
			if ( $entry->is_tombstoned() ) {
				continue;
			}
			foreach ( $sides as list( $adapter, $identities ) ) {
				$key = $identities->local_key_for( (string) $uuid );
				if ( null !== $key && $adapter->is_excluded( $key ) ) {
					unset( $baseline[ $uuid ] );
					$noted = (array) ( $job->metrics[ self::EXCLUDED_BASELINE ] ?? array() );
					if ( count( $noted ) < self::EXCLUDED_BASELINE_MAX ) {
						$noted[ (string) $uuid ]                 = 1;
						$job->metrics[ self::EXCLUDED_BASELINE ] = $noted;
					}
					break;
				}
			}
		}
		return $baseline;
	}

	/**
	 * Items for one resource type, before the run order is set.
	 *
	 * @param SyncContext   $context      Sites and baseline.
	 * @param Job           $job          Stored job.
	 * @param string        $type         Resource type.
	 * @param callable|null $times_loader Loads times only for compared baseline entries.
	 * @return list<JobItem>
	 */
	public function plan_one( SyncContext $context, Job $job, string $type, ?callable $times_loader = null ): array {
		if ( $this->pages( $context, $type ) ) {
			$this->page_cache = array();
			$items            = array();
			$position         = array();
			do {
				$page     = $this->plan_page( $context, $job, $type, $position, $times_loader );
				$items[]  = $page['items'];
				$position = $page['next'];
			} while ( null !== $position );
			$items = array_merge( array(), ...$items );
			$this->hold_late( $context, $type, $items, $page['late'] );
			return $items;
		}
		$this->times_loader  = $times_loader;
		$this->left_out_seen = array();
		$snapshots           = array();
		foreach ( array( $context->source()->adapter( $type ), $context->destination()->adapter( $type ) ) as $adapter ) {
			if ( $adapter instanceof PlanningSnapshot ) {
				$snapshots[] = $adapter;
			}
		}
		try {
			foreach ( $snapshots as $adapter ) {
				$adapter->begin_planning();
			}
			return $this->plan_type( $context, $job, $type );
		} finally {
			foreach ( $snapshots as $adapter ) {
				$adapter->end_planning();
			}
		}
	}

	/**
	 * Forget what the last request read for a paged type. Called at the start
	 * of each request, so a page never uses keys or summaries of an earlier one.
	 */
	public function begin_request(): void {
		$this->page_cache    = array();
		$this->type_cache    = array();
		$this->adopted_ahead = null;
	}

	/**
	 * Whether a type is planned a page at a time: bucketed types, and types
	 * whose adapters on both sites page their discovery. An adapter keeping a
	 * planning snapshot settles its discovery as a whole, so it never pages.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 */
	public function pages( SyncContext $context, string $type ): bool {
		$source      = $context->source()->adapter( $type );
		$destination = $context->destination()->adapter( $type );
		if ( ( $source instanceof PlanningSnapshot || $destination instanceof PlanningSnapshot ) && ! self::pages_snapshots( $source, $destination ) ) {
			return false;
		}
		if ( $source instanceof BucketedAdapter && $destination instanceof BucketedAdapter ) {
			return true;
		}
		return $source instanceof PagesDiscovery && $destination instanceof PagesDiscovery && $source->pages_discovery() && $destination->pages_discovery();
	}

	/**
	 * Items for one page of a paged type, before the run order is set.
	 *
	 * The position is opaque and small: a phase, an index and the key or
	 * bucket before it, and the groups seen and conflicting so far. A change of
	 * a group whose conflict only a later page finds is held at the end of
	 * the type (late, hold_late()), as one pass over every item would.
	 *
	 * @param SyncContext          $context      Sites and baseline.
	 * @param Job                  $job          Stored job.
	 * @param string               $type         Resource type, one pages() accepts.
	 * @param array<string, mixed> $position     Where the last page ended, array() for the first page.
	 * @param callable|null        $times_loader Loads times only for compared baseline entries.
	 * @return array{items: list<JobItem>, next: array<string, mixed>|null, late: list<string>}
	 * @throws \LogicException When the type is not planned in pages.
	 */
	public function plan_page( SyncContext $context, Job $job, string $type, array $position, ?callable $times_loader = null ): array {
		$snapshots = array();
		foreach ( array( $context->source()->adapter( $type ), $context->destination()->adapter( $type ) ) as $adapter ) {
			if ( $adapter instanceof PagesPlanningSnapshot ) {
				$snapshots[] = $adapter;
			}
		}
		if ( array() === $snapshots ) {
			return $this->plan_one_page( $context, $job, $type, $position, $times_loader );
		}
		// A planning snapshot keeps the payloads of this page only, from its discovery until it is compared.
		try {
			foreach ( $snapshots as $adapter ) {
				$adapter->begin_page( array() === $position );
			}
			return $this->plan_one_page( $context, $job, $type, $position, $times_loader );
		} finally {
			foreach ( $snapshots as $adapter ) {
				$adapter->end_page();
			}
		}
	}

	/**
	 * Whether both adapters of a type keeping a planning snapshot plan it in pages (PagesPlanningSnapshot).
	 *
	 * @param ResourceAdapter $source      Source adapter.
	 * @param ResourceAdapter $destination Destination adapter.
	 */
	private static function pages_snapshots( ResourceAdapter $source, ResourceAdapter $destination ): bool {
		return $source instanceof PagesPlanningSnapshot && $destination instanceof PagesPlanningSnapshot && $source->pages_planning() && $destination->pages_planning();
	}

	/**
	 * Give every resource a site's discovery lists its identity before the type's first page is read, so no
	 * payload of a page names a resource of the type that a later page would map. This is what settling a
	 * snapshot does when the whole type is discovered at once (PlanningSnapshot::settle_discovery()).
	 *
	 * @param PagesDiscovery $adapter    Adapter of that site.
	 * @param int            $side       0 for the source, 1 for the destination.
	 * @param IdentityMap    $identities Identity map of that site.
	 * @param string         $type       Resource type.
	 */
	private function identify_ahead( PagesDiscovery $adapter, int $side, IdentityMap $identities, string $type ): void {
		$states = array();
		// The keys read once per request for the pages (ranks()): such an adapter lists exactly what discover() yields.
		foreach ( array_chunk( array_map( 'strval', array_keys( $this->ranks( $type, $side, $adapter ) ) ), self::IDENTITY_PAGE ) as $keys ) {
			$page = array();
			foreach ( $keys as $key ) {
				$page[] = new DiscoveredResource( (string) $key, '' );
			}
			$this->identify( $page, $identities, $type, $states );
			$states = array();
		}
	}

	/**
	 * The identities of a page of keys that all have one (identify_ahead()), in one read.
	 *
	 * @param string[]    $keys       Local keys, in page order.
	 * @param IdentityMap $identities Identity map of that site.
	 * @param string      $type       Resource type.
	 * @return array<string, string> UUID to local key, in page order; a key without an identity is left out.
	 */
	private function known_uuids( array $keys, IdentityMap $identities, string $type ): array {
		$known = $identities instanceof PrimesIdentities && array() !== $keys ? $identities->prime_identities( array( $type => $keys ) ) : array();
		$uuids = array();
		foreach ( $keys as $key ) {
			$uuid = $known[ $type . ':' . $key ] ?? $identities->uuid_for( $type, $key );
			if ( null !== $uuid ) {
				$uuids[ $uuid ] = $key;
			}
		}
		return $uuids;
	}

	/**
	 * One page of a paged type (plan_page()).
	 *
	 * @param SyncContext         $context      Sites and baseline.
	 * @param Job                 $job          Stored job.
	 * @param string              $type         Resource type.
	 * @param array<string,mixed> $position     Opaque page position, empty for the first.
	 * @param callable|null       $times_loader Loads times only for compared baseline entries.
	 * @return array{items: list<JobItem>, next: array<string,mixed>|null, late: list<string>}
	 * @throws \LogicException When the type is not planned in pages.
	 */
	private function plan_one_page( SyncContext $context, Job $job, string $type, array $position, ?callable $times_loader = null ): array {
		$this->times_loader = $times_loader;
		if ( array() === $position ) {
			$this->left_out_seen = array();
		}
		if ( ( $this->page_cache['type'] ?? null ) !== $type || ( $this->page_cache['job'] ?? null ) !== $job->id ) {
			$this->page_cache = array(
				'type' => $type,
				'job'  => $job->id,
			);
		}
		$source_adapter      = $context->source()->adapter( $type );
		$destination_adapter = $context->destination()->adapter( $type );
		if ( $this->skips_type( $context, $job, $type, $source_adapter, $destination_adapter, array() === $position ) ) {
			return array(
				'items' => array(),
				'next'  => null,
				'late'  => array(),
			);
		}

		if ( array() === $position ) {
			$this->match_new( $context, $job, $type, $source_adapter, $destination_adapter );
			if ( self::pages_snapshots( $source_adapter, $destination_adapter ) && $source_adapter instanceof PagesDiscovery && $destination_adapter instanceof PagesDiscovery ) {
				$this->identify_ahead( $source_adapter, 0, $context->source()->identities(), $type );
				$this->identify_ahead( $destination_adapter, 1, $context->destination()->identities(), $type );
			}
		}

		if ( $source_adapter instanceof BucketedAdapter && $destination_adapter instanceof BucketedAdapter ) {
			list( $items, $next ) = $this->bucket_page( $context, $job, $type, $source_adapter, $destination_adapter, $position );
		} elseif ( $source_adapter instanceof PagesDiscovery && $destination_adapter instanceof PagesDiscovery ) {
			list( $items, $next ) = $this->key_page( $context, $job, $type, $source_adapter, $destination_adapter, $position );
		} else {
			throw new \LogicException( 'This type is not planned in pages.' );
		}

		$groups = array(
			'seen'        => (array) ( $position['seen'] ?? array() ),
			'conflicting' => (array) ( $position['conflicting'] ?? array() ),
			'late'        => (array) ( $position['late'] ?? array() ),
		);
		if ( $source_adapter instanceof GroupedAdapter ) {
			$groups = $this->hold_page( $items, $source_adapter, $groups );
		}
		$this->finish_items( $context, $source_adapter, $items );
		self::hold_unmatched( $job, $items );
		if ( ! $source_adapter instanceof BucketedAdapter ) {
			// A bucketed type recorded each bucket's before settling it (bucket_page()).
			$items = $this->record_converged( $context, $job, $type, $items )[0];
		}

		if ( null === $next ) {
			// The type is done: later types walk their own trees.
			unset( $job->metrics['plan_scan'] );
		} else {
			foreach ( $groups as $key => $names ) {
				if ( array() !== $names ) {
					$next[ $key ] = $names;
				}
			}
		}
		return array(
			'items' => $items,
			'next'  => $next,
			'late'  => null === $next ? array_values( array_map( 'strval', $groups['late'] ) ) : array(),
		);
	}

	/**
	 * Hold the changes of groups whose conflict a later page of the type
	 * found, among items stored by earlier pages. Items already held, or
	 * outside these groups, stay as they are, so repeating it changes nothing.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 * @param JobItem[]   $items   Items of the type, with their plan data.
	 * @param string[]    $late    Groups from plan_page()'s last page.
	 * @return list<JobItem> The items it changed.
	 */
	public function hold_late( SyncContext $context, string $type, array $items, array $late ): array {
		$adapter = $context->source()->adapter( $type );
		if ( array() === $late || ! $adapter instanceof GroupedAdapter ) {
			return array();
		}
		$late    = array_fill_keys( $late, true );
		$changes = array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE );
		$changed = array();
		foreach ( $items as $item ) {
			$key = $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' );
			if ( null === $key || ! isset( $late[ $adapter->group_of( $key ) ] ) ) {
				continue;
			}
			$blocked = ItemStatus::SKIPPED === $item->status && isset( $item->plan['blocked'] ) && in_array( $item->plan['blocked_action'] ?? null, $changes, true );
			if ( $blocked ) {
				// Blocked by a requirement before its group was known to conflict: one pass holds it
				// first and only then checks its requirements, so it is checked again held.
				$item->action = (string) $item->plan['blocked_action'];
				$item->status = ItemStatus::PENDING;
				unset( $item->plan['blocked'], $item->plan['blocked_action'] );
			} elseif ( ItemStatus::PENDING !== $item->status || ! in_array( $item->action, $changes, true ) ) {
				continue;
			}
			$this->apply_hold( array( $item ), $adapter, array( $adapter->group_of( $key ) => true ) );
			$this->finish_items( $context, $adapter, array( $item ) );
			$changed[] = $item;
		}
		return $changed;
	}

	/**
	 * Put the items of every type in run order and number them.
	 *
	 * @param SyncContext $context Sites.
	 * @param string[]    $types   Types in registration order.
	 * @param JobItem[]   $items   Items of every type, each type's in planning order.
	 * @return list<JobItem>
	 */
	public function order( SyncContext $context, array $types, array $items ): array {
		$writes  = array_fill_keys( $types, array() );
		$deletes = $writes;
		$by_type = array_fill_keys( $types, array() );
		foreach ( $items as $item ) {
			if ( isset( $by_type[ $item->type ] ) ) {
				$by_type[ $item->type ][] = $item;
			}
		}
		$items = array();
		foreach ( $by_type as $type => $of_type ) {
			foreach ( $this->in_run_order( $context, (string) $type, $of_type ) as $item ) {
				$items[] = $item;
			}
		}
		foreach ( $items as $item ) {
			if ( ! isset( $writes[ $item->type ] ) ) {
				continue;
			}
			if ( Action::DELETE === $item->action || Action::TOMBSTONE === $item->action ) {
				$deletes[ $item->type ][] = $item;
			} else {
				$writes[ $item->type ][] = $item;
			}
		}

		foreach ( $deletes as $type => $of_type ) {
			// By type, not by class: staging's adapter is wrapped in its scope (ScopedAdapter).
			if ( count( $of_type ) > 1 && in_array( $type, array( \StageBridge\WordPress\References::TYPE_TERM, \StageBridge\WordPress\References::TYPE_MENU, \StageBridge\WordPress\References::TYPE_MENU_ITEM ), true ) ) {
				// Terms and menu links are discovered parents first. Deleted children first, so a parent removed with its
				// children finds none left (TermAdapter::delete() keeps a term a child still uses, MenuItemAdapter a link).
				$deletes[ $type ] = array_reverse( $of_type );
			}
		}

		$this->follow_parents( $context, $types, $items );
		$this->check_new_names( $context, $types, $items );
		$this->check_offers( $context, $items );
		$removed = RowTogether::next_to_its_row( array_merge( array(), ...array_reverse( array_values( $deletes ) ) ) );
		$ordered = $this->follow_owners( $context, array_merge( array_merge( array(), ...array_values( $writes ) ), $removed ) );
		// A group member's relinking is one choice with the removal or bring back it depends on, and runs after it.
		$ordered = GroupFollowers::tie( $context, $ordered );

		$seq     = 0;
		$removes = false;
		foreach ( $ordered as $item ) {
			$removal = Action::DELETE === $item->action || Action::TOMBSTONE === $item->action;
			// Room before the first removal, for links that wait for the last thing written (SettingTargets::wait()).
			$seq    += $removal && ! $removes && $seq > 0 ? SettingTargets::ROOM : 1;
			$removes = $removes || $removal;

			$item->seq = $seq;
		}

		return $ordered;
	}

	/**
	 * Hold children (NeedsParent) whose parent does not arrive on the destination (ParentFollowers).
	 *
	 * A parent the destination deleted while the source changed what is in it (a child created, changed or
	 * a conflict) is a delete versus modify situation: the parent becomes a conflict, decided for the parent
	 * and its children together. Its children the destination lost with it are linked too, so putting it back
	 * recreates them in it. A parent offered for creation where the destination already holds another resource
	 * with the same natural key (HasNaturalKey) is a conflict that names that resource, never a create.
	 * Children of a parent left out, blocked or simply not on the destination are held.
	 *
	 * Reads only the children that write and the destination's own resources of a parent type when a
	 * parent would be created. Repeating it gives the same result.
	 *
	 * @param SyncContext $context Sites.
	 * @param string[]    $types   Types in registration order.
	 * @param JobItem[]   $items   Items of every type, with their plan data for child and parent types.
	 */
	private function follow_parents( SyncContext $context, array $types, array $items ): void {
		$links = ParentFollowers::links( $context, $types );
		if ( array() === $links ) {
			return;
		}
		$parents = array();
		foreach ( $items as $item ) {
			if ( in_array( $item->type, $links, true ) ) {
				$parents[ $item->uuid ] = $item;
			}
		}
		foreach ( $links as $child_type => $parent_type ) {
			$declaration = ParentFollowers::adapter( $context, (string) $child_type );
			if ( null === $declaration ) {
				continue;
			}
			$source   = $context->source()->adapter( (string) $child_type );
			$children = array();
			$writing  = array();
			$asked    = array();
			foreach ( $items as $item ) {
				if ( $child_type !== $item->type || ( ! empty( $item->plan['deferred'] ) && ! BringBack::offered( $item ) ) || isset( $item->plan['blocked'] ) || ! empty( $item->plan['internal'] ) ) {
					continue;
				}
				$original = ParentFollowers::original( $item );
				$sibling  = ItemStatus::SKIPPED === $original['status'] && \StageBridge\Kernel\Compare\Reason::DESTINATION_DELETED === $original['reason'];
				$key      = $item->plan_string( 'source_key' );
				if ( ( ! ParentFollowers::writes( $original ) && ! $sibling ) || null === $key ) {
					continue;
				}
				$writing[] = $item;
				if ( null === $item->plan_string( 'parent' ) ) {
					$asked[] = $key;
				}
			}
			$found = ParentFollowers::parents_of( $source, $declaration, $asked );
			foreach ( $writing as $item ) {
				$parent = $item->plan_string( 'parent' ) ?? $found[ (string) $item->plan_string( 'source_key' ) ] ?? null;
				if ( null === $parent ) {
					continue;
				}
				$item->plan['parent']  = $parent;
				$children[ $parent ][] = $item;
			}
			foreach ( $children as $parent_uuid => $kids ) {
				$this->hold_children( $context, (string) $parent_type, (string) $parent_uuid, $parents[ $parent_uuid ] ?? null, $kids, $items );
			}
		}
	}

	/**
	 * Ask before creating a resource whose name another one on the destination only has (HasNaturalKey).
	 *
	 * Both were made by hand, one on each site, so creating it would add a second one: a second copy of a
	 * PHP snippet can stop a site. It becomes a conflict that names the other one, as a menu does
	 * (hold_children()), and is never offered as a create. One whose namesake this job removes waits for the
	 * next check, because a person can untick the removal or it can fail. One gone on the destination and
	 * changed on the source is not offered from the source either while another one has its name.
	 * Types that hold children are asked there.
	 * Reads the destination only for creates of those types.
	 *
	 * @param SyncContext $context Sites.
	 * @param string[]    $types   Types in registration order.
	 * @param JobItem[]   $items   Every item, with plan data for the types with a natural key.
	 */
	private function check_new_names( SyncContext $context, array $types, array $items ): void {
		$parents = ParentFollowers::links( $context, $types );
		foreach ( $items as $item ) {
			$creates = Action::CREATE === $item->action && ItemStatus::PENDING === $item->status;
			if ( ( ! $creates && ItemStatus::CONFLICT !== $item->status ) || in_array( $item->type, $parents, true ) || null === $item->plan_string( 'source_key' )
				|| null !== $item->plan_string( 'destination_fingerprint' ) || null === ParentFollowers::natural( $context, $item->type ) ) {
				continue;
			}
			if ( ! $creates ) {
				// One this job removes counts too: a person can untick the removal.
				list( $twin, $removed ) = $this->twin( $context, $item, $items );
				$twin                   = $twin ?? $removed;
				if ( null !== $twin ) {
					self::name_twin( $item, $twin, null !== $removed );
				}
				continue;
			}
			if ( self::held_alike( $item, $items ) ) {
				// Made by hand on both sites, and alike: there is nothing to copy and nothing to ask until one changes.
				$item->action         = Action::SKIP;
				$item->status         = ItemStatus::SKIPPED;
				$item->plan['reason'] = \StageBridge\Kernel\Compare\Reason::CONVERGED;
				continue;
			}
			list( $twin, $removed ) = $this->twin( $context, $item, $items );
			if ( null === $twin ) {
				if ( null !== $removed ) {
					PluginRequirements::block(
						$item,
						sprintf(
							/* translators: %s: title of the item this job removes. */
							__( 'Added at the next check. The other one named %s is removed first, so there are never two of them.', 'stagebridge' ),
							$removed
						)
					);
					$item->plan['waits_for_removal'] = $removed;
				}
				continue;
			}
			$item->action        = Action::CONFLICT;
			$item->status        = ItemStatus::CONFLICT;
			$item->conflict_type = ConflictType::UNKNOWN_CHANGED_ON_BOTH;
			$item->plan['twin']  = $twin;
			$item->conflict_data = array(
				'fields' => array(),
				'twin'   => $twin,
			);
		}
	}

	/**
	 * Note on a conflict which other resource on the destination has its name, so "use the source" is not offered.
	 *
	 * @param JobItem $item    Conflict.
	 * @param string  $twin    Its title.
	 * @param bool    $removed Whether this job removes the other one.
	 */
	private static function name_twin( JobItem $item, string $twin, bool $removed ): void {
		$item->plan['twin']          = $twin;
		$item->conflict_data['twin'] = $twin;
		if ( $removed ) {
			$item->plan['twin_removed'] = true;
		}
	}

	/**
	 * Whether the destination only has a resource with exactly the content an item would create.
	 *
	 * @param JobItem   $item  Create.
	 * @param JobItem[] $items Every item.
	 */
	private static function held_alike( JobItem $item, array $items ): bool {
		$fingerprint = $item->plan_string( 'source_fingerprint' );
		foreach ( $items as $other ) {
			if ( null !== $fingerprint && $item->type === $other->type && $item->uuid !== $other->uuid && Action::DELETE !== $other->action
				&& null === $other->plan_string( 'source_key' ) && $fingerprint === $other->plan_string( 'destination_fingerprint' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Withdraw an offer to bring back (BringBack) a resource whose name another resource on the destination
	 * has now (HasNaturalKey): creating it would make a second one with the same name (Planner::twin()), or
	 * that the destination would refuse to write (LinksGroupMembers: a translation whose language its
	 * group there holds now). Its row says why. Reads the destination only for offers of those types.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem[]   $items   Every item, with plan data for the types with a natural key.
	 */
	private function check_offers( SyncContext $context, array $items ): void {
		foreach ( $items as $item ) {
			if ( ! BringBack::offered( $item ) ) {
				continue;
			}
			$refusal = $this->refusal( $context, $item );
			if ( null !== $refusal ) {
				BringBack::withdraw( $item, BringBack::REFUSED );
				$item->plan['refusal'] = $refusal;
				continue;
			}
			if ( null === ParentFollowers::natural( $context, $item->type ) ) {
				continue;
			}
			list( $twin, $removed ) = $this->twin( $context, $item, $items );
			$name                   = $twin ?? $removed;
			if ( null !== $name ) {
				BringBack::withdraw( $item, BringBack::TWIN );
				$item->plan['twin'] = $name;
			}
		}
	}

	/**
	 * Why the destination would refuse to bring an offered item back, or null (LinksGroupMembers).
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item    Offer.
	 */
	private function refusal( SyncContext $context, JobItem $item ): ?string {
		$adapter = $context->destination()->adapter( $item->type );
		$key     = $item->plan_string( 'source_key' );
		if ( ! $adapter instanceof LinksGroupMembers || '' === $adapter->group_field() || null === $key ) {
			return null;
		}
		return $adapter->write_refusal( $context->destination()->identities()->local_key_for( $item->uuid ), $context->source()->adapter( $item->type )->export( $key ) );
	}

	/**
	 * Link one parent's children to it and hold them while it does not arrive (follow_parents()).
	 *
	 * @param SyncContext  $context     Sites.
	 * @param string       $parent_type Parent type.
	 * @param string       $parent_uuid Parent UUID.
	 * @param JobItem|null $parent_item      Parent item, null when the job has none.
	 * @param JobItem[]    $kids        Its children that write, and those the destination lost.
	 * @param JobItem[]    $items       Every item.
	 */
	private function hold_children( SyncContext $context, string $parent_type, string $parent_uuid, ?JobItem $parent_item, array $kids, array $items ): void {
		$writers = array_values(
			array_filter(
				$kids,
				static function ( JobItem $kid ): bool {
					return ParentFollowers::writes( ParentFollowers::original( $kid ) );
				}
			)
		);
		$offers  = array_filter( $kids, array( BringBack::class, 'offered' ) );
		if ( null === $parent_item ) {
			if ( array() === $writers && array() === $offers ) {
				return;
			}
			if ( ParentFollowers::present( $context, $parent_type, $parent_uuid ) ) {
				// Deleted from a parent the destination still has: each child is offered on its own.
				return;
			}
			foreach ( $offers as $kid ) {
				// Its parent is not on the destination and this job does not offer it: never written alone.
				BringBack::withdraw( $kid );
			}
			foreach ( $writers as $kid ) {
				ParentFollowers::align( null, $kid );
			}
			return;
		}

		$source_present = null !== $parent_item->plan_string( 'source_fingerprint' ) && null !== $parent_item->plan_string( 'source_key' );
		$gone           = null === $parent_item->plan_string( 'destination_fingerprint' );
		if ( $gone ) {
			// Gone with its parent: it comes back only with the parent (its offer, or a choice to put it back).
			foreach ( $offers as $kid ) {
				BringBack::withdraw( $kid );
			}
		}
		$offered = BringBack::offered( $parent_item );
		$promote = ItemStatus::SKIPPED === $parent_item->status && ( empty( $parent_item->plan['deferred'] ) || $offered ) && ! isset( $parent_item->plan['blocked'] )
			&& \StageBridge\Kernel\Compare\Reason::DESTINATION_DELETED === $parent_item->plan_string( 'reason' ) && $source_present && array() !== $writers;
		if ( $promote && $offered ) {
			// Changed inside on the source: a choice to make, not an offer.
			BringBack::withdraw( $parent_item );
		}
		$decided = ItemStatus::CONFLICT === $parent_item->status && $gone && $source_present;
		$creates = ItemStatus::PENDING === $parent_item->status && Action::CREATE === $parent_item->action && $gone && $source_present;

		if ( $promote || $decided || $creates ) {
			list( $twin, $removed ) = $this->twin( $context, $parent_item, $items );
			if ( $creates && null === $twin && null !== $removed ) {
				// The only other one with the name is removed by this job, after its writes: creating this one now
				// would hit the name WordPress keeps unique. It is created at the next check, once the other is gone.
				PluginRequirements::block(
					$parent_item,
					sprintf(
						/* translators: %s: name of the menu this job removes. */
						__( 'Added at the next check. The other menu named %s is removed first, because two menus cannot share a name.', 'stagebridge' ),
						$removed
					)
				);
				$parent_item->plan['waits_for_removal'] = $removed;
			} elseif ( $promote ) {
				// Deleted on the destination, changed inside on the source: delete versus modify, the person decides.
				$parent_item->plan['promoted_by_children'] = true;
				$parent_item->action                       = Action::CONFLICT;
				$parent_item->status                       = ItemStatus::CONFLICT;
				$parent_item->conflict_type                = ConflictType::MODIFY_VS_DELETE;
				$parent_item->conflict_data                = array( 'fields' => array() );
			} elseif ( $creates && null !== $twin ) {
				// Created on the destination by hand under the same name: never a second one.
				$parent_item->action        = Action::CONFLICT;
				$parent_item->status        = ItemStatus::CONFLICT;
				$parent_item->conflict_type = ConflictType::UNKNOWN_CHANGED_ON_BOTH;
				$parent_item->conflict_data = array( 'fields' => array() );
			}
			// "Use the source" would write it before the other one is removed, so it is not offered either (check_new_names()).
			$waits = null === $twin && ! $creates ? $removed : null;
			$twin  = $twin ?? $waits;
			if ( null !== $twin ) {
				self::name_twin( $parent_item, $twin, null !== $waits );
			} else {
				unset( $parent_item->plan['twin'], $parent_item->conflict_data['twin'] );
			}
			if ( ItemStatus::CONFLICT === $parent_item->status ) {
				$parent_item->conflict_data['children'] = count( $writers );
			}
		} elseif ( $offered && $gone && $source_present ) {
			// Offered to bring back (BringBack): every child it lost comes back with it when it is ticked.
			// Whether another one has its name now is checked once every parent is linked (check_offers()).
			$kids = array_values( $kids );
		} elseif ( ParentFollowers::arrives( $parent_item ) || ParentFollowers::present( $context, $parent_type, $parent_uuid ) ) {
			// There, or written by this job: only children that write are linked, so leaving the parent out holds them.
			if ( ParentFollowers::arrives( $parent_item ) && array() !== $writers ) {
				$parent_item->plan['parent_children'] = array_map(
					static function ( JobItem $kid ): string {
						return $kid->uuid;
					},
					$writers
				);
				foreach ( $writers as $kid ) {
					ParentFollowers::align( $parent_item, $kid );
				}
			}
			return;
		} elseif ( array() === $writers ) {
			return;
		} else {
			$kids = $writers;
		}

		$parent_item->plan['parent_children'] = array_map(
			static function ( JobItem $kid ): string {
				return $kid->uuid;
			},
			$kids
		);
		foreach ( $kids as $kid ) {
			ParentFollowers::align( $parent_item, $kid );
		}
	}

	/**
	 * Label of a resource of the parent's type on the destination only that has the same natural key
	 * (HasNaturalKey) as the parent on the source, and apart from it the label of one this job removes
	 * (a confirmed deletion: it existed in the baseline and is gone on the source).
	 *
	 * @param SyncContext $context     Sites.
	 * @param JobItem     $parent_item Parent item.
	 * @param JobItem[]   $items       Every item.
	 * @return array{0: string|null, 1: string|null} The twin that stays, and one this job removes.
	 */
	private function twin( SyncContext $context, JobItem $parent_item, array $items ): array {
		$natural = ParentFollowers::natural( $context, $parent_item->type );
		$key     = $parent_item->plan_string( 'source_key' );
		if ( null === $natural || null === $key ) {
			return array( null, null );
		}
		$source = $context->source()->adapter( $parent_item->type )->export( $key );
		$wanted = array();
		foreach ( $natural->natural_key_fields() as $field ) {
			$value = $source[ $field ] ?? null;
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$wanted[ $field ] = strtolower( trim( $value ) );
			}
		}
		if ( array() === $wanted ) {
			return array( null, null );
		}
		$destination = $context->destination()->adapter( $parent_item->type );
		$removed     = null;
		foreach ( $items as $item ) {
			$there = $item->plan_string( 'destination_key' );
			if ( $parent_item->type !== $item->type || $item->uuid === $parent_item->uuid || null !== $item->plan_string( 'source_key' ) || null === $there ) {
				continue;
			}
			$payload = $destination->export( $there );
			foreach ( $wanted as $field => $value ) {
				$other = $payload[ $field ] ?? null;
				if ( is_string( $other ) && strtolower( trim( $other ) ) === $value ) {
					$label = $payload['name'] ?? $payload['title'] ?? $other;
					$label = is_string( $label ) && '' !== $label ? $label : $other;
					if ( Action::DELETE === $item->action && ItemStatus::PENDING === $item->status && null !== $item->plan_string( 'baseline_fingerprint' ) ) {
						// Removed by this job: no twin, but this one waits until it is gone.
						$removed = $label;
						break;
					}
					return array( $label, null );
				}
			}
		}
		return array( null, $removed );
	}

	/**
	 * Items of a type paged by key in each site's discovery order (parents
	 * first, PagesDiscovery::discovery_keys()): source resources in the source's
	 * order, then destination only ones in the destination's, then the rest as
	 * planned. Pages are planned in ascending key order instead, so a resource
	 * moved under another parent during the check is never passed over.
	 *
	 * @param SyncContext $context Sites.
	 * @param string      $type    Resource type.
	 * @param JobItem[]   $items   Its items in planning order.
	 * @return JobItem[]
	 */
	private function in_run_order( SyncContext $context, string $type, array $items ): array {
		$source      = $context->source()->adapter( $type );
		$destination = $context->destination()->adapter( $type );
		if ( count( $items ) < 2 || ! $source instanceof PagesDiscovery || ! $destination instanceof PagesDiscovery || $source instanceof BucketedAdapter || ! $this->pages( $context, $type ) ) {
			return $items;
		}
		// Read once per request: in the request that planned the type's last page this costs no query.
		// One number per UUID (side and rank, Planner::packed_rank()), not a nested array: 20,000 posts.
		$ranks = array();
		foreach ( array( array( $source, $context->source()->identities() ), array( $destination, $context->destination()->identities() ) ) as $side => $site ) {
			$rank = $this->ranks( $type, $side, $site[0] );
			foreach ( $this->type_ids( $type, $side, $site[1], array_map( 'strval', array_keys( $rank ) ) ) as $uuid => $key ) {
				if ( ! isset( $ranks[ $uuid ] ) && isset( $rank[ $key ] ) ) {
					$ranks[ $uuid ] = self::packed_rank( $side, (int) $rank[ $key ] );
				}
			}
		}
		return self::sorted( $items, $ranks );
	}

	/**
	 * Items in run order: by side (0 source, 1 destination, 2 neither) and rank there, then in the
	 * order they came. An item no site ranks takes side 2 and its own place as its rank.
	 *
	 * @param JobItem[]                      $items Items.
	 * @param array<string, array<int, int>> $ranks Side and rank by UUID.
	 * @return JobItem[]
	 */
	public static function by_rank( array $items, array $ranks ): array {
		$packed = array();
		foreach ( $ranks as $uuid => $rank ) {
			$packed[ (string) $uuid ] = self::packed_rank( (int) $rank[0], (int) $rank[1] );
		}
		return self::sorted( $items, $packed );
	}

	/**
	 * A side and rank as one number that sorts as the pair does, or the pair itself where the
	 * number cannot hold it (a 32 bit PHP, a rank past 2^31).
	 *
	 * @param int $side Side, 0 to 2.
	 * @param int $rank Rank, 0 or more.
	 * @return int|array<int, int>
	 */
	private static function packed_rank( int $side, int $rank ) {
		if ( PHP_INT_SIZE < 8 || $rank < 0 || $rank >= self::RANK_LIMIT || $side < 0 || $side > 2 ) {
			return array( $side, $rank );
		}
		return $side * self::RANK_LIMIT + $rank;
	}

	/**
	 * Sort items by packed rank, then by the order they came: one number per item, so a type with
	 * 20,000 items keeps no second copy of itself in sort tuples. Gives what the tuple sort gives.
	 *
	 * @param JobItem[]                          $items Items.
	 * @param array<string, int|array<int, int>> $ranks Packed ranks by UUID.
	 * @return JobItem[]
	 */
	private static function sorted( array $items, array $ranks ): array {
		$items = array_values( $items );
		$count = count( $items );
		$keys  = array();
		foreach ( $items as $index => $item ) {
			$rank = $ranks[ $item->uuid ] ?? self::packed_rank( 2, $index );
			if ( ! is_int( $rank ) || $count >= self::INDEX_LIMIT ) {
				$keys = null;
				break;
			}
			$keys[] = $rank * self::INDEX_LIMIT + $index;
		}
		if ( null !== $keys ) {
			sort( $keys );
			$sorted = array();
			foreach ( $keys as $key ) {
				$sorted[] = $items[ $key % self::INDEX_LIMIT ];
			}
			return $sorted;
		}
		// Ranks too large for one number: the pair sort, as it always was.
		$keyed = array();
		foreach ( $items as $index => $item ) {
			$rank    = $ranks[ $item->uuid ] ?? array( 2, $index );
			$keyed[] = array( is_int( $rank ) ? array( intdiv( $rank, self::RANK_LIMIT ), $rank % self::RANK_LIMIT ) : $rank, $index, $item );
		}
		usort(
			$keyed,
			static function ( array $a, array $b ): int {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);
		return array_column( $keyed, 2 );
	}

	/**
	 * Whether an item may be an overlay removal that follows its owner, judged
	 * from its type, action and conflict only (no plan data needed).
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item    Item.
	 */
	public static function may_follow( SyncContext $context, JobItem $item ): bool {
		return ( Action::DELETE === $item->action || ConflictType::DELETE_VS_MODIFY === $item->conflict_type )
			&& $context->destination()->adapter( $item->type ) instanceof OverlayAdapter;
	}

	/**
	 * The owner UUID an overlay removal would follow, null when it follows none.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem     $item    Item with its plan data.
	 */
	public static function owner_of( SyncContext $context, JobItem $item ): ?string {
		$adapter = $context->destination()->adapter( $item->type );
		$key     = $item->plan_string( 'destination_key' );
		if ( ! $adapter instanceof OverlayAdapter || ! self::may_follow( $context, $item ) || null !== $item->plan_string( 'source_fingerprint' ) || null === $key ) {
			return null;
		}
		return $adapter->owner_uuid( $key );
	}

	/**
	 * Attach overlay removals to their owner's removal (OverlayAdapter).
	 *
	 * An overlay is never deleted on its own. A removal whose owner's item in
	 * this job removes the owner on the source runs right after that item and
	 * follows it (Executor). Any other overlay removal is held back.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem[]   $ordered Items in run order.
	 * @return list<JobItem>
	 */
	private function follow_owners( SyncContext $context, array $ordered ): array {
		$by_uuid = array();
		foreach ( $ordered as $item ) {
			$by_uuid[ $item->uuid ] = $item;
		}

		$rest      = array();
		$followers = array();
		foreach ( $ordered as $item ) {
			$adapter = $context->destination()->adapter( $item->type );
			$key     = $item->plan_string( 'destination_key' );
			$removes = self::may_follow( $context, $item ) && null === $item->plan_string( 'source_fingerprint' );
			if ( ! $adapter instanceof OverlayAdapter || ! $removes || null === $key ) {
				$rest[] = $item;
				continue;
			}
			$owner      = $adapter->owner_uuid( $key );
			$owner_item = null === $owner ? null : ( $by_uuid[ $owner ] ?? null );
			// Only an owner this job removes takes its overlay along: an owner kept as destination
			// only (no baseline), unchanged or skipped is not removed, so neither is its overlay.
			$owner_removed = null !== $owner_item && ( Action::DELETE === $owner_item->action || '' !== $owner_item->conflict_type );
			if ( ! $owner_removed || null !== $owner_item->plan_string( 'source_fingerprint' ) || null === $owner_item->plan_string( 'destination_key' ) ) {
				PluginRequirements::block( $item, __( 'Kept: these settings are only removed together with the page, post or product they belong to.', 'stagebridge' ) );
				// Held back by the owner rule, not by a missing plugin: the review words it so.
				$item->plan['held_with_owner'] = true;
				$rest[]                        = $item;
				continue;
			}
			$item->plan['follows_owner']    = $owner;
			$followers[ (string) $owner ][] = $item;
		}

		$result = array();
		foreach ( $rest as $item ) {
			$result[] = $item;
			$attached = $followers[ $item->uuid ] ?? array();
			if ( array() === $attached ) {
				continue;
			}
			$item->plan['overlay_followers'] = array_map(
				static function ( JobItem $follower ): string {
					return $follower->uuid;
				},
				$attached
			);
			// An overlay changed on the destination makes its owner's removal a delete versus modify conflict too.
			$changed = array();
			foreach ( $attached as $follower ) {
				if ( '' !== $follower->conflict_type ) {
					$changed[] = $follower->uuid;
				}
				$result[] = $follower;
			}
			if ( array() !== $changed && ( ItemStatus::PENDING === $item->status || ItemStatus::CONFLICT === $item->status ) ) {
				if ( '' === $item->conflict_type ) {
					$item->action        = Action::CONFLICT;
					$item->status        = ItemStatus::CONFLICT;
					$item->conflict_type = ConflictType::DELETE_VS_MODIFY;
					$item->conflict_data = array( 'fields' => array() );
				}
				$item->conflict_data['overlays'] = $changed;
			}
			// While the owner's removal is undecided its overlay removals are left out with it (OwnerFollowers).
			foreach ( $attached as $follower ) {
				OwnerFollowers::align( $item, $follower );
			}
		}
		return $result;
	}

	/**
	 * Items for one resource type, unordered.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param Job         $job     Stored job.
	 * @param string      $type    Resource type.
	 * @return list<JobItem>
	 */
	private function plan_type( SyncContext $context, Job $job, string $type ): array {
		$source_adapter      = $context->source()->adapter( $type );
		$destination_adapter = $context->destination()->adapter( $type );
		if ( $this->skips_type( $context, $job, $type, $source_adapter, $destination_adapter, true ) ) {
			return array();
		}
		$this->match_new( $context, $job, $type, $source_adapter, $destination_adapter );

		$source      = $this->discover( $source_adapter, $context->source()->identities(), $type );
		$destination = $this->discover( $destination_adapter, $context->destination()->identities(), $type );

		$baseline = array();
		foreach ( $context->baseline()->for_type( $type ) as $entry ) {
			$baseline[ $entry->uuid() ] = $entry;
		}

		$items = $this->compare( $context, $job, $type, $source_adapter, $destination_adapter, $source, $destination, $baseline );

		if ( $source_adapter instanceof GroupedAdapter ) {
			$this->hold_groups( $items, $source_adapter );
		}
		$this->finish_items( $context, $source_adapter, $items );
		self::hold_unmatched( $job, $items );

		return $this->record_converged( $context, $job, $type, $items )[0];
	}

	/**
	 * Give a resource made on both sites since the last sync one identity, before the type is compared
	 * (MatchesNewResources): a category "Events" added on staging and on live is one category.
	 *
	 * Only resources without a baseline under either identity, whose match key is held once on each site
	 * and whose context (parent, language) is equal. Parents come first, so a child sees its parent
	 * matched. Only identities are written, under the adoption guard. Neither site's content changes.
	 *
	 * The background check never changes an identity a site already gives. Such a pair waits for a check a
	 * person starts, and the source's is not offered meanwhile (hold_unmatched()): creating it would fail.
	 *
	 * @param SyncContext     $context             Sites and baseline.
	 * @param Job             $job                 Job being planned.
	 * @param string          $type                Resource type.
	 * @param ResourceAdapter $source_adapter      Source adapter.
	 * @param ResourceAdapter $destination_adapter Destination adapter.
	 */
	private function match_new( SyncContext $context, Job $job, string $type, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter ): void {
		if ( ! $source_adapter instanceof MatchesNewResources || ! $destination_adapter instanceof MatchesNewResources
			|| ! $context->advances_baseline() || $context->replaces_folders() ) {
			return;
		}
		$source      = $source_adapter->new_match_keys();
		$destination = null === $source ? null : $destination_adapter->new_match_keys();
		if ( null === $source || null === $destination ) {
			return;
		}
		$source      = self::by_match_key( $source );
		$destination = self::by_match_key( $destination );
		$matched     = array_intersect_key( $source, $destination );
		if ( array() === self::new_on_both( $context, $type, $matched, $destination ) ) {
			return;
		}
		$work = function () use ( $context, $job, $type, $source_adapter, $destination_adapter, $matched, $destination ): bool {
			// Read again: another planning may have matched them before this one held the type.
			$this->match_pairs( $context, $job, $type, $source_adapter, $destination_adapter, self::new_on_both( $context, $type, $matched, $destination ) );
			return true;
		};
		if ( null === $this->adoption_guard ) {
			$work();
			return;
		}
		( $this->adoption_guard )( $job, $type, $work );
	}

	/**
	 * The matched resources that have no common identity yet and no baseline under the ones they have
	 * (a tombstone is none: an Undo of a pull that brought a category leaves one).
	 *
	 * @param SyncContext           $context     Sites and baseline.
	 * @param string                $type        Resource type.
	 * @param array<string, string> $matched     Source key by match key.
	 * @param array<string, string> $destination Destination key by match key.
	 * @return list<array{0: string, 1: string|null, 2: string, 3: string|null}> Source key, its identity, destination key, its identity.
	 */
	private static function new_on_both( SyncContext $context, string $type, array $matched, array $destination ): array {
		$from_all = self::identities_of( $context->source()->identities(), $type, array_values( $matched ) );
		$to_all   = self::identities_of( $context->destination()->identities(), $type, array_values( array_intersect_key( $destination, $matched ) ) );
		$pairs    = array();
		foreach ( $matched as $match => $source_key ) {
			$from = $from_all[ $source_key ] ?? null;
			$to   = $to_all[ $destination[ $match ] ] ?? null;
			if ( null !== $from && $from === $to ) {
				continue;
			}
			foreach ( array( $from, $to ) as $uuid ) {
				$entry = null === $uuid ? null : $context->baseline()->get( $uuid );
				if ( null !== $entry && ! $entry->is_tombstoned() ) {
					continue 2;
				}
			}
			$pairs[] = array( $source_key, $from, $destination[ $match ], $to );
		}
		return $pairs;
	}

	/**
	 * Write one identity for each pair whose context is equal (match_new()).
	 *
	 * Live's identity is never replaced, in either direction: recovery copies name resources by it, and an
	 * Undo of an older pull would put a post back without its category. So staging takes live's.
	 *
	 * Live without one takes staging's, unless something still waits for that: a pull that could not create
	 * the category left the post on live waiting under it. Under a new identity that post shows as changed
	 * on staging, so the review offers it and the pull files it. Kept, both sites would read alike and it
	 * would stay without its category for good. One an Undo or a deletion left a tombstone for is not
	 * given to live either: a resource made again is a new one.
	 *
	 * A site can hold thousands of new resources, so a request that worked MATCH_SECONDS here stops: the
	 * identities written stay, and the next request goes on with the rest.
	 *
	 * @param SyncContext                                                       $context             Sites and baseline.
	 * @param Job                                                               $job                 Job being planned.
	 * @param string                                                            $type                Resource type.
	 * @param MatchesNewResources                                               $source_adapter      Source adapter.
	 * @param MatchesNewResources                                               $destination_adapter Destination adapter.
	 * @param list<array{0: string, 1: string|null, 2: string, 3: string|null}> $pairs               From new_on_both().
	 * @throws IncompleteWork When more is left than one request should do.
	 */
	private function match_pairs( SyncContext $context, Job $job, string $type, MatchesNewResources $source_adapter, MatchesNewResources $destination_adapter, array $pairs ): void {
		$source_ids  = $context->source()->identities();
		$target_ids  = $context->destination()->identities();
		$from_live   = 'live' === $context->source()->name();
		$started     = microtime( true );
		$writes      = array();
		$waiting     = array();
		$interrupted = false;
		foreach ( $pairs as list( $source_key, $from, $destination_key, $to ) ) {
			if ( array() !== $writes && microtime( true ) - $started > self::MATCH_SECONDS ) {
				$interrupted = true;
				break;
			}
			$mine   = $source_adapter->new_match_context( $source_key );
			$theirs = $destination_adapter->new_match_context( $destination_key );
			// A parent that waits for a person's check is one parent already.
			if ( null === $mine || null === $theirs || strtr( $theirs, $waiting ) !== $mine ) {
				continue;
			}
			$uuid = $from_live ? $from : $to;
			if ( null === $uuid ) {
				$staging_s = $from_live ? $to : $from;
				$usable    = null !== $staging_s && null === $context->baseline()->get( $staging_s )
					&& ! $source_adapter->waits_for_identity( $staging_s ) && ! $destination_adapter->waits_for_identity( $staging_s );
				$uuid      = $usable ? $staging_s : Uuid::v4();
			}
			if ( ! $context->remaps_identities() && ( ( null !== $from && $from !== $uuid ) || ( null !== $to && $to !== $uuid ) ) ) {
				if ( null === $from ) {
					$from = Uuid::v4();
					$source_ids->map( $from, $type, $source_key );
				}
				$job->metrics[ self::MATCH_WAITS ][ $from ] = 1;
				if ( null !== $to ) {
					$waiting[ $to ] = $from;
				}
				continue;
			}
			$held_source      = $source_ids->local_key_for( $uuid );
			$held_destination = $target_ids->local_key_for( $uuid );
			if ( ( null !== $held_source && $held_source !== $source_key ) || ( null !== $held_destination && $held_destination !== $destination_key ) ) {
				// The identity names another resource on one site: never two resources with one identity.
				continue;
			}
			try {
				foreach ( array( array( $source_ids, $source_key, $from ), array( $target_ids, $destination_key, $to ) ) as list( $identities, $key, $had ) ) {
					if ( $had === $uuid ) {
						continue;
					}
					if ( null !== $had ) {
						$identities->unmap( $had );
					}
					$identities->map( $uuid, $type, $key );
				}
			} catch ( \RuntimeException $e ) {
				// Another request gave the resource an identity meanwhile: the read back below fails this
				// request, and the next try pairs it.
				unset( $e );
			}
			$writes[] = array( $uuid, $source_key, $from, $destination_key, $to );
		}
		self::confirm_identities( $type, $source_ids, $target_ids, $writes );
		if ( $interrupted ) {
			throw new IncompleteWork( 'adopting', array( 'type' => $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Progress kept in the job, never rendered as HTML.
		}
	}

	/**
	 * Do not offer a new resource whose match waits for a check a person starts (match_new()).
	 *
	 * @param Job       $job   Job being planned.
	 * @param JobItem[] $items Items of one type.
	 */
	private static function hold_unmatched( Job $job, array $items ): void {
		$waits = (array) ( $job->metrics[ self::MATCH_WAITS ] ?? array() );
		if ( array() === $waits ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( Action::CREATE === $item->action && isset( $waits[ $item->uuid ] ) ) {
				PluginRequirements::block( $item, PluginRequirements::match_waits() );
			}
		}
	}

	/**
	 * Whether a type gets no items at all: a plugin or theme this pair predates,
	 * or a source that reports itself inactive. A type the pair predates whose
	 * adapters adopt existing resources is adopted first (adopt()) and then
	 * planned like any other.
	 *
	 * A type an earlier request of the check adopted ahead is adopted again at
	 * its own turn (its first page), so resources both sites made since that
	 * request are paired too, never planned as a copy on each site. That
	 * adoption changes no identity either site gives (adopt()'s $keep_identities),
	 * so nothing planned earlier in the check is remapped.
	 *
	 * @param SyncContext     $context             Sites.
	 * @param Job             $job                 Job, noting blocked types.
	 * @param string          $type                Resource type.
	 * @param ResourceAdapter $source_adapter      Source adapter.
	 * @param ResourceAdapter $destination_adapter Destination adapter.
	 * @param bool            $first_page          Whether this is the type's first page, the start of its turn.
	 */
	private function skips_type( SyncContext $context, Job $job, string $type, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, bool $first_page ): bool {
		$this->adopt_ahead( $context, $job );
		if ( $first_page && isset( $this->adopted_ahead['earlier'][ $type ] ) ) {
			$this->adopt( $context, $job, $type, $source_adapter, $destination_adapter, true );
		}
		$predated     = $context->predates_type( $type );
		$switched_off = null;
		$next_sync    = false;
		if ( ! $predated && $context->adopts_type( $type ) ) {
			$ahead   = $this->adopted_ahead['types'] ?? array();
			$adopted = array_key_exists( $type, $ahead ) ? $ahead[ $type ] : $this->adopt( $context, $job, $type, $source_adapter, $destination_adapter );
			if ( true === $adopted ) {
				$context->note_adopted( $type );
			} elseif ( false === $adopted ) {
				// Only a check a person starts may change an identity a site gives: no items now, and no
				// note that staging must be made again, which would not be true.
				$job->metrics['blocked_types'][ $type ] = ( new PluginRequirements() )->adoption_waits( $context, $type );
				return true;
			} else {
				// Not now: blocked as a type the pair predates, as before. A plugin switched off on one
				// site is all that stops it, so the note says to switch it on, not to make staging again.
				$predated = true;
				foreach ( array( array( $source_adapter, $context->source() ), array( $destination_adapter, $context->destination() ) ) as list( $adapter, $site ) ) {
					if ( $adapter instanceof SourceActivity && ! $adapter->source_active() ) {
						$switched_off = $site;
						break;
					}
				}
				// A job that moves no baseline (a package install) never adopts: the next pull or push does.
				$next_sync = null === $switched_off && ( ! $context->advances_baseline() || $context->replaces_folders() );
			}
		}
		if ( $predated ) {
			// Dormant data on two sites that both report the plugin or theme off is left untouched, without a note.
			if ( $source_adapter instanceof \StageBridge\Kernel\Contracts\PluginAdapter && $destination_adapter instanceof \StageBridge\Kernel\Contracts\PluginAdapter
				&& 'no' === ( $source_adapter->platform()['active'] ?? '' ) && 'no' === ( $destination_adapter->platform()['active'] ?? '' ) ) {
				return true;
			}
			foreach ( array( $source_adapter, $destination_adapter ) as $adapter ) {
				if ( $adapter instanceof \StageBridge\Kernel\Contracts\CreationData
					&& $adapter instanceof \StageBridge\Kernel\Contracts\PluginAdapter
					&& 'yes' !== ( $adapter->platform()['active'] ?? '' )
					&& ! $adapter->has_creation_data() ) {
					continue;
				}
				$requirements = new PluginRequirements();
				if ( null !== $switched_off ) {
					$note = $requirements->switched_off( $context, $type, $switched_off );
				} elseif ( $next_sync ) {
					$note = $requirements->at_next_sync( $context, $type );
				} else {
					$note = $requirements->predated( $context, $type );
				}
				$job->metrics['blocked_types'][ $type ] = $note;
				break;
			}
			return true;
		}

		return $source_adapter instanceof SourceActivity && ! $source_adapter->source_active();
	}

	/**
	 * Adopt every type the pair adopts (SyncContext::adopts_type()) before the first type of a request is planned.
	 *
	 * A design, a menu or any other resource can name resources of an adoptable type, and is often planned
	 * before that type's own turn (Elementor pages before Elementor Pro's templates). Until the type is
	 * adopted, each site reads such a reference as an identity of its own, so a page nobody edited
	 * differed between the sites and was a conflict on the first check after the type became adoptable
	 * (installing StageBridge Pro, or switching Elementor Pro on, on a pair made before). Adopted first,
	 * both sites read the one identity adoption gives, from the first check on.
	 *
	 * Once in each job: what adopt() gave each type is kept for the type's own turn (skips_type()), and
	 * an adopted type, or one left for a check a person starts, is kept in the job (ADOPTED_AHEAD), so
	 * the job's later requests read no keys again, but for the adopted type's own turn when that comes
	 * in a later request (skips_type()). A type adoption cannot settle now is left to its own turn, which
	 * blocks it as before. Only types the context plans. Nothing but identities is written, under the
	 * adoption guard, which may throw IncompleteWork to try in a later request.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param Job         $job     Job being planned.
	 */
	private function adopt_ahead( SyncContext $context, Job $job ): void {
		if ( null !== $this->adopted_ahead && $this->adopted_ahead['job'] === $job->id ) {
			return;
		}
		$earlier = (array) ( $job->metrics[ self::ADOPTED_AHEAD ] ?? array() );
		$results = array();
		$before  = array();
		foreach ( array_intersect( $context->adoptable_types(), $context->shared_types() ) as $type ) {
			$known = $earlier[ $type ] ?? null;
			if ( self::NOT_ADOPTED === $known ) {
				// An earlier request found the type's baseline: this one reads none to know.
				$context->note_baseline( $type, true );
				continue;
			}
			if ( is_bool( $known ) ) {
				// Adopted, or left for a check a person starts, while the pair held no baseline of the type.
				$context->note_baseline( $type, false );
				$results[ $type ] = $known;
				if ( true === $known ) {
					$before[ $type ] = true;
				}
			} elseif ( ! $context->adopts_type( $type ) ) {
				$job->metrics[ self::ADOPTED_AHEAD ][ $type ] = self::NOT_ADOPTED;
				continue;
			} else {
				$results[ $type ] = $this->adopt( $context, $job, $type, $context->source()->adapter( $type ), $context->destination()->adapter( $type ) );
			}
			if ( null !== $results[ $type ] ) {
				$job->metrics[ self::ADOPTED_AHEAD ][ $type ] = $results[ $type ];
			}
			if ( true === $results[ $type ] ) {
				$context->note_adopted( $type );
			}
		}
		$this->adopted_ahead = array(
			'job'     => $job->id,
			'types'   => $results,
			'earlier' => $before,
		);
	}

	/**
	 * Adopt the existing resources of a type the pair predates (AdoptsExistingResources, Daniel, 2026-12-07).
	 *
	 * Resources the adapters match on both sites get one identity: the one either site already gives
	 * it, else one derived from the pair, the type and the match key (adopted_uuid()), so every
	 * planning, in either direction and in any order, picks the same. Then the type is planned like any
	 * other: with no baseline, a matched resource held alike is a converged one (a check records its
	 * baseline and plans no item), one that differs is a conflict for a person to choose, one on the
	 * source only is new and one on the destination only is preserved. Nothing is deleted, nothing
	 * changes on either site, and nothing but identities is written: no baseline of its own. So it
	 * runs again on each check until the type has a baseline (SyncContext::adopts_type()).
	 *
	 * Two resources match when their keys are equal. A key listed twice on a site matches nothing. A
	 * resource both sites already give different identities (each site's reference reading gives one)
	 * keeps, on both sites, the one other content already uses, and the other is forgotten (Daniel,
	 * 2026-12-07): see kept_identity(). The lower of the two only breaks a tie, when neither or both
	 * are in use. The background check never changes an identity and leaves the whole type for a check
	 * a person starts. A pair whose identity the other site gives another resource is left unpaired.
	 *
	 * Only while both sites' adapters adopt, both are active and the context moves the baseline, and
	 * under the adoption guard (adopt_with()), which holds the type for one planning at a time.
	 *
	 * With $keep_identities (the type's own turn in a later request of a check that adopted it ahead,
	 * skips_type()), only resources that neither site, or one site only, gives an identity are paired:
	 * a resource both sites give one is left as it is, so nothing planned earlier is remapped.
	 *
	 * @param SyncContext     $context             Sites and baseline.
	 * @param Job             $job                 Job being planned.
	 * @param string          $type                Resource type.
	 * @param ResourceAdapter $source_adapter      Source adapter.
	 * @param ResourceAdapter $destination_adapter Destination adapter.
	 * @param bool            $keep_identities     Whether to leave every identity a site gives as it is.
	 * @return bool|null True when the type was adopted, false when it waits for a check a person starts
	 *                   (an identity would have to change), null when it cannot be adopted now.
	 */
	private function adopt( SyncContext $context, Job $job, string $type, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, bool $keep_identities = false ): ?bool {
		if ( ! $source_adapter instanceof AdoptsExistingResources || ! $destination_adapter instanceof AdoptsExistingResources
			|| ! $context->advances_baseline() || $context->replaces_folders() ) {
			return null;
		}
		$off = false;
		foreach ( array( $source_adapter, $destination_adapter ) as $adapter ) {
			if ( $adapter instanceof SourceActivity && ! $adapter->source_active() ) {
				$off = true;
			}
		}
		if ( $off && ( ! $source_adapter instanceof Contracts\PairsWhileOff || ! $source_adapter->pairs_while_off() ) ) {
			return null;
		}
		$work    = function () use ( $context, $type, $source_adapter, $destination_adapter, $keep_identities ): bool {
			return $this->pair_identities( $context, $type, $source_adapter, $destination_adapter, $keep_identities );
		};
		$adopted = null === $this->adoption_guard ? $work() : (bool) ( $this->adoption_guard )( $job, $type, $work );
		// Off on a site, only the identities are matched (PairsWhileOff): the type waits as before.
		return $off ? null : $adopted;
	}

	/**
	 * Let a caller hold a type while it is adopted (adopt()): the guard gets the job, the type and the
	 * work, runs the work and returns its result, or throws IncompleteWork to try in a later request.
	 *
	 * @param callable|null $guard function ( Job $job, string $type, callable $work ): bool.
	 */
	public function adopt_with( ?callable $guard ): void {
		$this->adoption_guard = $guard;
	}

	/**
	 * Give matched resources of a type one identity on both sites (adopt()).
	 *
	 * @param SyncContext             $context             Sites.
	 * @param string                  $type                Resource type.
	 * @param AdoptsExistingResources $source_adapter      Source adapter.
	 * @param AdoptsExistingResources $destination_adapter Destination adapter.
	 * @param bool                    $keep_identities     Whether to leave every identity a site gives as it is.
	 * @return bool False when an identity would have to change and the context does not allow it.
	 */
	private function pair_identities( SyncContext $context, string $type, AdoptsExistingResources $source_adapter, AdoptsExistingResources $destination_adapter, bool $keep_identities ): bool {
		$source      = self::by_match_key( $source_adapter->adoption_keys() );
		$destination = self::by_match_key( $destination_adapter->adoption_keys() );
		$matched     = array_intersect_key( $source, $destination );
		if ( array() === $matched ) {
			return true;
		}
		$source_ids = $context->source()->identities();
		$target_ids = $context->destination()->identities();
		// One query for each 500 resources on each site, never one for each resource.
		$from_all    = self::identities_of( $source_ids, $type, array_values( array_intersect_key( $source, $matched ) ) );
		$to_all      = self::identities_of( $target_ids, $type, array_values( array_intersect_key( $destination, $matched ) ) );
		$assignments = array();
		foreach ( $matched as $match => $source_key ) {
			$destination_key = $destination[ $match ];
			$from            = $from_all[ $source_key ] ?? null;
			$to              = $to_all[ $destination_key ] ?? null;
			if ( null !== $from && $from === $to ) {
				continue;
			}
			if ( $keep_identities && null !== $from && null !== $to ) {
				// Both sites gave it an identity of its own since the check adopted ahead: left as it is.
				continue;
			}
			if ( null !== $from && null !== $to ) {
				if ( ! $context->remaps_identities() ) {
					return false;
				}
				$uuid = self::kept_identity( $context, $from, $to, $source_adapter, $destination_adapter );
			} else {
				$uuid = $from ?? $to ?? self::adopted_uuid( $context->pair_id(), $type, (string) $match );
			}
			$assignments[] = array( $uuid, $source_key, $from, $destination_key, $to );
		}
		if ( array() === $assignments ) {
			return true;
		}
		$uuids = array_column( $assignments, 0 );
		foreach ( array( $source_ids, $target_ids ) as $identities ) {
			if ( $identities instanceof \StageBridge\Kernel\Contracts\ReadsAhead ) {
				$identities->read_ahead( $uuids );
			}
		}
		$writes = array();
		try {
			foreach ( $assignments as list( $uuid, $source_key, $from, $destination_key, $to ) ) {
				$held_source      = $from === $uuid ? $source_key : $source_ids->local_key_for( $uuid );
				$held_destination = $to === $uuid ? $destination_key : $target_ids->local_key_for( $uuid );
				if ( ( null !== $held_source && $held_source !== $source_key ) || ( null !== $held_destination && $held_destination !== $destination_key ) ) {
					// The identity names another resource on one site: never two resources with one identity.
					continue;
				}
				$writes[] = array( $uuid, $source_key, $from, $destination_key, $to );
			}
		} finally {
			foreach ( array( $source_ids, $target_ids ) as $identities ) {
				if ( $identities instanceof \StageBridge\Kernel\Contracts\ReadsAhead ) {
					$identities->forget_read_ahead();
				}
			}
		}
		foreach ( $writes as list( $uuid, $source_key, $from, $destination_key, $to ) ) {
			try {
				foreach ( array( array( $source_ids, $source_key, $from ), array( $target_ids, $destination_key, $to ) ) as list( $identities, $key, $had ) ) {
					if ( $had === $uuid ) {
						continue;
					}
					if ( null !== $had ) {
						$identities->unmap( $had );
					}
					$identities->map( $uuid, $type, $key );
				}
			} catch ( \RuntimeException $e ) {
				// Another request gave the resource an identity meanwhile: the read back below fails this
				// request. A normal try pairs it next time. In keep mode both sites now hold an identity, so
				// the retry skips the pair and the template stays split (known limit, docs/pro-1.0.1.md).
				unset( $e );
			}
		}
		self::confirm_identities( $type, $source_ids, $target_ids, $writes );
		return true;
	}

	/**
	 * Read back the identities adoption wrote, one query for each 500 resources on each site, and fail the
	 * request when a pair it matched has no one identity on both sites.
	 *
	 * A site's store can lose a write without a word: WpdbResourceTable::map() only notes the database's
	 * error. Planned on, discovery gave that resource a random identity on that site, so the review offered
	 * it as new plus a copy on the destination only, and a push from that review added a second copy for
	 * good. DiscoveryUnreadable fails the planning step instead: it is tried again, and after the usual
	 * tries the check stops with nothing planned (SyncKernel::PLAN_TRIES).
	 *
	 * @param string                                                                             $type       Resource type.
	 * @param IdentityMap                                                                        $source_ids Source identities.
	 * @param IdentityMap                                                                        $target_ids Destination identities.
	 * @param array<int, array{0: string, 1: string, 2: string|null, 3: string, 4: string|null}> $writes     Pairs written: identity, source key, its earlier identity, destination key, its earlier identity.
	 * @throws \StageBridge\WordPress\Adapters\DiscoveryUnreadable When a pair has no one identity on both sites.
	 */
	private static function confirm_identities( string $type, IdentityMap $source_ids, IdentityMap $target_ids, array $writes ): void {
		if ( array() === $writes ) {
			return;
		}
		$from_all = self::identities_of( $source_ids, $type, array_column( $writes, 1 ) );
		$to_all   = self::identities_of( $target_ids, $type, array_column( $writes, 3 ) );
		$missing  = 0;
		foreach ( $writes as $write ) {
			$from = $from_all[ $write[1] ] ?? null;
			if ( null === $from || ( $to_all[ $write[3] ] ?? null ) !== $from ) {
				++$missing;
			}
		}
		if ( $missing > 0 ) {
			throw new \StageBridge\WordPress\Adapters\DiscoveryUnreadable( 'the identities adoption wrote for ' . $type, sprintf( '%1$d of %2$d not stored on both sites', $missing, count( $writes ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
	}

	/**
	 * Identities a site already gives local keys of a type, by local key, read in pages.
	 *
	 * @param IdentityMap $identities Site identities.
	 * @param string      $type       Resource type.
	 * @param string[]    $keys       Local keys.
	 * @return array<string, string> UUID by local key, for the keys that have one.
	 */
	private static function identities_of( IdentityMap $identities, string $type, array $keys ): array {
		$found = array();
		if ( ! $identities instanceof PrimesIdentities ) {
			foreach ( $keys as $key ) {
				$uuid = $identities->uuid_for( $type, $key );
				if ( null !== $uuid ) {
					$found[ $key ] = $uuid;
				}
			}
			return $found;
		}
		foreach ( array_chunk( $keys, 500 ) as $page ) {
			foreach ( $identities->prime_identities( array( $type => $page ) ) as $type_key => $uuid ) {
				if ( null !== $uuid ) {
					$found[ substr( (string) $type_key, strlen( $type ) + 1 ) ] = (string) $uuid;
				}
			}
		}
		return $found;
	}

	/**
	 * Which of two identities both sites give one resource it keeps: the one other content already uses
	 * (Daniel, 2026-12-07), else the lower, which only breaks a tie when neither or both are in use.
	 *
	 * In use means StageBridge recorded it as used: the pair's baseline holds an entry for it, or
	 * content on either site waits for it (AdoptsExistingResources::identity_in_use(), a reference
	 * a sync wrote that could not find it there). Content refers to other resources by local ID and
	 * gets the UUID only when it is read, so these are what still name the forgotten UUID afterwards.
	 * Asked only for a resource both sites give different identities, which is rare.
	 *
	 * @param SyncContext             $context             Sites and baseline.
	 * @param string                  $from                Source's identity.
	 * @param string                  $to                  Destination's identity.
	 * @param AdoptsExistingResources $source_adapter      Source adapter.
	 * @param AdoptsExistingResources $destination_adapter Destination adapter.
	 */
	private static function kept_identity( SyncContext $context, string $from, string $to, AdoptsExistingResources $source_adapter, AdoptsExistingResources $destination_adapter ): string {
		$used      = static function ( string $uuid ) use ( $context, $source_adapter, $destination_adapter ): bool {
			return null !== $context->baseline()->get( $uuid ) || $source_adapter->identity_in_use( $uuid ) || $destination_adapter->identity_in_use( $uuid );
		};
		$from_used = $used( $from );
		$to_used   = $used( $to );
		if ( $from_used !== $to_used ) {
			return $from_used ? $from : $to;
		}
		return strcmp( $from, $to ) <= 0 ? $from : $to;
	}

	/**
	 * Local keys by match key, leaving out match keys listed more than once.
	 *
	 * @param array<int|string, string> $keys Match key by local key.
	 * @return array<string, string> Local key by match key.
	 */
	private static function by_match_key( array $keys ): array {
		$by    = array();
		$twice = array();
		foreach ( $keys as $local_key => $match ) {
			$name = (string) $match;
			if ( isset( $by[ $name ] ) ) {
				$twice[ $name ] = true;
			}
			$by[ $name ] = (string) $local_key;
		}
		return array_diff_key( $by, $twice );
	}

	/**
	 * The identity adoption gives a matched resource neither site has one for, the same in every planning.
	 *
	 * @param int    $pair_id   Pair.
	 * @param string $type      Resource type.
	 * @param string $match_key Match key.
	 */
	public static function adopted_uuid( int $pair_id, string $type, string $match_key ): string {
		return Uuid::derive( self::ADOPTED_NAMESPACE, $pair_id . "\n" . $type . "\n" . $match_key );
	}

	/**
	 * Block items whose requirements the destination does not meet.
	 *
	 * @param SyncContext     $context        Sites.
	 * @param ResourceAdapter $source_adapter Source adapter.
	 * @param JobItem[]       $items          Items of one type.
	 */
	private function finish_items( SyncContext $context, ResourceAdapter $source_adapter, array $items ): void {
		// A plugin adapter may refuse data from the source, for example from another major version.
		$requirements = new PluginRequirements();
		foreach ( $items as $item ) {
			if ( $source_adapter instanceof \StageBridge\Kernel\Contracts\ResourceGuard && ( in_array( $item->action, array( Action::DELETE, Action::TOMBSTONE ), true ) || \StageBridge\Kernel\Compare\ConflictType::DELETE_VS_MODIFY === $item->conflict_type ) ) {
				$key     = $context->source()->identities()->local_key_for( $item->uuid );
				$refusal = $source_adapter->resource_requirement( $key ?? '', true );
				if ( null !== $refusal ) {
					PluginRequirements::block( $item, $refusal );
					continue;
				}
			}
			if ( PluginRequirements::writes( $item ) ) {
				$requirement = $requirements->item( $context, $item );
				if ( null !== $requirement ) {
					PluginRequirements::block( $item, $requirement );
				}
			}
			if ( Action::SKIP !== $item->action || ItemStatus::CONFLICT === $item->status ) {
				HeldPlaces::review( $context, $item );
			}
		}
	}

	/**
	 * One page of a bucketed type: settled buckets skipped, the rest compared
	 * one bucket at a time, a bucket larger than the page in slices (in, with
	 * the UUID before it), and then the baseline entries in no bucket of
	 * either site, a page of rows at a time (phase b).
	 *
	 * @param SyncContext          $context             Sites and baseline.
	 * @param Job                  $job                 Stored job.
	 * @param string               $type                Resource type.
	 * @param BucketedAdapter      $source_adapter      Source adapter.
	 * @param BucketedAdapter      $destination_adapter Destination adapter.
	 * @param array<string, mixed> $position            Where the last page ended.
	 * @return array{0: list<JobItem>, 1: array<string, mixed>|null}
	 */
	private function bucket_page( SyncContext $context, Job $job, string $type, BucketedAdapter $source_adapter, BucketedAdapter $destination_adapter, array $position ): array {
		list( $source_buckets, $destination_buckets, $left_out, $held ) = $this->bucket_scan( $job, $type, $source_adapter, $destination_adapter, array() === $position );
		foreach ( $held as $group => $label ) {
			$job->metrics['left_out_held'][ (string) $group ] = (string) $label;
		}

		$names = array_map( 'strval', array_keys( $source_buckets + $destination_buckets ) );
		$count = count( $names );
		$room  = self::PAGE_SIZE;
		$items = array();
		if ( 'b' !== ( $position['phase'] ?? '' ) ) {
			$stored    = (int) ( $position['at'] ?? 0 );
			$at        = self::resume_at( $names, $stored, $position['last'] ?? null );
			$in        = $at === $stored ? (int) ( $position['in'] ?? 0 ) : 0;
			$in_last   = $at === $stored ? ( $position['in_last'] ?? null ) : null;
			$unsettled = $at === $stored && ! empty( $position['unsettled'] );
			while ( $at < $count && $room > 0 ) {
				$bucket  = $names[ $at ];
				$summary = $source_buckets[ $bucket ] ?? null;
				$settled = null !== $summary && ( $destination_buckets[ $bucket ] ?? null ) === $summary
					? $context->baseline()->get( self::bucket_uuid( $type, $bucket ) )
					: null;

				if ( null !== $settled && ! $settled->is_tombstoned() && $settled->fingerprint() === $summary && $context->set_aside( $settled, $bucket ) ) {
					// After a full restore: the same summary on both sites means every resource of the bucket
					// is the same on both. Nothing to ask, so the bucket settles again here without being
					// expanded (browser retest on cb7afa7: expanding 29,000 files ran past every request).
					$context->baseline()->commit( BaselineEntry::active( self::bucket_uuid( $type, $bucket ), $type . self::BUCKET_TYPE_SUFFIX, $summary, array(), $job->id ) );
				}
				if ( null !== $settled && ! $settled->is_tombstoned() && $settled->fingerprint() === $summary ) {
					++$at;
					continue;
				}

				// Another request may have saved an older list of this bucket since the scan.
				$confirmed = $this->confirm_scan( $job, $bucket, $source_adapter, $destination_adapter, $source_buckets, $destination_buckets, $left_out, $held );
				if ( null !== $confirmed ) {
					list( $source_buckets, $destination_buckets, $left_out, $held ) = $confirmed;
					$summary = $source_buckets[ $bucket ] ?? null;
				}

				$source      = array();
				$destination = array();
				if ( isset( $source_buckets[ $bucket ] ) ) {
					foreach ( $source_adapter->discover_bucket( $bucket ) as $resource ) {
						$source[ $source_adapter->identity( $resource->local_key() ) ] = new SideState( $resource->local_key(), $resource->fingerprint() );
					}
				}
				if ( isset( $destination_buckets[ $bucket ] ) ) {
					foreach ( $destination_adapter->discover_bucket( $bucket ) as $resource ) {
						$destination[ $destination_adapter->identity( $resource->local_key() ) ] = new SideState( $resource->local_key(), $resource->fingerprint() );
					}
				}
				$source      = array_diff_key( $source, $left_out );
				$destination = array_diff_key( $destination, $left_out );
				$list        = array_map( 'strval', array_keys( $source + $destination ) );
				$in          = self::resume_at( $list, $in, $in_last );
				$slice       = array_slice( $list, $in, $room );
				$room       -= max( 1, count( $slice ) );
				$keep        = array_flip( $slice );

				$compared = $this->compare( $context, $job, $type, $source_adapter, $destination_adapter, array_intersect_key( $source, $keep ), array_intersect_key( $destination, $keep ), $this->baseline_for( $context, $type, $slice ), $bucket );
				$this->map_portable( $context, $compared );
				// Resources both sites hold alike get their shared state as baseline now (Daniel, 2026-11-30),
				// before the bucket can settle on them.
				list( $kept, $recorded ) = $this->record_converged( $context, $job, $type, $this->without_held( $job, $compared, $source_adapter, $destination_adapter, $held ) );
				foreach ( $compared as $item ) {
					// After a full restore an identical resource is only adopted: its bucket can settle now,
					// so later checks stop comparing every resource of it (Daniel, 2026-11-17). A recorded one is settled.
					$adopted   = Action::ADOPT === $item->action && ItemStatus::PENDING === $item->status && ! empty( $item->plan['restored_aside'] );
					$unsettled = $unsettled || ! ( $adopted || isset( $recorded[ $item->uuid ] ) );
				}
				foreach ( $kept as $item ) {
					$items[] = $item;
				}
				$end = $in + count( $slice );
				if ( $end < count( $list ) ) {
					// The page is full inside this bucket: the next page continues in it.
					return array(
						$items,
						array(
							'at'        => $at,
							'last'      => $names[ $at - 1 ] ?? null,
							'in'        => $end,
							'in_last'   => $list[ $end - 1 ],
							'unsettled' => $unsettled,
						),
					);
				}
				if ( null !== $summary && ! $unsettled && ( $destination_buckets[ $bucket ] ?? null ) === $summary ) {
					$context->baseline()->commit( BaselineEntry::active( self::bucket_uuid( $type, $bucket ), $type . self::BUCKET_TYPE_SUFFIX, $summary, array(), $job->id ) );
				}
				++$at;
				$in        = 0;
				$in_last   = null;
				$unsettled = false;
			}
			if ( $at < $count ) {
				return array(
					$items,
					array(
						'at'   => $at,
						'last' => $names[ $at - 1 ] ?? null,
					),
				);
			}
			$position = array( 'phase' => 'b' );
		}

		// Then the entries in no bucket, while the page has room: nothing to discover for them.
		$after = (int) ( $position['after'] ?? 0 );
		while ( $room > 0 ) {
			$page     = $this->baseline_page( $context, $type, $after, $room );
			$room    -= max( 1, count( $page['entries'] ) );
			$baseline = array_diff_key( $page['entries'], $left_out, $this->bucketed_uuids( $source_adapter, $destination_adapter, $source_buckets, $destination_buckets ) );
			$baseline = $this->without_excluded( $context, $job, $source_adapter, $destination_adapter, $baseline );
			$compared = $this->compare( $context, $job, $type, $source_adapter, $destination_adapter, array(), array(), $baseline );
			$this->map_portable( $context, $compared );
			foreach ( $this->without_held( $job, $compared, $source_adapter, $destination_adapter, $held ) as $item ) {
				$items[] = $item;
			}
			if ( $page['more'] ) {
				$after = $page['last'];
				continue;
			}
			return array( $items, null );
		}
		return array(
			$items,
			array(
				'phase' => 'b',
				'after' => $after,
			),
		);
	}

	/**
	 * Bucket summaries, left out resources and held groups of a bucketed
	 * type. The first page walks both trees and keeps what it found in the job
	 * (metrics plan_scan) for the later pages of the type, so no later page
	 * walks a tree again. Left out labels are noted by the first page only.
	 *
	 * @param Job             $job                 Job.
	 * @param string          $type                Resource type.
	 * @param BucketedAdapter $source_adapter      Source adapter.
	 * @param BucketedAdapter $destination_adapter Destination adapter.
	 * @param bool            $first               Whether this is the type's first page.
	 * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, true>, 3: array<string, string>}
	 */
	private function bucket_scan( Job $job, string $type, BucketedAdapter $source_adapter, BucketedAdapter $destination_adapter, bool $first ): array {
		$scan = $job->metrics['plan_scan'] ?? null;
		if ( ! $first && is_array( $scan ) && ( $scan['type'] ?? null ) === $type ) {
			$source      = (array) ( $scan['s'] ?? array() );
			$destination = array();
			foreach ( (array) ( $scan['d'] ?? array() ) as $bucket => $summary ) {
				// 1 stands for the same summary as the source, so equal folders are kept once.
				$destination[ (string) $bucket ] = 1 === $summary ? (string) $source[ $bucket ] : (string) $summary;
			}
			return array( array_map( 'strval', $source ), $destination, array_fill_keys( (array) ( $scan['out'] ?? array() ), true ), array_map( 'strval', (array) ( $scan['held'] ?? array() ) ) );
		}

		$source      = $source_adapter->buckets();
		$destination = $destination_adapter->buckets();
		// Unknown on a site, so neither absent nor changed: left out on both sites and in the baseline.
		$left_out = array();
		$held     = array();
		foreach ( array( $source_adapter, $destination_adapter ) as $side => $adapter ) {
			if ( ! $adapter instanceof LeavesOutUnsettled ) {
				continue;
			}
			foreach ( $adapter->left_out() as $key => $label ) {
				$left_out[ $adapter->identity( (string) $key ) ] = true;
				if ( $first ) {
					$this->note_left_out( $job, (string) $label );
				}
			}
			if ( 1 === $side ) {
				// Replacing such a group as a whole on the destination would copy and replace what keeps changing.
				$held = $adapter->held_groups();
			}
		}
		self::keep_scan( $job, $type, $source, $destination, $left_out, $held );
		return array( $source, $destination, $left_out, $held );
	}

	/**
	 * Keep what the first page's scan found in the job, for the later pages of the type.
	 *
	 * @param Job                   $job         Job.
	 * @param string                $type        Resource type.
	 * @param array<string, string> $source      Source summaries.
	 * @param array<string, string> $destination Destination summaries.
	 * @param array<string, true>   $left_out    UUIDs left out.
	 * @param array<string, string> $held        Held groups.
	 */
	private static function keep_scan( Job $job, string $type, array $source, array $destination, array $left_out, array $held ): void {
		$compact = array();
		foreach ( $destination as $bucket => $summary ) {
			$compact[ $bucket ] = ( $source[ $bucket ] ?? null ) === $summary ? 1 : $summary;
		}
		$job->metrics['plan_scan'] = array(
			'type' => $type,
			's'    => $source,
			'd'    => $compact,
			'out'  => array_map( 'strval', array_keys( $left_out ) ),
			'held' => $held,
		);
	}

	/**
	 * Make sure both sites' lists of a bucket are the ones the scan summarized.
	 *
	 * A site whose list was replaced by an older one of another request, or
	 * whose bucket another request scanned again since, is scanned again for
	 * this bucket only, and the new summary is kept for the later pages.
	 *
	 * @param Job                   $job                 Job.
	 * @param string                $bucket              Bucket about to be compared.
	 * @param BucketedAdapter       $source_adapter      Source adapter.
	 * @param BucketedAdapter       $destination_adapter Destination adapter.
	 * @param array<string, string> $source              Source summaries.
	 * @param array<string, string> $destination         Destination summaries.
	 * @param array<string, true>   $left_out            UUIDs left out.
	 * @param array<string, string> $held                Held groups.
	 * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, true>, 3: array<string, string>}|null What the scan found now, null when nothing differs.
	 */
	private function confirm_scan( Job $job, string $bucket, BucketedAdapter $source_adapter, BucketedAdapter $destination_adapter, array $source, array $destination, array $left_out, array $held ): ?array {
		$sides   = array( $source, $destination );
		$changed = false;
		foreach ( array( $source_adapter, $destination_adapter ) as $side => $adapter ) {
			if ( ! $adapter instanceof ConfirmsBuckets || ! isset( $sides[ $side ][ $bucket ] ) ) {
				continue;
			}
			$now = $adapter->confirm_bucket( $bucket, $sides[ $side ][ $bucket ] );
			if ( $now === $sides[ $side ][ $bucket ] ) {
				continue;
			}
			$changed = true;
			if ( null === $now ) {
				unset( $sides[ $side ][ $bucket ] );
			} else {
				$sides[ $side ][ $bucket ] = $now;
			}
			if ( $adapter instanceof LeavesOutUnsettled ) {
				foreach ( $adapter->left_out() as $key => $label ) {
					$uuid = $adapter->identity( (string) $key );
					if ( ! isset( $left_out[ $uuid ] ) ) {
						$left_out[ $uuid ] = true;
						$this->note_left_out( $job, (string) $label );
					}
				}
				if ( 1 === $side ) {
					$held = $adapter->held_groups() + $held;
				}
			}
		}
		if ( ! $changed ) {
			return null;
		}
		self::keep_scan( $job, (string) ( $job->metrics['plan_scan']['type'] ?? $source_adapter->get_type() ), $sides[0], $sides[1], $left_out, $held );
		return array( $sides[0], $sides[1], $left_out, $held );
	}

	/**
	 * UUIDs in some bucket of either site, read once per request: a bucket
	 * with the same summary on both sites from the source only.
	 *
	 * @param BucketedAdapter       $source_adapter      Source adapter.
	 * @param BucketedAdapter       $destination_adapter Destination adapter.
	 * @param array<string, string> $source_buckets      Source summaries.
	 * @param array<string, string> $destination_buckets Destination summaries.
	 * @return array<string, true>
	 */
	private function bucketed_uuids( BucketedAdapter $source_adapter, BucketedAdapter $destination_adapter, array $source_buckets, array $destination_buckets ): array {
		if ( ! isset( $this->page_cache['bucketed'] ) ) {
			$uuids = array();
			foreach ( $source_buckets as $bucket => $summary ) {
				if ( $source_adapter instanceof ConfirmsBuckets ) {
					// A file missing from an older list would look deleted on both sites.
					// Read again and found changed: what the destination holds is not the same any more.
					$source_buckets[ $bucket ] = $source_adapter->confirm_bucket( (string) $bucket, $summary );
				}
				foreach ( $source_adapter->bucket_identities( (string) $bucket ) as $uuid ) {
					$uuids[ $uuid ] = true;
				}
			}
			foreach ( $destination_buckets as $bucket => $summary ) {
				if ( ( $source_buckets[ $bucket ] ?? null ) !== $summary ) {
					if ( $destination_adapter instanceof ConfirmsBuckets ) {
						$destination_adapter->confirm_bucket( (string) $bucket, $summary );
					}
					foreach ( $destination_adapter->bucket_identities( (string) $bucket ) as $uuid ) {
						$uuids[ $uuid ] = true;
					}
				}
			}
			$this->page_cache['bucketed'] = $uuids;
		}
		return $this->page_cache['bucketed'];
	}

	/**
	 * Leave out the items of groups held on the destination, noting the ones
	 * that were going to change something.
	 *
	 * @param Job                   $job                 Job.
	 * @param JobItem[]             $items               Items.
	 * @param BucketedAdapter       $source_adapter      Source adapter.
	 * @param BucketedAdapter       $destination_adapter Destination adapter.
	 * @param array<string, string> $held                Held groups.
	 * @return list<JobItem>
	 */
	private function without_held( Job $job, array $items, BucketedAdapter $source_adapter, BucketedAdapter $destination_adapter, array $held ): array {
		if ( array() === $held ) {
			return array_values( $items );
		}
		$kept = array();
		foreach ( $items as $item ) {
			$source_key = $item->plan_string( 'source_key' );
			$owner      = null !== $source_key ? $source_adapter : $destination_adapter;
			$group      = $owner instanceof GroupedAdapter ? $owner->group_of( (string) ( $source_key ?? $item->plan_string( 'destination_key' ) ) ) : '';
			if ( isset( $held[ $group ] ) ) {
				$changes = ItemStatus::PENDING === $item->status && empty( $item->plan['baseline_only'] ) && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true );
				if ( ItemStatus::CONFLICT === $item->status || $changes ) {
					// Only a change that was going to happen is worth a note: an adopt or tombstone writes nothing.
					$job->metrics['left_out_groups'][ $group ] = $held[ $group ];
				}
				continue;
			}
			$kept[] = $item;
		}
		return $kept;
	}

	/**
	 * One page of a type whose adapters page their discovery, in ascending
	 * key order so moving a resource never moves it past the cursor. Phase s:
	 * source resources with their destination counterparts. Phase d:
	 * destination resources the source does not have. Phase b: baseline
	 * entries neither site has, a page of rows at a time. order() then puts
	 * the items in each site's discovery order (parents first).
	 *
	 * @param SyncContext          $context             Sites and baseline.
	 * @param Job                  $job                 Stored job.
	 * @param string               $type                Resource type.
	 * @param PagesDiscovery       $source_paging       Source adapter.
	 * @param PagesDiscovery       $destination_paging  Destination adapter.
	 * @param array<string, mixed> $position            Where the last page ended.
	 * @return array{0: list<JobItem>, 1: array<string, mixed>|null}
	 */
	private function key_page( SyncContext $context, Job $job, string $type, PagesDiscovery $source_paging, PagesDiscovery $destination_paging, array $position ): array {
		$source_ids      = $context->source()->identities();
		$destination_ids = $context->destination()->identities();
		if ( ! isset( $this->page_cache['keys'] ) ) {
			$this->page_cache['keys'] = array(
				array_flip( self::ascending( $this->ranks( $type, 0, $source_paging ) ) ),
				array_flip( self::ascending( $this->ranks( $type, 1, $destination_paging ) ) ),
			);
			$this->note_discovery( $context, $job, $type, (string) ( $position['phase'] ?? 's' ), $this->page_cache['keys'][0], $this->page_cache['keys'][1] );
		}
		list( $source_keys, $destination_keys ) = $this->page_cache['keys'];
		$phase                                  = (string) ( $position['phase'] ?? 's' );
		$at                                     = (int) ( $position['at'] ?? 0 );
		$last                                   = $position['last'] ?? null;
		$after                                  = (int) ( $position['after'] ?? 0 );
		$room                                   = self::PAGE_SIZE;
		$chunks                                 = array();

		// A small type fits one page: the phases follow each other while the page has room.
		while ( $room > 0 ) {
			$source      = array();
			$destination = array();
			$more        = false;
			if ( 'b' === $phase ) {
				$rows     = $this->baseline_page( $context, $type, $after, $room );
				$room    -= max( 1, count( $rows['entries'] ) );
				$baseline = $rows['entries'];
				$baseline = array_diff_key( $baseline, $this->held_by( $source_paging, array_keys( $baseline ), 0, $source_ids, $type, $source_keys ) );
				$baseline = array_diff_key( $baseline, $this->held_by( $destination_paging, array_keys( $baseline ), 1, $destination_ids, $type, $destination_keys ) );
				$more     = $rows['more'];
				$after    = $rows['last'];
			} else {
				$list  = array_map( 'strval', array_keys( 's' === $phase ? $source_keys : $destination_keys ) );
				$at    = self::resume_at( $list, $at, $last );
				$page  = array_slice( $list, $at, $room );
				$fit   = $this->fit_bytes( 's' === $phase ? $source_paging : $destination_paging, $page );
				$whole = count( $fit ) === count( $page );
				$page  = $fit;
				$end   = $at + count( $page );
				// A page cut short by its bytes ends the planner page, whatever room is left.
				$room = $whole ? $room - max( 1, count( $page ) ) : 0;
				$more = $end < count( $list );
				$at   = $end;
				$last = $list[ $end - 1 ] ?? null;
				if ( 's' === $phase ) {
					$source = $this->remember_ids( $type, 0, $this->identify_all( $source_paging->discover_keys( $page ), $source_ids, $type ) );
					$pairs  = $this->counterparts( array_keys( $source ), 1, $destination_ids, $type, $destination_keys );
					if ( array() !== $pairs ) {
						$destination = array_intersect_key( $this->identify_all( $destination_paging->discover_keys( array_keys( $pairs ) ), $destination_ids, $type ), $source );
					}
				} elseif ( $source_paging instanceof ResourceAdapter && $destination_paging instanceof ResourceAdapter && self::pages_snapshots( $source_paging, $destination_paging ) ) {
					// Every resource was identified ahead (identify_ahead()), so the ones phase s already read are left
					// out before the page is read, not after: the same resources, without reading them twice.
					$uuids       = $this->known_uuids( $page, $destination_ids, $type );
					$held        = $this->held_by( $source_paging, array_keys( $uuids ), 0, $source_ids, $type, $source_keys );
					$page        = array_values( array_diff( $page, array_intersect_key( $uuids, $held ) ) );
					$destination = $this->remember_ids( $type, 1, $this->identify_all( $destination_paging->discover_keys( $page ), $destination_ids, $type ) );
					$destination = array_diff_key( $destination, $held );
				} else {
					$destination = $this->remember_ids( $type, 1, $this->identify_all( $destination_paging->discover_keys( $page ), $destination_ids, $type ) );
					$destination = array_diff_key( $destination, $this->held_by( $source_paging, array_keys( $destination ), 0, $source_ids, $type, $source_keys ) );
				}
				$baseline = null;
			}
			$chunks[] = array( $source, $destination, $baseline );

			if ( $more ) {
				continue;
			}
			if ( 'b' === $phase ) {
				return array( $this->compare_chunks( $context, $job, $type, $chunks ), null );
			}
			$phase = 's' === $phase ? 'd' : 'b';
			$at    = 0;
			$last  = null;
			$after = 0;
		}
		return array(
			$this->compare_chunks( $context, $job, $type, $chunks ),
			'b' === $phase
				? array(
					'phase' => 'b',
					'after' => $after,
				)
				: array(
					'phase' => $phase,
					'at'    => $at,
					'last'  => $last,
				),
		);
	}

	/**
	 * The keys of a page that fit its byte budget, at least the first one.
	 *
	 * Only the side the page pages is weighed. A source page's counterparts on
	 * the other site are about as large, but they are read after the source
	 * page and one resource at a time, so memory peaks at one resource either
	 * way, and byte_budget() takes only a tenth of the memory left: the page's
	 * time may double, never its memory.
	 *
	 * @param PagesDiscovery $adapter Adapter of the side the keys belong to.
	 * @param string[]       $keys    Keys of the page, in order.
	 * @return string[]
	 */
	private function fit_bytes( PagesDiscovery $adapter, array $keys ): array {
		if ( count( $keys ) < 2 || ! $adapter instanceof WeighsDiscoveryKeys ) {
			return $keys;
		}
		$budget  = self::byte_budget();
		$weights = $adapter->discovery_weights( $keys );
		$total   = 0;
		$fit     = array();
		foreach ( $keys as $key ) {
			$total += (int) ( $weights[ $key ] ?? 0 );
			if ( array() !== $fit && $total > $budget ) {
				break;
			}
			$fit[] = $key;
		}
		return $fit;
	}

	/**
	 * Bytes of resource data one page may read: PAGE_BYTES, less when memory
	 * is short. Reading a resource takes about MEMORY_PER_BYTE times its size
	 * in memory, so a page never plans to use more than a tenth of what is left
	 * below the request's memory budget.
	 */
	public static function byte_budget(): int {
		$limit = self::memory_limit();
		if ( $limit <= 0 ) {
			return self::PAGE_BYTES;
		}
		$free = (int) ( $limit * 0.8 ) - memory_get_usage();
		return (int) min( self::PAGE_BYTES, max( self::MIN_PAGE_BYTES, (int) ( $free / ( 10 * self::MEMORY_PER_BYTE ) ) ) );
	}

	/**
	 * The memory limit in bytes, 0 for none.
	 */
	private static function memory_limit(): int {
		$raw = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $raw || '-1' === $raw ) {
			return 0;
		}
		$number = (float) $raw;
		switch ( strtoupper( substr( $raw, -1 ) ) ) {
			case 'G':
				$number *= 1024;
				// Fall through.
			case 'M':
				$number *= 1024;
				// Fall through.
			case 'K':
				$number *= 1024;
		}
		return (int) $number;
	}

	/**
	 * Compare the chunks of a page in order. The baseline entries of every
	 * discovered resource of the page are read together, a query per page.
	 *
	 * @param SyncContext                                                                                                 $context Sites and baseline.
	 * @param Job                                                                                                         $job     Stored job.
	 * @param string                                                                                                      $type    Resource type.
	 * @param list<array{0: array<string, SideState>, 1: array<string, SideState>, 2: array<string, BaselineEntry>|null}> $chunks  Source, destination and, for baseline rows, their entries.
	 * @return list<JobItem>
	 */
	private function compare_chunks( SyncContext $context, Job $job, string $type, array $chunks ): array {
		$uuids = array();
		foreach ( $chunks as $chunk ) {
			if ( null === $chunk[2] ) {
				$uuids += $chunk[0] + $chunk[1];
			}
		}
		$known = $this->baseline_for( $context, $type, array_keys( $uuids ) );
		$items = array();
		foreach ( $chunks as $chunk ) {
			$baseline = $chunk[2] ?? array_intersect_key( $known, $chunk[0] + $chunk[1] );
			foreach ( $this->compare( $context, $job, $type, $context->source()->adapter( $type ), $context->destination()->adapter( $type ), $chunk[0], $chunk[1], $baseline ) as $item ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * Where to continue in a list: after the entry the last page ended with,
	 * found again if the list moved, at the stored index otherwise.
	 *
	 * In a list of ascending numeric keys, a removed entry is passed by the
	 * first larger key, so nothing is skipped or read twice. Elsewhere a
	 * removed entry moves the rest one place up. A resource that appears on
	 * a site while the check runs may show only in the next check.
	 *
	 * @param string[]    $entries Keys, bucket names or UUIDs in order.
	 * @param int         $at      Stored index.
	 * @param string|null $last    The entry before it when it was stored.
	 */
	private static function resume_at( array $entries, int $at, ?string $last ): int {
		if ( null === $last || ( $entries[ $at - 1 ] ?? null ) === $last ) {
			return $at;
		}
		$found = array_search( $last, $entries, true );
		if ( false !== $found ) {
			return (int) $found + 1;
		}
		if ( ctype_digit( $last ) ) {
			foreach ( $entries as $index => $entry ) {
				if ( ctype_digit( (string) $entry ) && (int) $entry > (int) $last ) {
					return (int) $index;
				}
			}
			return count( $entries );
		}
		return max( 0, $at - 1 );
	}

	/**
	 * Every baseline entry of the type by UUID, read once per request. Only
	 * for a baseline store that cannot read pages (PagesBaseline): it loads
	 * the whole type with its field fingerprints.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param string      $type    Resource type.
	 * @return array<string, BaselineEntry>
	 */
	private function type_baseline( SyncContext $context, string $type ): array {
		if ( ! isset( $this->page_cache['baseline'] ) ) {
			$baseline = array();
			foreach ( $context->baseline()->for_type( $type ) as $entry ) {
				$baseline[ $entry->uuid() ] = $entry;
			}
			$this->page_cache['baseline'] = $baseline;
		}
		return $this->page_cache['baseline'];
	}

	/**
	 * The type's baseline entries of some UUIDs, in the order given, read a
	 * chunk of PAGE_SIZE UUIDs per query, so a page loads only its own.
	 *
	 * @param SyncContext  $context Sites and baseline.
	 * @param string       $type    Resource type.
	 * @param array<mixed> $uuids   UUIDs.
	 * @return array<string, BaselineEntry>
	 */
	private function baseline_for( SyncContext $context, string $type, array $uuids ): array {
		$store = $context->baseline();
		if ( $store instanceof PagesBaseline ) {
			$found = array();
			foreach ( array_chunk( array_map( 'strval', $uuids ), self::PAGE_SIZE ) as $chunk ) {
				$found += $store->entries_of( $type, $chunk );
			}
			$all = $found;
		} else {
			$all = $this->type_baseline( $context, $type );
		}
		$baseline = array();
		foreach ( $uuids as $uuid ) {
			if ( isset( $all[ (string) $uuid ] ) ) {
				$baseline[ (string) $uuid ] = $all[ (string) $uuid ];
			}
		}
		return $baseline;
	}

	/**
	 * A page of the type's baseline entries in row order.
	 *
	 * @param SyncContext $context Sites and baseline.
	 * @param string      $type    Resource type.
	 * @param int         $after   The last row of the page before, 0 for the first.
	 * @param int         $limit   Most entries.
	 * @return array{entries: array<string, BaselineEntry>, last: int, more: bool}
	 */
	private function baseline_page( SyncContext $context, string $type, int $after, int $limit ): array {
		$store = $context->baseline();
		if ( $store instanceof PagesBaseline ) {
			$page = $store->type_page( $type, $after, $limit );
			return array(
				'entries' => $page['entries'],
				'last'    => $page['last'],
				'more'    => count( $page['entries'] ) >= $limit,
			);
		}
		// Rows are counted by position when the store has no row IDs.
		$all = array_slice( $this->type_baseline( $context, $type ), $after, $limit, true );
		return array(
			'entries' => $all,
			'last'    => $after + count( $all ),
			'more'    => count( $all ) >= $limit,
		);
	}

	/**
	 * Discovered resources of a page by UUID, new ones given a UUID.
	 *
	 * @param iterable    $resources  Discovered resources.
	 * @param IdentityMap $identities Identity map of that site.
	 * @param string      $type       Resource type.
	 * @phpstan-param iterable<DiscoveredResource> $resources
	 * @return array<string, SideState>
	 */
	private function identify_all( iterable $resources, IdentityMap $identities, string $type ): array {
		$states = array();
		$page   = array();
		foreach ( $resources as $resource ) {
			$page[] = $resource;
			if ( count( $page ) >= self::IDENTITY_PAGE ) {
				$this->identify( $page, $identities, $type, $states );
				$page = array();
			}
		}
		$this->identify( $page, $identities, $type, $states );
		return $states;
	}

	/**
	 * Local keys on a site that the given UUIDs name and that site's discovery
	 * lists. The identities of every listed key are read once per request, a
	 * page per query, so finding counterparts costs no query per resource.
	 *
	 * @param string[]           $uuids      UUIDs.
	 * @param int                $side       0 for the source, 1 for the destination.
	 * @param IdentityMap        $identities Identity map of that site.
	 * @param string             $type       Resource type.
	 * @param array<string, int> $discovered Keys that site's discovery lists.
	 * @return array<string, string> Local key to UUID.
	 */
	private function counterparts( array $uuids, int $side, IdentityMap $identities, string $type, array $discovered ): array {
		$ids   = $this->type_ids( $type, $side, $identities, array_map( 'strval', array_keys( $discovered ) ) );
		$pairs = array();
		foreach ( $uuids as $uuid ) {
			$key = $ids[ (string) $uuid ] ?? null;
			if ( null !== $key ) {
				$pairs[ $key ] = (string) $uuid;
			}
		}
		return $pairs;
	}

	/**
	 * A site's discovery order of a paged type (PagesDiscovery::discovery_keys()),
	 * read once per request.
	 *
	 * @param string         $type    Resource type.
	 * @param int            $side    0 for the source, 1 for the destination.
	 * @param PagesDiscovery $adapter Adapter of that site.
	 * @return array<string, int> Key to its place.
	 */
	private function ranks( string $type, int $side, PagesDiscovery $adapter ): array {
		if ( ! isset( $this->type_cache[ $type ]['ranks'][ $side ] ) ) {
			$this->type_cache[ $type ]['ranks'][ $side ] = array_flip( array_map( 'strval', $adapter->discovery_keys() ) );
		}
		return $this->type_cache[ $type ]['ranks'][ $side ];
	}

	/**
	 * A site's UUIDs of a paged type's keys, read once per request.
	 *
	 * @param string      $type       Resource type.
	 * @param int         $side       0 for the source, 1 for the destination.
	 * @param IdentityMap $identities Identity map of that site.
	 * @param string[]    $keys       Its discovery keys.
	 * @return array<string, string> UUID to local key.
	 */
	private function type_ids( string $type, int $side, IdentityMap $identities, array $keys ): array {
		if ( ! isset( $this->type_cache[ $type ]['ids'][ $side ] ) ) {
			$this->type_cache[ $type ]['ids'][ $side ] = self::key_map( $identities, $type, $keys );
		}
		return $this->type_cache[ $type ]['ids'][ $side ];
	}

	/**
	 * Add identities a page just gave to the UUIDs read for the request, so
	 * order() ranks new resources too.
	 *
	 * @param string                   $type   Resource type.
	 * @param int                      $side   0 for the source, 1 for the destination.
	 * @param array<string, SideState> $states Discovered states by UUID.
	 * @return array<string, SideState> The same states.
	 */
	private function remember_ids( string $type, int $side, array $states ): array {
		if ( isset( $this->type_cache[ $type ]['ids'][ $side ] ) ) {
			foreach ( $states as $uuid => $state ) {
				$this->type_cache[ $type ]['ids'][ $side ][ (string) $uuid ] = $state->local_key();
			}
		}
		return $states;
	}

	/**
	 * Keys in the stable order pages are read in: ascending, by number when
	 * every key is a number. Moving a resource under another parent changes
	 * its place in the discovery order but never here.
	 *
	 * @param array<string, int> $ranks Key to its place in discovery order.
	 * @return list<string>
	 */
	private static function ascending( array $ranks ): array {
		$keys    = array_map( 'strval', array_keys( $ranks ) );
		$numeric = array() === array_filter(
			$keys,
			static function ( string $key ): bool {
				return ! ctype_digit( $key );
			}
		);
		sort( $keys, $numeric ? SORT_NUMERIC : SORT_STRING );
		return $keys;
	}

	/**
	 * The UUIDs of some local keys of one type, a page of keys per query.
	 *
	 * @param IdentityMap $identities Identity map of a site.
	 * @param string      $type       Resource type.
	 * @param string[]    $keys       Local keys.
	 * @return array<string, string> UUID to local key.
	 */
	private static function key_map( IdentityMap $identities, string $type, array $keys ): array {
		$map = array();
		foreach ( array_chunk( $keys, self::IDENTITY_PAGE ) as $chunk ) {
			if ( $identities instanceof PrimesIdentities ) {
				foreach ( $identities->prime_identities( array( $type => $chunk ) ) as $name => $uuid ) {
					if ( null !== $uuid ) {
						$map[ (string) $uuid ] = substr( (string) $name, strlen( $type ) + 1 );
					}
				}
				continue;
			}
			foreach ( $chunk as $key ) {
				$uuid = $identities->uuid_for( $type, $key );
				if ( null !== $uuid ) {
					$map[ $uuid ] = $key;
				}
			}
		}
		return $map;
	}

	/**
	 * Which UUIDs a site's discovery yields, keyed by UUID.
	 *
	 * @param PagesDiscovery     $adapter    Adapter of that site.
	 * @param string[]           $uuids      UUIDs.
	 * @param int                $side       0 for the source, 1 for the destination.
	 * @param IdentityMap        $identities Identity map of that site.
	 * @param string             $type       Resource type.
	 * @param array<string, int> $discovered Keys that site's discovery lists.
	 * @return array<string, true>
	 */
	private function held_by( PagesDiscovery $adapter, array $uuids, int $side, IdentityMap $identities, string $type, array $discovered ): array {
		$pairs = $this->counterparts( $uuids, $side, $identities, $type, $discovered );
		$held  = array();
		if ( array() !== $pairs ) {
			foreach ( $adapter->discovers( array_map( 'strval', array_keys( $pairs ) ) ) as $key ) {
				if ( isset( $pairs[ $key ] ) ) {
					$held[ $pairs[ $key ] ] = true;
				}
			}
		}
		return $held;
	}

	/**
	 * Record a left out resource for the review, up to a limit.
	 *
	 * @param Job    $job   Job.
	 * @param string $label Portable label.
	 */
	private function note_left_out( Job $job, string $label ): void {
		if ( isset( $this->left_out_seen[ $label ] ) ) {
			return;
		}
		$this->left_out_seen[ $label ] = true;
		$labels                        = (array) ( $job->metrics['left_out'] ?? array() );
		if ( in_array( $label, $labels, true ) ) {
			return;
		}
		if ( count( $labels ) < self::LEFT_OUT_LIMIT ) {
			$labels[]                 = $label;
			$job->metrics['left_out'] = $labels;
			return;
		}
		$job->metrics['left_out_more'] = (int) ( $job->metrics['left_out_more'] ?? 0 ) + 1;
	}

	/**
	 * Record the portable local keys of a page of planned resources on both sites.
	 *
	 * Bucketed adapters derive UUIDs from local keys, so discovery needs no
	 * lookups. The executor finds resources through the identity maps, so
	 * every planned resource is mapped here, on the source too when it is
	 * absent there, so a resource that reappears before apply is noticed.
	 *
	 * @param SyncContext $context Sites.
	 * @param JobItem[]   $items   Planned items.
	 */
	private function map_portable( SyncContext $context, array $items ): void {
		$source      = array();
		$destination = array();
		foreach ( $items as $item ) {
			$source_key      = $item->plan_string( 'source_key' );
			$destination_key = $item->plan_string( 'destination_key' );
			$source[]        = array( $item->uuid, $item->type, (string) ( $source_key ?? $destination_key ) );
			if ( null !== $destination_key ) {
				$destination[] = array( $item->uuid, $item->type, $destination_key );
			}
		}
		self::map_page( $context->source()->identities(), $source );
		self::map_page( $context->destination()->identities(), $destination );
	}

	/**
	 * Record a page of mappings, together where the identity map can.
	 *
	 * @param IdentityMap                                  $identities Identity map of that site.
	 * @param list<array{0: string, 1: string, 2: string}> $mappings   UUID, type and local key.
	 * @throws \StageBridge\WordPress\Adapters\DiscoveryUnreadable When they could not be stored: the step is tried again.
	 */
	private static function map_page( IdentityMap $identities, array $mappings ): void {
		$together = array();
		foreach ( $mappings as $mapping ) {
			if ( '' === $mapping[2] || ! $identities instanceof MapsIdentitiesInBulk ) {
				// Without a key there is no one resource it could be mistaken for: it is written alone, as before.
				$identities->map( ...$mapping );
				continue;
			}
			$together[] = $mapping;
		}
		if ( array() === $together || ! $identities instanceof MapsIdentitiesInBulk ) {
			return;
		}
		try {
			$identities->map_many( $together );
		} catch ( \RuntimeException $e ) {
			throw new \StageBridge\WordPress\Adapters\DiscoveryUnreadable( 'the identities of ' . $together[0][1], $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
	}


	/**
	 * Hold every change of a group that has a conflict, so the group never mixes versions.
	 *
	 * @param JobItem[]      $items   Items of one type.
	 * @param GroupedAdapter $adapter Source adapter.
	 */
	private function hold_groups( array $items, GroupedAdapter $adapter ): void {
		$this->apply_hold( $items, $adapter, $this->conflicting_groups( $items, $adapter ) );
	}

	/**
	 * Groups with a conflict among some items.
	 *
	 * @param JobItem[]      $items   Items of one type.
	 * @param GroupedAdapter $adapter Source adapter.
	 * @return array<string, true>
	 */
	private function conflicting_groups( array $items, GroupedAdapter $adapter ): array {
		$conflicting = array();
		foreach ( $items as $item ) {
			$key = $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' );
			if ( null !== $key && ItemStatus::CONFLICT === $item->status && '' !== $adapter->group_of( $key ) ) {
				$conflicting[ $adapter->group_of( $key ) ] = true;
			}
		}
		return $conflicting;
	}

	/**
	 * Hold the changes of a page in groups with a conflict in this page or an
	 * earlier one, and note groups whose first conflict comes after earlier
	 * pages had changes of them (held later, hold_late()).
	 *
	 * @param JobItem[]                   $items   Items of the page.
	 * @param GroupedAdapter              $adapter Source adapter.
	 * @param array<string, list<string>> $groups  Seen, conflicting and late groups so far.
	 * @return array<string, list<string>>
	 */
	private function hold_page( array $items, GroupedAdapter $adapter, array $groups ): array {
		$seen        = array_fill_keys( $groups['seen'], true );
		$conflicting = array_fill_keys( $groups['conflicting'], true );
		$late        = array_fill_keys( $groups['late'], true );
		foreach ( array_keys( $this->conflicting_groups( $items, $adapter ) ) as $group ) {
			if ( ! isset( $conflicting[ $group ] ) && isset( $seen[ $group ] ) ) {
				$late[ $group ] = true;
			}
			$conflicting[ $group ] = true;
		}
		$this->apply_hold( $items, $adapter, $conflicting );
		foreach ( $items as $item ) {
			$key = $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' );
			if ( null !== $key && '' !== $adapter->group_of( $key ) ) {
				$seen[ $adapter->group_of( $key ) ] = true;
			}
		}
		return array(
			'seen'        => array_map( 'strval', array_keys( $seen ) ),
			'conflicting' => array_map( 'strval', array_keys( $conflicting ) ),
			'late'        => array_map( 'strval', array_keys( $late ) ),
		);
	}

	/**
	 * Hold every change of the given groups.
	 *
	 * @param JobItem[]           $items       Items of one type.
	 * @param GroupedAdapter      $adapter     Source adapter.
	 * @param array<string, true> $conflicting Groups with a conflict.
	 */
	private function apply_hold( array $items, GroupedAdapter $adapter, array $conflicting ): void {
		$groups = array();
		foreach ( $items as $index => $item ) {
			$key   = $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' );
			$group = null === $key ? '' : $adapter->group_of( $key );
			if ( '' !== $group ) {
				$groups[ $index ] = $group;
			}
		}

		foreach ( $groups as $index => $group ) {
			$item = $items[ $index ];
			if ( isset( $conflicting[ $group ] ) && BringBack::offered( $item ) ) {
				// Its group is held for a decision: nothing of it is offered on its own.
				BringBack::withdraw( $item );
				continue;
			}
			if ( ! isset( $conflicting[ $group ] ) || ItemStatus::PENDING !== $item->status || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ) {
				continue;
			}
			$item->conflict_data = array(
				'group'       => $group,
				'held_action' => $item->action,
			);
			$item->action        = Action::CONFLICT;
			$item->status        = ItemStatus::CONFLICT;
			$item->conflict_type = ConflictType::GROUP_HELD;
			if ( isset( $item->plan['available_fields'] ) ) {
				$item->plan['available_fields'] = array();
				$item->plan['selected_fields']  = array();
			}
		}
	}

	/**
	 * UUID of the baseline entry holding a bucket summary.
	 *
	 * @param string $type   Resource type.
	 * @param string $bucket Bucket name.
	 */
	public static function bucket_uuid( string $type, string $bucket ): string {
		return Uuid::derive( self::BUCKET_NAMESPACE, $type . "\n" . $bucket );
	}

	/**
	 * The decision for a resource whose baseline a full restore set aside (Daniel, 2026-11-17).
	 *
	 * The old baseline is no common ancestor, so a resource that differs between the sites, or
	 * exists on one site only, is a conflict for a person to choose. It is never a one sided
	 * change and never a confirmed deletion. A resource the same on both sites is adopted, so
	 * it gets a fresh baseline when this sync commits.
	 *
	 * @param \StageBridge\Kernel\Compare\Decision $decision    Decision without a baseline.
	 * @param SideState|null                       $source      Source state.
	 * @param SideState|null                       $destination Destination state.
	 */
	private static function after_restore( \StageBridge\Kernel\Compare\Decision $decision, ?SideState $source, ?SideState $destination ): \StageBridge\Kernel\Compare\Decision {
		if ( null === $source && null === $destination ) {
			return $decision;
		}
		if ( null === $source ) {
			return \StageBridge\Kernel\Compare\Decision::conflict( ConflictType::DELETE_VS_MODIFY );
		}
		if ( null === $destination ) {
			return \StageBridge\Kernel\Compare\Decision::conflict( ConflictType::MODIFY_VS_DELETE );
		}
		if ( $decision->is_conflict() || in_array( $decision->action(), array( Action::ADOPT, Action::NONE ), true ) ) {
			return $decision;
		}
		return \StageBridge\Kernel\Compare\Decision::conflict( ConflictType::UNKNOWN_CHANGED_ON_BOTH );
	}

	/**
	 * Compare discovered states with the baseline.
	 *
	 * @param SyncContext                  $context Sites.
	 * @param Job                          $job                 Stored job.
	 * @param string                       $type                Resource type.
	 * @param ResourceAdapter              $source_adapter      Source adapter.
	 * @param ResourceAdapter              $destination_adapter Destination adapter.
	 * @param array<string, SideState>     $source              Source states by UUID.
	 * @param array<string, SideState>     $destination         Destination states by UUID.
	 * @param array<string, BaselineEntry> $baseline            Baseline entries by UUID.
	 * @param string|null                  $bucket              File bucket every resource belongs to, or null.
	 * @return list<JobItem>
	 */
	private function compare( SyncContext $context, Job $job, string $type, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, array $source, array $destination, array $baseline, ?string $bucket = null ): array {
		$strategy  = $source_adapter->get_merge_strategy();
		$uuids     = array_keys( $source + $destination + $baseline );
		$items     = array();
		$uncovered = array();
		if ( $source_adapter instanceof RequiresIdentityCoverage ) {
			foreach ( $source_adapter->coverage_types() as $kind => $types ) {
				if ( in_array( $type, $types, true ) && $context->predates_type( (string) $kind ) ) {
					$uncovered[] = (string) $kind;
				}
			}
		}

		// Baselines older than the last full restore of either site are set aside (Daniel, 2026-11-17),
		// only of the parts it restored (Daniel, 2026-11-30): a file by its bucket's folder.
		$aside = array();
		foreach ( $baseline as $uuid => $entry ) {
			if ( $context->set_aside( $entry, $bucket ) ) {
				$aside[ (string) $uuid ] = $entry;
				unset( $baseline[ $uuid ] );
			}
		}
		$waited   = $this->waited( $job, $type, $source_adapter, $destination_adapter );
		$left     = self::unregistered( $context, $source_adapter, $destination_adapter, $source, $destination, $baseline + $aside );
		$compared = array();
		$needed   = array();
		foreach ( $uuids as $uuid ) {
			if ( isset( $left[ (string) $uuid ] ) ) {
				// Its plugin is off: it only reads as absent, so there is nothing to compare and its baseline stays.
				continue;
			}
			$entry             = $baseline[ $uuid ] ?? null;
			$source_state      = $source[ $uuid ] ?? null;
			$destination_state = $destination[ $uuid ] ?? null;
			if ( $source_adapter instanceof SelectedFields && null !== $entry && ! $entry->is_tombstoned() && null !== $source_state && null !== $destination_state && $source_state->fingerprint() === $entry->fingerprint() && $destination_state->fingerprint() === $entry->fingerprint() ) {
				continue;
			}
			$compared[] = $uuid;
			if ( $source_adapter instanceof SelectedFields && $destination_adapter instanceof SelectedFields && null !== $entry && ! $entry->is_tombstoned() && ( null !== $source_state || ( null !== $destination_state && array() !== $entry->fields() ) ) ) {
				$needed[] = $entry;
			}
		}
		if ( array() !== $needed && null !== $this->times_loader ) {
			$this->times = array_replace( $this->times, ( $this->times_loader )( $type, $needed ) );
		}

		foreach ( $compared as $uuid ) {
			$uuid              = (string) $uuid;
			$entry             = $baseline[ $uuid ] ?? null;
			$stored_entry      = $entry;
			$source_state      = $source[ $uuid ] ?? null;
			$destination_state = $destination[ $uuid ] ?? null;
			$converged         = null !== $source_state && null !== $destination_state && $source_state->fingerprint() === $destination_state->fingerprint();
			if ( self::empty_alike( $source_adapter, $destination_adapter, $source_state, $destination_state, $entry ) ) {
				// Empty on both sites in any of its forms, and nothing else in the baseline: no change, no row.
				continue;
			}
			$waits = isset( $waited[ $uuid ] ) && null !== $source_state && null !== $destination_state && ! isset( $aside[ $uuid ] );
			$alike = ! $converged && ! isset( $aside[ $uuid ] ) && self::made_alike( $source_adapter, $destination_adapter, $source_state, $destination_state, $entry );
			if ( $alike && ! $waits ) {
				// Made on each site by itself and alike but for the date: each keeps its own, no row and no baseline.
				continue;
			}

			// Authenticate historical field hashes using each site's retained legacy values.
			if ( ! $converged && null !== $entry && ! $entry->is_tombstoned() && $source_adapter instanceof \StageBridge\Kernel\Contracts\LegacyPayload && $destination_adapter instanceof \StageBridge\Kernel\Contracts\LegacyPayload ) {
				$fields = $entry->fields();
				$sides  = array( array( $source_adapter, $source_state ), array( $destination_adapter, $destination_state ) );
				foreach ( $sides as $candidate ) {
					if ( null === $candidate[1] ) {
						continue;
					}
					$portable = $candidate[0]->export( $candidate[1]->local_key() );
					foreach ( $sides as $side ) {
						if ( null === $side[1] ) {
							continue;
						}
						$legacy = Fingerprint::fields( $side[0]->legacy_payload( $side[1]->local_key(), $portable ) );
						foreach ( Fingerprint::fields( $portable ) as $field => $hash ) {
							if ( ( $fields[ $field ] ?? null ) === ( $legacy[ $field ] ?? null ) ) {
								$fields[ $field ] = $hash;
							}
						}
					}
				}
				$fingerprint = $entry->fingerprint();
				foreach ( $sides as $side ) {
					if ( null !== $side[1] ) {
						$portable = $side[0]->export( $side[1]->local_key() );
						if ( Fingerprint::fields( $portable ) === $fields ) {
							$fingerprint = Fingerprint::of( $portable );
							break;
						}
					}
				}
				$entry = BaselineEntry::active( $uuid, $type, $fingerprint, array_merge( $fields, array_diff_key( $entry->stored_fields(), $entry->fields() ) ), $entry->job_id() );
			}

			if ( ! $converged && null !== $entry && ! $entry->is_tombstoned() ) {
				$entry = self::in_todays_form( $entry, array( array( $source_adapter, $source_state ), array( $destination_adapter, $destination_state ) ) );
			}

			$selection = null;
			if ( $source_adapter instanceof SelectedFields && $destination_adapter instanceof SelectedFields && null !== $source_state ) {
				$since             = null === $entry ? 0 : ( $this->times[ $uuid ]['*'] ?? 0 );
				$pair_blocked      = array() === $uncovered ? array() : $this->pair_blocked( $source_adapter, $destination_adapter, $source_state, $destination_state, $uncovered );
				$selection         = FieldSelection::compare( $source_adapter, $destination_adapter, $source_state, $destination_state, $entry, $since, $this->times[ $uuid ] ?? array(), $pair_blocked );
				$source_state      = $selection['source'];
				$destination_state = $selection['destination'];
			}

			if ( $source_adapter instanceof SelectedFields && $destination_adapter instanceof SelectedFields && null === $source_state && null !== $destination_state && null !== $entry && array() !== $entry->fields() ) {
				$hashes            = FieldSelection::authored( $destination_adapter, $destination_state->local_key(), $entry->fields(), 0, $this->times[ $uuid ] ?? array() );
				$destination_state = new SideState( $destination_state->local_key(), $hashes === $entry->fields() ? $entry->fingerprint() : Fingerprint::of( $hashes ) );
			}

			// Fields the stored baseline has no hash for are compared against what FieldSelection settled for them.
			$compared_entry = $entry;
			if ( null !== $selection && null !== $entry && ! $entry->is_tombstoned() && $selection['baseline_fields'] !== $entry->fields() ) {
				$compared_entry = BaselineEntry::active( $uuid, $type, $entry->fingerprint(), $selection['baseline_fields'], $entry->job_id() );
			}
			if ( null === $selection && null !== $entry && self::kept_in_trash( $context, $type, $uuid, $entry, $source_state, $destination_state ) ) {
				// The destination still keeps it in its trash (KeptRemoved): compared with what both sites last agreed on.
				$compared_entry = BaselineEntry::active( $uuid, $type, $entry->fingerprint(), array(), $entry->job_id() );
			}

			$compared_source      = $source_state;
			$compared_destination = $destination_state;
			$source_loader        = $selection['source_loader'] ?? $this->field_loader( $source_adapter, $source_state );
			$destination_loader   = $selection['destination_loader'] ?? $this->field_loader( $destination_adapter, $destination_state );
			// A field value StageBridge left on one site in place of the baseline's reads as the baseline's there (BaselineEntry::HELD_PREFIX).
			$held        = null === $selection && null !== $entry && ! $entry->is_tombstoned() && ResourceAdapter::MERGE_FIELDS === $strategy ? $entry->held() : array();
			$held_source = null;
			if ( array() !== $held ) {
				if ( null !== $source_state && isset( $held[ $context->source()->name() ] ) ) {
					list( $compared_source, $held_source ) = self::held_side( $entry, $held[ $context->source()->name() ], $source_adapter->field_fingerprints( $source_state->local_key() ), $source_state );
					$source_loader                         = static function () use ( $held_source ): array {
						return $held_source;
					};
				}
				if ( null !== $destination_state && isset( $held[ $context->destination()->name() ] ) ) {
					list( $compared_destination, $held_destination ) = self::held_side( $entry, $held[ $context->destination()->name() ], $destination_adapter->field_fingerprints( $destination_state->local_key() ), $destination_state );
					$destination_loader                              = static function () use ( $held_destination ): array {
						return $held_destination;
					};
				}
			}

			$decision = $context->replaces_folders() ? self::replace_folder( $source_state, $destination_state ) : $this->comparator->compare(
				$strategy,
				$compared_entry,
				$compared_source,
				$compared_destination,
				$source_loader,
				$destination_loader
			);
			if ( array() !== $held && null !== $source_state && Action::UPDATE === $decision->action() ) {
				// Only what changed is copied, so the destination keeps a value it holds in place of the baseline's.
				$changed = array();
				$base    = $entry->fields();
				$now     = $held_source ?? $source_adapter->field_fingerprints( $source_state->local_key() );
				foreach ( array_keys( $base + $now ) as $field ) {
					if ( ( $base[ $field ] ?? null ) !== ( $now[ $field ] ?? null ) ) {
						$changed[] = (string) $field;
					}
				}
				$decision = \StageBridge\Kernel\Compare\Decision::merge( $changed );
			}
			if ( null === $compared_entry && $decision->is_conflict() && ConflictType::UNKNOWN_CHANGED_ON_BOTH === $decision->conflict_type() ) {
				$decision = self::empty_side( $source_adapter, $destination_adapter, $source_state, $destination_state ) ?? $decision;
			}
			$kept_unrecorded = null === $entry && null === $destination_state && Action::CREATE === $decision->action()
				&& KeptRemoved::on( $context->destination(), $type, $uuid ) && ! KeptRemoved::undone( $context->destination(), $type, $uuid );
			if ( $kept_unrecorded ) {
				// No baseline, and the destination keeps this very resource in its trash (an adopted pair's
				// template trashed there after the copy): it keeps its identity (Daniel, 2026-12-06), never a
				// second copy. As the comparator does against a baseline: the source holding what the destination
				// held before removing it is the destination's deletion, offered unticked to bring back
				// (BringBack). Anything else, or content that cannot be compared, is deleted on the destination
				// and edited on the source, a choice for a person.
				$kept_as  = KeptRemoved::fingerprint_in_use( $context->destination(), $type, $uuid );
				$decision = null !== $kept_as && null !== $source_state && $kept_as === $source_state->fingerprint()
					? \StageBridge\Kernel\Compare\Decision::act( Action::SKIP, \StageBridge\Kernel\Compare\Reason::DESTINATION_DELETED )
					: \StageBridge\Kernel\Compare\Decision::conflict( ConflictType::MODIFY_VS_DELETE );
			}
			if ( isset( $aside[ $uuid ] ) ) {
				// Judged on the whole resource as each site holds it: the field selection without a
				// baseline may count fields as authored on both sites even when they are the same.
				$decision = $converged
					? \StageBridge\Kernel\Compare\Decision::act( Action::ADOPT, \StageBridge\Kernel\Compare\Reason::ADOPTED )
					: self::after_restore( $decision, $source_state, $destination_state );
			}

			// A post deleted on staging that visitors commented on live: removing it removes their comments once
			// the trash is emptied, and staging never had them. Live counts as changed, so it is a choice in the
			// review, never a removal to tick with the rest (Daniel, 2026-12-21). Recorded on every removal, so a
			// comment that arrives after the review stops it (Executor::delete()).
			$comments = null;
			if ( null !== $destination_state && $destination_adapter instanceof \StageBridge\Kernel\Contracts\HoldsVisitorComments
				&& ( Action::DELETE === $decision->action() || ( $decision->is_conflict() && ConflictType::DELETE_VS_MODIFY === $decision->conflict_type() ) ) ) {
				$comments = $destination_adapter->visitor_comments( $destination_state->local_key() );
				if ( $comments['count'] > 0 && Action::DELETE === $decision->action() && \StageBridge\Kernel\Compare\Reason::CONFIRMED_DELETION === $decision->reason() ) {
					$decision = \StageBridge\Kernel\Compare\Decision::conflict( ConflictType::DELETE_VS_MODIFY );
				}
			}

			if ( $waits && ( $alike || in_array( $decision->action(), array( Action::NONE, Action::ADOPT, Action::SKIP ), true ) ) ) {
				// The destination has it, and something there was written while it did not: only that is finished
				// (Executor::fill_waiting()), so it is listed. Else no later job would ever name it.
				$decision = \StageBridge\Kernel\Compare\Decision::act( Action::UPDATE, \StageBridge\Kernel\Compare\Reason::LINK_WAITS );
			}

			$learned = false;
			if ( Action::NONE === $decision->action() ) {
				if ( ! empty( $selection['blocked_fields'] ) ) {
					// A change that cannot be copied is shown, never dropped silently.
					$decision = \StageBridge\Kernel\Compare\Decision::act( Action::SKIP, 'unsupported_fields' );
				} elseif ( ! empty( $selection['adopt_fields'] ) ) {
					// Nothing changed, but the baseline lacks fields equal on both sites: record them, never as a row.
					$decision = \StageBridge\Kernel\Compare\Decision::act( Action::SKIP, 'adopted_fields' );
					$learned  = true;
				} else {
					continue;
				}
			}

			// A new owner without overlay settings needs no overlay row: record the empty state only.
			if ( Action::CREATE === $decision->action() && null !== $source_state && $source_adapter instanceof OverlayAdapter
				&& array() === array_diff( array_keys( null !== $selection ? $selection['source_fields'] : $source_adapter->field_fingerprints( $source_state->local_key() ) ), array( $source_adapter->owner_field() ) ) ) {
				$decision = \StageBridge\Kernel\Compare\Decision::act( Action::ADOPT, $decision->reason() );
				// Recorded only together with its owner's creation (Executor): an unticked or failed owner
				// leaves no baseline claiming the overlay is on both sites.
				$adopts_with = $source_adapter->owner_uuid( $source_state->local_key() );
			} else {
				$adopts_with = null;
			}

			// A merge with no field to copy, and a resource both sites deleted, only move the baseline: they are never listed.
			$no_op         = self::is_no_op( $decision, $source_state, $destination_state, $source_adapter, $destination_adapter );
			$baseline_only = ( Action::MERGE === $decision->action() && array() === $decision->merge_fields() ) || ( $no_op && Action::TOMBSTONE === $decision->action() );
			$status        = ItemStatus::PENDING;
			if ( Action::SKIP === $decision->action() ) {
				$status = ItemStatus::SKIPPED;
			} elseif ( $decision->is_conflict() ) {
				$status = ItemStatus::CONFLICT;
			}

			$item = new JobItem(
				$job->id,
				self::item_operation_id( $job, $uuid ),
				$uuid,
				$type,
				$baseline_only && Action::MERGE === $decision->action() ? Action::ADOPT : $decision->action(),
				$status,
				0,
				array(
					'baseline_only'           => $baseline_only,
					'source_key'              => null === $source_state ? null : $source_state->local_key(),
					'destination_key'         => null === $destination_state ? null : $destination_state->local_key(),
					'baseline_fingerprint'    => null === $stored_entry ? null : $stored_entry->fingerprint(),
					'baseline_state'          => null === $entry ? null : $entry->state(),
					'baseline_job_id'         => null === $entry ? 0 : $entry->job_id(),
					'source_fingerprint'      => null === $source_state ? null : $source_state->fingerprint(),
					'destination_fingerprint' => isset( $destination[ $uuid ] ) ? $destination[ $uuid ]->fingerprint() : null,
					'reason'                  => $decision->reason(),
					'merge_fields'            => $decision->merge_fields(),
				)
			);

			if ( null !== $comments ) {
				$item->plan['visitor_comments'] = $comments['count'];
				$item->plan['newest_comment']   = $comments['newest'];
			}
			if ( array() !== $held ) {
				$item->plan['held_fields'] = $held;
			}
			if ( null === $destination_state && null !== $source_state && ( null !== $entry || $kept_unrecorded ) && KeptRemoved::kept_by( $context->destination(), $type ) ) {
				// Kept in the destination's trash: what the write checks it still is, as the person reviewed it (R1-3).
				$kept_key = $context->destination()->identities()->local_key_for( $uuid );
				$kept     = null === $kept_key || '' === $kept_key ? null : KeptRemoved::state_at( $destination_adapter, $kept_key );
				if ( null !== $kept ) {
					$item->plan['removed_state'] = $kept;
				}
			}
			if ( null !== $destination_state && ItemStatus::PENDING === $status && in_array( $item->action, array( Action::UPDATE, Action::MERGE ), true ) ) {
				// What the write checks besides the link, which another member's write in the same job may move (LinkOnlyChange).
				$unlinked = LinkOnlyChange::of_resource( $destination_adapter, $destination_state->local_key() );
				if ( null !== $unlinked ) {
					$item->plan['destination_unlinked'] = $unlinked;
					// And the group it is in: only a link moved while the members stay is no person's change.
					$item->plan['destination_members'] = LinkOnlyChange::members( $destination_adapter, $destination_state->local_key() );
				}
			}
			if ( $no_op && ! $baseline_only ) {
				// A record both sites already hold alike stays listed as unchanged, but it is never a conflict.
				$item->plan['no_op'] = true;
			}
			if ( null !== $adopts_with ) {
				$item->plan['adopts_with_owner'] = $adopts_with;
			}
			if ( $decision->is_conflict() ) {
				$item->conflict_type = $decision->conflict_type();
				$item->conflict_data = array( 'fields' => $decision->conflicting_fields() );
			}
			if ( isset( $aside[ $uuid ] ) ) {
				// Planned without its set aside baseline, which later passes leave alone. The checkpoint
				// still records it as the previous baseline, so undo puts exactly it back.
				$item->plan['restored_aside']       = true;
				$item->plan['baseline_fingerprint'] = $aside[ $uuid ]->fingerprint();
				$item->plan['baseline_state']       = $aside[ $uuid ]->state();
				$item->plan['baseline_job_id']      = $aside[ $uuid ]->job_id();
			}

			if ( isset( $destination[ $uuid ] ) && $destination_adapter instanceof Contracts\ReadsAsStored && Action::SKIP !== $item->action ) {
				$item->plan['destination_stored'] = $destination_adapter->stored_state( $destination[ $uuid ]->local_key() );
			}

			if ( null !== $selection ) {
				$item->plan['blocked_fields']       = $selection['blocked_fields'];
				$item->plan['blocked_observations'] = $selection['blocked_observations'];
				if ( Action::SKIP === $item->action && array() !== $selection['blocked_fields'] ) {
					$item->plan['blocked'] = implode( ' ', array_unique( $selection['blocked_fields'] ) );
					if ( 'unsupported_fields' === $decision->reason() ) {
						// Nothing to copy: the job only records the shown difference in the baseline.
						$item->plan['blocked_only'] = true;
					}
				}
				if ( array() !== $selection['adopt_fields'] ) {
					$item->plan['adopt_fields'] = $selection['adopt_fields'];
				}
				if ( $learned ) {
					$item->plan['baseline_only'] = true;
				}
				$item->plan['baseline_field_times'] = array_diff_key( $this->times[ $uuid ] ?? array(), array( FieldSelection::HALF_MADE => 0 ) );
				if ( isset( $this->times[ $uuid ][ FieldSelection::HALF_MADE ] ) ) {
					$item->plan[ Executor::HALF_MADE ] = FieldSelection::WHOLE_ON_SOURCE === $this->times[ $uuid ][ FieldSelection::HALF_MADE ] ? $job->direction : ( SyncKernel::DIRECTION_PUSH === $job->direction ? SyncKernel::DIRECTION_PULL : SyncKernel::DIRECTION_PUSH );
				}
				$item->plan['source_fingerprint']      = $source[ $uuid ]->fingerprint();
				$item->plan['destination_fingerprint'] = isset( $destination[ $uuid ] ) ? $destination[ $uuid ]->fingerprint() : null;
				$item->plan['source_fields']           = $selection['source_fields'];
				$item->plan['destination_fields']      = $selection['destination_fields'];
				$item->plan['available_fields']        = $decision->is_conflict() && ( ConflictType::SAME_FIELD_CHANGED !== $decision->conflict_type() || array() === $decision->conflicting_fields() ) ? array() : array_values( array_diff( $selection['fields'], $decision->conflicting_fields() ) );
				$item->plan['selected_fields']         = $item->plan['available_fields'];
			}

			if ( BringBack::candidate( $item ) ) {
				// Deleted on the destination, unchanged on the source: listed unticked, to bring back (Daniel, 2026-12-06).
				BringBack::offer( $item );
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Synced resources that read as absent on a site only because nothing registers their type now, as while their
	 * plugin is off (KnowsUnregistered). Asked only for what is absent, a page at a time.
	 *
	 * @param SyncContext                  $context             Sites.
	 * @param ResourceAdapter              $source_adapter      Source adapter.
	 * @param ResourceAdapter              $destination_adapter Destination adapter.
	 * @param array<string, SideState>     $source              Source states by UUID.
	 * @param array<string, SideState>     $destination         Destination states by UUID.
	 * @param array<string, BaselineEntry> $baseline            Baseline entries by UUID.
	 * @return array<string, true> By UUID.
	 */
	private static function unregistered( SyncContext $context, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, array $source, array $destination, array $baseline ): array {
		$left = array();
		foreach ( array( array( $context->source(), $source_adapter, $source ), array( $context->destination(), $destination_adapter, $destination ) ) as list( $site, $adapter, $states ) ) {
			if ( ! $adapter instanceof Contracts\KnowsUnregistered ) {
				continue;
			}
			$absent = array();
			foreach ( array_diff_key( $baseline, $states, $left ) as $uuid => $entry ) {
				if ( ! $entry->is_tombstoned() ) {
					$absent[] = (string) $uuid;
				}
			}
			if ( array() === $absent ) {
				continue;
			}
			$identities = $site->identities();
			if ( $identities instanceof PrimesIdentities ) {
				$identities->prime_keys( $absent );
			}
			$keys = array();
			foreach ( $absent as $uuid ) {
				$key = $identities->local_key_for( $uuid );
				if ( null !== $key && '' !== $key ) {
					$keys[ $key ] = $uuid;
				}
			}
			foreach ( array() === $keys ? array() : $adapter->unregistered( array_map( 'strval', array_keys( $keys ) ) ) as $key ) {
				$left[ $keys[ $key ] ] = true;
			}
		}
		return $left;
	}

	/**
	 * Without a baseline, a resource that holds a value on one site and, on the other, only parts each site
	 * keeps for itself (ComparesEmptyAlike::holds_only_kept_parts(), a theme's settings holding only menu
	 * locations written for a theme a pull has not brought yet) is judged as if that side had none: the
	 * value is copied over, and such a source leaves the destination's value as a destination only one.
	 * A plain empty value ("", an empty array) is a person's clear and stays a conflict, and with a
	 * baseline nothing changes: a value that became empty is an update to empty, compared as before.
	 *
	 * @param ResourceAdapter $source_adapter      Source adapter.
	 * @param ResourceAdapter $destination_adapter Destination adapter.
	 * @param SideState|null  $source              Source state.
	 * @param SideState|null  $destination         Destination state.
	 */
	private static function empty_side( ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, ?SideState $source, ?SideState $destination ): ?\StageBridge\Kernel\Compare\Decision {
		if ( null === $source || null === $destination || ! $source_adapter instanceof ComparesEmptyAlike || ! $destination_adapter instanceof ComparesEmptyAlike ) {
			return null;
		}
		// Only an empty value that comes from leaving out what each site keeps: a person's clear stays a conflict.
		$source_empty      = in_array( $source->fingerprint(), $source_adapter->empty_fingerprints_of( $source->local_key() ), true );
		$destination_empty = in_array( $destination->fingerprint(), $destination_adapter->empty_fingerprints_of( $destination->local_key() ), true );
		if ( ( $destination_empty && ! $destination_adapter->holds_only_kept_parts( $destination->local_key() ) ) || ( $source_empty && ! $source_adapter->holds_only_kept_parts( $source->local_key() ) ) ) {
			return null;
		}
		if ( $destination_empty && ! $source_empty ) {
			return \StageBridge\Kernel\Compare\Decision::act( Action::UPDATE, \StageBridge\Kernel\Compare\Reason::NEW_RESOURCE );
		}
		if ( $source_empty && ! $destination_empty ) {
			return \StageBridge\Kernel\Compare\Decision::act( Action::NONE, '' );
		}
		return null;
	}

	/**
	 * Whether a resource is empty on both sites, each in any of its empty forms (missing included), and
	 * its baseline is empty too or absent (ComparesEmptyAlike). Then nothing changed, whatever the forms.
	 * A resource missing on both sites is a deletion and is planned as one, and a value on either site
	 * or in the baseline is compared as before.
	 *
	 * @param ResourceAdapter    $source_adapter      Source adapter.
	 * @param ResourceAdapter    $destination_adapter Destination adapter.
	 * @param SideState|null     $source              Source state.
	 * @param SideState|null     $destination         Destination state.
	 * @param BaselineEntry|null $entry               Baseline entry, null when none.
	 */
	private static function empty_alike( ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, ?SideState $source, ?SideState $destination, ?BaselineEntry $entry ): bool {
		if ( ! $source_adapter instanceof ComparesEmptyAlike || ! $destination_adapter instanceof ComparesEmptyAlike ) {
			return false;
		}
		$present = $source ?? $destination;
		if ( null === $present ) {
			return false;
		}
		$key   = $present->local_key();
		$empty = $source_adapter->empty_fingerprints_of( $key );
		if ( array() === $empty || $empty !== $destination_adapter->empty_fingerprints_of( $key ) ) {
			return false;
		}
		if ( null !== $entry && ! $entry->is_tombstoned() && ! in_array( $entry->fingerprint(), $empty, true ) ) {
			return false;
		}
		foreach ( array( array( $source_adapter, $source ), array( $destination_adapter, $destination ) ) as $side ) {
			$state = $side[1];
			if ( null === $state ? ! $side[0]->is_missing( $key ) : ! in_array( $state->fingerprint(), $empty, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * UUIDs something on the destination waits for, for a type whose resources can be matched (match_new()). Asked once
	 * a request for each type.
	 *
	 * @param Job             $job                 Job.
	 * @param string          $type                Resource type.
	 * @param ResourceAdapter $source_adapter      Source adapter.
	 * @param ResourceAdapter $destination_adapter Destination adapter.
	 * @return array<string, true>
	 */
	private function waited( Job $job, string $type, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter ): array {
		if ( ! $source_adapter instanceof MatchesNewResources || ! $destination_adapter instanceof MatchesNewResources ) {
			return array();
		}
		if ( ( $this->page_cache['type'] ?? null ) !== $type || ( $this->page_cache['job'] ?? null ) !== $job->id ) {
			return $destination_adapter->waited_identities();
		}
		$this->page_cache['waited'] = $this->page_cache['waited'] ?? $destination_adapter->waited_identities();
		return $this->page_cache['waited'];
	}

	/**
	 * Whether a resource made on both sites (match_new()) differs only in what always differs between two made apart.
	 *
	 * @param ResourceAdapter    $source_adapter      Source adapter.
	 * @param ResourceAdapter    $destination_adapter Destination adapter.
	 * @param SideState|null     $source              Source state.
	 * @param SideState|null     $destination         Destination state.
	 * @param BaselineEntry|null $entry               Baseline entry, null when none.
	 */
	private static function made_alike( ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter, ?SideState $source, ?SideState $destination, ?BaselineEntry $entry ): bool {
		if ( null === $source || null === $destination || ( null !== $entry && ! $entry->is_tombstoned() )
			|| ! $source_adapter instanceof MatchesNewResources || ! $destination_adapter instanceof MatchesNewResources ) {
			return false;
		}
		$state = $source_adapter->new_match_state( $source->local_key() );
		return null !== $state && $state === $destination_adapter->new_match_state( $destination->local_key() );
	}

	/**
	 * Whether a tombstoned resource the source has again is one the destination still keeps under the same
	 * identity (KeptRemoved, R19-3): in its trash, or restored there too. It is then compared with the
	 * version both sites last agreed on, the tombstone's fingerprint, as before it was deleted. A source
	 * without it never makes this a deletion: the tombstone rule (destination only, never removed) holds.
	 * A destination that deleted it for good still gets it as new.
	 *
	 * @param SyncContext    $context           Sites.
	 * @param string         $type              Resource type.
	 * @param string         $uuid              Resource UUID.
	 * @param BaselineEntry  $entry             Baseline entry.
	 * @param SideState|null $source            Source state.
	 * @param SideState|null $destination       Destination state.
	 */
	private static function kept_in_trash( SyncContext $context, string $type, string $uuid, BaselineEntry $entry, ?SideState $source, ?SideState $destination ): bool {
		if ( ! $entry->is_tombstoned() || '' === $entry->fingerprint() || null === $source ) {
			return false;
		}
		if ( null === $destination ) {
			// In the trash only because StageBridge undid its own creation there, unchanged since: nobody deleted it on
			// the destination, so it is compared as the tombstone it is, a plain create of the same resource (O20-2).
			return KeptRemoved::on( $context->destination(), $type, $uuid ) && ! KeptRemoved::undone( $context->destination(), $type, $uuid );
		}
		return KeptRemoved::kept_by( $context->destination(), $type );
	}

	/**
	 * Whether a decision changes nothing on either site: a resource deleted on both sites, or one both sites already hold
	 * in the same state. Such an item only teaches the baseline. It is never counted, and never a conflict, whatever
	 * a site holds when the job runs (the executor then leaves the baseline as it is, and deletes nothing).
	 *
	 * A deletion against a modification, a deletion the source made, and anything a person resolved are not no-ops.
	 *
	 * @param \StageBridge\Kernel\Compare\Decision $decision    Decision.
	 * @param SideState|null                       $source      Source state.
	 * @param SideState|null                       $destination Destination state.
	 * @param ResourceAdapter                      $source_adapter      Source adapter.
	 * @param ResourceAdapter                      $destination_adapter Destination adapter.
	 */
	private static function is_no_op( \StageBridge\Kernel\Compare\Decision $decision, ?SideState $source, ?SideState $destination, ResourceAdapter $source_adapter, ResourceAdapter $destination_adapter ): bool {
		if ( Action::TOMBSTONE === $decision->action() && \StageBridge\Kernel\Compare\Reason::ALREADY_DELETED === $decision->reason() ) {
			return null === $source && null === $destination;
		}
		if ( Action::ADOPT === $decision->action() && in_array( $decision->reason(), array( \StageBridge\Kernel\Compare\Reason::CONVERGED, \StageBridge\Kernel\Compare\Reason::ADOPTED ), true ) ) {
			if ( null === $source || null === $destination || $source->fingerprint() !== $destination->fingerprint() ) {
				return false;
			}
			// A record fingerprint may leave a field out (the executor compares fields too, so both must agree).
			return ResourceAdapter::MERGE_FIELDS !== $source_adapter->get_merge_strategy()
				|| $source_adapter->field_fingerprints( $source->local_key() ) === $destination_adapter->field_fingerprints( $destination->local_key() );
		}
		return false;
	}

	/**
	 * What replacing a folder as a whole does with one file: the destination becomes the source.
	 *
	 * There is no baseline and no conflict. A file the destination has and the source lacks is removed.
	 *
	 * @param SideState|null $source      Source state.
	 * @param SideState|null $destination Destination state.
	 */
	private static function replace_folder( ?SideState $source, ?SideState $destination ): \StageBridge\Kernel\Compare\Decision {
		if ( null === $source ) {
			return null === $destination ? \StageBridge\Kernel\Compare\Decision::act( Action::NONE, '' ) : \StageBridge\Kernel\Compare\Decision::act( Action::DELETE, \StageBridge\Kernel\Compare\Reason::FOLDER_REPLACED );
		}
		if ( null === $destination ) {
			return \StageBridge\Kernel\Compare\Decision::act( Action::CREATE, \StageBridge\Kernel\Compare\Reason::NEW_RESOURCE );
		}
		return $source->fingerprint() === $destination->fingerprint()
			? \StageBridge\Kernel\Compare\Decision::act( Action::NONE, \StageBridge\Kernel\Compare\Reason::CONVERGED )
			: \StageBridge\Kernel\Compare\Decision::act( Action::UPDATE, \StageBridge\Kernel\Compare\Reason::SOURCE_MODIFIED );
	}

	/**
	 * Fields this older pair cannot match, with notes. Whole-resource
	 * coverage is a requirement of its own (PluginRequirements), not a field.
	 *
	 * @param SelectedFields $source_adapter      Source adapter declaring coverage.
	 * @param SelectedFields $destination_adapter Destination adapter.
	 * @param SideState      $source_state        Source state.
	 * @param SideState|null $destination_state   Destination state.
	 * @param string[]       $uncovered           Coverage kinds this pair lacks.
	 * @return array<string,string>
	 */
	private function pair_blocked( SelectedFields $source_adapter, SelectedFields $destination_adapter, SideState $source_state, ?SideState $destination_state, array $uncovered ): array {
		if ( ! $source_adapter instanceof RequiresIdentityCoverage ) {
			return array();
		}
		$payloads = array( $source_adapter->export( $source_state->local_key() ) );
		if ( null !== $destination_state ) {
			$payloads[] = $destination_adapter->export( $destination_state->local_key() );
		}
		$blocked = array();
		foreach ( $payloads as $payload ) {
			foreach ( $source_adapter->identity_coverage( $source_adapter->get_type(), $payload ) as $field => $kind ) {
				if ( RequiresIdentityCoverage::RESOURCE !== $field && in_array( $kind, $uncovered, true ) ) {
					$blocked[ (string) $field ] = $source_adapter->coverage_note( $kind );
				}
			}
		}
		return $blocked;
	}

	/**
	 * Operation ID of the item for one resource in one job. The same on every retry.
	 *
	 * @param Job    $job  Job.
	 * @param string $uuid Resource UUID.
	 */
	public static function item_operation_id( Job $job, string $uuid ): string {
		return Uuid::derive( $job->operation_id, 'item:' . $uuid );
	}

	/**
	 * Discover one side, giving new resources a UUID.
	 *
	 * An adapter keeping a planning snapshot rereads, once, only resources
	 * whose payload named a resource this discovery mapped after reading it.
	 *
	 * @param ResourceAdapter $adapter    Adapter.
	 * @param IdentityMap     $identities Identity map of that site.
	 * @param string          $type       Resource type.
	 * @return array<string, SideState>
	 */
	private function discover( ResourceAdapter $adapter, IdentityMap $identities, string $type ): array {
		$states = array();
		$page   = array();
		foreach ( $adapter->discover() as $resource ) {
			$page[] = $resource;
			if ( count( $page ) >= self::IDENTITY_PAGE ) {
				$this->identify( $page, $identities, $type, $states );
				$page = array();
			}
		}
		$this->identify( $page, $identities, $type, $states );
		if ( $adapter instanceof PlanningSnapshot ) {
			$settled = $adapter->settle_discovery();
			if ( array() !== $settled ) {
				foreach ( $states as $uuid => $state ) {
					if ( array_key_exists( $state->local_key(), $settled ) ) {
						$hash = $settled[ $state->local_key() ];
						if ( null === $hash ) {
							unset( $states[ $uuid ] );
						} else {
							$states[ $uuid ] = new SideState( $state->local_key(), $hash );
						}
					}
				}
			}
		}
		return $states;
	}

	/**
	 * Give a page of discovered resources their UUIDs, new ones a new UUID.
	 *
	 * The page's existing identities are read in one query after the adapter
	 * read the page, so they include any identity its reads created. The
	 * page's new ones are written together and read back, so a resource
	 * another request gave an identity meanwhile keeps that one.
	 *
	 * @param DiscoveredResource[]    $page       Discovered resources.
	 * @param IdentityMap             $identities Identity map of that site.
	 * @param string                  $type       Resource type.
	 * @param array<string,SideState> $states     States by UUID, added to.
	 * @throws \StageBridge\WordPress\Adapters\DiscoveryUnreadable When a resource has no identity: the step is tried again.
	 */
	private function identify( array $page, IdentityMap $identities, string $type, array &$states ): void {
		if ( array() === $page ) {
			return;
		}
		$known = array();
		if ( $identities instanceof PrimesIdentities ) {
			$keys = array();
			foreach ( $page as $resource ) {
				if ( '' !== $resource->local_key() ) {
					$keys[] = $resource->local_key();
				}
			}
			if ( $identities instanceof MapsIdentitiesInBulk ) {
				foreach ( self::claimed( $identities, $type, $keys ) as $key => $uuid ) {
					$known[ $type . ':' . $key ] = $uuid;
				}
			} else {
				$known = $identities->prime_identities( array( $type => $keys ) );
			}
		}
		foreach ( $page as $resource ) {
			$uuid = $known[ $type . ':' . $resource->local_key() ] ?? $identities->uuid_for( $type, $resource->local_key() );
			if ( null === $uuid ) {
				$uuid = Uuid::v4();
				$identities->map( $uuid, $type, $resource->local_key() );
			}
			if ( '' === $uuid ) {
				// Two resources without an identity would be planned as one.
				throw new \StageBridge\WordPress\Adapters\DiscoveryUnreadable( 'the identity of a ' . $type, 'empty' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
			}
			$states[ $uuid ] = new SideState( $resource->local_key(), $resource->fingerprint() );
		}
	}

	/**
	 * Identities of a page of resources, giving a new one to each that has none.
	 *
	 * @param MapsIdentitiesInBulk $identities Identity map of that site.
	 * @param string               $type       Resource type.
	 * @param string[]             $keys       Local keys.
	 * @return array<int|string, string> UUID by local key.
	 * @throws \StageBridge\WordPress\Adapters\DiscoveryUnreadable When they could not be stored: the step is tried again.
	 */
	private static function claimed( MapsIdentitiesInBulk $identities, string $type, array $keys ): array {
		try {
			return $identities->claim_many( $type, $keys );
		} catch ( \RuntimeException $e ) {
			throw new \StageBridge\WordPress\Adapters\DiscoveryUnreadable( 'the new identities of ' . $type, $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is a fixed translated sentence, escaped where shown; the detail is admin only technical text.
		}
	}

	/**
	 * A side as compared when it holds field values in place of the baseline's (BaselineEntry::held()):
	 * each such value reads as the baseline's, and a side left with exactly the baseline's fields reads
	 * as the baseline's fingerprint.
	 *
	 * @param BaselineEntry         $entry  Baseline.
	 * @param array<string, string> $held   Field to the fingerprint this site holds in place of the baseline's, empty for none.
	 * @param array<string, string> $fields The side's field fingerprints.
	 * @param SideState             $state  The side.
	 * @return array{0: SideState, 1: array<string, string>}
	 */
	private static function held_side( BaselineEntry $entry, array $held, array $fields, SideState $state ): array {
		$base = $entry->fields();
		foreach ( $held as $field => $hash ) {
			if ( ( $fields[ $field ] ?? '' ) !== $hash ) {
				continue;
			}
			if ( isset( $base[ $field ] ) ) {
				$fields[ $field ] = $base[ $field ];
			} else {
				unset( $fields[ $field ] );
			}
		}
		ksort( $fields, SORT_STRING );
		ksort( $base, SORT_STRING );
		return array( $fields === $base ? new SideState( $state->local_key(), $entry->fingerprint() ) : $state, $fields );
	}

	/**
	 * A baseline an earlier version recorded, with today's fingerprints of what a site still holds as it was then
	 * (OlderForm). Otherwise a page with a form that a person edited on one site only looked edited on both.
	 *
	 * Read only when neither site reads as the baseline, which is seldom so. A part the baseline knows nothing
	 * of, such as the dates of an event, stays unknown to it: where the sites differ in it, a person is asked. So
	 * is where both still hold a field as it was then and differ today, such as in the text typed in a Markdown editor.
	 *
	 * @param BaselineEntry                                      $entry Baseline.
	 * @param list<array{0: ResourceAdapter, 1: SideState|null}> $sides Adapter and state of each site.
	 */
	private static function in_todays_form( BaselineEntry $entry, array $sides ): BaselineEntry {
		foreach ( $sides as list( $adapter, $state ) ) {
			if ( $adapter instanceof BucketedAdapter || ( null !== $state && $state->fingerprint() === $entry->fingerprint() ) ) {
				return $entry;
			}
		}
		$link = References::TYPE_MENU_ITEM === $entry->type();
		if ( $link && self::link_unsure( $sides ) ) {
			return $entry;
		}
		$recorded    = $entry->fields();
		$fields      = $recorded;
		$fingerprint = $entry->fingerprint();
		$whole       = array();
		$parts       = array();
		foreach ( $sides as list( $adapter, $state ) ) {
			if ( null === $state ) {
				continue;
			}
			$key   = $state->local_key();
			$merge = ResourceAdapter::MERGE_FIELDS === $adapter->get_merge_strategy();
			$older = OlderForm::run(
				static function () use ( $adapter, $key, $merge ): array {
					return array( $adapter->fingerprint( $key ), $merge ? $adapter->field_fingerprints( $key ) : array() );
				}
			);
			if ( $adapter->fingerprint( $key ) === $older[0] ) {
				// Nothing it holds reads differently.
				continue;
			}
			$now = $merge ? $adapter->field_fingerprints( $key ) : array();
			foreach ( $older[1] as $field => $hash ) {
				if ( isset( $now[ $field ] ) && ( $recorded[ $field ] ?? null ) === $hash ) {
					$parts[ $field ][ $now[ $field ] ] = true;
				}
			}
			if ( $older[0] === $entry->fingerprint() && array() === array_diff_key( $now, $older[1] ) ) {
				$whole[ $state->fingerprint() ] = true;
			}
		}
		foreach ( $parts as $field => $hashes ) {
			if ( 1 === count( $hashes ) ) {
				$fields[ $field ] = (string) array_key_first( $hashes );
			} elseif ( $link ) {
				// The two open different values, and the baseline never knew which: a person is asked.
				return $entry;
			}
		}
		if ( 1 === count( $whole ) ) {
			$fingerprint = (string) array_key_first( $whole );
		}
		return $fields === $recorded && $fingerprint === $entry->fingerprint() ? $entry
			: BaselineEntry::active( $entry->uuid(), $entry->type(), $fingerprint, array_merge( $fields, array_diff_key( $entry->stored_fields(), $recorded ) ), $entry->job_id() );
	}

	/**
	 * Whether a menu link of an earlier version's baseline may have changed unseen: that version could not name the
	 * value of a product attribute a link opens. It is gone on one site, or opens nothing there, as that version left it.
	 *
	 * @param list<array{0: ResourceAdapter, 1: SideState|null}> $sides Adapter and state of each site.
	 */
	private static function link_unsure( array $sides ): bool {
		foreach ( $sides as list( $adapter, $state ) ) {
			if ( null === $state || ( $adapter instanceof MissesAfterUndo && null !== $adapter->missing_after_undo( $state->local_key() ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lazy loader for field fingerprints.
	 *
	 * @param ResourceAdapter $adapter Adapter.
	 * @param SideState|null  $state   Side state.
	 * @return (callable(): array<string, string>)|null
	 */
	private function field_loader( ResourceAdapter $adapter, ?SideState $state ): ?callable {
		if ( null === $state ) {
			return null;
		}
		return static function () use ( $adapter, $state ): array {
			return $adapter->field_fingerprints( $state->local_key() );
		};
	}
}
