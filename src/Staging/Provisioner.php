<?php
/**
 * The provisioning job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Files\Exclusions;
use StageBridge\Files\NativeFilesystem;
use StageBridge\Files\SiteFiles;
use StageBridge\Files\TransferPolicy;
use StageBridge\Files\WpFilesystem;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\Kernel\LinkedFilesCheck;
use StageBridge\Recovery\RecoverySettings;
use StageBridge\Staging\Cloning\CopyPlan;
use StageBridge\Staging\Cloning\DatabaseCloner;
use StageBridge\Staging\Cloning\Replacements;
use StageBridge\Staging\Cloning\TreeCopier;
use StageBridge\Staging\Configure\SafetyProfile;
use StageBridge\Staging\Configure\StagingCompanions;
use StageBridge\Staging\Configure\StagingConfigurator;
use StageBridge\Staging\Configure\StagingGuard;
use StageBridge\Staging\Configure\StagingWriter;
use StageBridge\Staging\Database\DatabaseDetector;
use StageBridge\Staging\Preflight\Host;
use StageBridge\Staging\Preflight\Preflight;
use StageBridge\Staging\Preflight\PreflightReport;
use StageBridge\Staging\Reconnect\WpConfigReader;
use StageBridge\Storage\ProtectedStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Section 17: preflight, staging files, staging database, environment
 * transformation and safety profile, StageBridge state and the local pair,
 * matching identities and the first baseline, verification, commit.
 *
 * Each call does one request's worth of work and leaves its position in the
 * job. Every phase can run again after a request died before saving: the
 * file and database copies continue from what staging already holds, files
 * and settings are rewritten whole, the pair is found by its UUID, and the
 * baseline is replaced entry by entry.
 *
 * Live is only read, except for StageBridge's own tables: the job, the pair,
 * and the live identities and baseline of the new pair.
 */
final class Provisioner {

	/**
	 * Phases in order.
	 */
	public const PHASES = array( 'preflight', 'files', 'database', 'configure', 'pair', 'seed', 'verify' );

	/**
	 * Live site.
	 *
	 * @var LiveEnvironment
	 */
	private $live;

	/**
	 * Live database.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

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
	 * Live pairs.
	 *
	 * @var PairStore
	 */
	private $pairs;

	/**
	 * Folders and table keys of other staging sites, without one job.
	 *
	 * @var callable(int): list<string>
	 */
	private $busy;

	/**
	 * Builds the sites of a pair.
	 *
	 * @var callable(Pair): PairSites
	 */
	private $sites;

