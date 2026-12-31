<?php
/**
 * Push and pull between live and a same host staging site.
 *
 * @package StageBridge
 */

namespace StageBridge\Deploy;

defined( 'ABSPATH' ) || exit;

use StageBridge\Database\Answer;
use StageBridge\Database\Answered;
use StageBridge\Database\Installer;
use StageBridge\Database\Unanswered;
use StageBridge\Elementor\Adapters\DocumentAdapter;
use StageBridge\Elementor\Adapters\KitAdapter;
use StageBridge\Elementor\Adapters\TemplateAdapter;
use StageBridge\Database\Schema;
use StageBridge\Files\FileAdapter;
use StageBridge\Files\Buckets;
use StageBridge\Files\GeneratedFiles;
use StageBridge\Files\FilesystemUnavailable;
use StageBridge\Files\FileSite;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Files\Packages;
use StageBridge\Files\PortableName;
use StageBridge\Files\SiteFiles;
use StageBridge\Files\TransferPolicy;
use StageBridge\Files\ReadsPackages;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\AbsentLinks;
use StageBridge\Kernel\BringBack;
use StageBridge\Kernel\GroupFollowers;
use StageBridge\Kernel\Compare\Action;
use StageBridge\Kernel\Compare\ConflictType;
use StageBridge\Kernel\Compare\Reason;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Contracts\OverlayAdapter;
use StageBridge\Kernel\Contracts\KeyedByRowId;
use StageBridge\Kernel\Contracts\PluginAdapter;
use StageBridge\Kernel\Contracts\TellsPersonChanges;
use StageBridge\Kernel\Contracts\ReadsKeysTogether;
use StageBridge\Kernel\Contracts\RecoveryStore;
use StageBridge\Kernel\Contracts\ResourceAdapter;
use StageBridge\Kernel\Contracts\ReviewLabels;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\ItemStatus;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobItem;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Jobs\Resolution;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Recovery\CheckpointEntry;
use StageBridge\Kernel\Recovery\Rollback;
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\SyncContext;
use StageBridge\Kernel\PictureFiles;
use StageBridge\Kernel\SettingTargets;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\Checkpoints;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\ChangeSignal;
use StageBridge\Staging\ClosedFolders;
use StageBridge\Staging\Configure\SafetyRefresher;
use StageBridge\Staging\FolderSnapshot;
use StageBridge\Staging\HtaccessRules;
use StageBridge\Staging\Pair;
use StageBridge\Staging\StagingService;
use StageBridge\Storage\RecoveryCopies;
use StageBridge\Storage\CheckpointPacks\CheckpointBinding;
use StageBridge\Storage\CheckpointPacks\CheckpointOwner;
use StageBridge\Storage\CheckpointPacks\WriterAttempts;
use StageBridge\Storage\Packs\PackIO;
use StageBridge\Storage\Packs\RequestGuard;
use StageBridge\Storage\Packs\WriterBusy;
use StageBridge\Storage\ProtectedStorage;
use StageBridge\Files\WorkBudget;
use StageBridge\WordPress\Adapters\NameList;
use StageBridge\WordPress\Adapters\PluginSettingAdapter;
use StageBridge\WordPress\Adapters\PluginStateAdapter;
use StageBridge\WordPress\Adapters\ThemeStateAdapter;
use StageBridge\WordPress\ContentPolicy;
use StageBridge\WordPress\EventPosts;
use StageBridge\WordPress\ManagedPosts;
use StageBridge\WordPress\PersonChanges;
use StageBridge\WordPress\References;
use StageBridge\WordPress\UrlTokens;
use StageBridge\WordPress\VisitorLimits;

/**
 * Plans, reviews and runs push and pull jobs for same host pairs.
 *
 * Push copies staging to live, pull copies live to staging. Only one sync
 * job per pair is open at a time, so a pair never moves in both directions
 * at once. Every call that does work builds the pair's sites with a fresh
 * budget for that request only.
 *
 * Like StagingService, this service checks no capabilities. Every entry
 * point must require manage_options and unfiltered_html and a valid nonce.
 */
final class DeploymentService implements \StageBridge\Contracts\StagingUpdates, \StageBridge\Contracts\ResultCounts {

	public const JOB_TYPE = 'sync';

	/**
	 * Job type of a newer plugin or theme installed on staging: a pull of one package that replaces its
	 * whole folder, moves no baseline and carries no activation or options (Daniel, 2026-11-20).
	 */
	public const PACKAGE_INSTALL = 'package_install';

	/**
	 * Job type of an update staging's own WordPress updater made to a plugin or theme folder. Live backed the
	 * folder up first and History offers Undo. It has no review and no step: staging does the work.
	 */
	public const STAGING_UPDATE = 'staging_update';

	/**
	 * Seconds a staging update may stay unfinished before it settles by itself as unconfirmed. Its Undo works
	 * from the backup either way, and until then it only holds up pulls and pushes of the same pair.
	 */
	public const STAGING_UPDATE_EXPIRY = 600;

	/**
	 * Most staging updates of one pair that may be open (being backed up) at once. One open update per folder, so this
	 * bounds how many folders staging can have live backing up at the same time. WordPress updates plugins and themes
	 * in small batches, so an ordinary update session never reaches it; it stops a holder of the pair link secret from
	 * opening an unbounded number of backups at once.
	 */
	public const STAGING_UPDATE_OPEN_MAX = 10;

	/**
	 * Job metric holding what a planning request could not read from the database (DiscoveryUnreadable).
	 * SyncKernel clears it with the other per request planning notes.
	 */
	public const PLAN_READ_FAILURE = 'plan_read_failure';

	/**
	 * Namespace of the operation IDs derived from a staging update request.
	 */
	private const UPDATE_NAMESPACE = '3c9e5a70-1d4b-4f82-8a6e-b7d20c5f9e13';

	/**
	 * Every job type that runs through this service's review, approve and step.
	 */
	public const JOB_TYPES = array( self::JOB_TYPE, self::PACKAGE_INSTALL, self::STAGING_UPDATE );

	/**
	 * Resolutions the conflicts screen offers.
	 */
	public const RESOLUTIONS = array( Resolution::KEEP_SOURCE, Resolution::KEEP_DESTINATION, Resolution::SKIP );

	/**
	 * Statuses of a sync job that is still open.
	 */
	public const OPEN = array( JobStatus::PLANNING, JobStatus::REVIEW, JobStatus::READY, JobStatus::RUNNING );

	/**
	 * Seconds a running job waits for a staging folder that is gone before it ends.
	 */
	private const FOLDER_AWAY_WAIT = 900;

	/**
	 * Seconds between two looks for that folder.
	 */
	private const FOLDER_WAIT_SECONDS = 10;

	/**
	 * Site lease around the move of an approved job to running, so two starts cannot both see live free.
	 */
	private const LIVE_BEGIN_LEASE = 'live:begin';

	/**
	 * Seconds the start lease lives if a request dies holding it.
	 */
	private const LIVE_BEGIN_TTL = 30;

	/**
	 * Seconds an approved job waits before it tries again while another staging site's job writes to live.
	 */
	private const LIVE_WAIT_SECONDS = 15;

	/**
	 * Job types of which at most one per live site is approved or running at a time, whichever staging
	 * site it belongs to (CLAUDE.md, Execution model, Daniel 2026-12-15; Pro 1.2 design section 4.1).
	 * A staging_update is left out: staging's own updater starts it, nobody approves it, and it only
	 * keeps a copy of staging's old folder. Its folder Undo is a rollback and counts.
	 */
	public const LIVE_WRITERS = array( self::JOB_TYPE, self::PACKAGE_INSTALL, Rollback::JOB_TYPE );

	/**
	 * Resource types per scope group.
	 */
	private const GROUPS = array(
		'content'  => array( References::TYPE_TERM, References::TYPE_POST, References::TYPE_MENU, References::TYPE_MENU_ITEM, 'woocommerce_attribute', 'woocommerce_attribute_term', 'woocommerce_product', 'woocommerce_variation', 'astra_post_settings', 'yoast_post_seo', 'rankmath_post_seo', TemplateAdapter::TYPE, DocumentAdapter::TYPE, \StageBridge\WPCode\SnippetAdapter::TYPE, \StageBridge\ContentControl\RestrictionAdapter::TYPE, \StageBridge\ContactForm7\FormAdapter::TYPE, \StageBridge\WPForms\FormAdapter::TYPE, \StageBridge\Acf\FieldGroupAdapter::TYPE, \StageBridge\Acf\ValuesAdapter::TYPE, \StageBridge\EventsCalendar\VenueAdapter::TYPE, \StageBridge\EventsCalendar\OrganizerAdapter::TYPE ),
		'media'    => array( References::TYPE_ATTACHMENT ),
		'settings' => array( 'option', KitAdapter::TYPE ),
		'files'    => array( FileAdapter::TYPE, PluginSettingAdapter::TYPE, PluginStateAdapter::TYPE, ThemeStateAdapter::TYPE ),
	);

	/**
	 * Most items per review group in one response.
	 */
	public const REVIEW_LIMIT = 500;

	/**
	 * Longest time undone_as_a_whole() reads the items of one push or pull, in seconds.
	 */
	private const WHOLE_UNDO_SECONDS = 5;

	/**
	 * Groups of the review the screen only counts and never lists.
	 */
	private const UNLISTED = array( 'unchanged', 'destination_only' );

	/**
	 * Rows of the review named together.
	 */
	private const NAMES_AT_ONCE = 100;

	/**
	 * Where named_together() keeps the name a plugin's adapter gave.
	 */
	private const PLUGIN_NAME = 'plugin_name';

	/**
	 * Metric that is set from the start of a check until its review is complete: what looks secret left out, the notes
	 * of each row and the choices carried from the check before. A check that still has it is never approved.
	 */
	private const UNSETTLED = 'unsettled';

	/**
	 * Limited pages that are read, noted and left out together (mark_limited()).
	 */
	private const LIMITED_TOGETHER = 200;

	/**
	 * Links whose resources summarize() reads together.
	 */
	private const LINKS_TOGETHER = 100;

	/**
	 * Most bytes of texts loaded with the posts plugin_names() reads together. The posts past it are read one by one.
	 */
	private const NAMED_BYTES = 1048576;

	/**
	 * Fields of a resource label() and menu_link_label() name it by.
	 */
	private const NAMED_BY = array(
		'post_type'  => true,
		'title'      => true,
		'name'       => true,
		'path'       => true,
		'object_ref' => true,
		'item_type'  => true,
		'url'        => true,
	);

	/**
	 * Most names in one list of what a finished pull or push did (results()).
	 */
	public const RESULT_NAMES = 100;

	/**
	 * Longest value shown on the conflicts screen, in characters.
	 */
	private const VALUE_LIMIT = 4000;

	/**
	 * Sample paths kept per exclusion reason.
	 */
	private const EXCLUDED_SAMPLES = 20;

	/**
	 * Files left out because they kept changing, named one note each before one note counts the rest.
	 */
	private const LEFT_OUT_NOTES = 10;

	/**
	 * Package entries kept when planning finishes: name only, file manifest, file manifest of files that change.
	 */
	private const PACKAGE_NAME = 0;

	private const PACKAGE_FILES = 1;

	private const PACKAGE_CHANGES = 2;

	/**
	 * Names of resources by side and UUID, read once per request for conflict values.
	 *
	 * @var array<string, string>
	 */
	private static $names = array();

	/**
	 * Plugin and theme names read from headers in this request, by file adapter and package.
	 *
	 * The adapter is kept with its name, so its object ID is never reused for another site.
	 *
	 * @var array<string, array{0: ReadsPackages, 1: string}>
	 */
	private static $header_names = array();

	/**
	 * Staging service.
	 *
	 * @var StagingService
	 */
	private $staging;

	/**
	 * Jobs.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * The only staging site of live, as Home noted it for this request, else 0.
	 *
	 * @var int
	 */
	private $only_staging_site = 0;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Kernel.
	 *
	 * @var SyncKernel
	 */
	private $kernel;

	/**
	 * Reads what kind of request runs now, for the diagnostics of a check (DiscoveryContext::request()).
	 *
	 * @var callable
	 * @phpstan-var callable(): array<string, mixed>
	 */
	private $request_facts = array( DiscoveryContext::class, 'request' );

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Deployment checkpoints.
	 *
	 * @var Checkpoints
	 */
	private $checkpoints;

	/**
	 * Shared rollback cancellation.
	 *
	 * @var Rollback
	 */
	private $rollback;

	/**
	 * Coordinator database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Live schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Recovery store of the kernel.
	 *
	 * @var RecoveryStore
	 */
	private $recovery;

	/**
	 * Checkpoint bound in this request, so a stopped job seals it first.
	 *
	 * @var CheckpointBinding|null
	 */
	private $binding;

	/**
	 * Phase of a stopped job whose checkpoint is still being sealed before it fails.
	 */
	public const PHASE_SEAL_THEN_FAIL = 'seal_then_fail';

	/**
	 * How often a change of what a check includes asks for the job lease, 100 ms apart, before it gives up.
	 */
	private const SELECTION_TRIES = 30;

	/**
	 * Most ticks one request saves (change_ticks()).
	 */
	public const TICKS_AT_ONCE = 20;

	/**
	 * Seconds after which a request starts no further tick: far under the job lease and the page's own time limit.
	 */
	private const TICKS_SECONDS = 5.0;

	/**
	 * Plugin ownership per pair, for kept_setting() within one request.
	 *
	 * @var array<int, \StageBridge\WordPress\PluginOwnership>
	 */
	private $kept_ownership = array();

	/**
	 * Posts each site's plugins manage by themselves, per pair, for kept_post() until a managed post option is written (forget_kept_posts()).
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $kept_posts = array();

	/**
	 * Incoming package store, made when first needed.
	 *
	 * @var \StageBridge\Files\IncomingPackageStore|null
	 */
	private $incoming = null;

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb     Live database.
	 * @param Schema         $schema   Live schema.
	 * @param StagingService $staging  Staging service, which knows the pairs and their sites.
	 * @param RecoveryStore  $recovery Recovery copies.
	 * @param Clock          $clock    Clock.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, StagingService $staging, RecoveryStore $recovery, Clock $clock ) {
		$this->staging     = $staging;
		$this->jobs        = WpdbJobStore::for_schema( $wpdb, $schema );
		$this->leases      = new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, $schema ), $clock );
		$this->kernel      = new SyncKernel( $this->jobs, $this->leases, $recovery, $clock );
		$this->clock       = $clock;
		$this->checkpoints = new Checkpoints( $wpdb, $schema, $clock );
		$this->rollback    = new Rollback( $this->jobs, $this->leases, $recovery, $clock );
		$this->wpdb        = $wpdb;
		$this->schema      = $schema;
		$this->recovery    = $recovery;
		if ( $recovery instanceof RecoveryCopies ) {
			$recovery->route( $this->resolver() );
		}
		$this->kernel->note_discovery_with(
			function ( Job $job, string $type, string $phase, array $keys ): void {
				$this->note_discovery_step( $job, $type, $phase, $keys );
			}
		);
	}

	/**
	 * Checkpoint storage of a registered destination, resolved only from its
	 * saved descriptor: push writes to live, pull writes to staging.
	 *
	 * @return callable(array{pair: int, role: string, site: string}): ProtectedStorage
	 */
	public function resolver(): callable {
		$staging = $this->staging;
		return static function ( array $destination ) use ( $staging ): ProtectedStorage {
			if ( 'live' === $destination['role'] ) {
				// Live's own protected storage never depends on a pair still existing.
				return FileSite::for_current_site( true )->storage();
			}
			return $staging->sites( (int) $destination['pair'] )->staging_files()->storage();
		};
	}

	/**
	 * File site of a registered destination, for journal recovery under its lock.
	 *
	 * @param int    $pair_id Pair.
	 * @param string $role    live or staging.
	 * @throws \InvalidArgumentException When the pair is not registered.
	 */
	public function file_site_of( int $pair_id, string $role ): FileSite {
		return 'live' === $role ? FileSite::for_current_site( true ) : $this->staging->sites( $pair_id )->staging_files();
	}

	/**
	 * Destination descriptor of a job of a pair in a direction.
	 *
	 * @param int    $pair_id   Pair.
	 * @param string $direction Push or pull.
	 * @return array{pair: int, role: string, site: string}
	 */
	public function destination_of( int $pair_id, string $direction ): array {
		$role    = SyncKernel::DIRECTION_PUSH === $direction ? 'live' : 'staging';
		$storage = ( $this->resolver() )(
			array(
				'pair' => $pair_id,
				'role' => $role,
				'site' => str_repeat( '0', 64 ),
			)
		);
		return array(
			'pair' => $pair_id,
			'role' => $role,
			'site' => hash( 'sha256', $storage->base() ),
		);
	}

	/**
	 * Seconds the browser should wait before it asks again about a job another request holds.
	 *
	 * @param int $job_id Job ID.
	 */
	public function retry_after( int $job_id ): int {
		$wait = $this->live_wait( $job_id );
		return $wait > 0 ? $wait : $this->leases->retry_after( 'job:' . $job_id );
	}

	/**
	 * Seconds an approved job should wait while another staging site's job writes to live and nothing
	 * holds this one, or while it waits for staging's folder, else 0. Its step answers busy meanwhile, and asking every second would only load the host.
	 *
	 * @param int $job_id Job ID.
	 */
	public function live_wait( int $job_id ): int {
		if ( $this->leases->seconds_left( 'job:' . $job_id ) > 0 ) {
			return 0;
		}
		$job = $this->jobs->find( $job_id );
		if ( null !== $job && JobStatus::RUNNING === $job->status && isset( $job->metrics['folder_away_since'] ) ) {
			return self::FOLDER_WAIT_SECONDS;
		}
		if ( null === $job || JobStatus::READY !== $job->status || null === $this->live_writer( $job->pair_id, array( JobStatus::RUNNING ) ) ) {
			return 0;
		}
		return self::LIVE_WAIT_SECONDS;
	}

	/**
	 * Approve a job that needs no checkpoint, one approval of the live site at a time, refused while
	 * another staging site's job is approved or running.
	 *
	 * @param Job                $job     Job in review.
	 * @param callable(Job): Job $publish Review to ready transition.
	 * @throws Refusal When another approval holds the catalog, or live is busy.
	 */
	public function approve_alone( Job $job, callable $publish ): Job {
		$catalog = new PackIO( FileSite::for_current_site( true )->storage() );
		try {
			$handle = $catalog->lock( Checkpoints::CATALOG );
		} catch ( WriterBusy $e ) {
			throw new Refusal( $this->lease_busy_message( 'job:' . $job->id ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \RuntimeException $e ) {
			throw new Refusal( __( 'StageBridge could not prepare undo storage, so nothing was approved. Try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$this->require_live_free( $job );
			return $publish( $job );
		} finally {
			$catalog->unlock( $handle );
		}
	}

	/**
	 * What to tell a person who meets a job another request holds: how long that request can keep it.
	 *
	 * A request that is still running ends within its budget and releases the job; one that died keeps it
	 * until its lease runs out. Either way the lease says when, so the sentence names that time as the most it can take (a request still running usually ends sooner).
	 *
	 * @param string $lease Lease key of the job.
	 */
	private function lease_busy_message( string $lease ): string {
		$seconds = $this->leases->seconds_left( $lease );
		if ( $seconds < 1 ) {
			return __( 'A request is still working on this job. Try again in a moment.', 'stagebridge' );
		}
		return sprintf(
			/* translators: %d: seconds. */
			_n( 'A request is still working on this job. Try again in up to %d second.', 'A request is still working on this job. Try again in up to %d seconds.', $seconds, 'stagebridge' ),
			$seconds
		);
	}

	/**
	 * Approve with the checkpoint opened first. Under catalog admission and the
	 * job lease, reload the job in review, persist the opening receipt, create
	 * or authenticate its checkpoint and read it back, and only then let
	 * $publish move the job from review to ready. A failed open leaves the job
	 * in review. A retry reuses the receipt's opening time and expiry ceiling.
	 *
	 * @param Job                  $job         Job in review.
	 * @param string               $purpose     Undo or failure_recovery.
	 * @param array<string, mixed> $destination Destination descriptor.
	 * @param callable(Job): Job   $publish     Conditional review to ready transition.
	 * @throws Refusal When another request holds the job, or the checkpoint cannot be opened.
	 */
	public function approve_with_checkpoint( Job $job, string $purpose, array $destination, callable $publish ): Job {
		$catalog = new PackIO( FileSite::for_current_site( true )->storage() );
		try {
			$handle = $catalog->lock( Checkpoints::CATALOG );
		} catch ( WriterBusy $e ) {
			throw new Refusal( $this->lease_busy_message( 'job:' . $job->id ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \RuntimeException $e ) {
			throw new Refusal( __( 'StageBridge could not prepare undo storage, so nothing was approved. Try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$lease = 'job:' . $job->id;
			$owner = Uuid::v4();
			if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
				throw new Refusal( $this->lease_busy_message( 'job:' . $job->id ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			try {
				$job = $this->jobs->find( $job->id );
				if ( null === $job || JobStatus::REVIEW !== $job->status ) {
					throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				// Every approval of this live site passes the catalog lock one at a time, so this check and
				// the move to ready below cannot interleave with another staging site's approval.
				$this->require_live_free( $job );
				$receipt = $job->scope[ Checkpoints::RECEIPT ] ?? null;
				if ( ! is_array( $receipt ) ) {
					$receipt                            = $this->checkpoints->receipt( $job, $purpose, CheckpointOwner::destination( $destination ), RecoverySettings::retention() );
					$job->scope[ Checkpoints::RECEIPT ] = $receipt;
					if ( ! $this->jobs->save_if_status( $job, JobStatus::REVIEW ) ) {
						throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					}
				}
				if ( ( $receipt['purpose'] ?? null ) !== $purpose || ( $receipt['destination'] ?? null ) !== CheckpointOwner::destination( $destination ) ) {
					throw new Refusal( __( 'The undo storage of this job does not match its destination, so nothing was approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				try {
					$this->checkpoints->open( $receipt );
				} catch ( \RuntimeException $e ) {
					throw new Refusal( __( 'StageBridge could not record the safety copy that lets you undo this job, so nothing was approved. Try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return $publish( $job );
			} finally {
				$this->leases->release( $lease, $owner );
			}
		} finally {
			$catalog->unlock( $handle );
		}
	}

	/**
	 * Authenticate the job's checkpoint, take its writer guard and bind it to
	 * the recovery store and the destination's file engine for this request.
	 *
	 * @param Job         $job     Approved job.
	 * @param string      $purpose Purpose its job type requires.
	 * @param SyncContext $context Context of this request.
	 * @param WorkBudget  $budget  Shared request budget.
	 * @return CheckpointBinding|null Null while another request holds the writer.
	 * @throws HostLimit When the host has no reliable local file locking.
	 * @throws \RuntimeException When ownership is missing, mismatched or unreachable.
	 */
	public function bind_checkpoint( Job $job, string $purpose, SyncContext $context, WorkBudget $budget ): ?CheckpointBinding {
		$binding = $this->open_writer( $job, $purpose, $budget );
		if ( null === $binding || ! $this->recovery instanceof RecoveryCopies ) {
			return $binding;
		}
		$this->recovery->bind( $binding );
		$files = $context->destination()->adapters()->get( FileAdapter::TYPE );
		if ( $files instanceof FileAdapter ) {
			$files->bind_vault( $binding );
		}
		return $binding;
	}

	/**
	 * Seal open checkpoints whose job already ended, for example one failed by
	 * a package expiry outside a request that held its writer. Each is sealed
	 * under its own job's writer guard. Bounded per call.
	 *
	 * @param int $limit Owners per call.
	 * @return int Checkpoints sealed.
	 */
	public function seal_terminal( int $limit = 5 ): int {
		if ( ! $this->recovery instanceof RecoveryCopies ) {
			return 0;
		}
		$wpdb   = $this->wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT c.job_id FROM %i c JOIN %i j ON j.id = c.job_id WHERE c.snapshot_type = %s AND c.storage_ref = %s AND c.status = %s AND j.status IN (%s, %s, %s) ORDER BY c.id LIMIT %d', $this->schema->table( 'snapshots' ), $this->schema->table( 'jobs' ), Checkpoints::SNAPSHOT_TYPE, Checkpoints::FORMAT_MARK, CheckpointOwner::STATUS_OPEN, JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded finalization of recovery state.
		$sealed = 0;
		foreach ( (array) $rows as $row ) {
			$job = $this->jobs->find( (int) $row['job_id'] );
			if ( null === $job || ( SyncKernel::DIRECTION_PUSH !== $job->direction && null !== $this->staging->folder_problem( $job->pair_id ) ) ) {
				// Its copies are in a staging folder that may be another site's by now.
				continue;
			}
			try {
				$binding = $this->open_writer( $job, Rollback::JOB_TYPE === $job->job_type ? CheckpointOwner::PURPOSE_RECOVERY : CheckpointOwner::PURPOSE_UNDO, RequestBudget::files( $this->clock ) );
				if ( null === $binding ) {
					continue;
				}
				try {
					$sealed += $binding->seal() ? 1 : 0;
				} finally {
					$binding->guard()->close();
					$this->binding = null;
				}
			} catch ( \RuntimeException $e ) {
				// Retried by the next cleanup; an unsealed checkpoint stays private.
				continue;
			}
		}
		return $sealed;
	}

	/**
	 * Authenticate a job's checkpoint and take its writer guard.
	 *
	 * @param Job        $job     Job.
	 * @param string     $purpose Purpose its job type requires.
	 * @param WorkBudget $budget  Budget.
	 * @return CheckpointBinding|null Null while another request holds the writer.
	 * @throws HostLimit When the host has no reliable local file locking.
	 * @throws \RuntimeException When ownership is missing, mismatched or unreachable.
	 */
	private function open_writer( Job $job, string $purpose, WorkBudget $budget ): ?CheckpointBinding {
		if ( ! $this->recovery instanceof RecoveryCopies ) {
			return null;
		}
		$owner = $this->checkpoints->reconcile( $job, $purpose );
		$this->recovery->forget();
		$reader  = $this->recovery->reader();
		$storage = $reader->storage( $owner );
		$guard   = new RequestGuard( new PackIO( $storage ), new WriterAttempts( $this->wpdb, $this->schema, $owner, $this->clock ), $job->operation_id );
		try {
			$guard->start();
		} catch ( WriterBusy $e ) {
			return null;
		} catch ( \RuntimeException $e ) {
			if ( HostLimit::is_unreliable_flock( $e ) ) {
				throw new HostLimit( __( 'This host does not provide reliable local file locking (flock) for StageBridge\'s protected storage, so undo material cannot be kept safely and nothing was changed. Ask your host to enable local file locking.', 'stagebridge' ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where shown.
			}
			throw $e;
		}
		$binding       = new CheckpointBinding( $this->wpdb, $this->schema, $owner, $storage, $guard, $budget, $reader, null, $this->clock );
		$this->binding = $binding;
		return $binding;
	}

	/**
	 * Bind the job's checkpoint, or the progress to return instead. A proven
	 * ownership mismatch or a host without reliable file locking stops the job;
	 * a database error, a failed save or a busy writer is retried as busy.
	 *
	 * @param Job         $job     Approved job.
	 * @param string      $purpose Purpose its job type requires.
	 * @param SyncContext $context Context.
	 * @param WorkBudget  $budget  Budget.
	 * @return CheckpointBinding|null|array{job: Job, processed: int, busy: bool}
	 */
	public function bind_or_report( Job $job, string $purpose, SyncContext $context, WorkBudget $budget ) {
		$busy = array(
			'job'       => $job,
			'processed' => 0,
			'busy'      => true,
		);
		try {
			$binding = $this->bind_checkpoint( $job, $purpose, $context, $budget );
		} catch ( \StageBridge\Recovery\CheckpointMismatch $e ) {
			return $this->stop( $job, __( 'StageBridge stopped before changing anything else because the undo storage of this job is missing or does not match it.', 'stagebridge' ) );
		} catch ( HostLimit $e ) {
			return $this->stop( $job, $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			return $busy;
		}
		if ( null === $binding && $this->recovery instanceof RecoveryCopies ) {
			return $busy;
		}
		return $binding;
	}

	/**
	 * The store of recovery copies this service binds checkpoints to, when it is the packed store.
	 *
	 * The recovery service must use the same one: a checkpoint bound to one store and an undo
	 * capturing into another fails every undo that keeps a copy (browser retest on 3ec3221).
	 */
	public function recovery_copies(): ?RecoveryCopies {
		return $this->recovery instanceof RecoveryCopies ? $this->recovery : null;
	}

	/**
	 * End this request's binding and release its guard.
	 *
	 * @param CheckpointBinding $binding Binding.
	 * @param SyncContext       $context Context.
	 * @param RecoveryStore     $store   Store it was bound to.
	 */
	public static function unbind_checkpoint( CheckpointBinding $binding, SyncContext $context, RecoveryStore $store ): void {
		try {
			$files = $context->destination()->adapters()->get( FileAdapter::TYPE );
			if ( $files instanceof FileAdapter ) {
				$files->bind_vault( null );
			}
			if ( $store instanceof RecoveryCopies && $store->binding() === $binding ) {
				$store->bind( null );
			}
			if ( $store instanceof RecoveryCopies ) {
				$store->bind( null );
			}
		} finally {
			$binding->guard()->close();
		}
	}

	/**
	 * Service for the running site.
	 *
	 * @param StagingService $staging Staging service.
	 * @param Clock|null     $clock   Clock, defaults to the system clock.
	 */
	public static function for_current_site( StagingService $staging, ?Clock $clock = null ): self {
		global $wpdb;
		$schema = Installer::for_wpdb( $wpdb )->schema();
		$clock  = $clock ?? new SystemClock();
		return new self( $wpdb, $schema, $staging, new RecoveryCopies( $wpdb, $schema, FileSite::for_current_site( true )->storage(), $clock ), $clock );
	}

	/**
	 * Scope groups a person can choose, with translated labels.
	 *
	 * @return array<string, string>
	 */
	public static function scopes(): array {
		return array(
			'content'  => __( 'Content: posts, pages, custom post types, terms, menus, Elementor designs and templates', 'stagebridge' ),
			'media'    => __( 'Media library records', 'stagebridge' ),
			'settings' => __( 'Selected site settings and the Elementor kit (global colors, fonts and site settings)', 'stagebridge' ),
			'files'    => __( 'Files: uploads, plugins and themes', 'stagebridge' ),
		);
	}

	/**
	 * Pairs that can push and pull from this site: active same host staging pairs stored on live.
	 *
	 * @return list<Pair>
	 */
	public function pairs(): array {
		$pairs = array();
		foreach ( $this->staging->pairs() as $pair ) {
			if ( self::deployable( $pair ) ) {
				$pairs[] = $pair;
			}
		}
		return $pairs;
	}

	/**
	 * Read the pairs table once for the reads that follow, until hold_pairs( false ). Only the background check's
	 * idle reads use it, and it turns it off before it plans (StagingService::hold_pairs()).
	 *
	 * @param bool $on Whether to hold the pairs.
	 */
	public function hold_pairs( bool $on ): void {
		$this->staging->hold_pairs( $on );
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Includes the ownership exception propagated by preflight.

	/**
	 * Start a push or pull. Planning runs in the following step() calls.
	 *
	 * Idempotent: the same operation ID returns the same job.
	 *
	 * @param int      $pair_id      Live pair ID.
	 * @param string   $direction    Push (staging to live) or pull (live to staging).
	 * @param string[] $groups       Scope groups.
	 * @param string   $operation_id Immutable operation ID chosen by the browser.
	 * @param int      $replaces     Open check of the pair this one replaces, or 0. It is cancelled first.
	 * @param string[] $origin       Who started it, as short text kept in the job scope: "source" and "initiator". Nothing else is kept.
	 * @throws Refusal When a value is invalid or another push or pull of the pair is open.
	 * @throws \LogicException When combined adapter table ownership is invalid.
	 */
	public function start( int $pair_id, string $direction, array $groups, string $operation_id, int $replaces = 0, array $origin = array() ): Job {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		if ( $this->staging->live_environment()->is_staging() ) {
			throw new Refusal( __( 'This is a staging site. Start pushes and pulls from the live site.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new Refusal( __( 'The operation ID must be a UUID.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$existing = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( self::JOB_TYPE !== $existing->job_type || $existing->pair_id !== $pair_id ) {
				throw new Refusal( __( 'The operation ID belongs to another job.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return $existing;
		}

		PluginTables::validate_classifications();
		$this->require_no_removal( $pair_id );
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair || ! self::deployable( $pair ) ) {
			throw new Refusal( __( 'Choose an active staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		// Refused when another live site made this staging site, as for a copy of live.
		$this->staging->require_own( $pair );
		$this->staging->require_folder( $pair_id );
		if ( SyncKernel::DIRECTION_PUSH !== $direction && SyncKernel::DIRECTION_PULL !== $direction ) {
			throw new Refusal( __( 'Choose push or pull.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$groups = array_values( array_unique( array_intersect( array_keys( self::GROUPS ), $groups ) ) );
		if ( array() === $groups ) {
			throw new Refusal( __( 'Choose at least one part of the site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->require_no_full_restore();
		$replaced = $this->replace( $pair_id, $replaces );
		$this->checkpoints->cancel_expired_reviews( $this->rollback, $pair_id );
		$this->drop_waiting_undos( $pair_id );
		$open = $this->jobs->latest( array_merge( self::JOB_TYPES, array( Rollback::JOB_TYPE ) ), self::OPEN, $pair_id, 1 );
		if ( array() !== $open ) {
			throw new Refusal( self::busy_message( $open[0] ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		// The staging site gets the current safety code before anything moves.
		( new SafetyRefresher( $this->staging ) )->refresh( $pair );

		$job        = new Job( $operation_id, $pair_id, $direction, (int) $this->clock->now() );
		$job->scope = array(
			'groups' => $groups,
			// What staging looked like when this check began, so Home can tell when it is out of date.
			'signal' => $this->read_signal( $pair ),
			// The StageBridge build that plans it, so a check an older build planned is dropped after an update.
			'build'  => SafetyRefresher::running_build(),
		);
		foreach ( array( 'source', 'initiator' ) as $name ) {
			if ( isset( $origin[ $name ] ) && 1 === preg_match( '/^[a-z:_-]{1,32}$/D', $origin[ $name ] ) ) {
				$job->scope[ $name ] = $origin[ $name ];
			}
		}
		if ( SyncKernel::DIRECTION_PUSH === $direction ) {
			// Other staging sites' jobs that could write to live once this check began, even ones still
			// planned or in review then: when one finishes, live changed under this review. The oldest is kept.
			$watch = 0;
			foreach ( $this->jobs->latest( self::LIVE_WRITERS, self::OPEN, 0, 20 ) as $open ) {
				if ( $open->pair_id !== $pair_id ) {
					$watch = 0 === $watch ? $open->id : min( $watch, $open->id );
				}
			}
			if ( $watch > 0 ) {
				$job->scope['live_watch'] = $watch;
			}
		}
		$job->phase  = 'plan';
		$job->status = JobStatus::PLANNING;
		if ( null !== $replaced && $replaced->direction === $direction ) {
			// The new check keeps the conflict choices of the one it replaces where nothing changed since.
			$job->scope['replaces'] = $replaced->id;
		}
		$job->metrics[ self::UNSETTLED ] = 1;
		return $this->jobs->create( $job );
	}

	/**
	 * Drop the open checks that an older StageBridge build planned, so they are planned again.
	 *
	 * Only a pull or push in planning or review: nothing was applied, so nothing is lost. A job a person
	 * approved, one that runs, a package install, an update of staging and an undo are never touched. A check
	 * that recorded no build was planned by a build before builds were recorded, so it is older too.
	 *
	 * @param string $build Key of the build running now (SafetyRefresher::running_build()).
	 * @return int How many checks were dropped.
	 */
	public function drop_checks_of_older_build( string $build ): int {
		$dropped = 0;
		foreach ( $this->staging->pairs() as $pair ) {
			foreach ( $this->jobs->latest( array( self::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair->id, 50 ) as $job ) {
				if ( ( $job->scope['build'] ?? '' ) === $build ) {
					continue;
				}
				try {
					// A person's discard: a check still planning goes even while a step holds it. An approved job is refused by the kernel.
					$this->cancel( $job->id, true );
					++$dropped;
				} catch ( Refusal $e ) {
					unset( $e ); // Approved or busy meanwhile: left as it is until the person replaces or cancels it.
				}
			}
		}
		return $dropped;
	}

	/**
	 * Whether an item of an older check is a setting each site keeps, by the same rule the Executor
	 * skips it with (PluginSettingAdapter::kept_per_site): a registered service connection name, or a
	 * name StageBridge's ledger recorded for a plugin that keeps all its settings per site. Such an item
	 * is never listed or counted, and a run skips it.
	 *
	 * @param JobItem $item    Item.
	 * @param int     $pair_id Pair.
	 */
	private function kept_setting( JobItem $item, int $pair_id ): bool {
		if ( PluginSettingAdapter::TYPE !== $item->type ) {
			return false;
		}
		$name = self::item_key( $item );
		if ( ContentPolicy::is_kept_per_site( $name ) ) {
			return true;
		}
		if ( null === $this->staging ) {
			return false;
		}
		if ( ! isset( $this->kept_ownership[ $pair_id ] ) ) {
			try {
				$this->kept_ownership[ $pair_id ] = $this->staging->sites( $pair_id )->ownership();
			} catch ( \RuntimeException | \InvalidArgumentException $e ) {
				unset( $e ); // Staging cannot be read: nothing is hidden, and a run still skips what the Executor keeps.
				return false;
			}
		}
		return $this->kept_ownership[ $pair_id ]->is_kept_per_site( $name );
	}

	/**
	 * Whether an item of an older check is a post a plugin manages by itself on either site (ManagedPosts), which
	 * the Executor skips the same way (Executor::kept_post()). Such an item is never listed or counted.
	 *
	 * Each site is read with its own local keys only: live's from its own option, staging's from staging's
	 * (PairSites::managed_posts()). The key the plan holds for a site is that site's source or destination key,
	 * by the direction of the job. A post a site manages is also known by its UUID there, so an item whose
	 * UUID is one of them is hidden even when the plan holds the other site's copy.
	 *
	 * @param JobItem $item Item.
	 * @param Job     $job  Job.
	 */
	private function kept_post( JobItem $item, Job $job ): bool {
		if ( ! ManagedPosts::keyed_by_post( $item->type ) || null === $this->staging || ! function_exists( 'get_option' ) ) {
			return false;
		}
		if ( ! isset( $this->kept_posts[ $job->pair_id ] ) ) {
			$known = array(
				'live'    => array(),
				'staging' => array(),
				'uuids'   => array(),
			);
			try {
				$sites = $this->staging->sites( $job->pair_id );
				$ids   = array(
					'live'    => array_map( 'strval', ManagedPosts::ids() ),
					'staging' => array_map( 'strval', $sites->managed_posts() ),
				);
				foreach ( $ids as $side => $keys ) {
					foreach ( $keys as $key ) {
						$known[ $side ][ $key ] = true;
					}
				}
				$known['identities'] = array( $sites->live_identities(), $sites->staging_identities() );
			} catch ( \RuntimeException | \InvalidArgumentException $e ) {
				unset( $e ); // Staging cannot be read: nothing is hidden, and a run still skips what the Executor keeps.
			}
			$this->kept_posts[ $job->pair_id ] = $known;
		}
		$known = &$this->kept_posts[ $job->pair_id ];
		if ( array() === $known['live'] && array() === $known['staging'] ) {
			return false;
		}
		if ( ! isset( $known['uuids'][ $item->type ] ) ) {
			// The UUID of the item's type for each post a site manages: a post, or the overlay derived from it.
			$known['uuids'][ $item->type ] = array();
			foreach ( (array) ( $known['identities'] ?? array() ) as $i => $identities ) {
				foreach ( array_keys( 0 === $i ? $known['live'] : $known['staging'] ) as $key ) {
					$uuid = $identities->uuid_for( $item->type, (string) $key );
					if ( null !== $uuid ) {
						$known['uuids'][ $item->type ][ $uuid ] = true;
					}
				}
			}
		}
		if ( isset( $known['uuids'][ $item->type ][ $item->uuid ] ) ) {
			return true;
		}
		$push    = SyncKernel::DIRECTION_PUSH === $job->direction;
		$staging = $push ? $item->plan_string( 'source_key' ) : $item->plan_string( 'destination_key' );
		$live    = $push ? $item->plan_string( 'destination_key' ) : $item->plan_string( 'source_key' );
		return ( null !== $staging && isset( $known['staging'][ $staging ] ) ) || ( null !== $live && isset( $known['live'][ $live ] ) );
	}

	/**
	 * Managed post writes seen when kept_posts was built (ManagedPosts::generation()).
	 *
	 * @var int
	 */
	private $kept_posts_seen = -1;

	/**
	 * Read the managed posts of each site again at the next kept_post(), if an option that names one was written since.
	 *
	 * The passes over a review (the summary, the counts, the listing) follow each other in one request, and each read
	 * the pair and both sites' options again; a write through WordPress, on either site, tells when that is stale.
	 */
	private function forget_kept_posts(): void {
		if ( ManagedPosts::generation() !== $this->kept_posts_seen ) {
			$this->kept_posts      = array();
			$this->kept_posts_seen = ManagedPosts::generation();
		}
	}

	/**
	 * Store of the incoming packages, Live's own protected storage.
	 */
	private function incoming_store(): \StageBridge\Files\IncomingPackageStore {
		if ( null === $this->incoming ) {
			$this->incoming = \StageBridge\Files\IncomingPackageStore::for_current_site( new \StageBridge\Staging\StagingInstalledPackages( $this->staging ), $this->leases, $this->clock );
		}
		return $this->incoming;
	}

	/**
	 * Free the package of an install job that is over. Nothing depends on it afterwards: an undo needs staging only.
	 *
	 * @param Job $job Job.
	 */
	private function release_package( Job $job ): void {
		if ( self::PACKAGE_INSTALL !== $job->job_type || in_array( $job->status, self::OPEN, true ) ) {
			return;
		}
		try {
			$this->incoming_store()->discard( (string) ( $job->scope['handle'] ?? '' ) );
		} catch ( \StageBridge\Files\IncomingRefused $e ) {
			unset( $e ); // Already gone, or a request still holds it: it expires by itself.
		}
	}

	/**
	 * Use another incoming package store, for tests.
	 *
	 * @param \StageBridge\Files\IncomingPackageStore $store Store.
	 */
	public function use_incoming_store( \StageBridge\Files\IncomingPackageStore $store ): void {
		$this->incoming = $store;
	}

	/**
	 * Start installing a sealed incoming package into its same host staging site (Daniel, 2026-11-20).
	 *
	 * The job is a pull limited to that one plugin or theme folder. It goes through the planner, the
	 * review, the backup copy, the package switch, the journal and Undo like any pull, with these
	 * differences. The whole folder is replaced: files the package lacks are removed after the backup.
	 * No baseline is committed, so staging counts as changed and the later push to live carries the
	 * files. Activation and options are not carried.
	 *
	 * Idempotent: the same operation ID returns the same job.
	 *
	 * @param string $handle       Handle of a sealed package of IncomingPackageStore.
	 * @param string $operation_id Immutable operation ID chosen by the browser.
	 * @throws Refusal When a value is invalid, the pair is not an active same host staging site or another job is open.
	 */
	public function start_install( string $handle, string $operation_id ): Job {
		if ( $this->staging->live_environment()->is_staging() ) {
			throw new Refusal( __( 'This is a staging site. Install updates from the live site.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new Refusal( __( 'The operation ID must be a UUID.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$existing = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( self::PACKAGE_INSTALL !== $existing->job_type || ( $existing->scope['handle'] ?? '' ) !== $handle ) {
				throw new Refusal( __( 'The operation ID belongs to another job.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return $existing;
		}

		try {
			$manifest = $this->incoming_store()->manifest( $handle );
		} catch ( \StageBridge\Files\IncomingRefused $e ) {
			throw new Refusal( $e->getMessage(), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( true !== $manifest['sealed'] ) {
			throw new Refusal( __( 'The package is not complete yet.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$pair_id = $manifest['pair_id'];
		$pair    = $this->require_installable( $pair_id );
		$this->staging->require_own( $pair );
		$this->staging->require_folder( $pair_id );

		( new SafetyRefresher( $this->staging ) )->refresh( $pair );

		$job           = new Job( $operation_id, $pair_id, SyncKernel::DIRECTION_PULL, (int) $this->clock->now() );
		$job->job_type = self::PACKAGE_INSTALL;
		$job->scope    = array(
			'groups'  => array( 'files' ),
			'signal'  => $this->read_signal( $pair ),
			'handle'  => $handle,
			'package' => ( \StageBridge\Contracts\IncomingPackages::KIND_THEME === $manifest['kind'] ? \StageBridge\Files\Location::THEMES : \StageBridge\Files\Location::PLUGINS ) . '/' . $manifest['slug'],
			'version' => $manifest['expected_version'],
			'kind'    => $manifest['kind'],
			'slug'    => $manifest['slug'],
			// The display name from the package's own header, read at seal. History and the review show it instead of the folder name.
			'name'    => (string) ( $manifest['package_name'] ?? '' ),
		);
		$job->phase  = 'plan';
		$job->status = JobStatus::PLANNING;

		$job->metrics[ self::UNSETTLED ] = 1;
		return $this->jobs->create( $job );
	}

	/**
	 * Keep staging's current folder of a plugin or theme as one zip snapshot before staging's own updater replaces it (Daniel, 2026-11-21).
	 *
	 * The job is recorded as a staging_update. The signed bridge route that calls this proves the request
	 * came from the pair's staging site and nothing more, so this writes only StageBridge records on live
	 * and the snapshot in staging's protected storage. It never changes live's content or files.
	 *
	 * Idempotent: the same pair, kind, slug, new version and request nonce return the same job. While an update of
	 * the same folder is open, any request for that folder gets that job, so no second copy is made and no check or
	 * Undo is dropped. A check nobody approved and a waiting Undo of the folder are dropped only once the copy is whole and the update starts.
	 *
	 * @param int    $pair_id     Live pair ID.
	 * @param string $kind        plugin or theme.
	 * @param string $slug        Folder name on staging.
	 * @param string $old_version Version installed on staging.
	 * @param string $new_version Version being installed, empty when not known.
	 * @param string $name        Display name.
	 * @param string $nonce       Request nonce chosen by staging.
	 * @throws Refusal When the update cannot be backed up.
	 */
	public function start_staging_update( int $pair_id, string $kind, string $slug, string $old_version, string $new_version, string $name, string $nonce ): Job {
		if ( $this->staging->live_environment()->is_staging() ) {
			throw new Refusal( __( 'This is a staging site. Updates are backed up on the live site.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$folder   = \StageBridge\Contracts\IncomingPackages::KIND_THEME === $kind ? \StageBridge\Files\Location::THEMES : \StageBridge\Files\Location::PLUGINS;
		$version  = '/^[0-9A-Za-z][0-9A-Za-z._+~-]{0,63}$/D';
		$safe     = 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $slug ) && false === strpos( $slug, '..' ) && '.' !== substr( $slug, -1 ) && ! in_array( strtolower( $slug ), array( 'stagebridge', 'stagebridge-pro' ), true );
		$versions = ( '' === $old_version || 1 === preg_match( $version, $old_version ) ) && ( '' === $new_version || 1 === preg_match( $version, $new_version ) );
		if ( ! in_array( $kind, array( \StageBridge\Contracts\IncomingPackages::KIND_PLUGIN, \StageBridge\Contracts\IncomingPackages::KIND_THEME ), true ) || ! $safe || ! $versions || 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $nonce ) ) {
			throw new Refusal( __( 'This update request is not valid.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$name         = trim( mb_substr( wp_strip_all_tags( $name ), 0, 200 ) );
		$name         = '' === $name ? $slug : $name;
		$operation_id = Uuid::derive( self::UPDATE_NAMESPACE, $pair_id . '|' . $kind . '|' . $slug . '|' . $new_version . '|' . $nonce );
		$existing     = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $existing ) {
			if ( self::STAGING_UPDATE !== $existing->job_type || $existing->pair_id !== $pair_id ) {
				throw new Refusal( __( 'The operation ID belongs to another job.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			if ( JobStatus::FAILED === $existing->status ) {
				throw new Refusal( '' !== $existing->error ? $existing->error : __( 'The backup of this update failed.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			if ( JobStatus::RUNNING !== $existing->status ) {
				throw new Refusal( __( 'This update request was already used. Start the update again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return self::backed_up( $existing );
		}
		// One open update per folder. A request with a nonce of its own gets that update, so no second copy is made and nothing else is dropped.
		$running = $this->open_staging_update( $pair_id, $folder . '/' . $slug );
		if ( null !== $running ) {
			$joined = $this->join_staging_update( self::backed_up( $running ) );
			if ( null !== $joined ) {
				return $joined;
			}
		}
		$this->refuse_too_many_staging_updates( $pair_id );

		$this->require_no_removal( $pair_id );
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair || ! self::deployable( $pair ) ) {
			throw new Refusal( __( 'Updates can only be backed up for an active staging site on this same server.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->require_no_full_restore();
		$this->checkpoints->cancel_expired_reviews( $this->rollback, $pair_id );
		// A check nobody approved and a waiting Undo of this folder make way below, but only once the update really starts.
		$this->refuse_busy_for_staging_update( $pair_id, true );

		$job             = new Job( $operation_id, $pair_id, SyncKernel::DIRECTION_PULL, (int) $this->clock->now() );
		$job->job_type   = self::STAGING_UPDATE;
		$job->scope      = array(
			'groups'  => array( 'files' ),
			'package' => $folder . '/' . $slug,
			'kind'    => $kind,
			'slug'    => $slug,
			'name'    => $name,
			'old'     => $old_version,
			'version' => $new_version,
		);
		$job->phase      = 'updating';
		$job->status     = JobStatus::RUNNING;
		$job->started_at = (int) $this->clock->now();
		$job->metrics    = array( 'staging_update' => array( 'state' => 'pending' ) );
		$budget          = RequestBudget::files( $this->clock );
		$context         = $this->context( $job, $budget );
		$files           = $context->destination()->adapters()->get( FileAdapter::TYPE );
		if ( ! $files instanceof FileAdapter || ! $files->has_package( $job->scope['package'] ) ) {
			throw new Refusal( __( 'This plugin or theme is not a folder on the staging site, so it cannot be backed up.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->preflight_staging_folder( $job );
		$job = $this->jobs->create( $job );
		try {
			$this->refuse_staging_update_beside( $job );
			$this->snapshot_staging_folder( $job );
			// The copy is whole, so the update starts now. A check nobody approved and a waiting Undo of this folder only
			// planned, so they make way, each only when nothing else stands in the way.
			$this->drop_unapproved_checks( $pair_id );
			$this->refuse_busy_for_staging_update( $pair_id, false );
			$this->drop_waiting_undos( $pair_id, $folder . '/' . $slug );
			$this->refuse_busy_for_staging_update( $pair_id, false );
		} catch ( Refusal $e ) {
			$this->fail_staging_update( $job, $e->getMessage() );
			throw $e;
		} catch ( \Throwable $e ) {
			$message = __( 'StageBridge could not keep a copy of the folder on staging.', 'stagebridge' );
			$this->fail_staging_update( $job, $message );
			throw new Refusal( $message, Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$found = $this->jobs->find( $job->id );
		return null === $found ? $job : $found;
	}

	/**
	 * The open update of a staging folder, if there is one. An overdue one settles first, so it no longer counts.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $package Folder, such as plugins/slug.
	 * @throws Refusal When another request is settling the overdue update.
	 */
	private function open_staging_update( int $pair_id, string $package ): ?Job {
		$old = (int) $this->clock->now() - self::STAGING_UPDATE_EXPIRY;
		foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::RUNNING ), $pair_id, 20 ) as $job ) {
			if ( (string) ( $job->scope['package'] ?? '' ) !== $package ) {
				continue;
			}
			if ( $job->created_at <= $old ) {
				$this->settle_staging_update( $job, 'unconfirmed', '' );
				continue;
			}
			return $job;
		}
		return null;
	}

	/**
	 * An open update staging may go ahead with: only one whose copy of the folder is whole.
	 *
	 * @param Job $job Open staging update.
	 * @throws Refusal While another request is still writing the copy.
	 */
	private static function backed_up( Job $job ): Job {
		if ( empty( $job->metrics['staging_update']['backup'] ) ) {
			throw self::still_copying();
		}
		return $job;
	}

	/**
	 * Let one more request go ahead with the open update of its folder, and note that more than one relies on its copy.
	 *
	 * What one of them says about the end may then not remove the copy: the other one may still be replacing the folder.
	 *
	 * @param Job $job Open staging update whose copy is whole.
	 * @return Job|null The update, or null when it ended in between.
	 * @throws Refusal While another request is settling it.
	 */
	private function join_staging_update( Job $job ): ?Job {
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			throw new Refusal( $this->lease_busy_message( $lease ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$job = $this->jobs->find( $job->id );
			if ( null === $job || JobStatus::RUNNING !== $job->status ) {
				return null;
			}
			if ( ! empty( $job->metrics['staging_update']['shared'] ) ) {
				return $job;
			}
			$job->metrics['staging_update']['shared'] = true;
			return $this->jobs->save_if_status( $job, JobStatus::RUNNING ) ? $job : null;
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Refuse a staging update that was stored beside an older open one of the same folder, or beyond the limit.
	 *
	 * Requests that arrive at the same moment all pass the checks made before the job is stored. The oldest goes ahead.
	 *
	 * @param Job $job Staging update, just stored.
	 * @throws Refusal When it has to make way.
	 */
	private function refuse_staging_update_beside( Job $job ): void {
		// A Reconnect that began after the first look ends what is stored, so nothing may be stored behind its back.
		$this->require_not_reconnecting();
		$old   = (int) $this->clock->now() - self::STAGING_UPDATE_EXPIRY;
		$older = 0;
		foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::RUNNING ), $job->pair_id, 50 ) as $open ) {
			if ( $open->id >= $job->id || $open->created_at <= $old ) {
				continue;
			}
			if ( (string) ( $open->scope['package'] ?? '' ) === $job->scope['package'] ) {
				throw self::still_copying();
			}
			++$older;
		}
		if ( $older >= self::staging_update_open_max() ) {
			throw self::too_many_staging_updates();
		}
	}

	/**
	 * What a second request reads while the copy of its folder is being written.
	 */
	private static function still_copying(): Refusal {
		return new Refusal( __( 'Live is still keeping a copy of this plugin or theme. Try the update again in a minute.', 'stagebridge' ), Refusal::CONFLICT );
	}

	/**
	 * What a request beyond the limit reads. An update nobody finished counts until it is overdue, so it names the longest wait.
	 */
	private static function too_many_staging_updates(): Refusal {
		return new Refusal( __( 'Too many plugin or theme updates of this staging site are still open. Wait until they have finished, 10 minutes at most, then start this update again.', 'stagebridge' ), Refusal::CONFLICT );
	}

	/**
	 * Most staging updates of one staging site open at once.
	 */
	private static function staging_update_open_max(): int {
		/**
		 * Most staging updates of one staging site open at once. The default suits a site that updates in small batches.
		 *
		 * @param int $max Cap.
		 */
		return max( 1, (int) apply_filters( 'stagebridge_staging_update_open_max', self::STAGING_UPDATE_OPEN_MAX ) );
	}

	/**
	 * Refuse a staging update while a pull, push, install or undo of staging's files is open. Other staging updates may run: each keeps its own folder.
	 *
	 * @param int  $pair_id   Pair ID.
	 * @param bool $droppable Whether a check nobody approved still counts as making way, before the update starts and drops it.
	 * @throws Refusal When something open stands in the way.
	 */
	private function refuse_busy_for_staging_update( int $pair_id, bool $droppable ): void {
		$open = null;
		foreach ( $this->jobs->latest( array( self::JOB_TYPE, self::PACKAGE_INSTALL ), self::OPEN, $pair_id, 10 ) as $job ) {
			if ( $droppable && self::JOB_TYPE === $job->job_type && in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true ) ) {
				continue;
			}
			$open = $job;
			break;
		}
		if ( null === $open ) {
			foreach ( $this->jobs->latest( array( Rollback::JOB_TYPE ), self::OPEN, $pair_id, 20 ) as $undo ) {
				// A folder Undo that only waits for review does not touch this folder, or is dropped when it is of this folder.
				if ( ! empty( $undo->scope['folder'] ) && in_array( $undo->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true ) ) {
					continue;
				}
				$open = $undo;
				break;
			}
		}
		if ( null !== $open ) {
			throw new Refusal( self::busy_message( $open ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Refuse a new staging update when this pair already has the most open updates allowed. Only non-overdue running
	 * updates count: an overdue one is dead and is settled by {@see open_staging_update()} or the background settler.
	 *
	 * @param int $pair_id Pair ID.
	 * @throws Refusal When the pair is at the cap.
	 */
	private function refuse_too_many_staging_updates( int $pair_id ): void {
		$old  = (int) $this->clock->now() - self::STAGING_UPDATE_EXPIRY;
		$open = 0;
		foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::RUNNING ), $pair_id, 50 ) as $job ) {
			if ( $job->created_at > $old ) {
				++$open;
			}
		}
		if ( $open >= self::staging_update_open_max() ) {
			throw self::too_many_staging_updates();
		}
	}

	/**
	 * Hard limits of the folder StageBridge keeps before staging updates it. An update package live fetches for staging is held to the same limits.
	 *
	 * @return array{bytes: int, files: int}
	 */
	public static function backup_limits(): array {
		/**
		 * Most bytes and files of one plugin or theme folder StageBridge keeps before staging updates it.
		 *
		 * @param array{bytes: int, files: int} $limits Limits.
		 */
		$limits = (array) apply_filters(
			'stagebridge_staging_update_backup_limits',
			array(
				'bytes' => 268435456,
				'files' => 20000,
			)
		);
		return array(
			'bytes' => max( 1, (int) $limits['bytes'] ),
			'files' => max( 1, (int) $limits['files'] ),
		);
	}

	/**
	 * Count staging's folder cheaply, without hashing, and refuse before anything is kept when it clearly cannot be kept in one request.
	 *
	 * The snapshot is written in one request, so the work is estimated from the bytes: an uncompressed zip costs about
	 * one second for each 15 MB on shared hosting (filter stagebridge_staging_update_snapshot_rate, in bytes per
	 * second). The estimate has to fit the request's seconds minus a safety margin. A folder that would not is
	 * refused, not started.
	 *
	 * @param Job $job Staging update job, not stored yet.
	 * @throws Refusal When the folder is too large.
	 */
	private function preflight_staging_folder( Job $job ): void {
		$limits = self::backup_limits();
		$site   = $this->staging->sites( $job->pair_id )->staging_files();
		$dir    = $site->locations()->absolute( (string) $job->scope['package'], $site->fs() );
		$files  = 0;
		$bytes  = 0;
		try {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $entry ) {
				if ( $entry instanceof \SplFileInfo && $entry->isFile() ) {
					++$files;
					$bytes += (int) $entry->getSize();
					if ( $files > $limits['files'] || $bytes > $limits['bytes'] ) {
						throw new Refusal( __( 'This plugin or theme is too large for StageBridge to keep a copy, so the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					}
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			unset( $e );
		}
		/**
		 * Bytes per second StageBridge assumes it can write when it keeps a folder as a snapshot.
		 *
		 * @param int $rate Bytes per second.
		 */
		$rate   = max( 1, (int) apply_filters( 'stagebridge_staging_update_snapshot_rate', 15728640 ) );
		$budget = max( 1.0, RequestBudget::values()['seconds'] - RequestBudget::HEADROOM_SECONDS );
		if ( $bytes / $rate > $budget ) {
			throw new Refusal( __( 'This plugin or theme is too large to be kept within the time this server allows one request, so the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Keep staging's folder as one zip in staging's protected storage, and record it on the job.
	 *
	 * Only a snapshot that was written, closed and verified sets backup to complete. An older snapshot of the same
	 * folder is removed later, when this update is known to have changed the folder.
	 *
	 * @param Job $job Staging update job, running.
	 * @throws Refusal When the folder is too large or cannot be kept.
	 * @throws \RuntimeException When the job is gone.
	 */
	private function snapshot_staging_folder( Job $job ): void {
		if ( ! FolderSnapshot::supported() ) {
			throw new Refusal( __( 'This server cannot keep a copy of the folder (the zip extension is missing), so the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$limits   = self::backup_limits();
		$snapshot = $this->folder_snapshot( $job->pair_id );
		try {
			$record = $snapshot->create( (string) $job->scope['package'], $job->operation_id, RecoverySettings::retention(), $limits['files'], $limits['bytes'] );
		} catch ( \OverflowException $e ) {
			throw new Refusal( __( 'This plugin or theme is too large for StageBridge to keep a copy, so the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \UnexpectedValueException $e ) {
			throw new Refusal( __( 'A file of this plugin or theme is changing right now, so StageBridge cannot keep a reliable copy. Try again in a moment.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \StageBridge\Files\UnsafePath $e ) {
			throw new Refusal( __( 'This plugin or theme contains a symbolic link, which StageBridge does not follow, so it cannot keep a whole copy and the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \StageBridge\Staging\SnapshotUnreadable $e ) {
			throw new Refusal( $e->getMessage() . ' ' . __( 'StageBridge cannot keep a whole copy, so the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \StageBridge\Storage\StorageFull $e ) {
			throw new Refusal( __( 'There is not enough room in StageBridge\'s private storage to keep a copy of this plugin or theme, so the update was not started.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$whole = $this->jobs->find( $job->id );
		if ( null === $whole ) {
			throw new \RuntimeException( 'The job is gone.' );
		}
		$whole->scope['snapshot']                   = $record;
		$whole->metrics['staging_update']['backup'] = 'complete';
		if ( JobStatus::RUNNING !== $whole->status || ! $this->jobs->save_if_status( $whole, JobStatus::RUNNING ) ) {
			// Reconnect, or the time limit, ended this update while the copy was written. Without a record there is no Undo, so staging may not go ahead.
			$snapshot->delete( $record );
			throw new Refusal( __( 'This update was ended on live before its copy was complete, so it was not started. Start the update again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * The snapshot store of a pair's staging site.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function folder_snapshot( int $pair_id ): FolderSnapshot {
		return new FolderSnapshot( $this->staging->sites( $pair_id )->staging_files() );
	}

	/**
	 * Whether the staging site of a pair still exists.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function pair_exists( int $pair_id ): bool {
		return $this->staging->pair_exists( $pair_id );
	}

	/**
	 * Whether Undo of a staging update can run: ok, none (nothing to undo), gone (the staging site was removed), newer (a newer update of the folder comes first) or expired (the snapshot is no longer kept).
	 *
	 * @param Job $job Staging update job.
	 */
	public function staging_undo_state( Job $job ): string {
		if ( self::STAGING_UPDATE !== $job->job_type || empty( $job->scope['snapshot'] ) || empty( $job->metrics['staging_update']['backup'] ) || ! in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::FAILED ), true ) || (int) ( $job->metrics['staging_update']['changed'] ?? 0 ) < 1 ) {
			return 'none';
		}
		if ( ! $this->pair_exists( $job->pair_id ) ) {
			return 'gone';
		}
		foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::COMPLETED, JobStatus::FAILED ), $job->pair_id, 50 ) as $other ) {
			// Only a newer update that changed the folder and still holds its snapshot comes first.
			if ( $other->id > $job->id && ( $other->scope['package'] ?? '' ) === ( $job->scope['package'] ?? null ) && (int) ( $other->metrics['staging_update']['changed'] ?? 0 ) >= 1 && ! empty( $other->scope['snapshot'] ) && ! $this->fully_undone( $other ) && $this->snapshot_kept( $other ) ) {
				return 'newer';
			}
		}
		return $this->snapshot_kept( $job ) ? 'ok' : 'expired';
	}

	/**
	 * Whether a staging update still holds its snapshot.
	 *
	 * @param Job $job Staging update job.
	 */
	private function snapshot_kept( Job $job ): bool {
		try {
			return $this->folder_snapshot( $job->pair_id )->available( (array) ( $job->scope['snapshot'] ?? array() ) );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Record that the backup of an update failed, and stop it holding anything.
	 *
	 * An update another request was allowed to join in the meantime stays open with its copy: that request may be
	 * replacing the folder, and says how it ended itself, or the time limit settles it.
	 *
	 * @param Job    $job     Staging update job.
	 * @param string $message Why, in words for a person.
	 */
	private function fail_staging_update( Job $job, string $message ): void {
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			// Another request joins it or settles it right now, so it may rely on the copy.
			return;
		}
		try {
			$job = $this->jobs->find( $job->id ) ?? $job;
			if ( in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::FAILED, JobStatus::PARTIAL ), true ) || ! empty( $job->metrics['staging_update']['shared'] ) ) {
				return;
			}
			$job->status                    = JobStatus::FAILED;
			$job->phase                     = 'failed';
			$job->error                     = $message;
			$job->finished_at               = (int) $this->clock->now();
			$job->metrics['staging_update'] = array(
				'state'   => 'backup_failed',
				'message' => $message,
			);
			$this->jobs->save( $job );
			if ( ! empty( $job->scope['snapshot'] ) ) {
				$this->folder_snapshot( $job->pair_id )->delete( (array) $job->scope['snapshot'] );
			}
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Say how an update on staging ended, and settle the job from what staging holds now.
	 *
	 * Idempotent: a settled job is returned as it is. The outcome only labels the job: Undo puts
	 * back the whole snapshot of the folder, never what the caller says.
	 *
	 * @param int    $pair_id      Live pair ID.
	 * @param string $operation_id Operation ID of the staging update.
	 * @param bool   $success      Whether WordPress reported the update as installed.
	 * @param string $message      Why it failed, when it did.
	 * @param bool   $mismatch     Whether WordPress wrote another folder than the one backed up.
	 * @throws Refusal When there is no such update for this pair.
	 */
	public function finish_staging_update( int $pair_id, string $operation_id, bool $success, string $message = '', bool $mismatch = false ): Job {
		$job = Uuid::is_valid( $operation_id ) ? $this->jobs->find_by_operation( $operation_id ) : null;
		if ( null === $job || self::STAGING_UPDATE !== $job->job_type || $job->pair_id !== $pair_id ) {
			throw new Refusal( __( 'This update does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$message = trim( mb_substr( wp_strip_all_tags( $message ), 0, 300 ) );
		return $this->settle_staging_update( $job, $mismatch ? 'mismatch' : ( $success ? 'installed' : 'failed' ), $message );
	}

	/**
	 * Settle every staging update that never heard how it ended, once it is old enough.
	 *
	 * An unfinished update counts as unconfirmed: its row appears in History with Undo from its backup.
	 * Bounded by a count and by half the request's time. Reads one query when there is nothing to settle.
	 *
	 * @param int $max Most jobs to settle in this call.
	 */
	public function settle_staging_updates( int $max = 1 ): void {
		$old     = (int) $this->clock->now() - self::STAGING_UPDATE_EXPIRY;
		$started = microtime( true );
		$limit   = RequestBudget::values()['seconds'] / 2;
		$done    = 0;
		foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::RUNNING ), 0, 10 ) as $job ) {
			if ( $done >= $max || microtime( true ) - $started > $limit ) {
				return;
			}
			if ( $job->created_at > $old ) {
				continue;
			}
			try {
				$this->settle_staging_update( $job, 'unconfirmed', '' );
				++$done;
			} catch ( \Throwable $e ) {
				continue; // Tried again by the next request.
			}
		}
	}

	/**
	 * Set how an update ended. The snapshot taken at prepare is the Undo, so nothing is compared or copied here.
	 *
	 * @param Job    $job     Staging update job.
	 * @param string $outcome installed, failed or unconfirmed.
	 * @param string $message Why it failed.
	 * @throws Refusal When another request is settling it.
	 */
	private function settle_staging_update( Job $job, string $outcome, string $message ): Job {
		if ( JobStatus::RUNNING !== $job->status ) {
			return $job;
		}
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			throw new Refusal( $this->lease_busy_message( 'job:' . $job->id ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$job = $this->jobs->find( $job->id ) ?? $job;
			if ( JobStatus::RUNNING !== $job->status ) {
				return $job;
			}
			$shared = ! empty( $job->metrics['staging_update']['shared'] );
			if ( $shared && 'mismatch' === $outcome ) {
				// Another request goes ahead with this copy too, so it stays. Undo puts the whole folder back, whoever replaced it.
				$outcome = 'unconfirmed';
			}
			if ( empty( $job->metrics['staging_update']['backup'] ) || 'mismatch' === $outcome ) {
				// A backup that stopped halfway, or an update that landed in another folder: no entry may be made, so Undo never deletes or restores on a guess.
				$why                            = 'mismatch' === $outcome ? __( 'WordPress wrote the update into another folder than the one StageBridge backed up.', 'stagebridge' ) : __( 'The backup did not finish.', 'stagebridge' );
				$job->status                    = JobStatus::FAILED;
				$job->phase                     = 'done';
				$job->error                     = $why;
				$job->finished_at               = (int) $this->clock->now();
				$job->metrics['staging_update'] = array(
					'state'   => 'mismatch' === $outcome ? 'mismatch' : 'backup_incomplete',
					'message' => $why,
					'changed' => 0,
				);
				$this->jobs->save_if_status( $job, JobStatus::RUNNING );
				if ( ! empty( $job->scope['snapshot'] ) ) {
					$this->folder_snapshot( $job->pair_id )->delete( (array) $job->scope['snapshot'] );
				}
				return $this->jobs->find( $job->id ) ?? $job;
			}
			// The outcome only labels the job: what Undo puts back is the whole snapshot, and whether the folder changed is
			// read from the folder with one cheap look at counts, sizes and times, never taken from the caller.
			$kept    = null;
			$differs = true;
			try {
				$kept    = $this->pair_exists( $job->pair_id ) ? $this->folder_snapshot( $job->pair_id ) : null;
				$differs = null === $kept || $kept->differs( (string) $job->scope['package'], (array) $job->scope['snapshot'] );
			} catch ( \Throwable $e ) {
				// The snapshots are kept on the staging site: one that is gone took them along, and one that cannot be read
				// now keeps them until they expire. Neither may hold the update open, because live waits for it.
				$kept = null;
			}
			// An update that ended and left the folder as it was needs no Undo. One that never said so, or whose copy another
			// request relies on, may still replace the folder, so its copy stays.
			$changed = $differs || $shared || 'unconfirmed' === $outcome ? 1 : 0;
			if ( 0 === $changed && null !== $kept ) {
				$kept->delete( (array) $job->scope['snapshot'] );
			}
			if ( $changed > 0 && null !== $kept ) {
				// Only an update that changed the folder gives up the older snapshots of it. Until then the older one is the
				// Undo that counts, and only a copy that holds the very same folder as this one is one too many.
				foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::COMPLETED, JobStatus::FAILED ), $job->pair_id, 200 ) as $older ) {
					if ( $older->id > $job->id || ( $older->scope['package'] ?? '' ) !== $job->scope['package'] || empty( $older->scope['snapshot'] ) ) {
						continue;
					}
					if ( $differs || hash_equals( (string) ( $job->scope['snapshot']['signature'] ?? '' ), (string) ( $older->scope['snapshot']['signature'] ?? '-' ) ) ) {
						$kept->delete( (array) $older->scope['snapshot'] );
					}
				}
			}
			$job->status      = 'failed' === $outcome ? JobStatus::FAILED : JobStatus::COMPLETED;
			$job->phase       = 'done';
			$job->finished_at = (int) $this->clock->now();
			if ( 'failed' === $outcome ) {
				$job->error = '' !== $message ? $message : __( 'The update did not finish on staging.', 'stagebridge' );
			}
			$job->metrics['staging_update'] = array(
				'state'   => $outcome,
				'message' => $message,
				'changed' => $changed,
				'backup'  => 'complete',
			);
			$this->jobs->save_if_status( $job, JobStatus::RUNNING );
			return $this->jobs->find( $job->id ) ?? $job;
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Note on both sites that this live site works with the staging site of an approved job. The approval stands without it.
	 *
	 * @param Job $job Approved push, pull or update.
	 */
	public function note_use( Job $job ): void {
		try {
			$this->staging->note_use( $job->pair_id );
		} catch ( \Exception $e ) {
			\StageBridge\DebugLog::write( sprintf( 'StageBridge could not note the use of staging site %d (%s).', $job->pair_id, get_class( $e ) ) );
		}
	}

	/**
	 * Refuse unless a package can be installed into the pair's staging site now.
	 *
	 * The same checks start_install() makes, so a caller can refuse before it spends work on a package.
	 *
	 * @param int $pair_id Pair ID.
	 * @return Pair The pair.
	 * @throws Refusal When the pair is not an active same host staging site or another job is open.
	 */
	public function require_installable( int $pair_id ): Pair {
		$this->require_no_removal( $pair_id );
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair || ! self::deployable( $pair ) ) {
			throw new Refusal( __( 'Packages can only be installed into an active staging site on this same server.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->require_no_full_restore();
		$this->checkpoints->cancel_expired_reviews( $this->rollback, $pair_id );
		$this->drop_unapproved_checks( $pair_id );
		$open = $this->jobs->latest( array_merge( self::JOB_TYPES, array( Rollback::JOB_TYPE ) ), self::OPEN, $pair_id, 1 );
		if ( array() !== $open ) {
			throw new Refusal( self::busy_message( $open[0] ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $pair;
	}

	/**
	 * An Undo someone started and left waiting for review changed nothing. Like an unapproved check it makes way.
	 *
	 * An approved or running Undo is never touched, and neither is one another request is still planning.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $package Only the Undos of this plugin or theme folder, such as plugins/slug, when a staging update starts. Empty drops them all.
	 */
	public function drop_waiting_undos( int $pair_id, string $package = '' ): void {
		foreach ( $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, 20 ) as $undo ) {
			if ( '' !== $package ) {
				$update = empty( $undo->scope['folder'] ) ? null : $this->job( (int) ( $undo->scope['deployment'] ?? 0 ) );
				if ( null === $update || (string) ( $update->scope['package'] ?? '' ) !== $package ) {
					continue;
				}
			}
			try {
				$cancelled = $this->rollback->cancel( $undo->id, __( 'Cancelled because another change started. Nothing was changed.', 'stagebridge' ) );
			} catch ( \LogicException $e ) {
				continue;
			}
			$this->clean_up_cancelled( $cancelled );
		}
	}

	/**
	 * The open work that stands in the way of reconnecting a staging site, and what only looked.
	 *
	 * A pull, push, update, undo, backup or restore that was approved or is running blocks it, and so does a
	 * restore of the whole site or a staging site being made or removed. A check or an update or undo still
	 * waiting for review only planned: it never changed anything and is dropped after the reconnect. An open
	 * staging update does not block: Reconnect ends it (endable) once it has made a new secret.
	 *
	 * @param int $pair_id Live pair ID.
	 * @return array{blocking: ?Job, droppable: list<Job>, endable: list<Job>}
	 */
	public function reconnect_state( int $pair_id ): array {
		$droppable = array();
		$endable   = array();
		$types     = array_merge( self::JOB_TYPES, \StageBridge\Recovery\RecoveryService::JOB_TYPES );
		foreach ( $this->jobs->latest( $types, self::OPEN, 0, 50 ) as $job ) {
			if ( $job->pair_id !== $pair_id && 0 !== $job->pair_id ) {
				continue;
			}
			if ( self::PACKAGE_INSTALL === $job->job_type && JobStatus::REVIEW === $job->status ) {
				// An update waiting for review keeps the package that was uploaded for it: left as it is.
				continue;
			}
			if ( self::STAGING_UPDATE === $job->job_type ) {
				// An open staging update only waits for a signed request that will not come once Reconnect makes a new
				// secret, so Reconnect ends it instead of being blocked by it. Its backup copy is kept as an Undo.
				$endable[] = $job;
				continue;
			}
			$only_planned = in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true ) && in_array( $job->job_type, array( self::JOB_TYPE, self::PACKAGE_INSTALL, Rollback::JOB_TYPE ), true );
			if ( ! $only_planned ) {
				return array(
					'blocking'  => $job,
					'droppable' => array(),
					'endable'   => array(),
				);
			}
			$droppable[] = $job;
		}
		return array(
			'blocking'  => null,
			'droppable' => $droppable,
			'endable'   => $endable,
		);
	}

	/**
	 * End every open staging update of a pair, keeping each whole backup as an Undo. Reconnect calls this after it has
	 * made a new secret, so a signed update in flight can no longer finish. Staging's own plugin or theme folder is
	 * never touched here: only live's record of the update ends. A copy that was finished stays as the Undo, so the
	 * folder can still be put back; a copy that never finished is dropped, and the request that writes it refuses the update.
	 *
	 * @param int $pair_id Pair ID.
	 * @return int How many updates were ended.
	 */
	public function end_open_staging_updates( int $pair_id ): int {
		$ended = 0;
		foreach ( $this->jobs->latest( array( self::STAGING_UPDATE ), array( JobStatus::RUNNING ), $pair_id, 50 ) as $job ) {
			try {
				$this->settle_staging_update( $job, 'unconfirmed', '' );
				++$ended;
			} catch ( \Throwable $e ) {
				continue; // A later request or the background settler takes it.
			}
		}
		return $ended;
	}

	/**
	 * Drop the checks and waiting undos that only planned, with the paths a person has to drop them: they no longer
	 * match the staging site Reconnect just saved, and Home checks again afterwards.
	 *
	 * Uses the same discard and cancel paths as every other screen. Anything that cannot be dropped now stays and
	 * is outdated like any older check.
	 *
	 * @param int $pair_id Live pair ID.
	 * @return int How many were dropped.
	 */
	public function drop_planned_for_reconnect( int $pair_id ): int {
		$dropped = 0;
		$undos   = 0;
		foreach ( $this->reconnect_state( $pair_id )['droppable'] as $job ) {
			if ( Rollback::JOB_TYPE === $job->job_type ) {
				++$undos;
				continue;
			}
			try {
				$this->cancel( $job->id, true );
				++$dropped;
			} catch ( \Exception $e ) {
				// Whatever cannot be dropped now stays and is outdated like any older check.
				continue;
			}
		}
		if ( $undos > 0 ) {
			// An undo waiting for review changed nothing: the same path every new check takes.
			try {
				$this->drop_waiting_undos( $pair_id );
			} catch ( \Exception $e ) {
				// Count only what is gone.
				return $dropped + $undos - $this->waiting_undos( $pair_id );
			}
			$dropped += $undos - $this->waiting_undos( $pair_id );
		}
		return $dropped;
	}

	/**
	 * How many undos of a pair still wait for review.
	 *
	 * @param int $pair_id Pair ID.
	 */
	private function waiting_undos( int $pair_id ): int {
		$count = 0;
		foreach ( $this->reconnect_state( $pair_id )['droppable'] as $job ) {
			if ( Rollback::JOB_TYPE === $job->job_type ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * A check nobody approved, such as the one Home prepares by itself, only looked. It makes way and Home prepares a fresh one later.
	 *
	 * @param int $pair_id Pair ID.
	 */
	private function drop_unapproved_checks( int $pair_id ): void {
		foreach ( $this->jobs->latest( array( self::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, 5 ) as $check ) {
			try {
				$this->cancel( $check->id, true );
			} catch ( Refusal $e ) {
				continue;
			}
		}
	}

	/**
	 * What to tell a person whose pull, push or update is blocked by another open job, naming an update when that is what it is.
	 *
	 * @param Job $open The open job.
	 */
	public static function busy_message( Job $open ): string {
		if ( self::PACKAGE_INSTALL === $open->job_type ) {
			return self::install_busy_message( $open );
		}
		if ( self::STAGING_UPDATE === $open->job_type ) {
			return __( 'Staging is updating a plugin or theme right now. Try again when it has finished.', 'stagebridge' );
		}
		if ( self::JOB_TYPE === $open->job_type && JobStatus::PLANNING === $open->status ) {
			// Only a check, such as the one the server runs in the background: nothing is being copied.
			return __( 'StageBridge is checking for changes right now. Nothing is being copied. Try again when the check has finished.', 'stagebridge' );
		}
		if ( self::JOB_TYPE === $open->job_type && JobStatus::REVIEW === $open->status ) {
			return __( 'A finished check is waiting for review. Reload this page to see it.', 'stagebridge' );
		}
		return __( 'This staging site already has a push, pull or undo in progress. Finish or cancel it first.', 'stagebridge' );
	}

	/**
	 * The sentence that names the update blocking a pull, a push or a premium update.
	 *
	 * @param Job $install An open package install.
	 */
	public static function install_busy_message( Job $install ): string {
		$name = trim( (string) ( $install->scope['name'] ?? '' ) );
		$name = '' !== $name ? $name : (string) ( $install->scope['slug'] ?? '' );
		if ( JobStatus::REVIEW === $install->status ) {
			/* translators: %s: plugin or theme name. */
			return sprintf( __( 'An update of %s is waiting for review on staging. Review it or cancel it first.', 'stagebridge' ), $name );
		}
		/* translators: %s: plugin or theme name. */
		return sprintf( __( 'An update of %s is being installed on staging. Wait for it to finish, or cancel it first.', 'stagebridge' ), $name );
	}

	/**
	 * Cancel the check a new check replaces, for example one Home prepared long ago.
	 *
	 * @param int $pair_id  Pair of the new check.
	 * @param int $replaces Job ID, or 0.
	 * @return Job|null The replaced job.
	 * @throws Refusal When it is not a check of this staging site or was already approved.
	 */
	private function replace( int $pair_id, int $replaces ): ?Job {
		if ( $replaces < 1 ) {
			return null;
		}
		$old = $this->job( $replaces );
		if ( null !== $old && self::JOB_TYPE !== $old->job_type ) {
			throw new Refusal( self::busy_message( $old ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( null === $old || $old->pair_id !== $pair_id ) {
			throw new Refusal( __( 'The check to replace belongs to another staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return JobStatus::CANCELLED === $old->status ? $old : $this->cancel( $old->id );
	}

	/**
	 * Items of the check being planned, each with the item of the replaced check for the same resource (null when it had none).
	 *
	 * The replaced check's items are read 200 at a time in one statement, not one statement for each item.
	 *
	 * @param int      $from  Replaced check.
	 * @param iterable $items Items of the new check.
	 * @phpstan-param iterable<int, JobItem> $items
	 * @return \Generator<int, array{0: JobItem, 1: JobItem|null}>
	 */
	private function with_replaced( int $from, iterable $items ): \Generator {
		$batch = array();
		foreach ( $items as $item ) {
			$batch[] = $item;
			if ( count( $batch ) >= 200 ) {
				yield from $this->pair_replaced( $from, $batch );
				$batch = array();
			}
		}
		yield from $this->pair_replaced( $from, $batch );
	}

	/**
	 * Pair items with the replaced check's items.
	 *
	 * @param int       $from  Replaced check.
	 * @param JobItem[] $batch Items.
	 * @return \Generator<int, array{0: JobItem, 1: JobItem|null}>
	 */
	private function pair_replaced( int $from, array $batch ): \Generator {
		if ( array() === $batch ) {
			return;
		}
		$old = $this->jobs->items_by_uuids(
			$from,
			array_map(
				static function ( JobItem $item ): string {
					return $item->uuid;
				},
				$batch
			)
		);
		foreach ( $batch as $item ) {
			yield array( $item, $old[ $item->uuid ] ?? null );
		}
	}

	/**
	 * Whether a post that would be removed holds a visitor comment the replaced check did not count, as
	 * Executor::delete() asks for a comment that came after the review.
	 *
	 * @param JobItem $old  Item of the replaced check.
	 * @param JobItem $item The same item in the new check.
	 */
	private static function commented_since( JobItem $old, JobItem $item ): bool {
		return (int) ( $item->plan['visitor_comments'] ?? 0 ) > (int) ( $old->plan['visitor_comments'] ?? 0 )
			|| (int) ( $item->plan['newest_comment'] ?? 0 ) > (int) ( $old->plan['newest_comment'] ?? 0 );
	}

	/**
	 * Copy the conflict choices and the changes left for later of the replaced
	 * check onto a check that just finished planning.
	 *
	 * A choice is kept only for the same item with the same source,
	 * destination and baseline. Anything that changed since is asked again.
	 *
	 * @param Job $job Check in review.
	 */
	private function carry_decisions( Job $job ): void {
		$from = (int) ( $job->scope['replaces'] ?? 0 );
		if ( $from < 1 ) {
			return;
		}
		// A file group a plugin changed by itself, ticked in the replaced check, is ticked again first,
		// so the choices made for its files changed on both sites are carried below like any other.
		$own = array();
		foreach ( $this->with_replaced( $from, $this->jobs->each_item( $job->id, array( 'self_changed' ) ) ) as list( $item, $old ) ) {
			if ( empty( $item->plan['self_changed'] ) || empty( $item->plan['deferred'] ) || ! empty( $item->plan['self_ignored'] ) ) {
				continue;
			}
			$same = null !== $old && empty( $old->plan['deferred'] ) && ( '' === $old->conflict_type || ! empty( $item->plan['held'] ) );
			foreach ( array( 'source_fingerprint', 'destination_fingerprint', 'baseline_fingerprint' ) as $key ) {
				$same = $same && $old->plan_string( $key ) === $item->plan_string( $key );
			}
			$own[ self::package( $item ) ][] = $same;
		}
		foreach ( $own as $package => $same ) {
			if ( ! in_array( false, $same, true ) ) {
				try {
					$this->set_files( $job, (string) $package, true );
				} catch ( \LogicException $e ) {
					continue;
				}
			}
		}

		// A generated uploads folder keeps a tick only if every candidate is unchanged.
		$folders = array();
		foreach ( $this->with_replaced( $from, empty( $job->metrics['generated_media_unavailable'] ) ? $this->jobs->each_item( $job->id, array( 'generated' ) ) : array() ) as list( $item, $old ) ) {
			if ( empty( $item->plan['generated'] ) ) {
				continue;
			}
			// Ticked before staging closed the folder: the person did not know it, so it waits for a new tick.
			$same = null !== $old && ! empty( $old->plan['generated'] ) && empty( $old->plan['deferred'] ) && $old->plan_string( 'closed' ) === $item->plan_string( 'closed' );
			foreach ( array( 'source_fingerprint', 'destination_fingerprint', 'baseline_fingerprint' ) as $key ) {
				$same = $same && $old->plan_string( $key ) === $item->plan_string( $key );
			}
			$folders[ Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) ) ][] = $same;
		}
		foreach ( $folders as $folder => $same ) {
			if ( ! in_array( false, $same, true ) ) {
				$this->defer_folder( $job->id, (string) $folder, false );
			}
		}

		// The conflicts are read first, as before: resolving one never changes which others are asked.
		foreach ( $this->with_replaced( $from, iterator_to_array( $this->jobs->each_item( $job->id, array(), true ), false ) ) as list( $item, $old ) ) {
			if ( '' === $item->conflict_type ) {
				continue;
			}
			$resolution = null === $old ? '' : (string) $old->plan_string( 'resolution' );
			if ( '' === $resolution || $old->conflict_type !== $item->conflict_type ) {
				continue;
			}
			foreach ( array( 'source_fingerprint', 'destination_fingerprint', 'baseline_fingerprint' ) as $key ) {
				if ( $old->plan_string( $key ) !== $item->plan_string( $key ) ) {
					continue 2;
				}
			}
			if ( in_array( $resolution, array( Resolution::KEEP_SOURCE, Resolution::CONFIRM_DELETION ), true ) && self::commented_since( $old, $item ) ) {
				// The person chose to remove the post with the comments of that moment, not with this one.
				continue;
			}
			try {
				$this->kernel->resolve( $job->id, $item->uuid, $resolution );
			} catch ( \InvalidArgumentException $e ) {
				// A choice this conflict no longer allows is asked again.
				continue;
			}
		}

		// Changes left for later stay unticked, also when they changed since: a person's choice is
		// never undone silently. One that changed is named in the review (metrics kept_back).
		// A plugin or theme moves as a whole, so it stays unticked when any of its items was.
		$later    = array();
		$packages = array();
		$ticked   = array();
		$kept     = array();
		$fields   = array();
		$removals = array();
		// Removal rows ticked again through defer(), which moves an image's files with it.
		$rows_ticked = array();
		foreach ( $this->with_replaced( $from, $this->jobs->each_item( $job->id ) ) as list( $item, $old ) ) {
			if ( ! empty( $item->plan['self_changed'] ) || ! empty( $item->plan['generated'] ) ) {
				// Handled above, as a group.
				continue;
			}
			if ( ( ! empty( $item->plan['secret'] ) || ! empty( $item->plan['limited'] ) ) && ! empty( $item->plan['deferred'] ) ) {
				// A setting that looks secret, or a page that would be open to everyone, starts unticked. One a person ticked in the replaced check stays ticked.
				// A row without the mark, or held with its plugin, was never asked about, so it is not carried.
				if ( null !== $old && ( ! empty( $old->plan['secret'] ) || ! empty( $old->plan['limited'] ) ) && empty( $old->plan['deferred'] ) && '' === $old->conflict_type && ItemStatus::PENDING === $old->status && self::same_sides( $old, $item ) ) {
					$ticked[] = $item->uuid;
				}
				continue;
			}
			if ( BringBack::is( $item ) ) {
				// An offer to bring back starts unticked. One ticked in the replaced check, and unchanged, is ticked again.
				// An overlay follows its owner's tick.
				if ( ! empty( $item->plan['deferred'] ) && ! isset( $item->plan[ BringBack::WITH ] ) && null !== $old && BringBack::is( $old ) && empty( $old->plan['deferred'] ) && ItemStatus::PENDING === $old->status && self::same_sides( $old, $item ) ) {
					$ticked[] = $item->uuid;
				}
				continue;
			}
			if ( ! empty( $item->plan['removal'] ) && ! empty( $item->plan['deferred'] ) ) {
				// A removal from live starts unticked. One ticked in the replaced check, and unchanged, stays ticked:
				// a plugin or theme only when all of it was.
				// Only a person's tick is carried: an rc.16 review ticked removals by default.
				$same = null !== $old && ! empty( $old->plan['removal'] ) && empty( $old->plan['deferred'] ) && '' === $old->conflict_type && ItemStatus::PENDING === $old->status && self::same_sides( $old, $item );
				if ( '' === self::package( $item ) ) {
					if ( $same && '' === (string) $item->plan_string( 'media_of' ) ) {
						// Through the review's own route, so an image's size files are ticked with it.
						$rows_ticked[] = $item->uuid;
					}
				} else {
					$removals[ self::package( $item ) ][] = $same;
				}
				continue;
			}
			if ( ! empty( $item->plan['switch_off'] ) && ! empty( $item->plan['deferred'] ) ) {
				// A plugin switch off on live starts unticked. One a person ticked in the replaced check, and unchanged,
				// stays ticked. A review made before this rule ticked it by default and has no mark, so it is not carried.
				if ( null !== $old && ! empty( $old->plan['switch_off'] ) && empty( $old->plan['deferred'] ) && '' === $old->conflict_type && ItemStatus::PENDING === $old->status && self::same_sides( $old, $item ) ) {
					$ticked[] = $item->uuid;
				}
				continue;
			}
			if ( ! empty( $item->plan['restore_removed'] ) && ! empty( $item->plan['deferred'] ) && '' === self::package( $item ) ) {
				// A removal a restore caused starts unticked. One ticked in the replaced check, and unchanged, stays ticked.
				if ( null !== $old && empty( $old->plan['deferred'] ) && '' === $old->conflict_type && ItemStatus::PENDING === $old->status && self::same_sides( $old, $item ) ) {
					$ticked[] = $item->uuid;
				}
				continue;
			}
			if ( null !== $old && self::narrowed( $old ) && isset( $item->plan['available_fields'] ) && in_array( $item->status, array( ItemStatus::PENDING, ItemStatus::CONFLICT ), true ) ) {
				// Fields a person left out (SyncKernel::select_fields()) stay out.
				$fields[ $item->uuid ] = $old;
			}
			if ( '' !== $item->conflict_type || ItemStatus::PENDING !== $item->status ) {
				continue;
			}
			$package = self::package( $item );
			if ( '' !== $package ) {
				$packages[ $package ]['items'][] = $item->uuid;
				$packages[ $package ]['later']   = ! empty( $packages[ $package ]['later'] ) || ( null !== $old && ! empty( $old->plan['deferred'] ) );
				$packages[ $package ]['changed'] = ! empty( $packages[ $package ]['changed'] ) || null === $old || ! self::same_sides( $old, $item );
				$packages[ $package ]['label']   = $packages[ $package ]['label'] ?? $package;
				if ( null !== $old && ! empty( $old->plan['deferred'] ) && null !== $old->plan_string( 'label_package' ) ) {
					$packages[ $package ]['label'] = (string) $old->plan_string( 'label_package' );
				}
			} elseif ( null !== $old && ! empty( $old->plan['deferred'] ) ) {
				$later[] = $item->uuid;
				if ( ! self::same_sides( $old, $item ) ) {
					$kept[ $item->uuid ] = self::kept_label( $old );
				}
			}
		}
		foreach ( $packages as $package => $entry ) {
			if ( ! empty( $entry['later'] ) ) {
				$later = array_merge( $later, $entry['items'] );
				if ( ! empty( $entry['changed'] ) ) {
					$kept[ 'package:' . $package ] = (string) $entry['label'];
				}
			}
		}
		foreach ( $fields as $uuid => $old ) {
			$item = $this->jobs->find_item( $job->id, (string) $uuid );
			if ( null === $item ) {
				continue;
			}
			$chosen = array_values( array_intersect( array_map( 'strval', (array) $old->plan['selected_fields'] ), array_map( 'strval', (array) $item->plan['available_fields'] ) ) );
			if ( self::same_sides( $old, $item ) ) {
				try {
					$this->kernel->select_fields( $job->id, $item->uuid, $chosen );
					continue;
				} catch ( \LogicException $e ) {
					// Not possible any more: the item is held back below instead.
					unset( $e );
				}
			}
			// It changed since the fields were chosen: it waits, unticked, for the person to look again.
			$kept[ $item->uuid ] = self::kept_label( $old );
			if ( '' === $item->conflict_type ) {
				$later[] = $item->uuid;
			}
		}
		foreach ( array_unique( $later ) as $uuid ) {
			try {
				foreach ( (array) ( $this->kernel->defer( $job->id, $uuid, true )->plan['limited_parts'] ?? array() ) as $part ) {
					// Staging may have a page below it by now that the person never saw (closed_through()).
					$part = $this->jobs->find_item( $job->id, (string) $part );
					if ( null !== $part && '' === $part->conflict_type && empty( $part->plan['deferred'] ) ) {
						$this->leave_out( $job, $part );
					}
				}
			} catch ( \LogicException $e ) {
				continue;
			}
		}
		foreach ( $ticked as $uuid ) {
			try {
				$this->kernel->defer( $job->id, $uuid, false );
			} catch ( \LogicException $e ) {
				continue;
			}
		}
		foreach ( $rows_ticked as $uuid ) {
			try {
				$this->defer( $job->id, $uuid, false );
			} catch ( Refusal $e ) {
				continue;
			}
		}
		foreach ( $removals as $package => $same ) {
			if ( ! in_array( false, $same, true ) ) {
				try {
					$this->defer_package( $job->id, (string) $package, false, 'main' );
				} catch ( Refusal $e ) {
					continue;
				}
			}
		}
		if ( array() !== $kept ) {
			$job->metrics['kept_back'] = array_values( array_unique( array_map( 'strval', $kept ) ) );
			$this->jobs->save( $job );
		}
	}

	/**
	 * Whether an item has the same source, destination and baseline in two checks.
	 *
	 * @param JobItem $old  Item of the replaced check.
	 * @param JobItem $item Item of the new check.
	 */
	private static function same_sides( JobItem $old, JobItem $item ): bool {
		foreach ( array( 'source_fingerprint', 'destination_fingerprint', 'baseline_fingerprint' ) as $key ) {
			if ( $old->plan_string( $key ) !== $item->plan_string( $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a person left out some of an item's fields.
	 *
	 * @param JobItem $item Item.
	 */
	private static function narrowed( JobItem $item ): bool {
		if ( ! isset( $item->plan['available_fields'], $item->plan['selected_fields'] ) || ! empty( $item->plan['deferred'] ) ) {
			return false;
		}
		return array() !== array_diff( array_map( 'strval', (array) $item->plan['available_fields'] ), array_map( 'strval', (array) $item->plan['selected_fields'] ) );
	}

	/**
	 * Name of an item in a note: its review label, else its key.
	 *
	 * @param JobItem $item Item of the replaced check.
	 */
	private static function kept_label( JobItem $item ): string {
		return (string) ( $item->plan_string( 'label' ) ?? self::item_key( $item ) );
	}

	/**
	 * When something a pull copies last changed on a staging site, in milliseconds, or 0 when never.
	 *
	 * Live Home asks for this while it is on screen and checks again only when
	 * it moved since the open check began.
	 *
	 * @param int  $pair_id Live pair ID.
	 * @param bool $keep    Whether a connection this read opens stays open for the rest of the request. The
	 *                      background check passes false: it reads up to five staging sites and plans one at most.
	 * @throws Refusal When the pair cannot push or pull from here.
	 */
	public function staging_changed( int $pair_id, bool $keep = true ): int {
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair || ! self::deployable( $pair ) ) {
			throw new Refusal( __( 'Choose an active staging site.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $this->read_signal( $pair, $keep );
	}

	/**
	 * ID of the newest sync, undo or restore job of the site, 0 when there is none.
	 *
	 * The background check keys its operation IDs and its "both sites match" record on it, so a
	 * check made after anything finished is a new job and a match never outlives a pull, push or undo.
	 */
	public function last_job_id(): int {
		$jobs = $this->jobs->latest( array_merge( self::JOB_TYPES, \StageBridge\Recovery\RecoveryService::JOB_TYPES ), array(), 0, 1 );
		return array() === $jobs ? 0 : $jobs[0]->id;
	}

	/**
	 * The oldest pull, push or Undo that finished with cached pages of live still to clear (LiveCache::pending()),
	 * or null. Home and History step it on when they open, as they resume any other job a closed tab left.
	 */
	public function clearing(): ?Job {
		// An autoloaded option, read from the autoloaded ones only: a screen with nothing left to clear asks the
		// database nothing, also when the option was never written.
		$all     = wp_load_alloptions();
		$waiting = LiveCache::waiting( (string) ( $all[ LiveCache::CLEARING_OPTION ] ?? '' ) );
		foreach ( $waiting as $at => $id ) {
			$job = $this->jobs->find( $id );
			if ( null !== $job && LiveCache::pending( $job ) ) {
				if ( $at > 0 ) {
					LiveCache::wait_for( array_slice( $waiting, $at ) );
				}
				return $job;
			}
		}
		if ( array() !== $waiting ) {
			LiveCache::wait_for( array() );
		}
		return null;
	}

	/**
	 * Staging's change value at which the pair's newest job, a pull check discarded before it was used, began,
	 * or 0 when the newest job is anything else. Home reads it only when no check is open and staging is not as
	 * the last completed check saw it, to tell a discarded check apart from staging moving (standing list item 29).
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function discarded_at( int $pair_id ): int {
		$jobs = $this->jobs->latest( array_merge( self::JOB_TYPES, \StageBridge\Recovery\RecoveryService::JOB_TYPES ), array(), $pair_id, 1 );
		if ( array() === $jobs ) {
			return 0;
		}
		$job = $jobs[0];
		return self::JOB_TYPE === $job->job_type && JobStatus::CANCELLED === $job->status && SyncKernel::DIRECTION_PUSH === $job->direction ? (int) ( $job->scope['signal'] ?? 0 ) : 0;
	}

	/**
	 * What a "both sites match" record of a staging site depends on besides the settings: its own newest job,
	 * and how many jobs of any staging site began to run and how many of those ended. A job's ID says when it
	 * was made, not when it ran, so an older pull of another staging site that runs after a newer check is
	 * seen by the counts. A check or review of another staging site changes neither site, so it changes nothing here.
	 *
	 * With one staging site this is last_job_id(): no other staging site's job can run after its check.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function match_basis_job( int $pair_id ): string {
		if ( $this->only_staging_site === $pair_id || 1 === count( $this->pairs() ) ) {
			// Home and the route note this already, so they ask nothing more. Every caller reads the same basis.
			return (string) $this->last_job_id();
		}
		$types = $this->background_types();
		$own   = $this->jobs->latest( $types, array(), $pair_id, 1 );
		$ended = array( JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED );
		return ( array() === $own ? 0 : $own[0]->id ) . ':' . $this->jobs->count( $types, array_merge( array( JobStatus::RUNNING ), $ended ) ) . ':' . $this->jobs->count( $types, $ended );
	}

	/**
	 * What the background check finds for a pair: a reason to leave it alone, or the open pull check it may continue or replace.
	 *
	 * Live busy (background_live_busy()) counts as busy for every staging site. Of this pair, anything open
	 * that is not its unapproved pull check (an update, a rollback, a push to staging) counts as busy, and so
	 * does the staging site being removed. Checks and reviews of other staging sites wait side by side and
	 * are left out (Daniel, 2026-12-15). READY and RUNNING jobs are only ever read here, never touched.
	 *
	 * @param int $pair_id Live pair ID.
	 * @return array{busy: bool, check: ?Job}
	 */
	public function background_state( int $pair_id ): array {
		$busy = array(
			'busy'  => true,
			'check' => null,
		);
		if ( null === $this->staging->pair( $pair_id ) || $this->staging->removal_blocks( $pair_id ) ) {
			return $busy;
		}
		if ( $this->background_live_busy() ) {
			return $busy;
		}
		// This staging site's own open jobs. Checks and reviews of other staging sites write nothing to live.
		$check = null;
		foreach ( $this->jobs->latest( $this->background_types(), self::OPEN, $pair_id, 20 ) as $job ) {
			$unapproved = self::JOB_TYPE === $job->job_type && SyncKernel::DIRECTION_PUSH === $job->direction && in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true );
			if ( ! $unapproved || null !== $check ) {
				return $busy;
			}
			$check = $job;
		}
		return array(
			'busy'  => false,
			'check' => $check,
		);
	}

	/**
	 * Whether live is busy for the background check of every staging site: a job of any staging site is
	 * approved or running, a restore point, full restore or reset is open, or a staging site is being
	 * reconnected. The background check then reads no staging site at all.
	 */
	public function background_live_busy(): bool {
		$types = $this->background_types();
		// Read along the index, without a limit: an approved or running job is found however many checks wait.
		if ( $this->jobs->exists( $types, array( JobStatus::READY, JobStatus::RUNNING ) ) ) {
			return true;
		}
		$site_wide = array_values( array_diff( $types, array_merge( self::JOB_TYPES, array( Rollback::JOB_TYPE ) ) ) );
		if ( $this->jobs->exists( $site_wide, self::OPEN ) ) {
			return true;
		}
		return $this->staging->reconnect_in_progress();
	}

	/**
	 * The job that makes live busy (Pro 1.2 design 4.1): a job of any staging site approved or running, else
	 * an open restore point, full restore or reset, else null. Two short reads along the type index.
	 */
	public function live_busy_job(): ?Job {
		$types = $this->background_types();
		foreach ( $this->jobs->latest( $types, array( JobStatus::READY, JobStatus::RUNNING ), 0, 1 ) as $job ) {
			return $job;
		}
		$site_wide = array_values( array_diff( $types, array_merge( self::JOB_TYPES, array( Rollback::JOB_TYPE ) ) ) );
		foreach ( $this->jobs->latest( $site_wide, self::OPEN, 0, 1 ) as $job ) {
			return $job;
		}
		return null;
	}

	/**
	 * Job types the background check looks at.
	 *
	 * @return list<string>
	 */
	private function background_types(): array {
		return array_merge( self::JOB_TYPES, \StageBridge\Recovery\RecoveryService::JOB_TYPES );
	}

	/**
	 * Whether a check waiting for review no longer shows what a new check would:
	 * the parts of the site chosen in Settings or the plugins left out changed
	 * (outdated_by_settings()), or, for a pull from staging, staging recorded a
	 * change since it began (outdated_by_signal()). Home asks this once when it
	 * opens with a check in review, which counts as starting a pull, and then
	 * checks again by itself.
	 *
	 * @param Job $job Sync job.
	 */
	public function outdated( Job $job ): bool {
		return $this->outdated_by_settings( $job ) || $this->outdated_by_signal( $job ) || null !== $this->outdated_by_other_pair( $job );
	}

	/**
	 * Note, for this request, that live has only this staging site, so no other staging site's pull
	 * can make its reviews stale (outdated_by_other_pair()). Home knows its pairs already. Approval
	 * never relies on this: it always reads the jobs table.
	 *
	 * @param int $pair_id The only staging site.
	 */
	public function note_only_staging_site( int $pair_id ): void {
		$this->only_staging_site = $pair_id;
	}

	/**
	 * Whether a review waiting for review can no longer be approved and must wait for its replacement:
	 * the chosen parts or the ignored plugins changed (outdated_by_settings()), or another staging
	 * site's pull changed live since it began (outdated_by_other_pair()). Staging moving alone keeps it usable.
	 *
	 * @param Job $job Sync job.
	 */
	public function outdated_unusable( Job $job ): bool {
		return $this->outdated_by_settings( $job ) || null !== $this->outdated_by_other_pair( $job );
	}

	/**
	 * For a review of a pull from staging, the pull from another staging site, or the Undo of one, that
	 * changed live after this check began, else null (Pro 1.2 design section 4.3, decision 5). The kernel
	 * would still check every item again under its lease, but the review would describe a live site that
	 * no longer exists.
	 *
	 * Only one job writes to live at a time, so what can finish after this check began is a job made after
	 * it, or the one writer that was open when it began (scope live_watch): one primary key range read.
	 * Times are whole seconds, so a writer that finished in the second the check began counts: it may have
	 * changed live after the check read it, and a check made again costs less than a review that is wrong.
	 *
	 * @param Job  $job    Sync job.
	 * @param bool $always Read the jobs table even when Home noted that live has only this staging site.
	 */
	public function outdated_by_other_pair( Job $job, bool $always = false ): ?Job {
		if ( JobStatus::REVIEW !== $job->status || self::JOB_TYPE !== $job->job_type || SyncKernel::DIRECTION_PUSH !== $job->direction ) {
			return null;
		}
		$watch = (int) ( $job->scope['live_watch'] ?? 0 );
		if ( ! $always && 0 === $watch && $this->only_staging_site === $job->pair_id ) {
			return null;
		}
		$from = $watch > 0 ? min( $watch, $job->id ) : $job->id;
		$wpdb = $this->wpdb;
		$id   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id >= %d AND pair_id <> %d AND job_type IN (%s, %s) AND direction = %s AND status IN (%s, %s, %s) AND finished_at >= %s ORDER BY id LIMIT 1', $this->schema->table( 'jobs' ), $from, $job->pair_id, self::JOB_TYPE, Rollback::JOB_TYPE, SyncKernel::DIRECTION_PUSH, JobStatus::COMPLETED, JobStatus::PARTIAL, JobStatus::FAILED, UtcDatetime::format( $job->created_at ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state, a primary key range.
		return null === $id ? null : $this->jobs->find( (int) $id );
	}

	/**
	 * Whether the check covers other parts of the site than the ones chosen in Settings now, or a plugin's own
	 * changes were ignored, or no longer ignored, since it was planned. Such a review would copy what the
	 * person has since left out, so it can be neither pulled nor approved. Only sync checks have these.
	 *
	 * @param Job $job Sync job.
	 */
	public function outdated_by_settings( Job $job ): bool {
		if ( JobStatus::REVIEW !== $job->status || self::JOB_TYPE !== $job->job_type ) {
			return false;
		}
		if ( isset( $job->metrics['ignored_stamp'] ) && IgnoredSelfChanges::stamp( $job->pair_id, $job->direction ) !== (string) $job->metrics['ignored_stamp'] ) {
			return true;
		}
		// A check whose summary is still being written is in review already and has no mark yet: it is new, not from
		// an older version. Approving stays strict (approve()).
		return ( isset( $job->metrics['packages'] ) && self::before_switch_rule( $job ) ) || $this->outdated_by_groups( $job );
	}

	/**
	 * Whether a pull into live was checked by a version that ticked plugin switch offs by default (Daniel, 2026-12-22).
	 * Its ticks may be nobody's choice, so it is checked again, never pulled as it is.
	 *
	 * @param Job $job Sync job.
	 */
	private static function before_switch_rule( Job $job ): bool {
		return JobStatus::REVIEW === $job->status && self::JOB_TYPE === $job->job_type && SyncKernel::DIRECTION_PUSH === $job->direction && empty( $job->metrics['switch_rule'] );
	}

	/**
	 * Whether the check covers other parts of the site than the ones chosen in Settings now. Approving it would
	 * copy what the person has since left out, so approve() refuses it. A plugin ignored from the review itself
	 * is not this: that choice is applied to the check's own items when it is made.
	 *
	 * @param Job $job Sync job.
	 */
	public function outdated_by_groups( Job $job ): bool {
		if ( JobStatus::REVIEW !== $job->status || self::JOB_TYPE !== $job->job_type || ! SyncScope::saved() ) {
			return false;
		}
		$groups = array_map( 'strval', (array) ( $job->scope['groups'] ?? array() ) );
		$chosen = SyncScope::get();
		sort( $groups );
		sort( $chosen );
		return $groups !== $chosen;
	}

	/**
	 * Whether, for a pull from staging, staging recorded a change since the check began (ChangeSignal). The
	 * review still lists what it listed, and applying it checks every item again, so it stays usable.
	 *
	 * @param Job $job Sync job.
	 */
	public function outdated_by_signal( Job $job ): bool {
		if ( JobStatus::REVIEW !== $job->status ) {
			return false;
		}
		if ( SyncKernel::DIRECTION_PUSH !== $job->direction || ! isset( $job->scope['signal'] ) ) {
			return false;
		}
		$pair = $this->staging->pair( $job->pair_id );
		if ( null === $pair || ! self::deployable( $pair ) ) {
			return false;
		}
		$now = $this->read_signal( $pair );
		// 0 means staging could not be read: the check is not called outdated for that.
		return 0 !== $now && $now !== (int) $job->scope['signal'];
	}

	/**
	 * The change signal of a staging site, moved by live's own changes too, or 0 when staging cannot be read.
	 *
	 * @param Pair $pair Live pair.
	 * @param bool $keep Whether a connection this read opens stays open for the rest of the request. A connection
	 *                   the request opened before is always left open: others share it.
	 */
	private function read_signal( Pair $pair, bool $keep = true ): int {
		$opened = null;
		try {
			if ( ! $keep ) {
				$target = $this->staging->target_of( $pair );
				$opened = $target->connected() ? null : $target;
			}
			$db = $this->staging->sites_for( $pair )->staging_db();
		} catch ( \Exception $e ) {
			return 0;
		}
		try {
			$staging = ChangeSignal::read( $db );
		} finally {
			if ( null !== $opened ) {
				// This read opened it and nothing else holds it: a later caller in the request connects again.
				$opened->release();
			} else {
				$db->close();
			}
		}
		// A person's change on live after the check counts too (standing list item 29). Staging unknown stays unknown.
		return 0 === $staging ? 0 : max( $staging, ChangeSignal::read_live() );
	}

	/**
	 * A sync job.
	 *
	 * @param int $job_id Job ID.
	 */
	public function job( int $job_id ): ?Job {
		$job = $this->jobs->find( $job_id );
		return null !== $job && in_array( $job->job_type, self::JOB_TYPES, true ) ? $job : null;
	}

	/**
	 * Sync jobs by ID in one query, for a page that lists many of them. Like job(), jobs of other types are left out.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int, Job> Jobs by ID.
	 */
	public function jobs_by_id( array $job_ids ): array {
		return array_filter(
			$this->jobs->find_many( $job_ids ),
			static function ( Job $job ): bool {
				return in_array( $job->job_type, self::JOB_TYPES, true );
			}
		);
	}

	/**
	 * Open sync jobs, newest first, so a reopened screen can resume them.
	 *
	 * @return list<Job>
	 */
	public function open_jobs(): array {
		$open  = array();
		$pairs = array_column( $this->staging->pairs(), null, 'id' );
		// An open full restore is asked for in the same query, so Home knows of it at no cost.
		$this->open_restore = null;
		foreach ( $this->jobs->latest( array_merge( self::JOB_TYPES, array( RestorePoints::JOB_RESTORE ) ), self::OPEN, 0, 50 ) as $job ) {
			if ( RestorePoints::JOB_RESTORE === $job->job_type ) {
				$this->open_restore = $this->open_restore ?? $job;
				continue;
			}
			if ( self::STAGING_UPDATE === $job->job_type ) {
				// Nothing to resume: staging finishes it, or it settles by itself.
				continue;
			}
			if ( isset( $pairs[ $job->pair_id ] ) ) {
				$open[] = $job;
			} elseif ( in_array( $job->status, array( JobStatus::PLANNING, JobStatus::REVIEW ), true ) ) {
				try {
					$this->cancel( $job->id );
				} catch ( Refusal $e ) {
					// A planning request owns the lease. Try again on the next Home load.
					continue;
				}
			}
		}
		return $open;
	}

	/**
	 * The full restore that open_jobs() found open, or null.
	 *
	 * @var Job|null
	 */
	private $open_restore = null;

	/**
	 * The full restore that has not finished, as open_jobs() last found it. No query.
	 */
	public function restore_found_open(): ?Job {
		return $this->open_restore;
	}

	/**
	 * The full restore that has not finished, asked of the database.
	 *
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function unfinished_restore(): ?Job {
		$jobs = $this->jobs->latest( array( RestorePoints::JOB_RESTORE ), self::OPEN, 0, 1 );
		if ( array() === $jobs ) {
			Answered::check( $this->wpdb );
		}
		return $jobs[0] ?? null;
	}

	/**
	 * The newest check of one pair that is still planning or waiting for review. Read only: unlike open_jobs() it cancels nothing.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function open_check( int $pair_id ): ?Job {
		$jobs = $this->jobs->latest( array( self::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, 1 );
		return $jobs[0] ?? null;
	}

	/**
	 * Recent sync jobs, newest first.
	 *
	 * @param int $limit Most jobs.
	 * @return list<Job>
	 */
	public function recent_jobs( int $limit = 20 ): array {
		return $this->jobs->latest( self::JOB_TYPES, array(), 0, $limit );
	}

	/**
	 * When a finished pull or push happened, the moment Home and History both show for it: when its
	 * undo copies were taken, which its undo deadline counts from, or, without them, when it finished.
	 *
	 * @param Job $job Finished pull or push.
	 */
	public function happened_at( Job $job ): int {
		$checkpoint = $this->checkpoints->get( $job->id, true );
		if ( null !== $checkpoint && $checkpoint['created_at'] > 0 ) {
			return $checkpoint['created_at'];
		}
		return (int) ( $job->finished_at ?? $job->created_at );
	}

	/**
	 * Item counts of a job by status.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, int>
	 */
	public function counts( int $job_id ): array {
		return $this->jobs->count_items( $job_id );
	}

	/**
	 * One request's worth of planning and nothing else, for the background check.
	 *
	 * Only a job in planning is stepped. Any other status, including a job a person approved a moment ago, is
	 * returned as it is: this path has no way to begin or continue an execution.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $owner  Lease token of the caller.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	public function plan_only_step( int $job_id, string $owner ): array {
		$job = $this->sync_job( $job_id );
		if ( self::STAGING_UPDATE === $job->job_type || JobStatus::PLANNING !== $job->status ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}
		// plan_step reads the status again under the job lease, so a job approved after the read above is left alone.
		return $this->plan_step( $job, $owner );
	}

	/**
	 * Go on clearing the cached pages of a finished pull or Undo into live, under the job's lease.
	 *
	 * @param Job    $job     Finished job with cached pages left to clear (LiveCache::pending()).
	 * @param string $owner   Token of the browser coordinator.
	 * @param float  $started microtime(true) when this request's work began.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	public function clear_live_cache( Job $job, string $owner, float $started ): array {
		$lease = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		try {
			$job = $this->jobs->find( $job->id ) ?? $job;
			return array(
				'job'       => LiveCache::after( $this->jobs, $job, RequestBudget::kernel(), $started ),
				'processed' => 0,
				'busy'      => false,
			);
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * One request's worth of planning or applying, with a fresh budget.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $owner  Token of the browser coordinator.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws Refusal When the job was approved by the old storage format and waits for its reset.
	 */
	public function step( int $job_id, string $owner ): array {
		$started = microtime( true );
		$job     = $this->sync_job( $job_id );

		if ( self::STAGING_UPDATE === $job->job_type ) {
			// Staging runs this update. Nothing here ever steps it.
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}
		if ( JobStatus::PLANNING === $job->status || self::unsettled( $job ) ) {
			return $this->plan_step( $job, $owner );
		}
		if ( LiveCache::pending( $job ) ) {
			return $this->clear_live_cache( $job, $owner, $started );
		}
		if ( JobStatus::READY !== $job->status && JobStatus::RUNNING !== $job->status ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}

		if ( \StageBridge\Recovery\CheckpointReset::legacy( $job ) ) {
			// Approved by the old format: only the one time reset ends it, it is never replayed.
			throw new Refusal( \StageBridge\Recovery\CheckpointReset::waiting_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$problem = $this->staging->folder_problem( $job->pair_id );
		if ( null !== $problem || isset( $job->metrics['folder_away_since'] ) ) {
			$answer = $this->without_folder( $job, $problem, $owner );
			if ( null !== $answer ) {
				if ( ! $answer['busy'] ) {
					// It ended: what a pull already changed on live can be undone at once, not only after the next clean up.
					$this->seal_terminal();
				}
				return $answer;
			}
			$job = $this->sync_job( $job_id );
		}
		$execution = $this->begin_execution( $job );
		if ( null === $execution ) {
			return array(
				'job'       => $this->sync_job( $job_id ),
				'processed' => 0,
				'busy'      => true,
			);
		}
		$job = $execution;

		// The checkpoint is authenticated and bound before anything changes on the destination, plugin tables included.
		$budget = RequestBudget::files( $this->clock );
		try {
			$context = $this->context( $job, $budget );
		} catch ( \StageBridge\Files\IncomingRefused $e ) {
			return $this->stop( $job, __( 'The package is no longer available. Start the update again.', 'stagebridge' ) );
		}
		$bound = $this->bind_or_report( $job, CheckpointOwner::PURPOSE_UNDO, $context, $budget );
		if ( is_array( $bound ) ) {
			return $bound;
		}
		$binding = $bound;

		// StageBridge's own writes are never a person's change, whatever started this request.
		PersonChanges::pause();
		try {
			if ( self::PHASE_SEAL_THEN_FAIL === $job->phase ) {
				return $this->stop( $job, (string) ( $job->metrics['stopped_message'] ?? $job->error ) );
			}
			$tables = $this->copy_tables( $job, $owner );
			if ( null !== $tables ) {
				return $tables;
			}
			// This site's term counts are counted once when the step ends, not after every post it writes.
			\StageBridge\WordPress\DeferredTermCounts::start();
			$step = function () use ( $job, $context, $owner ) {
				return $this->kernel->step( $job->id, $context, $owner, RequestBudget::kernel() );
			};
			// The step's recovery copies share one storage lease while it is young, not one claim per copy.
			$progress = null === $binding ? $step() : $binding->share_space( $step );
		} catch ( UnsafePath $e ) {
			return $this->stop( $job, __( 'StageBridge stopped because a path was unsafe, for example a symlink.', 'stagebridge' ) );
		} catch ( FilesystemUnavailable $e ) {
			return $this->stop( $job, __( 'WordPress needs FTP or SSH credentials to write these files, so StageBridge stopped.', 'stagebridge' ) );
		} finally {
			\StageBridge\WordPress\DeferredTermCounts::finish();
			PersonChanges::resume();
			if ( null !== $binding ) {
				self::unbind_checkpoint( $binding, $context, $this->recovery );
			}
			$this->binding = null;
		}

		if ( $progress->switched() ) {
			$job->status = $progress->status();
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}

		$job = $this->sync_job( $job_id );
		$this->release_package( $job );
		if ( SyncKernel::DIRECTION_PUSH === $job->direction ) {
			// A pull into live clears the cached copies of the pages it changed, so they show at once.
			$job = LiveCache::after( $this->jobs, $job, RequestBudget::kernel(), $started );
		}

		return array(
			'job'       => $job,
			'processed' => $progress->processed(),
			'busy'      => $progress->is_busy(),
		);
	}

	/**
	 * What a job does while staging's folder is not known to be its own any more: it ends, waits or goes on.
	 *
	 * The switch puts whole plugin and theme folders in place at once, and each of their files is noted for Undo after
	 * it. A job ended between the two leaves an Undo that puts back half a plugin. So a pull goes on: it writes on live
	 * only, and copies nothing that is not exactly what was reviewed. While there is no folder at all, a job first
	 * waits for it for a while, for example for a network disk. It answers busy then, so an open tab and the
	 * background both ask again until it is over.
	 *
	 * Under the job's lease: another request may be writing this job, and looking at a disk that hangs takes long.
	 *
	 * @param Job         $job     Approved or running job.
	 * @param string|null $problem What is wrong with the folder, null for nothing.
	 * @param string      $owner   Token of the browser coordinator.
	 * @return array{job: Job, processed: int, busy: bool}|null The answer of this step, null when the job goes on.
	 */
	private function without_folder( Job $job, ?string $problem, string $owner ): ?array {
		$lease = 'job:' . $job->id;
		$busy  = ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id );
		if ( ! $busy ) {
			try {
				$job = $this->jobs->find( $job->id ) ?? $job;
				if ( JobStatus::READY === $job->status && null !== $problem ) {
					return $this->stop( $job, $problem );
				}
				if ( JobStatus::RUNNING !== $job->status ) {
					return null;
				}
				$since = $job->metrics['folder_away_since'] ?? null;
				if ( null === $problem || $this->staging->folder_there( $job->pair_id ) ) {
					if ( null !== $since ) {
						unset( $job->metrics['folder_away_since'] );
						$this->jobs->save( $job );
					}
				} else {
					$now = (int) $this->clock->now();
					if ( null === $since ) {
						$since = $now;

						$job->metrics['folder_away_since'] = $now;
						$this->jobs->save( $job );
					}
					$busy = $now - (int) $since < self::FOLDER_AWAY_WAIT;
				}
				if ( ! $busy ) {
					return null === $problem || self::writes_on_live_only( $job ) ? null : $this->stop( $job, $problem );
				}
			} finally {
				$this->leases->release( $lease, $owner );
			}
		}
		return array(
			'job'       => $job,
			'processed' => 0,
			'busy'      => true,
		);
	}

	/**
	 * Whether a job is a pull: it writes on live, and only reads staging's files.
	 *
	 * @param Job $job Job.
	 */
	private static function writes_on_live_only( Job $job ): bool {
		return self::JOB_TYPE === $job->job_type && SyncKernel::DIRECTION_PUSH === $job->direction;
	}

	/**
	 * Copy the tables of plugins new to the destination, before anything
	 * else of the job is applied, so a plugin has its tables when it is
	 * switched on. Works for at most half a request budget, then hands back
	 * to the browser, which asks again. Returns null when there is nothing
	 * (left) to copy.
	 *
	 * Plugins left for later are skipped. Undo leaves copied tables in
	 * place: the plugin is switched off again and nothing reads them.
	 *
	 * @param Job    $job   Approved or running job.
	 * @param string $owner Coordinator token.
	 * @return array{job: Job, processed: int, busy: bool}|null
	 */
	private function copy_tables( Job $job, string $owner ): ?array {
		$planned = (array) ( $job->metrics['plugin_tables'] ?? array() );
		$queue   = $job->metrics['plugin_table_queue'] ?? null;
		if ( array() === $planned || ( is_array( $queue ) && PluginTables::finished( $queue ) ) ) {
			return null;
		}

		$lease = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}
		try {
			$job   = $this->sync_job( $job->id );
			$queue = $job->metrics['plugin_table_queue'] ?? null;
			if ( ! is_array( $queue ) ) {
				// Built when the job starts, so a plugin unticked in the review keeps its tables out.
				$later = array();
				foreach ( $this->kernel->each_item( $job->id ) as $item ) {
					if ( ! empty( $item->plan['deferred'] ) || ( '' !== $item->conflict_type && Resolution::KEEP_SOURCE !== $item->plan_string( 'resolution' ) ) ) {
						$later[ self::package( $item ) ] = true;
					}
				}
				$tables = array();
				foreach ( $planned as $package => $names ) {
					if ( ! isset( $later[ (string) $package ] ) ) {
						$tables = array_merge( $tables, array_map( 'strval', (array) $names ) );
					}
				}
				$queue = PluginTables::queue( $tables, $job->operation_id );
			}

			list( $from, $to ) = $this->table_sides( $job );
			$jobs              = $this->jobs;
			// Saved before and after every change on the destination, so a crash or timeout resumes where it stopped.
			$save = static function ( array $queue ) use ( $job, $jobs ): void {
				$job->metrics['plugin_table_queue'] = $queue;
				$jobs->save( $job );
			};
			$rows = 0;
			PersonChanges::pause();
			try {
				$rows = PluginTables::copy( $from, $to, $queue, microtime( true ) + RequestBudget::values()['seconds'] / 2, $job->operation_id, $save );
			} finally {
				PersonChanges::resume();
				$notes = PluginTables::notes( $queue, $to );
				if ( array() !== $notes ) {
					$job->metrics['warnings'] = $notes;
				}
				$save( $queue );
			}
		} catch ( \RuntimeException $e ) {
			return $this->stop( $job, __( 'StageBridge stopped because a plugin table could not be copied. Nothing else was changed.', 'stagebridge' ) );
		} finally {
			$this->leases->release( $lease, $owner );
		}

		return array(
			'job'       => $job,
			'processed' => max( 1, $rows ),
			'busy'      => false,
		);
	}

	/**
	 * What a finished push or pull copied, by name: the first few things and how many more.
	 *
	 * A plugin or theme is named once, by its name. Pages come first, because
	 * they are what a person recognises. Loose files are only named, by file
	 * name, when nothing else was copied. Names are the labels the
	 * review stored, or the title of the post on this site. Counts checkpoint
	 * entries and reads at most the first 200 real changes, even when internal
	 * items precede them.
	 *
	 * @param Job $job   Finished sync job.
	 * @param int $limit Names to return.
	 * @return array{count: int, names: list<string>, more: int}
	 */
	public function real_changes( Job $job, int $limit = 2 ): array {
		if ( self::STAGING_UPDATE === $job->job_type ) {
			// One change: the whole folder, which Undo puts back from its snapshot.
			$count = (int) ( $job->metrics['staging_update']['changed'] ?? 0 );
			return array(
				'count' => $count,
				'names' => $count > 0 ? array( (string) ( $job->scope['name'] ?? $job->scope['slug'] ?? '' ) ) : array(),
				'more'  => 0,
			);
		}
		return $this->summary_of( $job, $this->jobs->real_changes( $job->id, self::CHANGES_READ ), $limit );
	}

	/**
	 * What many finished pushes and pulls copied: real_changes() of each, read together.
	 *
	 * Holds the items of a few jobs at a time. A job whose changes could not be read or named here has no entry:
	 * the caller asks real_changes() for it, so that what is wrong with one shows at that one alone.
	 *
	 * @param Job[] $jobs  Finished sync jobs.
	 * @param int   $limit Names to return for each.
	 * @return array<int, array{count: int, names: list<string>, more: int}> By job ID.
	 */
	public function real_changes_many( array $jobs, int $limit = 2 ): array {
		$found = array();
		$ask   = array();
		foreach ( $jobs as $job ) {
			if ( self::STAGING_UPDATE === $job->job_type ) {
				$found[ $job->id ] = $this->real_changes( $job, $limit );
			} else {
				$ask[ $job->id ] = $job;
			}
		}
		$counts = array() === $ask ? array() : $this->jobs->real_change_counts( array_keys( $ask ) );
		$groups = array( array() );
		$held   = 0;
		foreach ( $counts as $id => $count ) {
			if ( $count < 1 ) {
				$found[ $id ] = array(
					'count' => 0,
					'names' => array(),
					'more'  => 0,
				);
				continue;
			}
			$held += min( $count, self::CHANGES_READ );
			if ( $held > 2 * self::CHANGES_READ ) {
				$groups[] = array();
				$held     = min( $count, self::CHANGES_READ );
			}
			$groups[ count( $groups ) - 1 ][] = $id;
		}
		foreach ( $groups as $group ) {
			$samples = array() === $group ? array() : $this->jobs->real_change_samples( $group, self::CHANGES_READ );
			foreach ( $samples as $id => $items ) {
				try {
					$found[ $id ] = $this->summary_of(
						$ask[ $id ],
						array(
							'count' => $counts[ $id ],
							'items' => $items,
						),
						$limit
					);
				} catch ( \Throwable $e ) {
					continue;
				}
			}
			unset( $samples );
		}
		return $found;
	}

	/**
	 * The most items of one job read to name what it changed.
	 */
	private const CHANGES_READ = 200;

	/**
	 * The names and numbers of real_changes() from what was read.
	 *
	 * @param Job                                     $job     Finished sync job.
	 * @param array{count: int, items: list<JobItem>} $summary Its count and first items.
	 * @param int                                     $limit   Names to return.
	 * @return array{count: int, names: list<string>, more: int}
	 */
	private function summary_of( Job $job, array $summary, int $limit ): array {
		$manifests = array();
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && isset( $manifest['package'] ) && '' !== (string) ( $manifest['name'] ?? '' ) ) {
				$manifests[ (string) $manifest['package'] ] = (string) $manifest['name'];
			}
		}

		$items   = $summary['items'];
		$first   = array();
		$later   = array();
		$files   = array();
		$things  = array();
		$seen    = array();
		$read_in = array();
		$read_of = array();
		foreach ( $items as $item ) {
			$package = self::package( $item );
			if ( '' !== $package ) {
				// Any item of the package, such as its settings or switch, already counts it as one thing.
				$read_of[ $package ] = true;
			}
			if ( '' !== $package && FileAdapter::TYPE === $item->type ) {
				$read_in[ $package ] = ( $read_in[ $package ] ?? 0 ) + 1;
			}
			$media = '' === $item->conflict_type ? (string) $item->plan_string( 'media_of' ) : '';
			// A size file of an image is the image's row, as in the review (group_media_files()).
			$key = '' !== $package ? 'package:' . $package : 'item:' . ( '' !== $media ? $media : $item->uuid );
			if ( '' !== $media ) {
				// Counted once with its image, which names it whichever comes first.
				$things[ $key ] = true;
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ]   = true;
			$things[ $key ] = true;
			if ( '' !== $package ) {
				$later[] = $manifests[ $package ] ?? ucwords( str_replace( array( '-', '_' ), ' ', basename( $package ) ) );
				continue;
			}
			$name = (string) $item->plan_string( 'label' );
			if ( PluginSettingAdapter::TYPE === $item->type ) {
				$name = self::saved_label( $item, $job ) ?? $name;
			}
			if ( '' === $name && SyncKernel::DIRECTION_PUSH === $job->direction && 'post' === $item->type ) {
				$id   = $item->result['local_key'] ?? $item->plan_string( 'destination_key' );
				$name = is_numeric( $id ) ? (string) get_the_title( (int) $id ) : '';
			}
			if ( '' === $name || ctype_digit( $name ) ) {
				continue;
			}
			if ( FileAdapter::TYPE === $item->type ) {
				// A loose file, often generated CSS: named by its file name, and only when nothing else is.
				$files[] = PortableName::last( $name );
			} else {
				$first[] = $name;
			}
		}

		$named = array_merge( $first, $later );
		$names = array_slice( array_values( array_unique( array() === $named ? $files : $named ) ), 0, $limit );
		$total = count( $things ) + $summary['count'] - count( $items );
		if ( $summary['count'] > count( $items ) ) {
			// Files of a plugin or theme beyond the ones read belong to the same one change, as in the review.
			// That includes a plugin or theme none of whose files were read: its files are one change, not one each.
			$packages = array_keys( $read_in );
			foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
				if ( is_array( $manifest ) && isset( $manifest['package'] ) && '' !== (string) $manifest['package'] ) {
					$packages[] = (string) $manifest['package'];
				}
			}
			foreach ( array_unique( $packages ) as $package ) {
				$here = $this->jobs->real_changes_in( $job->id, $package );
				$rest = max( 0, $here - ( $read_in[ $package ] ?? 0 ) );
				if ( ! isset( $read_of[ $package ] ) && $rest > 0 ) {
					// Nothing of it was read: all of its files were counted one by one above. They are one change.
					$total -= $rest - 1;
					continue;
				}
				$total -= $rest;
			}
		}
		return array(
			'count' => $summary['count'],
			'names' => $names,
			'more'  => max( 0, $total - count( $names ) ),
		);
	}

	/**
	 * How many items a finished run left for the next check because something changed after the review.
	 *
	 * @param Job $job Finished sync job.
	 */
	public function changed_meanwhile( Job $job ): int {
		$count = 0;
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $this->jobs, $job->id, array( ItemStatus::SKIPPED ) ) as $item ) {
			if ( Reason::CHANGED_AFTER_REVIEW === $item->plan_string( 'reason' ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The latest finished undos of a pair, read once for every row of a page.
	 *
	 * @param int $pair_id Pair.
	 * @return Job[]
	 */
	public function finished_rollbacks( int $pair_id ): array {
		return $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::COMPLETED ), $pair_id, 50 );
	}

	/**
	 * What the latest Undo of a pull or push put back and left, for its History row, when it left something.
	 *
	 * An Undo also ends completed when all it left is what a person kept or what it never removes, such as a
	 * new product.
	 *
	 * @param int        $deployment_id Pull or push job ID.
	 * @param int        $pair_id       Pair.
	 * @param Job[]|null $rollbacks     The pair's finished and partly finished undos, when a page lists several jobs.
	 * @return array{rollback_id: int, back: int, left: int, incomplete: int}|null Null when it was never undone or its latest Undo left nothing.
	 */
	public function partial_undo( int $deployment_id, int $pair_id, ?array $rollbacks = null ): ?array {
		$rollbacks = $rollbacks ?? array_merge( $this->partial_rollbacks( $pair_id ), $this->finished_rollbacks( $pair_id ) );
		usort(
			$rollbacks,
			static function ( Job $a, Job $b ): int {
				return $b->id <=> $a->id;
			}
		);
		foreach ( $rollbacks as $rollback ) {
			if ( (int) ( $rollback->scope['deployment'] ?? 0 ) !== $deployment_id ) {
				continue;
			}
			$counts = (array) ( $rollback->metrics['items'] ?? array() );
			$kept   = count( $this->left_by_undo( $rollback ) );
			$left   = (int) ( $counts[ ItemStatus::CONFLICT ] ?? 0 ) + (int) ( $counts[ ItemStatus::FAILED ] ?? 0 ) + ( $kept > 500 ? (int) ( $counts[ ItemStatus::SKIPPED ] ?? $kept ) : $kept );
			if ( 0 === $left ) {
				// An older Undo may have left what this one put back, so nothing is said of it.
				return null;
			}
			// Back, but not whole: failed so that the Undo does not read as all done, yet not left as it was.
			$part = min( $left, (int) ( $rollback->metrics[ Rollback::INCOMPLETE ] ?? 0 ) );
			return array(
				'rollback_id' => $rollback->id,
				'back'        => (int) ( $counts[ ItemStatus::COMMITTED ] ?? 0 ) + $part,
				'left'        => $left - $part,
				'incomplete'  => $part,
			);
		}
		return null;
	}

	/**
	 * Whether the latest Undo of a pull or push brought something back that is not whole (Rollback::ERROR_INCOMPLETE).
	 *
	 * @param int   $deployment_id Pull or push job ID.
	 * @param Job[] $finished      The pair's finished undos.
	 * @param Job[] $partly        The pair's partly finished undos.
	 */
	public function undone_incomplete( int $deployment_id, array $finished, array $partly ): bool {
		$latest = null;
		foreach ( array_merge( $finished, $partly ) as $rollback ) {
			if ( (int) ( $rollback->scope['deployment'] ?? 0 ) === $deployment_id && ( null === $latest || $rollback->id > $latest->id ) ) {
				$latest = $rollback;
			}
		}
		return null !== $latest && ! empty( $latest->metrics[ Rollback::INCOMPLETE ] );
	}

	/**
	 * What finished undos left as it was (left_by_undo()), read once per request.
	 *
	 * @var array<string, array<string, string>>
	 */
	private $left_by_undo = array();

	/**
	 * What an Undo skipped and so left as it was: what a person kept, and what Undo never removes. Something it
	 * skipped because it was already as before the pull or push is not left.
	 *
	 * Read from its items only when it skipped any. At most 501 unless all are asked for, as fully_undone() judges no more.
	 *
	 * @param Job $rollback Finished Undo.
	 * @param int $limit    Most items read, or 0 for all.
	 * @return array<string, string> Why, by resource UUID: the reason in the plan, or an empty string.
	 */
	private function left_by_undo( Job $rollback, int $limit = 501 ): array {
		$counts = $rollback->metrics['items'] ?? null;
		if ( is_array( $counts ) && 0 === (int) ( $counts[ ItemStatus::SKIPPED ] ?? 0 ) ) {
			return array();
		}
		// An Undo whose left items are resolved and run later finishes again, at another time.
		$key = $rollback->id . ':' . (int) $rollback->finished_at . ':' . $limit;
		if ( ! isset( $this->left_by_undo[ $key ] ) ) {
			$left = array();
			foreach ( $this->jobs->items( $rollback->id, array( ItemStatus::SKIPPED ), $limit ) as $item ) {
				if ( 'already_restored' !== $item->plan_string( 'reason' ) ) {
					$left[ $item->uuid ] = (string) $item->plan_string( 'reason' );
				}
			}
			$this->left_by_undo[ $key ] = $left;
		}
		return $this->left_by_undo[ $key ];
	}

	/**
	 * The latest undos of a pair that ended partly, read once for every row of a page.
	 *
	 * @param int $pair_id Pair.
	 * @return Job[]
	 */
	public function partial_rollbacks( int $pair_id ): array {
		return $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::PARTIAL ), $pair_id, 50 );
	}

	/**
	 * Whether finished undos already put back everything a push or pull changed.
	 *
	 * What an Undo left as it was (left_by_undo()) is not put back, so an Undo that changed nothing never counts.
	 * The latest Undo that was asked for an item decides for it. A Keep choice a later pull or push settled again
	 * changed nothing on either site: it does not count either way.
	 *
	 * Reads the undos of the pair and, when there are any for this job, the
	 * checkpoint entries' UUIDs. A job with more than 500 committed and failed items is never
	 * called undone here: History works it out item by item.
	 *
	 * @param Job        $job       Finished sync job.
	 * @param Job[]|null $rollbacks The pair's finished undos from finished_rollbacks(), when a page lists several jobs.
	 */
	public function fully_undone( Job $job, ?array $rollbacks = null ): bool {
		if ( self::STAGING_UPDATE === $job->job_type ) {
			foreach ( $rollbacks ?? $this->finished_rollbacks( $job->pair_id ) as $rollback ) {
				if ( (int) ( $rollback->scope['deployment'] ?? 0 ) === $job->id ) {
					return true;
				}
			}
			return false;
		}
		if ( ! empty( $job->metrics['undone'] ) ) {
			// Written when an undo finished and found everything back as it was. History reads the same.
			return true;
		}
		list( $undone, $settled ) = $this->put_back_by( $job, $rollbacks ?? $this->finished_rollbacks( $job->pair_id ), 501 );
		if ( array() === $undone ) {
			return false;
		}
		// Undo offers failed items too, those changed in part or cut off (CheckpointEntry::changed()).
		$items = $this->jobs->items( $job->id, array( ItemStatus::COMMITTED, ItemStatus::FAILED ), 501 );
		if ( array() === $items || count( $items ) > 500 ) {
			return false;
		}
		$has_entries = false;
		foreach ( $items as $item ) {
			$entry = CheckpointEntry::of( $item );
			if ( null === $entry ) {
				continue;
			}
			if ( isset( $undone[ $entry->uuid() ] ) ) {
				$has_entries = true;
			} elseif ( ! isset( $settled[ $entry->uuid() ] ) ) {
				return false;
			}
		}
		return $has_entries;
	}

	/**
	 * Whether finished undos put back everything a push or pull of any size changed. Reads every item with an undo, a
	 * page at a time, so it is asked once, when an undo ends, never for a list. It gives up after a few seconds: the
	 * job is then not called undone.
	 *
	 * @param Job $job Finished sync job.
	 * @throws \RuntimeException When the database did not answer.
	 */
	public function undone_as_a_whole( Job $job ): bool {
		list( $undone, $settled ) = $this->put_back_by( $job, $this->finished_rollbacks( $job->pair_id ), 0 );
		if ( array() === $undone ) {
			return false;
		}
		$until = microtime( true ) + self::WHOLE_UNDO_SECONDS;
		$found = false;
		foreach ( $this->jobs->undo_candidates( $job->id ) as $candidate ) {
			if ( isset( $undone[ $candidate['uuid'] ] ) ) {
				$found = true;
			} elseif ( ! isset( $settled[ $candidate['uuid'] ] ) ) {
				return false;
			}
			if ( microtime( true ) > $until ) {
				return false;
			}
		}
		// The items end at a read that got no answer too.
		Answered::check( $this->wpdb );
		return $found;
	}

	/**
	 * What finished undos put back of a push or pull, and the Keep choices a later one settled again.
	 *
	 * @param Job   $job       Finished sync job.
	 * @param Job[] $rollbacks The pair's finished undos, newest first.
	 * @param int   $limit     Most items an undo left that are read for each, or 0 for all.
	 * @return array{0: array<string, true>, 1: array<string, true>} Resource UUIDs of each.
	 */
	private function put_back_by( Job $job, array $rollbacks, int $limit ): array {
		$undone  = array();
		$settled = array();
		$asked   = array();
		foreach ( $rollbacks as $rollback ) {
			if ( (int) ( $rollback->scope['deployment'] ?? 0 ) !== $job->id ) {
				continue;
			}
			$left = $this->left_by_undo( $rollback, $limit );
			foreach ( (array) ( $rollback->scope['uuids'] ?? array() ) as $uuid ) {
				$uuid = (string) $uuid;
				if ( isset( $asked[ $uuid ] ) ) {
					continue;
				}
				$asked[ $uuid ] = true;
				if ( ! isset( $left[ $uuid ] ) ) {
					$undone[ $uuid ] = true;
				} elseif ( 'superseded' === $left[ $uuid ] ) {
					$settled[ $uuid ] = true;
				}
			}
		}
		return array( $undone, $settled );
	}

	/**
	 * Item counts of a push, pull or rollback per resource type and status, for progress.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string, array<string, int>>
	 */
	public function counts_by_type( int $job_id ): array {
		return $this->jobs->count_items_by_type( $job_id );
	}

	/**
	 * Items of a push, pull or rollback grouped by kind with counts, never their content (WpdbJobStore::summarize_items()).
	 *
	 * Each of the first groups also lists up to five samples (ItemSamples): the UUID, the local key the item recorded (blank
	 * when it looks like a secret) and, for posts, the ID on live and on staging and where each came from, type, status,
	 * the language each site stores and whether the post exists now on live and on staging.
	 *
	 * @param int $job_id Job ID.
	 * @return list<array<string, mixed>>
	 */
	public function items_summary( int $job_id ): array {
		$groups = $this->jobs->summarize_items( $job_id );
		$job    = $this->jobs->find( $job_id );
		try {
			$sites = null === $job ? null : $this->staging->sites( $job->pair_id );
		} catch ( \Throwable $e ) {
			$sites = null;
		}
		if ( null === $job || null === $sites ) {
			// The pair is gone: the samples keep their UUIDs and keys.
			return ( new ItemSamples( null, null, null ) )->shape( $groups, '' );
		}
		$jobs = $this->jobs;
		$last = static function ( string $uuid ) use ( $jobs, $job ): array {
			return $jobs->last_known_keys( $job->pair_id, $job->id, $uuid );
		};
		return ( new ItemSamples( $sites->live_identities(), $sites->staging_identities(), $sites->scope(), $last ) )->shape( $groups, $job->direction );
	}

	/**
	 * Everything the review screen shows.
	 *
	 * Labels are read from the side that holds each resource the first time
	 * the review is shown, then kept on the item.
	 *
	 * @param int              $job_id      Job ID.
	 * @param SyncContext|null $context     Context of the job, when the caller already holds one.
	 * @param float|null       $label_until Microtime after which no further item is named here; later reads name the rest.
	 * @param bool             $name_all    Whether rows the screen only counts (UNLISTED) are named too. Not for the screen itself.
	 * @return array{groups: array<string, list<array<string, mixed>>>, totals: array<string, int>, estimate: array<string, int>, compatibility: list<array{level: string, message: string}>, htaccess: string, truncated: bool, unlisted: array<string, int>, restored: string, kept_back: list<string>}
	 */
	public function review( int $job_id, ?SyncContext $context = null, ?float $label_until = null, bool $name_all = true ): array {
		self::$header_names = array();
		self::$names        = array();
		$job                = $this->sync_job( $job_id );
		$groups             = array_fill_keys( array( 'additions', 'modifications', 'merges', 'deletions', 'destination_only', 'conflicts', 'blocked', 'bring_back', 'unchanged' ), array() );
		$plugin             = (array) ( $job->metrics['plugins'] ?? array() );
		$tiers              = array_map( 'strval', (array) ( $plugin['tiers'] ?? array() ) );
		$totals             = array_fill_keys( array_keys( $groups ), 0 );

		$truncated = false;
		$closed    = array();
		$unnamed   = array();
		// Rows still without a name, named and saved together (name_rows()), and items whose changed plan is saved with them.
		$to_name   = array();
		$changed   = array();
		$bundles   = array();
		$generated = array();
		$settings  = array();
		$restored  = array(
			'open' => 0,
			'uuid' => '',
		);
		$one_side  = array();
		$unlisted  = array_fill_keys( array( 'ready', 'removals', 'switches', 'left', 'choices' ), 0 );
		$this->forget_kept_posts();
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['restored_aside'] ) && '' !== $item->conflict_type && empty( $item->plan['internal'] ) ) {
				// Choices a full restore made necessary, and one of them for "Keep live for all".
				$restored['uuid'] = '' === $restored['uuid'] ? $item->uuid : $restored['uuid'];
				if ( ! isset( $item->plan['resolution'] ) ) {
					++$restored['open'];
				}
			}
			if ( ! empty( $item->plan['internal'] ) || isset( $item->plan['left_out_held'] ) || ! empty( $item->plan['self_ignored'] ) || $this->excluded_file( $item, $job->pair_id ) || $this->kept_setting( $item, $job->pair_id ) || $this->kept_post( $item, $job ) ) {
				// Changed by a plugin by itself, or its plugin is left as it is, or a file the exclusions leave out
				// that an older check still holds: counted in the notes, never listed.
				continue;
			}
			if ( ! empty( $item->plan['baseline_only'] ) && ItemStatus::FAILED !== $item->status ) {
				// A failure is always listed, so it is never only a number.
				continue;
			}
			if ( ( '' !== (string) $item->plan_string( 'media_of' ) && '' === $item->conflict_type ) || isset( $item->plan[ BringBack::WITH ] ) ) {
				// A size file of an image: counted on the image's row (group_media_files()). An overlay brought
				// back with its page, post or product: decided on that row.
				continue;
			}
			if ( self::hidden_converged_kit( $item ) ) {
				// Both portable kits match. Settle legacy identity fingerprints through
				// the normal baseline-only action, without presenting a kit change.
				continue;
			}
			$group = self::review_group( $item );
			if ( PluginSettingAdapter::TYPE === $item->type ) {
				// Resolve before bundling so REST and History keep the same safe name.
				$label = (string) self::saved_label( $item, $job );
				if ( $item->plan_string( 'label' ) !== $label || empty( $item->plan['setting_label_plain'] ) ) {
					$read_as                           = WpdbJobStore::plan_hash( $item );
					$item->plan['label']               = $label;
					$item->plan['setting_label_plain'] = true;
					$changed[]                         = array( $item, $read_as );
				}
				$owner = (string) ( $item->plan_string( 'label_package' ) ?? self::package( $item ) );
				$settings[ $owner ][ self::item_key( $item ) ] = $label;
			}

			if ( ! empty( $item->plan['generated'] ) && in_array( $group, array( 'additions', 'modifications', 'merges', 'deletions' ), true ) ) {
				$folder = Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) );
				if ( ! isset( $generated[ $folder ] ) ) {
					$entry                = self::describe( $item, $tiers );
					$entry['uuid']        = 'generated-' . substr( hash( 'sha256', $folder ), 0, 16 );
					$entry['key']         = $folder;
					$entry['label']       = PortableName::shown( $folder );
					$entry['folder']      = $folder;
					$entry['generated']   = true;
					$entry['files']       = 0;
					$entry['actions']     = array();
					$entry['deferred']    = true;
					$entry['closed']      = array();
					$generated[ $folder ] = $entry;
				}
				$shut = null === $item->plan_string( 'closed' ) ? null : PortableName::shown( $item->plan_string( 'closed' ) );
				if ( null !== $shut && ! in_array( $shut, $generated[ $folder ]['closed'], true ) ) {
					$generated[ $folder ]['closed'][] = $shut;
				}
				++$generated[ $folder ]['files'];
				if ( 'deletions' === $group ) {
					$generated[ $folder ]['dropped'] = ( $generated[ $folder ]['dropped'] ?? 0 ) + 1;
				}
				$generated[ $folder ]['actions'][ $group ] = true;
				$generated[ $folder ]['deferred']          = $generated[ $folder ]['deferred'] && ! empty( $item->plan['deferred'] );
				continue;
			}

			// A plugin or theme moves as a whole, so the review shows it once, never file by file.
			$package = self::package( $item );
			if ( '' !== $package && in_array( $group, array( 'additions', 'modifications', 'merges', 'deletions', 'conflicts' ), true ) ) {
				// Files a plugin or theme changed by itself are a group of their own, beside its settings and switch.
				$part = '';
				if ( 'conflicts' !== $group ) {
					if ( ! empty( $item->plan['self_changed'] ) ) {
						$part = 'files';
					} elseif ( self::is_activation( $item ) ) {
						// Switching a plugin on or off, or the active theme, is ticked apart from its files and settings.
						$part = 'activation';
					}
				}
				$key = ( 'conflicts' === $group ? 'conflicts' : 'changes' ) . "\n" . $package . "\n" . $part;
				if ( ! isset( $bundles[ $key ] ) ) {
					$bundles[ $key ] = array(
						'part'     => $part,
						'group'    => $group,
						'package'  => $package,
						'item'     => self::describe( $item, $tiers ),
						'actions'  => array(),
						'items'    => 0,
						'files'    => 0,
						'dropped'  => 0,
						'settings' => 0,
						'options'  => array(),
						'removing' => array(),
						'switch'   => '',
						'later'    => 0,
						'chosen'   => array(),
						'restore'  => '',
						'failed'   => null,
					);
				}
				++$bundles[ $key ]['items'];
				if ( null === $bundles[ $key ]['failed'] && ( '' !== $item->error || ItemStatus::FAILED === $item->status ) ) {
					// One failed file or setting makes the whole row a failure a person must see, whichever item it is.
					$bundles[ $key ]['failed'] = array_intersect_key( self::describe( $item, $tiers ), array_flip( array( 'status', 'error', 'failure', 'error_message' ) ) );
				}
				if ( FileAdapter::TYPE === $item->type ) {
					++$bundles[ $key ]['files'];
					// In a choice, what Use staging would remove, a file live changed itself too.
					$bundles[ $key ]['dropped']          += 'deletions' === $group || ( 'conflicts' === $group && null === $item->plan_string( 'source_fingerprint' ) && null !== $item->plan_string( 'destination_fingerprint' ) ) ? 1 : 0;
					$bundles[ $key ]['actions'][ $group ] = true;
				} elseif ( PluginSettingAdapter::TYPE === $item->type ) {
					++$bundles[ $key ]['settings'];
					$bundles[ $key ]['options'][] = self::item_key( $item );
					if ( Action::DELETE === $item->action && '' === $item->conflict_type && 'conflicts' !== $group ) {
						// A setting live has that staging no longer does: named under the plugin's row (later list, 2026-12-14).
						$bundles[ $key ]['removing'][] = self::item_key( $item );
					}
				} elseif ( PluginStateAdapter::TYPE === $item->type ) {
					// On under a new main file and off under the old one is a plugin that stays on (defer_removals()).
					// With two plugins in one folder, one switched on and one off, the off is said: it has the warning.
					$bundles[ $key ]['switch'] = empty( $item->plan['switch_off'] ) && ( 'deletions' !== $group || 'on' === $bundles[ $key ]['switch'] ) ? 'on' : 'off';
				} elseif ( ThemeStateAdapter::TYPE === $item->type ) {
					$bundles[ $key ]['switch'] = 'theme';
				}
				if ( ! empty( $item->plan['deferred'] ) ) {
					++$bundles[ $key ]['later'];
				}
				$bundles[ $key ]['chosen'][ (string) $item->plan_string( 'resolution' ) ] = true;
				if ( '' === $bundles[ $key ]['restore'] ) {
					$bundles[ $key ]['restore'] = $item->plan['restore_removed'] ?? '';
				}
				continue;
			}

			++$totals[ $group ];
			if ( count( $groups[ $group ] ) >= self::REVIEW_LIMIT ) {
				// The review lists every kind but these two, which it only counts: the note
				// about a cut list is for a list a person actually sees.
				$truncated = $truncated || ! in_array( $group, self::UNLISTED, true );
				$counted   = self::counted_as( $item, $group );
				if ( '' !== $counted ) {
					++$unlisted[ $counted ];
				}
				if ( null !== $item->plan_string( 'closed' ) && empty( $item->plan['deferred'] ) ) {
					$closed[ PortableName::shown( (string) $item->plan_string( 'closed' ) ) ] = true;
				}
				continue;
			}

			$row = self::describe( $item, $tiers );
			if ( ( ! isset( $item->plan['label'] ) || 'option' === $item->type ) && ( $name_all || ! in_array( $group, self::UNLISTED, true ) ) ) {
				$to_name[] = array( $item, $group, count( $groups[ $group ] ) );
			}
			if ( isset( $item->plan[ SettingTargets::PLAN ] ) ) {
				$row['target_state'] = (string) ( $item->plan[ SettingTargets::PLAN ]['state'] ?? '' );
				$row['target_name']  = (string) ( $item->plan[ SettingTargets::PLAN ]['name'] ?? '' );
				$row['target_waits'] = SettingTargets::waits( $this->jobs, $item );
			}
			$groups[ $group ][] = $row;
			$there              = array(
				ConflictType::DELETE_VS_MODIFY => 'destination_fingerprint',
				ConflictType::MODIFY_VS_DELETE => 'source_fingerprint',
			)[ $item->conflict_type ] ?? '';
			if ( 'conflicts' === $group && '' !== $there && null !== $item->plan_string( $there ) ) {
				$one_side[ $item->uuid ] = array( count( $groups[ $group ] ) - 1, (string) $item->plan_string( $there ) );
			}
			foreach ( (array) ( $item->plan[ GroupFollowers::KEEPS ] ?? array() ) as $kept_uuid ) {
				// Named by title: translations of an offer a person linked elsewhere stay with their current translation.
				$kept = $this->jobs->find_item( $job->id, (string) $kept_uuid );
				if ( null === $kept ) {
					continue;
				}
				if ( null === $kept->plan_string( 'label' ) && null === $context ) {
					$context = $this->safe_context( $job );
				}
				$groups[ $group ][ count( $groups[ $group ] ) - 1 ]['keeps_links'][] = $kept->plan_string( 'label' ) ?? ( null === $context ? self::item_key( $kept ) : self::label( $kept, $context ) );
			}
			if ( $item->plan_string( 'sku' ) === null && in_array( $item->type, array( \StageBridge\WooCommerce\ProductAdapter::TYPE, \StageBridge\WooCommerce\ProductAdapter::VARIATION_TYPE ), true ) ) {
				$unnamed[ $group ][ count( $groups[ $group ] ) - 1 ] = $item;
			}
			if ( count( $to_name ) >= self::NAMES_AT_ONCE ) {
				$this->name_rows( $job, $groups, $to_name, $changed, $context, $label_until, $tiers );
				$to_name = array();
				$changed = array();
			}
		}
		$this->name_rows( $job, $groups, $to_name, $changed, $context, $label_until, $tiers );
		foreach ( $this->made_by_undo( $job->pair_id, $one_side ) as $place ) {
			$groups['conflicts'][ $place ]['made_by_undo'] = true;
		}

		foreach ( $generated as $entry ) {
			$group = self::bundle_group( $entry['actions'], array( 'to' => '' ) );
			unset( $entry['actions'] );
			++$totals[ $group ];
			$groups[ $group ][] = $entry;
		}

		$manifests = array();
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && isset( $manifest['package'] ) ) {
				$manifests[ (string) $manifest['package'] ] = $manifest;
			}
		}
		$tables = (array) ( $job->metrics['plugin_tables'] ?? array() );
		foreach ( $bundles as $bundle ) {
			$entry                 = self::bundle( $bundle, $manifests[ $bundle['package'] ] ?? array(), $settings[ $bundle['package'] ] ?? array() );
			$entry['tables']       = 'conflicts' === $bundle['group'] || in_array( $bundle['part'], array( 'files', 'activation' ), true ) ? 0 : count( (array) ( $tables[ $bundle['package'] ] ?? array() ) );
			$entry['part']         = $bundle['part'];
			$entry['self_changed'] = 'files' === $bundle['part'];
			if ( 'files' === $bundle['part'] ) {
				$entry['uuid'] = 'package-files-' . substr( hash( 'sha256', $bundle['package'] ), 0, 16 );
			}
			if ( 'activation' === $bundle['part'] ) {
				// Its own row: the switch only, with no versions of the plugin's files.
				$entry['uuid'] = 'package-activation-' . substr( hash( 'sha256', $bundle['package'] ), 0, 16 );
				$entry['from'] = '';
				$entry['to']   = '';
			}
			$group            = 'conflicts' === $bundle['group'] ? 'conflicts' : self::bundle_group( $bundle['actions'], $entry );
			$entry['removed'] = 'deletions' === $group;
			if ( 'conflicts' !== $group ) {
				// The row's action follows its group, as the screen does, not the first file in it (standing list item 28).
				$entry['action'] = 'additions' === $group ? Action::CREATE : ( 'deletions' === $group ? Action::DELETE : Action::UPDATE );
			}
			if ( $bundle['dropped'] > 0 ) {
				// Files the new version no longer has: the button counts the row as a removal (tally()), so the row says why.
				$entry['dropped'] = $bundle['dropped'];
			}
			++$totals[ $group ];
			$groups[ $group ][] = $entry;
		}

		$this->tell_apart( $job, $groups, $unnamed, $context );

		$estimate = (array) ( $job->metrics['estimate'] ?? array() );
		$review   = array(
			'groups'        => $groups,
			'totals'        => $totals,
			'estimate'      => array(
				'items' => (int) ( $estimate['items'] ?? 0 ),
				'files' => (int) ( $estimate['files'] ?? 0 ),
				'bytes' => (int) ( $estimate['bytes'] ?? 0 ),
			),
			'compatibility' => $this->compatibility( $job ),
			// Rules only staging's .htaccess has, for a pull. Empty when there are none.
			'htaccess'      => self::htaccess_note( $job ),
			// The restore line shows only while a choice it caused is still open.
			'restored'      => $restored['open'] > 0 ? $this->restored_note( $job ) : '',
			'restored_open' => $restored['open'],
			'restored_uuid' => $restored['uuid'],
			'truncated'     => $truncated,
			// What Home says of the rows past the end of a list (HomeScreen::now()).
			'unlisted'      => $unlisted,
			// Folders only staging closes, of files past the end of a cut list: they have no row to say it at.
			'closed'        => array_map( 'strval', array_keys( $closed ) ),
			// Plugins and themes whose self made file changes a person ignores (Daniel, 2026-11-22): counted, never listed.
			'self_ignored'  => count( (array) ( $job->metrics['self_ignored'] ?? array() ) ),
			'ignored_list'  => self::ignored_list( $job ),
			// Items a person left out, or narrowed, in the check this one replaced, that changed since (carry_decisions()).
			'kept_back'     => array_values( array_map( 'strval', (array) ( $job->metrics['kept_back'] ?? array() ) ) ),
			// Different WordPress versions on the two sites (defer_version_items()), or empty when they match or are unknown.
			'versions'      => array_map( 'strval', (array) ( $job->metrics['wp_versions'] ?? array() ) ),
		);
		if ( JobStatus::REVIEW === $job->status ) {
			$this->remember_count( $job, \StageBridge\Admin\HomeScreen::change_count( $review ) );
		}
		return $review;
	}

	/**
	 * Which conflicts are about something an Undo made again as private and nobody published or changed since. The sites
	 * differ because of that Undo, not because a person edited it.
	 *
	 * @param int                               $pair_id  Pair.
	 * @param array<string, array{int, string}> $one_side Place in the list and fingerprint now, by UUID.
	 * @return list<int> Places in the list.
	 */
	private function made_by_undo( int $pair_id, array $one_side ): array {
		$places = array();
		foreach ( array() === $one_side ? array() : $this->jobs->latest( array( Rollback::JOB_TYPE ), array( JobStatus::COMPLETED, JobStatus::PARTIAL ), $pair_id ) as $undo ) {
			foreach ( $this->jobs->items_by_uuids( $undo->id, array_map( 'strval', array_keys( $one_side ) ) ) as $uuid => $item ) {
				if ( Rollback::made_private( $item ) === $one_side[ $uuid ][1] ) {
					$places[] = $one_side[ $uuid ][0];
					unset( $one_side[ $uuid ] );
				}
			}
			if ( array() === $one_side ) {
				break;
			}
		}
		return $places;
	}

	/**
	 * Name rows of the review that have no name yet, read together where the adapter can, and save the names at once.
	 *
	 * A name is saved only on an item nobody changed since it was read (WpdbJobStore::save_names()): a tick made
	 * meanwhile is never written over. An item that is not saved is named again by the next read.
	 *
	 * @param Job                                       $job         Job.
	 * @param array<string, list<array<string, mixed>>> $groups      Review groups, the rows changed in place.
	 * @param list<array{JobItem, string, int}>         $rows        Item, its group and its place there.
	 * @param list<array{JobItem, string}>              $changed     Items whose plan was changed already, each with the hash of the plan it was read with.
	 * @param SyncContext|null                          $context     Context of the job, opened when a name needs it.
	 * @param float|null                                $label_until Microtime after which no further item is named.
	 * @param string[]                                  $tiers       Support tier of each type.
	 */
	private function name_rows( Job $job, array &$groups, array $rows, array $changed, ?SyncContext &$context, ?float $label_until, array $tiers ): void {
		$saved = array();
		$read  = array();
		if ( null !== $label_until && microtime( true ) >= $label_until ) {
			$rows = array();
		}
		foreach ( $rows as $index => $row ) {
			$saved[ $index ] = self::saved_label( $row[0], $job );
			if ( null === $saved[ $index ] ) {
				$read[] = $row[0];
			}
		}
		if ( array() !== $read && null === $context ) {
			$context = $this->safe_context( $job );
		}
		$named = array() === $read || null === $context ? array() : self::named_together( $read, $context, true );
		foreach ( $rows as $index => list( $item, $group, $place ) ) {
			if ( null === $saved[ $index ] && ! isset( $named[ $item->id ] ) && null !== $label_until && microtime( true ) >= $label_until ) {
				// Named by itself, and the time for names is spent.
				continue;
			}
			$read_as             = WpdbJobStore::plan_hash( $item );
			$item->plan['label'] = $saved[ $index ] ?? ( null === $context ? self::item_key( $item ) : self::label( $item, $context, $named[ $item->id ] ?? null ) );
			// What was added to the row beside its description stays.
			$groups[ $group ][ $place ] = array_merge( $groups[ $group ][ $place ], self::describe( $item, $tiers ) );
			if ( null === $saved[ $index ] && ( null === $context || ( FileAdapter::TYPE !== $item->type && self::item_key( $item ) === $item->plan['label'] ) ) ) {
				// Its ID in place of a name: staging or the item could not be read now, so the next read asks again.
				continue;
			}
			$changed[] = array( $item, $read_as );
		}
		if ( JobStatus::REVIEW === $job->status ) {
			$this->jobs->save_names( $changed );
		}
	}

	/**
	 * Keep the number of changes a review counts on its check, with the selection version it was counted at,
	 * so Settings can say how many staging changes removing staging loses without building the review again
	 * (idle cost review of 23 December 2026, finding 5). Written only when it changed.
	 *
	 * @param Job $job   Check in review, as review() read it.
	 * @param int $count HomeScreen::change_count() of its review.
	 */
	private function remember_count( Job $job, int $count ): void {
		$selection = self::selection( $job );
		$stored    = array( $job->metrics['review_count'] ?? null, $job->metrics['review_count_selection'] ?? null );
		if ( array( $count, $selection ) === $stored ) {
			return;
		}
		// Only while the check is still in review; a newer request's metrics are never overwritten.
		$this->jobs->merge_metrics(
			$job->id,
			array(
				'review_count'           => $count,
				'review_count_selection' => $selection,
			),
			JobStatus::REVIEW
		);
	}

	/**
	 * The number of changes the review of a check counted when it was last built, or null when it is not known
	 * or a choice made in the review since may have changed it (every choice moves the selection version).
	 *
	 * @param Job $job Check in review.
	 */
	public function stored_change_count( Job $job ): ?int {
		$count = $job->metrics['review_count'] ?? null;
		if ( JobStatus::REVIEW !== $job->status || ! is_int( $count ) || self::selection( $job ) !== ( $job->metrics['review_count_selection'] ?? null ) ) {
			return null;
		}
		return max( 0, $count );
	}

	/**
	 * Products whose review rows share a name are told apart by SKU. Only
	 * those rows are looked up, in one query per site and type, and each SKU
	 * (or none) is kept on its item so it is read once.
	 *
	 * @param Job                                       $job     Job in review.
	 * @param array<string, list<array<string, mixed>>> $groups  Review groups, changed in place.
	 * @param array<string, array<int, JobItem>>        $unnamed Product items without a kept SKU, by group and row.
	 * @param SyncContext|null                          $context Context of the job, when the caller holds one.
	 */
	private function tell_apart( Job $job, array &$groups, array $unnamed, ?SyncContext $context ): void {
		if ( array() === $unnamed ) {
			return;
		}
		$names = array();
		foreach ( array( 'conflicts', 'additions', 'modifications', 'merges', 'deletions' ) as $group ) {
			foreach ( $groups[ $group ] as $entry ) {
				$names[ (string) $entry['label'] ] = ( $names[ (string) $entry['label'] ] ?? 0 ) + 1;
			}
		}
		$wanted = array();
		foreach ( $unnamed as $group => $rows ) {
			foreach ( $rows as $index => $item ) {
				$entry = $groups[ $group ][ $index ];
				if ( ( $names[ (string) $entry['label'] ] ?? 0 ) < 2 || '' === (string) $entry['key'] ) {
					continue;
				}
				$side = 'source' === $entry['key_side'] ? 'source' : 'destination';
				$wanted[ $side ][ $item->type ][ (string) $entry['key'] ][] = array( $group, $index );
			}
		}
		if ( array() === $wanted ) {
			return;
		}
		$context = $context ?? $this->safe_context( $job );
		if ( null === $context ) {
			return;
		}
		$told = array();
		foreach ( $wanted as $side => $types ) {
			$site = 'source' === $side ? $context->source() : $context->destination();
			foreach ( $types as $type => $keys ) {
				$adapter = $site->adapters()->get( (string) $type );
				if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\RowIdentifiers ) {
					continue;
				}
				$found = $adapter->row_identifiers( array_map( 'strval', array_keys( $keys ) ) );
				foreach ( $keys as $key => $places ) {
					$sku = (string) ( $found[ (string) $key ] ?? '' );
					foreach ( $places as $place ) {
						$item                                    = $unnamed[ $place[0] ][ $place[1] ];
						$read_as                                 = WpdbJobStore::plan_hash( $item );
						$item->plan['sku']                       = $sku;
						$told[]                                  = array( $item, $read_as );
						$groups[ $place[0] ][ $place[1] ]['sku'] = $sku;
					}
				}
			}
		}
		if ( JobStatus::REVIEW === $job->status ) {
			// As with the names, a tick made meanwhile is never written over.
			$this->jobs->save_names( $told );
		}
	}

	/**
	 * One line when a full restore set the pair's baselines aside (Daniel, 2026-11-17), or empty.
	 *
	 * The line names the restored parts (Daniel, 2026-11-30), one sentence per backup restored.
	 *
	 * @param Job $job Job in review.
	 */
	private function restored_note( Job $job ): string {
		// Recorded when the check was planned, so the review reads nothing more.
		$restored = $job->metrics['restored'] ?? null;
		if ( ! is_array( $restored ) ) {
			return '';
		}
		$restores = (array) ( $restored['restores'] ?? array() );
		if ( array() === $restores ) {
			// Planned before 2026-11-30: every part counted.
			$restores = array(
				array(
					'site'  => $restored['site'] ?? '',
					'at'    => $restored['at'] ?? 0,
					'label' => $restored['label'] ?? '',
					'parts' => RestorePoints::PARTS,
				),
			);
		}
		$lines = array();
		foreach ( $restores as $restore ) {
			$lines[] = self::restored_sentence( (array) $restore );
		}
		return implode( ' ', $lines );
	}

	/**
	 * The sentence for one restore: which site, which parts, which backup and when.
	 *
	 * @param array<string, mixed> $restore Site, time, backup name and parts.
	 */
	private static function restored_sentence( array $restore ): string {
		$live  = 'live' === ( $restore['site'] ?? '' );
		$at    = (int) ( $restore['at'] ?? 0 );
		$when  = $at > 0 ? (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $at ) : '';
		$label = (string) ( $restore['label'] ?? '' );
		$parts = \StageBridge\Recovery\RestoredParts::valid( $restore['parts'] ?? null ) ?? RestorePoints::PARTS;
		if ( array() === array_diff( RestorePoints::PARTS, $parts ) ) {
			$site = $live ? __( 'Live', 'stagebridge' ) : __( 'Staging', 'stagebridge' );
			return '' !== $label
				/* translators: 1: Live or Staging, 2: name of the backup, 3: date and time of the restore. */
				? sprintf( __( '%1$s was restored from the backup "%2$s" on %3$s, so every difference since is shown as a choice and nothing is deleted without one.', 'stagebridge' ), $site, $label, $when )
				/* translators: 1: Live or Staging, 2: date and time of the restore. */
				: sprintf( __( '%1$s was restored from a backup on %2$s, so every difference since is shown as a choice and nothing is deleted without one.', 'stagebridge' ), $site, $when );
		}
		$names = array(
			RestorePoints::DATABASE => __( 'database', 'stagebridge' ),
			'uploads'               => __( 'uploads', 'stagebridge' ),
			'plugins'               => __( 'plugins', 'stagebridge' ),
			'themes'                => __( 'themes', 'stagebridge' ),
			'mu-plugins'            => __( 'must-use plugins', 'stagebridge' ),
		);
		$list  = wp_sprintf(
			'%l',
			array_map(
				static function ( string $part ) use ( $names ): string {
					return $names[ $part ];
				},
				$parts
			)
		);
		$what  = $live
			/* translators: %s: the restored parts of the site, such as "themes" or "database and uploads". */
			? sprintf( __( 'Live\'s %s', 'stagebridge' ), $list )
			/* translators: %s: the restored parts of the site, such as "themes" or "database and uploads". */
			: sprintf( __( 'Staging\'s %s', 'stagebridge' ), $list );
		if ( array( RestorePoints::DATABASE ) === $parts ) {
			return '' !== $label
				/* translators: 1: the restored part of a site, such as "Live's database", 2: name of the backup, 3: date and time of the restore. */
				? sprintf( __( '%1$s was restored from the backup "%2$s" on %3$s, so every difference in it since is shown as a choice and nothing in it is deleted without one.', 'stagebridge' ), $what, $label, $when )
				/* translators: 1: the restored part of a site, such as "Live's database", 2: date and time of the restore. */
				: sprintf( __( '%1$s was restored from a backup on %2$s, so every difference in it since is shown as a choice and nothing in it is deleted without one.', 'stagebridge' ), $what, $when );
		}
		return '' !== $label
			/* translators: 1: the restored parts of a site, such as "Live's themes", 2: name of the backup, 3: date and time of the restore. */
			? sprintf( __( '%1$s were restored from the backup "%2$s" on %3$s, so every difference in them since is shown as a choice and nothing in them is deleted without one.', 'stagebridge' ), $what, $label, $when )
			/* translators: 1: the restored parts of a site, such as "Live's themes", 2: date and time of the restore. */
			: sprintf( __( '%1$s were restored from a backup on %2$s, so every difference in them since is shown as a choice and nothing in them is deleted without one.', 'stagebridge' ), $what, $when );
	}

	/**
	 * Baseline, source and destination of one conflict.
	 *
	 * Values are read now, from both sites, so they show what would be kept.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $uuid   Resource UUID.
	 * @return array{item: array<string, mixed>, fields: list<string>, baseline: array<string, mixed>, source: array<string, string>|null, destination: array<string, string>|null}
	 * @throws Refusal When the item is not a conflict of the job.
	 */
	public function conflict( int $job_id, string $uuid ): array {
		$job  = $this->sync_job( $job_id );
		$item = $this->jobs->find_item( $job->id, $uuid );
		if ( null === $item || '' === $item->conflict_type ) {
			throw new Refusal( __( 'This conflict does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$context = $this->safe_context( $job );
		$fields  = array_values( array_map( 'strval', (array) ( $item->conflict_data['fields'] ?? array() ) ) );
		$source  = null === $context ? null : self::values( $context->source()->adapter( $item->type ), $item->plan_string( 'source_key' ), $fields, $context->source() );
		$theirs  = null === $context ? null : self::values( $context->destination()->adapter( $item->type ), self::destination_key( $item, $context ), $fields, $context->destination() );
		$labels  = array();
		foreach ( array_merge( $fields, array_keys( (array) ( $source['shown'] ?? array() ) ), array_keys( (array) ( $theirs['shown'] ?? array() ) ) ) as $field ) {
			$labels[ (string) $field ] = self::field_label( $item, (string) $field );
			// Two different stored values never read the same: show what is stored instead.
			if ( null !== $source && null !== $theirs && isset( $source['shown'][ $field ], $theirs['shown'][ $field ] ) && $source['shown'][ $field ] === $theirs['shown'][ $field ] && $source['raw'][ $field ] !== $theirs['raw'][ $field ] ) {
				$source['shown'][ $field ] = $source['raw'][ $field ];
				$theirs['shown'][ $field ] = $theirs['raw'][ $field ];
			}
		}

		return array(
			'item'            => self::describe( $item ),
			'fields'          => $fields,
			// What a person calls each field, in place of its key.
			'labels'          => $labels,
			'baseline'        => array(
				'exists'      => null !== $item->plan_string( 'baseline_fingerprint' ),
				'state'       => (string) $item->plan_string( 'baseline_state' ),
				'fingerprint' => (string) $item->plan_string( 'baseline_fingerprint' ),
			),
			'source'          => null === $source ? null : $source['shown'],
			'destination'     => null === $theirs ? null : $theirs['shown'],
			// The stored values, for the people and tools that need them exactly.
			'source_raw'      => null === $source ? null : $source['raw'],
			'destination_raw' => null === $theirs ? null : $theirs['raw'],
		);
	}

	/**
	 * Resolve a conflict, or every conflict of the same plugin, theme or must use plugins.
	 *
	 * @param int    $job_id      Job ID.
	 * @param string $uuid        Resource UUID.
	 * @param string $resolution  Keep source, keep destination or skip.
	 * @param bool   $whole_group Apply to every conflict held with it in its package.
	 * @param bool   $restored    Apply to every choice a full restore made necessary.
	 * @return list<array<string, mixed>> Resolved items.
	 * @throws Refusal When the resolution is not offered or the item is not a conflict of the job.
	 */
	public function resolve( int $job_id, string $uuid, string $resolution, bool $whole_group = false, bool $restored = false ): array {
		$job = $this->sync_job( $job_id );
		if ( ! in_array( $resolution, self::RESOLUTIONS, true ) ) {
			throw new Refusal( __( 'Choose keep source, keep destination or skip.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$item = $this->jobs->find_item( $job->id, $uuid );
		if ( null === $item || '' === $item->conflict_type ) {
			throw new Refusal( __( 'This conflict does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! $restored && \StageBridge\Kernel\Jobs\Resolution::KEEP_SOURCE === $resolution && isset( $item->plan['twin'] ) ) {
			throw new Refusal( __( 'The receiving site already has another one with the same name. Putting this one there would make a second one, so it is not offered. Rename or remove one of the two and check again.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$targets = array( $item );
		$group   = self::package( $item );
		if ( $restored ) {
			// One answer for every choice a full restore made necessary ("Keep live for all").
			if ( empty( $item->plan['restored_aside'] ) ) {
				throw new Refusal( __( 'This conflict does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$targets = array();
			foreach ( $this->kernel->each_item( $job->id ) as $other ) {
				if ( '' !== $other->conflict_type && ! empty( $other->plan['restored_aside'] ) && empty( $other->plan['internal'] ) ) {
					$targets[] = $other;
				}
			}
			$whole_group = false;
		}
		if ( $whole_group && '' !== $group ) {
			$targets = array();
			foreach ( $this->kernel->each_item( $job->id ) as $other ) {
				if ( '' !== $other->conflict_type && self::package( $other ) === $group ) {
					$targets[] = $other;
				}
			}
		}

		$resolved = array();
		$before   = array();
		foreach ( $targets as $target ) {
			if ( \StageBridge\Kernel\Jobs\Resolution::KEEP_SOURCE === $resolution && isset( $target->plan['twin'] ) ) {
				// Never a second one with the same name, also when choosing for all: it stays undecided.
				continue;
			}
			$before[]   = clone $target;
			$resolved[] = self::describe( $this->kernel->resolve( $job->id, $target->uuid, $resolution ) );
		}
		if ( $this->theme_unsafe( $job ) ) {
			// Live must always keep a working theme: the choice is put back as it was, and the person is told why.
			foreach ( $before as $old ) {
				$this->jobs->save_item( $old );
			}
			throw new Refusal( self::theme_refusal(), Refusal::INVALID, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $resolved;
	}

	/**
	 * Leave a change out of this pull or push for later, or put it back.
	 *
	 * Plugin and theme files move together, so their files cannot be left
	 * out one by one.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $uuid   Resource UUID.
	 * @param bool   $defer  True to leave it out, false to put it back.
	 * @return array<string, mixed> The item.
	 * @throws Refusal When the job is not in review or the item cannot be left out.
	 */
	public function defer( int $job_id, string $uuid, bool $defer ): array {
		$job  = $this->sync_job( $job_id );
		$item = $this->jobs->find_item( $job->id, $uuid );
		if ( null === $item ) {
			throw new Refusal( __( 'This change does not exist.', 'stagebridge' ), Refusal::NOT_FOUND, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! empty( $item->plan['generated'] ) ) {
			return $this->defer_folder( $job_id, Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) ), $defer );
		}
		if ( '' !== self::package( $item ) ) {
			throw new Refusal( __( 'A plugin or theme moves with its files, settings and switch together, so they cannot be left out one by one.', 'stagebridge' ), Refusal::INVALID, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$media = (string) $item->plan_string( 'media_of' );
		if ( '' !== $media && '' === $item->conflict_type && $media !== $uuid ) {
			// A size file goes with its image: the choice is the image's.
			return $this->defer( $job_id, $media, $defer );
		}
		try {
			if ( ! empty( $item->plan['media_files'] ) ) {
				// An image is one choice: its size files follow the row (group_media_files()).
				foreach ( $this->kernel->each_item( $job->id ) as $file ) {
					if ( $uuid === $file->plan_string( 'media_of' ) && '' === $file->conflict_type && ! empty( $file->plan['deferred'] ) !== $defer ) {
						$this->kernel->defer( $job->id, $file->uuid, $defer );
					}
				}
			}
			$changed = self::describe( $this->kernel->defer( $job->id, $uuid, $defer ) );
			foreach ( (array) ( $item->plan['limited_parts'] ?? array() ) as $part ) {
				// The design and texts of a page that a members plugin limits go with the page (mark_limited()), and the
				// pages below a new one that live closes only through it (closed_through()).
				$part = $this->jobs->find_item( $job->id, (string) $part );
				if ( null !== $part && '' === $part->conflict_type && ! empty( $part->plan['deferred'] ) !== $defer ) {
					$this->leave_out( $job, $part, $defer );
				}
			}
			foreach ( $defer ? array() : (array) ( $item->plan[ SettingTargets::ABOVE ] ?? array() ) as $above ) {
				$above = $this->jobs->find_item( $job->id, (string) $above );
				if ( null !== $above && ! empty( $above->plan['deferred'] ) ) {
					$this->leave_out( $job, $above, false );
				}
			}
			return $changed;
		} catch ( \InvalidArgumentException $e ) {
			// The kernel refuses before it changes anything; only an image's size files may have moved first.
			if ( isset( $item->plan[ BringBack::WITH ] ) ) {
				$refusal = __( 'This item comes back with the page, post or product it belongs to. Tick that one instead.', 'stagebridge' );
			} elseif ( isset( $item->plan['follows_owner'] ) ) {
				$refusal = __( 'This removal goes with the page, post or product it belongs to. It follows that one.', 'stagebridge' );
			} elseif ( isset( $item->plan[ GroupFollowers::FOLLOWS ] ) ) {
				$refusal = __( 'This change relinks translations without an item this check removes. Tick that removal instead.', 'stagebridge' );
			} elseif ( isset( $item->plan[ GroupFollowers::WITH_OFFER ] ) ) {
				$refusal = __( 'This change links a translation to an item brought back. Tick that item instead.', 'stagebridge' );
			} elseif ( ! empty( $item->plan['held_with_parent'] ) ) {
				$refusal = __( 'This item goes with the menu it belongs to. Decide the menu instead.', 'stagebridge' );
			} else {
				$refusal = __( 'This change cannot be left out. Items changed on both sites are decided instead.', 'stagebridge' );
			}
			throw new Refusal( $refusal, Refusal::INVALID, empty( $item->plan['media_files'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		} catch ( \LogicException $e ) {
			throw new Refusal( __( 'Only a check waiting for review can change what it includes.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/** Narrow the approved semantic fields using the existing authenticated review route.
	 *
	 * @param int      $job_id Job ID.
	 * @param string   $uuid Resource UUID.
	 * @param string[] $fields Approved fields.
	 * @return array<string,mixed>
	 * @throws Refusal When review is closed or a field was not offered.
	 */
	public function select_fields( int $job_id, string $uuid, array $fields ): array {
		$job = $this->sync_job( $job_id );
		try {
			return self::describe( $this->kernel->select_fields( $job->id, $uuid, $fields ) );
		} catch ( \InvalidArgumentException $error ) {
			throw new Refusal( __( 'Select only the independent fields offered in this review.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON, escaped where shown.
		} catch ( \LogicException $error ) {
			throw new Refusal( __( 'Only a check waiting for review can change what it includes.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON, escaped where shown.
		}
	}

	/**
	 * Ignore what a plugin or theme changed by itself, at the versions this check found (Daniel, 2026-11-22).
	 *
	 * @param int    $job_id  Check in review.
	 * @param int    $pair_id Pair the check belongs to.
	 * @param string $package Plugin or theme key.
	 * @return array<string, mixed>
	 * @throws Refusal When the check, pair or package does not fit.
	 */
	public function ignore_self_changes( int $job_id, int $pair_id, string $package ): array {
		$job = $this->sync_job( $job_id );
		if ( $job->pair_id !== $pair_id ) {
			throw new Refusal( __( 'This push or pull does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new Refusal( __( 'Only a check waiting for review can change what it includes.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$manifest = null;
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && ( $entry['package'] ?? null ) === $package ) {
				$manifest = $entry;
			}
		}
		if ( ! IgnoredSelfChanges::valid_key( $package ) || ! in_array( $package, array_map( 'strval', (array) ( $job->metrics['self_changed'] ?? array() ) ), true ) || null === $manifest || '' === (string) ( $manifest['source_version'] ?? '' ) ) {
			throw new Refusal( __( 'This plugin or theme has no changes of its own in this check.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		// What is ignored is exactly these files, as they are now.
		$marks = array();
		$mine  = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['self_changed'] ) && self::package( $item ) === $package && '' !== self::item_key( $item ) ) {
				$marks[ self::item_key( $item ) ] = self::self_mark( $item );
				$mine[]                           = $item->uuid;
			}
		}
		if ( array() === $marks ) {
			throw new Refusal( __( 'This plugin or theme has no changes of its own in this check.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( count( $marks ) > IgnoredSelfChanges::MAX_FILES ) {
			$message = sprintf(
				/* translators: %s: number of files. */
				__( 'This plugin or theme changed %s files by itself, too many to ignore one by one. They stay left out of the pull or push.', 'stagebridge' ),
				number_format_i18n( count( $marks ) )
			);
			throw new Refusal( $message, Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		// Leave the group unticked first, with the conflicts it held released again, so nothing hidden can be applied.
		try {
			$this->set_files( $job, $package, false );
		} catch ( \LogicException $e ) {
			throw new Refusal( __( 'This plugin or theme cannot be left out right now. Reload the page and try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		IgnoredSelfChanges::ignore( $pair_id, $job->direction, $package, (string) ( $manifest['name'] ?? '' ), (string) $manifest['source_version'], (string) ( $manifest['destination_version'] ?? '' ), $marks );
		foreach ( $mine as $uuid ) {
			$item = $this->jobs->find_item( $job->id, $uuid );
			if ( null !== $item ) {
				$item->plan['self_ignored'] = true;
				$this->jobs->save_item( $item );
			}
		}
		$job                                      = $this->sync_job( $job_id );
		$job->metrics['self_ignored'][ $package ] = count( $marks );
		$this->jobs->save( $job );
		return array( 'package' => $package );
	}

	/**
	 * Leave a whole plugin, theme or the must use plugins out of this pull or push, or put it back.
	 *
	 * Every file of the package changes together, so the package never ends
	 * up with files of two versions. Its settings and switching it on or off
	 * go with it. A package with a file conflict is decided instead.
	 *
	 * The files a plugin or theme changed by itself are a group of their own
	 * (docs/internal-changes.md): part "files" includes or leaves out only
	 * that group, part "main" only the rest of the package, no part both.
	 *
	 * @param int    $job_id  Job ID.
	 * @param string $package Package, for example "plugins/woocommerce".
	 * @param bool   $defer   True to leave it for later, false to include it.
	 * @param string $part    "files", "main" or empty for the whole package.
	 * @return array{package: string, deferred: bool, files: int, conflicts: int}
	 * @throws Refusal When the job is not in review or the package cannot be left out.
	 */
	public function defer_package( int $job_id, string $package, bool $defer, string $part = '' ): array {
		$job = $this->sync_job( $job_id );
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new Refusal( __( 'Only a check waiting for review can change what it includes.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$own = array( 'files' => 0, 'conflicts' => 0 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short counter.
		// A plugin or theme new to the destination cannot be switched on without its files.
		$needs_files = $this->new_to_destination( $job, $package );
		if ( 'activation' === $part && ! $defer && $needs_files && $this->files_left_out( $job, $package ) ) {
			throw new Refusal( __( 'This plugin or theme is new here, so it can only be switched on together with its files. Tick its files first.', 'stagebridge' ), Refusal::INVALID, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( 'main' !== $part && 'activation' !== $part ) {
			try {
				$own = $this->set_files( $job, $package, ! $defer );
			} catch ( \LogicException $e ) {
				throw new Refusal( __( 'This plugin or theme cannot be left out right now. Reload the page and try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}

		$targets = array();
		$removal = 'files' !== $part && $this->removal_package( $job, $package );
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( self::package( $item ) !== $package || 'files' === $part || ! empty( $item->plan['self_changed'] ) ) {
				continue;
			}
			if ( $removal ) {
				// Deleted on staging (defer_removals()): its files, settings and switch are one choice. Files
				// changed on live are a conflict decided on its own row.
				if ( '' === $item->conflict_type && ( $defer ? ItemStatus::PENDING === $item->status : ! empty( $item->plan['deferred'] ) ) ) {
					$targets[] = $item;
				}
				continue;
			}
			$switch = self::is_activation( $item ) && '' === $item->conflict_type;
			if ( ( 'activation' === $part && ! $switch ) || ( 'main' === $part && $switch && ! $needs_files ) ) {
				// Each part moves on its own, except that leaving out the files of a new plugin leaves out its switch too.
				continue;
			}
			if ( '' !== $item->conflict_type && FileAdapter::TYPE !== $item->type ) {
				// A setting changed on both sites is decided on its own.
				continue;
			}
			if ( '' !== $item->conflict_type ) {
				$refusal = __( 'This plugin or theme changed on both sites, so it is decided instead of left out.', 'stagebridge' );
				// Nothing changed unless the files the plugin changed by itself were already moved above.
				throw new Refusal( $refusal, Refusal::INVALID, 0 === $own['files'] + $own['conflicts'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			if ( $defer && ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ) {
				// Only changes are left out. Bookkeeping, such as a setting a full restore set aside and
				// found equal on both sites, is adopted into the baseline whatever is ticked.
				continue;
			}
			if ( $defer ? ItemStatus::PENDING === $item->status : ! empty( $item->plan['deferred'] ) ) {
				$targets[] = $item;
			}
		}
		if ( array() === $targets && 0 === $own['files'] + $own['conflicts'] && ! $this->package_listed( $job, $package ) ) {
			throw new Refusal( __( 'This change does not exist.', 'stagebridge' ), Refusal::NOT_FOUND, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		$done = array();
		try {
			foreach ( $targets as $item ) {
				$this->kernel->defer( $job->id, $item->uuid, $defer );
				$done[] = $item->uuid;
			}
		} catch ( \LogicException $e ) {
			// Put back what changed, so the package is never split.
			foreach ( $done as $uuid ) {
				try {
					$this->kernel->defer( $job->id, $uuid, ! $defer );
				} catch ( \LogicException $ignored ) {
					continue;
				}
			}
			throw new Refusal( __( 'This plugin or theme cannot be left out right now. Reload the page and try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( Packages::THEME === Packages::kind( $package ) && $this->theme_unsafe( $job ) ) {
			// Live must always keep a working theme: put back what changed and say why.
			foreach ( array_reverse( $done ) as $uuid ) {
				try {
					$this->kernel->defer( $job->id, $uuid, ! $defer );
				} catch ( \LogicException $ignored ) {
					continue;
				}
			}
			throw new Refusal( self::theme_refusal(), Refusal::INVALID, true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}

		return array(
			'package'   => $package,
			'deferred'  => $defer,
			'files'     => count( $done ) + $own['files'],
			'conflicts' => $own['conflicts'],
		);
	}

	/**
	 * Whether a row is an overlay removal (SEO data, a theme layout) that follows its page, post or
	 * product's removal (Planner::follow_owners()), so a person sees the two as one item.
	 *
	 * @param JobItem $item  Item.
	 * @param string  $group Its review group.
	 */
	private static function follows_owner( JobItem $item, string $group ): bool {
		return 'deletions' === $group && '' === $item->conflict_type && '' !== (string) $item->plan_string( 'follows_owner' );
	}

	/**
	 * Whether an item removes something from the destination when the job runs.
	 *
	 * @param JobItem $item Item.
	 */
	private static function removes( JobItem $item ): bool {
		return Action::DELETE === $item->action && ItemStatus::PENDING === $item->status && empty( $item->plan['deferred'] ) && '' === $item->conflict_type;
	}

	/**
	 * Whether a package is a plugin or theme deleted on staging, left to one choice (defer_removals()).
	 *
	 * @param Job    $job     Job.
	 * @param string $package Package.
	 */
	private function removal_package( Job $job, string $package ): bool {
		if ( SyncKernel::DIRECTION_PUSH !== $job->direction ) {
			return false;
		}
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['removal'] ) && self::package( $item ) === $package ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Theme packages a site runs: its active theme and that theme's parent.
	 *
	 * @param \StageBridge\Kernel\Site $site Site.
	 * @return list<string>
	 */
	private static function themes_of( \StageBridge\Kernel\Site $site ): array {
		try {
			$state = $site->adapter( ThemeStateAdapter::TYPE )->export( ThemeStateAdapter::KEY );
		} catch ( \RuntimeException | \LogicException $e ) {
			return array();
		}
		$themes = array();
		foreach ( array( 'stylesheet', 'template' ) as $key ) {
			$name = (string) ( $state[ $key ] ?? '' );
			if ( '' !== $name && ThemeStateAdapter::valid( $name ) ) {
				$themes[] = 'themes/' . $name;
			}
		}
		return array_values( array_unique( $themes ) );
	}

	/**
	 * Whether the ticks of a pull into live would leave live without a working theme (round 2 review, 2026-12-06):
	 * a theme live runs (its theme or that theme's parent) is removed while live still runs it, or live is
	 * switched to a theme whose files are left out.
	 *
	 * @param Job $job Job in review.
	 */
	private function theme_unsafe( Job $job ): bool {
		$live = array_map( 'strval', (array) ( $job->metrics['live_themes'] ?? array() ) );
		if ( SyncKernel::DIRECTION_PUSH !== $job->direction || array() === $live ) {
			return false;
		}
		$runs = false;
		$to   = array();
		// What runs is what is pending and ticked, a conflict included once it is resolved (SyncKernel::resolve()).
		$will = static function ( JobItem $item ): bool {
			return ItemStatus::PENDING === $item->status && empty( $item->plan['deferred'] );
		};
		// Two light reads, a page at a time: the theme switch, then the files.
		foreach ( \StageBridge\Kernel\Jobs\ItemPages::of( $this->jobs, $job->id, array(), array( ThemeStateAdapter::TYPE ) ) as $item ) {
			$runs = $will( $item ) && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true );
			$to   = (array) ( $item->plan['switch_to'] ?? array() );
		}
		$target = $runs ? array_map( 'strval', $to ) : $live;
		foreach ( $this->jobs->each_of( $job->id, array(), array( FileAdapter::TYPE ) ) as $item ) {
			$package = self::package( $item );
			if ( FileAdapter::TYPE === $item->type && in_array( $package, $target, true ) && ( ( $will( $item ) && Action::DELETE === $item->action ) || ( $runs && ! empty( $item->plan['deferred'] ) && Action::CREATE === $item->plan_string( 'planned_action' ) ) ) ) {
				// A file of the theme live runs after the pull is removed, or one it needs is left out.
				return true;
			}
		}
		return false;
	}

	/**
	 * Why a choice that would leave live without a working theme is refused.
	 */
	private static function theme_refusal(): string {
		return __( 'Live would be left without a working theme. Its theme can only be removed together with the theme live switches to, its files and the switch.', 'stagebridge' );
	}

	/**
	 * Whether an item switches a plugin on or off, or changes the active theme.
	 *
	 * @param JobItem $item Item.
	 */
	private static function is_activation( JobItem $item ): bool {
		return PluginStateAdapter::TYPE === $item->type || ThemeStateAdapter::TYPE === $item->type;
	}

	/**
	 * Whether the destination has no files of a package yet, so it cannot be switched on before they arrive.
	 *
	 * @param Job    $job     Job.
	 * @param string $package Package.
	 */
	private function new_to_destination( Job $job, string $package ): bool {
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && ( $manifest['package'] ?? null ) === $package ) {
				return isset( $manifest['source_files'], $manifest['destination_files'] ) && 0 === (int) $manifest['destination_files'] && (int) $manifest['source_files'] > 0;
			}
		}
		return false;
	}

	/**
	 * Whether any file of a package is left out of the job.
	 *
	 * @param Job    $job     Job.
	 * @param string $package Package.
	 */
	private function files_left_out( Job $job, string $package ): bool {
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( self::package( $item ) === $package && FileAdapter::TYPE === $item->type && ! empty( $item->plan['deferred'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any file of a package is in a job.
	 *
	 * @param Job    $job     Job.
	 * @param string $package Package.
	 */
	private function package_listed( Job $job, string $package ): bool {
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( self::package( $item ) === $package ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Change what a check in review includes, one change at a time.
	 *
	 * Unticking, ticking, choosing fields and deciding conflicts run under the
	 * job lease, so two quick clicks never overlap and an approval never runs
	 * in between. A click that finds the lease taken waits for it briefly.
	 * Every change, even one that failed half way, moves the selection
	 * version, and approve() refuses a version the page did not see.
	 *
	 * A change is refused before it runs when the check moved since the page
	 * that sent it last saw it ($expected): another tab changed it, so this
	 * page no longer shows what is saved.
	 *
	 * @param int               $job_id   Job ID.
	 * @param int               $expected Selection version the page shows (selection()).
	 * @param callable(): mixed $change   The change, for example a call of defer().
	 * @return array{result: mixed, selection: int, counts: array{changes: int, choices: int, left: int, removals: int}|null, rows: array<string, array{deferred: bool, held: bool}>, waiting: array<string, bool>, state: array<string, array{deferred: bool, held: bool}>} Its result, the selection version after it, the button's counts, the rows that moved and the rows whose note shows (SettingTargets).
	 * @throws Refusal When the check is not in review, moved since the page saw it, or another request keeps it busy.
	 */
	public function change_selection( int $job_id, int $expected, callable $change ): array {
		// The rows are counted before and after the change: each file is checked against the exclusions once.
		$this->excluded_known = array();
		try {
			return $this->change_under_lease( $job_id, $expected, $change );
		} finally {
			$this->excluded_known = null;
		}
	}

	/**
	 * What change_selection() does.
	 *
	 * @param int               $job_id   Job ID.
	 * @param int               $expected Selection version the page shows.
	 * @param callable(): mixed $change   The change.
	 * @return array{result: mixed, selection: int, counts: array{changes: int, choices: int, left: int, removals: int}|null, rows: array<string, array{deferred: bool, held: bool}>, waiting: array<string, bool>, state: array<string, array{deferred: bool, held: bool}>}
	 * @throws Refusal When the check is not in review, moved since the page saw it, or another request keeps it busy.
	 */
	private function change_under_lease( int $job_id, int $expected, callable $change ): array {
		$job   = $this->sync_job( $job_id );
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		$tries = 0;
		while ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			if ( ++$tries >= self::SELECTION_TRIES ) {
				throw new Refusal( __( 'Another request is still saving a choice for this check. Try again in a moment.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			usleep( 100000 );
		}
		$version = 0;
		$result  = null;
		$before  = null;
		try {
			$job = $this->sync_job( $job_id );
			try {
				$before = $this->tally( $job_id )['rows'];
			} catch ( \Throwable $e ) {
				$before = null;
			}
			if ( JobStatus::REVIEW !== $job->status ) {
				throw new Refusal( __( 'Only a check waiting for review can change what it includes.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			if ( self::selection( $job ) !== $expected ) {
				// Nothing ran, so the version stays where it is.
				throw new Refusal( __( 'This check was changed somewhere else, for example in another tab, so this screen no longer shows what is saved. Nothing was changed. Reload the review.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			try {
				$result = $change();
			} catch ( Refusal $e ) {
				$refused = $e;
			} finally {
				// A change that failed half way may still have changed something, so the version moves either way.
				$job                     = $this->sync_job( $job_id );
				$version                 = self::selection( $job ) + 1;
				$job->scope['selection'] = $version;
				$this->jobs->save_if_status( $job, JobStatus::REVIEW );
			}
		} finally {
			$this->leases->release( $lease, $owner );
		}
		if ( isset( $refused ) ) {
			// The page learns the new version, so a refusal that changed nothing leaves its review usable.
			throw $refused->with_selection( $version ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A refusal already translated, returned as JSON and escaped where shown.
		}
		$counts  = null;
		$moved   = array();
		$waiting = array();
		$saved   = array();
		try {
			$after   = $this->tally( $job_id );
			$saved   = $after['rows'];
			$waiting = $after['waiting'];
			$counts  = array(
				'changes'  => $after['changes'],
				'choices'  => $after['choices'],
				'left'     => $after['left'],
				'removals' => $after['removals'],
			);
			foreach ( $after['rows'] as $uuid => $state ) {
				if ( null !== $before && ( $before[ $uuid ] ?? null ) !== $state ) {
					$moved[ $uuid ] = $state;
				}
			}
		} catch ( \Throwable $e ) {
			$counts = null;
			$moved  = array();
			$saved  = array();
		}
		return array(
			'result'    => $result,
			'selection' => $version,
			// What the pull button counts now, and the rows another row moved (an owner's overlays, a plugin's switch).
			// Null when it could not be worked out: the choice is saved and the page counts for itself.
			'counts'    => $counts,
			'rows'      => $moved,
			// Settings that would be left as they are, as ticked now (SettingTargets): their notes are shown or hidden.
			'waiting'   => $waiting,
			// Every row as it is saved now. Empty when it could not be worked out.
			'state'     => $saved,
		);
	}

	/**
	 * Save several ticks as one change of what a check includes, in the order they were made.
	 *
	 * Each tick runs as it would in a request of its own, and one that is refused does not stop the next. The
	 * checks around them are change_selection()'s: one lease, one version, and nothing at all once the check moved
	 * or started. Every item of the check is read for the counts once, not once for each tick.
	 *
	 * @param int                      $job_id   Job ID.
	 * @param int                      $expected Selection version the page shows (selection()).
	 * @param array<int, mixed>        $ticks    Ticks, as defer_tick() takes them.
	 * @param (callable(): float)|null $now     Seconds, for tests.
	 * @return array{results: list<array<string, mixed>>, selection: int, counts: array{changes: int, choices: int, left: int, removals: int}|null, rows: array<string, array{deferred: bool, held: bool}>, waiting: array<string, bool>} An answer for each tick this request got to. The page sends the others again.
	 * @throws Refusal When a tick does not name one thing, or as change_selection().
	 */
	public function change_ticks( int $job_id, int $expected, array $ticks, ?callable $now = null ): array {
		$now = $now ?? static function (): float {
			return microtime( true );
		};
		if ( array() === $ticks || count( $ticks ) > self::TICKS_AT_ONCE ) {
			throw new Refusal( __( 'Choose a change.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		foreach ( $ticks as $tick ) {
			if ( ! is_array( $tick ) || ! isset( $tick['defer'] ) || 1 !== count( array_filter( array( $tick['uuid'] ?? null, $tick['package'] ?? null, $tick['folder'] ?? null ), 'is_string' ) ) ) {
				throw new Refusal( __( 'Choose a change.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
		}
		$changed = $this->change_selection(
			$job_id,
			$expected,
			function () use ( $job_id, $ticks, $now ): array {
				$results = array();
				$until   = $now() + self::TICKS_SECONDS;
				foreach ( $ticks as $tick ) {
					if ( array() !== $results && $now() >= $until ) {
						break;
					}
					try {
						$done      = $this->defer_tick( $job_id, $tick );
						$results[] = array(
							'saved'     => true,
							'conflicts' => (int) ( $done['conflicts'] ?? 0 ),
						);
					} catch ( Refusal $e ) {
						$results[] = array(
							'saved'     => false,
							'message'   => $e->getMessage(),
							'unchanged' => $e->unchanged(),
						);
					}
				}
				return $results;
			}
		);
		foreach ( $changed['result'] as $index => $result ) {
			// How the row a tick named ended: a later tick of the list may have moved it.
			$changed['result'][ $index ]['row'] = $changed['state'][ self::tick_row( $ticks[ $index ] ) ] ?? null;
		}
		return array(
			'results'   => $changed['result'],
			'selection' => $changed['selection'],
			'counts'    => $changed['counts'],
			'rows'      => $changed['rows'],
			'waiting'   => $changed['waiting'],
		);
	}

	/**
	 * Key of the review row a tick names, as tally() keys its rows.
	 *
	 * @param array<string, mixed> $tick Tick, as defer_tick() takes it.
	 */
	private static function tick_row( array $tick ): string {
		if ( isset( $tick['folder'] ) ) {
			return 'generated-' . substr( hash( 'sha256', (string) $tick['folder'] ), 0, 16 );
		}
		if ( isset( $tick['package'] ) ) {
			$part = (string) ( $tick['part'] ?? '' );
			return 'package-' . ( in_array( $part, array( '', 'main' ), true ) ? '' : $part . '-' ) . substr( hash( 'sha256', (string) $tick['package'] ), 0, 16 );
		}
		return (string) $tick['uuid'];
	}

	/**
	 * Leave out or include what one tick names: a folder of generated files, a plugin or theme, or an item.
	 *
	 * @param int                  $job_id Job ID.
	 * @param array<string, mixed> $tick   Folder, package with its part, or uuid, and defer.
	 * @return array<string, mixed>
	 * @throws Refusal When nothing is named, or the change is refused.
	 */
	public function defer_tick( int $job_id, array $tick ): array {
		if ( isset( $tick['folder'] ) ) {
			return $this->defer_folder( $job_id, (string) $tick['folder'], (bool) $tick['defer'] );
		}
		if ( isset( $tick['package'] ) ) {
			return $this->defer_package( $job_id, (string) $tick['package'], (bool) $tick['defer'], (string) ( $tick['part'] ?? '' ) );
		}
		if ( ! isset( $tick['uuid'] ) ) {
			throw new Refusal( __( 'Choose a change.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $this->defer( $job_id, (string) $tick['uuid'], (bool) $tick['defer'] );
	}

	/**
	 * Version of what a check includes: it moves with every change made in review.
	 *
	 * @param Job $job Sync job.
	 */
	public static function selection( Job $job ): int {
		return max( 0, (int) ( $job->scope['selection'] ?? 0 ) );
	}

	/**
	 * Approve a reviewed job so the coordinator can run it.
	 *
	 * @param int $job_id    Job ID.
	 * @param int $selection Selection version the page showed (selection()). Required, so no page approves blind.
	 * @throws Refusal When the job is not in review, or what it includes is not what the page showed.
	 */
	public function approve( int $job_id, int $selection ): Job {
		$job = $this->sync_job( $job_id );
		$this->require_no_full_restore();
		$this->require_no_removal( $job->pair_id );
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		PluginTables::validate_classifications();
		if ( $this->theme_unsafe( $job ) ) {
			// The final gate (round 3 review): whatever the order of the choices, live never runs a theme whose files go or never came.
			throw new Refusal( self::theme_refusal(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$kernel = $this->kernel;
		$job    = $this->approve_with_checkpoint(
			$job,
			CheckpointOwner::PURPOSE_UNDO,
			$this->destination_of( $job->pair_id, $job->direction ),
			function ( Job $job ) use ( $kernel, $selection ): Job {
				if ( self::unsettled( $job ) ) {
					$refusal = new Refusal( __( 'The check stopped before its review was complete, so nothing was changed. Check again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					throw $refusal->needing_check();
				}
				// Another staging site's pull changed live after this check began: the review would mislead.
				$changed = $this->outdated_by_other_pair( $job, true );
				if ( null !== $changed ) {
					/* translators: %s: name or address of the other staging site. */
					$refusal = new Refusal( sprintf( __( 'Live changed since this check because a pull from staging site %s, or its undo, finished. Check again.', 'stagebridge' ), $this->pair_label( $changed->pair_id ) ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					throw $refusal->needing_check();
				}
				// A review of other parts of the site than Settings now chooses would copy what the person left out.
				if ( $this->outdated_by_groups( $job ) ) {
					$refusal = new Refusal( __( 'The parts of the site chosen in Settings changed since this check. Check again before pulling.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					throw $refusal->needing_check();
				}
				if ( self::before_switch_rule( $job ) ) {
					$refusal = new Refusal( __( 'This check was made before StageBridge was updated. Check again before pulling.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					throw $refusal->needing_check();
				}
				if ( ! empty( $job->metrics[ \StageBridge\Kernel\Planner::MATCH_WAITS ] ) ) {
					// Pulled as it is, the posts filed under them would arrive without them.
					$refusal = new Refusal( __( 'Some categories or tags were added on both sites since the last pull or push. Check again first, so StageBridge can match them.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
					throw $refusal->needing_check();
				}
				// Read under the job lease, so no change of what it includes can slip in after this.
				if ( self::selection( $job ) !== $selection ) {
					throw new Refusal( __( 'What is ticked on this screen is not what StageBridge saved, so nothing was started. Reload the review, check the ticks and try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				if ( $this->theme_unsafe( $job ) ) {
					throw new Refusal( self::theme_refusal(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				// What the person approved, as the review showed it: progress and History count these, never bookkeeping items.
				$job->metrics['shown'] = $this->shown( $job );
				if ( ! $this->jobs->save_if_status( $job, JobStatus::REVIEW ) ) {
					throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
				}
				return $kernel->approve( $job->id );
			}
		);
		if ( JobStatus::READY !== $job->status ) {
			throw new Refusal( __( 'Only a job waiting for review can be approved.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $job;
	}

	/**
	 * How many changes the review showed ticked, and how many of its choices keep the
	 * destination as it is, counted from the review rows when the job is approved.
	 *
	 * A plugin, an image with its size files or a folder of generated files is one row, so
	 * one change. A choice that takes the source version, or confirms a deletion, changes
	 * the destination, so it counts as a change too.
	 *
	 * @param Job $job Job in review.
	 * @return array{changes: int, choices: int}
	 */
	private function shown( Job $job ): array {
		$tally = $this->tally( $job->id );
		return array(
			'changes' => $tally['changes'],
			'choices' => $tally['choices'],
		);
	}

	/**
	 * What happened to each row of a finished pull or push, by outcome (ResultRows): how many, and the first ones by name.
	 *
	 * The rows are the ones review() and tally() show. An item without a saved label is named from its site, and only
	 * when it is one of the names returned.
	 *
	 * @param int $job_id Finished pull or push.
	 * @return array<string, array{count: int, rows: list<array<string, string>>}>
	 * @throws Refusal When the job is not a pull or push.
	 */
	public function results( int $job_id ): array {
		$job     = $this->sync_job( $job_id );
		$lists   = $this->result_rows( $job )->lists( (int) ( $job->metrics['shown']['changes'] ?? -1 ), self::RESULT_NAMES );
		$context = null;
		foreach ( $lists as $outcome => $list ) {
			foreach ( $list['rows'] as $index => $row ) {
				if ( '' !== $row['label'] ) {
					continue;
				}
				$item    = $this->jobs->find_item( $job->id, $row['uuid'] ?? '' );
				$context = $context ?? $this->safe_context( $job );
				$lists[ $outcome ]['rows'][ $index ]['label'] = null === $item ? ( $row['key'] ?? '' ) : ( null === $context ? self::item_key( $item ) : self::label( $item, $context ) );
			}
		}
		return $lists;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $job_id Pull or push.
	 */
	public function result_counts( int $job_id ): array {
		$lists = $this->result_rows( $this->sync_job( $job_id ) )->lists( -1, PHP_INT_MAX );
		$left  = 0;
		foreach ( $lists[ ResultRows::LEFT ]['rows'] as $row ) {
			// One left for a reason of its own (SettingTargets) did not change after the review.
			if ( '' !== $row['late'] && '' === ( $row['target'] ?? '' ) ) {
				++$left;
			}
		}
		return array(
			'copied' => $lists[ ResultRows::COPIED ]['count'],
			'left'   => $left,
			'failed' => $lists[ ResultRows::FAILED ]['count'],
		);
	}

	/**
	 * The items of a pull or push as the rows its review showed.
	 *
	 * @param Job $job Pull or push.
	 */
	private function result_rows( Job $job ): ResultRows {
		$rows      = new ResultRows();
		$manifests = array();
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && isset( $manifest['package'] ) ) {
				$manifests[ (string) $manifest['package'] ] = $manifest;
			}
		}
		$this->forget_kept_posts();
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['internal'] ) || isset( $item->plan['left_out_held'] ) || ! empty( $item->plan['self_ignored'] ) || $this->excluded_file( $item, $job->pair_id ) || $this->kept_setting( $item, $job->pair_id ) || $this->kept_post( $item, $job ) ) {
				continue;
			}
			if ( ( ! empty( $item->plan['baseline_only'] ) && ItemStatus::FAILED !== $item->status ) || self::hidden_converged_kit( $item ) ) {
				continue;
			}
			$item = self::as_reviewed( $item );
			if ( '' !== (string) $item->plan_string( 'media_of' ) && '' === $item->conflict_type ) {
				$rows->part( (string) $item->plan_string( 'media_of' ), $item );
				continue;
			}
			if ( isset( $item->plan[ BringBack::WITH ] ) ) {
				$rows->part( (string) $item->plan_string( BringBack::WITH ), $item );
				continue;
			}
			$group    = self::review_group( $item );
			$conflict = 'conflicts' === $group;
			if ( 'bring_back' === $group ) {
				// An offer nobody ticked is not a change that was left.
				if ( BringBack::is( $item ) && empty( $item->plan['deferred'] ) ) {
					$rows->add( $item->uuid, $item, self::result_names( $item, $job ) );
				}
				continue;
			}
			if ( ! $conflict && ! in_array( $group, array( 'additions', 'modifications', 'merges', 'deletions' ), true ) ) {
				continue;
			}
			if ( ! empty( $item->plan['generated'] ) && ! $conflict ) {
				$folder = Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) );
				$rows->add(
					'generated-' . $folder,
					$item,
					array(
						'label' => PortableName::shown( $folder ),
						'type'  => 'generated',
					)
				);
				continue;
			}
			$package = self::package( $item );
			if ( '' !== $package ) {
				$switch = '';
				$part   = '';
				if ( ! $conflict && ! empty( $item->plan['self_changed'] ) ) {
					$part = 'files';
				} elseif ( ! $conflict && self::is_activation( $item ) ) {
					$part   = 'activation';
					$switch = ThemeStateAdapter::TYPE === $item->type ? 'theme' : ( 'deletions' === $group ? 'off' : 'on' );
				}
				$rows->add(
					( $conflict ? 'conflict-' : 'package-' . $part . '-' ) . $package,
					$item,
					array(
						'label'  => self::package_name( $package, $manifests[ $package ] ?? array() ),
						'type'   => 'package',
						'key'    => $package,
						'switch' => $switch,
					)
				);
				continue;
			}
			$rows->add( $item->uuid, $item, self::result_names( $item, $job ) );
			if ( self::follows_owner( $item, $group ) ) {
				$rows->follow( $item->uuid, (string) $item->plan_string( 'follows_owner' ) );
			}
		}
		return $rows;
	}

	/**
	 * An item the run left because something changed after the review, as the review showed it: its conflict or
	 * hold came later, so it stays on the row the person ticked. Any other item is returned as it is.
	 *
	 * @param JobItem $item Item.
	 */
	private static function as_reviewed( JobItem $item ): JobItem {
		if ( ! ResultRows::late( $item ) ) {
			return $item;
		}
		$item   = clone $item;
		$action = (string) ( $item->conflict_data['held_action'] ?? $item->plan_string( 'blocked_action' ) ?? $item->action );
		// Only a change can be left late, so one whose action was not kept was a change too.
		$item->action = in_array( $action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ? $action : Action::UPDATE;
		if ( '' === (string) $item->plan_string( 'resolution' ) ) {
			$item->conflict_type = '';
		} elseif ( '' === $item->conflict_type ) {
			$item->conflict_type = ConflictType::BOTH_MODIFIED;
		}
		unset( $item->plan['blocked'], $item->plan['held_with_parent'] );
		$item->plan['late'] = true;
		return $item;
	}

	/**
	 * What the result list needs to name one item. The label is empty when none was saved with the review.
	 *
	 * @param JobItem $item Item.
	 * @param Job     $job  Job.
	 * @return array<string, string>
	 */
	private static function result_names( JobItem $item, Job $job ): array {
		return array(
			'label'      => (string) ( self::saved_label( $item, $job ) ?? $item->plan_string( 'label' ) ),
			'type'       => $item->type,
			'key'        => self::item_key( $item ),
			'uuid'       => $item->uuid,
			'subtype'    => (string) $item->plan_string( 'subtype' ),
			'type_label' => (string) $item->plan_string( 'type_label' ),
			// Why a setting or page was left as it is (SettingTargets), worded by the screen.
			'target'     => Reason::TARGET_MISSING === $item->plan_string( 'reason' ) ? (string) ( $item->plan[ SettingTargets::PLAN ]['state'] ?? '' ) : '',
			'names'      => (string) ( $item->plan[ SettingTargets::PLAN ]['name'] ?? '' ),
			// Why it failed, when that was written for people (UserFacingFailure). Not for one that may have changed
			// before the failure (FailedReads): the text can say that nothing did.
			'why'        => ! in_array( $item->error, array( '', \StageBridge\Kernel\FailedReads::ERROR ), true ) && ! empty( $item->result['user_facing'] ) ? (string) ( $item->result['error_message'] ?? '' ) : '',
			// Links the destination kept while the rest was written (AbsentLinks), as payload fields.
			'kept'       => implode( ',', (array) ( $item->result[ AbsentLinks::RESULT ] ?? array() ) ),
		);
	}

	/**
	 * The pull button's counts and the state of every row, from one light pass over the items: no
	 * labels, notes or lookups, so a tick never pays for a whole review. The rows are grouped the way
	 * review() groups them (a plugin's files, its settings and its switch, an image, a folder of
	 * generated files), so both give the same numbers.
	 *
	 * A ticked row to bring back (BringBack) is a change; one left unticked is neither a change nor one left for
	 * later. Removals are the rows of a pull into live that will remove something from live when it runs
	 * (Daniel, 2026-12-06): a ticked removal, a plugin update or image that drops files, a setting removed
	 * next to one changed, a choice that takes staging's deletion. The button says how many and starting asks
	 * once more. A push to staging counts none. An overlay removal (SEO data, a theme layout) that follows its
	 * page, post or product is one item with it (Daniel, 2026-12-06): counted on the owner's row, never apart.
	 *
	 * @param int $job_id Job in review.
	 * A setting whose page does not come along as the review is ticked now (SettingTargets) is said on its row: waiting.
	 *
	 * @return array{changes: int, choices: int, left: int, removals: int, rows: array<string, array{deferred: bool, held: bool}>, waiting: array<string, bool>}
	 */
	public function tally( int $job_id ): array {
		$job      = $this->sync_job( $job_id );
		$rows     = array();
		$bundles  = array();
		$changes  = 0;
		$choices  = 0;
		$left     = 0;
		$removals = 0;
		// Rows that remove something from live when the pull runs, by row key.
		$removing = array();
		$waiting  = array();
		// Rows counted on their own, by UUID, and overlay removals that follow their owner (Planner::follow_owners()).
		$seen      = array();
		$followers = array();
		$into      = SyncKernel::DIRECTION_PUSH === $job->direction;
		$decide    = static function ( string $resolution ) use ( &$changes, &$choices ): void {
			if ( in_array( $resolution, array( Resolution::KEEP_SOURCE, Resolution::CONFIRM_DELETION ), true ) ) {
				++$changes;
			} elseif ( '' !== $resolution ) {
				++$choices;
			}
		};
		$this->forget_kept_posts();
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['internal'] ) || isset( $item->plan['left_out_held'] ) || ! empty( $item->plan['self_ignored'] ) || ! empty( $item->plan['baseline_only'] ) || $this->excluded_file( $item, $job->pair_id ) || $this->kept_setting( $item, $job->pair_id ) || $this->kept_post( $item, $job ) ) {
				continue;
			}
			$runs = $into && ( self::removes( $item ) || ( '' !== $item->conflict_type && null === $item->plan_string( 'source_fingerprint' ) && in_array( (string) $item->plan_string( 'resolution' ), array( Resolution::KEEP_SOURCE, Resolution::CONFIRM_DELETION ), true ) ) );
			if ( ( '' !== (string) $item->plan_string( 'media_of' ) && '' === $item->conflict_type ) || isset( $item->plan[ BringBack::WITH ] ) ) {
				if ( $runs && '' !== (string) $item->plan_string( 'media_of' ) ) {
					// A size file goes with its image row: the image removes it.
					$removing[ (string) $item->plan_string( 'media_of' ) ] = true;
				}
				continue;
			}
			if ( self::hidden_converged_kit( $item ) ) {
				continue;
			}
			if ( isset( $item->plan[ SettingTargets::PLAN ] ) ) {
				$waiting[ $item->uuid ] = SettingTargets::waits( $this->jobs, $item );
			}
			$group = self::review_group( $item );
			if ( self::follows_owner( $item, $group ) ) {
				// Counted with its owner below, when the owner has a row (Daniel, 2026-12-06).
				$followers[] = array( $item, $runs );
				continue;
			}
			$counted  = in_array( $group, array( 'additions', 'modifications', 'merges', 'deletions' ), true );
			$deferred = ! empty( $item->plan['deferred'] );
			if ( $counted || 'conflicts' === $group ) {
				// A row of its own in the review, as HomeScreen::folded() reads it.
				$seen[ $item->uuid ] = true;
			}
			if ( 'bring_back' === $group ) {
				if ( BringBack::is( $item ) ) {
					$changes            += $deferred ? 0 : 1;
					$rows[ $item->uuid ] = array(
						'deferred' => $deferred,
						'held'     => false,
					);
				}
				continue;
			}
			if ( ! empty( $item->plan['generated'] ) && $counted ) {
				$folder          = Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) );
				$key             = 'generated-' . substr( hash( 'sha256', $folder ), 0, 16 );
				$bundles[ $key ] = array(
					'all'      => ( $bundles[ $key ]['all'] ?? true ) && $deferred,
					'held'     => false,
					'conflict' => false,
					'chosen'   => array(),
				);
				if ( $runs ) {
					$removing[ $key ] = true;
				}
				continue;
			}
			$package = self::package( $item );
			if ( '' !== $package && ( $counted || 'conflicts' === $group ) ) {
				$part = '';
				if ( 'conflicts' !== $group ) {
					if ( ! empty( $item->plan['self_changed'] ) ) {
						$part = 'files';
					} elseif ( self::is_activation( $item ) ) {
						$part = 'activation';
					}
				}
				$conflict        = 'conflicts' === $group;
				$key             = $conflict ? 'conflict-' . $package : 'package-' . ( '' === $part ? '' : $part . '-' ) . substr( hash( 'sha256', $package ), 0, 16 );
				$bundles[ $key ] = array(
					'all'      => ( $bundles[ $key ]['all'] ?? true ) && $deferred,
					'held'     => false,
					'conflict' => $conflict,
					'chosen'   => array_merge( $bundles[ $key ]['chosen'] ?? array(), array( (string) $item->plan_string( 'resolution' ) => true ) ),
				);
				if ( $runs && 'activation' !== $part ) {
					// Switching a plugin off removes nothing: only its files and settings going are a removal.
					$removing[ $key ] = true;
				}
				continue;
			}
			if ( $runs ) {
				$removing[ $item->uuid ] = true;
			}
			if ( 'conflicts' === $group ) {
				$decide( (string) $item->plan_string( 'resolution' ) );
			} elseif ( $counted ) {
				++$changes;
				if ( $deferred ) {
					--$changes;
					++$left;
				}
				$rows[ $item->uuid ] = array(
					'deferred' => $deferred,
					'held'     => ! empty( $item->plan['deferred_with_owner'] ),
				);
			}
		}
		foreach ( $followers as list( $item, $runs ) ) {
			$deferred            = ! empty( $item->plan['deferred'] );
			$rows[ $item->uuid ] = array(
				'deferred' => $deferred,
				'held'     => ! empty( $item->plan['deferred_with_owner'] ),
			);
			$owner               = (string) $item->plan_string( 'follows_owner' );
			if ( isset( $seen[ $owner ] ) ) {
				// An SEO or layout row goes with its page, post or product: one item to a person, so one change and one removal.
				if ( $runs ) {
					$removing[ $owner ] = true;
				}
				continue;
			}
			if ( $runs ) {
				$removing[ $item->uuid ] = true;
			}
			if ( $deferred ) {
				++$left;
			} else {
				++$changes;
			}
		}
		foreach ( $bundles as $key => $bundle ) {
			if ( $bundle['conflict'] ) {
				$chosen = array_keys( $bundle['chosen'] );
				$decide( 1 === count( $chosen ) ? (string) $chosen[0] : '' );
				continue;
			}
			++$changes;
			if ( $bundle['all'] ) {
				--$changes;
				++$left;
			}
			$rows[ $key ] = array(
				'deferred' => $bundle['all'],
				'held'     => false,
			);
		}
		$removals = count( $removing );
		return array(
			'changes'  => max( 0, $changes ),
			'choices'  => $choices,
			'left'     => $left,
			'removals' => $removals,
			'rows'     => $rows,
			'waiting'  => $waiting,
		);
	}

	/**
	 * The planned changes by action, counted the way the review lists them: a plugin or theme with its settings and
	 * switch is one change (or one choice when its files conflict), a folder of generated files is one, and nothing
	 * the review does not list is counted. The kernel counted every item, before this and the review's own
	 * settling of items (plugin changes by itself, files left for later) were known.
	 *
	 * @param Job $job Job that just finished planning.
	 * @return array<string, int>
	 */
	private function planned_counts( Job $job ): array {
		$planned   = array();
		$bundles   = array();
		$seen      = array();
		$followers = array();
		$actions   = array(
			'additions'     => Action::CREATE,
			'modifications' => Action::UPDATE,
			'merges'        => Action::MERGE,
			'deletions'     => Action::DELETE,
			'conflicts'     => Action::CONFLICT,
		);
		$this->forget_kept_posts();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['internal'] ) || isset( $item->plan['left_out_held'] ) || ! empty( $item->plan['self_ignored'] ) || ! empty( $item->plan['baseline_only'] ) || $this->excluded_file( $item, $job->pair_id ) || $this->kept_setting( $item, $job->pair_id ) || $this->kept_post( $item, $job ) ) {
				continue;
			}
			if ( '' !== (string) $item->plan_string( 'media_of' ) && '' === $item->conflict_type ) {
				continue;
			}
			if ( self::hidden_converged_kit( $item ) ) {
				continue;
			}
			$group = self::review_group( $item );
			if ( ! isset( $actions[ $group ] ) ) {
				continue;
			}
			if ( self::follows_owner( $item, $group ) ) {
				// Counted with its owner, as tally() does.
				$followers[] = (string) $item->plan_string( 'follows_owner' );
				continue;
			}
			$seen[ $item->uuid ] = true;
			$action              = $actions[ $group ];
			$key                 = '';
			if ( ! empty( $item->plan['generated'] ) && Action::CONFLICT !== $action ) {
				$key = 'generated-' . Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) );
			} elseif ( '' !== self::package( $item ) ) {
				$package = self::package( $item );
				$part    = '';
				if ( Action::CONFLICT !== $action ) {
					$part = ! empty( $item->plan['self_changed'] ) ? 'files' : ( self::is_activation( $item ) ? 'activation' : '' );
				}
				$key = ( Action::CONFLICT === $action ? 'conflict-' : 'package-' . $part . '-' ) . $package;
			}
			if ( '' === $key ) {
				$planned[ $action ] = ( $planned[ $action ] ?? 0 ) + 1;
				continue;
			}
			$bundles[ $key ][ $action ] = true;
		}
		foreach ( $followers as $owner ) {
			if ( ! isset( $seen[ $owner ] ) ) {
				$planned[ Action::DELETE ] = ( $planned[ Action::DELETE ] ?? 0 ) + 1;
			}
		}
		foreach ( $bundles as $actions_in ) {
			if ( isset( $actions_in[ Action::CONFLICT ] ) ) {
				$action = Action::CONFLICT;
			} elseif ( array( Action::CREATE ) === array_keys( $actions_in ) || array( Action::DELETE ) === array_keys( $actions_in ) ) {
				$action = (string) array_key_first( $actions_in );
			} else {
				$action = Action::UPDATE;
			}
			$planned[ $action ] = ( $planned[ $action ] ?? 0 ) + 1;
		}
		ksort( $planned );
		return $planned;
	}

	/**
	 * Prevent new work while the staging site is being removed.
	 *
	 * @param int $pair_id Pair ID.
	 * @throws Refusal When removal is open or the pair is gone.
	 */
	public function require_no_removal( int $pair_id ): void {
		// Every new piece of work asks this first, so an update staging never finished settles before it can hold work up.
		$this->settle_staging_updates();
		if ( null === $this->staging->pair( $pair_id ) || $this->staging->removal_blocks( $pair_id ) ) {
			throw new Refusal( __( 'This staging site is being removed or no longer exists.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Prevent new or approved work while staging is being reconnected: its details are being rewritten.
	 *
	 * @throws Refusal While a Reconnect holds its short lease.
	 */
	public function require_not_reconnecting(): void {
		if ( $this->staging->reconnect_in_progress() ) {
			throw new Refusal( __( 'Staging is being reconnected right now. Try again in a minute.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Prevent work while a full restore is open.
	 *
	 * @throws Refusal When a full restore is in progress.
	 */
	public function require_no_full_restore(): void {
		$this->require_not_reconnecting();
		if ( $this->jobs->exists( array( RestorePoints::JOB_RESTORE ), self::OPEN ) ) {
			throw new Refusal( __( 'A full restore is in progress. Wait until it has finished.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Move safe approved work to running before table copying or the first item.
	 *
	 * @param Job $job Sync or rollback job.
	 * @return Job|null Job, or null while another request holds its lease.
	 * @throws Refusal When execution is unsafe.
	 */
	public function begin_execution( Job $job ): ?Job {
		if ( JobStatus::READY !== $job->status ) {
			return $job;
		}
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return null;
		}
		try {
			$job = $this->jobs->find( $job->id ) ?? $job;
			if ( JobStatus::RUNNING === $job->status ) {
				return $job;
			}
			if ( JobStatus::READY !== $job->status ) {
				throw new Refusal( __( 'This job is no longer ready to run.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			try {
				$this->require_no_removal( $job->pair_id );
				$this->require_no_full_restore();
			} catch ( Refusal $e ) {
				$job->status      = JobStatus::CANCELLED;
				$job->phase       = 'done';
				$job->finished_at = (int) $this->clock->now();
				$this->jobs->save( $job );
				throw $e;
			}
			// Two jobs approved before the one writer rule existed: the second waits as busy, still
			// approved, until the first has finished. The short site lease keeps two starts apart.
			$live_owner = Uuid::v4();
			if ( ! $this->leases->acquire( self::LIVE_BEGIN_LEASE, $live_owner, self::LIVE_BEGIN_TTL, $job->id ) ) {
				return null;
			}
			try {
				if ( null !== $this->live_writer( $job->pair_id, array( JobStatus::RUNNING ) ) ) {
					return null;
				}
				$job->status     = JobStatus::RUNNING;
				$job->started_at = (int) $this->clock->now();
				$this->jobs->save( $job );
				return $job;
			} finally {
				$this->leases->release( self::LIVE_BEGIN_LEASE, $live_owner );
			}
		} finally {
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Refuse an approval while a job of another staging site of this live site is approved or running.
	 *
	 * @param Job $job Job being approved.
	 * @throws Refusal When live is busy with another staging site's job.
	 */
	public function require_live_free( Job $job ): void {
		$other = $this->live_writer( $job->pair_id, array( JobStatus::READY, JobStatus::RUNNING ) );
		if ( null !== $other ) {
			throw new Refusal( $this->live_busy_message( $other ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * A job of another staging site that writes, or is about to write, to live.
	 *
	 * @param int      $pair_id  Staging site to leave out.
	 * @param string[] $statuses Statuses that count.
	 */
	private function live_writer( int $pair_id, array $statuses ): ?Job {
		// At most one open job per staging site and at most five staging sites: a short read along the type index.
		foreach ( $this->jobs->latest( self::LIVE_WRITERS, $statuses, 0, 20 ) as $open ) {
			if ( $open->pair_id !== $pair_id ) {
				return $open;
			}
		}
		return null;
	}

	/**
	 * Name people see for a staging site: its label, else its address without the scheme, '' when it is gone.
	 *
	 * @param int $pair_id Pair ID.
	 */
	private function pair_label( int $pair_id ): string {
		$pair = $this->staging->pair( $pair_id );
		if ( null === $pair ) {
			return '';
		}
		return '' !== $pair->label ? $pair->label : untrailingslashit( (string) preg_replace( '#^https?://#i', '', $pair->peer_url ) );
	}

	/**
	 * What to tell a person whose approval waits for another staging site's job.
	 *
	 * @param Job $other The other staging site's job.
	 */
	private function live_busy_message( Job $other ): string {
		$name = $this->pair_label( $other->pair_id );
		if ( '' === $name ) {
			return __( 'Another staging site has a push, pull, update or undo approved or running. Approve this one when it has finished.', 'stagebridge' );
		}
		/* translators: %s: name or address of the other staging site. */
		return sprintf( __( 'Staging site %1$s has a push, pull, update or undo approved or running. Approve this one when it has finished. If it seems stuck, open StageBridge Home for %1$s so it can go on.', 'stagebridge' ), $name );
	}

	/**
	 * Sync context of a push or pull for this request: its sites in its direction, limited to its scope.
	 *
	 * Recovery uses it to compare and roll back what the deployment changed.
	 *
	 * @param Job             $job    Sync job.
	 * @param WorkBudget|null $budget Shared request budget, a fresh one when null.
	 */
	public function context_for( Job $job, ?WorkBudget $budget = null ): SyncContext {
		return $this->context( $job, $budget );
	}

	/**
	 * Context for the Undo of a push or pull.
	 *
	 * An Undo on live writes live's own kept copies back and needs nothing from staging. So when staging is damaged,
	 * gone or out of reach, it goes on without asking staging anything. A question staging's database only refused,
	 * which it may answer later, stops the Undo as before. With staging's folder gone or another site in it, nothing
	 * there is read or written: an Undo on live goes on without staging, one on staging is refused.
	 *
	 * @param Job             $deployment Push or pull.
	 * @param WorkBudget|null $budget     Shared request budget, a fresh one when null.
	 * @return array{SyncContext, string} The context, and why staging is left out ("away", "damaged", "folder"), or an empty string.
	 * @throws \Exception When the sites cannot be read, or for an Undo on staging without staging's own folder.
	 */
	public function undo_context( Job $deployment, ?WorkBudget $budget = null ): array {
		if ( self::JOB_TYPE !== $deployment->job_type ) {
			// One plugin or theme folder on staging: no settings.
			$this->staging->require_folder( $deployment->pair_id );
			return array( $this->context( $deployment, $budget ), '' );
		}
		$settings = function () use ( $deployment ): array {
			return $this->settings_of( $deployment );
		};
		if ( SyncKernel::DIRECTION_PUSH !== $deployment->direction ) {
			$sites = $this->staging->sites( $deployment->pair_id );
			$this->staging->require_folder( $deployment->pair_id );
			$sites = $sites->owned_then( $settings );
			return array( $sites->context( $deployment->direction, $budget ?? RequestBudget::files( $this->clock ) )->only( $this->types_in( $deployment ) ), '' );
		}
		$why = $this->unread[ $deployment->pair_id ] ?? '';
		if ( '' === $why ) {
			$why                                  = $this->staging->left_out( $deployment->pair_id );
			$this->unread[ $deployment->pair_id ] = $why;
		}
		if ( '' === $why ) {
			try {
				$sites   = $this->staging->sites( $deployment->pair_id )->owned_then( $settings );
				$context = $sites->context( $deployment->direction, $budget ?? RequestBudget::files( $this->clock ) )->only( $this->types_in( $deployment ) );
				if ( ! $sites->tables_gone() ) {
					return array( $context, '' );
				}
				$why = 'damaged';
			} catch ( \Exception $e ) {
				$why = (string) $this->staging->unread_reason( $deployment->pair_id );
				if ( '' === $why ) {
					throw $e;
				}
			}
			// Remembered for this request only: a server that does not answer is waited for once.
			$this->unread[ $deployment->pair_id ] = $why;
		}
		$sites = $this->staging->sites_for_undo_on_live( $deployment->pair_id, $settings );
		return array( $sites->context( $deployment->direction, $budget ?? RequestBudget::files( $this->clock ) ), $why );
	}

	/**
	 * Why the staging site of a pair cannot be read in this request, an empty string when nothing says so.
	 *
	 * @var array<int, string>
	 */
	private $unread = array();

	/**
	 * The settings a push or pull listed, by the plugin or theme they belonged to then.
	 *
	 * @param Job $job Push or pull.
	 * @return array<string, array{options: array<string, true>}>
	 */
	private function settings_of( Job $job ): array {
		$ledger = array();
		if ( ! in_array( PluginSettingAdapter::TYPE, $this->types_in( $job ), true ) ) {
			return $ledger;
		}
		foreach ( $this->jobs->each_of( $job->id, array(), array( PluginSettingAdapter::TYPE ), 500, true ) as $item ) {
			$package = (string) ( $item->plan_string( 'package' ) ?? $item->plan_string( 'label_package' ) );
			if ( '' !== $package ) {
				$ledger[ $package ]['options'][ self::item_key( $item ) ] = true;
			}
		}
		return $ledger;
	}

	/**
	 * Human readable name of a deployment item, read from the side that holds it.
	 *
	 * @param JobItem                   $item    Item.
	 * @param SyncContext               $context Context of its deployment.
	 * @param array<string, mixed>|null $named   What named_together() read of it, null to read it here.
	 */
	public static function label_of( JobItem $item, SyncContext $context, ?array $named = null ): string {
		return self::label( $item, $context, $named );
	}

	/**
	 * What label() reads of the resources of many items, read a page at a time where the adapter can.
	 *
	 * Only items named from their own content: not one whose name comes from a file, a setting or a plugin. What
	 * could not be read is missing, and label() then reads it on its own.
	 *
	 * @param JobItem[]   $items   Items.
	 * @param SyncContext $context Context of their deployment.
	 * @param bool        $all     Also items named by the destination, such as removals, and by a plugin's adapter.
	 * @return array<int, array<string, mixed>> Fields by item ID, or the plugin's name for it under PLUGIN_NAME.
	 */
	public static function named_together( array $items, SyncContext $context, bool $all = false ): array {
		$groups = array(
			'source'      => array(),
			'destination' => array(),
		);
		foreach ( $items as $item ) {
			$key = $item->plan_string( 'source_key' );
			if ( null !== $key && '' !== $key && Action::DELETE !== $item->action ) {
				$groups['source'][ $item->type ][ $key ][] = $item->id;
			} elseif ( $all && ( null === $key || Action::DELETE === $item->action ) ) {
				$key = (string) self::destination_key( $item, $context );
				if ( '' !== $key ) {
					$groups['destination'][ $item->type ][ $key ][] = $item->id;
				}
			}
		}
		return self::named_on( $groups['source'], $context->source(), $all ) + self::named_on( $groups['destination'], $context->destination(), $all );
	}

	/**
	 * What label() reads of resources on one site.
	 *
	 * @param array<string, array<int|string, list<int>>> $groups Item IDs by type and local key.
	 * @param \StageBridge\Kernel\Site                    $site   Site.
	 * @param bool                                        $all    Also the names a plugin's adapter gives.
	 * @return array<int, array<string, mixed>>
	 */
	private static function named_on( array $groups, \StageBridge\Kernel\Site $site, bool $all ): array {
		$named = array();
		foreach ( $groups as $type => $keys ) {
			$adapter = $site->adapters()->get( (string) $type );
			if ( $all && $adapter instanceof PluginAdapter && PluginSettingAdapter::TYPE !== $type ) {
				$names = self::plugin_names( $adapter, array_map( 'strval', array_keys( $keys ) ) );
				foreach ( $keys as $key => $ids ) {
					foreach ( isset( $names[ $key ] ) ? $ids : array() as $id ) {
						$named[ $id ] = array( self::PLUGIN_NAME => $names[ $key ] );
					}
				}
				continue;
			}
			if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\ReadsTogether || ! $adapter->reads_together() ) {
				continue;
			}
			$read = $adapter->read_together(
				array_map( 'strval', array_keys( $keys ) ),
				static function ( \StageBridge\Kernel\Contracts\ResourceAdapter $reader, string $key ): ?array {
					try {
						// Only these fields: the texts and designs of a page of posts are not held together.
						return array_intersect_key( $reader->export( $key ), self::NAMED_BY );
					} catch ( \Exception $e ) {
						return null;
					}
				}
			);
			foreach ( $keys as $key => $ids ) {
				foreach ( $ids as $id ) {
					if ( isset( $read[ $key ] ) ) {
						$named[ $id ] = $read[ $key ];
					}
				}
			}
		}
		return $named;
	}

	/**
	 * Use the package header kept at the check, including after removal.
	 *
	 * @param JobItem $item Item.
	 * @param Job     $job  Deployment.
	 */
	public static function saved_label( JobItem $item, Job $job ): ?string {
		$key = self::item_key( $item );
		if ( 'option' === $item->type ) {
			return \StageBridge\Admin\RowLabels::option( $key );
		}
		$package = (string) ( $item->plan_string( 'label_package' ) ?? self::package( $item ) );
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && ( $manifest['package'] ?? '' ) === $package && '' !== (string) ( $manifest['name'] ?? '' ) ) {
				$name = (string) $manifest['name'];
				return PluginSettingAdapter::TYPE === $item->type ? \StageBridge\Admin\RowLabels::setting( $key, $name, $package, (string) $item->plan_string( 'label' ), ! empty( $item->plan['setting_label_plain'] ) ) : $name;
			}
		}
		if ( PluginSettingAdapter::TYPE === $item->type ) {
			return \StageBridge\Admin\RowLabels::setting( $key, '', $package, (string) $item->plan_string( 'label' ), ! empty( $item->plan['setting_label_plain'] ) );
		}
		return null;
	}

	/**
	 * Staging service.
	 */
	public function staging(): StagingService {
		return $this->staging;
	}

	/**
	 * Cancel a job that is planning or waiting for review. Nothing was applied.
	 *
	 * Takes the job lease so a planning request cannot move the job on at the same time.
	 *
	 * @param int  $job_id  Job ID.
	 * @param bool $discard A person discards it: a check still planning goes even while a step holds it.
	 * @throws Refusal When the job was approved, finished or is being planned right now.
	 */
	public function cancel( int $job_id, bool $discard = false ): Job {
		$job   = $this->sync_job( $job_id );
		$lease = 'job:' . $job->id;
		$owner = Uuid::v4();
		if ( $discard && JobStatus::PLANNING === $job->status ) {
			// A check that is still looking writes nothing but its own items, so it is discarded without
			// the job lease: a step that died keeps that lease, and the check must never be stuck
			// (browser retest on cb7afa7). The planning step saves only while the job is still in planning.
			try {
				$cancelled = $this->kernel->cancel( $job->id );
			} catch ( \LogicException $e ) {
				self::refuse_cancel();
			}
			if ( JobStatus::CANCELLED === $cancelled->status ) {
				$this->release_package( $cancelled );
				return $cancelled;
			}
			// It ended looking at that moment, so it is cancelled below as the review it is now.
		}
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			throw new Refusal( $this->lease_busy_message( 'job:' . $job->id ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$cancelled = $this->kernel->cancel( $job->id );
		} catch ( \LogicException $e ) {
			self::refuse_cancel();
		} finally {
			$this->leases->release( $lease, $owner );
		}
		if ( JobStatus::CANCELLED !== $cancelled->status ) {
			// Approved by another request in between: it runs, so nobody is told that it was cancelled.
			self::refuse_cancel();
		}
		$this->release_package( $cancelled );
		$this->clean_up_cancelled( $cancelled );
		return $cancelled;
	}

	/**
	 * A job that was approved or is over is not cancelled.
	 *
	 * @return never
	 * @throws Refusal Always.
	 */
	private static function refuse_cancel(): void {
		throw new Refusal( __( 'Only a job that has not been approved can be cancelled.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
	}

	/**
	 * Remove the packages a cancelled job had prepared on both sites.
	 *
	 * The job is cancelled already, so a site that cannot be reached, or whose tables are gone, never turns that into
	 * an error. What stays behind expires, and the daily clean up removes it.
	 *
	 * @param Job $cancelled Cancelled pull, push, update or Undo.
	 */
	public function clean_up_cancelled( Job $cancelled ): void {
		try {
			$pair  = $this->staging->pair( $cancelled->pair_id );
			$sites = null === $pair ? null : $this->staging->sites_for( $pair );
		} catch ( \Exception $e ) {
			self::note_left_behind( $cancelled, $e );
			return;
		}
		if ( null === $sites ) {
			return;
		}
		foreach ( array( 'live_files', 'staging_files' ) as $files ) {
			try {
				\StageBridge\Files\PackageCleanup::cancelled( $sites->$files(), $cancelled, $this->leases, $this->jobs );
			} catch ( \Exception $e ) {
				self::note_left_behind( $cancelled, $e );
			}
		}
	}

	/**
	 * Note in the debug log that the packages of a cancelled job stay until the daily clean up.
	 *
	 * @param Job        $job Cancelled job.
	 * @param \Exception $e   Why.
	 */
	private static function note_left_behind( Job $job, \Exception $e ): void {
		\StageBridge\DebugLog::write( sprintf( 'StageBridge cancelled job %d and leaves its prepared packages to the daily clean up (%s).', $job->id, get_class( $e ) ) );
	}

	/**
	 * One planning request: discovery and comparison continue where the last request stopped.
	 *
	 * @param Job    $job   Job in planning.
	 * @param string $owner Coordinator token.
	 * @return array{job: Job, processed: int, busy: bool}
	 * @throws \StageBridge\WordPress\Adapters\DiscoveryUnreadable When a site's list could not be read; the step is tried again.
	 * @throws \RuntimeException When the database refused a part of the review; the next step stops the check.
	 */
	private function plan_step( Job $job, string $owner ): array {
		$started = microtime( true );
		$lease   = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => true,
			);
		}

		// If this request dies from a fatal error (out of memory), say why on the job.
		PlanningFatal::watch( $this->jobs, $job->id );
		try {
			$job = $this->sync_job( $job->id );
			if ( self::unsettled( $job ) ) {
				// Its last request was cut off, or the database did not answer: what it had still to leave out or to say is not known.
				return $this->stop( $job, __( 'The check stopped before its review was complete, so nothing was changed. Check again.', 'stagebridge' ) );
			}
			if ( JobStatus::PLANNING !== $job->status ) {
				return array(
					'job'       => $job,
					'processed' => 0,
					'busy'      => false,
				);
			}

			try {
				$this->require_no_removal( $job->pair_id );
			} catch ( Refusal $e ) {
				return array(
					'job'       => $this->kernel->cancel( $job->id ),
					'processed' => 0,
					'busy'      => false,
				);
			}

			try {
				PluginTables::validate_classifications();
				$context = $this->context( $job );
				$this->note_discovery_context( $job );
				// Stops after a resource type once the request budget is spent; the next step continues.
				$job = $this->kernel->plan( $context, $job->operation_id, $job->direction, array(), RequestBudget::kernel(), $started, $owner );
				if ( JobStatus::REVIEW === $job->status ) {
					$refused = $this->jobs->refused();
					$this->summarize( $job, $context );
					$this->carry_decisions( $job );
					if ( $this->jobs->refused() !== $refused ) {
						// A row may be ticked that was to be left out. The mark stays, so the next request stops the check.
						throw new \RuntimeException( 'The database refused a part of the review.' );
					}
					$this->settle( $job );
					$this->label_review( $job, $context, $started );
				}
				try {
					$this->require_no_removal( $job->pair_id );
				} catch ( Refusal $e ) {
					return array(
						'job'       => $this->kernel->cancel( $job->id ),
						'processed' => 1,
						'busy'      => false,
					);
				}
			} catch ( \StageBridge\Kernel\PlanningStalled $e ) {
				return $this->planning_stalled( $this->sync_job( $job->id ), $e );
			} catch ( \StageBridge\WordPress\Adapters\DiscoveryUnreadable $e ) {
				// The step fails and is tried again; its tries count, so after the usual tries the check stops
				// (PlanningStalled) and says what could not be read. Nothing of the type was planned.
				$this->jobs->merge_metrics( $job->id, array( self::PLAN_READ_FAILURE => FailureDetails::clean( $e->detail() ) ), JobStatus::PLANNING );
				throw $e;
			} catch ( \StageBridge\Files\IncomingRefused $e ) {
				return $this->stop( $job, __( 'The package is no longer available. Start the update again.', 'stagebridge' ) );
			} catch ( UnsafePath $e ) {
				return $this->stop( $job, __( 'StageBridge stopped because a path was unsafe, for example a symlink.', 'stagebridge' ) );
			} catch ( FilesystemUnavailable $e ) {
				return $this->stop( $job, __( 'WordPress needs FTP or SSH credentials to read these files, so StageBridge stopped.', 'stagebridge' ) );
			}

			return array(
				'job'       => $job,
				'processed' => 1,
				'busy'      => false,
			);
		} finally {
			PlanningFatal::clear();
			$this->leases->release( $lease, $owner );
		}
	}

	/**
	 * Whether a check is in review without all that belongs to its review.
	 *
	 * @param Job $job Job.
	 */
	public static function unsettled( Job $job ): bool {
		return JobStatus::REVIEW === $job->status && ! empty( $job->metrics[ self::UNSETTLED ] );
	}

	/**
	 * Note that a check's review is complete, so it may be approved.
	 *
	 * @param Job $job Job in review.
	 * @throws \RuntimeException When it could not be saved: the next request stops the check.
	 */
	private function settle( Job $job ): void {
		if ( empty( $job->metrics[ self::UNSETTLED ] ) ) {
			return;
		}
		$job->metrics[ self::UNSETTLED ] = 0;
		for ( $try = 0; $try < 3; $try++ ) {
			// Only this metric, and only over what was read: a page that is open may save its count at the same moment.
			if ( $this->jobs->merge_metrics( $job->id, array( self::UNSETTLED => 0 ), JobStatus::REVIEW ) ) {
				return;
			}
		}
		$now = $this->sync_job( $job->id );
		if ( self::unsettled( $now ) ) {
			throw new \RuntimeException( 'The end of the check could not be saved.' );
		}
	}

	/**
	 * Read the kind of request with another function, for tests of a diagnostic that fails.
	 *
	 * @param callable $facts Request facts, as DiscoveryContext::request() gives them.
	 * @phpstan-param callable(): array<string, mixed> $facts
	 */
	public function describe_requests_with( callable $facts ): void {
		$this->request_facts = $facts;
	}

	/**
	 * Note, once per job, what post discovery runs with in the request that starts the check (DiscoveryContext), so a
	 * check run by cron can be told from one run in a browser without database access. Cheap: request facts and the
	 * post types and statuses only, no discovery. Diagnosis only: a failure to record it never stops the check.
	 *
	 * @param Job $job Job in planning.
	 */
	private function note_discovery_context( Job $job ): void {
		if ( isset( $job->metrics['discovery_context'] ) ) {
			return;
		}
		try {
			$job->metrics['discovery_context'] = DiscoveryContext::capture( (array) ( $this->request_facts )() );
			$this->jobs->save_if_status( $job, JobStatus::PLANNING );
		} catch ( \Throwable $e ) {
			unset( $job->metrics['discovery_context'] );
		}
	}

	/**
	 * Note on the job a planning request that loaded a paged type's discovery keys: the type, the phase its page starts
	 * in, how many keys each site listed and the kind of request. Saved with the job's planning progress. Read only
	 * through the job status route. The planner ignores a failure here.
	 *
	 * @param Job                $job   Job in planning.
	 * @param string             $type  Resource type.
	 * @param string             $phase Phase the page starts in.
	 * @param array<string, int> $keys  Keys listed per site name.
	 */
	private function note_discovery_step( Job $job, string $type, string $phase, array $keys ): void {
		$facts                           = (array) ( $this->request_facts )();
		$job->metrics['discovery_steps'] = DiscoveryContext::add_step(
			(array) ( $job->metrics['discovery_steps'] ?? array() ),
			array(
				'type'                      => $type,
				'phase'                     => $phase,
				'keys'                      => $keys,
				'request'                   => $facts['request'] ?? null,
				'user_id'                   => $facts['user_id'] ?? null,
				'polylang_current_language' => $facts['polylang_current_language'] ?? null,
				'time'                      => (int) $this->clock->now(),
			)
		);
	}

	/**
	 * End a check that three requests in a row could not get past, naming
	 * what it was reading and keeping the type and cursor for the technical
	 * details. Out of memory is said so; one step that never ends is not
	 * blamed on the host.
	 *
	 * @param Job                                 $job Job in planning.
	 * @param \StageBridge\Kernel\PlanningStalled $e   Stall, with the type and cursor position.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private function planning_stalled( Job $job, \StageBridge\Kernel\PlanningStalled $e ): array {
		$cursor = (array) ( $job->metrics['plan_cursor'] ?? array() );
		$label  = PlanningLabels::of( $e->type() );
		$memory = ! empty( $job->metrics[ PlanningFatal::MEMORY ] );
		if ( $memory ) {
			/* translators: %s: what the check was reading, for example "Elementor page designs". */
			$message = sprintf( __( 'The check stopped because StageBridge ran out of memory while reading %s. Start the check again. If it stops here again, ask your host to raise the PHP memory limit (memory_limit).', 'stagebridge' ), $label );
		} else {
			/* translators: %s: what the check was reading, for example "Elementor page designs". */
			$message = sprintf( __( 'The check stopped while reading %s because one step of it did not finish in three tries in a row. Start the check again. If it stops here again, send the technical details to StageBridge support.', 'stagebridge' ), $label );
		}
		// What PHP said when a request died, noted by PlanningFatal, comes first: it is the cause.
		$technical = trim(
			PlanningFatal::detail( $job->metrics ) . ( isset( $job->metrics[ self::PLAN_READ_FAILURE ] ) ? ' ' . (string) $job->metrics[ self::PLAN_READ_FAILURE ] . '.' : '' ) . sprintf(
				' Stalled in type %1$s, cursor %2$s.',
				'' === $e->type() ? 'unknown' : $e->type(),
				PlanningFatal::cursor_text( $cursor )
			)
		);
		return $this->stop( $job, $message, $technical );
	}

	/**
	 * Name the review's items in the request that finished planning.
	 *
	 * The review reads each item's name from the site that holds it the first
	 * time it is shown, then keeps it on the item. Doing that here, in a
	 * request the browser drives, keeps it out of the Home page that shows the
	 * review: that first render read every listed item from staging.
	 *
	 * Names are written a batch at a time until the request budget is spent;
	 * the review names whatever is left when it is first shown. A payload that
	 * cannot be named never fails the request: the job already waits for review.
	 *
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 * @param float       $started Microtime the request started.
	 */
	private function label_review( Job $job, SyncContext $context, float $started ): void {
		try {
			/**
			 * Seconds of a planning request that may be spent naming the review's items.
			 *
			 * @param float $seconds Seconds from the start of the request, the request budget by default.
			 */
			$seconds = (float) apply_filters( 'stagebridge_review_label_seconds', (float) RequestBudget::values()['seconds'] );
			if ( microtime( true ) >= $started + $seconds ) {
				return;
			}
			$this->review( $job->id, $context, $started + $seconds, false );
		} catch ( \Throwable $e ) {
			// The review screen names the items itself and says what stops it.
			return;
		}
	}

	/**
	 * Keep what the review needs of a page of links, their resources on the source read together.
	 *
	 * @param SyncContext                 $context Sites.
	 * @param string                      $type    Resource type.
	 * @param JobItem[]                   $items   Items of the type.
	 * @param array<string, list<string>> $named   What SettingTargets::named() found.
	 */
	private function note_links( SyncContext $context, string $type, array $items, array $named ): void {
		$keys = array();
		foreach ( $items as $item ) {
			$keys[] = (string) $item->plan_string( 'source_key' );
		}
		$read = array() === $keys ? array() : SettingTargets::read_together( $context, $type, $keys );
		foreach ( $items as $item ) {
			if ( SettingTargets::note( $context, $item, $named, $read[ (string) $item->plan_string( 'source_key' ) ] ?? null ) ) {
				$this->jobs->save_item( $item );
			}
		}
	}

	/**
	 * Store what the review needs from the planning request: the transfer
	 * estimate, the packages that change and the exclusion report.
	 *
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 */
	private function summarize( Job $job, SyncContext $context ): void {
		$estimate = array(
			'items' => 0,
			'files' => 0,
			'bytes' => 0,
		);
		$packages = array();
		$source   = $context->source();
		$files    = in_array( FileAdapter::TYPE, $context->shared_types(), true ) ? $source->adapter( FileAdapter::TYPE ) : null;

		// Rows that are never listed and never run: counted on the job, then dropped (drop_never_listed()).
		$dropped = $this->settle_own_changes( $job, $context );
		// At most a quarter of a request: the rest is decided right before a file would go.
		PictureFiles::keep_used( $this->jobs, $job, $context, microtime( true ) + RequestBudget::values()['seconds'] / 4 );
		PictureFiles::bring_along( $this->jobs, $job, $context );

		$ownership = null;
		$secrets   = array();
		$pages     = array();
		$terms     = array();
		$removes   = false;
		$numbered  = 0;
		$going     = array();
		$held      = $this->held_packages( $job, $context );
		$named     = SettingTargets::named( $context );
		$links     = array();
		$this->forget_kept_posts();
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['internal'] ) ) {
				// A plugin changed it by itself: left as it is on both sites.
				continue;
			}
			if ( $this->kept_post( $item, $job ) ) {
				// A post a plugin manages by itself on one site while the other site holds an ordinary copy
				// (its option is missing there): no change, no conflict and no deletion, left as it is on both sites.
				$item->action           = Action::SKIP;
				$item->status           = ItemStatus::SKIPPED;
				$item->conflict_type    = '';
				$item->conflict_data    = array();
				$item->plan['internal'] = true;
				$item->plan['reason']   = 'kept_per_site';
				$this->jobs->save_item( $item );
				$dropped[] = (int) $item->id;
				continue;
			}
			if ( self::hidden_converged_kit( $item ) && empty( $item->plan['baseline_only'] ) ) {
				// Hidden from the review (review()), so it runs as a baseline only item: never a conflict.
				$item->plan['baseline_only'] = true;
				$this->jobs->save_item( $item );
			}
			if ( array() !== $held ) {
				// Its folder holds a file that keeps changing, so its files stay: so do its settings and switch.
				if ( PluginSettingAdapter::TYPE === $item->type && null === $ownership ) {
					$ownership = $this->staging->sites( $job->pair_id )->ownership();
				}
				$holder = $this->held_owner( $item, $context, $held, $ownership );
				if ( '' !== $holder ) {
					$this->hold_left_out( $job, $item, $holder, (string) $held[ $holder ] );
					continue;
				}
			}
			if ( PluginSettingAdapter::TYPE === $item->type ) {
				if ( null === $ownership ) {
					$ownership = $this->staging->sites( $job->pair_id )->ownership();
				}
				// Which plugin a setting belongs to, kept so the review shows it on that plugin's row.
				$name                        = self::item_key( $item );
				$item->plan['label_package'] = $ownership->owner_of_option( $name );
				$owner                       = (string) $item->plan['label_package'];
				if ( null !== $files && '' !== $owner && empty( $item->plan['baseline_only'] ) ) {
					// Listed in the review, adopted ones included: its row is named from this entry, not from a header read at every render.
					$packages[ $owner ] = $packages[ $owner ] ?? self::PACKAGE_NAME;
				}
				$value = $this->setting_value( $item, $context );
				if ( empty( $item->plan['baseline_only'] ) && self::holds_number( $value ) ) {
					// It may name a page of the source: nobody can tell from the number, so the review says so once.
					++$numbered;
				}
				$secret  = ContentPolicy::is_secret_setting( $name, $value );
				$consent = ! $secret && ContentPolicy::is_consent_name( $name );
				if ( $secret || $consent ) {
					// A usage opt in is a person's consent for one site (decided for Daniel on 2026-11-19): unticked like a secret.
					$item->plan['warnings'] = array( $consent ? __( 'Shares usage data with the plugin maker. This is a choice for each site, so it is left out unless you tick it.', 'stagebridge' ) : __( 'Looks like or holds a key, password or licence, so it is left out unless you tick it.', 'stagebridge' ) );
					$item->plan['secret']   = true;
					if ( ItemStatus::PENDING === $item->status && '' === $item->conflict_type ) {
						$secrets[] = $item->uuid;
					}
				} else {
					$item->plan['package'] = $ownership->owner_of_option( $name );
				}
				$this->jobs->save_item( $item );
			}
			$removes = $removes || ( Action::DELETE === $item->action && in_array( \StageBridge\Kernel\IdSpaces::space( $item->type ), array( \StageBridge\Kernel\IdSpaces::POSTS, \StageBridge\Kernel\IdSpaces::TERMS ), true ) );
			if ( self::may_open( $item ) ) {
				$pages[ $item->uuid ] = array( (int) $item->plan_string( 'source_key' ), (int) $item->plan_string( 'destination_key' ), \StageBridge\Kernel\IdSpaces::owns_rows( $item->type ), self::writes_field( $item, array( 'terms', 'categories', 'tags' ) ), self::writes_field( $item, array( 'parent' ) ) );
			} elseif ( self::may_move( $item ) ) {
				$terms[ $item->uuid ] = array( (int) $item->plan_string( 'source_key' ), (int) $item->plan_string( 'destination_key' ) );
			}
			if ( $this->looks_secret( $item, $context ) ) {
				$item->plan['warnings'] = array_merge( (array) ( $item->plan['warnings'] ?? array() ), array( __( 'Looks like or holds a key, password or licence, so it is left out unless you tick it.', 'stagebridge' ) ) );
				$item->plan['secret']   = true;
				if ( ItemStatus::PENDING === $item->status && '' === $item->conflict_type ) {
					$secrets[] = $item->uuid;
				}
				$this->jobs->save_item( $item );
			}
			if ( ThemeStateAdapter::TYPE === $item->type ) {
				// The theme that becomes active, so the switch shows on its row.
				$item->plan['package'] = $this->theme_package( $item, $context );
				$this->jobs->save_item( $item );
			}
			if ( ItemStatus::PENDING === $item->status || '' !== $item->conflict_type ) {
				if ( SettingTargets::reads_together( $context, $item ) ) {
					// Menu links: what each opens is read a page of them at a time (note_links()).
					$links[ $item->type ][] = $item;
					if ( count( $links[ $item->type ] ) >= self::LINKS_TOGETHER ) {
						$this->note_links( $context, $item->type, $links[ $item->type ], $named );
						$links[ $item->type ] = array();
					}
				} elseif ( SettingTargets::note( $context, $item, $named ) ) {
					// A setting whose page is not on the destination yet, or a page its settings name: said while it would be left as it is.
					$this->jobs->save_item( $item );
				}
			}
			if ( References::TYPE_POST === $item->type && null === $item->plan_string( 'source_fingerprint' ) && ( Action::DELETE === $item->action || '' !== $item->conflict_type ) && '' !== (string) $item->plan_string( 'destination_key' ) ) {
				$going[ (string) $item->plan_string( 'destination_key' ) ] = $item->uuid;
			}
			$package = self::package( $item );
			if ( FileAdapter::TYPE === $item->type && '' !== $item->conflict_type && '' !== $package && null !== $files ) {
				// A conflict row shows the versions of both sites.
				$packages[ $package ] = max( $packages[ $package ] ?? self::PACKAGE_NAME, self::PACKAGE_FILES );
			}
			if ( ! in_array( $item->status, ItemStatus::RUNNABLE, true ) ) {
				continue;
			}
			if ( self::changes_something( $item ) ) {
				// What the transfer will really do: a deletion both sites made, a record both sites agree on and
				// an item left as it is take no time and are not counted.
				++$estimate['items'];
			}
			if ( '' !== $package && null !== $files && self::changes_something( $item ) ) {
				// Its file list is read only when its files change or conflict (efficiency rule).
				$level                = FileAdapter::TYPE === $item->type && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::DELETE ), true ) ? self::PACKAGE_CHANGES : self::PACKAGE_NAME;
				$packages[ $package ] = max( $packages[ $package ] ?? self::PACKAGE_NAME, $level );
			}
			if ( FileAdapter::TYPE !== $item->type || null === $files ) {
				continue;
			}
			if ( Action::CREATE !== $item->action && Action::UPDATE !== $item->action ) {
				continue;
			}
			try {
				// Only its size is needed. Hashing it again here could stop halfway on a slow server and leave the
				// file without a hash, so its plugin would look deleted on this site (defer_removals()).
				$source_key = (string) $item->plan_string( 'source_key' );
				$size       = $files instanceof FileAdapter ? $files->size_of( $source_key ) : (int) ( $files->export( $source_key )['size'] ?? 0 );
				if ( null === $size ) {
					continue;
				}
				++$estimate['files'];
				$estimate['bytes'] += $size;
			} catch ( \RuntimeException $e ) {
				continue;
			}
		}

		foreach ( $links as $type => $items ) {
			$this->note_links( $context, (string) $type, $items, $named );
		}

		$this->drop_never_listed( $job, $dropped );

		$manifests = array();
		$excluded  = array();
		if ( $files instanceof ReadsPackages ) {
			$destination = $context->destination()->adapter( FileAdapter::TYPE );
			foreach ( $packages as $package => $level ) {
				$package = (string) $package;
				if ( self::PACKAGE_NAME === $level ) {
					// Only its settings or switch change: its name is enough, read from its header.
					$name        = $files->package_header( $package )['name'];
					$manifests[] = array(
						'package'      => $package,
						'kind'         => Packages::kind( $package ),
						'name'         => '' !== $name || ! $destination instanceof FileAdapter ? $name : $destination->package_header( $package )['name'],
						'file_changes' => false,
					);
					continue;
				}
				$from = $files->package_manifest( $package );
				$to   = $destination instanceof FileAdapter ? $destination->package_manifest( $package ) : null;

				$manifests[] = array(
					'package'             => $package,
					'kind'                => $from['kind'],
					'name'                => '' !== $from['name'] ? $from['name'] : ( null === $to ? '' : $to['name'] ),
					'source_version'      => $from['version'],
					'destination_version' => null === $to ? '' : $to['version'],
					'source_files'        => count( $from['files'] ),
					'destination_files'   => null === $to ? 0 : count( $to['files'] ),
					'file_changes'        => self::PACKAGE_CHANGES === $level,
				);
			}
			foreach ( $files->excluded() as $reason => $paths ) {
				$excluded[ (string) $reason ] = array_slice( $paths, 0, self::EXCLUDED_SAMPLES );
			}
		}

		foreach ( $secrets as $uuid ) {
			try {
				$this->kernel->defer( $job->id, $uuid, true );
			} catch ( \LogicException $e ) {
				continue;
			}
		}
		$this->mark_limited( $job, $pages, $terms, $removes, $context );
		$job->metrics['self_changed'] = $this->defer_self_changed( $job, $manifests, $context );
		foreach ( $manifests as $index => $manifest ) {
			if ( in_array( $manifest['package'], $job->metrics['self_changed'], true ) ) {
				// Every file change of it is one the plugin made by itself, left unticked: no files or version note.
				$manifests[ $index ]['file_changes'] = false;
			}
		}
		$this->defer_generated( $job, $context );
		$this->defer_restore_removals( $job, $context );
		$this->group_media_files( $job, $context );
		$this->mark_closed_folders( $job, $context );
		$this->name_left_below( $job, $context, $going );
		$this->settle_offers( $job, $context );
		$this->defer_removals( $job, $manifests, $context );
		$this->defer_version_items( $job );

		$job->metrics['planned']       = $this->planned_counts( $job );
		$job->metrics['estimate']      = $estimate;
		$job->metrics['numbered']      = $numbered;
		$job->metrics['restored']      = $context->restored();
		$job->metrics['packages']      = $manifests;
		$job->metrics['excluded']      = $excluded;
		$job->metrics['plugins']       = $this->plugins( $job, $context );
		$job->metrics['plugin_tables'] = $this->plugin_tables( $job, $manifests );
		$job->metrics['limits']        = $this->limits_by_number( $job );
		$rules                         = $this->htaccess_rules( $job );
		if ( null !== $rules ) {
			$job->metrics['htaccess'] = $rules;
		}
		$this->jobs->save( $job );
	}

	/**
	 * Mark the rows of a pull that would put files on live whose folder only staging closes (ClosedFolders).
	 *
	 * The rules of a folder are never copied, so on live those files could be opened by anyone. The review says
	 * so at the row and asks once more before a pull that includes one. A file of an image marks the image's row.
	 *
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 */
	private function mark_closed_folders( Job $job, SyncContext $context ): void {
		$pair = SyncKernel::DIRECTION_PUSH === $job->direction && self::JOB_TYPE === $job->job_type ? $this->staging->pair( $job->pair_id ) : null;
		if ( null === $pair ) {
			return;
		}
		try {
			$root = $this->staging->target_of( $pair )->root();
		} catch ( \RuntimeException | \InvalidArgumentException $e ) {
			unset( $e ); // The note is only information: a check never fails for it.
			return;
		}
		$folders = new ClosedFolders( rtrim( $root, '/' ) . '/wp-content/uploads', $this->staging->live_environment()->uploads_dir(), new NativeFilesystem() );
		$rows    = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			$action = ! empty( $item->plan['deferred'] ) ? (string) $item->plan_string( 'planned_action' ) : $item->action;
			if ( FileAdapter::TYPE !== $item->type || '' !== $item->conflict_type || ! in_array( $action, array( Action::CREATE, Action::UPDATE ), true ) ) {
				continue;
			}
			$path = (string) $item->plan_string( 'source_key' );
			if ( 0 === strpos( $path, '#' ) ) {
				$adapter = $context->source()->adapter( FileAdapter::TYPE );
				$path    = $adapter instanceof FileAdapter ? (string) $adapter->path_of( $path ) : '';
			}
			$folder = $folders->of( $path );
			if ( null === $folder ) {
				continue;
			}
			$item->plan['closed'] = $folder;
			$this->jobs->save_item( $item );
			$owner = (string) $item->plan_string( 'media_of' );
			if ( '' !== $owner ) {
				$rows[ $owner ] = $folder;
			}
		}
		foreach ( $rows as $uuid => $folder ) {
			$row = $this->jobs->find_item( $job->id, (string) $uuid );
			if ( null !== $row ) {
				$row->plan['closed'] = $folder;
				$this->jobs->save_item( $row );
			}
		}
	}

	/**
	 * Name on the row of a removed page the pages below it that only the destination has. They stay when it goes.
	 * One the source removed too, or still has, has nothing to be told here: the review lists the first by itself.
	 *
	 * @param Job                       $job     Job that just finished planning.
	 * @param SyncContext               $context Its context.
	 * @param array<int|string, string> $going   UUIDs of removed posts, by their local key on the destination.
	 */
	private function name_left_below( Job $job, SyncContext $context, array $going ): void {
		$adapter = array() === $going ? null : $context->destination()->adapter( References::TYPE_POST );
		if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\NamesBelow ) {
			return;
		}
		try {
			$below = $adapter->names_below( array_map( 'strval', array_keys( $going ) ) );
		} catch ( \RuntimeException $e ) {
			unset( $e ); // The note is only information: a check never fails for it.
			return;
		}
		foreach ( $below as $above => $names ) {
			foreach ( array_keys( $names ) as $key ) {
				$uuid = $context->destination()->identities()->uuid_for( References::TYPE_POST, (string) $key );
				if ( null === $uuid ) {
					continue;
				}
				$row = $this->jobs->find_item( $job->id, $uuid );
				if ( null !== $row && ( null !== $row->plan_string( 'source_fingerprint' ) || '' !== $row->conflict_type || Action::DELETE === self::planned_action( $row ) ) ) {
					unset( $names[ $key ] );
					continue;
				}
				$there = $context->source()->identities()->local_key_for( $uuid );
				try {
					$both = null !== $there && null !== $context->source()->adapter( References::TYPE_POST )->fingerprint( $there );
				} catch ( \RuntimeException $e ) {
					$both = true; // Not known, so nothing is said.
				}
				if ( $both ) {
					unset( $names[ $key ] );
				}
			}
			$item = array() === $names ? null : $this->jobs->find_item( $job->id, $going[ $above ] ?? '' );
			if ( null !== $item ) {
				$item->plan['left_below'] = NameList::of( $names );
				$this->jobs->save_item( $item );
			}
		}
	}

	/**
	 * What a row does when it is ticked.
	 *
	 * @param JobItem $item Item.
	 */
	private static function planned_action( JobItem $item ): string {
		return ! empty( $item->plan['deferred'] ) ? (string) $item->plan_string( 'planned_action' ) : $item->action;
	}

	/**
	 * Rules staging's .htaccess has and live's lacks, for a pull (HtaccessRules). Never copied, only said.
	 *
	 * @param Job $job Check being planned.
	 * @return array{blocks: list<string>, other: bool}|null
	 */
	private function htaccess_rules( Job $job ): ?array {
		$pair = SyncKernel::DIRECTION_PUSH === $job->direction && self::JOB_TYPE === $job->job_type ? $this->staging->pair( $job->pair_id ) : null;
		if ( null === $pair ) {
			return null;
		}
		try {
			$target = $this->staging->target_of( $pair );
		} catch ( \RuntimeException | \InvalidArgumentException $e ) {
			unset( $e ); // The note is only information: a check never fails for it.
			return null;
		}
		$fs = new NativeFilesystem();
		return HtaccessRules::of( $target, $this->staging->live_environment(), $fs, $fs );
	}

	/**
	 * The sentence about staging's own .htaccess rules, or empty.
	 *
	 * @param Job $job Job in review.
	 */
	private static function htaccess_note( Job $job ): string {
		$rules = $job->metrics['htaccess'] ?? null;
		if ( ! is_array( $rules ) ) {
			return '';
		}
		$names = array_map( 'strval', (array) ( $rules['blocks'] ?? array() ) );
		$end   = __( 'StageBridge never copies .htaccess. If live needs them, add them there by hand.', 'stagebridge' );
		if ( array() === $names ) {
			return __( 'The .htaccess file on staging has rules that live does not have.', 'stagebridge' ) . ' ' . $end;
		}
		if ( ! empty( $rules['other'] ) ) {
			$names[] = __( 'other rules', 'stagebridge' );
		}
		/* translators: %s: names of rule blocks, such as "WP Super Cache, other rules". */
		return sprintf( __( 'The .htaccess file on staging has rules that live does not have: %s.', 'stagebridge' ), implode( ', ', $names ) ) . ' ' . $end;
	}

	/**
	 * Leave alone what plugins changed by themselves (Daniel, 2026-10-19,
	 * docs/internal-changes.md, Settings 1 to 5).
	 *
	 * For each plugin setting the plan writes or asks about, a side counts as
	 * changed only when its record shows a person changed the option there
	 * since the resource's baseline (PersonChanges::is_person_change(), with
	 * the name rule for changes older than the record). The kernel's three
	 * way decision is then corrected:
	 *
	 * - no person change on the source: nothing is applied, listed or asked;
	 *   the item is skipped and marked internal, whatever the destination did;
	 * - a person change on the source only: a conflict with a plugin's own
	 *   change on the destination becomes a plain update or creation. A
	 *   deletion on the source stays a conflict, because deleting something
	 *   that changed is never automatic;
	 * - person changes on both sides: the conflict stays.
	 *
	 * Before that, "", an empty array and no setting count as the same empty
	 * value (Daniel, 2026-11-02): a setting empty on both sites is only
	 * recorded in the baseline (adopted, or a tombstone when the source has
	 * no option), and one still empty on the source as at the baseline is
	 * skipped. Neither has a row.
	 *
	 * Settings of a plugin or theme the destination does not have yet are
	 * left as planned, so a new plugin brings all of them (rule 5). Records
	 * are read from each site's options table, once, and only when there is
	 * a plugin setting to judge. The kernel's generic comparison is unchanged.
	 *
	 * A setting left as it is because a plugin changed it by itself is counted (metric internal_settings, the
	 * review's note) and its row is returned to be dropped: it is never listed and never run.
	 *
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 * @return int[] IDs of the items it left as they are because a plugin changed them by itself.
	 */
	private function settle_own_changes( Job $job, SyncContext $context ): array {
		$items = array();
		// Only plugin settings that are waiting to be written or asked about: the other rows are never read.
		foreach ( $this->jobs->items( $job->id, array( ItemStatus::PENDING, ItemStatus::CONFLICT ), 0, array( PluginSettingAdapter::TYPE ) ) as $item ) {
			$writes = in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true );
			if ( PluginSettingAdapter::TYPE === $item->type && ! isset( $item->plan['blocked'] ) && ( ( ItemStatus::PENDING === $item->status && $writes ) || ItemStatus::CONFLICT === $item->status ) ) {
				$items[] = $item;
			}
		}
		$job->metrics['internal_settings'] = 0;
		$internal                          = array();
		if ( array() === $items ) {
			return $internal;
		}

		$source      = $context->source()->adapter( PluginSettingAdapter::TYPE );
		$destination = $context->destination()->adapter( PluginSettingAdapter::TYPE );
		$ownership   = $this->staging->sites( $job->pair_id )->ownership();
		$files       = in_array( FileAdapter::TYPE, $context->shared_types(), true ) ? $context->destination()->adapter( FileAdapter::TYPE ) : null;
		$pair_time   = $this->baseline_time( $job );
		$new         = array();
		$left        = 0;

		foreach ( $items as $item ) {
			$name    = self::item_key( $item );
			$package = $ownership->owner_of_option( $name );
			if ( '' !== $package && $files instanceof ReadsPackages ) {
				if ( ! isset( $new[ $package ] ) ) {
					// One stat: a plugin the destination does not have yet is new there.
					$new[ $package ] = ! $files->has_package( $package );
				}
				if ( $new[ $package ] ) {
					continue;
				}
			}

			if ( ! empty( $item->plan['restored_aside'] ) ) {
				if ( ItemStatus::CONFLICT === $item->status && ContentPolicy::is_bookkeeping_name( $name ) ) {
					// A plugin's own bookkeeping is never a change, so never a restore choice either.
					$item->action           = Action::SKIP;
					$item->status           = ItemStatus::SKIPPED;
					$item->conflict_type    = '';
					$item->conflict_data    = array();
					$item->plan['internal'] = true;
					$item->plan['reason']   = 'internal';
					$this->jobs->save_item( $item );
					$internal[] = (int) $item->id;
					++$left;
				}
				// Otherwise its baseline was set aside by a full restore: it stays the choice the planner made.
				continue;
			}
			// Changes count from the resource's baseline, or the pair's when it has none.
			$entry = $context->baseline()->get( $item->uuid );
			$time  = $pair_time;
			if ( null !== $entry ) {
				$time = $this->recorded_time( $entry->job_id(), $item->type, $item->uuid );
			}
			$baseline = null === $entry || $entry->is_tombstoned() ? null : $entry->fingerprint();
			$s        = $item->plan_string( 'source_fingerprint' );
			$d        = $item->plan_string( 'destination_fingerprint' );

			// "", an empty array and no setting are one empty value (PluginSettingAdapter::is_empty()).
			$empty   = PluginSettingAdapter::empty_fingerprints( $name );
			$empty_s = null === $s || in_array( $s, $empty, true );
			$empty_d = null === $d || in_array( $d, $empty, true );
			$empty_b = null === $baseline || in_array( $baseline, $empty, true );
			if ( $empty_s && $empty_d ) {
				// Empty on both sites: nothing to copy, list or ask, and not a plugin's own change.
				// The baseline still learns it, as for any converged value: the source's empty form,
				// or a tombstone when the source has no such option. Otherwise a later change back
				// to the old value on the source would read as no change. Nothing is written.
				$item->action                = null === $s ? Action::TOMBSTONE : Action::ADOPT;
				$item->status                = ItemStatus::PENDING;
				$item->conflict_type         = '';
				$item->conflict_data         = array();
				$item->plan['reason']        = null === $s ? Reason::ALREADY_DELETED : Reason::CONVERGED;
				$item->plan['baseline_only'] = true;
				$this->jobs->save_item( $item );
				continue;
			}
			if ( $empty_s && $empty_b ) {
				// Still empty on the source as at the baseline: only the destination changed.
				$item->action         = Action::SKIP;
				$item->status         = ItemStatus::SKIPPED;
				$item->conflict_type  = '';
				$item->conflict_data  = array();
				$item->plan['reason'] = Reason::DESTINATION_MODIFIED;
				$this->jobs->save_item( $item );
				continue;
			}

			$person_s = $s !== $baseline && ( ! $source instanceof TellsPersonChanges || $source->person_changed( $name, $time ) );
			$person_d = $d !== $baseline && ! ( $empty_d && $empty_b ) && ( ! $destination instanceof TellsPersonChanges || $destination->person_changed( $name, $time ) );

			if ( $person_s && $person_d ) {
				continue;
			}
			if ( ! $person_s ) {
				$item->action           = Action::SKIP;
				$item->status           = ItemStatus::SKIPPED;
				$item->conflict_type    = '';
				$item->conflict_data    = array();
				$item->plan['internal'] = true;
				$item->plan['reason']   = 'internal';
				$this->jobs->save_item( $item );
				$internal[] = (int) $item->id;
				++$left;
				continue;
			}
			if ( '' === $item->conflict_type || null === $s ) {
				continue;
			}
			// The destination only changed by itself: the person's change on the source applies.
			$item->action           = null === $d ? Action::CREATE : Action::UPDATE;
			$item->status           = ItemStatus::PENDING;
			$item->conflict_type    = '';
			$item->conflict_data    = array();
			$item->plan['reason']   = Reason::SOURCE_MODIFIED;
			$item->plan['over_own'] = true;
			$this->jobs->save_item( $item );
		}
		$job->metrics['internal_settings'] = $left;
		return $internal;
	}

	/**
	 * Drop the rows of a check in review that it will never list or run: settings a plugin changed by itself
	 * (counted in metric internal_settings) and posts a plugin manages by itself on one site. They are skipped
	 * and stay as they are on both sites, so a row of them only made every check and its pull carry it again:
	 * on a client site about a hundred of them in each check (rc.10). The next check judges them afresh.
	 *
	 * @param Job   $job Job that just finished planning, in review.
	 * @param int[] $ids Its items marked internal by this summary.
	 */
	private function drop_never_listed( Job $job, array $ids ): void {
		if ( array() !== $ids && JobStatus::REVIEW === $job->status ) {
			$this->jobs->drop_skipped( $job->id, $ids );
		}
	}

	/**
	 * When the pair's latest baseline was made: the start of the job that
	 * made it, or when it was committed, or 0 when there is none.
	 *
	 * @param Job $job Job of the pair.
	 */
	private function baseline_time( Job $job ): int {
		$pair = $this->staging->pair( $job->pair_id );
		if ( null === $pair ) {
			return 0;
		}
		if ( null !== $pair->baseline_job_id && (int) $pair->baseline_job_id > 0 ) {
			$time = $this->job_time( (int) $pair->baseline_job_id );
			if ( $time > 0 ) {
				return $time;
			}
		}
		return (int) ( $pair->baseline_at ?? 0 );
	}

	/**
	 * When a resource's baseline was recorded, as the rules that count changes since it need it: the
	 * start of the job that committed it, or, when that job has no item for the resource, the time the
	 * job was created. Such a baseline was recorded by the job's check, which read both sites before it
	 * ran (Daniel, 2026-11-30), so a later start of its pull is not when the baseline was taken: a change
	 * made in between must still count as made since. 0 when the job is gone.
	 *
	 * @param int    $job_id Job that recorded the baseline.
	 * @param string $type   Resource type.
	 * @param string $uuid   Resource UUID.
	 */
	private function recorded_time( int $job_id, string $type, string $uuid ): int {
		if ( $job_id < 1 ) {
			return 0;
		}
		$found = $this->jobs->find( $job_id );
		if ( null === $found ) {
			return 0;
		}
		if ( null !== $found->started_at && (int) $found->started_at > (int) $found->created_at && array() === $this->jobs->results_for_resources( $job_id, $type, array( $uuid ) ) ) {
			return (int) $found->created_at;
		}
		return (int) ( $found->started_at ?? $found->created_at );
	}

	/**
	 * When a job started, or was created, or 0 when it is gone.
	 *
	 * @param int $job_id Job ID.
	 */
	private function job_time( int $job_id ): int {
		$found = $this->jobs->find( $job_id );
		return null === $found ? 0 : (int) ( $found->started_at ?? $found->created_at );
	}

	/**
	 * Leave unticked the files of each plugin or theme whose version is the
	 * same on both sites: the plugin changed them by itself (Daniel,
	 * 2026-10-19, docs/internal-changes.md, Files 1 to 3).
	 *
	 * Those files form a group of their own, beside the package's settings
	 * and switch: changed files wait unticked, and files changed on both
	 * sites are held, not asked about, until a person ticks the group
	 * (set_files()). A new, removed or updated plugin or theme is not
	 * touched.
	 *
	 * @param Job                        $job       Job that just finished planning.
	 * @param list<array<string, mixed>> $manifests Package manifests of the job.
	 * @param SyncContext                $context   Its context.
	 * @return list<string> The packages with such a file group.
	 */
	private function defer_self_changed( Job $job, array $manifests, SyncContext $context ): array {
		// What was ignored when this check was planned: Home checks again when that changes (outdated()).
		$job->metrics['ignored_stamp'] = IgnoredSelfChanges::stamp( $job->pair_id, $job->direction );
		$versions                      = array();
		foreach ( $manifests as $manifest ) {
			if ( isset( $manifest['source_files'] ) ) {
				$versions[ (string) $manifest['package'] ] = $manifest;
			}
		}
		$source      = in_array( FileAdapter::TYPE, $context->shared_types(), true ) ? $context->source()->adapter( FileAdapter::TYPE ) : null;
		$destination = null === $source ? null : $context->destination()->adapter( FileAdapter::TYPE );
		if ( ! $source instanceof ReadsPackages || ! $destination instanceof ReadsPackages ) {
			return array();
		}

		$same    = array();
		$ignored = array();
		$hidden  = array();
		$groups  = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			$conflict = '' !== $item->conflict_type;
			if ( FileAdapter::TYPE !== $item->type || ( ! $conflict && ( ItemStatus::PENDING !== $item->status || ! self::changes_something( $item ) ) ) ) {
				// An adopted file writes nothing, so there is nothing to leave out.
				continue;
			}
			$package = self::package( $item );
			if ( '' === $package || 'mu-plugins' === $package ) {
				continue;
			}
			if ( ! isset( $same[ $package ] ) ) {
				if ( ! isset( $versions[ $package ] ) ) {
					// Only conflicts: the manifests were not read for it yet.
					$from                 = $source->package_manifest( $package );
					$to                   = $destination->package_manifest( $package );
					$versions[ $package ] = array(
						'source_version'      => $from['version'],
						'destination_version' => $to['version'],
						'source_files'        => count( $from['files'] ),
						'destination_files'   => count( $to['files'] ),
					);
				}
				$manifest         = $versions[ $package ];
				$version          = (string) $manifest['source_version'];
				$same[ $package ] = '' !== $version && (string) $manifest['destination_version'] === $version && (int) $manifest['source_files'] > 0 && (int) $manifest['destination_files'] > 0;
				// A person may have ignored these (Daniel, 2026-11-22), for as long as both versions are the ones saved. A record for other versions is dropped here.
				$ignore              = IgnoredSelfChanges::active( $job->pair_id, $job->direction, $package, $version, (string) $manifest['destination_version'] );
				$ignored[ $package ] = $same[ $package ] ? $ignore : null;
			}
			if ( ! $same[ $package ] ) {
				continue;
			}
			// Only the files the person saw when ignoring, still as they were: a file edited since, or a new one, shows.
			$hide = null !== $ignored[ $package ] && '' !== self::item_key( $item ) && ( $ignored[ $package ]['items'][ self::item_key( $item ) ] ?? null ) === self::self_mark( $item );
			if ( $hide ) {
				$hidden[ $package ] = ( $hidden[ $package ] ?? 0 ) + 1;
			}
			if ( $conflict ) {
				$this->hold( $item );
				if ( $hide ) {
					$item->plan['self_ignored'] = true;
					$this->jobs->save_item( $item );
				}
			} else {
				try {
					$item = $this->kernel->defer( $job->id, $item->uuid, true );
				} catch ( \LogicException $e ) {
					continue;
				}
				$item->plan['self_changed'] = true;
				if ( $hide ) {
					$item->plan['self_ignored'] = true;
				}
				$this->jobs->save_item( $item );
			}
			$groups[ $package ] = true;
		}
		$job->metrics['self_ignored'] = $hidden;
		return array_keys( $groups );
	}

	/**
	 * Record the files of one image under one review row: its attachment's, when the
	 * attachment record is in this check too, otherwise its main file's.
	 *
	 * An image is one attached file plus a file per thumbnail size and maybe its
	 * original. A person thinks of it as one image, so the review lists it once and
	 * one untick leaves all of it out (defer()). Only plain changes are grouped:
	 * a conflict is decided on its own row. Each member records its row's UUID
	 * (plan media_of) and the row records how many files it carries (plan media_files).
	 *
	 * @param Job         $job     Planned job.
	 * @param SyncContext $context File adapters from planning.
	 */
	private function group_media_files( Job $job, SyncContext $context ): void {
		/**
		 * Uploads file items by portable path, per side.
		 *
		 * @var array<string, array<string, JobItem>> $sides
		 */
		$sides = array(
			'source'      => array(),
			'destination' => array(),
		);
		/**
		 * Attachment items by their local ID, per side.
		 *
		 * @var array<string, array<int|string, JobItem>> $attachments
		 */
		$attachments = array(
			'source'      => array(),
			'destination' => array(),
		);
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( '' !== $item->conflict_type || ! empty( $item->plan['blocked'] ) || ! empty( $item->plan['internal'] ) || ! empty( $item->plan['baseline_only'] ) || isset( $item->plan[ BringBack::WITH ] ) ) {
				continue;
			}
			$action = ! empty( $item->plan['deferred'] ) ? (string) $item->plan_string( 'planned_action' ) : $item->action;
			if ( ! in_array( $action, array( Action::CREATE, Action::UPDATE, Action::DELETE ), true ) ) {
				continue;
			}
			$side = Action::DELETE === $action ? 'destination' : 'source';
			if ( References::TYPE_ATTACHMENT === $item->type ) {
				$key = (string) $item->plan_string( $side . '_key' );
				if ( '' !== $key ) {
					$attachments[ $side ][ $key ] = $item;
				}
				continue;
			}
			if ( FileAdapter::TYPE !== $item->type || ! empty( $item->plan['generated'] ) || ! empty( $item->plan['self_changed'] ) || '' !== self::package( $item ) ) {
				continue;
			}
			$path = (string) $item->plan_string( $side . '_key' );
			if ( 0 === strpos( $path, '#' ) ) {
				$adapter = ( 'destination' === $side ? $context->destination() : $context->source() )->adapter( FileAdapter::TYPE );
				$path    = $adapter instanceof FileAdapter ? (string) $adapter->path_of( $path ) : '';
			}
			if ( 0 === strpos( $path, 'uploads/' ) ) {
				$sides[ $side ][ $path ] = $item;
			}
		}
		list( $source, $destination ) = $this->table_sides( $job );
		foreach ( array(
			'source'      => $source,
			'destination' => $destination,
		) as $side => $db ) {
			if ( array() === $sides[ $side ] ) {
				continue;
			}
			try {
				$owners = GeneratedFiles::attachments( $db, array_keys( $sides[ $side ] ) );
			} catch ( \RuntimeException $e ) {
				// Without the Media Library every file keeps a row of its own, as before.
				continue;
			}
			$members = array();
			foreach ( $owners as $path => $id ) {
				$members[ $id ][] = $sides[ $side ][ $path ];
			}
			foreach ( $members as $id => $files ) {
				$row = $attachments[ $side ][ $id ] ?? null;
				if ( null === $row && count( $files ) < 2 ) {
					// One file and no record: it is already one row.
					continue;
				}
				// Without its record in this check, the image's first file (its attached file) is the row.
				$row = $row ?? array_shift( $files );
				foreach ( $files as $file ) {
					$file->plan['media_of'] = $row->uuid;
					$this->jobs->save_item( $file );
				}
				$row->plan['media_files'] = count( $files ) + ( FileAdapter::TYPE === $row->type ? 1 : 0 );
				$this->jobs->save_item( $row );
			}
		}
	}

	/**
	 * Leave possibly generated uploads unticked after the existing file groups.
	 *
	 * @param Job         $job     Planned job.
	 * @param SyncContext $context File adapters from planning.
	 */
	private function defer_generated( Job $job, SyncContext $context ): void {
		$candidates = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( FileAdapter::TYPE !== $item->type || ! empty( $item->plan['self_changed'] ) || '' !== $item->conflict_type || ItemStatus::PENDING !== $item->status || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::DELETE ), true ) ) {
				continue;
			}
			$path = self::item_key( $item );
			if ( 0 === strpos( $path, '#' ) ) {
				$site    = Action::DELETE === $item->action ? $context->destination() : $context->source();
				$adapter = $site->adapter( FileAdapter::TYPE );
				$path    = $adapter instanceof FileAdapter ? (string) $adapter->path_of( $path ) : '';
			}
			if ( GeneratedFiles::candidate( $path ) ) {
				$candidates[ $path ] = $item;
			}
		}
		if ( array() === $candidates ) {
			return;
		}
		list( $source ) = $this->table_sides( $job );
		try {
			$registered = GeneratedFiles::registered( $source, array_keys( $candidates ) );
		} catch ( \RuntimeException $e ) {
			$registered                                  = array();
			$job->metrics['generated_media_unavailable'] = true;
		}
		foreach ( $candidates as $path => $item ) {
			if ( isset( $registered[ $path ] ) ) {
				continue;
			}
			$item->plan['deferred']       = true;
			$item->plan['planned_action'] = $item->action;
			$item->action                 = Action::SKIP;
			$item->status                 = ItemStatus::SKIPPED;
			$item->plan['generated']      = true;
			$item->plan['generated_path'] = $path;
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Leave unticked a removal that exists only because a full restore rolled the source site back
	 * (decided for Daniel by Claude at his request, 2026-11-26; RestoreRemovals).
	 *
	 * Only the source site's own restore marker counts, read with the markers planning already read.
	 * A removal whose baseline was committed before that restore started is left out with a note,
	 * the same way a plugin's own file changes are: nothing is removed unless a person ticks it, and
	 * then the normal confirmed deletion runs. An overlay that follows its owner's removal (child
	 * rows) is left out and put back with its owner (OwnerFollowers), and carries the note too.
	 * Only a restore that restored the item's part counts (Daniel, 2026-11-30).
	 *
	 * @param Job         $job     Job that just finished planning, in review.
	 * @param SyncContext $context Its context.
	 */
	private function defer_restore_removals( Job $job, SyncContext $context ): void {
		$site   = SyncKernel::DIRECTION_PUSH === $job->direction ? 'staging' : 'live';
		$marker = $context->restore_mark( $site );
		if ( null === $marker ) {
			return;
		}
		$restores = array();
		foreach ( \StageBridge\Recovery\RestoreMarker::restores( $marker ) as $restore ) {
			$restore['parts'] = $restore['parts'] ?? \StageBridge\Recovery\RestoredParts::of_job( $this->jobs->find_by_operation( $restore['id'] ) ) ?? RestorePoints::PARTS;
			$restores[]       = $restore;
		}
		$flagged = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			// The latest restore of the item's part: a file by its folder, anything else by the database.
			$part   = \StageBridge\Recovery\RestoredParts::of( $item->type, $item->plan_string( 'destination_key' ) ?? $item->plan_string( 'source_key' ) );
			$latest = null;
			foreach ( $restores as $restore ) {
				if ( \StageBridge\Recovery\RestoredParts::covers( $restore['parts'], $part ) ) {
					$latest = $restore;
				}
			}
			if ( null === $latest ) {
				continue;
			}
			$time = function ( int $job_id ) use ( $item ): int {
				return $this->recorded_time( $job_id, $item->type, $item->uuid );
			};
			if ( RestoreRemovals::caused( $item, $latest, $time ) ) {
				$item->plan['restore_removed'] = RestoreRemovals::record( $site, $latest );
				$this->jobs->save_item( $item );
				$flagged[ $item->uuid ] = $item;
			}
		}
		foreach ( $flagged as $item ) {
			$owner = $item->plan_string( 'follows_owner' );
			if ( null !== $owner && isset( $flagged[ $owner ] ) ) {
				// Left out and put back with its owner, unless leaving the owner out fails (below).
				continue;
			}
			if ( ! $this->leave_out( $job, $item ) ) {
				// Its overlay rows were counted on it: try each on its own, so none is left ticked by accident.
				foreach ( (array) ( $item->plan['overlay_followers'] ?? array() ) as $uuid ) {
					if ( isset( $flagged[ (string) $uuid ] ) ) {
						$this->leave_out( $job, $flagged[ (string) $uuid ] );
					}
				}
			}
		}
	}

	/**
	 * Keep the offers to bring back (BringBack) only where the adapter creates the item the normal way, and
	 * tie each overlay offer to its owner's (Daniel, 2026-12-06).
	 *
	 * A plugin or theme moves as a whole folder with its settings and switch, so no part of one is offered.
	 * A plugin setting is a plugin's own business (and may hold a secret). A file is offered only as part of
	 * an image whose Media Library record is offered too (group_media_files() ran first). An overlay comes
	 * back only with its owner, ticked and unticked with it (BringBack::align()). Each withdrawn item is the
	 * plain skip it always was.
	 *
	 * @param Job         $job     Job that just finished planning, in review.
	 * @param SyncContext $context Its context.
	 */
	private function settle_offers( Job $job, SyncContext $context ): void {
		$offers = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( BringBack::is( $item ) ) {
				$offers[ $item->uuid ] = $item;
			}
		}
		if ( array() === $offers ) {
			return;
		}
		$keep = array();
		foreach ( $offers as $uuid => $item ) {
			$media = (string) $item->plan_string( 'media_of' );
			if ( '' !== self::package( $item ) || self::is_activation( $item ) || PluginSettingAdapter::TYPE === $item->type || ( FileAdapter::TYPE === $item->type && ( '' === $media || ! isset( $offers[ $media ] ) || FileAdapter::TYPE === $offers[ $media ]->type ) ) ) {
				continue;
			}
			$keep[ $uuid ] = $item;
		}
		$followers = array();
		foreach ( $keep as $uuid => $item ) {
			$adapter = $context->source()->adapters()->get( $item->type );
			if ( ! $adapter instanceof OverlayAdapter ) {
				continue;
			}
			$owner = $adapter->owner_uuid( (string) $item->plan_string( 'source_key' ) );
			if ( null === $owner || ! isset( $keep[ $owner ] ) ) {
				unset( $keep[ $uuid ] );
				continue;
			}
			$item->plan[ BringBack::WITH ] = $owner;
			$followers[ $owner ][]         = $uuid;
		}
		foreach ( $offers as $uuid => $item ) {
			if ( ! isset( $keep[ $uuid ] ) ) {
				BringBack::withdraw( $item );
			} elseif ( isset( $followers[ $uuid ] ) ) {
				$item->plan[ BringBack::FOLLOWERS ] = $followers[ $uuid ];
			}
			$this->jobs->save_item( $item );
		}
	}

	/**
	 * Leave unticked what a pull into live would remove from live (Daniel, 2026-12-06).
	 *
	 * A confirmed deletion (deleted on staging, unchanged on live) is listed as before but starts
	 * unticked, so nothing is removed from live unless a person ticks it. Left unticked it is a change
	 * left for later: nothing runs, no tombstone is written, the baseline stays, and the next check
	 * lists it again. Ticked, the normal confirmed deletion runs. Overlays and children follow their
	 * owner or parent (OwnerFollowers, ParentFollowers), an image its files. A plugin or theme deleted
	 * on staging (no files there, files on live) whose every changed item goes is left out as a whole,
	 * its switch excepted: switching off removes nothing. A plugin or theme kept on staging is changed,
	 * not removed, so a plugin update that drops files or a setting staging no longer has stays ticked
	 * as before. A push into staging is unchanged.
	 *
	 * The switch of a plugin or theme deleted on staging follows its removal (Daniel, 2026-12-06): one
	 * choice covers both, so a plugin whose removal is left unticked stays active on live. A theme that
	 * is live's active theme takes live's theme switch with it, so live never loses its active theme.
	 * Each item is left out on its own, so files changed on live (held as a conflict) never keep the
	 * plugin's settings ticked.
	 *
	 * Switching off a plugin that staging keeps starts unticked too, on its own (Daniel, 2026-12-22): it runs
	 * the plugin's own clean up code on live, and Undo may not bring back what that deletes. A plugin whose main
	 * file moved within its folder is switched on under its new file and off under its old one: that is one plugin
	 * that stays on, so both stay ticked together.
	 *
	 * @param Job                              $job       Job that just finished planning, in review.
	 * @param array<int, array<string, mixed>> $manifests Plugin and theme manifests of the check.
	 * @param SyncContext                      $context   Its context.
	 */
	private function defer_removals( Job $job, array $manifests, SyncContext $context ): void {
		if ( SyncKernel::DIRECTION_PUSH !== $job->direction ) {
			return;
		}
		$gone = array();
		foreach ( $manifests as $manifest ) {
			if ( isset( $manifest['package'], $manifest['source_files'], $manifest['destination_files'] ) && 0 === (int) $manifest['source_files'] && (int) $manifest['destination_files'] > 0 ) {
				$gone[ (string) $manifest['package'] ] = true;
			}
		}
		$job->metrics['switch_rule'] = 1;
		$offs                        = array();
		$ons                         = array();
		// The themes live runs (its theme and that theme's parent) and the ones staging switches it to, for theme_unsafe().
		$job->metrics['live_themes'] = self::themes_of( $context->destination() );
		$packages                    = array();
		$rows                        = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( ThemeStateAdapter::TYPE === $item->type ) {
				// Where the switch takes live, a choice between both sites' switches included (theme_unsafe()).
				$item->plan['switch_to'] = self::themes_of( $context->source() );
				$this->jobs->save_item( $item );
			}
			if ( PluginStateAdapter::TYPE === $item->type && '' === $item->conflict_type ) {
				if ( 'deletions' !== self::review_group( $item ) ) {
					if ( ItemStatus::PENDING === $item->status && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) ) {
						$ons[ self::package( $item ) ][] = $item;
					}
				} elseif ( ! isset( $gone[ self::package( $item ) ] ) && ( ItemStatus::PENDING === $item->status || ( ! empty( $item->plan['deferred'] ) && ! empty( $item->plan['restore_removed'] ) ) ) ) {
					$offs[] = $item;
				}
			}
			if ( '' !== $item->conflict_type || ItemStatus::PENDING !== $item->status || ! empty( $item->plan['internal'] ) || ! empty( $item->plan['baseline_only'] ) || ! empty( $item->plan['self_changed'] ) || ! empty( $item->plan['generated'] ) ) {
				continue;
			}
			$package = self::package( $item );
			if ( '' !== $package ) {
				if ( isset( $gone[ $package ] ) && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true ) ) {
					$packages[ $package ][] = $item;
				}
				continue;
			}
			if ( Action::DELETE !== $item->action || Reason::CONFIRMED_DELETION !== $item->plan_string( 'reason' ) || isset( $item->plan['follows_owner'] ) || '' !== (string) $item->plan_string( 'media_of' ) ) {
				continue;
			}
			$item->plan['removal'] = true;
			$this->jobs->save_item( $item );
			$rows[] = $item->uuid;
		}
		$folder = array() === $offs || array() === $ons || null === $this->staging ? null : $this->staging->sites( $job->pair_id )->staging_files();
		foreach ( $offs as $item ) {
			// Moved only when staging no longer has the old main file: a folder may hold two plugins.
			if ( isset( $ons[ self::package( $item ) ] ) && null !== $folder && ! is_file( $folder->locations()->absolute( 'plugins/' . $item->plan_string( 'destination_key' ), $folder->fs() ) ) ) {
				continue;
			}
			// The switches of one folder are one row with one tick, so another plugin of it switched on waits with it.
			foreach ( array_merge( array( $item ), $ons[ self::package( $item ) ] ?? array() ) as $switch ) {
				$switch->plan['switch_off'] = true;
				$this->jobs->save_item( $switch );
				if ( empty( $switch->plan['deferred'] ) ) {
					$this->leave_out( $job, $switch );
				}
			}
		}
		foreach ( $rows as $uuid ) {
			try {
				$this->defer( $job->id, $uuid, true );
			} catch ( Refusal $e ) {
				// A child goes with its parent, left out with it.
				continue;
			}
		}
		foreach ( $packages as $items ) {
			// Deleted on staging: its removal and switch-off start unticked and move together, whatever else of it
			// changed (WordPress keeps a deleted plugin's options), so a setting it changed goes with them.
			foreach ( $items as $item ) {
				$item->plan['removal'] = true;
				$this->jobs->save_item( $item );
				$this->leave_out( $job, $item );
			}
		}
	}

	/**
	 * When live and staging run different WordPress versions, leave unticked what the newer one may have made by
	 * itself (later list, 2026-12-14): a theme's settings (theme_mods), and WordPress core options.
	 *
	 * Kept simple: with the same version nothing changes, and with an unknown version (a version.php that cannot
	 * be read safely, WordPressVersion) nothing changes either. The versions are recorded for the review's note.
	 * Items in a conflict, already left out or changed by a plugin by itself are not touched. A person ticks any
	 * of them in the review. Both directions follow the same rule.
	 *
	 * @param Job $job Job that just finished planning, in review.
	 */
	private function defer_version_items( Job $job ): void {
		unset( $job->metrics['wp_versions'] );
		$live    = \StageBridge\Staging\WordPressVersion::read( $this->staging->live_environment()->root() );
		$staging = $this->staging->sites( $job->pair_id )->staging_wordpress_version();
		if ( '' === $live || '' === $staging || $live === $staging ) {
			return;
		}
		$job->metrics['wp_versions'] = array(
			'live'    => $live,
			'staging' => $staging,
		);
		foreach ( $this->kernel->items( $job->id ) as $item ) {
			if ( '' !== $item->conflict_type || ItemStatus::PENDING !== $item->status || ! empty( $item->plan['deferred'] ) || ! empty( $item->plan['internal'] ) || ! empty( $item->plan['baseline_only'] ) ) {
				continue;
			}
			$core = 'option' === $item->type;
			$mods = PluginSettingAdapter::TYPE === $item->type && 0 === strpos( strtolower( self::item_key( $item ) ), 'theme_mods_' );
			if ( $core || $mods ) {
				$this->leave_out( $job, $item );
			}
		}
	}

	/**
	 * Leave one item out of the job, for as long as nothing else holds it, or put it back.
	 *
	 * @param Job     $job   Job in review.
	 * @param JobItem $item  Planned item.
	 * @param bool    $defer False to put it back.
	 * @return bool Whether it is so now; false when the job cannot change it any more (it stays as planned).
	 */
	private function leave_out( Job $job, JobItem $item, bool $defer = true ): bool {
		try {
			$this->kernel->defer( $job->id, $item->uuid, $defer );
			return true;
		} catch ( \LogicException $e ) {
			return false;
		}
	}

	/**
	 * Include or leave out exactly the generated items of one uploads bucket.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $folder Exact bucket.
	 * @param bool   $defer  Whether to leave it out.
	 * @return array{folder: string, deferred: bool}
	 * @throws Refusal When the folder is unknown or review has ended.
	 */
	public function defer_folder( int $job_id, string $folder, bool $defer ): array {
		$job     = $this->sync_job( $job_id );
		$targets = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( ! empty( $item->plan['generated'] ) && Buckets::of( (string) ( $item->plan_string( 'generated_path' ) ?? self::item_key( $item ) ) ) === $folder ) {
				$targets[] = $item;
			}
		}
		if ( array() === $targets ) {
			throw new Refusal( __( 'Choose a generated files folder from this check.', 'stagebridge' ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON response.
		}
		if ( JobStatus::REVIEW !== $job->status ) {
			throw new Refusal( __( 'Only a check waiting for review can change what it includes.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON response.
		}
		$done = array();
		try {
			foreach ( $targets as $item ) {
				if ( ! empty( $item->plan['deferred'] ) === $defer ) {
					continue;
				}
				$this->kernel->defer( $job->id, $item->uuid, $defer );
				$done[] = $item;
			}
		} catch ( \Throwable $e ) {
			foreach ( $done as $item ) {
				try {
					$this->jobs->save_item( $item );
				} catch ( \Throwable $ignored ) {
					continue;
				}
			}
			throw new Refusal( __( 'This generated files folder cannot be changed right now. Reload the page and try again.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON response.
		}
		return array(
			'folder'   => $folder,
			'deferred' => $defer,
		);
	}

	/**
	 * Plugin and theme folders left as they are in this job, valued by the file that keeps changing.
	 *
	 * Planning holds a destination folder with a file that keeps changing. A
	 * child theme the source switches to is held with its held parent theme,
	 * because the switch needs both. So is every plugin or theme of the job
	 * that needs a held one, along a chain, as a late hold does
	 * (PackageChanges::held_with()): a child theme of a held theme, a plugin
	 * whose Requires Plugins names a held plugin. Each such package is noted
	 * with the held package it needs (metrics left_out_parents) and valued by
	 * the file that keeps changing in the folder the chain starts from.
	 *
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 * @return array<string, string>
	 */
	private function held_packages( Job $job, SyncContext $context ): array {
		$held = array_map( 'strval', (array) ( $job->metrics['left_out_held'] ?? array() ) );
		unset( $job->metrics['left_out_parents'] );
		if ( array() === $held ) {
			return $held;
		}
		$needs = array_fill_keys( array_keys( $held ), '' );
		if ( in_array( ThemeStateAdapter::TYPE, $context->shared_types(), true ) ) {
			try {
				$theme = $context->source()->adapter( ThemeStateAdapter::TYPE )->export( ThemeStateAdapter::KEY );
			} catch ( \RuntimeException $e ) {
				$theme = array();
			}
			$child  = 'themes/' . (string) ( $theme['stylesheet'] ?? '' );
			$parent = 'themes/' . (string) ( $theme['template'] ?? '' );
			if ( $child !== $parent && isset( $held[ $parent ] ) && ! isset( $held[ $child ] ) && ThemeStateAdapter::valid( substr( $child, 7 ) ) ) {
				$needs[ $child ] = $parent;
			}
		}
		// Headers are read only for the packages this job changes, switches or holds a conflict of.
		$packages = array();
		foreach ( $this->jobs->each_item( $job->id ) as $item ) {
			if ( ( FileAdapter::TYPE === $item->type || PluginStateAdapter::TYPE === $item->type ) && ( ItemStatus::CONFLICT === $item->status || ( ItemStatus::PENDING === $item->status && self::changes_something( $item ) ) ) ) {
				$package = self::package( $item );
				if ( '' !== $package ) {
					$packages[ $package ] = true;
				}
			}
		}
		$needs = \StageBridge\Files\PackageChanges::held_with( $needs, array_map( 'strval', array_keys( $packages ) ), $context );
		$found = array();
		foreach ( $needs as $package => $needed ) {
			if ( '' === $needed ) {
				continue;
			}
			// Each one needs a package held before it, so the chain ends at a folder held for its own file.
			$root = $needed;
			while ( ! isset( $held[ $root ] ) && '' !== ( $needs[ $root ] ?? '' ) ) {
				$root = $needs[ $root ];
			}
			if ( isset( $held[ $root ] ) ) {
				$found[ $package ]                            = $held[ $root ];
				$job->metrics['left_out_parents'][ $package ] = $needed;
			}
		}
		return $held + $found;
	}

	/**
	 * The held plugin or theme an item belongs to, or an empty string.
	 *
	 * A setting belongs to the plugin staging recorded as its owner, secret
	 * looking ones included. The active theme item belongs to the theme
	 * either site has active.
	 *
	 * @param JobItem                                     $item      Item.
	 * @param SyncContext                                 $context   Context.
	 * @param array<string, string>                       $held      Held packages.
	 * @param \StageBridge\WordPress\PluginOwnership|null $ownership Plugin ownership, for settings.
	 */
	private function held_owner( JobItem $item, SyncContext $context, array $held, $ownership ): string {
		$candidates = array();
		if ( PluginSettingAdapter::TYPE === $item->type && null !== $ownership ) {
			$candidates[] = (string) $ownership->owner_of_option( self::item_key( $item ) );
		} elseif ( ThemeStateAdapter::TYPE === $item->type ) {
			foreach ( array( $context->source(), $context->destination() ) as $site ) {
				try {
					$candidates[] = 'themes/' . (string) ( $site->adapter( ThemeStateAdapter::TYPE )->export( ThemeStateAdapter::KEY )['stylesheet'] ?? '' );
				} catch ( \RuntimeException $e ) {
					continue;
				}
			}
		} else {
			$candidates[] = self::package( $item );
		}
		foreach ( $candidates as $candidate ) {
			if ( '' !== $candidate && isset( $held[ $candidate ] ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Leave an item of a held plugin or theme out of this run entirely.
	 *
	 * It is skipped like a deferred change, so nothing is applied and its
	 * baseline keeps its old state, but it cannot be ticked again and is not
	 * listed: the review names the plugin or theme in a note instead.
	 *
	 * @param Job     $job     Job.
	 * @param JobItem $item    Item of the plugin or theme.
	 * @param string  $package Plugin or theme folder.
	 * @param string  $path    Its file that keeps changing.
	 */
	private function hold_left_out( Job $job, JobItem $item, string $package, string $path ): void {
		if ( ItemStatus::CONFLICT === $item->status || ( ItemStatus::PENDING === $item->status && self::changes_something( $item ) ) ) {
			// An adopt or tombstone writes nothing, so it is not worth a note.
			$job->metrics['left_out_groups'][ $package ] = $path;
		}
		$item->plan['left_out_held'] = array(
			'action'        => $item->action,
			'status'        => $item->status,
			'conflict_type' => $item->conflict_type,
		);
		$item->action                = Action::SKIP;
		$item->status                = ItemStatus::SKIPPED;
		$item->conflict_type         = '';
		$item->conflict_data         = array();
		$this->jobs->save_item( $item );
	}

	/**
	 * Hold a file conflict in its plugin's own file group: not asked about, not run.
	 *
	 * @param JobItem $item Conflict item.
	 */
	private function hold( JobItem $item ): void {
		$item->plan['held']           = array(
			'action'        => $item->action,
			'status'        => $item->status,
			'conflict_type' => $item->conflict_type,
			'conflict_data' => $item->conflict_data,
		);
		$item->plan['self_changed']   = true;
		$item->plan['deferred']       = true;
		$item->plan['planned_action'] = Action::UPDATE;
		$item->action                 = Action::SKIP;
		$item->status                 = ItemStatus::SKIPPED;
		$item->conflict_type          = '';
		$item->conflict_data          = array();
		$this->jobs->save_item( $item );
	}

	/**
	 * Put a held file conflict back, to be decided.
	 *
	 * @param JobItem $item Held item.
	 */
	private function release( JobItem $item ): void {
		$held                = (array) $item->plan['held'];
		$item->action        = (string) $held['action'];
		$item->status        = (string) $held['status'];
		$item->conflict_type = (string) $held['conflict_type'];
		$item->conflict_data = (array) $held['conflict_data'];
		unset( $item->plan['held'], $item->plan['deferred'], $item->plan['planned_action'] );
		$this->jobs->save_item( $item );
	}

	/**
	 * Include or leave out the file group a plugin or theme changed by itself.
	 *
	 * Included, its changed files are copied and its files changed on both
	 * sites are asked about; left out, both wait.
	 *
	 * @param Job    $job     Job in review.
	 * @param string $package Package.
	 * @param bool   $included Whether to include the files.
	 * @return array{files: int, conflicts: int} Files changed and conflicts now asked about.
	 */
	private function set_files( Job $job, string $package, bool $included ): array {
		$files     = 0;
		$conflicts = 0;
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( empty( $item->plan['self_changed'] ) || self::package( $item ) !== $package || ( $included && ! empty( $item->plan['self_ignored'] ) ) ) {
				// A file a person ignores is never ticked again, by a click or by a re-check.
				continue;
			}
			if ( $included && ! empty( $item->plan['held'] ) ) {
				$this->release( $item );
				++$conflicts;
			} elseif ( ! $included && '' !== $item->conflict_type ) {
				$this->hold( $item );
				++$files;
			} elseif ( $included ? ! empty( $item->plan['deferred'] ) : ItemStatus::PENDING === $item->status ) {
				$this->kernel->defer( $job->id, $item->uuid, ! $included );
				++$files;
			}
		}
		return array(
			'files'     => $files,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * Tables of each plugin that is new to the destination, which the
	 * destination does not have yet. They are copied before the plugin is
	 * switched on. A plugin the destination already has keeps its tables,
	 * because they may hold live data.
	 *
	 * @param Job                        $job       Job that just finished planning.
	 * @param list<array<string, mixed>> $manifests Package manifests of the job.
	 * @return array<string, list<string>> Tables per package, without the site prefix.
	 */
	private function plugin_tables( Job $job, array $manifests ): array {
		unset( $job->metrics['plugin_tables_not_copied'], $job->metrics['plugin_tables_unsafe'], $job->metrics['plugin_table_secrets'] );
		$new = array();
		foreach ( $manifests as $manifest ) {
			if ( isset( $manifest['source_files'], $manifest['destination_files'] ) && 0 === (int) $manifest['destination_files'] && (int) $manifest['source_files'] > 0 && 0 === strpos( (string) $manifest['package'], 'plugins/' ) ) {
				$new[] = (string) $manifest['package'];
			}
		}
		if ( array() === $new ) {
			return array();
		}
		try {
			list( $from, $to, $ownership ) = $this->table_sides( $job );
		} catch ( \Exception $e ) {
			return array();
		}
		$out = array();
		foreach ( $new as $package ) {
			$tables = PluginTables::missing( $ownership->tables_in( $package, $from ), $to );
			$unsafe = $ownership->unsafe_tables_in( $package, $from );
			if ( array() !== $unsafe ) {
				$job->metrics['plugin_tables_unsafe'][ $package ] = $unsafe;
			}
			// A table without a primary or unique key cannot be copied safely in chunks, so it is named in the review instead.
			$keyless = PluginTables::without_key( $tables, $from );
			if ( array() !== $keyless ) {
				$job->metrics['plugin_tables_not_copied'][ $package ] = $keyless;
			}
			$tables = array_values( array_diff( $tables, $keyless ) );
			if ( array() !== $tables ) {
				$out[ $package ] = $tables;
			}
			// A settings table's secret looking rows are not copied: the review names a few of them now.
			foreach ( $tables as $table ) {
				try {
					$names = PluginTables::secret_setting_names( $from, $table );
				} catch ( \RuntimeException $e ) {
					$names = null;
				}
				if ( null !== $names && array() !== $names ) {
					$job->metrics['plugin_table_secrets'][ $package ][ $table ] = array_slice( $names, 0, 3 );
				}
			}
		}
		return $out;
	}

	/**
	 * The source's value of a plugin setting this job may write, read now for
	 * the secret check. Null when the job only removes it or the source has none.
	 * Only settings that are items of the job are read.
	 *
	 * @param JobItem     $item    Item of a plugin setting.
	 * @param SyncContext $context Context.
	 * @return mixed
	 * @throws Unanswered When the database did not answer.
	 */
	private function setting_value( JobItem $item, SyncContext $context ) {
		$writes = in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) || '' !== $item->conflict_type;
		$key    = $item->plan_string( 'source_key' );
		if ( ! $writes || null === $key ) {
			return null;
		}
		try {
			return $context->source()->adapter( PluginSettingAdapter::TYPE )->export( $key )['value'] ?? null;
		} catch ( Unanswered $e ) {
			// It may be a secret, so the check stops. Staging has a connection of its own, so the error names it.
			throw $e;
		} catch ( \RuntimeException $e ) {
			// Gone is no secret. Not read may be one.
			Answered::check( $GLOBALS['wpdb'] );
			return null;
		}
	}

	/**
	 * Whether a setting holds a whole number that could be the number of a page or another item. 0 and 1 are
	 * switches almost everywhere, so they don't count.
	 *
	 * @param mixed $value Value or part of it.
	 */
	private static function holds_number( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $part ) {
				if ( self::holds_number( $part ) ) {
					return true;
				}
			}
			return false;
		}
		return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value > 1;
	}

	/**
	 * Whether an item writes a page, post or product that visitors may open where it arrives, or something kept on one
	 * under its number, such as its Elementor design, its ACF values or its SEO texts. "Bring back" writes it too.
	 *
	 * @param JobItem $item Item.
	 */
	private static function may_open( JobItem $item ): bool {
		return \StageBridge\Kernel\IdSpaces::POSTS === \StageBridge\Kernel\IdSpaces::space( $item->type ) && ! in_array( $item->type, array( References::TYPE_ATTACHMENT, References::TYPE_MENU_ITEM ), true )
			&& empty( $item->plan['baseline_only'] ) && null !== $item->plan_string( 'source_key' )
			&& ( in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) || '' !== $item->conflict_type || BringBack::is( $item ) );
	}

	/**
	 * Whether an item may put a category or other term of the destination below another one.
	 *
	 * @param JobItem $item Item.
	 */
	private static function may_move( JobItem $item ): bool {
		return \StageBridge\Kernel\IdSpaces::TERMS === \StageBridge\Kernel\IdSpaces::space( $item->type ) && \StageBridge\Kernel\IdSpaces::owns_rows( $item->type )
			&& empty( $item->plan['baseline_only'] ) && null !== $item->plan_string( 'source_key' ) && null !== $item->plan_string( 'destination_key' )
			&& ( in_array( $item->action, array( Action::UPDATE, Action::MERGE ), true ) || '' !== $item->conflict_type ) && self::writes_field( $item, array( 'parent' ) );
	}

	/**
	 * Whether an item writes one of some fields, or may after a person's choice. A merge writes only what changed.
	 *
	 * @param JobItem  $item  Item.
	 * @param string[] $names Fields.
	 */
	private static function writes_field( JobItem $item, array $names ): bool {
		if ( '' !== $item->conflict_type && ! isset( $item->plan['selected_fields'] ) ) {
			// Keeping the source writes all of it, also what only the destination changed.
			return true;
		}
		$fields = array_merge( (array) ( $item->plan['merge_fields'] ?? array() ), (array) ( $item->conflict_data['fields'] ?? array() ) );
		return array() === $fields || array() !== array_intersect( $names, $fields );
	}

	/**
	 * Say at each page that a members plugin limits on the source only that everyone could read it on the destination.
	 *
	 * The same for a page that the destination closes only through its category or the page above, when it arrives
	 * somewhere else (moved_out()), and for pages below a new one, which the destination closes only when that one comes
	 * along (closed_through()).
	 *
	 * What is kept on the page is an item of its own and holds the members' text too, so it is left out with the page. The
	 * same goes for the variations of a product. In a pull they are left unticked, but for a conflict, which a person
	 * decides anyway.
	 *
	 * This runs in the last request of a check, which cannot pause: numbers are looked up and items saved many at a time.
	 * Note and tick of an item are one save, so a request that ends halfway never leaves one without the other.
	 *
	 * @param Job                                                             $job     Job that just finished planning.
	 * @param array<string, array{0: int, 1: int, 2: bool, 3: bool, 4: bool}> $pages   Post ID on the source and on the destination, 0 for a new one, whether it is the page itself, and whether its terms and its parent are written, by item.
	 * @param array<string, array{0: int, 1: int}>                            $terms   Categories and other terms that may move: ID on the source and on the destination, by item.
	 * @param bool                                                            $removes Whether the job may remove a post, category or other term.
	 * @param SyncContext                                                     $context Its context.
	 */
	private function mark_limited( Job $job, array $pages, array $terms, bool $removes, SyncContext $context ): void {
		$job->metrics['limited']        = array();
		$job->metrics['limited_unread'] = array();
		$job->metrics['limits_through'] = array();
		if ( ( array() === $pages && array() === $terms && ! $removes ) || null === $this->staging ) {
			return;
		}
		$pull  = SyncKernel::DIRECTION_PUSH === $job->direction;
		$scope = $this->staging->sites( $job->pair_id )->scope();
		$at    = static fn( callable $ask, bool $staging ): array => $staging ? $scope->run( $ask ) : $ask();
		if ( array() === $at( array( VisitorLimits::class, 'active' ), true ) && array() === $at( array( VisitorLimits::class, 'active' ), false ) ) {
			return;
		}
		$ids   = array_values( array_unique( array_column( $pages, 0 ) ) );
		$shown = $at( static fn(): array => VisitorLimits::products( $ids ), $pull );
		foreach ( $pages as $uuid => $page ) {
			if ( isset( $shown[ $page[0] ] ) ) {
				$pages[ $uuid ] = array( $shown[ $page[0] ], 0, false, false, false );
			}
		}
		$ids     = array_values( array_unique( array_column( $pages, 0 ) ) );
		$places  = $at( static fn(): array => VisitorLimits::places( $ids ), $pull );
		$limited = $at( static fn(): array => VisitorLimits::of( $ids ) + VisitorLimits::within( $places ), $pull );

		$job->metrics['limited_unread'] = $at( static fn(): array => VisitorLimits::unread(), $pull );
		$job->metrics['limits_through'] = $pull ? $at( static fn(): array => VisitorLimits::through(), false ) : array();
		$places                         = $at( static fn(): array => VisitorLimits::arriving( $places ), $pull );
		$marks                          = $this->moved_out( $pages, $places, $context, $at, $pull ) + $this->moved_terms( $terms, $context, $at, $pull );
		if ( $pull ) {
			foreach ( $this->closed_through( $pages, $places, $context, $at ) as $uuid => $mark ) {
				$marks[ $uuid ] = $mark + ( $marks[ $uuid ] ?? array() );
			}
		}
		$pages = array_filter( $pages, static fn( array $page ): bool => isset( $limited[ $page[0] ] ) );
		// The first design or texts of a page that is on the destination already, or a variation of a product.
		$new = array_column( array_filter( $pages, static fn( array $page ): bool => 0 === $page[1] ), 0 );
		$new = self::same_rows( \StageBridge\Kernel\IdSpaces::POSTS, $new, $context );
		foreach ( $pages as $uuid => $page ) {
			$pages[ $uuid ][1] = 0 === $page[1] ? $new[ $page[0] ] ?? 0 : $page[1];
		}
		$ids    = array_values( array_unique( array_filter( array_column( $pages, 1 ) ) ) );
		$closed = $at( static fn(): array => VisitorLimits::of( $ids ), ! $pull );
		// The destination may limit the same category or page above. It counts for a new page too, which arrives in it.
		$there  = self::places_there( array_intersect_key( $places, $limited ), $context );
		$within = $at( static fn(): array => VisitorLimits::within( $there ), ! $pull );
		$pages  = array_filter( $pages, static fn( array $page ): bool => ! isset( $closed[ $page[1] ] ) && ! isset( $within[ $page[0] ] ) );
		$parts  = array();
		$note   = $pull
			/* translators: %s: name of a plugin. */
			? __( '%s limits who can see this on staging, but not on live. After this pull everyone could read it there, so it is left out unless you tick it.', 'stagebridge' )
			/* translators: %s: name of a plugin. */
			: __( '%s limits who can see this on live, but not on staging. After this push anyone who has the address of staging can read it there.', 'stagebridge' );
		foreach ( $pages as $uuid => $page ) {
			$job->metrics['limited'][ $limited[ $page[0] ] ] = $limited[ $page[0] ];
			if ( $pull && ! $page[2] ) {
				$parts[ $page[0] ][] = (string) $uuid;
			}
		}
		foreach ( $pages as $uuid => $page ) {
			$marks[ $uuid ] = array(
				'note'    => sprintf( $note, $limited[ $page[0] ] ),
				'limited' => true,
				'with'    => array_merge( $marks[ $uuid ]['with'] ?? array(), $page[2] ? $parts[ $page[0] ] ?? array() : array() ),
			) + ( $marks[ $uuid ] ?? array() );
		}
		$job->metrics['limited'] = array_values( $job->metrics['limited'] );

		foreach ( array_chunk( $marks, self::LIMITED_TOGETHER, true ) as $chunk ) {
			$uuids = array_map( 'strval', array_keys( $chunk ) );
			$work  = function () use ( $job, $chunk, $pull ): void {
				$left = array();
				foreach ( $chunk as $uuid => $mark ) {
					$item = $this->jobs->find_item( $job->id, (string) $uuid );
					if ( null === $item ) {
						continue;
					}
					if ( isset( $mark['note'] ) ) {
						$item->plan['warnings'] = array_values( array_unique( array_merge( (array) ( $item->plan['warnings'] ?? array() ), array( $mark['note'] ) ) ) );
					}
					if ( ! empty( $mark['limited'] ) ) {
						$item->plan['limited'] = true;
						$left[]                = (string) $uuid;
					}
					if ( ! empty( $mark['with'] ) ) {
						$item->plan['limited_parts'] = $mark['with'];
					}
					if ( ! empty( $mark['above'] ) ) {
						$item->plan[ SettingTargets::ABOVE ] = $mark['above'];
					}
					$this->jobs->save_item( $item );
				}
				if ( $pull ) {
					$this->kernel->defer_all( $job->id, $left );
				}
			};
			$this->jobs->together( $job->id, $uuids, $work );
		}
	}

	/**
	 * Pages the destination closes only through their category or the page above, and that arrive in another place where
	 * nothing closes them.
	 *
	 * @param array<string, array{0: int, 1: int, 2: bool, 3: bool, 4: bool}>                                                    $pages   Pages of mark_limited().
	 * @param array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}> $places  Places on the source of those visitors can open there.
	 * @param SyncContext                                                                                                        $context Context.
	 * @param callable                                                                                                           $at      Asks on staging or live.
	 * @param bool                                                                                                               $pull    Whether this is a pull.
	 * @phpstan-param callable(callable, bool): array<mixed> $at
	 * @return array<string, array{note: string, limited: bool}> By item.
	 */
	private function moved_out( array $pages, array $places, SyncContext $context, callable $at, bool $pull ): array {
		$pages = array_filter( $pages, static fn( array $page ): bool => $page[2] && $page[1] > 0 && ( $page[3] || $page[4] ) && isset( $places[ $page[0] ] ) );
		$ids   = array_values( array_unique( array_column( $pages, 1 ) ) );
		$now   = $at( static fn(): array => VisitorLimits::places( $ids ), ! $pull );
		$held  = $at( static fn(): array => VisitorLimits::within( $now ), ! $pull );
		$pages = array_filter( $pages, static fn( array $page ): bool => isset( $held[ $page[1] ] ) );
		if ( array() === $pages ) {
			return array();
		}
		$there = self::places_there( array_intersect_key( $places, array_fill_keys( array_column( $pages, 0 ), true ) ), $context );
		foreach ( $pages as $page ) {
			// What a merge leaves alone stays as it is on the destination.
			$stays             = array_intersect_key( $now[ $page[1] ], ( $page[3] ? array() : array_flip( array( 'terms', 'parents', 'above' ) ) ) + ( $page[4] ? array() : array( 'pages' => 0 ) ) );
			$there[ $page[0] ] = $stays + $there[ $page[0] ];
		}
		$ids    = array_column( $pages, 1 );
		$own    = $at( static fn(): array => VisitorLimits::of( $ids ), ! $pull );
		$within = $at( static fn(): array => VisitorLimits::within( $there ), ! $pull );
		$note   = $pull
			/* translators: %s: name of a plugin. */
			? __( '%s limits who can see this on live through the category or page it is in there. On staging it is somewhere else, so after this pull everyone could read it on live. It is left out unless you tick it.', 'stagebridge' )
			/* translators: %s: name of a plugin. */
			: __( '%s limits who can see this on staging through the category or page it is in there. On live it is somewhere else, so after this push anyone who has the address of staging can read it there.', 'stagebridge' );
		$marks = array();
		foreach ( $pages as $uuid => $page ) {
			if ( ! isset( $own[ $page[1] ] ) && ! isset( $within[ $page[0] ] ) ) {
				$marks[ $uuid ] = array(
					'note'    => sprintf( $note, $held[ $page[1] ] ),
					'limited' => true,
				);
			}
		}
		return $marks;
	}

	/**
	 * Categories and other terms the destination closes only through the one above, and that arrive in another place where
	 * nothing closes them. Everything in them would open with them, also posts that are the same on both sites.
	 *
	 * @param array<string, array{0: int, 1: int}> $terms   Terms of mark_limited().
	 * @param SyncContext                          $context Context.
	 * @param callable                             $at      Asks on staging or live.
	 * @param bool                                 $pull    Whether this is a pull.
	 * @phpstan-param callable(callable, bool): array<mixed> $at
	 * @return array<string, array{note: string, limited: bool}> By item.
	 */
	private function moved_terms( array $terms, SyncContext $context, callable $at, bool $pull ): array {
		$now   = $at( static fn(): array => VisitorLimits::term_places( array_column( $terms, 1 ) ), ! $pull );
		$held  = $at( static fn(): array => VisitorLimits::within( $now ), ! $pull );
		$terms = array_filter( $terms, static fn( array $term ): bool => isset( $held[ $term[1] ] ) );
		if ( array() === $terms ) {
			return array();
		}
		$there = self::places_there( $at( static fn(): array => VisitorLimits::term_places( array_column( $terms, 0 ) ), $pull ), $context );
		foreach ( $there as $id => $place ) {
			// The number is that of a term, not of a post.
			$there[ $id ]['id'] = 0;
		}
		$within = $at( static fn(): array => VisitorLimits::within( $there ), ! $pull );
		$note   = $pull
			/* translators: %s: name of a plugin. */
			? __( '%s limits who can see what is in this on live, through the category above it. On staging it is somewhere else, so after this pull everyone could read what is in it on live. It is left out unless you tick it.', 'stagebridge' )
			/* translators: %s: name of a plugin. */
			: __( '%s limits who can see what is in this on staging, through the category above it. On live it is somewhere else, so after this push anyone who has the address of staging can read what is in it.', 'stagebridge' );
		$marks = array();
		foreach ( $terms as $uuid => $term ) {
			if ( ! isset( $within[ $term[0] ] ) ) {
				$marks[ $uuid ] = array(
					'note'    => sprintf( $note, $held[ $term[1] ] ),
					'limited' => true,
				);
			}
		}
		return $marks;
	}

	/**
	 * New pages of a pull that stand between a page live limits and pages below it. Those are closed on live only when the
	 * new page comes along, so they are left out with it, and it is ticked with them.
	 *
	 * @param array<string, array{0: int, 1: int, 2: bool, 3: bool, 4: bool}>                                                    $pages   Pages of mark_limited().
	 * @param array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}> $places  Places on the source of those visitors can open there.
	 * @param SyncContext                                                                                                        $context Context.
	 * @param callable                                                                                                           $at      Asks on staging or live.
	 * @phpstan-param callable(callable, bool): array<mixed> $at
	 * @return array<string, array{note?: string, with?: list<string>, above?: list<string>}> By item.
	 */
	private function closed_through( array $pages, array $places, SyncContext $context, callable $at ): array {
		$new   = array();
		$below = array();
		foreach ( $pages as $uuid => $page ) {
			if ( $page[2] && 0 === $page[1] ) {
				$new[ $page[0] ] = (string) $uuid;
			}
		}
		foreach ( $pages as $uuid => $page ) {
			if ( $page[2] && $page[4] && isset( $places[ $page[0] ]['pages'][0], $new[ $places[ $page[0] ]['pages'][0] ] ) ) {
				$below[ $page[0] ] = (string) $uuid;
			}
		}
		if ( array() === $below ) {
			return array();
		}
		$there = self::places_there( array_intersect_key( $places, $below ), $context );
		$held  = $at( static fn(): array => VisitorLimits::within( $there ), false );
		$there = array_intersect_key( $there, $held );
		foreach ( $there as $id => $place ) {
			$there[ $id ]['pages'] = array();
		}
		// What its own category closes is closed without the page above too.
		$held  = array_diff_key( $held, $at( static fn(): array => VisitorLimits::within( $there ), false ) );
		$marks = array();
		foreach ( $held as $id => $plugin ) {
			foreach ( $places[ $id ]['pages'] as $above ) {
				if ( ! isset( $new[ $above ] ) ) {
					break;
				}
				$marks[ $new[ $above ] ]['with'][] = $below[ $id ];
				$marks[ $below[ $id ] ]['above'][] = $new[ $above ];
				/* translators: %s: name of a plugin. */
				$marks[ $new[ $above ] ]['note'] = sprintf( __( '%s limits this page and those below it on live through a page further up. If you leave this page out, those below it are left out too, because everyone could read them there without it.', 'stagebridge' ), $plugin );
			}
		}
		return $marks;
	}

	/**
	 * Where pages of the source stand on the destination, with its numbers. What is not there yet limits nothing there.
	 *
	 * @param array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}> $places  Places on the source.
	 * @param SyncContext                                                                                                        $context Context.
	 * @return array<int, array{id: int, type: string, terms: list<int>, parents: list<int>, above: list<int>, pages: list<int>}>
	 */
	private static function places_there( array $places, SyncContext $context ): array {
		$parts = array( 'terms', 'parents', 'above' );
		$terms = array();
		$posts = array();
		// Each number once: thousands of pages under the same ones would make long lists of them.
		foreach ( $places as $id => $place ) {
			$posts[ $id ] = $id;
			foreach ( $place['pages'] as $page ) {
				$posts[ $page ] = $page;
			}
			foreach ( $parts as $part ) {
				foreach ( $place[ $part ] as $term ) {
					$terms[ $term ] = $term;
				}
			}
		}
		$terms = self::same_rows( \StageBridge\Kernel\IdSpaces::TERMS, $terms, $context );
		$posts = self::same_rows( \StageBridge\Kernel\IdSpaces::POSTS, $posts, $context );
		// By key, once for each number of the place: a site can have thousands of places.
		$there = static function ( array $ids, array $numbers ): array {
			$found = array();
			foreach ( $ids as $id ) {
				if ( isset( $numbers[ $id ] ) ) {
					$found[] = $numbers[ $id ];
				}
			}
			return $found;
		};
		foreach ( $places as $id => $place ) {
			$places[ $id ]['id']    = $posts[ $id ] ?? 0;
			$places[ $id ]['pages'] = $there( $place['pages'], $posts );
			foreach ( $parts as $part ) {
				$places[ $id ][ $part ] = $there( $place[ $part ], $terms );
			}
		}
		return $places;
	}

	/**
	 * Numbers that posts or terms of the source have on the destination.
	 *
	 * @param string      $space   IdSpaces::POSTS or TERMS.
	 * @param int[]       $ids     IDs on the source.
	 * @param SyncContext $context Context.
	 * @return array<int, int> By ID on the source. One that is not there is left out.
	 */
	private static function same_rows( string $space, array $ids, SyncContext $context ): array {
		$types = array_values( array_filter( \StageBridge\Kernel\IdSpaces::types()[ $space ] ?? array(), array( \StageBridge\Kernel\IdSpaces::class, 'owns_rows' ) ) );
		$from  = $context->source()->identities();
		$to    = $context->destination()->identities();
		$same  = array();
		if ( $from instanceof ReadsKeysTogether && $to instanceof ReadsKeysTogether ) {
			$uuids = $from->uuids_for_keys( $types, array_map( 'strval', array_unique( $ids ) ) );
			$keys  = $to->local_keys_for( array_merge( array(), ...array_map( 'array_values', array_values( $uuids ) ) ) );
		} else {
			$uuids = array();
			$keys  = array();
			foreach ( array_unique( $ids ) as $id ) {
				$uuids[ $id ] = \StageBridge\Kernel\IdSpaces::uuids_under( $from, $types, (string) $id );
				foreach ( $uuids[ $id ] as $uuid ) {
					$keys[ $uuid ] = $to->local_key_for( $uuid );
				}
			}
		}
		foreach ( $uuids as $id => $under ) {
			foreach ( $under as $uuid ) {
				if ( isset( $keys[ $uuid ] ) ) {
					$same[ (int) $id ] = (int) $keys[ $uuid ];
					break;
				}
			}
		}
		return $same;
	}

	/**
	 * Members plugins that a pull brings to live together with limits by staging's page numbers.
	 *
	 * @param Job $job Job with its plugin tables.
	 * @return list<string> Their names.
	 */
	private function limits_by_number( Job $job ): array {
		$packages = array_map( 'strval', array_keys( (array) ( $job->metrics['plugin_tables'] ?? array() ) ) );
		if ( SyncKernel::DIRECTION_PUSH !== $job->direction || array() === $packages || null === $this->staging ) {
			return array();
		}
		return $this->staging->sites( $job->pair_id )->scope()->run(
			static function () use ( $packages ): array {
				return VisitorLimits::numbered( $packages );
			}
		);
	}

	/**
	 * Whether this job may copy a resource that holds what looks like a key or password (LooksForSecrets).
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private function looks_secret( JobItem $item, SyncContext $context ): bool {
		$adapter = $context->source()->adapters()->get( $item->type );
		if ( ! $adapter instanceof \StageBridge\Kernel\Contracts\LooksForSecrets || ! empty( $item->plan['baseline_only'] ) ) {
			return false;
		}
		$writes = in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) || '' !== $item->conflict_type;
		$key    = $item->plan_string( 'source_key' );
		return $writes && null !== $key && $adapter->looks_secret( $key );
	}

	/**
	 * Package of the theme an active theme item switches to, or the one active on the destination.
	 *
	 * @param JobItem     $item    Item of the active theme.
	 * @param SyncContext $context Context.
	 */
	private function theme_package( JobItem $item, SyncContext $context ): string {
		foreach ( array( $context->source(), $context->destination() ) as $site ) {
			try {
				$stylesheet = (string) ( $site->adapter( ThemeStateAdapter::TYPE )->export( ThemeStateAdapter::KEY )['stylesheet'] ?? '' );
			} catch ( \RuntimeException $e ) {
				continue;
			}
			if ( ThemeStateAdapter::valid( $stylesheet ) ) {
				return 'themes/' . $stylesheet;
			}
		}
		return '';
	}

	/**
	 * Source database, destination database and plugin ownership of a job.
	 *
	 * @param Job $job Sync job.
	 * @return array{0: \wpdb, 1: \wpdb, 2: \StageBridge\WordPress\PluginOwnership}
	 */
	private function table_sides( Job $job ): array {
		$sites   = $this->staging->sites( $job->pair_id );
		$live    = $this->staging->live_db();
		$staging = $sites->staging_db();
		return SyncKernel::DIRECTION_PUSH === $job->direction
			? array( $staging, $live, $sites->ownership() )
			: array( $live, $staging, $sites->ownership() );
	}

	/**
	 * What the review shows about plugin data in scope: the compatibility
	 * tier of each plugin adapter, the plugin data the source holds that
	 * StageBridge leaves alone, and requirements that block items.
	 *
	 * @param Job         $job     Job that just finished planning.
	 * @param SyncContext $context Its context.
	 * @return array{tiers: array<string, string>, plugins: array<string, array{name: string, tier: string}>, unsupported: list<string>, requirements: list<string>, warned: int, exposes: list<string>}
	 */
	private function plugins( Job $job, SyncContext $context ): array {
		$tiers       = array();
		$plugins     = array();
		$unsupported = array();
		foreach ( $context->shared_types() as $type ) {
			// A type the planner blocked as one the pair predates, adoptable or not, has no tier to show (Planner::skips_type()).
			if ( $context->predates_type( $type ) || isset( $job->metrics['blocked_types'][ $type ] ) ) {
				continue;
			}
			$adapter = $context->source()->adapter( $type );
			if ( ! $adapter instanceof PluginAdapter ) {
				continue;
			}
			$platform      = $adapter->platform();
			$other_adapter = $context->destination()->adapter( $type );
			$other         = $other_adapter instanceof PluginAdapter ? $other_adapter->platform() : array();
			// A plugin active on neither site has nothing to say in the review, nor do its notes.
			if ( isset( $platform['active'] ) && 'yes' !== $platform['active'] && 'yes' !== ( $other['active'] ?? '' ) ) {
				continue;
			}
			$plugin         = (string) ( $platform['plugin'] ?? $type );
			$tiers[ $type ] = $adapter->compatibility_tier();
			if ( ! isset( $plugins[ $plugin ] ) ) {
				$plugins[ $plugin ] = array(
					'name' => (string) ( $platform['name'] ?? $plugin ),
					'tier' => $adapter->compatibility_tier(),
				);
			}
			$notes = $adapter->unsupported();
			if ( 'woocommerce_product' === $type && 'yes' === ( $platform['active'] ?? '' ) && 'yes' !== ( $other['active'] ?? '' ) && $other_adapter instanceof PluginAdapter ) {
				$notes = $other_adapter->unsupported();
			}
			foreach ( $notes as $note ) {
				$unsupported[] = (string) $note;
			}
		}

		$events_manager = null !== $this->staging && $this->staging->sites( $job->pair_id )->events_manager_active();
		if ( $this->event_posts_exist( $job, $events_manager ) ) {
			// Posts of event plugins are left as they are on each site (EventPosts).
			$unsupported[] = EventPosts::note( $events_manager );
		}

		$catalog_source      = $context->source()->adapters()->get( 'woocommerce_product' );
		$catalog_destination = $context->destination()->adapters()->get( 'woocommerce_product' );
		if ( ( $catalog_source instanceof \StageBridge\WooCommerce\ProductAdapter || $catalog_source instanceof \StageBridge\WooCommerce\ScopedProductAdapter ) && ( $catalog_destination instanceof \StageBridge\WooCommerce\ProductAdapter || $catalog_destination instanceof \StageBridge\WooCommerce\ScopedProductAdapter ) && $catalog_source->source_active() && $catalog_destination->source_active() ) {
			$different = 0;
			foreach ( $this->kernel->each_item( $job->id ) as $item ) {
				if ( 'woocommerce_product' !== $item->type || ! in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::CONFLICT ), true ) || ! is_string( $item->plan['source_key'] ?? null ) ) {
					continue;
				}
				$key             = $item->plan['source_key'];
				$uuid            = $item->uuid;
				$destination_key = $context->destination()->identities()->local_key_for( $uuid );
				if ( null !== $destination_key && $catalog_source->inventory( $key ) !== $catalog_destination->inventory( $destination_key ) ) {
					++$different;
				}
			}
			if ( $different > 0 ) {
				/* translators: %d: number of products. */
				$unsupported[] = sprintf( _n( '%d product has different stock on the two sites; stock is not copied in this version', '%d products have different stock on the two sites; stock is not copied in this version', $different, 'stagebridge' ), $different );
			}
		}

		$requirements = array_values( (array) ( $job->metrics['blocked_types'] ?? array() ) );
		$warned       = 0;
		$labels       = array();
		$links        = array();
		foreach ( $this->kernel->each_item( $job->id ) as $item ) {
			if ( References::TYPE_MENU_ITEM === $item->type && null !== $item->plan_string( 'source_key' ) && ( '' !== $item->conflict_type || in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) ) ) {
				$links[ (string) $item->plan_string( 'source_key' ) ] = (string) $item->plan_string( 'destination_key' );
			}
			// Review names are declarations of the source adapter (ReviewLabels), asked once per type and
			// kept on the item like its label, so showing the review later needs neither site.
			if ( ! array_key_exists( $item->type, $labels ) ) {
				$adapter               = $context->source()->adapters()->get( $item->type );
				$labels[ $item->type ] = $adapter instanceof ReviewLabels ? array(
					'type_label'   => $adapter->type_label(),
					'field_labels' => $adapter->field_labels(),
					'legend'       => $adapter->legend(),
				) : null;
			}
			if ( null !== $labels[ $item->type ] ) {
				$missing = false;
				foreach ( $labels[ $item->type ] as $name => $value ) {
					$missing = $missing || ( $item->plan[ $name ] ?? null ) !== $value;
				}
				if ( $missing ) {
					$item->plan = array_merge( $item->plan, $labels[ $item->type ] );
					$this->jobs->save_item( $item );
				}
			}
			if ( SyncKernel::DIRECTION_PUSH === $job->direction && ( BringBack::is( $item ) || ConflictType::MODIFY_VS_DELETE === $item->conflict_type ) && self::gets_new_number( $item, $context ) ) {
				$item->plan['new_number'] = true;
				$this->jobs->save_item( $item );
			}
			if ( ! empty( $item->plan['blocked_only'] ) ) {
				// A change that cannot be copied is a quiet note on Home, not a requirement to fix.
				continue;
			}
			if ( isset( $item->plan['blocked'] ) && is_string( $item->plan['blocked'] ) ) {
				$requirements[] = $item->plan['blocked'];
				continue;
			}
			if ( ! isset( $tiers[ $item->type ] ) ) {
				continue;
			}
			$warnings = $this->warnings( $item, $context );
			if ( array() !== $warnings ) {
				$item->plan['warnings'] = empty( $item->plan['secret'] ) && empty( $item->plan['limited'] ) ? $warnings : array_values( array_unique( array_merge( (array) ( $item->plan['warnings'] ?? array() ), $warnings ) ) );
				$this->jobs->save_item( $item );
				// Only Community's Elementor items warn about numeric IDs: other adapters' notes are their own (contract 1.3).
				if ( in_array( $item->type, array( \StageBridge\Elementor\Adapters\DocumentAdapter::TYPE, \StageBridge\Elementor\Adapters\TemplateAdapter::TYPE, \StageBridge\Elementor\Adapters\KitAdapter::TYPE ), true ) ) {
					++$warned;
				}
			}
		}

		$fields = $this->uncopied_link_fields( $links, $context );
		if ( $fields > 0 ) {
			/* translators: %s: number of menu links. */
			$unsupported[] = sprintf( _n( '%s menu link has settings of other plugins, such as an icon or who may see it. StageBridge does not copy those, so a link that is hidden from some visitors can be open to everyone where it arrives. Check your menus right after.', '%s menu links have settings of other plugins, such as an icon or who may see them. StageBridge does not copy those, so a link that is hidden from some visitors can be open to everyone where it arrives. Check your menus right after.', $fields, 'stagebridge' ), number_format_i18n( $fields ) );
		}

		return array(
			'tiers'        => $tiers,
			'plugins'      => $plugins,
			'unsupported'  => array_values( array_unique( $unsupported ) ),
			'requirements' => array_values( array_unique( $requirements ) ),
			'warned'       => $warned,
			'exposes'      => \StageBridge\ContentControl\SwitchOffWarning::notes( $this->jobs->items( $job->id, array(), 0, array( PluginStateAdapter::TYPE, \StageBridge\ContentControl\RestrictionAdapter::TYPE ) ), (array) ( $job->metrics['blocked_types'] ?? array() ), $context, (array) ( $job->metrics['packages'] ?? array() ) ),
		);
	}

	/**
	 * Whether what was deleted on live would come back there open to visitors and under a new number, because nothing of
	 * it is left in the trash. A plugin that keeps who may see a page in a table of its own knows it by the old number.
	 *
	 * @param JobItem     $item    Item deleted on live that staging still has.
	 * @param SyncContext $context Context of the job.
	 */
	private static function gets_new_number( JobItem $item, SyncContext $context ): bool {
		$source      = $context->source()->adapters()->get( $item->type );
		$destination = $context->destination()->adapters()->get( $item->type );
		$from        = $item->plan_string( 'source_key' );
		if ( null === $from || ! $source instanceof \StageBridge\Kernel\Contracts\ClosesToVisitors || ! $destination instanceof \StageBridge\Kernel\Contracts\KeepsUnknownFields ) {
			return false;
		}
		$old = $item->plan_string( 'destination_key' ) ?? $context->destination()->identities()->local_key_for( $item->uuid );
		return ( null === $old || ! $destination->keeps_row( $old ) ) && $source->opens( $from );
	}

	/**
	 * How many menu links of a review hold fields of other plugins that stay behind. One that is there already and has
	 * such fields of its own keeps them, so it is not counted.
	 *
	 * @param array<int|string, string> $links   Local key on the destination, '' for a new link, by local key on the source.
	 * @param SyncContext               $context Context of the job.
	 */
	private function uncopied_link_fields( array $links, SyncContext $context ): int {
		$source      = $context->source()->adapters()->get( References::TYPE_MENU_ITEM );
		$destination = $context->destination()->adapters()->get( References::TYPE_MENU_ITEM );
		if ( array() === $links || ! $source instanceof \StageBridge\Kernel\Contracts\NamesUncopiedFields || ! $destination instanceof \StageBridge\Kernel\Contracts\NamesUncopiedFields ) {
			return 0;
		}
		$arriving = array_intersect_key( $links, array_flip( $source->with_uncopied_fields( array_map( 'strval', array_keys( $links ) ) ) ) );
		$there    = array_values( array_filter( $arriving ) );
		return count( $arriving ) - count( array() === $there ? array() : $destination->with_uncopied_fields( $there ) );
	}

	/**
	 * Whether live or staging holds a post of an event plugin (EventPosts), which the review then says it leaves alone.
	 *
	 * One query on each site, when a review is prepared.
	 *
	 * @param Job  $job            Job that just finished planning.
	 * @param bool $events_manager Whether Events Manager is active on live or staging, so its types are left out too.
	 */
	private function event_posts_exist( Job $job, bool $events_manager ): bool {
		if ( EventPosts::exist( $events_manager ) ) {
			return true;
		}
		if ( null === $this->staging ) {
			return false;
		}
		return (bool) $this->staging->sites( $job->pair_id )->scope()->run(
			static function () use ( $events_manager ): bool {
				return EventPosts::exist( $events_manager );
			}
		);
	}

	/**
	 * Review warnings the source adapter has about a plugin item that may write the source's version.
	 *
	 * Read only for items that create, update or merge, and for conflicts,
	 * whose resolution may keep the source.
	 *
	 * @param JobItem     $item    Item of a plugin resource type.
	 * @param SyncContext $context Its context.
	 * @return list<string>
	 */
	private function warnings( JobItem $item, SyncContext $context ): array {
		$writes = in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE ), true ) || '' !== $item->conflict_type;
		$key    = $item->plan_string( 'source_key' );
		if ( ! $writes || null === $key ) {
			return array();
		}
		$adapter = $context->source()->adapter( $item->type );
		if ( ! $adapter instanceof PluginAdapter ) {
			return array();
		}
		try {
			$warnings = $adapter->warnings( $key );
		} catch ( \RuntimeException $e ) {
			$warnings = array();
		}
		// Fields left untouched: blocked for the whole pair, or one site cannot take part in them (UnsupportedFields, from both sites).
		$blocked         = (array) ( $item->plan['blocked_fields'] ?? array() );
		$destination     = $context->destination()->adapter( $item->type );
		$destination_key = $item->plan_string( 'destination_key' );
		foreach ( array( array( $adapter, $key ), array( $destination, $destination_key ) ) as list( $side, $side_key ) ) {
			if ( $side instanceof \StageBridge\Kernel\Contracts\UnsupportedFields && null !== $side_key ) {
				try {
					foreach ( $side->unsupported_fields( $side_key ) as $field => $note ) {
						$warnings[] = $field . ': ' . $note;
					}
				} catch ( \RuntimeException $e ) {
					// Notes only; the item itself reports any real failure.
					unset( $e );
				}
			}
		}
		foreach ( $blocked as $field => $note ) {
			$warnings[] = $field . ': ' . $note;
		}
		return array_values( array_unique( array_map( 'strval', $warnings ) ) );
	}

	/**
	 * Compatibility notes shown before approval.
	 *
	 * @param Job $job Job.
	 * @return list<array{level: string, message: string}>
	 */
	private function compatibility( Job $job ): array {
		$notes  = array();
		$groups = (array) ( $job->scope['groups'] ?? array() );

		$notes[] = array(
			'level'   => 'info',
			'message' => __( 'Users, comments, WordPress core files and wp-config.php are never copied. A plugin new to the destination brings its own tables. A plugin the destination already has keeps its tables as they are, because they may hold orders, entries and other records.', 'stagebridge' ),
		);

		if ( ! empty( $job->metrics['generated_media_unavailable'] ) ) {
			$notes[] = array(
				'level'   => 'warning',
				'message' => __( 'The source Media Library could not be checked, so these possibly generated files were left unticked.', 'stagebridge' ),
			);
		}

		if ( in_array( 'media', $groups, true ) && ! in_array( 'files', $groups, true ) ) {
			$notes[] = array(
				'level'   => 'warning',
				'message' => __( 'Media library records are included without files. New images will be missing until their files are copied too.', 'stagebridge' ),
			);
		}

		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $package ) {
			$package = (array) $package;
			if ( false === ( $package['file_changes'] ?? true ) ) {
				// Only its settings or switch change: none of its files are copied.
				continue;
			}
			$name = '' !== (string) ( $package['name'] ?? '' ) ? (string) $package['name'] : (string) ( $package['package'] ?? '' );
			$from = (string) ( $package['source_version'] ?? '' );
			$to   = (string) ( $package['destination_version'] ?? '' );
			if ( '' !== $from && '' !== $to && $from !== $to ) {
				/* translators: 1: plugin or theme name, 2: version now, 3: version after the deployment. */
				$message = sprintf( __( '%1$s changes from version %2$s to %3$s.', 'stagebridge' ), $name, $to, $from );
			} else {
				/* translators: %s: plugin or theme name. */
				$message = sprintf( __( 'Files of %s change.', 'stagebridge' ), $name );
			}
			$notes[] = array(
				'level'   => 'warning',
				'message' => $message,
			);
		}

		$left_out = array_map( 'strval', (array) ( $job->metrics['left_out'] ?? array() ) );
		foreach ( array_slice( $left_out, 0, self::LEFT_OUT_NOTES ) as $path ) {
			$path    = PortableName::shown( $path );
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %s: file path inside wp-content, for example uploads/2026/11/feed.csv. */
				'message' => sprintf( __( '%s was left out because it kept changing while StageBridge looked at it. It will be checked again next time.', 'stagebridge' ), $path ),
			);
		}
		$more = max( 0, count( $left_out ) - self::LEFT_OUT_NOTES ) + (int) ( $job->metrics['left_out_more'] ?? 0 );
		if ( $more > 0 ) {
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %s: number of files. */
				'message' => sprintf( _n( '%s more file was left out because it kept changing while StageBridge looked at it. It will be checked again next time.', '%s more files were left out because they kept changing while StageBridge looked at them. They will be checked again next time.', $more, 'stagebridge' ), number_format_i18n( $more ) ),
			);
		}
		$parents = (array) ( $job->metrics['left_out_parents'] ?? array() );
		foreach ( (array) ( $job->metrics['left_out_groups'] ?? array() ) as $package => $path ) {
			$package = (string) $package;
			$path    = PortableName::shown( (string) $path );
			if ( isset( $parents[ $package ] ) && Packages::THEME !== Packages::kind( $package ) ) {
				/* translators: 1: plugin folder, for example plugins/my-addon, 2: folder of the plugin it needs, 3: file path inside the folder held for it. */
				$message = sprintf( __( '%1$s was left exactly as it is (its files, settings and whether it is switched on), because it needs %2$s, which is left as it is because its file %3$s kept changing while StageBridge looked at it. It will be checked again next time.', 'stagebridge' ), $package, (string) $parents[ $package ], $path );
			} elseif ( isset( $parents[ $package ] ) ) {
				/* translators: 1: child theme folder, for example themes/astra-child, 2: its parent theme folder, 3: file path inside the parent. */
				$message = sprintf( __( '%1$s was left exactly as it is (its files, settings and whether it is the active theme), because its parent theme %2$s has a file %3$s that kept changing while StageBridge looked at it. It will be checked again next time.', 'stagebridge' ), $package, (string) $parents[ $package ], $path );
			} elseif ( Packages::THEME === Packages::kind( $package ) ) {
				/* translators: 1: theme folder, for example themes/astra, 2: file path inside it. */
				$message = sprintf( __( '%1$s was left exactly as it is (its files, settings and whether it is the active theme), because its file %2$s kept changing while StageBridge looked at it. It will be checked again next time.', 'stagebridge' ), $package, $path );
			} else {
				/* translators: 1: plugin folder, for example plugins/akismet, 2: file path inside it. */
				$message = sprintf( __( '%1$s was left exactly as it is (its files, settings and whether it is switched on), because its file %2$s kept changing while StageBridge looked at it. It will be checked again next time.', 'stagebridge' ), $package, $path );
			}
			$notes[] = array(
				'level'   => 'warning',
				'message' => $message,
			);
		}

		$plugins = (array) ( $job->metrics['plugins'] ?? array() );
		// Shown up front: content could lose its protection.
		foreach ( array_merge( (array) ( $plugins['exposes'] ?? array() ), (array) ( $plugins['requirements'] ?? array() ) ) as $requirement ) {
			$notes[] = array(
				'level'   => 'error',
				'message' => (string) $requirement,
			);
		}
		foreach ( (array) ( $plugins['plugins'] ?? array() ) as $plugin ) {
			$plugin  = (array) $plugin;
			$notes[] = array(
				'level'   => 'info',
				'message' => self::tier_note( (string) ( $plugin['name'] ?? '' ), (string) ( $plugin['tier'] ?? '' ) ),
			);
		}
		foreach ( (array) ( $plugins['unsupported'] ?? array() ) as $note ) {
			$notes[] = array(
				'level'   => 'warning',
				'message' => (string) $note,
			);
		}
		$warned = (int) ( $plugins['warned'] ?? 0 );
		if ( $warned > 0 ) {
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %d: number of Elementor pages or templates. */
				'message' => sprintf( _n( '%d Elementor page or template has widgets that point to items by their number on this site. StageBridge copies those numbers as they are, so they may point to other content or to nothing on the destination. The item is marked in the list below.', '%d Elementor pages or templates have widgets that point to items by their number on this site. StageBridge copies those numbers as they are, so they may point to other content or to nothing on the destination. The items are marked in the list below.', $warned, 'stagebridge' ), $warned ),
			);
		}

		$limited = array_filter( array_map( 'strval', (array) ( $job->metrics['limited'] ?? array() ) ) );
		if ( array() !== $limited ) {
			$notes[] = array(
				'level'   => 'warning',
				'message' => sprintf(
					SyncKernel::DIRECTION_PUSH === $job->direction
						/* translators: %s: names of plugins. */
						? __( 'Some items in this list are limited to members on staging only. StageBridge does not copy the limits of %s. To keep such an item closed, make it private on staging before you pull it, then set the limit on live and publish it there.', 'stagebridge' )
						/* translators: %s: names of plugins. */
						: __( 'Some items in this list are limited to members on live only. StageBridge does not copy the limits of %s. After the push, set them on staging too if nobody else may read those items there.', 'stagebridge' ),
					implode( ', ', $limited )
				),
			);
		}
		$through = array_filter( array_map( 'strval', (array) ( $job->metrics['limits_through'] ?? array() ) ) );
		if ( array() !== $through ) {
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %s: names of plugins. */
				'message' => sprintf( __( 'On live, %s limits what is in a category or below a page. What you tick or leave out here can open pages there, also ones not listed here. After the pull, open your members pages on live without signing in and check that they are still closed.', 'stagebridge' ), implode( ', ', $through ) ),
			);
		}
		$unread = array_filter( array_map( 'strval', (array) ( $job->metrics['limited_unread'] ?? array() ) ) );
		if ( array() !== $unread ) {
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %s: names of plugins. */
				'message' => sprintf( __( 'StageBridge cannot tell which items %s limits to members, because this version of it stores that in another way. StageBridge does not copy those limits, so check who can see your items right after the pull or push.', 'stagebridge' ), implode( ', ', $unread ) ),
			);
		}
		foreach ( array_map( 'strval', (array) ( $job->metrics['limits'] ?? array() ) ) as $name ) {
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %s: name of a plugin. */
				'message' => sprintf( __( '%s is new on live and brings its limits with the page numbers of staging. A new page has another number on live, so its limit can fall on another page there or on none. After the pull, check in that plugin which pages it limits.', 'stagebridge' ), $name ),
			);
		}

		$numbered = (int) ( $job->metrics['numbered'] ?? 0 );
		if ( $numbered > 0 ) {
			$notes[] = array(
				'level'   => 'warning',
				/* translators: %s: number of settings. */
				'message' => sprintf( _n( '%s plugin or theme setting in this list holds numbers. StageBridge copies them as they are. If one of them is the number of a page or another item, it may point to a different one on the other site, so check that setting there afterwards.', '%s plugin or theme settings in this list hold numbers. StageBridge copies them as they are. If one of them is the number of a page or another item, it may point to a different one on the other site, so check those settings there afterwards.', $numbered, 'stagebridge' ), number_format_i18n( $numbered ) ),
			);
		}

		$internal = (int) ( $job->metrics['internal_settings'] ?? 0 );
		if ( $internal > 0 ) {
			$notes[] = array(
				'level'   => 'info',
				/* translators: %s: number of settings. */
				'message' => sprintf( _n( '%s setting was left as it is on both sites, because a plugin changed it by itself.', '%s settings were left as they are on both sites, because plugins changed them by themselves.', $internal, 'stagebridge' ), number_format_i18n( $internal ) ),
			);
		}

		foreach ( (array) ( $job->metrics['plugin_table_secrets'] ?? array() ) as $package => $tables ) {
			foreach ( (array) $tables as $table => $names ) {
				$notes[] = array(
					'level'   => 'info',
					/* translators: 1: database table name, 2: plugin folder, for example plugins/wordfence, 3: comma separated setting names. */
					'message' => sprintf( __( 'Settings in the table %1$s of %2$s that look like keys, passwords, tokens or licences are not copied, for example %3$s. Enter them on the other site if the plugin needs them.', 'stagebridge' ), (string) $table, (string) $package, implode( ', ', array_map( 'strval', (array) $names ) ) ),
				);
			}
		}

		foreach ( (array) ( $job->metrics['plugin_tables_not_copied'] ?? array() ) as $package => $tables ) {
			foreach ( (array) $tables as $table ) {
				$notes[] = array(
					'level'   => 'warning',
					/* translators: 1: database table name, 2: plugin folder, for example plugins/akismet. */
					'message' => sprintf( __( 'The table %1$s of %2$s is not copied, because it has no primary or unique key StageBridge can copy it by safely. The plugin may create it again when it is switched on.', 'stagebridge' ), (string) $table, (string) $package ),
				);
			}
		}

		foreach ( (array) ( $job->metrics['plugin_tables_unsafe'] ?? array() ) as $package => $tables ) {
			foreach ( (array) $tables as $table ) {
				$notes[] = array(
					'level'   => 'warning',
					/* translators: 1: database table name, 2: plugin folder, for example plugins/akismet. */
					'message' => sprintf( __( 'The table %1$s of %2$s is not copied, because its name has letters or signs StageBridge cannot copy safely. The plugin may create it again when it is switched on.', 'stagebridge' ), (string) $table, (string) $package ),
				);
			}
		}

		$excluded = (array) ( $job->metrics['excluded'] ?? array() );
		if ( array() !== $excluded ) {
			$count = 0;
			foreach ( $excluded as $paths ) {
				$count += count( (array) $paths );
			}
			$notes[] = array(
				'level'   => 'info',
				/* translators: %d: number of files. */
				'message' => sprintf( _n( '%d file was left out by the safety exclusions, for example caches, backups and executable uploads.', '%d files were left out by the safety exclusions, for example caches, backups and executable uploads.', $count, 'stagebridge' ), $count ),
			);
		}

		return $notes;
	}

	/**
	 * Translated name of a compatibility tier.
	 *
	 * @param string $tier One of the PluginAdapter::TIER_* constants.
	 */
	public static function tier_name( string $tier ): string {
		switch ( $tier ) {
			case PluginAdapter::TIER_PORTABLE:
				return __( 'portable', 'stagebridge' );
			case PluginAdapter::TIER_STRUCTURAL:
				return __( 'structurally understood', 'stagebridge' );
			case PluginAdapter::TIER_SEMANTIC:
				return __( 'semantically supported', 'stagebridge' );
			case PluginAdapter::TIER_TRANSACTIONAL:
				return __( 'transactionally certified', 'stagebridge' );
		}
		return $tier;
	}

	/**
	 * Review note naming the compatibility tier of a plugin's data.
	 *
	 * @param string $name Plugin name.
	 * @param string $tier Tier.
	 */
	private static function tier_note( string $name, string $tier ): string {
		/* translators: 1: plugin name, 2: compatibility tier, such as structurally understood. */
		$message = sprintf( __( 'Compatibility tier of %1$s data: %2$s.', 'stagebridge' ), $name, self::tier_name( $tier ) );
		if ( PluginAdapter::TIER_STRUCTURAL === $tier ) {
			$message .= ' ' . __( 'StageBridge understands its fields and structure and translates the IDs inside it, but does not check how the plugin behaves with it. Check the changed pages after the deployment.', 'stagebridge' );
		}
		return $message;
	}

	/**
	 * Resource types of a scope group: Community's own, then those an extension's registered adapters add.
	 *
	 * @param string $group Scope group.
	 * @return list<string>
	 */
	private static function group_types( string $group ): array {
		$types = self::GROUPS[ $group ] ?? array();
		if ( array() === $types ) {
			return array();
		}
		/**
		 * Resource types an extension's adapter module adds to a scope group (module contract 1.3).
		 *
		 * Only adds: Community's own types of the group always stay. A type no
		 * registered adapter has is ignored by the kernel.
		 *
		 * @param mixed  $added Added types, a list of strings, none by default.
		 * @param string $group Scope group: content, media, settings or files.
		 */
		$added = apply_filters( 'stagebridge_scope_group_types', array(), $group );
		foreach ( is_array( $added ) ? $added : array() as $type ) {
			if ( is_string( $type ) && 1 === preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $type ) ) {
				$types[] = $type;
			}
		}
		return array_values( array_unique( $types ) );
	}

	/**
	 * Resource types in the scope of a job.
	 *
	 * @param Job $job Sync job.
	 * @return list<string>
	 */
	private function types_in( Job $job ): array {
		$types = array();
		foreach ( (array) ( $job->scope['groups'] ?? array() ) as $group ) {
			$types = array_merge( $types, self::group_types( (string) $group ) );
		}
		return $types;
	}

	/**
	 * Context of a job for this request, limited to its scope, with a fresh file budget.
	 *
	 * @param Job             $job    Sync job.
	 * @param WorkBudget|null $budget Shared request budget, a fresh one when null.
	 */
	private function context( Job $job, ?WorkBudget $budget = null ): SyncContext {
		$types = $this->types_in( $job );
		$sites = $this->staging->sites( $job->pair_id );
		if ( JobStatus::RUNNING === $job->status && self::writes_on_live_only( $job ) ) {
			// A pull that began goes on without the folder (without_folder()).
			$sites = $this->staging->folder_there( $job->pair_id ) ? $sites : $sites->without_folder();
		} elseif ( in_array( $job->status, self::OPEN, true ) ) {
			// Asked again by every request that plans or writes: the folder can go to another site after the review.
			$this->staging->require_folder( $job->pair_id );
		}
		if ( self::STAGING_UPDATE === $job->job_type ) {
			// Staging did the update itself: there is no package, and the destination is staging's folder.
			return $sites->install_context( new \StageBridge\Files\IncomingSite( null, '', (string) ( $job->scope['package'] ?? '' ) ), $budget ?? RequestBudget::files( $this->clock ) )->only( $types );
		}
		if ( self::PACKAGE_INSTALL === $job->job_type ) {
			// Only planning and running read the package. An undo, or a look at a finished, failed or
			// cancelled install, needs the destination only: its source is empty, so the package may be gone.
			$open   = in_array( $job->status, self::OPEN, true );
			$handle = (string) ( $job->scope['handle'] ?? '' );
			$source = $open ? new \StageBridge\Files\IncomingSite( $this->incoming_store(), $handle ) : new \StageBridge\Files\IncomingSite( null, $handle, (string) ( $job->scope['package'] ?? '' ) );
			return $sites->install_context( $source, $budget ?? RequestBudget::files( $this->clock ) )->only( $types );
		}

		$context = $sites->context( $job->direction, $budget ?? RequestBudget::files( $this->clock ) )->only( $types );
		if ( JobStatus::PLANNING === $job->status ) {
			// Only planning compares with baselines: only it reads whether a restore set them aside.
			$marks   = $sites->restore_markers();
			$context = $context->with_restore( $this->restore_boundary( $job, $marks ) )->with_restore_marks( $marks );
			if ( 'background' === ( $job->scope['source'] ?? '' ) ) {
				// The background check never changes an identity a site already gives a resource (Planner::adopt()).
				$context = $context->without_identity_remaps();
			}
		}
		return $context;
	}

	/**
	 * The restores that set the pair's older baselines aside, or null (Daniel, 2026-11-17).
	 *
	 * Each site's restore marker is read with one query. A restore this pair has not seen
	 * before is new: every live job before this planning job is older than it, because a
	 * restore refuses to start while a push, pull or undo is open. Only the parts it restored
	 * are set aside (Daniel, 2026-11-30), so the pair row keeps a boundary per part, and
	 * several restores between checks combine their parts. A restore recorded without parts
	 * is read through its job, and counts as all parts only when that job cannot be found.
	 * The boundaries hold until a later restore moves them.
	 *
	 * @param Job                                     $job   Planning job.
	 * @param array<string, array<string,mixed>|null> $marks Each site's marker, read once by the caller.
	 * @return array{boundary: int, site: string, at: int, label: string, parts: array<string, int>, restores: list<array{site: string, at: int, label: string, parts: list<string>}>}|null
	 */
	private function restore_boundary( Job $job, array $marks ): ?array {
		$pair = $this->staging->pair( $job->pair_id );
		if ( null === $pair ) {
			return null;
		}
		$known   = (array) ( $pair->security_meta['restored'] ?? array() );
		$seen    = (array) ( $known['seen'] ?? array() );
		$changed = false;
		if ( isset( $known['boundary'] ) && ! isset( $known['parts'] ) ) {
			// Kept by a check before 2026-11-30: one boundary for every part, rewritten per part.
			$known   = $this->restore_parts_of_boundary( $known, $seen, $pair );
			$changed = true;
		}
		$fresh = array();
		foreach ( $marks as $site => $marker ) {
			if ( null === $marker || ( $seen[ $site ] ?? '' ) === (string) $marker['id'] ) {
				continue;
			}
			$restores = \StageBridge\Recovery\RestoreMarker::restores( $marker );
			$last     = array_search( (string) ( $seen[ $site ] ?? '' ), array_column( $restores, 'id' ), true );
			if ( false !== $last ) {
				// Only the restores since the one this pair saw last.
				$restores = array_slice( $restores, $last + 1 );
			} elseif ( count( $restores ) >= \StageBridge\Recovery\RestoreMarker::KEEP && ( '' !== (string) ( $seen[ $site ] ?? '' ) || null === $pair->baseline_at || $restores[0]['at'] >= (int) $pair->baseline_at ) ) {
				// More restores than the marker keeps since this pair looked: the parts of the ones it no longer
				// holds are unknown, so every part counts (review of rc.12).
				$restores[0]['parts'] = RestorePoints::PARTS;
				$restores[0]['at']    = max( $restores[0]['at'], null === $pair->baseline_at ? 0 : (int) $pair->baseline_at );
			}
			$seen[ $site ] = (string) $marker['id'];
			$changed       = true;
			foreach ( $restores as $restore ) {
				if ( null !== $pair->baseline_at && $restore['at'] < (int) $pair->baseline_at ) {
					// The pair's baselines were committed after that restore, for example a staging site made since.
					continue;
				}
				$parts = $restore['parts'] ?? \StageBridge\Recovery\RestoredParts::of_job( $this->jobs->find_by_operation( $restore['id'] ) ) ?? RestorePoints::PARTS;
				foreach ( $parts as $part ) {
					$known['parts'][ $part ] = max( (int) ( $known['parts'][ $part ] ?? 0 ), $job->id - 1 );
				}
				$known['boundary'] = max( (int) ( $known['boundary'] ?? 0 ), $job->id - 1 );
				$known['site']     = (string) $site;
				$known['at']       = $restore['at'];
				$known['label']    = $restore['label'];
				// Restores of one site from one backup read as one, with their parts combined.
				$key           = $site . "\n" . $restore['label'];
				$fresh[ $key ] = array(
					'site'  => (string) $site,
					'at'    => max( $restore['at'], (int) ( $fresh[ $key ]['at'] ?? 0 ) ),
					'label' => $restore['label'],
					'parts' => array_values( array_intersect( RestorePoints::PARTS, array_merge( $fresh[ $key ]['parts'] ?? array(), $parts ) ) ),
				);
			}
		}
		if ( array() !== $fresh ) {
			$known['restores'] = array_values( $fresh );
		}
		if ( $changed ) {
			$known['seen']                   = $seen;
			$pair->security_meta['restored'] = $known;
			$this->staging->save_pair( $pair );
		}
		if ( ! isset( $known['boundary'] ) ) {
			return null;
		}
		return array(
			'boundary' => (int) $known['boundary'],
			'site'     => (string) $known['site'],
			'at'       => (int) $known['at'],
			'label'    => (string) $known['label'],
			'parts'    => array_map( 'intval', (array) ( $known['parts'] ?? array() ) ),
			'restores' => array_values( (array) ( $known['restores'] ?? array() ) ),
		);
	}

	/**
	 * A boundary a check kept before 2026-11-30, rewritten per part.
	 *
	 * Such a boundary may cover several restores: each check kept the highest boundary and the
	 * latest restore's site, time and name. So it is rewritten as the parts of every full restore
	 * job of live up to the boundary since the pair was made (review of rc.12). Any such job whose
	 * parts cannot be read counts as every part, and so does a boundary for which no such job is
	 * found. The stored site names only the last restore that check saw: when the pair ever saw a
	 * restore of staging, whose jobs live cannot read, every part counts.
	 *
	 * @param array<string,mixed>       $known Stored restore state.
	 * @param array<string,mixed>       $seen  Last marker ID seen per site.
	 * @param \StageBridge\Staging\Pair $pair  Pair.
	 * @return array<string,mixed>
	 */
	private function restore_parts_of_boundary( array $known, array $seen, \StageBridge\Staging\Pair $pair ): array {
		$site     = (string) ( $known['site'] ?? '' );
		$boundary = (int) $known['boundary'];
		$parts    = null;
		if ( 'live' === $site && '' === (string) ( $seen['staging'] ?? '' ) ) {
			$after = $this->pair_made_by( $pair->id );
			$found = array();
			foreach ( $this->jobs->latest( array( RestorePoints::JOB_RESTORE ), array(), 0, 500 ) as $restore ) {
				if ( $restore->id > $boundary || $restore->id <= $after ) {
					continue;
				}
				$found = array_merge( $found, \StageBridge\Recovery\RestoredParts::of_job( $restore ) ?? RestorePoints::PARTS );
			}
			$parts = array() === $found ? null : array_values( array_intersect( RestorePoints::PARTS, $found ) );
		}
		$parts             = $parts ?? RestorePoints::PARTS;
		$known['parts']    = array_fill_keys( $parts, $boundary );
		$known['restores'] = array(
			array(
				'site'  => $site,
				'at'    => (int) ( $known['at'] ?? 0 ),
				'label' => (string) ( $known['label'] ?? '' ),
				'parts' => $parts,
			),
		);
		return $known;
	}

	/**
	 * ID of the job that made a pair's staging site, 0 when it is not found.
	 *
	 * @param int $pair_id Pair.
	 */
	private function pair_made_by( int $pair_id ): int {
		foreach ( $this->jobs->latest( array( \StageBridge\Staging\StagingService::JOB_PROVISION ), array(), 0, 100 ) as $provision ) {
			if ( (int) ( $provision->metrics['pair_id'] ?? 0 ) === $pair_id ) {
				return $provision->id;
			}
		}
		return 0;
	}

	/**
	 * Context, or null when the sites cannot be reached right now.
	 *
	 * @param Job $job Sync job.
	 */
	private function safe_context( Job $job ): ?SyncContext {
		try {
			return $this->context( $job );
		} catch ( \RuntimeException $e ) {
			return null;
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Mark a job failed for good and return its progress.
	 *
	 * @param Job    $job       Job.
	 * @param string $message   Translated message.
	 * @param string $technical Administrator details, kept apart from the message.
	 * @return array{job: Job, processed: int, busy: bool}
	 */
	private function stop( Job $job, string $message, string $technical = '' ): array {
		if ( '' !== $technical ) {
			$job->metrics['detail_admin'] = FailureDetails::clean( $technical );
		}
		if ( ! self::seal_before_failing( $this->binding, $job, $message ) ) {
			$this->jobs->save( $job );
			return array(
				'job'       => $job,
				'processed' => 0,
				'busy'      => false,
			);
		}
		$job->status      = JobStatus::FAILED;
		$job->phase       = 'done';
		$job->error       = $message;
		$job->finished_at = (int) $this->clock->now();

		$job->metrics['error_user_facing'] = true;
		$this->jobs->save( $job );
		$this->release_package( $job );
		return array(
			'job'       => $job,
			'processed' => 0,
			'busy'      => false,
		);
	}

	/**
	 * Seal the bound checkpoint of a job that is about to fail, so committed
	 * items keep their undo. False when sealing needs another request: the job
	 * then stays running in a bounded sealing phase and fails once it is sealed.
	 *
	 * @param CheckpointBinding|null $binding Binding of this request.
	 * @param Job                    $job     Job about to fail.
	 * @param string                 $message Failure message, kept for the final save.
	 */
	public static function seal_before_failing( ?CheckpointBinding $binding, Job $job, string $message ): bool {
		if ( null === $binding || $binding->owner()->job_id !== $job->id || CheckpointOwner::STATUS_OPEN !== $binding->owner()->status ) {
			return true;
		}
		try {
			if ( $binding->seal() ) {
				return true;
			}
		} catch ( \RuntimeException $e ) {
			// A damaged capture stays private; the job still fails, its committed items stay.
			return true;
		}
		$job->status                     = JobStatus::RUNNING;
		$job->phase                      = self::PHASE_SEAL_THEN_FAIL;
		$job->metrics['stopped_message'] = $message;
		return false;
	}

	/**
	 * A sync job, or throw.
	 *
	 * @param int $job_id Job ID.
	 * @throws Refusal When there is no sync job with that ID.
	 */
	private function sync_job( int $job_id ): Job {
		$job = $this->job( $job_id );
		if ( null === $job ) {
			global $wpdb;
			Answer::sure( $wpdb );
			throw new Refusal( __( 'This push or pull does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $job;
	}

	/**
	 * Whether a pair can push and pull from here.
	 *
	 * @param Pair $pair Pair.
	 */
	private static function deployable( Pair $pair ): bool {
		return $pair->same_host && Pair::ROLE_LIVE === $pair->role && Pair::STATUS_ACTIVE === $pair->status;
	}

	/**
	 * Whether an item is a converged Elementor kit: both portable kits match, and only the
	 * baseline settles its legacy identity fingerprints. Never shown in the review.
	 *
	 * @param JobItem $item Item.
	 */
	private static function hidden_converged_kit( JobItem $item ): bool {
		return KitAdapter::TYPE === $item->type && Action::ADOPT === $item->action && Reason::CONVERGED === $item->plan_string( 'reason' );
	}

	/**
	 * What Home counts a row of a review as, when the list ends before it: what HomeScreen::now() makes of a listed row.
	 *
	 * @param JobItem $item  Item.
	 * @param string  $group Its review_group().
	 * @return string Key of HomeScreen::now(), or empty for a row it does not count.
	 */
	private static function counted_as( JobItem $item, string $group ): string {
		if ( 'conflicts' === $group ) {
			return in_array( (string) $item->plan_string( 'resolution' ), array( Resolution::KEEP_SOURCE, Resolution::CONFIRM_DELETION ), true ) ? 'ready' : 'choices';
		}
		if ( ! in_array( $group, array( 'additions', 'modifications', 'merges', 'deletions' ), true ) ) {
			return '';
		}
		if ( empty( $item->plan['deferred'] ) ) {
			return 'ready';
		}
		if ( ! empty( $item->plan['switch_off'] ) ) {
			return 'switches';
		}
		if ( ! empty( $item->plan['self_changed'] ) ) {
			return '';
		}
		return 'deletions' === $group ? 'removals' : 'left';
	}

	/**
	 * Review group of an item.
	 *
	 * @param JobItem $item Item.
	 */
	private static function review_group( JobItem $item ): string {
		if ( isset( $item->plan['blocked'] ) || ! empty( $item->plan['held_with_parent'] ) ) {
			return 'blocked';
		}
		if ( '' !== $item->conflict_type ) {
			return 'conflicts';
		}
		if ( BringBack::is( $item ) || isset( $item->plan[ BringBack::BLOCKED ] ) ) {
			// Deleted on the destination, unchanged on the source: its own row, to bring back (Daniel, 2026-12-06).
			return 'bring_back';
		}
		// A change left out for later stays in the group it was planned for.
		$action = ! empty( $item->plan['deferred'] ) ? (string) $item->plan_string( 'planned_action' ) : $item->action;
		switch ( $action ) {
			case Action::CREATE:
				return 'additions';
			case Action::UPDATE:
				return 'modifications';
			case Action::MERGE:
				return 'merges';
			case Action::DELETE:
				return 'deletions';
		}
		if ( ItemStatus::FAILED === $item->status ) {
			// An item that only moves the baseline and failed is still a failure a person must see.
			return 'modifications';
		}
		return Reason::DESTINATION_ONLY === $item->plan_string( 'reason' ) ? 'destination_only' : 'unchanged';
	}

	/**
	 * Why an item failed, in words for a person. The stored text may hold server paths, so it is never shown.
	 *
	 * @param string $code Error code of the item.
	 */
	public static function failure_note( string $code ): string {
		switch ( $code ) {
			case '':
				return '';
			case 'verification_failed':
				return __( 'Failed: it was written but did not read back the same, for example because a plugin changed it while it was saved. Copy it again: the copy already there is finished then, never made twice. If it fails again, open it there and check it.', 'stagebridge' );
			case 'absence_verification_failed':
				return __( 'Failed: it was still there after it was removed.', 'stagebridge' );
			case 'recovery_capture_failed':
				return __( 'Failed: StageBridge could not keep a copy of the current version first, so it was left as it is.', 'stagebridge' );
			case 'apply_failed':
				return __( 'Failed: it could not be saved.', 'stagebridge' );
			case 'remove_failed':
				return __( 'Failed: it could not be removed.', 'stagebridge' );
			default:
				return __( 'Failed: something unexpected stopped it.', 'stagebridge' );
		}
	}

	/**
	 * What the screens show about an item.
	 *
	 * @param JobItem               $item  Item.
	 * @param array<string, string> $tiers Compatibility tier per plugin resource type.
	 * @return array<string, mixed>
	 */
	private static function describe( JobItem $item, array $tiers = array() ): array {
		return array(
			'uuid'               => $item->uuid,
			'type'               => $item->type,
			'action'             => $item->action,
			'status'             => $item->status,
			'reason'             => (string) $item->plan_string( 'reason' ),
			'key'                => self::item_key( $item ),
			// Which site the key is local to: the source's for a change, the destination's for a removal.
			'key_side'           => null !== $item->plan_string( 'source_key' ) ? 'source' : 'destination',
			'label'              => $item->plan_string( 'label' ) ?? self::item_key( $item ),
			'conflict_type'      => $item->conflict_type,
			'fields'             => array_values( array_map( 'strval', (array) ( $item->conflict_data['fields'] ?? array() ) ) ),
			'package'            => self::package( $item ),
			// Held because the theme or plugin it needs is held (PackageChanges::held_with()): that one's name.
			'held_by'            => isset( $item->conflict_data['held_by'] ) ? (string) ( $item->conflict_data['held_by_name'] ?? $item->conflict_data['held_by'] ) : '',
			'resolution'         => (string) $item->plan_string( 'resolution' ),
			// The destination already held it as reviewed and StageBridge wrote nothing: never counted as a change (CheckpointEntry::of()).
			'already_same'       => ! empty( $item->result[ CheckpointEntry::ALREADY_SAME ] ) && ! is_string( $item->result['recovery_ref'] ?? null ),
			'error'              => $item->error,
			// The failure in words for people, whatever the stored text says.
			'failure'            => 'failed' === $item->status || '' !== $item->error ? self::failure_note( '' !== $item->error ? $item->error : 'unexpected_error' ) : '',
			// Why a failed item failed, only when written for people (UserFacingFailure), as plain text: render it escaped.
			'error_message'      => '' !== $item->error && ! empty( $item->result['user_facing'] ) && isset( $item->result['error_message'] ) && is_string( $item->result['error_message'] ) ? $item->result['error_message'] : '',
			'tier'               => $tiers[ $item->type ] ?? '',
			'blocked'            => isset( $item->plan['blocked'] ) && is_string( $item->plan['blocked'] ) ? $item->plan['blocked'] : '',
			'blocked_only'       => ! empty( $item->plan['blocked_only'] ),
			'held_with_owner'    => ! empty( $item->plan['held_with_owner'] ),
			// Held with the menu it belongs to (ParentFollowers): decide, left out or missing, worded by the screen.
			'parent_held'        => ! empty( $item->plan['held_with_parent'] ),
			'parent_state'       => (string) ( $item->plan_string( 'parent_state' ) ?? '' ),
			// A parent conflict: how many changed children go with it, and the destination's own resource with the same name.
			'children'           => (int) ( $item->conflict_data['children'] ?? 0 ),
			'twin'               => (string) ( $item->plan_string( 'twin' ) ?? '' ),
			// Comments visitors left on it on live, which its removal would take with it (HoldsVisitorComments).
			'visitor_comments'   => (int) ( $item->plan['visitor_comments'] ?? 0 ),
			'twin_removed'       => ! empty( $item->plan['twin_removed'] ),
			// Pages below a removed one that only the destination has and that stay (name_left_below()), as names.
			'left_below'         => (string) ( $item->plan_string( 'left_below' ) ?? '' ),
			// Left out because the page, post or product it belongs to is not being removed (OwnerFollowers).
			'owner_held'         => ! empty( $item->plan['deferred_with_owner'] ),
			// The page, post or product an overlay removal goes with (Planner::follow_owners()): one item with it.
			'follows_owner'      => (string) ( $item->plan_string( 'follows_owner' ) ?? '' ),
			'warnings'           => array_values(
				array_merge(
					Reason::LINK_WAITS === $item->plan_string( 'reason' ) ? array( __( 'Both sites have it. Something there was copied before it and still waits for the link to it. Only that link is filled in, this one stays as it is.', 'stagebridge' ) ) : array(),
					array_map( 'strval', (array) ( $item->plan['warnings'] ?? array() ) )
				)
			),
			'deferred'           => ! empty( $item->plan['deferred'] ),
			// Deleted on the destination: offered to bring back (BringBack), or why it cannot be.
			'bring_back'         => BringBack::is( $item ),
			// It comes back on live under a new number, open to visitors (gets_new_number()).
			'new_number'         => ! empty( $item->plan['new_number'] ),
			'bring_back_blocked' => (string) ( $item->plan_string( BringBack::BLOCKED ) ?? '' ),
			// Why the destination would refuse to bring it back (BringBack::REFUSED), in words for the row.
			'refusal'            => (string) ( $item->plan_string( 'refusal' ) ?? '' ),
			// A translation's relinking that goes with another member's removal or bring back (GroupFollowers).
			'follows_removal'    => isset( $item->plan[ GroupFollowers::FOLLOWS ] ),
			'removal_held'       => ! empty( $item->plan[ GroupFollowers::HELD ] ),
			'with_offer'         => isset( $item->plan[ GroupFollowers::WITH_OFFER ] ),
			// Translations of an offer a person linked elsewhere: they stay with their current translation.
			'keeps_links'        => array(),
			// A removal from live, unticked until a person ticks it (defer_removals()).
			'removal'            => ! empty( $item->plan['removal'] ),
			// A plugin switch off on live, unticked until a person ticks it (defer_removals()).
			'switch_off'         => ! empty( $item->plan['switch_off'] ),
			// Why a removal starts unticked when a full restore caused it (RestoreRemovals), in words for the row.
			'restore_note'       => RestoreRemovals::note( $item->plan['restore_removed'] ?? null, empty( $item->plan['deferred'] ) ),
			'available_fields'   => array_values( array_map( 'strval', (array) ( $item->plan['available_fields'] ?? array() ) ) ),
			'selected_fields'    => array_values( array_map( 'strval', (array) ( $item->plan['selected_fields'] ?? array() ) ) ),
			'subtype'            => isset( $item->plan['subtype'] ) && is_string( $item->plan['subtype'] ) ? $item->plan['subtype'] : '',
			// The source adapter's ReviewLabels, recorded on the item when planning finished.
			'type_label'         => isset( $item->plan['type_label'] ) && is_string( $item->plan['type_label'] ) ? $item->plan['type_label'] : '',
			'field_labels'       => array_map( 'strval', (array) ( $item->plan['field_labels'] ?? array() ) ),
			'legend'             => isset( $item->plan['legend'] ) && is_string( $item->plan['legend'] ) ? $item->plan['legend'] : '',
			// Folders of its files that staging closes to visitors and live does not (mark_closed_folders()).
			'closed'             => null === $item->plan_string( 'closed' ) ? array() : array( PortableName::shown( (string) $item->plan_string( 'closed' ) ) ),
			// Files of an image this row carries (group_media_files()), 0 when it is not an image row.
			'media_files'        => (int) ( $item->plan['media_files'] ?? 0 ),
			// A product's SKU, read only when its row shares a name with another (tell_apart()).
			'sku'                => (string) ( $item->plan_string( 'sku' ) ?? '' ),
		);
	}

	/**
	 * Name of a plugin or theme: the one in its header, or its folder in words.
	 *
	 * @param string               $package  Package path.
	 * @param array<string, mixed> $manifest Its manifest entry, empty when none was recorded.
	 */
	private static function package_name( string $package, array $manifest ): string {
		$name = (string) ( $manifest['name'] ?? '' );
		if ( '' !== $name ) {
			return $name;
		}
		return Packages::MU_PLUGINS === Packages::kind( $package ) ? __( 'Must use plugins', 'stagebridge' ) : ucwords( str_replace( array( '-', '_' ), ' ', (string) preg_replace( '/\.php$/i', '', basename( $package ) ) ) );
	}

	/**
	 * One review entry for all the changed files of a plugin, theme or the must use plugins.
	 *
	 * @param array<string, mixed>  $bundle   Files of one package in one review group, see review().
	 * @param array<string, mixed>  $manifest Package manifest recorded when planning finished, or empty.
	 * @param array<string, string> $settings Saved labels of all listed settings, including standalone secrets.
	 * @return array<string, mixed>
	 */
	private static function bundle( array $bundle, array $manifest, array $settings = array() ): array {
		$package = (string) $bundle['package'];
		$kind    = Packages::kind( $package );
		$name    = self::package_name( $package, $manifest );
		$from    = (string) ( $manifest['destination_version'] ?? '' );
		$to      = (string) ( $manifest['source_version'] ?? '' );
		$chosen  = array_keys( (array) $bundle['chosen'] );

		$entry = array_merge( (array) $bundle['item'], (array) ( $bundle['failed'] ?? array() ) );
		if ( 'conflicts' !== $bundle['group'] ) {
			// A conflict keeps the UUID of one of its files: deciding it decides the whole package.
			$entry['uuid'] = 'package-' . substr( hash( 'sha256', $package ), 0, 16 );
		}
		$entry['type']         = 'package';
		$entry['key']          = $package;
		$entry['label']        = $name;
		$entry['kind']         = $kind;
		$entry['from']         = $from;
		$entry['to']           = $to;
		$entry['files']        = (int) $bundle['files'];
		$entry['settings']     = (int) ( $bundle['settings'] ?? 0 );
		$entry['switch']       = (string) ( $bundle['switch'] ?? '' );
		$entry['deferred']     = (int) $bundle['later'] > 0 && (int) ( $bundle['items'] ?? $bundle['files'] ) === (int) $bundle['later'];
		$entry['restore_note'] = RestoreRemovals::note( '' === $bundle['restore'] ? null : $bundle['restore'], ! $entry['deferred'] );
		$entry['resolution']   = 1 === count( $chosen ) ? (string) $chosen[0] : '';
		$entry['fields']       = array();
		$removing              = array_values( array_unique( array_map( 'strval', (array) ( $bundle['removing'] ?? array() ) ) ) );
		sort( $removing, SORT_STRING );
		$entry['removing']     = $removing;
		$options               = array_map( 'strval', (array) ( $bundle['options'] ?? array() ) );
		$entry['field_labels'] = array() === $options ? array() : array_intersect_key( \StageBridge\Admin\RowLabels::settings( array() === $settings ? $options : array_keys( $settings ), $name, $package, $settings, true ), array_flip( $options ) );
		return $entry;
	}

	/**
	 * Review group of a bundled package: new, removed or changed as a whole.
	 *
	 * @param array<string, bool>  $actions Review groups its files fell in, empty when no file changed.
	 * @param array<string, mixed> $entry   Bundled entry.
	 */
	private static function bundle_group( array $actions, array $entry ): string {
		if ( array() === $actions ) {
			// Only its settings or whether it is switched on change.
			return 'modifications';
		}
		if ( array( 'additions' ) === array_keys( $actions ) ) {
			return 'additions';
		}
		if ( array( 'deletions' ) === array_keys( $actions ) && '' === (string) $entry['to'] ) {
			return 'deletions';
		}
		return 'modifications';
	}

	/**
	 * Plugins and themes whose own changes are ignored in a check, with the files hidden.
	 *
	 * @param Job $job Job.
	 * @return list<array{key: string, name: string, files: int}>
	 */
	private static function ignored_list( Job $job ): array {
		$names = array();
		foreach ( (array) ( $job->metrics['packages'] ?? array() ) as $manifest ) {
			if ( is_array( $manifest ) && isset( $manifest['package'] ) ) {
				$names[ (string) $manifest['package'] ] = (string) ( $manifest['name'] ?? '' );
			}
		}
		$out = array();
		foreach ( (array) ( $job->metrics['self_ignored'] ?? array() ) as $package => $files ) {
			$name  = '' !== ( $names[ (string) $package ] ?? '' ) ? $names[ (string) $package ] : ucwords( str_replace( array( '-', '_' ), ' ', (string) preg_replace( '/\.php$/i', '', basename( (string) $package ) ) ) );
			$out[] = array(
				'key'   => (string) $package,
				'name'  => $name,
				'files' => (int) $files,
			);
		}
		return $out;
	}

	/**
	 * The mark of a file change a person may ignore: its two fingerprints.
	 *
	 * @param JobItem $item File item.
	 */
	private static function self_mark( JobItem $item ): string {
		return IgnoredSelfChanges::mark( (string) $item->plan_string( 'source_fingerprint' ), (string) $item->plan_string( 'destination_fingerprint' ) );
	}

	/**
	 * Key of the item on the side that has it.
	 *
	 * @param JobItem $item Item.
	 */
	private static function item_key( JobItem $item ): string {
		return (string) ( $item->plan_string( 'source_key' ) ?? $item->plan_string( 'destination_key' ) ?? '' );
	}

	/**
	 * Both sites' file exclusions and long path indexes of a pair, built once per request.
	 *
	 * @var array<int, list<array{site: FileSite, files: SiteFiles|null}>>
	 */
	private $exclusion_sides = array();

	/**
	 * The file sites of a pair, as the file engine syncs them (FileSite::for_file_sync(), which adds the must use plugins).
	 *
	 * @param int $pair_id Live pair.
	 * @return list<array{site: FileSite, files: SiteFiles|null}>
	 */
	private function exclusion_sides( int $pair_id ): array {
		if ( ! isset( $this->exclusion_sides[ $pair_id ] ) ) {
			$sides = array();
			// A review read outside WordPress (a unit test) has no site to read the exclusions from: nothing is left out.
			if ( function_exists( 'get_current_blog_id' ) ) {
				try {
					$sides[] = array(
						'site'  => FileSite::for_current_site( true )->for_file_sync(),
						'files' => null,
					);
					$sides[] = array(
						'site'  => $this->staging->sites( $pair_id )->staging_files()->for_file_sync(),
						'files' => null,
					);
				} catch ( \RuntimeException | \InvalidArgumentException $e ) {
					// A site that cannot be opened here (no pair row) leaves out nothing.
					unset( $e );
				}
			}
			$this->exclusion_sides[ $pair_id ] = $sides;
		}
		return $this->exclusion_sides[ $pair_id ];
	}

	/**
	 * Whether an item is a file the exclusions leave out, which a check made before the exclusion existed still holds.
	 *
	 * Decided as the executor does (Executor::excluded()): either key, resolved through either site's own long path
	 * index (FileAdapter::path_of()), on that site's own exclusions.
	 *
	 * @param JobItem $item    Item.
	 * @param int     $pair_id Live pair of the job.
	 */
	private function excluded_file( JobItem $item, int $pair_id ): bool {
		if ( FileAdapter::TYPE !== $item->type ) {
			return false;
		}
		$keys = array_filter( array( $item->plan_string( 'destination_key' ), $item->plan_string( 'source_key' ) ), 'is_string' );
		if ( null === $this->excluded_known ) {
			return $this->excluded_keys( $keys, $pair_id );
		}
		$known = $pair_id . ':' . implode( "\0", array_unique( $keys ) );
		if ( ! isset( $this->excluded_known[ $known ] ) ) {
			$this->excluded_known[ $known ] = $this->excluded_keys( $keys, $pair_id );
		}
		return $this->excluded_known[ $known ];
	}

	/**
	 * Answers of excluded_file() while change_selection() counts the rows twice, else null.
	 *
	 * @var array<string, bool>|null
	 */
	private $excluded_known = null;

	/**
	 * Whether the exclusions leave out a file with any of these keys, on either site.
	 *
	 * @param array<int, string> $keys    Portable keys.
	 * @param int                $pair_id Live pair of the job.
	 */
	private function excluded_keys( array $keys, int $pair_id ): bool {
		foreach ( $this->exclusion_sides( $pair_id ) as $i => $side ) {
			foreach ( array_unique( $keys ) as $key ) {
				if ( '' === $key ) {
					continue;
				}
				$path = $key;
				if ( '#' === $key[0] ) {
					if ( null === $side['files'] ) {
						$this->exclusion_sides[ $pair_id ][ $i ]['files'] = new SiteFiles( $side['site'], new WorkBudget( new SystemClock() ), ( new TransferPolicy() )->chunk_bytes() );
						$side['files']                                    = $this->exclusion_sides[ $pair_id ][ $i ]['files'];
					}
					$path = $side['files']->long_path( substr( $key, 1 ) );
					if ( null === $path ) {
						continue;
					}
				}
				if ( null !== $side['site']->exclusions()->reason( $path, false ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a runnable item writes or removes something on the destination.
	 *
	 * An adopted or tombstoned item, or one that only moves the baseline,
	 * writes nothing, so its package is not listed as changing.
	 *
	 * @param JobItem $item Runnable item.
	 */
	private static function changes_something( JobItem $item ): bool {
		return empty( $item->plan['baseline_only'] ) && in_array( $item->action, array( Action::CREATE, Action::UPDATE, Action::MERGE, Action::DELETE ), true );
	}

	/**
	 * Plugin, theme or must use plugins an item belongs to, or an empty string.
	 *
	 * Its files, its settings and whether it is switched on all belong to it,
	 * so the review shows them as one row.
	 *
	 * @param JobItem $item Item.
	 */
	private static function package( JobItem $item ): string {
		if ( isset( $item->conflict_data['group'] ) && is_string( $item->conflict_data['group'] ) ) {
			return $item->conflict_data['group'];
		}
		$key = self::item_key( $item );
		if ( '' === $key ) {
			return '';
		}
		switch ( $item->type ) {
			case FileAdapter::TYPE:
				return '#' !== $key[0] ? Packages::of( $key ) : '';
			case PluginStateAdapter::TYPE:
				return PluginStateAdapter::valid( $key ) ? PluginStateAdapter::package( $key ) : '';
			case ThemeStateAdapter::TYPE:
			case PluginSettingAdapter::TYPE:
				// Set when planning finished. A setting that looks secret has none, so it is ticked on its own.
				return (string) $item->plan_string( 'package' );
		}
		return '';
	}

	/**
	 * Names a plugin's adapter gives, read in one run on its site, the posts they come from loaded together.
	 *
	 * @param PluginAdapter $adapter Adapter.
	 * @param string[]      $keys    Local keys.
	 * @return array<string, string> Names by local key. One that could not be read is missing.
	 */
	private static function plugin_names( PluginAdapter $adapter, array $keys ): array {
		$loaded = false;
		$name   = static function ( ResourceAdapter $reader, string $key ) use ( &$loaded, $keys ): ?string {
			if ( ! $reader instanceof PluginAdapter ) {
				return null;
			}
			try {
				if ( ! $loaded ) {
					$loaded = true;
					if ( $reader instanceof KeyedByRowId && \StageBridge\Kernel\IdSpaces::POSTS === $reader->id_space() ) {
						// Only rows that were read are kept, so a failed read is asked again for each post.
						_prime_post_caches( \StageBridge\WordPress\PostCaches::within( \StageBridge\WordPress\PostCaches::text_bytes( array_map( 'intval', $keys ) ), self::NAMED_BYTES ), false, false );
					}
				}
				return $reader->label( $key );
			} catch ( \Exception $e ) {
				return null;
			}
		};
		if ( $adapter instanceof \StageBridge\Staging\ScopedAdapter ) {
			return array_filter( $adapter->read_together( $keys, $name ), 'is_string' );
		}
		$names = array();
		foreach ( $keys as $key ) {
			$names[ $key ] = $name( $adapter, $key );
		}
		return array_filter( $names, 'is_string' );
	}

	/**
	 * Human readable name of an item, read from the side that holds it.
	 *
	 * @param JobItem                   $item    Item.
	 * @param SyncContext               $context Context.
	 * @param array<string, mixed>|null $named   The fields of NAMED_BY it has, null to read it here.
	 */
	private static function label( JobItem $item, SyncContext $context, ?array $named = null ): string {
		$key = self::item_key( $item );
		if ( FileAdapter::TYPE === $item->type && '' !== $key && '#' !== $key[0] ) {
			// A media file is shown by its name; its folder is only the upload month.
			return PortableName::shown( 0 === strpos( $key, 'uploads/' ) ? PortableName::last( $key ) : $key );
		}
		if ( 'option' === $item->type ) {
			return \StageBridge\Admin\RowLabels::option( $key );
		}

		$source_key = $item->plan_string( 'source_key' );
		if ( null !== $source_key && Action::DELETE !== $item->action ) {
			$side      = $context->source();
			$local_key = $source_key;
		} else {
			$side      = $context->destination();
			$local_key = (string) self::destination_key( $item, $context );
		}
		$adapter = $side->adapter( $item->type );

		if ( PluginSettingAdapter::TYPE === $item->type ) {
			$package = (string) ( $item->plan_string( 'label_package' ) ?? $item->plan_string( 'package' ) );
			if ( '' === $package ) {
				// Staging wraps its adapter. The live adapter shares the ownership ledger.
				foreach ( array( $context->source(), $context->destination() ) as $side ) {
					$settings = $side->adapters()->get( PluginSettingAdapter::TYPE );
					if ( $settings instanceof PluginSettingAdapter ) {
						$package = $settings->owner( $key );
						break;
					}
				}
			}
			foreach ( array( $context->source(), $context->destination() ) as $side ) {
				$files = $side->adapters()->get( FileAdapter::TYPE );
				if ( $files instanceof ReadsPackages && '' !== $package ) {
					// Only the name is needed: read from the header once per request, never from a file list.
					$cache = spl_object_id( $files ) . "\n" . $package;
					if ( ! isset( self::$header_names[ $cache ] ) ) {
						self::$header_names[ $cache ] = array( $files, $files->package_header( $package )['name'] );
					}
					$name = self::$header_names[ $cache ][1];
					if ( '' !== $name ) {
						return \StageBridge\Admin\RowLabels::setting( $key, $name, $package, (string) $item->plan_string( 'label' ), ! empty( $item->plan['setting_label_plain'] ) );
					}
				}
			}
			return \StageBridge\Admin\RowLabels::setting( $key, '', $package, (string) $item->plan_string( 'label' ), ! empty( $item->plan['setting_label_plain'] ) );
		}

		if ( $adapter instanceof PluginAdapter ) {
			return isset( $named[ self::PLUGIN_NAME ] ) ? (string) $named[ self::PLUGIN_NAME ] : $adapter->label( $local_key );
		}
		try {
			$payload = $named ?? $adapter->export( $local_key );
		} catch ( \Exception $e ) {
			return $key;
		}
		if ( isset( $payload['post_type'] ) && is_string( $payload['post_type'] ) ) {
			// Kept so the review can say Page, Post or Product instead of a general word.
			$item->plan['subtype'] = $payload['post_type'];
		}
		foreach ( array( 'title', 'name', 'path' ) as $field ) {
			if ( isset( $payload[ $field ] ) && is_string( $payload[ $field ] ) && '' !== $payload[ $field ] ) {
				return 'path' === $field ? PortableName::shown( $payload[ $field ] ) : $payload[ $field ];
			}
		}
		if ( References::TYPE_MENU_ITEM === $item->type ) {
			$linked = self::menu_link_label( $payload, $side );
			if ( '' !== $linked ) {
				return $linked;
			}
		}
		return isset( $payload['title'] ) ? __( '(no title)', 'stagebridge' ) : $key;
	}

	/**
	 * What a menu link without its own title shows: the title of the page,
	 * post or category it links to, or its address.
	 *
	 * WordPress shows the linked item's title when the link has none, so the
	 * review and History use it too.
	 *
	 * @param array<string, mixed>     $payload Menu item payload.
	 * @param \StageBridge\Kernel\Site $side    Site holding the menu item.
	 */
	private static function menu_link_label( array $payload, \StageBridge\Kernel\Site $side ): string {
		$linked = $payload['object_ref'] ?? null;
		$types  = array(
			'post_type' => References::TYPE_POST,
			'taxonomy'  => References::TYPE_TERM,
		);
		$kind   = (string) ( $payload['item_type'] ?? '' );
		if ( is_string( $linked ) && '' !== $linked && isset( $types[ $kind ] ) ) {
			$local = $side->identities()->local_key_for( $linked );
			if ( null !== $local ) {
				try {
					$target = $side->adapter( $types[ $kind ] )->export( $local );
				} catch ( \Exception $e ) {
					$target = array();
				}
				foreach ( array( 'title', 'name' ) as $field ) {
					if ( isset( $target[ $field ] ) && is_string( $target[ $field ] ) && '' !== $target[ $field ] ) {
						return $target[ $field ];
					}
				}
			}
		}
		$url = (string) ( $payload['url'] ?? '' );
		if ( '' === $url ) {
			return '';
		}
		// A link inside the site shows its path, which reads the same on both sites.
		$path = str_replace( array( UrlTokens::HOME, UrlTokens::SITEURL, untrailingslashit( home_url() ) ), '', $url );
		return '' === $path ? '/' : $path;
	}

	/**
	 * Destination local key of an item.
	 *
	 * @param JobItem     $item    Item.
	 * @param SyncContext $context Context.
	 */
	private static function destination_key( JobItem $item, SyncContext $context ): ?string {
		return $item->plan_string( 'destination_key' ) ?? $context->destination()->identities()->local_key_for( $item->uuid );
	}

	/**
	 * Current values of some fields of a resource, as a person reads them.
	 *
	 * @param ResourceAdapter               $adapter   Adapter of one side.
	 * @param string|null                   $local_key Local key there, null when absent.
	 * @param string[]                      $fields    Fields to show, every field when empty.
	 * @param \StageBridge\Kernel\Site|null $side      That side, to name what identifiers point to.
	 * @return array{shown: array<string, string>, raw: array<string, string>}|null Null when the resource is absent.
	 */
	private static function values( ResourceAdapter $adapter, ?string $local_key, array $fields, ?\StageBridge\Kernel\Site $side = null ): ?array {
		if ( null === $local_key || null === $adapter->fingerprint( $local_key ) ) {
			return null;
		}
		try {
			$payload = $adapter->export( $local_key );
		} catch ( \Exception $e ) {
			return null;
		}

		$values = array(
			'shown' => array(),
			'raw'   => array(),
		);
		foreach ( array() === $fields ? array_keys( $payload ) : $fields as $field ) {
			$value                              = $payload[ $field ] ?? null;
			$values['shown'][ (string) $field ] = self::value_text( self::readable( $value, (string) $field, $side ) );
			$values['raw'][ (string) $field ]   = self::value_text( $value );
		}
		return $values;
	}

	/**
	 * A value as short text: strings as they are, anything else as JSON.
	 *
	 * @param mixed $value Value.
	 */
	private static function value_text( $value ): string {
		$text = is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( mb_strlen( $text ) > self::VALUE_LIMIT ) {
			$text = mb_substr( $text, 0, self::VALUE_LIMIT ) . "\u{2026}";
		}
		return $text;
	}

	/**
	 * What a person calls a field of an item: the adapter's own label, or its key in words.
	 *
	 * @param JobItem $item  Item.
	 * @param string  $field Payload field.
	 */
	private static function field_label( JobItem $item, string $field ): string {
		$labels = (array) ( $item->plan['field_labels'] ?? array() );
		if ( isset( $labels[ $field ] ) && is_string( $labels[ $field ] ) && '' !== $labels[ $field ] ) {
			return $labels[ $field ];
		}
		$words = trim( str_replace( array( '_', '-' ), ' ', $field ) );
		return '' === $words ? $field : ucfirst( $words );
	}

	/**
	 * A conflict value as a person reads it.
	 *
	 * A time stored as seconds becomes a date, a StageBridge identifier becomes
	 * the name of what it points to on that site, and a list becomes a line of
	 * names. Anything else is returned as it is.
	 *
	 * @param mixed                         $value Payload value.
	 * @param string                        $field Payload field.
	 * @param \StageBridge\Kernel\Site|null $side  Site holding the value.
	 * @return mixed
	 */
	private static function readable( $value, string $field, ?\StageBridge\Kernel\Site $side ) {
		if ( ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[0-9]{9,11}$/D', $value ) ) ) && 1 === preg_match( '/(?:^|_)(?:date|time|created|modified)(?:_gmt)?$|_at$/D', $field ) ) {
			return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $value );
		}
		if ( is_string( $value ) && Uuid::is_valid( $value ) ) {
			return null === $side ? $value : self::named( $value, $side );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$lines = array();
		$plain = true;
		foreach ( $value as $key => $part ) {
			$part = self::readable( $part, is_string( $key ) ? $key : $field, $side );
			if ( is_array( $part ) || is_object( $part ) ) {
				$plain = false;
				break;
			}
			$text    = is_bool( $part ) ? ( $part ? __( 'Yes', 'stagebridge' ) : __( 'No', 'stagebridge' ) ) : (string) $part;
			$lines[] = is_string( $key ) ? ucfirst( str_replace( '_', ' ', $key ) ) . ': ' . $text : $text;
		}
		if ( ! $plain ) {
			return $value;
		}
		$keyed = array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 );
		return implode( $keyed ? "\n" : ', ', $lines );
	}

	/**
	 * The name of what a StageBridge identifier points to on a site, or the identifier.
	 *
	 * @param string                   $uuid Resource UUID.
	 * @param \StageBridge\Kernel\Site $side Site.
	 */
	private static function named( string $uuid, \StageBridge\Kernel\Site $side ): string {
		$memo = spl_object_id( $side ) . "\n" . $uuid;
		if ( isset( self::$names[ $memo ] ) ) {
			return self::$names[ $memo ];
		}
		$name       = $uuid;
		$identities = $side->identities();
		// Only the adapter of the type recorded with the identity is asked: a bare
		// local key would name post 12 after term 12.
		$type  = $identities instanceof \StageBridge\Kernel\Storage\WpdbResourceTable ? $identities->type_for( $uuid ) : null;
		$local = null === $type ? null : $identities->local_key_for( $uuid );
		$found = null === $type ? null : $side->adapters()->get( $type );
		if ( null !== $local && null !== $found ) {
			try {
				$payload = $found->export( $local );
			} catch ( \Exception $e ) {
				$payload = array();
			}
			foreach ( array( 'title', 'name' ) as $field ) {
				if ( isset( $payload[ $field ] ) && is_string( $payload[ $field ] ) && '' !== $payload[ $field ] ) {
					$name = $payload[ $field ];
					break;
				}
			}
		}
		self::$names[ $memo ] = $name;
		return $name;
	}
}
