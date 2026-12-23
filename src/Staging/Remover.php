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
	 * Constructor.
	 *
	 * @param LiveEnvironment $live   Live site.
	 * @param \wpdb           $wpdb   Live database.
	 * @param Schema          $schema Live schema.
	 * @param Clock           $clock  Clock.
	 * @param SecretBox       $box    Credential box.
	 * @param PairStore       $pairs  Live pairs.
	 * @param callable        $busy   Returns the folders and table keys of staging sites and unfinished staging jobs, read when the tables are dropped.
	 * @phpstan-param callable(): list<string> $busy
	 */
	public function __construct( LiveEnvironment $live, \wpdb $wpdb, Schema $schema, Clock $clock, SecretBox $box, PairStore $pairs, callable $busy ) {
		$this->live   = $live;
		$this->wpdb   = $wpdb;
		$this->schema = $schema;
		$this->clock  = $clock;
		$this->box    = $box;
		$this->pairs  = $pairs;
		$this->busy   = $busy;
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
	 * both there (the staging prefix plus more letters plus "options" and "posts"). The list
	 * is read again on every run, so a removal that stopped half way finishes the same tables.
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
		if ( empty( $job->cursor['proven'] ) && ! $this->holds_this_staging( $job, $target, $db ) ) {
			// Someone else's tables may carry the staging prefix now: none is dropped.
			$left = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
			$db->close();
			if ( null === $left ) {
				// Nothing with the prefix is left, for example after a request that dropped the last table died.
				$budget->done();
				return true;
			}
			$warnings   = array_values( array_map( 'strval', (array) ( $job->metrics['warnings'] ?? array() ) ) );
			$warnings[] = sprintf(
				/* translators: 1: database name, 2: table prefix such as "stg_". */
				__( 'The database %1$s no longer holds this staging site, so StageBridge deleted no tables there. Tables whose names start with %2$s were kept.', 'stagebridge' ),
				$target->db_name(),
				$target->prefix()
			);
			$job->metrics['warnings'] = $warnings;
			$budget->done();
			return true;
		}
		// Proven once, so a removal that stopped half way finishes even after its own pairs table went.
		$job->cursor['proven'] = true;
		// Staging tables can point at each other through foreign keys, and
		// SHOW TABLES lists a referenced table before the tables pointing at
		// it. Checks are switched off on this staging connection only, so
		// every staging table drops in any order, then switched back. Known
		// limit: a table outside the staging prefix that points at a staging
		// table (nothing StageBridge makes does) keeps a key to a dropped table.
		$checks = (string) $db->get_var( 'SELECT @@SESSION.foreign_key_checks' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting.
		try {
			$db->query( 'SET SESSION foreign_key_checks = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging session setting, put back below.
			$tables = array_map( 'strval', (array) $db->get_col( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $target->prefix() ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Staging schema.
			// Staging's own pairs table goes last: it is what proves this database holds this staging site.
			$pairs_table = ( new Schema( $target->prefix(), '' ) )->table( 'pairs' );
			usort(
				$tables,
				static function ( string $a, string $b ) use ( $pairs_table ): int {
					return (int) ( 0 === strcasecmp( $a, $pairs_table ) ) - (int) ( 0 === strcasecmp( $b, $pairs_table ) );
				}
			);
			$others = $this->others( $target, $tables );
			foreach ( $tables as $table ) {
				if ( ! $target->owns_table( $table, $this->live->table_prefix() ) || self::under( $table, $others ) ) {
					continue;
				}
				SchemaGuard::check( $target, $db, $this->wpdb, $this->live->table_prefix(), $table );
				if ( false === $db->query( $db->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops a staging table, checked above.
					$error  = DbError::of( $db );
					$detail = (string) $table;
					if ( '' !== $error ) {
						/* translators: 1: table name, 2: database error such as "MySQL 1153: Got a packet bigger than 'max_allowed_packet' bytes". */
						$detail = sprintf( __( 'Table %1$s: %2$s', 'stagebridge' ), $detail, $error );
					}
					throw new StagingFailure( __( 'A staging table could not be deleted.', 'stagebridge' ), $detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text kept in the job, escaped where it is shown.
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
		$budget->done();
		return true;
	}

	/**
	 * Whether the staging database still holds this pair's staging site.
	 *
	 * Staging's own StageBridge pairs table names this pair as staging, with live as its peer
	 * when live still has the pair, as Reconnect proves it. Without that table (StageBridge was
	 * deleted on staging) the site's home and siteurl must be the stored staging address. Tables of a staging site whose
	 * creation stopped before that row was written are dropped by its clean up, which runs
	 * for that unfinished creation only.
	 *
	 * @param Job           $job    Job.
	 * @param StagingTarget $target Staging site.
	 * @param \wpdb         $db     Staging database.
	 */
	private function holds_this_staging( Job $job, StagingTarget $target, \wpdb $db ): bool {
		if ( (int) ( $job->scope['provision_job_id'] ?? 0 ) > 0 ) {
			return true;
		}
		$schema = new Schema( $target->prefix(), '' );
		if ( null === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $schema->table( 'pairs' ) ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for staging's own pairs table.
			// StageBridge was deleted on staging, which drops its own tables: the site's address proves it instead.
			return self::at_staging_address( $target, $db );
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
	 * Longer prefixes under the staging prefix whose tables belong to someone else.
	 *
	 * @param StagingTarget $target Staging site.
	 * @param string[]      $tables Tables with the staging prefix.
	 * @return list<string>
	 */
	private function others( StagingTarget $target, array $tables ): array {
		$prefix = $target->prefix();
		$others = array();
		foreach ( DatabaseDetector::overlapping_prefixes( ( $this->busy )(), $target->db_host(), $target->db_name(), $prefix ) as $other ) {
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
