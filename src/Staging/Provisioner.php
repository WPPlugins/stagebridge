<?php
/**
 * The provisioning job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Database\SureOption;
use StageBridge\Files\Exclusions;
use StageBridge\Files\Filesystem;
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
use StageBridge\Staging\Database\DatabaseHost;
use StageBridge\Staging\Database\MadeTables;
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
	 * Job metric with the tables this job made in the staging database and when, each saved before
	 * the table is made (MadeTables). The clean up of an unfinished creation drops no other table
	 * (Remover), and a creation goes on only while they are its own. Jobs that 2.3.0 or earlier ended
	 * do not have it.
	 */
	public const MADE_TABLES = 'made_tables';

	/**
	 * Job metric with the time 2.3.0 or earlier last saved a job it did not end: its tables are not newer.
	 */
	public const MADE_UNTIL = 'made_until';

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

		if ( in_array( $job->phase, array( 'seed', 'verify' ), true ) ) {
			// Once a request: the phases before these check it themselves.
			$this->require_own_site( $job, $target );
		}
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
	 * @throws StagingFailure When the live password would go to a server that is not live's own.
	 */
	private function preflight( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( '1' === (string) ( $job->scope['request']['db_live_password'] ?? '' ) && ! DatabaseHost::same( $target->db_host(), $this->live->db_host() ) ) {
			// A job started by an earlier version, before its first connection.
			throw new StagingFailure( DatabaseHost::refusal( $this->live ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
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
			$folder = new StagingFolder( $target->root(), $this->live, new HeldFilesystem( new NativeFilesystem(), $budget ) );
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
		} else {
			$this->require_own_folder( $target );
		}
		// Before anything is copied, and again on every request until configure: no request to the
		// staging folder may run WordPress before staging is ready (StagingGuard).
		$this->install_guard( $target, $budget );
		$job->cursor['folder'] = true;

		$copier = $this->copier( $target, $this->writer( $target, $budget ), TransferPolicy::defaults()->chunk_bytes(), $this->replacements( $target ) );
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
		$left_out                     = self::left_out_note( array_map( 'strval', (array) ( $job->cursor['copy']['left_out'] ?? array() ) ), (int) ( $job->cursor['copy']['left_out_count'] ?? 0 ) );
		if ( '' !== $left_out ) {
			$job->metrics['warnings'] = array_values( array_unique( array_merge( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ), array( $left_out ) ) ) );
		}
		return true;
	}

	/**
	 * What to tell the person about private files on live that were not copied, or an empty string.
	 *
	 * @param string[] $names First names found.
	 * @param int      $count How many were found.
	 */
	private static function left_out_note( array $names, int $count ): string {
		if ( array() === $names ) {
			return '';
		}
		$list = implode( ', ', $names );
		if ( $count > count( $names ) ) {
			$more = $count - count( $names );
			/* translators: 1: file names, 2: how many more files. */
			$list = sprintf( _n( '%1$s and %2$s more', '%1$s and %2$s more', $more, 'stagebridge' ), $list, number_format_i18n( $more ) );
		}
		/* translators: %s: file names. */
		return sprintf( __( 'These files on live look like backups or hold passwords, so they were left out of staging: %s. Check that nobody can open them on live by their address, or move them out of the website folder.', 'stagebridge' ), $list );
	}

	/**
	 * Copy the live tables into the staging database, transformed for staging.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When tables with the staging prefix appeared since the preflight.
	 */
	private function database( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$this->require_own_folder( $target );
		$first = empty( $job->metrics['database_started'] );

		$job->metrics['database_started'] = true;
		if ( $first ) {
			$job->metrics[ self::MADE_TABLES ] = array();
		}
		$this->install_guard( $target, $budget );

		$db = $target->connect();
		try {
			if ( $first ) {
				// Said in the result, read before staging's own tables exist: one of them could look like another site's.
				$warnings = array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) );
				$warnings = array_values( array_unique( array_merge( $warnings, DatabaseCloner::left_out_notes( $this->wpdb, $this->live->table_prefix() ) ) ) );
				if ( array() !== $warnings ) {
					$job->metrics['warnings'] = $warnings;
				}
				// The files can take long, and a stopped job can go on much later. A table made meanwhile is not this job's.
				$found = $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
				if ( array() !== $found ) {
					$taken = DatabaseCloner::prefix_taken( (string) reset( $found ) );
					throw $taken; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
				}
			} else {
				$names = array_keys( (array) $job->metrics[ self::MADE_TABLES ] );
				// The last one was recorded, but the request may have died before making it.
				$this->require_own_tables( $job, $target, $db, $names, empty( $job->cursor['clone']['created'] ) ? (string) end( $names ) : '' );
			}
			$cloner                            = new DatabaseCloner( $this->wpdb, $this->live->table_prefix(), $db, $target, $this->replacements( $target ) );
			$save                              = $this->save;
			$job->cursor['clone']              = $cloner->copy(
				array_merge( (array) ( $job->cursor['clone'] ?? array() ), array( 'made' => $job->metrics[ self::MADE_TABLES ] ) ),
				$budget,
				null === $save ? null : static function ( array $cursor ) use ( $job, $save ): void {
					// Not part of the position: a step that fails puts the position back, but the tables were made.
					$job->metrics[ self::MADE_TABLES ] = (array) $cursor['made'];
					unset( $cursor['made'] );
					// Only the copy position changes; the job itself is saved as it stands.
					$kept                 = $job->cursor['clone'] ?? null;
					$job->cursor['clone'] = $cursor;
					$save( $job );
					$job->cursor['clone'] = $kept;
				}
			);
			$job->metrics[ self::MADE_TABLES ] = (array) $job->cursor['clone']['made'];
			unset( $job->cursor['clone']['made'] );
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
	 * Start the record of the tables of a job that 2.3.0 or earlier began: what its saved position tells.
	 *
	 * @param Job    $job         Provision job, changed in place.
	 * @param string $live_prefix Live table prefix.
	 * @param int    $saved       When the job was last saved.
	 */
	public static function note_made_tables( Job $job, string $live_prefix, int $saved ): void {
		$clone = (array) ( $job->cursor['clone'] ?? array() );
		$names = isset( $job->metrics['tables']['names'] )
			? (array) $job->metrics['tables']['names']
			: array_slice( (array) ( $clone['tables'] ?? array() ), 0, (int) ( $clone['index'] ?? 0 ) + ( empty( $clone['created'] ) ? 0 : 1 ) );
		$made  = array();
		foreach ( $names as $name ) {
			$made[ (string) ( $job->scope['target']['prefix'] ?? '' ) . substr( (string) $name, strlen( $live_prefix ) ) ] = 0;
		}
		$job->metrics[ self::MADE_TABLES ] = $made;
		$job->metrics[ self::MADE_UNTIL ]  = $saved;
	}

	/**
	 * Stop a creation that goes on when tables it made are gone, or are another site's now.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @param string[]      $names  Tables to look at.
	 * @param string        $unsure A table that may not have been made.
	 * @throws StagingFailure When one is not this job's.
	 */
	private function require_own_tables( Job $job, StagingTarget $target, \wpdb $db, array $names, string $unsure = '' ): void {
		if ( array() === $names ) {
			return;
		}
		$tables = MadeTables::check( $db, $target->prefix(), (array) ( $job->metrics[ self::MADE_TABLES ] ?? array() ), (int) $job->started_at, (int) ( $job->metrics[ self::MADE_UNTIL ] ?? 0 ) );
		foreach ( $names as $name ) {
			$key = strtolower( $name );
			if ( ! array_key_exists( $key, $tables ) ) {
				if ( $name === $unsure ) {
					continue;
				}
				$stop = DatabaseCloner::table_gone( $name );
				throw $stop; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
			// Null when this server never tells a table's time: the name is all there is to go by.
			if ( false === $tables[ $key ] ) {
				$stop = DatabaseCloner::prefix_taken( $name );
				throw $stop; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		}
	}

	/**
	 * Stop a creation that goes on when its folder is not its own any more.
	 *
	 * A stopped creation can go on much later. The person may have emptied the folder and put another site
	 * there, so the marker is read again before anything is written, the guard included.
	 *
	 * @param StagingTarget $target Staging site.
	 * @throws StagingFailure When the folder's marker is missing or names another staging site.
	 */
	private function require_own_folder( StagingTarget $target ): void {
		$marker = ( new StagingFolder( $target->root(), $this->live, new NativeFilesystem() ) )->marker();
		if ( null === $marker || $marker['pair_uuid'] !== $target->pair_uuid() ) {
			throw new StagingFailure( __( 'The staging folder does not carry this staging site\'s marker any more, so StageBridge stopped and left what is there alone. Another site may be in that folder now.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Stop a creation that goes on after its pair was made when the folder or the database is not its own any more.
	 *
	 * The row in staging's own pairs table says whose tables they are.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @throws StagingFailure When the folder or the database is not this staging site's.
	 */
	private function require_own_site( Job $job, StagingTarget $target ): void {
		$pair = $this->pairs->find( (int) ( $job->metrics['pair_id'] ?? 0 ) );
		if ( null === $pair ) {
			throw new StagingFailure( __( 'The new pair is missing.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		$this->require_own_folder( $target );
		$schema = new Schema( $target->prefix(), '' );
		$mirror = null;
		$db     = $target->connect();
		try {
			if ( null !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $schema->table( 'pairs' ) ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for staging's own pairs table.
				$mirror = ( new PairStore( $db, $schema, $this->clock ) )->find_by_uuid( $target->pair_uuid() );
			}
		} finally {
			$db->close();
		}
		if ( null === $mirror || Pair::ROLE_STAGING !== $mirror->role || (int) ( $pair->security_meta['staging_pair_id'] ?? 0 ) !== $mirror->id ) {
			throw new StagingFailure( __( 'The staging database does not hold this staging site any more, so StageBridge stopped and left what is there alone. Another site may be in it now.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Environment transformation, safety profile and StageBridge tables on staging.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function configure( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$this->require_own_folder( $target );
		// Until configure writes wp-config.php, staging's WordPress cannot run: the guard answers every
		// request (StagingGuard), and the copy rewrites no file in place. From this second on, code on
		// staging may rewrite files, so only a copied file whose change time is older keeps the copy's
		// hash (CopyHashes). The guard was written earlier and serves nothing, so it never counts here.
		$again = isset( $job->metrics['served_from'] );
		if ( ! $again ) {
			$copied = (int) ( $job->metrics['copied_until'] ?? 0 );
			if ( time() <= $copied ) {
				// At most once and under a second: wp-config.php is written in a later second than any copied file.
				usleep( (int) max( 0, ( $copied + 1 - microtime( true ) ) * 1000000 ) + 1000 );
			}
			$job->metrics['served_from'] = time();
		}
		$db = $target->connect();
		try {
			$made    = (array) ( $job->metrics[ self::MADE_TABLES ] ?? array() );
			$own     = array_values( ( new Schema( $target->prefix(), '' ) )->table_names() );
			$options = $target->prefix() . 'options';
			// Once staging may have run, a plugin there may have rebuilt a table of its own. The options are the site.
			$this->require_own_tables( $job, $target, $db, $again ? array( $options ) : array_values( array_unique( array_merge( array_diff( array_keys( $made ), $own ), array( $options ) ) ) ) );
			foreach ( $own as $table ) {
				if ( null !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
					$this->require_own_tables( $job, $target, $db, array( $table ) );
				} else {
					$job->metrics[ self::MADE_TABLES ][ $table ] = MadeTables::now( $db );
				}
			}
			if ( null !== $this->save ) {
				// Before StageBridge's own tables are made there.
				( $this->save )( $job );
			}
			$configurator = new StagingConfigurator( $this->live, $target, $db, $this->writer( $target, $budget ), $this->wpdb );
			// The settings first. The guard's wp-settings.php stays until the baseline is complete (verify()).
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

		$this->require_own_folder( $target );
		// The row written below says that these tables are this staging site.
		$table = ( new Schema( $target->prefix(), '' ) )->table( 'pairs' );
		$db    = $target->connect();
		try {
			$this->require_own_tables( $job, $target, $db, array( isset( $job->metrics[ self::MADE_TABLES ][ $table ] ) ? $table : $target->prefix() . 'options' ) );
		} finally {
			$db->close();
		}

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
		$pair->security_meta = array(
			'target' => $target->to_array( $this->box ),
			'owner'  => OwnerMark::of( $this->live, $live_uuid ),
		);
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
		$fs = $this->writer( $target, $budget );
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
	 * Open staging, check that it is complete and kept apart from live, then
	 * that its home page and recently changed pages load their files.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When something is wrong.
	 */
	private function verify( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( empty( $job->cursor['opened'] ) ) {
			// The baseline holds what staging held while nobody could work there. That it is complete is saved before
			// staging opens: a request that dies here must never read it again from a site people work on.
			if ( null !== $this->save ) {
				( $this->save )( $job );
			}
			$this->require_own_folder( $target );
			StagingConfigurator::open( $this->live, $target->root(), $this->writer( $target, $budget ) );
			$job->cursor['opened'] = true;
		}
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
		$guard = new StagingGuard( $target->root(), new NativeFilesystem() );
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
		if ( ! $this->pairs->save( $pair ) ) {
			// Called completed, the staging site could never be chosen for a pull or push.
			$failure = SureOption::failure( $this->wpdb );
			throw $failure; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Kept in the job, escaped where it is shown.
		}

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
	 * The guard that keeps the staging folder from running WordPress until the baseline is complete.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget of this request.
	 */
	private function guard( StagingTarget $target, StepBudget $budget ): StagingGuard {
		return new StagingGuard( $target->root(), $this->writer( $target, $budget ) );
	}

	/**
	 * Put the guard in place, keeping the real wp-config.php a configure request wrote before it died unsaved.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget of this request.
	 */
	private function install_guard( StagingTarget $target, StepBudget $budget ): void {
		$this->guard( $target, $budget )->install(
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
	 * @param StepBudget    $budget Budget of this request.
	 */
	private function writer( StagingTarget $target, StepBudget $budget ): Filesystem {
		return new HeldFilesystem( new WpFilesystem( array( $target->root() ) ), $budget );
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
