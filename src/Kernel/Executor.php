<?php
/**
 * Applies one planned item.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel;

use StageBridge\Kernel\Contracts\ComparesEmptyAlike;
use StageBridge\Kernel\Contracts\SelectedFields;
use StageBridge\Files\FileAdapter;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Compare\Reason;
use StageBridge\Kernel\Contracts\ExportsWithFingerprint;
use StageBridge\Kernel\Contracts\JobStore;
use StageBridge\Kernel\Contracts\LinksGroupMembers;
use StageBridge\Kernel\Contracts\PreservesRecoveryMaterial;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\RestoresSelectedFields;
use StageBridge\Kernel\Contracts\TellsPersonChanges;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Recovery\CheckpointEntry;
use StageBridge\Kernel\Recovery\CorruptRecoveryCopy;
use StageBridge\Kernel\Resources\BaselineEntry;
use StageBridge\WordPress\OlderForm;
use StageBridge\WordPress\PostCaches;
use StageBridge\WordPress\References;
use StageBridge\WordPress\SavedMeanwhile;
use StageBridge\WordPress\UnchangedRow;

defined( 'ABSPATH' ) || exit;

/**
 * Transfer, apply, verify and commit for one resource.
 *
 * For every item the executor:
 *
 * 1. Acquires a short resource lease.
 * 2. Rechecks live destination and source fingerprints against the reviewed
 *    plan and turns any difference into a late conflict.
 * 3. Captures a recovery copy before anything is overwritten or removed.
 * 4. Applies the change with the item's immutable operation ID.
 * 5. Verifies the live result.
 * 6. Commits the baseline (or a tombstone) only after verification.
 * 7. Releases the lease.
 *
 * Before any of that, a plugin adapter whose requirement is no longer met
 * (for example after a plugin update since the review) holds the item back
 * as blocked and nothing is written.
 *
 * Every step is safe to repeat. An item interrupted mid way stays "applying"
 * and the retry checks live state first, so nothing is written, removed or
 * captured twice. Adapter exceptions fail the item and leave the baseline as
 * it was. Fatal errors (\Error) are not caught: like a killed request they
 * leave the leases to expire and the item to be resumed.
 *
 * An adapter that runs out of request budget part way, for example while
 * copying a large file in chunks, throws IncompleteWork. The item keeps its
 * status and records the progress, and the next call continues it.
 */
final class Executor {

	/**
	 * Resource lease lifetime in seconds.
	 */
	public const RESOURCE_LEASE_TTL = 60;

	/**
	 * Seconds the resource's lease must still run for a create to count as the only attempt. With less left,
	 * another runner may have taken the lease since, so the create looks for an earlier post.
	 */
	private const FIRST_ATTEMPT_LEASE = 30;

	public const ERROR_RECOVERY_CAPTURE   = 'recovery_capture_failed';
	public const ERROR_APPLY              = 'apply_failed';
	public const ERROR_REMOVE             = 'remove_failed';
	public const ERROR_VERIFICATION       = 'verification_failed';
	public const ERROR_ABSENCE            = 'absence_verification_failed';
	public const ERROR_UNEXPECTED         = 'unexpected_error';
	public const ERROR_UNSUPPORTED_ACTION = 'unsupported_action';

	/**
	 * Key of adapter recovery material inside a captured payload.
	 */
	public const RECOVERY_MATERIAL = '_recovery';

	/**
	 * Key inside it holding the fields of a removed resource that StageBridge does not know (KeepsUnknownFields).
	 */
	public const UNKNOWN_FIELDS = 'unknown_fields';

	/**
	 * Item result key a create at a place its payload names (ReadsCreateTarget) sets right after its own write.
	 */
	private const CREATE_WRITTEN = 'create_written';

	/**
	 * Item result key of the mark a write of an existing resource is known by when it is cut off (FinishesOwnWrite).
	 */
	public const OWN_WRITE = 'own_write';

	/**
	 * Item result key: before its removal began, the resource did not look like the rest of one (ResumesRemoval).
	 */
	private const WHOLE_BEFORE = 'whole_before';

	/**
	 * The item ran to a result: committed, conflict, failed or skipped.
	 */
	public const RAN = 'ran';

	/**
	 * Result field of a file create: the copy it was about to move into place (FileAdapter::before_move()).
	 */
	public const OWN_MOVE = 'own_move';

	/**
	 * Another request holds the resource lease. Nothing was done.
	 */
	public const BUSY = 'busy';

	/**
	 * The adapter spent the request budget part way. The item continues next request.
	 */
	public const PAUSED = 'paused';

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
	 * Plugin requirements, asked once per type and request.
	 *
	 * @var PluginRequirements
	 */
	private $requirements;

	/** Pictures looked up together before the first of them is removed. */
	private const PICTURES_ASKED = 20;

	/**
	 * How many files about to be removed are asked about together (file_used()).
	 */
	private const FILES_ASKED = 500;

	/** Job metric: the search for what uses the pictures or files removed next (Contracts\KnowsPictureUse). */
	private const PICTURE_SEARCH = 'picture_use_search';

	/**
	 * Plan and result key of a resource an earlier job left half made: the direction of that job, so its source has the
	 * resource whole. The result keeps it until every field was brought or decided on.
	 */
	public const HALF_MADE = 'half_made';

	/**
	 * Whether this request should stop, null when it has no limit.
	 *
	 * @var (callable(): bool)|null
	 */
	private $spent = null;

	/**
	 * The item at work, whose end is saved once by end(), null when none is.
	 *
	 * @var JobItem|null
	 */
	private $ending = null;

	/**
	 * Whether that item ended and is not saved yet.
	 *
	 * @var bool
	 */
	private $unsaved = false;

	/**
	 * Constructor.
	 *
	 * @param JobStore      $jobs     Job store.
	 * @param LeaseManager  $leases   Leases.
	 * @param RecoveryStore $recovery Recovery copies.
	 */
	public function __construct( JobStore $jobs, LeaseManager $leases, RecoveryStore $recovery ) {
		$this->jobs         = $jobs;
		$this->leases       = $leases;
		$this->recovery     = $recovery;
		$this->requirements = new PluginRequirements();
	}

	/**
	 * Posts each site keeps for itself by site object and type, for kept_post() within one request.
	 *
	 * @var array<string, list<string>>
	 */
	private $kept_posts = array();

	/**
	 * Whether a picture needs a file of the destination's uploads folder, by path, asked in this request (file_used()).
	 *
	 * @var array<string, bool>
	 */
	private $files_asked = array();

	/**
	 * Start a new request: plugin requirements are read again from both sites.
	 *
	 * @param (callable(): bool)|null $spent Whether the request should stop, null when it has no limit.
	 */
	public function begin_request( ?callable $spent = null ): void {
		$this->spent       = $spent;
		$this->kept_posts  = array();
		$this->files_asked = array();
		$this->requirements->forget();
	}

	/**
	 * Lease key for one resource of one pair.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $uuid    Resource UUID.
	 */
	public static function lease_key( int $pair_id, string $uuid ): string {
		return 'resource:' . $pair_id . ':' . $uuid;
	}

	/**
	 * Whether a planned item is a resource both sites hold alike, differing from its baseline (or
	 * without one), whose commit would only record that shared state as its baseline: an adoption
	 * Planner::is_no_op() marked, not a conflict, not hidden, not set aside by a full restore, not
	 * waiting for an owner's creation, and not of a type with selected fields (those verify plugin
	 * data and keep field times when they commit, so they stay items).
	 *
	 * @param JobItem     $item    Planned item.
	 * @param SyncContext $context Sites.
	 */
	public static function records_converged( JobItem $item, SyncContext $context ): bool {
		if ( Action::ADOPT !== $item->action || ItemStatus::PENDING !== $item->status || '' !== $item->conflict_type || empty( $item->plan['no_op'] ) ) {
			return false;
		}
		foreach ( array( 'baseline_only', 'restored_aside', 'adopts_with_owner', 'adopt_fields', 'blocked', 'blocked_fields', 'resolution', 'deferred' ) as $flag ) {
			if ( ! empty( $item->plan[ $flag ] ) ) {
				return false;
			}
		}
		$planned = $item->plan_string( 'source_fingerprint' );
		if ( null === $item->plan_string( 'source_key' ) || null === $item->plan_string( 'destination_key' ) || null === $planned || $planned !== $item->plan_string( 'destination_fingerprint' ) ) {
			return false;
		}
		if ( ! $context->advances_baseline() || $context->replaces_folders() ) {
			return false;
		}
		return ! $context->source()->adapter( $item->type ) instanceof SelectedFields && ! $context->destination()->adapter( $item->type ) instanceof SelectedFields;
	}

	/**
	 * The baseline entry that running a converged item (records_converged()) would commit, read now,
	 * or null when running it would do anything else: skip it (an exclusion, a setting or post each
	 * site keeps), leave the baseline as it is, or find a site changed since it was compared.
	 *
	 * The same steps as record() for such an item, with one difference: both sites must still hold
	 * exactly the state that was compared, so nothing is recorded that the check did not see on both.
	 * Nothing is written and the item is not saved.
	 *
	 * @param JobItem     $item    Planned item, recorded for its job.
	 * @param SyncContext $context Sites.
	 */
	public function converged_baseline( JobItem $item, SyncContext $context ): ?BaselineEntry {
		if ( ! self::records_converged( $item, $context ) || $this->excluded( $item, $context ) || $this->kept_per_site( $item, $context ) || $this->kept_post( $item, $context ) ) {
			return null;
		}
		$source          = $context->source()->adapter( $item->type );
		$destination     = $context->destination()->adapter( $item->type );
		$source_key      = (string) $item->plan_string( 'source_key' );
		$destination_key = $this->destination_key( $item, $context );
		$planned         = (string) $item->plan_string( 'source_fingerprint' );
		if ( null === $destination_key || $destination_key !== $item->plan_string( 'destination_key' ) ) {
			return null;
		}
		try {
			PostCaches::read_again( $destination, $destination_key );
			PostCaches::read_again( $source, $source_key );
			if ( $destination->fingerprint( $destination_key ) !== $planned || $source->fingerprint( $source_key ) !== $planned ) {
				return null;
			}
			// An earlier version recorded this very content, only read differently (OlderForm): nothing changed since the job
			// that brought it, which stays the last one, so its Undo still knows the resource as its own.
			$recorded = $item->plan_string( 'baseline_fingerprint' );
			$same     = null !== $recorded && BaselineEntry::STATE_ACTIVE === $item->plan_string( 'baseline_state' ) && OlderForm::run(
				static function () use ( $destination, $destination_key ) {
					return $destination->fingerprint( $destination_key );
				}
			) === $recorded;
			$fields   = array();
			if ( ResourceAdapter::MERGE_FIELDS === $source->get_merge_strategy() ) {
				// A record fingerprint may leave a field out: its fields must match as well, and are what the baseline keeps.
				$fields = $source->field_fingerprints( $source_key );
				if ( $fields !== $destination->field_fingerprints( $destination_key ) ) {
					return null;
				}
			}
		} catch ( \RuntimeException $e ) {
			// Not readable within this request (IncompleteWork among them): the item stays, and a run records it as before.
			return null;
		}
		return BaselineEntry::active( $item->uuid, $item->type, $planned, $fields, $same ? (int) ( $item->plan['baseline_job_id'] ?? $item->job_id ) : $item->job_id );
	}

