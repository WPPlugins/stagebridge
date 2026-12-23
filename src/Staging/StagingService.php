<?php
/**
 * Same host staging service.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Installer;
use StageBridge\Database\Schema;
use StageBridge\Deploy\Refusal;
use StageBridge\Deploy\DeploymentService;
use StageBridge\Files\FilesystemUnavailable;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Files\WpFilesystem;
use StageBridge\Files\UnsafePath;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\IncompleteWork;
use StageBridge\Kernel\Jobs\Budget;
use StageBridge\Kernel\Jobs\FailureDetails;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\Leases\LeaseManager;
use StageBridge\Kernel\Storage\WpdbJobStore;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Staging\Configure\StagingGuard;
use StageBridge\Staging\Database\DatabaseChoice;
use StageBridge\Staging\Database\DatabaseDetector;
use StageBridge\Staging\Database\StagingDb;
use StageBridge\Staging\Preflight\Host;
use StageBridge\Staging\Preflight\Preflight;
use StageBridge\Staging\Preflight\PreflightReport;
use StageBridge\Staging\Preflight\SystemHost;
use StageBridge\WordPress\PersonChanges;

defined( 'ABSPATH' ) || exit;

/**
 * The API Phase 6 calls to create, list and remove same host staging sites.
 *
 * Creating and removing are jobs in the jobs table with immutable operation
 * IDs, run by the browser coordinator one request at a time through step(),
 * exactly like sync jobs: each request claims the job lease, works within
 * its budget, stores its position and reports progress.
 *
 * This service checks no capabilities. Every screen and REST route that
 * reaches it must require manage_options and unfiltered_html and check a
 * nonce on every request, because staging creation copies and rewrites the
 * whole site and its pairs then sync content with HTML filtering off.
 */
final class StagingService {

	public const JOB_PROVISION = 'staging_provision';
	public const JOB_REMOVE    = 'staging_remove';

	/**
	 * Site lease around counting the staging sites and starting a new one.
	 */
	private const CREATE_LEASE = 'staging:create';

	/**
	 * Seconds the create lease lives if a request dies holding it.
	 */
	private const CREATE_LEASE_TTL = 60;

	/**
	 * Seconds problem_of() waits for the server, and how long it keeps its answer.
	 */
	private const PROBE_SECONDS = 4;
	private const PROBE_KEEP    = 60;

	/**
	 * Start of the transient names that keep what problem_of() found. Uninstall removes them.
	 */
	public const PROBE_PREFIX = 'stagebridge_sp_';

	/**
	 * Live database.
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
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

	/**
	 * Host facts.
	 *
	 * @var Host
	 */
	private $host;

	/**
	 * Credential box.
	 *
	 * @var SecretBox
	 */
	private $box;

	/**
	 * Jobs.
	 *
	 * @var WpdbJobStore
	 */
	private $jobs;

	/**
	 * Leases.
	 *
	 * @var LeaseManager
	 */
	private $leases;

	/**
	 * Live pairs.
	 *
	 * @var PairStore
	 */
	private $pairs;

	/**
	 * Sites built for the current read only screen, by pair ID, or null when nothing is remembered.
	 *
	 * @var array<int, PairSites>|null
	 */
	private $sites_memo = null;

	/**
	 * What problem_of() found, by pair, for this request.
	 *
	 * @var array<string, string|null>
	 */
	private $problems = array();

