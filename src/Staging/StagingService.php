<?php
/**
 * Same host staging service.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Answer;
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
use StageBridge\Kernel\Storage\UtcDatetime;
use StageBridge\Kernel\Storage\WpdbLeaseStore;
use StageBridge\Kernel\Storage\WpdbResourceTable;
use StageBridge\Kernel\SyncKernel;
use StageBridge\Kernel\SystemClock;
use StageBridge\Kernel\Uuid;
use StageBridge\Recovery\DatabaseFailure;
use StageBridge\Recovery\RestorePoints;
use StageBridge\Staging\Configure\StagingGuard;
use StageBridge\Staging\Database\DatabaseChoice;
use StageBridge\Staging\Database\DatabaseDetector;
use StageBridge\Staging\Database\DatabaseHost;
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
	 * Seconds without a request after which a removal or clean up never goes on while the staging site is still open.
	 */
	public const REMOVAL_PAUSE = 3600;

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
	 * Whether a staging site is this live site's.
	 *
	 * @var StagingOwner
	 */
	private $owner;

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
		$this->jobs   = WpdbJobStore::for_schema( $wpdb, $schema, $clock );
		$this->leases = new LeaseManager( WpdbLeaseStore::for_schema( $wpdb, $schema ), $clock );
		$this->pairs  = new PairStore( $wpdb, $schema, $clock );
		$this->owner  = new StagingOwner( $live, $wpdb, $schema, $clock, $this->box, $this->pairs );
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
	 * @throws Refusal When this site is itself a staging site, or a full restore is open.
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
			$this->require_no_full_restore();
			if ( $this->staging_site_count( true ) >= \StageBridge\Contracts\StagingSites::LIMIT ) {
				throw new Refusal( self::limit_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$job = $this->create_provision( $request, $operation_id );
			if ( $this->staging_site_count( true ) > \StageBridge\Contracts\StagingSites::LIMIT ) {
				// The database check outlived the lease and another request started one meanwhile: this one stands down.
				self::forget_passwords( $job );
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
		$live_uuid                = $this->pairs->site_uuid();
		Answer::sure( $this->wpdb );
		$live_uuid = $live_uuid ?? Uuid::v4();

		$job           = new Job( $operation_id, 0, '', (int) $this->clock->now() );
		$job->job_type = self::JOB_PROVISION;
		$job->status   = JobStatus::READY;
		$job->phase    = 'preflight';
		$job->scope    = array(
			'request'           => $request->to_array(),
			'target'            => $target->to_array( $this->box ),
			'live_site_uuid'    => $live_uuid,
			'staging_site_uuid' => Uuid::v4(),
			'owner'             => OwnerMark::of( $this->live, $live_uuid ),
		);
		return $this->jobs->create( $job );
	}

	/**
	 * How many staging sites this live site has, counting the ones still being made (Daniel, 2026-12-15:
	 * at most five). A staging site that could not be finished counts until it is cleaned up, as its
	 * pair row stays until then.
	 *
	 * @phpstan-impure It reads the tables again on every call.
	 * @param bool $sure Whether to stop when the database does not answer, for a caller that makes another one.
	 * @throws DatabaseFailure When asked to be sure and the database did not answer.
	 */
	public function staging_site_count( bool $sure = false ): int {
		$ids   = array();
		$uuids = array();
		$pairs = $this->pairs();
		if ( $sure ) {
			Answer::sure( $this->wpdb );
		}
		foreach ( $pairs as $pair ) {
			if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host ) {
				$ids[ $pair->id ]          = true;
				$uuids[ $pair->pair_uuid ] = true;
			}
		}
		$count = count( $ids );
		$jobs  = $this->jobs->latest( array( self::JOB_PROVISION ), array( JobStatus::READY, JobStatus::RUNNING ), 0, 20 );
		if ( $sure ) {
			Answer::sure( $this->wpdb );
		}
		foreach ( $jobs as $job ) {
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
	 * @throws Refusal When the live password is asked for on a server that is not live's own.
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

		if ( $request->uses_live_password() ) {
			// Before any connection. From here on live's own spelling of its server is used, not the one that was sent.
			if ( ! DatabaseHost::same( $request->db_host(), $this->live->db_host() ) ) {
				throw new Refusal( DatabaseHost::refusal( $this->live ), Refusal::INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
			}
			$request = $request->with_separate_database_live_password( $this->live->db_host(), $request->db_name(), $request->db_user(), $request->table_prefix() );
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
	 * @throws \Exception When a save or a step fails, the lease freed first; an \InvalidArgumentException when the job is not a staging job; a Refusal when another live site began it.
	 */
	public function step( int $job_id, string $owner, Budget $budget ): StagingProgress {
		$job = $this->staging_job( $job_id );
		if ( self::is_over( $job ) ) {
			return new StagingProgress( $job, 0 );
		}
		$this->require_own_job( $job );

		// From before the lease is taken. A request that hangs between here and its first write then looks at the lease again.
		$taken = $this->clock->now();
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
			$this->note_older_provision( $job );
			if ( self::JOB_REMOVE === $job->job_type && $this->end_paused_removal( $job ) ) {
				$this->leases->release( $lease, $owner );
				return new StagingProgress( $job, 0 );
			}
			if ( JobStatus::READY === $job->status ) {
				$job->status     = JobStatus::RUNNING;
				$job->started_at = (int) $this->clock->now();
			}

			$budget = StepBudget::from( $budget, $this->clock );
			$budget->hold(
				function () use ( $lease, $owner ): bool {
					return $this->leases->renew( $lease, $owner, SyncKernel::JOB_LEASE_TTL );
				},
				$taken
			);
			// StageBridge's own writes are never a person's change, whatever started this request.
			PersonChanges::pause();
			// Last, so nothing another filter does comes between the look and the statement.
			$guard = array( $budget, 'guard_query' );
			add_filter( 'query', $guard, PHP_INT_MAX - 1 );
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
						},
						function ( int $provision_id ): ?array {
							return $this->provision_record( $provision_id );
						}
					) )->run( $job, $budget );
				}
				unset( $job->metrics['waiting'] );
			} catch ( LostJob $e ) {
				unset( $e ); // Nothing is saved below.
			} catch ( IncompleteWork $e ) {
				$job->metrics['waiting'] = $e->progress();
			} catch ( StagingFailure $e ) {
				$this->fail( $job, $e->getMessage(), $e->detail(), $e );
			} catch ( DatabaseFailure $e ) {
				$this->fail( $job, __( 'The database did not answer for a moment, so StageBridge stopped. Try again in a minute.', 'stagebridge' ), $e->detail(), $e );
			} catch ( UnsafePath $e ) {
				$this->fail( $job, __( 'StageBridge stopped because a path in the staging site was unsafe, for example a symlink.', 'stagebridge' ), '', $e );
			} catch ( FilesystemUnavailable $e ) {
				$this->fail( $job, __( 'WordPress needs FTP or SSH credentials to write the staging files, so StageBridge stopped.', 'stagebridge' ), '', $e );
			} catch ( \Exception $e ) {
				$this->fail( $job, __( 'The staging setup or cleanup could not be completed. Please try again.', 'stagebridge' ), '', $e );
			} finally {
				remove_filter( 'query', $guard, PHP_INT_MAX - 1 );
				PersonChanges::resume();
			}

			if ( JobStatus::COMPLETED === $job->status ) {
				// A finished job never connects again. The pair row keeps what later pulls need.
				self::forget_passwords( $job );
			}
			add_filter( 'query', $guard, PHP_INT_MAX - 1 );
			try {
				$budget->require_held();
				$this->jobs->save( $job );
			} catch ( LostJob $e ) {
				// Another request went on with the job: what it saved stands.
				return new StagingProgress( $this->staging_job( $job_id ), 0, true );
			} finally {
				remove_filter( 'query', $guard, PHP_INT_MAX - 1 );
			}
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
	 * End a removal or clean up that was paused so long that people may have worked on the staging site since.
	 *
	 * The staging site is as it was then, and it can be removed again. When it cannot be found out whether staging is
	 * whole, the removal fails instead: it deletes nothing more either, but a failed removal keeps blocking the staging
	 * site, so no pull or push takes what is gone from a half deleted one for a deletion.
	 *
	 * @param Job $job Removal job, changed in place and saved when it ends.
	 * @return bool Whether it ended.
	 * @throws \RuntimeException When the database did not answer. No answer never means that it was not paused.
	 */
	private function end_paused_removal( Job $job ): bool {
		if ( ! in_array( $job->phase, array( 'prepare', 'files' ), true ) || ! $this->removal_was_paused( $job ) ) {
			return false;
		}
		try {
			if ( ! $this->is_still_open( $job ) ) {
				return false;
			}
		} catch ( \Exception $e ) {
			$this->fail( $job, __( 'The staging setup or cleanup could not be completed. Please try again.', 'stagebridge' ), '', $e );
			$this->jobs->save( $job );
			return true;
		}
		$job->status      = JobStatus::CANCELLED;
		$job->finished_at = (int) $this->clock->now();
		$job->error       = 0 === (int) ( $job->scope['provision_job_id'] ?? 0 )
			? __( 'Removing this staging site was paused for more than an hour before anything was deleted, so StageBridge stopped it. Work done there since then would have been lost. The staging site was not removed. To remove it, choose Remove staging again.', 'stagebridge' )
			: __( 'This clean up was paused for more than an hour before anything was deleted, so StageBridge stopped it. Work done on the unfinished staging site since then would have been lost. Nothing was removed. To remove it, choose Clean up again.', 'stagebridge' );

		$job->metrics['error_user_facing'] = true;
		$this->jobs->save( $job );
		return true;
	}

	/**
	 * Whether the last request of a removal is over an hour ago.
	 *
	 * @param Job $job Removal job.
	 * @throws \RuntimeException When the database did not answer.
	 */
	private function removal_was_paused( Job $job ): bool {
		$wpdb  = $this->wpdb;
		$saved = $wpdb->get_var( $wpdb->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $this->schema->table( 'jobs' ), $job->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state.
		if ( '' !== (string) $wpdb->last_error || null === $saved ) {
			throw new \RuntimeException( 'The time of the last request of a removal could not be read.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		return $this->clock->now() - (int) UtcDatetime::parse( (string) $saved ) > self::REMOVAL_PAUSE;
	}

	/**
	 * Whether people can still work on the staging site of a removal, so that nothing of it was deleted yet.
	 *
	 * Staging is closed before its first file goes: the guard takes the place of wp-config.php, then of wp-settings.php.
	 * One of them is enough to keep it closed, also when somebody put the other one back.
	 *
	 * @param Job $job Removal job.
	 * @throws \RuntimeException When the stored target or a file could not be read.
	 * @throws UnsafePath When a path is not inside the staging folder.
	 */
	private function is_still_open( Job $job ): bool {
		$target = StagingTarget::from_array( (array) ( $job->scope['target'] ?? array() ), $this->box );
		$files  = new NativeFilesystem();
		$marker = ( new StagingFolder( $target->root(), $this->live, $files ) )->marker();
		if ( null === $marker || $marker['pair_uuid'] !== $target->pair_uuid() || null === $files->stat( $target->root() . '/wp-config.php' ) ) {
			return false;
		}
		$guard = new StagingGuard( $target->root(), $files );
		return ! $guard->is_guard( 'wp-config.php' ) && ! $guard->is_guard( 'wp-settings.php' );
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
		if ( self::JOB_REMOVE === $job->job_type ) {
			try {
				$this->forget_unneeded_passwords();
			} catch ( DatabaseFailure $e ) {
				// This removal is done. The next one looks at the other jobs again.
				unset( $e );
			}
		}
	}

	/**
	 * Empty the sealed passwords a staging job carries, changed in place.
	 *
	 * @param Job $job Provision or removal job.
	 * @return bool Whether it held one.
	 */
	private static function forget_passwords( Job $job ): bool {
		$target = $job->scope['target'] ?? null;
		if ( ! is_array( $target ) ) {
			return false;
		}
		$held = false;
		foreach ( StagingTarget::SECRETS as $secret ) {
			if ( '' !== ( $target[ $secret ] ?? '' ) ) {
				$target[ $secret ] = '';
				$held              = true;
			}
		}
		$job->scope['target'] = $target;
		return $held;
	}

	/**
	 * Empty the passwords in every staging job that never needs them again: finished and cancelled jobs, and a
	 * failed removal whose staging site is gone by now. A failed creation keeps them for its clean up, and a
	 * failed removal for the next try, as long as there is something left to remove.
	 *
	 * @throws DatabaseFailure When the database did not answer: a staging site must not look gone then.
	 */
	private function forget_unneeded_passwords(): void {
		$pairs = array();
		$all   = $this->pairs->all();
		Answer::sure( $this->wpdb );
		foreach ( $all as $pair ) {
			$pairs[ $pair->pair_uuid ] = true;
		}
		foreach ( $this->jobs->ids( array( self::JOB_PROVISION, self::JOB_REMOVE ), array( JobStatus::COMPLETED, JobStatus::CANCELLED, JobStatus::FAILED ) ) as $id ) {
			$job = $this->job( $id );
			if ( null === $job || ! self::is_over( $job ) ) {
				continue;
			}
			if ( JobStatus::FAILED === $job->status ) {
				$provision = $this->job( (int) ( $job->scope['provision_job_id'] ?? 0 ) );
				Answer::sure( $this->wpdb );
				$unfinished = null !== $provision && JobStatus::FAILED === $provision->status;
				if ( self::JOB_PROVISION === $job->job_type || $unfinished || isset( $pairs[ (string) ( $job->scope['target']['pair_uuid'] ?? '' ) ] ) ) {
					continue;
				}
			}
			if ( self::forget_passwords( $job ) ) {
				$this->jobs->save_if_status( $job, $job->status );
			}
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
		self::forget_passwords( $provision );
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
	 * guarding again changes nothing. Also empties passwords that jobs of
	 * older builds kept without need.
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
				if ( ! $this->owns_job( $job ) ) {
					continue;
				}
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
		try {
			// Versions up to 2.3 left the passwords in finished jobs.
			$this->forget_unneeded_passwords();
		} catch ( \RuntimeException $e ) {
			// The next removal tries again.
			unset( $e );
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
	 * Read the pairs table once and serve every pair read from that, until hold_pairs( false ). For the idle
	 * reads of the background check only: a write through this service reads the table again (PairStore::hold()).
	 *
	 * @param bool $on Whether to hold the pairs.
	 */
	public function hold_pairs( bool $on ): void {
		$this->pairs->hold( $on );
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
		$pair = $this->row( $pair_id );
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
		$this->rows       = array();
	}

	/**
	 * Pair rows read since reuse_sites( true ).
	 *
	 * @var array<int, Pair>
	 */
	private $rows = array();

	/**
	 * A pair, read once while reuse_sites() is on.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	private function row( int $pair_id ): ?Pair {
		$pair = $this->rows[ $pair_id ] ?? $this->pairs->find( $pair_id );
		if ( null !== $pair && null !== $this->sites_memo ) {
			$this->rows[ $pair_id ] = $pair;
		}
		return $pair;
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
		$this->require_own( $pair );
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
		$this->require_own_job( $provision );

		$lease = 'job:' . $provision->id;
		$owner = Uuid::derive( $operation_id, 'clean-up' ); // Owner tokens are at most 36 characters.
		if ( ! $this->leases->acquire( $lease, $owner, SyncKernel::JOB_LEASE_TTL, $provision->id ) ) {
			throw new \LogicException( 'A request is still working on this provision. Try again in a minute.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		try {
			$provision = $this->staging_job( $job_id );
			if ( JobStatus::FAILED !== $provision->status ) {
				// Before it ends now: it may have waited for weeks since its last request.
				$this->note_older_provision( $provision );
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
	 * Delete the files of a staging site whose database is gone, and end it here.
	 *
	 * A step of its own that a person confirms, offered only after a normal removal stopped because the
	 * staging database cannot be reached. The tables cannot be deleted: they stay if the database comes back.
	 *
	 * @param int    $job_id       The removal that stopped.
	 * @param string $operation_id Immutable operation ID.
	 * @throws Refusal When the staging site's last removal did not stop for that reason, or another live site made it.
	 */
	public function delete_files( int $job_id, string $operation_id ): Job {
		$existing = $this->checked_job( $operation_id );
		if ( null !== $existing ) {
			return $existing;
		}
		$stopped = $this->staging_job( $job_id );
		if ( self::JOB_REMOVE === $stopped->job_type ) {
			$this->require_own_job( $stopped );
		}
		if ( ! $this->can_delete_files( $stopped ) ) {
			throw new Refusal( __( 'This is only possible after removing the staging site stopped because its database cannot be reached. Remove staging in the normal way first.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$name = $stopped->scope['name'] ?? null;
		return $this->removal( $operation_id, (array) $stopped->scope['target'], $stopped->pair_id, (int) ( $stopped->scope['provision_job_id'] ?? 0 ), false, is_string( $name ) ? $name : null, true );
	}

	/**
	 * Whether a stopped removal may go on without the staging database: it stopped and could not reach that
	 * database, it is the last removal of what this live site made, and that is still there to be removed.
	 *
	 * @param Job $job Any job.
	 */
	public function can_delete_files( Job $job ): bool {
		if ( self::JOB_REMOVE !== $job->job_type || JobStatus::FAILED !== $job->status || empty( $job->metrics[ Remover::UNREACHABLE ] ) || ! $this->owns_job( $job ) ) {
			return false;
		}
		$provision_id = (int) ( $job->scope['provision_job_id'] ?? 0 );
		$last         = $provision_id > 0 ? $this->stopped_clean_up( $provision_id ) : $this->stopped_removal( $job->pair_id );
		return null !== $last && $last->id === $job->id;
	}

	/**
	 * The last removal of a staging site when it stopped, or null when there is none, it goes on or the site is gone.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function stopped_removal( int $pair_id ): ?Job {
		if ( $pair_id < 1 || null === $this->pairs->find( $pair_id ) ) {
			return null;
		}
		foreach ( $this->jobs->latest( array( self::JOB_REMOVE ), array(), $pair_id, 1 ) as $job ) {
			return JobStatus::FAILED === $job->status ? $job : null;
		}
		return null;
	}

	/**
	 * The last clean up of an unfinished provision when it stopped, or null when there is none, it goes on or it is done.
	 *
	 * @param int $provision_id Provision job.
	 */
	public function stopped_clean_up( int $provision_id ): ?Job {
		$provision = $this->job( $provision_id );
		if ( null === $provision || self::JOB_PROVISION !== $provision->job_type || JobStatus::FAILED !== $provision->status ) {
			return null;
		}
		foreach ( $this->jobs->latest( array( self::JOB_REMOVE ), array(), 0, 50 ) as $job ) {
			if ( (int) ( $job->scope['provision_job_id'] ?? 0 ) === $provision_id ) {
				return JobStatus::FAILED === $job->status ? $job : null;
			}
		}
		return null;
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
	 * @param bool                 $forget        Whether to go on without the staging database, which is gone.
	 * @throws Refusal When an approved sync or rollback exists, or a full restore is open.
	 */
	private function removal( string $operation_id, array $target, int $pair_id, int $provision_id, bool $skip_database, ?string $name = null, bool $forget = false ): Job {
		$this->require_no_full_restore();
		$approved = array();
		if ( $pair_id > 0 ) {
			$approved = $this->jobs->latest( array( DeploymentService::JOB_TYPE, DeploymentService::PACKAGE_INSTALL, \StageBridge\Kernel\Recovery\Rollback::JOB_TYPE ), array( JobStatus::READY, JobStatus::RUNNING ), $pair_id, 1 );
			Answer::sure( $this->wpdb );
		}
		if ( array() !== $approved ) {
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
			// Whoever asks for it was just found to be the owner. A copy of live made meanwhile does not go on with it.
			'owner'            => OwnerMark::of( $this->live, $this->pairs->site_uuid() ?? $operation_id ),
		);
		if ( null !== $name ) {
			$job->scope['name'] = $name;
		}
		if ( $forget ) {
			$job->scope[ Remover::FORGET ] = true;
		}
		$job = $this->jobs->create( $job );
		// Publish the removal before cancelling checks, so new planning and approvals stop.
		$this->cancel_checks( $pair_id );
		return $job;
	}

	/**
	 * Stop while a full restore of live is open: it replaces files and tables on live, StageBridge's own work on them
	 * waits. A stopped restore holds nothing up.
	 *
	 * @throws Refusal When one is.
	 */
	private function require_no_full_restore(): void {
		$open = $this->jobs->exists( array( RestorePoints::JOB_RESTORE ), DeploymentService::OPEN );
		// An unanswered question is no "none".
		Answer::sure( $this->wpdb );
		if ( $open ) {
			throw new Refusal( __( 'A full restore is in progress. Wait until it has finished.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Cancel every check and review of a pair. One that cannot be cancelled now never fails the removal.
	 *
	 * @param int $pair_id Pair ID, 0 for none.
	 */
	private function cancel_checks( int $pair_id ): void {
		if ( 0 === $pair_id ) {
			return;
		}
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
				} catch ( \Exception $e ) {
					// A lease owner or an approval may have won the race, or the database refused the write. The removal
					// is there by now, so that is no answer to the person who asked for it: execution checks the removal.
					continue;
				}
			}
		}
	}

	/**
	 * Whether this live site made a staging site. A copy of live has the pair too.
	 *
	 * @param Pair $pair Live pair.
	 * @throws \RuntimeException When that depends on the staging database and it cannot be read.
	 */
	public function owns( Pair $pair ): bool {
		return $this->owner->owns( $pair );
	}

	/**
	 * Whether this live site began a creation or a removal of a staging site.
	 *
	 * @param Job $job Provision or removal job.
	 */
	public function owns_job( Job $job ): bool {
		return $this->owner->owns_job( $job, $this->job( (int) ( $job->scope['provision_job_id'] ?? 0 ) ) );
	}

	/**
	 * Whether this site has, or let go of, a staging site that another live site seems to have made. That makes it a copy.
	 */
	public function seems_a_copy(): bool {
		try {
			foreach ( $this->pairs->all() as $pair ) {
				if ( Pair::ROLE_LIVE === $pair->role && $pair->same_host && isset( $pair->security_meta['target'] ) && ! $this->owns( $pair ) ) {
					return true;
				}
			}
			foreach ( $this->unfinished_jobs( 100 ) as $job ) {
				if ( ! $this->owns_job( $job ) ) {
					return true;
				}
			}
		} catch ( \RuntimeException $e ) {
			// Not known, which is no reason to say that it is none.
			return true;
		}
		foreach ( $this->jobs->latest( array( self::JOB_PROVISION, self::JOB_REMOVE ), array( JobStatus::COMPLETED, JobStatus::CANCELLED ), 0, PHP_INT_MAX ) as $job ) {
			if ( ! empty( $job->scope['forgotten'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Everything that reads or changes a staging site passes here first.
	 *
	 * @param Pair $pair Live pair.
	 * @throws Refusal When this live site did not make it, or the record names the folder live moved away from.
	 */
	public function require_own( Pair $pair ): void {
		if ( ! $this->owns( $pair ) ) {
			throw new Refusal( self::not_own_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( $this->left_behind( $pair ) ) {
			/* translators: %s: table prefix such as "stg_". */
			throw new Refusal( sprintf( __( 'This site moved to another folder, and StageBridge still looks for the staging site in the old one. Use Reconnect staging in the StageBridge settings first. If you began to remove this staging site before, Reconnect no longer works. Removing it again deletes its database tables, whose names start with %s. If you use it as a real site, do not do that and leave everything as it is. If the tables may go, rename the staging folder in the old place and remove staging again.', 'stagebridge' ), (string) ( $pair->security_meta['target']['prefix'] ?? '' ) ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Whether the record still names the staging folder in the folder live was copied from.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function left_behind( Pair $pair ): bool {
		return $this->owner->left_behind( $pair );
	}

	/**
	 * The same for an unfinished creation or removal.
	 *
	 * @param Job $job Provision or removal job.
	 * @throws Refusal When this live site did not begin it.
	 */
	private function require_own_job( Job $job ): void {
		if ( ! $this->owns_job( $job ) ) {
			throw new Refusal( self::not_own_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * What a person reads when a staging site seems to be another live site's.
	 */
	public static function not_own_message(): string {
		return __( 'This staging site seems to belong to another site, for example the site this one was copied from. StageBridge does not read, change or remove it from here.', 'stagebridge' );
	}

	/**
	 * What a person reads when they say that this site moved, and another site has the staging site.
	 */
	private static function used_elsewhere_message(): string {
		return __( 'Another site has this staging site too, or worked with it after this site was copied, so StageBridge leaves it with that site. If that is an old copy of this site that you no longer use, delete the StageBridge plugin there and try again.', 'stagebridge' );
	}

	/**
	 * Note that an administrator worked with a staging site from here, and where this live site is now.
	 *
	 * Called when a push or pull is approved, never by a request that only reads.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function note_use( int $pair_id ): void {
		$pair = $this->pairs->find( $pair_id );
		if ( null !== $pair && Pair::ROLE_LIVE === $pair->role && $pair->same_host && isset( $pair->security_meta['target'] ) && $this->owns( $pair ) ) {
			$this->owner->note_use( $pair );
		}
	}

	/**
	 * Take a staging site along: an administrator says that this is the site that made it, and it moved.
	 *
	 * The other staging sites that came from the same place go along too, each only when no other site has it.
	 *
	 * @param int $pair_id Live pair ID.
	 * One that was never finished cannot be claimed: nobody's work is in it, and too little is there yet to see
	 * whether the first site still has it.
	 *
	 * @throws Refusal When another live site has it, it was never finished, or staging cannot be read.
	 */
	public function claim_pair( int $pair_id ): void {
		$asked = $this->live_pair( $pair_id );
		if ( Pair::STATUS_ACTIVE !== $asked->status ) {
			throw new Refusal( self::not_own_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		if ( ! $this->is_free( $asked ) ) {
			throw new Refusal( self::used_elsewhere_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		foreach ( $this->pairs->all() as $pair ) {
			$together = $pair->id === $asked->id || OwnerMark::same( $pair->security_meta['owner'] ?? null, $asked->security_meta['owner'] ?? null );
			if ( ! $together || Pair::STATUS_ACTIVE !== $pair->status || Pair::ROLE_LIVE !== $pair->role || ! $pair->same_host || ! isset( $pair->security_meta['target'] ) ) {
				continue;
			}
			try {
				if ( $pair->id === $asked->id || $this->is_free( $pair ) ) {
					$this->owner->note_use( $pair );
				}
			} catch ( Refusal $e ) {
				// This one asks for itself.
				continue;
			}
		}
	}

	/**
	 * Whether nothing shows that another live site has a staging site.
	 *
	 * @param Pair $pair Live pair.
	 * @throws Refusal When staging cannot be read.
	 */
	private function is_free( Pair $pair ): bool {
		try {
			$target = StagingTarget::from_array( (array) $pair->security_meta['target'], $this->box );
			$db     = $target->connect();
		} catch ( \RuntimeException $e ) {
			throw new Refusal( __( 'StageBridge cannot read this staging site, so it cannot check whether another site uses it. If your site moved, use Reconnect staging in the StageBridge settings.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		try {
			return ! $this->owner->used_elsewhere( $pair, $db, $target->db_host(), $target->prefix() );
		} finally {
			$db->close();
		}
	}

	/**
	 * Whether Reconnect must ask first: the staging site it found was not made by this live site, as far as can be told.
	 *
	 * @param Pair   $pair   Live pair.
	 * @param \wpdb  $db     Database that holds the staging site.
	 * @param string $prefix Staging table prefix there.
	 */
	public function reconnect_asks( Pair $pair, \wpdb $db, string $prefix ): bool {
		if ( isset( $pair->security_meta['owner'] ) ) {
			return ! $this->owns( $pair );
		}
		return ! $this->owner->named_by( $db, $prefix, $pair->pair_uuid );
	}

	/**
	 * Refuse a Reconnect that a person confirmed when another live site has the staging site.
	 *
	 * @param Pair   $pair   Live pair.
	 * @param \wpdb  $db     Database that holds the staging site.
	 * @param string $host   Database host.
	 * @param string $prefix Staging table prefix there.
	 * @throws Refusal When another live site has it.
	 */
	public function refuse_used_elsewhere( Pair $pair, \wpdb $db, string $host, string $prefix ): void {
		if ( $this->owner->used_elsewhere( $pair, $db, $host, $prefix ) ) {
			throw new Refusal( self::used_elsewhere_message(), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * After a Reconnect: this live site is where it is now.
	 *
	 * @param Pair $pair Live pair as saved.
	 */
	public function reconnected( Pair $pair ): void {
		$this->owner->note_use( $pair );
	}

	/**
	 * Let go of a staging site that belongs to another live site. Only records on this live site are deleted.
	 *
	 * @param int $pair_id Live pair ID.
	 * @throws Refusal When it is this live site's own.
	 */
	public function forget_pair( int $pair_id ): void {
		$pair = $this->live_pair( $pair_id );
		if ( $this->owns( $pair ) ) {
			throw new Refusal( __( 'This staging site belongs to this site. Use Remove staging instead.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$this->cancel_checks( $pair->id );
		// Whatever the site this one was copied from was doing with it: that site goes on with it, not this one.
		foreach ( $this->jobs->latest( array_merge( DeploymentService::JOB_TYPES, array( \StageBridge\Kernel\Recovery\Rollback::JOB_TYPE, self::JOB_REMOVE ) ), DeploymentService::OPEN, $pair->id, PHP_INT_MAX ) as $job ) {
			$this->end_forgotten( $job );
		}
		$this->record_forgotten( (array) $pair->security_meta['target'], $pair->id, $pair->label );
		$wpdb = $this->wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE pair_id = %d', $this->schema->table( 'resources' ), $pair->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- StageBridge table.
		$this->pairs->delete( $pair->id );
		\StageBridge\Deploy\IgnoredSelfChanges::forget_pair( $pair->id );
		foreach ( $this->jobs->latest( array( self::JOB_PROVISION ), array( JobStatus::READY, JobStatus::RUNNING, JobStatus::FAILED ), 0, 100 ) as $job ) {
			if ( ( $job->scope['target']['pair_uuid'] ?? '' ) === $pair->pair_uuid ) {
				$this->end_forgotten( $job );
			}
		}
	}

	/**
	 * Let go of an unfinished creation or clean up that belongs to another live site. Only records here change.
	 *
	 * @param int $job_id Provision or removal job.
	 * @throws Refusal When it is this live site's own, or it is over.
	 */
	public function forget_job( int $job_id ): void {
		$job = $this->unfinished_job( $job_id );
		if ( $this->owns_job( $job ) ) {
			throw new Refusal( __( 'This staging site belongs to this site. Use Clean up instead.', 'stagebridge' ), Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		$pair = $this->pair_for_job( $job );
		if ( null !== $pair && Pair::ROLE_LIVE === $pair->role ) {
			$this->forget_pair( $pair->id );
			return;
		}
		$provision = $this->job( (int) ( $job->scope['provision_job_id'] ?? 0 ) );
		$this->end_forgotten( $job );
		if ( null !== $provision && JobStatus::COMPLETED !== $provision->status ) {
			$this->end_forgotten( $provision );
		}
	}

	/**
	 * A live pair of a same host staging site.
	 *
	 * @param int $pair_id Live pair ID.
	 * @throws Refusal When there is none.
	 */
	private function live_pair( int $pair_id ): Pair {
		$pair = $this->pairs->find( $pair_id );
		if ( null === $pair || Pair::ROLE_LIVE !== $pair->role || ! $pair->same_host || ! isset( $pair->security_meta['target'] ) ) {
			throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $pair;
	}

	/**
	 * A creation or removal that is not over, or that failed.
	 *
	 * @param int $job_id Job ID.
	 * @throws Refusal When there is none.
	 */
	private function unfinished_job( int $job_id ): Job {
		$job = $this->job( $job_id );
		if ( null === $job || in_array( $job->status, array( JobStatus::COMPLETED, JobStatus::CANCELLED ), true ) ) {
			throw new Refusal( __( 'This staging site does not exist.', 'stagebridge' ), Refusal::NOT_FOUND ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
		return $job;
	}

	/**
	 * End a job of a forgotten staging site on this live site.
	 *
	 * @param Job $job Job.
	 */
	private function end_forgotten( Job $job ): void {
		$job->status             = JobStatus::CANCELLED;
		$job->finished_at        = $job->finished_at ?? (int) $this->clock->now();
		$job->scope['forgotten'] = true;
		$this->jobs->save( $job );
	}

	/**
	 * Keep the name of a forgotten staging site for History, as a removal does.
	 *
	 * @param array<string, mixed> $target  Stored target.
	 * @param int                  $pair_id Pair ID.
	 * @param string               $name    Its name on live.
	 */
	private function record_forgotten( array $target, int $pair_id, string $name ): void {
		$job              = new Job( Uuid::v4(), $pair_id, '', (int) $this->clock->now() );
		$job->job_type    = self::JOB_REMOVE;
		$job->status      = JobStatus::COMPLETED;
		$job->phase       = 'done';
		$job->finished_at = (int) $this->clock->now();
		$job->scope       = array(
			'target'           => array_intersect_key( $target, array_flip( array( 'label', 'url' ) ) ),
			'pair_id'          => $pair_id,
			'provision_job_id' => 0,
			'name'             => $name,
			'forgotten'        => true,
		);
		$this->jobs->create( $job );
	}

	/**
	 * An unfinished removal, including a failed one, keeps the pair unsafe.
	 * A later completed removal settles earlier failures. No answer counts as
	 * one under way: this only ever holds work back.
	 *
	 * @param int $pair_id Pair ID.
	 */
	public function removal_blocks( int $pair_id ): bool {
		if ( array() !== $this->jobs->latest( array( self::JOB_REMOVE ), DeploymentService::OPEN, $pair_id, 1 ) || Answer::missing( $this->wpdb ) ) {
			return true;
		}
		foreach ( $this->jobs->latest( array( self::JOB_REMOVE ), array( JobStatus::FAILED, JobStatus::COMPLETED ), $pair_id, 1 ) as $job ) {
			return JobStatus::FAILED === $job->status;
		}
		return Answer::missing( $this->wpdb );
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
	 * @throws \RuntimeException When the stored passwords cannot be opened, or another live site made it (a Refusal).
	 */
	public function target_of( Pair $pair ): StagingTarget {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		if ( ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role || ! isset( $pair->security_meta['target'] ) ) {
			throw new \InvalidArgumentException( 'Only same host staging pairs stored on live have a staging site here.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->require_own( $pair );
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
	 * "owner": it is there, and another live site seems to have made it. "moved": live was copied to another
	 * folder, and the stored staging folder is the one in the old place.
	 * Reads one stored folder and opens at most one connection, which the same request reuses,
	 * and remembers the answer for the rest of the request. A server move is the usual cause.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function problem_of( Pair $pair ): ?string {
		if ( ! $pair->same_host || Pair::ROLE_LIVE !== $pair->role || ! isset( $pair->security_meta['target'] ) ) {
			return null;
		}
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
			if ( is_dir( (string) ( $pair->security_meta['target']['root'] ?? '' ) ) && ! $this->owns( $pair ) ) {
				// Quick to find again, so it is not kept: it ends as soon as the person decides.
				return 'owner';
			}
			if ( $this->left_behind( $pair ) ) {
				return 'moved';
			}
			$target = StagingTarget::from_array( (array) $pair->security_meta['target'], $this->box );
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
		} catch ( StagingFailure $e ) {
			$problem = 'database';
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
		$this->require_own( $pair );
		$target = StagingTarget::from_array( (array) ( $pair->security_meta['target'] ?? array() ), $this->box );
		return new PairSites( $pair, $target, $this->wpdb, $this->schema, $target->connect(), $this->clock );
	}

	/**
	 * Why an Undo on live does without staging before it asks staging anything, or an empty string.
	 *
	 * "away": its database could not be reached within the last minute (problem_of(), unread_reason()).
	 * "folder": folder_lost().
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function left_out( int $pair_id ): string {
		$pair = $this->row( $pair_id );
		if ( null === $pair ) {
			return '';
		}
		// Tables in live's own database are never away on their own.
		if ( Topology::DATABASE_SEPARATE === ( $pair->security_meta['target']['database'] ?? '' ) && 'database' === get_transient( self::problem_key( $pair ) ) ) {
			return 'away';
		}
		return $this->folder_lost( $pair ) ? 'folder' : '';
	}

	/**
	 * Why an Undo on live does without staging, or null when staging can be read or only refused a question that may
	 * be answered later.
	 *
	 * "away": its database cannot be connected to. "damaged": the database answered that staging's settings are gone
	 * or broken (DbError::damaged()). Asked only after a read of staging failed.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function unread_reason( int $pair_id ): ?string {
		$pair = $this->pairs->find( $pair_id );
		if ( null === $pair ) {
			return null;
		}
		$this->require_own( $pair );
		$target = StagingTarget::from_array( (array) ( $pair->security_meta['target'] ?? array() ), $this->box );
		try {
			$db = $target->connect( self::PROBE_SECONDS );
		} catch ( StagingFailure $e ) {
			// As problem_of() keeps it, so that the next requests of the Undo do not wait for a dead server.
			set_transient( self::problem_key( $pair ), 'database', self::PROBE_KEEP );
			return 'away';
		}
		$db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $target->prefix() . 'options', 'siteurl' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One indexed read that tells a broken table from a refused question.
		return Database\DbError::damaged( Database\DbError::code( $db ) ) ? 'damaged' : null;
	}

	/**
	 * Whether the folder of a staging site is gone, or may be another site's by now: it holds files and not this
	 * staging site's mark, or a wp-config.php that names another database or table prefix. Reads the folder only,
	 * and changes nothing.
	 *
	 * @param Pair $pair Live pair.
	 */
	public function folder_lost( Pair $pair ): bool {
		$target = (array) ( $pair->security_meta['target'] ?? array() );
		$stored = (string) ( $target['root'] ?? '' );
		$root   = '' === $stored ? false : realpath( $stored );
		if ( false === $root || ! is_dir( $root . '/wp-content' ) ) {
			return true;
		}
		try {
			return null !== ( new StagingFolder( $root, $this->live, new NativeFilesystem() ) )->not_of( $pair->pair_uuid )
				|| StagingConfigFile::OTHER === ( new StagingConfigFile( $root ) )->against( (string) ( $target['db_name'] ?? '' ), (string) ( $target['prefix'] ?? '' ) );
		} catch ( \Exception $e ) {
			// It is or touches a folder of live, or cannot be listed: never taken for staging's own.
			return true;
		}
	}

	/**
	 * Whether there is any site folder where a staging site is, its own or another site's by now.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function folder_there( int $pair_id ): bool {
		$pair = $this->row( $pair_id );
		$root = null === $pair ? '' : (string) ( $pair->security_meta['target']['root'] ?? '' );
		return '' !== $root && is_dir( $root . '/wp-content' );
	}

	/**
	 * What a person reads when the folder of a staging site is not known to be its own any more (folder_lost()), or
	 * null when it is.
	 *
	 * @param int $pair_id Live pair ID.
	 */
	public function folder_problem( int $pair_id ): ?string {
		$pair = $this->row( $pair_id );
		if ( null === $pair || ! $this->folder_lost( $pair ) ) {
			return null;
		}
		return __( 'StageBridge could not make sure that the folder of this staging site is still its own, so it stopped before writing there. The folder may be gone, another site may be in it, or its hidden file .stagebridge-staging.json is missing. If it is your staging site, use Reconnect staging in the StageBridge settings.', 'stagebridge' );
	}

	/**
	 * Refuse to work with such a staging site.
	 *
	 * @param int $pair_id Live pair ID.
	 * @throws Refusal When the folder is gone or may be another site's.
	 */
	public function require_folder( int $pair_id ): void {
		$problem = $this->folder_problem( $pair_id );
		if ( null !== $problem ) {
			throw new Refusal( $problem, Refusal::CONFLICT ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as JSON and escaped where shown.
		}
	}

	/**
	 * Both sites for an Undo on live while staging cannot be read (PairSites::for_undo_on_live()).
	 *
	 * @param int      $pair_id  Live pair ID.
	 * @param callable $settings Reads the settings of the pull by plugin or theme.
	 * @throws \InvalidArgumentException When the pair is unknown.
	 */
	public function sites_for_undo_on_live( int $pair_id, callable $settings ): PairSites {
		$pair = $this->pairs->find( $pair_id );
		if ( null === $pair ) {
			throw new \InvalidArgumentException( 'Unknown pair.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer facing, never rendered as HTML.
		}
		$this->require_own( $pair );
		$target = StagingTarget::from_array( (array) ( $pair->security_meta['target'] ?? array() ), $this->box );
		return PairSites::for_undo_on_live( $pair, $target, $this->wpdb, $this->schema, $this->clock, $settings );
	}

	/**
	 * Folders and table keys used by staging sites and unfinished staging jobs. Public for the provisioner only.
	 *
	 * A provision that failed after its database step started still holds its table prefix until it is
	 * cleaned up, so no new staging site gets the same one. It does not hold its folder: the folder's
	 * marker names the staging site it belongs to.
	 *
	 * @param int $exclude_job Job to leave out.
	 * @return list<string>
	 * @throws DatabaseFailure When the database did not answer.
	 */
	public function busy( int $exclude_job ): array {
		$busy  = array();
		$pairs = $this->pairs->all();
		// Without an answer another staging site's folder or tables would look free, or like a part of this one.
		Answer::sure( $this->wpdb );
		foreach ( $pairs as $pair ) {
			if ( isset( $pair->security_meta['target'] ) ) {
				$busy = array_merge( $busy, self::keys( (array) $pair->security_meta['target'] ) );
			}
		}

		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state.
			$wpdb->prepare(
				'SELECT id, status, scope, metrics FROM %i WHERE job_type IN (%s, %s) AND status NOT IN (%s, %s) AND NOT (job_type = %s AND status = %s) AND id <> %d',
				$this->schema->table( 'jobs' ),
				self::JOB_PROVISION,
				self::JOB_REMOVE,
				JobStatus::COMPLETED,
				JobStatus::CANCELLED,
				self::JOB_REMOVE,
				JobStatus::FAILED,
				$exclude_job
			),
			ARRAY_A
		);
		Answer::sure( $wpdb );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$scope = json_decode( (string) $row['scope'], true );
			if ( ! is_array( $scope ) || ! isset( $scope['target'] ) || ! is_array( $scope['target'] ) ) {
				continue;
			}
			if ( JobStatus::FAILED === $row['status'] ) {
				if ( self::reached_database( (string) $row['metrics'] ) ) {
					unset( $scope['target']['root'] );
					$busy = array_merge( $busy, self::keys( $scope['target'] ) );
				}
				continue;
			}
			$busy = array_merge( $busy, self::keys( $scope['target'] ) );
		}
		return array_values( array_unique( $busy ) );
	}

	/**
	 * Record which tables an unfinished provision made when 2.3.0 or earlier began it, once and before it is saved again.
	 *
	 * @param Job $job Unfinished job, changed in place.
	 */
	private function note_older_provision( Job $job ): void {
		if ( self::JOB_PROVISION !== $job->job_type || empty( $job->metrics['database_started'] ) || isset( $job->metrics[ Provisioner::MADE_TABLES ] ) ) {
			return;
		}
		$wpdb  = $this->wpdb;
		$saved = $wpdb->get_var( $wpdb->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $this->schema->table( 'jobs' ), $job->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state.
		Provisioner::note_made_tables( $job, $this->live->table_prefix(), is_string( $saved ) ? (int) UtcDatetime::parse( $saved ) : 0 );
	}

	/**
	 * What a stopped provision can have made in the database, or null when no table can be told to be its own.
	 *
	 * Null when another staging site, or a provision started later that reached its database step, has the
	 * same table prefix in a database of the same name. A prefix is only given when no table carries it,
	 * so this provision had left none by then (2.3.0 and earlier gave a failed provision's prefix again).
	 * The database host is left out, as one server can be written in more than one way.
	 *
	 * @param int $provision_id Provision job.
	 * @return array{from: int, until: int, tables: array<string, int>|null}|null First and last second it worked, and the tables it recorded and when.
	 */
	private function provision_record( int $provision_id ): ?array {
		$provision = $this->job( $provision_id );
		Answer::sure( $this->wpdb );
		if ( null === $provision || self::JOB_PROVISION !== $provision->job_type || null === $provision->started_at || null === $provision->finished_at ) {
			return null;
		}
		$target = (array) ( $provision->scope['target'] ?? array() );
		$tables = static function ( array $target ): string {
			return strtolower( (string) ( $target['db_name'] ?? '' ) . '/' . (string) ( $target['prefix'] ?? '' ) );
		};
		$pairs  = $this->pairs->all();
		Answer::sure( $this->wpdb );
		foreach ( $pairs as $pair ) {
			if ( ( $target['pair_uuid'] ?? '' ) !== $pair->pair_uuid && $tables( (array) ( $pair->security_meta['target'] ?? array() ) ) === $tables( $target ) ) {
				return null;
			}
		}
		$wpdb = $this->wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT scope, metrics FROM %i WHERE job_type = %s AND id > %d', $this->schema->table( 'jobs' ), self::JOB_PROVISION, $provision->id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live job state.
		Answer::sure( $wpdb );
		foreach ( (array) $rows as $row ) {
			$scope = json_decode( (string) $row['scope'], true );
			if ( $tables( (array) ( $scope['target'] ?? array() ) ) === $tables( $target ) && self::reached_database( (string) $row['metrics'] ) ) {
				return null;
			}
		}
		$made = $provision->metrics[ Provisioner::MADE_TABLES ] ?? null;
		return array(
			'from'   => $provision->started_at,
			'until'  => (int) ( $provision->metrics[ Provisioner::MADE_UNTIL ] ?? $provision->finished_at ),
			'tables' => is_array( $made ) ? array_map( 'intval', $made ) : null,
		);
	}

	/**
	 * Whether a provision's stored metrics say its database step started.
	 *
	 * @param string $metrics Stored metrics.
	 */
	private static function reached_database( string $metrics ): bool {
		$metrics = json_decode( $metrics, true );
		return is_array( $metrics ) && ! empty( $metrics['database_started'] );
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
