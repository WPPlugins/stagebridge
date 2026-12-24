<?php
/**
 * The local staging removal job.
 *
 * @package StageBridge
 */

namespace StageBridge\Staging;

use StageBridge\Database\Schema;
use StageBridge\Files\UnsafePath;
use StageBridge\Staging\Database\DatabaseDetector;
use StageBridge\Staging\Database\DbError;
use StageBridge\Staging\Database\MadeTables;
use StageBridge\Staging\Database\SchemaGuard;
use StageBridge\Files\WpFilesystem;
use StageBridge\Kernel\Contracts\Clock;
use StageBridge\Kernel\Jobs\Job;
use StageBridge\Kernel\Jobs\JobStatus;
use StageBridge\WordPress\AdapterRuntimeClient;
use StageBridge\WordPress\AdapterRuntimeController;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a staging site: its folder, its tables, then the pair.
 *
 * First, once and best effort, staging hears that it is about to be removed: the adapter runtime
 * fires stagebridge_staging_before_removal there, so a plugin can let go of what it holds outside
 * staging, such as a site on a licence. That call never blocks or fails the removal. Then live's
 * stagebridge_staging_removal_notes filter may add a sentence for the finish message, from
 * staging's options, which are read before they are dropped.
 *
 * The folder is only emptied when its marker names this pair, symlinks are
 * unlinked and never followed, and a folder that existed before
 * provisioning is kept. Only tables carrying the staging prefix are dropped,
 * never one that could be live's, another staging site's or another
 * install's under a longer prefix; the database itself is never dropped. The
 * pair goes last, so a removal that stops keeps the pair for a person to
 * look at. Every phase can run again.
 */
final class Remover {

	/**
	 * Phases in order.
	 */
	public const PHASES = array( 'prepare', 'files', 'database', 'pair' );

	/**
	 * Job metric holding how the before_removal call to staging went: done, failed, timed_out,
	 * no_pair (no ready staging pair to ask), unreachable (staging's database cannot be reached),
	 * unsafe (the stored database settings may lead to live, so nothing was asked) or skipped (the
	 * removal never reaches a staging database). The files phase then refuses an unreachable or
	 * unsafe database, as before.
	 */
	public const BEFORE_REMOVAL = 'before_removal';

	/**
	 * Most sentences live may add to the finish message, and the longest one.
	 */
	private const MAX_NOTES       = 5;
	private const MAX_NOTE_LENGTH = 300;

	/**
	 * Most kept tables the finish message names.
	 */
	private const MAX_KEPT_NAMED = 10;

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
	 * Live schema.
	 *
	 * @var Schema
	 */
	private $schema;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private $clock;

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
	 * Folders and table keys of staging sites and unfinished staging jobs.
	 *
	 * @var callable(): list<string>
	 */
	private $busy;

	/**
	 * What a stopped provision can have made in the database: the first and last second it worked, on this
	 * server's clock, and the tables it made and when, null for a job that failed under 2.3.0 or earlier
	 * and did not record them. Null when nothing is known, or its table names went to a later staging site.
	 *
	 * @var callable(int): (array{from: int, until: int, tables: array<string, int>|null}|null)
	 */
	private $record;