	/**
	 * Run one item.
	 *
	 * @param Job         $job     Running job.
	 * @param JobItem     $item    Pending or interrupted item.
	 * @param SyncContext $context Sites and baseline.
	 * @param string      $owner   Request owner token.
	 * @return string One of RAN, BUSY or PAUSED.
	 * @throws \Exception When the item cannot be saved; the lease is freed first.
	 */
	public function execute( Job $job, JobItem $item, SyncContext $context, string $owner ): string {
		$lease = self::lease_key( $context->pair_id(), $item->uuid );
		if ( ! $this->leases->acquire( $lease, $owner, self::RESOURCE_LEASE_TTL, $job->id ) ) {
			return self::BUSY;
		}

		$outcome = self::RAN;
		$planned = array( $item->action, $item->plan );
		$before  = clone $item;
		$begun   = false;
		$this->begin_end( $item );
		try {
			try {
				// A plugin may have changed version since the review. Its data then stays as it is.
				$requirement = PluginRequirements::writes( $item ) ? $this->requirements->item( $context, $item ) : null;
				if ( $this->excluded( $item, $context ) ) {
					// Planned before an exclusion covered it: never read, written or removed, and never a change to report.
					$item->action           = Action::SKIP;
					$item->status           = ItemStatus::SKIPPED;
					$item->plan['internal'] = true;
					$item->plan['reason']   = Reason::EXCLUDED;
					$this->save_ended( $item );
				} elseif ( $this->kept_per_site( $item, $context ) ) {
					// Planned before a release made this one each site's own: left as it is, never an error.
					$item->action           = Action::SKIP;
					$item->status           = ItemStatus::SKIPPED;
					$item->plan['internal'] = true;
					$item->plan['reason']   = 'kept_per_site';
					$this->save_ended( $item );
				} elseif ( $this->kept_post( $item, $context ) ) {
					// A post a plugin manages by itself on one of the sites (ManagedPosts): a review planned before this
					// was known, or an identity that names it on one site only. Never read, written or removed, never an error.
					$item->action           = Action::SKIP;
					$item->status           = ItemStatus::SKIPPED;
					$item->plan['internal'] = true;
					$item->plan['reason']   = 'kept_per_site';
					$this->save_ended( $item );
				} elseif ( null !== $requirement ) {
					PluginRequirements::block( $item, $requirement );
					$item->plan['late'] = true;
					$this->save_ended( $item );
				} else {
					$begun = true;
					UnreadBeforeWrite::during(
						function () use ( $job, $item, $context ): void {
							\StageBridge\WordPress\ExactFields::during(
								function () use ( $job, $item, $context ): void {
									$this->work( $job, $item, $context );
								}
							);
						}
					);
				}
			} catch ( IncompleteWork $e ) {
				$item->result['progress'] = $e->progress();
				$this->jobs->save_item( $item );
				$outcome = self::PAUSED;
			} catch ( DestinationChanged $e ) {
				$key   = $this->destination_key( $item, $context );
				$found = null === $key ? null : $context->destination()->adapters()->get( $item->type )->fingerprint( $key );
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), $found );
			} catch ( \Exception $e ) {
				if ( ! $begun && ! FailedReads::any() ) {
					throw $e;
				}
				$this->fail( $item, self::ERROR_UNEXPECTED, $e->getMessage(), $e );
			}
			if ( FailedReads::settle( $item, $before, true ) ) {
				if ( ItemStatus::COMMITTED === $item->status ) {
					$outcome = self::RAN;
					$this->save_ended( $item );
				} else {
					$outcome = self::PAUSED;
					$this->jobs->save_item( $item );
				}
			}
			// After that: an item that runs again still waits for its own address.
			$this->end( $job, $item, $before, $context, $planned );
		} catch ( \Exception $e ) {
			// Anything thrown after the lease was taken, also from inside a handler above, frees it.
			// A request that dies (an \Error, a fatal or a timeout) keeps it until it expires.
			$this->save_end( $item );
			$this->leases->release( $lease, $owner );
			throw $e;
		}

		$this->leases->release( $lease, $owner );
		return $outcome;
	}
	/**
	 * PHP ended the request while execute() ran this item, and the item caused it (ItemAtWork): it fails as if it had
	 * thrown, and its lease is given back. After a failed read it only runs again, as it would have then.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item as far as it came.
	 * @param JobItem     $before  The item before it ran.
	 * @param SyncContext $context Context.
	 * @param string      $owner   Coordinator token.
	 * @param \Exception  $why     What it fails with.
	 */
	public function stopped( Job $job, JobItem $item, JobItem $before, SyncContext $context, string $owner, \Exception $why ): void {
		$this->begin_end( $item );
		$this->fail( $item, self::ERROR_UNEXPECTED, $why->getMessage(), $why );
		if ( FailedReads::settle( $item, $before, true ) ) {
			$this->jobs->save_item( $item );
		}
		$this->end( $job, $item, $before, $context, array( $before->action, $before->plan ) );
		$this->leases->release( self::lease_key( $context->pair_id(), $item->uuid ), $owner );
	}


	/**
	 * Whether the item's resource is one the file engine excludes (ExcludesResources).
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function excluded( JobItem $item, SyncContext $context ): bool {
		// Both sites share the exclusions, and one of them is this site's own adapter, whichever way the job goes.
		foreach ( array( $context->destination()->adapters()->get( $item->type ), $context->source()->adapters()->get( $item->type ) ) as $adapter ) {
			if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\ExcludesResources ) {
				continue;
			}
			foreach ( array( $this->destination_key( $item, $context ), $item->plan_string( 'source_key' ) ) as $key ) {
				if ( null !== $key && $adapter->is_excluded( $key ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether the destination keeps the item's resource on each site (KeepsSettingsPerSite).
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function kept_per_site( JobItem $item, SyncContext $context ): bool {
		$adapter = $context->destination()->adapters()->get( $item->type );
		if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\KeepsSettingsPerSite ) {
			return false;
		}
		$key = $this->destination_key( $item, $context ) ?? $item->plan_string( 'source_key' );
		return null !== $key && $adapter->kept_per_site( $key );
	}

	/**
	 * Whether either site keeps the item's post for itself (KeepsPostsPerSite).
	 *
	 * Each site is asked about its own local keys only, because post IDs are local: the key the plan holds
	 * for that site, and the key the site's identity map gives the item's UUID, which names the post on a site
	 * whose copy the plan did not see. Nothing is looked up on a site that keeps no post.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function kept_post( JobItem $item, SyncContext $context ): bool {
		foreach ( array( $context->source(), $context->destination() ) as $i => $site ) {
			$adapter = $site->adapters()->get( $item->type );
			if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\KeepsPostsPerSite ) {
				continue;
			}
			// Asked once per site and type in a request: staging's answer enters its scope.
			$cache = spl_object_id( $site ) . ':' . $item->type;
			if ( ! isset( $this->kept_posts[ $cache ] ) ) {
				$this->kept_posts[ $cache ] = $adapter->kept_posts();
			}
			$kept = $this->kept_posts[ $cache ];
			if ( array() === $kept ) {
				continue;
			}
			$planned = 0 === $i ? $item->plan_string( 'source_key' ) : $this->destination_key( $item, $context );
			$keys    = array( $planned, $site->identities()->local_key_for( $item->uuid ) );
			if ( array() !== array_intersect( $kept, array_filter( $keys, 'is_string' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Create, update or merge.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 * @throws IncompleteWork When the adapter needs another request to finish.
	 * @throws \RuntimeException When the item cannot be saved as started before a create.
	 */
	private function write( Job $job, JobItem $item, SyncContext $context ): void {
		$source      = $context->source()->adapter( $item->type );
		$destination = $context->destination()->adapter( $item->type );

		if ( $source instanceof SelectedFields && $destination instanceof SelectedFields && isset( $item->plan['selected_fields'] ) ) {
			$this->write_selected( $job, $item, $context, $source, $destination );
			return;
		}

		$source_key          = (string) $item->plan_string( 'source_key' );
		$planned_source      = $item->plan_string( 'source_fingerprint' );
		$planned_destination = $item->plan_string( 'destination_fingerprint' );
		$destination_key     = $this->destination_key( $item, $context );
		if ( \StageBridge\Files\BusyFiles::is_placed( $item ) ) {
			// A visit may have written in it since: that is a change after this job.
			$this->commit_write( $job, $item, $context, $source, $destination_key ?? $source_key, null );
			return;
		}
		PostCaches::read_again( $destination, $destination_key );
		PostCaches::read_again( $source, $source_key );
		self::mend( $item, $destination, $destination_key );
		if ( ItemStatus::APPLYING === $item->status ) {
			// Whatever the repair read is asked again too.
			PostCaches::read_again( $destination, $destination_key );
		}
		// One read gives the fingerprint checked here and the payload kept as the recovery copy.
		$destination_read = null === $destination_key ? null : self::read( $destination, $destination_key );
		$current          = null === $destination_key ? null : ( null === $destination_read ? $destination->fingerprint( $destination_key ) : $destination_read['fingerprint'] );

		// A retry, or a destination that already matches: nothing left to write.
		$target = Action::MERGE === $item->action || isset( $item->result['target_fingerprint'] ) ? $this->result_string( $item, 'target_fingerprint' ) : $planned_source;
		// An earlier attempt of this item stopped part way: what it half wrote is its own, so it starts over from what was there before it.
		// Its whole write under a free address is no half one (TakenAddress).
		$own = null === $destination_key || TakenAddress::parked( $item, $current ) ? null : $this->own_unfinished( $item, $source, $destination, $destination_key );
		if ( null !== $own ) {
			$current          = $own['fingerprint'];
			$destination_read = null === $current ? null : $own;
		}
		if ( HeldPlaces::has( $destination ) && null !== $current && $current !== $planned_destination && ( $current !== $target || ! isset( $item->result['recovery_ref'] ) ) ) {
			// Only a place another item of this job took from it is gone: read as reviewed, so the copy below holds the place too.
			$whole = HeldPlaces::whole( $this->jobs, $job->id, $item->type, $item->uuid, $destination, $destination_read['payload'] ?? $destination->export( (string) $destination_key ), $planned_destination );
			if ( null !== $whole ) {
				$destination_read = $whole;
				$current          = $whole['fingerprint'];
			}
		}
		if ( null === $own && null !== $destination_key && null !== $current && $current === $target ) {
			if ( ItemStatus::APPLYING === $item->status && ! $destination instanceof SelectedFields
				&& ( $destination instanceof Contracts\WaitedFor ? $destination->links_what_waited() : $destination instanceof Contracts\FindsOwnCreation ) ) {
				// An earlier attempt may have died after its write, before it linked what waited for this resource, such as a
				// category for its picture: written again as it is, which does only that (as Rollback does).
				$destination->apply( $item->uuid, $destination_key, $destination_read['payload'] ?? $destination->export( $destination_key ), TakenAddress::operation( $item, false ) );
			}
			$this->commit_write( $job, $item, $context, $source, $destination_key, null );
			return;
		}
		if ( null === $destination_key && Action::CREATE === $item->action ) {
			// A file create has no key on the destination, so nothing above read its path (D1).
			$found = $this->file_at_create( $job, $item, $source, $destination );
			if ( null !== $found && $found['fingerprint'] !== $target ) {
				// Put there after the check by someone else: never written over, nothing copied or removed.
				unset( $item->result[ CheckpointEntry::ALREADY_SAME ] );
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, $found['fingerprint'] );
				return;
			}
			$started = ItemStatus::APPLYING === $item->status && $destination instanceof \StageBridge\Files\FileAdapter;
			if ( null !== $found && ( ! $started || ! $destination->moved_here( $found['path'], $item->result[ self::OWN_MOVE ] ?? null ) ) ) {
				// Already the reviewed content, put there by something else: StageBridge writes nothing, so Undo leaves it
				// (CheckpointEntry::of()). A started item goes on below as its own only when the file there is the very
				// copy it moved into place (FileAdapter::before_move()). A request that died before that move, or a large
				// copy paused part way, finds someone else's file: what its copy left next to it is removed.
				if ( $started ) {
					try {
						$destination->discard_transfer( $found['path'], $item->operation_id );
					} catch ( \RuntimeException $e ) {
						unset( $e ); // A hidden partial file left behind decides nothing: the person's file is what counts.
					}
				}
				unset( $item->result[ self::OWN_MOVE ] );
				$item->result[ CheckpointEntry::ALREADY_SAME ] = true;
				$this->commit_write( $job, $item, $context, $source, $found['key'], null );
				return;
			}
			if ( null === $found ) {
				// Gone again since the plan marked it already the same: StageBridge writes it below, so it is its own.
				unset( $item->result[ CheckpointEntry::ALREADY_SAME ] );
			}
		}

		// This item's own write, under a free address until the one it needs was given up (TakenAddress).
		$parked = TakenAddress::parked( $item, $current );
		if ( TakenAddress::gone( $item, $current ) ) {
			// Removed by a person while it waited: never made again behind their back.
			$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, null );
			return;
		}
		if ( null === $own && ! $parked && $current !== $planned_destination && ! $this->changed_by_itself( $destination, $destination_key, $item, $job ) ) {
			if ( ! $this->link_moved( $job, $item, $context, $destination, $destination_key, $destination_read ) ) {
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, $current );
				return;
			}
			// Only its link moved, by another member's write or removal: written as reviewed. Undo puts back its own
			// fields and keeps the link the group then gives it (LinkOnlyChange::linked_as()).
			$item->result['link_moved'] = true;
		}
		if ( $parked && Action::MERGE === $item->action ) {
			// Merged again from what was there before this item's first write, which gave it the free address.
			$kept = $this->recovery->load( (string) $this->result_string( $item, 'recovery_ref' ) )['payload'];
			unset( $kept[ self::RECOVERY_MATERIAL ] );
			$destination_read = array(
				'payload'     => $kept,
				'fingerprint' => $current,
			);
		}
		$planned_removed = $item->plan_string( 'removed_state' );
		if ( null === $own && null === $current && null !== $destination_key && null !== $planned_removed ) {
			// Reviewed while in the destination's trash: restored, changed and trashed again since, it is no longer
			// what the person chose to write over (R1-3). Deleted for good since, it is created as new. Only what
			// keeps it removed is compared: a write of this job may move a reference it holds.
			$removed_now = KeptRemoved::state_at( $destination, $destination_key );
			if ( null !== $removed_now && $removed_now !== $planned_removed ) {
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_removed, $removed_now );
				return;
			}
		}

		// One read gives the fingerprint checked here and the payload copied.
		$source_read = self::read( $source, $source_key );
		$source_now  = null === $source_read ? $source->fingerprint( $source_key ) : $source_read['fingerprint'];
		if ( $source_now !== $planned_source ) {
			$placed = null === $destination_key && Action::CREATE === $item->action ? $this->switched_file( $job, $item, $source, $destination ) : null;
			if ( null !== $placed ) {
				// The switch of its folder put it there before the source changed: noted, so Undo removes it with the rest.
				$this->commit_write( $job, $item, $context, $source, $placed, null );
				return;
			}
			$this->late_conflict( $item, ConflictType::SOURCE_CHANGED_AFTER_REVIEW, $planned_source, $source_now );
			return;
		}
		$create_for = null;
		if ( null === $destination_key && Action::CREATE === $item->action && $destination instanceof Contracts\ReadsCreateTarget ) {
			// Created at a place the payload names, such as an option's name: nothing above read it (D2, as D1 for files).
			$source_read = array(
				'payload'     => $source_read['payload'] ?? $source->export( $source_key ),
				'fingerprint' => $source_now,
			);
			$found       = $destination->create_target( $source_read['payload'] );
			$create_for  = null === $found ? $source_read['payload'] : null;
			if ( null !== $found && $found['fingerprint'] === $target ) {
				if ( ItemStatus::APPLYING !== $item->status || empty( $item->result[ self::CREATE_WRITTEN ] ) ) {
					// Already the reviewed content, put there by something else: written by nobody here, so Undo leaves it.
					// A started item counts it as its own only with the mark its write left: a request that died after the
					// start but before the write did not put it there, and a person may have saved the same value since.
					// One that died between its write and the mark leaves its own value behind on Undo, never a person's.
					$item->result[ CheckpointEntry::ALREADY_SAME ] = true;
					$this->commit_write( $job, $item, $context, $source, $found['key'], null );
					return;
				}
				// An item this job already started wrote it itself: it goes on below as its own, as for files (D1).
			} elseif ( null !== $found && null !== $found['fingerprint'] && $this->changed_by_itself( $destination, $found['key'], $item, $job ) ) {
				// Put there by its plugin by itself, which is no change: written over as reviewed, after a copy of it,
				// so Undo puts the plugin's own value back instead of removing it.
				$destination_key  = $found['key'];
				$destination_read = self::read( $destination, $destination_key );
				$current          = $found['fingerprint'];
			} elseif ( null !== $found ) {
				// Put there after the check by a person, or in a state not read here: never written over, nothing copied or removed.
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, $found['fingerprint'] );
				return;
			}
		}

		// A child (a menu item) is never written where its parent is not: it would be invisible there (ParentFollowers).
		$declaration = ParentFollowers::adapter( $context, $item->type );
		if ( null !== $declaration ) {
			$source_read = array(
				'payload'     => $source_read['payload'] ?? $source->export( $source_key ),
				'fingerprint' => $source_now,
			);
			$parent      = ParentFollowers::parent_in( $declaration, $source_read['payload'] );
			if ( null !== $parent && ! ParentFollowers::present( $context, $declaration->parent_type(), $parent ) ) {
				$item->action                   = Action::SKIP;
				$item->status                   = ItemStatus::SKIPPED;
				$item->plan['reason']           = Reason::PARENT_MISSING;
				$item->plan['follows_parent']   = $parent;
				$item->plan['parent_state']     = ParentFollowers::MISSING;
				$item->plan['held_with_parent'] = true;
				// Ticked and left when the job came to it, unlike one the planner held.
				$item->plan['late'] = true;
				$this->jobs->save_item( $item );
				return;
			}
		}

		foreach ( (array) ( $item->plan[ SettingTargets::ABOVE ] ?? array() ) as $above ) {
			// Live closes this page to visitors only below a new page of this job. Without that one it would be open.
			$above = $this->jobs->find_item( $job->id, (string) $above );
			if ( null !== $above && ! ParentFollowers::present( $context, $above->type, $above->uuid ) ) {
				if ( ItemStatus::APPLYING === $item->status || TakenAddress::waited( $item ) ) {
					// An earlier attempt may have written a part of it: that is told, and Undo offers it (end_cut_off()).
					$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, $current );
					return;
				}
				SettingTargets::hold( $item, SettingTargets::ABOVE );
				$this->jobs->save_item( $item );
				return;
			}
		}

		if ( HeldPlaces::has( $destination ) ) {
			$source_read = array(
				'payload'     => $source_read['payload'] ?? $source->export( $source_key ),
				'fingerprint' => $source_now,
			);
			if ( HeldPlaces::given_since_review( $this->jobs, $job, $item, $destination, $destination_key, $source_read['payload'] ) ) {
				// A person gave a place this item asks for to something else since: theirs stays, and the next check asks.
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, $current );
				return;
			}
		}

		if ( $destination instanceof Contracts\NamesOtherResources ) {
			// The homepage or another setting that names one page never points at one that is not there (SettingTargets).
			$source_read = array(
				'payload'     => $source_read['payload'] ?? $source->export( $source_key ),
				'fingerprint' => $source_now,
			);
			$problem     = SettingTargets::problem( $context, $this->jobs, $job, $item, $source_read['payload'] );
			if ( SettingTargets::MISSING === $problem && SettingTargets::wait( $this->jobs, $item, $destination->lacks( $source_read['payload'] ) ) ) {
				// What it names is written later in this job: it runs again right after that.
				return;
			}
			if ( '' !== $problem ) {
				SettingTargets::hold( $item, $problem );
				$this->jobs->save_item( $item );
				return;
			}
		}

		if ( $destination instanceof Contracts\HoldsLinks && null !== $destination_key && null !== $current ) {
			$source_read      = array(
				'payload'     => $source_read['payload'] ?? $source->export( $source_key ),
				'fingerprint' => $source_now,
			);
			$destination_read = array(
				'payload'     => $destination_read['payload'] ?? $destination->export( $destination_key ),
				'fingerprint' => $current,
			);
			$reviewed         = Action::MERGE === $item->action ? $this->merge( $destination_read['payload'], $source_read['payload'], $item ) : $source_read['payload'];
			$linked           = AbsentLinks::keep( $this->jobs, $job, $source, $source_key, $destination, $destination_key, $reviewed );
			if ( $linked !== $reviewed && Fingerprint::of( $linked ) === $current ) {
				// Only a link differs, and it leads nowhere here: nothing to write, and the next check lists it again.
				SettingTargets::hold( $item, SettingTargets::LINK );
				$this->jobs->save_item( $item );
				return;
			}
		}

		if ( $this->unread_row( $item, $context, $destination, $destination_key, $current ) ) {
			// Still there in a state its adapter does not read: never written over, never duplicated.
			$this->leave_unread( $item, $context );
			return;
		}

		$holder = null;
		$after  = null;
		if ( $destination instanceof Contracts\ChecksAddress ) {
			$source_read = array(
				'payload'     => $source_read['payload'] ?? $source->export( $source_key ),
				'fingerprint' => $source_now,
			);
			$written     = $source_read['payload'];
			$asks        = null === $current || $parked;
			if ( null !== $destination_key && null !== $current && ( ! $parked || Action::MERGE === $item->action ) ) {
				$destination_read = array(
					'payload'     => $destination_read['payload'] ?? $destination->export( $destination_key ),
					'fingerprint' => $current,
				);
				$written          = Action::MERGE === $item->action ? $this->merge( $destination_read['payload'], $written, $item ) : $written;
				$asks             = $asks || TakenAddress::changes( $destination_read['payload'], $written );
			}
			if ( $asks ) {
				// Under the parent it is written with: one put back from the trash may keep its own (AbsentLinks).
				$written = AbsentLinks::keep( $this->jobs, $job, $source, $source_key, $destination, $destination_key, $written );
				$holder  = TakenAddress::holder( $destination, $item, $destination_key, $written );
				$after   = null === $holder ? null : TakenAddress::free_after( $this->jobs, $job, $item, $holder, $context->source() );
				if ( null !== $after && $parked ) {
					TakenAddress::park( $this->jobs, $item, $after, $current );
					return;
				}
				if ( null !== $holder && null === $after && empty( $holder['beside'] ) && ( null === $own || TakenAddress::waited( $item ) ) ) {
					// An earlier attempt that died may have begun to write it under a free address.
					$this->refuse_address( $item, $context, $holder, $parked || null !== $own );
					return;
				}
				// One that an earlier attempt half wrote under its own address is finished as it was begun.
				$holder = null === $after ? null : $holder;
			}
		}

		if ( null === $own ) {
			// What this write is known by should its request die part way, saved with the started state or the copy's reference below.
			// A create keeps the first one: whoever changed the site since then may have changed what an earlier attempt made.
			$creates = null === $destination_key && Action::CREATE === $item->action;
			if ( ! $creates || ItemStatus::APPLYING !== $item->status ) {
				unset( $item->result[ self::OWN_WRITE ] );
				$mark = ( $creates || null !== $destination_key ) && $destination instanceof Contracts\FinishesOwnWrite ? $destination->write_mark( (string) $destination_key, TakenAddress::operation( $item, $parked ) ) : array();
				if ( array() !== $mark ) {
					$item->result[ self::OWN_WRITE ] = $mark;
				}
			}
		}
		$began = ItemStatus::APPLYING === $item->status;
		// Read as never started. Only the store can say it still is: another runner may have started it since.
		$unstarted   = null === $destination_key && Action::CREATE === $item->action && ItemStatus::APPLYING !== $item->status && 0 === (int) $item->attempts;
		$read_status = $item->status;
		$fresh       = false;
		$store       = $this->jobs;
		if ( $unstarted && $store instanceof Contracts\ConfirmsSaves ) {
			$this->start( $item, false );
			// Stored only if the row still has 0 attempts and the status read: then no attempt ran before this one.
			$fresh = $store->start_unstarted( $item, $read_status );
			if ( ! $fresh ) {
				// Started by someone else meanwhile, or not stored: saved as any start, and the create looks for an earlier post.
				$store->save_item( $item );
			}
		} else {
			// With a copy to keep, the started state is saved with the copy's reference, still before anything is written.
			$this->start( $item, null !== $own || null === $destination_key || null === $current );
		}
		if ( null === $destination_key && $this->jobs instanceof Contracts\ConfirmsSaves && ! $fresh && ! $this->jobs->last_save_stored() ) {
			// A create is only written once its item is stored as started, so a retry always knows to look for it.
			throw new \RuntimeException( 'The job item could not be saved as started.' );
		}

		$destination_payload = null;
		if ( $parked ) {
			// Its own write: nothing of the destination's to keep a copy of. Only a merge needs what was there before it.
			$destination_payload = Action::MERGE === $item->action ? $destination_read['payload'] : array();
		} elseif ( null !== $destination_key && null !== $current ) {
			$destination_payload = $destination_read['payload'] ?? $destination->export( $destination_key );
			if ( $current !== $planned_destination && ! isset( $item->result['checkpoint_fingerprint'] ) ) {
				// Written over a state the review did not read (changed by itself, or only its link moved): the copy kept is of
				// this state, so Undo checks the copy against it (CheckpointEntry::checkpoint_fingerprint()).
				$item->result['checkpoint_fingerprint'] = $current;
			}
			// An unfinished write already has its copy, taken before it began.
			if ( null === $own && ! $this->capture( $item, $destination, $destination_key, $destination_payload ) ) {
				return;
			}
		} elseif ( null !== $destination_key && ! isset( $item->result['recovery_ref'] ) ) {
			$removed = KeptRemoved::copy_at( $destination, $destination_key );
			if ( null !== $removed ) {
				// Written onto what the destination keeps in its trash: the copy kept is of it as it is there,
				// so Undo puts back its content and its trash, not only the trash (O20-1, CheckpointEntry::removed()).
				$item->result['checkpoint_fingerprint'] = Fingerprint::of( KeptRemoved::comparable( $removed ) );
				$item->result['removed']                = true;
				if ( ! $this->capture( $item, $destination, $destination_key, $removed ) ) {
					return;
				}
			}
		}

		$payload  = $source_read['payload'] ?? $source->export( $source_key );
		$exported = $payload;
		$target   = (string) $planned_source;
		$without  = GroupFollowers::links_without( $item );
		$relinked = false;
		if ( array() !== $without && $source instanceof LinksGroupMembers ) {
			// Linked through none of the group's members the destination keeps in another group (GroupFollowers),
			// nor through one the destination does not have: a link to it would only wait there.
			$linked = $source->link_without( $source_key, $payload, array_values( array_unique( array_merge( $without, $this->missing_members( $context, $source, $item->type, $source_key ) ) ) ) );
			if ( $linked !== $payload ) {
				$payload                            = $linked;
				$relinked                           = true;
				$target                             = Fingerprint::of( $payload );
				$item->result['target_fingerprint'] = $target;
				$this->jobs->save_item( $item );
			}
		}
		if ( Action::MERGE === $item->action ) {
			$payload                            = $this->merge( (array) $destination_payload, $payload, $item );
			$target                             = Fingerprint::of( $payload );
			$item->result['target_fingerprint'] = $target;
			$this->jobs->save_item( $item );
		}
		$linked       = AbsentLinks::keep( $this->jobs, $job, $source, $source_key, $destination, $destination_key, $payload );
		$absent_links = AbsentLinks::kept( $payload, $linked );
		if ( array() !== $absent_links ) {
			$payload                             = $linked;
			$target                              = Fingerprint::of( $payload );
			$item->result['target_fingerprint']  = $target;
			$item->result[ AbsentLinks::RESULT ] = $absent_links;
			$exported                            = AbsentLinks::for_baseline( $context, $item, $exported, $payload, $absent_links );
			$this->jobs->save_item( $item );
		}
		// Also onto one in the destination's trash: what its adapter keeps of it is there too.
		$kept = null === $destination_key || ( $parked && ! isset( $item->result['kept_links'] ) ) ? null : KeptLinks::prepare( $destination, $destination_key, $payload );
		if ( null !== $kept ) {
			// Written as it is, it would take the resource out of the group it holds together on the destination (KeptLinks).
			$payload                            = $kept['payload'];
			$target                             = Fingerprint::of( $payload );
			$item->result['target_fingerprint'] = $target;
			unset( $kept['payload'] );
			$item->result['kept_links'] = $kept;
			$this->jobs->save_item( $item );
		}
		if ( ResourceAdapter::MERGE_FIELDS === $source->get_merge_strategy() ) {
			$held = $this->held_baseline( $item, $context, $exported, $payload, $relinked, array() !== $absent_links );
			if ( null !== $held ) {
				// Kept before the write, so a retry commits the same baseline.
				$item->result['held_baseline'] = $held;
				$this->jobs->save_item( $item );
			}
		}

		if ( null !== $holder ) {
			if ( null !== $current && isset( $item->result[ self::OWN_WRITE ] ) && $destination instanceof Contracts\FinishesOwnWrite ) {
				$destination->writes_as( (array) $item->result[ self::OWN_WRITE ] + ( $began ? array( 'again' => '1' ) : array() ) );
			}
			$this->write_meanwhile( $job, $item, $context, $destination, $destination_key, $holder, $payload, $after );
			return;
		}

		if ( HeldPlaces::take( $this->jobs, $context, $item, $destination, $destination_key, $payload ) ) {
			$this->jobs->save_item( $item );
		}
		$noted = null === $own && ! $parked && null !== $destination_key && null !== $current ? UnchangedRow::note( $destination, $destination_key ) : new UnchangedRow();
		if ( null === $own && ! $parked && $this->saved_meanwhile( $item, $destination, $destination_key, $current, $create_for ) ) {
			return;
		}

		$key_before = $destination_key;
		$watched    = null === $key_before && Action::CREATE === $item->action && $destination instanceof \StageBridge\Files\FileAdapter;
		if ( $watched ) {
			// Saved before the move, so a retry after a lost request knows the file at the path is the one it moved (D1).
			$jobs = $this->jobs;
			$destination->before_move(
				static function ( array $mark ) use ( $item, $jobs ): void {
					$item->result[ self::OWN_MOVE ] = $mark;
					$jobs->save_item( $item );
				}
			);
		}
		if ( isset( $item->result[ self::OWN_WRITE ] ) && $destination instanceof Contracts\FinishesOwnWrite ) {
			$destination->writes_as( (array) $item->result[ self::OWN_WRITE ] + ( $began ? array( 'again' => '1' ) : array() ) );
		}
		try {
			// Another runner starts an item only with its lease, and this one still has it.
			$fresh = $fresh && $destination instanceof Contracts\KnowsFirstAttempt && $this->leases->surely_held( self::lease_key( $context->pair_id(), $item->uuid ), self::FIRST_ATTEMPT_LEASE );
			if ( $fresh ) {
				// Stored as started above, after no earlier attempt: no resource of this operation can exist yet.
				$destination->first_attempt( $item->operation_id );
			}
			try {
				$destination_key = $noted->run(
					static function () use ( $destination, $item, $destination_key, $payload, $parked ): string {
						return $destination->apply( $item->uuid, $destination_key, $payload, TakenAddress::operation( $item, $parked ) );
					}
				);
			} finally {
				if ( $fresh ) {
					// Only that one call: a pause continued in this request is a later attempt.
					$destination->first_attempt( '' );
				}
			}
		} catch ( IncompleteWork $e ) {
			throw $e;
		} catch ( SavedMeanwhile $e ) {
			$this->refused_by_save( $item, $destination, (string) $destination_key, $e );
			return;
		} catch ( \Exception $e ) {
			if ( null === $current || ( $parked && null === $planned_destination ) ) {
				$this->keep_created_before_failure( $job, $item, $context, $destination, false, $e instanceof ChangedWhileStopped );
			}
			if ( null === $current ) {
				if ( $e instanceof AlreadyThere ) {
					// Someone else's, and nothing was written: not begun, so neither a second run nor Undo takes it as this item's.
					$item->attempts = max( 0, $item->attempts - 1 );
				} else {
					$this->mark_created_before_failure( $item, $destination, $payload, $target );
				}
			}
			$this->fail( $item, self::ERROR_APPLY, $e->getMessage(), $e );
			return;
		} finally {
			if ( $watched ) {
				$destination->before_move( null );
			}
		}

		if ( null === $key_before && Action::CREATE === $item->action && $destination instanceof Contracts\ReadsCreateTarget ) {
			// Saved at once, so a retry tells its own create from the same value saved by someone else (D2).
			$item->result[ self::CREATE_WRITTEN ] = true;
			$this->jobs->save_item( $item );
		}
		$this->map_written( $context, $item, $destination_key, null === $current && $key_before !== $destination_key, $destination );
		$item->result['local_key'] = $destination_key;

		$written = $destination->fingerprint( $destination_key );
		if ( $written !== $target ) {
			if ( null === $current || ( $parked && null === $planned_destination ) ) {
				$this->keep_partial_create( $job, $item, $context, $destination, $destination_key, false );
			}
			$this->fail( $item, self::ERROR_VERIFICATION, sprintf( 'Expected %1$s, found %2$s.', $target, (string) $written ) );
			return;
		}

		$this->commit_write( $job, $item, $context, $source, $destination_key, $exported );
	}

	/**
	 * Right before the write: whether a person saved the resource since it was compared. Making the copy for Undo takes
	 * long enough for that, and a write over it would take what no copy holds. The item becomes a conflict then.
	 *
	 * @param JobItem                   $item        Started item.
	 * @param ResourceAdapter           $destination Destination adapter.
	 * @param string|null               $key         Destination local key, null for a create.
	 * @param string|null               $compared    Fingerprint the write was decided on.
	 * @param array<string, mixed>|null $create      Payload of a create whose place was free, null when that was not asked.
	 */
	private function saved_meanwhile( JobItem $item, ResourceAdapter $destination, ?string $key, ?string $compared, ?array $create ): bool {
		if ( null === $key ) {
			$found = null !== $create && $destination instanceof Contracts\ReadsCreateTarget ? $destination->create_target( $create ) : null;
			if ( null === $found ) {
				return false;
			}
			$now = $found['fingerprint'];
		} else {
			PostCaches::read_again( $destination, $key );
			$now = $destination->fingerprint( $key );
			if ( null !== $now && $now !== $compared && HeldPlaces::has( $destination ) ) {
				// As in write(): a place another item of this job took from it is no person's change.
				$whole = HeldPlaces::whole( $this->jobs, $item->job_id, $item->type, $item->uuid, $destination, $destination->export( $key ), $item->plan_string( 'destination_fingerprint' ) );
				$now   = $whole['fingerprint'] ?? $now;
			}
			if ( $now === $compared ) {
				return false;
			}
		}
		$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), $now );
		return true;
	}

	/**
	 * The database refused the write, as a person saved in the last moment. With nothing written yet that is a
	 * conflict like any other. After a part of it the item failed: it says so, and the person's value stays.
	 *
	 * @param JobItem         $item        Started item.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param string          $key         Destination local key.
	 * @param SavedMeanwhile  $refusal     The refusal.
	 */
	private function refused_by_save( JobItem $item, ResourceAdapter $destination, string $key, SavedMeanwhile $refusal ): void {
		PostCaches::read_again( $destination, $key );
		if ( $refusal->part_written() ) {
			$this->fail( $item, self::ERROR_VERIFICATION, $refusal->getMessage(), $refusal );
			return;
		}
		$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), $destination->fingerprint( $key ) );
	}

	/**
	 * The same as saved_meanwhile() for the chosen fields of a resource. A field nobody chose is not written.
	 *
	 * @param JobItem               $item        Started item.
	 * @param SelectedFields        $destination Destination adapter.
	 * @param string|null           $key         Destination local key, null for a create.
	 * @param string|null           $compared    Fingerprint the write was decided on.
	 * @param array<string, string> $hashes      Fingerprints of the fields then.
	 * @param string[]              $fields      Chosen fields.
	 * @param array<string, mixed>  $payload     Everything the source holds.
	 */
	private function fields_saved_meanwhile( JobItem $item, SelectedFields $destination, ?string $key, ?string $compared, array $hashes, array $fields, array $payload ): bool {
		if ( null === $key || null === $compared ) {
			return $this->saved_meanwhile( $item, $destination, $key, $compared, null === $key && 1 >= $item->attempts ? $payload : null );
		}
		PostCaches::read_again( $destination, $key );
		if ( FieldSelection::values( $destination->field_fingerprints( $key ), $fields ) === FieldSelection::values( $hashes, $fields ) ) {
			return false;
		}
		$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), $destination->fingerprint( $key ) );
		return true;
	}

	/**
	 * Before an item is tried again: do what its earlier attempt did not come to beside the resource itself
	 * (MendsStoppedWrite). Also for an item that then ends in a question or has nothing left to write.
	 *
	 * @param JobItem         $item      Item.
	 * @param ResourceAdapter $adapter   Destination adapter.
	 * @param string|null     $local_key Destination local key, null for none.
	 */
	public static function mend( JobItem $item, ResourceAdapter $adapter, ?string $local_key ): void {
		if ( ItemStatus::APPLYING === $item->status && null !== $local_key && $adapter instanceof Contracts\MendsStoppedWrite ) {
			$adapter->mend_write( $local_key, array_map( 'strval', (array) ( $item->result[ self::OWN_WRITE ] ?? array() ) ) );
		}
	}

	/**
	 * What the destination held before an earlier attempt of this item that died part way through its write, or null
	 * when there was none, or when what is there now may be anybody else's (FinishesOwnWrite). The fingerprint is
	 * null for a resource the destination kept in its trash.
	 *
	 * @param JobItem         $item            Item.
	 * @param ResourceAdapter $source          Source adapter.
	 * @param ResourceAdapter $destination     Destination adapter.
	 * @param string          $destination_key Destination local key.
	 * @return array{payload: array<string, mixed>, fingerprint: string|null}|null
	 */
	private function own_unfinished( JobItem $item, ResourceAdapter $source, ResourceAdapter $destination, string $destination_key ): ?array {
		$mark = $item->result[ self::OWN_WRITE ] ?? null;
		$copy = $this->result_string( $item, 'recovery_ref' );
		if ( ItemStatus::APPLYING !== $item->status || ! is_array( $mark ) || null === $copy || ! $destination instanceof Contracts\FinishesOwnWrite ) {
			return null;
		}
		try {
			$kept = $this->recovery->load( $copy );
		} catch ( CorruptRecoveryCopy $e ) {
			// Nothing to go back to: left as it is, for a person to decide.
			return null;
		}
		$before  = KeptRemoved::comparable( $kept['payload'] );
		$removed = ! empty( $item->result['removed'] );
		unset( $before[ self::RECOVERY_MATERIAL ] );
		$fingerprint = Fingerprint::of( $before );
		if ( $kept['uuid'] !== $item->uuid || ( $this->result_string( $item, 'checkpoint_fingerprint' ) ?? $item->plan_string( 'destination_fingerprint' ) ) !== $fingerprint ) {
			return null;
		}
		$source_key = (string) $item->plan_string( 'source_key' );
		$read       = self::read( $source, $source_key );
		if ( ( null === $read ? $source->fingerprint( $source_key ) : $read['fingerprint'] ) !== $item->plan_string( 'source_fingerprint' ) ) {
			// Changed on the source since: what the earlier attempt wrote is no longer known.
			return null;
		}
		$target = $read['payload'] ?? $source->export( $source_key );
		if ( Action::MERGE === $item->action ) {
			$target = $this->merge( $before, $target, $item );
		}
		if ( TakenAddress::waited( $item ) && ( $mark['operation'] ?? '' ) !== $item->operation_id ) {
			// Died in the write that gives it its own address: all else was written before (TakenAddress).
			return null;
		}
		$planned = $this->result_string( $item, 'target_fingerprint' );
		if ( null !== $planned && Fingerprint::of( $target ) !== $planned ) {
			// Written with another link than the source's (GroupFollowers, KeptLinks), which half written groups do not tell.
			return null;
		}
		$target = TakenAddress::meanwhile( $item, $target );
		if ( ! $destination->left_by_own_write( $destination_key, $before, $target, array_map( 'strval', $mark ) ) ) {
			return null;
		}
		return array(
			'payload'     => $before,
			'fingerprint' => $removed ? null : $fingerprint,
		);
	}

	/**
	 * Payload and fingerprint from one read, when the adapter offers it
	 * (ExportsWithFingerprint); both null when the resource is not here.
	 * Null when the adapter does not offer it, and the caller reads
	 * fingerprint() and export() as before.
	 *
	 * @param ResourceAdapter $adapter   Adapter.
	 * @param string          $local_key Local key.
	 * @return array{payload: array<string, mixed>|null, fingerprint: string|null}|null
	 */
	private static function read( ResourceAdapter $adapter, string $local_key ): ?array {
		if ( ! $adapter instanceof ExportsWithFingerprint || ! $adapter->exports_with_fingerprint() ) {
			return null;
		}
		return $adapter->export_with_fingerprint( $local_key ) ?? array(
			'payload'     => null,
			'fingerprint' => null,
		);
	}

	/**
	 * What a file create finds at its path on the destination now, or null when nothing is there or the rule does not apply.
	 *
	 * The review saw no file there, so the create has no destination key and nothing else reads the path before the
	 * write: a file uploaded there since, or put there by an outside updater, would be replaced with no recovery copy,
	 * and Undo would then remove it (D1). Left out, as before: other types, and a file of a plugin or theme folder this
	 * job switched as a whole, which the switch put there itself (PackageChanges), unless the package plan left it out
	 * of the build as already the same or someone changed it since.
	 *
	 * @param Job             $job         Job.
	 * @param JobItem         $item        Create item.
	 * @param ResourceAdapter $source      Source adapter.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @return array{path: string, key: string, fingerprint: string}|null
	 * @throws IncompleteWork When hashing a large file needs another request.
	 */
	private function file_at_create( Job $job, JobItem $item, ResourceAdapter $source, ResourceAdapter $destination ): ?array {
		// The files of an update installed on staging come from its package (IncomingFileAdapter).
		$files = $source instanceof \StageBridge\Files\FileAdapter || $source instanceof \StageBridge\Files\IncomingFileAdapter;
		if ( ! $files || ! $destination instanceof \StageBridge\Files\FileAdapter ) {
			return null;
		}
		$path = $source->path_of( (string) $item->plan_string( 'source_key' ) );
		if ( null === $path ) {
			return null;
		}
		$found = $destination->fingerprint_at( $path );
		if ( self::placed_by_switch( $job, $item, $path, $found ) ) {
			return null;
		}
		return null === $found ? null : array(
			'path'        => $path,
			'key'         => \StageBridge\Files\FileAdapter::key_for( $path ),
			'fingerprint' => $found,
		);
	}

	/**
	 * Key of a new file the switch of its plugin or theme folder already put on the destination, null when it did not.
	 *
	 * @param Job             $job         Job.
	 * @param JobItem         $item        Create item.
	 * @param ResourceAdapter $source      Source adapter.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @throws IncompleteWork When hashing a large file needs another request.
	 */
	private function switched_file( Job $job, JobItem $item, ResourceAdapter $source, ResourceAdapter $destination ): ?string {
		if ( ! $source instanceof \StageBridge\Files\FileAdapter || ! $destination instanceof \StageBridge\Files\FileAdapter ) {
			return null;
		}
		$path = $source->path_of( (string) $item->plan_string( 'source_key' ) );
		return null !== $path && self::placed_by_switch( $job, $item, $path, $destination->fingerprint_at( $path ) ) ? \StageBridge\Files\FileAdapter::key_for( $path ) : null;
	}

	/**
	 * Whether a file found at the path of a create is the reviewed one, put there by this job's switch of its whole folder.
	 *
	 * @param Job         $job   Job.
	 * @param JobItem     $item  Create item.
	 * @param string      $path  Path.
	 * @param string|null $found Fingerprint found there.
	 */
	private static function placed_by_switch( Job $job, JobItem $item, string $path, ?string $found ): bool {
		$switched = $job->metrics['switched_packages'] ?? array();
		return null !== $found && $found === $item->plan_string( 'source_fingerprint' ) && is_array( $switched ) && in_array( \StageBridge\Files\Packages::of( $path ), $switched, true ) && empty( $item->result[ CheckpointEntry::ALREADY_SAME ] );
	}

	/**
	 * Whether the destination changed after the review only because its
	 * plugin changed the resource by itself. Then the reviewed write goes
	 * ahead; a person's change still stops it (docs/internal-changes.md).
	 * Only adapters that can tell (TellsPersonChanges) are asked.
	 *
	 * @param ResourceAdapter $destination     Destination adapter.
	 * @param string|null     $destination_key Destination local key.
	 * @param JobItem         $item            Item.
	 * @param Job             $job             Job.
	 */
	private function changed_by_itself( ResourceAdapter $destination, ?string $destination_key, JobItem $item, Job $job ): bool {
		if ( ! $destination instanceof TellsPersonChanges ) {
			return false;
		}
		$key = $destination_key ?? $item->plan_string( 'source_key' );
		// Also when a person saved it before the check: with a lasting object cache the check can have read an older
		// value, so the review never showed what is there now.
		return null !== $key && ! $destination->person_changed( $key, (int) $job->created_at ) && ! $destination->left_by_person( $key );
	}

	/**
	 * Whether what the destination stores is still what the check noted, however it reads now: another item of the
	 * job, such as a field group, can make it read differently (ReadsAsStored).
	 *
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param string|null     $key         Destination local key.
	 * @param JobItem         $item        Item.
	 */
	private static function as_stored( ResourceAdapter $destination, ?string $key, JobItem $item ): bool {
		$stored = $item->plan_string( 'destination_stored' );
		return null !== $stored && null !== $key && $destination instanceof Contracts\ReadsAsStored && $destination->stored_state( $key ) === $stored;
	}

	/**
	 * Note the state a recovery copy is taken of where the resource reads differently now than the check read it
	 * (as_stored()): Undo checks the copy against it (CheckpointEntry::checkpoint_fingerprint()).
	 *
	 * @param JobItem $item    Item about to be removed.
	 * @param string  $current Fingerprint now.
	 */
	private static function copied_as_read( JobItem $item, string $current ): void {
		if ( $current !== $item->plan_string( 'destination_fingerprint' ) && ! isset( $item->result['checkpoint_fingerprint'] ) ) {
			$item->result['checkpoint_fingerprint'] = $current;
		}
	}

	/**
	 * Whether the destination changed after the review only in the link to its group, which another
	 * member's write or removal moves (LinkOnlyChange): every other field is as the review read it, and
	 * its group has the same members, but for one this job created. Then the reviewed write goes ahead.
	 *
	 * @param Job                                                                      $job             Job.
	 * @param JobItem                                                                  $item            Item.
	 * @param SyncContext                                                              $context         Sites.
	 * @param ResourceAdapter                                                          $destination     Destination adapter.
	 * @param string|null                                                              $destination_key Destination local key.
	 * @param array{payload: array<string, mixed>|null, fingerprint: string|null}|null $read What read() gave for it, null when not read that way.
	 */
	private function link_moved( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $destination, ?string $destination_key, ?array $read ): bool {
		$recorded = $item->plan_string( 'destination_unlinked' );
		if ( null === $recorded || null === $destination_key ) {
			return false;
		}
		$now = null === $read ? LinkOnlyChange::of_resource( $destination, $destination_key ) : ( null === $read['payload'] ? null : LinkOnlyChange::of_payload( $destination, $read['payload'] ) );
		if ( ! LinkOnlyChange::only_link( $recorded, $now ) ) {
			return false;
		}
		// A person who relinked it into another group changed it; a member this job removed or wrote itself did not (LinkOnlyChange::same_members()).
		$identities = $context->destination()->identities();
		$type       = $item->type;
		return LinkOnlyChange::same_members(
			$item->plan['destination_members'] ?? null,
			LinkOnlyChange::members( $destination, $destination_key ),
			LinkOnlyChange::moved_by_job(
				$this->jobs,
				$job->id,
				$type,
				$destination_key,
				static function ( string $key ) use ( $identities, $type ): ?string {
					return $identities->uuid_for( $type, $key );
				}
			)
		);
	}

	/**
	 * Group members the destination does not have, by UUID (LinksGroupMembers): a written link never names one.
	 *
	 * @param SyncContext       $context    Sites.
	 * @param LinksGroupMembers $source     Source adapter.
	 * @param string            $type       Resource type.
	 * @param string            $source_key Source local key.
	 * @return list<string>
	 */
	private function missing_members( SyncContext $context, LinksGroupMembers $source, string $type, string $source_key ): array {
		$destination = $context->destination()->adapter( $type );
		$missing     = array();
		foreach ( $source->group_members( $source_key ) as $uuid ) {
			if ( ! Uuid::is_valid( $uuid ) ) {
				// Named by a local ID on the source: never a link a payload carries.
				continue;
			}
			$key = $context->destination()->identities()->local_key_for( $uuid );
			if ( null === $key || null === $destination->fingerprint( $key ) ) {
				$missing[] = $uuid;
			}
		}
		return $missing;
	}

	/**
	 * The baseline a write commits when a site holds field values in place of the baseline's
	 * (BaselineEntry::HELD_PREFIX), or null for the usual one (the source state):
	 *
	 * - a link written without members the destination keeps elsewhere is held by the destination,
	 *   while the baseline records the source's link;
	 * - a value the destination held stays held while this write left it there (a merge of other fields);
	 * - a value the source holds stays held, and the baseline records what the destination holds now,
	 *   which has the baseline's values in their place.
	 *
	 * @param JobItem              $item     Item.
	 * @param SyncContext          $context  Sites.
	 * @param array<string, mixed> $exported The source's payload.
	 * @param array<string, mixed> $written  The payload written.
	 * @param bool                 $relinked Whether the link was written without some members.
	 * @param bool                 $kept_links Whether the destination kept links of its own, which $exported then says (AbsentLinks).
	 * @return array{fingerprint: string, fields: array<string, string>}|null
	 */
	private function held_baseline( JobItem $item, SyncContext $context, array $exported, array $written, bool $relinked, bool $kept_links = false ): ?array {
		$planned     = (array) ( $item->plan['held_fields'] ?? array() );
		$source      = $context->source()->name();
		$destination = $context->destination()->name();
		$from        = Fingerprint::fields( $exported );
		$to          = Fingerprint::fields( $written );
		$copied      = Action::MERGE === $item->action ? array_map( 'strval', (array) ( $item->plan['merge_fields'] ?? array() ) ) : array_keys( $from + $to );
		$fingerprint = $kept_links ? Fingerprint::of( $exported ) : (string) $item->plan_string( 'source_fingerprint' );
		$fields      = $from;
		$keep        = array();
		if ( isset( $planned[ $source ] ) && is_array( $planned[ $source ] ) ) {
			$fingerprint = Fingerprint::of( $written );
			$fields      = $to;
			foreach ( $planned[ $source ] as $field => $hash ) {
				if ( ( $from[ $field ] ?? '' ) === (string) $hash ) {
					$keep[ BaselineEntry::held_key( $source, (string) $field ) ] = (string) $hash;
				}
			}
		}
		foreach ( (array) ( $planned[ $destination ] ?? array() ) as $field => $hash ) {
			if ( ! in_array( (string) $field, $copied, true ) && ( $to[ $field ] ?? '' ) === (string) $hash ) {
				$keep[ BaselineEntry::held_key( $destination, (string) $field ) ] = (string) $hash;
			}
		}
		if ( $relinked ) {
			foreach ( array_keys( $from + $to ) as $field ) {
				if ( ( $from[ $field ] ?? null ) !== ( $to[ $field ] ?? null ) ) {
					$keep[ BaselineEntry::held_key( $destination, (string) $field ) ] = $to[ $field ] ?? '';
				}
			}
		}
		if ( array() === $keep && ! $kept_links ) {
			return null;
		}
		return array(
			'fingerprint' => $fingerprint,
			'fields'      => $fields + $keep,
		);
	}

	/**
	 * Commit a verified write. The baseline becomes the source state.
	 *
	 * The baseline always records the source, even after a merge, so a field
	 * the destination changed still reads as a destination change next time.
	 *
	 * @param Job                       $job             Job.
	 * @param JobItem                   $item            Item.
	 * @param SyncContext               $context         Context.
	 * @param ResourceAdapter           $source          Source adapter.
	 * @param string                    $destination_key Destination local key.
	 * @param array<string, mixed>|null $written         Payload written, null when the write happened earlier.
	 */
	private function commit_write( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $source, string $destination_key, ?array $written ): void {
		$source_key = (string) $item->plan_string( 'source_key' );
		$fields     = array();
		if ( ResourceAdapter::MERGE_FIELDS === $source->get_merge_strategy() ) {
			$fields = ( null !== $written && Action::MERGE !== $item->action )
				? Fingerprint::fields( $written )
				: $source->field_fingerprints( $source_key );
		}

		$fingerprint = (string) $item->plan_string( 'source_fingerprint' );
		$held        = $item->result['held_baseline'] ?? null;
		if ( is_array( $held ) && is_string( $held['fingerprint'] ?? null ) && is_array( $held['fields'] ?? null ) ) {
			// A site holds a value StageBridge left there in place of the baseline's (held_baseline()).
			$fingerprint = $held['fingerprint'];
			$fields      = array_map( 'strval', $held['fields'] );
		}
		$kept = $item->result['kept_links'] ?? null;
		if ( is_array( $kept ) ) {
			// The destination keeps its group: the link it reads there is held in place of the source's (KeptLinks).
			$fields = KeptLinks::hold( $fields, $context->destination()->name(), $kept );
		}

		$this->remember_previous( $job, $item, $context, $source );
		$context->destination()->identities()->map( $item->uuid, $item->type, $destination_key );
		$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, $fingerprint, $fields, $job->id ) );
		if ( is_array( $kept ) ) {
			KeptLinks::hold_others( $context, $context->destination()->adapter( $item->type ), $kept );
		} else {
			KeptLinks::release( $context, $context->destination()->adapter( $item->type ), $destination_key );
		}

		HeldPlaces::settle( $context, $item, $context->destination()->adapter( $item->type ) );

		$members = LinkOnlyChange::members( $context->destination()->adapter( $item->type ), $destination_key );
		if ( null !== $members ) {
			// The group as deployed: Undo takes only a link moved within the same members as no person's change (LinkOnlyChange).
			$item->result['deployed_members'] = $members;
		}
		$item->result['local_key'] = $destination_key;
		$this->finish( $item );
	}

	/**
	 * Fill in what waits on the destination for a resource it has (Planner::waited()). The resource itself is left as it
	 * is, so no copy is made and no baseline moves: what is finished here still reads as it did.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function fill_waiting( JobItem $item, SyncContext $context ): void {
		$destination = $context->destination()->adapter( $item->type );
		$key         = $this->destination_key( $item, $context );
		PostCaches::read_again( $destination, $key );
		if ( null === $key || null === $destination->fingerprint( $key ) || ! $destination instanceof Contracts\MatchesNewResources ) {
			$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), null );
			return;
		}
		$this->start( $item );
		$destination->fill_waiting( $item->uuid, $key );
		if ( isset( $destination->waited_identities()[ $item->uuid ] ) ) {
			$this->fail( $item, self::ERROR_APPLY, __( 'Something on the other site still waits for this one and could not be linked to it. Open the pages, headers and menus that should show it there and choose it again.', 'stagebridge' ), null, true );
			return;
		}
		$item->result['local_key'] = $key;
		$this->finish( $item );
	}

	/**
	 * Do what an item asks for.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function work( Job $job, JobItem $item, SyncContext $context ): void {
		if ( Reason::LINK_WAITS === $item->plan_string( 'reason' ) ) {
			$this->fill_waiting( $item, $context );
			return;
		}
		switch ( $item->action ) {
			case Action::CREATE:
			case Action::UPDATE:
			case Action::MERGE:
				$this->write( $job, $item, $context );
				break;
			case Action::DELETE:
				// What this job removed before still counts as there for what named it: nobody changed that.
				RemovedInJob::during(
					$this->jobs,
					$job->id,
					$context->destination()->identities(),
					function () use ( $job, $item, $context ): void {
						$this->delete( $job, $item, $context );
					}
				);
				break;
			case Action::ADOPT:
			case Action::TOMBSTONE:
				$this->record( $job, $item, $context );
				break;
			default:
				$this->fail( $item, self::ERROR_UNSUPPORTED_ACTION, $item->action );
		}
	}

	/**
	 * A create threw: record what it had already inserted, found by the identity the adapter
	 * mapped or by the adapter's own creation marker for this operation. Never deleted.
	 *
	 * @param Job             $job         Job.
	 * @param JobItem         $item        Item whose create threw.
	 * @param SyncContext     $context     Context.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param bool            $selected    Whether it was written as selected fields.
	 * @param bool            $changed     Whether a person changed it since. It is then known, and has no baseline:
	 *                                     the next comparison asks which of the two to keep, and never completes it
	 *                                     over their change.
	 */
	private function keep_created_before_failure( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $destination, bool $selected, bool $changed = false ): void {
		try {
			// Only an object that carries this operation's creation marker is the half made copy. A mapped key
			// proves nothing: after a full restore it may be a person's own page (see map_written()).
			$key = $context->destination()->identities()->local_key_for( $item->uuid );
			if ( null !== $key && ( null === $destination->fingerprint( $key ) || ! self::created_here( $destination, $item, $key ) ) ) {
				$key = null;
			}
			if ( null === $key && $destination instanceof Contracts\FindsOwnCreation ) {
				$key = $destination->created_by_operation( $item->uuid, $item->operation_id );
			}
			if ( null !== $key && $changed ) {
				$this->map_written( $context, $item, $key, true, $destination );
				$item->result['local_key'] = $key;
			} elseif ( null !== $key ) {
				$this->keep_partial_create( $job, $item, $context, $destination, $key, $selected );
			}
		} catch ( \Exception $e ) {
			// The item fails either way; recording the half made copy is a best effort.
			return;
		}
	}

	/**
	 * A create at a place its payload names threw: when the place holds the reviewed value now, this item wrote it,
	 * because it was not there right before (ReadsCreateTarget). Marked, so a second run counts it as its own.
	 *
	 * @param JobItem              $item        Item whose create threw.
	 * @param ResourceAdapter      $destination Destination adapter.
	 * @param array<string, mixed> $payload     Payload written.
	 * @param string               $target      Fingerprint it was to have.
	 */
	private function mark_created_before_failure( JobItem $item, ResourceAdapter $destination, array $payload, string $target ): void {
		if ( Action::CREATE !== $item->action || ! $destination instanceof Contracts\ReadsCreateTarget ) {
			return;
		}
		try {
			$found = $destination->create_target( $payload );
		} catch ( \Exception $e ) {
			return;
		}
		if ( null !== $found && $found['fingerprint'] === $target ) {
			$item->result[ self::CREATE_WRITTEN ] = true;
		}
	}

	/**
	 * Whether everything in one payload is in another too, with the same value.
	 *
	 * @param array<mixed> $part  Payload that may be a part.
	 * @param array<mixed> $whole Whole payload.
	 */
	private static function is_part( array $part, array $whole ): bool {
		foreach ( $part as $name => $value ) {
			$wanted = $whole[ $name ] ?? null;
			if ( is_array( $value ) && is_array( $wanted ) ? ! self::is_part( $value, $wanted ) : $value !== $wanted ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Record a resource this item created but could not verify, so it is never an unknown copy.
	 *
	 * Browser test 2026-11-17, issue 4: a product written by a pull did not verify and stayed
	 * on live unrecorded, and every later review called it "created on both sites". It did
	 * not exist before this item wrote it, so it is proven to be StageBridge's own. It is not
	 * removed (products cannot be removed by StageBridge, and the deletion rules ask for a
	 * reviewed deletion). Instead its identity stays mapped and a baseline records it exactly
	 * as written: the next comparison sees staging changed and this copy unchanged, and
	 * offers an ordinary update that completes it. A person who edits the copy first gets
	 * the usual both-changed conflict, and nothing is ever deleted automatically.
	 *
	 * @param Job             $job         Job.
	 * @param JobItem         $item        Item that failed after creating the resource.
	 * @param SyncContext     $context     Context.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param string          $key         Local key of the half made resource.
	 * @param bool            $selected    Whether it was written as selected fields.
	 */
	private function keep_partial_create( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $destination, string $key, bool $selected ): void {
		$written = $destination->fingerprint( $key );
		if ( null === $written ) {
			return;
		}
		$fields = array();
		if ( $selected && $destination instanceof SelectedFields ) {
			$fields = $destination->field_fingerprints( $key );
			ksort( $fields, SORT_STRING );
		} elseif ( ResourceAdapter::MERGE_FIELDS === $destination->get_merge_strategy() ) {
			$fields = Fingerprint::fields( $destination->export( $key ) );
		}
		// It did not exist before this item wrote it, so an older mapping of its local key is stale.
		$this->map_written( $context, $item, $key, true, $destination );
		$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, $written, $fields, $job->id ) );
		$item->result['local_key']            = $key;
		$item->result['partial_create']       = true;
		$item->result['deployed_fingerprint'] = $written;
		if ( $selected ) {
			// What arrived is a field like any other from now on. Only the rest counts as still to bring (HALF_MADE).
			$arrived                              = array_keys( array_intersect_assoc( $fields, (array) ( $item->plan['source_fields'] ?? array() ) ) );
			$item->result['baseline_field_times'] = array_fill_keys( $arrived, (int) $job->created_at ) + array( '*' => 0 );
		}
	}

	/**
	 * Confirmed deletion (section 13.1 and 16.5).
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 * @throws IncompleteWork When looking for what uses a picture goes on in the next request.
	 */
	private function delete( Job $job, JobItem $item, SyncContext $context ): void {
		if ( isset( $item->plan['follows_owner'] ) ) {
			$this->follow_owner( $job, $item, $context );
			return;
		}
		$destination         = $context->destination()->adapter( $item->type );
		$destination_key     = $this->destination_key( $item, $context );
		$planned_destination = $item->plan_string( 'destination_fingerprint' );
		PostCaches::read_again( $destination, $destination_key );
		if ( ItemStatus::APPLYING === $item->status && null !== $destination_key && $destination instanceof Contracts\FinishesOwnWrite ) {
			// An earlier attempt may have died inside the removal.
			$destination->mend_removal( $destination_key );
		}
		self::mend( $item, $destination, $destination_key );
		// Its recovery copy is saved together with the start, so an item that has both died in or after the removal, or
		// just before it. What looked like a rest before the removal began says nothing now: it is compared like any other.
		// Looked at before the fingerprint: it reads the resource again, and the copy below must be of what was compared.
		$looks_rest = null !== $destination_key && $destination instanceof Contracts\ResumesRemoval && $destination->rest_of_removal( $destination_key );
		$rest       = $looks_rest && ItemStatus::APPLYING === $item->status
			&& isset( $item->result['recovery_ref'] ) && ! empty( $item->result[ self::WHOLE_BEFORE ] );
		$half       = self::half_removed( $item, $destination, $destination_key, $this->recovery );
		$rest       = $rest || $half;

		if ( ItemStatus::APPLYING === $item->status || $destination instanceof Contracts\ResumesRemoval ) {
			// Whatever the repair and the look above read or dropped from the cache is asked again too.
			PostCaches::read_again( $destination, $destination_key );
		}

		// One read for the comparison and the copy, so the copy is always of what was compared.
		$read    = null === $destination_key ? null : self::read( $destination, $destination_key );
		$current = null === $destination_key ? null : ( null === $read ? $destination->fingerprint( $destination_key ) : $read['fingerprint'] );

		if ( HeldPlaces::has( $destination ) && null !== $current && $current !== $planned_destination ) {
			// As in write(): a place this job gave to another item is no person's change, and the copy keeps it.
			$whole = HeldPlaces::whole( $this->jobs, $job->id, $item->type, $item->uuid, $destination, $read['payload'] ?? $destination->export( (string) $destination_key ), $planned_destination );
			if ( null !== $whole ) {
				$read    = $whole;
				$current = $whole['fingerprint'];
			}
		}

		if ( $rest && null !== $current ) {
			// No new copy: the one taken before the removal is whole, what is left now is not.
			if ( ! $this->take_away( $item, $destination, (string) $destination_key, $half ) ) {
				return;
			}
		} elseif ( null !== $current ) {
			if ( $this->changed_since_review( $item, $destination, (string) $destination_key, $current ) ) {
				return;
			}

			$comments = RowTogether::new_comments( $destination, $item, (string) $destination_key );
			if ( null !== $comments ) {
				// A visitor commented after the review, or an older comment was approved since: the person decided on the post without that comment,
				// which this removal would take with it once the trash is emptied (Daniel, 2026-12-21).
				$type = empty( $item->plan['forced'] ) ? ConflictType::DELETE_VS_MODIFY : ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
				$this->late_conflict( $item, $type, $planned_destination, $current );
				$item->plan['visitor_comments'] = $comments['count'];
				$item->plan['newest_comment']   = $comments['newest'];
				$this->jobs->save_item( $item );
				return;
			}

			if ( $this->source_reappeared( $item, $context ) ) {
				return;
			}

			$unchanged = static function ( ResourceAdapter $adapter, string $key, JobItem $noted ): bool {
				return self::as_stored( $adapter, $key, $noted );
			};
			if ( RowTogether::row_stays( $this->jobs, $job, $context, $item, (string) $destination_key, $unchanged ) ) {
				// The page stays, so its design does too.
				$this->keep_with_owner( $item );
				return;
			}

			if ( ItemStatus::APPLYING !== $item->status && isset( SettingTargets::named( $context )[ $item->type . ':' . $destination_key ] ) ) {
				// The settings of this job ran before. One that still names the page keeps it: the trash would clear the setting.
				SettingTargets::hold( $item, SettingTargets::IN_USE );
				$this->jobs->save_item( $item );
				return;
			}

			try {
				if ( ItemStatus::APPLYING !== $item->status && $this->file_used( $job, $item, $context, (string) $destination_key ) ) {
					// A picture on the destination needs the file.
					SettingTargets::hold( $item, SettingTargets::IN_USE );
					$this->jobs->save_item( $item );
					return;
				}
				$in_use = ItemStatus::APPLYING === $item->status ? null : $this->picture_used( $job, $item, $context, (string) $destination_key );
			} catch ( IncompleteWork $e ) {
				throw $e;
			} catch ( \RuntimeException $e ) {
				$this->fail( $item, self::ERROR_REMOVE, $e->getMessage(), $e );
				return;
			}
			if ( $in_use ) {
				// Something only the destination has shows it, as a category that is still used there stays.
				SettingTargets::hold( $item, SettingTargets::IN_USE );
				$this->jobs->save_item( $item );
				return;
			}
			if ( null !== $in_use ) {
				// The search can take seconds: compared once more, with what is there now.
				if ( $destination instanceof Contracts\KnowsPictureUse ) {
					$destination->forget_picture( (string) $destination_key );
				}
				// A read the database refuses stops the item here, it never counts as a picture that is gone.
				PostCaches::read_again( $destination, $destination_key );
				$read    = self::read( $destination, (string) $destination_key );
				$current = null === $read ? $destination->fingerprint( (string) $destination_key ) : $read['fingerprint'];
				if ( null === $current ) {
					// Someone else removed it meanwhile.
					$this->commit_tombstone( $job, $item, $context, true );
					return;
				}
				if ( $this->changed_since_review( $item, $destination, (string) $destination_key, $current ) ) {
					return;
				}
			}

			if ( ! $this->prepare_followers( $job, $item, $context ) ) {
				return;
			}

			// Saved with the copy's reference below, before the resource is removed.
			$this->start( $item, false );
			if ( $destination instanceof Contracts\ResumesRemoval ) {
				$item->result[ self::WHOLE_BEFORE ] = ! $looks_rest;
			}

			HeldPlaces::take( $this->jobs, $context, $item, $destination, $destination_key, array() );
			self::copied_as_read( $item, $current );
			if ( ! $this->capture( $item, $destination, (string) $destination_key, $read['payload'] ?? $destination->export( (string) $destination_key ) ) ) {
				return;
			}

			// Right before the page goes: what is on it can have been saved since it was looked at.
			if ( $this->follower_changed( $job, $item, $context ) ) {
				return;
			}
			if ( RowTogether::changed_on( $this->jobs, $job, $context, $item, (string) $destination_key, $unchanged ) ) {
				$this->late_conflict( $item, ConflictType::DELETE_VS_MODIFY, $planned_destination, $planned_destination );
				return;
			}

			if ( ! $this->take_away( $item, $destination, (string) $destination_key ) ) {
				return;
			}
		}

		// Absent now, either removed above, by an earlier attempt, or by someone else.
		$this->commit_tombstone( $job, $item, $context, true );
	}

	/**
	 * Whether a resource about to be removed is not as it was reviewed any more. It becomes a conflict then: only a
	 * person can confirm deleting a modified resource, and only the version they reviewed.
	 *
	 * @param JobItem         $item        Item.
	 * @param ResourceAdapter $destination Adapter of the destination.
	 * @param string          $key         Local key.
	 * @param string          $current     Its fingerprint now.
	 */
	private function changed_since_review( JobItem $item, ResourceAdapter $destination, string $key, string $current ): bool {
		$planned = $item->plan_string( 'destination_fingerprint' );
		if ( $current === $planned || self::as_stored( $destination, $key, $item ) ) {
			return false;
		}
		$type = empty( $item->plan['forced'] ) ? ConflictType::DELETE_VS_MODIFY : ConflictType::DESTINATION_CHANGED_AFTER_REVIEW;
		$this->late_conflict( $item, $type, $planned, $current );
		return true;
	}

	/**
	 * Whether a picture on the destination needs the file that is about to be removed (PictureFiles).
	 *
	 * The files removed next are asked about together and the answers kept for the rest of the request: while a file is
	 * there, WordPress gives a new upload another name.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item about to be removed.
	 * @param SyncContext $context Context.
	 * @param string      $key     Local key on the destination.
	 * @throws \RuntimeException When a media library cannot be read.
	 */
	private function file_used( Job $job, JobItem $item, SyncContext $context, string $key ): bool {
		$path = FileAdapter::TYPE === $item->type ? PictureFiles::upload_path( $context->destination(), $key ) : '';
		if ( '' === $path ) {
			return false;
		}
		if ( ! isset( $this->files_asked[ $path ] ) ) {
			$paths = array( $path );
			foreach ( $this->jobs->items( $job->id, array( ItemStatus::PENDING ), self::FILES_ASKED, array( $item->type ) ) as $next ) {
				if ( Action::DELETE === $next->action ) {
					$paths[] = PictureFiles::upload_path( $context->destination(), (string) $next->plan_string( 'destination_key' ) );
				}
			}
			$paths = array_values( array_unique( array_filter( $paths ) ) );

			$this->files_asked = array_merge( $this->files_asked, array_fill_keys( $paths, false ), PictureFiles::used( $context, $paths ) );
		}
		return $this->files_asked[ $path ];
	}


	/**
	 * Whether the destination still uses the picture, or the file in its uploads folder, that is about to be removed.
	 * Null when that is no question for this item.
	 *
	 * Asked after everything the job writes and after the posts it removes. One search through the site answers for
	 * the next ones too. It is kept with the job, which is saved at the end of every request, and what changed on
	 * the site since is looked at before each removal.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item about to be removed.
	 * @param SyncContext $context Context.
	 * @param string      $key     Local key on the destination.
	 * @throws IncompleteWork When the search goes on in the next request. RuntimeException when the site cannot be read.
	 * @phpstan-throws IncompleteWork|\RuntimeException
	 */
	private function picture_used( Job $job, JobItem $item, SyncContext $context, string $key ): ?bool {
		$file    = FileAdapter::TYPE === $item->type;
		$library = References::TYPE_ATTACHMENT;
		if ( ( ! $file && $library !== $item->type ) || ! in_array( $library, $context->destination()->adapters()->types(), true ) ) {
			return null;
		}
		$adapter = $context->destination()->adapter( $library );
		if ( ! $adapter instanceof Contracts\KnowsPictureUse ) {
			return null;
		}
		if ( $file ) {
			$path = PictureFiles::upload_path( $context->destination(), $key );
			if ( '' === $path || ! empty( $item->plan['generated'] ) || ! empty( $item->plan['self_changed'] ) ) {
				return null;
			}
			$row = $item->plan_string( 'media_of' );
			$row = null === $row ? null : $this->jobs->find_item( $job->id, $row );
			if ( null !== $row && $library === $row->type ) {
				// The files of a picture go or stay with its Media Library item, which came first.
				return ! ( Action::DELETE === $row->action && ItemStatus::COMMITTED === $row->status );
			}
			$key = $path;
		}
		$state = (array) ( $job->metrics[ self::PICTURE_SEARCH ] ?? array() );
		if ( ( $state['type'] ?? '' ) !== $item->type || ! in_array( $key, (array) $state['keys'], true ) ) {
			$state = array();
		}
		if ( ! empty( $state['done'] ) ) {
			// Null when it is too old: then a new one begins.
			$state = $adapter->refresh_picture_use( $state ) ?? array();
		}
		while ( empty( $state['done'] ) ) {
			$keys          = array() === $state ? $this->pictures_next( $job, $item, $context, $key ) : array();
			$state         = $adapter->search_picture_use( $keys, $file, $state, $this->spent );
			$state['type'] = $item->type;

			$job->metrics[ self::PICTURE_SEARCH ] = $state;
			if ( empty( $state['done'] ) ) {
				throw new IncompleteWork( 'comparing', array( 'done' => (int) $state['steps'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Progress data, never rendered as HTML.
			}
			// It can be too old by now too, when the tab was closed in between.
			$state = $adapter->refresh_picture_use( $state ) ?? array();
		}
		$job->metrics[ self::PICTURE_SEARCH ] = $state;
		// How far the search got says nothing about what comes next.
		unset( $item->result['progress'] );
		return $adapter->picture_in_use( $state, $key );
	}

	/**
	 * The picture or file about to be removed with the ones removed next.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item about to be removed.
	 * @param SyncContext $context Context.
	 * @param string      $key     Its local key, or the portable path of a file.
	 * @return list<string>
	 */
	private function pictures_next( Job $job, JobItem $item, SyncContext $context, string $key ): array {
		$keys = array( $key );
		foreach ( $this->jobs->items( $job->id, array( ItemStatus::PENDING ), self::PICTURES_ASKED, array( $item->type ) ) as $next ) {
			if ( Action::DELETE === $next->action ) {
				$other  = (string) $next->plan_string( 'destination_key' );
				$keys[] = FileAdapter::TYPE === $item->type ? PictureFiles::upload_path( $context->destination(), $other ) : $other;
			}
		}
		return array_values( array_unique( array_filter( $keys ) ) );
	}

	/**
	 * Whether an earlier attempt of this item died inside the removal, with some fields of the resource gone. Its first
	 * copy is the whole one.
	 *
	 * @param JobItem         $item     Item.
	 * @param ResourceAdapter $adapter  Adapter of the resource.
	 * @param string|null     $key      Local key.
	 * @param RecoveryStore   $recovery Recovery copies.
	 */
	public static function half_removed( JobItem $item, ResourceAdapter $adapter, ?string $key, RecoveryStore $recovery ): bool {
		$copy = $item->result['recovery_ref'] ?? null;
		if ( ItemStatus::APPLYING !== $item->status || null === $key || ! is_string( $copy ) || ! $adapter instanceof Contracts\KnowsHalfRemoved ) {
			return false;
		}
		try {
			$kept = $recovery->load( $copy );
		} catch ( CorruptRecoveryCopy $e ) {
			return false;
		}
		$payload = $kept['payload'];
		$fields  = $payload[ self::RECOVERY_MATERIAL ][ self::UNKNOWN_FIELDS ] ?? null;
		unset( $payload[ self::RECOVERY_MATERIAL ] );
		return $kept['uuid'] === $item->uuid && $adapter->half_removed( $key, $payload, is_array( $fields ) ? array_values( $fields ) : null );
	}

	/**
	 * Give a resource back what an earlier attempt of its removal took away, from its first copy: something uses it by
	 * now, so it stays.
	 *
	 * @param JobItem         $item        Item.
	 * @param ResourceAdapter $destination Adapter of the destination.
	 * @param string          $key         Local key.
	 * @return bool Whether it is as its copy again.
	 */
	private function whole_again( JobItem $item, ResourceAdapter $destination, string $key ): bool {
		try {
			$payload = $this->recovery->load( (string) $this->result_string( $item, 'recovery_ref' ) )['payload'];
			$fields  = $payload[ self::RECOVERY_MATERIAL ][ self::UNKNOWN_FIELDS ] ?? array();
			unset( $payload[ self::RECOVERY_MATERIAL ] );
			if ( $destination instanceof Contracts\KeepsUnknownFields && array() !== $fields ) {
				$destination->restore_unknown_fields( $key, array_values( (array) $fields ) );
			}
			PostCaches::read_again( $destination, $key );
			if ( self::half_removed( $item, $destination, $key, $this->recovery ) ) {
				// Also a field that its payload names.
				$destination->apply( $item->uuid, $key, $payload, $item->operation_id );
				PostCaches::read_again( $destination, $key );
			}
			return ! self::half_removed( $item, $destination, $key, $this->recovery );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Remove a resource whose recovery copy is saved, and check that it is gone.
	 *
	 * @param JobItem         $item        Item.
	 * @param ResourceAdapter $destination Adapter of the destination.
	 * @param string          $key         Local key.
	 * @param bool            $half        Whether an earlier attempt took some of its fields away (half_removed()).
	 * @return bool False when the item failed.
	 */
	private function take_away( JobItem $item, ResourceAdapter $destination, string $key, bool $half = false ): bool {
		try {
			$destination->remove( $key, $item->operation_id );
		} catch ( Contracts\StillUsed $e ) {
			// First it gets its fields back, whichever attempt this is.
			if ( ( $half && ! $this->whole_again( $item, $destination, $key ) ) || $item->attempts > 1 || FailedReads::any() ) {
				// An earlier attempt may have begun to remove it, or "used" may only be a read without an answer: it failed,
				// so what changed stays known (FailedReads::settle()).
				$this->fail( $item, self::ERROR_REMOVE, $e->getMessage(), $e );
				return false;
			}
			// Refused before anything changed, for what only this site has: left as it is, like a picture that is still used.
			if ( ! $this->committed_elsewhere( $item ) ) {
				SettingTargets::hold( $item, $e->use_state(), $e->use_names() );
				$this->jobs->save_item( $item );
			}
			return false;
		} catch ( \Exception $e ) {
			$this->fail( $item, self::ERROR_REMOVE, $e->getMessage(), $e );
			return false;
		}

		// Which member left its group by this job (LinkOnlyChange::moved_by_job()).
		$item->result['removed_key'] = $key;

		$left = $destination->fingerprint( $key );
		// A setting keeps the parts each site keeps for itself (ComparesEmptyAlike): what is left is its empty value, which is no value.
		if ( null !== $left && ! ( $destination instanceof ComparesEmptyAlike && in_array( $left, $destination->empty_fingerprints_of( $key ), true ) ) ) {
			$this->fail( $item, self::ERROR_ABSENCE, 'The resource is still present after removal.' );
			return false;
		}
		return true;
	}

	/**
	 * Before an owner is removed, check and keep a recovery copy of each overlay that follows it.
	 *
	 * An overlay changed since the review stops the owner's removal, whatever
	 * became of its own item: both become conflicts, or the owner alone when
	 * the overlay's item has ended, and nothing is removed. Otherwise each following
	 * overlay gets its own recovery copy now, while it is still readable, so
	 * undo can bring it back even when the trashed owner is later deleted for
	 * good with its metadata. So does one the person left out: it goes with its
	 * owner all the same, and it is left out again when the owner stays.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Owner item about to be removed.
	 * @param SyncContext $context Context.
	 * @return bool False when the owner's removal must not go ahead.
	 * @throws IncompleteWork When an overlay adapter needs another request for its copy.
	 */
	private function prepare_followers( Job $job, JobItem $item, SyncContext $context ): bool {
		foreach ( $this->followers( $job, $item ) as $follower ) {
			$adapter = $context->destination()->adapter( $follower->type );
			$key     = $this->destination_key( $follower, $context );
			$current = null === $key ? null : $adapter->fingerprint( $key );
			if ( $this->follower_holds( $item, $follower, $adapter, $key, $current ) ) {
				return false;
			}
			if ( ! self::waits_for_removal( $follower ) ) {
				if ( null === $current || ! OwnerFollowers::left_out( $follower ) ) {
					continue;
				}
				// The person left it out, but it leaves the site with its owner: it gets a copy and is recorded after the owner.
				OwnerFollowers::take_along( $follower );
			}
			if ( null !== $current && ! isset( $follower->result['recovery_ref'] ) ) {
				self::copied_as_read( $follower, $current );
			}
			if ( null !== $key && null !== $current && ! isset( $follower->result['recovery_ref'] ) && ! $this->capture( $follower, $adapter, $key, $adapter->export( $key ) ) ) {
				$this->fail( $item, self::ERROR_RECOVERY_CAPTURE, 'A recovery copy of settings attached to this resource could not be made.' );
				return false;
			}
		}
		return true;
	}

	/**
	 * Leave what is kept on a page as it is, because the page stays or did not come. What the person left out is left
	 * out again.
	 *
	 * @param JobItem $item Item.
	 */
	private function keep_with_owner( JobItem $item ): void {
		if ( ! OwnerFollowers::leave_out_again( $item ) ) {
			$item->action         = Action::SKIP;
			$item->status         = ItemStatus::SKIPPED;
			$item->plan['reason'] = 'owner_kept';
		}
		$this->jobs->save_item( $item );
	}

	/**
	 * The overlays that go with this owner. One that ended before, left out or passed over, goes with it all the same,
	 * so it is compared too.
	 *
	 * @param Job     $job  Job.
	 * @param JobItem $item Owner item about to be removed.
	 * @return list<JobItem>
	 */
	private function followers( Job $job, JobItem $item ): array {
		$followers = array();
		foreach ( array_map( 'strval', (array) ( $item->plan['overlay_followers'] ?? array() ) ) as $uuid ) {
			$follower = $this->jobs->find_item( $job->id, $uuid );
			if ( null !== $follower && ItemStatus::COMMITTED !== $follower->status ) {
				$followers[] = $follower;
			}
		}
		return $followers;
	}

	/**
	 * Whether an overlay's own removal is still to run. One that ended before was left out or passed over.
	 *
	 * @param JobItem $follower Item of the overlay.
	 */
	private static function waits_for_removal( JobItem $follower ): bool {
		return Action::DELETE === $follower->action && in_array( $follower->status, ItemStatus::RUNNABLE, true );
	}

	/**
	 * Compare each overlay once more, right before its owner is removed.
	 *
	 * The copies of a page and of what is on it take a moment, and a person can save the SEO fields in it. Read from the
	 * database again: another request saved it, so this one's cache does not know. The copies just made stay with the
	 * two conflicts, which change nothing.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Owner item about to be removed.
	 * @param SyncContext $context Context.
	 * @return bool True when the owner's removal must not go ahead.
	 */
	private function follower_changed( Job $job, JobItem $item, SyncContext $context ): bool {
		foreach ( $this->followers( $job, $item ) as $follower ) {
			$adapter = $context->destination()->adapter( $follower->type );
			$key     = $this->destination_key( $follower, $context );
			PostCaches::read_again( $adapter, $key );
			if ( $this->follower_holds( $item, $follower, $adapter, $key, null === $key ? null : $adapter->fingerprint( $key ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an overlay is not as it was reviewed any more. Its owner becomes a conflict then, and so does its own item
	 * unless that has ended or the person had left it out.
	 *
	 * @param JobItem         $item     Owner item about to be removed.
	 * @param JobItem         $follower Item of the overlay.
	 * @param ResourceAdapter $adapter  Adapter of the overlay on the destination.
	 * @param string|null     $key      Its local key.
	 * @param string|null     $current  Its fingerprint now.
	 */
	private function follower_holds( JobItem $item, JobItem $follower, ResourceAdapter $adapter, ?string $key, ?string $current ): bool {
		$planned = $follower->plan_string( 'destination_fingerprint' );
		if ( $current === $planned || ( null !== $current && null !== $key && self::as_stored( $adapter, $key, $follower ) ) ) {
			return false;
		}
		if ( OwnerFollowers::leave_out_again( $follower ) ) {
			$this->jobs->save_item( $follower );
		} elseif ( self::waits_for_removal( $follower ) ) {
			$this->late_conflict( $follower, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned, $current );
		}
		$this->late_conflict( $item, ConflictType::DELETE_VS_MODIFY, $item->plan_string( 'destination_fingerprint' ), $item->plan_string( 'destination_fingerprint' ) );
		return true;
	}

	/**
	 * An overlay removal planned with its owner's removal (OverlayAdapter).
	 *
	 * It writes nothing. Once the owner's removal committed in this job, the
	 * overlay is gone with it (WordPress keeps its data with the trashed
	 * owner, so undoing the owner brings it back) and only its tombstone is
	 * recorded. Whenever the owner was not removed (unticked, deferred,
	 * blocked, a conflict or failed) the overlay is left untouched.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Overlay item, after its owner's item.
	 * @param SyncContext $context Context.
	 */
	private function follow_owner( Job $job, JobItem $item, SyncContext $context ): void {
		$owner = $this->jobs->find_item( $job->id, (string) $item->plan['follows_owner'] );
		if ( null === $owner || ItemStatus::COMMITTED !== $owner->status || Action::DELETE !== $owner->action ) {
			$this->keep_with_owner( $item );
			return;
		}

		$destination_key = $this->destination_key( $item, $context );
		if ( null !== $destination_key && null !== $context->destination()->adapter( $item->type )->fingerprint( $destination_key ) ) {
			$this->fail( $item, self::ERROR_ABSENCE, 'The overlay is still present after its owner was removed.' );
			return;
		}
		$this->commit_tombstone( $job, $item, $context, true );
	}

	/**
	 * Baseline only actions: adopt the source state, or record a tombstone.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function record( Job $job, JobItem $item, SyncContext $context ): void {
		if ( isset( $item->plan['adopts_with_owner'] ) ) {
			// The empty overlay of an owner new in this job is recorded only once that owner was created.
			$owner = $this->jobs->find_item( $job->id, (string) $item->plan['adopts_with_owner'] );
			if ( null !== $owner && ( ItemStatus::COMMITTED !== $owner->status || Action::CREATE !== $owner->action ) ) {
				$this->keep_with_owner( $item );
				return;
			}
		}
		$destination         = $context->destination()->adapter( $item->type );
		$destination_key     = $this->destination_key( $item, $context );
		$planned_destination = $item->plan_string( 'destination_fingerprint' );
		PostCaches::read_again( $destination, $destination_key );
		PostCaches::read_again( $context->source()->adapter( $item->type ), $item->plan_string( 'source_key' ) );
		$current = null === $destination_key ? null : $destination->fingerprint( $destination_key );
		if ( null !== $current && $current !== $planned_destination && HeldPlaces::has( $destination ) ) {
			$whole   = HeldPlaces::whole( $this->jobs, $job->id, $item->type, $item->uuid, $destination, $destination->export( (string) $destination_key ), $planned_destination );
			$current = $whole['fingerprint'] ?? $current;
		}

		// Keeping the destination accepts its current value, but never a deletion after review.
		// The baseline still records the reviewed source.
		$keep_destination = Action::ADOPT === $item->action
			&& in_array( $item->plan_string( 'resolution' ), array( Resolution::KEEP_DESTINATION, Resolution::PRESERVE_DESTINATION ), true );
		// Hidden items, and records both sites already agreed on at the check (Planner::is_no_op()), only teach the baseline.
		// A hidden item was never shown, so what happens to it is not something the person is told about.
		$hidden        = ! empty( $item->plan['baseline_only'] );
		$baseline_only = $hidden || ! empty( $item->plan['no_op'] );
		if ( $baseline_only && Action::TOMBSTONE === $item->action ) {
			// A tombstone deletes nothing: whatever the destination holds now stays, as destination only.
			if ( $this->source_back( $item, $context ) ) {
				$this->leave_baseline( $item, ! $hidden );
				return;
			}
			$this->commit_tombstone( $job, $item, $context, null === $current );
			return;
		}

		$source         = $context->source()->adapter( $item->type );
		$planned_source = $item->plan_string( 'source_fingerprint' );
		$source_now     = null;
		$still_alike    = false;
		if ( $baseline_only && Action::ADOPT === $item->action && '' === $item->conflict_type && null !== $current ) {
			// Still a no-op: both sites hold the same thing now, even if a plugin touched it since the check. Nothing
			// changed that the check did not already say, so the baseline learns what both hold and nobody is told.
			$source_now  = $source->fingerprint( (string) $item->plan_string( 'source_key' ) );
			$still_alike = $current === $source_now;
			if ( $still_alike && ResourceAdapter::MERGE_FIELDS === $source->get_merge_strategy() ) {
				// An adapter's record fingerprint may leave a field out: its fields must match as well.
				$still_alike = $source->field_fingerprints( (string) $item->plan_string( 'source_key' ) ) === $destination->field_fingerprints( (string) $destination_key );
			}
			if ( $still_alike ) {
				$planned_source = $source_now;
			}
		}
		if ( ! $still_alike && $baseline_only && $current !== $planned_destination
			&& ( null === $current || Action::ADOPT !== $item->action || ! $this->changed_by_itself( $destination, $destination_key, $item, $job ) ) ) {
			// Hidden from the review, so never a conflict: a person's change, or a deletion, is compared next time.
			// A plugin's own change is accepted below, as for any adoption.
			$this->leave_baseline( $item, ! $hidden );
			return;
		}
		if ( ! $still_alike && $current !== $planned_destination
			&& ( null === $current || ( ! $keep_destination
				&& ( Action::ADOPT !== $item->action || ! $this->changed_by_itself( $destination, $destination_key, $item, $job ) ) ) ) ) {
			$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $planned_destination, $current );
			return;
		}

		if ( Action::TOMBSTONE === $item->action ) {
			if ( $this->source_reappeared( $item, $context ) ) {
				return;
			}
			self::remember_choice( $item );
			$this->commit_tombstone( $job, $item, $context, null === $current );
			return;
		}

		$source_now = $source_now ?? $source->fingerprint( (string) $item->plan_string( 'source_key' ) );
		// A data file both sites go on writing (BusyFiles): what the source wrote since is a change for the next check.
		$busy = $destination instanceof \StageBridge\Files\FileAdapter && null !== $destination_key && null !== $source_now && \StageBridge\Files\BusyFiles::is_kept( $item, $destination->path_of( $destination_key ) );
		if ( $source_now !== $planned_source && ! $busy ) {
			if ( $baseline_only ) {
				$this->leave_baseline( $item, ! $hidden );
				return;
			}
			$this->late_conflict( $item, ConflictType::SOURCE_CHANGED_AFTER_REVIEW, $planned_source, $source_now );
			return;
		}

		// Converged portable fields are insufficient evidence after an interrupted
		// plugin save: essential derived storage must verify before adoption too.
		if ( $destination instanceof SelectedFields && null !== $destination_key ) {
			$requirement = $this->requirements->item( $context, $item );
			if ( null !== $requirement ) {
				PluginRequirements::block( $item, $requirement );
				$this->jobs->save_item( $item );
				return;
			}
			$payload = $destination->export( $destination_key );
			if ( ! $destination->verify_fields( $destination_key, $payload, array_keys( $payload ) ) ) {
				$this->fail( $item, self::ERROR_VERIFICATION, __( 'The plugin data could not be verified. Retry this item before continuing.', 'stagebridge' ) );
				return;
			}
		}

		$fields   = ResourceAdapter::MERGE_FIELDS === $source->get_merge_strategy()
			? $source->field_fingerprints( (string) $item->plan_string( 'source_key' ) )
			: array();
		$previous = $context->baseline()->get( $item->uuid );
		if ( array() !== $fields && null !== $previous && ! $previous->is_tombstoned() && $source instanceof SelectedFields ) {
			$ours   = $fields;
			$theirs = null === $destination_key ? array() : $destination->field_fingerprints( $destination_key );
			$fields = $this->recorded_fields( $job, $item, $previous, $ours, $theirs );
			self::keep_half_made( $job, $item, $fields, $ours, $theirs, self::resolved_fields( $item ) );
		}
		if ( self::remember_choice( $item ) ) {
			$this->remember_previous( $job, $item, $context, $source );
		}
		$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, (string) $planned_source, $fields, $job->id ) );
		$this->finish( $item );
	}

	/**
	 * Mark a Keep choice as one its undo can reopen, before its baseline changes.
	 *
	 * The plan holds the previous baseline fingerprint, state and job; field merged types
	 * also keep the previous field fingerprints (remember_previous). Jobs committed before
	 * this mark existed have no undo for their choices.
	 *
	 * @param JobItem $item Item about to commit.
	 * @return bool Whether it is a Keep choice.
	 */
	private static function remember_choice( JobItem $item ): bool {
		if ( '' === $item->conflict_type || ! in_array( $item->plan_string( 'resolution' ), CheckpointEntry::KEEP_RESOLUTIONS, true ) ) {
			return false;
		}
		$item->result['reopens'] = true;
		return true;
	}

	/**
	 * Fields a person was asked about, and those merged with them.
	 *
	 * @param JobItem $item Item.
	 * @return string[]
	 */
	private static function resolved_fields( JobItem $item ): array {
		return array_map( 'strval', array_merge( (array) ( $item->conflict_data['fields'] ?? array() ), (array) ( $item->plan['merge_fields'] ?? array() ) ) );
	}

	/**
	 * This job takes the place of the one that left the resource half made. While a field of it was neither brought nor
	 * decided on, its result says so, else the next check would take the rest for a plugin's own change.
	 *
	 * @param Job                  $job         Job.
	 * @param JobItem              $item        Item about to commit.
	 * @param array<string,string> $recorded    Field hashes of the new baseline.
	 * @param array<string,string> $source      Field hashes of the source now.
	 * @param array<string,string> $destination Field hashes of the destination now.
	 * @param string[]             $decided     Fields this job brought or a person decided on.
	 */
	private static function keep_half_made( Job $job, JobItem $item, array $recorded, array $source, array $destination, array $decided ): void {
		$way = $item->plan[ self::HALF_MADE ] ?? null;
		if ( null === $way ) {
			return;
		}
		$times = (array) ( $item->result['baseline_field_times'] ?? $item->plan['baseline_field_times'] ?? array() );
		foreach ( $decided as $field ) {
			$times[ $field ] = (int) $job->created_at;
		}
		// What arrived and is still the same on both sites is a field like any other now: a change a plugin makes to it
		// by itself is no change. A field one site changed since stays open, so nobody's change is passed over.
		foreach ( $recorded as $field => $hash ) {
			if ( ! isset( $times[ $field ] ) && ( $source[ $field ] ?? null ) === $hash && ( $destination[ $field ] ?? null ) === $hash ) {
				$times[ $field ] = (int) $job->created_at;
			}
		}
		$whole = FieldSelection::undecided( $way === $job->direction ? $source : $destination, $times );
		if ( array() === array_diff_assoc( $whole, $recorded ) ) {
			return;
		}
		$times['*']                           = $times['*'] ?? 0;
		$item->result['baseline_field_times'] = $times;
		$item->result[ self::HALF_MADE ]      = $way;
	}

	/**
	 * Field hashes an adopted item records, built as write_selected() builds them.
	 *
	 * The previous baseline's fields and the resolved fields take the source's
	 * hashes; a field the baseline lacked is learned only when both sites still
	 * hold the planned equal hash. A field still missing stays missing and keeps
	 * the time it has been missing since.
	 *
	 * @param Job                  $job         Job.
	 * @param JobItem              $item        Item.
	 * @param BaselineEntry        $previous    Active baseline before this job.
	 * @param array<string,string> $source      Current source field hashes.
	 * @param array<string,string> $destination Current destination field hashes.
	 * @return array<string,string>
	 */
	private function recorded_fields( Job $job, JobItem $item, BaselineEntry $previous, array $source, array $destination ): array {
		$resolved = self::resolved_fields( $item );
		$hashes   = array_intersect_key( $source, $previous->fields() + array_fill_keys( $resolved, true ) );
		foreach ( self::still_equal( $item, $source, $destination ) as $field => $hash ) {
			if ( ! isset( $hashes[ $field ] ) ) {
				$hashes[ $field ] = $hash;
			}
		}
		ksort( $hashes, SORT_STRING );
		if ( array() !== array_diff_key( $source + $destination, $hashes ) ) {
			$times = (array) ( $item->plan['baseline_field_times'] ?? array() );
			foreach ( $resolved as $field ) {
				$times[ $field ] = (int) $job->created_at;
			}
			$times['*']                           = $times['*'] ?? 0;
			$item->result['baseline_field_times'] = $times;
		}
		return $hashes;
	}

	/**
	 * Record the tombstone and forget local mappings of resources that are gone.
	 *
	 * @param Job         $job                 Job.
	 * @param JobItem     $item                Item.
	 * @param SyncContext $context             Context.
	 * @param bool        $destination_removed The destination resource is absent.
	 */
	private function commit_tombstone( Job $job, JobItem $item, SyncContext $context, bool $destination_removed ): void {
		foreach ( array( $context->source(), $context->destination() ) as $site ) {
			$adapter = $site->adapter( $item->type );
			if ( ! $adapter instanceof Contracts\KnowsUnregistered ) {
				continue;
			}
			$key = $site->identities()->local_key_for( $item->uuid );
			if ( null !== $key && array() !== $adapter->unregistered( array( $key ) ) ) {
				// Its plugin was switched off since the check: it only reads as absent, so nothing is recorded as deleted.
				if ( ! empty( $item->plan['baseline_only'] ) ) {
					$this->leave_baseline( $item, false );
					return;
				}
				$this->fail( $item, self::ERROR_REMOVE, __( 'This belongs to a plugin that was switched off after the check, so it was left as it is. Switch the plugin on again and check once more.', 'stagebridge' ), null, true );
				return;
			}
		}
		$fingerprint = $item->plan_string( 'baseline_fingerprint' ) ?? $item->plan_string( 'destination_fingerprint' ) ?? '';

		$this->remember_previous( $job, $item, $context, $context->destination()->adapter( $item->type ) );
		$context->baseline()->commit( BaselineEntry::tombstone( $item->uuid, $item->type, $fingerprint, $job->id ) );
		// A resource a site keeps in its trash keeps its identity there: restored, it is the same one again (KeptRemoved).
		if ( ! KeptRemoved::on( $context->source(), $item->type, $item->uuid ) ) {
			$context->source()->identities()->unmap( $item->uuid );
		}
		if ( $destination_removed && ! KeptRemoved::on( $context->destination(), $item->type, $item->uuid ) ) {
			$context->destination()->identities()->unmap( $item->uuid );
		}

		$this->finish( $item );
	}

	/**
	 * Keep the field fingerprints of the baseline this item replaces, so a
	 * rollback can put the baseline back exactly. The plan already holds the
	 * previous fingerprint and state. Only field merged types have fields.
	 *
	 * @param Job             $job     Job.
	 * @param JobItem         $item    Item about to commit.
	 * @param SyncContext     $context Context.
	 * @param ResourceAdapter $adapter Adapter of the type.
	 */
	private function remember_previous( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $adapter ): void {
		if ( ResourceAdapter::MERGE_FIELDS !== $adapter->get_merge_strategy() || array_key_exists( 'previous_fields', $item->result ) ) {
			return;
		}
		$previous = $context->baseline()->get( $item->uuid );
		if ( null !== $previous && $previous->job_id() !== $job->id && ! $previous->is_tombstoned() ) {
			// With the values a site holds in place of the baseline's, so Undo puts them back too.
			$item->result['previous_fields'] = $previous->fields() + array_filter(
				$previous->stored_fields(),
				static function ( $key ): bool {
					return 0 === strpos( (string) $key, BaselineEntry::HELD_PREFIX );
				},
				ARRAY_FILTER_USE_KEY
			);
		}
	}

	/**
	 * A baseline only item (nothing to write, never shown in the review) whose
	 * sites no longer match its plan by a person's change, a deletion or a
	 * source change: skipped, and the baseline left as it was. The next plan compares the new states; nobody is asked about a
	 * row they never saw, and a plugin's own change is never a conflict.
	 *
	 * Only an item the review listed (a record both sites agreed on) is reported as changed after the review.
	 * A hidden one was never shown, so it is left with a reason of its own and nobody is told.
	 *
	 * @param JobItem $item     Item.
	 * @param bool    $reported Whether the item was listed, so its change is told as one that happened meanwhile.
	 */
	private function leave_baseline( JobItem $item, bool $reported ): void {
		$item->status         = ItemStatus::SKIPPED;
		$item->plan['reason'] = $reported ? Reason::CHANGED_AFTER_REVIEW : Reason::BASELINE_KEPT;
		$this->jobs->save_item( $item );
	}

	/**
	 * Whether a resource the plan saw as deleted on the source exists again.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function source_back( JobItem $item, SyncContext $context ): bool {
		$source_key = $context->source()->identities()->local_key_for( $item->uuid ) ?? $item->plan_string( 'source_key' );
		return null !== $source_key && null !== $context->source()->adapter( $item->type )->fingerprint( $source_key );
	}

	/**
	 * Whether a resource the plan saw as deleted on the source is back.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 * @return bool True when the item became a late conflict.
	 */
	private function source_reappeared( JobItem $item, SyncContext $context ): bool {
		$source_key = $context->source()->identities()->local_key_for( $item->uuid );
		$source_now = null === $source_key ? null : $context->source()->adapter( $item->type )->fingerprint( $source_key );

		if ( null === $source_now ) {
			return false;
		}

		$this->late_conflict( $item, ConflictType::SOURCE_CHANGED_AFTER_REVIEW, null, $source_now );
		return true;
	}

	/**
	 * Destination local key: from an earlier attempt, the identity map or the plan.
	 *
	 * A key only the plan remembers is not this item's when the identity map has since given that local
	 * key to another resource (a stale mapping a create just retired): what sits there is not this item's.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function destination_key( JobItem $item, SyncContext $context ): ?string {
		$key = $this->result_string( $item, 'local_key' ) ?? $context->destination()->identities()->local_key_for( $item->uuid );
		if ( null !== $key ) {
			return $key;
		}
		$planned = $item->plan_string( 'destination_key' );
		if ( null !== $planned ) {
			$owner = $context->destination()->identities()->uuid_for( $item->type, $planned );
			if ( null !== $owner && $owner !== $item->uuid ) {
				return null;
			}
		}
		return $planned;
	}

	/**
	 * Whether the key an item would write to still holds the resource in a state its adapter does not read.
	 *
	 * The destination's adapter reads nothing at the key, yet a row with that ID is still in the table whose rows
	 * the type owns (KeyedByRowId): a post in a plugin's own status, a product or a variation in the trash (the
	 * product adapter does not keep the trash), or, after a full restore made on 2.0.0, another object on a reused
	 * ID. Written there, that object would be replaced with no recovery copy and Undo would then remove it, which
	 * lost live's content on 2.0.0 (U1, U2). Created anew beside it, it would be duplicated and left without its
	 * identity (P2 to P6, review of 2026-12-08). So it is not written, and nothing changes on either site, its
	 * identity included: no check of the write path ever removes one.
	 *
	 * Asked at the moment of writing, after every late conflict and every reason to skip, so it never runs for an
	 * item that would not be written. On a real site a product or variation in the trash reaches it, and 2.0.0 wrote
	 * onto it with no recovery copy, so its Undo changed nothing. Only when the trash is as recent as the check, or
	 * the site's record of people's saves has not started, does the late conflict stop it first. Left out, as before:
	 *
	 * - a key the destination's identity map does not map to this item's resource (a key from the plan alone);
	 * - a key from this item's own earlier attempt: its local key, its recovery copy or a paused copy;
	 * - what the destination keeps removed (KeepsRemoved), such as a post in the trash: it is written onto as the
	 *   same resource, after a copy of it as it is there (Daniel, 2026-12-06);
	 * - a type that does not own its rows, such as the Elementor design or the SEO settings of a post: the post's
	 *   row is there whether or not the adapter reads anything of it, and writing there creates it;
	 * - a type whose adapter makes no declaration, and a site whose identity map cannot look (ChecksRowIds);
	 * - a row deleted for good: the resource is created as new.
	 *
	 * @param JobItem         $item        Item.
	 * @param SyncContext     $context     Context.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param string|null     $key         Local key the item would write to.
	 * @param string|null     $current     Fingerprint the destination reads there.
	 * @throws \RuntimeException When the destination's table cannot be read.
	 */
	private function unread_row( JobItem $item, SyncContext $context, ResourceAdapter $destination, ?string $key, ?string $current ): bool {
		if ( null === $key || null !== $current || isset( $item->result['local_key'] ) || isset( $item->result['recovery_ref'] ) || isset( $item->result['progress'] ) || ! IdSpaces::owns_rows( $item->type ) ) {
			return false;
		}
		$space = IdSpaces::space( $item->type );
		$rows  = $context->destination()->identities();
		if ( null === $space || ! $rows instanceof Contracts\ChecksRowIds || $rows->local_key_for( $item->uuid ) !== $key || KeptRemoved::kept_at( $destination, $key ) ) {
			return false;
		}
		return true === $rows->row_exists( $space, $key );
	}

	/**
	 * Refuse a resource whose address (slug) another item keeps on the destination.
	 *
	 * WordPress would save it as "address-2", which never reads back as reviewed, on this job and on every later
	 * one. Two items that swap their addresses are not refused: the first one waits for the second (TakenAddress).
	 *
	 * @param JobItem              $item    Item.
	 * @param SyncContext          $context Context.
	 * @param array<string, mixed> $holder  Holder of the address.
	 * @param bool                 $written Whether it is already there under another address.
	 * @phpstan-param array{uuids: list<string|null>, fields: list<string>, label: string, slug: string, address: string, needs_parent: bool, meanwhile: array<string, mixed>, beside?: bool} $holder
	 */
	private function refuse_address( JobItem $item, SyncContext $context, array $holder, bool $written ): void {
		$this->fail( $item, self::ERROR_APPLY, TakenAddress::message( $holder, $context->destination()->name(), $written ), null, true );
	}

	/**
	 * Save an item that ended. The item at work is saved by end(), together with what it leaves and Undo needs to know.
	 *
	 * @param JobItem $item Item.
	 */
	private function save_ended( JobItem $item ): void {
		if ( $this->ending === $item ) {
			$this->unsaved = true;
		} elseif ( ! TakenAddress::waited( $item ) ) {
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * From here on the item is saved once when it ends. A request that dies before that leaves it started, and it runs
	 * again. Saved twice, one that died in between would be left out of Undo.
	 *
	 * @param JobItem $item Item about to run.
	 */
	private function begin_end( JobItem $item ): void {
		$this->ending  = $item;
		$this->unsaved = false;
	}

	/**
	 * Save the item at work as it ended.
	 *
	 * @param Job                                       $job     Job.
	 * @param JobItem                                   $item    Item that ran.
	 * @param JobItem                                   $before  The item before it ran.
	 * @param SyncContext                               $context Context.
	 * @param array{0: string, 1: array<string, mixed>} $planned Its action and plan before it ran.
	 */
	private function end( Job $job, JobItem $item, JobItem $before, SyncContext $context, array $planned ): void {
		$this->end_waiting( $job, $item, $context, $planned );
		$this->end_cut_off( $job, $item, $before, $context );
		$this->end_part_written( $job, $item, $context );
		$unsaved       = $this->unsaved;
		$this->ending  = null;
		$this->unsaved = false;
		if ( $unsaved ) {
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Something threw while the item ended: what is known of it is saved, and the exception goes on.
	 *
	 * @param JobItem $item Item that ran.
	 */
	private function save_end( JobItem $item ): void {
		$unsaved       = $this->unsaved;
		$this->ending  = null;
		$this->unsaved = false;
		if ( ! $unsaved ) {
			return;
		}
		try {
			$this->jobs->save_item( $item );
		} catch ( \Exception $e ) {
			// The first exception says why. The item stays started and runs again.
			return;
		}
	}

	/**
	 * An earlier attempt died in or right before the write or removal, and by now the item reads as changed: by what that
	 * attempt left, by a person, or both. With something other there than before, it failed instead of only being left:
	 * Undo offers it then (end_part_written()) and asks first.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item that ran.
	 * @param JobItem     $before  The item before it ran.
	 * @param SyncContext $context Context.
	 */
	private function end_cut_off( Job $job, JobItem $item, JobItem $before, SyncContext $context ): void {
		if ( ItemStatus::CONFLICT !== $item->status || ItemStatus::APPLYING !== $before->status || isset( $before->result['progress'] )
			|| isset( $item->plan['follows_owner'] ) || isset( $item->result[ TakenAddress::LEFT ] ) || TakenAddress::waited( $before ) ) {
			return;
		}
		$destination = $context->destination()->adapter( $item->type );
		if ( $destination instanceof \StageBridge\Files\FileAdapter ) {
			return;
		}
		if ( null !== $this->result_string( $before, 'recovery_ref' ) ) {
			$key = $this->destination_key( $item, $context );
			if ( null === $key || ! $this->reads_other_than_before( $item, $destination, $key )['other'] ) {
				return;
			}
		} elseif ( Action::CREATE === $item->action ) {
			$this->keep_created_before_failure( $job, $item, $context, $destination, isset( $item->plan['selected_fields'] ), true );
			if ( null === $this->result_string( $item, 'local_key' ) ) {
				// Nothing of the earlier attempt is there.
				return;
			}
		} else {
			return;
		}
		$item->conflict_type                      = '';
		$item->conflict_data                      = array();
		$item->result[ CheckpointEntry::CUT_OFF ] = true;
		$why                                      = Action::DELETE === $item->action
			? __( 'Its removal was cut off part way and it has changed since, so it was left as it is now. A part of it may be missing. Undo can put back what was there before, or check again.', 'stagebridge' )
			: __( 'This was cut off part way and has changed since, so it was left as it is now. It may hold a part of the new content. Undo can put back what was there before, or check again.', 'stagebridge' );
		$this->fail( $item, self::ERROR_APPLY, $why, null, true );
	}

	/**
	 * Whether the destination holds something other than before the item was written, as its copy knows it.
	 *
	 * @param JobItem         $item        Item with a recovery copy.
	 * @param ResourceAdapter $destination Destination adapter.
	 * @param string          $key         Destination local key.
	 * @return array{other: bool, now: string|null} The second is what is there, null when it is gone or was not read.
	 */
	private function reads_other_than_before( JobItem $item, ResourceAdapter $destination, string $key ): array {
		$fields = $item->result['selected_fields'] ?? null;
		$before = $item->result['checkpoint_fingerprint'] ?? ( null === $fields ? $item->plan_string( 'destination_fingerprint' ) : null );
		try {
			PostCaches::read_again( $destination, $key );
			$now = $destination->fingerprint( $key );
			if ( null !== $now && is_array( $fields ) ) {
				$now = Fingerprint::of( FieldSelection::values( $destination->export( $key ), array_map( 'strval', $fields ) ) );
			} elseif ( null === $now && ! empty( $item->result['removed'] ) ) {
				$now = KeptRemoved::fingerprint_at( $destination, $key );
			}
			if ( null !== $now && $now !== $before && Action::DELETE === $item->action && self::as_stored( $destination, $key, $item ) ) {
				$now = $before;
			}
		} catch ( \Exception $e ) {
			// Unread: offered, as Undo compares it again before it puts anything back.
			$now = null;
		}
		return array(
			'other' => $now !== $before || null === $now,
			'now'   => $now,
		);
	}

	/**
	 * Save a waiting item that ended without its own address, whatever ended it. What it leaves under the free address
	 * is named to the person and recorded as StageBridge's own copy, as this item wrote it: the next check goes on from
	 * there, a person's change since is one of theirs, and Undo lists it (CheckpointEntry::of()). One that was there
	 * before keeps its baseline, so what a person changed in it earlier still reads as their change.
	 *
	 * @param Job                                       $job     Job.
	 * @param JobItem                                   $item    Item that ran.
	 * @param SyncContext                               $context Context.
	 * @param array{0: string, 1: array<string, mixed>} $planned Its action and plan before it ran.
	 */
	private function end_waiting( Job $job, JobItem $item, SyncContext $context, array $planned ): void {
		if ( ! TakenAddress::waited( $item ) || in_array( $item->status, ItemStatus::RUNNABLE, true ) ) {
			return;
		}
		$destination = $context->destination()->adapter( $item->type );
		$key         = $this->destination_key( $item, $context );
		$left        = TakenAddress::left( $item, $destination, $key, $this->before_waiting( $item ) );
		if ( null !== $left ) {
			list( $item->action, $item->plan ) = $planned;
			if ( null === $item->plan_string( 'destination_fingerprint' ) ) {
				$fields = ResourceAdapter::MERGE_FIELDS === $destination->get_merge_strategy() ? $left['fields'] : array();
				$this->map_written( $context, $item, (string) $key, true, $destination );
				$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, $left['written'], $fields, $job->id ) );
				$item->result['partial_create'] = true;
			} else {
				$this->remember_previous( $job, $item, $context, $destination );
				$previous = $context->baseline()->get( $item->uuid );
				if ( null !== $previous && ! $previous->is_tombstoned() ) {
					// The same as before, now by this job: Undo takes back only what the last job that wrote it left.
					$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, $previous->fingerprint(), $previous->stored_fields(), $job->id ) );
				}
			}
			$item->result['local_key']            = $key;
			$item->result['deployed_fingerprint'] = $left['written'];
			TakenAddress::tell( $item, $left, $context->destination()->name(), false );
		}
		TakenAddress::settle( $item );
		$this->jobs->save_item( $item );
	}

	/**
	 * Record on an item that failed whether its resource is no longer as it was before, so Undo offers it: put back
	 * from the copy made before the write, or removed when this item made it (keep_partial_create()). For the first
	 * nothing is recorded in the baseline: the next check asks about it.
	 *
	 * @param Job         $job     Job.
	 * @param JobItem     $item    Item that ran.
	 * @param SyncContext $context Context.
	 */
	private function end_part_written( Job $job, JobItem $item, SyncContext $context ): void {
		$made = Action::CREATE === $item->action && ( ! empty( $item->result['partial_create'] )
			|| ( ! empty( $item->result[ CheckpointEntry::CUT_OFF ] ) && null === $this->result_string( $item, 'recovery_ref' ) ) );
		if ( ItemStatus::FAILED !== $item->status || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true )
			|| isset( $item->plan['follows_owner'] )
			|| ( ! $made && null === $this->result_string( $item, 'recovery_ref' ) ) || isset( $item->result[ TakenAddress::LEFT ] ) ) {
			return;
		}
		$destination = $context->destination()->adapter( $item->type );
		$key         = $this->destination_key( $item, $context );
		if ( null === $key || $destination instanceof \StageBridge\Files\FileAdapter ) {
			// A file is put in place whole, and a plugin's or theme's folder goes back by itself (PackageChanges).
			return;
		}
		$this->unsaved = true;
		if ( $made ) {
			$item->result[ CheckpointEntry::PART_WRITTEN ] = true;
			return;
		}
		$read = $this->reads_other_than_before( $item, $destination, $key );
		if ( ! $read['other'] ) {
			return;
		}
		$this->remember_previous( $job, $item, $context, $destination );
		$item->result[ CheckpointEntry::PART_WRITTEN ] = true;
		if ( null !== $read['now'] ) {
			$item->result[ CheckpointEntry::LEFT_FINGERPRINT ] = $read['now'];
		}
	}

	/**
	 * What a waiting item that stopped at a person's change wrote over, from its recovery copy, or null when nothing was
	 * there or it ended otherwise.
	 *
	 * @param JobItem $item Item.
	 * @return array<string, mixed>|null
	 */
	private function before_waiting( JobItem $item ): ?array {
		$ref = $this->result_string( $item, 'recovery_ref' );
		if ( ItemStatus::CONFLICT !== $item->status || null === $ref || null === $item->plan_string( 'destination_fingerprint' ) ) {
			return null;
		}
		try {
			$kept = $this->recovery->load( $ref )['payload'];
		} catch ( CorruptRecoveryCopy $e ) {
			// Unread: whether the item wrote is still known from park().
			return array();
		}
		unset( $kept[ self::RECOVERY_MATERIAL ] );
		return $kept;
	}

	/**
	 * Write a resource under a free address and run its item again once the one it needs was given up.
	 *
	 * @param Job                  $job         Job.
	 * @param JobItem              $item        Item, started.
	 * @param SyncContext          $context     Context.
	 * @param ResourceAdapter      $destination Destination adapter.
	 * @param string|null          $key         Local key the item writes to.
	 * @param array<string, mixed> $holder      Holder of the address.
	 * @param array<string, mixed> $payload     Payload to write.
	 * @param int                  $after       Place in the run order after which the address is free.
	 * @throws IncompleteWork When the adapter needs another request to finish.
	 */
	private function write_meanwhile( Job $job, JobItem $item, SyncContext $context, ResourceAdapter $destination, ?string $key, array $holder, array $payload, int $after ): void {
		$payload = array_merge( $payload, array_intersect_key( $holder['meanwhile'], array_flip( $holder['fields'] ) ) );
		TakenAddress::expect( $item, $payload, $holder );
		$this->jobs->save_item( $item );
		try {
			$written = $destination->apply( $item->uuid, $key, $payload, $item->operation_id );
		} catch ( IncompleteWork $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			if ( null === $item->plan_string( 'destination_fingerprint' ) ) {
				$this->keep_created_before_failure( $job, $item, $context, $destination, false );
			}
			$this->fail( $item, self::ERROR_APPLY, $e->getMessage(), $e );
			return;
		}
		$this->map_written( $context, $item, $written, $key !== $written, $destination );
		$item->result['local_key'] = $written;
		TakenAddress::park( $this->jobs, $item, $after, $destination->fingerprint( $written ) );
	}

	/**
	 * Fail an item unread_row() stopped, with a message the person can act on. Nothing was written or captured.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function leave_unread( JobItem $item, SyncContext $context ): void {
		switch ( $context->destination()->name() ) {
			case 'live':
				$message = __( 'Nothing was changed. This item on live is in a state StageBridge does not read, for example a custom status or the trash of a plugin\'s own type. Change it there and check again.', 'stagebridge' );
				break;
			case 'staging':
				$message = __( 'Nothing was changed. This item on staging is in a state StageBridge does not read, for example a custom status or the trash of a plugin\'s own type. Change it there and check again.', 'stagebridge' );
				break;
			default:
				$message = __( 'Nothing was changed. This item is in a state StageBridge does not read on the site it would be copied to, for example a custom status or the trash of a plugin\'s own type. Change it there and check again.', 'stagebridge' );
		}
		$this->fail( $item, self::ERROR_APPLY, $message, null, true );
	}

	/**
	 * Record the local key an item's write ended on.
	 *
	 * A resource the write created did not exist before, so an older mapping of the same local key
	 * (left by a full restore, which does not restore StageBridge's own tables) is stale. That mapping
	 * is retired, keeping its row, baseline and tombstone, and this item's resource is recorded, so the
	 * created resource is never left unrecorded and offered as New again. Nothing is ever deleted. An
	 * update keeps the strict rule: one local resource never gets a second identity.
	 *
	 * Only an object that carries this operation's creation marker counts as created (created_here()):
	 * posts, attachments, menu items, terms and menus, and an adapter that proves its own creations.
	 * Adapters keyed by name (options, plugin settings, plugin and theme state, files) never retire a
	 * mapping. The same proof retires stale rows of the other types that own rows of the table, as their
	 * adapters declare it (IdSpaces).
	 *
	 * @param SyncContext     $context     Context.
	 * @param JobItem         $item        Item.
	 * @param string          $key         Local key the write ended on.
	 * @param bool            $created     Whether the write created the resource just now.
	 * @param ResourceAdapter $destination Destination adapter, asked to prove the creation.
	 * @throws \RuntimeException When an update's, or an unproven create's, local key already has another identity.
	 */
	private function map_written( SyncContext $context, JobItem $item, string $key, bool $created, ResourceAdapter $destination ): void {
		$identities = $context->destination()->identities();
		if ( $created ) {
			$other    = $identities->uuid_for( $item->type, $key );
			$siblings = IdSpaces::siblings( $item->type );
			$stale    = null !== $other && $other !== $item->uuid;
			if ( ( $stale || array() !== $siblings ) && self::created_here( $destination, $item, $key ) ) {
				if ( $stale ) {
					$identities->unmap( (string) $other );
				}
				foreach ( IdSpaces::sibling_uuids( $identities, $item->type, $key ) as $under ) {
					if ( $under !== $item->uuid ) {
						$identities->unmap( $under );
					}
				}
			}
		}
		$identities->map( $item->uuid, $item->type, $key );
	}

	/**
	 * Whether the object at a key carries this item's operation as its creation marker.
	 *
	 * @param ResourceAdapter $adapter Destination adapter.
	 * @param JobItem         $item    Item.
	 * @param string          $key     Local key.
	 */
	private static function created_here( ResourceAdapter $adapter, JobItem $item, string $key ): bool {
		if ( '' === $item->operation_id ) {
			return false;
		}
		if ( $adapter instanceof Contracts\ProvesCreation ) {
			return $adapter->created_in_operation( $key, $item->operation_id );
		}
		return $adapter instanceof Contracts\FindsOwnCreation && $adapter->created_by_operation( $item->uuid, $item->operation_id ) === $key;
	}

	/**
	 * Merge source fields onto the destination payload.
	 *
	 * @param array<string, mixed> $destination Destination payload.
	 * @param array<string, mixed> $source      Source payload.
	 * @param JobItem              $item        Item with merge fields.
	 * @return array<string, mixed>
	 */
	private function merge( array $destination, array $source, JobItem $item ): array {
		$fields = $item->plan['merge_fields'] ?? array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			if ( array_key_exists( $field, $source ) ) {
				$destination[ $field ] = $source[ $field ];
			} else {
				unset( $destination[ $field ] );
			}
		}
		return $destination;
	}

	/**
	 * Baseline-only learning for skipped rows, once their job runs.
	 *
	 * A blocked-only row records the difference it showed, so it is not
	 * shown again until a side changes it. A row whose only news is fields
	 * the baseline lacked while both sites held them equal records their
	 * hashes. Only the baseline changes; nothing is written to either site.
	 * A baseline that moved since the plan is left alone. Idempotent per item.
	 *
	 * @param Job         $job     Running job.
	 * @param SyncContext $context Sites and baseline.
	 */
	public function record_blocked( Job $job, SyncContext $context ): void {
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $this->jobs, $job->id, array( ItemStatus::SKIPPED ) ) as $item ) {
			$adopt = (array) ( $item->plan['adopt_fields'] ?? array() );
			if ( ( empty( $item->plan['blocked_only'] ) && array() === $adopt ) || ! empty( $item->result['blocked_recorded'] ) ) {
				continue;
			}
			$entry = $context->baseline()->get( $item->uuid );
			if ( null !== $entry && ! $entry->is_tombstoned() && $entry->fingerprint() === $item->plan_string( 'baseline_fingerprint' ) ) {
				$fields = $entry->fields();
				if ( array() !== $adopt ) {
					$source_key      = $item->plan_string( 'source_key' );
					$destination_key = $this->destination_key( $item, $context );
					$adopt           = null === $source_key || null === $destination_key ? array() : self::still_equal(
						$item,
						$context->source()->adapter( $item->type )->field_fingerprints( $source_key ),
						$context->destination()->adapter( $item->type )->field_fingerprints( $destination_key )
					);
				}
				foreach ( $adopt as $field => $hash ) {
					if ( ! isset( $fields[ $field ] ) ) {
						$fields[ $field ] = $hash;
					}
				}
				ksort( $fields, SORT_STRING );
				// Both sites now match the baseline exactly: its fingerprint becomes theirs, so the next plan skips it.
				$fingerprint = $entry->fingerprint();
				$sides       = (string) $item->plan_string( 'source_fingerprint' );
				$source      = (array) ( $item->plan['source_fields'] ?? array() );
				$destination = (array) ( $item->plan['destination_fields'] ?? array() );
				if ( '' !== $sides && $item->plan_string( 'destination_fingerprint' ) === $sides && $source === $fields && $destination === $fields ) {
					$fingerprint = $sides;
				}
				$stored = $fields + array_diff_key( $entry->stored_fields(), $entry->fields() );
				if ( ! empty( $item->plan['blocked_only'] ) ) {
					foreach ( (array) ( $item->plan['blocked_observations'] ?? array() ) as $field => $observation ) {
						$stored[ BaselineEntry::BLOCKED_PREFIX . $field ] = (string) $observation;
					}
				}
				$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, $fingerprint, $stored, $entry->job_id() ) );
			}
			$item->result['blocked_recorded'] = true;
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Planned equal fields that both sites still hold with exactly the planned hash.
	 * A field whose values differ is never adopted, whatever its authorship.
	 *
	 * @param JobItem              $item        Item.
	 * @param array<string,string> $source      Current source field hashes.
	 * @param array<string,string> $destination Current destination field hashes.
	 * @return array<string,string>
	 */
	private static function still_equal( JobItem $item, array $source, array $destination ): array {
		$equal = array();
		foreach ( (array) ( $item->plan['adopt_fields'] ?? array() ) as $field => $hash ) {
			$field = (string) $field;
			if ( is_string( $hash ) && ( $source[ $field ] ?? null ) === $hash && ( $destination[ $field ] ?? null ) === $hash ) {
				$equal[ $field ] = $hash;
			}
		}
		return $equal;
	}

	/**
	 * Store a recovery copy before the destination changes.
	 *
	 * Adapters whose payload only describes the data, such as files, first
	 * keep a copy of the data itself and the reference goes into the payload.
	 *
	 * @param JobItem              $item      Item.
	 * @param ResourceAdapter      $adapter   Destination adapter.
	 * @param string               $local_key Destination local key.
	 * @param array<string, mixed> $payload   Destination payload.
	 * @return bool False when the copy failed and the item was failed.
	 * @throws IncompleteWork When the adapter needs another request to finish its copy.
	 * @throws \RuntimeException Caught here: a read was refused while the copy was made, so the item failed.
	 */
	private function capture( JobItem $item, ResourceAdapter $adapter, string $local_key, array $payload ): bool {
		try {
			if ( ! isset( $item->plan['selected_fields'] ) && empty( $item->result['removed'] ) && FailedReads::any()
				&& Fingerprint::of( $payload ) !== ( $item->result['checkpoint_fingerprint'] ?? $item->plan_string( 'destination_fingerprint' ) ) ) {
				// A refused read left something out of the copy. Undo refuses such a copy, so nothing is written with it.
				throw new \RuntimeException( 'The database did not answer while the recovery copy was made.' );
			}
			if ( $adapter instanceof RestoresSelectedFields && isset( $item->plan['selected_fields'] ) ) {
				$material                           = $adapter->preserve_fields( $local_key, array_values( array_map( 'strval', (array) $item->plan['selected_fields'] ) ), $item->operation_id );
				$payload[ self::RECOVERY_MATERIAL ] = $material;
				// Undo and the destination runtime refuse material that no longer matches this hash.
				$item->result['material_hash'] = RecoveryMaterial::hash( $material );
			} elseif ( $adapter instanceof PreservesRecoveryMaterial ) {
				$payload[ self::RECOVERY_MATERIAL ] = $adapter->preserve( $local_key, $item->operation_id );
			}
			if ( Action::DELETE === $item->action && $adapter instanceof Contracts\KeepsUnknownFields && $adapter->keeps_unknown_fields() ) {
				// They go with it, and nothing else holds them. The item names only how many there are.
				$kept = $adapter->unknown_fields( $local_key );
				$payload[ self::RECOVERY_MATERIAL ][ self::UNKNOWN_FIELDS ] = $kept;
				$item->result[ CheckpointEntry::KEPT_FIELDS ]               = count( $kept );
			}
			$links = $adapter instanceof Contracts\HoldsLinks ? $adapter->unread_links( $local_key ) : array();
			if ( array() !== $links ) {
				// Links the copy cannot name, such as a parent page in the trash.
				$item->result[ CheckpointEntry::UNREAD_LINKS ] = $links;
			}
			$item->result['recovery_ref'] = $this->recovery->capture( $item->operation_id, $item->type, $item->uuid, $payload );
		} catch ( IncompleteWork $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			$this->fail( $item, self::ERROR_RECOVERY_CAPTURE, $e->getMessage(), $e );
			return false;
		}

		$this->jobs->save_item( $item );
		return true;
	}

	/**
	 * Mark the item as started, so a retry knows to check live state.
	 *
	 * The caller may leave the save to the next one, when that save always comes
	 * before anything is written or removed: the recovery copy's reference, or
	 * the selected fields' target. A request that dies before it changed nothing,
	 * and the item is simply run again from the start.
	 *
	 * @param JobItem $item Item.
	 * @param bool    $save Save now.
	 */
	private function start( JobItem $item, bool $save = true ): void {
		if ( ItemStatus::APPLYING !== $item->status || ! isset( $item->result['progress'] ) ) {
			// Continuing a paused copy is the same attempt.
			++$item->attempts;
		}
		$item->status = ItemStatus::APPLYING;
		if ( $save ) {
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Mark the item committed.
	 *
	 * @param JobItem $item Item.
	 */
	private function finish( JobItem $item ): void {
		unset( $item->result['progress'], $item->result[ self::OWN_WRITE ], $item->result[ self::WHOLE_BEFORE ] );
		TakenAddress::settle( $item );
		// An earlier attempt may have left it half made. Now it is whole.
		unset( $item->result['partial_create'] );
		$item->status = ItemStatus::COMMITTED;
		$item->error  = '';
		$this->jobs->save_item( $item );
	}

	/**
	 * Fail the item. Nothing is committed.
	 *
	 * @param JobItem         $item       Item.
	 * @param string          $code       Error code.
	 * @param string          $message    Detail.
	 * @param \Throwable|null $cause      Exception that failed it, when one did.
	 * @param bool            $for_people Whether the message is translated and names no internal detail.
	 */
	private function fail( JobItem $item, string $code, string $message, ?\Throwable $cause = null, bool $for_people = false ): void {
		if ( $this->committed_elsewhere( $item ) ) {
			return;
		}
		$item->status                  = ItemStatus::FAILED;
		$item->error                   = $code;
		$item->result['error_message'] = $message;
		// Only a message written for people may be shown; any other text stays in the database.
		unset( $item->result['user_facing'] );
		if ( $for_people || $cause instanceof Contracts\UserFacingFailure ) {
			$item->result['user_facing'] = true;
		}
		$this->save_ended( $item );
	}

	/**
	 * Whether another request finished the item meanwhile. On two servers without a common file lock a request that
	 * stood still for longer than its lease goes on beside the one that took over. The finished item stands: saved
	 * as failed, it would lose its Undo.
	 *
	 * @param JobItem $item Item about to end otherwise. It becomes the finished one.
	 */
	private function committed_elsewhere( JobItem $item ): bool {
		$stored = ItemStatus::APPLYING === $item->status ? $this->jobs->find_item( $item->job_id, $item->uuid ) : null;
		if ( null === $stored || ItemStatus::COMMITTED !== $stored->status ) {
			return false;
		}
		foreach ( get_object_vars( $stored ) as $name => $value ) {
			$item->$name = $value;
		}
		return true;
	}

	/**
	 * Turn the item into a conflict found at apply time.
	 *
	 * @param JobItem     $item     Item.
	 * @param string      $type     Conflict type.
	 * @param string|null $expected Reviewed fingerprint.
	 * @param string|null $found    Live fingerprint.
	 */
	private function late_conflict( JobItem $item, string $type, ?string $expected, ?string $found ): void {
		if ( $this->committed_elsewhere( $item ) ) {
			return;
		}
		$item->status        = ItemStatus::CONFLICT;
		$item->conflict_type = $type;
		$item->conflict_data = array(
			'late'     => true,
			'expected' => $expected,
			'found'    => $found,
		);
		$this->save_ended( $item );
	}

	/**
	 * A string value from the item result.
	 *
	 * @param JobItem $item Item.
	 * @param string  $key  Result key.
	 */
	private function result_string( JobItem $item, string $key ): ?string {
		$value = $item->result[ $key ] ?? null;
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Apply and verify the approved mask without replacing unselected values.
	 *
	 * @param Job            $job Job.
	 * @param JobItem        $item Item.
	 * @param SyncContext    $context Context.
	 * @param SelectedFields $source Source.
	 * @param SelectedFields $destination Destination.
	 * @throws IncompleteWork When the adapter needs another request to finish.
	 * @throws DestinationChanged When the destination changed after the review.
	 */
	private function write_selected( Job $job, JobItem $item, SyncContext $context, SelectedFields $source, SelectedFields $destination ): void {
		$fields = array_values( array_map( 'strval', (array) $item->plan['selected_fields'] ) );
		if ( array() === $fields ) {
			$item->status = ItemStatus::SKIPPED;
			$this->jobs->save_item( $item );
			return;
		}
		$key        = $this->destination_key( $item, $context );
		$source_key = (string) $item->plan_string( 'source_key' );
		PostCaches::read_again( $destination, $key );
		PostCaches::read_again( $source, $source_key );
		$from = self::source_now( $source, $source_key );
		if ( null === $from['fingerprint'] ) {
			$this->late_conflict( $item, ConflictType::SOURCE_CHANGED_AFTER_REVIEW, $item->plan_string( 'source_fingerprint' ), null );
			return;
		}
		$payload       = FieldSelection::values( $from['payload'], $fields );
		$source_hashes = FieldSelection::values( $from['fields'], $fields );
		if ( FieldSelection::values( (array) $item->plan['source_fields'], $fields ) !== $source_hashes ) {
			$this->late_conflict( $item, ConflictType::SOURCE_CHANGED_AFTER_REVIEW, $item->plan_string( 'source_fingerprint' ), $from['fingerprint'] );
			return;
		}
		if ( null === $key && $destination instanceof Contracts\ReadsCreateTarget ) {
			// Nothing was there at the check, so no key leads to what a person entered since (D2). With it, the comparison below finds that.
			$found = $destination->create_target( $from['payload'] );
			if ( null !== $found && ( ItemStatus::APPLYING !== $item->status || ! self::is_part( $destination->export( $found['key'] ), $from['payload'] ) ) ) {
				// Otherwise a write of this item that stopped part way: it goes on.
				$key = $found['key'];
			}
		}
		$current         = null === $key ? null : $destination->fingerprint( $key );
		$target          = Fingerprint::of( $payload );
		$current_payload = null === $current ? array() : $destination->export( $key );
		$selected_now    = Fingerprint::of( FieldSelection::values( $current_payload, $fields ) );
		$retry           = ItemStatus::APPLYING === $item->status && $selected_now === $target;
		$noted           = new UnchangedRow();
		if ( ! $retry ) {
			$same     = self::as_stored( $destination, $key, $item );
			$now      = null === $key ? array() : $destination->field_fingerprints( $key );
			$was      = (array) $item->plan['destination_fields'];
			$authored = null === $key ? array() : $destination->authored_fields( $key, (int) $job->created_at );
			foreach ( $same ? array() : $fields as $field ) {
				if ( ( $now[ $field ] ?? null ) !== ( $was[ $field ] ?? null ) && in_array( $field, $authored, true ) ) {
					$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), $current );
					return;
				}
			}
			if ( ( null === $current ) !== ( null === $item->plan_string( 'destination_fingerprint' ) ) ) {
				$this->late_conflict( $item, ConflictType::DESTINATION_CHANGED_AFTER_REVIEW, $item->plan_string( 'destination_fingerprint' ), $current );
				return;
			}
			if ( $this->unread_row( $item, $context, $destination, $key, $current ) ) {
				// Still there in a state its adapter does not read: never written over, never duplicated.
				$this->leave_unread( $item, $context );
				return;
			}
			// A product waits for nothing: refused now, it is copied by the next job, once the address is free.
			$holder = null === $current ? TakenAddress::holder( $destination, $item, $key, $payload ) : null;
			if ( null !== $holder ) {
				$this->refuse_address( $item, $context, $holder, false );
				return;
			}
			// Saved with the copy's reference, or with the target just below, before the fields are written.
			$this->start( $item, false );
			if ( ! isset( $item->result['recovery_ref'] ) && null !== $key && null !== $current && ! $this->capture( $item, $destination, $key, FieldSelection::values( $current_payload, $fields ) ) ) {
				return;
			}
			$item->result['target_fingerprint'] = $target;
			$item->result['selected_fields']    = $fields;
			if ( ! isset( $item->result['checkpoint_fingerprint'] ) ) {
				$item->result['checkpoint_fingerprint'] = Fingerprint::of( FieldSelection::values( $current_payload, $fields ) );
			}
			$this->jobs->save_item( $item );
			$noted = null === $key || null === $current ? $noted : UnchangedRow::note( $destination, $key );
			if ( $this->fields_saved_meanwhile( $item, $destination, $key, $current, $now, $fields, $from['payload'] ) ) {
				return;
			}
		}
		$key_before = $key;
		try {
			$key = $noted->run(
				static function () use ( $destination, $item, $key, $payload, $fields ): string {
					return $destination->apply_fields( $item->uuid, $key, $payload, $fields, $item->operation_id );
				}
			);
		} catch ( SavedMeanwhile $e ) {
			$this->refused_by_save( $item, $destination, (string) $key, $e );
			return;
		} catch ( IncompleteWork | DestinationChanged $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			if ( null === $current ) {
				$this->keep_created_before_failure( $job, $item, $context, $destination, true );
			}
			$this->fail( $item, self::ERROR_APPLY, $e->getMessage(), $e );
			return;
		}
		$this->map_written( $context, $item, $key, null === $current && $key_before !== $key, $destination );
		$item->result['local_key']            = $key;
		$item->result['deployed_fingerprint'] = $destination->fingerprint( $key );
		if ( ! $destination->verify_fields( $key, $payload, $fields ) || Fingerprint::of( FieldSelection::values( $destination->export( $key ), $fields ) ) !== $target ) {
			if ( null === $current ) {
				$this->keep_partial_create( $job, $item, $context, $destination, $key, true );
			}
			$this->fail( $item, self::ERROR_VERIFICATION, 'Selected fields did not match the approved result.' );
			return;
		}
		if ( $destination instanceof \StageBridge\Kernel\Contracts\RepairsDerivedData && $destination->repairs_derived_data() ) {
			$item->result['lookup_repaired'] = true;
		}
		$this->remember_previous( $job, $item, $context, $source );
		$previous = $context->baseline()->get( $item->uuid );
		$hashes   = null === $previous ? array() : $previous->fields();
		// Fields the baseline lacked and both sites still hold equal are learned now.
		$destination_hashes = $destination->field_fingerprints( $key );
		// Read again: the source may have changed while the destination was written.
		$from       = self::source_now( $source, $source_key );
		$fields_now = null === $from['fingerprint'] ? $source->field_fingerprints( $source_key ) : $from['fields'];
		foreach ( self::still_equal( $item, $fields_now, $destination_hashes ) as $field => $hash ) {
			if ( ! isset( $hashes[ $field ] ) ) {
				$hashes[ $field ] = $hash;
			}
		}
		foreach ( $fields as $field ) {
			unset( $hashes[ $field ] );
			if ( isset( $source_hashes[ $field ] ) ) {
				$hashes[ $field ] = $source_hashes[ $field ];
			}
		}
		$times = (array) ( $item->plan['baseline_field_times'] ?? array() );
		foreach ( $fields as $field ) {
			$times[ $field ] = (int) $job->created_at;
		}
		$times['*'] = $times['*'] ?? 0;
		if ( null === $previous || $previous->is_tombstoned() ) {
			// A new baseline (also after a tombstone): fields left unticked were never approved, so their whole history counts.
			$times[ FieldSelection::SINCE ] = 0;
		}
		// Fields still missing from the baseline keep the time they have been missing since.
		if ( array() === array_diff_key( $fields_now + $destination_hashes + (array) ( $item->plan['source_fields'] ?? array() ) + (array) ( $item->plan['destination_fields'] ?? array() ), $hashes ) ) {
			unset( $times[ FieldSelection::SINCE ] );
		}
		$item->result['baseline_field_times'] = $times;
		self::keep_half_made( $job, $item, $hashes, $fields_now, $destination_hashes, $fields );
		ksort( $hashes, SORT_STRING );
		$fingerprint = $hashes === $fields_now ? (string) $from['fingerprint'] : Fingerprint::of( $hashes );
		// Blocked differences shown in this review are not shown again until a side changes them.
		foreach ( (array) ( $item->plan['blocked_observations'] ?? array() ) as $field => $observation ) {
			$hashes[ BaselineEntry::BLOCKED_PREFIX . $field ] = (string) $observation;
		}
		$context->baseline()->commit( BaselineEntry::active( $item->uuid, $item->type, $fingerprint, $hashes, $job->id ) );
		$this->finish( $item );
	}
	/**
	 * What the source holds now, from one read of it where its adapter can (ReadsAtOnce).
	 *
	 * @param SelectedFields $source Source.
	 * @param string         $key    Its local key.
	 * @return array{fingerprint: string|null, payload: array<string, mixed>, fields: array<string, string>} Only the null fingerprint when it is not there.
	 */
	private static function source_now( SelectedFields $source, string $key ): array {
		return PluginRequirements::at_once(
			$source,
			static function () use ( $source, $key ): array {
				$fingerprint = $source->fingerprint( $key );
				return array(
					'fingerprint' => $fingerprint,
					'payload'     => null === $fingerprint ? array() : $source->export( $key ),
					'fields'      => null === $fingerprint ? array() : $source->field_fingerprints( $key ),
				);
			}
		);
	}
}