	/**
	 * Constructor.
	 *
	 * @param \wpdb           $wpdb   Live database.
	 * @param Schema          $schema Live schema.
	 * @param LiveEnvironment $live   Live site.
	 * @param Clock           $clock  Clock.
	 * @param Host|null       $host   Host facts, the real host when null.
	 * @param SecretBox|null  $box    Credential box, keyed with the site salts when null.
	 */
	public function __construct( \wpdb $wpdb, Schema $schema, LiveEnvironment $live, Clock $clock, ?Host $host = null, ?SecretBox $box = null ) {
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->live   = $live;
		$this->clock  = $clock;
		$this->host   = $host ?? new SystemHost();
		$this->box    = $box ?? SecretBox::for_current_site();
		$this->jobs   = WpdbJobStore::for_schema( $wpdb, $schema );
		$this->leases = new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, $schema ), $clock );
		$this->pairs  = new PairStore( $wpdb, $schema, $clock );
	}

	/**
	 * Service for the running site.
	 */
	public static function for_current_site(): self {
		global $wpdb;
		return new self( $wpdb, Installer::for_wpdb( $wpdb )->schema(), LiveEnvironment::for_current_site(), new SystemClock() );
	}

	/**
	 * Run the preflight checks for a request without starting anything.
	 *
	 * Disk space is reported as pending: the job checks it once it has measured the files.
	 *
	 * @param StagingRequest $request Request.
	 */
	public function preflight( StagingRequest $request ): PreflightReport {
		$busy                     = $this->busy( 0 );
		list( $request, $choice ) = $this->choose_database( $request, $busy );
		$target                   = StagingTarget::resolve( $request, $this->live, Uuid::v4(), $choice->creates_database() );
		$report                   = ( new Preflight( $this->live, $this->wpdb, $this->host ) )->run( $target, $busy );
		$report->set_database( $choice );
		return $report;
	}

	/**
	 * Live's WordPress folder, where subfolder staging sites go. For a form that suggests a free folder name.
	 */
	public function live_root(): string {
		return $this->live->root();
	}

	/**
	 * Host and user of the live database, to prefill a separate database. Never the password.
	 *
	 * @return array{host: string, user: string}
	 */
	public function live_database(): array {
		return array(
			'host' => $this->live->db_host(),
			'user' => $this->live->db_user(),
		);
	}

	/**
	 * Start provisioning a staging site.
	 *
	 * Idempotent: the same operation ID returns the same job, whatever the request.
	 *
	 * @param StagingRequest $request      Request.
	 * @param string         $operation_id Immutable operation ID chosen by the caller.
	 * @throws Refusal When this site is itself a staging site.
	 * @throws \InvalidArgumentException When the operation ID is not a UUID or no database was chosen.
	 */
	public function start( StagingRequest $request, string $operation_id ): Job {
		if ( $this->live->is_staging() ) {
			throw new Refusal( __( 'This is a staging site. Create staging sites from the live site.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$existing = $this->checked_job( $operation_id );
		if ( null !== $existing ) {
			return $existing;
		}
		if ( ! $request->has_database() ) {
			throw new \InvalidArgumentException( 'Choose a separate database or a table prefix.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		// The count and the new job go together under a short site lease, so two tabs cannot both make the fifth.
		$owner = Uuid::v4();
		if ( ! $this->leases->acquire( self::CREATE_LEASE, $owner, self::CREATE_LEASE_TTL ) ) {
			throw new Refusal( __( 'Another staging site is being started right now. Try again in a moment.', 'stagebridge' ), Refusal::RETRY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			$existing = $this->checked_job( $operation_id );
			if ( null !== $existing ) {
				return $existing;
			}
			if ( $this->staging_site_count() >= \StageBridge\Contracts\StagingSites::LIMIT ) {
				throw new Refusal( self::limit_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$job = $this->create_provision( $request, $operation_id );
			if ( $this->staging_site_count() > \StageBridge\Contracts\StagingSites::LIMIT ) {
				// The database check outlived the lease and another request started one meanwhile: this one stands down.
				$job->status      = JobStatus::CANCELLED;
				$job->phase       = 'done';
				$job->finished_at = (int) $this->clock->now();
				$this->jobs->save( $job );
				throw new Refusal( self::limit_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			return $job;
		} finally {
			$this->leases->release( self::CREATE_LEASE, $owner );
		}
	}

	/**
	 * The provision job of a new staging site, once the limit was checked.
	 *
	 * @param StagingRequest $request      Request.
	 * @param string         $operation_id Operation ID.
	 */
	private function create_provision( StagingRequest $request, string $operation_id ): Job {
		list( $request, $choice ) = $this->choose_database( $request, $this->busy( 0 ) );
		$target                   = StagingTarget::resolve( $request, $this->live, Uuid::v4(), $choice->creates_database() );

		$job           = new Job( $operation_id, 0, '', (int) $this->clock->now() );
		$job->job_type = self::JOB_PROVISION;
		$job->status   = JobStatus::READY;
		$job->phase    = 'preflight';
		$job->scope    = array(
			'request'           => $request->to_array(),
			'target'            => $target->to_array( $this->box ),
			'live_site_uuid'    => $this->pairs->site_uuid() ?? Uuid::v4(),
			'staging_site_uuid' => Uuid::v4(),
		);
		return $this->jobs->create( $job );
	}

	/**
	 * How many staging sites this live site has, counting the ones still being made (Daniel, 2026-12-15:
	 * at most five). A staging site that could not be finished counts until it is cleaned up, as its
	 * pair row stays until then.
	 *
	 * @phpstan-impure It reads the tables again on every call.
	 */
	public function staging_site_count(): int {
		$ids   = array();
		$uuids = array();
		foreach ( $this->pairs() as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host ) {
				$ids[ $pair->id ]          = true;
				$uuids[ $pair->pair_uuid ] = true;
			}
		}
		$count = count( $ids );
		foreach ( $this->jobs->latest( array( self::JOB_PROVISION ), array( JobStatus::READY, JobStatus::RUNNING ), 0, 20 ) as $job ) {
			// A provision counts once: before its pair row exists, the job stands for it. The pair row carries the
			// pair UUID of the provision's target from the moment it is written.
			$uuid = (string) ( $job->scope['target']['pair_uuid'] ?? '' );
			if ( '' === $uuid || ! isset( $uuids[ $uuid ] ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * What a person reads when the live site has as many staging sites as it may have.
	 */
	public static function limit_message(): string {
		/* translators: %d: most staging sites a live site may have. */
		return sprintf( __( 'This live site already has %d staging sites. Remove one to make another.', 'stagebridge' ), \StageBridge\Contracts\StagingSites::LIMIT );
	}

	/**
	 * Settle the database and the table prefix of a request.
	 *
	 * An automatic request gets what the detector finds: a separate database
	 * when one can be used with the live credentials, the live database with a
	 * table prefix otherwise. An empty prefix gets a free one, and a prefix
	 * the request carries (the one the preview showed) is kept as it is.
	 *
	 * @param StagingRequest $request Request with a database choice.
	 * @param string[]       $busy    Folders and table keys of other staging sites.
	 * @return array{0: StagingRequest, 1: DatabaseChoice}
	 */
	private function choose_database( StagingRequest $request, array $busy ): array {
		$detector = new DatabaseDetector( $this->live, $this->wpdb );

		if ( $request->is_automatic() ) {
			$choice = $detector->detect( $busy );
			if ( $request->has_prefix() ) {
				// The prefix the preview showed travels with the request: keep it, and let the preflight refuse it if it is taken now.
				$choice = new DatabaseChoice( $choice->mode(), $choice->reason(), $choice->db_name(), $request->table_prefix() );
			}
			if ( $choice->shares_live_database() ) {
				$chosen = $request->with_table_prefix( $choice->prefix() );
			} else {
				$chosen = $request->with_separate_database_live_password( $this->live->db_host(), $choice->db_name(), $this->live->db_user(), $choice->prefix() );
			}
			return array( $chosen, $choice );
		}

		if ( Topology::DATABASE_PREFIX === $request->database() ) {
			$prefix = $request->has_prefix() ? $request->table_prefix() : $detector->shared_prefix( $busy );
			return array( $request->with_prefix( $prefix ), new DatabaseChoice( Topology::DATABASE_PREFIX, DatabaseChoice::MANUAL_PREFIX, '', $prefix, $request->has_prefix() ? array() : $detector->skipped_prefixes(), $request->has_prefix() ? array() : $detector->found() ) );
		}

		$prefix  = $request->has_prefix() ? $request->table_prefix() : '';
		$skipped = array();
		$found   = array();
		if ( '' === $prefix ) {
			$password = $request->uses_live_password() ? $this->live->db_password() : $request->db_password();
			$db       = StagingDb::connect( $request->db_host(), $request->db_name(), $request->db_user(), $password );
			if ( null === $db ) {
				// The preflight reports the connection. Any valid prefix will do until then.
				$prefix = $this->live->table_prefix();
			} else {
				try {
					$prefix  = $detector->separate_prefix( $db, $busy, $request->db_host(), $request->db_name() );
					$skipped = $detector->skipped_prefixes();
					$found   = $detector->found();
				} finally {
					$db->close();
				}
			}
		}
		return array( $request->with_prefix( $prefix ), new DatabaseChoice( Topology::DATABASE_SEPARATE, DatabaseChoice::ADVANCED, $request->db_name(), $prefix, $skipped, $found ) );
	}

	/**
	 * Do one request's worth of a provisioning or removal job.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $owner  Token identifying this browser coordinator.
	 * @param Budget $budget Limits for this request.
	 * @throws \Exception When a save or a step fails, the lease freed first; an \InvalidArgumentException when the job is not a staging job.
	 */
	public function step( int $job_id, string $owner, Budget $budget ): StagingProgress {
		$job = $this->staging_job( $job_id );
		if ( self::is_over( $job ) ) {
			return new StagingProgress( $job, 0 );
		}

		$lease = 'job:' . $job->id;
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $job->id ) ) {
			return new StagingProgress( $job, 0, true );
		}

		try {
			// Read again under the lease: another request may have moved the job on.
			$job = $this->staging_job( $job_id );
			if ( self::is_over( $job ) ) {
				$this->leases->release( $lease, $owner );
				return new StagingProgress( $job, 0 );
			}
			if ( JobStatus::READY === $job->status ) {
				$job->status     = JobStatus::RUNNING;
				$job->started_at = (int) $this->clock->now();
			}

			$budget = StepBudget::from( $budget, $this->clock );
			// StageBridge's own writes are never a person's change, whatever started this request.
			PersonChanges::pause();
			try {
				if ( self::JOB_PROVISION === $job->job_type ) {
					$jobs = $this->jobs;
					$this->provisioner()->run(
						$job,
						$budget,
						static function ( Job $saved ) use ( $jobs ): void {
							$jobs->save( $saved );
						}
					);
				} else {
					( new Remover(
						$this->live,
						$this->wpdb,
						$this->schema,
						$this->clock,
						$this->box,
						$this->pairs,
						function (): array {
							return $this->busy( 0 );
						}
					) )->run( $job, $budget );
				}
				unset( $job->metrics['waiting'] );
			} catch ( IncompleteWork $e ) {
				$job->metrics['waiting'] = $e->progress();
			} catch ( StagingFailure $e ) {
				$this->fail( $job, $e->getMessage(), $e->detail(), $e );
			} catch ( UnsafePath $e ) {
				$this->fail( $job, __( 'StageBridge stopped because a path in the staging site was unsafe, for example a symlink.', 'stagebridge' ), '', $e );
			} catch ( FilesystemUnavailable $e ) {
				$this->fail( $job, __( 'WordPress needs FTP or SSH credentials to write the staging files, so StageBridge stopped.', 'stagebridge' ), '', $e );
			} catch ( \Exception $e ) {
				$this->fail( $job, __( 'The staging setup or cleanup could not be completed. Please try again.', 'stagebridge' ), '', $e );
			} finally {
				PersonChanges::resume();
			}

			$this->jobs->save( $job );
		} catch ( \Exception $e ) {
			// Freed when a save or a step fails, so the next request is not locked out until the lease expires.
			// A request that dies (an \Error, a fatal or a timeout) keeps it until it expires.
			$this->leases->release( $lease, $owner );
			throw $e;
		}
		$this->leases->release( $lease, $owner );

		if ( JobStatus::COMPLETED === $job->status ) {
			$this->finished( $job );
		}

		return new StagingProgress( $job, $budget->units() );
	}

	/**
	 * After a provision or removal completed: purge the staging path from the
	 * server cache, and close the provision a clean up removed.
	 *
	 * @param Job $job Completed job.
	 */
	private function finished( Job $job ): void {
		$target = (array) ( $job->scope['target'] ?? array() );
		if ( isset( $target['url'] ) && is_string( $target['url'] ) ) {
			( new CachePurger() )->purge( $target['url'] );
		}

		$provision_id = (int) ( $job->scope['provision_job_id'] ?? 0 );
		if ( self::JOB_REMOVE === $job->job_type && $provision_id > 0 ) {
			$this->close_cleaned_up( $provision_id, $job->id );
		}
	}

	/**
	 * Mark a provision whose clean up completed as finished, so it leaves Unfinished jobs.
	 *
	 * @param int $provision_id Provision job.
	 * @param int $cleanup_id   Removal job that cleaned it up.
	 */
	private function close_cleaned_up( int $provision_id, int $cleanup_id ): void {
		$provision = $this->job( $provision_id );
		if ( null === $provision || self::JOB_PROVISION !== $provision->job_type || JobStatus::FAILED !== $provision->status ) {
			return;
		}
		$provision->status                   = JobStatus::CANCELLED;
		$provision->metrics['cleaned_up_by'] = $cleanup_id;
		if ( 0 === $provision->finished_at ) {
			$provision->finished_at = (int) $this->clock->now();
		}
		$this->jobs->save( $provision );
	}

	/**
	 * Option holding the build that last guarded the folders of unfinished provisions.
	 */
	public const GUARD_BUILD_OPTION = 'stagebridge_provision_guard_build';

	/**
	 * Guard the staging folders that older builds left unguarded: provisions
	 * that are unfinished or failed, whose folder carries this pair's marker
	 * and has no wp-config.php yet (StagingGuard). Folders without the
	 * marker, or another pair's, are never touched. Runs once per build;
	 * guarding again changes nothing.
	 *
	 * @param string $build Key of the running build.
	 * @return int Folders guarded by this call.
	 */
	public function guard_unfinished_provisions( string $build ): int {
		if ( get_option( self::GUARD_BUILD_OPTION ) === $build ) {
			return 0;
		}
		update_option( self::GUARD_BUILD_OPTION, $build, false );
		$guarded = 0;
		foreach ( $this->jobs->latest( array( self::JOB_PROVISION ), array( JobStatus::READY, JobStatus::RUNNING, JobStatus::FAILED ), 0, 100 ) as $job ) {
			try {
				$target = StagingTarget::from_array( (array) ( $job->scope['target'] ?? array() ), $this->box );
				$root   = $target->root();
				$folder = new StagingFolder( $root, $this->live, new NativeFilesystem() );
				$marker = $folder->marker();
				if ( null === $marker || $marker['pair_uuid'] !== $target->pair_uuid() || file_exists( $root . '/wp-config.php' ) || is_link( $root . '/wp-config.php' ) ) {
					continue;
				}
				( new StagingGuard( $root, new WpFilesystem( array( $root ) ) ) )->install( true );
				++$guarded;
			} catch ( \Throwable $e ) {
				// One folder that cannot be guarded never stops the others or the admin request.
				unset( $e );
			}
		}
		return $guarded;
	}

	/**
	 * Provision and removal jobs that still need a person: running, waiting or failed.
	 *
	 * Provisions whose clean up already completed are closed first, also
	 * those an earlier version of StageBridge left failed.
	 *
	 * @param int $limit Most jobs.
	 * @return list<Job>
	 */
	public function unfinished_jobs( int $limit ): array {
		foreach ( $this->jobs->latest( array( self::JOB_REMOVE ), array( JobStatus::COMPLETED ), 0, 50 ) as $removal ) {
			$provision_id = (int) ( $removal->scope['provision_job_id'] ?? 0 );
			if ( $provision_id > 0 ) {
				$this->close_cleaned_up( $provision_id, $removal->id );
			}
		}
		return $this->jobs( array( JobStatus::READY, JobStatus::RUNNING, JobStatus::FAILED ), $limit );
	}

	/**
	 * Whether a staging job will never run again.
	 *
	 * @param Job $job Job.
	 */
	private static function is_over( Job $job ): bool {
		return in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::FAILED, JobStatus::CANCELLED ), true );
	}

	/**
	 * A staging job, or null when there is none with that ID.
	 *
	 * @param int $job_id Job ID.
	 */
	public function job( int $job_id ): ?Job {
		$job = $this->jobs->find( $job_id );
		return null !== $job && in_array( $job->job_type, array( self::JOB_PROVISION, self::JOB_REMOVE ), true ) ? $job : null;
	}

	/**
	 * Newest provision and removal jobs, optionally only some statuses.
	 *
	 * @param string[] $statuses Statuses, every status when empty.
	 * @param int      $limit    Most jobs.
	 * @return list<Job>
	 */
	public function jobs( array $statuses = array(), int $limit = 20 ): array {
		return $this->jobs->latest( array( self::JOB_PROVISION, self::JOB_REMOVE ), $statuses, 0, $limit );
	}

	/**
	 * A live pair by ID.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function pair( int $pair_id ): ?Pair {
		return $this->pairs->find( $pair_id );
	}

	/**
	 * Save a pair row, for example the restore that set its older baselines aside.
	 *
	 * @param Pair $pair Pair.
	 */
	public function save_pair( Pair $pair ): void {
		$this->pairs->save( $pair );
	}

	/**
	 * Give a staging site a new name on live, changing nothing else of its row, so a job that ends at the
	 * same moment keeps the baseline and state it just wrote.
	 *
	 * @param int    $pair_id Pair ID.
	 * @param string $label   New name, already made plain.
	 */
	public function rename_pair( int $pair_id, string $label ): void {
		$this->pairs->save_label( $pair_id, $label );
	}

	/**
	 * Every pair this site stores.
	 *
	 * @return list<Pair>
	 */
	public function pairs(): array {
		return $this->pairs->all();
	}

	/**
	 * The pair a provision job created, or null before it exists.
	 *
	 * @param Job $job Provision job.
	 */
	public function pair_for_job( Job $job ): ?Pair {
		$target = (array) ( $job->scope['target'] ?? array() );
		return isset( $target['pair_uuid'] ) && is_string( $target['pair_uuid'] ) ? $this->pairs->find_by_uuid( $target['pair_uuid'] ) : null;
	}

	/**
	 * Whether a pair still exists. A removed staging site leaves its jobs in History, but no pair.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function pair_exists( int $pair_id ): bool {
		if ( null !== $this->sites_memo && isset( $this->sites_memo[ $pair_id ] ) ) {
			return true;
		}
		return null !== $this->pairs->find( $pair_id );
	}

	/**
	 * Both sites of a same host pair, for planning and running syncs.
	 *
	 * @param int $pair_id Live pair ID.
	 * @throws \InvalidArgumentException When the pair is unknown or not a same host pair.
	 */
	public function sites( int $pair_id ): PairSites {
		if ( null !== $this->sites_memo && isset( $this->sites_memo[ $pair_id ] ) ) {
			return $this->sites_memo[ $pair_id ];
		}
		$pair = $this->pairs->find( $pair_id );
		if ( null === $pair ) {
			throw new \InvalidArgumentException( 'Unknown pair.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$sites = $this->sites_for( $pair );
		if ( null !== $this->sites_memo ) {
			$this->sites_memo[ $pair_id ] = $sites;
		}
		return $sites;
	}

	/**
	 * Read each pair once, and build its sites once, until reuse_sites( false ).
	 *
	 * For a screen that only reads and lists many rows of the same pair. Never left on across
	 * a write: a pair that changes or goes away is read again once this is off.
	 *
	 * @param bool $on Whether to remember the sites.
	 */
	public function reuse_sites( bool $on ): void {
		$this->sites_memo = $on ? array() : null;
	}

	/**
	 * Start removing a staging site and its pair.
	 *
	 * @param int    $pair_id      Live pair ID.
	 * @param string $operation_id Immutable operation ID.
	 * @throws \InvalidArgumentException When the pair is unknown or not a same host staging pair.
	 */
	public function remove( int $pair_id, string $operation_id ): Job {
		$existing = $this->checked_job( $operation_id );
		if ( null !== $existing ) {
			return $existing;
		}
		$pair = $this->pairs->find( $pair_id );
		if ( null === $pair || ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role || ! isset( $pair->security_meta['target'] ) ) {
			throw new \InvalidArgumentException( 'Only same host staging pairs stored on live can be removed here.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		// The name it had on live, empty for none, which History and Pro still show once the pair row is gone.
		return $this->removal( $operation_id, (array) $pair->security_meta['target'], $pair->id, 0, false, $pair->label );
	}

	/**
	 * Start removing what an unfinished provision left behind. The provision is stopped for good.
	 *
	 * @param int    $job_id       Provision job.
	 * @param string $operation_id Immutable operation ID.
	 * @throws \InvalidArgumentException When the job is not a provision.
	 * @throws \LogicException When the provision completed or a request is running it now.
	 * @throws \Exception When the provision cannot be saved; the lease is freed first.
	 */
	public function clean_up( int $job_id, string $operation_id ): Job {
		$existing = $this->checked_job( $operation_id );
		if ( null !== $existing ) {
			return $existing;
		}
		$provision = $this->staging_job( $job_id );
		if ( self::JOB_PROVISION !== $provision->job_type ) {
			throw new \InvalidArgumentException( 'Only provision jobs can be cleaned up.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( JobStatus::COMPLETED === $provision->status ) {
			throw new \LogicException( 'This staging site was created. Remove it through its pair.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		if ( JobStatus::CANCELLED === $provision->status ) {
			throw new \LogicException( 'This provision was already cleaned up.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}

		$lease = 'job:' . $provision->id;
		$owner = Uuid::derive( $operation_id, 'clean-up' ); // Owner tokens are at most 36 characters.
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $provision->id ) ) {
			throw new \LogicException( 'A request is still working on this provision. Try again in a minute.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		try {
			$provision = $this->staging_job( $job_id );
			if ( JobStatus::FAILED !== $provision->status ) {
				$this->fail( $provision, __( 'Stopped so the partial staging site can be removed.', 'stagebridge' ) );
				$this->jobs->save( $provision );
			}
		} catch ( \Exception $e ) {
			$this->leases->release( $lease, $owner );
			throw $e;
		}
		$this->leases->release( $lease, $owner );

		$pair = $this->pair_for_job( $provision );
		return $this->removal( $operation_id, (array) $provision->scope['target'], null === $pair ? 0 : $pair->id, $provision->id, empty( $provision->metrics['database_started'] ) );
	}

	/**
	 * Create a removal job.
	 *
	 * @param string               $operation_id  Operation ID.
	 * @param array<string, mixed> $target        Stored target.
	 * @param int                  $pair_id       Pair ID, 0 for none.
	 * @param int                  $provision_id  Provision job, 0 for none.
	 * @param bool                 $skip_database Whether the provision never touched the database.
	 * @param string|null          $name          The staging site's name on live, kept for after the removal.
	 * @throws Refusal When an approved sync or rollback exists.
	 */
	private function removal( string $operation_id, array $target, int $pair_id, int $provision_id, bool $skip_database, ?string $name = null ): Job {
		if ( $pair_id > 0 && array() !== $this->jobs->latest( array( DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, \StageBridge\Kernel\Recovery\Rollback::JOB_TYPE ), array( JobStatus::READY, JobStatus::RUNNING ), $pair_id, 1 ) ) {
			throw new Refusal( __( 'This staging site has an approved push, pull or undo. Finish it before removing the site.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$job           = new Job( $operation_id, $pair_id, '', (int) $this->clock->now() );
		$job->job_type = self::JOB_REMOVE;
		$job->status   = JobStatus::READY;
		$job->phase    = Remover::PHASES[0];
		$job->scope    = array(
			'target'           => $target,
			'pair_id'          => $pair_id,
			'provision_job_id' => $provision_id,
			'skip_database'    => $skip_database,
		);
		if ( null !== $name ) {
			$job->scope['name'] = $name;
		}
		$job = $this->jobs->create( $job );
		// Publish the removal before cancelling checks, so new planning and approvals stop.
		if ( $pair_id > 0 ) {
			$checks = $this->jobs->latest( array( DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, \StageBridge\Kernel\Recovery\Rollback::JOB_TYPE ), array( JobStatus::PLANNING, JobStatus::REVIEW ), $pair_id, PHP_INT_MAX );
			if ( array() !== $checks ) {
				$deploy = DeploymentService::for_current_site( $this, $this->clock );
				foreach ( $checks as $check ) {
					try {
						if ( in_array( $check->job_type, DeploymentService::JOB_TYPES, true ) ) {
							$deploy->cancel( $check->id );
						} else {
							\StageBridge\Recovery\RecoveryService::for_current_site( $deploy )->cancel_rollback( $check->id );
						}
					} catch ( Refusal $e ) {
						// A lease owner or an approval may have won the race; execution checks the removal.
						continue;
					}
				}
			}
		}
		return $job;
	}

	/**
	 * An unfinished removal, including a failed one, keeps the pair unsafe.
	 * A later completed removal settles earlier failures.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function removal_blocks( int $pair_id ): bool {
		if ( array() !== $this->jobs->latest( array( self::JOB_REMOVE ), DeploymentService::OPEN, $pair_id, 1 ) ) {
			return true;
		}
		foreach ( $this->jobs->latest( array( self::JOB_REMOVE ), array( JobStatus::FAILED, JobStatus::COMPLETED ), $pair_id, 1 ) as $job ) {
			return JobStatus::FAILED === $job->status;
		}
		return false;
	}

	/**
	 * Make sure live and staging both hold the pair link secret of a same host pair.
	 *
	 * Makes it when missing. Pro calls this for pairs made before the link existed.
	 *
	 * @param Pair $pair    Live pair.
	 * @param bool $replace Make a new secret even when one exists.
	 * @throws \InvalidArgumentException When the pair is not a same host staging pair stored on live.
	 * @throws StagingFailure When staging's options table cannot be written.
	 */
	public function ensure_pair_link( Pair $pair, bool $replace = false ): void {
		( new PairLinkSecret( $this->box, $this->pairs, $this->leases ) )->ensure( $pair, $this->target_of( $pair ), $this->live->table_prefix(), $replace );
	}

	/**
	 * Signer and verifier of requests between staging and live.
	 */
	public function pair_link(): HmacPairLink {
		return new HmacPairLink( array( HmacPairLink::class, 'option_credentials' ), $this->pairs, new PairLinkSecret( $this->box, $this->pairs ), $this->leases, $this->wpdb, $this->schema, $this->clock );
	}

	/**
	 * Tells live's own staging site whether live changed a page after the two sites last matched.
	 */
	public function live_version(): LiveVersion {
		return new LiveVersion( $this->wpdb, $this->schema, $this->clock );
	}

	/**
	 * The identities this site has as a staging site, or null when it is not one.
	 */
	public function own_identities(): ?WpdbResourceTable {
		$credentials = HmacPairLink::option_credentials();
		$pair        = null === $credentials ? null : $this->pairs->find_by_uuid( $credentials['pair_uuid'] );
		if ( null === $pair || Pair::ROLE_STAGING !== $pair->role ) {
			return null;
		}
		return WpdbResourceTable::for_schema( $this->wpdb, $this->schema, $pair->id, $this->clock );
	}

	/**
	 * The provisioner.
	 */
	private function provisioner(): Provisioner {
		return new Provisioner(
			$this->live,
			$this->wpdb,
			$this->clock,
			$this->host,
			$this->box,
			$this->pairs,
			array( $this, 'busy' ),
			array( $this, 'sites_for' )
		);
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- StagingTarget::from_array opens the secrets and throws a second kind of exception.
	/**
	 * Staging site of a same host pair stored on live, with its credentials.
	 *
	 * @param Pair $pair Live pair.
	 * @throws \InvalidArgumentException When the pair is not a same host staging pair stored on live.
	 * @throws \RuntimeException When the stored passwords cannot be opened.
	 */
	public function target_of( Pair $pair ): StagingTarget {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		if ( ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role || ! isset( $pair->security_meta['target'] ) ) {
			throw new \InvalidArgumentException( 'Only same host staging pairs stored on live have a staging site here.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return StagingTarget::from_array( (array) $pair->security_meta['target'], $this->box );
	}

	/**
	 * The box that seals the stored staging passwords.
	 */
	public function secret_box(): SecretBox {
		return $this->box;
	}

	/**
	 * Why a staging site cannot be reached from here, or null when it can.
	 *
	 * "folder": the stored staging folder is gone. "database": the stored database details do not
	 * connect. "keys": the stored passwords cannot be opened, because the site keys changed.
	 * Reads one stored folder and opens at most one connection, which the same request reuses,
	 * and remembers the answer for the rest of the request. A server move is the usual cause.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function problem_of( Pair $pair ): ?string {
		$key = self::problem_key( $pair );
		if ( array_key_exists( $key, $this->problems ) ) {
			return $this->problems[ $key ];
		}
		// Kept for a minute across requests, so a screen does not wait for a dead server again and again.
		$kept = get_transient( $key );
		if ( is_string( $kept ) && in_array( $kept, array( 'folder', 'database', 'keys' ), true ) ) {
			$this->problems[ $key ] = $kept;
			return $this->problems[ $key ];
		}
		$problem = null;
		try {
			$target = $this->target_of( $pair );
			try {
				if ( ! is_dir( $target->root() ) ) {
					$problem = 'folder';
				} else {
					// A dead or filtered server must not hold a screen for more than a few seconds.
					$target->connect( self::PROBE_SECONDS );
				}
			} catch ( \Throwable $e ) {
				$problem = 'database';
			}
		} catch ( \InvalidArgumentException $e ) {
			$problem = null;
		} catch ( \RuntimeException $e ) {
			$problem = 'keys';
		}
		$this->problems[ $key ] = $problem;
		if ( null !== $problem ) {
			// Only a failure is kept: it is the answer that is slow to find, and a healthy site pays no write.
			set_transient( $key, $problem, self::PROBE_KEEP );
		}
		return $problem;
	}

	/**
	 * Name of the transient that keeps what problem_of() found: the pair and a hash of its target without the secrets.
	 *
	 * @param Pair $pair Live pair.
	 */
	public static function problem_key( Pair $pair ): string {
		$target = (array) ( $pair->security_meta['target'] ?? array() );
		unset( $target['db_password'], $target['http_auth_password'] );
		return self::PROBE_PREFIX . $pair->id . '_' . substr( md5( (string) wp_json_encode( $target ) ), 0, 16 );
	}

	/**
	 * Forget what problem_of() found, for example after a reconnect.
	 *
	 * @param Pair $pair Live pair, as it was and as it is.
	 */
	public function forget_problem( Pair $pair ): void {
		$key = self::problem_key( $pair );
		delete_transient( $key );
		unset( $this->problems[ $key ] );
	}

	/**
	 * Whether any job of this live site was approved or is running, whichever staging site it belongs to.
	 */
	public function job_under_way(): bool {
		$types = array_merge( DeploymentService::JOB_TYPES, \StageBridge\Recovery\RecoveryService::JOB_TYPES, array( self::JOB_PROVISION, self::JOB_REMOVE ) );
		return $this->jobs->exists( $types, array( JobStatus::READY, JobStatus::RUNNING ) );
	}

	/**
	 * Take the short lease that keeps work from starting while a pair's details are rewritten.
	 *
	 * @param Pair   $pair  Live pair.
	 * @param string $owner Token of this request.
	 */
	public function hold_reconnect( Pair $pair, string $owner ): bool {
		return $this->leases->acquire( 'reconnect:' . $pair->pair_uuid, $owner, 60 );
	}

	/**
	 * Let go of the lease.
	 *
	 * @param Pair   $pair  Live pair.
	 * @param string $owner Token of this request.
	 */
	public function release_reconnect( Pair $pair, string $owner ): void {
		$this->leases->release( 'reconnect:' . $pair->pair_uuid, $owner );
	}

	/**
	 * Whether any staging site of this live site is being reconnected right now.
	 */
	public function reconnect_in_progress(): bool {
		foreach ( $this->pairs->all() as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host && $this->leases->seconds_left( 'reconnect:' . $pair->pair_uuid ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Live site.
	 */
	public function live_environment(): LiveEnvironment {
		return $this->live;
	}

	/**
	 * Live database.
	 */
	public function live_db(): \wpdb {
		return $this->wpdb;
	}

	/**
	 * Live table prefix.
	 */
	public function live_table_prefix(): string {
		return $this->live->table_prefix();
	}

	/**
	 * Sites of a pair. Public for the provisioner only.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function sites_for( Pair $pair ): PairSites {
		$target = StagingTarget::from_array( (array) ( $pair->security_meta['target'] ?? array() ), $this->box );
		return new PairSites( $pair, $target, $this->wpdb, $this->schema, $target->connect(), $this->clock );
	}

	/**
	 * Folders and table keys used by staging sites and unfinished staging jobs. Public for the provisioner only.
	 *
	 * @param int $exclude_job Job to leave out.
	 * @return list<string>
	 */
	public function busy( int $exclude_job ): array {
		$busy = array();
		foreach ( $this->pairs->all() as $pair ) {
			if ( isset( $pair->security_meta['target'] ) ) {
				$busy = array_merge( $busy, self::keys( (array) $pair->security_meta['target'] ) );
			}
		}

		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state.
			$wpdb->prepare(
				'SELECT id, scope FROM %i WHERE job_type IN (%s, %s) AND status NOT IN (%s, %s, %s) AND id <> %d',
				$this->schema->table( 'jobs' ),
				self::JOB_PROVISION,
				self::JOB_REMOVE,
				JobStatus::COMPLETED,
				JobStatus::FAILED,
				JobStatus::CANCELLED,
				$exclude_job
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$scope = json_decode( (string) $row['scope'], true );
			if ( is_array( $scope ) && isset( $scope['target'] ) && is_array( $scope['target'] ) ) {
				$busy = array_merge( $busy, self::keys( $scope['target'] ) );
			}
		}
		return array_values( array_unique( $busy ) );
	}

	/**
	 * Folder and table key of a stored target.
	 *
	 * @param array<string, mixed> $target Stored target.
	 * @return list<string>
	 */
	private static function keys( array $target ): array {
		$keys = array();
		if ( isset( $target['root'] ) && is_string( $target['root'] ) ) {
			$keys[] = $target['root'];
		}
		if ( isset( $target['db_host'], $target['db_name'], $target['prefix'] ) ) {
			$keys[] = strtolower( (string) $target['db_host'] . '/' . (string) $target['db_name'] . '/' ) . (string) $target['prefix'];
		}
		return $keys;
	}

	/**
	 * Mark a job failed.
	 *
	 * @param Job             $job     Job.
	 * @param string          $message Translated message.
	 * @param string          $detail  Technical detail without row data or credentials, empty for none.
	 * @param \Throwable|null $cause Failure, when available.
	 */
	private function fail( Job $job, string $message, string $detail = '', ?\Throwable $cause = null ): void {
		$job->status      = JobStatus::FAILED;
		$job->error       = $message;
		$job->finished_at = (int) $this->clock->now();

		$job->metrics['error_user_facing'] = true;
		FailureDetails::record( $job, $cause ?? new StagingFailure( $message ), $message, $detail );
	}

	/**
	 * Existing job for an operation ID, after checking the ID.
	 *
	 * @param string $operation_id Operation ID.
	 * @throws \InvalidArgumentException When the ID is not a UUID or belongs to another kind of job.
	 */
	private function checked_job( string $operation_id ): ?Job {
		if ( ! Uuid::is_valid( $operation_id ) ) {
			throw new \InvalidArgumentException( 'Operation IDs must be UUIDs.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$job = $this->jobs->find_by_operation( $operation_id );
		if ( null !== $job && ! in_array( $job->job_type, array( self::JOB_PROVISION, self::JOB_REMOVE ), true ) ) {
			throw new \InvalidArgumentException( 'The operation ID belongs to another job.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $job;
	}

	/**
	 * A staging job by ID.
	 *
	 * @param int $job_id Job ID.
	 * @throws \InvalidArgumentException When it is not a staging job.
	 */
	private function staging_job( int $job_id ): Job {
		$job = $this->job( $job_id );
		if ( null === $job ) {
			throw new \InvalidArgumentException( 'Unknown staging job.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $job;
	}
}