	/**
	 * Constructor.
	 *
	 * @param LiveEnvironment $live   Live site.
	 * @param \wpdb           $wpdb   Live database.
	 * @param Schema          $schema Live schema.
	 * @param Clock           $clock  Clock.
	 * @param SecretBox       $box    Credential box.
	 * @param PairStore       $pairs  Live pairs.
	 * @param callable        $busy   Returns the folders and table keys of staging sites and unfinished staging jobs, read when the tables are dropped.
	 * @param callable        $record Returns what a provision job can have made in the database, or null when no table can be told to be its own.
	 * @phpstan-param callable(): list<string> $busy
	 * @phpstan-param callable(int): (array{from: int, until: int, tables: array<string, int>|null}|null) $record
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Schema $schema, Clock $clock, SecretBox $box, PairStore $pairs, callable $busy, callable $record ) {
		$this->live   = $live;
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock;
		$this->box    = $box;
		$this->pairs  = $pairs;
		$this->busy   = $busy;
		$this->record = $record;
	}

	/**
	 * Work on a running removal until the budget is spent, it fails or it completes.
	 *
	 * @param Job        $job    Job, changed in place.
	 * @param StepBudget $budget Budget of this request.
	 * @throws StagingFailure When the staging site cannot be removed safely.
	 */
	public function run( Job $job, StepBudget $budget ): void {
		$target = StagingTarget::from_array( (array) ( $job->scope['target'] ?? array() ), $this->box );

		while ( ! $budget->exhausted() ) {
			switch ( $job->phase ) {
				case 'prepare':
					$done = $this->prepare( $job, $target, $budget );
					break;
				case 'files':
					$done = $this->files( $job, $target, $budget );
					break;
				case 'database':
					$done = $this->database( $job, $target, $budget );
					break;
				case 'pair':
					$done = $this->pair( $job, $target, $budget );
					break;
				default:
					throw new StagingFailure( __( 'The removal job is in an unknown state.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
			if ( ! $done ) {
				continue;
			}

			$next = array_search( $job->phase, self::PHASES, true );
			if ( false === $next || ! isset( self::PHASES[ $next + 1 ] ) ) {
				// Where staging was is kept, so Create staging opens with it filled in.
				StagingLocation::remember( $target );
				$job->status      = JobStatus::COMPLETED;
				$job->phase       = 'done';
				$job->finished_at = (int) $this->clock->now();
				return;
			}
			$job->phase  = self::PHASES[ $next + 1 ];
			$job->cursor = array();
		}
	}

	/**
	 * Tell staging it is about to be removed, once, then let live add notes for the finish message.
	 *
	 * Best effort: whatever happens here, the removal goes on with the files.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function prepare( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$budget->done();
		if ( ! empty( $job->scope['skip_database'] ) ) {
			$job->metrics[ self::BEFORE_REMOVAL ] = 'skipped';
			return true;
		}

		$notes = array();
		try {
			$db = $target->connect();
		} catch ( \Exception $e ) {
			// The files phase says what is wrong with the database.
			$job->metrics[ self::BEFORE_REMOVAL ] = 'unreachable';
			return true;
		}
		try {
			try {
				SchemaGuard::check_connection( $target, $db, $this->wpdb );
			} catch ( \Exception $e ) {
				// Never write a ticket where live's tables may be. The files phase refuses the removal.
				$job->metrics[ self::BEFORE_REMOVAL ] = 'unsafe';
				return true;
			}
			try {
				// Never write a ticket into a database that no longer holds this staging site.
				$outcome = $this->holds_this_staging( $job, $target, $db ) ? $this->ask_staging( $target, $db ) : 'no_pair';
			} catch ( \Throwable $e ) {
				$outcome = 'failed';
			}
			$job->metrics[ self::BEFORE_REMOVAL ] = $outcome;
			try {
				$notes = $this->notes( $target, $db, $outcome );
			} catch ( \Throwable $e ) {
				// An extension failed: the removal goes on without its note.
				$notes = array();
			}
		} finally {
			$db->close();
		}
		if ( array() !== $notes ) {
			$job->metrics['warnings'] = $notes;
		}
		return true;
	}

	/**
	 * Call before_removal on staging's adapter runtime, as the administrator removing it.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @return string done, failed, timed_out or no_pair.
	 */
	private function ask_staging( StagingTarget $target, \wpdb $db ): string {
		$pair            = $this->pairs->find_by_uuid( $target->pair_uuid() );
		$staging_pair_id = null === $pair ? 0 : (int) ( $pair->security_meta['staging_pair_id'] ?? 0 );
		if ( $staging_pair_id < 1 ) {
			return 'no_pair';
		}
		$client = new AdapterRuntimeClient(
			$db,
			$target,
			$staging_pair_id,
			AdapterRuntimeController::STAGING,
			array(
				'home'    => (string) get_option( 'home' ),
				'siteurl' => (string) get_option( 'siteurl' ),
			)
		);
		try {
			$client->call( AdapterRuntimeController::BEFORE_REMOVAL );
		} catch ( \Exception $e ) {
			return $client->last_timed_out() ? 'timed_out' : 'failed';
		}
		return 'done';
	}

	/**
	 * Plain sentences live's extensions add to the removal's finish message.
	 *
	 * @param StagingTarget $target  Staging site.
	 * @param \wpdb         $db      Staging database.
	 * @param string        $outcome How the before_removal call went.
	 * @return list<string>
	 */
	private function notes( StagingTarget $target, \wpdb $db, string $outcome ): array {
		$table = $target->prefix() . 'options';
		$read  = static function ( string $name ) use ( $db, $table ) {
			$raw = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One staging option, read before staging's tables are dropped.
			if ( ! is_string( $raw ) ) {
				return null;
			}
			if ( ! is_serialized( $raw ) ) {
				return $raw;
			}
			// Staging's data never builds an object on live.
			$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No objects are allowed.
			return is_object( $value ) ? null : $value;
		};

		/**
		 * Filters the sentences the finish message of a staging removal adds, for what the removal leaves
		 * for the person to do elsewhere. Runs on live once, after staging was asked to prepare
		 * (stagebridge_staging_before_removal) and before anything of staging is deleted.
		 *
		 * @param string[] $notes   Plain translated sentences, no markup.
		 * @param callable $read    Reads one option of the staging site by name: its value, or null when missing. Objects are never built.
		 * @param string   $outcome How the call to staging went: done, failed, timed_out or no_pair.
		 */
		return self::plain( apply_filters( 'stagebridge_staging_removal_notes', array(), $read, $outcome ) );
	}

	/**
	 * The plain, short, distinct sentences of what a filter returned, at most MAX_NOTES.
	 *
	 * @param mixed $notes What the filter returned.
	 * @return list<string>
	 */
	private static function plain( $notes ): array {
		$clean = array();
		foreach ( is_array( $notes ) ? $notes : array() as $note ) {
			$note = is_string( $note ) ? trim( wp_strip_all_tags( $note ) ) : '';
			if ( '' !== $note && strlen( $note ) <= self::MAX_NOTE_LENGTH && ! in_array( $note, $clean, true ) ) {
				$clean[] = $note;
			}
		}
		return array_slice( $clean, 0, self::MAX_NOTES );
	}

	/**
	 * Delete the staging folder's contents, and the folder when StageBridge created it.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When the folder does not belong to this pair, or staging may be the live database.
	 */
	private function files( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( empty( $job->scope['skip_database'] ) ) {
			// Refuse before deleting anything when the stored database settings now lead to live.
			$db = $target->connect();
			try {
				SchemaGuard::check_connection( $target, $db, $this->wpdb );
			} finally {
				$db->close();
			}
		}

		// Another staging site, or one still being made, inside this folder: refuse before anything is
		// deleted. StagingFolder also keeps a folder with an inner marker that nobody recorded.
		foreach ( ( $this->busy )() as $other ) {
			if ( StagingFolder::strictly_inside( $other, $target->root() ) ) {
				throw new StagingFailure( StagingFolder::nested_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
			}
		}

		try {
			$folder = new StagingFolder( $target->root(), $this->live, new WpFilesystem( array( $target->root() ) ) );
			$done   = $folder->remove( $target->pair_uuid(), $budget );
		} catch ( UnsafePath $e ) {
			throw new StagingFailure( __( 'The staging folder does not carry this staging site\'s marker, so StageBridge left it alone.', 'stagebridge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
		if ( $done ) {
			$budget->done();
		}
		return $done;
	}

	/**
	 * Drop the tables of this staging site in the staging database.
	 *
	 * These are the tables with the staging prefix, except those under a longer prefix that belongs
	 * to someone else: another staging site or unfinished staging job in the same database whose
	 * prefix starts with the staging prefix, or another install whose options and posts tables are
	 * both there (the staging prefix plus more letters plus "options" and "posts"). The list, and the
	 * proof that the database still holds this staging site, are read again on every run.
	 *
	 * The clean up of an unfinished creation drops only the tables that creation made: all of them
	 * when staging's own pairs table names this pair, else each table it recorded and made at that time.
	 * Its table prefix may have gone to another site since. What it cannot tell is kept and named.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 * @throws StagingFailure When staging may be the live database.
	 */
	private function database( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		if ( ! empty( $job->scope['skip_database'] ) ) {
			$budget->done();
			return true;
		}

		$db = $target->connect();
		if ( ! $this->drop_set_aside( $target, $db, $budget ) ) {
			$db->close();
			return false;
		}
		// Proven again on every run: a removal that stopped can go on much later, and another site may have been
		// made under the prefix since. What proves it goes last, so a run that stopped half way still finds it.
		$provision = (int) ( $job->scope['provision_job_id'] ?? 0 );
		$by_pairs  = $this->has_pairs_table( $target, $db );
		$whole     = $this->holds_this_staging( $job, $target, $db );
		if ( $whole && ! $by_pairs && 'pairs' === ( $job->cursor['proven'] ?? null ) ) {
			// Staging's own pairs table proved it before and is gone: that went last, so these tables came later.
			$whole = false;
		}
		$made = $whole || 0 === $provision ? null : $this->made_by( $provision, $target, $db );
		if ( ! $whole && null === $made ) {
			// Someone else's tables may carry the staging prefix now: none is dropped.
			$left   = $this->tables( $target, $db );
			$unsure = ! $by_pairs && self::at_staging_address( $target, $db );
			$db->close();
			if ( array() === $left ) {
				// Nothing with the prefix is left, for example after a request that dropped the last table died.
				$budget->done();
				return true;
			}
			$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			$warnings[] = sprintf(
				$unsure
					/* translators: 1: database name, 2: table prefix such as "stg_". */
					? __( 'StageBridge could not tell whether the tables in the database %1$s still belong to this staging site, so it deleted no tables there now. Tables whose names start with %2$s were kept.', 'stagebridge' )
					/* translators: 1: database name, 2: table prefix such as "stg_". */
					: __( 'The database %1$s no longer holds this staging site, so StageBridge deleted no tables there. Tables whose names start with %2$s were kept.', 'stagebridge' ),
				$target->db_name(),
				$target->prefix()
			);
			$job->metrics['warnings'] = $warnings;
			$budget->done();
			return true;
		}
		$job->cursor['proven'] = $whole ? ( $by_pairs ? 'pairs' : 'address' ) : false;
		$kept                  = array();
		// Staging tables can point at each other through foreign keys, and
		// SHOW TABLES lists a referenced table before the tables pointing at
		// it. Checks are switched off on this staging connection only, so
		// every staging table drops in any order, then switched back. Known
		// limit: a table outside the staging prefix that points at a staging
		// table (nothing StageBridge makes does) keeps a key to a dropped table.
		$checks = (string) $db->get_var( 'SELECT @@SESSION.foreign_key_checks' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		try {
			$db->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting, put back below.
			$views = array_map( 'strtolower', array_map( 'strval', (array) $db->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE NOT IN ('BASE TABLE', 'SYSTEM VERSIONED')" ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
			foreach ( $this->tables( $target, $db ) as $table ) {
				if ( null !== $made && ! isset( $made[ strtolower( $table ) ] ) ) {
					$kept[] = $table;
					continue;
				}
				if ( ! $this->drop( $target, $db, $budget, $table, in_array( strtolower( $table ), $views, true ) ) ) {
					return false;
				}
				$budget->done();
				if ( $budget->exhausted() ) {
					return false;
				}
			}
		} finally {
			if ( '0' !== $checks ) {
				$db->query( 'SET SESSION foreign_key_checks = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Puts the staging session setting back.
			}
			$db->close();
		}
		if ( array() !== $kept ) {
			sort( $kept );
			$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			$warnings[] = sprintf(
				/* translators: 1: database name, 2: table names separated by commas. */
				__( 'StageBridge could not tell whether these tables in the database %1$s belong to the unfinished staging site, so it kept them: %2$s.', 'stagebridge' ),
				$target->db_name(),
				implode( ', ', array_slice( $kept, 0, self::MAX_KEPT_NAMED ) ) . ( count( $kept ) > self::MAX_KEPT_NAMED ? ', …' : '' )
			);
			$job->metrics['warnings'] = $warnings;
		}
		$budget->done();
		return true;
	}

	/**
	 * Drop one table, unless another request went on with the job.
	 *
	 * The table is set aside first, under a name that holds this pair, and dropped under that name. A request
	 * can hang between its last look at the job and the server's answer. By then another request may have
	 * ended the removal and a new site may have a table with the same name. That one is put back.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @param StepBudget    $budget Budget, which knows whether this request still holds the job.
	 * @param string        $table  Table.
	 * @param bool          $view   Whether it is a view, which is not set aside.
	 * @return bool False when another request holds the job now.
	 * @throws StagingFailure When the table cannot be dropped, or may be live's.
	 */
	private function drop( StagingTarget $target, \wpdb $db, StepBudget $budget, string $table, bool $view ): bool {
		SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), $table );
		if ( ! $budget->held() ) {
			return false;
		}
		$aside = self::set_aside( $target ) . substr( md5( $table ), 0, 12 );
		// A user who may not rename, or a server that cannot, leaves the table where it is: it is dropped under its own name.
		$moved = ! $view && false !== $db->query( $db->prepare( 'RENAME TABLE %i TO %i', $table, $aside ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Sets a staging table aside, checked above.
		if ( ! $budget->held() ) {
			if ( $moved ) {
				$db->query( $db->prepare( 'RENAME TABLE %i TO %i', $aside, $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Puts back a table that is not this job's.
			}
			return false;
		}
		$this->drop_named( $db, $moved ? $aside : $table, $table );
		return true;
	}

	/**
	 * Drop the tables a request set aside before it died. Their names hold this pair, so they are its own.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @param StepBudget    $budget Budget.
	 * @return bool False when the request must stop.
	 * @throws StagingFailure When a table cannot be dropped, or may be live's.
	 */
	private function drop_set_aside( StagingTarget $target, \wpdb $db, StepBudget $budget ): bool {
		foreach ( (array) $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( self::set_aside( $target ) ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
			SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), (string) $table );
			$this->drop_named( $db, (string) $table, (string) $table );
			$budget->done();
			if ( $budget->exhausted() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Drop a table by name.
	 *
	 * @param \wpdb  $db    Staging database.
	 * @param string $name  Name it has now, checked by the caller.
	 * @param string $table Name it had, for the message.
	 * @throws StagingFailure When it cannot be dropped.
	 */
	private function drop_named( \wpdb $db, string $name, string $table ): void {
		if ( false === $db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops a staging table, checked by the caller.
			$error  = DbError::of( $db );
			$detail = $table;
			if ( '' !== $error ) {
				/* translators: 1: table name, 2: database error such as "MySQL 1153: Got a packet bigger than 'max_allowed_packet' bytes". */
				$detail = sprintf( __( 'Table %1$s: %2$s', 'stagebridge' ), $detail, $error );
			}
			throw new StagingFailure( __( 'A staging table could not be deleted.', 'stagebridge' ), $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
		}
	}

	/**
	 * Start of the names of this pair's tables that are about to be dropped.
	 *
	 * @param StagingTarget $target Staging site.
	 */
	private static function set_aside( StagingTarget $target ): string {
		return $target->prefix() . 'sbdrop_' . substr( md5( $target->pair_uuid() ), 0, 12 ) . '_';
	}

	/**
	 * The tables under the staging prefix that are not live's and not under someone else's longer prefix.
	 *
	 * What proves that the database holds this staging site goes last: its options table, which holds the
	 * address, and after that its own pairs table.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 * @return list<string>
	 */
	private function tables( StagingTarget $target, \wpdb $db ): array {
		$tables = array_map( 'strval', (array) $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
		$others = $this->others( $target, $tables );
		$last   = array( strtolower( $target->prefix() . 'options' ), strtolower( ( new Schema( $target->prefix(), '' ) )->table( 'pairs' ) ) );
		$first  = array();
		$proof  = array();
		foreach ( $tables as $table ) {
			if ( ! $target->owns_table( $table, $this->live->table_prefix() ) || self::under( $table, $others ) ) {
				continue;
			}
			$rank = array_search( strtolower( $table ), $last, true );
			if ( false === $rank ) {
				$first[] = $table;
			} else {
				$proof[ $rank ] = $table;
			}
		}
		ksort( $proof );
		return array_merge( $first, array_values( $proof ) );
	}

	/**
	 * Whether staging's own StageBridge pairs table is there.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function has_pairs_table( StagingTarget $target, \wpdb $db ): bool {
		$table = ( new Schema( $target->prefix(), '' ) )->table( 'pairs' );
		return null !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for staging's own pairs table.
	}

	/**
	 * The tables under the staging prefix that a stopped provision made.
	 *
	 * Each must be one the provision recorded, made at the time it recorded (MadeTables): the person may
	 * have dropped the provision's tables and installed another site under the prefix since. A job that
	 * failed under 2.3.0 or earlier recorded none, but its preflight found no table with the prefix, so
	 * what was made while it ran is its own. A table whose time the server does not tell is not listed.
	 *
	 * @param int           $provision Provision job.
	 * @param StagingTarget $target    Staging site.
	 * @param \wpdb         $db        Staging database.
	 * @return array<string, true>|null Table names in lower case, or null when the tables may all be someone else's.
	 */
	private function made_by( int $provision, StagingTarget $target, \wpdb $db ): ?array {
		// Staging's own pairs table names another staging site: all of the tables are that site's.
		$schema = new Schema( $target->prefix(), '' );
		if ( $this->has_pairs_table( $target, $db ) ) {
			foreach ( ( new PairStore( $db, $schema, $this->clock ) )->all() as $mirror ) {
				if ( $mirror->pair_uuid !== $target->pair_uuid() ) {
					return null;
				}
			}
		}
		$record = ( $this->record )( $provision );
		if ( null === $record ) {
			return null;
		}
		return array_filter( MadeTables::check( $db, $target->prefix(), $record['tables'], $record['from'], $record['until'] ) );
	}

	/**
	 * Whether the staging database still holds this pair's staging site.
	 *
	 * Staging's own StageBridge pairs table names this pair as staging, with live as its peer
	 * when live still has the pair, as Reconnect proves it. Without that table (StageBridge was
	 * deleted on staging) the site's home and siteurl must be the stored staging address, in an
	 * options table made before the removal was asked for. For the
	 * clean up of an unfinished creation only that row is proof: a site made later may be at the
	 * same address. Tables made before the row was written are told by made_by().
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function holds_this_staging( Job $job, StagingTarget $target, \wpdb $db ): bool {
		$schema = new Schema( $target->prefix(), '' );
		if ( ! $this->has_pairs_table( $target, $db ) ) {
			// StageBridge was deleted on staging, which drops its own tables: the site's address proves it instead.
			return (int) ( $job->scope['provision_job_id'] ?? 0 ) < 1 && self::at_staging_address( $target, $db ) && self::there_before( $job, $target, $db );
		}
		$mirror = ( new PairStore( $db, $schema, $this->clock ) )->find_by_uuid( $target->pair_uuid() );
		if ( null === $mirror || Pair::ROLE_STAGING !== $mirror->role ) {
			return false;
		}
		$pair = $this->pairs->find_by_uuid( $target->pair_uuid() );
		return null === $pair || ( $mirror->peer_site_uuid === $pair->local_site_uuid && $mirror->local_site_uuid === $pair->peer_site_uuid );
	}

	/**
	 * Whether the tables with the staging prefix are a WordPress site at the staging site's stored address.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private static function at_staging_address( StagingTarget $target, \wpdb $db ): bool {
		$stored = wp_parse_url( $target->url() );
		if ( ! is_array( $stored ) || ! isset( $stored['host'] ) ) {
			return false;
		}
		$norm  = static function ( array $parts ): string {
			return strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ) . rtrim( $parts['path'] ?? '', '/' );
		};
		$table = $target->prefix() . 'options';
		if ( null === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for staging's options table.
			return false;
		}
		foreach ( array( 'home', 'siteurl' ) as $option ) {
			$address = $db->get_var( $db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the staging site's own address.
			$parts   = is_string( $address ) ? wp_parse_url( $address ) : false;
			if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || $norm( $parts ) !== $norm( $stored ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether staging's options table was there when the removal was asked for.
	 *
	 * The address alone cannot tell this staging site from another site put at the same address, under the same
	 * prefix, while the removal waited. Not proven when the server does not tell when the table was made, or
	 * when it was rebuilt or brought back from a backup since.
	 *
	 * @param Job           $job    Removal job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private static function there_before( Job $job, StagingTarget $target, \wpdb $db ): bool {
		$table = $target->prefix() . 'options';
		$found = MadeTables::check( $db, $table, null, 0, $job->created_at );
		return true === ( $found[ strtolower( $table ) ] ?? null );
	}

	/**
	 * Longer prefixes under the staging prefix whose tables belong to someone else.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param string[]      $tables Tables with the staging prefix.
	 * @return list<string>
	 */
	private function others( StagingTarget $target, array $tables ): array {
		$prefix = $target->prefix();
		$others = array();
		foreach ( DatabaseDetector::overlapping_prefixes( ( $this->busy )(), '', $target->db_name(), $prefix ) as $other ) {
			if ( strlen( $other ) > strlen( $prefix ) ) {
				$others[] = $other;
			}
		}
		$names = array_fill_keys( array_map( 'strtolower', $tables ), true );
		foreach ( $tables as $table ) {
			// Another install: the staging prefix, at least one more letter, then both "options" and
			// "posts". A plugin table that only ends in "options" is staging's own.
			if ( strlen( $table ) > strlen( $prefix . 'options' ) && 0 === stripos( $table, $prefix ) && 'options' === strtolower( substr( $table, -7 ) ) ) {
				$install = substr( $table, 0, -7 );
				if ( isset( $names[ strtolower( $install . 'posts' ) ] ) ) {
					$others[] = $install;
				}
			}
		}
		return $others;
	}

	/**
	 * Whether a table name starts with one of some prefixes, without regard to case.
	 *
	 * @param string   $table    Table name.
	 * @param string[] $prefixes Prefixes.
	 */
	private static function under( string $table, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( 0 === stripos( $table, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forget the pair: its identities, baseline and row.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param StepBudget    $budget Budget.
	 */
	private function pair( Job $job, StagingTarget $target, StepBudget $budget ): bool {
		$pair = $this->pairs->find_by_uuid( $target->pair_uuid() );
		if ( null !== $pair ) {
			$wpdb = $this->wpdb;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE pair_id = %d', $this->schema->table( 'resources' ), $pair->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- StageBridge table.
			$this->pairs->delete( $pair->id );
			\StageBridge\Deploy\IgnoredSelfChanges::forget_pair( $pair->id );
		}
		$job->metrics['removed_pair'] = null === $pair ? 0 : $pair->id;
		$budget->done();
		return true;
	}
}