	/**
	 * Saves the job part way during run(), when the caller gave a way.
	 *
	 * @var (callable(Job): void)|null
	 */
	private $save;

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment             $live  Live site.
	 * @param \wpdb                       $wpdb  Live database.
	 * @param Clock                       $clock Clock.
	 * @param Host                        $host  Host facts.
	 * @param SecretBox                   $box   Credential box.
	 * @param PairStore                   $pairs Live pairs.
	 * @param callable(int): list<string> $busy  Other staging sites' folders and table keys.
	 * @param callable(Pair): PairSites   $sites Builds the sites of a pair.
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Clock $clock, Host $host, SecretBox $box, PairStore $pairs, callable $busy, callable $sites ) {
		$this->live  = $live;
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->host  = $host;
		$this->box   = $box;
		$this->pairs = $pairs;
		$this->busy  = $busy;
		$this->sites = $sites;
	}

	/**
	 * Work on a running job until the budget is spent, it fails or it completes.
	 *
	 * @param Job                        $job    Job, changed in place.
	 * @param StepBudget                 $budget Budget of this request.
	 * @param (callable(Job): void)|null $save  Saves the job part way, before work that could end PHP.
	 * @throws StagingFailure When a phase cannot continue.
	 */
	public function run( Job $job, StepBudget $budget, ?callable $save = null ): void {
		$this->save = $save;
		$target     = StagingTarget::from_array( (array) ( $job->scope['target'] ?? array() ), $this->box );

		while ( ! $budget->exhausted() ) {
			if ( ! $this->phase( $job, $target, $budget ) ) {
				continue;
			}

			$next = array_search( $job->phase, self::PHASES, true );
			if ( false === $next || ! isset( self::PHASES[ $next + 1 ] ) ) {
				$this->commit( $job );
				return;
			}
			$job->phase  = self::PHASES[ $next + 1 ];
			$job->cursor = array();
		}
	}

	/**
	 * Run part of the current phase. Returns whether the phase is finished.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When the phase cannot continue.
	 */
	private function phase( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		switch ( $job->phase ) {
			case 'preflight':
				return $this->preflight( $job, $target, $budget );
			case 'files':
				return $this->files( $job, $target, $budget );
			case 'database':
				return $this->database( $job, $target, $budget );
			case 'configure':
				return $this->configure( $job, $target, $budget );
			case 'pair':
				return $this->pair( $job, $target, $budget );
			case 'seed':
				return $this->seed( $job, $budget );
			case 'verify':
				return $this->verify( $job, $target, $budget );
		}
		throw new StagingFailure( __( 'The staging job is in an unknown state.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
	}

	/**
	 * Run the checks, measure the files, check the disk. Nothing is written,
	 * except the separate database when the preflight decided to create it:
	 * that happens only once every other check passed, and the database
	 * checks then run again against it.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function preflight( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$preflight = new Preflight( $this->live, $this->wpdb, $this->host );

		if ( empty( $job->cursor['checked'] ) ) {
			$report                    = $preflight->run( $target, ( $this->busy )( $job->id ) );
			$job->metrics['preflight'] = $report->to_array();
			$budget->done();
			if ( ! $report->passed() ) {
				$this->fail_preflight( $report );
			}
			$job->cursor['checked'] = true;
			return false;
		}

		$copier                 = $this->copier( $target, new NativeFilesystem() );
		$job->cursor['measure'] = $copier->measure( (array) ( $job->cursor['measure'] ?? array() ), $budget );
		if ( empty( $job->cursor['measure']['finished'] ) ) {
			return false;
		}

		$report = PreflightReport::from_array( (array) ( $job->metrics['preflight'] ?? array() ) );
		$preflight->disk( $report, $target, (int) $job->cursor['measure']['bytes'] );
		$job->metrics['preflight'] = $report->to_array();
		$job->metrics['measured']  = array(
			'files' => (int) $job->cursor['measure']['files'],
			'bytes' => (int) $job->cursor['measure']['bytes'],
		);
		if ( ! $report->passed() ) {
			$this->fail_preflight( $report );
		}

		if ( $target->creates_database() && empty( $job->metrics['database_created'] ) ) {
			DatabaseDetector::create( $target, $this->live );
			$job->metrics['database_created'] = $target->db_name();

			$disk   = $report->get( 'disk_space' );
			$report = $preflight->run( $target, ( $this->busy )( $job->id ) );
			if ( null !== $disk ) {
				$report->add( $disk->id, $disk->status, $disk->message );
			}
			$job->metrics['preflight'] = $report->to_array();
			if ( ! $report->passed() ) {
				$this->fail_preflight( $report );
			}
		}
		return true;
	}

	/**
	 * Create and mark the staging folder, then copy the files.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When the folder is not empty or not ours.
	 */
	private function files( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( empty( $job->cursor['folder'] ) ) {
			$folder = new StagingFolder( $target->root(), $this->live, new NativeFilesystem() );
			$marker = $folder->marker();
			if ( null !== $marker && $marker['pair_uuid'] === $target->pair_uuid() ) {
				$created = $marker['created_dir'];
			} else {
				if ( ! $folder->is_empty() ) {
					throw new StagingFailure( __( 'The staging folder is no longer empty, so StageBridge stopped before writing anything there.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
				}
				$created = $folder->create();
				$folder->write_marker( $target->pair_uuid(), $created );
			}
			$job->metrics['created_dir'] = $created;
		}
		// Before anything is copied, and again on every request until configure: no request to the
		// staging folder may run WordPress before staging is ready (StagingGuard).
		$this->install_guard( $target );
		$job->cursor['folder'] = true;

		$copier = $this->copier( $target, $this->writer( $target ), TransferPolicy::defaults()->chunk_bytes(), $this->replacements( $target ) );
		$copier->hand_over(
			function ( array $copied ) use ( $job ): void {
				$this->save_copy_hashes( $job, $copied );
			},
			CopyHashes::PART_ENTRIES
		);
		$job->cursor['copy'] = $copier->copy( (array) ( $job->cursor['copy'] ?? array() ), $budget );
		$this->save_copy_hashes( $job, $copier->copied() );
		if ( empty( $job->cursor['copy']['finished'] ) ) {
			return false;
		}

		// The last second a copied file was put in place: code on staging may run only from a later one (configure()).
		$job->metrics['copied_until'] = time();
		$job->metrics['copied']       = array(
			'files'     => (int) $job->cursor['copy']['files'],
			'bytes'     => (int) $job->cursor['copy']['bytes'],
			'skipped'   => (array) $job->cursor['copy']['skipped'],
			'generated' => (array) ( $job->cursor['copy']['generated'] ?? array() ),
		);
		return true;
	}

	/**
	 * Copy the live tables into the staging database, transformed for staging.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function database( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$job->metrics['database_started'] = true;
		$this->install_guard( $target );

		$db = $target->connect();
		try {
			$cloner               = new DatabaseCloner( $this->wpdb, $this->live->table_prefix(), $db, $target, $this->replacements( $target ) );
			$save                 = $this->save;
			$job->cursor['clone'] = $cloner->copy(
				(array) ( $job->cursor['clone'] ?? array() ),
				$budget,
				null === $save ? null : static function ( array $cursor ) use ( $job, $save ): void {
					// Only the copy position changes; the job itself is saved as it stands.
					$kept                 = $job->cursor['clone'] ?? null;
					$job->cursor['clone'] = $cursor;
					$save( $job );
					$job->cursor['clone'] = $kept;
				}
			);
		} finally {
			$db->close();
		}

		if ( empty( $job->cursor['clone']['finished'] ) ) {
			return false;
		}
		$job->metrics['tables'] = array(
			'names' => array_values( (array) $job->cursor['clone']['tables'] ),
			'rows'  => (int) $job->cursor['clone']['rows'],
		);
		if ( array() !== (array) ( $job->cursor['clone']['skipped'] ?? array() ) ) {
			$job->metrics['skipped_rows'] = (array) $job->cursor['clone']['skipped'];
		}
		return true;
	}

	/**
	 * Environment transformation, safety profile and StageBridge tables on staging.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function configure( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		// Until configure writes wp-config.php, staging's WordPress cannot run: the guard answers every
		// request (StagingGuard), and the copy rewrites no file in place. From this second on, code on
		// staging may rewrite files, so only a copied file whose change time is older keeps the copy's
		// hash (CopyHashes). The guard was written earlier and serves nothing, so it never counts here.
		if ( ! isset( $job->metrics['served_from'] ) ) {
			$copied = (int) ( $job->metrics['copied_until'] ?? 0 );
			if ( time() <= $copied ) {
				// At most once and under a second: wp-config.php is written in a later second than any copied file.
				usleep( (int) max( 0, ( $copied + 1 - microtime( true ) ) * 1000000 ) + 1000 );
			}
			$job->metrics['served_from'] = time();
		}
		$db = $target->connect();
		try {
			$configurator = new StagingConfigurator( $this->live, $target, $db, $this->writer( $target ), $this->wpdb );
			// The settings first: write_files() lifts the guard last, once everything else is in place.
			$configurator->configure_database( SafetyProfile::settings( $target, $this->live->home() ) );
			$configurator->write_files();
			// Kept once each, since configure can run again after a request that died.
			$warnings = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			foreach ( $configurator->warnings() as $warning ) {
				if ( ! in_array( $warning, $warnings, true ) ) {
					$warnings[] = $warning;
				}
			}
			if ( array() !== $warnings ) {
				$job->metrics['warnings'] = $warnings;
			}
		} finally {
			$db->close();
		}
		$budget->done();
		return true;
	}

	/**
	 * Create the live pair and its mirror row on staging.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function pair( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$live_uuid    = (string) $job->scope['live_site_uuid'];
		$staging_uuid = (string) $job->scope['staging_site_uuid'];

		$pair                = new Pair( $target->pair_uuid(), $live_uuid, $staging_uuid, Pair::ROLE_LIVE );
		$pair->label         = $target->label();
		$pair->topology      = $target->topology_code();
		$pair->peer_url      = $target->url();
		$pair->same_host     = true;
		$pair->status        = Pair::STATUS_PROVISIONING;
		$pair->capabilities  = array(
			'same_host'      => true,
			'file_locations' => array( 'uploads', 'plugins', 'themes', 'mu-plugins' ),
		);
		$pair->security_meta = array( 'target' => $target->to_array( $this->box ) );
		$pair                = $this->pairs->insert( $pair );

		$db = $target->connect();
		try {
			$mirror            = new Pair( $target->pair_uuid(), $staging_uuid, $live_uuid, Pair::ROLE_STAGING );
			$mirror->label     = $target->label();
			$mirror->topology  = $target->topology_code();
			$mirror->peer_url  = $this->live->home();
			$mirror->same_host = true;
			$mirror->status    = Pair::STATUS_ACTIVE;
			$mirror            = ( new PairStore( $db, new Schema( $target->prefix(), '' ), $this->clock ) )->insert( $mirror );
		} finally {
			$db->close();
		}

		$pair->security_meta['staging_pair_id'] = $mirror->id;
		$this->pairs->save( $pair );
		( new PairLinkSecret( $this->box, $this->pairs ) )->ensure( $pair, $target, $this->live->table_prefix(), true );
		// Companion plugins that are active on live go to staging with the first copy.
		$fs = $this->writer( $target );
		( new StagingCompanions( $this->live ) )->sync( $pair, $target, new StagingWriter( $target->root(), $fs ), $fs );
		$job->metrics['pair_id'] = $pair->id;
		$budget->done();
		return true;
	}

	/**
	 * Matching identities and the first baseline.
	 *
	 * @param Job        $job    Job.
	 * @param StepBudget $budget Budget.
	 * @throws StagingFailure When the pair is missing.
	 */
	private function seed( Job $job, StepBudget $budget ): bool {
		$pair = $this->pairs->find( (int) ( $job->metrics['pair_id'] ?? 0 ) );
		if ( null === $pair ) {
			throw new StagingFailure( __( 'The new pair is missing.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}

		$sites = ( $this->sites )( $pair );
		$parts = (int) ( $job->metrics['copy_hash_parts'] ?? 0 );
		if ( (int) ( $job->cursor['copy_hashes'] ?? 0 ) < $parts ) {
			// Hashes the copy took go into the staging index before the first scan reads it.
			$index    = new SiteFiles( $sites->staging_files(), $budget->work_budget(), TransferPolicy::defaults()->chunk_bytes() );
			$live_idx = new SiteFiles( $sites->live_files(), $budget->work_budget(), TransferPolicy::defaults()->chunk_bytes() );
			$save     = $this->save;
			$before   = (int) ( $job->metrics['copy_hashes_read'] ?? 0 );
			$progress = static function ( int $part, int $entry, int $read ) use ( $job, $save, $before ): void {
				// Saved after every group, so a request that dies never records a group twice.
				$job->cursor['copy_hashes']       = $part;
				$job->cursor['copy_hash_entry']   = $entry;
				$job->metrics['copy_hashes_read'] = $before + $read;
				if ( null !== $save ) {
					$save( $job );
				}
			};
			$this->copy_hashes( $job )->import( (int) ( $job->cursor['copy_hashes'] ?? 0 ), (int) ( $job->cursor['copy_hash_entry'] ?? 0 ), $parts, $sites->staging_files(), $index, $budget, $progress, $sites->live_files(), $live_idx );
			$index->flush();
			$live_idx->flush();
			if ( $job->cursor['copy_hashes'] < $parts ) {
				$sites->staging_db()->close();
				return false;
			}
		}
		$seeder      = new PairSeeder( $sites, $budget->work_budget(), $job->id );
		$job->cursor = $seeder->seed( $job->cursor, $budget );
		$sites->staging_db()->close();

		if ( empty( $job->cursor['finished'] ) ) {
			return false;
		}
		$job->metrics['seeded']      = (array) $job->cursor['seeded'];
		$job->metrics['seed_hashed'] = (array) ( $job->cursor['hashed'] ?? array() );
		return true;
	}

	/**
	 * Check the staging site is complete and kept apart from live, then
	 * that its home page and recently changed pages load their files.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When something is wrong.
	 */
	private function verify( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( empty( $job->cursor['verified'] ) ) {
			$this->verify_site( $job, $target );
			$job->cursor['verified'] = true;
			$budget->done();
			return false;
		}
		return $this->check_pages( $job, $budget );
	}

	/**
	 * Open the staging home page and recently changed pages once and check
	 * their local files load. Never fails the job: what is missing, or why
	 * the check was skipped, goes into the job's notes.
	 *
	 * @param Job        $job    Job.
	 * @param StepBudget $budget Budget.
	 * @throws StagingFailure When the pair is missing.
	 */
	private function check_pages( Job $job, StepBudget $budget ): bool {
		$pair = $this->pairs->find( (int) ( $job->metrics['pair_id'] ?? 0 ) );
		if ( null === $pair ) {
			throw new StagingFailure( __( 'The new pair is missing.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$sites = ( $this->sites )( $pair );
		try {
			$done = LinkedFilesCheck::pages(
				$job,
				$sites->staging_pages(),
				$sites->staging_save_events(),
				static function () use ( $budget ): bool {
					$budget->done();
					return ! $budget->exhausted();
				},
				microtime( true ) + ( $budget->seconds_left() ?? LinkedFilesCheck::DEFAULT_SECONDS ),
				$this->save
			);
		} finally {
			$sites->staging_db()->close();
		}
		$budget->done();
		return $done;
	}

	/**
	 * Check the staging files, options and tables are in place.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @throws StagingFailure When something is wrong.
	 */
	private function verify_site( Job $job, StagingTarget $target ): void {
		$root     = $target->root();
		$problems = array();
		$details  = array();

		foreach ( array( 'wp-config.php', '.htaccess', StagingFolder::MARKER, 'wp-content/mu-plugins/' . SafetyProfile::FILE ) as $file ) {
			if ( ! is_file( $root . '/' . $file ) ) {
				/* translators: %s: file name. */
				$problems[] = sprintf( __( '%s is missing on staging.', 'stagebridge' ), $file );
			}
		}
		foreach ( array( 'index.php', 'wp-load.php', 'wp-settings.php' ) as $file ) {
			if ( is_file( $this->live->root() . '/' . $file ) && ! is_file( $root . '/' . $file ) ) {
				/* translators: %s: file name. */
				$problems[] = sprintf( __( '%s is missing on staging.', 'stagebridge' ), $file );
			}
		}
		$guard = $this->guard( $target );
		foreach ( StagingGuard::FILES as $file ) {
			if ( $guard->is_guard( $file ) ) {
				/* translators: %s: file name. */
				$problems[] = sprintf( __( 'The staging %s is still the placeholder StageBridge writes while it prepares staging.', 'stagebridge' ), $file );
			}
		}

		$db = $target->connect();
		try {
			$options = $target->prefix() . 'options';
			foreach ( array( 'home', 'siteurl' ) as $name ) {
				if ( $target->url() !== $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $options, $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
					/* translators: %s: option name. */
					$problems[] = sprintf( __( 'The staging %s setting does not point at staging.', 'stagebridge' ), $name );
				}
			}
			if ( '' !== (string) $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $options, 'upload_path' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging options table.
				$problems[] = __( 'The staging uploads folder setting was not reset.', 'stagebridge' );
			}

			$cloner = new DatabaseCloner( $this->wpdb, $this->live->table_prefix(), $db, $target, $this->replacements( $target ) );
			foreach ( (array) ( $job->metrics['tables']['names'] ?? array() ) as $table ) {
				$name = $cloner->staging_name( (string) $table );
				if ( $name !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $name ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
					$problems[] = __( 'A staging database table is missing.', 'stagebridge' );
					$details[]  = 'Missing staging table: ' . $name . '.';
				}
			}
			$pairs_table = ( new Schema( $target->prefix(), '' ) )->table( 'pairs' );
			if ( $pairs_table !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $pairs_table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
				$problems[] = __( 'StageBridge tables are missing on staging.', 'stagebridge' );
			}
		} finally {
			$db->close();
		}

		if ( array() !== $problems ) {
			throw new StagingFailure( implode( ' ', array_unique( $problems ) ), implode( ' ', $details ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Mark the pair active with its baseline and complete the job.
	 *
	 * @param Job $job Job.
	 * @throws StagingFailure When the pair is missing.
	 */
	private function commit( Job $job ): void {
		$pair = $this->pairs->find( (int) ( $job->metrics['pair_id'] ?? 0 ) );
		if ( null === $pair ) {
			throw new StagingFailure( __( 'The new pair is missing.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$pair->security_meta['identity_types'] = array_keys( (array) ( $job->metrics['seeded'] ?? array() ) );
		$pair->status                          = Pair::STATUS_ACTIVE;
		$pair->baseline_job_id                 = $job->id;
		$pair->baseline_at                     = (int) $this->clock->now();
		$this->pairs->save( $pair );

		$job->status      = JobStatus::COMPLETED;
		$job->phase       = 'done';
		$job->cursor      = array();
		$job->finished_at = (int) $this->clock->now();
	}

	/**
	 * Stop the job because the preflight failed. Nothing was written.
	 *
	 * @param PreflightReport $report Report.
	 * @throws StagingFailure Always.
	 */
	private function fail_preflight( PreflightReport $report ): void {
		$messages = array();
		foreach ( $report->failures() as $check ) {
			$messages[] = $check->message;
		}
		throw new StagingFailure( implode( ' ', $messages ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
	}

	/**
	 * Keep the hashes one copy request took, for seeding. They only save
	 * work: when they cannot be kept, seeding hashes those files itself.
	 *
	 * @param Job                                                                                                          $job    Job.
	 * @param list<array{path: string, sig: list<int>, hash: string, live?: array{file: string, sig: list<int>, at: int}}> $copied Files put in place by this request.
	 */
	private function save_copy_hashes( Job $job, array $copied ): void {
		if ( array() === $copied ) {
			return;
		}
		$part = (int) ( $job->metrics['copy_hash_parts'] ?? 0 );
		try {
			$this->copy_hashes( $job )->save( $part, $copied );
			$job->metrics['copy_hash_parts']   = $part + 1;
			$job->metrics['copy_hashes_saved'] = (int) ( $job->metrics['copy_hashes_saved'] ?? 0 ) + count( $copied );
		} catch ( \Exception $e ) {
			unset( $e );
		}
	}

	/**
	 * Hashes the copy of this job took, in live's protected storage.
	 *
	 * @param Job $job Job.
	 */
	private function copy_hashes( Job $job ): CopyHashes {
		$storage = ProtectedStorage::for_current_site( new NativeFilesystem(), $this->clock );
		$storage->set_quota( RecoverySettings::quota() );
		return new CopyHashes( $storage, $job->id, (int) ( $job->metrics['served_from'] ?? 0 ) );
	}

	/**
	 * File copier for this staging site.
	 *
	 * @param StagingTarget                 $target     Staging site.
	 * @param \StageBridge\Files\Filesystem $writer     Filesystem staging is written through.
	 * @param int                           $hash_chunk Chunk size of the content hashes to take while copying, 0 for none.
	 * @param Replacements|null             $rewrite    Rewriting for generated text files, null when only measuring.
	 */
	private function copier( StagingTarget $target, \StageBridge\Files\Filesystem $writer, int $hash_chunk = 0, ?Replacements $rewrite = null ): TreeCopier {
		$others = array_values(
			array_filter(
				( $this->busy )( 0 ),
				static function ( string $entry ) use ( $target ): bool {
					return '' !== $entry && '/' === $entry[0] && $entry !== $target->root();
				}
			)
		);
		$plan   = CopyPlan::for_live( $this->live, $target->root(), Exclusions::filtered(), $others );
		return new TreeCopier( $plan, new NativeFilesystem(), $writer, TreeCopier::CHUNK_BYTES, $hash_chunk, $rewrite );
	}

	/**
	 * The guard that keeps the staging folder from running WordPress until configure has finished.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private function guard( StagingTarget $target ): StagingGuard {
		return new StagingGuard( $target->root(), $this->writer( $target ) );
	}

	/**
	 * Put the guard in place, keeping the real wp-config.php a configure request wrote before it died unsaved.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private function install_guard( StagingTarget $target ): void {
		$this->guard( $target )->install(
			false,
			static function ( string $contents ) use ( $target ): bool {
				// Only configure knows all of these, the staging database password included.
				$read = WpConfigReader::read( $contents );
				$want = array(
					'db_name'      => $target->db_name(),
					'db_user'      => $target->db_user(),
					'db_password'  => $target->db_password(),
					'db_host'      => $target->db_host(),
					'table_prefix' => $target->prefix(),
				);
				foreach ( $want as $key => $value ) {
					if ( ! isset( $read['values'][ $key ] ) || ! hash_equals( $value, $read['values'][ $key ] ) ) {
						return false;
					}
				}
				return false !== strpos( $contents, "define( 'STAGEBRIDGE_STAGING', " . var_export( $target->pair_uuid(), true ) . ' );' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- The literal WpConfig writes.
			}
		);
	}

	/**
	 * Filesystem for writing inside the staging folder, through WP_Filesystem.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private function writer( StagingTarget $target ): WpFilesystem {
		return new WpFilesystem( array( $target->root() ) );
	}

	/**
	 * URL and path rewriting from live to this staging site.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private function replacements( StagingTarget $target ): Replacements {
		$root = $target->root();
		return new Replacements(
			$this->live->home(),
			$target->url(),
			array(
				$this->live->root()        => $root,
				$this->live->content_dir() => $root . '/wp-content',
				$this->live->uploads_dir() => $root . '/wp-content/uploads',
			)
		);
	}
}
